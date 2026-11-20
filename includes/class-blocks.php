<?php
/**
 * The two blocks "Review stars" and "Review list" (decision W4), for block
 * themes and the block editor. Rendered on the server by class-display.php,
 * so the first view needs no script, as with the shortcodes.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

use WP_Block;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the blocks and their editor script.
 */
final class Blocks {

	public static function register(): void {
		// After the assets and translations of the plugin (init, priority 10).
		add_action( 'init', array( self::class, 'register_blocks' ), 20 );
	}

	public static function register_blocks(): void {
		wp_register_script(
			'fruity-reviews-blocks',
			plugins_url( 'blocks/editor.js', FRUITY_REVIEWS_FILE ),
			array( 'wp-blocks', 'wp-element', 'wp-server-side-render', 'wp-block-editor', 'wp-components' ),
			FRUITY_REVIEWS_VERSION,
			true
		);
		wp_localize_script(
			'fruity-reviews-blocks',
			'fruityReviewsBlocks',
			array(
				'stars'            => __( 'Review stars', 'fruity-reviews' ),
				'list'             => __( 'Review list', 'fruity-reviews' ),
				'placeholder'      => __( 'shows up at a product with reviews.', 'fruity-reviews' ),
				'settings'         => __( 'Settings', 'fruity-reviews' ),
				'heading'          => __( 'Heading', 'fruity-reviews' ),
				'headingHelp'      => __( 'Empty: "Reviews".', 'fruity-reviews' ),
				'initialCount'     => __( 'Reviews shown first', 'fruity-reviews' ),
				'showDistribution' => __( 'Show distribution of stars', 'fruity-reviews' ),
			)
		);
		register_block_type( dirname( FRUITY_REVIEWS_FILE ) . '/blocks/stars', array( 'render_callback' => array( self::class, 'render_stars' ) ) );
		register_block_type( dirname( FRUITY_REVIEWS_FILE ) . '/blocks/list', array( 'render_callback' => array( self::class, 'render_list' ) ) );
	}

	/**
	 * The product of a block: set in the block, else the one of the template
	 * (block context), else the one of the page. In the editor's preview the
	 * editor passes the post it shows.
	 */
	private static function product_of( array $attributes, $block ): int {
		$given = (int) ( $attributes['productId'] ?? 0 );
		if ( $given > 0 ) {
			return $given;
		}
		if ( $block instanceof WP_Block && 'product' === ( $block->context['postType'] ?? '' ) && ! empty( $block->context['postId'] ) ) {
			return (int) $block->context['postId'];
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, for the editor's preview.
		$preview = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
		if ( $preview > 0 && 'product' === get_post_type( $preview ) ) {
			return $preview;
		}
		return Display::product_id();
	}

	public static function render_stars( array $attributes, string $content = '', $block = null ): string {
		return Display::render_stars( self::product_of( $attributes, $block ) );
	}

	public static function render_list( array $attributes, string $content = '', $block = null ): string {
		return Display::render_list(
			self::product_of( $attributes, $block ),
			array(
				'heading'      => (string) ( $attributes['heading'] ?? '' ),
				'initial'      => (int) ( $attributes['initialCount'] ?? Display::DEFAULT_INITIAL ),
				'distribution' => (bool) ( $attributes['showDistribution'] ?? true ),
			)
		);
	}
}
