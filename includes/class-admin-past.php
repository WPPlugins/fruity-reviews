<?php
/**
 * Backfill on the page "Invitations": review requests for orders from before
 * the start date, asked once by the merchant. Counterpart of
 * fruity-reviews-dev/app/routes/app.vergangene.tsx; every sending rule, the
 * consent requirement and the spreading over days are the service's part
 * (dienst/src/versand/planung.ts, planPastOrders).
 *
 * The orders are collected fresh for the preview and again for the run
 * (class-orders.php, past_reports); nothing of them is stored in the plugin.
 * Only the counts of the last answer wait in a short-lived transient so they
 * survive the redirect after the form.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

/**
 * Section and form "Ask past orders for reviews".
 */
final class Admin_Past {

	public const ACTION = 'fruity_reviews_past';

	/** The service takes at most this many orders per call; more go in further calls. */
	private const CHUNK = 500;

	/** Orders older than this get no invitation (dienst/src/versand/planung.ts, MAX_PAST_DAYS). */
	private const MAX_DAYS = 365;

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	private static function transient_key(): string {
		return 'fruity_reviews_past_' . get_current_user_id();
	}

	/** The reasons of the service, said in the merchant's words. */
	private static function reason_label( string $reason ): string {
		$labels = array(
			'no_consent'           => __( 'without provable consent', 'fruity-reviews' ),
			'too_old'              => __( 'older than a year', 'fruity-reviews' ),
			'known_order'          => __( 'already asked', 'fruity-reviews' ),
			'blocked'              => __( 'address unsubscribed or undeliverable', 'fruity-reviews' ),
			'unsubscribed_in_shop' => __( 'unsubscribed from the shop’s marketing', 'fruity-reviews' ),
			'no_products'          => __( 'no known product', 'fruity-reviews' ),
			'no_email'             => __( 'without a mail address', 'fruity-reviews' ),
			'sending_off'          => __( 'sending switched off', 'fruity-reviews' ),
		);
		return $labels[ $reason ] ?? $reason;
	}

	/** Rendered at the end of the page "Invitations". */
	public static function render(): void {
		$answer = Service::shop_request( 'GET', 'settings' );
		if ( 200 !== $answer['status'] || ! is_array( $answer['body'] ) ) {
			return;
		}
		$settings = (array) $answer['body'];
		$start    = isset( $settings['startDate'] ) && is_string( $settings['startDate'] ) ? $settings['startDate'] : null;

		echo '<h2>' . esc_html__( 'Ask past orders for reviews', 'fruity-reviews' ) . '</h2>';
		// Part of Groß (docs/tarifmodell.md § 1). Always shown: the service decides and refuses outside the tier (guideline 5).
		echo '<p>' . esc_html__( 'Orders from before the start date get no invitation on their own. Here you ask them once: only customers with a provable consent, every order at most once, at most 50 invitations per day, unsubscribes and the blocklist still apply. Review requests for purchases more than a year ago are never sent.', 'fruity-reviews' ) . '</p>';
		if ( empty( $settings['enabled'] ) || null === $start ) {
			echo '<p>' . esc_html__( 'Please finish the setup and switch on sending first.', 'fruity-reviews' ) . '</p>';
			return;
		}
		/* translators: %s: date */
		echo '<p>' . esc_html( sprintf( __( 'Start date: %s. Orders from before it are asked.', 'fruity-reviews' ), Admin::date( $start ) ) ) . '</p>';

		$state = get_transient( self::transient_key() );
		delete_transient( self::transient_key() );
		$state = is_array( $state ) ? $state : null;

		if ( null !== $state && 'commit' === ( $state['step'] ?? '' ) ) {
			$planned = (int) ( $state['planned'] ?? 0 );
			/* translators: %s: number of invitations */
			echo '<div class="notice notice-success inline"><p>' . esc_html( sprintf( _n( '%s invitation is scheduled and goes out over the next days. Its state shows above.', '%s invitations are scheduled and go out spread over the next days. The state of each one shows above.', $planned, 'fruity-reviews' ), number_format_i18n( $planned ) ) ) . '</p></div>';
			$state = null;
		}

		$until = strtotime( $start );
		Admin::form_start( self::ACTION, array( 'op' => 'preview' ) );
		echo '<p><label>' . esc_html__( 'Ask orders from', 'fruity-reviews' ) . ' ';
		echo '<input type="date" name="from" required min="' . esc_attr( gmdate( 'Y-m-d', time() - self::MAX_DAYS * DAY_IN_SECONDS ) ) . '" max="' . esc_attr( gmdate( 'Y-m-d', ( false === $until ? time() : $until ) - DAY_IN_SECONDS ) ) . '" value="' . esc_attr( (string) ( $state['from'] ?? '' ) ) . '"></label> ';
		submit_button( __( 'Preview', 'fruity-reviews' ), 'secondary', 'submit', false );
		echo '</p></form>';

		if ( null !== $state && 'preview' === ( $state['step'] ?? '' ) ) {
			self::render_preview( $state );
		}
	}

