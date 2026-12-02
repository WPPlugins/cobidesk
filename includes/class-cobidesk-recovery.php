<?php
/**
 * Cobidesk'e ulaşamayan sipariş iletimlerinin yeniden itilmesi.
 *
 * @package Cobidesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Denemesi biten başarısız iletim (imza hatası, tükenen ağ denemeleri, kesik bağlantı) bekleyen
 * sayılır. Bekleme durumu siparişin kendi meta'sında durur: her iş yalnız kendi siparişinin kaydını
 * yazar, iki eşzamanlı iş ortak bir listeyi okuyup birbirinin güncellemesini ezemez.
 *
 * Bekleyenler üç yoldan kuyruğa alınır: başarılı eşleştirme, başka bir siparişin başarılı
 * iletiminden sonra tek seferlik kısa gecikmeli iş ve bekleyen varken saatlik iş (aktarım kapalıyken
 * zamanlama yok). Aynı hesaba yeniden bağlanınca bağlantının koptuğu süre içinde değişen siparişler
 * de bekleyene alınır. Hedef hesap değişirse bekleyen kayıtlar ve planlanmış iletim işleri, yeni
 * adres ve sır yazılmadan önce silinir; işler hedefi argüman olarak taşır, başka hedefin işi
 * göndermeden döner. Bir hesabın siparişleri diğerine gitmez. Cobidesk siparişi dış kimliğiyle
 * upsert eder, yeniden itme çift kayıt açmaz.
 */
final class Cobidesk_Recovery {

	const DRAIN_HOOK          = 'cobidesk_drain_pending';
	const SOON_HOOK           = 'cobidesk_drain_soon';
	const PENDING_META        = '_cobidesk_push_pending';
	const LEGACY_OPTION       = 'cobidesk_push_pending';
	const TARGET_OPTION       = 'cobidesk_ingest_target';
	const LAST_OK_OPTION      = 'cobidesk_push_last_ok';
	const DISCONNECTED_OPTION = 'cobidesk_disconnected_at';
	const PENDING_MAX_AGE     = 2592000;
	const PENDING_MAX         = 200;
	const DRAIN_BATCH         = 25;
	const MAX_REQUEUE         = 3;
	// Başarılı iletimden sonra bekleyenlerin kuyruğa alınması bu kadar sonra, tek seferlik (saniye).
	const SOON_DELAY = 60;
	// Açık deneme zinciri (queued_at dolu) yalnız failed/succeeded/discard/hold ile kapanır; bu kadar
	// süredir kapanmamış zincir yetim sayılır (iş kaybolmuş) ve kayıt yeniden değerlendirilir (saniye).
	const ORPHAN_AFTER = 604800;
	// Açık zincirin planlı ya da koşan işi yoksa ve son iş hareketi bundan eskiyse zincir yetim sayılır
	// (saniye). Koşan WP-Cron işi takvimden düşmüş olur; iş başında yazılan job_at onu korur.
	const ORPHAN_GRACE = 900;
	// Bir sorguda okunan bekleyen sipariş sayısı; üst sınırın üstündeki fazlalık da budanabilsin diye.
	const SCAN_LIMIT = 500;

	/**
	 * Bağlantı kesilince korunan, eklenti silinince silinen seçenekler.
	 */
	const OPTIONS = array(
		self::LEGACY_OPTION,
		self::TARGET_OPTION,
		self::LAST_OK_OPTION,
		self::DISCONNECTED_OPTION,
	);

	/**
	 * Kancaları bağlar.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::DRAIN_HOOK, array( self::class, 'drain' ) );
		add_action( self::SOON_HOOK, array( self::class, 'drain' ) );
	}

	/**
	 * Geçerli aktarım hedefi (eşleştirmenin bildirdiği bağlantı kimliği; bilinmiyorsa boş).
	 *
	 * @return string
	 */
	public static function target() {
		return (string) get_option( self::TARGET_OPTION, '' );
	}

