<?php
/**
 * Custom tables for strings, translations, queue and cached pages.
 *
 * @package Lingora
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Lingora_Db {
	public const DB_VERSION = '0.0.3';
	public const QUEUE_LEASE = 900;

	/**
	 * 请求内查询缓存：同一页面里 slug、gettext、正文会反复查同一批 hash。
	 * 任何写入都会清空，保证同一请求里先写后读也能看到最新状态。
	 *
	 * @var array<string, object|null>
	 */
	private array $memo = array();

	/** @var array<string, list<object>> */
	private array $reverse = array();

	public static function strings_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'lingora_strings';
	}

	public static function translations_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'lingora_translations';
	}

	public static function queue_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'lingora_queue';
	}

	public static function pages_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'lingora_pages';
	}

	public static function install(): void {
		if ( self::DB_VERSION === get_option( 'lingora_db_version' ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset  = $wpdb->get_charset_collate();
		$strings  = self::strings_table();
		$trans    = self::translations_table();
		$queue    = self::queue_table();
		$pages    = self::pages_table();

		dbDelta(
			"CREATE TABLE {$strings} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				hash char(32) NOT NULL,
				original longtext NOT NULL,
				context varchar(32) NOT NULL DEFAULT 'html',
				source varchar(191) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY hash_context (hash, context),
				KEY created_at (created_at)
			) {$charset};\n"
		);

		dbDelta(
			"CREATE TABLE {$trans} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				string_id bigint(20) unsigned NOT NULL,
				language varchar(12) NOT NULL,
				translated longtext NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'auto',
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY string_lang (string_id, language),
				KEY language (language),
				KEY status (status)
			) {$charset};\n"
		);

		dbDelta(
			"CREATE TABLE {$queue} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				string_id bigint(20) unsigned NOT NULL,
				language varchar(12) NOT NULL,
				attempts smallint(5) unsigned NOT NULL DEFAULT 0,
				context varchar(32) NOT NULL DEFAULT 'html',
				source varchar(191) NOT NULL DEFAULT '',
				manual tinyint(1) unsigned NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'pending',
				claim_token varchar(36) NOT NULL DEFAULT '',
				claimed_at datetime DEFAULT NULL,
				available_at datetime DEFAULT NULL,
				last_error text DEFAULT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY string_lang (string_id, language),
				KEY queue_ready (status, available_at),
				KEY claim_token (claim_token)
			) {$charset};\n"
		);

		// 译文页面缓存：同一 URL / 语言 / 设备只占一行，新版本令牌写入时原地覆盖。
		dbDelta(
			"CREATE TABLE {$pages} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				cache_key char(32) NOT NULL,
				language varchar(12) NOT NULL,
				version varchar(36) NOT NULL DEFAULT '',
				html longtext NOT NULL,
				created_at datetime NOT NULL,
				expires_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY cache_key (cache_key),
				KEY expires_at (expires_at)
			) {$charset};\n"
		);

		// Backfill legacy queue provenance without touching translations or retry counts.
		$wpdb->query( "UPDATE {$queue} SET context = (SELECT context FROM {$strings} WHERE id = {$queue}.string_id), source = (SELECT source FROM {$strings} WHERE id = {$queue}.string_id) WHERE EXISTS (SELECT id FROM {$strings} WHERE id = {$queue}.string_id)" );
		if ( '' !== $wpdb->last_error ) {
			throw new RuntimeException( __( '翻译数据库升级失败，请检查数据库权限后重试。', 'lingora' ) );
		}
		update_option( 'lingora_db_version', self::DB_VERSION, false );
	}

	public function hash( string $text ): string {
		return md5( html_entity_decode( trim( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * @return object{id: int, hash: string, original: string, context: string}|null
	 */
	public function get_string_by_hash( string $hash, string $context = 'html' ): ?object {
		global $wpdb;
		$table  = self::strings_table();
		$row    = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, hash, original, context, source FROM {$table} WHERE hash = %s AND context = %s",
				$hash,
				$context
			)
		);
		return $row ?: null;
	}

	public function get_string( int $id ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, hash, original, context, source FROM %i WHERE id = %d', self::strings_table(), $id ) );
		return $row ?: null;
	}

	/**
	 * 返回原文 ID；唯一键处理并发，查询结果而非连接上的旧 insert_id 决定返回值。
	 */
	public function upsert_string( string $original, string $context = 'html', string $source = '' ): int {
		global $wpdb;
		$hash = $this->hash( $original );
		$existing = $this->get_string_by_hash( $hash, $context );
		if ( $existing ) {
			if ( '' !== $source && Lingora_Translator::source_is_public( $source ) && ! Lingora_Translator::source_is_public( $existing->source ) ) {
				$this->forget();
				$wpdb->update( self::strings_table(), array( 'source' => $source ), array( 'id' => $existing->id ), array( '%s' ), array( '%d' ) );
			}
			return (int) $existing->id;
		}
		$this->forget();
		$table = self::strings_table();
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (hash, original, context, source, created_at) VALUES (%s, %s, %s, %s, %s)",
				$hash, $original, $context, Lingora_Text::substring( $source, 0, 191 ), gmdate( 'Y-m-d H:i:s' )
			)
		);
		if ( false === $result ) {
			throw new RuntimeException( __( '原文保存失败，请检查数据库后重试。', 'lingora' ) );
		}
		$row = $this->get_string_by_hash( $hash, $context );
		return $row ? (int) $row->id : 0;
	}

	/**
	 * 批量写入原文并返回 hash => ID，首次访问的新文案由数百次往返降为每 50 条一次。
	 * 与 upsert_string 一致：旧条目来源已撤回而新来源公开时，改挂到新来源。
	 *
	 * @param list<string> $originals
	 * @return array<string, int>
	 */
	public function upsert_strings( array $originals, string $context = 'html', string $source = '' ): array {
		$texts = array();
		foreach ( $originals as $original ) {
			$texts[ $this->hash( $original ) ] = $original;
		}
		if ( ! $texts ) {
			return array();
		}
		global $wpdb;
		$this->forget();
		$table  = self::strings_table();
		$source = Lingora_Text::substring( $source, 0, 191 );
		$now    = gmdate( 'Y-m-d H:i:s' );
		foreach ( array_chunk( $texts, 50, true ) as $chunk ) {
			$values = array();
			foreach ( $chunk as $hash => $original ) {
				$values[] = $wpdb->prepare( '(%s, %s, %s, %s, %s)', $hash, $original, $context, $source, $now );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Every value tuple is prepared above; the table name comes from the static prefix helper.
			if ( false === $wpdb->query( "INSERT IGNORE INTO {$table} (hash, original, context, source, created_at) VALUES " . implode( ',', $values ) ) ) {
				throw new RuntimeException( __( '原文保存失败，请检查数据库后重试。', 'lingora' ) );
			}
		}
		$public = '' !== $source && Lingora_Translator::source_is_public( $source );
		$ids    = array();
		foreach ( array_chunk( array_keys( $texts ), 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The IN clause contains generated %s placeholders only.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, hash, source FROM %i WHERE context = %s AND hash IN ({$placeholders})", array_merge( array( $table, $context ), $chunk ) ) );
			foreach ( $rows ?: array() as $row ) {
				if ( $public && $row->source !== $source && ! Lingora_Translator::source_is_public( (string) $row->source ) ) {
					$wpdb->update( $table, array( 'source' => $source ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) );
				}
				$ids[ (string) $row->hash ] = (int) $row->id;
			}
		}
		return $ids;
	}

	/**
	 * 返回公开来源的原文、目标语言译文及其队列状态。结果按请求缓存。
	 *
	 * @param list<string> $hashes
	 * @return array<string, array{id:int, original:string, translated:?string, status:?string, queue_status:?string, queue_manual:bool}>
	 */
	public function map_for_language( array $hashes, string $language, string $context = 'html' ): array {
		if ( ! $hashes ) {
			return array();
		}

		global $wpdb;
		$prefix = $context . '|' . $language . '|';
		$lookup = array();
		foreach ( $hashes as $hash ) {
			if ( ! array_key_exists( $prefix . $hash, $this->memo ) ) {
				$lookup[ $hash ] = true;
			}
		}
		foreach ( array_chunk( array_keys( $lookup ), 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The IN clause contains generated %s placeholders only.
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT s.hash, s.id, s.original, s.source, t.translated, t.status, q.status AS queue_status, q.manual AS queue_manual
				FROM %i s LEFT JOIN %i t ON t.string_id = s.id AND t.language = %s
				LEFT JOIN %i q ON q.string_id = s.id AND q.language = %s
				WHERE s.context = %s AND s.hash IN ({$placeholders})",
				array_merge( array( self::strings_table(), self::translations_table(), $language, self::queue_table(), $language, $context ), $chunk )
			) );
			foreach ( $chunk as $hash ) {
				$this->memo[ $prefix . $hash ] = null;
			}
			foreach ( $rows ?: array() as $row ) {
				$this->memo[ $prefix . $row->hash ] = $row;
			}
		}
		$map = array();
		foreach ( $hashes as $hash ) {
			$row = $this->memo[ $prefix . $hash ] ?? null;
			// 可见性在读取时判断：同一请求里文章被设为私密后，旧缓存不能继续放行。
			if ( ! $row || ! Lingora_Translator::source_is_public( (string) $row->source ) ) {
				continue;
			}
			$map[ $hash ] = array(
				'id'           => (int) $row->id,
				'original'     => (string) $row->original,
				'translated'   => null === $row->translated ? null : (string) $row->translated,
				'status'       => $row->status,
				'queue_status' => null === $row->queue_status ? null : (string) $row->queue_status,
				'queue_manual' => ! empty( $row->queue_manual ),
			);
		}
		return $map;
	}

	/**
	 * gettext 预加载：一次读出当前语言下来源为 gettext 的全部条目及其译文、队列状态，
	 * 主题文案不再逐条查库。gettext 来源始终公开，无需逐行判断可见性。
	 *
	 * @return array<string, array{translated:?string, queue_status:?string, queue_manual:bool}>
	 */
	public function gettext_map( string $language, int $limit = 5000 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.hash, t.translated, q.status AS queue_status, q.manual AS queue_manual
			FROM %i s LEFT JOIN %i t ON t.string_id = s.id AND t.language = %s
			LEFT JOIN %i q ON q.string_id = s.id AND q.language = %s
			WHERE s.context = %s AND s.source LIKE %s LIMIT %d",
			self::strings_table(),
			self::translations_table(),
			$language,
			self::queue_table(),
			$language,
			'html',
			$wpdb->esc_like( 'gettext:' ) . '%',
			max( 1, $limit )
		) );
		$map = array();
		foreach ( $rows ?: array() as $row ) {
			$map[ (string) $row->hash ] = array(
				'translated'   => null === $row->translated ? null : (string) $row->translated,
				'queue_status' => null === $row->queue_status ? null : (string) $row->queue_status,
				'queue_manual' => ! empty( $row->queue_manual ),
			);
		}
		return $map;
	}

	/** 写入后丢弃请求内缓存。 */
	private function forget(): void {
		$this->memo    = array();
		$this->reverse = array();
	}

	/** Automatic writes check human ownership in the SQL statement, including in-flight AI races. */
	public function save_translation( int $string_id, string $language, string $translated, string $status = 'auto' ): bool {
		if ( $string_id <= 0 || '' === trim( $translated ) || ! Lingora_Languages::is_valid_code( $language ) || ! in_array( $status, array( 'auto', 'human' ), true ) ) {
			return false;
		}
		$source = $this->get_string( $string_id );
		if ( ! $source || ! Lingora_Translator::source_is_public( $source->source ) ) { return false; }
		return $this->write_translation( $string_id, $language, $translated, $status );
	}

	private function write_translation( int $string_id, string $language, string $translated, string $status, int $queue_id = 0, string $token = '' ): bool {
		global $wpdb;
		$this->forget();
		$table = self::translations_table();
		$strings = self::strings_table();
		$status = 'human' === $status ? 'human' : 'auto';
		$fence = '';
		if ( $queue_id ) {
			$fence = $wpdb->prepare( " AND EXISTS (SELECT id FROM %i WHERE id = %d AND claim_token = %s AND status = 'claimed' AND claimed_at > %s)", self::queue_table(), $queue_id, $token, gmdate( 'Y-m-d H:i:s', time() - self::QUEUE_LEASE ) );
		}
		$fence .= $wpdb->prepare( " AND (s.source NOT LIKE %s OR EXISTS (SELECT ID FROM {$wpdb->posts} WHERE ID = CAST(SUBSTRING(s.source, 6) AS UNSIGNED) AND post_status = %s AND post_password = %s))", 'post:%', 'publish', '' );
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (string_id, language, translated, status, updated_at)
				SELECT s.id, %s, %s, %s, %s FROM {$strings} s WHERE s.id = %d {$fence}
				ON DUPLICATE KEY UPDATE
				translated = CASE WHEN status = 'human' AND VALUES(status) = 'auto' THEN translated ELSE VALUES(translated) END,
				updated_at = CASE WHEN status = 'human' AND VALUES(status) = 'auto' THEN updated_at ELSE VALUES(updated_at) END,
				status = CASE WHEN status = 'human' AND VALUES(status) = 'auto' THEN status ELSE VALUES(status) END",
				$language, $translated, $status, gmdate( 'Y-m-d H:i:s' ), $string_id
			)
		);
		if ( false === $result ) {
			throw new RuntimeException( __( '译文保存失败，请检查数据库后重试。', 'lingora' ) );
		}
		// A repeated identical human save succeeds; affected_rows alone cannot express this.
		$saved = $wpdb->get_row( $wpdb->prepare( "SELECT t.status, t.translated FROM {$table} t INNER JOIN {$strings} s ON s.id = t.string_id WHERE t.string_id = %d AND t.language = %s", $string_id, $language ) );
		if ( '' !== $wpdb->last_error ) {
			throw new RuntimeException( __( '无法确认译文保存结果，请重试。', 'lingora' ) );
		}
		$persisted = $saved && $saved->status === $status && $saved->translated === $translated;
		if ( $persisted && 'human' === $status ) {
			if ( false === $wpdb->delete( self::queue_table(), array( 'string_id' => $string_id, 'language' => $language ), array( '%d', '%s' ) ) ) {
				throw new RuntimeException( __( '译文已保存，但待译任务清理失败，请重试。', 'lingora' ) );
			}
		}
		if ( $persisted ) {
			// 译文跨页面共享（页眉、页脚、菜单），任何一条变化都让全部页面缓存失效。
			Lingora_Page_Cache::invalidate();
		}
		return (bool) $persisted;
	}

	public function queue( int $string_id, string $language, string $context = 'html', string $source = '', bool $manual = false ): bool {
		global $wpdb;
		$this->forget();
		$table = self::queue_table();
		$strings = self::strings_table();
		$trans = self::translations_table();
		$result = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$table} (string_id, language, context, source, manual, attempts, status, created_at)
			SELECT s.id, %s, s.context, s.source, %d, 0, 'pending', %s FROM {$strings} s
			LEFT JOIN {$trans} t ON t.string_id = s.id AND t.language = %s
			WHERE s.id = %d AND (t.id IS NULL OR (t.translated = '' AND t.status <> 'human'))",
			$language, (int) $manual, gmdate( 'Y-m-d H:i:s' ), $language, $string_id
		) );
		if ( false === $result ) {
			throw new RuntimeException( __( '待译任务保存失败，请检查数据库后重试。', 'lingora' ) );
		}
		if ( $result > 0 ) {
			return true;
		}
		if ( ! $manual ) {
			return false;
		}
		// Only an explicit request revives a terminal failure; normal page views never reset retries.
		$revived = $wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET manual = 1, attempts = 0, status = 'pending', claim_token = '', claimed_at = NULL, available_at = NULL, last_error = NULL
			WHERE string_id = %d AND language = %s AND status = 'failed'
			AND EXISTS (SELECT id FROM {$strings} WHERE id = %d)
			AND NOT EXISTS (SELECT id FROM {$trans} WHERE string_id = %d AND language = %s AND (status = 'human' OR translated <> ''))",
			$string_id, $language, $string_id, $string_id, $language
		) );
		$promoted = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET manual = 1 WHERE string_id = %d AND language = %s AND manual = 0", $string_id, $language ) );
		if ( false === $revived || false === $promoted ) {
			throw new RuntimeException( __( '待译任务更新失败，请重试。', 'lingora' ) );
		}
		return $revived > 0 || $promoted > 0;
	}

	public function queue_manual( int $string_id, string $language, string $context = 'html', string $source = '' ): bool {
		return $this->queue( $string_id, $language, $context, $source, true );
	}

	/**
	 * 一次性把缺失译文的原文加入自动队列；已在队列或已有译文的条目由 SQL 跳过。
	 *
	 * @param list<int> $string_ids
	 */
	public function queue_many( array $string_ids, string $language ): int {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $string_ids ) ) ) );
		if ( ! $ids ) {
			return 0;
		}
		global $wpdb;
		$this->forget();
		$table   = self::queue_table();
		$strings = self::strings_table();
		$trans   = self::translations_table();
		$queued  = 0;
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			$ids_sql = implode( ',', $chunk );
			$result  = $wpdb->query( $wpdb->prepare(
				"INSERT IGNORE INTO {$table} (string_id, language, context, source, manual, attempts, status, created_at)
				SELECT s.id, %s, s.context, s.source, 0, 0, 'pending', %s FROM {$strings} s
				LEFT JOIN {$trans} t ON t.string_id = s.id AND t.language = %s
				WHERE s.id IN ({$ids_sql}) AND (t.id IS NULL OR (t.translated = '' AND t.status <> 'human'))",
				$language, gmdate( 'Y-m-d H:i:s' ), $language
			) );
			if ( false === $result ) {
				throw new RuntimeException( __( '待译任务保存失败，请检查数据库后重试。', 'lingora' ) );
			}
			$queued += (int) $result;
		}
		return $queued;
	}

	public function request_manual( string $language ): int {
		global $wpdb;
		$this->forget();
		$table = self::queue_table();
		$result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET manual = 1, attempts = CASE WHEN status = 'failed' THEN 0 ELSE attempts END, available_at = CASE WHEN status = 'failed' THEN NULL ELSE available_at END, last_error = CASE WHEN status = 'failed' THEN NULL ELSE last_error END, status = 'pending' WHERE language = %s AND (status = 'failed' OR (status = 'pending' AND manual = 0))", $language ) );
		if ( false === $result ) {
			throw new RuntimeException( __( '无法请求手动处理队列，请重试。', 'lingora' ) );
		}
		return (int) $result;
	}

	/** Claim one homogeneous batch. The conditional UPDATE is the concurrency boundary. */
	public function claim_queue( int $limit = 12, bool $include_automatic = true ): array {
		global $wpdb;
		$this->forget();
		$table = self::queue_table();
		$now = gmdate( 'Y-m-d H:i:s' );
		$expired = gmdate( 'Y-m-d H:i:s', time() - self::QUEUE_LEASE );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'failed', claim_token = '', claimed_at = NULL, last_error = %s WHERE status = 'claimed' AND claimed_at <= %s AND attempts >= 5", __( '任务租约到期，已达到重试上限。', 'lingora' ), $expired ) );
		$ready = $wpdb->prepare( "attempts < 5 AND ((status = 'pending' AND (available_at IS NULL OR available_at <= %s)) OR (status = 'claimed' AND claimed_at <= %s))", $now, $expired );
		if ( ! $include_automatic ) {
			$ready .= ' AND manual = 1';
		}
		$first = $wpdb->get_row( "SELECT language, context FROM {$table} WHERE {$ready} ORDER BY id ASC LIMIT 1" );
		if ( ! $first ) {
			return array();
		}
		$group = $wpdb->prepare( ' AND language = %s AND context = %s', $first->language, $first->context );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE {$ready} {$group} ORDER BY id ASC LIMIT %d", max( 1, min( 40, $limit ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$ids_sql = implode( ',', array_map( 'intval', $ids ) );
		$token = wp_generate_uuid4();
		$result = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'claimed', claim_token = %s, claimed_at = %s, attempts = attempts + 1 WHERE id IN ({$ids_sql}) AND {$ready}", $token, $now ) );
		if ( false === $result ) {
			throw new RuntimeException( __( '无法领取待译任务，请检查数据库后重试。', 'lingora' ) );
		}
		return $wpdb->get_results( $wpdb->prepare( 'SELECT q.*, s.original, s.source AS original_source, s.context AS original_context FROM %i q LEFT JOIN %i s ON s.id = q.string_id WHERE q.claim_token = %s ORDER BY q.id ASC', $table, self::strings_table(), $token ) ) ?: array();
	}

	/** Optional translated text is persisted under the same live claim fence. */
	public function complete_queue( int $id, string $token, ?string $translated = null ): bool {
		global $wpdb;
		$table = self::queue_table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT string_id, language FROM {$table} WHERE id = %d AND claim_token = %s AND status = 'claimed' AND claimed_at > %s", $id, $token, gmdate( 'Y-m-d H:i:s', time() - self::QUEUE_LEASE ) ) );
		if ( ! $row || '' === $token ) {
			return false;
		}
		$saved = null === $translated || $this->write_translation( (int) $row->string_id, $row->language, $translated, 'auto', $id, $token );
		$this->forget();
		$removed = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id = %d AND claim_token = %s AND status = 'claimed' AND claimed_at > %s", $id, $token, gmdate( 'Y-m-d H:i:s', time() - self::QUEUE_LEASE ) ) );
		return $saved && $removed > 0;
	}

	/**
	 * 交还时间预算内来不及处理的领取，并退回领取时计入的尝试次数，
	 * 避免这些任务白等 15 分钟租约到期、又平白消耗一次重试机会。
	 *
	 * @param list<int> $ids
	 */
	public function release_queue( array $ids, string $token ): void {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids || '' === $token ) {
			return;
		}
		global $wpdb;
		$this->forget();
		$table   = self::queue_table();
		$ids_sql = implode( ',', $ids );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'pending', claim_token = '', claimed_at = NULL, attempts = CASE WHEN attempts > 0 THEN attempts - 1 ELSE 0 END WHERE id IN ({$ids_sql}) AND claim_token = %s AND status = 'claimed'", $token ) );
	}

	public function fail_queue( int $id, string $token, string $error ): bool {
		global $wpdb;
		$this->forget();
		$table = self::queue_table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT attempts FROM {$table} WHERE id = %d AND claim_token = %s AND status = 'claimed'", $id, $token ) );
		if ( ! $row || '' === $token ) {
			return false;
		}
		$attempts = (int) $row->attempts;
		$result = $wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET status = %s, claim_token = '', claimed_at = NULL, available_at = %s, last_error = %s WHERE id = %d AND claim_token = %s AND status = 'claimed' AND claimed_at > %s",
			$attempts >= 5 ? 'failed' : 'pending', gmdate( 'Y-m-d H:i:s', time() + 60 * ( 2 ** max( 0, min( 3, $attempts - 1 ) ) ) ),
			Lingora_Text::substring( sanitize_text_field( $error ), 0, 1000 ), $id, $token, gmdate( 'Y-m-d H:i:s', time() - self::QUEUE_LEASE )
		) );
		return $result > 0;
	}

	public function queue_status(): array {
		global $wpdb;
		$table = self::queue_table();
		$now = gmdate( 'Y-m-d H:i:s' );
		$expired = gmdate( 'Y-m-d H:i:s', time() - self::QUEUE_LEASE );
		$conditions = array(
			'pending' => $wpdb->prepare( "(status = 'pending' AND (available_at IS NULL OR available_at <= %s)) OR (status = 'claimed' AND claimed_at <= %s AND attempts < 5)", $now, $expired ),
			'delayed' => $wpdb->prepare( "status = 'pending' AND available_at > %s", $now ),
			'claimed' => $wpdb->prepare( "status = 'claimed' AND claimed_at > %s", $expired ),
			'failed' => $wpdb->prepare( "status = 'failed' OR (status = 'claimed' AND claimed_at <= %s AND attempts >= 5)", $expired ),
			'manual' => "manual = 1 AND status = 'pending'",
		);
		$out = array();
		foreach ( $conditions as $key => $condition ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name comes from the static WordPress prefix helper; all values are prepared above.
			$value = $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$condition}" );
			if ( '' !== $wpdb->last_error ) { throw new RuntimeException( __( '无法读取队列状态，请检查数据库。', 'lingora' ) ); }
			$out[ $key ] = (int) $value;
		}
		$out['oldest'] = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(created_at) FROM %i WHERE status = %s', $table, 'pending' ) );
		return $out;
	}

	/** Stop work for a withdrawn source without deleting its saved translations. */
	public function remove_source( string $source ): void {
		global $wpdb;
		// 草稿每次保存都会走到这里，页面缓存交给 transition_post_status 处理，避免误清。
		$this->forget();
		$strings = self::strings_table();
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$strings} WHERE source = %s", $source ) );
		$wpdb->delete( self::queue_table(), array( 'source' => $source ), array( '%s' ) );
		foreach ( array_chunk( $ids, 100 ) as $chunk ) {
			$ids_sql = implode( ',', array_map( 'intval', $chunk ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE string_id IN ({$ids_sql})", self::queue_table() ) );
		}
	}

	/** @return array{strings:int, translations:int, human:int, auto:int, queued:int, failed:int} */
	public function stats(): array {
		global $wpdb;
		$queue = $this->queue_status();
		return array(
			'strings'      => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::strings_table() ) ),
			'translations' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::translations_table() ) ),
			'human'        => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', self::translations_table(), 'human' ) ),
			'auto'         => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', self::translations_table(), 'auto' ) ),
			'queued'       => $queue['pending'] + $queue['delayed'] + $queue['claimed'],
			'failed'       => $queue['failed'],
		);
	}

	/**
	 * @return array{items: list<object>, total: int}
	 */
	public function search_strings( string $search, string $language, int $page = 1, int $per_page = 20, string $status = '', string $kind = '' ): array {
		global $wpdb;
		$per_page      = max( 1, min( 100, $per_page ) );
		$offset        = max( 0, ( $page - 1 ) * $per_page );
		$strings_table = self::strings_table();
		$trans_table   = self::translations_table();

		$where  = array( '1=1' );
		$params = array();

		if ( '' !== $search ) {
			$where[]  = '(s.original LIKE %s OR t.translated LIKE %s)';
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$params[] = $like;
			$params[] = $like;
		}

		if ( 'slug' === $kind ) {
			$where[]  = 's.context = %s';
			$params[] = 'slug';
		} elseif ( 'text' === $kind ) {
			$where[]  = 's.context <> %s';
			$params[] = 'slug';
		}

		if ( 'missing' === $status ) {
			$where[] = '(t.id IS NULL OR t.translated = \'\')';
		} elseif ( 'auto' === $status ) {
			$where[]  = 't.status = %s';
			$params[] = 'auto';
		} elseif ( 'human' === $status ) {
			$where[]  = 't.status = %s';
			$params[] = 'human';
		}

		$where_sql = implode( ' AND ', $where );
		$from_sql  = "FROM {$strings_table} s LEFT JOIN {$trans_table} t ON t.string_id = s.id AND t.language = %s";

		$count_sql    = "SELECT COUNT(*) {$from_sql} WHERE {$where_sql}";
		$count_params = array_merge( array( $language ), $params );
		$total        = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, ...$count_params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$item_sql    = "SELECT s.id, s.hash, s.original, s.context, s.created_at, t.translated, t.status {$from_sql} WHERE {$where_sql} ORDER BY s.id DESC LIMIT %d OFFSET %d";
		$item_params = array_merge( array( $language ), $params, array( $per_page, $offset ) );
		$items       = $wpdb->get_results( $wpdb->prepare( $item_sql, ...$item_params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return array(
			'items' => $items ?: array(),
			'total' => $total,
		);
	}

	public function original_for_translation( string $translated, string $language, string $context = 'html' ): string {
		global $wpdb;
		$key = $context . '|' . $language . '|' . $translated;
		if ( ! array_key_exists( $key, $this->reverse ) ) {
			// 译文可能碰撞（多个原文同一译文）：按 id 升序取候补，并跳过已撤回来源，
			// 避免反向映射到错误页面或暴露私密内容。
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT s.original, s.source
					FROM %i s
					INNER JOIN %i t ON t.string_id = s.id
					WHERE s.context = %s AND t.language = %s AND t.translated = %s
					ORDER BY s.id ASC
					LIMIT 10",
					self::strings_table(),
					self::translations_table(),
					$context,
					$language,
					$translated
				)
			);
			if ( '' !== $wpdb->last_error ) {
				return '';
			}
			$this->reverse[ $key ] = $rows ?: array();
		}
		foreach ( $this->reverse[ $key ] as $row ) {
			if ( Lingora_Translator::source_is_public( (string) $row->source ) ) {
				return (string) $row->original;
			}
		}
		return '';
	}

	/**
	 * @return list<int>
	 */
	public function post_ids_for_translated_search( string $term, string $language ): array {
		global $wpdb;
		$strings_table = self::strings_table();
		$trans_table   = self::translations_table();
		$like          = '%' . $wpdb->esc_like( $term ) . '%';
		$sources       = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT s.source
				FROM %i s
				INNER JOIN %i t ON t.string_id = s.id
				WHERE t.language = %s AND t.translated LIKE %s AND s.source LIKE %s
				LIMIT 50",
				$strings_table,
				$trans_table,
				$language,
				$like,
				'post:%'
			)
		);
		$ids = array();
		foreach ( $sources as $source ) {
			if ( preg_match( '/^post:(\d+)$/', (string) $source, $match ) ) {
				$ids[] = (int) $match[1];
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * @return list<object{id:int, original:string}>
	 */
	public function missing_for_language( string $language, int $limit = 20 ): array {
		global $wpdb;
		$strings_table = self::strings_table();
		$trans_table   = self::translations_table();
		$limit         = max( 1, min( 100, $limit ) );
		$queue_table   = self::queue_table();
		$rows          = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.original, s.context, s.source
				FROM %i s
				LEFT JOIN %i t ON t.string_id = s.id AND t.language = %s
				WHERE (t.id IS NULL OR (t.translated = '' AND t.status <> 'human'))
				AND NOT EXISTS (SELECT id FROM %i q WHERE q.string_id = s.id AND q.language = %s AND q.status <> 'failed' AND q.manual = 1)
				ORDER BY s.id DESC
				LIMIT %d",
				$strings_table,
				$trans_table,
				$language,
				$queue_table,
				$language,
				$limit
			)
		);
		return $rows ?: array();
	}

	/**
	 * 一次性清理旧版批量翻译留下的两类脏自动译文（绝不碰 human 译文）：
	 * 1. 原文无编号前缀，但译文被误注入 "1. " / "4. " 等序号前缀；
	 * 2. 繁体目标语言下译文与含常见简体字的原文完全一致（被误判为“已是目标语言”原样返回）。
	 */
	public static function cleanup_corrupted_auto_translations(): int {
		if ( '0.0.17' === get_option( 'lingora_cleanup_version' ) ) {
			return 0;
		}
		global $wpdb;
		$strings = self::strings_table();
		$trans   = self::translations_table();
		$bad_ids = array();
		$last_id = 0;
		$zh_hant = array( 'zh-tw', 'zh-hant', 'zh-hk' );
		$simp_re = '/[们这个为与对从进过还没说会时间实现网络节点套餐价格订阅购买设备线路连接测速评测机场优惠码导航教程关于问题结论范围记录协议服务调整账户确认注册后台阅读页面创作热图评选择发动数据载续稳定书写标签类标题链简体繁转换备注显示隐藏设置语言译词库队列扫描缓存更新删除编辑保存取消搜索筛选统计概览详情说明帮助反馈联系欢迎登录退出密码权限安全隐私条款版权声明归档分享赞赏评论回复热门置顶精选专栏合集资源工具插件主题模板配置运行状态错误警告提示成功失败处理加载刷新导出导入同步检查验证测试优化升级维护]/u';

		while ( true ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT t.id, t.language, t.translated, s.original
					FROM %i t
					INNER JOIN %i s ON s.id = t.string_id
					WHERE t.status = 'auto' AND t.id > %d
					ORDER BY t.id ASC
					LIMIT 500",
					$trans,
					$strings,
					$last_id
				)
			);
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $row ) {
				$id         = (int) $row->id;
				$last_id    = $id;
				$original   = (string) $row->original;
				$translated = (string) $row->translated;
				$lang       = strtolower( (string) $row->language );
				$leaked_idx = 1 === preg_match( '/^\s*\d{1,2}\.\s+/u', $translated ) && 1 !== preg_match( '/^\s*\d{1,2}\.\s+/u', $original );
				$untrans_tw = in_array( $lang, $zh_hant, true ) && trim( $translated ) === trim( $original ) && 1 === preg_match( $simp_re, $original );
				if ( $leaked_idx || $untrans_tw ) {
					$bad_ids[] = $id;
				}
			}
		}

		$deleted = 0;
		foreach ( array_chunk( $bad_ids, 200 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The IN clause contains generated %d placeholders only.
			$count = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE status = 'auto' AND id IN ({$placeholders})", array_merge( array( $trans ), $chunk ) ) );
			if ( is_int( $count ) && $count > 0 ) {
				$deleted += $count;
			}
		}
		if ( $deleted > 0 ) {
			Lingora_Page_Cache::invalidate();
		}
		update_option( 'lingora_cleanup_version', '0.0.17', false );
		return $deleted;
	}
}
