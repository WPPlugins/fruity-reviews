<?php
/**
 * A preview of the display with sample reviews, for styling it before the
 * first real review exists. A new shop has none, and without reviews the
 * product page shows nothing of the plugin.
 *
 * Shown only to users who may manage WooCommerce, on the shop's pages, and
 * only for products without real reviews: while the setting is on, or for
 * one page opened with ?fruity_reviews_preview=1 (the setup step "Check the
 * display at a product" links there). Visitors never see it. The samples
 * reach the review tab, the list and the stars and nothing else: not the
 * structured data, not WooCommerce's rating fields, not the service
 * (class-placement.php reads Display::data(), never shown()). A page with a
 * preview is not cached.
 *
 * Counterpart of the theme editor preview of the Shopify blocks
 * (fruity-reviews-dev/extensions/bewertungen/snippets/fruity-reviews-preview.liquid).
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

/**
 * Sample data in the shape the service sends, and when to show it.
 */
final class Preview {

	/** "yes" while the merchant has the preview switched on. */
	public const OPTION = 'fruity_reviews_preview';

	/** The query parameter that shows the preview for one page. */
	public const QUERY = 'fruity_reviews_preview';

	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'no_cache' ) );
	}

	/** Whether this request shows sample reviews where there are no real ones. */
	public static function active(): bool {
		if ( is_admin() || ! is_user_logged_in() || ! current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only switches a view for this user.
		return 'yes' === get_option( self::OPTION ) || isset( $_GET[ self::QUERY ] );
	}

	/** A page that may show the preview is not stored by page caches. */
	public static function no_cache(): void {
		if ( self::active() && is_singular( 'product' ) ) {
			nocache_headers();
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
		}
	}

	/** The address of a product page with the preview, for the setup step. */
	public static function url( string $product_url ): string {
		return '' === $product_url ? '' : add_query_arg( self::QUERY, '1', $product_url );
	}

	/**
	 * Five sample reviews: different ratings, a verified purchase, one taken
	 * over from an earlier system, a reply of the shop. The figures match
	 * them. Marked "preview" so the list shows the banner and no report links.
	 *
	 * @return array{summary: array, latest: array, preview: true}
	 */
	public static function sample(): array {
		$day    = DAY_IN_SECONDS;
		$now    = time();
		$date   = static fn( int $days_ago ): string => gmdate( 'Y-m-d\TH:i:s\Z', $now - $days_ago * $day );
		$source = __( 'Earlier system', 'fruity-reviews' );
		$latest = array(
			array( 'id' => 0, 'rating' => 5, 'name' => 'Anna K.', 'date' => $date( 3 ), 'text' => __( 'Exactly as described, well packed and delivered fast. I would order again any time.', 'fruity-reviews' ), 'badge' => 'verified_purchase', 'source' => null, 'incentivized' => false, 'reply' => __( 'Thank you very much for your kind words!', 'fruity-reviews' ), 'origin_shop' => null ),
			array( 'id' => 0, 'rating' => 4, 'name' => 'Thomas B.', 'date' => $date( 9 ), 'text' => __( 'Good quality. One star off because delivery took a few days longer than expected.', 'fruity-reviews' ), 'badge' => 'verified_purchase', 'source' => null, 'incentivized' => false, 'reply' => null, 'origin_shop' => null ),
			array( 'id' => 0, 'rating' => 5, 'name' => 'Petra S.', 'date' => $date( 21 ), 'text' => __( 'Fits perfectly. The advice by phone before ordering was very helpful.', 'fruity-reviews' ), 'badge' => 'verified_purchase', 'source' => null, 'incentivized' => false, 'reply' => null, 'origin_shop' => null ),
			array( 'id' => 0, 'rating' => 2, 'name' => __( 'Anonymous', 'fruity-reviews' ), 'date' => $date( 40 ), 'text' => __( 'The colour looks different from the photo. The product itself is fine.', 'fruity-reviews' ), 'badge' => 'verified_purchase', 'source' => null, 'incentivized' => false, 'reply' => __( 'Thank you for the hint, we will take new photos.', 'fruity-reviews' ), 'origin_shop' => null ),
			array( 'id' => 0, 'rating' => 5, 'name' => 'Michael R.', 'date' => $date( 95 ), 'text' => __( 'Have been using it for months without any problem.', 'fruity-reviews' ), 'badge' => 'imported', 'source' => $source, 'incentivized' => false, 'reply' => null, 'origin_shop' => null ),
		);
		return array(
			'summary' => array(
				'count'          => 5,
				'average'        => 4.2,
				'average_short'  => 4.2,
				'with_text'      => 5,
				'list_with_text' => 5,
				'list_count'     => 5,
				'distribution'   => array( '5' => 3, '4' => 1, '3' => 0, '2' => 1, '1' => 0 ),
				'imported_from'  => array( $source ),
			),
			'latest'  => $latest,
			'preview' => true,
		);
	}
}
