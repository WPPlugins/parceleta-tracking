<?php
/**
 * The link between this store and a parceleta.dev account.
 *
 * @package Parceleta
 */

namespace Parceleta;

defined( 'ABSPATH' ) || exit;

/**
 * Connect: this store ──▶ approval page on parceleta.dev ──one-time code──▶ back here ──code + verifier──▶ key.
 * The key goes from server to server and is never shown in a browser.
 */
final class Connection {

	const OPTION = 'parceleta_connection';

	/** @return mixed One field, or null. */
	public static function get( string $field ) {
		$all = get_option( self::OPTION );
		return is_array( $all ) ? ( $all[ $field ] ?? null ) : null;
	}

	private static function update( array $fields ): void {
		$all = get_option( self::OPTION );
		update_option( self::OPTION, array_merge( is_array( $all ) ? $all : array(), $fields ), false );
	}

	/** Connected and accepted by parceleta.dev at the last call. */
	public static function is_active(): bool {
		return self::get( 'key' ) && ! self::get( 'revoked' );
	}

	/** The store was disconnected in the dashboard. A key renewed meanwhile stays valid. */
	public static function mark_revoked( string $key ): void {
		if ( self::get( 'key' ) === $key ) {
			self::update( array( 'revoked' => true ) );
		}
	}

	/** Why this store can't connect, or null. */
	public static function obstacle(): ?string {
		if ( ! defined( 'PARCELETA_API_URL' ) && 'https' !== wp_parse_url( self::store_url(), PHP_URL_SCHEME ) ) {
			return __( 'Your store must use https:// to connect.', 'parceleta-tracking' );
		}
		return null;
	}

	/** The shop's address, on the same host as wp-admin: the approval may only lead back to the store it names. */
	private static function store_url(): string {
		$same_host = wp_parse_url( home_url(), PHP_URL_HOST ) === wp_parse_url( admin_url(), PHP_URL_HOST );
		return $same_host ? home_url() : site_url();
	}

	/** Starts connecting; returns the approval page to open. */
	public static function start(): string {
		$verifier = self::random();
		$state    = self::random();
		set_transient( self::pending_key(), array( $state, $verifier ), 15 * MINUTE_IN_SECONDS );
		$query = array(
			'store_url'      => self::store_url(),
			'store_name'     => mb_substr( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), 0, 80 ),
			'return_url'     => Settings_Page::url(),
			'state'          => $state,
			'code_challenge' => self::base64url( hash( 'sha256', $verifier, true ) ),
		);
		$webhook = rest_url( 'parceleta/v1/webhook' );
		if ( wp_parse_url( $webhook, PHP_URL_HOST ) === wp_parse_url( $query['store_url'], PHP_URL_HOST ) ) {
			$query['webhook_url'] = $webhook;
		}
		return Client::dashboard_url() . '/connect/woocommerce?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * The person came back with a code: swap it for the key.
	 *
	 * @return true|\WP_Error
	 */
	public static function finish( string $code, string $state ) {
		$pending = get_transient( self::pending_key() );
		delete_transient( self::pending_key() );
		if ( ! is_array( $pending ) || ! hash_equals( $pending[0], $state ) ) {
			return new \WP_Error( 'expired', __( 'This connection request is too old. Please press Connect again.', 'parceleta-tracking' ) );
		}
		$answer = Client::request(
			'POST',
			'/connections/exchange',
			array(
				'code'          => $code,
				'codeVerifier'  => $pending[1],
				'pluginVersion' => PARCELETA_VERSION,
			)
		);
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		delete_option( self::OPTION );
		delete_transient( Carriers::CACHE ); // An empty list from a failed try must not linger.
		self::update(
			array(
				'key'       => (string) $answer['apiKey'],
				'secret'    => (string) ( $answer['webhookSecret'] ?? '' ),
				'connected' => time(),
				'since'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
			)
		);
		self::describe( $answer );
		Sync::schedule();
		return true;
	}

	/** Keeps what the settings page and the order links show. */
	private static function describe( array $connection ): void {
		self::update(
			array(
				'account'   => sanitize_text_field( $connection['account']['name'] ?? '' ),
				'plan'      => sanitize_text_field( $connection['account']['plan'] ?? '' ),
				'page'      => esc_url_raw( $connection['trackingPageUrl'] ?? '' ),
				'dashboard' => esc_url_raw( $connection['dashboardUrl'] ?? '' ),
			)
		);
	}

	public static function refresh(): void {
		$answer = Client::request( 'GET', '/connections/current?pluginVersion=' . rawurlencode( PARCELETA_VERSION ) );
		if ( ! is_wp_error( $answer ) ) {
			self::describe( $answer );
		}
	}

	/** Remembers how far the list of changes was read. */
	public static function set_progress( ?string $cursor ): void {
		self::update(
			array(
				'cursor' => $cursor,
				'synced' => time(),
			)
		);
	}

	/** The plan has no parcels left this month: shown as a notice until it has room again. */
	public static function set_full( bool $full ): void {
		if ( (bool) self::get( 'full' ) !== $full ) {
			self::update( array( 'full' => $full ) );
		}
	}

	public static function disconnect(): void {
		if ( self::is_active() ) {
			Client::request( 'DELETE', '/connections/current' );
		}
		delete_option( self::OPTION );
		Sync::unschedule();
	}

	private static function pending_key(): string {
		return 'parceleta_connect_' . get_current_user_id();
	}

	private static function random(): string {
		return self::base64url( random_bytes( 32 ) );
	}

	private static function base64url( string $bytes ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe random token.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}
}
