<?php
/**
 * The buyer's consent to be asked for a review by mail (decision W6,
 * briefing-wordpress.md chapter 5.2).
 *
 * WooCommerce has no marketing checkbox of its own. The plugin adds one that
 * names only the review request, unticked, not required, and only while the
 * merchant has chosen "only buyers who agreed". It works in the classic
 * checkout and in the checkout block.
 *
 * If the merchant has chosen "all buyers", the checkout tells the buyer of the
 * right to object instead (UWG § 7 Abs. 3 Nr. 4). The order keeps that it did;
 * the service writes only to orders with this mark, so older orders get nothing
 * (docs/recht/wordpress/entscheidungen.md, question 19).
 *
 * PayPal Payments can sell without the checkout: its buttons on the product
 * page, in the cart and in the mini cart create and pay the order right after
 * the buyer approves at PayPal ("pay now"). The notice stands under these
 * buttons too, and such an order gets the mark with the place it came from
 * (question 23). PayPal Payments draws its buttons in two ways (the classic
 * SmartButton and SDK v6); both use the same places, given by its renderer
 * filters, and the same priorities. The plugin wraps that place and adds the
 * notice only if a button of PayPal Payments came out there (an element with
 * an id starting "ppc-button-", which also covers its Apple Pay and Google
 * Pay buttons). The cart block shows the notice above itself, as the checkout
 * block does. The mark is set only during PayPal Payments' approval request
 * from the shop: its agentic checkout builds orders the same way, but no
 * buyer saw the shop there.
 *
 * Unsubscribing in MailPoet counts as an objection in both cases (question 20).
 *
 * If Germanized shows its own checkbox for review requests, the plugin shows
 * none and reads Germanized's: two boxes for the same purpose would confuse
 * the buyer. How the two plugins work together is not tested yet.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the checkbox, keeps the answer at the order, and reads it back.
 */
final class Consent {

	/**
	 * Whether the checkbox is shown. Mirrors the merchant's choice "only
	 * buyers who agreed", which lives in the service; the connection will
	 * keep it in step.
	 */
	public const OPTION_ASK = 'fruity_reviews_ask_consent';

	/** "yes" while the checkout tells buyers of the right to object: the merchant asks all buyers. */
	public const OPTION_NOTICE = 'fruity_reviews_objection_notice';

	/** Version of the texts below, kept at the order as proof of what the buyer saw. */
	public const TEXT_VERSION = '2026-10-30';

	/** Order meta: the version of the checkbox text this checkout showed. */
	public const META_TEXT = '_fruity_reviews_consent_text';

	/** Order meta: the version of the notice on the right to object this checkout showed. */
	public const META_NOTICE = '_fruity_reviews_objection_notice';

	/** Order meta: where the notice stood when it was not the checkout, e.g. "paypal-express". */
	public const META_NOTICE_PLACE = '_fruity_reviews_objection_notice_place';

	/**
	 * Where PayPal Payments draws its buttons outside the checkout: its filter
	 * for the action, the default action and the priority it renders at. The
	 * same in its SmartButton (modules/ppcp-button/src/Assets/SmartButton.php)
	 * and its SDK v6 (modules/ppcp-sdk-v6/src/SdkV6Module.php).
	 */
	public const PAYPAL_PLACES = array(
		array( 'woocommerce_paypal_payments_single_product_renderer_hook', 'woocommerce_single_product_summary', 31 ),
		array( 'woocommerce_paypal_payments_proceed_to_checkout_button_renderer_hook', 'woocommerce_proceed_to_checkout', 20 ),
		array( 'woocommerce_paypal_payments_mini_cart_button_renderer_hook', 'woocommerce_widget_shopping_cart_after_buttons', 30 ),
	);

	/** Output buffer levels of the places being watched, innermost last. */
	private static array $watching = array();

	/** Whether PayPal Payments is handling an approval from the shop right now (see approval_started()). */
	private static bool $paypal_approval = false;

	/** Order meta of the classic checkout. "yes" or absent. */
	public const META = '_fruity_reviews_consent';

	/** ID of the field in the checkout block. */
	public const BLOCK_FIELD = 'fruity-reviews/review-consent';

	/** Order meta Germanized keeps its review checkbox in. */
	public const GERMANIZED_META = '_review_reminder_opted_in';

