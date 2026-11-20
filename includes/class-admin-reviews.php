<?php
/**
 * The page "Reviews" (briefing chapter 2 and 6): approve, reject with a
 * reason from the fixed list, reply in public, and deal with reports of
 * visitors. Counterpart of fruity-reviews-dev/app/routes/app.bewertungen.tsx;
 * the rules are the service's (dienst/src/haendler/verwaltung.ts).
 *
 * Good and bad reviews are treated alike: a bad review is no reason, and the
 * page says so where the reason is chosen.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

/**
 * Lists and actions on reviews.
 */
final class Admin_Reviews {

	public const ACTION = 'fruity_reviews_review';

	/** The service's reasons (REJECT_REASONS), in the order shown. */
	public const REASONS = array( 'insult', 'advertising', 'wrong_product', 'personal_data' );

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	private static function reason_label( string $reason ): string {
		switch ( $reason ) {
			case 'insult':
				return __( 'Insult', 'fruity-reviews' );
			case 'advertising':
				return __( 'Advertising', 'fruity-reviews' );
			case 'wrong_product':
				return __( 'Wrong product', 'fruity-reviews' );
			case 'personal_data':
				return __( 'Personal data', 'fruity-reviews' );
			case 'not_published_in_source':
				return __( 'Not published in the source', 'fruity-reviews' );
			default:
				return $reason;
		}
	}

	/** @return array<string, string> status => label */
	private static function statuses(): array {
		return array(
			'pending'   => __( 'Pending', 'fruity-reviews' ),
			'reported'  => __( 'Reported', 'fruity-reviews' ),
			'published' => __( 'Published', 'fruity-reviews' ),
			'archived'  => __( 'Archive', 'fruity-reviews' ),
		);
	}