	/**
	 * Seçeneği istek içi önbelleği atlayarak okur. Uzun süren bir işin ortasında başka bir istekte
	 * yapılan eşleştirme bu istekte görünsün diye: seçeneğin kendi önbellek anahtarı, "yok" listesi ve
	 * (autoload açıksa) toplu önbellekteki kopyası atılır, değer veritabanından gelir.
	 *
	 * @param string $name    Seçenek.
	 * @param string $fallback Yoksa.
	 * @return string
	 */
	public static function fresh_option( $name, $fallback = '' ) {
		wp_cache_delete( $name, 'options' );
		foreach ( array( 'notoptions', 'alloptions' ) as $key ) {
			$list = wp_cache_get( $key, 'options' );
			if ( is_array( $list ) && array_key_exists( $name, $list ) ) {
				unset( $list[ $name ] );
				wp_cache_set( $key, $list, 'options' );
			}
		}
		return (string) get_option( $name, $fallback );
	}

	/**
	 * Sipariş aktarımı açık mı (adres ve sır eşleştirmeden gelmiş).
	 *
	 * @return bool
	 */
	private static function active() {
		return '' !== (string) get_option( 'cobidesk_ingest_url', '' ) && '' !== (string) get_option( 'cobidesk_ingest_secret', '' );
	}

