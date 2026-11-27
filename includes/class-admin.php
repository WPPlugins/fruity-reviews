<?php
/**
 * The merchant's pages in the WordPress admin (briefing chapter 6,
 * briefing-wordpress.md chapter 8): the same four pages as the Shopify app,
 * as tabs of one menu entry under WooCommerce.
 *
 *   ?page=fruity-reviews                     overview, connection and plan (class-admin-billing.php)
 *   ?page=fruity-reviews&view=reviews        approve, reject, reply (class-admin-reviews.php)
 *   ?page=fruity-reviews&view=invitations    status per order (class-admin-invitations.php)
 *   ?page=fruity-reviews&view=settings       sending, audience, display (class-admin-settings.php)
 *   ?page=fruity-reviews&view=data           import and export (class-admin-data.php)
 *
 * Everything about reviews and invitations lives in the service; these pages
 * ask it with the shop's key and show the answer. Links in mails to the
 * merchant lead here (dienst/src/shop/anmeldung.ts, wordpressAdminLink).
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

/**
 * Menu entry, frame, overview and connection.
 */
final class Admin {

	/** Slug of the menu page, also used in links from mails to the merchant. */
	public const PAGE = 'fruity-reviews';

	/**
	 * Who may use the plugin: whoever may manage WooCommerce. The same right
	 * WooCommerce asks for its own settings.
	 */
	public const CAPABILITY = 'manage_woocommerce';

	public const CONNECT_ACTION    = 'fruity_reviews_connect';
	public const DISCONNECT_ACTION = 'fruity_reviews_disconnect';
	public const ACCEPT_ACTION     = 'fruity_reviews_accept_contract';
	public const RESTART_ACTION    = 'fruity_reviews_restart_connect';

