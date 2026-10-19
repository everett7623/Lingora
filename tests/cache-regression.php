<?php
/** 访客零等待、译文页面缓存、队列吞吐与查询上限回归，只在一次性 WASM 站点中运行。 */
require '/wordpress/wp-load.php';
global $wpdb;
$checks = array();
function lingora_cache_check( bool $pass, string $label, mixed $detail = null ): void {
	$GLOBALS['checks'][] = array( 'check' => $label, 'pass' => $pass );
	if ( ! $pass ) { echo 'FAIL: ' . $label . ' ' . wp_json_encode( $detail ) . "\n"; }
}
/** 同一测试进程里共享 25 秒队列预算；WASM 中 SQLite 较慢，每段排空前重置。 */
function lingora_cache_drain(): int {
	$spent = new ReflectionProperty( Lingora_Translator::class, 'spent' );
	$total = 0;
	for ( $i = 0; $i < 30; $i++ ) {
		$spent->setValue( lingora()->translator, 0.0 );
		$done = lingora()->translator->process_queue();
		$total += $done;
		if ( 0 === $done ) { break; }
	}
	return $total;
}
function lingora_cache_requests(): int {
	return count( $GLOBALS['lingora_fixture_requests'] );
}
function lingora_cache_page( array $texts ): string {
	$body = '';
	foreach ( $texts as $text ) { $body .= '<p>' . esc_html( $text ) . '</p>'; }
	return '<!doctype html><html><head><title>Cache fixture</title></head><body>' . $body . '</body></html>';
}

$db         = lingora()->db;
$options    = lingora()->options;
$cache      = lingora()->page_cache;
$translator = lingora()->translator;
$ai         = array( 'provider_id' => 'custom', 'api_key' => 'test-cache-secret', 'base_url' => 'https://fixtures.lingora.invalid/v1', 'model' => 'fixture-model' );
$options->save_languages( array(
	array( 'code' => 'en', 'name' => 'English', 'native' => 'English', 'locale' => 'en_US', 'enabled' => true, 'is_default' => true ),
	array( 'code' => 'de', 'name' => 'German', 'native' => 'Deutsch', 'locale' => 'de_DE', 'enabled' => true, 'is_default' => false ),
) );
$options->update( array( 'auto_translate' => true, 'translate_on_fly' => false, 'ai_consent' => false, 'detect_browser' => false, 'translate_slugs' => true, 'translate_gettext' => true, 'scan_published' => true, 'page_cache' => true, 'exclude_paths' => '/wp-admin,/wp-login.php,/feed', 'ai' => $ai ) );
if ( defined( 'WP_CACHE' ) && WP_CACHE ) {
	add_filter( 'lingora_page_cache_enabled', '__return_true' );
}
$wpdb->query( 'DELETE FROM ' . Lingora_Db::queue_table() );
$wpdb->query( 'DELETE FROM ' . Lingora_Db::pages_table() );

// 默认值与一次性迁移。
$defaults = Lingora_Options::defaults();
lingora_cache_check( false === $defaults['translate_on_fly'] && true === $defaults['page_cache'], 'visitor-blocking AI is off and page cache is on by default' );
$stored                     = get_option( Lingora_Options::SETTINGS_KEY );
$stored['translate_on_fly'] = true;
update_option( Lingora_Options::SETTINGS_KEY, $stored, false );
update_option( 'lingora_perf_version', '0.0.10', false );
Lingora_Options::migrate_performance();
lingora_cache_check( false === get_option( Lingora_Options::SETTINGS_KEY )['translate_on_fly'], 'upgrade turns synchronous translation off once' );
$options->update( array( 'translate_on_fly' => true ) );
Lingora_Options::migrate_performance();
lingora_cache_check( true === $options->get( 'translate_on_fly' ), 'later manual opt-in survives the migration' );
$options->update( array( 'translate_on_fly' => false ) );
lingora_cache_check( Lingora_Db::DB_VERSION === get_option( 'lingora_db_version' ) && in_array( Lingora_Db::pages_table(), $wpdb->get_col( 'SHOW TABLES' ), true ), 'schema migration creates the page cache table' );

