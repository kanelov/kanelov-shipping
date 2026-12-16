<?php
namespace Kanelov\Shipping;

use Kanelov\Shipping\Admin\LabelPrint;
use Kanelov\Shipping\Admin\Menu;
use Kanelov\Shipping\Admin\OrderMetabox;
use Kanelov\Shipping\Admin\OrdersList;
use Kanelov\Shipping\Admin\SettingsActions;
use Kanelov\Shipping\Carrier\BoxNow\BoxNowCarrier;
use Kanelov\Shipping\Carrier\BoxNow\BoxNowLockers;
use Kanelov\Shipping\Carrier\BoxNow\BoxNowShippingMethod;
use Kanelov\Shipping\Carrier\CarrierRegistry;
use Kanelov\Shipping\Carrier\Econt\EcontCarrier;
use Kanelov\Shipping\Carrier\Econt\EcontNomenclature;
use Kanelov\Shipping\Carrier\Econt\EcontShippingMethod;
use Kanelov\Shipping\Checkout\ClassicCheckout;
use Kanelov\Shipping\Checkout\ExpressCheckout;
use Kanelov\Shipping\Order\TrackingLink;
use Kanelov\Shipping\Rest\BoxNowSearchController;
use Kanelov\Shipping\Rest\EcontSearchController;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?Plugin $instance = null;

	private CarrierRegistry $carriers;

	public static function instance(): Plugin {
		return self::$instance ??= new self();
	}

	private function __construct() {
		$this->carriers = new CarrierRegistry();
	}

	public function carriers(): CarrierRegistry {
		return $this->carriers;
	}

	public function boot(): void {
		load_plugin_textdomain( 'kanelov-shipping', false, dirname( plugin_basename( KS_FILE ) ) . '/languages' );

		Diagnostics::register();
		Installer::maybe_upgrade();

		$this->carriers->register( new EcontCarrier() );
		$boxnow = new BoxNowCarrier();
		$this->carriers->register( $boxnow );

		add_filter( 'woocommerce_shipping_methods', static function ( array $methods ): array {
			$methods[ EcontShippingMethod::ID ]  = EcontShippingMethod::class;
			$methods[ BoxNowShippingMethod::ID ] = BoxNowShippingMethod::class;
			return $methods;
		} );

		( new EcontNomenclature() )->register_jobs();
		( new BoxNowLockers() )->register_jobs();
		( new EcontSearchController() )->register();
		( new BoxNowSearchController() )->register();
		$boxnow->register();
		( new ClassicCheckout() )->register();
		( new ExpressCheckout() )->register();
		( new TrackingLink() )->register();

		if ( is_admin() ) {
			( new Updater() )->register();
			( new Menu() )->register();
			( new SettingsActions() )->register();
			( new OrderMetabox() )->register();
			( new OrdersList() )->register();
			( new LabelPrint() )->register();
		}
	}
}
