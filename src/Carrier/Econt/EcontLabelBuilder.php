<?php
namespace Kanelov\Shipping\Carrier\Econt;

use Kanelov\Shipping\Carrier\DeliveryData;
use Kanelov\Shipping\Support\Text;

/**
 * Построява тялото на заявката към LabelService.createLabel от вече събрани данни.
 * Чист клас без WordPress зависимости, покрит с unit тестове.
 *
 * Вход (масив):
 *  sender:   client (масив от профила), agent_name, agent_phone, office_code | address (масив от профила)
 *  receiver: name, phone, email
 *  delivery: DeliveryData
 *  city:     id, name, post_code (от номенклатурата; нужно за адрес)
 *  items:    [ [name, qty, weight (кг за брой или null), price] ]
 *  order_number, order_total, currency, is_cod
 *  options:  weight, pack_count, description, shipment_type, declared_value, sms_notification,
 *            invoice_before_pay_cd, cd_pay_options_template, sender_payment_method,
 *            receiver_pays_shipping, receiver_amount, invoice_num, packing_list (bool),
 *            pay_after ('' | accept | test), holiday_delivery_day (workday | halfday),
 *            instructions ([ [id, type], ... ]), dimensions ([Д, Ш, В] в см)
 *  defaults: default_weight, min_weight, description_mode, description_max_length
 */
final class EcontLabelBuilder {

