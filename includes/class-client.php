<?php
/**
 * The only door to parceleta.dev.
 *
 * @package Parceleta
 */

namespace Parceleta;

defined( 'ABSPATH' ) || exit;

/** Calls the public API. Answers are the decoded body, or a WP_Error whose data has `status`. */
final class Client {

	public static function api_url(): string {
		return defined( 'PARCELETA_API_URL' ) ? PARCELETA_API_URL : 'https://api.parceleta.dev';
	}

	public static function dashboard_url(): string {
		return defined( 'PARCELETA_DASHBOARD_URL' ) ? PARCELETA_DASHBOARD_URL : 'https://dashboard.parceleta.dev';
	}

	/**
	 * @param string     $method HTTP method.
	 * @param string     $path   Path under /api/v1, with its query.
	 * @param array|null $body   Sent as JSON.
	 * @return array|\WP_Error
	 */
	public static function request( string $method, string $path, ?array $body = null ) {
		$headers = array( 'Accept' => 'application/json' );
		$key     = Connection::get( 'key' );
		if ( $key ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		// WordPress labels a POST without a body as form data, which the API refuses.
		$json = null === $body ? ( 'POST' === $method ? '{}' : null ) : wp_json_encode( $body );
		if ( null !== $json ) {
			$headers['Content-Type'] = 'application/json';
		}
		$response = wp_remote_request(
			self::api_url() . '/api/v1' . $path,
			array(
				'method'      => $method,
				'headers'     => $headers,
				'body'        => $json,
				'timeout'     => 30,
				'redirection' => 0,
				'user-agent'  => 'Parceleta-WooCommerce/' . PARCELETA_VERSION,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'unreachable', __( 'parceleta.dev could not be reached.', 'parceleta-tracking' ), array( 'status' => 0 ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status >= 200 && $status < 300 ) {
			return is_array( $data ) ? $data : array();
		}
		if ( 401 === $status && $key ) {
			Connection::mark_revoked( $key );
		}
		return new \WP_Error(
			isset( $data['error'] ) ? sanitize_key( $data['error'] ) : 'http_' . $status,
			isset( $data['message'] ) ? sanitize_text_field( $data['message'] ) : __( 'parceleta.dev did not answer as expected.', 'parceleta-tracking' ),
			array( 'status' => $status )
		);
	}

	/** Would the same request work later? (No answer, too many requests, our server's trouble, a stopped account.) */
	public static function is_temporary( \WP_Error $error ): bool {
		$status = (int) ( $error->get_error_data()['status'] ?? 0 );
		return $status < 400 || in_array( $status, array( 401, 403, 408, 429 ), true ) || $status >= 500 || 'quota_exceeded' === $error->get_error_code();
	}
}
