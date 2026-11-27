# Phase 2 report: Free plugin foundation

Branch `feature/phase-2-foundation`, HEAD `8838337` when this report was written. Base `c11ecff`. Not merged, not pushed.
Environment: Windows, PHP 7.4.33, default php.ini (Xdebug loaded).

## 1. Summary

Phase 2 builds the foundation of the Free plugin "Smart Payment Recovery for WooCommerce": bootstrap, requirements checks, container, activation and migrations, capabilities, security helpers, a redacting logger with a log table, a settings page and a three-tab admin screen. It contains no recovery features yet (no detection, retries or emails). Those start in Phase 3.

- 28 commits since `c11ecff`, 91 files changed, about 15,100 lines added.
- All four local checks pass (section 4): 319 tests (4 skipped), PHPCS clean, PHPStan level 5 clean, 5 performance tests pass.
- Every task had its own review and fix rounds. A final whole-branch review ran, then one fix wave (6 commits) and a scoped re-review. The re-review ended with "Ready to merge: Yes", on the condition that this report states plainly that integration and activation are unverified. They are (section 6).
- **What is not verified:** nothing in this phase has run on a real WordPress + WooCommerce site. The integration suite skipped (no `WP_TESTS_DIR`, no MySQL). Nothing was checked in a browser. This is a "tested in isolation with mocks" result, not a "works on a site" result.
- This report does not claim the plugin is secure. It records the protections that were built and the tests that pin them.

## 2. What was built, per task

