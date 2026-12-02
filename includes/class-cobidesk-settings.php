<?php
/**
 * Ayarlar > Cobidesk ekranı.
 *
 * @package Cobidesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bağlantı durumu, bağlan / bağlantıyı yenile / bağlantıyı kes.
 *
 * Özellik kilidi yok: eklentinin her kodu her kurulumda çalışır, paket farkı Cobidesk
 * hesabından gelen `features` değerleriyle belirlenir ve ekran bunu açıkça yazar.
 */
final class Cobidesk_Settings {

	const FLASH_PREFIX = 'cobidesk_flash_';
	const SAVE         = 'cobidesk_save_settings';

	/**
	 * Kancaları bağlar.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_notices', array( self::class, 'notices' ) );
		add_action( 'admin_post_' . self::SAVE, array( self::class, 'handle_save' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( COBIDESK_PLUGIN_FILE ), array( self::class, 'action_links' ) );
	}

	/**
	 * Menü girdisi.
	 *
	 * @return void
	 */
	public static function menu() {
		add_options_page( 'Cobidesk', 'Cobidesk', 'manage_options', 'cobidesk', array( self::class, 'render' ) );
	}

	/**
	 * Eklentiler listesinde "Ayarlar" bağlantısı.
	 *
	 * @param array $links Mevcut bağlantılar.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'options-general.php?page=cobidesk' ) ), esc_html__( 'Settings', 'cobidesk' ) )
		);
		return $links;
	}

	/**
	 * Bir kerelik bildirim; yalnız aynı kullanıcıya bir sonraki sayfada gösterilir. Aynı istekte
	 * birden çok bildirim sırayla birikir.
	 *
	 * @param string $type    success|error|warning.
	 * @param string $message Metin.
	 * @return void
	 */
	public static function flash( $type, $message ) {
		$key       = self::FLASH_PREFIX . get_current_user_id();
		$pending   = get_transient( $key );
		$pending   = is_array( $pending ) && isset( $pending[0] ) ? $pending : array();
		$pending[] = array(
			'type'    => in_array( $type, array( 'error', 'warning' ), true ) ? $type : 'success',
			'message' => (string) $message,
		);
		set_transient( $key, $pending, 120 );
	}

