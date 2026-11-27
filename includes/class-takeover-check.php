<?php
/**
 * Whether "Anzeige übernehmen" can be switched on without harm, and switching
 * it on by itself once when nothing is in the way.
 *
 * The takeover writes nothing: it filters WooCommerce's stars, count and
 * distribution and closes WooCommerce's review form (class-placement.php).
 * Two things can still go wrong, and this check finds them:
 *
 * - WooCommerce's own reviews exist: they stay stored but are no longer
 *   shown. The merchant should import them first.
 * - Another plugin hooks into the same getters (any review plugin, known or
 *   not): then one of the two wins, or stars show twice. Found by looking at
 *   who else is registered on those filters, not by a list of plugin names.
 *
 * Once per site, on the first admin page after connecting, the plugin takes
 * over by itself if the check is clean and the merchant has not decided yet
 * (docs: CHANGELOG 2026-11-27). After that only the merchant switches.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

final class Takeover_Check {

	/** Set once the automatic takeover was considered, or the merchant switched. */
	public const OPTION_DONE = 'fruity_reviews_takeover_checked';

	/** For the notice after the automatic takeover, per user. */
	private const NOTICE = 'fruity_reviews_auto_takeover_';

	/** The getters the takeover filters; someone else on them competes with it. */
	private const HOOKS = array(
		'woocommerce_product_get_average_rating',
		'woocommerce_product_get_review_count',
		'woocommerce_product_get_rating_counts',
	);

	/**
	 * What is in the way of the takeover.
	 *
	 * @return array{woo_reviews: int, others: array<int, string>}
	 */
	public static function run(): array {
		return array(
			'woo_reviews' => self::woo_reviews(),
			'others'      => self::others(),
		);
	}

	/** @param array{woo_reviews: int, others: array<int, string>} $result */
	public static function clean( array $result ): bool {
		return 0 === $result['woo_reviews'] && array() === $result['others'];
	}

	/** Approved comments at products, which is where WooCommerce keeps its reviews. */
	private static function woo_reviews(): int {
		return (int) get_comments(
			array(
				'post_type'    => 'product',
				'status'       => 'approve',
				'type__not_in' => array( 'order_note', 'webhook_delivery' ),
				'count'        => true,
			)
		);
	}

	/**
	 * Names of the plugins (or the theme) registered on the getters, besides
	 * this plugin and WooCommerce itself.
	 *
	 * @return array<int, string>
	 */
	public static function others(): array {
		global $wp_filter;
		$own   = wp_normalize_path( dirname( __DIR__ ) . '/includes/' );
		$wc    = defined( 'WC_ABSPATH' ) ? wp_normalize_path( (string) WC_ABSPATH ) : '';
		$names = array();
		foreach ( self::HOOKS as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$file = self::file_of( $callback['function'] );
					if ( '' === $file || str_starts_with( $file, $own ) || ( '' !== $wc && str_starts_with( $file, $wc ) ) ) {
						continue;
					}
					$names[] = self::owner( $file );
				}
			}
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * The file a callback is defined in, or empty if it cannot be told.
	 *
	 * @param mixed $callback A callback as WordPress stores it.
	 */
	private static function file_of( $callback ): string {
		try {
			if ( is_string( $callback ) && str_contains( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) && 2 === count( $callback ) ) {
				$reflection = new \ReflectionMethod( $callback[0], (string) $callback[1] );
			} elseif ( $callback instanceof \Closure || is_string( $callback ) ) {
				$reflection = new \ReflectionFunction( $callback );
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$reflection = new \ReflectionMethod( $callback, '__invoke' );
			} else {
				return '';
			}
		} catch ( \ReflectionException $e ) {
			return '';
		}
		$file = $reflection->getFileName();
		return false === $file ? '' : wp_normalize_path( $file );
	}

	/** The plugin or theme a file belongs to, by name if WordPress knows it. */
	private static function owner( string $file ): string {
		$plugins = wp_normalize_path( WP_PLUGIN_DIR ) . '/';
		if ( str_starts_with( $file, $plugins ) ) {
			$folder = strtok( substr( $file, strlen( $plugins ) ), '/' );
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			foreach ( get_plugins() as $path => $data ) {
				if ( str_starts_with( $path, $folder . '/' ) || $path === $folder ) {
					return (string) $data['Name'];
				}
			}
			return (string) $folder;
		}
		if ( str_starts_with( $file, wp_normalize_path( get_theme_root() ) . '/' ) ) {
			/* translators: %s: theme name */
			return sprintf( __( 'Theme %s', 'fruity-reviews' ), wp_get_theme()->get( 'Name' ) );
		}
		return basename( dirname( $file ) );
	}

	/**
	 * Once per site: takes over by itself if nothing is in the way and the
	 * merchant has not switched yet. Called when a Fruity Reviews page opens.
	 */
	public static function maybe_auto(): void {
		if ( ! Plugin::is_connected() || 'yes' === get_option( self::OPTION_DONE ) ) {
			return;
		}
		if ( Placement::taken_over() ) {
			update_option( self::OPTION_DONE, 'yes', false );
			return;
		}
		$answer = Service::shop_request( 'GET', 'settings' );
		if ( 200 !== $answer['status'] || ! is_array( $answer['body'] ) ) {
			return; // Try again on the next page.
		}
		$display = (array) ( $answer['body']['display'] ?? array() );
		// The merchant has switched before (perhaps back): theirs to decide.
		if ( ! empty( $display['takenOver'] ) || ! empty( $display['by'] ) ) {
			update_option( self::OPTION_DONE, 'yes', false );
			return;
		}
		update_option( self::OPTION_DONE, 'yes', false );
		if ( ! self::clean( self::run() ) ) {
			return;
		}
		$put = Service::shop_request( 'PUT', 'settings/display', array( 'takenOver' => true, 'user' => __( 'Automatic: no other reviews found', 'fruity-reviews' ) ) );
		if ( 200 === $put['status'] ) {
			Sync::run();
			set_transient( self::NOTICE . get_current_user_id(), 1, DAY_IN_SECONDS );
		}
	}

	/** The notice after the automatic takeover, once. */
	public static function auto_notice(): void {
		$key = self::NOTICE . get_current_user_id();
		if ( ! get_transient( $key ) ) {
			return;
		}
		delete_transient( $key );
		echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Fruity Reviews has taken over the display of reviews: your shop had no WooCommerce reviews and no other review plugin. The stars in your shop, in product lists and for search engines now show these reviews. You can switch back under Settings.', 'fruity-reviews' ) . '</p></div>';
	}

	/** The result for the settings page, next to the switch, while it is off. */
	public static function render(): void {
		$result = self::run();
		if ( self::clean( $result ) ) {
			echo '<p>' . esc_html__( 'Check: no WooCommerce reviews and no other review plugin found. You can take over without anything getting lost.', 'fruity-reviews' ) . '</p>';
			return;
		}
		if ( $result['woo_reviews'] > 0 ) {
			/* translators: %s: number of reviews */
			echo '<p><strong>' . esc_html( sprintf( _n( '%s WooCommerce review exists. After taking over it is no longer shown; import it first under Import & export.', '%s WooCommerce reviews exist. After taking over they are no longer shown; import them first under Import & export.', $result['woo_reviews'], 'fruity-reviews' ), number_format_i18n( $result['woo_reviews'] ) ) ) . '</strong></p>';
		}
		if ( array() !== $result['others'] ) {
			/* translators: %s: plugin names */
			echo '<p><strong>' . esc_html( sprintf( __( 'Also changing WooCommerce\'s stars: %s. Switch it off before taking over, or check the display afterwards.', 'fruity-reviews' ), implode( ', ', $result['others'] ) ) ) . '</strong></p>';
		}
	}
}
