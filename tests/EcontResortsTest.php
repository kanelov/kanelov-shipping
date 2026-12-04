<?php
use Kanelov\Shipping\Carrier\Econt\EcontResorts;
use PHPUnit\Framework\TestCase;

final class EcontResortsTest extends TestCase {

	public function test_pamporovo_is_found_however_it_is_typed(): void {
		foreach ( [ 'Пампорово', 'пампор', 'к.к. Пампорово', 'кк Пампорово', 'курортен комплекс пампорово', 'pamporovo' ] as $q ) {
			$found = EcontResorts::search( $q );
			$this->assertCount( 1, $found, $q );
			$this->assertSame( 76, $found[0]['city_id'], $q );
			$this->assertSame( 'к.к.Пампорово', $found[0]['street'], $q );
		}
	}

	public function test_quarter_resorts_and_short_queries(): void {
		$this->assertSame( 'к-кс Аркутино', EcontResorts::search( 'Аркут' )[0]['quarter'] );
		$this->assertSame( [], EcontResorts::search( 'па' ) );        // под 3 знака
		$this->assertSame( [], EcontResorts::search( 'Смолян' ) );    // градовете се търсят в номенклатурата
	}

	public function test_every_resort_points_to_a_street_or_quarter(): void {
		foreach ( EcontResorts::LIST as $r ) {
			$this->assertGreaterThan( 0, $r['city_id'], $r['name'] );
			$this->assertTrue( ! empty( $r['street'] ) xor ! empty( $r['quarter'] ), $r['name'] );
		}
	}

	public function test_is_resort_street(): void {
		$this->assertTrue( EcontResorts::is_resort_street( 'к.к.Пампорово' ) );
		$this->assertTrue( EcontResorts::is_resort_street( ' К.К.ПАМПОРОВО ' ) );
		$this->assertFalse( EcontResorts::is_resort_street( 'Витоша' ) );
		$this->assertFalse( EcontResorts::is_resort_street( 'к-кс Аркутино' ) ); // квартал, не улица
		$this->assertFalse( EcontResorts::is_resort_street( '' ) );
	}
}
