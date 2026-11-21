<?php
/**
 * Import and export (briefing chapter 4, briefing-wordpress.md chapter 7):
 *
 *   ?page=fruity-reviews&view=data
 *
 * - Export: all reviews of the shop as one CSV file, made by the service.
 * - Import of WooCommerce's own reviews: the plugin reads them here and
 *   sends stars, text, name, date, the merchant's reply and, for reviews
 *   from WooCommerce's own review request, the order number. Mail and IP
 *   address, which WooCommerce keeps at every review, are never sent.
 * - Import of a Reviews.io export file.
 *
 * Every import is a preview first; nothing is stored until the merchant
 * confirms. The source is kept for the confirmation for a short while on
 * this site only (a transient per user), never in the service
 * (dienst/src/import/ablauf.ts). Open cases are decided as follows: a long
 * text is taken over in full (never shortened, CHANGELOG), a review of a
 * product the shop no longer has is left out, and the preview says so.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

/**
 * The import and export tab.
 */
final class Admin_Data {

	public const EXPORT_ACTION = 'fruity_reviews_export';
	public const IMPORT_ACTION = 'fruity_reviews_import';

	/** How long a previewed source waits for the confirmation. */
	private const KEEP = 30 * MINUTE_IN_SECONDS;

	/** The largest file accepted, below the service's limit for a request. */
	private const MAX_FILE = 4 * MB_IN_BYTES;

	public static function register(): void {
		add_action( 'admin_post_' . self::EXPORT_ACTION, array( self::class, 'export' ) );
		add_action( 'admin_post_' . self::IMPORT_ACTION, array( self::class, 'import' ) );
	}

	private static function key(): string {
		return 'fruity_reviews_import_' . get_current_user_id();
	}