	public function build( array $in ): array {
		$delivery = $in['delivery'];
		if ( ! $delivery instanceof DeliveryData ) {
			throw new \InvalidArgumentException( 'delivery must be DeliveryData' );
		}
		$opt = (array) ( $in['options'] ?? [] );
		$def = (array) ( $in['defaults'] ?? [] );

		$label = [];

		// Подател.
		$sender          = (array) ( $in['sender'] ?? [] );
		$label['senderClient'] = (array) ( $sender['client'] ?? [] );
		$label['senderAgent']  = [
			'name'   => (string) ( $sender['agent_name'] ?? ( $label['senderClient']['name'] ?? '' ) ),
			'phones' => array_values( array_filter( [ (string) ( $sender['agent_phone'] ?? '' ) ] ) ),
		];
		if ( ! empty( $sender['office_code'] ) ) {
			$label['senderOfficeCode'] = (string) $sender['office_code'];
		} elseif ( ! empty( $sender['address'] ) ) {
			$label['senderAddress'] = (array) $sender['address'];
		}

		// Получател.
		$receiver = (array) ( $in['receiver'] ?? [] );
		$client   = [
			'name'   => (string) ( $receiver['name'] ?? '' ),
			'phones' => array_values( array_filter( [ self::normalize_phone( (string) ( $receiver['phone'] ?? '' ) ) ] ) ),
		];
		if ( ! empty( $receiver['email'] ) ) {
			$client['email'] = (string) $receiver['email'];
		}
		$label['receiverClient'] = $client;
		$label['receiverAgent']  = $client;

		if ( $delivery->is_to_office() ) {
			$label['receiverOfficeCode'] = $delivery->office_code;
		} else {
			$city = (array) ( $in['city'] ?? [] );
			$addr = [
				'city' => [
					'id'       => (int) ( $city['id'] ?? $delivery->city_id ),
					'country'  => [ 'code3' => 'BGR' ],
					'name'     => (string) ( $city['name'] ?? $delivery->city_name ),
					'postCode' => (string) ( $city['post_code'] ?? $delivery->post_code ),
				],
			];
			if ( $delivery->street !== '' ) {
				$addr['street'] = $delivery->street;
			}
			if ( $delivery->street_num !== '' ) {
				$addr['num'] = $delivery->street_num;
			}
			if ( $delivery->quarter !== '' ) {
				$addr['quarter'] = $delivery->quarter;
			}
			$other = self::compose_other( $delivery );
			if ( $other !== '' ) {
				$addr['other'] = $other;
			}
			$label['receiverAddress'] = $addr;
		}

		// Пратка.
		$items  = (array) ( $in['items'] ?? [] );
		$weight = isset( $opt['weight'] ) && is_numeric( $opt['weight'] ) && (float) $opt['weight'] > 0
			? (float) $opt['weight']
			: self::total_weight( $items, (float) ( $def['default_weight'] ?? 0.5 ) );
		$weight = max( (float) ( $def['min_weight'] ?? 0.1 ), $weight );

		$label['packCount']    = max( 1, (int) ( $opt['pack_count'] ?? 1 ) );
		$label['shipmentType'] = (string) ( $opt['shipment_type'] ?? 'pack' );
		$label['weight']       = round( $weight, 3 );
		$dims = array_values( array_map( 'floatval', (array) ( $opt['dimensions'] ?? [] ) ) );
		if ( count( $dims ) === 3 && min( $dims ) > 0 ) {
			$label['shipmentDimensionsL'] = round( $dims[0], 1 );
			$label['shipmentDimensionsW'] = round( $dims[1], 1 );
			$label['shipmentDimensionsH'] = round( $dims[2], 1 );
		}
		$label['shipmentDescription'] = self::description(
			$items,
			(string) ( $in['order_number'] ?? '' ),
			(string) ( $opt['description'] ?? '' ),
			(string) ( $def['description_mode'] ?? 'both' ),
			(int) ( $def['description_max_length'] ?? 100 )
		);
		if ( ! empty( $in['order_number'] ) ) {
			$label['orderNumber'] = (string) $in['order_number'];
		}

		// Кой плаща доставката. Получателят плаща на куриера само ако има конкретна сума > 0;
		// метод без сума означава за Еконт „получателят плаща цялата услуга“.
		$shipping_part = ! empty( $opt['receiver_pays_shipping'] ) && isset( $opt['receiver_amount'] ) && is_numeric( $opt['receiver_amount'] )
			? round( (float) $opt['receiver_amount'], 2 )
			: 0.0;
		// Само при наложен платеж: поръчка, платена предварително (карта, банков превод), вече включва доставката
		// и куриерът не събира нищо от получателя.
		$receiver_amount = ! empty( $in['is_cod'] ) ? $shipping_part : 0.0;

		// Услуги.
		$services = [];
		$currency = (string) ( $in['currency'] ?? 'EUR' );
		if ( ! empty( $in['is_cod'] ) ) {
			// Ако доставката се събира отделно от куриера, тя не влиза и в наложения платеж.
			$services['cdType']     = 'get';
			$services['cdAmount']   = round( max( 0, (float) ( $in['order_total'] ?? 0 ) - $receiver_amount ), 2 );
			$services['cdCurrency'] = $currency;
			if ( ! empty( $opt['cd_pay_options_template'] ) ) {
				$services['cdPayOptionsTemplate'] = (string) $opt['cd_pay_options_template'];
			}
			// Еконт не приема „предай фактура преди плащане на НП“ за Еконтомат (няма куриер, който да я покаже).
			if ( ! empty( $opt['invoice_before_pay_cd'] ) && $delivery->type !== DeliveryData::TYPE_LOCKER ) {
				$services['invoiceBeforePayCD'] = true;
			}
		}
		// Обявена стойност: само стоката (без доставката, която получателят плаща на куриера).
		$declared = ! empty( $opt['declared_value'] ) ? round( (float) $opt['declared_value'] - $shipping_part, 2 ) : 0.0;
		if ( $declared > 0 && $delivery->type !== DeliveryData::TYPE_LOCKER ) {
			$services['declaredValueAmount']   = $declared;
			$services['declaredValueCurrency'] = $currency;
		}
		if ( ! empty( $opt['sms_notification'] ) ) {
			$services['smsNotification'] = true;
		}
		if ( ! empty( $opt['invoice_num'] ) ) {
			$services['invoiceNum'] = (string) $opt['invoice_num'];
		}
		if ( $services ) {
			$label['services'] = $services;
		}

		// Кой плаща доставката.
		$label['paymentSenderMethod'] = in_array( $opt['sender_payment_method'] ?? '', [ 'cash', 'credit', 'bonus', 'voucher' ], true )
			? $opt['sender_payment_method']
			: 'cash';
		if ( $receiver_amount > 0 ) {
			$label['paymentReceiverMethod'] = 'cash';
			$label['paymentReceiverAmount'] = $receiver_amount;
		}

		// Опис на стоките (Еконт го иска заедно с или вместо номер на фактура при споразумение за НП).
		// При наложен платеж сумата по описа трябва да е равна на наложения платеж, иначе Еконт отказва.
		if ( ! empty( $opt['packing_list'] ) && $items ) {
			$list = self::packing_list( $items, (float) ( $def['default_weight'] ?? 0.5 ) );
			// Отстъпка като отделен ред в поръчката (количествена отстъпка): намалява цените на стоките, не доставката.
			$discount = round( (float) ( $in['discount'] ?? 0 ), 2 );
			if ( $discount > 0 ) {
				$goods = 0.0;
				foreach ( $list as $row ) {
					$goods += (float) $row['price'] * (int) $row['count'];
				}
				$list = self::balance_packing_list( $list, max( 0.0, $goods - $discount ) );
			}
			if ( isset( $services['cdAmount'] ) ) {
				$list = self::balance_packing_list( $list, (float) $services['cdAmount'], (string) ( $opt['shipping_row_label'] ?? 'Доставка' ) );
			}
			// Еконт отказва ред с цена 0 (подарък, безплатен артикул от промоция): такива редове не влизат в описа.
			$list = self::drop_free_rows( $list );
			if ( $list ) {
				$label['packingListType'] = 'digital';
				$label['packingList']     = $list;
			}
		}

		// Преглед или тест на стоката преди плащане.
		if ( ( $opt['pay_after'] ?? '' ) === 'accept' ) {
			$label['payAfterAccept'] = true;
		} elseif ( ( $opt['pay_after'] ?? '' ) === 'test' ) {
			$label['payAfterTest'] = true;
		}

		// Ако доставката се пада в почивен ден: workday = първи работен ден, halfday = събота.
		$label['holidayDeliveryDay'] = ( $opt['holiday_delivery_day'] ?? '' ) === 'halfday' ? 'halfday' : 'workday';

		// Кой плаща куриерската услуга и връщането, ако получателят откаже пратката (по подразбиране получателят).
		$reject                               = ( $opt['reject_pay_side'] ?? 'receiver' ) === 'sender' ? 'sender' : 'receiver';
		$label['rejectOriginalParcelPaySide'] = $reject;
		$label['rejectReturnParcelPaySide']   = $reject;

		// Инструкции от профила (връщане, вземане, предаване).
		$instructions = [];
		foreach ( (array) ( $opt['instructions'] ?? [] ) as $i ) {
			if ( ! empty( $i['id'] ) && in_array( $i['type'] ?? '', [ 'return', 'take', 'give' ], true ) ) {
				$instructions[] = [ 'id' => (int) $i['id'], 'type' => (string) $i['type'] ];
			}
		}
		if ( $instructions ) {
			$label['instructions'] = $instructions;
		}

		return $label;
	}

