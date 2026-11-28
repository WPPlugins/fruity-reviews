<?php
/**
 * What the plugin fetches from the service instead of being called
 * (decision W1; the service side is dienst/src/shop/eingang.ts), and the
 * product list the service needs to plan invitations.
 *
 * Runs every five minutes in the background (Action Scheduler) and each
 * time the merchant opens the plugin's page.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

use WC_Order;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Product list, inbox, answers.
 */
final class Sync {

	public const HOOK  = 'fruity_reviews_sync';
	public const EVERY = 300;

	/** Set when products changed; the next run sends the product list. */
	public const OPTION_PRODUCTS_CHANGED = 'fruity_reviews_products_changed';

	/** Whether WooCommerce's own star fields show our figures ("Anzeige übernehmen", decision W5). */
	public const OPTION_STANDARD_FIELDS = 'fruity_reviews_standard_fields';

	/** Product meta with what the product shows, as the service sends it. */
	public const META_DISPLAY = '_fruity_reviews_display';

	/** Set once the shipped orders were reported again after the MailPoet fix (0.3.11). */
	public const OPTION_REPORTED_AGAIN = 'fruity_reviews_reported_again_0311';

	/** How far back that goes: the service plans nothing shipped before the start date anyway. */
	public const REPORT_AGAIN_DAYS = 30;

	/** Products per call when the list is sent. */
	private const PRODUCTS_PER_CALL = 200;

