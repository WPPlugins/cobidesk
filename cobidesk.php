<?php
/**
 * Plugin Name:       Cobidesk
 * Description:       Adds Cobidesk live chat and forms to your site and brings WooCommerce orders into your Cobidesk conversations.
 * Version:           1.0.5
 * Requires PHP:      7.4
 * Requires at least: 6.0
 * Author:            Cobidesk
 * Author URI:        https://cobidesk.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cobidesk
 * Domain Path:       /languages
 *
 * @package Cobidesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'COBIDESK_VERSION', '1.0.5' );
define( 'COBIDESK_PLUGIN_FILE', __FILE__ );

// Yerel geliştirme: wp-config.php içinde tanımlanırsa bunlar kullanılır.
// COBIDESK_APP_URL tarayıcının gittiği adres, COBIDESK_API_URL sunucudan sunucuya çağrı adresi.
if ( ! defined( 'COBIDESK_APP_URL' ) ) {
	define( 'COBIDESK_APP_URL', 'https://cobidesk.com' );
}
if ( ! defined( 'COBIDESK_API_URL' ) ) {
	define( 'COBIDESK_API_URL', COBIDESK_APP_URL );
}

foreach ( array( 'client', 'settings', 'pairing', 'embed', 'woo', 'recovery' ) as $cobidesk_file ) {
	require_once __DIR__ . '/includes/class-cobidesk-' . $cobidesk_file . '.php';
}
unset( $cobidesk_file );


add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', COBIDESK_PLUGIN_FILE, true );
		}
	}
);

Cobidesk_Settings::init();
Cobidesk_Pairing::init();
Cobidesk_Embed::init();
Cobidesk_Woo::init();
Cobidesk_Recovery::init();

register_activation_hook( __FILE__, array( 'Cobidesk_Recovery', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Cobidesk_Recovery', 'deactivate' ) );
