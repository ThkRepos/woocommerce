<?php
/**
 * Plugin Name: GTB-Checkout
 * Description: Bestellen mit einer Freigabe am GTB-Handy, ohne Formular und ohne Kundenkonto. Demonstrator, die Zahlung ist simuliert.
 * Version: 0.2.0
 * Requires at least: 7.1
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * License: GPL-3.0-or-later
 *
 * @package GTB\Checkout
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

require __DIR__ . '/includes/class-gtb-error.php';
require __DIR__ . '/includes/class-client.php';
require __DIR__ . '/includes/class-cart-lines.php';
require __DIR__ . '/includes/class-orders.php';
require __DIR__ . '/includes/class-invoices.php';
require __DIR__ . '/includes/class-age.php';
require __DIR__ . '/includes/class-pages.php';

add_action(
	'before_woocommerce_init',
	static function (): void {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__ );
	}
);

add_action(
	'woocommerce_loaded',
	static function (): void {
		$client = GTB\Checkout\Client::from_environment();
		$age    = new GTB\Checkout\Age( $client );
		$orders = new GTB\Checkout\Orders( $client, $age );
		$age->register();
		$orders->register();
		( new GTB\Checkout\Invoices( $client ) )->register();
		( new GTB\Checkout\Pages( $client, $orders, $age, plugins_url( 'assets/', __FILE__ ) ) )->register();
	}
);
