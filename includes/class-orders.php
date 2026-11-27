<?php
/**
 * Carries orders from WooCommerce to the central service: shipped, cancelled,
 * refunded (briefing chapter 5, briefing-wordpress.md chapter 3). The service
 * decides whether and when an invitation goes out; this file only translates
 * what WooCommerce reports. Counterpart of
 * fruity-reviews-dev/app/lib/bestellungen.server.ts.
 *
 * Nothing of an order is stored by the plugin. An event in the outbox holds
 * the order's ID and number, and the report is built from the order when it
 * is sent, so it carries the order as it stands then.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

use WC_Order;
use WC_Order_Item_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Listens to WooCommerce and builds the reports the service expects
 * (dienst/src/versand/planung.ts, ShippedOrder).
 */
final class Orders {

	/** Option with the status that counts as "shipped" (decision W3). */
	public const OPTION_TRIGGER = 'fruity_reviews_trigger_status';

	/** The default: WooCommerce sets "completed" once the order is fulfilled. */
	public const DEFAULT_TRIGGER = 'completed';

	/**
	 * Statuses after which the order no longer stands. Partial refunds leave
	 * the status as it is and stop nothing, as with Shopify.
	 */
	public const VOID_STATUSES = array( 'cancelled', 'refunded', 'failed' );

	public static function register(): void {
		add_action( 'woocommerce_order_status_changed', array( self::class, 'status_changed' ), 10, 4 );
		add_action( 'woocommerce_order_fully_refunded', array( self::class, 'gone' ), 10, 1 );
		// Both order stores fire these when an order is trashed or deleted
		// through WooCommerce. A trash straight through WordPress (old post
		// storage) is caught by the check right before sending.
		add_action( 'woocommerce_trash_order', array( self::class, 'gone' ), 10, 1 );
		add_action( 'woocommerce_before_delete_order', array( self::class, 'gone' ), 10, 1 );
	}

	/** The status that counts as "shipped", without the "wc-" prefix. */
	public static function trigger_status(): string {
		$status = (string) get_option( self::OPTION_TRIGGER, self::DEFAULT_TRIGGER );
		return '' === $status ? self::DEFAULT_TRIGGER : $status;
	}

