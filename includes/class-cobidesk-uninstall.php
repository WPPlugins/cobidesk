<?php
/**
 * Eklenti silinince her sitede seçenekleri ve bekleyen iletim işlerini kaldırır.
 *
 * @package Cobidesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Çoklu sitede ağdaki her site ayrı ayrı temizlenir; seçenekler site başınadır.
 */
final class Cobidesk_Uninstall {

	/**
	 * Tüm siteleri temizler.
	 *
	 * @return void
	 */
	public static function run() {
		if ( ! is_multisite() ) {
			self::clean_site();
			return;
		}
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::clean_site();
			restore_current_blog();
		}
	}

	/**
	 * Geçerli sitenin seçenekleri ve işleri.
	 *
	 * @return void
	 */
	public static function clean_site() {
		foreach ( array_merge( Cobidesk_Pairing::OPTIONS, array( Cobidesk_Embed::EMAIL_OPTION ) ) as $option ) {
			delete_option( $option );
		}
		// Bekleme kayıtları, iletim işleri (Action Scheduler ve WP-Cron), boşaltma işleri, seçenekler.
		Cobidesk_Recovery::reset();
	}
}
