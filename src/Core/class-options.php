<?php
/**
 * Settings stored in wp_options.
 *
 * @package Lingora
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Lingora_Options {
	public const SETTINGS_KEY  = 'lingora_settings';
	public const LANGUAGES_KEY = 'lingora_languages';

	/** @var array<string, mixed>|null 上次读取的原始设置，用于判断合并结果能否复用。 */
	private ?array $raw = null;

	/** @var array<string, mixed> */
	private array $merged = array();

	/**
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'url_mode'               => 'directory',
			'hide_default'           => true,
			'auto_translate'         => true,
			// 访客请求内同步调用 AI 会阻塞首屏（最长 10 秒），默认只交给后台队列。
			'translate_on_fly'       => false,
			'on_fly_limit'           => 8,
			'page_cache'             => true,
			'add_hreflang'           => true,
			'detect_browser'         => true,
			'remember_language'      => true,
			'translate_slugs'        => true,
			'translate_gettext'      => true,
			'multilingual_sitemap'   => true,
			'search_translations'    => true,
			'scan_published'         => true,
			'switcher_enabled'       => true,
			'switcher_style'         => 'nav',
			'switcher_position'      => 'top-right',
			'switcher_in_menu'       => true,
			'switcher_show_flag'     => true,
			'switcher_show_code'     => true,
			'switcher_show_name'     => false,
			'exclude_selectors'      => '.notranslate, .lingora-skip, code, pre, kbd',
			'exclude_paths'          => '/wp-admin,/wp-login.php,/feed',
			// 未获站长明确同意前，任何 AI 联网行为都被禁止（见 can_send_ai()）。
			'ai_consent'             => false,
			'ai'                     => array(
				'provider_id'        => 'deepseek',
				'auth_mode'          => 'apiKey',
				'api_key'            => '',
				'project_key'        => '',
				'project_key_header' => 'Authorization',
				'project_key_scheme' => 'bearer',
				'base_url'           => 'https://api.deepseek.com',
				'model'              => '',
			),
		);
	}

	public static function seed(): void {
		if ( false === get_option( self::SETTINGS_KEY, false ) ) {
			add_option( self::SETTINGS_KEY, self::defaults(), '', false );
		}
		if ( false === get_option( self::LANGUAGES_KEY, false ) ) {
			add_option( self::LANGUAGES_KEY, Lingora_Languages::default_set(), '', false );
		}
		self::migrate_ui();
		self::migrate_connection();
		self::migrate_performance();
	}

	/**
	 * 0.0.11 起即时翻译改为默认关闭：旧版本默认开启，站点升级后一次性关闭，
	 * 缺失文案改由后台立即处理。站长之后手动重新开启不会被再次改回。
	 */
	public static function migrate_performance(): void {
		if ( '0.0.11' === get_option( 'lingora_perf_version' ) ) {
			return;
		}
		$settings = get_option( self::SETTINGS_KEY, array() );
		if ( is_array( $settings ) && ! empty( $settings['translate_on_fly'] ) ) {
			$settings['translate_on_fly'] = false;
			update_option( self::SETTINGS_KEY, $settings, false );
		}
		update_option( 'lingora_perf_version', '0.0.11', false );
	}

	/**
	 * Keep stored provider, credentials and model IDs intact; drop unused voice fields.
	 * A saved connection must never be redirected to a different vendor by migration.
	 */
	public static function migrate_connection(): void {
		if ( '0.0.4' === get_option( 'lingora_ai_version' ) ) {
			return;
		}
		$settings = get_option( self::SETTINGS_KEY, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		$ai = isset( $settings['ai'] ) && is_array( $settings['ai'] ) ? $settings['ai'] : array();
		unset( $ai['transcribe_model'], $ai['transcribeModel'] );

		$settings['ai'] = $ai;
		update_option( self::SETTINGS_KEY, $settings, false );
		update_option( 'lingora_ai_version', '0.0.4', false );
	}

	public static function migrate_ui(): void {
		if ( '0.0.1' === get_option( 'lingora_ui_version' ) ) {
			return;
		}
		$settings = get_option( self::SETTINGS_KEY, array() );
		if ( is_array( $settings ) ) {
			$style    = $settings['switcher_style'] ?? 'floating';
			$position = $settings['switcher_position'] ?? 'bottom-right';
			if ( 'floating' === $style && 'bottom-right' === $position ) {
				$settings['switcher_style']     = 'nav';
				$settings['switcher_position']  = 'top-right';
				$settings['switcher_show_name'] = false;
				$settings['switcher_show_code'] = true;
				$settings['switcher_in_menu']   = true;
				update_option( self::SETTINGS_KEY, $settings, false );
			}
		}
		update_option( 'lingora_ui_version', '0.0.1', false );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$stored = get_option( self::SETTINGS_KEY, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		// 每个链接、每条 gettext 都会读设置；原始值未变时复用合并结果。
		// 对象缓存返回同一数组时 !== 比较是 O(1)，值变化时自然失效。
		if ( $stored !== $this->raw ) {
			$this->raw    = $stored;
			$this->merged = $this->deep_merge( self::defaults(), $stored );
		}
		return $this->merged;
	}

	public function get( string $key, mixed $fallback = null ): mixed {
		$all = $this->all();
		return $all[ $key ] ?? $fallback;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function ai(): array {
		$ai = $this->get( 'ai', array() );
		return is_array( $ai ) ? $ai : array();
	}

	/**
	 * @param array<string, mixed> $patch
	 */
	public function update( array $patch ): void {
		$next = $this->deep_merge( $this->all(), $patch );
		if ( ! update_option( self::SETTINGS_KEY, $next, false ) && get_option( self::SETTINGS_KEY ) !== $next ) {
			throw new RuntimeException( __( '设置保存失败，请重试', 'lingora' ) );
		}
	}

	/**
	 * @param array<string, mixed> $ai
	 */
	public function update_ai( array $ai ): void {
		$this->update( array( 'ai' => $ai ) );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function languages(): array {
		$stored = get_option( self::LANGUAGES_KEY, array() );
		return is_array( $stored ) && $stored ? $stored : Lingora_Languages::default_set();
	}

	/**
	 * @param list<array<string, mixed>> $languages
	 */
	public function save_languages( array $languages ): void {
		$languages = array_values( $languages );
		if ( ! update_option( self::LANGUAGES_KEY, $languages, false ) && get_option( self::LANGUAGES_KEY ) !== $languages ) {
			throw new RuntimeException( __( '语言设置保存失败，请重试', 'lingora' ) );
		}
	}

	public function has_ai_credential(): bool {
		$ai        = $this->ai();
		$providers = new Lingora_Providers();
		$id        = (string) ( $ai['provider_id'] ?? '' );
		if ( ! $providers->exists( $id ) ) {
			return false;
		}
		$provider = $providers->get( $id );
		$mode     = ! empty( $provider['configurable_auth'] ) ? ( $ai['auth_mode'] ?? 'apiKey' ) : $provider['preferred_auth_mode'];
		$secret   = 'projectKey' === $mode ? (string) ( $ai['project_key'] ?? '' ) : (string) ( $ai['api_key'] ?? '' );
		$base     = ! empty( $provider['configurable_base_url'] ) ? (string) ( $ai['base_url'] ?? '' ) : (string) $provider['base_url'];
		return '' !== trim( $secret ) && '' !== trim( $base );
	}

	/**
	 * 站长同意（ai_consent）+ 凭据齐备才允许任何 AI 联网行为。
	 * 这是 REST / 翻译 / 模型列表共用的唯一闸门。
	 */
	public function can_send_ai(): bool {
		return true === $this->get( 'ai_consent', false ) && $this->has_ai_credential();
	}

	/**
	 * @param array<string, mixed> $base
	 * @param array<string, mixed> $overlay
	 * @return array<string, mixed>
	 */
	private function deep_merge( array $base, array $overlay ): array {
		foreach ( $overlay as $key => $value ) {
			if ( is_array( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) && $this->is_assoc( $base[ $key ] ) ) {
				$base[ $key ] = $this->deep_merge( $base[ $key ], $value );
			} else {
				$base[ $key ] = $value;
			}
		}
		return $base;
	}

	/**
	 * @param array<mixed, mixed> $array
	 */
	private function is_assoc( array $array ): bool {
		return array_keys( $array ) !== range( 0, count( $array ) - 1 );
	}
}
