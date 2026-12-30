<?php
/**
 * Tracking numbers added by other tools.
 *
 * @package Parceleta
 */

namespace Parceleta;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the tracking numbers a store already adds, without changing them:
 *   shipment_tracking  the order data shared by Shipment Tracking and Advanced Shipment Tracking
 *   fulfillments       WooCommerce's own order fulfillments, when they are turned on
 */
final class Sources {

	const SHIPMENT_TRACKING = '_wc_shipment_tracking_items';

	/** @return array<int,array{number:string,provider:string,date:int,source:string}> */
	public static function read( \WC_Order $order ): array {
		$found = array();
		$items = $order->get_meta( self::SHIPMENT_TRACKING );
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( is_array( $item ) ) {
				$provider = (string) ( $item['tracking_provider'] ?? '' );
				$found[]  = array(
					'number'   => sanitize_text_field( (string) ( $item['tracking_number'] ?? '' ) ),
					'provider' => '' !== $provider ? $provider : (string) ( $item['custom_tracking_provider'] ?? '' ),
					'date'     => (int) ( $item['date_shipped'] ?? 0 ),
					'source'   => 'shipment_tracking',
				);
			}
		}
		foreach ( self::fulfillments( $order ) ?? array() as $fulfillment ) {
			if ( $fulfillment->get_is_fulfilled() ) {
				$found[] = array(
					'number'   => sanitize_text_field( (string) $fulfillment->get_tracking_number() ),
					'provider' => (string) $fulfillment->get_shipment_provider(),
					'date'     => (int) strtotime( (string) $fulfillment->get_date_fulfilled() . ' UTC' ),
					'source'   => 'fulfillments',
				);
			}
		}
		return array_values(
			array_filter(
				$found,
				static function ( array $item ): bool {
					return strlen( Parcels::normalize( $item['number'] ) ) >= 5;
				}
			)
		);
	}

	/** @return object[]|null Null when the store doesn't use fulfillments. */
	private static function fulfillments( \WC_Order $order ): ?array {
		if ( 'yes' !== get_option( 'woocommerce_feature_fulfillments_enabled' ) ) {
			return null;
		}
		try {
			return \WC_Data_Store::load( 'order-fulfillment' )->read_fulfillments( \WC_Order::class, (string) $order->get_id() );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Numbers this order has and we don't. Parcels sent before the store was connected are left out: each one takes
	 * a credit, so they come in only when the owner imports them.
	 */
	public static function unseen( \WC_Order $order, bool $with_older = false ): array {
		$from = (int) Connection::get( 'connected' ) - 2 * DAY_IN_SECONDS;
		return array_values(
			array_filter(
				self::read( $order ),
				static function ( array $item ) use ( $order, $from, $with_older ): bool {
					return ! Parcels::has( $order, $item['number'] ) && ( $with_older || ! $item['date'] || $item['date'] >= $from );
				}
			)
		);
	}

	/** @return int[] Rows of parcels whose number was taken off the order in the tool it came from. */
	public static function gone( \WC_Order $order ): array {
		$numbers = array_map(
			static function ( array $item ): string {
				return Parcels::normalize( $item['number'] );
			},
			self::read( $order )
		);
		$gone    = array();
		foreach ( Parcels::of( $order ) as $row => $parcel ) {
			// Fulfillments turned off are unreadable, not deleted.
			$readable = 'shipment_tracking' === $parcel['source'] || ( 'fulfillments' === $parcel['source'] && null !== self::fulfillments( $order ) );
			if ( $readable && ! in_array( Parcels::normalize( $parcel['number'] ), $numbers, true ) ) {
				$gone[] = $row;
			}
		}
		return $gone;
	}
}
