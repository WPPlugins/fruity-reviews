<?php
/**
 * The page "Invitations" (briefing chapter 6): status per order,
 * invitation and reminder apart, stop, and send again an invitation that
 * never reached anyone. Counterpart of
 * fruity-reviews-dev/app/routes/app.einladungen.tsx; which invitation may be
 * stopped or sent again the service decides (dienst/src/haendler/verwaltung.ts).
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

/**
 * List and actions on invitations.
 */
final class Admin_Invitations {

	public const ACTION = 'fruity_reviews_invitation';

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	private static function status_label( string $status ): string {
		$labels = array(
			'planned'   => __( 'Scheduled', 'fruity-reviews' ),
			'sent'      => __( 'Sent', 'fruity-reviews' ),
			'delivered' => __( 'Delivered', 'fruity-reviews' ),
			'opened'    => __( 'Opened', 'fruity-reviews' ),
			'reminded'  => __( 'Reminded', 'fruity-reviews' ),
			'answered'  => __( 'Answered', 'fruity-reviews' ),
			'expired'   => __( 'Expired', 'fruity-reviews' ),
			'failed'    => __( 'Failed', 'fruity-reviews' ),
			'stopped'   => __( 'Stopped', 'fruity-reviews' ),
		);
		return $labels[ $status ] ?? $status;
	}

	private static function mail_label( string $status ): string {
		$labels = array(
			'sending'    => __( 'sending', 'fruity-reviews' ),
			'sent'       => __( 'sent', 'fruity-reviews' ),
			'delivered'  => __( 'delivered', 'fruity-reviews' ),
			'bounced'    => __( 'undeliverable', 'fruity-reviews' ),
			'complained' => __( 'complaint', 'fruity-reviews' ),
			'failed'     => __( 'failed', 'fruity-reviews' ),
		);
		return $labels[ $status ] ?? $status;
	}

	public static function render(): void {
		if ( ! Plugin::is_connected() ) {
			Admin::needs_connection();
			return;
		}
		$answer = Service::shop_request( 'GET', 'invitations' );
		if ( 200 !== $answer['status'] || ! is_array( $answer['body'] ) ) {
			Admin::unreachable();
			return;
		}
		if ( array() === $answer['body'] ) {
			echo '<p>' . esc_html__( 'No invitations yet.', 'fruity-reviews' ) . '</p>';
			Admin_Past::render();
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Order', 'fruity-reviews' ) . '</th><th>' . esc_html__( 'Status', 'fruity-reviews' ) . '</th><th>' . esc_html__( 'Mails', 'fruity-reviews' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $answer['body'] as $invitation ) {
			$invitation = (array) $invitation;
			$id         = (int) ( $invitation['id'] ?? 0 );
			$status     = (string) ( $invitation['status'] ?? '' );
			$products   = (int) ( $invitation['products'] ?? 0 );
			echo '<tr><td>' . esc_html( implode( ', ', array_map( 'strval', (array) ( $invitation['orders'] ?? array() ) ) ) );
			/* translators: %s: number of products */
			echo '<br><span class="description">' . esc_html( sprintf( _n( '%s product', '%s products', $products, 'fruity-reviews' ), number_format_i18n( $products ) ) ) . '</span></td>';
			echo '<td>' . esc_html( self::status_label( $status ) ) . '</td><td>';
			if ( ! empty( $invitation['invitationMail'] ) ) {
				/* translators: 1: date, 2: status of the mail */
				echo esc_html( sprintf( __( 'Invitation on %1$s: %2$s', 'fruity-reviews' ), Admin::date( $invitation['sentAt'] ?? null ), self::mail_label( (string) $invitation['invitationMail'] ) ) );
			} elseif ( 'planned' === $status && ! empty( $invitation['scheduledFor'] ) ) {
				/* translators: %s: date */
				echo esc_html( sprintf( __( 'Invitation scheduled for %s', 'fruity-reviews' ), Admin::date( $invitation['scheduledFor'] ) ) );
			} else {
				echo esc_html__( 'No sending scheduled', 'fruity-reviews' );
			}
			if ( ! empty( $invitation['reminderMail'] ) ) {
				/* translators: %s: status of the mail */
				echo '<br>' . esc_html( sprintf( __( 'Reminder: %s', 'fruity-reviews' ), self::mail_label( (string) $invitation['reminderMail'] ) ) );
			}
			echo '</td><td>';
			if ( ! empty( $invitation['canResend'] ) ) {
				Admin::form_start( self::ACTION, array( 'op' => 'resend', 'invitation' => $id ) );
				submit_button( __( 'Send again', 'fruity-reviews' ), 'secondary small', 'submit', false );
				echo '</form><p class="description">' . esc_html__( 'It can be sent again for up to 30 days. A mail that went out is never sent a second time.', 'fruity-reviews' ) . '</p>';
			} elseif ( ! in_array( $status, array( 'answered', 'stopped', 'expired' ), true ) ) {
				Admin::form_start( self::ACTION, array( 'op' => 'stop', 'invitation' => $id ) );
				submit_button( __( 'Stop', 'fruity-reviews' ), 'secondary small', 'submit', false );
				echo '</form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		Admin_Past::render();
	}

	public static function handle(): void {
		Admin::guard();
		check_admin_referer( self::ACTION );
		$op         = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$invitation = isset( $_POST['invitation'] ) ? absint( $_POST['invitation'] ) : 0;
		if ( ! in_array( $op, array( 'stop', 'resend' ), true ) ) {
			Admin::back( 'invitations', array( 'problem' => 'gone' ) );
		}
		$answer = Service::shop_request( 'POST', "invitations/$invitation/$op", array( 'user' => Admin::user() ) );
		if ( 200 === $answer['status'] ) {
			Admin::back( 'invitations', array( 'notice' => 'saved' ) );
		}
		Admin::back( 'invitations', array( 'problem' => 0 === $answer['status'] ? 'unreachable' : 'gone' ) );
	}
}
