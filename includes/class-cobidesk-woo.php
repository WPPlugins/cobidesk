<?php
/**
 * WooCommerce siparişlerinin Cobidesk'e imzalı iletimi.
 *
 * @package Cobidesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sipariş kancaları yalnız işi kuyruğa atar; iletim arka planda koşar (Action Scheduler, yoksa
 * WP-Cron) ve ödeme akışını hiç beklemez. İş, siparişi gönderim anında yeniden okur, bu yüzden
 * bekleyen bir iş varken aynı sipariş için ikincisi açılmaz. 429 ve 5xx'te geri çekilerek yeniden
 * denenir; diğer 4xx'te denenmez.
 * Denemesi biten başarısız iletim Cobidesk_Recovery'nin bekleyen listesine düşer.
 */
final class Cobidesk_Woo {

	const HOOK         = 'cobidesk_push_order';
	const GROUP        = 'cobidesk';
	const MAX_ATTEMPTS = 6;
	const MAX_DELAY    = 3600;
	const MAX_ITEMS    = 100;

	const SKIPPED_STATUSES = array( 'checkout-draft', 'auto-draft', 'draft', 'trash' );

	// Cobidesk gelen ucunun damga toleransı (saniye).
	const CLOCK_TOLERANCE = 300;

	/**
	 * Aynı istekte aynı sipariş bir kez kuyruğa girer (new_order ve status_changed çoğu zaman birlikte ateşlenir).
	 *
	 * @var array<int, true>
	 */
	private static $queue = array();

	/**
	 * Kancaları bağlar.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_new_order', array( self::class, 'queue' ), 20, 1 );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'queue' ), 20, 1 );
		add_action( self::HOOK, array( self::class, 'run_push' ), 10, 4 );
	}

	/**
	 * Siparişi iletim kuyruğuna alır.
	 *
	 * @param int|string $order_id Sipariş kimliği.
	 * @return void
	 */
	public static function queue( $order_id ) {
		$order_id = (int) $order_id;
		if ( $order_id <= 0 || isset( self::$queue[ $order_id ] ) ) {
			return;
		}
		self::$queue[ $order_id ] = true;
		if ( '' === (string) get_option( 'cobidesk_ingest_url', '' ) ) {
			return;
		}
		self::schedule( $order_id, 0, 0, Cobidesk_Recovery::target(), 0 );
		Cobidesk_Recovery::chain_started( $order_id );
	}

	/**
	 * Bu istekte kuyruğa giren siparişler.
	 *
	 * @return int[]
	 */
	public static function queued() {
		return array_keys( self::$queue );
	}

	/**
	 * Kuyruğu boşaltır (testler için).
	 *
	 * @return void
	 */
	public static function reset_queue() {
		self::$queue = array();
	}

	/**
	 * İletim işleri Action Scheduler'la mı planlanır (WooCommerce'le gelir; yoksa WP-Cron).
	 *
	 * @return bool
	 */
	public static function use_action_scheduler() {
		return (bool) apply_filters( 'cobidesk_use_action_scheduler', function_exists( 'as_schedule_single_action' ) );
	}

	/**
	 * Arka plan işi planlar. İlk deneme için bekleyen bir iş varsa ikincisi açılmaz. İş, planlandığı
	 * andaki aktarım hedefini taşır; hedef değişirse iş göndermeden döner.
	 *
	 * @param int    $order_id Sipariş.
	 * @param int    $attempt  Deneme sırası (0 ilk).
	 * @param int    $delay    Saniye.
	 * @param string $target   Aktarım hedefi.
	 * @param int    $requeued Boşaltmanın yeniden itme sırası (0: sipariş değişikliği).
	 * @return bool Yeni iş planlandıysa true.
	 */
	private static function schedule( $order_id, $attempt, $delay, $target, $requeued ) {
		$args = array( $order_id, $attempt, (string) $target, (int) $requeued );
		if ( 0 === $attempt && self::job_exists( $order_id, $attempt, $target, $requeued ) ) {
			return false;
		}
		if ( self::use_action_scheduler() ) {
			as_schedule_single_action( time() + $delay, self::HOOK, $args, self::GROUP );
		} else {
			wp_schedule_single_event( time() + $delay, self::HOOK, $args );
		}
		Cobidesk_Recovery::touch_job( $order_id, $attempt, $requeued );
		return true;
	}