	/** The address of a registration given up, to fill the form again. Per user, briefly. */
	private const RESTART_EMAIL = 'fruity_reviews_restart_email_';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_post_' . self::CONNECT_ACTION, array( self::class, 'connect' ) );
		add_action( 'admin_post_' . self::DISCONNECT_ACTION, array( self::class, 'disconnect' ) );
		add_action( 'admin_post_' . self::ACCEPT_ACTION, array( self::class, 'accept_contract' ) );
		add_action( 'admin_post_' . self::RESTART_ACTION, array( self::class, 'restart_connect' ) );
		Admin_Reviews::register();
		Admin_Invitations::register();
		Admin_Past::register();
		Admin_Settings::register();
		Admin_Billing::register();
		Admin_Data::register();
		Admin_Setup::register();
	}

	public static function add_menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Fruity Reviews', 'fruity-reviews' ),
			__( 'Fruity Reviews', 'fruity-reviews' ),
			self::CAPABILITY,
			self::PAGE,
			array( self::class, 'render' )
		);
	}

	// --- Shared by the pages -------------------------------------------------------------------

	/** Address of a page of the plugin. */
	public static function url( string $view = '', array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), '' === $view ? array() : array( 'view' => $view ), $args ), admin_url( 'admin.php' ) );
	}

	/** Back to a page after a form, with a notice or a problem. */
	public static function back( string $view = '', array $args = array() ): void {
		wp_safe_redirect( self::url( $view, $args ) );
		exit;
	}

	/**
	 * The right every form of the plugin needs. Each handler checks its nonce
	 * itself, right after this call, with check_admin_referer().
	 */
	public static function guard(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to open this page.', 'fruity-reviews' ) );
		}
	}

	/** Who acts, for the service's records (choice of audience, rejections, takeover). */
	public static function user(): string {
		$user = wp_get_current_user();
		return '' !== $user->display_name ? $user->display_name : $user->user_login;
	}

	/** A form that posts to admin-post.php; `$fields` are hidden values. */
	public static function form_start( string $action, array $fields = array(), string $class = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '' ) . '>';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
		wp_nonce_field( $action );
	}

	/**
	 * What the shop's tier includes now (dienst/src/stufe/stufe.ts), asked
	 * once per page: feature => true or false. Null if the service cannot be
	 * asked; then nothing is hidden here, the service refuses by itself.
	 *
	 * @return array<string, bool>|null
	 */
	public static function features(): ?array {
		// Kept for this request only (non-persistent group).
		$found    = false;
		$features = wp_cache_get( 'features', 'fruity_reviews_request', false, $found );
		if ( ! $found ) {
			$answer   = Service::shop_request( 'GET', 'billing' );
			$tier     = is_array( $answer['body'] ) && is_array( $answer['body']['tier'] ?? null ) ? $answer['body']['tier'] : null;
			$features = 200 === $answer['status'] && null !== $tier && is_array( $tier['features'] ?? null ) ? array_map( 'boolval', $tier['features'] ) : null;
			wp_cache_set( 'features', $features, 'fruity_reviews_request' );
		}
		return $features;
	}

	/** Whether the tier includes a function; true when unknown. */
	public static function includes( string $feature ): bool {
		$features = self::features();
		return null === $features || ! empty( $features[ $feature ] );
	}

	/** A time of the service (UTC) as date and time in the site's formats and time zone. */
	public static function date_time( string $iso ): string {
		$time = strtotime( $iso );
		return false === $time ? '' : wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}

	/** A date of the service (UTC) in the site's date format. */
	public static function date( ?string $iso ): string {
		$time = null === $iso ? false : strtotime( $iso );
		return false === $time ? '' : wp_date( (string) get_option( 'date_format' ), $time );
	}

	/** What the service's and the registration's reasons mean for the merchant. */
	private static function problem( string $reason ): string {
		switch ( $reason ) {
			case 'bad_address':
				return __( 'The address of this site is not accepted. It has to start with https:// and must not name a port.', 'fruity-reviews' );
			case 'private_address':
			case 'no_proof':
				return __( 'The service could not reach this site from the internet. Is it public, without password protection or maintenance mode?', 'fruity-reviews' );
			case 'bad_email':
				return __( 'Please enter a valid email address.', 'fruity-reviews' );
			case 'too_many':
				return __( 'Too many attempts. Please try again in an hour.', 'fruity-reviews' );
			case 'gone':
				return __( 'This no longer exists, or it cannot be done any more.', 'fruity-reviews' );
			case 'reason':
				return __( 'Please choose a reason.', 'fruity-reviews' );
			case 'contract_required':
				return __( 'Please conclude the data processing agreement first. Without it, the shop cannot be connected.', 'fruity-reviews' );
			case 'bad_purchase_key':
				return __( 'This setup key is not known or was used already. Please check it, or leave the field empty.', 'fruity-reviews' );
			case 'already_subscribed':
				return __( 'This shop already has a subscription. Change between Mittel and Groß under "Manage subscription".', 'fruity-reviews' );
			case 'not_in_tier':
				return __( 'Your tier does not include this. See "Plan" on the overview.', 'fruity-reviews' );
			case 'no_site':
			case 'no_customer':
			case 'billing_off':
				return __( 'The plan cannot be chosen right now. Please write to us.', 'fruity-reviews' );
			case 'stripe_unreachable':
				return __( 'Stripe cannot be reached right now. Please try again later.', 'fruity-reviews' );
			case 'import_file':
				return __( 'Please choose a CSV file of at most 4 MB.', 'fruity-reviews' );
			case 'origin_shop':
				return __( 'That is not a shop address for the shop of origin. Please enter it like this: myshop.com', 'fruity-reviews' );
			case 'same_company':
				return __( 'Reviews from another shop can only be taken over if both shops belong to your company. Please confirm this with the box.', 'fruity-reviews' );
			case 'contract_outdated':
				return __( 'Reviews from another shop need the new version of the data processing agreement. Please accept it on the overview first.', 'fruity-reviews' );
			case 'import_unreadable':
				return __( 'The source cannot be read. Is it the export file of Reviews.io?', 'fruity-reviews' );
			case 'no_address':
				return __( 'Please enter a reply address in the settings first.', 'fruity-reviews' );
			case 'past_day':
				return __( 'Please choose a day before the start date.', 'fruity-reviews' );
			case 'past_off':
				return __( 'Please finish the setup and switch on sending first.', 'fruity-reviews' );
			case 'past_schedule':
				return __( 'Please choose a start date and time, and business hours that begin before they end.', 'fruity-reviews' );
			case 'test_mail':
				return __( 'The test mail could not be sent. Please try again later.', 'fruity-reviews' );
			default:
				return __( 'The service cannot be reached right now. Please try again later.', 'fruity-reviews' );
		}
	}

	/** Notices after a form: ?notice=… for success, ?problem=… for a reason. */
	private static function notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only selects a notice.
		$notice  = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		$problem = isset( $_GET['problem'] ) ? sanitize_key( wp_unslash( $_GET['problem'] ) ) : '';
		$errors  = isset( $_GET['errors'] ) ? array_filter( array_map( 'sanitize_key', explode( ',', sanitize_text_field( wp_unslash( $_GET['errors'] ) ) ) ) ) : array();
		// phpcs:enable
		if ( '' !== $notice ) {
			$texts = array(
				'imported'  => __( 'The reviews were imported.', 'fruity-reviews' ),
				'test_mail' => __( 'The test mail is on its way.', 'fruity-reviews' ),
			);
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shown back to the user who sent it.
			$to = 'test_mail' === $notice && isset( $_GET['to'] ) ? sanitize_email( wp_unslash( $_GET['to'] ) ) : '';
			if ( '' !== $to ) {
				/* translators: %s: the address the test mail went to */
				$texts['test_mail'] = sprintf( __( 'The test mail is on its way to %s.', 'fruity-reviews' ), $to );
			}
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $texts[ $notice ] ?? __( 'Saved.', 'fruity-reviews' ) ) . '</p></div>';
		}
		if ( '' !== $problem ) {
			echo '<div class="notice notice-error"><p>' . esc_html( self::problem( $problem ) ) . '</p></div>';
		}
		if ( array() !== $errors ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Not saved', 'fruity-reviews' ) . '</strong></p><ul>';
			foreach ( $errors as $error ) {
				echo '<li>' . esc_html( Admin_Settings::error( $error ) ) . '</li>';
			}
			echo '</ul></div>';
		}
	}

	/** Shown on the pages that need the service while the shop is not connected. */
	public static function needs_connection(): void {
		echo '<p>' . esc_html__( 'Connect the shop first, on the overview.', 'fruity-reviews' ) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Overview', 'fruity-reviews' ) . '</a></p>';
	}

	/** Shown where the service did not answer. */
	public static function unreachable(): void {
		echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The service cannot be reached right now. Please try again later.', 'fruity-reviews' ) . '</p></div>';
	}

	// --- Frame -------------------------------------------------------------------------------

	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to open this page.', 'fruity-reviews' ) );
		}
		// Opening a page asks for news: a confirmation, or the inbox.
		if ( null !== Connection::pending() ) {
			Connection::poll();
		} elseif ( Plugin::is_connected() ) {
			Sync::run();
			Takeover_Check::maybe_auto();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects the tab.
		$view  = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$views = array(
			''            => __( 'Overview', 'fruity-reviews' ),
			'reviews'     => __( 'Reviews', 'fruity-reviews' ),
			'invitations' => __( 'Invitations', 'fruity-reviews' ),
			'settings'    => __( 'Settings', 'fruity-reviews' ),
			'data'        => __( 'Import & export', 'fruity-reviews' ),
		);
		if ( ! isset( $views[ $view ] ) ) {
			$view = '';
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Fruity Reviews', 'fruity-reviews' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $views as $key => $label ) {
			echo '<a href="' . esc_url( self::url( $key ) ) . '" class="nav-tab' . ( $key === $view ? ' nav-tab-active' : '' ) . '"' . ( $key === $view ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		self::notices();
		Takeover_Check::auto_notice();
		switch ( $view ) {
			case 'reviews':
				Admin_Reviews::render();
				break;
			case 'invitations':
				Admin_Invitations::render();
				break;
			case 'settings':
				Admin_Settings::render();
				break;
			case 'data':
				Admin_Data::render();
				break;
			default:
				self::render_overview();
		}
		echo '</div>';
	}

	// --- Overview ----------------------------------------------------------------------------

	private static function render_overview(): void {
		echo '<h2>' . esc_html__( 'Connection', 'fruity-reviews' ) . '</h2>';
		self::render_connection();
		if ( ! Plugin::is_connected() ) {
			return;
		}
		Admin_Setup::render( Admin_Billing::render() );
		$answer = Service::shop_request( 'GET', 'overview' );
		if ( 200 !== $answer['status'] || ! is_array( $answer['body'] ) ) {
			self::unreachable();
			return;
		}
		$f = $answer['body'];
		if ( ! empty( $f['waiting'] ) ) {
			/* translators: %s: number of reviews */
			echo '<div class="notice notice-info inline"><p>' . esc_html( sprintf( _n( '%s review is waiting for your approval.', '%s reviews are waiting for your approval.', (int) $f['waiting'], 'fruity-reviews' ), number_format_i18n( (int) $f['waiting'] ) ) ) . ' <a href="' . esc_url( self::url( 'reviews' ) ) . '">' . esc_html__( 'Reviews', 'fruity-reviews' ) . '</a></p></div>';
		}
		if ( ! empty( $f['reports'] ) ) {
			/* translators: %s: number of reports */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( _n( '%s report of a visitor is open.', '%s reports of visitors are open.', (int) $f['reports'], 'fruity-reviews' ), number_format_i18n( (int) $f['reports'] ) ) ) . ' <a href="' . esc_url( self::url( 'reviews', array( 'status' => 'reported' ) ) ) . '">' . esc_html__( 'Reported', 'fruity-reviews' ) . '</a></p></div>';
		}
		$rate    = null === ( $f['responseRate'] ?? null ) ? __( 'none yet', 'fruity-reviews' ) : number_format_i18n( 100 * (float) $f['responseRate'] ) . ' %';
		$average = null === ( $f['average'] ?? null ) ? __( 'none yet', 'fruity-reviews' ) : number_format_i18n( (float) $f['average'], 1 );
		echo '<h2>' . esc_html__( 'At a glance', 'fruity-reviews' ) . '</h2>';
		echo '<table class="widefat striped" style="max-width:40em"><tbody>';
		foreach ( array(
			__( 'Invitations sent', 'fruity-reviews' ) =>number_format_i18n( (int) ( $f['invitationsSent'] ?? 0 ) ),
			__( 'Response rate', 'fruity-reviews' )    => $rate,
			__( 'Total reviews', 'fruity-reviews' )    => number_format_i18n( (int) ( $f['reviews'] ?? 0 ) ),
			__( 'Average', 'fruity-reviews' )          => $average,
		) as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( (string) $value ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function render_connection(): void {
		$connection = Connection::get();
		$pending    = Connection::pending();
		$moved_from = Connection::moved_from();

		if ( null !== $connection ) {
			echo '<p>' . esc_html__( 'This shop is connected to Fruity Reviews.', 'fruity-reviews' ) . '</p>';
			self::render_contract();
			return;
		}
		if ( null !== $pending ) {
			/* translators: %s: mail address */
			echo '<p>' . esc_html( sprintf( __( 'We sent a mail to %s. Please confirm the connection with the link in it, then reload this page.', 'fruity-reviews' ), $pending['email'] ) ) . '</p>';
			// The mail did not arrive, or it went to an address nobody here reads
			// (a shop set up by an agency): start again, to the same or another address.
			self::form_start( self::RESTART_ACTION );
			echo '<p class="description">' . esc_html__( 'Mail not arrived, or sent to an address you cannot reach? Start again: you can send it once more or enter another address. The link in the earlier mail then no longer works.', 'fruity-reviews' ) . '</p>';
			submit_button( __( 'Start again', 'fruity-reviews' ), 'secondary', 'submit', false );
			echo '</form>';
			return;
		}
		if ( null !== $moved_from ) {
			/* translators: %s: former site address */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'This shop was connected under %s. Under this address nothing is sent. If this site is a copy, leave it as it is. If the shop moved, connect it again.', 'fruity-reviews' ), $moved_from ) ) . '</p></div>';
		} else {
			echo '<p>' . esc_html__( 'This shop is not connected to Fruity Reviews yet. Nothing is sent until you connect it.', 'fruity-reviews' ) . '</p>';
		}
		self::form_start( self::CONNECT_ACTION );
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="fruity-reviews-shop-name"><?php esc_html_e( 'Shop name', 'fruity-reviews' ); ?></label></th>
				<td><input type="text" class="regular-text" id="fruity-reviews-shop-name" name="shop_name" value="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" required></td>
			</tr>
			<tr>
				<th scope="row"><label for="fruity-reviews-email"><?php esc_html_e( 'Your email address', 'fruity-reviews' ); ?></label></th>
				<td>
					<input type="email" class="regular-text" id="fruity-reviews-email" name="email" value="<?php echo esc_attr( self::form_email() ); ?>" required>
					<p class="description"><?php esc_html_e( 'You get a mail to confirm the connection. Replies of customers and notices about new reviews go here as well.', 'fruity-reviews' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="fruity-reviews-purchase-key"><?php esc_html_e( 'Setup key from your booking', 'fruity-reviews' ); ?></label></th>
				<td>
					<input type="text" class="regular-text code" id="fruity-reviews-purchase-key" name="purchase_key" placeholder="FR-XXXXX-XXXXX-XXXXX-XXXXX" autocomplete="off">
					<p class="description"><?php esc_html_e( 'Only if you booked Mittel or Groß on fruity-reviews.de. Otherwise leave empty: the shop starts with the 14-day test.', 'fruity-reviews' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Terms and data processing agreement', 'fruity-reviews' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="contract" value="1" required>
						<?php esc_html_e( 'I act as a business (§ 14 BGB). For this shop\'s business I accept the terms of use and conclude the data processing agreement with von Heugel Marketing GmbH.', 'fruity-reviews' ); ?>
					</label>
					<p class="description">
						<a href="<?php echo esc_url( Service::base_url() . '/nutzungsbedingungen/wordpress' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Terms of use', 'fruity-reviews' ); ?></a>,
						<a href="<?php echo esc_url( self::contract_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Data processing agreement', 'fruity-reviews' ); ?></a>,
						<a href="<?php echo esc_url( Service::base_url() . '/datenschutz/wordpress' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Privacy policy', 'fruity-reviews' ); ?></a>.
						<?php esc_html_e( 'You get the terms and the agreement by mail as PDFs. They take effect when you confirm the connection. Fruity Reviews is a service for businesses only.', 'fruity-reviews' ); ?>
					</p>
				</td>
			</tr>
		</table>
		<p class="description">
			<?php
			/* translators: %s: address of the service */
			echo esc_html( sprintf( __( 'Connecting sends this site\'s address, the shop name and your email address to the Fruity Reviews service (%s), which then checks this site once.', 'fruity-reviews' ), Service::base_url() ) );
			?>
		</p>
		<?php
		submit_button( __( 'Connect', 'fruity-reviews' ) );
		echo '</form>';
	}

	/** Where the service shows the data processing agreement. */
	private static function contract_url(): string {
		return Service::base_url() . '/avv/wordpress';
	}

	/** Which version of the agreement this shop concluded, and when. */
	private static function render_contract(): void {
		$answer   = Service::shop_request( 'GET', 'contract' );
		$accepted = 200 === $answer['status'] && is_array( $answer['body'] ) ? ( $answer['body']['accepted'] ?? null ) : null;
		if ( ! is_array( $accepted ) ) {
			return;
		}
		/* translators: 1: version of the agreement, 2: date, 3: user */
		$text = sprintf( __( 'Data processing agreement concluded: %1$s, on %2$s, by %3$s.', 'fruity-reviews' ), (string) ( $accepted['label'] ?? '' ), self::date( (string) ( $accepted['at'] ?? '' ) ), (string) ( $accepted['by'] ?? '' ) );
		echo '<p>' . esc_html( $text ) . ' <a href="' . esc_url( self::contract_url() . '/' . rawurlencode( (string) ( $accepted['version'] ?? '' ) ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Read the agreement', 'fruity-reviews' ) . '</a></p>';
		if ( ! empty( $answer['body']['outdated'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'There is a new version of the terms of use or the data processing agreement. It applies only once you accept it.', 'fruity-reviews' ) . ' ';
			echo '<a href="' . esc_url( Service::base_url() . '/nutzungsbedingungen/wordpress' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Terms of use', 'fruity-reviews' ) . '</a>, ';
			echo '<a href="' . esc_url( self::contract_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Data processing agreement', 'fruity-reviews' ) . '</a></p>';
			self::form_start( self::ACCEPT_ACTION );
			echo '<p>';
			submit_button( __( 'Accept the new version', 'fruity-reviews' ), 'secondary', 'submit', false );
			echo '</p></form></div>';
		}
	}

	/** The merchant accepts a new version; the service mails it and notes who did. */
	public static function accept_contract(): void {
		self::guard();
		check_admin_referer( self::ACCEPT_ACTION );
		$answer = Service::shop_request( 'POST', 'contract/accept', array( 'user' => self::user() ) );
		self::back( '', 200 === $answer['status'] ? array( 'notice' => 'saved' ) : array( 'problem' => 'unreachable' ) );
	}

	/** The address for the connect form: the one of a registration just given up, else the site's. */
	private static function form_email(): string {
		$restarted = get_transient( self::RESTART_EMAIL . get_current_user_id() );
		return is_string( $restarted ) && '' !== $restarted ? $restarted : (string) get_option( 'admin_email' );
	}

	/** Gives up the waiting registration; the form comes back with its address filled in. */
	public static function restart_connect(): void {
		self::guard();
		check_admin_referer( self::RESTART_ACTION );
		$pending = Connection::pending();
		if ( null !== $pending ) {
			set_transient( self::RESTART_EMAIL . get_current_user_id(), (string) $pending['email'], HOUR_IN_SECONDS );
		}
		Connection::give_up();
		self::back( '' );
	}

	public static function connect(): void {
		self::guard();
		check_admin_referer( self::CONNECT_ACTION );
		$email     = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$shop_name = isset( $_POST['shop_name'] ) ? sanitize_text_field( wp_unslash( $_POST['shop_name'] ) ) : '';
		if ( ! is_email( $email ) ) {
			self::back( '', array( 'problem' => 'bad_email' ) );
		}
		if ( empty( $_POST['contract'] ) ) {
			self::back( '', array( 'problem' => 'contract_required' ) );
		}
		// Setup key from "Direkt buchen" on the website (dienst/src/abrechnung/direktkauf.ts): optional.
		$purchase_key = isset( $_POST['purchase_key'] ) ? strtoupper( preg_replace( '/[^A-Za-z0-9-]/', '', sanitize_text_field( wp_unslash( $_POST['purchase_key'] ) ) ) ) : '';
		$problem      = Connection::start( $email, '' === $shop_name ? get_bloginfo( 'name' ) : $shop_name, self::user(), $purchase_key );
		if ( null === $problem ) {
			delete_transient( self::RESTART_EMAIL . get_current_user_id() );
		}
		self::back( '', null === $problem ? array() : array( 'problem' => $problem ) );
	}

	public static function disconnect(): void {
		self::guard();
		check_admin_referer( self::DISCONNECT_ACTION );
		Connection::disconnect();
		self::back();
	}
}
