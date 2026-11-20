<?php
/**
 * Access and erasure requests through WordPress's own privacy tools
 * (briefing-wordpress.md chapter 6.1). Under "Tools" the site owner makes a
 * request for a mail address, the customer confirms it by mail, and
 * WordPress asks every plugin's exporter and eraser.
 *
 * - Export: the service is asked with the mail address and the order
 *   numbers of that address in this shop; its answer goes straight into the
 *   file WordPress puts together for the customer. The request is then
 *   marked as provided in the service.
 * - Erasure: the same rules as for Shopify (dienst/src/datenschutz/anfragen.ts):
 *   contact data and consent deleted, planned invitations stopped, reviews
 *   anonymized.
 * - A text for the privacy policy is offered through WordPress's guide.
 *
 * Without a connection there is nothing in the service to give or erase.
 *
 * @package FruityReviews
 */

namespace FruityReviews;

defined( 'ABSPATH' ) || exit;

/**
 * Exporter, eraser and the suggested text for the privacy policy.
 */
final class Privacy {

	public const GROUP = 'fruity-reviews';

	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'add_eraser' ) );
		add_action( 'admin_init', array( self::class, 'policy_text' ) );
	}

	/** @param array<string, array> $exporters */
	public static function add_exporter( array $exporters ): array {
		$exporters[ self::GROUP ] = array(
			'exporter_friendly_name' => __( 'Fruity Reviews', 'fruity-reviews' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/** @param array<string, array> $erasers */
	public static function add_eraser( array $erasers ): array {
		$erasers[ self::GROUP ] = array(
			'eraser_friendly_name' => __( 'Fruity Reviews', 'fruity-reviews' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/** Order numbers of this mail address in the shop, as the service knows them. */
	private static function order_refs( string $email ): array {
		$ids = wc_get_orders(
			array(
				'billing_email' => $email,
				'limit'         => -1,
				'return'        => 'ids',
				'type'          => 'shop_order',
			)
		);
		$refs = array();
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( $order ) {
				$refs[] = (string) $order->get_order_number();
			}
		}
		return $refs;
	}

	/**
	 * What the service keeps about this address. All of it comes on the first
	 * page; WordPress stops asking with "done".
	 *
	 * @return array{data: array, done: bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		$empty = array( 'data' => array(), 'done' => true );
		if ( ! Plugin::is_connected() || '' === $email ) {
			return $empty;
		}
		$noted = Service::shop_request( 'POST', 'privacy/data-request', array( 'email' => $email, 'orderRefs' => self::order_refs( $email ) ) );
		$id    = is_array( $noted['body'] ) ? (int) ( $noted['body']['id'] ?? 0 ) : 0;
		if ( 200 !== $noted['status'] || $id <= 0 ) {
			return self::failed();
		}
		$answer = Service::shop_request( 'GET', 'privacy/data-requests/' . $id );
		if ( 200 !== $answer['status'] || ! is_array( $answer['body'] ) ) {
			return self::failed();
		}
		$data  = $answer['body'];
		$items = array();
		foreach ( (array) ( $data['invitations'] ?? array() ) as $index => $invitation ) {
			$invitation = (array) $invitation;
			$items[]    = array(
				'group_id'    => self::GROUP . '-invitations',
				'group_label' => __( 'Review requests', 'fruity-reviews' ),
				'item_id'     => 'invitation-' . $index,
				'data'        => self::pairs(
					array(
						__( 'Order', 'fruity-reviews' )      => implode( ', ', array_map( 'strval', (array) ( $invitation['orders'] ?? array() ) ) ),
						__( 'Products', 'fruity-reviews' )   => implode( ', ', array_filter( array_map( 'strval', (array) ( $invitation['products'] ?? array() ) ) ) ),
						__( 'Status', 'fruity-reviews' )     => (string) ( $invitation['status'] ?? '' ),
						__( 'Sent', 'fruity-reviews' )       => (string) ( $invitation['sentAt'] ?? '' ),
						__( 'First name', 'fruity-reviews' ) => (string) ( $invitation['firstName'] ?? '' ),
						__( 'Email', 'fruity-reviews' )      => (string) ( $invitation['email'] ?? '' ),
					)
				),
			);
		}
		foreach ( (array) ( $data['reviews'] ?? array() ) as $index => $review ) {
			$review  = (array) $review;
			$items[] = array(
				'group_id'    => self::GROUP . '-reviews',
				'group_label' => __( 'Reviews', 'fruity-reviews' ),
				'item_id'     => 'review-' . $index,
				'data'        => self::pairs(
					array(
						__( 'Product', 'fruity-reviews' ) => (string) ( $review['product'] ?? '' ),
						__( 'Stars', 'fruity-reviews' )   => (string) ( $review['stars'] ?? '' ),
						__( 'Text', 'fruity-reviews' )    => (string) ( $review['text'] ?? '' ),
						__( 'Name', 'fruity-reviews' )    => (string) ( $review['displayName'] ?? '' ),
						__( 'Date', 'fruity-reviews' )    => (string) ( $review['date'] ?? '' ),
						__( 'Order', 'fruity-reviews' )   => (string) ( $review['order'] ?? '' ),
					)
				),
			);
		}
		if ( null !== ( $data['blockedFromMails'] ?? null ) ) {
			$items[] = array(
				'group_id'    => self::GROUP . '-mails',
				'group_label' => __( 'Review requests', 'fruity-reviews' ),
				'item_id'     => 'mails',
				'data'        => self::pairs( array( __( 'No more review requests', 'fruity-reviews' ) => $data['blockedFromMails'] ? __( 'Yes', 'fruity-reviews' ) : __( 'No', 'fruity-reviews' ) ) ),
			);
		}
		// Marked as provided: the data went into the customer's file.
		Service::shop_request( 'POST', 'privacy/data-requests/' . $id, array() );
		return array( 'data' => $items, 'done' => true );
	}

	/**
	 * Contact data and consent deleted, planned invitations stopped, reviews anonymized.
	 *
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	public static function erase( string $email, int $page = 1 ): array {
		$result = array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true );
		if ( ! Plugin::is_connected() || '' === $email ) {
			return $result;
		}
		$answer = Service::shop_request( 'POST', 'privacy/erase-customer', array( 'email' => $email, 'orderRefs' => self::order_refs( $email ) ) );
		if ( 200 !== $answer['status'] || ! is_array( $answer['body'] ) ) {
			$result['items_retained'] = true;
			$result['messages'][]     = __( 'Fruity Reviews: the service could not be reached. Please run the erasure again later.', 'fruity-reviews' );
			return $result;
		}
		$body                    = $answer['body'];
		$result['items_removed'] = (int) ( $body['contactsDeleted'] ?? 0 ) > 0 || (int) ( $body['reviewsAnonymized'] ?? 0 ) > 0;
		return $result;
	}

	/** Shown in the export when the service did not answer; WordPress then reports an error. */
	private static function failed(): array {
		return array( 'data' => array(), 'done' => true, 'error' => true );
	}

	/** @param array<string, string> $values */
	private static function pairs( array $values ): array {
		$pairs = array();
		foreach ( $values as $name => $value ) {
			if ( '' !== $value ) {
				$pairs[] = array( 'name' => $name, 'value' => $value );
			}
		}
		return $pairs;
	}

	/** The suggested text under "Settings > Privacy > Policy guide". */
	public static function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		// Suggested wording for the shop's own privacy policy, in the shop's form of address.
		$formal = Plugin::formal_address();
		$text   = '<p>' . esc_html( $formal ? _x( 'After an order has been delivered, we may ask you by email for a review of the products you bought. We do this through Fruity Reviews, a service of von Heugel Marketing GmbH, Germany, which processes the data on our behalf.', 'formal address', 'fruity-reviews' ) : __( 'After an order has been delivered, we may ask you by email for a review of the products you bought. We do this through Fruity Reviews, a service of von Heugel Marketing GmbH, Germany, which processes the data on our behalf.', 'fruity-reviews' ) ) . '</p>'
			. '<p>' . esc_html( $formal ? _x( 'For this, we pass on the order number, the products, the delivery date, your first name and your email address. Depending on the setting of the shop, only if you agreed to it in the checkout. Every email has a link to opt out of further review requests.', 'formal address', 'fruity-reviews' ) : __( 'For this, we pass on the order number, the products, the delivery date, your first name and your email address. Depending on the setting of the shop, only if you agreed to it in the checkout. Every email has a link to opt out of further review requests.', 'fruity-reviews' ) ) . '</p>'
			. '<p>' . esc_html( $formal ? _x( 'If you write a review, it is shown in the shop with the name you chose, the stars, the text and the date. Your email address is never shown. Your first name and email address are deleted 30 days after the last email, at once after you opt out; reviews stay as long as the shop uses the service.', 'formal address', 'fruity-reviews' ) : __( 'If you write a review, it is shown in the shop with the name you chose, the stars, the text and the date. Your email address is never shown. Your first name and email address are deleted 30 days after the last email, at once after you opt out; reviews stay as long as the shop uses the service.', 'fruity-reviews' ) ) . '</p>';
		wp_add_privacy_policy_content( __( 'Fruity Reviews', 'fruity-reviews' ), wp_kses_post( $text ) );
	}
}
