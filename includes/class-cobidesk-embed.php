<?php
/**
 * Sohbet aracı, imzalı kimlik ucu, sayfa bağlamı ve form kısa kodu.
 *
 * @package Cobidesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Kimlik sayfa HTML'ine basılmaz: sayfa önbelleği (WP Rocket, LiteSpeed, Cloudflare APO) giriş
 * yapmış kullanıcının imzalı kimliğini sonraki ziyaretçilere sunabilirdi. Betik kimliği her sayfa
 * yüklemesinde admin-ajax ucundan ister; uç önbelleğe girmez ve her istekte taze issuedAt ile imzalar.
 * Taze imza, sohbet aracında "yeniden başlat" sonrası 401 alan eski yükün yerine de geçer.
 */
final class Cobidesk_Embed {

	const AJAX_ACTION  = 'cobidesk_identity';
	const USER_ID_RE   = '/^[^|\s]{1,128}$/';
	const EMAIL_OPTION = 'cobidesk_send_verified_email';

	// Araç kimlik isteğini ardışık gönderirse uç en çok bu aralıkta bir çağrılır (milisaniye).
	const REFRESH_GAP_MS = 10000;
	// Kimlik ucu bu kadar içinde yanıt vermezse istek kesilir ve tek uçuş bayrağı düşer (milisaniye).
	const REQUEST_TIMEOUT_MS = 8000;

	/**
	 * Kimlik ucunun ek başlıkları (nocache_headers() dışında).
	 */
	const RESPONSE_HEADERS = array( 'Vary' => 'Cookie' );

	/**
	 * Betik etiketlerine eklenecek data-* öznitelikleri (tutamak => öznitelikler).
	 *
	 * @var array<string, array<string, string>>
	 */
	private static $tag_attrs = array();

	/**
	 * Kancaları bağlar.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'script_loader_tag', array( self::class, 'script_tag' ), 10, 2 );
		add_shortcode( 'cobidesk_form', array( self::class, 'form_shortcode' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( self::class, 'ajax_identity' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( self::class, 'ajax_identity' ) );
	}

	/**
	 * İmza: HMAC-SHA256("userId|email|issuedAt"), küçük harf hex. E-posta, gönderilen değerin aynısı.
	 *
	 * @param string $user_id   Kullanıcı kimliği (metin).
	 * @param string $email     Gönderilecek e-posta, olduğu gibi.
	 * @param int    $issued_at Saniye.
	 * @param string $secret    Kimlik sırrı.
	 * @return string
	 */
	public static function identity_hash( $user_id, $email, $issued_at, $secret ) {
		return hash_hmac( 'sha256', $user_id . '|' . $email . '|' . $issued_at, $secret );
	}

	/**
	 * Kimlik yükü. Oturum yoksa, sır yoksa ya da kimlik sözleşmeye uymuyorsa boş dizi döner:
	 * betik yine identify çağırır ve sunucu önceki doğrulamayı temizler.
	 *
	 * WordPress e-postayı doğrulamaz (WooCommerce ödeme sırasında açılan hesap gibi), imzalı e-posta ise
	 * Cobidesk'te doğrulanmış kimlik sayılır. Bu yüzden varsayılanda yalnız userId imzalanır ve
	 * `email: null` gider (imza içeriği "userId||issuedAt"). E-posta yalnız site sahibi ayar ekranında
	 * e-posta doğrulamasının zorunlu olduğunu beyan ettiyse imzaya ve yüke girer.
	 *
	 * @param object|null $user      WP_User benzeri (ID, user_email, display_name).
	 * @param int         $issued_at Saniye.
	 * @return array
	 */
	public static function identity_payload( $user, $issued_at ) {
		$secret = (string) get_option( 'cobidesk_identity_secret', '' );
		if ( ! $user || empty( $user->ID ) || '' === $secret ) {
			return array();
		}
		$uid   = 'wp-' . (int) $user->ID;
		$email = self::sends_verified_email() ? strtolower( trim( (string) $user->user_email ) ) : '';
		if ( ! preg_match( self::USER_ID_RE, $uid ) || strlen( $email ) > 254 ) {
			return array();
		}
		$issued_at = (int) $issued_at;
		return array(
			'userId'   => $uid,
			'email'    => '' === $email ? null : $email,
			'name'     => (string) $user->display_name,
			'issuedAt' => $issued_at,
			'userHash' => self::identity_hash( $uid, $email, $issued_at, $secret ),
		);
	}

	/**
	 * Site sahibi e-posta doğrulamasının zorunlu olduğunu beyan etti mi (varsayılan hayır).
	 *
	 * @return bool
	 */
	public static function sends_verified_email() {
		return (bool) get_option( self::EMAIL_OPTION, false );
	}

