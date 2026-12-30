<?php
/**
 * Plugin Name:          Parceleta – Order Tracking for WooCommerce
 * Plugin URI:           https://parceleta.dev
 * Description:          Live parcel status on every order. Works with the tracking numbers you already add.
 * Version:              1.0.0
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Parceleta
 * Author URI:           https://parceleta.com
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          parceleta-tracking
 * WC requires at least: 8.2
 * WC tested up to:      11.4
 *
 * @package Parceleta
 */

defined( 'ABSPATH' ) || exit;

define( 'PARCELETA_VERSION', '1.0.0' );
define( 'PARCELETA_FILE', __FILE__ );

foreach ( array( 'client', 'connection', 'carriers', 'parcels', 'sources', 'sync', 'settings-page', 'order-box', 'shopper' ) as $parceleta_file ) {
	require_once __DIR__ . '/includes/class-' . $parceleta_file . '.php';
}
unset( $parceleta_file );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PARCELETA_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PARCELETA_FILE, true );
		}
	}
);

add_action(
	'woocommerce_loaded',
	static function () {
		\Parceleta\Sync::init();
		\Parceleta\Shopper::init();
		if ( is_admin() ) {
			\Parceleta\Settings_Page::init();
			\Parceleta\Order_Box::init();
		}
	}
);

register_deactivation_hook( __FILE__, array( \Parceleta\Sync::class, 'unschedule' ) );
