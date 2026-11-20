<?php
/**
 * The one way the plugin talks to the Fruity Reviews service. The plugin
 * always calls; the service never calls the shop (decision W1), except once
 * for the proof at connecting (class-connection.php).
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

/**
 * HTTP calls to the service, with the shop's key once it is connected.
 */
final class Service {

	/** Where the service lives. A constant in wp-config.php overrides it, for local development. */
	public const DEFAULT_URL = 'https://reviews.fruity-software.de';

	public static function base_url(): string {
		$url = defined( 'FRUITY_REVIEWS_SERVICE_URL' ) ? (string) constant( 'FRUITY_REVIEWS_SERVICE_URL' ) : self::DEFAULT_URL;
		return untrailingslashit( (string) apply_filters( 'fruity_reviews_service_url', $url ) );
	}

	/**
	 * A call below the shop: /api/shops/wordpress/<shop>/<path>, with the key.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path below the shop, e.g. "orders/shipped".
	 * @param array|null $body   JSON body.
	 * @return array{status: int, body: mixed} Status 0 when the service could not be reached or the shop is not connected.
	 */
	public static function shop_request( string $method, string $path, ?array $body = null ): array {
		$connection = Connection::get();
		if ( null === $connection ) {
			return array( 'status' => 0, 'body' => null );
		}
		$url = self::base_url() . '/api/shops/wordpress/' . rawurlencode( $connection['shop'] ) . '/' . $path;
		return self::request( $method, $url, $body, $connection['key'] );
	}

	/**
	 * A call to an address of the service outside a shop (registration).
	 *
	 * @param string $path Path from the root, e.g. "/api/connect/wordpress/start".
	 * @param array  $body JSON body.
	 * @return array{status: int, body: mixed}
	 */
	public static function public_request( string $path, array $body ): array {
		return self::request( 'POST', self::base_url() . $path, $body, null );
	}

	/**
	 * @param string      $method HTTP method.
	 * @param string      $url    Full address.
	 * @param array|null  $body   JSON body.
	 * @param string|null $key    The shop's key.
	 * @return array{status: int, body: mixed}
	 */
	private static function request( string $method, string $url, ?array $body, ?string $key ): array {
		$headers = array( 'Accept' => 'application/json' );
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}
		if ( null !== $key ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		$response = wp_remote_request(
			$url,
			array(
				'method'      => $method,
				'headers'     => $headers,
				'body'        => null === $body ? null : wp_json_encode( $body ),
				'timeout'     => 20,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array( 'status' => 0, 'body' => null );
		}
		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => json_decode( (string) wp_remote_retrieve_body( $response ), true ),
		);
	}
}
