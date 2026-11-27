<?php
/**
 * Backfill on the page "Invitations": review requests for orders from before
 * the start date, asked once by the merchant. Counterpart of
 * fruity-reviews-dev/app/routes/app.vergangene.tsx; every sending rule, the
 * consent requirement and the spreading over days are the service's part
 * (dienst/src/versand/planung.ts, planPastOrders).
 *
 * When they go out the merchant chooses here: now or at a start, all at once
 * or spread over some days, optionally only in business hours in the site's
 * time zone. The service hands out the times (dienst/src/versand/zeitplan.ts);
 * the plugin only sends what was chosen.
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

	/** Limits of the service (dienst/src/versand/zeitplan.ts). */
	private const MAX_SPREAD_DAYS = 30;
	private const MAX_START_DAYS  = 60;

	/** What the form starts with. */
	private const DEFAULT_SCHEDULE = array(
		'when'          => 'now',
		'start_at'      => '',
		'spread'        => 'once',
		'spread_days'   => 7,
		'hours'         => false,
		'hours_from'    => 9,
		'hours_to'      => 17,
		'weekdays_only' => true,
	);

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
		echo '<p>' . esc_html__( 'Orders from before the start date get no invitation on their own. Here you ask them once: with “All buyers” and your confirmation every customer, otherwise only customers with a provable consent; every order at most once, at most 50 invitations per day, unsubscribes and the blocklist still apply. Review requests for purchases more than a year ago are never sent.', 'fruity-reviews' ) . '</p>';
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
			echo '<div class="notice notice-success inline"><p>' . esc_html( sprintf( _n( '%s invitation is scheduled. Its state shows above.', '%s invitations are scheduled. The state of each one shows above.', $planned, 'fruity-reviews' ), number_format_i18n( $planned ) ) );
			if ( ! empty( $state['first'] ) ) {
				/* translators: 1: date and time of the first invitation, 2: of the last */
				echo ' ' . esc_html( sprintf( __( 'The first goes out on %1$s, the last on %2$s.', 'fruity-reviews' ), Admin::date_time( (string) $state['first'] ), Admin::date_time( (string) ( $state['last'] ?? $state['first'] ) ) ) );
			}
			echo '</p></div>';
			$state = null;
		}

		$until    = strtotime( $start );
		$schedule = array_merge( self::DEFAULT_SCHEDULE, (array) ( $state['schedule'] ?? array() ) );
		Admin::form_start( self::ACTION, array( 'op' => 'preview' ) );
		echo '<p><label>' . esc_html__( 'Ask orders from', 'fruity-reviews' ) . ' ';
		echo '<input type="date" name="from" required min="' . esc_attr( gmdate( 'Y-m-d', time() - self::MAX_DAYS * DAY_IN_SECONDS ) ) . '" max="' . esc_attr( gmdate( 'Y-m-d', ( false === $until ? time() : $until ) - DAY_IN_SECONDS ) ) . '" value="' . esc_attr( (string) ( $state['from'] ?? '' ) ) . '"></label></p>';
		self::render_schedule_fields( $schedule );
		echo '<p>';
		submit_button( __( 'Preview', 'fruity-reviews' ), 'secondary', 'submit', false );
		echo '</p></form>';

		if ( null !== $state && 'preview' === ( $state['step'] ?? '' ) ) {
			self::render_preview( $state );
		}
	}

	/**
	 * When the invitations go out: start, spreading, business hours.
	 *
	 * @param array<string, mixed> $s The values to show.
	 */
	private static function render_schedule_fields( array $s ): void {
		$zone = wp_timezone_string();
		echo '<fieldset class="fruity-reviews-schedule"><legend class="screen-reader-text">' . esc_html__( 'When the invitations go out', 'fruity-reviews' ) . '</legend>';
		echo '<p><strong>' . esc_html__( 'When the invitations go out', 'fruity-reviews' ) . '</strong></p>';
		echo '<p><label><input type="radio" name="when" value="now"' . checked( 'now', $s['when'], false ) . '> ' . esc_html__( 'Starting now', 'fruity-reviews' ) . '</label><br>';
		echo '<label><input type="radio" name="when" value="at"' . checked( 'at', $s['when'], false ) . '> ' . esc_html__( 'Starting at', 'fruity-reviews' ) . '</label> ';
		echo '<input type="datetime-local" name="start_at" min="' . esc_attr( wp_date( 'Y-m-d\TH:i' ) ) . '" max="' . esc_attr( wp_date( 'Y-m-d\TH:i', time() + self::MAX_START_DAYS * DAY_IN_SECONDS ) ) . '" value="' . esc_attr( (string) $s['start_at'] ) . '" aria-label="' . esc_attr__( 'Start', 'fruity-reviews' ) . '"></p>';
		echo '<p><label><input type="radio" name="spread" value="once"' . checked( 'once', $s['spread'], false ) . '> ' . esc_html__( 'All at the start, at most 50 a day', 'fruity-reviews' ) . '</label><br>';
		echo '<label><input type="radio" name="spread" value="days"' . checked( 'days', $s['spread'], false ) . '> ' . esc_html__( 'Spread evenly over', 'fruity-reviews' ) . '</label> ';
		echo '<input type="number" name="spread_days" min="1" max="' . esc_attr( (string) self::MAX_SPREAD_DAYS ) . '" class="small-text" value="' . esc_attr( (string) $s['spread_days'] ) . '" aria-label="' . esc_attr__( 'Days', 'fruity-reviews' ) . '"> ' . esc_html__( 'days', 'fruity-reviews' ) . '</p>';
		echo '<p><label><input type="checkbox" name="hours" value="1"' . checked( true, (bool) $s['hours'], false ) . '> ' . esc_html__( 'Only in business hours', 'fruity-reviews' ) . '</label>: ';
		echo '<label>' . esc_html__( 'from', 'fruity-reviews' ) . ' <input type="number" name="hours_from" min="0" max="23" class="small-text" value="' . esc_attr( (string) $s['hours_from'] ) . '"></label> ';
		echo '<label>' . esc_html__( 'to', 'fruity-reviews' ) . ' <input type="number" name="hours_to" min="1" max="24" class="small-text" value="' . esc_attr( (string) $s['hours_to'] ) . '"> ' . esc_html__( "o'clock", 'fruity-reviews' ) . '</label>, ';
		echo '<label><input type="checkbox" name="weekdays_only" value="1"' . checked( true, (bool) $s['weekdays_only'], false ) . '> ' . esc_html__( 'Monday to Friday only', 'fruity-reviews' ) . '</label></p>';
		/* translators: %s: time zone of the site, e.g. Europe/Berlin */
		echo '<p class="description">' . esc_html( sprintf( __( 'Times in the time zone of this site (%s). Mails go out in runs every five minutes.', 'fruity-reviews' ), $zone ) ) . '</p>';
		echo '</fieldset>';
	}

	/**
	 * The schedule from the form, checked; null if the start is missing or off.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function read_schedule_fields(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in handle() before.
		$s                  = self::DEFAULT_SCHEDULE;
		$s['when']          = isset( $_POST['when'] ) && 'at' === $_POST['when'] ? 'at' : 'now';
		$s['start_at']      = isset( $_POST['start_at'] ) ? sanitize_text_field( wp_unslash( $_POST['start_at'] ) ) : '';
		$s['spread']        = isset( $_POST['spread'] ) && 'days' === $_POST['spread'] ? 'days' : 'once';
		$s['spread_days']   = isset( $_POST['spread_days'] ) ? max( 1, min( self::MAX_SPREAD_DAYS, absint( $_POST['spread_days'] ) ) ) : 7;
		$s['hours']         = ! empty( $_POST['hours'] );
		$s['hours_from']    = isset( $_POST['hours_from'] ) ? min( 23, absint( $_POST['hours_from'] ) ) : 9;
		$s['hours_to']      = isset( $_POST['hours_to'] ) ? max( 1, min( 24, absint( $_POST['hours_to'] ) ) ) : 17;
		$s['weekdays_only'] = ! empty( $_POST['weekdays_only'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( 'at' === $s['when'] && null === self::start_utc( (string) $s['start_at'] ) ) {
			return null;
		}
		if ( $s['hours'] && $s['hours_from'] >= $s['hours_to'] ) {
			return null;
		}
		return $s;
	}

	/** A local "2026-10-04T13:00" of the site's time zone as UTC, or null. */
	private static function start_utc( string $local ): ?string {
		$date = \DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i', $local, wp_timezone() );
		return false === $date ? null : $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * The schedule as the service reads it.
	 *
	 * @param array<string, mixed> $s From read_schedule_fields().
	 * @return array<string, mixed>
	 */
	private static function service_schedule( array $s ): array {
		$out = array( 'timeZone' => wp_timezone_string() );
		if ( 'at' === $s['when'] ) {
			$out['start'] = self::start_utc( (string) $s['start_at'] );
		}
		if ( 'days' === $s['spread'] ) {
			$out['spreadDays'] = (int) $s['spread_days'];
		}
		if ( $s['hours'] ) {
			$out['hours'] = array( 'from' => (int) $s['hours_from'], 'to' => (int) $s['hours_to'], 'weekdaysOnly' => (bool) $s['weekdays_only'] );
		}
		return $out;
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
		if ( ! empty( $state['first'] ) ) {
			$first = Admin::date_time( (string) $state['first'] );
			$last  = Admin::date_time( (string) ( $state['last'] ?? $state['first'] ) );
			/* translators: 1: date and time of the first invitation, 2: of the last */
			echo '<p>' . esc_html( $first === $last ? sprintf( __( 'They go out on %s.', 'fruity-reviews' ), $first ) : sprintf( __( 'The first goes out on %1$s, the last on %2$s.', 'fruity-reviews' ), $first, $last ) ) . '</p>';
			echo '<p class="description">' . esc_html__( 'A customer who got an invitation in the last 30 days is asked only after that, so single invitations can come later.', 'fruity-reviews' ) . '</p>';
		}
		echo '<p>' . esc_html__( 'Nothing is stored yet. “Schedule invitations” schedules them for good, at these times.', 'fruity-reviews' ) . '</p>';
		$schedule = array_merge( self::DEFAULT_SCHEDULE, (array) ( $state['schedule'] ?? array() ) );
		$hidden   = array( 'op' => 'commit', 'from' => (string) ( $state['from'] ?? '' ) );
		foreach ( $schedule as $name => $value ) {
			if ( is_bool( $value ) ) {
				if ( $value ) {
					$hidden[ $name ] = '1';
				}
			} else {
				$hidden[ $name ] = (string) $value;
			}
		}
		Admin::form_start( self::ACTION, $hidden );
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
		$schedule = self::read_schedule_fields();
		if ( null === $schedule ) {
			Admin::back( 'invitations', array( 'problem' => 'past_schedule' ) );
		}

		// With "all buyers" and the merchant's declaration the service writes to every past order (entscheidungen.md, Nr. 24).
		$all_buyers = 'all' === ( $settings['audience'] ?? null ) && ! empty( $settings['allResponsibility']['confirmed'] );
		$collected  = Orders::past_reports( $from_time, (int) $start, $all_buyers );
		$summary   = array(
			'step'      => $op,
			'from'      => $from,
			'received'  => 0,
			'planned'   => 0,
			'skipped'   => array(),
			'truncated' => $collected['truncated'],
			'schedule'  => $schedule,
			'first'     => null,
			'last'      => null,
		);
		foreach ( $collected['left_out'] as $reason => $count ) {
			if ( $count > 0 ) {
				$summary['skipped'][ $reason ] = $count;
			}
			$summary['received'] += $count;
		}
		foreach ( array_chunk( $collected['orders'], self::CHUNK ) as $chunk ) {
			$sent = Service::shop_request( 'POST', 'orders/past', array( 'orders' => $chunk, 'schedule' => self::service_schedule( $schedule ) ) + ( 'commit' === $op ? array( 'commit' => true ) : array() ) );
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
			foreach ( array( 'first', 'last' ) as $end ) {
				$time = isset( $part[ $end ] ) && is_string( $part[ $end ] ) ? $part[ $end ] : null;
				if ( null !== $time && ( null === $summary[ $end ] || ( 'first' === $end ? $time < $summary[ $end ] : $time > $summary[ $end ] ) ) ) {
					$summary[ $end ] = $time;
				}
			}
		}
		set_transient( self::transient_key(), $summary, 15 * MINUTE_IN_SECONDS );
		Admin::back( 'invitations' );
	}
}