| Task | Built |
|---|---|
| T1 Scaffold | Composer, PHPCS (WordPress-Extra, Docs, WooCommerce sniffs), PHPStan level 5, PHPUnit with Brain Monkey, test bootstrap, `.gitattributes`. |
| T2 Bootstrap and requirements | Main plugin file (header, version guard, PHP/WP checks), `autoload.php` (PSR-4 for `SmartPaymentRecovery\`), `Requirements` (hard failures: PHP, WP, WooCommerce; soft: WooCommerce Subscriptions), `RequirementsNotice`. WCS detection uses `function_exists( 'wcs_get_subscription' )`, verified from the subscriptions-core source. |
| T3 Core | `Container` (small DI container), `Plugin` (boots Registrable services on `plugins_loaded`, fires `wcspr_booted`), `Registrable`, `Environment`. |
| T4 Database and activation | `Schema` (log table), `Migrator` (dbDelta + versioned schema option), `Activator`, `SiteInitializer` (new multisite sites), `BootGuard` (a boot failure is logged and shown as an admin notice, never rethrown), `FallbackLogger`. |
| T5 Capabilities, deactivation, uninstall | `Capabilities` (custom caps, `wcspr_support` role, shop manager grants), `Deactivator` (unschedules the AS group and cron), `Uninstaller` (opt-in data deletion, skips the `wcspr_pro_` prefix), `SiteIterator`. |
| T6 Security helpers | `Redactor` (PAN with Luhn, secrets, Bearer, control-char and Unicode-space normalization, size and node budgets), `Request` (typed, sanitized input), `Guard` (capability and nonce checks), `RateLimiter`. Went through 5 fix rounds. |
| T7 Logging | `Logger` (redact, then truncate, then DB write), `LogRepository` (paginated, prepared queries), `LogLevel`, `RetentionCleanup` (Action Scheduler, WP-Cron fallback). |
| T8 Settings | `Settings` (Settings API, strict boolean flags via `Flag::is_on`, idempotent sanitize), capability matrix, re-grant of caps when the matrix changes. |
| T9 Admin UI | `Menu`, `Tabs` (dashboard, logs, settings; template allow-list via realpath), `LogsListTable` + `LogsTablePresenter`, four templates (each with an ABSPATH guard), admin CSS and JS. |
| T10 This report | Verification runs, grep audit, report, CLAUDE.md update. |
| Final fix wave | F1 settings notices shown. F2 admin-only flags. F3 support role reaches wp-admin. F4 FallbackLogger redacts. F5 integration tests fixed (unrun). F6 timing tests moved to a performance group. F7 upgrade URL hardcoded plus filter. F8 re-grant caps on `woocommerce_installed`. Plus items a to f: `@covers` control bytes, `src/.gitkeep`, a misplaced main-file comment, NUL-byte template reject, a VIEW-only denial test, and log query failures that are no longer shown as an empty log. |

## 3. Files created

All paths are relative to the repo root.

- **Tooling:** `composer.json`, `composer.lock`, `phpcs.xml.dist`, `phpstan.neon.dist`, `phpunit.xml.dist`; `.gitattributes` modified.
- **Plugin root** (`plugins/smart-payment-recovery/`): `smart-payment-recovery.php`, `autoload.php`, `uninstall.php`, `readme.txt`.
- **`src/Admin/`:** `LogsListTable`, `LogsTablePresenter`, `Menu`, `RequirementsNotice`, `Settings`, `Tabs`.
- **`src/Core/`:** `Activator`, `BootGuard`, `Capabilities`, `Container`, `Deactivator`, `Environment`, `Flag`, `Plugin`, `Registrable`, `Requirements`, `RoleSync`, `SiteIterator`, `Uninstaller`, `WpEnvironment`.
- **`src/Database/`:** `LogRepository`, `Migrator`, `Schema`, `SiteInitializer`.
- **`src/Logging/`:** `FallbackLogger`, `LogLevel`, `Logger`, `LoggerInterface`, `RetentionCleanup`.
- **`src/Security/`:** `Guard`, `RateLimiter`, `Redactor`, `Request`.
- **`templates/admin/`:** `page.php`, `tab-dashboard.php`, `tab-logs.php`, `tab-settings.php`.
- **`assets/`:** `css/admin.css`, `js/admin.js`.
- **Tests:** 42 files under `tests/`. `Unit/` (Admin, Core, Database, Logging, Security, Support helpers, `SmokeTest`, `AutoloaderTest`, `UninstallTest`, `TestCase`), `Integration/` (`ActivationTest`, `HarnessTest`, `IntegrationTestCase`, `bootstrap.php`), `phpstan/` (Action Scheduler stubs, plugin constants), `bootstrap.php`.
- **Docs:** `docs/phase-2-report.md` (this file). `CLAUDE.md` modified.

## 4. Test results

Run once each on HEAD `8838337`, with the default php.ini (Xdebug loaded) except where noted.

```
$ composer test
Time: 00:22.926, Memory: 100.00 MB

OK, but incomplete, skipped, or risky tests!
Tests: 319, Assertions: 1115, Skipped: 4.

$ composer lint
 82 / 82 (100%)
Time: 3.82 secs; Memory: 22MB
(no errors or warnings listed; a second run printed none either)

$ composer analyze
[OK] No errors
 33/33 [============================] 100%

$ composer test:perf        (php -d xdebug.mode=off, --group performance)
Time: 00:02.303, Memory: 88.00 MB
OK (5 tests, 5 assertions)
```

- **The 4 skipped tests are the integration suite** (`HarnessTest` plus 3 in `ActivationTest`). They skip without `WP_TESTS_DIR` and a MySQL server. They have never run in this environment. The bootstrap and test code were fixed from reading the WordPress test library source (F5), not from running it.
- **Failures:** none.
- The 5 wall-clock Redactor tests are excluded from the default run. The default run still covers the same behaviour (caps, budgets) without timing assertions.

## 5. Grep audit

Scope: `plugins/smart-payment-recovery/` only, `*.php`.

| Pattern | Hits | Verdict |
|---|---|---|
| `eval(` | none | clean |
| `base64_decode` | none | clean |
| `shell_exec`, `exec(`, `system(`, `passthru(`, `popen(`, `proc_open(` | none | clean |
| `unserialize(` | none | clean |
| `$_GET` | `Admin/LogsListTable.php:69` and `:164` (read as `LogsTablePresenter::filters( $_GET )`); `Admin/Menu.php:125` (`Tabs::current( $_GET )`). Other hits are docblocks (`LogsListTable:16`, `LogsTablePresenter:31`, `Tabs:93`, `Request:11`). | Legitimate but **not inside `Request.php`** as the brief's rule reads. The raw array is passed straight to `LogsTablePresenter::filters()` and `Tabs::current()`, which unslash and sanitize. These are read-only navigation filters that change no state. Lines 69 and 125 carry phpcs ignores with reasons. Line 164 has none, and PHPCS still passes. A stricter reading would route these through `Request`; noted as a Phase 3 candidate. |
| `$_POST`, `$_REQUEST`, `$_COOKIE`, `$_SERVER`, `$_FILES` | none | clean |
| `->query(` | `Core/Uninstaller.php:72` DROP TABLE; `Core/Uninstaller.php:109` DELETE on options; `Database/LogRepository.php:159` DELETE for retention | `Uninstaller:72` is **not prepared**: identifiers cannot be prepared. Table name comes only from the `Schema::TABLES` allow-list; phpcs ignore with that reason. `Uninstaller:109` is prepared (`$wpdb->prepare` with two `%s`). `LogRepository:159` is prepared (`%s`, `%d`); the table comes from `Schema::table()`. All three have a justified phpcs ignore. |
| `get_var(` / `get_results(` | `Database/LogRepository.php:106,111`; `Database/Migrator.php:109` | All wrapped in `$wpdb->prepare()`. The `LogRepository` clause is built only from fixed fragments with `%s`/`%d` placeholders; the table is from `Schema::table()`. Legitimate. |

No concerns that need a code change. The one soft point is the `$_GET` handling above.

## 6. Known gaps (unverified)

State these plainly. None of them were tested, and nothing in this report claims otherwise.

- **Integration and activation are unverified.** The integration suite (Review Focus #2 multisite and #3 migrations) skipped because there is no `WP_TESTS_DIR` and no MySQL. It has never executed.
- **The spec exit criterion "activates on a WP+WC site without WCS showing a clear notice" was not run** on a real WordPress + WooCommerce site.
- **Manual checks not run, because there is no local WordPress site.** Planned checks were: activate, deactivate WooCommerce (no fatal, notice shown), view each tab as administrator, shop manager and `wcspr_support`, save invalid settings.
- **Nothing has been checked in a browser.** No rendering, CSS, JS or form behaviour was seen.
- **WCS detection timing has not been checked on a live site.** The symbol `wcs_get_subscription` is defined in subscriptions-core `wcs-functions.php`, which is required from the plugin constructor. When that happens relative to our check on standalone installs could not be verified (private hook timing). The check runs lazily at render time to reduce the risk.
- **Support-role menu visibility has not been tested end to end.** The F3 fix is based on reading WooCommerce source (`prevent_admin_access`, trunk `f0f0aab3`). Open question: the `woocommerce` parent menu needs a cap the support role lacks, and WordPress may promote or hide the submenu. Not checked.
- **WooCommerce install timing (F8)** is from source reading only (`woocommerce_installed` fires after `create_roles()`). Not run on a multisite.
- **Plugin Check has not been run.**
- **No compatibility is declared** for HPOS, WP/WC versions or gateways (CLAUDE.md rule 10). The tested-up-to values must come from a real test.
- **Redactor failure mode:** when a regex fails, `Redactor::redact_text()` returns an empty string. FallbackLogger writes a marker in that case. The central `Logger` would still store an empty message. Worth a rule 9 follow-up.
- **Admin-only flags and WP-CLI:** `delete_data_on_uninstall` and `logs_for_shop_manager` keep their stored value when `sanitize()` runs with no user (WP-CLI, cron). This follows from R30.
- **Redaction is best-effort.** It is a set of pattern rules with fuzz tests. It does not guarantee that no sensitive value is ever logged, and cards separated by 4 or more spaces, `.`, `/` or `_` are not redacted (accepted false-positive trade-off).

## 7. Decisions made during execution

Format: ruling, then what it costs if wrong.

- R1: The controller committed CLAUDE.md, docs, scripts and `.gitignore`. `master-prompt.docx` and `_claude-setup/` were not committed. Cost: one extra commit later.
- R2: The smoke test asserts `!function_exists('get_option')` instead of `add_action`, because Brain Monkey defines the hook functions. Cost: none.
- R3: PHPStan on an empty `src` was allowed to error for T1 only. Cost: none.
- R4: The T2 main file registers only the requirements notice on soft failure. T3 adds the Plugin boot. No placeholder classes. Cost: none.
- R5: WCS detection is verified from the public subscriptions-core source and cited. Cost: a wrong symbol shows a false soft notice.
- R6: T1 minors (caret constraints, duplicate PrefixAllGlobals block) were folded into T2. Cost: none.
- R7: T3 minors folded into T4: `$booted` is set only after successful registration, plus a test for several Registrable services. Cost: small.
- R8: T4 adds `FallbackLogger` (WC logger if available, else `error_log`, with CR/LF stripped) as the `logger` service until T7. No NullLogger in production. Cost: one small class.
- R9: The main file wraps Plugin boot in try/catch, logs at critical, shows an admin notice, and does not rethrow. Cost: a fatal can be masked in development.
- R10: The settings option constant lives on `Capabilities`. `SiteIterator` is shared by activate, deactivate and uninstall. Cost: a small refactor.
- R11: Free uninstall and cap revoke skip the `wcspr_pro_` prefix. Pro owns its data. Cost: Pro data stays until Pro uninstalls.
- R12: `Uninstaller` logs each failed query (table or pattern plus `last_error`, no values). Cost: none.
- R13: Redaction filter keys are literals (`preg_quote`) to avoid ReDoS. `Request::int` does not `absint`. `RateLimiter` has an injectable clock. Cost: none.
- R14: `Request` parameter renamed `$default` to `$fallback` (reserved word). Cost: none.
- R15: `RateLimiter` TTL is the remaining window (fixed window, never extended). Cost: none.
- R16: 64 KB per-string cap before any regex, cut at a digit-span boundary with a `[TRUNCATED]` marker. Cost: long strings lose their tail.
- R17: A card separated by CRLF or a double space leaked in full, so control characters are normalized before the cap and 1 to 3 separators are allowed. Cost: more over-redaction of numbers separated by several spaces (fail-safe).
- R18: NBSP and thin-space variants are normalized by byte-level `strtr` before the cap. 4 or more spaces, `.`, `/` and `_` stay out. Cost: rare fixed-width layouts are not redacted.
- R19: Per-call node budget of 10,000 entries, with a collision-safe `[TRUNCATED]` marker. Cost: huge contexts are cut.
- R20: The R19 boundary test counts parents too; up to 5 extra per-parent markers accepted. Cost: none.
- R21: Per-call byte budget of 256 KB shared with the pair budget. Cost: very large payloads are replaced by `[TRUNCATED]`.
- R22: Secret patterns must match secrets glued to word characters (lookbehind instead of `\b`). Cost: small, and carried into T7.
- R23: `Logger` takes a fallback logger as the 4th constructor argument, redacts then truncates, stores an oversized context as a JSON marker, treats an unknown level as error, and `LoggerInterface` gains `critical()`. Cost: small.
- R24: Bearer and `sk_test_` over-redact prose (for example "pallbearer"). Accepted: fail closed. Cost: some log text is over-redacted.
- R25: Settings store strict booleans, the upgrade URL goes through a filter with an https re-check, and the constructor does not translate. Cost: none.
- R26: `wcspr_settings` stays autoloaded (the logger reads it every request, no secrets). This deviates from the plan. Cost: a tiny autoload size.
- R27: Checkbox truth is `true === $v || '1' === $v`, shared as `Flag::is_on` by Settings, Capabilities and Uninstaller, with a `sanitize(sanitize(x))` idempotency test. Cost: touches two T5 files.
- R28: Template allow-list is a realpath under the plugin `templates/` only. Presenter logic is separate for unit tests, and templates get explicit `$args`. Cost: Pro must extend the allow-list later.
- R29: The final whole-branch review ran before this report so the report states reviewed results. Cost: none.
- R30: `delete_data_on_uninstall` and `logs_for_shop_manager` can be changed only by users with `manage_options`. Cost: shop managers cannot toggle them, and neither can WP-CLI.
- R31: `upgrade_url` is removed from the option and UI. A class constant plus the `wcspr_upgrade_base_url` filter (https check) replaces it. Cost: the placeholder constant must be replaced before release.
- R32: Fix the temp-table filters in `ActivationTest`. The integration suite still cannot run here, so it is reported as unverified. Cost: the fix itself is unproven until a real run.
- R33: The RedactorTest wall-clock tests move to `@group performance`, excluded from the default run. New script `composer test:perf` runs them with Xdebug off. Cost: perf regressions are caught only when `test:perf` is run.
- R34: `Logger` writes to the DB only. `wc_get_logger` is used only as the fallback when the DB write fails. This deviates from the plan. Cost: entries are not in WooCommerce > Status > Logs unless the DB fails.
- R35: Verify WooCommerce behaviour from its source before fixing F3 and F8, and report any item that cannot be verified. Cost: fixes rest on source reading, not a live run.
- R36: The fix wave also took the cheap must-fix items and Rule 9 minors (list in section 2). The rest went to the Phase 3 carry list. Cost: the deferred items stay open.

## 8. Deferred items carried to Phase 3

**Phase 3 carry list (from the final review):**

- Run migrations on non-admin requests (today only on `admin_init`).
- Add `rk_live_`/`rk_test_` and Basic-auth redaction patterns.
- Use `wpmu_drop_tables` for multisite site removal.
- Log dbDelta errors and `$wpdb->last_error` on schema changes.
- Add a REST/AJAX variant of `Guard` (it uses `wp_die` today, which is wrong for REST).
- Check that an index serves `created_at` range deletes (schema has `level_created(level, created_at)`).
- Make the `Migrator` table-name comparison case-insensitive.
- Catch exceptions per site in the network activation loop, log, and continue.
- Live-check WCS detection timing.
- Confirm the Author header.

**Deferred minors the final review marked as can wait:**

- T2: silenced `rmdir` in `AutoloaderTest`; PHPCS FileName exclusion should anchor to `plugins/*/src/*`; autoload regex uses `$` not `\z`; `hard_failures()` computed twice per request; no `network_admin_notices` on multisite.
- T3: `boot()` instantiates every service, including non-Registrable ones; redundant `assertInstanceOf` in `PluginTest`; `has()` after a `set()` override is untested.
- T4: `SiteInitializer` priority 10 on `wp_initialize_site` (a later priority may be better, unverified); `SmokeTest` ABSPATH assertion and the PHPStan `scanFiles` entry need comments; `Activator` ignores a false from `maybe_migrate()`; the `BootGuard` closure in the main file is untested.
- T5: `UninstallTest` uses one prefix and does not prove per-site table names; roles removed from the filter keep their caps until uninstall (undocumented); Deactivator skip when Action Scheduler is absent needs a comment; `ActivatorTest` uses `add_role` as the grant marker; the DELETE-failure log branch is untested.
- T6: `preg_replace` null returns '' silently; U+2028/U+2029/C1 controls are not stripped; empty `@covers` in 4 test files (now fixed); `RateLimiter` user 0 shares one bucket; `Guard` `wp_die` unsuitable for REST (also on the carry list); `Request::int` clamps huge values silently; `put()` copies `$out` by value; cards separated by 4 or more spaces, `.`, `/`, `_` or an em dash are not redacted; U+3000, U+205F, U+FEFF, `&nbsp;` and invalid partial sequences are not normalized; `redact_context` can take about 0.5 s per call within budget, so keep it off hot paths; a single huge key is linear (20 MB, 0.82 s).
- T7: Bearer and `sk_test_` over-redaction of prose; a stale WP-Cron event if Action Scheduler appears later (idempotent); no test for `redact_text` throwing inside `log()`, or for `critical()` via the fallback path.
- T8: the regrant callback in the option hook lacks try/catch and logging; `stored()` validates without `esc_url_raw`; the `upgrade_url` filter test lacks `javascript:` and empty cases (the upgrade URL logic has since moved to a constant plus filter); the capability filter is not proven via core `options.php`; the legacy `test_render_callbacks_escape_stored_values` is redundant.
- T9: `Tabs::all()` re-fires its filter several times per render (memoize); a literal `aria-current` echo may trip PHPCS EscapeOutput; the presenter regex `/^\d+$/` should use `\z`; one brittle no-digit dashboard assertion.
- Redactor failure mode: the central `Logger` stores an empty message when `redact_text()` returns '' (rule 9 follow-up).
- Replace the grep-audit soft point: route the three `$_GET` reads through `Request`.

## 9. Before release (WP.org)

- **`readme.txt` completeness:** description, installation, FAQ, changelog, screenshots, `Tested up to` and `Requires` values that come from real tests, and no claims about features that do not exist yet.
- **Author header:** confirm "Smart Payment Recovery contributors" with the owner and match it to the WordPress.org account.
- **Upgrade URL:** replace `https://YOUR-DOMAIN.com/payment-recovery/` (`Settings::UPGRADE_URL`) with the real URL.
- **Plugin Check:** run it and fix what it reports. It has not been run.
- **WooCommerce Subscriptions:** obtain a licence and set up a test site. WCS is a paid plugin and every Phase 3 detection and retry feature needs it for live verification (and for the open items in section 6).
- Also required before any release: run the integration suite on a real WP + WooCommerce site, and do the manual checks listed under Known gaps.

## Review status

A final whole-branch review (`c11ecff..68133bc`) found 8 Important items (F1 to F8). One fix wave (6 commits, `20c24e7` to `8838337`) addressed them, and a scoped re-review of `68133bc..8838337` confirmed all were addressed with no new breakage. Verdict: "Ready to merge: Yes", conditional on this report stating that integration and activation are unverified. No further review was run for this report.