	/**
	 * Uç yanıtı. Oturum yok ve WooCommerce oturum çerezi de yoksa sepet hiç yüklenmez (yük ve çerez
	 * üretmesin) ve yanıt boş nesnedir. Boş alanlar yanıta girmez.
	 *
	 * @param object|null $user               Oturum açmış kullanıcı ya da null.
	 * @param int         $now                Saniye.
	 * @param bool        $has_session_cookie WooCommerce oturum çerezi var mı.
	 * @param callable    $cart_loader        Sepet bağlamını döndürür (array|null).
	 * @return array
	 */
	public static function identity_response( $user, $now, $has_session_cookie, $cart_loader ) {
		$out      = array();
		$identity = self::identity_payload( $user, $now );
		if ( $identity ) {
			$out['identity'] = $identity;
		}
		if ( $user || $has_session_cookie ) {
			$cart = call_user_func( $cart_loader );
			if ( $cart ) {
				$out['cart'] = $cart;
			}
		}
		return $out;
	}

	/**
	 * Kimlik ucu (yalnız POST). Önbelleğe girmez, çerez başına değişir. CORS başlığı eklenmez: yanıtı
	 * yalnız sitenin kendi sayfaları okuyabilir. Nonce yok: nonce sayfa HTML'ine basılırdı ve sayfa
	 * önbelleği onu başka ziyaretçiye sunardı; uç yalnız isteyen tarayıcının kendi kimliğini döndürür.
	 *
	 * @return void
	 */
	public static function ajax_identity() {
		nocache_headers();
		foreach ( self::RESPONSE_HEADERS as $name => $value ) {
			header( $name . ': ' . $value );
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			header( 'Allow: POST' );
			wp_send_json( new stdClass(), 405 );
			return;
		}
		$user = wp_get_current_user();
		wp_send_json(
			(object) self::identity_response(
				( $user && $user->ID ) ? $user : null,
				time(),
				self::has_wc_session_cookie(),
				array( self::class, 'cart_context' )
			)
		);
	}