	/**
	 * Bekleyen bildirimi basar ve siler.
	 *
	 * @return void
	 */
	public static function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$key     = self::FLASH_PREFIX . get_current_user_id();
		$pending = get_transient( $key );
		if ( ! is_array( $pending ) ) {
			return;
		}
		delete_transient( $key );
		foreach ( $pending as $flash ) {
			if ( ! is_array( $flash ) || ! isset( $flash['type'], $flash['message'] ) ) {
				continue;
			}
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				esc_attr( $flash['type'] ),
				esc_html( $flash['message'] )
			);
		}
	}

	/**
	 * Bağlı mı: değiş tokuş en az özellik kaydını yazmışsa bağlıdır.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return is_array( get_option( 'cobidesk_features', null ) );
	}

	/**
	 * Admin-post formu (nonce'lu POST).
	 *
	 * @param string $action admin_post eylemi, aynı zamanda nonce eylemi.
	 * @param string $label  Düğme metni.
	 * @param string $type   Düğme sınıfı.
	 * @return void
	 */
	private static function action_form( $action, $label, $type ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
		submit_button( $label, $type, 'submit', false );
		echo '</form>';
	}

	/**
	 * Ayar ekranı.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap"><h1>Cobidesk</h1>';

		if ( ! self::is_connected() ) {
			echo '<p>' . esc_html__( 'This site is not connected to a Cobidesk account yet.', 'cobidesk' ) . '</p>';
			echo '<p>' . esc_html__( 'Once connected, the Cobidesk chat and your forms are added to the site, and WooCommerce orders appear next to your conversations.', 'cobidesk' ) . '</p>';
			self::action_form( Cobidesk_Pairing::CONNECT_NONCE, __( 'Connect to Cobidesk', 'cobidesk' ), 'primary' );
			echo '</div>';
			return;
		}

		$features = (array) get_option( 'cobidesk_features', array() );
		$reasons  = (array) get_option( 'cobidesk_feature_reasons', array() );
		$forms    = (array) get_option( 'cobidesk_form_keys', array() );
		$chat_on  = ! empty( $features['chat'] ) && '' !== (string) get_option( 'cobidesk_widget_key', '' );
		$woo_on   = ! empty( $features['commerce'] ) && '' !== (string) get_option( 'cobidesk_ingest_url', '' );

		echo '<table class="form-table" role="presentation"><tbody>';

		self::row(
			__( 'Chat', 'cobidesk' ),
			$chat_on ? __( 'On: shown on every page of the site.', 'cobidesk' ) : self::chat_off_text( $reasons['chat'] ?? null )
		);

		if ( empty( $features['forms'] ) ) {
			$forms_text = __( 'Forms are not included in this plan.', 'cobidesk' );
		} elseif ( ! $forms ) {
			$forms_text = __( 'Your Cobidesk account has no forms yet.', 'cobidesk' );
		} else {
			/* translators: %d: number of forms. */
			$forms_text = sprintf( _n( '%d form. Add it to a page with its shortcode:', '%d forms. Add them to a page with their shortcodes:', count( $forms ), 'cobidesk' ), count( $forms ) );
		}
		echo '<tr><th scope="row">' . esc_html__( 'Forms', 'cobidesk' ) . '</th><td><p>' . esc_html( $forms_text ) . '</p>';
		if ( ! empty( $features['forms'] ) && $forms ) {
			echo '<ul>';
			foreach ( $forms as $f ) {
				if ( ! is_array( $f ) || empty( $f['key'] ) ) {
					continue;
				}
				printf(
					'<li>%s: <code>[cobidesk_form key="%s"]</code></li>',
					esc_html( '' !== (string) ( $f['name'] ?? '' ) ? $f['name'] : $f['key'] ),
					esc_html( $f['key'] )
				);
			}
			echo '</ul>';
		}
		echo '</td></tr>';

		if ( ! class_exists( 'WooCommerce' ) ) {
			$woo_text = __( 'WooCommerce is not installed.', 'cobidesk' );
		} else {
			$woo_text = $woo_on ? __( 'Orders are sent to Cobidesk.', 'cobidesk' ) : self::commerce_off_text( $reasons['commerce'] ?? null );
		}
		self::row( __( 'WooCommerce orders', 'cobidesk' ), $woo_text );

		echo '</tbody></table>';
		self::email_form();
		echo '<p>';
		self::action_form( Cobidesk_Pairing::CONNECT_NONCE, __( 'Refresh connection', 'cobidesk' ), 'secondary' );
		self::action_form( Cobidesk_Pairing::DISCONNECT, __( 'Disconnect', 'cobidesk' ), 'delete' );
		echo '</p><p class="description">' . esc_html__( 'Refreshing the connection brings plan and form changes from your Cobidesk account to this site.', 'cobidesk' ) . '</p></div>';
	}

	/**
	 * E-posta beyanı formu. Varsayılan kapalı: WordPress e-postayı doğrulamaz, imzalı e-posta ise
	 * Cobidesk'te doğrulanmış kimlik sayılır ve temsilciye o e-postanın siparişlerini açar.
	 *
	 * @return void
	 */
	private static function email_form() {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE ) . '">';
		wp_nonce_field( self::SAVE );
		echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__( 'Signed-in visitors', 'cobidesk' ) . '</th><td>';
		printf(
			'<label><input type="checkbox" name="%1$s" value="1"%2$s> %3$s</label>',
			esc_attr( Cobidesk_Embed::EMAIL_OPTION ),
			checked( Cobidesk_Embed::sends_verified_email(), true, false ),
			esc_html__( 'My site requires email verification: send the email address as a verified identity', 'cobidesk' )
		);
		echo '<p class="description">' . esc_html__( 'Email trust must also be turned on for this site in the Cobidesk dashboard.', 'cobidesk' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'If you turn this on, someone who did not verify their email address when signing up could use another person\'s email address to see that person\'s orders in the chat.', 'cobidesk' ) . '</p>';
		echo '</td></tr></tbody></table>';
		submit_button( __( 'Save', 'cobidesk' ), 'secondary', 'submit', false );
		echo '</form>';
	}

	/**
	 * E-posta beyanını kaydeder (admin-post, nonce'lu).
	 *
	 * @return void
	 */
	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cobidesk' ), 403 );
		}
		check_admin_referer( self::SAVE );
		self::save_email_option( isset( $_POST[ Cobidesk_Embed::EMAIL_OPTION ] ) && '1' === sanitize_text_field( wp_unslash( $_POST[ Cobidesk_Embed::EMAIL_OPTION ] ) ) );
		self::flash( 'success', __( 'Settings saved.', 'cobidesk' ) );
		wp_safe_redirect( admin_url( 'options-general.php?page=cobidesk' ) );
		exit;
	}

	/**
	 * E-posta beyanını yazar.
	 *
	 * @param bool $on Açık mı.
	 * @return void
	 */
	public static function save_email_option( $on ) {
		update_option( Cobidesk_Embed::EMAIL_OPTION, $on ? 1 : 0, false );
	}

	/**
	 * Sohbet kapalıyken sebebe göre metin. Paket metni yalnız sebep paketse; sebep bilinmiyorsa nötr.
	 *
	 * @param string|null $reason plan, not_selected, connection_limit ya da null.
	 * @return string
	 */
	public static function chat_off_text( $reason ) {
		switch ( $reason ) {
			case 'plan':
				return __( 'Chat is available on the Cobidesk Pro plan.', 'cobidesk' );
			case 'not_selected':
				return __( 'Chat is off: no chat widget was chosen when this site was connected. Use "Refresh connection" to choose one.', 'cobidesk' );
			case 'connection_limit':
				return __( 'Chat is off: the connection limit of your Cobidesk plan has been reached.', 'cobidesk' );
			default:
				return __( 'Chat is off for this site.', 'cobidesk' );
		}
	}

	/**
	 * Sipariş iletimi kapalıyken sebebe göre metin. Paket metni yalnız sebep paketse; sebep
	 * bilinmiyorsa nötr.
	 *
	 * @param string|null $reason plan, rest_connected ya da null.
	 * @return string
	 */
	public static function commerce_off_text( $reason ) {
		switch ( $reason ) {
			case 'plan':
				return __( 'WooCommerce order sync is available on the Cobidesk Pro plan.', 'cobidesk' );
			case 'rest_connected':
				return __( 'Order sync is off: this store is already connected to Cobidesk with a REST key.', 'cobidesk' );
			default:
				return __( 'WooCommerce order sync is off for this site.', 'cobidesk' );
		}
	}

	/**
	 * Tek durum satırı.
	 *
	 * @param string $label Başlık.
	 * @param string $text  Durum.
	 * @return void
	 */
	private static function row( $label, $text ) {
		printf( '<tr><th scope="row">%s</th><td><p>%s</p></td></tr>', esc_html( $label ), esc_html( $text ) );
	}
}
