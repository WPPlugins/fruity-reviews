<?php
/**
 * Runs when the merchant deletes the plugin in WordPress, not when it is
 * only deactivated (decision W7).
 *
 * Tells the service: the key stops working, sending stops, and 30 days later
 * the service deletes all data of the shop, or at once on the merchant's click,
 * with the links in a mail (dienst/src/shop/aufbewahrung.ts). If the service
 * cannot be reached, its rules for a shop that no longer calls apply.
 * Removes what the plugin keeps in the shop: its options, its background
 * jobs and what the products show.
 *
 * Kept: the consent at past orders, which is part of the order, and
 * WooCommerce's own reviews (decision W5).
 *
 * @package FruityReviews
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( class_exists( \FruityReviews\Connection::class ) ) {
	\FruityReviews\Connection::uninstall();
}

foreach ( array( 'fruity_reviews_connection', 'fruity_reviews_pending', 'fruity_reviews_trigger_status', 'fruity_reviews_ask_consent', 'fruity_reviews_objection_notice', 'fruity_reviews_products_changed', 'fruity_reviews_standard_fields', 'fruity_reviews_auto_display', 'fruity_reviews_structured_data', 'fruity_reviews_credit', 'fruity_reviews_show_credit', 'fruity_reviews_accent' ) as $fruity_reviews_option ) {
	delete_option( $fruity_reviews_option );
}

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'fruity_reviews_report_order' );
	as_unschedule_all_actions( 'fruity_reviews_sync' );
}

delete_post_meta_by_key( '_fruity_reviews_display' );
