<?php
namespace Kanelov\Shipping\Carrier\Econt;

use Kanelov\Shipping\Carrier\CarrierInterface;
use Kanelov\Shipping\Carrier\DeliveryData;
use Kanelov\Shipping\Carrier\LabelResult;
use Kanelov\Shipping\Carrier\TrackingResult;
use Kanelov\Shipping\Order\OrderMeta;
use Kanelov\Shipping\Support\Log;

defined( 'ABSPATH' ) || exit;

final class EcontCarrier implements CarrierInterface {

	const ID = 'econt';

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'Еконт';
	}

	public function method_id(): string {
		return EcontShippingMethod::ID;
	}

	public function supported_types(): array {
		return [ DeliveryData::TYPE_OFFICE, DeliveryData::TYPE_LOCKER, DeliveryData::TYPE_DOOR ];
	}

	public function delivery_time(): string {
		return $this->settings()->delivery_time();
	}

	public function delivery_note(): string {
		return $this->settings()->delivery_note();
	}

	public function tracking_link( string $number ): string {
		return self::tracking_url( $number );
	}

	public function label_url( \WC_Order $order ): string {
		return (string) ( OrderMeta::get_shipment( $order )['pdf_url'] ?? '' );
	}

	public function label_pdf( \WC_Order $order ): string {
		$url = $this->label_url( $order );
		if ( $url === '' ) {
			throw new \RuntimeException( __( 'Товарителницата няма PDF от Еконт.', 'kanelov-shipping' ) );
		}
		$response = wp_remote_get( $url, [ 'timeout' => 30, 'sslverify' => true ] );
		if ( is_wp_error( $response ) ) {
			throw new \RuntimeException( $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( $code !== 200 || ! str_starts_with( $body, '%PDF' ) ) {
			Log::error( 'Econt label PDF download failed', [ 'order' => $order->get_id(), 'code' => $code ] );
			throw new \RuntimeException( sprintf( __( 'Еконт не върна PDF (HTTP %d).', 'kanelov-shipping' ), $code ) );
		}
		return $body;
	}

	private function settings(): EcontSettings {
		return new EcontSettings();
	}

	public function test_connection(): array {
		try {
			( new EcontProfile( $this->settings() ) )->refresh();
			return [];
		} catch ( EcontApiException $e ) {
			return $e->messages();
		}
	}

	public function validate_delivery( DeliveryData $d ): array {
		$errors = [];
		if ( $d->type === '' ) {
			return [ __( 'Изберете вид доставка с Еконт.', 'kanelov-shipping' ) ];
		}
		// Свободно написан адрес (населеното място го няма в Еконт): само до адрес и ако магазинът го позволява.
		if ( $d->manual_address !== '' ) {
			if ( ! $this->settings()->allow_manual_address() || $d->type !== DeliveryData::TYPE_DOOR ) {
				return [ __( 'Изберете населено място от списъка.', 'kanelov-shipping' ) ];
			}
			if ( mb_strlen( trim( $d->city_name ) ) < 2 ) {
				$errors[] = __( 'Напишете населеното място.', 'kanelov-shipping' );
			}
			if ( mb_strlen( trim( $d->manual_address ) ) < 3 ) {
				$errors[] = __( 'Напишете адреса: улица и номер, хотел или ориентир.', 'kanelov-shipping' );
			}
			return $errors;
		}
		if ( $d->city_id <= 0 ) {
			$errors[] = __( 'Изберете населено място.', 'kanelov-shipping' );
		}
		$nomenclature = new EcontNomenclature();
		if ( $d->is_to_office() ) {
			if ( $d->office_code === '' ) {
				$errors[] = $d->type === DeliveryData::TYPE_LOCKER
					? __( 'Изберете Еконтомат.', 'kanelov-shipping' )
					: __( 'Изберете офис на Еконт.', 'kanelov-shipping' );
			} else {
				$office = $nomenclature->get_office( $d->office_code );
				if ( ! $office ) {
					$errors[] = __( 'Избраният офис не е намерен. Изберете отново.', 'kanelov-shipping' );
				} elseif ( $office['is_aps'] !== ( $d->type === DeliveryData::TYPE_LOCKER ) ) {
					$errors[] = $d->type === DeliveryData::TYPE_LOCKER
						? __( 'Избраното място не е Еконтомат. Изберете Еконтомат.', 'kanelov-shipping' )
						: __( 'Избраното място е Еконтомат, а доставката е до офис. Изберете офис.', 'kanelov-shipping' );
				}
			}
		} else {
			if ( $d->street === '' && $d->quarter === '' ) {
				$errors[] = __( 'Въведете улица или квартал.', 'kanelov-shipping' );
			}
			// В курорт (напр. к.к.Пампорово) клиентът често не знае номер: поръчката става „за уточнение“.
			$resort_ok = EcontResorts::is_resort_street( $d->street ) && $this->settings()->allow_manual_address() && $d->note !== '';
			if ( $d->street !== '' && $d->street_num === '' && $d->block === '' && ! $resort_ok ) {
				$errors[] = EcontResorts::is_resort_street( $d->street )
					? __( 'Въведете номер на улицата, или напишете името на хотела в „Бележка за куриера“.', 'kanelov-shipping' )
					: __( 'Въведете номер на улицата или блок.', 'kanelov-shipping' );
			}
		}
		return $errors;
	}

	public function format_delivery( DeliveryData $d ): string {
		if ( $d->is_empty() ) {
			return '';
		}
		if ( $d->manual_address !== '' ) {
			return sprintf( __( '%1$s, %2$s (адресът ще бъде уточнен)', 'kanelov-shipping' ), $d->city_name, $d->manual_address );
		}
		if ( $d->is_to_office() ) {
			$prefix = $d->type === DeliveryData::TYPE_LOCKER ? 'Еконтомат' : 'Офис Еконт';
			$office = ( new EcontNomenclature() )->get_office( $d->office_code );
			$name   = $office ? $office['label'] : $d->office_name;
			return trim( "{$prefix}: {$name} [{$d->office_code}]" );
		}
		$parts = array_filter( [
			$d->quarter !== '' ? 'кв. ' . $d->quarter : '',
			$d->street !== '' ? self::street_prefix( $d->street ) . $d->street . ( $d->street_num !== '' ? ' ' . $d->street_num : '' ) : '',
			EcontLabelBuilder::compose_other( $d ),
		] );
		return trim( $d->city_name . ( $d->post_code ? ' ' . $d->post_code : '' ) . ', ' . implode( ', ', $parts ), ', ' );
	}

	/** Защо адресът е за уточнение, с указание какво да се направи. */
	public static function review_message( DeliveryData $d ): string {
		return $d->manual_address !== ''
			? sprintf( __( 'Адресът е написан свободно от клиента и трябва да се уточни: „%1$s, %2$s“. Изберете населено място и улица от Еконт в „Доставка (редактирай)“ и запазете.', 'kanelov-shipping' ), $d->city_name, $d->manual_address )
			: sprintf( __( 'Адресът е без номер на улица (%1$s). Попълнете номера в „Доставка (редактирай)“ и запазете.', 'kanelov-shipping' ), $d->street . ( $d->note !== '' ? ', ' . $d->note : '' ) );
	}

	/** „ул.“ се добавя само ако улицата вече не започва с тип (бул., пл., ж.к. …). */
	private static function street_prefix( string $street ): string {
		return preg_match( '/^(ул|бул|пл|ж\.к|кв|алея|шосе|път|м-ст|местност)\.?\s/ui', $street ) ? '' : 'ул. ';
	}

	/**
	 * Размери на пратката в см от продуктите: най-голямата дължина и ширина, височините се събират (наредени един върху друг).
	 * Ако нито един продукт няма размери, се ползват тези от настройките; иначе null (без размери).
	 */
	public static function order_dimensions( \WC_Order $order, EcontSettings $settings ): ?array {
		$l = 0.0;
		$w = 0.0;
		$h = 0.0;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$p = $item->get_product();
			if ( ! $p || $p->is_virtual() || ! $p->has_dimensions() ) {
				continue;
			}
			$pl = (float) wc_get_dimension( (float) $p->get_length(), 'cm' );
			$pw = (float) wc_get_dimension( (float) $p->get_width(), 'cm' );
			$ph = (float) wc_get_dimension( (float) $p->get_height(), 'cm' );
			if ( $pl <= 0 || $pw <= 0 || $ph <= 0 ) {
				continue;
			}
			$l  = max( $l, $pl );
			$w  = max( $w, $pw );
			$h += $ph * max( 1, (int) $item->get_quantity() );
		}
		if ( $l > 0 && $w > 0 && $h > 0 ) {
			return [ round( $l, 1 ), round( $w, 1 ), round( $h, 1 ) ];
		}
		return $settings->default_dimensions();
	}

	/** Номер на фактура за Еконт: „номер/дд.мм.гггг“ (Еконт изисква дата след номера). */
	public static function invoice_num( \WC_Order $order, string $num = '' ): string {
		$num = trim( $num ) ?: (string) $order->get_order_number();
		if ( preg_match( '~[/ ]\d{1,2}\.\d{1,2}\.\d{2,4}$~', $num ) ) {
			return $num;
		}
		$date = $order->get_date_created() ?: $order->get_date_modified();
		return $num . '/' . ( $date ? $date->date_i18n( 'd.m.Y' ) : wp_date( 'd.m.Y' ) );
	}

	/** Събира всичко нужно за EcontLabelBuilder от поръчката и настройките. */
	public function build_label( \WC_Order $order, array $options = [] ): array {
		$settings = $this->settings();
		$profile  = new EcontProfile( $settings );
		$delivery = OrderMeta::get_delivery( $order );

		if ( $delivery->is_empty() ) {
			throw new EcontApiException( [ __( 'Поръчката няма избрана доставка с Еконт. Редактирайте данните за доставка.', 'kanelov-shipping' ) ], 'NoDelivery' );
		}
		// Адрес за уточнение: Еконт не се вика, докато магазинът не избере населено място и улица (и номер).
		if ( $delivery->needs_review() ) {
			throw new EcontApiException( [ self::review_message( $delivery ) ], 'NeedsReview' );
		}
		if ( ! $profile->client() ) {
			throw new EcontApiException( [ __( 'Профилът на подателя не е зареден. Отворете настройките на Еконт и натиснете „Обнови профила“.', 'kanelov-shipping' ) ], 'NoProfile' );
		}

		$sender = [
			'client'      => $profile->client(),
			'agent_name'  => $settings->sender_name() ?: ( $profile->client()['name'] ?? '' ),
			'agent_phone' => $settings->sender_phone() ?: ( $profile->client()['phones'][0] ?? '' ),
		];
		if ( ( $options['send_from'] ?? $settings->send_from() ) === 'office' ) {
			$sender['office_code'] = (string) ( $options['sender_office_code'] ?? $settings->sender_office_code() );
		} else {
			$sender['address'] = $profile->address( (int) ( $options['sender_address'] ?? $settings->sender_address_index() ) );
		}

		$items = [];
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( $product && $product->is_virtual() ) {
				continue;
			}
			$weight  = $product && $product->get_weight() !== '' ? wc_get_weight( (float) $product->get_weight(), 'kg' ) : null;
			$items[] = [
				'name'   => $item->get_name(),
				'qty'    => $item->get_quantity(),
				'weight' => $weight,
				'price'  => (float) $item->get_total() + (float) $item->get_total_tax(),
			];
		}

		$is_cod = $order->get_payment_method() === 'cod';

		// Отстъпки, добавени като отрицателна такса (напр. количествена отстъпка от друг плъгин): за описа на стоките.
		$discount = 0.0;
		foreach ( $order->get_fees() as $fee ) {
			$amount = (float) $fee->get_total() + (float) $fee->get_total_tax();
			if ( $amount < 0 ) {
				$discount -= $amount;
			}
		}

		$input = [
			'sender'       => $sender,
			'receiver'     => [
				'name'  => trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ) ?: $order->get_formatted_billing_full_name(),
				'phone' => $order->get_shipping_phone() ?: $order->get_billing_phone(),
				'email' => $order->get_billing_email(),
			],
			'delivery'     => $delivery,
			'city'         => ( new EcontNomenclature() )->get_city( $delivery->city_id ) ?? [],
			'items'        => $items,
			'order_number' => $order->get_order_number(),
			'order_total'  => (float) $order->get_total(),
			'discount'     => $discount,
			'currency'     => $order->get_currency(),
			'is_cod'       => $is_cod,
			'options'      => array_merge( [
				'sms_notification'        => $settings->sms_notification(),
				'cd_pay_options_template' => $settings->cd_pay_options_template(),
				'invoice_before_pay_cd'   => $settings->invoice_before_pay_cd(),
				'sender_payment_method'   => $settings->sender_payment_method(),
				'receiver_pays_shipping'  => $settings->receiver_pays_shipping(),
				'receiver_amount'         => (float) $order->get_shipping_total() + (float) $order->get_shipping_tax(),
				'shipment_type'           => $settings->shipment_type(),
				'declared_value'          => $settings->declared_value_for( (float) $order->get_total() ),
				'dimensions'              => self::order_dimensions( $order, $settings ),
				'invoice_num'             => $settings->invoice_num_from_order() ? self::invoice_num( $order ) : '',
				'packing_list'            => $settings->packing_list(),
				'pay_after'               => $settings->pay_after(),
				'holiday_delivery_day'    => $delivery->delivery_day ?: $settings->holiday_delivery_day(),
				'reject_pay_side'         => $settings->reject_pay_side(),
				'instructions'            => $profile->instructions_for( $settings->instruction_ids() ),
			], $options ),
			'defaults'     => [
				'default_weight'         => $settings->default_weight(),
				'min_weight'             => $settings->min_weight(),
				'description_mode'       => $settings->description_mode(),
				'description_max_length' => $settings->description_max_length(),
			],
		];

		$label = ( new EcontLabelBuilder() )->build( $input );

		/** Позволява корекция на заявката преди изпращане към Еконт. */
		return apply_filters( 'kanelov_shipping/econt/label', $label, $order, $options );
	}

	private function label_request( \WC_Order $order, array $options, string $mode ): LabelResult {
		try {
			$label    = $this->build_label( $order, $options );
			$response = $this->settings()->api()->label( $label, $mode );
		} catch ( EcontApiException $e ) {
			return LabelResult::failure( $e->messages() );
		}
		$r = LabelResult::ok( $response );
		$l = (array) ( $response['label'] ?? [] );
		$r->shipment_number = (string) ( $l['shipmentNumber'] ?? '' );
		$r->pdf_url         = preg_replace( '~^http://~i', 'https://', (string) ( $l['pdfURL'] ?? '' ) );
		$r->total_price     = isset( $l['totalPrice'] ) ? (float) $l['totalPrice'] : null;
		$r->sender_due      = isset( $l['senderDueAmount'] ) ? (float) $l['senderDueAmount'] : null;
		$r->receiver_due    = isset( $l['receiverDueAmount'] ) ? (float) $l['receiverDueAmount'] : null;
		$r->currency        = (string) ( $l['currency'] ?? '' );
		return $r;
	}

	public function calculate( \WC_Order $order, array $options = [] ): LabelResult {
		return $this->label_request( $order, $options, 'calculate' );
	}

	public function create_label( \WC_Order $order, array $options = [] ): LabelResult {
		$existing = OrderMeta::get_shipment( $order );
		if ( ! empty( $existing['number'] ) ) {
			return LabelResult::failure( [ sprintf( __( 'Поръчката вече има товарителница %s. Изтрийте я, преди да създадете нова.', 'kanelov-shipping' ), $existing['number'] ) ] );
		}
		$result = $this->label_request( $order, $options, 'create' );
		if ( ! $result->success || $result->shipment_number === '' ) {
			if ( $result->success ) {
				$result = LabelResult::failure( [ __( 'Еконт не върна номер на товарителница.', 'kanelov-shipping' ) ], $result->raw );
			}
			return $result;
		}
		$label = (array) ( $result->raw['label'] ?? [] );
		OrderMeta::set_shipment( $order, [
			'carrier'      => self::ID,
			'number'       => $result->shipment_number,
			'pdf_url'      => $result->pdf_url,
			'created_at'   => time(),
			'total_price'  => $result->total_price,
			'sender_due'   => $result->sender_due,
			'receiver_due' => $result->receiver_due,
			'currency'     => $result->currency,
			'cd_amount'    => isset( $label['services']['cdAmount'] ) ? (float) $label['services']['cdAmount'] : null,
			'weight'       => isset( $label['weight'] ) ? (float) $label['weight'] : null,
			'env'          => $this->settings()->is_live() ? 'live' : 'demo',
			'status'       => '',
			'status_time'  => 0,
		] );
		$order->add_order_note( sprintf( __( 'Еконт: създадена товарителница %1$s (цена %2$s %3$s).', 'kanelov-shipping' ), $result->shipment_number, $result->total_price !== null ? number_format( $result->total_price, 2 ) : '-', $result->currency ) );
		$order->save();
		Log::info( 'Econt label created', [ 'order' => $order->get_id(), 'number' => $result->shipment_number ] );
		do_action( 'kanelov_shipping/label_created', $order, $result, self::ID );
		return $result;
	}

	public function delete_label( \WC_Order $order ): LabelResult {
		$shipment = OrderMeta::get_shipment( $order );
		$number   = (string) ( $shipment['number'] ?? '' );
		if ( $number === '' ) {
			return LabelResult::failure( [ __( 'Поръчката няма товарителница.', 'kanelov-shipping' ) ] );
		}
		try {
			$response = $this->settings()->api()->delete_labels( [ $number ] );
		} catch ( EcontApiException $e ) {
			return LabelResult::failure( $e->messages() );
		}
		// Еконт връща грешка на ниво отделна пратка, ако не може да бъде изтрита (напр. вече е приета).
		foreach ( (array) ( $response['results'] ?? [] ) as $res ) {
			if ( ! empty( $res['error'] ) ) {
				$messages = EcontApi::collect_messages( (array) $res['error'] ) ?: [ __( 'Еконт отказа изтриването.', 'kanelov-shipping' ) ];
				// „Пратка N не е открита“: вече е изтрита в ee.econt.com. Записът на сайта е излишен и го махаме.
				if ( self::is_not_found( $messages ) ) {
					$this->forget_label( $order, __( 'вече не съществува в Еконт (изтрита през ee.econt.com)', 'kanelov-shipping' ) );
					$r = LabelResult::ok( $response );
					$r->shipment_number = $number;
					$r->message         = sprintf( __( 'Товарителница %s вече не съществува в Еконт. Записът е премахнат от сайта.', 'kanelov-shipping' ), $number );
					return $r;
				}
				return LabelResult::failure( $messages, $response );
			}
		}
		OrderMeta::clear_shipment( $order );
		$order->add_order_note( sprintf( __( 'Еконт: товарителница %s е изтрита.', 'kanelov-shipping' ), $number ) );
		$order->save();
		Log::info( 'Econt label deleted', [ 'order' => $order->get_id(), 'number' => $number ] );
		$r = LabelResult::ok( $response );
		$r->shipment_number = $number;
		return $r;
	}

	/** Премахва записа за товарителницата само от сайта (без заявка към Еконт). За пратки, изтрити през ee.econt.com. */
	public function forget_label( \WC_Order $order, string $reason = '' ): LabelResult {
		$shipment = OrderMeta::get_shipment( $order );
		$number   = (string) ( $shipment['number'] ?? '' );
		if ( $number === '' ) {
			return LabelResult::failure( [ __( 'Поръчката няма товарителница.', 'kanelov-shipping' ) ] );
		}
		OrderMeta::clear_shipment( $order );
		$order->add_order_note( sprintf( __( 'Еконт: записът за товарителница %1$s е премахнат от сайта%2$s.', 'kanelov-shipping' ), $number, $reason !== '' ? ', ' . $reason : '' ) );
		$order->save();
		Log::info( 'Econt label forgotten', [ 'order' => $order->get_id(), 'number' => $number, 'reason' => $reason ] );
		$r = LabelResult::ok( [] );
		$r->shipment_number = $number;
		return $r;
	}

	/** Дали съобщенията на Еконт казват, че пратката не съществува. */
	public static function is_not_found( array $messages ): bool {
		foreach ( $messages as $m ) {
			if ( preg_match( '~не е открит|не е намерен|не съществува|not found|does not exist~iu', (string) $m ) ) {
				return true;
			}
		}
		return false;
	}

	public function track( \WC_Order $order ): TrackingResult {
		$t        = new TrackingResult();
		$shipment = OrderMeta::get_shipment( $order );
		$number   = (string) ( $shipment['number'] ?? '' );
		if ( $number === '' ) {
			$t->errors[] = __( 'Поръчката няма товарителница.', 'kanelov-shipping' );
			return $t;
		}
		$t->shipment_number = $number;
		$t->tracking_url    = self::tracking_url( $number );
		try {
			$statuses = $this->settings()->api()->get_shipment_statuses( [ $number ] );
		} catch ( EcontApiException $e ) {
			$t->errors = $e->messages();
			return $t;
		}
		$first = (array) ( $statuses[0] ?? [] );
		if ( ! empty( $first['error'] ) ) {
			$t->errors = EcontApi::collect_messages( (array) $first['error'] );
			if ( self::is_not_found( $t->errors ) ) {
				$t->errors[] = __( 'Пратката е изтрита в Еконт. Използвайте „Премахни записа от сайта“.', 'kanelov-shipping' );
			}
			return $t;
		}
		$status = (array) ( $first['status'] ?? [] );
		$t->success      = true;
		$t->raw          = $status;
		$t->delivered_at = (string) ( $status['deliveryTime'] ?? '' );
		foreach ( (array) ( $status['trackingEvents'] ?? [] ) as $ev ) {
			$t->events[] = [
				'time'  => (string) ( $ev['time'] ?? '' ),
				'event' => (string) ( $ev['destinationType'] ?? '' ) . ' ' . (string) ( $ev['destinationDetails'] ?? '' ),
				'place' => (string) ( $ev['officeName'] ?? ( $ev['cityName'] ?? '' ) ),
			];
		}
		$last      = end( $t->events );
		$t->status = $t->delivered_at !== '' ? __( 'Доставена', 'kanelov-shipping' ) : ( $last ? trim( $last['event'] ) : __( 'Регистрирана', 'kanelov-shipping' ) );

		$shipment['status']      = $t->status;
		$shipment['status_time'] = time();
		OrderMeta::set_shipment( $order, $shipment );
		$order->save();
		return $t;
	}

	public static function tracking_url( string $number ): string {
		return 'https://www.econt.com/services/track-shipment/' . rawurlencode( $number );
	}
}
