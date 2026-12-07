<?php
/**
 * Plugin Name:       Refund & Replacement Audit for WooCommerce
 * Plugin URI:        https://artflow.dev
 * Description:       Per-variation (SKU, size, color) margin report that shows where partial refunds, amount-only refunds, free replacement orders and returns distort your numbers, with a review queue to resolve them by hand. Read-only for your orders.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            artflow
 * Author URI:        https://artflow.dev
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       refund-replacement-audit
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   10.4
 *
 * @package RefundReplacementAudit
 */

defined( 'ABSPATH' ) || exit;

define( 'RRA_VERSION', '1.0.0' );
define( 'RRA_FILE', __FILE__ );
define( 'RRA_DIR', plugin_dir_path( __FILE__ ) );

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Refund & Replacement Audit needs WooCommerce to be installed and active.', 'refund-replacement-audit' ) . '</p></div>';
				}
			);
			return;
		}
		require_once RRA_DIR . 'includes/class-rra-calculator.php';
		require_once RRA_DIR . 'includes/class-rra-collector.php';
		require_once RRA_DIR . 'includes/class-rra-demo.php';
		require_once RRA_DIR . 'includes/class-rra-admin.php';
		RRA_Admin::init();
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=rra-audit' ) ) . '">' . esc_html__( 'Open report', 'refund-replacement-audit' ) . '</a>' );
		return $links;
	}
);
