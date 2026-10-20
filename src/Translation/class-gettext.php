<?php
/**
 * Frontend gettext translation for themes and plugins.
 *
 * @package Lingora
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Lingora_Gettext {
	private static bool $busy = false;

	/**
	 * 本次请求里 gettext 已输出的目标语言文本（来自 .mo 文件或 Lingora 字典）。
	 * 输出缓冲阶段据此跳过它们，避免把译文当成新原文再采集、再花一次 AI 费用。
	 *
	 * @var array<string, true>
	 */
	private static array $outputs = array();

	private Lingora_Translator $translator;
	private Lingora_Languages $languages;
	private Lingora_Options $options;

	/**
	 * @var array<string, string>
	 */
	private array $cache = array();

	/**
	 * 每个请求只查一次的 gettext 词条：hash => {translated, queue_status, queue_manual}。
	 *
	 * @var array<string, array{translated:?string, queue_status:?string, queue_manual:bool}>|null
	 */
	private ?array $known = null;

	private ?bool $active = null;

	/**
	 * 本请求首次出现的 gettext 原文（文本域 => 原文列表）。新文案此刻没有译文可用，
	 * 请求结束时批量入库入队，避免每条 3–4 次查询。
	 *
	 * @var array<string, list<string>>
	 */
	private array $deferred = array();

	public function __construct( Lingora_Translator $translator, Lingora_Languages $languages, Lingora_Options $options ) {
		$this->translator = $translator;
		$this->languages  = $languages;
		$this->options    = $options;
	}

	public function register(): void {
		if ( ! $this->options->get( 'translate_gettext', true ) ) {
			return;
		}
		add_filter( 'gettext', array( $this, 'gettext' ), 20, 3 );
		add_filter( 'gettext_with_context', array( $this, 'gettext_context' ), 20, 4 );
		add_filter( 'ngettext', array( $this, 'ngettext' ), 20, 5 );
		// 早于 wp_ob_end_flush_all（1）：输出缓冲阶段的 DOM 采集能看到这些原文已入库。
		add_action( 'shutdown', array( $this, 'flush' ), 0 );
	}

	/** 批量写入本请求新出现的 gettext 原文；每个文本域一次。 */
	public function flush(): void {
		$deferred       = $this->deferred;
		$this->deferred = array();
		if ( ! $deferred ) {
			return;
		}
		$language = $this->languages->current();
		foreach ( $deferred as $domain => $texts ) {
			try {
				$this->translator->resolve( $texts, $language, 'gettext:' . $domain, false );
			} catch ( Throwable $e ) {
				// 采集失败不影响页面；下次访问会再次尝试。
				unset( $e );
			}
		}
	}

	public static function is_output( string $text ): bool {
		return isset( self::$outputs[ self::key( $text ) ] );
	}

	public function gettext( string $translation, string $text, string $domain ): string {
		if ( $translation !== $text ) {
			return $this->remember( $translation );
		}
		return $this->translate( $text, $domain );
	}

	public function gettext_context( string $translation, string $text, string $context, string $domain ): string {
		unset( $context );
		if ( $translation !== $text ) {
			return $this->remember( $translation );
		}
		return $this->translate( $text, $domain );
	}

	public function ngettext( string $translation, string $single, string $plural, int $number, string $domain ): string {
		$source = 1 === $number ? $single : $plural;
		if ( $translation !== $source ) {
			return $this->remember( $translation );
		}
		return $this->translate( $source, $domain );
	}

	/** 与 Lingora_Db::hash() 相同的规范化，保证 DOM 文本节点能对上。 */
	private static function key( string $text ): string {
		return html_entity_decode( trim( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	private function remember( string $output ): string {
		if ( $this->active() ) {
			self::$outputs[ self::key( $output ) ] = true;
		}
		return $output;
	}

	/** 'wp' 之后请求类型已确定，结果按请求缓存，避免每条 gettext 都重新判断。 */
	private function active(): bool {
		if ( null !== $this->active ) {
			return $this->active;
		}
		if ( ! did_action( 'wp' ) ) {
			return false;
		}
		$this->active = Lingora_Content::is_public_request() && ! $this->languages->is_default();
		return $this->active;
	}

	private function translate( string $text, string $domain ): string {
		if ( self::$busy || 'lingora' === $domain || ! $this->active() || ! Lingora_Translator::is_translatable( $text ) ) {
			return $text;
		}

		$hash = lingora()->db->hash( $text );
		if ( isset( $this->cache[ $hash ] ) ) {
			return $this->cache[ $hash ];
		}

		self::$busy = true;
		try {
			$language = $this->languages->current();
			if ( null === $this->known ) {
				$this->known = lingora()->db->gettext_map( $language );
			}
			$known = $this->known[ $hash ] ?? null;
			if ( null !== $known && null !== $known['translated'] && '' !== $known['translated'] ) {
				$out = $known['translated'];
			} elseif ( null !== $known && null !== $known['queue_status'] ) {
				// 已在队列或已终止失败：无需再查库、入队，只登记待译状态。
				$this->translator->note_missing( $known['queue_status'], $known['queue_manual'] );
				$out = $text;
			} elseif ( Lingora_Content::can_collect_request() ) {
				$this->deferred[ $domain ][] = $text;
				// 新文案会在请求结束时入队，页面同样算作有待译内容。
				$this->translator->note_missing( 'pending', false );
				$out = $text;
			} else {
				$rows = lingora()->db->map_for_language( array( $hash ), $language );
				$out  = $rows[ $hash ]['translated'] ?? $text;
			}
			$out = '' !== $out ? wp_kses_post( $out ) : $text;
		} catch ( Throwable $e ) {
			$out = $text;
		} finally {
			self::$busy = false;
		}
		$this->cache[ $hash ] = $out;
		if ( $out !== $text ) {
			self::$outputs[ self::key( $out ) ] = true;
		}
		return $out;
	}
}