// 匿名访客的公开目标语言页面。
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET    = array();
$_COOKIE = array();
wp_set_current_user( 0 );
$page_id = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Cache fixture', 'post_name' => 'cache-fixture', 'post_status' => 'publish', 'post_content' => 'Cache fixture body' ) );
$GLOBALS['wp_query']         = new WP_Query( array( 'page_id' => $page_id ) );
$GLOBALS['wp_the_query']     = $GLOBALS['wp_query'];
$GLOBALS['lingora_language'] = 'de';
$texts = array();
for ( $i = 0; $i < 30; $i++ ) { $texts[] = 'Cached paragraph ' . $i . ' for anonymous visitors'; }
$html = lingora_cache_page( $texts );
lingora_cache_check( Lingora_Content::can_collect_request(), 'fixture request is anonymous and public' );

// AI 未授权：缺失文案不会再变化，页面可按现状缓存。
lingora_cache_check( null === $cache->prepare(), 'cold cache misses' );
$requests = lingora_cache_requests();
$queries  = $wpdb->num_queries;
$out      = lingora()->frontend->translate_html( $html );
$queries  = $wpdb->num_queries - $queries;
lingora_cache_check( $queries <= 15, 'first visit batches string inserts, queueing and cache write', $queries );
lingora_cache_check( $requests === lingora_cache_requests(), 'rendering never calls AI without consent' );
lingora_cache_check( 30 <= $db->queue_status()['pending'], 'missing strings are queued in one batch', $db->queue_status() );
$queries = $wpdb->num_queries;
$hit     = $cache->prepare();
lingora_cache_check( $hit === $out, 'repeat visit is served from the page cache' );
lingora_cache_check( $wpdb->num_queries - $queries <= 3, 'cache hit needs at most three queries', $wpdb->num_queries - $queries );

// 绕过规则。
wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
lingora_cache_check( null === $cache->prepare() && false === $cache->store( $out ), 'logged-in users bypass the cache' );
wp_set_current_user( 0 );
$_GET = array( 'utm_source' => 'newsletter' );
lingora_cache_check( null === $cache->prepare(), 'query strings bypass the cache' );
$_GET = array();
$_COOKIE['comment_author_' . md5( 'fixture' )] = 'Alice';
lingora_cache_check( null === $cache->prepare() && ! Lingora_Content::can_collect_request(), 'commenter cookies block caching and collection' );
$_COOKIE = array( 'wp-postpass_' . md5( 'fixture' ) => 'hash' );
lingora_cache_check( null === $cache->prepare(), 'post password cookies bypass the cache' );
$_COOKIE = array( 'woocommerce_items_in_cart' => '1', 'wp_woocommerce_session_' . md5( 'fixture' ) => 'guest' );
lingora_cache_check( null === $cache->prepare(), 'cart and session cookies bypass the cache' );
$_COOKIE = array( '_ga' => 'GA1.1.123', Lingora_Detect::COOKIE => 'de' );
lingora_cache_check( null !== $cache->prepare(), 'analytics and language cookies still use the cache' );
$_COOKIE        = array( 'wmc_current_currency' => 'EUR' );
$currency_rule  = static fn( array $prefixes ): array => array_merge( $prefixes, array( 'wmc_' ) );
add_filter( 'lingora_page_cache_bypass_cookies', $currency_rule );
lingora_cache_check( null === $cache->prepare(), 'sites can add bypass cookie prefixes' );
remove_filter( 'lingora_page_cache_bypass_cookies', $currency_rule );
$_COOKIE = array();
$GLOBALS['lingora_language'] = 'en';
lingora_cache_check( null === $cache->prepare(), 'default language pages are not cached by Lingora' );
$GLOBALS['lingora_language'] = 'de';
add_filter( 'lingora_page_cache_enabled', '__return_false', 20 );
lingora_cache_check( null === $cache->prepare(), 'filter can disable the page cache' );
remove_filter( 'lingora_page_cache_enabled', '__return_false', 20 );
$options->update( array( 'page_cache' => false ) );
lingora_cache_check( null === $cache->prepare(), 'setting can disable the page cache' );
$options->update( array( 'page_cache' => true ) );

