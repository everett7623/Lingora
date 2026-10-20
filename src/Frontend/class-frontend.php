<?php
/**
 * Frontend output buffer.
 *
 * @package Lingora
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Lingora_Frontend {
	private Lingora_Translator $translator;
	private Lingora_Languages $languages;
	private Lingora_Options $options;
	private Lingora_Page_Cache $cache;
	private ?Lingora_Html $html = null;
	private bool $buffering = false;

	public function __construct( Lingora_Translator $translator, Lingora_Languages $languages, Lingora_Options $options, Lingora_Page_Cache $cache ) {
		$this->translator = $translator;
		$this->languages  = $languages;
		$this->options    = $options;
		$this->cache      = $cache;
	}

	public function register(): void {
		add_action( 'template_redirect', array( $this, 'start_buffer' ), 0 );
	}

	public function start_buffer(): void {
		if ( $this->buffering || ! class_exists( 'DOMDocument' ) || ! Lingora_Content::is_public_request() ) {
			return;
		}
		if ( $this->is_excluded_path() ) {
			return;
		}
		if ( ! $this->needs_buffer() ) {
			return;
		}
		if ( Lingora_Editor::is_active() || Lingora_Editor::is_force() ) {
			nocache_headers();
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
		} else {
			$cached = $this->cache->prepare();
			if ( null !== $cached ) {
				$this->cache->emit( $cached );
			}
		}
		$this->buffering = true;
		ob_start( array( $this, 'translate_html' ) );
	}

	/**
	 * 默认语言的页面既不改写 HTML 也不产出任何译文——Lingora_Html 会在 $store_only
	 * 分支里原样返回。为此对每个请求做一次整页 DOMDocument 解析 + 全树遍历纯属浪费，
	 * 而默认语言通常占了站点大部分流量。
	 *
	 * 字典的填充不依赖这条路径：每日的 Lingora_Scanner 会扫描文章、页面和菜单，
	 * 文章发布后也会单独预翻译；目标语言的访问同样会把渲染出的主题文案入库。
	 */
	private function needs_buffer(): bool {
		if ( Lingora_Editor::is_active() || Lingora_Editor::is_force() ) {
			return true;
		}
		if ( count( $this->languages->enabled() ) < 2 ) {
			return false;
		}
		return ! $this->languages->is_default();
	}

	public function translate_html( string $html, int $phase = PHP_OUTPUT_HANDLER_START | PHP_OUTPUT_HANDLER_FINAL ): string {
		try {
			if ( ! Lingora_Content::is_public_request() || '' === trim( $html ) || false === stripos( $html, '<html' ) ) {
				return $html;
			}
			$language = $this->languages->current();
			$source   = $this->current_source();
			$editor   = Lingora_Editor::is_active();
			$force    = Lingora_Editor::is_force();
			$out      = $this->html()->translate( $html, $language, $source, $editor, $force );
		} catch ( Throwable $e ) {
			return $html;
		}
		// 只有一次性收到完整文档时才可能写入缓存；被提前 flush 的分段输出不完整。
		$this->finish( $out, $editor || $force || ! ( $phase & PHP_OUTPUT_HANDLER_START ) || ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) );
		return $out;
	}

	/** 有待译文案时禁止任何缓存固化半成品；否则交给内置缓存保存。 */
	private function finish( string $html, bool $skip_store ): void {
		try {
			if ( $this->translator->take_pending() ) {
				$this->cache->mark_incomplete();
			} elseif ( ! $skip_store ) {
				$this->cache->store( $html );
			}
		} catch ( Throwable $e ) {
			// 缓存只是加速手段，失败时照常输出已经翻译好的页面。
			unset( $e );
		}
	}

	private function html(): Lingora_Html {
		if ( ! $this->html ) {
			$this->html = new Lingora_Html( $this->translator, $this->languages, $this->options );
		}
		return $this->html;
	}

	private function current_source(): string {
		if ( is_singular() ) {
			return 'post:' . get_queried_object_id();
		}
		if ( is_front_page() ) {
			return 'home';
		}
		$path = wp_parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );
		return is_string( $path ) ? $path : '/';
	}

	/**
	 * 以 / 开头的规则按路径段前缀匹配（/feed 只排除 /feed 与 /feed/…，不再误伤 /feedback/），
	 * 同时比较带语言前缀与去掉语言前缀的路径；其它写法保持原来的子串匹配。
	 */
	private function is_excluded_path(): bool {
		$raw     = (string) ( $GLOBALS['lingora_raw_path'] ?? wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH ) );
		$paths   = array_unique( array( $raw, lingora()->rewrite->strip_language( $raw ) ) );
		$exclude = (string) $this->options->get( 'exclude_paths', '' );
		foreach ( explode( ',', $exclude ) as $rule ) {
			$rule = trim( $rule );
			if ( '' === $rule ) {
				continue;
			}
			foreach ( $paths as $path ) {
				if ( str_starts_with( $rule, '/' ) ) {
					$prefix = untrailingslashit( $rule );
					if ( '' === $prefix ? '/' === $path : ( $path === $prefix || str_starts_with( $path, $prefix . '/' ) ) ) {
						return true;
					}
				} elseif ( str_contains( $path, $rule ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