	/**
	 * Statuses a merchant may choose as trigger: all of the shop, except those
	 * before payment and those that end an order.
	 *
	 * @return array<string, string> Status without prefix => label.
	 */
	public static function selectable_statuses(): array {
		$statuses = array();
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$status = 'wc-' === substr( $key, 0, 3 ) ? substr( $key, 3 ) : $key;
			if ( in_array( $status, array_merge( self::VOID_STATUSES, array( 'pending', 'checkout-draft' ) ), true ) ) {
				continue;
			}
			$statuses[ $status ] = $label;
		}
		return $statuses;
	}

	/**
	 * @param int           $order_id Order ID.
	 * @param string        $from     Old status, without prefix.
	 * @param string        $to       New status, without prefix.
	 * @param WC_Order|null $order    The order.
	 */
	public static function status_changed( $order_id, $from, $to, $order = null ): void {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( $to === self::trigger_status() ) {
			Outbox::record( Outbox::SHIPPED, $order );
		} elseif ( in_array( $to, self::VOID_STATUSES, true ) ) {
			Outbox::record( Outbox::CANCELLED, $order );
		}
	}

	/**
	 * The order is fully refunded, trashed or about to be deleted.
	 *
	 * @param int|WC_Order $order_id Order ID (some hooks pass more arguments).
	 */
	public static function gone( $order_id ): void {
		$order = $order_id instanceof WC_Order ? $order_id : wc_get_order( $order_id );
		if ( $order instanceof WC_Order ) {
			Outbox::record( Outbox::CANCELLED, $order );
		}
	}

	/** More than this many past orders are not collected in one backfill run. */
	public const MAX_PAST = 2000;

	/**
	 * The reports for the backfill ("Ask past orders for reviews"): orders in
	 * the trigger status whose order date lies in the period, newest first, as
	 * the service expects them. Which of them get an invitation the service
	 * decides (dienst/src/versand/planung.ts, planPastOrders). Counterpart of
	 * fruity-reviews-dev/app/lib/bestellungen.server.ts, fetchPastOrders.
	 *
	 * @param int  $from       Oldest order date (timestamp, inclusive).
	 * @param int  $until      Youngest order date (timestamp, exclusive).
	 * @param bool $all_buyers The merchant has declared sending to all buyers their responsibility (entscheidungen.md, Nr. 24): orders without consent go out too.
	 * @return array{orders: array<int, array<string, mixed>>, left_out: array{no_email: int, no_consent: int, no_products: int}, truncated: bool}
	 */
	public static function past_reports( int $from, int $until, bool $all_buyers = false ): array {
		$result = array(
			'orders'    => array(),
			'left_out'  => array(
				'no_email'    => 0,
				'no_consent'  => 0,
				'no_products' => 0,
			),
			'truncated' => false,
		);
		for ( $page = 1; ; $page++ ) {
			$orders = wc_get_orders(
				array(
					'status'       => array( self::trigger_status() ),
					'date_created' => $from . '...' . ( $until - 1 ),
					'limit'        => 100,
					'paged'        => $page,
					'orderby'      => 'date',
					'order'        => 'DESC',
				)
			);
			if ( ! is_array( $orders ) || array() === $orders ) {
				return $result;
			}
			foreach ( $orders as $order ) {
				if ( ! $order instanceof WC_Order ) {
					continue;
				}
				$report = self::shipped_report( $order, true, $all_buyers );
				if ( isset( $report['skipped'] ) ) {
					++$result['left_out'][ $report['skipped'] ];
					continue;
				}
				$result['orders'][] = $report;
				if ( count( $result['orders'] ) >= self::MAX_PAST ) {
					$result['truncated'] = true;
					return $result;
				}
			}
		}
	}

	/**
	 * The service's question before an invitation goes out: does the order
	 * still stand? No for cancelled, refunded, failed, trashed and orders
	 * that are gone. Unlike Shopify the shop sees all its orders, so an order
	 * that cannot be found does not stand (briefing-wordpress.md 3.2).
	 */
	public static function still_stands( string $order_number ): bool {
		$order = self::find_by_number( $order_number );
		return $order instanceof WC_Order
			&& ! in_array( $order->get_status(), array_merge( self::VOID_STATUSES, array( 'trash' ) ), true )
			&& ! Consent::unsubscribed( (string) $order->get_billing_email() );
	}

	/**
	 * The order with this number as merchant and customer see it. Without a
	 * plugin for order numbers that is the ID. A plugin that numbers orders
	 * itself can answer through the filter.
	 */
	public static function find_by_number( string $order_number ): ?WC_Order {
		$found = apply_filters( 'fruity_reviews_order_by_number', null, $order_number );
		if ( $found instanceof WC_Order ) {
			return $found;
		}
		if ( ! ctype_digit( $order_number ) ) {
			return null;
		}
		$order = wc_get_order( (int) $order_number );
		return $order instanceof WC_Order && (string) $order->get_order_number() === $order_number ? $order : null;
	}

	/**
	 * The report of a shipped order as the service wants it, or the reason
	 * why there is nothing to report.
	 *
	 * - The order is known by its number as merchant and customer see it
	 *   (plugins for sequential numbers change it), not by its ID.
	 * - Shipped at: when the order was completed, if "completed" is the
	 *   trigger; for any other trigger the moment of the report.
	 * - Lines without a product and lines refunded in full are left out. A
	 *   product bought in two variations counts once, under its parent: the
	 *   product is reviewed, not the variation (briefing chapter 3).
	 * - Mail language: German or English after the site's language; any other
	 *   is left to the default of the service.
	 * - Of the customer only first name and mail address go out.
	 * - While the merchant asks only buyers who agreed, and for past orders
	 *   unless the merchant has declared sending to all buyers their own
	 *   responsibility (the service asks those only with consent otherwise,
	 *   decisions 19 and 24), an order goes out only if its buyer ticked the
	 *   box with it or an earlier order. Without that the service would drop
	 *   it anyway; this way the address does not leave the shop (data
	 *   minimisation, docs/recht/webseite/abgleich.md § 4).
	 *
	 * @param WC_Order $order      The order.
	 * @param bool     $past       Whether it is reported for the backfill.
	 * @param bool     $all_buyers For the backfill: the merchant's declaration for all buyers is given.
	 * @return array<string, mixed>|array{skipped: string}
	 */
	public static function shipped_report( WC_Order $order, bool $past = false, bool $all_buyers = false ): array {
		$email = trim( (string) $order->get_billing_email() );
		if ( '' === $email ) {
			return array( 'skipped' => 'no_email' );
		}
		if ( ( ( $past && ! $all_buyers ) || Consent::only_consented() ) && ! Consent::given_by_buyer( $order ) ) {
			return array( 'skipped' => 'no_consent' );
		}

		$items = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product_id = (int) $item->get_product_id();
			if ( 0 === $product_id ) {
				continue;
			}
			// get_qty_refunded_for_item() is negative.
			if ( (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item( $item->get_id() ) <= 0 ) {
				continue;
			}
			if ( ! isset( $items[ $product_id ] ) ) {
				$variation_id         = (int) $item->get_variation_id();
				$items[ $product_id ] = array(
					'platformProductId' => (string) $product_id,
					'variantRef'        => $variation_id > 0 ? (string) $variation_id : null,
				);
			}
		}
		if ( array() === $items ) {
			return array( 'skipped' => 'no_products' );
		}

		$completed  = $order->get_date_completed();
		$shipped_at = ( self::DEFAULT_TRIGGER === self::trigger_status() && $completed ) ? $completed->getTimestamp() : time();
		$first_name = trim( (string) $order->get_billing_first_name() );
		$language   = strtolower( substr( get_locale(), 0, 2 ) );

		$report = array(
			'orderRef' => (string) $order->get_order_number(),
			'shippedAt' => gmdate( 'Y-m-d\TH:i:s\Z', $shipped_at ),
		);
		if ( 'de' === $language || 'en' === $language ) {
			$report['locale'] = $language;
		}
		$report['customer'] = array(
			'firstName' => '' === $first_name ? null : $first_name,
			'email'     => $email,
		);
		// Only a clear yes counts, as with Shopify's marketing checkbox.
		if ( Consent::given( $order ) ) {
			$report['marketingConsent'] = true;
		}
		if ( Consent::notice_shown( $order ) ) {
			$report['objectionNotice'] = true;
		}
		if ( Consent::unsubscribed( $email ) ) {
			$report['marketingUnsubscribed'] = true;
		}
		$report['items'] = array_values( $items );
		return $report;
	}
}
