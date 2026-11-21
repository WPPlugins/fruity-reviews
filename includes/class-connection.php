<?php
/**
 * Connecting the shop with the service (decision W2,
 * briefing-wordpress.md chapter 2.3; the service side is
 * dienst/src/shop/anmeldung.ts).
 *
 * 1. The merchant ticks the box for the data processing agreement and clicks
 *    "Connect". The plugin makes up a proof value, keeps it, and sends site
 *    address, shop name, mail address, the proof and who ticked the box to the
 *    service. Nothing is sent before this click.
 * 2. The service asks this site for the proof once (REST route below).
 * 3. The merchant confirms with the link in the mail, which carries the
 *    agreement as a PDF (dienst/src/shop/vertrag-wordpress.ts).
 * 4. The plugin asks with its poll secret and gets the shop's key, once.
 *
 * The connection remembers the site address it was made under. If the
 * address changes (a copy of the site, or a move), the plugin sends nothing
 * until the merchant connects again (briefing-wordpress.md 2.4).
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

/**
 * State and steps of the connection.
 */
final class Connection {

	/** A registration started, waiting for the merchant's click. Not autoloaded. */
	public const OPTION_PENDING = 'fruity_reviews_pending';

	/** How long a started registration is kept; the service keeps it 24 hours. */
	public const PENDING_FOR = DAY_IN_SECONDS;

	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'proof_route' ) );
	}

	/**
	 * The connection, or null. Only valid at the site address it was made
	 * under.
	 *
	 * @return array{shop: string, key: string, site_url: string}|null
	 */
	public static function get(): ?array {
		$connection = get_option( Plugin::OPTION_CONNECTION );
		if ( ! is_array( $connection ) || empty( $connection['shop'] ) || empty( $connection['key'] ) || empty( $connection['site_url'] ) ) {
			return null;
		}
		return $connection['site_url'] === self::site_url() ? $connection : null;
	}

	/** The site address of a connection made under another address, or null. */
	public static function moved_from(): ?string {
		$connection = get_option( Plugin::OPTION_CONNECTION );
		if ( ! is_array( $connection ) || empty( $connection['site_url'] ) ) {
			return null;
		}
		return $connection['site_url'] === self::site_url() ? null : (string) $connection['site_url'];
	}

	/** This site's address as the service keeps it. */
	public static function site_url(): string {
		return untrailingslashit( home_url() );
	}

	/** @return array{poll_secret: string, proof: string, email: string, started: int}|null */
	public static function pending(): ?array {
		$pending = get_option( self::OPTION_PENDING );
		if ( ! is_array( $pending ) || empty( $pending['proof'] ) || (int) ( $pending['started'] ?? 0 ) < time() - self::PENDING_FOR ) {
			return null;
		}
		return $pending;
	}

	/**
	 * Forgets the waiting registration, so the merchant can start again.
	 * The service drops its earlier links when the next one starts
	 * (dienst/src/shop/anmeldung.ts).
	 */
	public static function give_up(): void {
		delete_option( self::OPTION_PENDING );
	}

	/**
	 * Starts the registration. Returns null on success, or the reason the
	 * service gave (bad_address, private_address, no_proof, too_many, ...).
	 * Only called after the box for the data processing agreement was ticked;
	 * $user is who ticked it.
	 */
	public static function start( string $email, string $shop_name, string $user, string $purchase_key = '' ): ?string {
		$proof = wp_generate_password( 48, false, false );
		// Kept before the call: the service asks for it during the call.
		update_option(
			self::OPTION_PENDING,
			array( 'proof' => $proof, 'poll_secret' => '', 'email' => $email, 'started' => time() ),
			false
		);
		$answer = Service::public_request(
			'/api/connect/wordpress/start',
			array(
				'siteUrl'  => self::site_url(),
				'shopName' => $shop_name,
				'email'    => $email,
				'proof'    => $proof,
				'locale'   => 'de' === substr( get_user_locale(), 0, 2 ) ? 'de' : 'en',
				'contract' => array( 'accepted' => true, 'user' => $user ),
			) + ( '' === $purchase_key ? array() : array( 'purchaseKey' => $purchase_key ) )
		);
		if ( 200 !== $answer['status'] || empty( $answer['body']['pollSecret'] ) ) {
			delete_option( self::OPTION_PENDING );
			return is_array( $answer['body'] ) && isset( $answer['body']['error'] ) ? (string) $answer['body']['error'] : 'unreachable';
		}
		update_option(
			self::OPTION_PENDING,
			array( 'proof' => $proof, 'poll_secret' => (string) $answer['body']['pollSecret'], 'email' => $email, 'started' => time() ),
			false
		);
		return null;
	}

	/**
	 * Asks the service whether the merchant confirmed. On "connected" the key
	 * is kept and the shop is ready.
	 *
	 * @return string "connected", "pending", "unknown" (expired or never started) or "unreachable".
	 */
	public static function poll(): string {
		$pending = self::pending();
		if ( null === $pending || '' === $pending['poll_secret'] ) {
			delete_option( self::OPTION_PENDING );
			return 'unknown';
		}
		$answer = Service::public_request( '/api/connect/wordpress/status', array( 'pollSecret' => $pending['poll_secret'] ) );
		if ( 404 === $answer['status'] ) {
			delete_option( self::OPTION_PENDING );
			return 'unknown';
		}
		$body = is_array( $answer['body'] ) ? $answer['body'] : array();
		if ( 200 !== $answer['status'] ) {
			return 'unreachable';
		}
		if ( 'connected' !== ( $body['state'] ?? '' ) || empty( $body['shop'] ) || empty( $body['key'] ) ) {
			return 'pending';
		}
		update_option(
			Plugin::OPTION_CONNECTION,
			array( 'shop' => (string) $body['shop'], 'key' => (string) $body['key'], 'site_url' => self::site_url(), 'connected_at' => time() ),
			false
		);
		delete_option( self::OPTION_PENDING );
		self::connected();
		return 'connected';
	}

	/** What follows a new connection. */
	private static function connected(): void {
		// Never two review requests for one order (briefing-wordpress.md 3.4).
		Review_Request::withdraw_scheduled();
		Sync::mark_products_changed();
		Sync::schedule();
		Sync::run();
	}

	/**
	 * The plugin is deleted through WordPress (uninstall.php): the service
	 * revokes the key, stops sending and deletes the shop's data after 30 days,
	 * or at once on the merchant's click, with the links in a mail (decision W7).
	 */
	public static function uninstall(): void {
		if ( null !== self::get() ) {
			Service::shop_request( 'POST', 'uninstall', array() );
		}
		delete_option( Plugin::OPTION_CONNECTION );
		delete_option( self::OPTION_PENDING );
		Sync::unschedule();
	}

	/**
	 * The plugin is deactivated: sending stops, the data stays, the key too,
	 * so that activating again goes on where it stopped. Sending stays off
	 * until the merchant switches it on (as after a new Shopify install). A
	 * deactivated plugin does not call; without a subscription the service
	 * deletes the data 120 days after the last call (decision W7).
	 */
	public static function deactivated(): void {
		if ( null !== self::get() ) {
			Service::shop_request( 'POST', 'privacy/uninstalled', array() );
		}
		Sync::unschedule();
		// By hook alone: with a group, Action Scheduler only takes jobs without arguments.
		as_unschedule_all_actions( Outbox::HOOK );
	}

	/** Disconnects: the service revokes the key and stops sending; the plugin forgets it. */
	public static function disconnect(): void {
		if ( null !== self::get() ) {
			Service::shop_request( 'POST', 'disconnect', array() );
		}
		delete_option( Plugin::OPTION_CONNECTION );
		delete_option( self::OPTION_PENDING );
		Sync::unschedule();
	}

	/** The address the service asks for the proof. Public, it gives away nothing but a random value. */
	public static function proof_route(): void {
		register_rest_route(
			'fruity-reviews/v1',
			'/proof',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static function () {
					$pending = self::pending();
					if ( null === $pending ) {
						return new \WP_Error( 'fruity_reviews_no_registration', 'No registration is waiting.', array( 'status' => 404 ) );
					}
					return rest_ensure_response( array( 'proof' => $pending['proof'] ) );
				},
			)
		);
	}
}
