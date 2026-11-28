<?php
/**
 * The reviews in the shop (briefing chapter 7, briefing-wordpress.md 4.2).
 * The same markup and order as the Shopify theme blocks
 * (fruity-reviews-dev/extensions/bewertungen/blocks/liste.liquid):
 * heading, figures, authenticity notice, reviews.
 *
 * Everything comes from the product meta the plugin fetched
 * (class-sync.php), so the first view needs no call to the service and no
 * script, and works while the service is down. "Mehr anzeigen" beyond the
 * reviews in the page and "Melden" need assets/fruity-reviews.js.
 *
 * The authenticity notice has no setting on purpose: always visible, not
 * collapsed, not switchable. Its sentences about taken-over and rewarded
 * reviews appear only if this product has such reviews.
 *
 * A line under the list may name Fruity Reviews: only if the merchant
 * switches it on in the settings, off by default, in every tier (plugin
 * directory guideline 10, docs/tarifmodell.md § 6.1). In the theme's font
 * and colour, a plain link with rel="nofollow noopener", no image, no
 * script, not in the structured data and not in the authenticity notice.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the stars and the list. Three ways lead here (decision W4):
 * blocks (class-blocks.php), shortcodes and the product page by itself
 * (class-placement.php).
 */
final class Display {

	/** Reviews with text shown before "Mehr anzeigen", unless set otherwise. */
	public const DEFAULT_INITIAL = 5;

	/** "yes" once the merchant switched on the line under the list. A new name: the old option was set by the service. */
	public const OPTION_CREDIT = 'fruity_reviews_show_credit';

	/** The merchant's accent colour from the service (class-sync.php), for stars and bars. Empty: the stylesheet's own. */
	public const OPTION_ACCENT = 'fruity_reviews_accent';

	/** "google" (default), "accent" or "custom": the colour of the stars and bars in the shop. */
	public const OPTION_STAR_COLOUR = 'fruity_reviews_star_colour';

	/** The colour for "custom", as #rrggbb. */
	public const OPTION_STAR_CUSTOM = 'fruity_reviews_star_custom';

	/** How the number of reviews stands at the title: "brackets" (default), "plain" or "none". */
	public const OPTION_STAR_COUNT = 'fruity_reviews_star_count';

	/** The yellow of Google's stars, the default (Manuel, 2026-11-28). */
	public const GOOGLE_YELLOW = '#fbbc04';

	/** Where the line under the list leads. */
	private const CREDIT_URL = 'https://fruity-reviews.de';

	public static function register(): void {
		add_action( 'init', array( self::class, 'register_assets' ) );
		add_shortcode( 'fruity_reviews_stars', array( self::class, 'stars_shortcode' ) );
		add_shortcode( 'fruity_reviews_list', array( self::class, 'list_shortcode' ) );
	}

	public static function register_assets(): void {
		wp_register_style( 'fruity-reviews', plugins_url( 'assets/fruity-reviews.css', FRUITY_REVIEWS_FILE ), array(), FRUITY_REVIEWS_VERSION );
		wp_register_script( 'fruity-reviews', plugins_url( 'assets/fruity-reviews.js', FRUITY_REVIEWS_FILE ), array(), FRUITY_REVIEWS_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
	}

	/**
	 * What a product shows, as the service sent it, or null without
	 * published reviews. The summary figures cover only reviews given in
	 * this shop; reviews taken over from another shop of the merchant
	 * (origin_shop) are in the list only. A product can therefore have a
	 * list and a count of 0.
	 *
	 * @return array{summary: array, latest: array}|null
	 */
	public static function data( int $product_id ): ?array {
		$raw  = $product_id > 0 ? get_post_meta( $product_id, Sync::META_DISPLAY, true ) : '';
		$data = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || ! is_array( $data['summary'] ?? null ) ) {
			return null;
		}
		$data['latest'] = is_array( $data['latest'] ?? null ) ? $data['latest'] : array();
		if ( empty( $data['summary']['count'] ) && array() === $data['latest'] ) {
			return null;
		}
		return $data;
	}

