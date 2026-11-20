<?php
/**
 * The plan, on the overview (docs/tarifmodell.md): Gratis, Mittel 14 € and
 * Groß 29 € a month plus VAT, no minimum term, or 140 € and 290 € a year
 * (two months free, runs a year and renews), paid through Stripe; a new
 * shop tests Mittel for 14 days without payment details. The service keeps
 * tier, test and subscription (dienst/src/stufe/stufe.ts,
 * dienst/src/abrechnung/stripe.ts); this page shows them and leads to
 * Stripe's pages. No payment data passes through this site.
 *
 * Without a subscription the shop sends on Gratis: nothing stops for lack
 * of a plan, only the month's number of invitations is smaller.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

/**
 * Plan box and the two ways to Stripe.
 */
final class Admin_Billing {

	public const CHECKOUT_ACTION = 'fruity_reviews_checkout';
	public const PORTAL_ACTION   = 'fruity_reviews_portal';

	/** The only addresses this page sends the merchant to: Stripe's payment page and customer portal. */
	private const STRIPE_HOSTS = array( 'checkout.stripe.com', 'billing.stripe.com' );

	/** The tiers a merchant can book here, with their price plus VAT a month and a year. */
	private const BOOKABLE = array(
		'mittel' => array(
			'monat' => 14,
			'jahr'  => 140,
		),
		'gross'  => array(
			'monat' => 29,
			'jahr'  => 290,
		),
	);

	/** Where the tiers are compared in full. */
	private const PRICE_PAGE = 'https://fruity-reviews.de/preis';

	public static function register(): void {
		add_action( 'admin_post_' . self::CHECKOUT_ACTION, array( self::class, 'checkout' ) );
		add_action( 'admin_post_' . self::PORTAL_ACTION, array( self::class, 'portal' ) );
	}

	/** The name of a tier as the merchant reads it. */
	public static function tier_name( string $tier ): string {
		switch ( $tier ) {
			case 'mittel':
				return __( 'Mittel', 'fruity-reviews' );
			case 'gross':
				return __( 'Groß', 'fruity-reviews' );
			default:
				return __( 'Gratis', 'fruity-reviews' );
		}
	}

	/**
	 * The plan box of the overview. Returns true: since the tiers, sending
	 * never waits for a plan (kept for the setup list's signature).
	 */
	public static function render(): bool {
		$answer = Service::shop_request( 'GET', 'billing' );
		$state  = is_array( $answer['body'] ) ? $answer['body'] : array();
		$tier   = is_array( $state['tier'] ?? null ) ? $state['tier'] : null;
		if ( 200 !== $answer['status'] || null === $tier ) {
			return true;
		}
		self::return_notice();
		echo '<h2>' . esc_html__( 'Plan', 'fruity-reviews' ) . '</h2>';
		self::render_tier( $tier );
		self::render_allowance( $tier );

		$configured = ! empty( $state['configured'] );
		$status     = (string) ( $state['status'] ?? 'none' );
		$running    = in_array( $status, array( 'active', 'past_due', 'trialing' ), true );
		$ends       = ! empty( $state['cancelAtPeriodEnd'] );
		$booked     = (string) ( $tier['booked'] ?? 'gratis' );
		$yearly     = 'jahr' === ( $state['intervall'] ?? 'monat' );
		if ( $running ) {
			$price = self::BOOKABLE[ $booked ][ $yearly ? 'jahr' : 'monat' ] ?? 14;
			$until = Admin::date( $state['periodEnd'] ?? null );
			if ( 'past_due' === $status ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The last payment did not go through. Stripe tries again in the next days. Please check the payment method; if no payment succeeds, the shop goes back to Gratis.', 'fruity-reviews' ) . '</p></div>';
			} elseif ( $ends ) {
				/* translators: 1: tier name, 2: date */
				echo '<p>' . esc_html( sprintf( __( '%1$s is cancelled and ends on %2$s. After that the shop goes on with Gratis.', 'fruity-reviews' ), self::tier_name( $booked ), $until ) ) . '</p>';
			} elseif ( $yearly ) {
				/* translators: 1: tier name, 2: price in euros, 3: date */
				echo '<p>' . esc_html( sprintf( __( '%1$s, %2$s € a year plus VAT. The year renews on %3$s unless you cancel before.', 'fruity-reviews' ), self::tier_name( $booked ), number_format_i18n( $price ), $until ) ) . '</p>';
			} else {
				/* translators: 1: tier name, 2: price in euros, 3: date */
				echo '<p>' . esc_html( sprintf( __( '%1$s, %2$s € a month plus VAT. Next payment on %3$s.', 'fruity-reviews' ), self::tier_name( $booked ), number_format_i18n( $price ), $until ) ) . '</p>';
			}
		} elseif ( $configured ) {
			echo '<p>' . esc_html__( 'Monthly: no minimum term, cancel any time. Yearly: two months free, runs one year and renews unless you cancel before. Payment through Stripe. For businesses only, private persons cannot book.', 'fruity-reviews' ) . '</p>';
			foreach ( self::BOOKABLE as $choice => $prices ) {
				Admin::form_start( self::CHECKOUT_ACTION, array( 'stufe' => $choice ) );
				echo '<p>';
				/* translators: 1: tier name, 2: price in euros */
				echo '<button type="submit" name="intervall" value="monat" class="button ' . ( 'mittel' === $choice ? 'button-primary' : 'button-secondary' ) . '">' . esc_html( sprintf( __( 'Book %1$s, %2$s € a month', 'fruity-reviews' ), self::tier_name( $choice ), number_format_i18n( $prices['monat'] ) ) ) . '</button> ';
				/* translators: 1: tier name, 2: price in euros */
				echo '<button type="submit" name="intervall" value="jahr" class="button button-secondary">' . esc_html( sprintf( __( 'Book %1$s yearly, %2$s € a year', 'fruity-reviews' ), self::tier_name( $choice ), number_format_i18n( $prices['jahr'] ) ) ) . '</button>';
				echo '</p></form>';
			}
		}
		echo '<p class="description"><a href="' . esc_url( self::PRICE_PAGE ) . '" target="_blank" rel="noopener">' . esc_html__( 'What each tier includes', 'fruity-reviews' ) . '</a></p>';
		if ( ! empty( $state['portal'] ) ) {
			Admin::form_start( self::PORTAL_ACTION );
			echo '<p>';
			submit_button( __( 'Manage subscription', 'fruity-reviews' ), 'secondary', 'submit', false );
			echo '</p><p class="description">' . esc_html__( 'Change between Mittel and Groß or between monthly and yearly, payment method, invoices and cancellation, at Stripe.', 'fruity-reviews' ) . '</p>';
			echo '</form>';
		}
		return true;
	}