	/**
	 * Изравнява описа с наложения платеж: положителна разлика (доставка, такси, закръгления) става отделен ред,
	 * а отрицателна (отстъпка на ниво поръчка, напр. „-15% при 8 броя“ като отделен ред в поръчката) се разпределя
	 * пропорционално върху всички редове. Сметката е в стотинки, за да излезе сборът точно.
	 */
	public static function balance_packing_list( array $list, float $cd_amount, string $label = 'Доставка' ): array {
		$cents  = static fn( float $v ): int => (int) round( $v * 100 );
		$totals = array_map( static fn( array $row ): int => $cents( (float) $row['price'] ) * max( 1, (int) $row['count'] ), $list );
		$sum    = array_sum( $totals );
		$target = $cents( $cd_amount );
		if ( $target === $sum ) {
			return $list;
		}
		if ( $target > $sum ) {
			$list[] = [ 'inventoryNum' => (string) ( count( $list ) + 1 ), 'description' => $label, 'weight' => 0, 'count' => 1, 'price' => ( $target - $sum ) / 100.0 ];
			return $list;
		}
		if ( $target <= 0 ) {
			return []; // нищо за събиране (отстъпка 100%): описът отпада
		}
		if ( $sum <= 0 ) {
			return $list;
		}
		// Всеки ред поема своя дял от отстъпката; останалите стотинки от закръглението отиват по една към първите редове.
		$scaled = array_map( static fn( int $t ): int => intdiv( $t * $target, $sum ), $totals );
		$left   = $target - array_sum( $scaled );
		foreach ( $scaled as $i => $t ) {
			if ( $left <= 0 ) {
				break;
			}
			if ( $totals[ $i ] > 0 ) {
				$scaled[ $i ]++;
				$left--;
			}
		}
		// Ред с няколко бройки: ако сумата не се дели точно, една бройка поема остатъка в стотинки.
		$out = [];
		foreach ( $list as $i => $row ) {
			$count = max( 1, (int) $row['count'] );
			$unit  = intdiv( $scaled[ $i ], $count );
			$rest  = $scaled[ $i ] - $unit * $count;
			if ( $rest === 0 ) {
				$out[] = array_merge( $row, [ 'price' => $unit / 100.0 ] );
				continue;
			}
			$weight = (float) $row['weight'];
			$out[]  = array_merge( $row, [ 'count' => $count - 1, 'weight' => round( $weight * ( $count - 1 ) / $count, 3 ), 'price' => $unit / 100.0 ] );
			$out[]  = array_merge( $row, [ 'count' => 1, 'weight' => round( $weight / $count, 3 ), 'price' => ( $unit + $rest ) / 100.0 ] );
		}
		foreach ( $out as $i => $row ) {
			$out[ $i ]['inventoryNum'] = (string) ( $i + 1 );
		}
		return $out;
	}

