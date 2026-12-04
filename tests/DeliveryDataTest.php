<?php
use Kanelov\Shipping\Carrier\DeliveryData;
use PHPUnit\Framework\TestCase;

final class DeliveryDataTest extends TestCase {

	public function test_from_array_casts_and_trims(): void {
		$d = DeliveryData::from_array( [ 'type' => 'office', 'city_id' => '41', 'office_code' => ' 4000 ', 'unknown' => 'x' ] );
		$this->assertSame( 41, $d->city_id );
		$this->assertSame( '4000', $d->office_code );
		$this->assertTrue( $d->is_to_office() );
		$this->assertFalse( $d->is_empty() );
	}

	public function test_invalid_type_is_reset(): void {
		$d = DeliveryData::from_array( [ 'type' => 'drone', 'city_id' => 1 ] );
		$this->assertSame( '', $d->type );
		$this->assertTrue( $d->is_empty() );
	}

	public function test_round_trip(): void {
		$in = [ 'carrier' => 'econt', 'type' => 'door', 'city_id' => 1, 'street' => 'ул. А', 'street_num' => '2' ];
		$d  = DeliveryData::from_array( $in );
		$this->assertSame( $in['street'], DeliveryData::from_array( $d->to_array() )->street );
	}

	public function test_free_text_address_needs_review_and_is_not_empty(): void {
		$d = DeliveryData::from_array( [ 'carrier' => 'econt', 'type' => 'door', 'city_name' => 'Пампорово', 'manual_address' => 'хотел Мургавец' ] );
		$this->assertFalse( $d->is_empty() );
		$this->assertTrue( $d->needs_review() );
		$this->assertSame( 0, $d->city_id );
	}

	public function test_street_without_number_needs_review_but_normal_addresses_do_not(): void {
		$base = [ 'carrier' => 'econt', 'type' => 'door', 'city_id' => 76, 'city_name' => 'Смолян', 'street' => 'к.к.Пампорово' ];
		$this->assertTrue( DeliveryData::from_array( $base + [ 'note' => 'хотел Мургавец' ] )->needs_review() );
		$this->assertFalse( DeliveryData::from_array( $base + [ 'street_num' => '1' ] )->needs_review() );
		$this->assertFalse( DeliveryData::from_array( [ 'carrier' => 'econt', 'type' => 'door', 'city_id' => 2, 'quarter' => 'кв. Сарафово' ] )->needs_review() );
		$this->assertFalse( DeliveryData::from_array( [ 'carrier' => 'econt', 'type' => 'door', 'city_id' => 1, 'quarter' => 'Младост 1', 'block' => '12' ] )->needs_review() );
		$this->assertFalse( DeliveryData::from_array( [ 'carrier' => 'econt', 'type' => 'office', 'city_id' => 1, 'office_code' => '1000' ] )->needs_review() );
		$this->assertFalse( DeliveryData::from_array( [ 'carrier' => 'boxnow', 'type' => 'locker', 'office_code' => '42' ] )->needs_review() );
	}
}