	/**
	 * WooCommerce misafir sepeti oturum çerezi (yalnız adına bakılır).
	 *
	 * @return bool
	 */
	private static function has_wc_session_cookie() {
		foreach ( array_keys( $_COOKIE ) as $name ) {
			if ( 0 === strpos( (string) $name, 'wp_woocommerce_session_' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Sepet bağlamı (WooCommerce varsa ve sepet doluysa).
	 *
	 * @return array|null
	 */
	public static function cart_context() {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}
		if ( null === WC()->cart && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}
		$cart = WC()->cart;
		if ( ! $cart || $cart->is_empty() ) {
			return null;
		}
		return array(
			'totalKurus' => max( 0, (int) round( (float) $cart->get_total( 'edit' ) * 100 ) ),
			'currency'   => (string) get_woocommerce_currency(),
			'itemCount'  => (int) $cart->get_cart_contents_count(),
		);
	}

	/**
	 * Sipariş tamamlandı sayfası WooCommerce'te önbelleğe alınmaz; sipariş numarası yalnız orada ve
	 * adresteki sipariş anahtarı doğruysa girer (başkasının sipariş numarasını tahminle görmek olmasın).
	 *
	 * @return array|null
	 */
	public static function order_context() {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Salt okuma; anahtar siparişin kendi doğrulamasıyla sınanıyor.
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$order_id = absint( get_query_var( 'order-received' ) );
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order || '' === $key || ! $order->key_is_valid( $key ) ) {
			return null;
		}
		return array( 'number' => substr( (string) $order->get_order_number(), 0, 64 ) );
	}

	/**
	 * Sohbet aracı açık mı.
	 *
	 * @return bool
	 */
	public static function chat_enabled() {
		$features = (array) get_option( 'cobidesk_features', array() );
		return '' !== (string) get_option( 'cobidesk_widget_key', '' ) && ! empty( $features['chat'] );
	}

	/**
	 * Betik kaydı: Cobidesk'in widget.js'i ve kullanıcıdan bağımsız başlatma betiği.
	 *
	 * @return void
	 */
	public static function enqueue() {
		if ( ! self::chat_enabled() ) {
			return;
		}
		wp_enqueue_script(
			'cobidesk-widget',
			COBIDESK_APP_URL . '/widget.js',
			array(),
			COBIDESK_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'async',
			)
		);
		self::$tag_attrs['cobidesk-widget'] = array( 'data-key' => (string) get_option( 'cobidesk_widget_key', '' ) );
		wp_register_script( 'cobidesk-boot', false, array(), COBIDESK_VERSION, array( 'in_footer' => true ) );
		wp_enqueue_script( 'cobidesk-boot' );
		wp_add_inline_script( 'cobidesk-boot', self::inline_boot( self::order_context() ) );
	}

	/**
	 * Başlatma betiği. HTML'de kullanıcıya bağlı hiçbir şey yok: kimlik ve sepet uçtan gelir, sayfa
	 * adresi istemcide sorgu dizesiz kurulur. widget.js async yüklenir; API hazır olana kadar dener.
	 * Geri/ileri önbelleğinden dönen sayfada kimlik yeniden istenir (eski imza bayat olabilir).
	 * Araç kimlik yaşlanınca `cobidesk:identity-request` gönderir; aynı anda tek istek uçar, son
	 * yanıttan sonraki REFRESH_GAP_MS içinde gelen istek uca gitmez, son kimlik yeniden iletilir.
	 * REQUEST_TIMEOUT_MS içinde yanıt gelmeyen istek kesilir. Araca giden yük üç biçimden biri:
	 * oturum açık → kimlik alanları + context; oturumsuz gerçek yanıt → { signedOut: true, context }
	 * (açık çıkış, doğrulama temizlenir); hatalı istek (ağ, 5xx, zaman aşımı, bozuk yanıt) → yalnız
	 * { context } (kimliğe dokunulmaz, oturum açmış ziyaretçinin görüşmesi kapanmaz).
	 * İstek `detail.force === true` taşıyorsa (araçta "yeni sohbet") aralık atlanır, taze imza alınır.
	 *
	 * @param array|null $order Sipariş bağlamı.
	 * @return string
	 */
	public static function inline_boot( $order = null ) {
		$boot = array(
			'endpoint' => admin_url( 'admin-ajax.php?action=' . self::AJAX_ACTION ),
			'order'    => $order,
		);
		return '(function(b){var busy=false,last=0,lp=null;'
			. 'function send(p){var n=0;(function t(){if(window.cobideskChat){window.cobideskChat.identify(p);}else if(n++<50){setTimeout(t,200);}})();}'
			. 'function run(){busy=true;var c=typeof AbortController==="function"?new AbortController():null;'
			. 'var k=c?setTimeout(function(){c.abort();},' . self::REQUEST_TIMEOUT_MS . '):0;'
			. 'fetch(b.endpoint,{method:"POST",credentials:"same-origin",cache:"no-store",signal:c?c.signal:undefined})'
			. '.then(function(r){return r.ok?r.json():null;})'
			. '.catch(function(){return null;})'
			. '.then(function(d){clearTimeout(k);busy=false;'
			. 'var ok=!!d&&typeof d==="object"&&!Array.isArray(d);'
			. 'var ctx={page:{url:(location.origin+location.pathname).slice(0,500),title:String(document.title||"").slice(0,200)}};'
			. 'if(ok&&d.cart)ctx.cart=d.cart;if(b.order)ctx.order=b.order;'
			. 'if(!ok){send({context:ctx});return;}last=Date.now();'
			. 'var id=d.identity&&typeof d.identity==="object"?d.identity:null;'
			. 'lp=id?Object.assign({},id,{context:ctx}):{signedOut:true,context:ctx};send(lp);'
			. '});}'
			. 'function refresh(e){if(busy)return;var f=!!(e&&e.detail&&e.detail.force===true);'
			. 'if(!f&&lp&&Date.now()-last<' . self::REFRESH_GAP_MS . '){send(lp);return;}run();}'
			. 'run();window.addEventListener("pageshow",function(e){if(e.persisted)run();});'
			. 'window.addEventListener("cobidesk:identity-request",refresh);'
			. '})(' . wp_json_encode( $boot ) . ');';
	}

	/**
	 * Cobidesk betiklerine data-* öznitelikleri ekler.
	 *
	 * @param string $tag    Betik etiketi.
	 * @param string $handle Tutamak.
	 * @return string
	 */
	public static function script_tag( $tag, $handle ) {
		if ( empty( self::$tag_attrs[ $handle ] ) ) {
			return $tag;
		}
		$attrs = '';
		foreach ( self::$tag_attrs[ $handle ] as $name => $value ) {
			$attrs .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		return preg_replace( '/<script\b/', '<script' . $attrs, $tag, 1 );
	}

	/**
	 * [cobidesk_form key="…"]: yalnız bu hesabın form anahtarları kabul edilir.
	 *
	 * @param array|string $atts Kısa kod öznitelikleri.
	 * @return string
	 */
	public static function form_shortcode( $atts ) {
		$atts     = shortcode_atts( array( 'key' => '' ), $atts, 'cobidesk_form' );
		$key      = (string) $atts['key'];
		$features = (array) get_option( 'cobidesk_features', array() );
		$keys     = array_column( (array) get_option( 'cobidesk_form_keys', array() ), 'key' );
		if ( '' === $key || empty( $features['forms'] ) || ! in_array( $key, $keys, true ) ) {
			return '';
		}
		$handle                     = 'cobidesk-form-' . md5( $key );
		$target                     = $handle . '-target';
		self::$tag_attrs[ $handle ] = array(
			'data-key'    => $key,
			'data-target' => '#' . $target,
		);
		wp_enqueue_script(
			$handle,
			COBIDESK_APP_URL . '/form.js',
			array(),
			COBIDESK_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'async',
			)
		);
		return '<div id="' . esc_attr( $target ) . '" class="cobidesk-form"></div>';
	}
}