	/**
	 * Bekleme meta'sı taşıyan siparişlerin kimlikleri (çöp dışı).
	 *
	 * @param int  $limit    En çok.
	 * @param bool $paginate Yalnız toplamı döndür.
	 * @return int[]|int
	 */
	private static function pending_ids( $limit = self::SCAN_LIMIT, $paginate = false ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return $paginate ? 0 : array();
		}
		$args = array(
			'type'       => 'shop_order',
			'limit'      => $limit,
			'return'     => 'ids',
			'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Yalnız bekleyen siparişler, sınırlı.
				array(
					'key'     => self::PENDING_META,
					'compare' => 'EXISTS',
				),
			),
		);
		if ( $paginate ) {
			$args['paginate'] = true;
			$r                = wc_get_orders( $args );
			return is_object( $r ) && isset( $r->total ) ? (int) $r->total : 0;
		}
		$ids = wc_get_orders( $args );
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Siparişin bekleme kaydı: array( ilk başarısızlık zamanı, yeniden itme sayısı, son kuyruğa
	 * alınma zamanı ya da 0, kaydın yazıldığı aktarım hedefi ) ya da null.
	 *
	 * @param WC_Order $order Sipariş.
	 * @return array{0:int, 1:int, 2:int, 3:string}|null
	 */
	private static function entry( $order ) {
		$m = $order->get_meta( self::PENDING_META );
		if ( ! is_array( $m ) || ! isset( $m['first_failed_at'], $m['attempts'] ) ) {
			return null;
		}
		$job = isset( $m['job'] ) && is_array( $m['job'] ) ? array( (int) ( $m['job'][0] ?? 0 ), (int) ( $m['job'][1] ?? 0 ) ) : null;
		return array( (int) $m['first_failed_at'], (int) $m['attempts'], (int) ( $m['queued_at'] ?? 0 ), (string) ( $m['target'] ?? '' ), $job, (int) ( $m['job_at'] ?? 0 ) );
	}

	/**
	 * Siparişin geçerli hedefe ait bekleme kaydı; başka hedefin (önceki hesabın) kaydı yok sayılır.
	 *
	 * @param WC_Order $order Sipariş.
	 * @return array{0:int, 1:int, 2:int, 3:string}|null
	 */
	private static function own_entry( $order ) {
		$e = self::entry( $order );
		return null !== $e && hash_equals( self::target(), $e[3] ) ? $e : null;
	}

	/**
	 * Bekleme kaydını yazar (yalnız bu siparişin meta'sı).
	 *
	 * @param WC_Order $order     Sipariş.
	 * @param int      $first     İlk başarısızlık zamanı.
	 * @param int      $attempts  Yeniden itme sayısı.
	 * @param int      $queued_at Son kuyruğa alınma zamanı; zincir bittiyse 0.
	 * @param string   $target    Kaydın ait olduğu aktarım hedefi.
	 * @return void
	 */
	private static function put( $order, $first, $attempts, $queued_at, $target ) {
		$m = $order->get_meta( self::PENDING_META );
		$m = is_array( $m ) ? $m : array();
		$order->update_meta_data(
			self::PENDING_META,
			array_merge(
				$m,
				array(
					'first_failed_at' => (int) $first,
					'attempts'        => (int) $attempts,
					'queued_at'       => (int) $queued_at,
					'target'          => (string) $target,
				)
			)
		);
		$order->save_meta_data();
	}

	/**
	 * Açık zincirin son işini kayda yazar: planlanan ya da koşmaya başlayan işin deneme sırası ve
	 * yeniden itme sırası, ve zamanı. Yalnız bu hedefe ait bekleme kaydı olan siparişte.
	 *
	 * @param int $order_id Sipariş.
	 * @param int $attempt  Deneme sırası.
	 * @param int $requeued Yeniden itme sırası.
	 * @return void
	 */
	public static function touch_job( $order_id, $attempt, $requeued ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || null === self::own_entry( $order ) ) {
			return;
		}
		$m           = $order->get_meta( self::PENDING_META );
		$m['job']    = array( (int) $attempt, (int) $requeued );
		$m['job_at'] = time();
		$order->update_meta_data( self::PENDING_META, $m );
		$order->save_meta_data();
	}

	/**
	 * Açık zincir yetim mi: son iş hareketinden ORPHAN_GRACE geçmiş ve planlı ya da koşan işi yok.
	 *
	 * @param int   $id  Sipariş.
	 * @param array $e   entry() sonucu.
	 * @param int   $now Şimdi.
	 * @return bool
	 */
	private static function orphaned( $id, array $e, $now ) {
		if ( $now - max( $e[2], $e[5] ) < self::ORPHAN_GRACE ) {
			return false;
		}
		$jobs = null !== $e[4] ? array( $e[4] ) : array( array( 0, $e[1] ), array( 0, 0 ) );
		foreach ( $jobs as $j ) {
			if ( Cobidesk_Woo::job_exists( $id, $j[0], $e[3], $j[1] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Bekleme kaydını siler.
	 *
	 * @param WC_Order $order Sipariş.
	 * @return void
	 */
	private static function clear( $order ) {
		$order->delete_meta_data( self::PENDING_META );
		$order->save_meta_data();
	}

	/**
	 * Bekleyen siparişler: kimlik => array( ilk başarısızlık zamanı, yeniden itme sayısı, son kuyruğa
	 * alınma zamanı ). Süresi dolan kayıtları drain siler.
	 *
	 * @return array<int, array{0:int, 1:int, 2:int}>
	 */
	public static function pending() {
		$out = array();
		foreach ( self::pending_ids() as $id ) {
			$order = wc_get_order( $id );
			$e     = $order instanceof WC_Order ? self::entry( $order ) : null;
			if ( null !== $e ) {
				$out[ $id ] = $e;
			}
		}
		return $out;
	}

	/**
	 * Saatlik boşaltma işini planlar (yoksa).
	 *
	 * @return void
	 */
	public static function ensure_schedule() {
		if ( ! wp_next_scheduled( self::DRAIN_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::DRAIN_HOOK );
		}
	}

	/**
	 * Boşaltma zamanlamalarını (saatlik ve tek seferlik) kaldırır.
	 *
	 * @return void
	 */
	private static function unschedule() {
		wp_unschedule_hook( self::DRAIN_HOOK );
		wp_unschedule_hook( self::SOON_HOOK );
	}

	/**
	 * Eklenti etkinleşince: aktarım açık ve bekleyen varsa saatlik iş yeniden planlanır.
	 *
	 * @return void
	 */
	public static function activate() {
		delete_option( self::LEGACY_OPTION );
		if ( self::active() && self::pending_ids( 1 ) ) {
			self::ensure_schedule();
		}
	}

	/**
	 * Eklenti devre dışı kalınca boşaltma işleri kaldırılır; bekleyenler korunur.
	 *
	 * @return void
	 */
	public static function deactivate() {
		self::unschedule();
	}

	/**
	 * İşin hedefi hala geçerli hedef mi. İş koşarken site başka hesaba bağlandıysa sonucu hiçbir
	 * kayda yazılmaz.
	 *
	 * @param string $job_target İşin taşıdığı hedef.
	 * @return bool
	 */
	private static function current( $job_target ) {
		return hash_equals( self::fresh_option( self::TARGET_OPTION ), (string) $job_target );
	}

	/**
	 * Kaydın deneme zinciri açık mı (kuyruğa alınmış, henüz kapanmamış ve yetim değil). Açık zincirin
	 * kaydı silinmez ve ikinci zincir açılmaz; bırakma kararını zincir bitince failed() verir.
	 *
	 * @param int $queued_at Kuyruğa alınma zamanı.
	 * @param int $now       Şimdi.
	 * @return bool
	 */
	private static function running( $queued_at, $now ) {
		return $queued_at > 0 && $now - $queued_at < self::ORPHAN_AFTER;
	}

	/**
	 * Deneme zinciri başarısız bitti. İlk başarısızlık zamanı ve sayaç korunur, zincir kapanır;
	 * MAX_REQUEUE kez yeniden itilip yine ulaşmayan siparişin kaydı silinir.
	 *
	 * @param int    $order_id   Sipariş.
	 * @param string $job_target İşin taşıdığı hedef.
	 * @param int    $requeued   İşi açan boşaltmanın yeniden itme sırası (0: sipariş değişikliği).
	 * @return array{0:string, 1:int} 'kept', 'dropped' ya da 'stale' (hedef değişti, yazılmadı) ve
	 *                                o ana kadarki yeniden itme sayısı.
	 */
	public static function failed( $order_id, $job_target, $requeued = 0 ) {
		if ( ! self::current( $job_target ) ) {
			return array( 'stale', 0 );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return array( 'dropped', 0 );
		}
		$e = self::own_entry( $order );
		// Yeniden itme işiydi ama kayıt artık yok (başka bir zincir kapattı): sayaç sıfırdan başlamaz.
		if ( null === $e && $requeued > 0 ) {
			return array( 'dropped', (int) $requeued );
		}
		$tries = null === $e ? 0 : $e[1];
		if ( $tries >= self::MAX_REQUEUE ) {
			self::clear( $order );
			return array( 'dropped', $tries );
		}
		self::put( $order, null === $e ? time() : $e[0], $tries, 0, $job_target );
		self::ensure_schedule();
		self::prune();
		return array( 'kept', $tries );
	}

	/**
	 * Aktarım kapalıyken koşan iş: sipariş zamanlama kurulmadan bekleyen işaretlenir (zincir kapanır).
	 * Aynı hesaba dönülünce kuyruğa alınır.
	 *
	 * @param int    $order_id   Sipariş.
	 * @param string $job_target İşin taşıdığı hedef.
	 * @return void
	 */
	public static function hold( $order_id, $job_target ) {
		if ( ! self::current( $job_target ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$e = self::own_entry( $order );
		self::put( $order, null === $e ? time() : $e[0], null === $e ? 0 : $e[1], 0, $job_target );
		self::prune();
	}

	/**
	 * Bekleyen bir sipariş için sipariş değişikliğinden yeni iletim zinciri açıldı: kayıt zinciri açık
	 * işaretlenir ki boşaltma aynı siparişe ikinci zincir açmasın.
	 *
	 * @param int $order_id Sipariş.
	 * @return void
	 */
	public static function chain_started( $order_id ) {
		$order = wc_get_order( $order_id );
		$e     = $order instanceof WC_Order ? self::own_entry( $order ) : null;
		if ( null !== $e && ! self::running( $e[2], time() ) ) {
			self::put( $order, $e[0], $e[1], time(), $e[3] );
		}
	}

	/**
	 * İletilmeyecek sipariş (taslak/çöp durumu, JSON'a çevrilemeyen yük): kaydı silinir.
	 *
	 * @param int    $order_id   Sipariş.
	 * @param string $job_target İşin taşıdığı hedef.
	 * @return void
	 */
	public static function discard( $order_id, $job_target ) {
		if ( ! self::current( $job_target ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order && null !== self::own_entry( $order ) ) {
			self::clear( $order );
		}
	}

	/**
	 * Başarılı iletim: yalnız bu siparişin kaydı silinir ve son başarı zamanı yazılır. Başka bekleyen
	 * varsa kuyruğa alma tek seferlik, SOON_DELAY sonra koşan bir işe bırakılır: art arda başarılar
	 * tek boşaltmaya iner, parti sınırı korunur.
	 *
	 * @param int    $order_id   Sipariş.
	 * @param string $job_target İşin taşıdığı hedef.
	 * @return void
	 */
	public static function succeeded( $order_id, $job_target ) {
		if ( ! self::current( $job_target ) ) {
			return;
		}
		update_option( self::LAST_OK_OPTION, time(), false );
		self::discard( $order_id, $job_target );
		if ( self::pending_ids( 1 ) && ! wp_next_scheduled( self::SOON_HOOK ) ) {
			wp_schedule_single_event( time() + self::SOON_DELAY, self::SOON_HOOK );
		}
	}

	/**
	 * Üst sınırı aşan en eski kayıtları siler. Toplam sınırın altındaysa yalnız bir sayım sorgusu.
	 *
	 * @return void
	 */
	private static function prune() {
		if ( self::pending_ids( 1, true ) <= self::PENDING_MAX ) {
			return;
		}
		self::trim( self::live( false ) );
	}

	/**
	 * Toplam PENDING_MAX'ı aşıyorsa zinciri sürmeyen en eski kayıtları siler, kalanları döndürür.
	 *
	 * @param array $live live() sonucu (en eskiden yeniye).
	 * @return array
	 */
	private static function trim( array $live ) {
		$now  = time();
		$over = count( $live ) - self::PENDING_MAX;
		foreach ( $live as $i => $e ) {
			if ( $over <= 0 ) {
				break;
			}
			if ( ! self::running( $e[4], $now ) ) {
				self::clear( $e[3] );
				unset( $live[ $i ] );
				--$over;
			}
		}
		return array_values( $live );
	}

	/**
	 * Geçerli kayıtlar en eskiden yeniye: array( ilk zaman, kimlik, sayaç, sipariş, kuyruk zamanı ).
	 * Zinciri sürmeyen kayıtlardan süresi dolan ve MAX_REQUEUE'ya ulaşanlar silinir.
	 *
	 * @param bool $expire Süresi dolanları ve tükenenleri sil.
	 * @return array
	 */
	private static function live( $expire = true ) {
		$now  = time();
		$live = array();
		foreach ( self::pending_ids() as $id ) {
			$order = wc_get_order( $id );
			$e     = $order instanceof WC_Order ? self::entry( $order ) : null;
			if ( null === $e ) {
				continue;
			}
			// Önceki hesabın kaydı (ör. kalıcı önbellekten geri gelmiş) itilmez, silinir.
			if ( ! hash_equals( self::target(), $e[3] ) ) {
				self::clear( $order );
				continue;
			}
			if ( $expire && ! self::running( $e[2], $now ) && ( $now - $e[0] > self::PENDING_MAX_AGE || $e[1] >= self::MAX_REQUEUE ) ) {
				self::clear( $order );
				continue;
			}
			$live[] = array( $e[0], $id, $e[1], $order, $e[2], $e );
		}
		usort(
			$live,
			static function ( $a, $b ) {
				return array( $a[0], $a[1] ) <=> array( $b[0], $b[1] );
			}
		);
		return $live;
	}

	/**
	 * Bekleyenleri yeniden kuyruğa alır: en eskiden başlayarak en çok DRAIN_BATCH tanesi. Deneme
	 * zinciri açık sipariş atlanır. Süresi dolan, üst sınırı
	 * aşan en eski ve MAX_REQUEUE'ya ulaşan kayıtlar silinir. Aktarım kapalıysa hiçbir şey yapılmaz ve
	 * zamanlama kaldırılır; bekleyen kalmazsa da kaldırılır.
	 *
	 * @return int Kuyruğa alınan sipariş sayısı.
	 */
	public static function drain() {
		if ( ! self::active() ) {
			self::unschedule();
			return 0;
		}
		$now  = time();
		$live = self::trim( self::live() );
		$n    = 0;
		foreach ( $live as $e ) {
			if ( $n >= self::DRAIN_BATCH ) {
				break;
			}
			if ( self::running( $e[4], $now ) ) {
				if ( ! self::orphaned( $e[1], $e[5], $now ) ) {
					continue;
				}
				// İşi kaybolmuş zincir kapanır; sayaç korunur, normal yeniden itme yoluna girer.
				self::put( $e[3], $e[0], $e[2], 0, $e[5][3] );
				if ( $e[2] >= self::MAX_REQUEUE ) {
					self::clear( $e[3] );
					continue;
				}
			}
			if ( Cobidesk_Woo::enqueue( $e[1], $e[2] + 1 ) ) {
				self::put( $e[3], $e[0], $e[2] + 1, $now, self::target() );
				++$n;
			}
		}
		if ( $live ) {
			self::ensure_schedule();
		} else {
			self::unschedule();
		}
		return $n;
	}

	/**
	 * Bağlantı kesildi: kesilme anı yazılır, bekleyenler korunur (aynı hesaba dönülürse kullanılır).
	 *
	 * @return void
	 */
	public static function disconnected() {
		update_option( self::DISCONNECTED_OPTION, time(), false );
	}

	/**
	 * Eşleştirme yanıtı yazılmadan ÖNCE. Aktarım kapalıysa (hedef null) durum korunur. Hedef kimliği
	 * yoksa, ilk eşleştirmeyse ya da hedef değiştiyse bekleyen kayıtlar, planlanmış iletim işleri ve
	 * işaretler silinir; yeni hedef, adres ve sırdan önce yazılır. Yeni adres ve sır henüz yazılmadığı
	 * için eski hedefin bir işi bu arada yeni hesaba gidemez.
	 *
	 * @param string|null $target Cobidesk'in bildirdiği aktarım bağlantısı kimliği; aktarım kapalıysa null.
	 * @return bool Aynı hedefe dönüş mü.
	 */
	public static function before_pairing( $target ) {
		delete_option( self::LEGACY_OPTION );
		if ( null === $target ) {
			return false;
		}
		$prev = self::target();
		if ( '' !== $prev && hash_equals( $prev, $target ) ) {
			return true;
		}
		self::reset();
		if ( '' !== $target ) {
			update_option( self::TARGET_OPTION, $target, false );
		}
		return false;
	}

	/**
	 * Eşleştirme yanıtı yazıldıktan sonra. Aktarım kapalıysa boşaltma zamanlaması kaldırılır. Aynı
	 * hedefe dönülünce son başarılı iletimden (yoksa kesilme anından) bu yana değişen siparişler
	 * bekleyene alınır ve kuyruğa alma başlar.
	 *
	 * @param string|null $target Hedef; aktarım kapalıysa null.
	 * @param bool        $same   before_pairing sonucu.
	 * @return int Kuyruğa alınan sipariş sayısı.
	 */
	public static function after_pairing( $target, $same ) {
		if ( null === $target ) {
			self::unschedule();
			return 0;
		}
		if ( ! $same ) {
			return 0;
		}
		self::backfill();
		return self::drain();
	}

	/**
	 * Bağlantının kesik ya da bozuk olduğu süre içinde değişen siparişleri bekleyene alır. İletilmeyen
	 * durumlar (taslak, çöp) alınmaz.
	 *
	 * @return int Bekleyene eklenen sipariş sayısı.
	 */
	public static function backfill() {
		$since = (int) get_option( self::LAST_OK_OPTION, 0 );
		if ( $since <= 0 ) {
			$since = (int) get_option( self::DISCONNECTED_OPTION, 0 );
		}
		if ( $since <= 0 || ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		$ids   = wc_get_orders(
			array(
				'type'          => 'shop_order',
				'date_modified' => '>' . max( $since, time() - self::PENDING_MAX_AGE ),
				'limit'         => self::PENDING_MAX,
				'orderby'       => 'modified',
				'order'         => 'DESC',
				'return'        => 'ids',
			)
		);
		$now   = time();
		$added = 0;
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$order = wc_get_order( (int) $id );
			if ( $order instanceof WC_Order && null === self::own_entry( $order ) && ! in_array( $order->get_status(), Cobidesk_Woo::SKIPPED_STATUSES, true ) ) {
				self::put( $order, $now, 0, 0, self::target() );
				++$added;
			}
		}
		delete_option( self::DISCONNECTED_OPTION );
		return $added;
	}

	/**
	 * Bekleyen kayıtlar (çöpteki siparişler ve tarama sınırının üstü dahil), planlanmış iletim ve
	 * boşaltma işleri, hedef ve işaretler silinir.
	 *
	 * @return void
	 */
	public static function reset() {
		// Görünen siparişler nesne üzerinden (önbellek tutarlı kalsın), kalanlar anahtarla toplu.
		foreach ( self::pending_ids() as $id ) {
			$order = wc_get_order( $id );
			if ( $order instanceof WC_Order ) {
				self::clear( $order );
			}
		}
		self::delete_all_meta();
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Cobidesk_Woo::HOOK, null, Cobidesk_Woo::GROUP );
		}
		wp_unschedule_hook( Cobidesk_Woo::HOOK );
		foreach ( self::OPTIONS as $o ) {
			delete_option( $o );
		}
		self::unschedule();
	}

	/**
	 * Bekleme meta'sını bütün siparişlerden anahtarla siler: yazı tabanlı depo (postmeta) ve HPOS
	 * tablosu, durumdan bağımsız.
	 *
	 * @return void
	 */
	private static function delete_all_meta() {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			delete_post_meta_by_key( self::PENDING_META );
			return;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Hesap değişiminde toplu silme; önbellek aşağıda sipariş başına temizlenir.
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", self::PENDING_META ) );
		$table = $wpdb->prefix . 'wc_orders_meta';
		$hpos  = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $hpos ) {
			$ids = array_merge( $ids, $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT order_id FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key = %s", self::PENDING_META ) ) );
		}
		delete_post_meta_by_key( self::PENDING_META );
		if ( $hpos ) {
			$wpdb->delete( $table, array( 'meta_key' => self::PENDING_META ) );
		}
		// phpcs:enable
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			self::forget_cached_order( $id );
		}
	}

	/**
	 * Siparişin önbellekteki kopyalarını atar: yazı önbelleği (postmeta dahil) ve HPOS sipariş önbelleği.
	 *
	 * @param int $id Sipariş.
	 * @return void
	 */
	private static function forget_cached_order( $id ) {
		clean_post_cache( $id );
		wp_cache_delete( $id, 'post_meta' );
		$cache = '\Automattic\WooCommerce\Caches\OrderCache';
		if ( function_exists( 'wc_get_container' ) && class_exists( $cache ) ) {
			wc_get_container()->get( $cache )->remove( $id );
		}
	}
}