	/**
	 * What a product shows on the page: its real reviews, else the sample
	 * reviews of the preview while it runs for this user (class-preview.php).
	 * Only for the tab, the list and the stars; the structured data and
	 * WooCommerce's rating fields read data().
	 *
	 * @return array{summary: array, latest: array, preview?: true}|null
	 */
	public static function shown( int $product_id ): ?array {
		$data = self::data( $product_id );
		if ( null !== $data || $product_id <= 0 ) {
			return $data;
		}
		return Preview::active() ? Preview::sample() : null;
	}

	/** The product a block or shortcode is about: the given one, else the product of the page. */
	public static function product_id( $given = 0 ): int {
		$id = absint( $given );
		if ( $id > 0 ) {
			return $id;
		}
		global $product;
		if ( $product instanceof \WC_Product ) {
			return $product->get_id();
		}
		return is_singular( 'product' ) ? (int) get_the_ID() : 0;
	}

	/** "4,7" or "4.7", from the service's one-decimal value. */
	private static function average( array $summary ): string {
		return number_format_i18n( (float) ( $summary['average_short'] ?? $summary['average'] ?? 0 ), 1 );
	}

	/** Five stars filled up to `$rating`; the label is what a screen reader says. */
	private static function stars( float $rating, string $label ): string {
		return sprintf(
			'<span class="fruity-reviews__stars" role="img" aria-label="%s" style="--fruity-reviews-rating: %s;">★★★★★</span>',
			esc_attr( $label ),
			esc_attr( (string) round( $rating, 2 ) )
		);
	}

	/**
	 * The colour of stars and bars, as the merchant chose it: Google's yellow
	 * unless chosen otherwise, the shop's accent colour (the one of the mail
	 * and the review form), or an own colour. Until 0.3.22 it was always the
	 * accent colour, which made the stars blue in a shop with a blue accent.
	 * A theme can still override --fruity-reviews-star.
	 */
	public static function star_colour(): string {
		$choice = (string) get_option( self::OPTION_STAR_COLOUR, 'google' );
		if ( 'accent' === $choice ) {
			$accent = sanitize_hex_color( (string) get_option( self::OPTION_ACCENT, '' ) );
			return $accent ? $accent : self::GOOGLE_YELLOW;
		}
		if ( 'custom' === $choice ) {
			$custom = sanitize_hex_color( (string) get_option( self::OPTION_STAR_CUSTOM, '' ) );
			return $custom ? $custom : self::GOOGLE_YELLOW;
		}
		return self::GOOGLE_YELLOW;
	}

	private static function colour(): string {
		return ' style="--fruity-reviews-star: ' . esc_attr( self::star_colour() ) . ';"';
	}

