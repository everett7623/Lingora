# Lingora 项目结构优化方案

状态：第一阶段已执行（纯结构重排）\
记录日期：2026-10-16  
适用版本：0.0.11

## 目标

- 按职责整理 PHP 运行时代码，降低 `includes/` 平铺带来的维护成本。
- 分离 PHP、模板、项目自有静态资源和第三方静态资源。
- 保持现有类名、Hook、数据库结构、REST 契约和用户可见行为不变。
- 保持发布包可复现，并继续生成顶层目录为 `lingora/` 的安装 ZIP。

## 非目标

- 不引入 Composer、namespace、DI 容器或新的构建工具。
- 不拆分类内部业务逻辑，不重写现有功能。
- 不在本次结构调整中拆分 `admin.js` 等大文件。
- 不修改版本号、数据库 schema 或 WordPress 配置项。
- 不借机处理与目录结构无关的代码风格问题。

## 当前问题

1. `includes/` 平铺 28 个类，Core、AI、翻译、路由、前端等职责混在同一级。
2. `admin/` 同时包含 PHP 类、模板、CSS 和 JavaScript。
3. `public/` 实际是前端资源目录，并非 Web 根目录，语义不够准确。
4. `public/vendor/flag-icons/` 包含约 270 个文件，显著干扰主项目结构浏览。
5. `includes/class-plugin.php` 手工加载所有服务；新增或移动类时容易漏改路径。

## 目标结构

```text
Lingora/
├── lingora.php
├── uninstall.php
├── src/
│   ├── bootstrap.php
│   ├── Core/
│   ├── Support/
│   ├── Admin/
│   ├── AI/
│   ├── Translation/
│   ├── Language/
│   ├── Routing/
│   ├── Frontend/
│   ├── Rest/
│   └── Integration/
├── templates/
│   └── admin/
├── assets/
│   ├── css/
│   ├── js/
│   ├── images/
│   └── vendor/
│       └── flag-icons/
├── languages/
├── tests/
├── tools/
├── docs/
├── readme.txt
├── README.md
└── LICENSE
```

## PHP 文件映射

文件仅移动，不修改现有类名。

| 目标目录 | 原文件 |
|---|---|
| `src/Core/` | `class-plugin.php`、`class-activator.php`、`class-deactivator.php`、`class-options.php`、`class-db.php` |
| `src/Support/` | `class-text.php`、`class-content.php`、`class-html.php` |
| `src/Admin/` | `admin/class-admin.php` |
| `src/AI/` | `class-providers.php`、`class-ai-client.php` |
| `src/Translation/` | `class-translator.php`、`class-scanner.php`、`class-gettext.php` |
| `src/Language/` | `class-languages.php`、`class-flags.php`、`class-detect.php` |
| `src/Routing/` | `class-rewrite.php`、`class-slugs.php`、`class-seo.php`、`class-sitemap.php`、`class-sitemaps-provider.php`、`class-search.php` |
| `src/Frontend/` | `class-frontend.php`、`class-switcher.php`、`class-editor.php`、`class-page-cache.php`（0.0.11 新增） |
| `src/Rest/` | `class-rest.php` |
| `src/Integration/` | `class-woocommerce.php` |

`src/bootstrap.php` 负责集中加载以上文件。入口 `lingora.php` 只加载该文件，避免继续在核心协调器中维护长 `require_once` 列表。第一阶段使用显式加载清单，不引入隐式 autoload 行为。`class-sitemaps-provider.php` 继承核心 `WP_Sitemaps_Provider`，仍由 `Lingora_Sitemap::boot_provider()` 按需加载，不进入启动清单。

原 `includes/`、`admin/`、`admin/views/`、`public/` 下的目录守卫 `index.php` 随目录迁移；`src/` 及其每个子目录、`templates/`、`templates/admin/` 都保留同样的守卫文件，`assets/` 与 `languages/` 保持原样。

## 模板与资源映射

