<?php
/**
 * Parcels saved on orders.
 *
 * @package Parceleta
 */

namespace Parceleta;

defined( 'ABSPATH' ) || exit;

/**
 * Each parcel is its own row of order data, so two updates arriving together never overwrite each other's parcel.
 * A second row holds only the parceleta.dev id, to find the order an update belongs to.
 *
 * state: new (not sent yet) · tracking · waiting (will be sent again later) · failed (needs a person)
 */
final class Parcels {

	const META      = '_parceleta_parcel';
	const META_ID   = '_parceleta_tracking_id';
	const META_WAIT = '_parceleta_waiting';

	const BLANK = array(
		'number'       => '',
		'carrier'      => '',
		'carrier_name' => '',
		'source'       => 'manual',
		'state'        => 'new',
		'error'        => '',
		'id'           => '',
		'status'       => '',
		'summary'      => '',
		'event_at'     => '',
		'checked_at'   => '',
	);

	/** Numbers are compared the way carriers print them: no spaces or dashes, capital letters. */
	public static function normalize( string $number ): string {
		return strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $number ) );
	}

	/** @return array<int,array> Row id => parcel. */
	public static function of( \WC_Order $order ): array {
		$parcels = array();
		foreach ( $order->get_meta( self::META, false ) as $row ) {
			if ( is_array( $row->value ) ) {
				$parcels[ (int) $row->id ] = array_merge( self::BLANK, $row->value );
			}
		}
		ksort( $parcels );
		return $parcels;
	}

	public static function has( \WC_Order $order, string $number ): bool {
		$number = self::normalize( $number );
		foreach ( self::of( $order ) as $parcel ) {
			if ( self::normalize( $parcel['number'] ) === $number ) {
				return true;
			}
		}
		return false;
	}

	/** Adds a parcel to the order; nothing is sent yet. */
	public static function add( \WC_Order $order, string $number, string $carrier = '', string $source = 'manual' ): void {
		if ( self::has( $order, $number ) ) {
			return;
		}
		$order->add_meta_data(
			self::META,
			array_merge(
				self::BLANK,
				array(
					'number'  => $number,
					'carrier' => $carrier,
					'source'  => $source,
				)
			)
		);
		$order->save_meta_data();
	}

	public static function save( \WC_Order $order, int $row, array $parcel ): void {
		$order->update_meta_data( self::META, $parcel, $row );
		$order->save_meta_data();
	}

	/** Takes the parcel off the order, and stops tracking it unless another order has the same one. */
	public static function remove( \WC_Order $order, int $row ): void {
		$parcel = self::of( $order )[ $row ] ?? null;
		if ( ! $parcel ) {
			return;
		}
		$order->delete_meta_data_by_mid( $row );
		foreach ( $order->get_meta( self::META_ID, false ) as $id_row ) {
			if ( $id_row->value === $parcel['id'] ) {
				$order->delete_meta_data_by_mid( $id_row->id );
			}
		}
		$order->save_meta_data();
		if ( $parcel['id'] && ! self::orders_with( $parcel['id'] ) ) {
			Client::request( 'DELETE', '/trackings/' . rawurlencode( $parcel['id'] ) );
		}
	}

	/** @return \WC_Order[] Orders holding this tracking. */
	public static function orders_with( string $id ): array {
		return wc_get_orders(
			array(
				'limit'      => 10,
				'type'       => 'shop_order',
				'status'     => array_keys( wc_get_order_statuses() ),
				'meta_key'   => self::META_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Indexed key.
				'meta_value' => $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- As above.
			)
		);
	}

	/** @return int[] Orders with a parcel that is still to be sent. */
	public static function waiting_orders( int $limit ): array {
		return wc_get_orders(
			array(
				'limit'      => $limit,
				'type'       => 'shop_order',
				'status'     => array_keys( wc_get_order_statuses() ),
				'return'     => 'ids',
				'orderby'    => 'ID',
				'order'      => 'ASC',
				'meta_key'   => self::META_WAIT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Indexed key.
				'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- As above.
			)
		);
	}

	/** Marks or unmarks the order for waiting_orders(). */
	public static function set_waiting( \WC_Order $order ): void {
		$waiting = in_array( 'waiting', array_column( self::of( $order ), 'state' ), true );
		if ( $waiting === (bool) $order->get_meta( self::META_WAIT ) ) {
			return;
		}
		if ( $waiting ) {
			$order->update_meta_data( self::META_WAIT, '1' );
		} else {
			$order->delete_meta_data( self::META_WAIT );
		}
		$order->save_meta_data();
	}

	/**
	 * Saves what parceleta.dev says about a parcel.
	 *
	 * @param \WC_Order $order    Order.
	 * @param int       $row      Parcel.
	 * @param array     $tracking Tracking as the API sends it.
	 * @param bool      $asked    The answer to our own request just now. Pushed updates can arrive in the wrong order
	 *                            (one was sent again), so those never replace newer news.
	 */
	public static function apply( \WC_Order $order, int $row, array $tracking, bool $asked = false ): void {
		$before = self::of( $order )[ $row ] ?? null;
		if ( ! $before ) {
			return;
		}
		$after = array_merge(
			$before,
			array(
				'state'        => 'tracking',
				'error'        => '',
				'id'           => sanitize_text_field( $tracking['id'] ?? '' ),
				'carrier'      => sanitize_key( $tracking['carrier']['slug'] ?? '' ),
				'carrier_name' => sanitize_text_field( $tracking['carrier']['name'] ?? '' ),
				'status'       => strtoupper( sanitize_key( $tracking['status'] ?? '' ) ),
				'summary'      => sanitize_text_field( $tracking['summary'] ?? '' ),
				'event_at'     => sanitize_text_field( $tracking['lastEventAt'] ?? '' ),
				'checked_at'   => sanitize_text_field( $tracking['lastCheckedAt'] ?? '' ),
			)
		);
		if ( $after === $before || ( ! $asked && strcmp( $after['checked_at'], $before['checked_at'] ) < 0 ) ) {
			return;
		}
		if ( $after['id'] && ! in_array( $after['id'], wp_list_pluck( $order->get_meta( self::META_ID, false ), 'value' ), true ) ) {
			$order->add_meta_data( self::META_ID, $after['id'] );
		}
		self::save( $order, $row, $after );
		if ( $after['status'] !== $before['status'] ) {
			self::status_changed( $order, $after );
		}
	}

	private static function status_changed( \WC_Order $order, array $parcel ): void {
		/**
		 * Fires when a parcel gets a new status.
		 *
		 * @param \WC_Order $order  The order.
		 * @param array     $parcel number, carrier, carrier_name, status…
		 */
		do_action( 'parceleta_parcel_status_changed', $order, $parcel );
		$all_delivered = array( 'DELIVERED' ) === array_values( array_unique( array_column( self::of( $order ), 'status' ) ) );
		if ( $all_delivered && $order->has_status( 'processing' ) && Settings_Page::enabled( 'complete_on_delivery' ) ) {
			$order->update_status( 'completed', __( 'All parcels were delivered.', 'parceleta-tracking' ) );
		}
	}

	public static function status_label( string $status ): string {
		$labels = array(
			'PENDING'              => __( 'Waiting for the carrier', 'parceleta-tracking' ),
			'IN_TRANSIT'           => __( 'In transit', 'parceleta-tracking' ),
			'CUSTOMS_HOLD'         => __( 'At customs', 'parceleta-tracking' ),
			'OUT_FOR_DELIVERY'     => __( 'Out for delivery', 'parceleta-tracking' ),
			'AVAILABLE_FOR_PICKUP' => __( 'Ready for pickup', 'parceleta-tracking' ),
			'DELIVERED'            => __( 'Delivered', 'parceleta-tracking' ),
			'EXCEPTION'            => __( 'Delivery problem', 'parceleta-tracking' ),
			'EXPIRED'              => __( 'No updates', 'parceleta-tracking' ),
		);
		return $labels[ $status ] ?? __( 'Tracking', 'parceleta-tracking' );
	}

	/** The store's own tracking page with this parcel open, in the reader's language. */
	public static function page_url( array $parcel ): string {
		$page = Connection::get( 'page' );
		if ( ! $page ) {
			return '';
		}
		$locale = determine_locale();
		$lang   = strtok( $locale, '_' );
		$other  = array(
			'zh_TW' => 'zh-Hant',
			'zh_HK' => 'zh-Hant',
			'nn_NO' => 'nb',
			'tl'    => 'fil',
		);
		return add_query_arg(
			array(
				'n'    => rawurlencode( self::normalize( $parcel['number'] ) ),
				'lang' => rawurlencode( $other[ $locale ] ?? $lang ),
			),
			$page
		);
	}
}
