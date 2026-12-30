<?php
/**
 * Carrier names.
 *
 * @package Parceleta
 */

namespace Parceleta;

defined( 'ABSPATH' ) || exit;

/** The carriers parceleta.dev tracks: slug => name. */
final class Carriers {

	const CACHE = 'parceleta_carriers';

	/** @return array<string,string> */
	public static function all(): array {
		$list = get_transient( self::CACHE );
		if ( is_array( $list ) ) {
			return $list;
		}
		if ( ! Connection::is_active() ) {
			return array();
		}
		$answer = Client::request( 'GET', '/carriers' );
		$list   = array();
		if ( ! is_wp_error( $answer ) ) {
			foreach ( $answer['data'] ?? array() as $carrier ) {
				if ( ! empty( $carrier['tracked'] ) ) {
					$list[ sanitize_key( $carrier['slug'] ) ] = sanitize_text_field( $carrier['name'] );
				}
			}
		}
		set_transient( self::CACHE, $list, $list ? DAY_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
		return $list;
	}

	/** The carrier another plugin or a person means, or null: then the number itself decides. */
	public static function match( string $name ): ?string {
		$plain = static function ( string $s ): string {
			return preg_replace( '/[^\p{L}\p{N}]+/u', '', wc_strtolower( $s ) );
		};
		$want = $plain( $name );
		if ( '' === $want ) {
			return null;
		}
		foreach ( self::all() as $slug => $carrier ) {
			if ( $plain( $slug ) === $want || $plain( $carrier ) === $want ) {
				return (string) $slug;
			}
		}
		return null;
	}
}
