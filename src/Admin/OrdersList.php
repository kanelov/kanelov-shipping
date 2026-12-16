<?php
namespace Kanelov\Shipping\Admin;

use Kanelov\Shipping\Checkout\ExpressCheckout;
use Kanelov\Shipping\Order\OrderMeta;
use Kanelov\Shipping\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Колона „Товарителница“ в списъка с поръчки (с бутон за бърза товарителница при куриера на поръчката) и масово
 * действие „Създай товарителници“ (по дата на поръчката).
 * Регистрира се и за класическия екран (shop_order), и за HPOS (wc-orders).
 */
final class OrdersList {

	const COLUMN = 'ks_shipment';
	const BULK         = 'ks_create_labels';
	const BULK_PRINT   = 'ks_print_labels';
	const BULK_CREATE_PRINT = 'ks_create_print_labels';
	const SINGLE       = 'ks_create_label';

	public function register(): void {
		foreach ( [ 'manage_edit-shop_order_columns', 'manage_woocommerce_page_wc-orders_columns' ] as $hook ) {
			add_filter( $hook, [ $this, 'columns' ], 20 );
		}
		add_action( 'manage_shop_order_posts_custom_column', [ $this, 'column_legacy' ], 10, 2 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', [ $this, 'column_hpos' ], 10, 2 );

		foreach ( [ 'bulk_actions-edit-shop_order', 'bulk_actions-woocommerce_page_wc-orders' ] as $hook ) {
			add_filter( $hook, [ $this, 'bulk_actions' ] );
		}
		foreach ( [ 'handle_bulk_actions-edit-shop_order', 'handle_bulk_actions-woocommerce_page_wc-orders' ] as $hook ) {
			add_filter( $hook, [ $this, 'handle_bulk' ], 10, 3 );
		}
		add_action( 'admin_notices', [ $this, 'bulk_notice' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		add_action( 'admin_post_' . self::SINGLE, [ $this, 'handle_single' ] );
	}

	/** Линк за бърза товарителница от списъка (със стандартните настройки). */
	public static function single_url( int $order_id ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::SINGLE . '&order=' . $order_id ), self::SINGLE . '_' . $order_id );
	}

	public function assets(): void {
		$screen = get_current_screen();
		if ( $screen && in_array( $screen->id, [ 'edit-shop_order', 'woocommerce_page_wc-orders' ], true ) ) {
			wp_enqueue_style( 'ks-admin', KS_URL . 'assets/css/admin.css', [], KS_VERSION );
		}
	}

	public function columns( array $columns ): array {
		$out = [];
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( $key === 'order_total' ) {
				$out[ self::COLUMN ] = __( 'Товарителница', 'kanelov-shipping' );
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = __( 'Товарителница', 'kanelov-shipping' );
		}
		return $out;
	}

	public function column_legacy( string $column, int $post_id ): void {
		if ( $column === self::COLUMN ) {
			$this->cell( wc_get_order( $post_id ) );
		}
	}

	public function column_hpos( string $column, $order ): void {
		if ( $column === self::COLUMN ) {
			$this->cell( $order instanceof \WC_Order ? $order : wc_get_order( $order ) );
		}
	}

	private function cell( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$delivery = OrderMeta::get_delivery( $order );
		if ( $delivery->is_empty() ) {
			// Наш куриер, но без избран офис/автомат (поръчка с бутон Apple Pay / Google Pay): да не остане незабелязана.
			if ( ExpressCheckout::is_missing_delivery( $order ) ) {
				printf(
					'<span class="ks-col-shipment"><a class="ks-review-badge" href="%s" title="%s">%s</a></span>',
					esc_url( $order->get_edit_order_url() ),
					esc_attr__( 'Поръчката е с Еконт или Box Now, но клиентът не е избрал офис, автомат или адрес. Отворете я и го изберете в „Доставка (редактирай)“.', 'kanelov-shipping' ),
					esc_html__( 'Липсва офис/автомат', 'kanelov-shipping' )
				);
				return;
			}
			echo '<span class="ks-col-shipment">–</span>';
			return;
		}
		$shipment = OrderMeta::get_shipment( $order );
		$carrier  = Plugin::instance()->carriers()->get( $delivery->carrier );
		echo '<span class="ks-col-shipment">';
		if ( ! empty( $shipment['number'] ) ) {
			$href = $carrier ? ( $carrier->label_url( $order ) ?: $carrier->tracking_link( (string) $shipment['number'] ) ) : '';
			printf(
				'%s%s%s',
				$href !== '' ? '<a href="' . esc_url( $href ) . '" target="_blank" rel="noopener">' . esc_html( $shipment['number'] ) . '</a>' : '<strong>' . esc_html( $shipment['number'] ) . '</strong>',
				$carrier ? ' <span class="ks-mini">' . esc_html( $carrier->label() ) . '</span>' : '',
				! empty( $shipment['status'] ) ? '<span class="ks-mini">' . esc_html( $shipment['status'] ) . '</span>' : ''
			);
			if ( ! empty( $shipment['printed_at'] ) ) {
				echo '<span class="ks-mini ks-printed">' . esc_html( sprintf( __( 'отпечатана %s', 'kanelov-shipping' ), wp_date( 'd.m H:i', (int) $shipment['printed_at'] ) ) ) . '</span>';
			}
		} elseif ( $carrier && $delivery->needs_review() ) {
			printf(
				'<a class="ks-review-badge" href="%s" title="%s">%s</a>',
				esc_url( $order->get_edit_order_url() ),
				esc_attr__( 'Клиентът е написал адреса свободно или без номер. Отворете поръчката и изберете населено място и улица от Еконт.', 'kanelov-shipping' ),
				esc_html__( 'Адрес за уточнение', 'kanelov-shipping' )
			);
		} elseif ( $carrier ) {
			printf(
				'<a class="button button-small ks-col-create" href="%s" title="%s">%s</a>',
				esc_url( self::single_url( $order->get_id() ) ),
				esc_attr__( 'Създава товарителница със стандартните настройки. За тегло, пакети или други опции отворете поръчката.', 'kanelov-shipping' ),
				esc_html__( 'Създай товарителница', 'kanelov-shipping' )
			);
		}
		if ( $carrier ) {
			echo '<span class="ks-mini">' . esc_html( $carrier->format_delivery( $delivery ) ) . '</span>';
		}
		echo '</span>';
	}

	public function bulk_actions( array $actions ): array {
		$actions[ self::BULK ]              = __( 'Създай товарителници (Еконт / Box Now)', 'kanelov-shipping' );
		$actions[ self::BULK_PRINT ]        = __( 'Печат на товарителници', 'kanelov-shipping' );
		$actions[ self::BULK_CREATE_PRINT ] = __( 'Създай товарителници и печат', 'kanelov-shipping' );
		return $actions;
	}

	public function handle_bulk( string $redirect, string $action, array $ids ): string {
		if ( ! in_array( $action, [ self::BULK, self::BULK_PRINT, self::BULK_CREATE_PRINT ], true ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return $redirect;
		}
		if ( $action === self::BULK_PRINT ) {
			return LabelPrint::url( $ids );
		}
		$this->create_for( $ids );
		return $action === self::BULK_CREATE_PRINT ? LabelPrint::url( $ids ) : $redirect;
	}

	/** Създава липсващите товарителници за поръчките (по дата) и оставя известие с резултата. */
	private function create_for( array $ids ): void {
		$ok   = 0;
		$fail = [];

		// По дата на поръчката (най-старата първа), за да излизат товарителниците подред в Еконт.
		$orders = [];
		foreach ( array_slice( $ids, 0, 50 ) as $id ) {
			$order = wc_get_order( (int) $id );
			if ( $order ) {
				$orders[] = $order;
			}
		}
		usort( $orders, static fn( \WC_Order $a, \WC_Order $b ) => ( $a->get_date_created()?->getTimestamp() ?? 0 ) <=> ( $b->get_date_created()?->getTimestamp() ?? 0 ) ?: $a->get_id() <=> $b->get_id() );

		foreach ( $orders as $order ) {
			$delivery = OrderMeta::get_delivery( $order );
			$carrier  = $delivery->is_empty() ? null : Plugin::instance()->carriers()->get( $delivery->carrier );
			if ( ! $carrier ) {
				$fail[] = sprintf( '#%s: %s', $order->get_order_number(), __( 'не е с доставка Еконт или Box Now', 'kanelov-shipping' ) );
				continue;
			}
			if ( ! empty( OrderMeta::get_shipment( $order )['number'] ) ) {
				continue; // вече има
			}
			$result = $carrier->create_label( $order );
			if ( $result->success ) {
				$ok++;
			} else {
				$fail[] = sprintf( '#%s: %s', $order->get_order_number(), implode( '; ', $result->errors ) );
			}
		}
		set_transient( 'ks_bulk_notice_' . get_current_user_id(), [ 'ok' => $ok, 'fail' => $fail ], 120 );
	}

	/** Единична товарителница от списъка: admin-post с nonce, после обратно към списъка. */
	public function handle_single(): void {
		$order_id = (int) ( $_GET['order'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- проверява се по-долу.
		check_admin_referer( self::SINGLE . '_' . $order_id );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'Нямате права.', 'kanelov-shipping' ) );
		}
		$order = wc_get_order( $order_id );
		$ok    = 0;
		$fail  = [];
		if ( ! $order ) {
			$fail[] = __( 'Поръчката не е намерена.', 'kanelov-shipping' );
		} elseif ( OrderMeta::get_delivery( $order )->is_empty() || ! Plugin::instance()->carriers()->get( OrderMeta::get_delivery( $order )->carrier ) ) {
			$fail[] = sprintf( '#%s: %s', $order->get_order_number(), __( 'не е с доставка Еконт или Box Now', 'kanelov-shipping' ) );
		} else {
			$result = Plugin::instance()->carriers()->get( OrderMeta::get_delivery( $order )->carrier )->create_label( $order );
			if ( $result->success ) {
				$ok = 1;
			} else {
				$fail[] = sprintf( '#%s: %s', $order->get_order_number(), implode( '; ', $result->errors ) );
			}
		}
		set_transient( 'ks_bulk_notice_' . get_current_user_id(), [ 'ok' => $ok, 'fail' => $fail ], 120 );
		$back = wp_get_referer() ?: admin_url( 'admin.php?page=wc-orders' );
		wp_safe_redirect( $back );
		exit;
	}

	public function bulk_notice(): void {
		$key    = 'ks_bulk_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( sprintf( __( 'Създадени %d товарителници.', 'kanelov-shipping' ), (int) $notice['ok'] ) ) );
		if ( ! empty( $notice['fail'] ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Неуспешни:', 'kanelov-shipping' ) . '</p><ul>';
			foreach ( $notice['fail'] as $line ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
			echo '</ul></div>';
		}
	}
}
