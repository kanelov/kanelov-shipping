<?php
use Kanelov\Shipping\Carrier\DeliveryData;
use Kanelov\Shipping\Carrier\Econt\EcontLabelBuilder;
use PHPUnit\Framework\TestCase;

final class EcontLabelBuilderTest extends TestCase {

	private function base_input( array $over = [] ): array {
		return array_replace_recursive( [
			'sender'       => [
				'client'      => [ 'name' => 'Арт Картини ЕООД', 'phones' => [ '0888000000' ] ],
				'agent_name'  => 'Иван Кънев',
				'agent_phone' => '0888000000',
				'office_code' => '4004',
			],
			'receiver'     => [ 'name' => 'Мария Иванова', 'phone' => '+359 887 123 456', 'email' => 'maria@example.com' ],
			'delivery'     => DeliveryData::from_array( [ 'carrier' => 'econt', 'type' => 'office', 'city_id' => 41, 'city_name' => 'Пловдив', 'office_code' => '4000' ] ),
			'items'        => [
				[ 'name' => 'Картина „Море“ 60x90', 'qty' => 1, 'weight' => 1.2, 'price' => 89.0 ],
				[ 'name' => 'Постер', 'qty' => 2, 'weight' => null, 'price' => 20.0 ],
			],
			'order_number' => '1523',
			'order_total'  => 131.5,
			'currency'     => 'EUR',
			'is_cod'       => true,
			'options'      => [
				'sms_notification'        => true,
				'cd_pay_options_template' => 'CD123',
				'sender_payment_method'   => 'credit',
			],
			'defaults'     => [ 'default_weight' => 0.5, 'min_weight' => 0.1, 'description_mode' => 'both', 'description_max_length' => 100 ],
		], $over );
	}

	public function test_office_label_has_office_code_and_cod(): void {
		$label = ( new EcontLabelBuilder() )->build( $this->base_input() );

		$this->assertSame( '4004', $label['senderOfficeCode'] );
		$this->assertArrayNotHasKey( 'senderAddress', $label );
		$this->assertSame( '4000', $label['receiverOfficeCode'] );
		$this->assertArrayNotHasKey( 'receiverAddress', $label );
		$this->assertSame( [ '0887123456' ], $label['receiverClient']['phones'] );
		$this->assertSame( 'maria@example.com', $label['receiverClient']['email'] );
		$this->assertSame( 'get', $label['services']['cdType'] );
		$this->assertSame( 131.5, $label['services']['cdAmount'] );
		$this->assertSame( 'EUR', $label['services']['cdCurrency'] );
		$this->assertSame( 'CD123', $label['services']['cdPayOptionsTemplate'] );
		$this->assertTrue( $label['services']['smsNotification'] );
		$this->assertSame( 'credit', $label['paymentSenderMethod'] );
		$this->assertArrayNotHasKey( 'paymentReceiverMethod', $label );
		$this->assertSame( 'pack', $label['shipmentType'] );
		$this->assertSame( 1, $label['packCount'] );
	}

	public function test_weight_sums_items_and_uses_default_for_missing(): void {
		$label = ( new EcontLabelBuilder() )->build( $this->base_input() );
		// 1.2 + 2 * 0.5
		$this->assertSame( 2.2, $label['weight'] );
	}

