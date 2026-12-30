<?php
/**
 * Removes the plugin's data. Parcel statuses saved on orders stay, unless the store asks WooCommerce to remove everything.
 *
 * @package Parceleta
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Tell parceleta.dev that the key is no longer used.
$parceleta_connection = get_option( 'parceleta_connection' );
if ( ! empty( $parceleta_connection['key'] ) ) {
	wp_remote_request(
		( defined( 'PARCELETA_API_URL' ) ? PARCELETA_API_URL : 'https://api.parceleta.dev' ) . '/api/v1/connections/current',
		array(
			'method'  => 'DELETE',
			'headers' => array( 'Authorization' => 'Bearer ' . $parceleta_connection['key'] ),
			'timeout' => 10,
		)
	);
}

delete_option( 'parceleta_connection' );
delete_option( 'parceleta_settings' );
delete_transient( 'parceleta_carriers' );

if ( defined( 'WC_REMOVE_ALL_DATA' ) && true === WC_REMOVE_ALL_DATA ) {
	global $wpdb;
	foreach ( array( $wpdb->postmeta, $wpdb->prefix . 'wc_orders_meta' ) as $parceleta_table ) {
		// phpcs:ignore WordPress.DB -- One-time clean-up; the second table exists only with the new order storage.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $parceleta_table ) ) ) {
			// phpcs:ignore WordPress.DB -- As above.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key IN (%s, %s, %s)', $parceleta_table, '_parceleta_parcel', '_parceleta_tracking_id', '_parceleta_waiting' ) );
		}
	}
}
