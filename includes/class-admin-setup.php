<?php
/**
 * The setup in steps, on the overview (briefing chapter 6,
 * briefing-wordpress.md chapter 8): connect and plan first, then sender,
 * whom to ask, import, a look at the display in the shop, a test mail and
 * switching sending on. Shown until every step is done.
 *
 * Nothing here is stored as "done" except what only the merchant can tell
 * (no import wanted, the display looks right); everything else the service
 * reads from what is actually set (dienst/src/haendler/verwaltung.ts,
 * setupState).
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

/**
 * Setup checklist and test mail.
 */
final class Admin_Setup {

	public const ACTION = 'fruity_reviews_setup';

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * The checklist. $live: whether a plan runs (or billing is off).
	 */
	public static function render( bool $live ): void {
		$answer = Service::shop_request( 'GET', 'setup' );
		if ( 200 !== $answer['status'] || ! is_array( $answer['body'] ) ) {
			return;
		}
		$state = $answer['body'];
		$steps = (array) ( $state['steps'] ?? array() );
		if ( ! empty( $state['complete'] ) && $live ) {
			return;
		}
		// The product page opens with the preview, so there is something to look at before the first review.
		$product = Preview::url( self::a_product() );
		// Each step with what settles it in its own line: a link where the
		// merchant does it elsewhere, a button where only the merchant can
		// tell it is done (as the steps of the Shopify app).
		$items = array(
			array( true, __( 'Connect the shop', 'fruity-reviews' ), '', '' ),
			array( ! empty( $steps['sender'] ), __( 'Sender: shop name, reply address and imprint', 'fruity-reviews' ), Admin::url( 'settings' ), '' ),
			array( ! empty( $steps['audience'] ), __( 'Choose whom to ask for a review', 'fruity-reviews' ), Admin::url( 'settings' ), '' ),
			array( ! empty( $steps['import'] ), __( 'Import existing reviews, or skip', 'fruity-reviews' ), Admin::url( 'data' ), 'skip_import' ),
			array( ! empty( $steps['theme'] ), __( 'Check the display at a product', 'fruity-reviews' ), $product, 'display_checked' ),
			array( ! empty( $steps['sending'] ), __( 'Switch sending on', 'fruity-reviews' ), Admin::url( 'settings' ), '' ),
		);
		$button = array(
			'skip_import'     => __( 'No import needed', 'fruity-reviews' ),
			'display_checked' => __( 'The display looks right', 'fruity-reviews' ),
		);
		echo '<h2>' . esc_html__( 'Setup', 'fruity-reviews' ) . '</h2>';
		// One form around the list, the clicked button names the step.
		Admin::form_start( self::ACTION );
		echo '<ol class="fruity-reviews-setup">';
		foreach ( $items as list( $done, $label, $link, $op ) ) {
			$text = '' !== $link && ! $done ? '<a href="' . esc_url( $link ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label );
			$mark = $done ? '<span class="dashicons dashicons-yes" aria-hidden="true"></span> <span class="screen-reader-text">' . esc_html__( 'Done:', 'fruity-reviews' ) . '</span>' : '';
			$tick = '' !== $op && ! $done ? ' <button type="submit" name="op" value="' . esc_attr( $op ) . '" class="button button-small">' . esc_html( $button[ $op ] ) . '</button>' : '';
			echo '<li>' . $mark . $text . $tick . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		echo '</ol></form>';
		self::render_test_mail( (array) ( $state['testMail'] ?? array() ) );
	}

	/**
	 * The test mail as a step of its own, with its own form: Enter in the
	 * address field sends the test mail and nothing else.
	 *
	 * @param array $test What the service says about the test mail.
	 */
	private static function render_test_mail( array $test ): void {
		echo '<h3>' . esc_html__( 'Test mail to yourself', 'fruity-reviews' ) . '</h3>';
		echo '<p>' . esc_html__( 'This is what the invitation your customers get looks like. This step is optional.', 'fruity-reviews' ) . '</p>';
		if ( empty( $test['available'] ) ) {
			echo '<p>' . esc_html__( 'Sending mail is not connected yet. As soon as it runs, you can send a test mail here.', 'fruity-reviews' ) . '</p>';
		} else {
			Admin::form_start( self::ACTION );
			// Prefilled with the address of who is logged in.
			echo '<p><label for="fr-test-to">' . esc_html__( 'Test mail to', 'fruity-reviews' ) . '</label> <input type="email" class="regular-text" id="fr-test-to" name="test_to" value="' . esc_attr( (string) wp_get_current_user()->user_email ) . '"> ';
			echo '<button type="submit" name="op" value="test_mail" class="button button-secondary">' . esc_html__( 'Send test mail', 'fruity-reviews' ) . '</button></p></form>';
		}
		if ( ! empty( $test['sentAt'] ) ) {
			/* translators: %s: date */
			echo '<p class="description">' . esc_html( sprintf( __( 'Last test mail: %s', 'fruity-reviews' ), Admin::date( (string) $test['sentAt'] ) ) ) . '</p>';
		}
	}

	/** A published product of the shop, to look at the display. */
	private static function a_product(): string {
		$ids = wc_get_products( array( 'status' => 'publish', 'limit' => 1, 'return' => 'ids', 'orderby' => 'date', 'order' => 'DESC' ) );
		return array() === $ids ? '' : (string) get_permalink( (int) $ids[0] );
	}

	public static function handle(): void {
		Admin::guard();
		check_admin_referer( self::ACTION );
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		switch ( $op ) {
			case 'skip_import':
				$answer = Service::shop_request( 'PUT', 'setup', array( 'importSkipped' => true, 'user' => Admin::user() ) );
				break;
			case 'display_checked':
				$answer = Service::shop_request( 'PUT', 'setup', array( 'themeConfirmed' => true, 'user' => Admin::user() ) );
				break;
			case 'test_mail':
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked at the top of handle().
				$to     = isset( $_POST['test_to'] ) ? sanitize_email( wp_unslash( $_POST['test_to'] ) ) : '';
				$answer = Service::shop_request( 'POST', 'setup/test-mail', array( 'user' => Admin::user() ) + ( is_email( $to ) ? array( 'to' => $to ) : array() ) );
				if ( 200 === $answer['status'] ) {
					Admin::back( '', array( 'notice' => 'test_mail', 'to' => (string) ( $answer['body']['to'] ?? '' ) ) );
				}
				Admin::back( '', array( 'problem' => 422 === $answer['status'] ? 'no_address' : 'test_mail' ) );
				break;
			default:
				Admin::back();
		}
		Admin::back( '', 200 === $answer['status'] ? array( 'notice' => 'saved' ) : array( 'problem' => 'unreachable' ) );
	}
}
