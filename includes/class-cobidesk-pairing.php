<?php
/**
 * Cobidesk hesabıyla eşleştirme: state üretimi, dönüşte kod değiş tokuşu, bağlantıyı kesme.
 *
 * @package Cobidesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Eşleştirme akışı.
 *
 * Başlatma nonce'lu bir POST'tur (admin-post.php). Cobidesk onay sayfasına tek kullanımlık ve 15
 * dakikalık bir state ile PKCE code_challenge (S256, RFC 7636) gider; dönüş adresi ayrıca kullanıcıya
 * bağlı bir nonce taşır. Dönüşte nonce, state ya da kodun biçimi tutmazsa kod değiş tokuşa hiç
 * gönderilmez; tutarsa değiş tokuş code_verifier ile yapılır ve verifier state'le birlikte silinir.
 * Verifier yalnız bu sitenin veritabanında (autoload kapalı) durur: dönüş adresindeki kodu ele
 * geçiren biri verifier olmadan değiş tokuş yapamaz.
 */
final class Cobidesk_Pairing {

	const STATE_OPTION  = 'cobidesk_pairing_state';
	const STATE_TTL     = 900;
	const RETURN_NONCE  = 'cobidesk_pairing_return';
	const CONNECT_NONCE = 'cobidesk_connect';
	const DISCONNECT    = 'cobidesk_disconnect';
	const CODE_PATTERN  = '/^[A-Za-z0-9_-]{16,128}$/';

	/**
	 * Eklenti seçenekleri; bağlantı kesilince ve kaldırılınca silinir.
	 */
	const OPTIONS = array(
		'cobidesk_widget_key',
		'cobidesk_form_keys',
		'cobidesk_features',
		'cobidesk_feature_reasons',
		'cobidesk_ingest_url',
		'cobidesk_identity_secret',
		'cobidesk_ingest_secret',
		'cobidesk_pairing_state',
	);

	/**
	 * Kancaları bağlar. Yönlendirme izni burada değil, yalnız start_connect içinde verilir.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', array( self::class, 'handle_return' ) );
		add_action( 'admin_post_' . self::CONNECT_NONCE, array( self::class, 'start_connect' ) );
		add_action( 'admin_post_' . self::DISCONNECT, array( self::class, 'handle_disconnect' ) );
	}

	/**
	 * Cobidesk'in alan adını izinli yönlendirme hedeflerine ekler.
	 *
	 * @param array $hosts İzinli alan adları.
	 * @return array
	 */
	public static function allow_app_host( $hosts ) {
		$host = wp_parse_url( COBIDESK_APP_URL, PHP_URL_HOST );
		if ( is_string( $host ) && '' !== $host ) {
			$hosts[] = $host;
		}
		return $hosts;
	}

	/**
	 * Yeni state üretir ve Cobidesk onay sayfasının adresini döndürür.
	 *
	 * @return string
	 */
	public static function connect_url() {
		$state    = wp_generate_password( 32, false, false );
		$verifier = self::generate_verifier();
		delete_option( self::STATE_OPTION );
		add_option(
			self::STATE_OPTION,
			array(
				'value'    => $state,
				'verifier' => $verifier,
				'expires'  => time() + self::STATE_TTL,
			),
			'',
			false
		);
		$return = add_query_arg(
			array(
				'page'            => 'cobidesk',
				'cobidesk_return' => wp_create_nonce( self::RETURN_NONCE ),
			),
			admin_url( 'options-general.php' )
		);
		return add_query_arg(
			array(
				'site'                  => rawurlencode( home_url() ),
				'state'                 => rawurlencode( $state ),
				'return'                => rawurlencode( $return ),
				'code_challenge'        => self::challenge( $verifier ),
				'code_challenge_method' => 'S256',
			),
			COBIDESK_APP_URL . '/dashboard/connect/wordpress'
		);
	}

	/**
	 * PKCE code_verifier: 32 rastgele bayt, base64url, dolgusuz (43 karakter).
	 *
	 * @return string
	 */
	public static function generate_verifier() {
		return self::base64url( random_bytes( 32 ) );
	}