	/** Маха редовете с цена 0 и номерира останалите наново. Сборът на описа не се променя. */
	public static function drop_free_rows( array $list ): array {
		$out = [];
		foreach ( $list as $row ) {
			if ( (float) $row['price'] > 0 ) {
				$row['inventoryNum'] = (string) ( count( $out ) + 1 );
				$out[]               = $row;
			}
		}
		return $out;
	}

	/** Опис за Еконт: по ред за всеки артикул, цена за брой. */
	public static function packing_list( array $items, float $default_weight ): array {
		$list = [];
		foreach ( array_values( $items ) as $i => $item ) {
			$qty    = max( 1, (int) ( $item['qty'] ?? 1 ) );
			$w      = $item['weight'] ?? null;
			$list[] = [
				'inventoryNum' => (string) ( $i + 1 ),
				'description'  => Text::truncate_words( Text::clean_for_label( (string) ( $item['name'] ?? '' ) ) ?: 'Стока', 100 ),
				'weight'       => round( ( is_numeric( $w ) && (float) $w > 0 ? (float) $w : $default_weight ) * $qty, 3 ),
				'count'        => $qty,
				'price'        => round( (float) ( $item['price'] ?? 0 ) / $qty, 2 ),
			];
		}
		return $list;
	}

	public static function total_weight( array $items, float $default_weight ): float {
		$total = 0.0;
		foreach ( $items as $item ) {
			$qty = max( 1, (int) ( $item['qty'] ?? 1 ) );
			$w   = $item['weight'] ?? null;
			$w   = ( is_numeric( $w ) && (float) $w > 0 ) ? (float) $w : $default_weight;
			$total += $w * $qty;
		}
		return $total;
	}

	public static function description( array $items, string $order_number, string $override, string $mode, int $max ): string {
		if ( trim( $override ) !== '' ) {
			return Text::truncate_words( Text::clean_for_label( $override ), $max );
		}
		$names = [];
		foreach ( $items as $item ) {
			$name = Text::clean_for_label( (string) ( $item['name'] ?? '' ) );
			if ( $name === '' ) {
				continue;
			}
			$qty     = (int) ( $item['qty'] ?? 1 );
			$names[] = $qty > 1 ? "{$name} x{$qty}" : $name;
		}
		$products = implode( ', ', $names );
		$prefix   = $order_number !== '' ? '#' . $order_number : '';
		$text     = match ( $mode ) {
			'order_number' => $prefix !== '' ? $prefix : $products,
			'products'     => $products !== '' ? $products : $prefix,
			default        => trim( $prefix . ' ' . $products ),
		};
		if ( $text === '' ) {
			$text = 'Стоки';
		}
		return Text::truncate_words( $text, $max );
	}

	public static function compose_other( DeliveryData $d ): string {
		$parts = [];
		if ( $d->block !== '' ) {
			$parts[] = 'бл. ' . $d->block;
		}
		if ( $d->entrance !== '' ) {
			$parts[] = 'вх. ' . $d->entrance;
		}
		if ( $d->floor !== '' ) {
			$parts[] = 'ет. ' . $d->floor;
		}
		if ( $d->apartment !== '' ) {
			$parts[] = 'ап. ' . $d->apartment;
		}
		if ( $d->note !== '' ) {
			$parts[] = $d->note;
		}
		return implode( ', ', $parts );
	}

	public static function normalize_phone( string $phone ): string {
		$phone = preg_replace( '/[^\d+]/', '', $phone ) ?? '';
		if ( str_starts_with( $phone, '00' ) ) {
			$phone = '+' . substr( $phone, 2 );
		}
		if ( str_starts_with( $phone, '+359' ) ) {
			$phone = '0' . substr( $phone, 4 );
		}
		return $phone;
	}
}
