<?php
/**
 * Where the reviews appear by themselves, and what changes with "Anzeige
 * übernehmen" (decisions W4 and W5, briefing-wordpress.md 4.2 and 4.3).
 *
 * Before "Anzeige übernehmen" the shop keeps showing WooCommerce's own
 * stars and reviews; the plugin only adds its list as a tab of its own at the
 * product. Two sets of stars at one title would be confusing.
 *
 * After "Anzeige übernehmen":
 * - average, number and distribution of every product come from our reviews,
 *   read through WooCommerce's own getters, so stars in lists, blocks and
 *   WooCommerce's structured data agree. Nothing is written into
 *   WooCommerce's reviews, so switching back restores everything;
 * - the "Reviews" tab is ours, under WooCommerce's own key; in a classic
 *   theme the stars under the title are ours too, in a block theme
 *   WooCommerce's block shows our figures there;
 * - WooCommerce's review form is closed, so nobody reviews without an
 *   invitation (briefing chapter 2). WooCommerce's setting "Enable product
 *   reviews" stays on: off, WooCommerce would also hide the stars in lists;
 * - the reviews in the structured data are ours, unless the merchant
 *   switched structured data off.
 *
 * "Automatically at the product page" can be switched off for merchants who
 * place the blocks or shortcodes themselves.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks into the product page and WooCommerce's ratings.
 */
final class Placement {

	/** "yes" (default) or "no": list and stars at the product page by themselves. */
	public const OPTION_AUTO = 'fruity_reviews_auto_display';

	/** "below" (default) or "above": the stars at the product's title. */
	public const OPTION_STAR_POSITION = 'fruity_reviews_star_position';

	/** "yes" (default) or "no": reviews in the structured data for search engines. */
	public const OPTION_STRUCTURED_DATA = 'fruity_reviews_structured_data';

	/** Reviews in the structured data, at most. */
	private const STRUCTURED_REVIEWS = 5;

	public static function register(): void {
		add_filter( 'woocommerce_product_tabs', array( self::class, 'tabs' ), 98 );
		// The title is at 5, WooCommerce's own rating at 10.
		add_action( 'woocommerce_single_product_summary', array( self::class, 'title_stars' ), self::above_title() ? 4 : 9 );
		add_action( 'woocommerce_after_shop_loop_item_title', array( self::class, 'loop_stars' ), 4 );
		add_filter( 'woocommerce_product_get_average_rating', array( self::class, 'average_rating' ), 10, 2 );
		add_filter( 'woocommerce_product_get_rating_counts', array( self::class, 'rating_counts' ), 10, 2 );
		add_filter( 'woocommerce_product_get_review_count', array( self::class, 'review_count' ), 10, 2 );
		add_filter( 'comments_open', array( self::class, 'comments_open' ), 10, 2 );
		add_filter( 'woocommerce_structured_data_product', array( self::class, 'structured_data' ), 10, 2 );
		add_filter( 'woocommerce_product_get_rating_html', array( self::class, 'rating_note' ), 10, 2 );
	}

	/**
	 * WooCommerce's stars showing our figures, in product lists: a short line that
	 * the check is explained at the product (§ 5b Abs. 3 UWG). These stars are
	 * inside the link to the product, so a link or anything to open cannot go here.
	 *
	 * @param string $html   WooCommerce's stars.
	 * @param float  $rating The rating shown.
	 */
	public static function rating_note( $html, $rating ): string {
		if ( ! self::taken_over() || '' === (string) $html || ! ( $rating > 0 ) || is_singular( 'product' ) ) {
			return (string) $html;
		}
		return $html . '<small class="fruity-reviews__list-note">' . esc_html__( 'How reviews are checked: see the product page', 'fruity-reviews' ) . '</small>';
	}

	public static function taken_over(): bool {
		return 'yes' === get_option( Sync::OPTION_STANDARD_FIELDS );
	}

	public static function automatic(): bool {
		return 'no' !== get_option( self::OPTION_AUTO, 'yes' );
	}

