<?php
/**
 * Static cache for fully translated target-language pages.
 *
 * 只缓存匿名访客的公开 GET 页面，并且只在页面没有待处理翻译时写入。任何译文、内容或
 * 设置变化都会更换全局版本令牌，使全部缓存整体失效。版本令牌在渲染开始前读取、随写入
 * 一起保存，渲染期间发生的变化因此不会被当成新版本写入。
 *
 * @package Lingora
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Lingora_Page_Cache {
	public const VERSION_KEY = 'lingora_cache_version';
	public const CLEANUP_HOOK = 'lingora_page_cache_cleanup';

	/** 10 小时：匿名访客页面里的 nonce 至少 12 小时有效，缓存一定先于 nonce 过期。 */
	public const TTL = 36000;
	private const MAX_BYTES = 2097152;

	/** 爬虫会遍历全部语言 URL，行数上限防止缓存表无限增长。 */
	private const MAX_ROWS = 2000;

	/** 变化后会影响前台输出的站点选项。 */
	private const OPTIONS = array(
		'blogname', 'blogdescription', 'permalink_structure', 'category_base', 'tag_base',
		'show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'date_format',
		'time_format', 'start_of_week', 'WPLANG', 'site_icon', 'sticky_posts', 'sidebars_widgets',
		Lingora_Options::SETTINGS_KEY, Lingora_Options::LANGUAGES_KEY,
	);

	private Lingora_Languages $languages;
	private Lingora_Options $options;
	private Lingora_Rewrite $rewrite;
	private Lingora_Detect $detect;
	private string $key = '';
	private string $version = '';

	public function __construct( Lingora_Languages $languages, Lingora_Options $options, Lingora_Rewrite $rewrite, Lingora_Detect $detect ) {
		$this->languages = $languages;
		$this->options   = $options;
		$this->rewrite   = $rewrite;
		$this->detect    = $detect;
	}

	public function register(): void {
		add_action( 'transition_post_status', array( $this, 'post_transition' ), 10, 3 );
		add_action( 'deleted_post', array( $this, 'post_deleted' ), 10, 2 );
		add_action( 'comment_post', array( $this, 'comment_posted' ), 10, 2 );
		add_action( 'updated_option', array( $this, 'option_updated' ), 10, 1 );
		foreach ( array( 'transition_comment_status', 'edit_comment', 'wp_update_nav_menu', 'switch_theme', 'customize_save_after', 'edited_term', 'delete_term', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete' ) as $hook ) {
			add_action( $hook, array( self::class, 'invalidate' ), 10, 0 );
		}
		add_action( self::CLEANUP_HOOK, array( $this, 'cleanup' ) );
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + 600, 'twicedaily', self::CLEANUP_HOOK );
		}
	}

	/** 更换版本令牌。直接写库以绕开 update_option 钩子，在输出缓冲回调里调用也安全。 */
	public static function invalidate(): void {
		global $wpdb;
		$token   = wp_generate_uuid4();
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", $token, self::VERSION_KEY ) );
		wp_cache_delete( self::VERSION_KEY, 'options' );
		if ( ! $updated ) {
			add_option( self::VERSION_KEY, $token, '', false );
		}
	}

	public static function version(): string {
		return (string) get_option( self::VERSION_KEY, '' );
	}

	public function post_transition( string $new_status, string $old_status, $post ): void {
		if ( ! $post instanceof WP_Post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		if ( 'publish' === $new_status || 'publish' === $old_status ) {
			self::invalidate();
		}
	}

	public function post_deleted( int $post_id, $post ): void {
		unset( $post_id );
		if ( $post instanceof WP_Post && 'publish' === $post->post_status ) {
			self::invalidate();
		}
	}

	public function comment_posted( int $comment_id, $approved ): void {
		unset( $comment_id );
		if ( 1 === (int) $approved ) {
			self::invalidate();
		}
	}

	public function option_updated( string $option ): void {
		if ( in_array( $option, self::OPTIONS, true ) || str_starts_with( $option, 'widget_' ) || str_starts_with( $option, 'theme_mods_' ) ) {
			self::invalidate();
		}
	}

	/**
	 * 在开始输出缓冲前调用：判断本请求能否使用缓存，并返回命中的页面。
	 * 未命中时记下缓存键和版本令牌，留给渲染结束后的 store()。
	 */
	public function prepare(): ?string {
		$this->key = '';
		if ( ! $this->eligible() ) {
			return null;
		}
		$version = self::version();
		if ( '' === $version ) {
			self::invalidate();
			$version = self::version();
		}
		$this->version = $version;
		$this->key     = $this->cache_key();
		global $wpdb;
		$data = $wpdb->get_var( $wpdb->prepare( 'SELECT html FROM %i WHERE cache_key = %s AND version = %s AND expires_at > %s', Lingora_Db::pages_table(), $this->key, $version, gmdate( 'Y-m-d H:i:s' ) ) );
		return is_string( $data ) ? self::decode( $data ) : null;
	}

	/** 输出命中的页面并结束请求，跳过主题渲染和翻译。 */
	public function emit( string $html ): void {
		$this->detect->remember();
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
			header( 'X-Lingora-Cache: HIT' );
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 这是本插件此前完整输出过的页面，原样回放。
		exit;
	}

	/** 渲染完成后调用；页面带有个性化信号或不是完整 200 响应时不写入。 */
	public function store( string $html ): bool {
		if ( '' === $this->key || ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || strlen( $html ) > self::MAX_BYTES ) {
			return false;
		}
		$code = http_response_code();
		if ( ( false !== $code && 200 !== $code ) || $this->response_sets_cookie() || ! $this->has_room() ) {
			return false;
		}
		global $wpdb;
		$table  = Lingora_Db::pages_table();
		$now    = time();
		$result = $wpdb->query( $wpdb->prepare(
			"INSERT INTO {$table} (cache_key, language, version, html, created_at, expires_at) VALUES (%s, %s, %s, %s, %s, %s)
			ON DUPLICATE KEY UPDATE language = VALUES(language), version = VALUES(version), html = VALUES(html), created_at = VALUES(created_at), expires_at = VALUES(expires_at)",
			$this->key,
			$this->languages->current(),
			$this->version,
			self::encode( $html ),
			gmdate( 'Y-m-d H:i:s', $now ),
			gmdate( 'Y-m-d H:i:s', $now + self::TTL )
		) );
		$this->key = '';
		return false !== $result;
	}

	/**
	 * 页面还有待译文案：告诉页面缓存插件和 CDN 不要固化这个半成品。
	 * WooCommerce 对购物车页使用同样的 DONOTCACHEPAGE + nocache 约定。
	 */
	public function mark_incomplete(): void {
		$this->key = '';
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	/** 定时清理旧版本和过期页面；关闭缓存后清空整张表。 */
	public function cleanup(): void {
		global $wpdb;
		$table = Lingora_Db::pages_table();
		if ( ! $this->options->get( 'page_cache', true ) ) {
			$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from the static prefix helper.
			return;
		}
		$this->delete_stale();
		$edge = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", self::MAX_ROWS ) );
		if ( null !== $edge ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", (int) $edge ) );
		}
	}

	private function eligible(): bool {
		// 已有页面缓存插件（advanced-cache.php）时由它负责静态页，避免同一页面存两份。
		$enabled = (bool) $this->options->get( 'page_cache', true ) && ! ( defined( 'WP_CACHE' ) && WP_CACHE );
		if ( ! apply_filters( 'lingora_page_cache_enabled', $enabled ) ) {
			return false;
		}
		if ( $this->languages->is_default() || ! Lingora_Content::can_collect_request() ) {
			return false;
		}
		// 只缓存不带查询参数的地址；查询模式下允许 lang。
		foreach ( array_keys( $_GET ) as $param ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only cache eligibility check.
			if ( 'lang' !== $param ) {
				return false;
			}
		}
		return ! $this->has_session_cookie();
	}

	/**
	 * 访客带有会话类 Cookie 时，页面可能含个性化内容（页眉购物车数量、加购提示、最近浏览），跳过缓存。
	 *
	 * 登录、评论者和文章密码 Cookie 已在 Lingora_Content::can_collect_request() 中强制排除；
	 * 这里按前缀排除购物车、会话和登录残留 Cookie，与常见页面缓存插件的默认规则一致。
	 * 统计类 Cookie（如 _ga）不在其列，否则回访访客几乎都无法命中缓存。
	 * 多币种、会员等插件可通过 lingora_page_cache_bypass_cookies 追加前缀。
	 */
	private function has_session_cookie(): bool {
		$prefixes = (array) apply_filters( 'lingora_page_cache_bypass_cookies', array( 'wordpress_', 'wp-settings-', 'woocommerce_', 'wp_woocommerce_session_', 'edd_', 'PHPSESSID' ) );
		foreach ( array_keys( $_COOKIE ) as $name ) {
			foreach ( $prefixes as $prefix ) {
				if ( is_string( $prefix ) && '' !== $prefix && str_starts_with( (string) $name, $prefix ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private function cache_key(): string {
		// 部分主题按 wp_is_mobile() 输出不同标记，桌面端与移动端分开缓存。
		$device = wp_is_mobile() ? 'mobile' : 'desktop';
		return md5( $this->languages->current() . '|' . $this->rewrite->current_url() . '|' . $device );
	}

	private function response_sets_cookie(): bool {
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'set-cookie:' ) && ! preg_match( '/^set-cookie:\s*' . preg_quote( Lingora_Detect::COOKIE, '/' ) . '=/i', $header ) ) {
				return true;
			}
		}
		return false;
	}

	private function has_room(): bool {
		global $wpdb;
		$table = Lingora_Db::pages_table();
		$count = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from the static prefix helper.
		if ( $count() < self::MAX_ROWS ) {
			return true;
		}
		$this->delete_stale();
		return $count() < self::MAX_ROWS;
	}

	private function delete_stale(): void {
		global $wpdb;
		$table = Lingora_Db::pages_table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE version <> %s OR expires_at <= %s", self::version(), gmdate( 'Y-m-d H:i:s' ) ) );
	}

	/** 压缩后转十六进制，保证写入的是纯 ASCII 文本，MySQL 与 SQLite 都能安全存取。 */
	private static function encode( string $html ): string {
		if ( function_exists( 'gzcompress' ) ) {
			$packed = gzcompress( $html, 6 );
			if ( is_string( $packed ) ) {
				return 'z:' . bin2hex( $packed );
			}
		}
		return 'r:' . $html;
	}

	private static function decode( string $data ): ?string {
		if ( str_starts_with( $data, 'z:' ) ) {
			$hex    = substr( $data, 2 );
			$packed = function_exists( 'gzuncompress' ) && '' !== $hex && 0 === strlen( $hex ) % 2 && ctype_xdigit( $hex ) ? hex2bin( $hex ) : false;
			$html   = is_string( $packed ) ? gzuncompress( $packed ) : false;
			return is_string( $html ) && '' !== $html ? $html : null;
		}
		return str_starts_with( $data, 'r:' ) && strlen( $data ) > 2 ? substr( $data, 2 ) : null;
	}
}
