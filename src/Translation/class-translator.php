<?php
/**
 * String store and bounded background translation.
 *
 * @package Lingora
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Lingora_Translator {
	/** 单批原文字节上限：模型输出上限（如 Claude max_tokens 4096）会截断过长的 JSON 数组。 */
	private const BATCH_BYTES = 4000;

	/** 同一请求内所有队列处理共享的总时间预算（秒），低于常见的 30 秒执行上限。 */
	private const REQUEST_BUDGET = 25;

	private Lingora_Db $db;
	private Lingora_Ai_Client $ai;
	private Lingora_Options $options;
	private Lingora_Languages $languages;

	/** 本次请求是否留下了后台还会补译的缺失文案。 */
	private bool $pending = false;

	/** 本次请求是否新增了自动任务，需要在请求结束后触发后台处理。 */
	private bool $kick = false;

	private float $spent = 0.0;

	public function __construct( Lingora_Db $db, Lingora_Ai_Client $ai, Lingora_Options $options, Lingora_Languages $languages ) {
		$this->db        = $db;
		$this->ai        = $ai;
		$this->options   = $options;
		$this->languages = $languages;
	}

	public function register(): void {
		add_filter( 'cron_schedules', array( $this, 'schedules' ) );
		add_action( 'lingora_process_queue', array( $this, 'process_queue' ) );
		add_action( 'lingora_run_queue', array( $this, 'process_queue' ) );
		add_action( 'save_post', array( $this, 'post_changed' ), 5, 2 );
		add_action( 'before_delete_post', array( $this, 'post_deleted' ) );
		// 优先级晚于 wp_ob_end_flush_all（1）：页面已输出完毕，访客不必等待调度。
		add_action( 'shutdown', array( $this, 'kick_queue' ), 20 );
		if ( ! wp_next_scheduled( 'lingora_process_queue' ) ) {
			wp_schedule_event( time() + 60, 'lingora_five_minutes', 'lingora_process_queue' );
		}
	}

	public function schedules( array $schedules ): array {
		$schedules['lingora_five_minutes'] = array( 'interval' => 300, 'display' => __( '每 5 分钟', 'lingora' ) );
		return $schedules;
	}

	public static function is_translatable( string $text ): bool {
		$text = trim( $text );
		$length = Lingora_Text::length( $text );
		return $length > 0 && $length <= 5000
			&& ( $length > 1 || preg_match( '/^[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]$/u', $text ) )
			&& preg_match( '/\p{L}/u', $text )
			&& ! preg_match( '#^(https?:)?//#i', $text ) && ! is_email( $text );
	}

	public static function source_is_public( string $source ): bool {
		if ( ! str_starts_with( $source, 'post:' ) ) {
			return true;
		}
		if ( ! preg_match( '/^post:(\d+)$/', $source, $match ) ) {
			return false;
		}
		$post = get_post( (int) $match[1] );
		return $post instanceof WP_Post && Lingora_Content::is_public_post( $post );
	}

	public function post_changed( int $id, WP_Post $post ): void {
		if ( ! wp_is_post_revision( $id ) && ! Lingora_Content::is_public_post( $post ) ) {
			$this->post_deleted( $id );
		}
	}

	public function post_deleted( int $id ): void {
		$this->db->remove_source( 'post:' . $id );
	}

	/**
	 * 查字典并采集新原文。缺失译文默认只进入后台队列，访客请求不等待 AI；
	 * 仅当站长开启「即时翻译」时才在请求内同步翻译少量文案。
	 *
	 * @param list<string> $originals
	 * @return array<string,string>
	 */
	public function resolve( array $originals, string $language, string $source = '', bool $allow_on_fly = true, int $limit_override = -1 ): array {
		if ( ! $this->languages->is_enabled( $language ) || ! self::source_is_public( $source ) ) {
			return array();
		}
		$unique = array();
		foreach ( $originals as $text ) {
			if ( is_string( $text ) && self::is_translatable( $text ) ) {
				$unique[ $this->db->hash( $text ) ] = $text;
			}
		}
		$out = $unique;
		$map = $this->db->map_for_language( array_keys( $unique ), $language );
		$new = array_diff_key( $unique, $map );
		if ( $new ) {
			$ids = $this->db->upsert_strings( array_values( $new ), 'html', $source );
			foreach ( $new as $hash => $text ) {
				if ( isset( $ids[ $hash ] ) ) {
					$map[ $hash ] = array( 'id' => $ids[ $hash ], 'original' => $text, 'translated' => null, 'status' => null, 'queue_status' => null, 'queue_manual' => false );
				}
			}
		}
		if ( $this->languages->is_default( $language ) ) {
			return $out;
		}
		$missing = array();
		foreach ( $map as $hash => $row ) {
			if ( null !== $row['translated'] && '' !== $row['translated'] ) {
				$out[ $hash ] = $row['translated'];
			} else {
				$missing[ $hash ] = $row;
			}
		}
		if ( ! $missing ) {
			return $out;
		}
		$auto  = (bool) $this->options->get( 'auto_translate', true );
		$batch = array();
		if ( $auto ) {
			$limit   = max( 0, min( 40, $limit_override >= 0 ? $limit_override : (int) $this->options->get( 'on_fly_limit', 8 ) ) );
			$on_fly  = $allow_on_fly && $this->options->get( 'translate_on_fly', false ) && $this->options->can_send_ai();
			$batch   = $on_fly ? array_slice( $missing, 0, $limit, true ) : array();
			$waiting = array();
			foreach ( array_diff_key( $missing, $batch ) as $hash => $row ) {
				if ( null === $row['queue_status'] ) {
					$waiting[]                         = $row['id'];
					$missing[ $hash ]['queue_status'] = 'pending';
				}
			}
			$this->enqueue_ids( $waiting, $language );
		}
		if ( $batch ) {
			$retry = array();
			try {
				$results = $this->ai->translate_batch( array_column( array_values( $batch ), 'original' ), $language, $this->languages->label( $language ), false, Lingora_Ai_Client::TIMEOUT_ON_FLY );
				foreach ( array_keys( $batch ) as $index => $hash ) {
					$row = $batch[ $hash ];
					$value = trim( $results[ $index ] ?? '' );
					if ( ! self::source_is_public( $source ) || ! $this->valid_target( $language ) || ! $this->options->can_send_ai() ) {
						break;
					}
					if ( '' !== $value && $this->db->save_translation( (int) $row['id'], $language, $value ) ) {
						$out[ $hash ] = $value;
						unset( $missing[ $hash ] );
					} else {
						$retry[] = $row['id'];
					}
				}
				// An editor may have saved a human version while the AI request was in flight.
				foreach ( $this->db->map_for_language( array_keys( $batch ), $language ) as $hash => $row ) {
					if ( null !== $row['translated'] && '' !== $row['translated'] ) {
						$out[ $hash ] = $row['translated'];
						unset( $missing[ $hash ] );
					}
				}
			} catch ( Throwable $e ) {
				$retry = array_column( $batch, 'id' );
			}
			$this->enqueue_ids( $retry, $language );
		}
		// 同步翻译失败而回到队列的条目仍留在 $missing 中，同样计为待译。
		foreach ( $missing as $row ) {
			$this->note_missing( $row['queue_status'] ?? ( $auto ? 'pending' : null ), ! empty( $row['queue_manual'] ) );
		}
		return $out;
	}

	/**
	 * 记录一条缺失文案的队列状态。只有后台确实还会处理的任务才算“待译”：
	 * 终止失败、未授权 AI，或关闭自动翻译后的自动任务都不会再变化，页面可按现状缓存。
	 */
	public function note_missing( ?string $queue_status, bool $manual ): void {
		if ( $this->pending || ( 'pending' !== $queue_status && 'claimed' !== $queue_status ) ) {
			return;
		}
		if ( ( $manual || $this->options->get( 'auto_translate', true ) ) && $this->options->can_send_ai() ) {
			$this->pending = true;
		}
	}

	/** 本次请求是否留下了待译文案；读取后清零，供前台决定能否缓存页面。 */
	public function take_pending(): bool {
		$pending       = $this->pending;
		$this->pending = false;
		return $pending;
	}

	/**
	 * 请求结束后安排后台处理新增的自动任务。此时页面已经输出，
	 * spawn_cron() 只发出一个非阻塞的本机请求。
	 */
	public function kick_queue(): void {
		if ( ! $this->kick ) {
			return;
		}
		$this->kick = false;
		if ( ! $this->options->can_send_ai() || ! $this->options->get( 'auto_translate', true ) ) {
			return;
		}
		try {
			$this->schedule_queue( 0 );
		} catch ( Throwable $e ) {
			return;
		}
		if ( ! wp_doing_cron() && ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ) {
			spawn_cron();
		}
	}

	/** @param list<int|string> $ids */
	private function enqueue_ids( array $ids, string $language ): void {
		if ( $ids && $this->db->queue_many( array_map( 'intval', $ids ), $language ) > 0 ) {
			$this->kick = true;
		}
	}

	public function save_human( int $string_id, string $language, string $translated ): bool {
		return $this->valid_target( $language ) && $this->db->save_translation( $string_id, $language, $translated, 'human' );
	}

	public function request_queue( ?string $language = null ): array {
		$targets = array();
		foreach ( $this->languages->enabled() as $lang ) {
			if ( $this->valid_target( $lang['code'] ) && ( null === $language || $language === $lang['code'] ) ) {
				$targets[] = $lang['code'];
			}
		}
		if ( ! $targets ) {
			return array( 'ok' => false, 'queued' => 0, 'languages' => array(), 'scheduled' => false, 'message' => __( '请先启用至少一种目标语言。', 'lingora' ) );
		}
		$queued = 0;
		foreach ( $targets as $target ) {
			$queued += $this->db->request_manual( $target );
			$queued += $this->translate_missing( $target, 100 )['queued'];
		}
		$this->schedule_queue();
		return array( 'ok' => true, 'queued' => $queued, 'languages' => $targets, 'scheduled' => true, 'message' => __( '已请求后台处理队列；完成时间取决于 WordPress 调度和服务响应。', 'lingora' ) );
	}

	private function schedule_queue( int $delay = 5 ): void {
		if ( ! wp_next_scheduled( 'lingora_run_queue' ) ) {
			$result = wp_schedule_single_event( time() + max( 0, $delay ), 'lingora_run_queue', array(), true );
			if ( is_wp_error( $result ) || false === $result ) {
				throw new RuntimeException( __( '任务已入队，但后台调度失败，请重试。', 'lingora' ) );
			}
		}
	}

	public function queue_status(): array {
		return $this->db->queue_status();
	}

	/**
	 * 在时间预算内连续处理多批任务；预算用完仍有剩余时立即续排下一轮，
	 * 不再每 5 分钟只处理 12 条。同一请求里多次调用共享总预算，
	 * 避免周期任务与续排任务同时到期时超出 PHP 执行上限。
	 */
	public function process_queue( int $rounds = 8, int $time_budget = 20 ): int {
		if ( ! $this->options->can_send_ai() ) {
			return 0;
		}
		$budget = min( max( 1, min( self::REQUEST_BUDGET, $time_budget ) ), self::REQUEST_BUDGET - $this->spent );
		if ( $budget <= 0 ) {
			return 0;
		}
		$started  = microtime( true );
		$deadline = $started + $budget;
		$done     = 0;
		$drained  = false;
		for ( $round = 0; $round < max( 1, min( 8, $rounds ) ) && microtime( true ) < $deadline; ++$round ) {
			$items = $this->db->claim_queue( 12, (bool) $this->options->get( 'auto_translate', true ) );
			if ( ! $items ) {
				$drained = true;
				break;
			}
			$rows = array();
			foreach ( $items as $item ) {
				$valid = $this->valid_target( $item->language ) && is_string( $item->original )
					&& self::source_is_public( (string) $item->source )
					&& self::source_is_public( (string) $item->original_source )
					&& ( 'slug' !== $item->context || $this->options->get( 'translate_slugs', true ) );
				if ( ! $valid ) {
					$this->db->complete_queue( (int) $item->id, $item->claim_token );
					continue;
				}
				$rows[] = $item;
			}
			foreach ( $this->batches( $rows ) as $batch ) {
				if ( microtime( true ) >= $deadline ) {
					$this->db->release_queue( array_map( static fn( $row ) => (int) $row->id, $batch ), (string) $batch[0]->claim_token );
					continue;
				}
				$done += $this->translate_rows( $batch, $deadline );
			}
		}
		$this->spent += microtime( true ) - $started;
		if ( ! $drained ) {
			try {
				$this->schedule_queue( 0 );
			} catch ( Throwable $e ) {
				// 周期任务仍会在 5 分钟内接手剩余条目。
				unset( $e );
			}
		}
		return $done;
	}

	/**
	 * 按原文字节数切分批次；单条超长文本独占一批。
	 *
	 * @param list<object> $rows
	 * @return list<list<object>>
	 */
	private function batches( array $rows ): array {
		$batches = array();
		$current = array();
		$bytes   = 0;
		foreach ( $rows as $row ) {
			$size = strlen( (string) $row->original );
			if ( $current && $bytes + $size > self::BATCH_BYTES ) {
				$batches[] = $current;
				$current   = array();
				$bytes     = 0;
			}
			$current[] = $row;
			$bytes    += $size;
		}
		if ( $current ) {
			$batches[] = $current;
		}
		return $batches;
	}

	/** @param list<object> $rows 同一语言、同一 context 的已领取任务。 */
	private function translate_rows( array $rows, float $deadline ): int {
		$language = $rows[0]->language;
		$done     = 0;
		try {
			$results = $this->ai->translate_batch( array_map( static fn( $row ) => $row->original, $rows ), $language, $this->languages->label( $language ), false, max( 1, (int) floor( $deadline - microtime( true ) ) ) );
			foreach ( $rows as $index => $row ) {
				if ( ! self::source_is_public( (string) $row->source ) || ! self::source_is_public( (string) $row->original_source ) || ! $this->valid_target( $language ) || ! $this->options->can_send_ai() ) {
					$this->db->complete_queue( (int) $row->id, $row->claim_token );
					continue;
				}
				$value = trim( $results[ $index ] ?? '' );
				if ( 'slug' === $row->context ) { $value = Lingora_Slugs::normalize_slug( $value ); }
				if ( '' === $value ) {
					$this->db->fail_queue( (int) $row->id, $row->claim_token, __( '模型返回空译文。', 'lingora' ) );
				} elseif ( $this->db->complete_queue( (int) $row->id, $row->claim_token, $value ) ) {
					++$done;
				}
			}
		} catch ( Throwable $e ) {
			foreach ( $rows as $row ) { $this->db->fail_queue( (int) $row->id, $row->claim_token, $e->getMessage() ); }
		}
		return $done;
	}

	public function translate_missing( string $language, int $limit = 20 ): array {
		$queued = 0;
		if ( $this->valid_target( $language ) ) {
			foreach ( $this->db->missing_for_language( $language, $limit ) as $row ) {
				if ( self::source_is_public( $row->source ) && ( 'slug' !== $row->context || $this->options->get( 'translate_slugs', true ) ) ) {
					$queued += (int) $this->db->queue_manual( (int) $row->id, $language, $row->context, $row->source );
				}
			}
		}
		return array( 'translated' => 0, 'queued' => $queued );
	}

	public function enqueue_originals( array $originals, string $language, string $source = '', bool $manual = false ): int {
		if ( ! $this->valid_target( $language ) || ! self::source_is_public( $source ) ) {
			return 0;
		}
		$texts  = array_values( array_filter( array_unique( $originals ), static fn( $text ) => is_string( $text ) && self::is_translatable( $text ) ) );
		$ids    = $this->db->upsert_strings( $texts, 'html', $source );
		$queued = 0;
		if ( $manual ) {
			// 手动请求需要逐条复活已终止的失败任务，保持原有语义。
			foreach ( $ids as $id ) {
				$queued += (int) $this->db->queue( $id, $language, 'html', $source, true );
			}
			$this->schedule_queue();
		} elseif ( $ids && $this->options->get( 'auto_translate', true ) ) {
			$queued = $this->db->queue_many( array_values( $ids ), $language );
			$this->kick = $this->kick || $queued > 0;
		}
		return $queued;
	}

	private function valid_target( string $language ): bool {
		return $this->languages->is_enabled( $language ) && ! $this->languages->is_default( $language );
	}
}