	/**
	 * Bu argümanlarla planlı (ya da Action Scheduler'da koşan) iletim işi var mı.
	 *
	 * @param int    $order_id Sipariş.
	 * @param int    $attempt  Deneme sırası.
	 * @param string $target   Hedef.
	 * @param int    $requeued Yeniden itme sırası.
	 * @return bool
	 */
	public static function job_exists( $order_id, $attempt, $target, $requeued ) {
		$args = array( (int) $order_id, (int) $attempt, (string) $target, (int) $requeued );
		if ( self::use_action_scheduler() ) {
			return function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, $args, self::GROUP );
		}
		return false !== wp_next_scheduled( self::HOOK, $args );
	}

	/**
	 * Siparişi ilk deneme olarak kuyruğa alır (yeniden itme).
	 *
	 * @param int $order_id Sipariş.
	 * @param int $requeued Yeniden itme sırası.
	 * @return bool Yeni iş planlandıysa true; aynı sipariş zaten bekliyorsa false.
	 */
	public static function enqueue( $order_id, $requeued ) {
		return self::schedule( (int) $order_id, 0, 0, Cobidesk_Recovery::target(), (int) $requeued );
	}

	/**
	 * Yeniden deneme kararı: null denenmez demektir, aksi halde saniye cinsinden bekleme.
	 *
	 * @param int      $attempt     Az önce başarısız olan denemenin sırası (0 ilk).
	 * @param int      $status      HTTP durumu; 0 ağ hatası.
	 * @param int|null $retry_after Sunucunun Retry-After değeri.
	 * @return int|null
	 */
	public static function retry_delay( $attempt, $status, $retry_after = null ) {
		$retryable = 0 === $status || 429 === $status || ( $status >= 500 && $status <= 599 );
		if ( ! $retryable || $attempt + 1 >= self::MAX_ATTEMPTS ) {
			return null;
		}
		$delay = 60 * ( 2 ** $attempt );
		if ( null !== $retry_after && $retry_after > $delay ) {
			$delay = $retry_after;
		}
		return min( $delay, self::MAX_DELAY );
	}

	/**
	 * İmza: HMAC-SHA256(ts + "." + gövde), hex.
	 *
	 * @param string $body   Gönderilen baytlar.
	 * @param int    $ts     Saniye.
	 * @param string $secret İtme sırrı.
	 * @return string
	 */
	public static function sign( $body, $ts, $secret ) {
		return hash_hmac( 'sha256', $ts . '.' . $body, $secret );
	}

	/**
	 * Cobidesk sipariş sözleşmesi (version 1): kalem fiyatı ve maliyet gönderilmez.
	 *
	 * @param array $o Düz sipariş alanları.
	 * @return array
	 */
	public static function payload_from_array( array $o ) {
		$iso   = static function ( $v ) {
			$t = $v ? strtotime( (string) $v ) : false;
			return false !== $t ? gmdate( 'Y-m-d\TH:i:s\Z', $t ) : null;
		};
		$email = ! empty( $o['email'] ) ? strtolower( trim( (string) $o['email'] ) ) : '';
		$email = ( '' !== $email && strlen( $email ) <= 200 && is_email( $email ) ) ? $email : null;
		$cur   = isset( $o['currency'] ) && is_string( $o['currency'] ) && 3 === strlen( $o['currency'] ) ? $o['currency'] : null;
		$phone = ! empty( $o['phone'] ) ? substr( (string) $o['phone'], 0, 40 ) : null;
		$items = array();
		foreach ( array_slice( isset( $o['items'] ) ? (array) $o['items'] : array(), 0, self::MAX_ITEMS ) as $i ) {
			$items[] = array(
				'name'     => mb_substr( (string) $i['name'], 0, 300 ),
				'quantity' => max( 0, (int) $i['quantity'] ),
			);
		}
		return array(
			'version' => 1,
			'order'   => array(
				'externalOrderId' => substr( (string) $o['id'], 0, 64 ),
				'orderNumber'     => substr( (string) $o['number'], 0, 64 ),
				'status'          => substr( (string) $o['status'], 0, 64 ),
				'totalKurus'      => isset( $o['total'] ) && is_numeric( $o['total'] ) ? (int) round( (float) $o['total'] * 100 ) : null,
				'currency'        => $cur,
				'placedAt'        => $iso( $o['date_created'] ?? null ),
				'updatedAt'       => $iso( $o['date_modified'] ?? null ),
				'customerEmail'   => $email,
				'customerPhone'   => $phone,
				'items'           => $items,
				'shipment'        => self::shipment( $o['shipment'] ?? null ),
			),
		);
	}

	/**
	 * Kargo bilgisi: takip bağlantısı yalnız http/https ve en çok 500 karakter, aksi halde null.
	 *
	 * @param mixed $s Kargo alanları.
	 * @return array|null
	 */
	public static function shipment( $s ) {
		if ( ! is_array( $s ) ) {
			return null;
		}
		$url = isset( $s['trackingUrl'] ) && is_string( $s['trackingUrl'] ) ? esc_url_raw( $s['trackingUrl'], array( 'http', 'https' ) ) : '';
		$str = static function ( $v, $max ) {
			return is_scalar( $v ) && '' !== (string) $v ? mb_substr( (string) $v, 0, $max ) : null;
		};
		return array(
			'carrier'        => $str( $s['carrier'] ?? null, 100 ),
			'trackingNumber' => $str( $s['trackingNumber'] ?? null, 100 ),
			'trackingUrl'    => ( '' !== $url && strlen( $url ) <= 500 ) ? $url : null,
			'status'         => $str( $s['status'] ?? null, 64 ),
		);
	}

	/**
	 * Gövdeyi JSON'a çevirir; çevrilemezse (bozuk UTF-8 gibi) iz bırakır ve null döner, gönderim yapılmaz.
	 *
	 * @param array $payload  Yük.
	 * @param int   $order_id Sipariş (log için).
	 * @return string|null
	 */
	public static function encode_body( array $payload, $order_id ) {
		$body = wp_json_encode( $payload );
		if ( false === $body || ! is_string( $body ) ) {
			self::log( sprintf( 'Cobidesk order push skipped: order %d could not be encoded as JSON.', $order_id ) );
			return null;
		}
		return $body;
	}

	/**
	 * WooCommerce günlüğüne uyarı (source cobidesk); sır ya da gövde yazılmaz.
	 *
	 * @param string $message Metin.
	 * @return void
	 */
	private static function log( $message ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( $message, array( 'source' => 'cobidesk' ) );
		}
	}

	/**
	 * WC_Order'dan sözleşme yükü.
	 *
	 * @param WC_Order $o Sipariş.
	 * @return array
	 */
	private static function from_order( $o ) {
		$items = array();
		foreach ( $o->get_items() as $it ) {
			$items[] = array(
				'name'     => $it->get_name(),
				'quantity' => $it->get_quantity(),
			);
		}
		$track    = $o->get_meta( '_wc_shipment_tracking_items' );
		$last     = is_array( $track ) && $track ? end( $track ) : null;
		$shipment = null;
		if ( is_array( $last ) ) {
			$shipment = array(
				'carrier'        => $last['tracking_provider'] ?? null,
				'trackingNumber' => $last['tracking_number'] ?? null,
				'trackingUrl'    => $last['custom_tracking_link'] ?? null,
				'status'         => null,
			);
		}
		return self::payload_from_array(
			array(
				'id'            => $o->get_id(),
				'number'        => $o->get_order_number(),
				'status'        => $o->get_status(),
				'total'         => $o->get_total(),
				'currency'      => $o->get_currency(),
				'date_created'  => $o->get_date_created() ? $o->get_date_created()->date( DATE_ATOM ) : null,
				'date_modified' => $o->get_date_modified() ? $o->get_date_modified()->date( DATE_ATOM ) : null,
				'email'         => $o->get_billing_email(),
				'phone'         => $o->get_billing_phone(),
				'items'         => $items,
				'shipment'      => $shipment,
			)
		);
	}

	/**
	 * Arka plan işi: siparişi okur, imzalar, gönderir; gerekirse yeniden planlar.
	 * Hata sipariş akışını bozmaz, WooCommerce günlüğüne iz bırakır (sır yazılmaz).
	 *
	 * @param int|string  $order_id Sipariş.
	 * @param int|string  $attempt  Deneme sırası.
	 * @param string|null $target   İşin planlandığı andaki aktarım hedefi.
	 * @param int|string  $requeued Boşaltmanın yeniden itme sırası (0: sipariş değişikliği).
	 * @return void
	 */
	public static function run_push( $order_id, $attempt = 0, $target = null, $requeued = 0 ) {
		$order_id = (int) $order_id;
		$attempt  = (int) $attempt;
		$requeued = (int) $requeued;
		// İstek içi önbellek atlanır: başka istekte yapılan eşleştirme burada görünmeli.
		$url    = Cobidesk_Recovery::fresh_option( 'cobidesk_ingest_url' );
		$secret = Cobidesk_Recovery::fresh_option( 'cobidesk_ingest_secret' );
		// Hedef en son okunur: eşleştirme yeni hedefi adres ve sırdan önce yazar, yeni adres ya da sır
		// okunduysa hedef de yenidir ve eski hesabın işi burada döner.
		if ( ! hash_equals( Cobidesk_Recovery::fresh_option( Cobidesk_Recovery::TARGET_OPTION ), (string) $target ) || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$target = (string) $target;
		// Koşan iş zincirini canlı gösterir (WP-Cron koşan işi takvimden düşürür).
		Cobidesk_Recovery::touch_job( $order_id, $attempt, $requeued );
		// Blok ödeme sayfasının taslak siparişi ve çöp iletilmez; bekleme kaydı da kalmaz.
		if ( in_array( $order->get_status(), self::SKIPPED_STATUSES, true ) ) {
			Cobidesk_Recovery::discard( $order_id, $target );
			return;
		}
		// Aktarım kapalıyken (bağlantı kesildi) koşan iş siparişi iz bırakmadan düşürmez.
		if ( '' === $url || '' === $secret ) {
			Cobidesk_Recovery::hold( $order_id, $target );
			return;
		}
		$body = self::encode_body( self::from_order( $order ), $order_id );
		if ( null === $body ) {
			Cobidesk_Recovery::discard( $order_id, $target );
			return;
		}
		// Hedef bilinmiyorsa (bağlantı kimliği vermeyen sunucu) hesap değişimi hedeften anlaşılamaz:
		// adres ya da sır ilk okumadan beri değiştiyse gönderilmez.
		if ( '' === $target && ( Cobidesk_Recovery::fresh_option( 'cobidesk_ingest_url' ) !== $url || Cobidesk_Recovery::fresh_option( 'cobidesk_ingest_secret' ) !== $secret ) ) {
			self::log( sprintf( 'Cobidesk order push skipped: the Cobidesk connection changed while order %d was being prepared.', $order_id ) );
			return;
		}
		$ts  = time();
		$res = Cobidesk_Client::post_json(
			$url,
			array(),
			array(
				'X-Cobidesk-Timestamp' => (string) $ts,
				'X-Cobidesk-Signature' => self::sign( $body, $ts, $secret ),
			),
			$body,
			10
		);
		// Cobidesk kesik ya da tanımadığı yola da 200 döner; gövdedeki accepted false bunu söyler.
		// Alan yoksa (eski sunucu) 2xx başarı sayılır. Kesik bağlantıya yeniden deneme işe yaramaz,
		// sipariş doğrudan bekleyen listeye girer.
		// retry false kalıcı ret demek (ör. paket sipariş aktarımını içermiyor): bekleyene alınmaz.
		if ( $res['ok'] && false === ( $res['body']['accepted'] ?? null ) && false === ( $res['body']['retry'] ?? null ) ) {
			$res['error'] = 'Cobidesk refused this order permanently (for example, the plan does not include order sync).';
			Cobidesk_Recovery::discard( $order_id, $target );
			self::log_failure( $order_id, $attempt, $res, $ts, 'Will not retry.' );
			return;
		}
		if ( $res['ok'] && false === ( $res['body']['accepted'] ?? null ) ) {
			$res['error'] = 'The Cobidesk connection is disconnected.';
			self::log_failure( $order_id, $attempt, $res, $ts, self::outcome( Cobidesk_Recovery::failed( $order_id, $target, $requeued ) ) );
			return;
		}
		if ( $res['ok'] ) {
			Cobidesk_Recovery::succeeded( $order_id, $target );
			return;
		}
		$delay = self::retry_delay( $attempt, $res['status'], $res['retry_after'] );
		if ( null !== $delay && ! hash_equals( Cobidesk_Recovery::fresh_option( Cobidesk_Recovery::TARGET_OPTION ), $target ) ) {
			$outcome = self::outcome( array( 'stale', 0 ) );
		} elseif ( null !== $delay ) {
			self::schedule( $order_id, $attempt + 1, $delay, $target, $requeued );
			$outcome = sprintf( 'Retrying in %d s.', $delay );
		} else {
			$outcome = self::outcome( Cobidesk_Recovery::failed( $order_id, $target, $requeued ) );
		}
		self::log_failure( $order_id, $attempt, $res, $ts, $outcome );
	}

	/**
	 * Deneme zinciri bittikten sonra siparişin ne olduğu, günlük için.
	 *
	 * @param array{0:string, 1:int} $r Cobidesk_Recovery::failed sonucu.
	 * @return string
	 */
	public static function outcome( array $r ) {
		if ( 'stale' === $r[0] ) {
			return 'The site was connected to another Cobidesk account meanwhile; this change is not kept.';
		}
		if ( 'dropped' === $r[0] ) {
			return sprintf( 'Dropped after %d re-pushes; this change will not be sent.', $r[1] );
		}
		return sprintf( 'Kept for re-push (re-pushed %d of %d times so far).', $r[1], Cobidesk_Recovery::MAX_REQUEUE );
	}

	/**
	 * Hata sebebi. 401'de yanıtın Date başlığı gönderim damgasından toleranstan fazla sapıyorsa
	 * sebep imza değil sitenin saatidir; gelen uç ikisini de gövdesiz 401 ile reddeder.
	 *
	 * @param array $res İstemci sonucu.
	 * @param int   $ts  Gönderilen damga.
	 * @return string
	 */
	public static function reason( array $res, $ts ) {
		$server = $res['server_time'] ?? null;
		if ( 401 === (int) $res['status'] && is_int( $server ) && abs( $server - $ts ) > self::CLOCK_TOLERANCE ) {
			return sprintf( 'Timestamp rejected: this site\'s clock differs from Cobidesk by %d s, check the server time.', $ts - $server );
		}
		return self::sentence( (string) $res['error'] );
	}

	/**
	 * Başarısız iletimi günlüğe yazar.
	 *
	 * @param int    $order_id Sipariş.
	 * @param int    $attempt  Deneme sırası.
	 * @param array  $res      İstemci sonucu.
	 * @param int    $ts       Gönderilen damga.
	 * @param string $outcome  Sonra ne olacağı.
	 * @return void
	 */
	private static function log_failure( $order_id, $attempt, array $res, $ts, $outcome ) {
		self::log(
			sprintf(
				'Cobidesk order push failed (order %d, attempt %d, status %d): %s %s',
				$order_id,
				$attempt + 1,
				(int) $res['status'],
				self::reason( $res, $ts ),
				$outcome
			)
		);
	}

	/**
	 * Metni tek noktayla biten cümleye çevirir: sondaki noktalama ve boşluk ne olursa olsun atılır.
	 *
	 * @param string $s Metin.
	 * @return string
	 */
	public static function sentence( $s ) {
		$s = (string) preg_replace( '/[\s.,;:!?\x{2026}]+$/u', '', trim( $s ) );
		return ( '' === $s ? 'Unknown error' : $s ) . '.';
	}
}