| 当前路径 | 目标路径 |
|---|---|
| `admin/views/*.php` | `templates/admin/*.php` |
| `admin/css/admin.css` | `assets/css/admin.css` |
| `admin/js/admin.js` | `assets/js/admin.js` |
| `public/css/frontend-0.0.11.css` | `assets/css/frontend-0.0.11.css` |
| `public/js/editor.js` | `assets/js/editor.js` |
| `public/js/switcher.js` | `assets/js/switcher.js` |
| `assets/icon.svg` | `assets/images/icon.svg` |
| `public/vendor/flag-icons/` | `assets/vendor/flag-icons/` |

## 实施步骤

1. 建立目标目录并通过 Git move 移动文件，保留文件历史。
2. 新增 `src/bootstrap.php`，按当前依赖顺序显式加载所有 PHP 类。
3. 将 `lingora.php` 的入口路径改为 `src/bootstrap.php`。
4. 更新后台模板加载路径、CSS/JS URL、flag 文件路径和 sitemap provider 加载路径。
5. 更新测试中硬编码的资源路径和文件存在性断言。
6. 更新 `tools/release.py` 的运行时目录白名单。
7. 更新现有开发说明中的失效路径；不创建额外说明文档。
8. 执行完整验证，通过后重新生成 `dist/lingora.zip`。

## 必须保持的行为

- 插件激活、停用和卸载 Hook 保持不变。
- `lingora()` 全局函数及 `Lingora_*` 类名保持不变。
- 所有 WordPress Hook 的回调、优先级和注册时机保持不变。
- 管理后台五个页面及模板变量保持不变。
- CSS/JavaScript handle、依赖、版本参数和加载位置保持不变。
- flag URL 仍由插件本地资源提供，并保留缺失 flag 回退行为。
- release ZIP 继续排除 `tests/`、`tools/`、`docs/` 和开发配置。

## 风险与控制

| 风险 | 控制措施 |
|---|---|
| PHP 加载顺序变化导致类不存在 | `bootstrap.php` 沿用现有加载顺序；执行激活和 smoke 测试 |
| 模板路径错误导致后台白屏 | 保留 view 白名单并逐页验证五个后台页面 |
| 静态资源路径错误导致 404 | 检查 enqueue URL，并运行 frontend/switcher 回归测试 |
| flag 目录移动导致图标缺失 | 更新文件存在性检查和 URL 生成逻辑，验证正常及回退图标 |
| 发布包漏文件或多带开发文件 | 更新 allowlist，执行 release manifest 和 ZIP 内容检查 |
| Windows 大小写不敏感掩盖 Linux 问题 | 统一目标目录大小写，并在 ZIP 中校验精确路径 |

## 验证清单

- [x] 所有生产 PHP 文件执行语法检查。
- [x] `admin.js`、`editor.js`、`switcher.js` 和 `playground.mjs` 执行 `node --check`。
- [x] `git diff --check` 通过。
- [x] frontend、URL、API、queue、switcher、cache 和 lifecycle 回归测试通过（WordPress 6.4 / PHP 8.1 与 7.1.3 / PHP 8.5）。
- [x] WordPress 6.4 / PHP 8.1 基线 smoke 测试通过。
- [x] `python tools/release.py --check` 通过。
- [x] 最终 ZIP 只包含允许的运行时文件，且所有条目位于 `lingora/` 下。
- [x] 新生成的 `dist/lingora.zip` 可解压且 `ZipFile.testzip()` 无错误；`--zip` 安装后 smoke 与 cache 回归通过。

## 回滚方案

若验证失败，仅回退本次目录移动、路径引用、`src/bootstrap.php` 和 release allowlist；不修改测试期望来迁就错误实现。旧版 `dist/lingora.zip` 在全部验证通过前不替换。

## 待确认事项

- 是否按本方案执行第一阶段的纯结构重排。
- 是否将 `admin.js` 拆分作为后续独立任务处理；默认本次不拆分。
- 是否在后续版本单独评估 Composer PSR-4 和 namespace；默认本次不引入。