	public static function register(): void {
		add_action( 'woocommerce_review_order_before_submit', array( self::class, 'classic_field' ) );
		add_action( 'woocommerce_review_order_before_submit', array( self::class, 'classic_notice' ) );
		add_action( 'woocommerce_checkout_create_order', array( self::class, 'classic_save' ), 10, 2 );
		add_action( 'woocommerce_init', array( self::class, 'block_field' ) );
		add_filter( 'render_block_woocommerce/checkout', array( self::class, 'block_notice' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( self::class, 'mark_order' ) );
		add_filter( 'render_block_woocommerce/cart', array( self::class, 'block_notice' ) );
		// After PayPal Payments has registered its own places (SDK v6 does it on "wp").
		add_action( 'wp', array( self::class, 'watch_paypal_buttons' ), 20 );
		add_action( 'woocommerce_paypal_payments_approve_order_request_started', array( self::class, 'approval_started' ) );
		add_action( 'woocommerce_paypal_payments_woocommerce_order_created_from_cart', array( self::class, 'mark_express_order' ) );
	}

	/** Whether this plugin shows its own checkbox. */
	public static function asks(): bool {
		return 'yes' === get_option( self::OPTION_ASK, 'no' ) && ! self::germanized_asks();
	}

	/**
	 * Whether Germanized shows its checkbox for review requests. Germanized
	 * enables it only together with WooCommerce's own review request
	 * (briefing-wordpress.md, source Q3). Filterable for tests.
	 */
	public static function germanized_asks(): bool {
		$asks = false;
		if ( function_exists( 'wc_gzd_get_legal_checkbox' ) ) {
			$checkbox = wc_gzd_get_legal_checkbox( 'review_reminder' );
			$asks     = is_object( $checkbox ) && method_exists( $checkbox, 'is_enabled' ) && $checkbox->is_enabled();
		}
		return (bool) apply_filters( 'fruity_reviews_germanized_asks', $asks );
	}

	/** Whether the checkout tells the buyer of the right to object. */
	public static function shows_notice(): bool {
		return 'yes' === get_option( self::OPTION_NOTICE, 'no' );
	}

	/** Wording: docs/recht/wordpress/entscheidungen.md, question 22. A change needs a new TEXT_VERSION. */
	public static function label(): string {
		/* translators: %s: shop name */
		return sprintf( __( 'Yes, %s may ask me by email once for a review after delivery and remind me once. I can withdraw this at any time, for example through the link in every email. More in the privacy notice.', 'fruity-reviews' ), wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
	}

	/**
	 * The notice on the right to object (UWG § 7 Abs. 3 Nr. 4), in the shop's
	 * form of address. A change needs a new TEXT_VERSION.
	 */
	public static function notice(): string {
		if ( Plugin::formal_address() ) {
			return _x( 'After delivery we will ask you by email for a review of the products you bought. You can object to this at any time, for example through the link in every email, without any costs other than the transmission costs at basic rates.', 'formal address', 'fruity-reviews' );
		}
		return __( 'After delivery we will ask you by email for a review of the products you bought. You can object to this at any time, for example through the link in every email, without any costs other than the transmission costs at basic rates.', 'fruity-reviews' );
	}

	/** The version kept at the order for the notice, "-sie" for the formal wording. */
	public static function notice_version(): string {
		return self::TEXT_VERSION . ( Plugin::formal_address() ? '-sie' : '' );
	}

	/** The shop's privacy notice as a link, or nothing if the site has none. */
	private static function privacy_link(): string {
		$url = get_privacy_policy_url();
		return '' === $url ? '' : ' <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Privacy notice', 'fruity-reviews' ) . '</a>';
	}

	/**
	 * The notice as fine print, like the payment providers' own small lines:
	 * the law asks for it to be clear, not big, and the theme's paragraph
	 * size made it look like product text. Inline, because the plugin's
	 * stylesheet is not loaded in the checkout or under the PayPal buttons.
	 */
	private static function notice_html(): string {
		return '<p class="fruity-reviews-objection-notice" style="font-size:0.8em;line-height:1.45;opacity:0.75;margin:0.5em 0 1em;">' . esc_html( self::notice() ) . self::privacy_link() . '</p>';
	}

	/** The notice in the classic checkout, right above the order button. */
	public static function classic_notice(): void {
		if ( self::shows_notice() ) {
			echo self::notice_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in notice_html().
		}
	}

	/**
	 * The notice with the checkout block, above it: the block is drawn in the
	 * browser and takes no text of its own between its fields.
	 *
	 * @param string $content The block's markup.
	 */
	public static function block_notice( $content ): string {
		if ( ! self::shows_notice() ) {
			return (string) $content;
		}
		return self::notice_html() . $content;
	}

	/**
	 * Keeps at the order which texts its checkout showed.
	 *
	 * @param WC_Order $order The order being created.
	 */
	public static function mark_order( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( self::shows_notice() ) {
			$order->update_meta_data( self::META_NOTICE, self::notice_version() );
		}
		if ( self::asks() ) {
			$order->update_meta_data( self::META_TEXT, self::TEXT_VERSION );
		}
		// The block's hook comes after the order was saved, the classic one before.
		if ( doing_action( 'woocommerce_store_api_checkout_update_order_meta' ) ) {
			$order->save();
		}
	}

	/**
	 * Wraps the places where PayPal Payments draws its buttons outside the
	 * checkout, one priority before and after it.
	 */
	public static function watch_paypal_buttons(): void {
		if ( is_admin() || ! self::shows_notice() ) {
			return;
		}
		foreach ( self::PAYPAL_PLACES as list( $filter, $default, $priority ) ) {
			$hook = (string) apply_filters( $filter, $default ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- PayPal Payments' own filters, read as it reads them.
			add_action( $hook, array( self::class, 'watch_start' ), $priority - 1 );
			add_action( $hook, array( self::class, 'watch_end' ), $priority + 1 );
		}
	}

	/** Starts listening to what the place prints. */
	public static function watch_start(): void {
		ob_start();
		self::$watching[] = ob_get_level();
	}

	/** Prints what the place printed, and the notice after it if a button of PayPal Payments was among it. */
	public static function watch_end(): void {
		$level = array_pop( self::$watching );
		// Someone closed our buffer in between: nothing to add to, never close a foreign one.
		if ( null === $level || ob_get_level() !== $level ) {
			return;
		}
		$html = (string) ob_get_clean();
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- printed by other plugins, passed on unchanged.
		if ( false !== strpos( $html, 'id="ppc-button-' ) ) {
			self::classic_notice();
		}
	}

	/** PayPal Payments starts handling the buyer's approval (wc-ajax ppc-approve-order). */
	public static function approval_started(): void {
		self::$paypal_approval = true;
	}

	/**
	 * Marks an order PayPal Payments created from the cart, without the
	 * checkout, while it handles the buyer's approval.
	 *
	 * @param WC_Order $order The order PayPal Payments just created.
	 */
	public static function mark_express_order( $order ): void {
		if ( ! $order instanceof WC_Order || ! self::$paypal_approval || ! self::shows_notice() ) {
			return;
		}
		$order->update_meta_data( self::META_NOTICE, self::notice_version() );
		$order->update_meta_data( self::META_NOTICE_PLACE, 'paypal-express' );
		$order->save();
	}

	/** Whether this order's checkout told the buyer of the right to object. */
	public static function notice_shown( WC_Order $order ): bool {
		return '' !== (string) $order->get_meta( self::META_NOTICE );
	}

	/**
	 * Whether this address unsubscribed from the shop's mails in MailPoet. That
	 * counts as an objection (docs/recht/wordpress/entscheidungen.md, question
	 * 20). Filterable for other newsletter plugins and for tests.
	 *
	 * MailPoet's status "unsubscribed" alone is not an objection: MailPoet
	 * gives that status to every buyer who did not tick its newsletter box at
	 * the checkout (Segments\WooCommerce::synchronizeGuestCustomer), so at
	 * elastomer24 nearly every customer had it and no invitation would have
	 * gone out (found 2026-11-21). An actual unsubscribe, from a newsletter,
	 * the management page, an administrator, the checkout box unticked by a
	 * subscriber, an automation or the API, MailPoet records in
	 * mailpoet_statistics_unsubscribes; only that counts.
	 */
	public static function unsubscribed( string $email ): bool {
		$unsubscribed = false;
		if ( '' !== $email && class_exists( '\\MailPoet\\API\\API' ) ) {
			try {
				$subscriber   = \MailPoet\API\API::MP( 'v1' )->getSubscriber( $email );
				$unsubscribed = 'unsubscribed' === ( $subscriber['status'] ?? '' ) && self::mailpoet_recorded_unsubscribe( (int) ( $subscriber['id'] ?? 0 ) );
			} catch ( \Throwable $unknown ) {
				// MailPoet does not know this address.
				$unsubscribed = false;
			}
		}
		return (bool) apply_filters( 'fruity_reviews_customer_unsubscribed', $unsubscribed, $email );
	}

	/** Whether MailPoet recorded an actual unsubscribe of this subscriber. */
	private static function mailpoet_recorded_unsubscribe( int $subscriber_id ): bool {
		global $wpdb;
		if ( $subscriber_id <= 0 ) {
			return false;
		}
		$table      = $wpdb->prefix . 'mailpoet_statistics_unsubscribes';
		$suppressed = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- MailPoet's own table, read once per order; MailPoet's API has no call for it.
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE subscriber_id = %d LIMIT 1', $table, $subscriber_id ) );
		$wpdb->suppress_errors( $suppressed );
		return null !== $found;
	}

	/** The checkbox in the classic checkout, right above the order button. */
	public static function classic_field(): void {
		if ( ! self::asks() ) {
			return;
		}
		woocommerce_form_field(
			'fruity_reviews_consent',
			array(
				'type'     => 'checkbox',
				'class'    => array( 'form-row-wide' ),
				'label'    => esc_html( self::label() ) . self::privacy_link(),
				'required' => false,
				'default'  => 0,
			)
		);
	}

	/**
	 * Keeps a tick of the classic checkout at the order. WooCommerce has
	 * checked the checkout's nonce before this runs.
	 *
	 * @param WC_Order $order The order being created.
	 */
	public static function classic_save( $order ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by WooCommerce's checkout.
		if ( $order instanceof WC_Order && self::asks() && ! empty( $_POST['fruity_reviews_consent'] ) ) {
			$order->update_meta_data( self::META, 'yes' );
		}
		self::mark_order( $order );
	}

	/**
	 * The checkbox in the checkout block. WooCommerce stores its value at the
	 * order by itself.
	 */
	public static function block_field(): void {
		if ( ! self::asks() || ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => self::BLOCK_FIELD,
				'label'    => self::label(),
				'location' => 'order',
				'type'     => 'checkbox',
				'required' => false,
			)
		);
	}

	/** Whether the buyer of this order agreed, by any of the three ways. */
	/**
	 * Whether the merchant asks only buyers who agreed. Mirrors the audience
	 * in the service (class-sync.php), also while Germanized shows the box.
	 */
	public static function only_consented(): bool {
		return 'yes' === get_option( self::OPTION_ASK, 'no' );
	}

	/**
	 * Whether the buyer agreed with this order or with an earlier one in this
	 * shop. The service keeps a consent from the first order that brings it
	 * until it is withdrawn (dienst/src/versand/planung.ts), so an earlier
	 * tick counts. A withdrawal the service knows of (unsubscribe link) it
	 * checks itself; this only decides whether the order is worth reporting.
	 */
	public static function given_by_buyer( WC_Order $order ): bool {
		if ( self::given( $order ) ) {
			return true;
		}
		$email = trim( (string) $order->get_billing_email() );
		if ( '' === $email ) {
			return false;
		}
		$earlier = wc_get_orders(
			array(
				'billing_email' => $email,
				'exclude'       => array( $order->get_id() ),
				'limit'         => -1,
				'return'        => 'ids',
			)
		);
		foreach ( (array) $earlier as $id ) {
			$other = wc_get_order( $id );
			if ( $other instanceof WC_Order && self::given( $other ) ) {
				return true;
			}
		}
		return false;
	}

	public static function given( WC_Order $order ): bool {
		if ( 'yes' === $order->get_meta( self::META ) ) {
			return true;
		}
		if ( self::block_value( $order ) ) {
			return true;
		}
		return in_array( (string) $order->get_meta( self::GERMANIZED_META ), array( 'yes', '1' ), true );
	}

	/**
	 * The value of the block field at the order. WooCommerce keeps fields of
	 * the location "order" as meta "_wc_other/<id>" (CheckoutFields,
	 * OTHER_FIELDS_PREFIX, 11.2.1). Read directly, so it is still found after
	 * the merchant stopped asking and the field is no longer registered.
	 */
	private static function block_value( WC_Order $order ): bool {
		$value = $order->get_meta( '_wc_other/' . self::BLOCK_FIELD );
		return true === $value || in_array( (string) $value, array( '1', 'yes', 'true' ), true );
	}
}