	/**
	 * The authenticity notice (UWG § 5b Abs. 3), part of the summary as on
	 * large German shops: the core always visible under the figures, the
	 * whole of it under a heading that says what it holds (decided by Manuel
	 * on 2026-11-20, after LG Frankfurt 3-10 O 103/24 objected to a notice
	 * hidden entirely behind "Wettbewerbsrechtliche Hinweise"). Its
	 * sentences about taken-over, shared and rewarded reviews appear only if
	 * this product has such reviews.
	 *
	 * @param array $summary What the service says about this product's reviews.
	 */
	private static function notice( array $summary ): string {
		$items = array(
			__( 'Only customers who were invited by email after an order in this shop can leave a review. The link is tied to the order.', 'fruity-reviews' ),
			__( 'Positive and negative reviews are published alike.', 'fruity-reviews' ),
			__( 'Reviews are only rejected for insults, advertising, the wrong product or personal data.', 'fruity-reviews' ),
			__( 'Reviews with text appear once the shop approves them, at the latest after 7 days on their own.', 'fruity-reviews' ),
		);
		foreach ( (array) ( $summary['imported_from'] ?? array() ) as $source ) {
			/* translators: %s: name of an earlier review system */
			$items[] = sprintf( __( 'Reviews marked “Taken over from %s” come from an earlier review system and were not checked by this system.', 'fruity-reviews' ), (string) $source );
		}
		foreach ( (array) ( $summary['other_shops'] ?? array() ) as $other ) {
			/* translators: 1: address of another shop of the merchant, 2: the same address */
			$items[] = sprintf( __( 'Reviews marked “Published on %1$s” were first given on %2$s, another shop of the same merchant, for the same product. They do not count into the average or the number of reviews; whether the purchase was verified there is stated at the review.', 'fruity-reviews' ), (string) $other, (string) $other );
		}
		if ( ! empty( $summary['has_incentivized'] ) ) {
			$items[] = __( 'Reviews marked “Review with compensation” were given in return for a benefit in the earlier system.', 'fruity-reviews' );
		}
		return '<aside id="fruity-reviews-notice" class="fruity-reviews__notice" aria-label="' . esc_attr__( 'How we check the reviews', 'fruity-reviews' ) . '">'
			. '<p><strong>' . esc_html__( 'Genuine buyers:', 'fruity-reviews' ) . '</strong> ' . esc_html__( 'Only customers who were invited by email after an order in this shop can leave a review. Positive and negative reviews appear alike.', 'fruity-reviews' ) . '</p>'
			. '<details><summary>' . esc_html__( 'How we check the reviews', 'fruity-reviews' ) . '</summary><ul>'
			. implode( '', array_map( fn( $item ) => '<li>' . esc_html( $item ) . '</li>', $items ) )
			. '</ul></details></aside>';
	}

	/**
	 * Stars next to the product title: stars, average and the number of
	 * reviews, nothing else. The whole is a link to the list, where the
	 * notice how reviews are checked stands (§ 5b Abs. 3 UWG,
	 * docs/recht/wordpress/entscheidungen.md, question 21: a clear link at the
	 * stars). The number is underlined so the link can be seen; the merchant
	 * chooses "(2 reviews)", "2 reviews" or no number (count_shape()), and
	 * without a number the average carries the underline. Until 0.3.23
	 * an opening "How reviews are checked" stood here as well; it crowded the
	 * title (CHANGELOG 2026-11-28). The script opens the theme's tab with the
	 * list before jumping (assets/fruity-reviews.js). Nothing without reviews
	 * given in this shop.
	 */
	public static function render_stars( int $product_id ): string {
		$data = self::shown( $product_id );
		if ( null === $data || empty( $data['summary']['count'] ) ) {
			return '';
		}
		wp_enqueue_style( 'fruity-reviews' );
		$summary = $data['summary'];
		$average = self::average( $summary );
		$count   = (int) $summary['count'];
		/* translators: %s: average, e.g. 4.7 */
		$label = sprintf( __( '%s out of 5 stars', 'fruity-reviews' ), $average );
		/* translators: %s: number of reviews */
		$reviews = sprintf( _n( '%s review', '%s reviews', $count, 'fruity-reviews' ), number_format_i18n( $count ) );
		$shape   = self::count_shape();
		$html    = '<div class="fruity-reviews fruity-reviews--summary"' . self::colour() . '><a class="fruity-reviews__jump" href="#fruity-reviews">'
			. self::stars( (float) $summary['average'], $label )
			. ' <span aria-hidden="true"' . ( 'none' === $shape ? ' class="fruity-reviews__count"' : '' ) . '>' . esc_html( $average ) . '</span>';
		if ( 'none' !== $shape ) {
			$html .= ' <span class="fruity-reviews__count">' . esc_html( 'brackets' === $shape ? '(' . $reviews . ')' : $reviews ) . '</span>';
		}
		return $html . '</a></div>';
	}

