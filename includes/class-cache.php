<?php
/**
 * Empties the shop's page cache when what visitors see has changed: the
 * merchant saved display settings, switched the takeover, or the service
 * sent new figures for products (class-sync.php writes them to the post meta
 * directly, which no cache plugin notices).
 *
 * WordPress has no common way to empty a page cache, so the known cache
 * plugins are asked one by one, each through its own public interface,
 * read in its source on 2026-11-28. Hosts that bring their own cache plugin
 * are listed too (Raidboxes); 0.3.27 missed it, the plugin skipped the call
 * without a sign, and elastomer24 kept its old pages. Only the page cache of this site, where
 * a plugin allows that; nothing else it keeps. Until 0.3.26 nothing was
 * emptied, and at elastomer24 (Proxy Cache Purge with Varnish) a changed
 * setting stayed invisible to visitors (CHANGELOG 2026-11-28).
 *
 * A cache not listed here can listen to the action
 * `fruity_reviews_purge_cache`.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

final class Cache {

	/** Once per request is enough, however often something asks. */
	private static bool $done = false;

	/** The names of the caches asked in the last purge, for tests and support. */
	private static array $asked = array();

	/**
	 * Empties the page cache of this site in every known cache plugin.
	 *
	 * @return array<int, string> The caches that were asked.
	 */
	public static function purge_all(): array {
		if ( self::$done ) {
			return self::$asked;
		}
		self::$done  = true;
		self::$asked = array();

		// Proxy Cache Purge (Varnish, Nginx): what its "Purge cache (All Pages)" and
		// `wp varnish purge` do. Static; never `new VarnishPurger()`, that registers its hooks twice.
		if ( class_exists( 'VarnishPurger' ) && method_exists( 'VarnishPurger', 'purge_url' ) && method_exists( 'VarnishPurger', 'the_home_url' ) ) {
			\VarnishPurger::purge_url( \VarnishPurger::the_home_url() . '/?vhp-regex' );
			self::$asked[] = 'Proxy Cache Purge';
		}
		// Raidboxes: its own fork of Proxy Cache Purge 5.2.0 in its must-use plugins,
		// loaded when the box uses its Varnish (RB_CACHE). Same static calls, other
		// class name; read on the box of elastomer24, 2026-11-28.
		if ( class_exists( 'RBCachePlugin' ) && method_exists( 'RBCachePlugin', 'purge_url' ) && method_exists( 'RBCachePlugin', 'the_home_url' ) ) {
			\RBCachePlugin::purge_url( \RBCachePlugin::the_home_url() . '/?vhp-regex' );
			self::$asked[] = 'Raidboxes';
		}
		// WP Rocket: the page cache of the domain.
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
			self::$asked[] = 'WP Rocket';
		}
		// W3 Total Cache: the page cache only (w3tc_flush_all would also empty database, object and minify cache).
		if ( function_exists( 'w3tc_flush_posts' ) ) {
			w3tc_flush_posts();
			self::$asked[] = 'W3 Total Cache';
		}
		// LiteSpeed Cache: works behind a LiteSpeed server; from cron it is queued for the next request.
		if ( defined( 'LSCWP_V' ) ) {
			do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the cache plugin's own hook.
			self::$asked[] = 'LiteSpeed Cache';
		}
		// WP Super Cache: 0 is the whole cache of a single site; in a network only this site.
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache( is_multisite() ? get_current_blog_id() : 0 );
			self::$asked[] = 'WP Super Cache';
		}
		// WP Fastest Cache: the pages, not the minified files.
		if ( class_exists( 'WpFastestCache' ) ) {
			do_action( 'wpfc_clear_all_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the cache plugin's own hook.
			self::$asked[] = 'WP Fastest Cache';
		}
		// Cache Enabler: this site only.
		if ( class_exists( 'Cache_Enabler' ) ) {
			do_action( 'cache_enabler_clear_site_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the cache plugin's own hook.
			self::$asked[] = 'Cache Enabler';
		}
		// SiteGround Speed Optimizer: the cache of the whole home address; returns early if its caching is off.
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
			self::$asked[] = 'SiteGround Optimizer';
		}

		/**
		 * For a page cache the plugin does not know (a host's own, a CDN).
		 *
		 * @param array<int, string> $asked The caches already asked.
		 */
		do_action( 'fruity_reviews_purge_cache', self::$asked );
		return self::$asked;
	}

	/** For tests: allows the next purge in the same request. */
	public static function reset(): void {
		self::$done  = false;
		self::$asked = array();
	}
}