	public static function render(): void {
		if ( ! Plugin::is_connected() ) {
			Admin::needs_connection();
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects the list.
		$status   = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'pending';
		$statuses = self::statuses();
		if ( ! isset( $statuses[ $status ] ) ) {
			$status = 'pending';
		}
		echo '<ul class="subsubsub">';
		$links = array();
		foreach ( $statuses as $key => $label ) {
			$links[] = '<li><a href="' . esc_url( Admin::url( 'reviews', array( 'status' => $key ) ) ) . '"' . ( $key === $status ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo implode( ' | </li>', $links ) . '</li></ul><br class="clear">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.

		if ( 'reported' === $status ) {
			self::render_reports();
			return;
		}
		$answer = Service::shop_request( 'GET', 'reviews?status=' . $status );
		if ( 200 !== $answer['status'] || ! is_array( $answer['body'] ) ) {
			Admin::unreachable();
			return;
		}
		if ( array() === $answer['body'] ) {
			$empty = array(
				'pending'   => __( 'No reviews are waiting for approval.', 'fruity-reviews' ),
				'published' => __( 'No published reviews yet.', 'fruity-reviews' ),
				'archived'  => __( 'The archive is empty.', 'fruity-reviews' ),
			);
			echo '<p>' . esc_html( $empty[ $status ] ) . '</p>';
			return;
		}
		foreach ( $answer['body'] as $review ) {
			self::render_review( (array) $review, $status );
		}
	}

	private static function render_review( array $review, string $status, ?array $report = null ): void {
		$id     = (int) ( $review['id'] ?? 0 );
		$rating = (int) ( $review['rating'] ?? 0 );
		echo '<div class="card" style="max-width:none">';
		echo '<p><strong>' . esc_html( (string) ( $review['product'] ?? '' ) ) . '</strong></p>';
		/* translators: 1: stars, e.g. 4; 2: display name; 3: date */
		echo '<p>' . esc_html( str_repeat( '★', $rating ) . str_repeat( '☆', 5 - $rating ) ) . ' ' . esc_html( sprintf( __( '%1$s of 5, %2$s, %3$s', 'fruity-reviews' ), number_format_i18n( $rating ), (string) ( $review['name'] ?? '' ), Admin::date( $review['date'] ?? null ) ) );
		if ( ! empty( $review['orderRef'] ) ) {
			/* translators: %s: order number */
			echo esc_html( sprintf( __( ', order %s', 'fruity-reviews' ), (string) $review['orderRef'] ) );
		}
		echo '</p>';
		$text = trim( (string) ( $review['text'] ?? '' ) );
		echo '' === $text ? '<p><em>' . esc_html__( '(no text)', 'fruity-reviews' ) . '</em></p>' : '<p>' . nl2br( esc_html( $text ) ) . '</p>';

		$badges = array();
		if ( ! empty( $review['originShop'] ) ) {
			// Taken over from another shop of the merchant: never a bare "Geprüfter Kauf".
			/* translators: %s: address of another shop of the merchant */
			$badges[] = sprintf( __( 'Published on %s', 'fruity-reviews' ), (string) $review['originShop'] );
			if ( 'verified_purchase' === ( $review['badge'] ?? '' ) ) {
				$badges[] = __( 'Purchase verified there', 'fruity-reviews' );
			}
		} elseif ( 'verified_purchase' === ( $review['badge'] ?? '' ) ) {
			$badges[] = __( 'Verified purchase', 'fruity-reviews' );
		} elseif ( ! empty( $review['source'] ) ) {
			/* translators: %s: name of an earlier review system */
			$badges[] = sprintf( __( 'Taken over from %s', 'fruity-reviews' ), (string) $review['source'] );
		}
		if ( ! empty( $review['incentivized'] ) ) {
			$badges[] = __( 'Review with compensation', 'fruity-reviews' );
		}
		if ( array() !== $badges ) {
			echo '<p class="description">' . esc_html( implode( ' · ', $badges ) ) . '</p>';
		}

		if ( 'archived' === $status ) {
			/* translators: 1: reason, 2: date, 3: user */
			echo '<p class="description">' . esc_html( sprintf( __( 'Rejected: %1$s, on %2$s, by %3$s', 'fruity-reviews' ), self::reason_label( (string) ( $review['reason'] ?? '' ) ), Admin::date( $review['archivedAt'] ?? null ), (string) ( $review['archivedBy'] ?? '' ) ) ) . '</p>';
			echo '</div>';
			return;
		}

		if ( null !== $report ) {
			/* translators: %s: date */
			echo '<p><strong>' . esc_html( sprintf( __( 'Reported on %s', 'fruity-reviews' ), Admin::date( $report['reportedAt'] ?? null ) ) ) . '</strong>: ';
			echo '' === trim( (string) ( $report['reason'] ?? '' ) ) ? esc_html__( 'No reason given.', 'fruity-reviews' ) : esc_html( (string) $report['reason'] );
			echo '</p>';
		}

		echo '<div style="display:flex;flex-wrap:wrap;gap:1em;align-items:flex-end">';
		if ( 'pending' === $status ) {
			Admin::form_start( self::ACTION, array( 'op' => 'approve', 'review' => $id, 'back' => $status ) );
			submit_button( __( 'Approve', 'fruity-reviews' ), 'primary', 'submit', false );
			echo '</form>';
		}
		if ( null !== $report ) {
			Admin::form_start( self::ACTION, array( 'op' => 'keep', 'report' => (int) ( $report['id'] ?? 0 ), 'back' => 'reported' ) );
			submit_button( __( 'Review stays up', 'fruity-reviews' ), 'secondary', 'submit', false );
			echo '</form>';
		}
		Admin::form_start( self::ACTION, array( 'op' => 'reject', 'review' => $id, 'back' => $status ) );
		echo '<label>' . esc_html__( 'Reject with reason', 'fruity-reviews' ) . '<br><select name="reason" required><option value="">' . esc_html__( 'Choose a reason', 'fruity-reviews' ) . '</option>';
		foreach ( self::REASONS as $reason ) {
			echo '<option value="' . esc_attr( $reason ) . '">' . esc_html( self::reason_label( $reason ) ) . '</option>';
		}
		echo '</select></label> ';
		submit_button( __( 'Reject', 'fruity-reviews' ), 'delete', 'submit', false );
		echo '<p class="description">' . esc_html__( 'A review may only be rejected for insults, advertising, the wrong product or personal data. A bad review is not a reason.', 'fruity-reviews' ) . '</p>';
		echo '</form></div>';

		Admin::form_start( self::ACTION, array( 'op' => 'reply', 'review' => $id, 'back' => $status ) );
		echo '<p><label for="fruity-reviews-reply-' . esc_attr( (string) $id ) . '">' . esc_html__( 'Public reply', 'fruity-reviews' ) . '</label><br>';
		echo '<textarea id="fruity-reviews-reply-' . esc_attr( (string) $id ) . '" name="text" rows="3" class="large-text">' . esc_textarea( (string) ( $review['reply'] ?? '' ) ) . '</textarea></p>';
		submit_button( empty( $review['reply'] ) ? __( 'Reply', 'fruity-reviews' ) : __( 'Edit reply', 'fruity-reviews' ), 'secondary', 'submit', false );
		echo '</form></div>';
	}

	private static function render_reports(): void {
		$answer = Service::shop_request( 'GET', 'reports' );
		if ( 200 !== $answer['status'] || ! is_array( $answer['body'] ) ) {
			Admin::unreachable();
			return;
		}
		if ( array() === $answer['body'] ) {
			echo '<p>' . esc_html__( 'No open reports. Visitors of your shop can choose "Report" under any review, and the report then appears here.', 'fruity-reviews' ) . '</p>';
			return;
		}
		foreach ( $answer['body'] as $report ) {
			$report = (array) $report;
			self::render_review( (array) ( $report['review'] ?? array() ), 'published', $report );
		}
	}

	/** One form, five actions: approve, reject, reply, and "review stays up" for a report. */
	public static function handle(): void {
		Admin::guard();
		check_admin_referer( self::ACTION );
		$op     = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$review = isset( $_POST['review'] ) ? absint( $_POST['review'] ) : 0;
		$back   = isset( $_POST['back'] ) ? sanitize_key( wp_unslash( $_POST['back'] ) ) : 'pending';
		$user   = Admin::user();
		switch ( $op ) {
			case 'approve':
				$answer = Service::shop_request( 'POST', "reviews/$review/approve", array( 'user' => $user ) );
				break;
			case 'reject':
				$reason = isset( $_POST['reason'] ) ? sanitize_key( wp_unslash( $_POST['reason'] ) ) : '';
				if ( ! in_array( $reason, self::REASONS, true ) ) {
					Admin::back( 'reviews', array( 'status' => $back, 'problem' => 'reason' ) );
				}
				$answer = Service::shop_request( 'POST', "reviews/$review/reject", array( 'reason' => $reason, 'user' => $user ) );
				break;
			case 'reply':
				$text   = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '';
				$answer = Service::shop_request( 'POST', "reviews/$review/reply", array( 'text' => $text, 'user' => $user ) );
				break;
			case 'keep':
				$report = isset( $_POST['report'] ) ? absint( $_POST['report'] ) : 0;
				$answer = Service::shop_request( 'POST', "reports/$report/done", array( 'user' => $user ) );
				break;
			default:
				Admin::back( 'reviews', array( 'status' => $back, 'problem' => 'gone' ) );
		}
		// What the merchant did changes what the shop shows: fetch it now.
		Sync::run();
		if ( 200 === $answer['status'] ) {
			Admin::back( 'reviews', array( 'status' => $back, 'notice' => 'saved' ) );
		}
		Admin::back( 'reviews', array( 'status' => $back, 'problem' => 0 === $answer['status'] ? 'unreachable' : 'gone' ) );
	}
}