	/** Which tier the shop has now, and the test if it runs. */
	private static function render_tier( array $tier ): void {
		$test = is_array( $tier['test'] ?? null ) ? $tier['test'] : null;
		if ( null !== $test && ! empty( $test['active'] ) ) {
			/* translators: 1: date, 2: invitations sent, 3: invitations allowed */
			echo '<p>' . esc_html( sprintf( __( 'You are testing Mittel until %1$s, without payment details: %2$s of %3$s invitations used. After that the shop goes on with Gratis, unless you book.', 'fruity-reviews' ), Admin::date( $test['endsAt'] ?? null ), number_format_i18n( (int) ( $test['used'] ?? 0 ) ), number_format_i18n( (int) ( $test['limit'] ?? 0 ) ) ) ) . '</p>';
			return;
		}
		/* translators: %s: tier name */
		echo '<p>' . esc_html( sprintf( __( 'Your tier: %s.', 'fruity-reviews' ), self::tier_name( (string) ( $tier['effective'] ?? 'gratis' ) ) ) ) . '</p>';
	}

	/** The month's invitations against the limit, with a notice at 70 % and at the limit. */
	private static function render_allowance( array $tier ): void {
		$a = is_array( $tier['allowance'] ?? null ) ? $tier['allowance'] : array();
		if ( 'month' !== ( $a['kind'] ?? '' ) ) {
			if ( ! empty( $a['full'] ) ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The test\'s invitations are used up. Further invitations wait until you book Mittel or Groß; an invitation that has waited 30 days is dropped.', 'fruity-reviews' ) . '</p></div>';
			}
			return;
		}
		$used  = (int) ( $a['used'] ?? 0 );
		$limit = (int) ( $a['limit'] ?? 0 );
		/* translators: 1: invitations sent, 2: invitations included */
		echo '<p>' . esc_html( sprintf( __( 'This month: %1$s of %2$s invitations.', 'fruity-reviews' ), number_format_i18n( $used ), number_format_i18n( $limit ) ) ) . '</p>';
		if ( ! empty( $a['full'] ) ) {
			$text = empty( $a['stops'] )
				? __( 'The month\'s invitations are used up. Sending goes on; we will contact you with an offer.', 'fruity-reviews' )
				: __( 'The month\'s invitations are used up. Further invitations wait until next month or go out at once when you upgrade; an invitation that has waited 30 days is dropped.', 'fruity-reviews' );
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $text ) . '</p></div>';
		} elseif ( ! empty( $a['warn'] ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'More than 70 % of this month\'s invitations are used.', 'fruity-reviews' ) . '</p></div>';
		}
	}

	/** After Stripe's pages: ?billing=done, cancelled or portal. */
	private static function return_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects a notice.
		$back = isset( $_GET['billing'] ) ? sanitize_key( wp_unslash( $_GET['billing'] ) ) : '';
		if ( 'done' === $back ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Thank you. Stripe confirms the subscription to us within a few moments; reload this page if it does not show yet.', 'fruity-reviews' ) . '</p></div>';
		} elseif ( 'cancelled' === $back ) {
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'No plan was chosen.', 'fruity-reviews' ) . '</p></div>';
		}
	}

	public static function checkout(): void {
		Admin::guard();
		check_admin_referer( self::CHECKOUT_ACTION );
		$choice   = isset( $_POST['stufe'] ) ? sanitize_key( wp_unslash( $_POST['stufe'] ) ) : '';
		$interval = isset( $_POST['intervall'] ) ? sanitize_key( wp_unslash( $_POST['intervall'] ) ) : '';
		self::to_stripe(
			'billing/checkout',
			array(
				'stufe'     => isset( self::BOOKABLE[ $choice ] ) ? $choice : 'mittel',
				'intervall' => 'jahr' === $interval ? 'jahr' : 'monat',
			)
		);
	}

	public static function portal(): void {
		Admin::guard();
		check_admin_referer( self::PORTAL_ACTION );
		self::to_stripe( 'billing/portal' );
	}

	/** Asks the service for the address at Stripe and sends the merchant there. */
	private static function to_stripe( string $path, array $body = array() ): void {
		$answer = Service::shop_request( 'POST', $path, $body );
		$body   = is_array( $answer['body'] ) ? $answer['body'] : array();
		$url    = (string) ( $body['url'] ?? '' );
		if ( 200 === $answer['status'] && 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) && in_array( wp_parse_url( $url, PHP_URL_HOST ), self::STRIPE_HOSTS, true ) ) {
			// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- an address at Stripe, checked above.
			wp_redirect( $url );
			exit;
		}
		Admin::back( '', array( 'problem' => (string) ( $body['error'] ?? 'unreachable' ) ) );
	}
}