	/**
	 * The counts of a preview, and the form that schedules for good.
	 *
	 * @param array<string, mixed> $state What the last preview found.
	 */
	private static function render_preview( array $state ): void {
		$planned = (int) ( $state['planned'] ?? 0 );
		/* translators: 1: number of orders, 2: date, 3: number of invitations */
		echo '<p><strong>' . esc_html( sprintf( __( '%1$s orders found from %2$s on, %3$s invitations would be created.', 'fruity-reviews' ), number_format_i18n( (int) ( $state['received'] ?? 0 ) ), Admin::date( (string) ( $state['from'] ?? '' ) . 'T00:00:00Z' ), number_format_i18n( $planned ) ) ) . '</strong></p>';
		$lines = array();
		foreach ( (array) ( $state['skipped'] ?? array() ) as $reason => $count ) {
			$lines[] = number_format_i18n( (int) $count ) . ' ' . self::reason_label( (string) $reason );
		}
		if ( array() !== $lines ) {
			/* translators: %s: counts with reasons, e.g. "3 without provable consent" */
			echo '<p class="description">' . esc_html( sprintf( __( 'Left without an invitation: %s', 'fruity-reviews' ), implode( ', ', $lines ) ) ) . '</p>';
		}
		if ( ! empty( $state['truncated'] ) ) {
			/* translators: %s: number of orders */
			echo '<p class="description">' . esc_html( sprintf( __( 'More than %s orders lie in this period; only the newest were considered. Older ones stay without an invitation.', 'fruity-reviews' ), number_format_i18n( Orders::MAX_PAST ) ) ) . '</p>';
		}
		if ( $planned <= 0 ) {
			echo '<p>' . esc_html__( 'Not a single invitation would be created, mostly for lack of consent. There is nothing to schedule.', 'fruity-reviews' ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'Nothing is stored yet. “Schedule invitations” schedules them for good; they go out spread over the next days.', 'fruity-reviews' ) . '</p>';
		Admin::form_start( self::ACTION, array( 'op' => 'commit', 'from' => (string) ( $state['from'] ?? '' ) ) );
		submit_button( __( 'Schedule invitations', 'fruity-reviews' ), 'primary', 'submit', false );
		echo '</form>';
	}

	public static function handle(): void {
		Admin::guard();
		check_admin_referer( self::ACTION );
		$op   = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$from = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '';
		if ( ! in_array( $op, array( 'preview', 'commit' ), true ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
			Admin::back( 'invitations', array( 'problem' => 'past_day' ) );
		}

		$answer   = Service::shop_request( 'GET', 'settings' );
		$settings = is_array( $answer['body'] ) ? (array) $answer['body'] : array();
		$start    = isset( $settings['startDate'] ) && is_string( $settings['startDate'] ) ? strtotime( $settings['startDate'] ) : false;
		if ( 200 !== $answer['status'] ) {
			Admin::back( 'invitations', array( 'problem' => 'unreachable' ) );
		}
		if ( empty( $settings['enabled'] ) || false === $start ) {
			Admin::back( 'invitations', array( 'problem' => 'past_off' ) );
		}
		$from_time = strtotime( $from . 'T00:00:00Z' );
		if ( false === $from_time || $from_time >= $start ) {
			Admin::back( 'invitations', array( 'problem' => 'past_day' ) );
		}

		$collected = Orders::past_reports( $from_time, (int) $start );
		$summary   = array(
			'step'      => $op,
			'from'      => $from,
			'received'  => 0,
			'planned'   => 0,
			'skipped'   => array(),
			'truncated' => $collected['truncated'],
		);
		foreach ( $collected['left_out'] as $reason => $count ) {
			if ( $count > 0 ) {
				$summary['skipped'][ $reason ] = $count;
			}
			$summary['received'] += $count;
		}
		foreach ( array_chunk( $collected['orders'], self::CHUNK ) as $chunk ) {
			$sent = Service::shop_request( 'POST', 'orders/past', array( 'orders' => $chunk ) + ( 'commit' === $op ? array( 'commit' => true ) : array() ) );
			if ( 200 !== $sent['status'] || ! is_array( $sent['body'] ) ) {
				Admin::back( 'invitations', array( 'problem' => 403 === $sent['status'] ? 'not_in_tier' : 'unreachable' ) );
			}
			$part                 = (array) $sent['body'];
			$summary['received'] += (int) ( $part['received'] ?? 0 );
			// Merged ones count as scheduled for the merchant: the order joins a waiting mail.
			$summary['planned']  += (int) ( $part['planned'] ?? 0 ) + (int) ( $part['merged'] ?? 0 );
			foreach ( (array) ( $part['skipped'] ?? array() ) as $reason => $count ) {
				$summary['skipped'][ $reason ] = ( $summary['skipped'][ $reason ] ?? 0 ) + (int) $count;
			}
		}
		set_transient( self::transient_key(), $summary, 15 * MINUTE_IN_SECONDS );
		Admin::back( 'invitations' );
	}
}
