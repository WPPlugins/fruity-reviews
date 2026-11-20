<?php
/**
 * Start of the plugin: hooks everything in once WooCommerce is there.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the parts of the plugin together. Holds no state of its own.
 */
final class Plugin {

	/**
	 * Option that holds the connection to the service. Empty until the
	 * merchant connects (decision W2). Not autoloaded: it is only needed on
	 * the plugin's own pages and in the background jobs.
	 */
	public const OPTION_CONNECTION = 'fruity_reviews_connection';

	/**
	 * How the shop addresses its customers in German, "du" or "sie", as the
	 * merchant chose it in the settings (mirrored from the service,
	 * class-sync.php). Absent while there is no choice.
	 */
	public const OPTION_ADDRESS = 'fruity_reviews_address';

	/**
	 * Called on plugins_loaded. Without WooCommerce there is nothing to do;
	 * WordPress itself refuses to activate the plugin then ("Requires
	 * Plugins"), this only covers WooCommerce being switched off later.
	 */
	public static function boot(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		// What the tier includes is asked once per request (class-admin.php), never kept in a persistent cache.
		wp_cache_add_non_persistent_groups( array( 'fruity_reviews_request' ) );
		// German comes with the plugin, until translate.wordpress.org has it.
		add_action( 'init', array( self::class, 'load_translations' ) );
		Connection::register();
		Sync::register();
		Orders::register();
		Outbox::register();
		Consent::register();
		Review_Request::register();
		Display::register();
		Blocks::register();
		Placement::register();
		Preview::register();
		Shop_Routes::register();
		Privacy::register();
		if ( is_admin() ) {
			Admin::register();
		}
	}

	public static function load_translations(): void {
		$dir = dirname( plugin_basename( FRUITY_REVIEWS_FILE ) ) . '/languages';
		load_plugin_textdomain( 'fruity-reviews', false, $dir );
		// "Deutsch (Sie)" has no file of its own: the merchant's screens keep
		// the plugin's own voice, and the texts for customers take the
		// formal variant through formal_address(). Without this the plugin
		// would show English on such sites. A formal file from
		// translate.wordpress.org, once there is one, wins. The return value
		// of load_plugin_textdomain() cannot tell: since WordPress 6.7 it is
		// true before anything is loaded.
		if ( 'de_DE_formal' === determine_locale() && ! self::has_translation_file( 'de_DE_formal', WP_PLUGIN_DIR . '/' . $dir ) ) {
			load_textdomain( 'fruity-reviews', WP_PLUGIN_DIR . '/' . $dir . '/fruity-reviews-de_DE.mo', 'de_DE_formal' );
		}
	}

	/** Whether a translation file for this locale exists, shipped or from translate.wordpress.org. */
	private static function has_translation_file( string $locale, string $own_dir ): bool {
		foreach ( array( $own_dir, WP_LANG_DIR . '/plugins' ) as $dir ) {
			foreach ( array( '.l10n.php', '.mo' ) as $ext ) {
				if ( file_exists( $dir . '/fruity-reviews-' . $locale . $ext ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether texts for customers address them with "Sie": as the merchant
	 * chose, and without a choice when the site language is "Deutsch (Sie)".
	 */
	public static function formal_address(): bool {
		$chosen = (string) get_option( self::OPTION_ADDRESS, '' );
		if ( 'sie' === $chosen || 'du' === $chosen ) {
			return 'sie' === $chosen;
		}
		return 'de_DE_formal' === get_locale();
	}

	/**
	 * Whether the shop is connected to the service, at this site address
	 * (class-connection.php). A copy of the site under another address is not.
	 */
	public static function is_connected(): bool {
		return null !== Connection::get();
	}
}
