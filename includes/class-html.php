<?php
/**
 * Translate rendered text and safe presentation attributes.
 *
 * @package Lingora
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Lingora_Html {
	private const SKIP_TAGS = array(
		'script', 'style', 'code', 'pre', 'textarea', 'svg', 'noscript',
		'iframe', 'kbd', 'samp', 'math', 'template',
	);
	private const ATTRS = array( 'alt', 'title', 'placeholder', 'aria-label', 'aria-placeholder' );
	private const META_NAMES = array( 'description', 'og:title', 'og:description', 'twitter:title', 'twitter:description' );
	private const NO_WRAPPER = array( 'title', 'option', 'optgroup', 'head' );

	private Lingora_Translator $translator;
	private Lingora_Languages $languages;
	private Lingora_Options $options;
	private Lingora_Db $db;
	private array $exclude_classes = array();
	private array $exclude_ids = array();
	private array $exclude_tags = array();

	/**
	 * 解析前取出的 script/style 原文（占位符 => 原文），序列化后原样放回。
	 *
	 * @var array<string, string>
	 */
	private array $raw = array();

	public function __construct( Lingora_Translator $translator, Lingora_Languages $languages, ?Lingora_Options $options = null, ?Lingora_Db $db = null ) {
		$this->translator = $translator;
		$this->languages  = $languages;
		$this->options    = $options ?? new Lingora_Options();
		$this->db         = $db ?? new Lingora_Db();
	}

	/** @return list<string> */
	public function extract( string $html ): array {
		$dom = $this->document( $html );
		if ( ! $dom ) {
			return array();
		}
		$this->prime_exclusions();
		$nodes = array();
		$texts = array();
		$this->collect( $dom->documentElement, $nodes, $texts );
		return array_values( array_unique( $texts ) );
	}

	public function translate( string $html, string $language, string $source = '', bool $wrap_editor = false, bool $force = false ): string {
		$store_only = $this->languages->is_default( $language ) && ! $wrap_editor;
		$dom        = $this->document( $html );
		if ( ! $dom ) {
			return $html;
		}
		$this->prime_exclusions();
		$nodes = array();
		$texts = array();
		$this->collect( $dom->documentElement, $nodes, $texts );

		$map     = array();
		$collect = $texts && Lingora_Content::can_collect_request();
		if ( $collect ) {
			$map = $this->translator->resolve( $texts, $language, $source, ! $wrap_editor && ! $store_only && ! $force );
		}
		// 匿名访问时 resolve() 已给出全部译文；只有编辑器、强制入队和登录访客才需要字典 ID。
		$rows = array();
		if ( ! $collect || $wrap_editor || $force ) {
			$hashes = array_values( array_unique( array_map( array( $this->db, 'hash' ), $texts ) ) );
			$rows   = $hashes ? $this->db->map_for_language( $hashes, $language ) : array();
		}
		if ( $force && ! $this->languages->is_default( $language ) ) {
			$known = array_map( static fn( $row ) => (string) $row['original'], $rows );
			$this->translator->enqueue_originals( array_values( $known ), $language, $source, true );
		}
		if ( $store_only ) {
			return $html;
		}

		foreach ( $nodes as $item ) {
			$hash       = $this->db->hash( $item['text'] );
			$row        = $rows[ $hash ] ?? null;
			$translated = $this->languages->is_default( $language ) ? $item['text'] : ( $row['translated'] ?? $map[ $hash ] ?? $item['text'] );
			if ( '' === $translated ) {
				$translated = $item['text'];
			}
			if ( 'text' === $item['type'] ) {
				if ( $wrap_editor && $row && ! in_array( strtolower( $item['node']->parentNode->nodeName ?? '' ), self::NO_WRAPPER, true ) ) {
					$this->wrap_text_node( $item['node'], $hash, $translated, (int) $row['id'], (string) $row['original'] );
				} else {
					$item['node']->data = $this->keep_edge_space( $item['text'], $translated );
				}
			} else {
				$item['node']->setAttribute( $item['attr'], $translated );
				if ( $wrap_editor && $row ) {
					$existing = json_decode( $item['node']->getAttribute( 'data-lingora-attrs' ), true );
					$attrs    = is_array( $existing ) ? $existing : array();
					$attrs[]  = array(
						'id'         => (int) $row['id'],
						'hash'       => $hash,
						'attr'       => $item['attr'],
						'original'   => (string) $row['original'],
						'translated' => $translated,
					);
					$item['node']->setAttribute( 'data-lingora-attrs', (string) wp_json_encode( $attrs ) );
				}
			}
		}
		return $this->finalize( $dom, $html, $language );
	}

	private function document( string $html ): ?DOMDocument {
		if ( ! class_exists( 'DOMDocument' ) || '' === trim( $html ) ) {
			return null;
		}
		$html     = $this->stash_raw_text( $html );
		$previous = libxml_use_internal_errors( true );
		try {
			$dom    = new DOMDocument( '1.0', 'UTF-8' );
			$loaded = $dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_HTML_NODEFDTD | LIBXML_NONET );
			return $loaded ? $dom : null;
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
	}

	private function collect( ?DOMNode $node, array &$nodes, array &$texts ): void {
		if ( ! $node ) {
			return;
		}
		if ( $node instanceof DOMElement ) {
			$tag = strtolower( $node->nodeName );
			if ( in_array( $tag, self::SKIP_TAGS, true ) || $this->should_skip_element( $node ) ) {
				return;
			}
			$attributes = self::ATTRS;
			if ( 'meta' === $tag ) {
				$name = strtolower( $node->getAttribute( 'name' ) ?: $node->getAttribute( 'property' ) );
				if ( in_array( $name, self::META_NAMES, true ) ) {
					$attributes[] = 'content';
				}
			}
			if ( 'input' === $tag && in_array( strtolower( $node->getAttribute( 'type' ) ), array( 'submit', 'button', 'reset' ), true ) ) {
				$attributes[] = 'value';
			}
			foreach ( $attributes as $attr ) {
				$value = $node->getAttribute( $attr );
				if ( Lingora_Translator::is_translatable( $value ) && ! Lingora_Gettext::is_output( $value ) ) {
					$nodes[] = array( 'type' => 'attr', 'node' => $node, 'attr' => $attr, 'text' => $value );
					$texts[] = $value;
				}
			}
		}
		if ( $node instanceof DOMText ) {
			$text = $node->data;
			// gettext 已输出目标语言文本（来自 .mo 或字典），不能再当作新原文采集并发给 AI。
			if ( Lingora_Translator::is_translatable( $text ) && ! Lingora_Gettext::is_output( $text ) ) {
				$nodes[] = array( 'type' => 'text', 'node' => $node, 'text' => $text );
				$texts[] = $text;
			}
			return;
		}
		foreach ( iterator_to_array( $node->childNodes ) as $child ) {
			$this->collect( $child, $nodes, $texts );
		}
	}

	private function should_skip_element( DOMElement $el ): bool {
		$class = ' ' . ( preg_replace( '/\s+/u', ' ', trim( $el->getAttribute( 'class' ) ) ) ?? '' ) . ' ';
		$id    = $el->getAttribute( 'id' );
		if ( str_contains( $class, ' notranslate ' ) || str_contains( $class, ' lingora-skip ' ) || 'no' === strtolower( $el->getAttribute( 'translate' ) ) || $el->hasAttribute( 'data-no-translation' ) ) {
			return true;
		}
		if ( in_array( $id, array( 'wpadminbar', 'wp-admin-bar-root', 'lingora-editor' ), true ) ) {
			return true;
		}
		foreach ( $this->exclude_classes as $token ) {
			if ( str_contains( $class, $token ) ) {
				return true;
			}
		}
		return ( '' !== $id && in_array( $id, $this->exclude_ids, true ) ) || in_array( strtolower( $el->nodeName ), $this->exclude_tags, true );
	}

	private function prime_exclusions(): void {
		$this->exclude_classes = array();
		$this->exclude_ids     = array();
		$this->exclude_tags    = array();
		foreach ( explode( ',', (string) $this->options->get( 'exclude_selectors', '' ) ) as $selector ) {
			$selector = trim( $selector );
			if ( '' === $selector ) {
				continue;
			}
			if ( str_starts_with( $selector, '.' ) ) {
				$this->exclude_classes[] = ' ' . substr( $selector, 1 ) . ' ';
			} elseif ( str_starts_with( $selector, '#' ) ) {
				$this->exclude_ids[] = substr( $selector, 1 );
			} else {
				$this->exclude_tags[] = strtolower( $selector );
			}
		}
	}

	private function keep_edge_space( string $original, string $translated ): string {
		preg_match( '/^\s*/u', $original, $leading );
		preg_match( '/\s*$/u', $original, $trailing );
		$core = preg_replace( '/^\s+|\s+$/u', '', $translated ) ?? $translated;
		return ( $leading[0] ?? '' ) . $core . ( $trailing[0] ?? '' );
	}

	private function wrap_text_node( DOMText $node, string $hash, string $translated, int $string_id, string $original ): void {
		$span = $node->ownerDocument->createElement( 'span' );
		$span->setAttribute( 'class', 'lingora-node' );
		$span->setAttribute( 'data-lingora-hash', $hash );
		$span->setAttribute( 'data-lingora-original', $original );
		$span->setAttribute( 'data-lingora-id', (string) $string_id );
		$span->appendChild( $node->ownerDocument->createTextNode( $this->keep_edge_space( $node->data, $translated ) ) );
		$node->parentNode?->replaceChild( $span, $node );
	}

	private function finalize( DOMDocument $dom, string $original, string $language ): string {
		$html_el = $dom->getElementsByTagName( 'html' )->item( 0 );
		if ( $html_el instanceof DOMElement ) {
			$html_el->setAttribute( 'lang', str_replace( '_', '-', $this->languages->locale( $language ) ) );
			$html_el->setAttribute( 'dir', $this->languages->is_rtl( $language ) ? 'rtl' : 'ltr' );
		}
		// loadHTML 的编码提示是处理指令；页面有 doctype 时它排在 doctype 之后，必须移除节点。
		foreach ( iterator_to_array( $dom->childNodes ) as $node ) {
			if ( $node instanceof DOMProcessingInstruction ) {
				$dom->removeChild( $node );
			}
		}
		if ( $this->declares_utf8( $dom ) ) {
			// 整页 saveHTML() 会把所有非 ASCII 字符写成实体（中文体积约 2.7 倍）；页面自报 UTF-8 时逐节点输出原文。
			$out = '';
			foreach ( $dom->childNodes as $node ) {
				$out .= $node instanceof DOMDocumentType ? $this->doctype( $node ) : (string) $dom->saveHTML( $node );
			}
		} else {
			// 未自报编码的文档保留实体转义，不依赖外部的编码声明。
			$out = (string) $dom->saveHTML();
		}
		return '' !== $out ? strtr( $out, $this->raw ) : $original;
	}

	private function declares_utf8( DOMDocument $dom ): bool {
		foreach ( $dom->getElementsByTagName( 'meta' ) as $meta ) {
			$charset = $meta->getAttribute( 'charset' );
			if ( '' === $charset && 'content-type' === strtolower( $meta->getAttribute( 'http-equiv' ) ) && preg_match( '/charset\s*=\s*([\w-]+)/i', $meta->getAttribute( 'content' ), $match ) ) {
				$charset = $match[1];
			}
			if ( '' !== $charset ) {
				return in_array( strtolower( trim( $charset ) ), array( 'utf-8', 'utf8' ), true );
			}
		}
		return false;
	}

	/** 逐节点序列化不输出 doctype，按解析结果重建。 */
	private function doctype( DOMDocumentType $type ): string {
		$out = '<!DOCTYPE ' . $type->name;
		if ( '' !== $type->publicId ) {
			$out .= ' PUBLIC "' . $type->publicId . '"' . ( '' !== $type->systemId ? ' "' . $type->systemId . '"' : '' );
		} elseif ( '' !== $type->systemId ) {
			$out .= ' SYSTEM "' . $type->systemId . '"';
		}
		return $out . ">\n";
	}

	/**
	 * libxml 按 HTML4 规则解析，会删掉 script/style 里的 "</div>" 之类文本，破坏内联 JS 与 JSON-LD。
	 * 解析前把这些元素的内容换成随机占位符，序列化后再放回；它们本就不参与翻译。
	 * 正则超出 PCRE 限制时退回原始行为。
	 */
	private function stash_raw_text( string $html ): string {
		$this->raw = array();
		$token     = 'lingora-raw-' . wp_generate_password( 12, false ) . '-';
		$result    = preg_replace_callback(
			'#(<(script|style)\b(?:[^>"\']+|"[^"]*"|\'[^\']*\')*>)((?:[^<]+|<(?!/\2[\s/>]))*+)(</\2[^>]*>)#i',
			function ( array $match ) use ( $token ): string {
				if ( '' === trim( $match[3] ) ) {
					return $match[0];
				}
				$key               = $token . count( $this->raw ) . '-';
				$this->raw[ $key ] = $match[3];
				return $match[1] . $key . $match[4];
			},
			$html
		);
		if ( null === $result ) {
			$this->raw = array();
			return $html;
		}
		return $result;
	}
}