	/**
	 * The tab at the product: next to WooCommerce's before "Anzeige
	 * übernehmen", in its place after. No tab without reviews.
	 *
	 * @param array $tabs WooCommerce's tabs.
	 */
	public static function tabs( $tabs ): array {
		$tabs = is_array( $tabs ) ? $tabs : array();
		if ( self::taken_over() ) {
			unset( $tabs['reviews'] );
		}
		if ( ! self::automatic() ) {
			return $tabs;
		}
		$product_id = Display::product_id();
		$data       = Display::shown( $product_id );
		if ( null === $data ) {
			return $tabs;
		}
		// Once taken over, under WooCommerce's own key: its links to
		// "#reviews" (at the stars under the title) then lead to our list.
		$tabs[ self::taken_over() ? 'reviews' : 'fruity_reviews' ] = array(
			/* translators: %s: number of reviews */
			'title'    => sprintf( __( 'Reviews (%s)', 'fruity-reviews' ), number_format_i18n( (int) $data['summary']['count'] ) ),
			'priority' => 30,
			'callback' => static function () use ( $product_id ) {
				echo Display::render_list( $product_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Display.
			},
		);
		return $tabs;
	}

	/**
	 * Our stars under the title, in place of WooCommerce's, once taken over.
	 * Runs just before WooCommerce's rating (priority 10) and removes it.
	 *
	 * Classic themes only. A block theme has WooCommerce's block "Product
	 * Rating" at the title, which shows our figures through the getters
	 * below; ours next to it would be a second set of stars.
	 */
	public static function title_stars(): void {
		if ( ! self::taken_over() || ! self::automatic() || self::block_theme() ) {
			return;
		}
		remove_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_rating', 10 );
		echo Display::render_stars( Display::product_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Display.
	}

	public static function above_title(): bool {
		return 'above' === get_option( self::OPTION_STAR_POSITION, 'below' );
	}

	/**
	 * The stars in product lists once taken over. WooCommerce draws its own
	 * there only while its reviews are switched on (wc_review_ratings_enabled(),
	 * loop/rating.php), and a shop that uses this plugin usually has them off;
	 * so the plugin draws them itself and takes WooCommerce's out, which would
	 * otherwise show twice.
	 */
	public static function loop_stars(): void {
		if ( ! self::taken_over() || self::block_theme() ) {
			return;
		}
		remove_action( 'woocommerce_after_shop_loop_item_title', 'woocommerce_template_loop_rating', 5 );
		global $product;
		if ( $product instanceof WC_Product ) {
			echo Display::render_loop_stars( $product->get_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Display.
		}
	}

	/** Whether the active theme is a block theme. Filterable for tests. */
	private static function block_theme(): bool {
		return (bool) apply_filters( 'fruity_reviews_block_theme', wp_is_block_theme() );
	}

	/** @param mixed $value WooCommerce's value. */
	public static function average_rating( $value, $product ) {
		if ( ! self::taken_over() || ! $product instanceof WC_Product ) {
			return $value;
		}
		$data = Display::data( $product->get_id() );
		return null === $data ? 0 : (float) $data['summary']['average'];
	}

	/** @param mixed $value WooCommerce's value: star value => number. */
	public static function rating_counts( $value, $product ) {
		if ( ! self::taken_over() || ! $product instanceof WC_Product ) {
			return $value;
		}
		$data = Display::data( $product->get_id() );
		if ( null === $data ) {
			return array();
		}
		$counts = array();
		foreach ( (array) ( $data['summary']['distribution'] ?? array() ) as $star => $n ) {
			if ( (int) $n > 0 ) {
				$counts[ (int) $star ] = (int) $n;
			}
		}
		return $counts;
	}

	/** @param mixed $value WooCommerce's value. */
	public static function review_count( $value, $product ) {
		if ( ! self::taken_over() || ! $product instanceof WC_Product ) {
			return $value;
		}
		$data = Display::data( $product->get_id() );
		return null === $data ? 0 : (int) $data['summary']['count'];
	}

	/** Closes WooCommerce's review form at products once taken over. */
	public static function comments_open( $open, $post_id ) {
		return self::taken_over() && 'product' === get_post_type( $post_id ) ? false : $open;
	}

	/**
	 * WooCommerce's structured data of a product, once taken over: our
	 * figures and our newest reviews, or none at all if switched off.
	 *
	 * @param array      $markup  WooCommerce's markup.
	 * @param WC_Product $product The product.
	 */
	public static function structured_data( $markup, $product ): array {
		$markup = is_array( $markup ) ? $markup : array();
		if ( ! self::taken_over() || ! $product instanceof WC_Product ) {
			return $markup;
		}
		unset( $markup['aggregateRating'], $markup['review'] );
		$data = Display::data( $product->get_id() );
		if ( null === $data || 'no' === get_option( self::OPTION_STRUCTURED_DATA, 'yes' ) ) {
			return $markup;
		}
		// Only reviews given in this shop. Reviews taken over from another
		// shop of the merchant are neither in the figures nor listed here:
		// Google accepts no syndicated reviews (docs/recht/
		// bewertungen-aus-anderen-shops.md, condition 6).
		if ( empty( $data['summary']['count'] ) ) {
			return $markup;
		}
		$markup['aggregateRating'] = array(
			'@type'       => 'AggregateRating',
			'ratingValue' => (float) $data['summary']['average'],
			'reviewCount' => (int) $data['summary']['count'],
			'bestRating'  => 5,
			'worstRating' => 1,
		);
		$own = array_values( array_filter( $data['latest'], static fn( $review ) => empty( $review['origin_shop'] ) ) );
		$reviews = array();
		foreach ( array_slice( $own, 0, self::STRUCTURED_REVIEWS ) as $review ) {
			$reviews[] = array(
				'@type'         => 'Review',
				'reviewRating'  => array( '@type' => 'Rating', 'ratingValue' => (int) $review['rating'], 'bestRating' => 5, 'worstRating' => 1 ),
				'author'        => array( '@type' => 'Person', 'name' => (string) $review['name'] ),
				'datePublished' => substr( (string) $review['date'], 0, 10 ),
				'reviewBody'    => (string) $review['text'],
			);
		}
		if ( array() !== $reviews ) {
			$markup['review'] = $reviews;
		}
		return $markup;
	}
}