	/** "brackets", "plain" or "none", as the merchant chose it under Settings. */
	public static function count_shape(): string {
		$shape = (string) get_option( self::OPTION_STAR_COUNT, 'brackets' );
		return in_array( $shape, array( 'plain', 'none' ), true ) ? $shape : 'brackets';
	}

	/**
	 * The stars in product lists (shop, categories, search): stars, average,
	 * count and the short line that the check is explained at the product
	 * (§ 5b Abs. 3 UWG; a link cannot go here, the card is a link). Real
	 * reviews only, no preview: sample stars at every product would mislead.
	 *
	 * @param int $product_id Product.
	 */
	public static function render_loop_stars( int $product_id ): string {
		$data = self::data( $product_id );
		if ( null === $data || empty( $data['summary']['count'] ) ) {
			return '';
		}
		wp_enqueue_style( 'fruity-reviews' );
		$summary = $data['summary'];
		$average = self::average( $summary );
		/* translators: %s: average, e.g. 4.7 */
		$label = sprintf( __( '%s out of 5 stars', 'fruity-reviews' ), $average );
		return '<div class="fruity-reviews fruity-reviews--loop"' . self::colour() . '>'
			. self::stars( (float) $summary['average'], $label )
			. ' <span aria-hidden="true">' . esc_html( $average ) . '</span> <span>(' . esc_html( number_format_i18n( (int) $summary['count'] ) ) . ')</span>'
			. '<small class="fruity-reviews__list-note">' . esc_html__( 'How reviews are checked: see the product page', 'fruity-reviews' ) . '</small></div>';
	}

