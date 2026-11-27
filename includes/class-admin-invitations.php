<?php
/**
 * The page "Invitations" (briefing chapter 6): first the orders still
 * waiting for shipping, then status per order, invitation and reminder
 * apart, stop, and send again an invitation that never reached anyone. Counterpart of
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
		$settings = Service::shop_request( 'GET', 'settings' );
		if ( 200 === $settings['status'] && is_array( $settings['body'] ) ) {
			self::render_waiting( (array) $settings['body'] );
		}
		echo '<h2>' . esc_html__( 'Scheduled and sent', 'fruity-reviews' ) . '</h2>';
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
				/* translators: %s: date and time */
				echo esc_html( sprintf( __( 'Invitation scheduled for %s', 'fruity-reviews' ), Admin::date_time( (string) $invitation['scheduledFor'] ) ) );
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

	/** Orders of the last this many days are listed while they wait for shipping. */
	public const WAITING_DAYS = 60;

	/** At most this many of them, newest first. */
	public const WAITING_MAX = 50;

	/**
	 * Orders that have not reached the status that means shipped, with what
	 * will happen to them: an invitation some days after that status, or the
	 * reason why there will be none. The service knows an order only from
	 * that status on (class-orders.php), so this list is the plugin's own.
	 * The reasons are the service's (dienst/src/versand/planung.ts,
	 * planInvitation) as far as they can be seen at the order; the service
	 * still decides when the order is reported.
	 *
	 * @param array $settings The shop's settings as the service has them.
	 */
	private static function render_waiting( array $settings ): void {
		$trigger  = Orders::trigger_status();
		$statuses = array_diff( array_keys( Orders::selectable_statuses() ), array( $trigger, 'completed' ) );
		if ( array() === $statuses ) {
			return;
		}
		$orders = wc_get_orders(
			array(
				'status'       => array_values( $statuses ),
				'date_created' => '>' . ( time() - self::WAITING_DAYS * DAY_IN_SECONDS ),
				'limit'        => self::WAITING_MAX,
				'orderby'      => 'date',
				'order'        => 'DESC',
			)
		);
		if ( ! is_array( $orders ) || array() === $orders ) {
			return;
		}
		$labels = wc_get_order_statuses();
		$wait   = (int) ( $settings['waitDays'] ?? 7 );
		$named  = (string) ( $labels[ 'wc-' . $trigger ] ?? $trigger );
		echo '<h2>' . esc_html__( 'Waiting for shipping', 'fruity-reviews' ) . '</h2>';
		/* translators: %s: name of the order status that means shipped, e.g. Completed */
		echo '<p>' . esc_html( sprintf( __( 'Orders that have not reached the status “%s” yet. Once they do, the invitation is scheduled and appears below.', 'fruity-reviews' ), $named ) ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Order', 'fruity-reviews' ) . '</th><th>' . esc_html__( 'Status', 'fruity-reviews' ) . '</th><th>' . esc_html__( 'Invitation', 'fruity-reviews' ) . '</th></tr></thead><tbody>';
		foreach ( $orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$why = self::why_not( $order, $settings );
			/* translators: 1: number of days, 2: name of the order status that means shipped */
			$next = '' === $why ? sprintf( _n( 'Invitation %1$s day after “%2$s”', 'Invitation %1$s days after “%2$s”', $wait, 'fruity-reviews' ), number_format_i18n( $wait ), $named ) : $why;
			echo '<tr><td><a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html( '#' . $order->get_order_number() ) . '</a>';
			echo '<br><span class="description">' . esc_html( Admin::date( $order->get_date_created() ? $order->get_date_created()->format( DATE_ATOM ) : null ) . ' · ' . wp_strip_all_tags( wc_price( (float) $order->get_total(), array( 'currency' => $order->get_currency() ) ) ) ) . '</span></td>';
			echo '<td>' . esc_html( (string) ( $labels[ 'wc-' . $order->get_status() ] ?? $order->get_status() ) ) . '</td>';
			echo '<td>' . esc_html( $next ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Why this order will get no invitation, as far as the order shows it;
	 * empty if it will get one.
	 *
	 * @param \WC_Order $order    The order.
	 * @param array     $settings The shop's settings as the service has them.
	 */
	private static function why_not( \WC_Order $order, array $settings ): string {
		$audience = $settings['audience'] ?? null;
		if ( empty( $settings['enabled'] ) ) {
			return __( 'No invitation: sending is switched off', 'fruity-reviews' );
		}
		if ( 'all' !== $audience && 'consented' !== $audience ) {
			return __( 'No invitation: whom to ask is not chosen yet', 'fruity-reviews' );
		}
		$email = (string) $order->get_billing_email();
		if ( '' === $email ) {
			return __( 'No invitation: no mail address', 'fruity-reviews' );
		}
		if ( Consent::unsubscribed( $email ) ) {
			return __( 'No invitation: unsubscribed from the shop’s mails', 'fruity-reviews' );
		}
		if ( 'consented' === $audience && ! Consent::given_by_buyer( $order ) ) {
			return __( 'No invitation: no consent with this order', 'fruity-reviews' );
		}
		// Only a shop without the merchant's declaration for all buyers still needs the notice mark.
		if ( 'all' === $audience && empty( $settings['allResponsibility']['confirmed'] ) && ! Consent::notice_shown( $order ) ) {
			return __( 'No invitation: the checkout did not point to the right to object', 'fruity-reviews' );
		}
		return '';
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
