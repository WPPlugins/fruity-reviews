<?php
/**
 * Reports to the service wait here until they are taken (decision W1: the
 * plugin calls, the service never calls the shop).
 *
 * The outbox is WooCommerce's Action Scheduler: it runs the reports in the
 * background, after the request that caused them, and keeps a record of
 * each run under WooCommerce > Status > Scheduled Actions.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Records events about orders and hands them to the service.
 */
final class Outbox {

	public const SHIPPED   = 'orders/shipped';
	public const CANCELLED = 'orders/cancelled';

	/** Hook of the background job, and the group it is listed under. */
	public const HOOK  = 'fruity_reviews_report_order';
	public const GROUP = 'fruity-reviews';

	/** Seconds until a report the service did not take is tried again. */
	public const RETRY_AFTER = 300;

	/**
	 * After this long a report is given up. The service gives up an
	 * unanswered order check after three days as well: an invitation weeks
	 * late is worse than none (CHANGELOG 2026-10-09).
	 */
	public const GIVE_UP_AFTER = 3 * DAY_IN_SECONDS;

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'deliver' ), 10, 1 );
	}

	/**
	 * Notes an event for the background job. Nothing is noted while the shop
	 * is not connected: nothing leaves the shop before the merchant connects
	 * it (decision W2), and orders from before that would be refused by the
	 * service anyway (start date, briefing chapter 4).
	 *
	 * Only the order's ID and number are kept, no personal data.
	 */
	public static function record( string $path, WC_Order $order ): void {
		if ( ! Plugin::is_connected() ) {
			return;
		}
		as_enqueue_async_action(
			self::HOOK,
			array(
				array(
					'path'     => $path,
					'order_id' => $order->get_id(),
					// Kept for a cancellation: the order may be gone when it is sent.
					'order_ref' => (string) $order->get_order_number(),
					'since'    => time(),
				),
			),
			self::GROUP
		);
	}

	/**
	 * The background job: builds the report and hands it to the service. Not
	 * taken means: try again later, until GIVE_UP_AFTER.
	 *
	 * @param array{path: string, order_id: int, order_ref: string, since: int} $event The event noted by record().
	 */
	public static function deliver( $event ): void {
		if ( ! is_array( $event ) || ! isset( $event['path'], $event['order_ref'] ) ) {
			return;
		}
		$body = self::body( $event );
		if ( null === $body ) {
			return;
		}
		if ( true === self::send( (string) $event['path'], $body ) ) {
			return;
		}
		if ( time() - (int) ( $event['since'] ?? 0 ) >= self::GIVE_UP_AFTER ) {
			return;
		}
		as_schedule_single_action( time() + self::RETRY_AFTER, self::HOOK, array( $event ), self::GROUP );
	}

	/**
	 * What goes to the service for an event, or null if there is nothing to
	 * report (a shipped order without mail address or products, or one that
	 * no longer exists).
	 *
	 * @param array{path: string, order_id: int, order_ref: string} $event The event.
	 * @return array<string, mixed>|null
	 */
	public static function body( array $event ): ?array {
		if ( self::CANCELLED === $event['path'] ) {
			return array( 'orderRef' => (string) $event['order_ref'] );
		}
		$order = wc_get_order( (int) $event['order_id'] );
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		$report = Orders::shipped_report( $order );
		return isset( $report['skipped'] ) ? null : $report;
	}

	/**
	 * Hands a report to the service. The service plans an invitation only
	 * for products it knows, so a changed product list goes first. The
	 * filter lets tests take the report instead of the service.
	 *
	 * @param string               $path Path below the shop in the service's interface.
	 * @param array<string, mixed> $body The report.
	 * @return bool True when the service took it.
	 */
	private static function send( string $path, array $body ): bool {
		$taken = apply_filters( 'fruity_reviews_send_to_service', null, $path, $body );
		if ( null !== $taken ) {
			return true === $taken;
		}
		if ( self::SHIPPED === $path && ! Sync::send_products_if_changed() ) {
			return false;
		}
		return 200 === Service::shop_request( 'POST', $path, $body )['status'];
	}
}
