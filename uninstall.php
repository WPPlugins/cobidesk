<?php
/**
 * Eklenti silinince çalışır.
 *
 * @package Cobidesk
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

foreach ( array( 'pairing', 'embed', 'woo', 'recovery', 'uninstall' ) as $cobidesk_file ) {
	require_once __DIR__ . '/includes/class-cobidesk-' . $cobidesk_file . '.php';
}
unset( $cobidesk_file );

Cobidesk_Uninstall::run();
