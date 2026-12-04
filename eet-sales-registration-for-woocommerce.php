<?php
/**
 * Plugin Name: EET 2.0 Sales Registration for WooCommerce
 * Plugin URI: https://wp.kasparek.app/
 * Description: Registers WooCommerce sales paid in person (cash or card on pickup, own delivery) with the Czech tax authority under EET 2.0. Automatic sending, retries within the 48-hour limit, refunds as negative sales, verification mode.
 * Version: 1.0.0
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: Jakub Kašpárek
 * Author URI: https://github.com/kasparek-net
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: eet-sales-registration-for-woocommerce
 * Domain Path: /languages
 * WC requires at least: 8.0
 * WC tested up to: 11.3
 *
 * @package EETSalesRegistration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EETSR_VERSION', '1.0.0' );
define( 'EETSR_PLUGIN_FILE', __FILE__ );
define( 'EETSR_PLUGIN_PATH', plugin_dir_path( __FILE__ ) );

require_once EETSR_PLUGIN_PATH . 'includes/class-eetsr-pkcs12.php';
require_once EETSR_PLUGIN_PATH . 'includes/class-eetsr-message.php';
require_once EETSR_PLUGIN_PATH . 'includes/class-eetsr-settings.php';
require_once EETSR_PLUGIN_PATH . 'includes/class-eetsr-store.php';
require_once EETSR_PLUGIN_PATH . 'includes/class-eetsr-client.php';
require_once EETSR_PLUGIN_PATH . 'includes/class-eetsr-registrar.php';
require_once EETSR_PLUGIN_PATH . 'includes/class-eetsr-admin.php';

/**
 * EET concerns Czech businesses only, so the plugin speaks Czech whatever the site language is.
 *
 * @param string $locale Active locale; the translation is stored under it.
 */
function eetsr_load_translation( $locale = '' ) {
	/**
	 * Return false to keep the plugin in the site language (English unless a language pack exists).
	 *
	 * @param bool $czech
	 */
	if ( ! apply_filters( 'eetsr_always_czech', true ) ) {
		return;
	}
	$locale = $locale ? $locale : determine_locale();
	unload_textdomain( 'eet-sales-registration-for-woocommerce', true );
	load_textdomain( 'eet-sales-registration-for-woocommerce', EETSR_PLUGIN_PATH . 'languages/eet-sales-registration-for-woocommerce-cs_CZ.mo', $locale );
}
add_action( 'init', 'eetsr_load_translation', 0 );
add_action( 'change_locale', 'eetsr_load_translation' );

register_activation_hook( __FILE__, array( 'EETSR_Store', 'install' ) );
register_deactivation_hook( __FILE__, array( 'EETSR_Registrar', 'unschedule' ) );

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		EETSR_Store::maybe_upgrade();
		EETSR_Registrar::init();
		if ( is_admin() ) {
			EETSR_Admin::init();
		}
	}
);