	/** Inbox fetches per run; the service hands out at most 50 products each. */
	private const ROUNDS = 10;

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'woocommerce_new_product', array( self::class, 'mark_products_changed' ) );
		add_action( 'woocommerce_update_product', array( self::class, 'mark_products_changed' ) );
		add_action( 'woocommerce_delete_product', array( self::class, 'mark_products_changed' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ) );
	}

	public static function mark_products_changed(): void {
		update_option( self::OPTION_PRODUCTS_CHANGED, 'yes', false );
	}

	public static function schedule(): void {
		if ( false === as_has_scheduled_action( self::HOOK, array(), Outbox::GROUP ) ) {
			as_schedule_recurring_action( time() + 60, self::EVERY, self::HOOK, array(), Outbox::GROUP );
		}
	}

	public static function unschedule(): void {
		as_unschedule_all_actions( self::HOOK, array(), Outbox::GROUP );
	}

	/** Keeps the background run in place while connected, e.g. after a restore. */
	public static function ensure_scheduled(): void {
		if ( null !== Connection::get() && function_exists( 'as_has_scheduled_action' ) ) {
			self::schedule();
		}
	}

	/** Set by an inbox round that changed what a product shows. */
	private static bool $display_changed = false;

	/**
	 * One run: product list if changed, then the inbox until it is empty.
	 * If what a product shows changed, the page cache is emptied once at the
	 * end (class-cache.php): the display is written to the post meta
	 * directly, which no cache plugin notices, so visitors would see the old
	 * stars until the cache runs out.
	 */
	public static function run(): void {
		if ( null === Connection::get() ) {
			return;
		}
		self::send_products_if_changed();
		self::report_again_once();
		self::$display_changed = false;
		for ( $round = 0; $round < self::ROUNDS; $round++ ) {
			if ( ! self::inbox_round() ) {
				break;
			}
		}
		if ( self::$display_changed ) {
			self::$display_changed = false;
			Cache::purge_all();
		}
	}

	/**
	 * Once after the update to 0.3.11: reports the orders shipped in the last
	 * REPORT_AGAIN_DAYS again. Before, a buyer who had not ticked MailPoet's
	 * newsletter box was reported as unsubscribed (class-consent.php), and
	 * the service planned no invitation. The service plans an order at most
	 * once and nothing shipped before the start date, so reporting again is
	 * safe; it is the same report the shop sends on shipping.
	 */
	public static function report_again_once(): void {
		if ( 'yes' === get_option( self::OPTION_REPORTED_AGAIN ) ) {
			return;
		}
		update_option( self::OPTION_REPORTED_AGAIN, 'yes', false );
		$orders = wc_get_orders(
			array(
				'status'        => array( Orders::trigger_status() ),
				'date_modified' => '>' . ( time() - self::REPORT_AGAIN_DAYS * DAY_IN_SECONDS ),
				'limit'         => 500,
			)
		);
		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			if ( $order instanceof WC_Order ) {
				Outbox::record( Outbox::SHIPPED, $order );
			}
		}
	}

	/**
	 * Sends the product list when products changed. The service plans an
	 * invitation only for products it knows, so this runs before an order
	 * is reported too (class-outbox.php).
	 *
	 * @return bool False if the service did not take it.
	 */
	public static function send_products_if_changed(): bool {
		if ( 'yes' !== get_option( self::OPTION_PRODUCTS_CHANGED ) ) {
			return true;
		}
		$page = 1;
		do {
			$products = wc_get_products(
				array(
					'type'   => array_keys( wc_get_product_types() ),
					'status' => array( 'publish', 'private', 'draft', 'pending' ),
					'limit'  => self::PRODUCTS_PER_CALL,
					'page'   => $page,
					'return' => 'objects',
				)
			);
			if ( array() === $products ) {
				break;
			}
			$answer = Service::shop_request( 'PUT', 'products', array_map( array( self::class, 'product' ), $products ) );
			if ( 200 !== $answer['status'] ) {
				return false;
			}
			$page++;
		} while ( count( $products ) === self::PRODUCTS_PER_CALL );
		delete_option( self::OPTION_PRODUCTS_CHANGED );
		return true;
	}

	/** A product as the service keeps it (dienst/src/api.ts, isProduct). */
	private static function product( WC_Product $product ): array {
		$image = $product->get_image_id() ? wp_get_attachment_image_url( (int) $product->get_image_id(), 'woocommerce_thumbnail' ) : false;
		return array(
			'platformProductId' => (string) $product->get_id(),
			'name'              => $product->get_name(),
			'sku'               => '' === $product->get_sku() ? null : $product->get_sku(),
			'link'              => (string) get_permalink( $product->get_id() ),
			'imageUrl'          => $image ? $image : null,
		);
	}

	/**
	 * Fetches the inbox once, takes it over, says so.
	 *
	 * @return bool True if there is more to fetch.
	 */
	private static function inbox_round(): bool {
		$answer = Service::shop_request( 'GET', 'inbox' );
		if ( 200 !== $answer['status'] || ! is_array( $answer['body'] ) ) {
			return false;
		}
		$inbox = $answer['body'];

		update_option( Consent::OPTION_ASK, ! empty( $inbox['settings']['askConsent'] ) ? 'yes' : 'no' );
		update_option( Consent::OPTION_NOTICE, ! empty( $inbox['settings']['showObjectionNotice'] ) ? 'yes' : 'no' );
		$address = $inbox['settings']['address'] ?? null;
		if ( 'du' === $address || 'sie' === $address ) {
			update_option( Plugin::OPTION_ADDRESS, $address );
		} else {
			delete_option( Plugin::OPTION_ADDRESS );
		}
		update_option( self::OPTION_STANDARD_FIELDS, ! empty( $inbox['standardFields'] ) ? 'yes' : 'no' );
		// The accent colour of the settings, for stars and bars at the products.
		$accent = sanitize_hex_color( (string) ( $inbox['settings']['accent'] ?? '' ) );
		if ( $accent ) {
			update_option( Display::OPTION_ACCENT, $accent );
		} else {
			delete_option( Display::OPTION_ACCENT );
		}

		$taken = array();
		foreach ( (array) ( $inbox['display'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['platformProductId'], $item['changedAt'] ) ) {
				continue;
			}
			$product_id = (int) $item['platformProductId'];
			// Written to the post directly, not through the product object:
			// saving the product would mark the product list as changed.
			if ( $product_id > 0 && get_post( $product_id ) ) {
				if ( null === ( $item['display'] ?? null ) ) {
					delete_post_meta( $product_id, self::META_DISPLAY );
				} else {
					update_post_meta( $product_id, self::META_DISPLAY, wp_slash( wp_json_encode( $item['display'] ) ) );
				}
				self::$display_changed = true;
			}
			// Also a product the shop no longer has: nothing left to show.
			$taken[] = array( 'platformProductId' => (string) $item['platformProductId'], 'changedAt' => (string) $item['changedAt'] );
		}

		$answers = array();
		foreach ( (array) ( $inbox['orderChecks'] ?? array() ) as $order_ref ) {
			if ( is_string( $order_ref ) && '' !== $order_ref ) {
				$answers[] = array( 'orderRef' => $order_ref, 'state' => Orders::still_stands( $order_ref ) ? 'valid' : 'void' );
			}
		}

		if ( array() !== $taken || array() !== $answers ) {
			Service::shop_request( 'POST', 'inbox', array( 'display' => $taken, 'orderChecks' => $answers ) );
		}
		return ! empty( $inbox['more'] );
	}
}