	public static function render(): void {
		if ( ! Plugin::is_connected() ) {
			Admin::needs_connection();
			return;
		}
		$pending = get_transient( self::key() );
		if ( is_array( $pending ) && isset( $pending['preview'] ) ) {
			self::render_preview( $pending );
		}

		echo '<h2>' . esc_html__( 'Export', 'fruity-reviews' ) . '</h2>';
		echo '<p>' . esc_html__( 'All reviews of this shop as a CSV file, with stars, text, name, date, product, reply and status.', 'fruity-reviews' ) . '</p>';
		Admin::form_start( self::EXPORT_ACTION );
		submit_button( __( 'Download all reviews', 'fruity-reviews' ), 'secondary', 'submit', false );
		echo '</form>';
		Admin::form_start( self::EXPORT_ACTION, array( 'what' => 'settings' ) );
		echo '<p>';
		submit_button( __( 'Download settings', 'fruity-reviews' ), 'secondary', 'submit', false );
		echo '</p></form>';
		echo '<p class="description"><a href="' . esc_url( Service::base_url() . '/daten/wordpress' ) . '" target="_blank" rel="noopener">' . esc_html__( 'What can be exported and how to change providers', 'fruity-reviews' ) . '</a></p>';

		echo '<h2>' . esc_html__( 'Import WooCommerce reviews', 'fruity-reviews' ) . '</h2>';
		// Part of Mittel and Groß (docs/tarifmodell.md § 1). Always shown: the service decides and refuses outside the tier (guideline 5).
		$count = count( self::woocommerce_reviews() );
		/* translators: %s: number of reviews */
		echo '<p>' . esc_html( sprintf( _n( 'This shop has %s review in WooCommerce.', 'This shop has %s reviews in WooCommerce.', $count, 'fruity-reviews' ), number_format_i18n( $count ) ) ) . ' ';
		echo esc_html__( 'They are taken over with stars, text, name, date and your reply, and marked "Taken over from WooCommerce". Email and IP address stay in the shop. WooCommerce\'s reviews themselves are not changed.', 'fruity-reviews' ) . '</p>';
		if ( $count > 0 ) {
			Admin::form_start( self::IMPORT_ACTION, array( 'source' => 'woocommerce', 'op' => 'preview' ) );
			submit_button( __( 'Show preview', 'fruity-reviews' ), 'secondary', 'submit', false );
			echo '</form>';
		}

		echo '<h2>' . esc_html__( 'Import a Reviews.io file', 'fruity-reviews' ) . '</h2>';
		echo '<p>' . esc_html__( 'The export file of Reviews.io (CSV), or the export of Fruity Reviews itself. Reviews are marked "Taken over from Reviews.io"; an order number is stored but is no proof of the purchase. An export of Fruity Reviews keeps its badges.', 'fruity-reviews' ) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::IMPORT_ACTION ) . '"><input type="hidden" name="source" value="reviewsio_file"><input type="hidden" name="op" value="preview">';
		wp_nonce_field( self::IMPORT_ACTION );
		echo '<p><input type="file" name="file" accept=".csv,text/csv" required> ';
		submit_button( __( 'Show preview', 'fruity-reviews' ), 'secondary', 'submit', false );
		echo '</p>';
		// Reviews from another own shop, part of Groß: always shown, the service decides (guideline 5).
		echo '<p><label for="fruity-reviews-origin-shop">' . esc_html__( 'Only if these reviews were given in another shop of yours: its address, e.g. myshop.com. They then appear in the list marked "Published on …", but do not count into stars and average and are not sent to Google. Otherwise leave empty.', 'fruity-reviews' ) . '</label><br>';
		echo '<input type="text" id="fruity-reviews-origin-shop" name="origin_shop" class="regular-text" placeholder="myshop.com"></p>';
		// Required with an origin shop: the data processing agreement covers it only within one company (no. 3).
		echo '<p><label><input type="checkbox" name="same_company" value="1"> ' . esc_html__( 'Both shops belong to my company. I instruct Fruity Reviews to publish these reviews in this shop, marked with the shop of origin (data processing agreement, no. 3).', 'fruity-reviews' ) . '</label></p>';
		echo '</form>';
	}

	/** The preview of a source, with the button that stores it. */
	private static function render_preview( array $pending ): void {
		$p = (array) $pending['preview'];
		echo '<div class="notice notice-info inline"><p><strong>' . esc_html__( 'Preview of the import', 'fruity-reviews' ) . '</strong></p><ul style="list-style:disc;padding-left:2em">';
		$lines = array(
			/* translators: %s: number */
			__( '%s reviews recognized', 'fruity-reviews' )                     => (int) ( $p['recognized'] ?? 0 ),
			/* translators: %s: number */
			__( '%s will be published', 'fruity-reviews' )                      => (int) ( $p['toPublish'] ?? 0 ),
			/* translators: %s: number */
			__( '%s go to the archive (not published in the source)', 'fruity-reviews' ) => (int) ( $p['toArchive'] ?? 0 ),
			/* translators: %s: number */
			__( '%s are already here and are left as they are', 'fruity-reviews' ) => (int) ( $p['alreadyPresent'] ?? 0 ),
		);
		foreach ( $lines as $text => $number ) {
			echo '<li>' . esc_html( sprintf( $text, number_format_i18n( $number ) ) ) . '</li>';
		}
		$skipped = array_filter( (array) ( $p['open'] ?? array() ), static fn( $case ) => 'product' === ( $case['kind'] ?? '' ) );
		foreach ( $skipped as $case ) {
			/* translators: 1: product name, 2: number of reviews */
			echo '<li>' . esc_html( sprintf( __( 'Left out: %2$s reviews of "%1$s", a product this shop does not have', 'fruity-reviews' ), (string) ( $case['name'] ?? $case['sku'] ?? '?' ), number_format_i18n( (int) ( $case['reviews'] ?? 0 ) ) ) ) . '</li>';
		}
		foreach ( (array) ( $p['invalid'] ?? array() ) as $invalid ) {
			/* translators: 1: line number, 2: reason */
			echo '<li>' . esc_html( sprintf( __( 'Not readable, record %1$s: %2$s', 'fruity-reviews' ), (int) ( $invalid['line'] ?? 0 ), (string) ( $invalid['reason'] ?? '' ) ) ) . '</li>';
		}
		foreach ( (array) ( $p['notes'] ?? array() ) as $note ) {
			echo '<li>' . esc_html( (string) $note ) . '</li>';
		}
		echo '</ul>';
		Admin::form_start( self::IMPORT_ACTION, array( 'op' => 'commit' ) );
		echo '<p>';
		submit_button( __( 'Import now', 'fruity-reviews' ), 'primary', 'submit', false );
		echo ' ';
		submit_button( __( 'Cancel', 'fruity-reviews' ), 'secondary', 'cancel', false );
		echo '</p></form></div>';
	}

	/**
	 * WooCommerce's reviews as the service's import reads them
	 * (dienst/src/import/quellen/woocommerce.ts). Allow list: nothing else of
	 * a comment leaves this function.
	 *
	 * @return array<int, array>
	 */
	public static function woocommerce_reviews(): array {
		$comments = get_comments(
			array(
				'type'    => 'review',
				'status'  => array( 'approve', 'hold' ),
				'parent'  => 0,
				'orderby' => 'comment_ID',
				'order'   => 'ASC',
			)
		);
		$rows = array();
		foreach ( $comments as $comment ) {
			$rating = (int) get_comment_meta( (int) $comment->comment_ID, 'rating', true );
			if ( $rating < 1 || $rating > 5 ) {
				continue;
			}
			$product  = wc_get_product( (int) $comment->comment_post_ID );
			$order_id = (int) get_comment_meta( (int) $comment->comment_ID, '_review_order_id', true );
			$order    = $order_id ? wc_get_order( $order_id ) : false;
			$rows[]   = array(
				'productId'   => (string) $comment->comment_post_ID,
				'productName' => $product ? $product->get_name() : '',
				'rating'      => $rating,
				'text'        => (string) $comment->comment_content,
				'name'        => (string) $comment->comment_author,
				'date'        => self::utc( (string) $comment->comment_date_gmt ),
				'published'   => '1' === (string) $comment->comment_approved,
				'orderRef'    => $order ? (string) $order->get_order_number() : null,
				'reply'       => self::reply( (int) $comment->comment_ID ),
			);
		}
		return $rows;
	}

	/** A GMT date of WordPress as UTC with its zone, so that the service cannot read it as local time. */
	private static function utc( string $gmt ): string {
		return gmdate( 'Y-m-d\\TH:i:s\\Z', (int) strtotime( $gmt . ' UTC' ) );
	}

	/** The first approved answer to a review, by someone who manages the shop. */
	private static function reply( int $review_id ): ?array {
		foreach ( get_comments( array( 'parent' => $review_id, 'status' => 'approve', 'orderby' => 'comment_ID', 'order' => 'ASC' ) ) as $answer ) {
			if ( $answer->user_id && user_can( (int) $answer->user_id, Admin::CAPABILITY ) ) {
				return array( 'text' => (string) $answer->comment_content, 'at' => self::utc( (string) $answer->comment_date_gmt ) );
			}
		}
		return null;
	}

	/** Sends the CSV file of the service to the browser. */
	public static function export(): void {
		Admin::guard();
		check_admin_referer( self::EXPORT_ACTION );
		if ( 'settings' === ( isset( $_POST['what'] ) ? sanitize_key( wp_unslash( $_POST['what'] ) ) : '' ) ) {
			$answer = Service::shop_request( 'GET', 'export/settings' );
			if ( 200 !== $answer['status'] || ! is_array( $answer['body'] ) ) {
				Admin::back( 'data', array( 'problem' => 'unreachable' ) );
			}
			nocache_headers();
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="fruity-reviews-einstellungen.json"' );
			echo wp_json_encode( $answer['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a file download, not HTML.
			exit;
		}
		$answer = Service::shop_request( 'GET', 'export/reviews' );
		$body   = is_array( $answer['body'] ) ? $answer['body'] : array();
		if ( 200 !== $answer['status'] || ! isset( $body['csv'] ) ) {
			Admin::back( 'data', array( 'problem' => 'unreachable' ) );
		}
		$name = preg_replace( '/[^A-Za-z0-9._-]/', '_', (string) ( $body['filename'] ?? 'bewertungen.csv' ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		echo (string) $body['csv']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a file download, not HTML.
		exit;
	}

	/** Preview, confirm or cancel an import. */
	public static function import(): void {
		Admin::guard();
		check_admin_referer( self::IMPORT_ACTION );
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		if ( isset( $_POST['cancel'] ) ) {
			delete_transient( self::key() );
			Admin::back( 'data' );
		}
		if ( 'commit' === $op ) {
			$pending = get_transient( self::key() );
			if ( ! is_array( $pending ) || ! isset( $pending['request'] ) ) {
				Admin::back( 'data', array( 'problem' => 'gone' ) );
			}
			$answer = Service::shop_request( 'POST', 'import/commit', array_merge( $pending['request'], array( 'decisions' => self::decisions( (array) $pending['preview'] ) ) ) );
			delete_transient( self::key() );
			$body = is_array( $answer['body'] ) ? $answer['body'] : array();
			if ( 200 !== $answer['status'] || empty( $body['stored'] ) ) {
				Admin::back( 'data', array( 'problem' => self::import_problem( $answer ) ) );
			}
			Admin::back( 'data', array( 'notice' => 'imported' ) );
		}

		$source = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '';
		if ( 'woocommerce' === $source ) {
			$request = array( 'source' => 'woocommerce', 'reviews' => self::woocommerce_reviews() );
		} elseif ( 'reviewsio_file' === $source ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- an uploaded file, read as it is.
			$file = $_FILES['file'] ?? null;
			if ( ! is_array( $file ) || UPLOAD_ERR_OK !== ( $file['error'] ?? -1 ) || (int) $file['size'] > self::MAX_FILE || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
				Admin::back( 'data', array( 'problem' => 'import_file' ) );
			}
			$request = array( 'source' => 'reviewsio_file', 'content' => (string) file_get_contents( (string) $file['tmp_name'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the uploaded file.
			// Declared as coming from another shop of the merchant. An
			// unreadable address stops the import: it must never slip
			// through as an own-shop import. The service checks it again.
			$origin = isset( $_POST['origin_shop'] ) ? strtolower( trim( sanitize_text_field( wp_unslash( $_POST['origin_shop'] ) ) ) ) : '';
			$origin = preg_replace( '#^https?://#', '', $origin );
			$origin = preg_replace( '#/.*$#', '', (string) $origin );
			if ( '' !== $origin ) {
				if ( ! preg_match( '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', (string) $origin ) ) {
					Admin::back( 'data', array( 'problem' => 'origin_shop' ) );
				}
				if ( empty( $_POST['same_company'] ) ) {
					Admin::back( 'data', array( 'problem' => 'same_company' ) );
				}
				$request['originShop']  = (string) $origin;
				$request['sameCompany'] = true;
			}
		} else {
			Admin::back( 'data' );
		}
		$answer = Service::shop_request( 'POST', 'import/preview', $request );
		$body   = is_array( $answer['body'] ) ? $answer['body'] : array();
		if ( 200 !== $answer['status'] || ! isset( $body['preview'] ) ) {
			Admin::back( 'data', array( 'problem' => self::import_problem( $answer ) ) );
		}
		set_transient( self::key(), array( 'request' => $request, 'preview' => $body['preview'] ), self::KEEP );
		Admin::back( 'data' );
	}

	/**
	 * Why the service refused an import, as a problem for the notice.
	 *
	 * @param array $answer The answer of Service::shop_request.
	 */
	private static function import_problem( array $answer ): string {
		$error = is_array( $answer['body'] ) ? (string) ( $answer['body']['error'] ?? '' ) : '';
		switch ( (int) $answer['status'] ) {
			case 422:
				return 'import_unreadable';
			case 403:
				return 'not_in_tier';
			case 409:
				return 'contract_outdated' === $error ? 'contract_outdated' : 'unreachable';
			case 400:
				return 'same_company_required' === $error ? 'same_company' : 'unreachable';
			default:
				return 'unreachable';
		}
	}

	/** Long texts in full, products the shop does not have left out. */
	private static function decisions( array $preview ): array {
		$decisions = array();
		foreach ( (array) ( $preview['open'] ?? array() ) as $case ) {
			$decisions[ (string) ( $case['key'] ?? '' ) ] = 'long_text' === ( $case['kind'] ?? '' ) ? 'import' : 'skip';
		}
		unset( $decisions[''] );
		return $decisions;
	}
}