	public function test_weight_override_and_min_weight(): void {
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'options' => [ 'weight' => 0.02 ] ] ) );
		$this->assertSame( 0.1, $label['weight'] );

		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'options' => [ 'weight' => 3.456 ] ] ) );
		$this->assertSame( 3.456, $label['weight'] );
	}

	public function test_description_contains_order_number_and_products(): void {
		$label = ( new EcontLabelBuilder() )->build( $this->base_input() );
		$this->assertSame( '#1523 Картина „Море“ 60x90, Постер x2', $label['shipmentDescription'] );
		$this->assertSame( '1523', $label['orderNumber'] );
	}

	public function test_description_is_truncated_on_word_boundary(): void {
		$items = [];
		for ( $i = 1; $i <= 20; $i++ ) {
			$items[] = [ 'name' => "Продукт номер {$i}", 'qty' => 1, 'weight' => 0.2, 'price' => 1 ];
		}
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'items' => $items, 'defaults' => [ 'description_max_length' => 60 ] ] ) );
		$this->assertLessThanOrEqual( 60, mb_strlen( $label['shipmentDescription'] ) );
		$this->assertStringEndsWith( '…', $label['shipmentDescription'] );
		$this->assertStringStartsWith( '#1523 Продукт номер 1', $label['shipmentDescription'] );
	}

	public function test_description_modes(): void {
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'defaults' => [ 'description_mode' => 'order_number' ] ] ) );
		$this->assertSame( '#1523', $label['shipmentDescription'] );
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'defaults' => [ 'description_mode' => 'products' ] ] ) );
		$this->assertSame( 'Картина „Море“ 60x90, Постер x2', $label['shipmentDescription'] );
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'options' => [ 'description' => '<b>Ръчно</b> описание' ] ] ) );
		$this->assertSame( 'Ръчно описание', $label['shipmentDescription'] );
	}

	public function test_door_delivery_builds_receiver_address(): void {
		$delivery = DeliveryData::from_array( [
			'carrier' => 'econt', 'type' => 'door', 'city_id' => 41, 'city_name' => 'Пловдив', 'post_code' => '4000',
			'street' => 'бул. Марица', 'street_num' => '12', 'block' => '5', 'entrance' => 'Б', 'floor' => '3', 'apartment' => '9', 'note' => 'звънец 9',
		] );
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'delivery' => $delivery, 'city' => [ 'id' => 41, 'name' => 'Пловдив', 'post_code' => '4000' ] ] ) );

		$this->assertArrayNotHasKey( 'receiverOfficeCode', $label );
		$addr = $label['receiverAddress'];
		$this->assertSame( 41, $addr['city']['id'] );
		$this->assertSame( 'BGR', $addr['city']['country']['code3'] );
		$this->assertSame( '4000', $addr['city']['postCode'] );
		$this->assertSame( 'бул. Марица', $addr['street'] );
		$this->assertSame( '12', $addr['num'] );
		$this->assertSame( 'бл. 5, вх. Б, ет. 3, ап. 9, звънец 9', $addr['other'] );
	}

	public function test_non_cod_order_has_no_cd_service_and_locker_skips_declared_value(): void {
		$delivery = DeliveryData::from_array( [ 'carrier' => 'econt', 'type' => 'locker', 'city_id' => 41, 'office_code' => '4000-APS' ] );
		$label    = ( new EcontLabelBuilder() )->build( $this->base_input( [
			'is_cod'   => false,
			'delivery' => $delivery,
			'options'  => [ 'declared_value' => 131.5, 'sms_notification' => false ],
		] ) );
		$this->assertArrayNotHasKey( 'cdType', $label['services'] ?? [] );
		$this->assertArrayNotHasKey( 'declaredValueAmount', $label['services'] ?? [] );
		$this->assertSame( '4000-APS', $label['receiverOfficeCode'] );
	}

	public function test_receiver_pays_shipping_moves_shipping_out_of_cod(): void {
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'options' => [ 'receiver_pays_shipping' => true, 'receiver_amount' => 3.5 ] ] ) );
		$this->assertSame( 'cash', $label['paymentReceiverMethod'] );
		$this->assertSame( 3.5, $label['paymentReceiverAmount'] );
		// 131.50 общо, от които 3.50 доставка се събира отделно: НП = 128.00, не 131.50.
		$this->assertSame( 128.0, $label['services']['cdAmount'] );
	}

	public function test_receiver_pays_shipping_keeps_packing_list_and_declared_value_on_goods(): void {
		// Стока 109, доставка 2.50 → НП 109 (описът не получава ред „Доставка“), обявена стойност 109, получателят плаща 2.50.
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'order_total' => 111.5, 'options' => [
			'packing_list'           => true,
			'receiver_pays_shipping' => true,
			'receiver_amount'        => 2.5,
			'declared_value'         => 111.5,
		] ] ) );

		$this->assertSame( 109.0, $label['services']['cdAmount'] );
		$this->assertSame( 109.0, $label['services']['declaredValueAmount'] );
		$this->assertCount( 2, $label['packingList'] );
		$this->assertSame( 2.5, $label['paymentReceiverAmount'] );
		$this->assertSame( 'cash', $label['paymentReceiverMethod'] );
		$this->assertSame( 'credit', $label['paymentSenderMethod'] );
	}

	public function test_prepaid_order_collects_nothing_from_the_receiver(): void {
		// Платена с карта: доставката вече е платена в поръчката, куриерът не я събира втори път.
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [
			'is_cod'  => false,
			'options' => [ 'receiver_pays_shipping' => true, 'receiver_amount' => 2.5, 'declared_value' => 111.5, 'packing_list' => true ],
		] ) );
		$this->assertArrayNotHasKey( 'paymentReceiverMethod', $label );
		$this->assertArrayNotHasKey( 'paymentReceiverAmount', $label );
		$this->assertArrayNotHasKey( 'cdAmount', $label['services'] ?? [] );
		$this->assertArrayNotHasKey( 'cdType', $label['services'] ?? [] );
		// Обявената стойност остава само стоката, както при наложен платеж.
		$this->assertSame( 109.0, $label['services']['declaredValueAmount'] );
		$this->assertContains( $label['paymentSenderMethod'], [ 'cash', 'credit', 'bonus', 'voucher' ] );
	}

	public function test_free_shipping_with_receiver_pays_option_sends_no_receiver_method(): void {
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'options' => [ 'receiver_pays_shipping' => true, 'receiver_amount' => 0 ] ] ) );
		$this->assertArrayNotHasKey( 'paymentReceiverMethod', $label );
		$this->assertArrayNotHasKey( 'paymentReceiverAmount', $label );
		$this->assertSame( 131.5, $label['services']['cdAmount'] );
	}

	public function test_sender_address_used_when_no_office(): void {
		$addr  = [ 'city' => [ 'id' => 41, 'name' => 'Пловдив' ], 'street' => 'ул. Тест', 'num' => '1' ];
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'sender' => [ 'office_code' => '', 'address' => $addr ] ] ) );
		$this->assertArrayNotHasKey( 'senderOfficeCode', $label );
		$this->assertSame( $addr, $label['senderAddress'] );
	}

	public function test_packing_list_invoice_and_services(): void {
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'options' => [
			'packing_list'         => true,
			'invoice_num'          => '1523',
			'pay_after'            => 'accept',
			'holiday_delivery_day' => 'halfday',
			'instructions'         => [ [ 'id' => 704594, 'type' => 'return' ], [ 'id' => 1, 'type' => 'bogus' ], [ 'id' => 0, 'type' => 'take' ] ],
		] ] ) );

		$this->assertSame( 'digital', $label['packingListType'] );
		$this->assertCount( 3, $label['packingList'], 'два артикула + ред за разликата до наложения платеж' );
		$this->assertSame( [ 'inventoryNum' => '1', 'description' => 'Картина „Море“ 60x90', 'weight' => 1.2, 'count' => 1, 'price' => 89.0 ], $label['packingList'][0] );
		$this->assertSame( 2, $label['packingList'][1]['count'] );
		$this->assertSame( 1.0, $label['packingList'][1]['weight'], 'две бройки по тегло по подразбиране 0.5' );
		$this->assertSame( 10.0, $label['packingList'][1]['price'], 'цена за брой' );
		$this->assertSame( '1523', $label['services']['invoiceNum'] );
		$this->assertTrue( $label['payAfterAccept'] );
		$this->assertArrayNotHasKey( 'payAfterTest', $label );
		$this->assertSame( 'halfday', $label['holidayDeliveryDay'] );
		$this->assertSame( [ [ 'id' => 704594, 'type' => 'return' ] ], $label['instructions'], 'невалиден тип и id 0 отпадат' );
	}

	public function test_packing_list_gets_a_delivery_row_so_it_matches_cod(): void {
		// Артикули 89 + 20 (ред от 2 бр.) = 109; наложен платеж 111.50 → ред „Доставка“ 2.50.
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'order_total' => 111.5, 'options' => [ 'packing_list' => true ] ] ) );

		$rows = $label['packingList'];
		$this->assertCount( 3, $rows );
		$this->assertSame( 'Доставка', $rows[2]['description'] );
		$this->assertSame( 2.5, $rows[2]['price'] );
		$sum = array_sum( array_map( static fn( $r ) => $r['price'] * $r['count'], $rows ) );
		$this->assertEqualsWithDelta( $label['services']['cdAmount'], $sum, 0.001 );
	}

	public function test_packing_list_absorbs_order_level_discount(): void {
		// Артикули 109 (89 + 2×10), наложен платеж 100: отстъпката 9 се разпределя пропорционално върху редовете.
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'order_total' => 100.0, 'options' => [ 'packing_list' => true ] ] ) );

		$rows = $label['packingList'];
		$this->assertCount( 2, $rows );
		$this->assertSame( 81.66, $rows[0]['price'] );
		$this->assertSame( 9.17, $rows[1]['price'] );
		$this->assertSame( 2, $rows[1]['count'] );
		$this->assertSame( 10000, self::list_cents( $rows ) );
	}

	/** Сборът на описа в стотинки (цена × брой). */
	private static function list_cents( array $rows ): int {
		return (int) array_sum( array_map( static fn( $r ) => (int) round( $r['price'] * 100 ) * $r['count'], $rows ) );
	}

	public function test_packing_list_takes_a_discount_bigger_than_one_item(): void {
		// 8 тениски × 20 = 160, отстъпка 15% (24) като отделен ред, безплатна доставка: НП 136. Преди една бройка
		// поемаше цялата отстъпка и не можеше да падне под 0 → описът излизаше 140 и Еконт отказваше.
		$one  = [ [ 'name' => 'Тениска', 'qty' => 8, 'weight' => 0.2, 'price' => 160.0 ] ];
		$rows = EcontLabelBuilder::balance_packing_list( EcontLabelBuilder::packing_list( $one, 0.2 ), 136.0 );
		$this->assertCount( 1, $rows );
		$this->assertSame( 17.0, $rows[0]['price'] );
		$this->assertSame( 8, $rows[0]['count'] );

		$eight = array_fill( 0, 8, [ 'name' => 'Тениска', 'qty' => 1, 'weight' => 0.2, 'price' => 20.0 ] );
		$rows  = EcontLabelBuilder::balance_packing_list( EcontLabelBuilder::packing_list( $eight, 0.2 ), 136.0 );
		$this->assertCount( 8, $rows );
		$this->assertSame( 13600, self::list_cents( $rows ) );
		$this->assertSame( [ '1', '2', '3', '4', '5', '6', '7', '8' ], array_column( $rows, 'inventoryNum' ) );
	}

	public function test_packing_list_splits_a_row_when_the_discount_leaves_odd_cents(): void {
		// 3 × 19.99 = 59.97 с 5% отстъпка → 56.97: не се дели на 3, затова една бройка поема остатъка.
		$rows = EcontLabelBuilder::balance_packing_list( EcontLabelBuilder::packing_list( [ [ 'name' => 'Тениска', 'qty' => 3, 'weight' => 0.2, 'price' => 59.97 ] ], 0.2 ), 56.97 );
		$this->assertSame( 5697, self::list_cents( $rows ) );
		$this->assertSame( 3, array_sum( array_column( $rows, 'count' ) ) );
		$this->assertEqualsWithDelta( 0.6, array_sum( array_column( $rows, 'weight' ) ), 0.001 );
		foreach ( $rows as $row ) {
			$this->assertGreaterThan( 0, $row['price'] );
		}
	}

	public function test_discount_fee_lowers_goods_and_delivery_stays_a_separate_row(): void {
		// Стоки 109, отстъпка 10.90 (10%) като такса, доставка 5: НП 103.10 → стоки 98.10 + ред „Доставка“ 5.00.
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'order_total' => 103.1, 'discount' => 10.9, 'options' => [ 'packing_list' => true ] ] ) );

		$rows = $label['packingList'];
		$last = end( $rows );
		$this->assertSame( 'Доставка', $last['description'] );
		$this->assertSame( 5.0, $last['price'] );
		$this->assertSame( 9810, self::list_cents( array_slice( $rows, 0, -1 ) ) );
		$this->assertSame( 10310, self::list_cents( $rows ) );
	}

	public function test_free_item_is_left_out_of_the_packing_list(): void {
		// Подарък с цена 0: Еконт отказва такъв ред („Некоректни данни в поле цена“), затова не влиза в описа.
		$items = [
			[ 'name' => 'Тениска', 'qty' => 2, 'weight' => 0.2, 'price' => 40.0 ],
			[ 'name' => 'Подарък стикер', 'qty' => 1, 'weight' => 0.01, 'price' => 0.0 ],
			[ 'name' => 'Чаша', 'qty' => 1, 'weight' => 0.3, 'price' => 12.0 ],
		];
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'items' => $items, 'order_total' => 55.5, 'options' => [ 'packing_list' => true ] ] ) );

		$rows = $label['packingList'];
		$this->assertSame( [ 'Тениска', 'Чаша', 'Доставка' ], array_column( $rows, 'description' ) );
		$this->assertSame( [ '1', '2', '3' ], array_column( $rows, 'inventoryNum' ) );
		$this->assertSame( 5550, self::list_cents( $rows ) );
		foreach ( $rows as $row ) {
			$this->assertGreaterThan( 0, $row['price'] );
		}
	}

	public function test_free_item_with_discount_and_all_free_order(): void {
		// Подарък + отстъпка като отделен ред: отстъпката се разпределя само върху платените артикули.
		$items = [ [ 'name' => 'Тениска', 'qty' => 8, 'weight' => 0.2, 'price' => 160.0 ], [ 'name' => 'Подарък', 'qty' => 1, 'weight' => 0.1, 'price' => 0.0 ] ];
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'items' => $items, 'order_total' => 136.0, 'discount' => 24.0, 'options' => [ 'packing_list' => true ] ] ) );
		$this->assertCount( 1, $label['packingList'] );
		$this->assertSame( 17.0, $label['packingList'][0]['price'] );

		// Всичко е безплатно и няма наложен платеж: опис не се праща изобщо.
		$free  = [ [ 'name' => 'Подарък', 'qty' => 1, 'weight' => 0.1, 'price' => 0.0 ] ];
		$input = $this->base_input( [ 'is_cod' => false, 'order_total' => 0.0, 'options' => [ 'packing_list' => true ] ] );
		$input['items'] = $free; // base_input слива масивите по индекс
		$label = ( new EcontLabelBuilder() )->build( $input );
		$this->assertArrayNotHasKey( 'packingList', $label );
		$this->assertArrayNotHasKey( 'packingListType', $label );
	}

	public function test_packing_list_is_not_balanced_without_cod(): void {
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'is_cod' => false, 'options' => [ 'packing_list' => true ] ] ) );

		$this->assertCount( 2, $label['packingList'] );
	}

	public function test_dimensions_are_sent_only_when_complete(): void {
		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'options' => [ 'dimensions' => [ 25, 35, 5.25 ] ] ] ) );
		$this->assertSame( 25.0, $label['shipmentDimensionsL'] );
		$this->assertSame( 35.0, $label['shipmentDimensionsW'] );
		$this->assertSame( 5.3, $label['shipmentDimensionsH'] );

		$label = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'options' => [ 'dimensions' => [ 25, 0, 5 ] ] ] ) );
		$this->assertArrayNotHasKey( 'shipmentDimensionsL', $label );
	}

	public function test_defaults_have_no_packing_list_or_instructions(): void {
		$label = ( new EcontLabelBuilder() )->build( $this->base_input() );

		$this->assertArrayNotHasKey( 'packingList', $label );
		$this->assertArrayNotHasKey( 'instructions', $label );
		$this->assertArrayNotHasKey( 'payAfterAccept', $label );
		$this->assertSame( 'workday', $label['holidayDeliveryDay'] );
		$this->assertSame( 'receiver', $label['rejectOriginalParcelPaySide'] );
		$this->assertSame( 'receiver', $label['rejectReturnParcelPaySide'] );
		$sender = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'options' => [ 'reject_pay_side' => 'sender' ] ] ) );
		$this->assertSame( 'sender', $sender['rejectReturnParcelPaySide'] );
	}

	public function test_phone_normalization(): void {
		$this->assertSame( '0887123456', EcontLabelBuilder::normalize_phone( '+359 887 123 456' ) );
		$this->assertSame( '0887123456', EcontLabelBuilder::normalize_phone( '00359887123456' ) );
		$this->assertSame( '0887123456', EcontLabelBuilder::normalize_phone( '0887-123-456' ) );
	}

	public function test_invoice_before_pay_cd_is_skipped_for_econtomat(): void {
		$office = ( new EcontLabelBuilder() )->build( $this->base_input( [ 'options' => [ 'invoice_before_pay_cd' => true ] ] ) );
		$this->assertTrue( $office['services']['invoiceBeforePayCD'] );

		$locker = ( new EcontLabelBuilder() )->build( $this->base_input( [
			'options'  => [ 'invoice_before_pay_cd' => true ],
			'delivery' => DeliveryData::from_array( [ 'carrier' => 'econt', 'type' => 'locker', 'city_id' => 41, 'city_name' => 'Пловдив', 'office_code' => '17005' ] ),
		] ) );
		$this->assertArrayNotHasKey( 'invoiceBeforePayCD', $locker['services'] );
		$this->assertTrue( $locker['services']['cdAmount'] > 0 );
	}
}
