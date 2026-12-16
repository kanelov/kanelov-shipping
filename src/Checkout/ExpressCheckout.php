<?php
namespace Kanelov\Shipping\Checkout;

use Kanelov\Shipping\Carrier\CarrierInterface;
use Kanelov\Shipping\Carrier\DeliveryData;
use Kanelov\Shipping\Carrier\Econt\EcontSettings;
use Kanelov\Shipping\Order\OrderMeta;
use Kanelov\Shipping\Order\ShippingSwitch;
use Kanelov\Shipping\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Експресни плащания (Apple Pay / Google Pay на WooPayments). Бутонът създава поръчката през Store API и заобикаля
 * формата на чекаута, затова офисът/автоматът не стига до поръчката. Тук:
 *  1) изборът на клиента се пази в сесията при всяка промяна (wc-ajax ks_remember_delivery) и се записва в поръчката,
 *     когато тя се създаде през Store API;
 *  2) в чекаута бутонът се показва едва след пълен избор; на продуктовата страница и в количката (там няма къде
 *     да се избере офис/автомат) Apple Pay / Google Pay се изключват;
 *  3) поръчка с наш куриер, но без избор, получава бележка (и знак в списъка с поръчки).
 * Нищо тук не спира плащане: при каквато и да е грешка поръчката минава, само без записан избор.
 */
final class ExpressCheckout {

	const SESSION_KEY = 'ks_express';
	const AJAX        = 'ks_remember_delivery';
	const NOTED_META  = '_ks_missing_noted';
	const WALLET      = 'payment_request'; // Apple Pay / Google Pay в настройките на WooPayments

