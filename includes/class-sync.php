<?php
/**
 * Work that happens in the background.
 *
 * @package Parceleta
 */

namespace Parceleta;

defined( 'ABSPATH' ) || exit;

/**
 * Out: an order gets a tracking number ──job──▶ parceleta.dev.
 * In:  a signed update from parceleta.dev, and a regular read of the changes that catches anything missed.
 *
 * Saving an order never waits for parceleta.dev: the hooks only queue a job (Action Scheduler, part of WooCommerce).
 */
final class Sync {

	const GROUP  = 'parceleta';
	const ORDER  = 'parceleta_sync_order';
	const PULL   = 'parceleta_pull_changes';
	const RESUME = 'parceleta_resume_waiting';

	public static function init(): void {
		add_action( self::ORDER, array( __CLASS__, 'run_order' ), 10, 2 );
		add_action( self::PULL, array( __CLASS__, 'pull' ) );
		add_action( self::RESUME, array( __CLASS__, 'resume' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_webhook' ) );

		// Not woocommerce_update_order: WooCommerce 8.2 and 8.3 leave it out when only a tracking number was added.
		add_action( 'woocommerce_after_order_object_save', array( __CLASS__, 'order_saved' ) );
		foreach ( array( 'added_post_meta', 'updated_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'post_meta_changed' ), 10, 3 );
		}
		foreach ( array( 'create', 'update', 'delete' ) as $event ) {
			add_action( "woocommerce_fulfillment_after_$event", array( __CLASS__, 'fulfillment_changed' ) );
		}
	}

	/** Regular reads: often when updates can't be delivered to this store, otherwise only to catch what was missed. */
	public static function schedule(): void {
		self::unschedule();
		as_schedule_recurring_action( time() + 60, Connection::get( 'secret' ) ? 6 * HOUR_IN_SECONDS : 30 * MINUTE_IN_SECONDS, self::PULL, array(), self::GROUP );
		as_enqueue_async_action( self::RESUME, array(), self::GROUP );
	}

	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
	}

	/** After an update or a reactivation of the plugin. */
	public static function ensure_scheduled(): void {
		if ( Connection::is_active() && ! as_has_scheduled_action( self::PULL, null, self::GROUP ) ) {
			self::schedule();
		}
	}

	// ── Out ──

	/** @param \WC_Abstract_Order $order Order. */
	public static function order_saved( $order ): void {
		self::order_changed( $order->get_id() );
	}

	/** @param int $order_id Order. */
	public static function order_changed( $order_id ): void {
		if ( ! Connection::is_active() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order && ( Sources::unseen( $order ) || Sources::gone( $order ) ) ) {
			self::queue( $order->get_id() );
		}
	}

	/**
	 * Tools that write the order's data directly, past WooCommerce.
	 *
	 * @param int    $meta_id Unused.
	 * @param int    $post_id Order.
	 * @param string $key     Name of the data.
	 */
	public static function post_meta_changed( $meta_id, $post_id, $key ): void {
		if ( Sources::SHIPMENT_TRACKING === $key ) {
			self::order_changed( $post_id );
		}
	}

	/** @param object $fulfillment WooCommerce fulfillment. */
	public static function fulfillment_changed( $fulfillment ): void {
		if ( \WC_Order::class === $fulfillment->get_entity_type() ) {
			self::order_changed( (int) $fulfillment->get_entity_id() );
		}
	}

	public static function queue( int $order_id, bool $with_older = false ): void {
		as_enqueue_async_action( self::ORDER, array( $order_id, $with_older ), self::GROUP, true );
	}

	/**
	 * Job: brings our list of the order's parcels up to date and sends the new ones.
	 *
	 * @param int  $order_id   Order.
	 * @param bool $with_older Also parcels sent before the store was connected.
	 */
	public static function run_order( $order_id, $with_older = false ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! Connection::is_active() ) {
			return;
		}
		foreach ( Sources::gone( $order ) as $row ) {
			Parcels::remove( $order, $row );
		}
		foreach ( Sources::unseen( $order, (bool) $with_older ) as $item ) {
			Parcels::add( $order, $item['number'], (string) Carriers::match( $item['provider'] ), $item['source'] );
		}
		self::send( $order );
	}

	/** Starts tracking the order's parcels that aren't tracked yet. */
	public static function send( \WC_Order $order ): void {
		foreach ( Parcels::of( $order ) as $row => $parcel ) {
			// A parcel with an id is never sent again: in a new month that would take a second credit.
			if ( $parcel['id'] || 'failed' === $parcel['state'] ) {
				continue;
			}
			$answer = Client::request(
				'POST',
				'/trackings',
				array_filter(
					array(
						'trackingNumber' => $parcel['number'],
						'carrier'        => $parcel['carrier'],
						'reference'      => (string) $order->get_order_number(),
					)
				)
			);
			if ( ! is_wp_error( $answer ) ) {
				Parcels::apply( $order, $row, $answer, true );
				continue;
			}
			$later           = Client::is_temporary( $answer );
			$parcel['state'] = $later ? 'waiting' : 'failed';
			$parcel['error'] = $answer->get_error_message();
			Parcels::save( $order, $row, $parcel );
			if ( 'quota_exceeded' === $answer->get_error_code() ) {
				Connection::set_full( true ); // Room comes back with the plan: the regular read looks after it.
			} elseif ( $later ) {
				self::resume_in( 10 * MINUTE_IN_SECONDS );
			}
		}
		Parcels::set_waiting( $order );
	}

	private static function resume_in( int $seconds ): void {
		$planned = as_get_scheduled_actions(
			array(
				'hook'     => self::RESUME,
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
		if ( ! $planned ) {
			as_schedule_single_action( time() + $seconds, self::RESUME, array(), self::GROUP );
		}
	}

	/** Job: sends the waiting parcels, as many as the plan has room for. */
	public static function resume(): void {
		$batch = Connection::is_active() ? Parcels::waiting_orders( 20 ) : array();
		if ( ! $batch ) {
			Connection::set_full( false );
			return;
		}
		$usage = Client::request( 'GET', '/usage' );
		if ( is_wp_error( $usage ) ) {
			self::resume_in( 30 * MINUTE_IN_SECONDS );
			return;
		}
		$batch = array_slice( $batch, 0, self::credits_left( $usage ) );
		Connection::set_full( ! $batch );
		array_map( array( __CLASS__, 'queue' ), $batch );
		if ( 20 === count( $batch ) ) {
			self::resume_in( 2 * MINUTE_IN_SECONDS );
		}
	}

	public static function credits_left( array $usage ): int {
		return max( 0, (int) ( $usage['quota'] ?? 0 ) - (int) ( $usage['used'] ?? 0 ) );
	}

	// ── In ──

	/** Job: reads what changed since the last time. False when parceleta.dev didn't answer. */
	public static function pull(): bool {
		if ( ! Connection::is_active() ) {
			return false;
		}
		Connection::refresh();
		for ( $page = 0; $page < 10; $page++ ) {
			$cursor = Connection::get( 'cursor' );
			$answer = Client::request( 'GET', '/trackings?updatedSince=' . rawurlencode( (string) Connection::get( 'since' ) ) . ( $cursor ? '&cursor=' . rawurlencode( $cursor ) : '' ) );
			if ( is_wp_error( $answer ) ) {
				return false;
			}
			array_map( array( __CLASS__, 'apply' ), $answer['data'] ?? array() );
			Connection::set_progress( $answer['nextCursor'] ?? $cursor );
			if ( empty( $answer['hasMore'] ) ) {
				break;
			}
			if ( 9 === $page ) {
				as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::PULL, array(), self::GROUP );
			}
		}
		self::resume();
		return true;
	}

	/** Saves one tracking on every order that has it. */
	private static function apply( array $tracking ): void {
		$id = (string) ( $tracking['id'] ?? '' );
		foreach ( $id ? Parcels::orders_with( $id ) : array() as $order ) {
			foreach ( Parcels::of( $order ) as $row => $parcel ) {
				if ( $parcel['id'] === $id ) {
					Parcels::apply( $order, $row, $tracking );
				}
			}
		}
	}

	public static function register_webhook(): void {
		register_rest_route(
			'parceleta/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'receive' ),
				'permission_callback' => array( __CLASS__, 'is_signed' ),
			)
		);
	}

	/** Only parceleta.dev knows the secret; the time inside the signature stops an old update from being replayed. */
	public static function is_signed( \WP_REST_Request $request ): bool {
		$secret = Connection::get( 'secret' );
		$time   = (string) $request->get_header( 'x_parcel_timestamp' );
		if ( ! $secret || ! ctype_digit( $time ) || abs( time() - (int) $time ) > 5 * MINUTE_IN_SECONDS ) {
			return false;
		}
		$expected = 'sha256=' . hash_hmac( 'sha256', $time . '.' . $request->get_body(), $secret );
		return hash_equals( $expected, (string) $request->get_header( 'x_parcel_signature' ) );
	}

	public static function receive( \WP_REST_Request $request ): \WP_REST_Response {
		$event = $request->get_json_params();
		if ( 'tracking.updated' === ( $event['type'] ?? '' ) && is_array( $event['data'] ?? null ) ) {
			self::apply( $event['data'] );
		}
		return new \WP_REST_Response( array( 'ok' => true ) );
	}
}
