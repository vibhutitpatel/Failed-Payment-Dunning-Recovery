# Phase 2 — Free Plugin Foundation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Free plugin `smart-payment-recovery` that activates safely, checks its requirements, creates its versioned tables, grants capabilities, logs with redaction, and shows a capability-gated admin page (Dashboard empty state, Settings, Logs) — with lint, static analysis and unit tests green.

**Architecture:** Thin bootstrap file → own PSR-4 autoloader → `Requirements` gate → `Plugin` builds a small `Container` and calls `register()` on each service. No recovery logic in this phase (Phase 3). Dev tooling lives in a root `composer.json`; the plugin ships with no Composer vendor dir.

**Tech Stack:** PHP 7.4+, WordPress 6.5+, WooCommerce, Composer, PHPUnit 9.6, Brain Monkey 2, PHPCS (WPCS 3 + PHPCompatibilityWP + WooCommerce sniffs), PHPStan with `szepeviktor/phpstan-wordpress` + `php-stubs/woocommerce-stubs`.

**Spec:** `docs/superpowers/specs/2026-11-27-smart-payment-recovery-architecture-design.md` (+ `CLAUDE.md`, `master-prompt.docx` §2, §7–§9, §11, §13, §18 Phase 2).

## Global Constraints

- Plugin slug / folder / text domain: `smart-payment-recovery`; path `plugins/smart-payment-recovery/`.
- Namespace `SmartPaymentRecovery\` → `plugins/smart-payment-recovery/src/`.
- Prefixes: functions/options/hooks/tables/caps `wcspr_`; constants `WCSPR_`; REST `wcspr/v1`.
- Minimums: PHP `7.4`, WP `6.5`. Composer `config.platform.php` = `7.4.33`. PHPCS `testVersion` `7.4-`, `minimum_wp_version` `6.5`.
- Header `Requires Plugins: woocommerce`. **No** `WC requires at least` / `WC tested up to` and **no** HPOS compatibility declaration in Phase 2 (CLAUDE.md rule 10 — declared in Phase 3 after testing).
- WooCommerce Subscriptions absence is a **soft** requirement: plugin loads, shows an admin notice, registers no detection (none exists yet).
- Capability matrix (from `spr-security-requirements`): `wcspr_view_recovery` (administrator, shop_manager, wcspr_support), `wcspr_manage_recovery`, `wcspr_manage_settings`, `wcspr_export_reports` (administrator, shop_manager), `wcspr_view_logs` (administrator; shop_manager only when setting `logs_for_shop_manager` is on).
- Every request value: `wp_unslash()` then a type sanitizer. Escape late. `$wpdb->prepare()` for every query with a variable.
- Logger: strip CR/LF/control chars; redact secrets and card-like numbers always; never log PAN, CVV, tokens, keys.
- Assets enqueued only on the plugin's own admin screen; no inline CSS/JS.
- Never claim absolute security in strings or docs.
- Commit scripts named exactly: `composer lint`, `composer analyze`, `composer test`.
- Branch: work on `feature/phase-2-foundation`, never on `main`. Commit messages follow `wp-dev-skills:wp-github-flow`, ending with the Co-Authored-By line from the session.

## Review Focus

1. WooCommerce deactivated or deleted while our plugin stays active → no fatal on any admin/front request; a notice explains why the plugin is idle. (Test in Task 2.)
2. Network activation on multisite, and a site created afterwards → each site gets its own tables, caps and `wcspr_db_version`. (Test in Task 4.)
3. Activation run twice / upgrade from an older `wcspr_db_version` / tables already partially present → migration is idempotent, version only bumps after success, errors are logged not swallowed. (Test in Task 4.)
4. Log context with nested arrays, objects, `password`/`api_key`/`token` keys, or a 16-digit card number inside a free-text message → all redacted before storage. (Test in Task 6.)
5. Settings submitted with malformed values (retention `0`, `-5`, `99999`, `"abc"`; log level `"trace"`; extra unknown keys) → clamped to range or default, unknown keys dropped, notice shown. (Test in Task 8.)

---

### Task 1: Branch, dev tooling and test harness

**Files:**
- Create: `composer.json`, `phpcs.xml.dist`, `phpstan.neon.dist`, `phpunit.xml.dist`, `tests/bootstrap.php`, `tests/Unit/TestCase.php`, `tests/Unit/SmokeTest.php`, `tests/Integration/bootstrap.php`, `plugins/smart-payment-recovery/src/.gitkeep`
- Modify: `.gitignore` (add `/vendor/`, `/.phpunit.result.cache`, `/build/`)

**Interfaces:**
- Produces: `SmartPaymentRecovery\Tests\Unit\TestCase` (extends PHPUnit `TestCase`, `setUp()` calls `Brain\Monkey\setUp()`, `tearDown()` calls `Brain\Monkey\tearDown()`; stubs `__`, `esc_html__`, `esc_html`, `esc_attr`, `esc_url` as pass-through via `Brain\Monkey\Functions\stubTranslationFunctions()` / `stubEscapeFunctions()`). Every later unit test extends it.

- [ ] **Step 1:** Commit the Phase 1 docs already in the tree on `main` first (`CLAUDE.md`, `docs/`, `scripts/`, `.gitignore`; **not** `master-prompt.docx` unless the user confirms it may be versioned), then `git switch -c feature/phase-2-foundation`.
- [ ] **Step 2:** Write `composer.json`: `require-dev` = `phpunit/phpunit ^9.6`, `brain/monkey ^2.6`, `yoast/phpunit-polyfills`, `squizlabs/php_codesniffer`, `wp-coding-standards/wpcs ^3`, `phpcompatibility/phpcompatibility-wp`, `woocommerce/woocommerce-sniffs`, `dealerdirect/phpcodesniffer-composer-installer`, `phpstan/phpstan`, `szepeviktor/phpstan-wordpress`, `php-stubs/woocommerce-stubs`, `phpstan/extension-installer` (let Composer resolve versions under platform PHP 7.4.33). `autoload-dev` PSR-4: `SmartPaymentRecovery\\` → `plugins/smart-payment-recovery/src/`, `SmartPaymentRecovery\\Tests\\` → `tests/`. Scripts: `lint` = `phpcs`, `lint:fix` = `phpcbf`, `analyze` = `phpstan analyse --memory-limit=1G`, `test` = `phpunit`. Allow the two composer plugins in `config.allow-plugins`.
- [ ] **Step 3:** `phpcs.xml.dist`: rulesets `WordPress-Extra`, `WordPress-Docs`, `WooCommerce-Core`, `PHPCompatibilityWP`; files `plugins/`; exclude `*/vendor/*`, `*/assets/*`; `text_domain` = `smart-payment-recovery`; `prefixes` = `wcspr`, `SmartPaymentRecovery`; `minimum_wp_version` 6.5; `testVersion` 7.4-. Tests directory checked with `WordPress-Extra` minus file-naming rules.
- [ ] **Step 4:** `phpstan.neon.dist`: level 5, paths `plugins/smart-payment-recovery/src`, `scanFiles` the WooCommerce stubs. `phpunit.xml.dist`: suites `unit` (`tests/Unit`, bootstrap `tests/bootstrap.php`) and `integration` (`tests/Integration`); `tests/Integration/bootstrap.php` loads the WP test suite only when `WP_TESTS_DIR` is set; create `tests/Integration/IntegrationTestCase.php` whose `setUp()` calls `markTestSkipped("WP_TESTS_DIR not set")` when WordPress is not loaded, and every integration test extends it.
- [ ] **Step 5:** Write `SmokeTest::test_harness_runs` asserting `true` via the TestCase and that `function_exists('add_action')` is false (Brain Monkey not leaking WP).
- [ ] **Step 6:** Run `composer install`, then `composer test`, `composer lint`, `composer analyze`.
  Expected: tests 1/1 pass (integration suite reports skipped because `WP_TESTS_DIR` unset); lint and analyze report no errors (src empty).
- [ ] **Step 7:** Commit `chore: add dev tooling and test harness`.

### Task 2: Bootstrap, autoloader and requirements gate

**Files:**
- Create: `plugins/smart-payment-recovery/smart-payment-recovery.php`, `plugins/smart-payment-recovery/autoload.php`, `src/Core/Environment.php`, `src/Core/WpEnvironment.php`, `src/Core/Requirements.php`, `src/Admin/RequirementsNotice.php`, `plugins/smart-payment-recovery/readme.txt` (header block only: name, tags, `Requires at least: 6.5`, `Requires PHP: 7.4`, `Stable tag: 0.1.0`, license GPLv2+)
- Test: `tests/Unit/Core/RequirementsTest.php`, `tests/Unit/AutoloaderTest.php`

(All `src/` paths in this plan are under `plugins/smart-payment-recovery/`.)

**Interfaces:**
- Produces:
  - Constants `WCSPR_VERSION` = `'0.1.0'`, `WCSPR_FILE`, `WCSPR_PATH`, `WCSPR_URL`, `WCSPR_MIN_PHP` = `'7.4'`, `WCSPR_MIN_WP` = `'6.5'`.
  - `interface Environment { php_version(): string; wp_version(): string; is_woocommerce_active(): bool; woocommerce_version(): ?string; is_subscriptions_active(): bool; }`
  - `final class Requirements { __construct(Environment $env); hard_failures(): string[]; soft_failures(): string[]; can_boot(): bool; }` — `can_boot()` = no hard failures.
  - `RequirementsNotice::register(): void` hooks `admin_notices`; shows each failure as an escaped `notice-error` (hard) or `notice-warning` (soft), only to users with `activate_plugins`.
- Header: `Plugin Name: Smart Payment Recovery for WooCommerce`, `Version: 0.1.0`, `Requires at least: 6.5`, `Requires PHP: 7.4`, `Requires Plugins: woocommerce`, `Text Domain: smart-payment-recovery`, `License: GPL-2.0-or-later`, `Author`/`Plugin URI` left for the user to fill (no fake values — use the repo URL).

- [ ] **Step 1: Write failing tests** in `RequirementsTest` using a fake `Environment`:
  - `test_boots_when_all_met` → `can_boot()` true, both failure lists empty.
  - `test_php_too_old_is_hard_failure` (`'7.3.33'`) → `can_boot()` false, 1 hard failure.
  - `test_wp_too_old_is_hard_failure` (`'6.4.5'`).
  - `test_woocommerce_inactive_is_hard_failure`.
  - `test_subscriptions_inactive_is_soft_failure` → `can_boot()` true, 1 soft failure.
  - `test_wp_prerelease_version_compares_correctly` (`'6.5-RC1'` counts as met — compare with `version_compare` on the numeric part).
  - `AutoloaderTest::test_loads_class_in_namespace` and `test_ignores_foreign_namespace` and `test_rejects_path_traversal_in_class_name` (`SmartPaymentRecovery\..\..\x` → not loaded, no include attempted).
- [ ] **Step 2:** Run `composer test -- --filter "Requirements|Autoloader"` → FAIL (classes missing).
- [ ] **Step 3:** Implement. `autoload.php` registers one `spl_autoload_register` closure mapping the namespace prefix to `src/`, rejecting class names with characters outside `[A-Za-z0-9_\\]`. `WpEnvironment` uses `PHP_VERSION`, `get_bloginfo('version')`, `class_exists('WooCommerce')` / `WC()->version`, and for WCS **verify the detection class/function in WCS source before choosing** (candidates `WC_Subscriptions`, `wcs_get_subscription`); note the source in the commit message. Main file: define constants, require autoload, on `plugins_loaded` priority 20 build `Requirements(new WpEnvironment())`; if `!can_boot()` register only `RequirementsNotice` and return; else boot `Plugin` (Task 3). Guard against double-load with `if ( defined( 'WCSPR_VERSION' ) ) return;`.
- [ ] **Step 4:** Run the filtered tests → PASS. Run `composer lint` and `composer analyze` → clean.
- [ ] **Step 5:** Commit `feat: add bootstrap, autoloader and requirements gate`.

### Task 3: Container and Plugin service wiring

**Files:**
- Create: `src/Core/Container.php`, `src/Core/Registrable.php`, `src/Core/Plugin.php`
- Modify: `smart-payment-recovery.php` (call `Plugin::instance()->boot($requirements)`)
- Test: `tests/Unit/Core/ContainerTest.php`, `tests/Unit/Core/PluginTest.php`

**Interfaces:**
- Produces:
  - `interface Registrable { public function register(): void; }`
  - `final class Container { set(string $id, callable $factory): void; get(string $id): object; has(string $id): bool; }` — factories receive the container, run once (shared instances); `get()` of an unknown id throws `\OutOfBoundsException`; a factory requesting its own id throws `\LogicException` (circular).
  - `final class Plugin { static instance(): self; boot(Requirements $r): void; container(): Container; }` — `boot()` is idempotent (second call no-op), registers the service list, and calls `register()` on every service implementing `Registrable`. Fires `do_action('wcspr_booted', $container)` after registration (extension point for Pro).
  - Service ids used by later tasks: `logger`, `settings`, `migrator`, `capabilities`, `admin.menu`, `requirements`.

- [ ] **Step 1: Write failing tests:** `test_get_returns_same_instance`, `test_unknown_id_throws`, `test_circular_dependency_throws`, `PluginTest::test_boot_registers_each_registrable_once` (two `boot()` calls → each fake service's `register()` called once; `wcspr_booted` fired once, asserted with `Brain\Monkey\Actions\expectDone`).
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implement. `Plugin` takes its service map from a private `services(): array<string, callable>` so later tasks add one entry each.
- [ ] **Step 4:** Run → PASS; lint + analyze clean.
- [ ] **Step 5:** Commit `feat: add DI container and plugin boot`.

### Task 4: Database schema and versioned migrator (multisite-safe)

**Files:**
- Create: `src/Database/Schema.php`, `src/Database/Migrator.php`, `src/Core/Activator.php`
- Modify: `src/Core/Plugin.php` (service `migrator`), main file (`register_activation_hook` → `Activator::activate($network_wide)`; `wp_initialize_site` → `Activator::activate_site($site->blog_id)`)
- Test: `tests/Unit/Database/SchemaTest.php`, `tests/Unit/Database/MigratorTest.php`, `tests/Integration/ActivationTest.php`

**Interfaces:**
- Produces:
  - `final class Schema { const VERSION = '1'; static table(string $short): string; /* $wpdb->prefix . 'wcspr_' . $short, $short ∈ allowlist events|attempts|emails|audit|log else \InvalidArgumentException */ statements(string $charset_collate): string[]; }`
  - `final class Migrator implements Registrable { __construct(\wpdb $db, LoggerInterface $logger); register(): void /* admin_init: maybe_migrate() */; maybe_migrate(): bool; }` — runs `dbDelta()` only when `get_option('wcspr_db_version') !== Schema::VERSION`; updates the option via `update_option( 'wcspr_db_version', Schema::VERSION, false )` **only** if every table exists afterwards (`SHOW TABLES LIKE` via `prepare`); otherwise logs `error` with the missing tables and returns false.
  - `final class Activator { static activate(bool $network_wide): void; static activate_site(int $blog_id): void; }` — network-wide: iterate `get_sites(['fields'=>'ids','number'=>0])` in batches of 100 with `switch_to_blog`/`restore_current_blog`; per site: migrate + grant capabilities (Task 5).
- Columns and keys exactly as design §5 (`amount decimal(19,4)`, `currency char(3)`, `UNIQUE KEY renewal_order (renewal_order_id)` on events, `UNIQUE KEY event_attempt (event_id, attempt_no)` on attempts, indexes `status_detected (status, detected_at)`, `customer_id`, `subscription_id`; log index `level_created (level, created_at)`, `event_id`; audit index `created_at`, `user_id`). All ids `bigint(20) unsigned`, datetimes `datetime NOT NULL` in UTC. dbDelta formatting rules: two spaces after `PRIMARY KEY`, one field per line.
- Note: `Migrator` takes the logger interface from Task 7; in this task depend on `LoggerInterface` and use a `NullLogger` test double (create `src/Logging/LoggerInterface.php` here with methods `log(string $level, string $message, array $context = []): void` + `debug/info/warning/error`).

- [ ] **Step 1: Write failing tests:** `test_statements_cover_five_tables`, `test_events_has_unique_renewal_order_key`, `test_attempts_has_unique_event_attempt_key`, `test_table_rejects_unknown_name`; `MigratorTest::test_skips_when_version_current` (dbDelta never called), `test_runs_and_bumps_version_when_outdated`, `test_does_not_bump_version_when_table_missing` (fake wpdb reports one table absent → option unchanged, logger received one `error`), `test_running_twice_is_idempotent`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implement Schema, Migrator, Activator.
- [ ] **Step 4:** Run unit tests → PASS. Write `ActivationTest` (integration, WP test suite): single-site activation creates 5 tables + option `1`; multisite network activation (`WP_TESTS_MULTISITE=1`) creates tables on two sites; a site created after activation gets tables. Run `composer test -- --testsuite integration` → expected **skipped** until a WP test env exists; record that in the task report.
- [ ] **Step 5:** lint + analyze clean. Commit `feat: add versioned schema and multisite-safe activation`.

### Task 5: Capabilities, support role, deactivation and uninstall

**Files:**
- Create: `src/Core/Capabilities.php`, `src/Core/Deactivator.php`, `plugins/smart-payment-recovery/uninstall.php`
- Modify: `src/Core/Activator.php` (grant caps), main file (`register_deactivation_hook`)
- Test: `tests/Unit/Core/CapabilitiesTest.php`, `tests/Unit/UninstallTest.php`

**Interfaces:**
- Produces:
  - `final class Capabilities { const VIEW = 'wcspr_view_recovery'; const MANAGE = 'wcspr_manage_recovery'; const SETTINGS = 'wcspr_manage_settings'; const EXPORT = 'wcspr_export_reports'; const LOGS = 'wcspr_view_logs'; const SUPPORT_ROLE = 'wcspr_support'; static matrix(): array<string,string[]> /* role => caps, filter 'wcspr_capability_matrix' */; static grant(): void; static revoke(): void; }`
  - `Deactivator::deactivate(): void` — unschedules every Action Scheduler action in group `wcspr` (`as_unschedule_all_actions('', [], 'wcspr')` when `function_exists`) and clears WP-Cron hook `wcspr_cleanup` fallback; **keeps** data and caps.
  - `uninstall.php`: exits unless `WP_UNINSTALL_PLUGIN`; always revokes caps and removes the role; drops tables and deletes `wcspr_*` options **only** if option `wcspr_settings['delete_data_on_uninstall']` is true (default false). Multisite: repeat per site.
- Matrix exactly per Global Constraints; `wcspr_support` role = `read` + `VIEW`. `LOGS` for shop_manager only when `wcspr_settings['logs_for_shop_manager']` is true (default false) — `grant()` re-evaluates on settings save (Task 8 calls it).

- [ ] **Step 1: Write failing tests:** `test_matrix_matches_spec` (exact arrays per role), `test_shop_manager_gets_logs_only_when_enabled`, `test_matrix_filter_cannot_add_unknown_caps` (filter returns `manage_options` → dropped; only `wcspr_*` caps allowed), `test_grant_skips_missing_roles` (no `shop_manager` role when WC roles absent → no fatal); `UninstallTest::test_keeps_data_by_default`, `test_drops_tables_when_opted_in`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implement with `get_role()` / `add_cap()` / `remove_cap()`, `add_role()` / `remove_role()`.
- [ ] **Step 4:** Run → PASS; lint + analyze clean.
- [ ] **Step 5:** Commit `feat: add capabilities, support role, deactivate and uninstall`.

### Task 6: Security utilities (redaction, request input, rate limit, guard)

**Files:**
- Create: `src/Security/Redactor.php`, `src/Security/Request.php`, `src/Security/RateLimiter.php`, `src/Security/Guard.php`
- Test: `tests/Unit/Security/RedactorTest.php`, `RequestTest.php`, `RateLimiterTest.php`, `GuardTest.php`

**Interfaces:**
- Produces:
  - `final class Redactor { redact_text(string $s): string; redact_context(array $ctx): array; }` — text: strips `\r`, `\n`, `\0` and other C0 control chars (replaced by a space); replaces 13–19 digit sequences (spaces/dashes allowed between digits) that pass Luhn with `[REDACTED_CARD]`; replaces `Bearer <token>` and strings matching `sk_(live|test)_\w+`, `pk_(live|test)_\w+`, `whsec_\w+` with `[REDACTED_SECRET]`. Context: recursive, max depth 5 (deeper → `'[TRUNCATED]'`); keys matching (case-insensitive) `pass|secret|token|key|auth|cvv|cvc|card|pan|signature|license|licence` → `'[REDACTED]'`; objects → class name only; strings pass through `redact_text`. Filter `wcspr_redaction_keys` may **add** keys only.
  - `final class Request { static int(array $src, string $key, int $default = 0): int; static key(array $src, string $key, string $default = ''): string; static text(array $src, string $key, string $default = ''): string; static enum(array $src, string $key, array $allowed, string $default): string; static date(array $src, string $key): ?string /* Y-m-d, valid calendar date */; }` — each applies `wp_unslash` then the sanitizer; callers pass `$_GET` / `$_POST`.
  - `final class RateLimiter { allow(string $action, int $user_id, int $limit, int $window_seconds): bool; }` — transient key `wcspr_rl_` + md5(action|user); fixed window; returns false once `limit` reached.
  - `final class Guard { __construct(LoggerInterface $logger); require_cap(string $cap): void; }` — on failure logs `warning` "authorization denied" with `{cap, user_id}` only, then `wp_die( esc_html__(...), 403 )`.

- [ ] **Step 1: Write failing tests** (include Review Focus #4):
  - Redactor: `test_redacts_valid_card_number_in_text` (`"card 4242 4242 4242 4242 declined"` → contains `[REDACTED_CARD]`, not `4242 4242`), `test_keeps_non_luhn_long_numbers` (order id `12345678901234` unchanged), `test_strips_newlines_against_log_injection`, `test_redacts_sensitive_keys_nested` (`['gateway'=>['api_key'=>'x','meta'=>['password'=>'y']]]`), `test_redacts_stripe_secret_pattern`, `test_object_becomes_class_name`, `test_depth_limit`.
  - Request: `test_int_rejects_non_numeric` (`'abc'` → default), `test_enum_outside_allowlist_returns_default`, `test_date_rejects_invalid_calendar_date` (`2026-02-30` → null), `test_text_unslashes_and_strips_tags`.
  - RateLimiter: `test_blocks_after_limit`, `test_separate_users_independent`.
  - Guard: `test_denied_logs_without_sensitive_data_and_dies`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run → PASS; lint + analyze clean.
- [ ] **Step 5:** Commit `feat: add redaction, request sanitizing, rate limiter and capability guard`.

### Task 7: Central logger and retention cleanup job

**Files:**
- Create: `src/Logging/Logger.php`, `src/Logging/LogLevel.php`, `src/Database/LogRepository.php`, `src/Logging/RetentionCleanup.php`
- Modify: `src/Core/Plugin.php` (services `logger`, `retention`)
- Test: `tests/Unit/Logging/LoggerTest.php`, `tests/Unit/Logging/RetentionCleanupTest.php`, `tests/Unit/Database/LogRepositoryTest.php`

**Interfaces:**
- Consumes: `Redactor` (Task 6), `Schema::table('log')` (Task 4), `LoggerInterface` (Task 4).
- Produces:
  - `final class LogLevel { const DEBUG='debug'; INFO='info'; WARNING='warning'; ERROR='error'; CRITICAL='critical'; static all(): string[]; static at_least(string $level, string $min): bool; }`
  - `final class Logger implements LoggerInterface { __construct(LogRepository $repo, Redactor $redactor, string $min_level); }` (wired with `'warning'` until Task 8) — drops entries below `min_level`; redacts message + context; context key `event_id` (int) stored in its own column; also forwards to `wc_get_logger()` with source `smart-payment-recovery` when available. If the DB write fails, it forwards to `wc_get_logger()` / `error_log()` with the redacted line (never silently lost). Message truncated to 1000 chars, context JSON to 8000.
  - `final class LogRepository { insert(string $level, string $channel, string $message, string $context_json, ?int $event_id): bool; paginate(array $filters, int $page, int $per_page): array{items: array, total: int}; delete_older_than(string $utc_datetime, int $limit): int; }` — filters: `level` (allowlist), `search` (LIKE with `$wpdb->esc_like`), `event_id`. `per_page` clamped 1–100.
  - `final class RetentionCleanup implements Registrable { __construct(LogRepository $repo, LoggerInterface $logger, int $retention_days); register(): void; run(): void; }` — hook `wcspr_cleanup` (daily). Schedules via `as_schedule_recurring_action(..., 'wcspr_cleanup', [], 'wcspr', true)` when Action Scheduler is loaded (check on `action_scheduler_init`), else `wp_schedule_event(..., 'daily', 'wcspr_cleanup')`. `run()` deletes log rows older than `$retention_days` (wired as `30` here; Task 8 wires the setting) in batches of 1000, max 20 batches per run; logs `info` with count.
- Channel defaults to `'general'`; Phase 3 adds others.

- [ ] **Step 1: Write failing tests:** `test_below_min_level_not_written`, `test_message_and_context_are_redacted` (repo receives no `4242…`, no `api_key` value), `test_event_id_goes_to_column`, `test_db_failure_falls_back_not_swallowed` (repo returns false → `wc_get_logger` called), `test_paginate_clamps_per_page`, `test_paginate_uses_prepare_and_esc_like`, `test_cleanup_deletes_in_batches_and_stops_at_cap`, `test_schedules_with_action_scheduler_when_available`, `test_falls_back_to_wp_cron`, `test_does_not_double_schedule`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run → PASS; lint + analyze clean.
- [ ] **Step 5:** Commit `feat: add central logger with redaction and retention cleanup`.

### Task 8: Settings (Settings API) with validation

**Files:**
- Create: `src/Admin/Settings.php`
- Modify: `src/Core/Plugin.php` (service `settings`; `logger` now gets `min_level` from `settings->get('log_level')` and `retention` gets `retention_days` from settings)
- Test: `tests/Unit/Admin/SettingsTest.php`

**Interfaces:**
- Consumes: `LogLevel`, `Capabilities::grant()`.
- Produces: `final class Settings implements Registrable { const OPTION = 'wcspr_settings'; register(): void; get(string $key); all(): array; defaults(): array; sanitize($input): array; }`
  - Defaults: `log_level` = `'warning'`, `retention_days` = `30`, `delete_data_on_uninstall` = `false`, `logs_for_shop_manager` = `false`, `upgrade_url` = `'https://YOUR-DOMAIN.com/payment-recovery/'` (placeholder per spec; filter `wcspr_upgrade_base_url`).
  - `register()` → `register_setting('wcspr_settings_group', OPTION, ['sanitize_callback'=>[$this,'sanitize'], 'default'=>defaults()])` on `admin_init`, sections/fields for the General tab; option saved autoload `false`. Saving requires `Capabilities::SETTINGS` (filter `option_page_capability_wcspr_settings_group`).
  - `sanitize()`: `log_level` via allowlist (else keep previous); `retention_days` int clamped 1–3650; booleans from checkbox presence; `upgrade_url` `esc_url_raw` and must be `https` (else previous); unknown keys dropped; each correction adds an `add_settings_error` notice; after save, re-run `Capabilities::grant()` when `logs_for_shop_manager` changed.

- [ ] **Step 1: Write failing tests** (Review Focus #5): `test_defaults`, `test_retention_clamped` (`0`→1, `-5`→1, `99999`→3650, `'abc'`→previous value 30 + one settings error), `test_invalid_log_level_keeps_previous`, `test_unknown_keys_dropped`, `test_non_https_upgrade_url_rejected`, `test_toggle_logs_for_shop_manager_regrants_caps`, `test_save_capability_is_manage_settings`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run → PASS; lint + analyze clean.
- [ ] **Step 5:** Commit `feat: add validated settings`.

### Task 9: Admin menu, tabbed page, dashboard empty state and logs viewer

**Files:**
- Create: `src/Admin/Menu.php`, `src/Admin/Tabs.php`, `src/Admin/LogsListTable.php`, `templates/admin/page.php`, `templates/admin/tab-dashboard.php`, `templates/admin/tab-settings.php`, `templates/admin/tab-logs.php`, `assets/css/admin.css`, `assets/js/admin.js`
- Modify: `src/Core/Plugin.php` (service `admin.menu`)
- Test: `tests/Unit/Admin/MenuTest.php`, `tests/Unit/Admin/TabsTest.php`

**Interfaces:**
- Consumes: `Capabilities`, `Settings`, `LogRepository::paginate`, `Request`, `Guard`.
- Produces:
  - `final class Tabs { static all(): array<string, array{label:string, cap:string, template:string}>; static current(array $get): string; }` — Phase 2 tabs: `dashboard` (VIEW), `settings` (SETTINGS), `logs` (LOGS). Filter `wcspr_admin_tabs` lets Pro/Phase 3 append tabs; entries with a missing cap or a template outside `WCSPR_PATH . 'templates/'` (realpath check) are discarded. Unknown/forbidden `tab` param → first tab the user may view.
  - `final class Menu implements Registrable { register(): void; }` — `admin_menu`: `add_submenu_page('woocommerce', __('Payment Recovery', 'smart-payment-recovery'), …, Capabilities::VIEW, 'wcspr', [$this,'render'])`; stores the hook suffix; `admin_enqueue_scripts` enqueues `admin.css`/`admin.js` (version `WCSPR_VERSION`) **only** when `$hook === $this->hook_suffix`. `render()` calls `Guard::require_cap` for the current tab's cap, then includes the template.
  - Dashboard template: empty state ("No failed payments recorded yet") plus the soft-requirement message when WCS is inactive. No fake numbers.
  - `LogsListTable extends \WP_List_Table`: columns time (site timezone), level badge, channel, message (escaped), event id; level filter + search box; 20 per page; reads via `LogRepository::paginate`.

- [ ] **Step 1: Write failing tests:** `test_assets_only_enqueued_on_own_screen` (other hook → `wp_enqueue_style` never called), `test_menu_uses_view_capability`, `test_current_tab_falls_back_when_forbidden`, `test_filtered_tab_with_template_outside_plugin_is_dropped`, `test_unknown_tab_param_sanitized`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implement classes, templates (escape every output: `esc_html`, `esc_attr`, `esc_url`; `settings_fields`/`do_settings_sections` for the settings tab), CSS using WP admin variables and `notice`/`card` patterns, JS limited to tab focus handling (no inline scripts).
- [ ] **Step 4:** Run → PASS; lint + analyze clean.
- [ ] **Step 5:** Commit `feat: add admin page with dashboard, settings and logs tabs`.

### Task 10: Phase 2 verification and report

**Files:**
- Create: `docs/phase-2-report.md`
- Modify: `CLAUDE.md` (Status → Phase 2 done/partial, AD-5 → decided)

- [ ] **Step 1:** Run `composer lint`, `composer analyze`, `composer test`; paste real output summaries into the report.
  Expected: 0 PHPCS errors, PHPStan level 5 no errors, all unit tests pass, integration suite skipped (state why).
- [ ] **Step 2:** `grep` the plugin tree for `eval(`, `base64_decode`, `shell_exec`, `$_GET`/`$_POST` not inside `Request`, `->query(` without `prepare` → expected none; record results.
- [ ] **Step 3:** If a local WP + WooCommerce site exists by then: activate, deactivate WooCommerce (no fatal, notice shown), view each tab as admin / shop manager / `wcspr_support` user, save invalid settings. Otherwise record "manual checks not run — no local site" under Known gaps.
- [ ] **Step 4:** Write the report: files created, tests run with counts, failures, known gaps (integration tests, manual checks, WCS detection verified-from-source note). Commit `docs: add phase 2 report`.
- [ ] **Step 5:** Run `superpowers:requesting-code-review` on the branch; fix critical/important findings before proposing the merge.