	public function register(): void {
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'on_store_api_order' ] );
		add_action( 'woocommerce_cart_emptied', [ $this, 'forget' ] );
		if ( ! ( new EcontSettings() )->express_guard() ) {
			return;
		}
		add_action( 'wc_ajax_' . self::AJAX, [ $this, 'ajax_remember' ] );
		add_filter( 'body_class', [ $this, 'body_class' ] );
		add_action( 'woocommerce_checkout_before_customer_details', [ $this, 'render_hint' ], 2 );
		add_filter( 'wcpay_payment_request_is_product_supported', [ $this, 'product_supported' ], 20 );
		add_filter( 'wcpay_payment_request_is_cart_supported', [ $this, 'cart_supported' ], 20 );
		add_filter( 'wcpay_express_checkout_js_params', [ $this, 'js_params' ], 20 );
		add_filter( 'wcpay_payment_fields_js_config', [ $this, 'fields_config' ], 20 );
	}

	/**
	 * Изборът се забравя чак когато количката се изпразни (успешна поръчка), а не при създаването на поръчката:
	 * при отказано плащане клиентът може да опита пак, вкл. с Apple Pay, и изборът трябва да е още там.
	 */
	public function forget(): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( self::SESSION_KEY, null );
		}
	}

	// Продуктова страница и количка: там няма къде да се избере офис/автомат.

	private static function is_product_page(): bool {
		return function_exists( 'is_product' ) && is_product();
	}

	private static function is_cart_page(): bool {
		return function_exists( 'is_cart' ) && is_cart() && ! ( function_exists( 'is_checkout' ) && is_checkout() );
	}

	public function product_supported( $supported ) {
		return self::is_product_page() ? false : $supported;
	}

	public function cart_supported( $supported ) {
		return self::is_cart_page() ? false : $supported;
	}

	/** Маха Apple Pay / Google Pay от списъците с методи за страницата (блоковата количка ги чете оттук). */
	public static function strip_wallet( $params ) {
		if ( ! is_array( $params ) ) {
			return $params;
		}
		foreach ( [ 'enabled_methods', 'methods_enabled_at_location' ] as $key ) {
			if ( isset( $params[ $key ] ) && is_array( $params[ $key ] ) ) {
				$params[ $key ] = array_values( array_diff( $params[ $key ], [ self::WALLET ] ) );
			}
		}
		return $params;
	}

	public function js_params( $params ) {
		return ( self::is_product_page() || self::is_cart_page() ) ? self::strip_wallet( $params ) : $params;
	}

	public function fields_config( $config ) {
		if ( is_array( $config ) && ( self::is_product_page() || self::is_cart_page() ) ) {
			$config['isPaymentRequestEnabled'] = false;
		}
		return $config;
	}

	// Чекаут: бутонът чака избора.

	/** Клас на body, който крие бутона (CSS), докато изборът не е потвърден от сървъра. */
	public function body_class( $classes ) {
		// Само на самия чекаут: на „плати поръчката“ няма наш блок и скриптът няма как да покаже бутона обратно.
		if ( is_array( $classes ) && function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page() && ! is_wc_endpoint_url( 'order-pay' )
			&& ClassicCheckout::chosen_carrier() && ! self::stored_for_session() ) {
			$classes[] = 'ks-express-wait';
		}
		return $classes;
	}

	/** Подсказка на мястото на бутона; CSS я показва само ако има бутон (WooPayments го е заредил) и той е скрит. */
	public function render_hint(): void {
		echo '<p class="ks-express-hint">' . esc_html__( 'За плащане с Apple Pay или Google Pay първо изберете офис, автомат или адрес за доставка по-долу.', 'kanelov-shipping' ) . '</p>';
	}

	/**
	 * Записаният избор, ако още важи за избрания в сесията куриер и вид; иначе null.
	 *
	 * @return array{carrier: string, delivery: array}|null
	 */
	private static function stored_for_session(): ?array {
		$carrier = ClassicCheckout::chosen_carrier();
		$stored  = function_exists( 'WC' ) && WC()->session ? WC()->session->get( self::SESSION_KEY ) : null;
		if ( ! $carrier || ! is_array( $stored ) ) {
			return null;
		}
		return self::match( $stored, $carrier->id(), (string) ClassicCheckout::chosen_type() );
	}

	/**
	 * Изборът важи само за същия куриер и същия вид доставка (иначе цената и адресът биха се разминали).
	 *
	 * @param string $type видът на избраната ставка ('' = неизвестен, не се сравнява)
	 * @return array{carrier: string, delivery: array}|null
	 */
	public static function match( array $stored, string $carrier_id, string $type ): ?array {
		$delivery = $stored['delivery'] ?? null;
		if ( ( $stored['carrier'] ?? '' ) !== $carrier_id || ! is_array( $delivery ) || $carrier_id === '' ) {
			return null;
		}
		if ( $type !== '' && (string) ( $delivery['type'] ?? '' ) !== $type ) {
			return null;
		}
		return [ 'carrier' => $carrier_id, 'delivery' => $delivery ];
	}

	/** Пази избора от формата в сесията. Отговор: ok = бутонът може да се покаже. */
	public function ajax_remember(): void {
		if ( ! check_ajax_referer( 'update-order-review', 'security', false ) || ! WC()->session ) {
			wp_send_json( [ 'ok' => false ] );
		}
		$carrier = ClassicCheckout::chosen_carrier();
		// Браузърът казва кой куриер вижда избран; ако сесията още е с друг (смяната на метода не е стигнала), бутонът чака.
		$claimed = sanitize_key( wp_unslash( (string) ( $_POST['ks_carrier'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( $claimed !== ( $carrier ? $carrier->id() : '' ) ) {
			wp_send_json( [ 'ok' => false ] ); // без запис в сесията: в този момент WooCommerce я обновява
		}
		if ( ! $carrier ) {
			WC()->session->set( self::SESSION_KEY, null );
			wp_send_json( [ 'ok' => true ] ); // взимане на място или чужд метод: избор не е нужен
		}
		// phpcs:disable WordPress.Security.NonceVerification -- проверен по-горе.
		$delivery = ClassicCheckout::delivery_for( $carrier, $_POST );
		$errors   = ClassicCheckout::posted_errors( $carrier, $delivery, $_POST );
		// phpcs:enable
		if ( $errors || ! $delivery ) {
			WC()->session->set( self::SESSION_KEY, null );
			wp_send_json( [ 'ok' => false ] );
		}
		WC()->session->set( self::SESSION_KEY, [ 'carrier' => $carrier->id(), 'delivery' => $delivery->to_array() ] );
		wp_send_json( [ 'ok' => true ] );
	}

	// Поръчка, създадена през Store API (бутон за експресно плащане, блоков чекаут).

	/** Куриерът по реда за доставка на поръчката (не по сесията), или null. */
	private static function carrier_of_line( \WC_Order $order ): ?CarrierInterface {
		$line = ShippingSwitch::our_line( $order );
		if ( ! $line ) {
			return null;
		}
		foreach ( Plugin::instance()->carriers()->all() as $carrier ) {
			if ( $carrier->method_id() === $line->get_method_id() ) {
				return $carrier;
			}
		}
		return null;
	}

	public function on_store_api_order( $order ): void {
		try {
			if ( $order instanceof \WC_Order ) {
				$this->fill_order( $order );
			}
		} catch ( \Throwable $e ) {
			// Плащането не се спира заради нас; поръчката остава без записан избор и се вижда в списъка.
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( 'Kanelov Shipping, express checkout: ' . $e->getMessage(), [ 'source' => 'kanelov-shipping' ] );
			}
		}
	}

	private function fill_order( \WC_Order $order ): void {
		// Само поръчки, създадени през Store API: „плати поръчката“ за поръчка от формата или от админа не се пипа.
		$carrier = $order->get_created_via() === 'store-api' ? self::carrier_of_line( $order ) : null;
		if ( ! $carrier ) {
			return;
		}
		$line   = ShippingSwitch::our_line( $order );
		$stored = function_exists( 'WC' ) && WC()->session ? WC()->session->get( self::SESSION_KEY ) : null;
		$match  = is_array( $stored ) ? self::match( $stored, $carrier->id(), $line ? (string) $line->get_meta( 'ks_type', true ) : '' ) : null;
		$delivery = $match ? DeliveryData::from_array( $match['delivery'] ) : null;

		if ( $delivery && ! $delivery->is_empty() && ! $carrier->validate_delivery( $delivery ) ) {
			// Името и телефонът на получателя остават тези от портфейла (Apple Pay / Google Pay), ако ги има.
			$first = $order->get_shipping_first_name();
			$last  = $order->get_shipping_last_name();
			$phone = $order->get_shipping_phone();
			ClassicCheckout::apply_to_order( $order, $carrier, $delivery );
			if ( trim( $first . $last ) !== '' ) {
				$order->set_shipping_first_name( $first );
				$order->set_shipping_last_name( $last );
			}
			if ( trim( (string) $phone ) !== '' ) {
				$order->set_shipping_phone( $phone );
			}
			$order->save();
			if ( $delivery->needs_review() ) {
				( new ClassicCheckout() )->note_review( $order );
			}
			return; // изборът остава в сесията до изпразване на количката (повторен опит след отказано плащане)
		}

		// Няма валиден избор. При повторен опит поръчката може вече да го има от предишния: тогава не се пипа.
		if ( OrderMeta::get_delivery( $order )->is_empty() && ! $order->get_meta( self::NOTED_META ) ) {
			$order->update_meta_data( self::NOTED_META, 1 );
			$order->save_meta_data();
			$order->add_order_note( sprintf( __( 'Поръчката е направена извън формата на чекаута (напр. с бутон Apple Pay / Google Pay) и няма избран офис, автомат или адрес за %s. Уточнете с клиента и го изберете в „Доставка (редактирай)“.', 'kanelov-shipping' ), $carrier->label() ) );
		}
	}

	/** Поръчка с ред за доставка на наш куриер, но без записан избор (за знака в списъка и кутията в поръчката). */
	public static function is_missing_delivery( \WC_Order $order ): bool {
		return OrderMeta::get_delivery( $order )->is_empty() && ShippingSwitch::our_line( $order ) !== null;
	}
}
