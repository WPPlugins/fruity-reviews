<?php
/**
 * Plugin Name:          Fruity Reviews: Product Reviews for WooCommerce
 * Description:          Product reviews after shipping, built for German law: one invitation, at most one reminder, review form and approval by the merchant, display at the product. Needs a Fruity Reviews account.
 * Version:              0.3.28
 * Requires at least:    7.0
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * WC requires at least: 10.0
 * Author:               Fruity Software
 * Author URI:           https://fruity-software.de
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          fruity-reviews
 * Domain Path:          /languages
 *
 * The WordPress connection to the central Fruity Reviews service, the
 * counterpart of the Shopify app (wordpress/briefing-wordpress.md).
 *
 * The plugin only ever calls the service; the service never calls the shop
 * (decision W1). Nothing is sent before the merchant clicks "Connect"
 * (decision W2, wordpress.org guideline 7).
 *
 * @package FruityReviews
 */

defined( 'ABSPATH' ) || exit;

const FRUITY_REVIEWS_VERSION = '0.3.28';
const FRUITY_REVIEWS_FILE    = __FILE__;

require_once __DIR__ . '/includes/class-plugin.php';
require_once __DIR__ . '/includes/class-service.php';
require_once __DIR__ . '/includes/class-connection.php';
require_once __DIR__ . '/includes/class-sync.php';
require_once __DIR__ . '/includes/class-cache.php';
require_once __DIR__ . '/includes/class-orders.php';
require_once __DIR__ . '/includes/class-outbox.php';
require_once __DIR__ . '/includes/class-consent.php';
require_once __DIR__ . '/includes/class-review-request.php';
require_once __DIR__ . '/includes/class-display.php';
require_once __DIR__ . '/includes/class-blocks.php';
require_once __DIR__ . '/includes/class-placement.php';
require_once __DIR__ . '/includes/class-takeover-check.php';
require_once __DIR__ . '/includes/class-preview.php';
require_once __DIR__ . '/includes/class-shop-routes.php';
require_once __DIR__ . '/includes/class-admin.php';
require_once __DIR__ . '/includes/class-admin-reviews.php';
require_once __DIR__ . '/includes/class-admin-invitations.php';
require_once __DIR__ . '/includes/class-admin-past.php';
require_once __DIR__ . '/includes/class-admin-settings.php';
require_once __DIR__ . '/includes/class-admin-billing.php';
require_once __DIR__ . '/includes/class-admin-data.php';
require_once __DIR__ . '/includes/class-admin-setup.php';
require_once __DIR__ . '/includes/class-privacy.php';

// WooCommerce asks every plugin whether it copes with its order tables
// (HPOS) and with the checkout block. Both hold: orders are only read through
// WooCommerce's own functions, and the consent checkbox (decision W6) is
// registered for the block as well.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', FRUITY_REVIEWS_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', FRUITY_REVIEWS_FILE, true );
		}
	}
);

add_action( 'plugins_loaded', array( \FruityReviews\Plugin::class, 'boot' ) );

// Deactivating stops sending in the service; the data stays (decision W7).
register_deactivation_hook( __FILE__, array( \FruityReviews\Connection::class, 'deactivated' ) );
