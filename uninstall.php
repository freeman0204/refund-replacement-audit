<?php
/**
 * Removes the plugin's own settings. Orders, products and demo data are left untouched
 * (delete demo data from the plugin screen before uninstalling).
 *
 * @package RefundReplacementAudit
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'rra_decisions' );
