<?php
/**
 * The two addresses of the shop the review list's script calls
 * (assets/fruity-reviews.js): "Mehr anzeigen" and "Melden". They ask the
 * service, so the visitor's browser never talks to a server of ours, as with
 * Shopify's app proxy (fruity-reviews-dev/app/routes/proxy.mehr.tsx,
 * proxy.melden.tsx).
 *
 *   GET  /wp-json/fruity-reviews/v1/more?product=<id>&offset=<n>
 *   POST /wp-json/fruity-reviews/v1/report  { reviewId, reason, website }
 *
 * Public, like the shop page itself. Only published reviews of this shop's
 * product come back, the same data that stands in the page for the first
 * ten. Nothing about the visitor is passed on.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * REST routes for visitors of the shop.
 */
final class Shop_Routes {

	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function routes(): void {
		register_rest_route(
			'fruity-reviews/v1',
			'/more',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'more' ),
				'args'                => array(
					'product' => array( 'type' => 'integer', 'required' => true, 'minimum' => 1 ),
					'offset'  => array( 'type' => 'integer', 'default' => 0, 'minimum' => 0 ),
				),
			)
		);
		register_rest_route(
			'fruity-reviews/v1',
			'/report',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => array( self::class, 'report' ),
			)
		);
	}

	public static function more( WP_REST_Request $request ): WP_REST_Response {
		$answer = Service::shop_request( 'GET', sprintf( 'display/more?product=%d&offset=%d', (int) $request['product'], (int) $request['offset'] ) );
		$ok     = 200 === $answer['status'] && is_array( $answer['body'] );
		$response = new WP_REST_Response( $ok ? $answer['body'] : array( 'reviews' => array(), 'total' => 0 ), $ok ? 200 : 502 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	public static function report( WP_REST_Request $request ): WP_REST_Response {
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : array();
		// A field no person sees or fills in. Whoever fills it in is a
		// program; it gets the same answer as everyone, and nothing is sent.
		if ( isset( $body['website'] ) && '' !== $body['website'] ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}
		if ( ! isset( $body['reviewId'] ) || ! is_int( $body['reviewId'] ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 400 );
		}
		$answer = Service::shop_request( 'POST', 'reports', array( 'reviewId' => $body['reviewId'], 'reason' => is_string( $body['reason'] ?? null ) ? $body['reason'] : '' ) );
		if ( 0 === $answer['status'] ) {
			return new WP_REST_Response( array( 'ok' => false ), 502 );
		}
		return new WP_REST_Response( array( 'ok' => 200 === $answer['status'] ), 200 === $answer['status'] ? 200 : 404 );
	}
}
