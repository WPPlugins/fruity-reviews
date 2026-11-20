<?php
/**
 * WooCommerce's own review request (beta "Customer review request", since
 * 10.8) must never run next to ours: the customer would get two requests for
 * the same order (briefing-wordpress.md chapter 3.4).
 *
 * WooCommerce asks the filter once, when an order is completed, and then
 * schedules its mail. So the filter covers every order completed while the
 * shop is connected, and on connecting the mails already scheduled are taken
 * back.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps WooCommerce's review request mail quiet while the shop is connected.
 */
final class Review_Request {

	/** WooCommerce's job for its mail (Internal\OrderReviews\Scheduler::ACTION_HOOK in 11.2.1). */
	public const WOOCOMMERCE_HOOK = 'woocommerce_send_review_request';

	public static function register(): void {
		// Late, so that no other plugin (Germanized hooks the same filter)
		// turns it back on.
		add_filter( 'woocommerce_should_send_review_request', array( self::class, 'should_send' ), PHP_INT_MAX, 1 );
	}

	/**
	 * @param bool $should_send WooCommerce's answer so far.
	 */
	public static function should_send( $should_send ): bool {
		return Plugin::is_connected() ? false : (bool) $should_send;
	}

	/**
	 * Takes back WooCommerce's review mails that are scheduled but not sent.
	 * Called when the shop gets connected.
	 *
	 * @return int How many were taken back.
	 */
	public static function withdraw_scheduled(): int {
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => self::WOOCOMMERCE_HOOK,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			),
			'ids'
		);
		as_unschedule_all_actions( self::WOOCOMMERCE_HOOK );
		return count( $pending );
	}
}
