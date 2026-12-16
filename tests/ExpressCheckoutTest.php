<?php
use Kanelov\Shipping\Checkout\ExpressCheckout;
use PHPUnit\Framework\TestCase;

final class ExpressCheckoutTest extends TestCase {

	private function stored( string $carrier, string $type ): array {
		return [ 'carrier' => $carrier, 'delivery' => [ 'carrier' => $carrier, 'type' => $type, 'office_code' => '42', 'city_id' => 5 ] ];
	}

	public function test_saved_choice_is_used_only_for_the_same_carrier_and_type(): void {
		$boxnow = $this->stored( 'boxnow', 'locker' );
		$this->assertSame( '42', ExpressCheckout::match( $boxnow, 'boxnow', 'locker' )['delivery']['office_code'] );
		// Клиентът е сменил куриера в прозореца на Apple Pay: изборът за другия куриер не се записва.
		$this->assertNull( ExpressCheckout::match( $boxnow, 'econt', 'office' ) );
		// Еконт: офис в сесията, но ставката е „до адрес“ → цената и адресът биха се разминали.
		$this->assertNull( ExpressCheckout::match( $this->stored( 'econt', 'office' ), 'econt', 'door' ) );
		$this->assertNotNull( ExpressCheckout::match( $this->stored( 'econt', 'office' ), 'econt', 'office' ) );
		// Видът на ставката е неизвестен (стар ред без мета): куриерът е достатъчен.
		$this->assertNotNull( ExpressCheckout::match( $this->stored( 'econt', 'office' ), 'econt', '' ) );
	}

	public function test_broken_session_data_is_ignored(): void {
		$this->assertNull( ExpressCheckout::match( [], 'boxnow', 'locker' ) );
		$this->assertNull( ExpressCheckout::match( [ 'carrier' => 'boxnow' ], 'boxnow', 'locker' ) );
		$this->assertNull( ExpressCheckout::match( [ 'carrier' => 'boxnow', 'delivery' => 'x' ], 'boxnow', 'locker' ) );
		$this->assertNull( ExpressCheckout::match( [ 'carrier' => '', 'delivery' => [] ], '', '' ) );
	}

	public function test_wallets_are_removed_from_the_page_methods_and_the_rest_is_kept(): void {
		$params = [
			'enabled_methods'             => [ 'payment_request', 'amazon_pay' ],
			'methods_enabled_at_location' => [ 'payment_request' ],
			'button_context'              => 'cart',
		];
		$out = ExpressCheckout::strip_wallet( $params );
		$this->assertSame( [ 'amazon_pay' ], $out['enabled_methods'] );
		$this->assertSame( [], $out['methods_enabled_at_location'] );
		$this->assertSame( 'cart', $out['button_context'] );
		// Неочаквани данни от друга версия на WooPayments не се пипат.
		$this->assertSame( [ 'enabled_methods' => 'x' ], ExpressCheckout::strip_wallet( [ 'enabled_methods' => 'x' ] ) );
		$this->assertNull( ExpressCheckout::strip_wallet( null ) );
	}
}