// 失效规则。
$render = static function () use ( $cache, $html ): ?string {
	$cache->prepare();
	lingora()->frontend->translate_html( $html );
	return $cache->prepare();
};
lingora_cache_check( null !== $render(), 'page is cached again after settings change' );
$string = $db->get_string_by_hash( $db->hash( $texts[0] ) );
$db->save_translation( (int) $string->id, 'de', 'Menschliche Übersetzung', 'human' );
lingora_cache_check( null === $cache->prepare(), 'translation write invalidates cached pages' );
$fresh = $render();
// libxml 把非 ASCII 字符序列化为实体（&Uuml;），按解码后的文本比较。
lingora_cache_check( is_string( $fresh ) && str_contains( html_entity_decode( $fresh, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 'Menschliche Übersetzung' ), 'next visit caches the new translation', is_string( $fresh ) ? substr( $fresh, 0, 200 ) : $fresh );
lingora_cache_check( is_string( $fresh ) && str_starts_with( $fresh, '<!DOCTYPE html>' ) && ! str_contains( $fresh, '<?xml' ), 'translated output keeps the doctype and drops the libxml encoding hint', is_string( $fresh ) ? substr( $fresh, 0, 80 ) : $fresh );
wp_update_post( array( 'ID' => $page_id, 'post_content' => 'Changed fixture body' ) );
lingora_cache_check( null === $cache->prepare(), 'published post update invalidates cached pages' );
$render();
do_action( 'wp_update_nav_menu', 1 );
lingora_cache_check( null === $cache->prepare(), 'menu update invalidates cached pages' );
$render();
update_option( 'blogname', 'Lingora cache ' . wp_generate_uuid4() );
lingora_cache_check( null === $cache->prepare(), 'site title change invalidates cached pages' );
$cache->prepare();
Lingora_Page_Cache::invalidate();
lingora()->frontend->translate_html( $html );
lingora_cache_check( null === $cache->prepare(), 'change during rendering is never stored as current' );
lingora()->frontend->translate_html( $html, PHP_OUTPUT_HANDLER_FINAL );
lingora_cache_check( null === $cache->prepare(), 'partial flushed output is not cached' );
if ( http_response_code( 404 ) !== false && 404 === http_response_code() ) {
	$cache->prepare();
	lingora()->frontend->translate_html( $html );
	lingora_cache_check( null === $cache->prepare(), 'non-200 responses are not cached' );
	http_response_code( 200 );
}

// 授权 AI 后：访客仍不等待；有待译内容时禁止外部缓存固化半成品。
$options->update( array( 'ai_consent' => true ) );
$pending_texts = array();
for ( $i = 0; $i < 20; $i++ ) { $pending_texts[] = 'Pending paragraph ' . $i . ' awaiting background work'; }
$cache->prepare();
wp_clear_scheduled_hook( 'lingora_run_queue' );
$requests = lingora_cache_requests();
lingora()->frontend->translate_html( lingora_cache_page( $pending_texts ) );
lingora_cache_check( $requests === lingora_cache_requests(), 'consented visitor request still sends no AI request' );
lingora_cache_check( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE, 'pending translations mark the page DONOTCACHEPAGE' );
lingora_cache_check( null === $cache->prepare(), 'pages with pending work are not cached' );
$translator->kick_queue();
lingora_cache_check( false !== wp_next_scheduled( 'lingora_run_queue' ), 'new work kicks a background run after the response' );
$options->update( array( 'translate_on_fly' => true, 'on_fly_limit' => 3 ) );
$sync_texts = array( 'Opt in sync one', 'Opt in sync two', 'Opt in sync three', 'Opt in sync four' );
$requests   = lingora_cache_requests();
$sync       = lingora()->frontend->translate_html( lingora_cache_page( $sync_texts ) );
lingora_cache_check( 1 === lingora_cache_requests() - $requests && 3 === substr_count( $sync, '[fixture]' ), 'explicit opt-in keeps bounded synchronous translation' );
$options->update( array( 'translate_on_fly' => false ) );

// 队列吞吐、续排与按字节切批。
$wpdb->query( 'DELETE FROM ' . Lingora_Db::queue_table() );
$batch_texts = array();
for ( $i = 0; $i < 30; $i++ ) { $batch_texts[] = 'Throughput string ' . $i . ' for the worker'; }
$translator->enqueue_originals( $batch_texts, 'de', 'post:' . $page_id );
$spent = new ReflectionProperty( Lingora_Translator::class, 'spent' );
$spent->setValue( $translator, 0.0 );
$requests = lingora_cache_requests();
$done     = $translator->process_queue();
lingora_cache_check( 30 === $done && 3 === lingora_cache_requests() - $requests, 'one worker run drains more than twelve strings', array( $done, lingora_cache_requests() - $requests ) );
$more = array();
for ( $i = 0; $i < 30; $i++ ) { $more[] = 'Continuation string ' . $i . ' for the worker'; }
$translator->enqueue_originals( $more, 'de', 'post:' . $page_id );
wp_clear_scheduled_hook( 'lingora_run_queue' );
$spent->setValue( $translator, 0.0 );
$done = $translator->process_queue( 1 );
lingora_cache_check( 12 === $done && false !== wp_next_scheduled( 'lingora_run_queue' ), 'unfinished work reschedules itself', $done );
lingora_cache_drain();
$wpdb->query( 'DELETE FROM ' . Lingora_Db::queue_table() );
$long = array();
foreach ( array( 'Alpha', 'Bravo', 'Charlie' ) as $word ) { $long[] = trim( str_repeat( $word . ' long paragraph segment. ', 100 ) ); }
$translator->enqueue_originals( $long, 'de', 'post:' . $page_id );
$requests = lingora_cache_requests();
$spent->setValue( $translator, 0.0 );
$done = $translator->process_queue();
lingora_cache_check( 3 === $done && 3 === lingora_cache_requests() - $requests, 'long texts are split into separate batches', array( $done, lingora_cache_requests() - $requests ) );

// 全部译完后的稳态查询：先让页面文案重新入队并排空，再测一次渲染。
lingora()->frontend->translate_html( $html );
lingora_cache_drain();
$queries = $wpdb->num_queries;
lingora()->frontend->translate_html( $html );
lingora_cache_check( $wpdb->num_queries - $queries <= 5, 'translated page renders with a handful of queries', $wpdb->num_queries - $queries );

// gettext：每个请求只预加载一次；译文输出不会被当作新原文再次采集。
$GLOBALS['wp_actions']['wp'] = 1;
$gettext_texts = array();
for ( $i = 0; $i < 40; $i++ ) { $gettext_texts[] = 'Theme gettext label ' . $i; }
$request = static function () use ( $translator, $options, $gettext_texts ): array {
	global $wpdb;
	$gettext = new Lingora_Gettext( $translator, lingora()->languages, $options );
	$queries = $wpdb->num_queries;
	$outputs = array();
	foreach ( $gettext_texts as $text ) { $outputs[] = $gettext->gettext( $text, $text, 'cache-fixture-theme' ); }
	// 生产中由 shutdown 钩子调用：新文案在请求结束时批量入库入队。
	$gettext->flush();
	return array( $wpdb->num_queries - $queries, $outputs );
};
[ $first_queries ] = $request();
lingora_cache_check( $first_queries <= 8, 'first sighting of forty gettext strings is collected in one batch', $first_queries );
[ $queued_queries ] = $request();
lingora_cache_check( $queued_queries <= 2, 'queued gettext strings cost one preload query per request', $queued_queries );
lingora_cache_drain();
[ $translated_queries, $outputs ] = $request();
lingora_cache_check( $translated_queries <= 2 && str_starts_with( $outputs[0], '[fixture]' ), 'translated gettext strings come from the preload', array( $translated_queries, $outputs[0] ) );
lingora()->frontend->translate_html( lingora_cache_page( array( $outputs[0] ) ) );
lingora_cache_check( Lingora_Gettext::is_output( $outputs[0] ) && null === $db->get_string_by_hash( $db->hash( $outputs[0] ) ), 'gettext output is not collected again as source text' );

// slug：纯数字段跳过查询，同一请求内重复查询走缓存。
update_option( 'permalink_structure', '/%year%/%monthnum%/%postname%/' );
$posts = array();
for ( $i = 0; $i < 20; $i++ ) { $posts[] = wp_insert_post( array( 'post_title' => 'Slug fixture ' . $i, 'post_name' => 'slug-fixture-' . $i, 'post_status' => 'publish' ) ); }
_prime_post_caches( $posts );
$queries = $wpdb->num_queries;
foreach ( $posts as $id ) { get_permalink( $id ); }
$per_link = ( $wpdb->num_queries - $queries ) / count( $posts );
lingora_cache_check( $per_link <= 3, 'target-language permalinks need at most three queries each', $per_link );
$queries = $wpdb->num_queries;
foreach ( $posts as $id ) { get_permalink( $id ); }
lingora_cache_check( $wpdb->num_queries - $queries <= 2, 'repeated permalinks reuse request-level lookups', $wpdb->num_queries - $queries );

// 扫描器与前台排版一致；发布后单独预翻译。
$scan_id = wp_insert_post( array( 'post_title' => "Don't panic", 'post_status' => 'publish', 'post_content' => "<!-- wp:paragraph -->\n<p>Don't stop -- it's a \"quoted\" test...</p>\n<!-- /wp:paragraph -->" ) );
lingora_cache_check( false !== wp_next_scheduled( 'lingora_scan_post', array( $scan_id ) ), 'publishing schedules pre-translation of that post' );
lingora()->scanner->scan_post( $scan_id );
$dom = new DOMDocument();
$dom->loadHTML( '<?xml encoding="UTF-8"><body>' . apply_filters( 'the_content', get_post( $scan_id )->post_content ) . '</body>' );
$rendered = trim( $dom->getElementsByTagName( 'p' )->item( 0 )->textContent );
$title    = html_entity_decode( get_the_title( $scan_id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
lingora_cache_check( null !== $db->get_string_by_hash( $db->hash( $rendered ) ), 'scanned content hash matches the rendered paragraph', $rendered );
lingora_cache_check( null !== $db->get_string_by_hash( $db->hash( $title ) ), 'scanned title hash matches the rendered title', $title );

// 排除路径按路径段匹配。
$excluded = new ReflectionMethod( lingora()->frontend, 'is_excluded_path' );
$paths    = array( '/de/feedback/' => false, '/feeding-tips/' => false, '/de/feed/' => true, '/feed' => true, '/de/wp-login.php' => true );
foreach ( $paths as $path => $expected ) {
	$GLOBALS['lingora_raw_path'] = $path;
	lingora_cache_check( $expected === $excluded->invoke( lingora()->frontend ), 'exclude path ' . $path . ( $expected ? ' matches' : ' does not match' ) );
}
$options->update( array( 'exclude_paths' => 'cart' ) );
$GLOBALS['lingora_raw_path'] = '/de/my-cart-page/';
lingora_cache_check( true === $excluded->invoke( lingora()->frontend ), 'rules without a leading slash keep substring matching' );
$options->update( array( 'exclude_paths' => '/wp-admin,/wp-login.php,/feed' ) );
unset( $GLOBALS['lingora_raw_path'] );

// 输出正确性：libxml 的 HTML4 解析不能再吞掉脚本里的结束标签；文本保持 UTF-8。
$script_page = '<!doctype html><html><head><meta charset="UTF-8"><title>Script fixture</title><script data-x="a>b">var tpl = "<div>" + x + "</div>";</script><script type="application/ld+json">{"name":"A </b> B"}</script><style>a:after{content:"</p>"}</style></head><body><p>Grüße 你好 Lingora</p></body></html>';
$rendered    = lingora()->frontend->translate_html( $script_page );
lingora_cache_check( str_contains( $rendered, 'var tpl = "<div>" + x + "</div>";' ) && str_contains( $rendered, '{"name":"A </b> B"}' ) && str_contains( $rendered, 'content:"</p>"' ), 'inline scripts, JSON-LD and styles survive translation unchanged', $rendered );
lingora_cache_check( str_contains( $rendered, 'Grüße 你好 Lingora' ) && ! str_contains( $rendered, '&#20320;' ), 'translated output keeps UTF-8 text instead of entities', $rendered );

lingora()->page_cache->cleanup();
lingora_cache_check( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE version <> %s', Lingora_Db::pages_table(), Lingora_Page_Cache::version() ) ), 'cleanup removes pages from older versions' );
echo wp_json_encode( array( 'suite' => 'cache', 'checks' => $checks ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
exit( in_array( false, array_column( $checks, 'pass' ), true ) ? 1 : 0 );