	/**
	 * The list: heading, figures, authenticity notice, reviews.
	 *
	 * @param int   $product_id Product.
	 * @param array $args       heading (string), initial (int), distribution (bool).
	 */
	public static function render_list( int $product_id, array $args = array() ): string {
		$data = self::shown( $product_id );
		if ( null === $data ) {
			return '';
		}
		wp_enqueue_style( 'fruity-reviews' );
		wp_enqueue_script( 'fruity-reviews' );
		$summary  = $data['summary'];
		$latest   = $data['latest'];
		$heading  = '' !== trim( (string) ( $args['heading'] ?? '' ) ) ? (string) $args['heading'] : __( 'Reviews', 'fruity-reviews' );
		$initial  = max( 1, min( 10, (int) ( $args['initial'] ?? self::DEFAULT_INITIAL ) ) );
		$count    = (int) $summary['count'];
		$with     = (int) ( $summary['with_text'] ?? 0 );
		// The whole list, own and taken-over reviews, with and without text,
		// for "Mehr anzeigen". Older fields have only list_with_text, or neither.
		$listed   = (int) ( $summary['list_count'] ?? $summary['list_with_text'] ?? $with );
		$average  = self::average( $summary );
		$shop     = get_bloginfo( 'name' );
		$preview  = ! empty( $data['preview'] );

		$texts = array(
			'show_more'          => __( 'Show more', 'fruity-reviews' ),
			'loading'            => __( 'Loading …', 'fruity-reviews' ),
			/* translators: %s: star rating, e.g. 4 */
			'review_stars_label' => sprintf( __( '%s out of 5 stars', 'fruity-reviews' ), '__n__' ),
			'verified_purchase'  => __( 'Verified purchase', 'fruity-reviews' ),
			/* translators: %s: name of an earlier review system */
			'imported'           => sprintf( __( 'Taken over from %s', 'fruity-reviews' ), '__source__' ),
			'incentivized'       => __( 'Review with compensation', 'fruity-reviews' ),
			/* translators: %s: address of another shop of the merchant */
			'origin_shop'          => sprintf( __( 'Published on %s', 'fruity-reviews' ), '__shop__' ),
			'origin_shop_verified' => __( 'Purchase verified there', 'fruity-reviews' ),
			/* translators: %s: shop name */
			'reply_from'         => sprintf( __( 'Reply from %s', 'fruity-reviews' ), '__shop__' ),
			'report'             => __( 'Report', 'fruity-reviews' ),
			'legal'              => __( 'Report a legal violation', 'fruity-reviews' ),
			'report_label'       => __( 'What is wrong with this review? (optional)', 'fruity-reviews' ),
			'report_send'        => __( 'Send report', 'fruity-reviews' ),
			'report_cancel'      => __( 'Cancel', 'fruity-reviews' ),
			'report_thanks'      => __( 'Thank you. The report goes to the shop.', 'fruity-reviews' ),
			'report_failed'      => __( 'That did not work. Please try again later.', 'fruity-reviews' ),
		);

		ob_start();
		?>
		<section id="fruity-reviews" class="fruity-reviews fruity-reviews--list" aria-labelledby="fruity-reviews-heading"<?php echo self::colour(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in colour(). ?>
			data-product="<?php echo esc_attr( (string) $product_id ); ?>"
			data-total="<?php echo esc_attr( (string) $listed ); ?>"
			data-loaded="<?php echo esc_attr( (string) count( $latest ) ); ?>"
			data-endpoint="<?php echo esc_url( rest_url( 'fruity-reviews/v1/' ) ); ?>"
			data-locale="<?php echo esc_attr( str_replace( '_', '-', determine_locale() ) ); ?>"
			data-shop="<?php echo esc_attr( $shop ); ?>"
			data-legal="<?php echo esc_url( self::legal_url( 0 ) ); ?>"
			data-texts="<?php echo esc_attr( (string) wp_json_encode( $texts ) ); ?>">
			<?php if ( $preview ) : ?>
				<p class="fruity-reviews__preview"><strong><?php esc_html_e( 'Preview with sample reviews, visible only to you.', 'fruity-reviews' ); ?></strong> <?php esc_html_e( 'Visitors see nothing here until the first real review. Switch the preview off in the plugin settings.', 'fruity-reviews' ); ?></p>
			<?php endif; ?>
			<h2 id="fruity-reviews-heading"><?php echo esc_html( $heading ); ?></h2>

			<?php // No figures and no stars for a product whose only reviews are taken over from another shop. ?>
			<?php if ( $count > 0 ) : ?>
			<div class="fruity-reviews__head">
				<div class="fruity-reviews__summary">
					<p class="fruity-reviews__figures">
						<?php
						/* translators: %s: average, e.g. 4.7 */
						echo self::stars( (float) $summary['average'], sprintf( __( '%s out of 5 stars', 'fruity-reviews' ), $average ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in stars().
						?>
						<strong aria-hidden="true"><?php echo esc_html( $average ); ?></strong>
						<span>
							<?php
							/* translators: %s: number of reviews */
							echo esc_html( sprintf( _n( '%s review', '%s reviews', $count, 'fruity-reviews' ), number_format_i18n( $count ) ) );
							echo ', ';
							/* translators: %s: number of reviews with text */
							echo esc_html( sprintf( _n( '%s with text', '%s with text', $with, 'fruity-reviews' ), number_format_i18n( $with ) ) );
							?>
						</span>
					</p>
					<?php echo self::notice( $summary ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in notice(). ?>
				</div>
				<?php if ( ! isset( $args['distribution'] ) || $args['distribution'] ) : ?>
					<ul class="fruity-reviews__distribution">
						<?php for ( $star = 5; $star >= 1; $star-- ) : ?>
							<?php
							$n     = (int) ( $summary['distribution'][ (string) $star ] ?? 0 );
							$share = $count > 0 ? round( $n * 100 / $count ) : 0;
							?>
							<li>
								<span><?php /* translators: %s: star value */ echo esc_html( sprintf( _n( '%s star', '%s stars', $star, 'fruity-reviews' ), number_format_i18n( $star ) ) ); ?></span>
								<span class="fruity-reviews__bar" aria-hidden="true"><span style="width: <?php echo esc_attr( (string) $share ); ?>%;"></span></span>
								<span><?php echo esc_html( number_format_i18n( $n ) ); ?></span>
							</li>
						<?php endfor; ?>
					</ul>
				<?php endif; ?>
			</div>
			<?php else : ?>
				<?php echo self::notice( $summary ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in notice(). ?>
			<?php endif; ?>

			<?php if ( array() !== $latest ) : ?>
				<ul class="fruity-reviews__reviews">
					<?php foreach ( array_slice( $latest, 0, $initial ) as $review ) { echo self::review( $review, $shop ); } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in review(). ?>
				</ul>
				<?php if ( count( $latest ) > $initial ) : ?>
					<details class="fruity-reviews__more">
						<summary><?php esc_html_e( 'Show more', 'fruity-reviews' ); ?></summary>
						<ul class="fruity-reviews__reviews">
							<?php foreach ( array_slice( $latest, $initial ) as $review ) { echo self::review( $review, $shop ); } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in review(). ?>
						</ul>
					</details>
				<?php endif; ?>
				<?php if ( $listed > count( $latest ) ) : ?>
					<p><button type="button" class="fruity-reviews__load" hidden><?php esc_html_e( 'Show more', 'fruity-reviews' ); ?></button></p>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( 'yes' === get_option( self::OPTION_CREDIT ) ) : ?>
				<p class="fruity-reviews__credit"><?php
					/* translators: %s: the name Fruity Reviews, as a link */
					printf( esc_html__( 'Reviews collected with %s', 'fruity-reviews' ), '<a href="' . esc_url( self::CREDIT_URL ) . '" rel="nofollow noopener">Fruity Reviews</a>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text escaped, link built from a constant.
				?></p>
			<?php endif; ?>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The service's form for reporting a review as illegal (Art. 16 DSA), or
	 * '' while the shop is not connected. `$review_id` 0 gives the address
	 * with __id__ in its place, for the script.
	 */
	public static function legal_url( int $review_id ): string {
		$connection = Connection::get();
		if ( null === $connection ) {
			return '';
		}
		return Service::base_url() . '/melden?' . http_build_query(
			array(
				'shop'      => 'wordpress:' . $connection['shop'],
				'bewertung' => $review_id > 0 ? (string) $review_id : '__id__',
				'lang'      => str_starts_with( determine_locale(), 'de' ) ? 'de' : 'en',
			)
		);
	}

	/** One review. Everything from the service is set as text. */
	private static function review( array $review, string $shop ): string {
		$rating = (int) ( $review['rating'] ?? 0 );
		$date   = strtotime( (string) ( $review['date'] ?? '' ) );
		/* translators: %s: star rating, e.g. 4 */
		$label = sprintf( __( '%s out of 5 stars', 'fruity-reviews' ), number_format_i18n( $rating ) );
		// Three parts at fixed distances, whatever the theme does with <p> and
		// <button>: the line with stars, name, date and marks; the text; the
		// line to report. The script builds the same (assets/fruity-reviews.js).
		$html  = '<li class="fruity-reviews__review" data-review="' . esc_attr( (string) (int) ( $review['id'] ?? 0 ) ) . '"><p class="fruity-reviews__meta">'
			. self::stars( (float) $rating, $label )
			. ' <strong>' . esc_html( (string) ( $review['name'] ?? '' ) ) . '</strong>';
		if ( false !== $date ) {
			/* translators: date format of a review, PHP date(); German: "j. F Y" */
			$html .= ' <time class="fruity-reviews__date" datetime="' . esc_attr( gmdate( 'Y-m-d', $date ) ) . '">' . esc_html( wp_date( __( 'j F Y', 'fruity-reviews' ), $date, new \DateTimeZone( 'UTC' ) ) ) . '</time>';
		}
		$badges = '';
		if ( ! empty( $review['origin_shop'] ) ) {
			// Taken over from another shop of the merchant: never a bare "Geprüfter Kauf".
			/* translators: %s: address of another shop of the merchant */
			$badges .= '<span>' . esc_html( sprintf( __( 'Published on %s', 'fruity-reviews' ), (string) $review['origin_shop'] ) ) . '</span>';
			if ( 'verified_purchase' === ( $review['badge'] ?? '' ) ) {
				$badges .= '<span>' . esc_html__( 'Purchase verified there', 'fruity-reviews' ) . '</span>';
			}
		} elseif ( 'verified_purchase' === ( $review['badge'] ?? '' ) ) {
			$badges .= '<span>' . esc_html__( 'Verified purchase', 'fruity-reviews' ) . '</span>';
		} elseif ( ! empty( $review['source'] ) ) {
			/* translators: %s: name of an earlier review system */
			$badges .= '<span>' . esc_html( sprintf( __( 'Taken over from %s', 'fruity-reviews' ), (string) $review['source'] ) ) . '</span>';
		}
		if ( ! empty( $review['incentivized'] ) ) {
			$badges .= '<span>' . esc_html__( 'Review with compensation', 'fruity-reviews' ) . '</span>';
		}
		if ( '' !== $badges ) {
			$html .= ' <span class="fruity-reviews__badges">' . $badges . '</span>';
		}
		// A review without text has no text line: stars, name and date say it all.
		$text  = trim( (string) ( $review['text'] ?? '' ) );
		$html .= '</p>' . ( '' !== $text ? '<p class="fruity-reviews__text">' . nl2br( esc_html( $text ) ) . '</p>' : '' );
		if ( ! empty( $review['reply'] ) ) {
			$reply_shop = ! empty( $review['origin_shop'] ) ? (string) $review['origin_shop'] : $shop;
			/* translators: %s: shop name */
			$html .= '<div class="fruity-reviews__reply"><p><strong>' . esc_html( sprintf( __( 'Reply from %s', 'fruity-reviews' ), $reply_shop ) ) . '</strong></p><p>' . nl2br( esc_html( (string) $review['reply'] ) ) . '</p></div>';
		}
		// A sample review of the preview cannot be reported.
		if ( empty( $review['id'] ) ) {
			return $html . '</li>';
		}
		// Shown by the script; without it there is nothing to send a report with.
		$html .= '<p class="fruity-reviews__actions"><button type="button" class="fruity-reviews__report" hidden>' . esc_html__( 'Report', 'fruity-reviews' ) . '</button>';
		// The report under the DSA goes to the service, on its own page (dienst/src/dsa/seiten.ts). Without script too.
		$legal = self::legal_url( (int) ( $review['id'] ?? 0 ) );
		if ( '' !== $legal ) {
			$html .= ' <a class="fruity-reviews__legal" href="' . esc_url( $legal ) . '" rel="nofollow">' . esc_html__( 'Report a legal violation', 'fruity-reviews' ) . '</a>';
		}
		$html .= '</p></li>';
		return $html;
	}

	/** [fruity_reviews_stars product="123"] */
	public static function stars_shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'product' => 0 ), (array) $atts, 'fruity_reviews_stars' );
		return self::render_stars( self::product_id( $atts['product'] ) );
	}

	/** [fruity_reviews_list product="123" heading="…" initial="5" distribution="yes"] */
	public static function list_shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'product' => 0, 'heading' => '', 'initial' => self::DEFAULT_INITIAL, 'distribution' => 'yes' ), (array) $atts, 'fruity_reviews_list' );
		return self::render_list(
			self::product_id( $atts['product'] ),
			array( 'heading' => $atts['heading'], 'initial' => (int) $atts['initial'], 'distribution' => ! in_array( strtolower( (string) $atts['distribution'] ), array( 'no', '0', 'false' ), true ) )
		);
	}
}
