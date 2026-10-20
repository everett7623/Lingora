<?php
/**
 * Runtime class loader.
 *
 * 沿用原 Lingora_Plugin 文件头的加载顺序显式引入全部运行时类，不使用自动加载。
 * Lingora_Sitemaps_Provider 继承核心的 WP_Sitemaps_Provider，仍由
 * Lingora_Sitemap::boot_provider() 在站点地图初始化时按需加载。
 *
 * @package Lingora
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once LINGORA_PATH . 'src/Core/class-activator.php';
require_once LINGORA_PATH . 'src/Core/class-deactivator.php';
require_once LINGORA_PATH . 'src/Core/class-options.php';
require_once LINGORA_PATH . 'src/Support/class-text.php';
require_once LINGORA_PATH . 'src/Support/class-content.php';
require_once LINGORA_PATH . 'src/Core/class-db.php';
require_once LINGORA_PATH . 'src/Language/class-flags.php';
require_once LINGORA_PATH . 'src/Language/class-languages.php';
require_once LINGORA_PATH . 'src/AI/class-providers.php';
require_once LINGORA_PATH . 'src/AI/class-ai-client.php';
require_once LINGORA_PATH . 'src/Translation/class-translator.php';
require_once LINGORA_PATH . 'src/Support/class-html.php';
require_once LINGORA_PATH . 'src/Routing/class-rewrite.php';
require_once LINGORA_PATH . 'src/Language/class-detect.php';
require_once LINGORA_PATH . 'src/Frontend/class-page-cache.php';
require_once LINGORA_PATH . 'src/Frontend/class-frontend.php';
require_once LINGORA_PATH . 'src/Frontend/class-switcher.php';
require_once LINGORA_PATH . 'src/Routing/class-seo.php';
require_once LINGORA_PATH . 'src/Translation/class-gettext.php';
require_once LINGORA_PATH . 'src/Routing/class-slugs.php';
require_once LINGORA_PATH . 'src/Routing/class-sitemap.php';
require_once LINGORA_PATH . 'src/Routing/class-search.php';
require_once LINGORA_PATH . 'src/Integration/class-woocommerce.php';
require_once LINGORA_PATH . 'src/Translation/class-scanner.php';
require_once LINGORA_PATH . 'src/Rest/class-rest.php';
require_once LINGORA_PATH . 'src/Frontend/class-editor.php';
require_once LINGORA_PATH . 'src/Admin/class-admin.php';
require_once LINGORA_PATH . 'src/Core/class-plugin.php';