	/**
	 * PKCE S256 code_challenge = base64url(sha256(verifier)).
	 *
	 * @param string $verifier Verifier.
	 * @return string
	 */
	public static function challenge( $verifier ) {
		return self::base64url( hash( 'sha256', $verifier, true ) );
	}

	/**
	 * Dolgusuz base64url.
	 *
	 * @param string $bytes Baytlar.
	 * @return string
	 */
	private static function base64url( $bytes ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- RFC 7636 kodlaması.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	/**
	 * State dönüşte birebir aynı ve süresi dolmamış olmalı.
	 *
	 * @param string   $state Dönüşte gelen state.
	 * @param int|null $now   Saniye (test için).
	 * @return bool
	 */
	public static function state_matches( $state, $now = null ) {
		$stored = get_option( self::STATE_OPTION, null );
		if ( ! is_array( $stored ) || empty( $stored['value'] ) || ! is_string( $stored['value'] ) || empty( $stored['expires'] ) ) {
			return false;
		}
		$now = null === $now ? time() : (int) $now;
		if ( $now > (int) $stored['expires'] ) {
			return false;
		}
		return is_string( $state ) && hash_equals( $stored['value'], $state );
	}

	/**
	 * "Connect" ve "Refresh connection" düğmeleri (admin-post).
	 *
	 * @return void
	 */
	public static function start_connect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cobidesk' ), 403 );
		}
		check_admin_referer( self::CONNECT_NONCE );
		self::redirect_to_app( self::connect_url() );
		exit;
	}

	/**
	 * Cobidesk'e güvenli yönlendirme; alan adı izni yalnız bu çağrı boyunca açık kalır.
	 *
	 * @param string $url Hedef.
	 * @return void
	 */
	public static function redirect_to_app( $url ) {
		add_filter( 'allowed_redirect_hosts', array( self::class, 'allow_app_host' ) );
		wp_safe_redirect( $url );
		remove_filter( 'allowed_redirect_hosts', array( self::class, 'allow_app_host' ) );
	}

	/**
	 * Onay sayfasından dönüş (admin_init).
	 *
	 * @return void
	 */
	public static function handle_return() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Yalnız yönlendirme kararı; doğrulama process_return'de.
		if ( ! isset( $_GET['page'], $_GET['code'], $_GET['state'] ) || 'cobidesk' !== $_GET['page'] ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- process_return cobidesk_return nonce'unu doğruluyor.
		self::process_return( wp_unslash( $_GET ) );
		wp_safe_redirect( admin_url( 'options-general.php?page=cobidesk' ) );
		exit;
	}

	/**
	 * Dönüşü doğrular ve değiş tokuşu yapar; sonucu bildirim olarak bırakır.
	 *
	 * @param array $query Dönüş sorgu parametreleri (slash'sız).
	 * @return bool Değiş tokuş yapıldıysa ve başarılıysa true.
	 */
	public static function process_return( array $query ) {
		$field = static function ( $k ) use ( $query ) {
			return isset( $query[ $k ] ) && is_string( $query[ $k ] ) ? sanitize_text_field( $query[ $k ] ) : '';
		};
		$nonce = $field( 'cobidesk_return' );
		$state = $field( 'state' );
		$code  = $field( 'code' );
		if ( ! wp_verify_nonce( $nonce, self::RETURN_NONCE ) || ! self::state_matches( $state ) || ! preg_match( self::CODE_PATTERN, $code ) ) {
			Cobidesk_Settings::flash( 'error', __( 'The connection request could not be verified. Please try again.', 'cobidesk' ) );
			return false;
		}
		$stored   = get_option( self::STATE_OPTION, array() );
		$verifier = is_array( $stored ) && isset( $stored['verifier'] ) && is_string( $stored['verifier'] ) ? $stored['verifier'] : '';
		// Tek kullanım: aynı dönüşü eşzamanlı işleyen iki istekten yalnız silmeyi başaran değiş tokuşa geçer.
		if ( ! delete_option( self::STATE_OPTION ) || ! preg_match( '/^[A-Za-z0-9_-]{43,128}$/', $verifier ) ) {
			Cobidesk_Settings::flash( 'error', __( 'The connection request could not be verified. Please try again.', 'cobidesk' ) );
			return false;
		}

		$res = Cobidesk_Client::post_json(
			COBIDESK_API_URL . '/api/apps/wordpress/exchange',
			array(
				'code'          => $code,
				'codeVerifier'  => $verifier,
				'siteUrl'       => home_url(),
				'pluginVersion' => COBIDESK_VERSION,
			)
		);
		if ( ! $res['ok'] ) {
			Cobidesk_Settings::flash( 'error', $res['error'] );
			return false;
		}
		self::store_exchange( $res['body'] );
		Cobidesk_Settings::flash( 'success', __( 'Connected to your Cobidesk account.', 'cobidesk' ) );
		foreach ( self::exchange_notices( $res['body'] ) as $notice ) {
			Cobidesk_Settings::flash( 'warning', $notice );
		}
		return true;
	}

	/**
	 * Değiş tokuş yanıtını saklar. Sırlar autoload kapalı yazılır.
	 *
	 * @param array $b ExchangeResponse.
	 * @return void
	 */
	public static function store_exchange( array $b ) {
		$features = isset( $b['features'] ) && is_array( $b['features'] ) ? $b['features'] : array();
		update_option( 'cobidesk_widget_key', self::text( $b['widgetKey'] ?? '' ), true );
		update_option( 'cobidesk_form_keys', self::form_keys( $b['formKeys'] ?? array() ), true );
		update_option(
			'cobidesk_features',
			array(
				'chat'     => ! empty( $features['chat'] ),
				'forms'    => ! empty( $features['forms'] ),
				'commerce' => ! empty( $features['commerce'] ),
			),
			true
		);
		update_option( 'cobidesk_feature_reasons', self::reasons( $b['reasons'] ?? null ), true );

		$ingest = isset( $b['commerceIngest'] ) && is_array( $b['commerceIngest'] ) ? $b['commerceIngest'] : null;
		// Hedef kıyası ve (hesap değiştiyse) temizlik yeni adres ve sır yazılmadan önce.
		$target = $ingest ? self::text( $ingest['connectionId'] ?? '' ) : null;
		$same   = Cobidesk_Recovery::before_pairing( $target );
		update_option( 'cobidesk_ingest_url', $ingest ? self::ingest_url( (string) ( $ingest['url'] ?? '' ) ) : '', false );

		// Sırlar sayfa yüklemesinde okunmaz: yalnız sunucu tarafı imza için.
		self::store_secret( 'cobidesk_identity_secret', self::text( $b['identitySecret'] ?? '' ) );
		self::store_secret( 'cobidesk_ingest_secret', $ingest ? self::text( $ingest['secret'] ?? '' ) : '' );

		// Aynı hesaba dönülünce bekleyen ve arada değişen siparişler yeni sırla yeniden itilir (arka
		// planda); aktarım kapalıysa boşaltma zamanlaması kalkar.
		Cobidesk_Recovery::after_pairing( $target, $same );
	}

	/**
	 * Kapalı özelliğin sebebi (değiş tokuş yanıtının `reasons` alanı). Yalnız bilinen değerler
	 * saklanır; alan yoksa ya da değer tanınmıyorsa null (ayar ekranı nötr metin gösterir).
	 *
	 * @param mixed $r reasons alanı.
	 * @return array{chat:string|null, commerce:string|null}
	 */
	public static function reasons( $r ) {
		$r    = is_array( $r ) ? $r : array();
		$pick = static function ( $v, array $allowed ) {
			return is_string( $v ) && in_array( $v, $allowed, true ) ? $v : null;
		};
		return array(
			'chat'     => $pick( $r['chat'] ?? null, array( 'plan', 'not_selected', 'connection_limit' ) ),
			'commerce' => $pick( $r['commerce'] ?? null, array( 'plan', 'rest_connected' ) ),
		);
	}

	/**
	 * Değiş tokuş yanıtındaki `notices` alanından yönetici bildirimleri. Alan yoksa, biçimi bozuksa
	 * ya da değer tanınmıyorsa bildirim üretilmez.
	 *
	 * @param array $b ExchangeResponse.
	 * @return string[]
	 */
	public static function exchange_notices( array $b ) {
		$n   = isset( $b['notices'] ) && is_array( $b['notices'] ) ? $b['notices'] : array();
		$out = array();
		if ( isset( $n['chat'] ) && 'connection_limit' === $n['chat'] ) {
			$out[] = __( 'The chat could not be turned on: the connection limit of your Cobidesk plan has been reached.', 'cobidesk' );
		}
		if ( isset( $n['commerce'] ) && 'rest_connected' === $n['commerce'] ) {
			$out[] = __( 'This store is already connected to Cobidesk with a REST key. To use order push, first remove that connection in Cobidesk.', 'cobidesk' );
		}
		return $out;
	}

	/**
	 * İtme adresi: http/https ve yalnız COBIDESK_API_URL'in alan adında. Yerel geliştirmede
	 * (API adresi uygulama adresinden farklıysa) köken önce API adresine çevrilir.
	 *
	 * @param string $url Cobidesk'in verdiği adres.
	 * @return string Uygun değilse boş.
	 */
	public static function ingest_url( $url ) {
		$url = esc_url_raw( $url, array( 'http', 'https' ) );
		if ( '' === $url ) {
			return '';
		}
		if ( COBIDESK_API_URL !== COBIDESK_APP_URL ) {
			$url = Cobidesk_Client::rebase( $url, COBIDESK_API_URL );
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$api  = wp_parse_url( COBIDESK_API_URL, PHP_URL_HOST );
		return ( is_string( $host ) && is_string( $api ) && strtolower( $host ) === strtolower( $api ) ) ? $url : '';
	}

	/**
	 * Autoload'u kesin kapalı yazar. update_option değer değişmezse autoload'a dokunmaz; önceki bir
	 * sürüm açık yazdıysa kapalıya çekilemezdi.
	 *
	 * @param string $name  Seçenek adı.
	 * @param string $value Değer.
	 * @return void
	 */
	private static function store_secret( $name, $value ) {
		delete_option( $name );
		add_option( $name, $value, '', false );
	}

	/**
	 * Metin alanı: dizi ya da nesne gelirse boş.
	 *
	 * @param mixed $v Değer.
	 * @return string
	 */
	private static function text( $v ) {
		return is_string( $v ) ? sanitize_text_field( $v ) : '';
	}

	/**
	 * Form anahtarları listesi.
	 *
	 * @param mixed $items Gelen liste.
	 * @return array<int, array{key:string, name:string}>
	 */
	private static function form_keys( $items ) {
		$out = array();
		foreach ( is_array( $items ) ? $items : array() as $f ) {
			if ( ! is_array( $f ) || ! isset( $f['key'] ) || ! is_string( $f['key'] ) || ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $f['key'] ) ) {
				continue;
			}
			$out[] = array(
				'key'  => $f['key'],
				'name' => self::text( $f['name'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * "Disconnect" (admin-post, nonce'lu).
	 *
	 * @return void
	 */
	public static function handle_disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cobidesk' ), 403 );
		}
		check_admin_referer( self::DISCONNECT );
		self::disconnect();
		Cobidesk_Settings::flash( 'success', __( 'Disconnected from Cobidesk.', 'cobidesk' ) );
		wp_safe_redirect( admin_url( 'options-general.php?page=cobidesk' ) );
		exit;
	}

	/**
	 * Bağlantı seçeneklerini siler. Site sahibinin e-posta beyanı bağlantıya değil siteye ait
	 * olduğu için yeniden bağlanınca da korunur; kaldırmada silinir (Cobidesk_Uninstall).
	 *
	 * @return void
	 */
	public static function disconnect() {
		foreach ( self::OPTIONS as $o ) {
			delete_option( $o );
		}
		Cobidesk_Recovery::disconnected();
	}
}
