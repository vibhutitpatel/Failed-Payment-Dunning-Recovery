# Phase 3a — Free Payment Recovery (verified APIs) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make the Free plugin record failed WooCommerce Subscriptions renewal payments, track them to recovery, email the customer, and report the results, using only APIs that have been checked against public source.

**Architecture:** A `WcsListener` turns the two verified WCS renewal hooks into rows in `wcspr_events` / `wcspr_attempts`, keyed uniquely by renewal order. Recovery is marked only when WCS fires its renewal-complete hook (rule 3). Follow-up work — customer emails and the "unrecovered" cutoff — runs as unique Action Scheduler jobs, and each job re-checks the order and subscription state before acting. The admin gets Failed Payments, Reports, Email and Pro Features tabs on the existing tab framework. There is a CSV export, plus WP privacy export and erase.

**Tech Stack:** PHP 7.4+, WP 6.5+, WooCommerce, WooCommerce Subscriptions (soft requirement), Action Scheduler, `WC_Email`, PHPUnit 9.6 + Brain Monkey, PHPCS (WPCS 3), PHPStan level 5.

**Spec:** `docs/superpowers/specs/2026-11-27-smart-payment-recovery-architecture-design.md` (§5 data model, §6 Free design, §10 roadmap rows 3a/3b), `CLAUDE.md`, and `master-prompt.docx` §3 A, C, E, F, §8, §9, §10, §11. Phase 2 code on `feature/phase-2-foundation`; its report is in `docs/phase-2-report.md`.

**Out of scope (Phase 3b, blocked):** retry-schedule settings and the grace period. Both depend on the WCS retry engine, which ships only in the paid WooCommerce Subscriptions plugin. Its filters (`wcs_default_retry_rules` etc.) could not be verified, so this plan never calls or filters any WCS retry API.

## Global Constraints

- Branch: `feature/phase-3a-recovery`, cut from `feature/phase-2-foundation`. Never commit on `main`.
- Commit messages end with a blank line, then `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Prefixes: `wcspr_` for options, hooks, tables, caps and AS hooks; AS group `'wcspr'`; constants `WCSPR_`; namespace `SmartPaymentRecovery\` → `plugins/smart-payment-recovery/src/`. All `src/` paths below are relative to `plugins/smart-payment-recovery/`.
- **Verified WCS APIs, and the only WCS APIs allowed:**
  - `woocommerce_subscription_renewal_payment_failed( WC_Subscription $subscription, WC_Order $last_order )`
  - `woocommerce_subscription_renewal_payment_complete( WC_Subscription $subscription, WC_Order $last_order )`
  - Both fire only when `wcs_order_contains_renewal( $last_order )` is true. Source: subscriptions-core trunk, `includes/class-wc-subscription.php`, `payment_failed()` and `payment_complete_for_order()`.
  - `WC_Subscription::get_change_payment_method_url()` (filtered by `wcs_get_change_payment_method_url`; points to the My Account endpoint).
  - `wcs_get_subscription( $id )`, `wcs_order_contains_renewal( $order )`, `wcs_get_subscriptions_for_renewal_order( $order )`.
  - **Any other WCS hook or method needs its own verification step, with a cited source, before use.** If it can't be verified, stop and report NEEDS_CONTEXT. (CLAUDE.md rule 2)
- **Verified WC, AS and WP APIs:**
  - `woocommerce_email_classes`: an array keyed by class name.
  - `WC_Email` properties `id`, `title`, `description`, `template_html`, `template_plain`, `template_base`, `placeholders`, `customer_email` (protected).
  - `WC_Email::send( $to, $subject, $message, $headers, $attachments )` returns bool.
  - `wc_get_template_html( $template_name, $args, $template_path, $default_path )`.
  - `WC_Order::get_checkout_payment_url( $on_checkout = false )`. The order-pay handler checks the order key with `hash_equals` and requires `pay_for_order`, or login.
  - `as_schedule_single_action( $timestamp, $hook, $args, $group, $unique = false, $priority = 10 )`, `as_enqueue_async_action( $hook, $args, $group, $unique, $priority )`, `as_unschedule_action( $hook, $args, $group )`.
  - `wp_privacy_personal_data_exporters` / `wp_privacy_personal_data_erasers`. Callback `( $email_address, $page )`, where `$page` starts at 1. Exporters return `done` and `data[]` with `group_id`, `group_label`, `item_id`, `data[name,value]`. Erasers return `items_removed`, `items_retained`, `messages`, `done`.
  - `wc_price( $price, $args )`.
  - `wc_get_order( $id )`, which returns `false` before `woocommerce_after_register_post_type`.
  - Signatures of `WC_Order` methods not listed here must be checked against `vendor/php-stubs/woocommerce-stubs` and cited in the commit body.
- Rule 3: an event becomes `recovered` only from the renewal-complete hook, or from a manual update when `wc_get_order( $id )->is_paid()` is true. Nothing else may set it.
- Rule 5: no customer email address, name or payment data in our tables or logs. Store ids and read names and emails from WC at render time. Log context goes through the Logger, which already redacts.
- Rule 9: every caught exception and every failed DB write is logged through the central `logger` service.
- Rule 10: **no** HPOS `declare_compatibility` call and no `WC tested up to` header in this phase. Use WC CRUD only; never query `postmeta` or `wc_orders` directly.
- Every request value is read through `Security\Request`, whose parameters are named `$fallback`. Escape late. Every state-changing admin action needs a nonce **and** a capability check, using `Security\Guard::require_cap`.
- Capabilities, as `Core\Capabilities` constants:
  - view pages: `VIEW`
  - manual status change: `MANAGE`
  - CSV export: `EXPORT`
  - email settings and test email: `SETTINGS`
- Money: never sum different currencies. Group every revenue figure by `currency`.
- Times: store UTC with `gmdate('Y-m-d H:i:s')`; display with `wp_date()`.
- Event statuses are exactly `pending`, `retrying`, `recovered`, `unrecovered`, `cancelled`, `manually_resolved`. They are defined once in `Recovery\EventStatus`.
- Default delays, from settings: `reminder_days` = 3, `final_notice_days` = 7, `recovery_window_days` = 14. Each is an int clamped 1–90, and the values must satisfy reminder < final < window. On violation, `sanitize()` keeps the previous values and adds a settings error.
- Commands: `composer test`, `composer lint`, `composer analyze`, `composer test:perf`. All must be clean before each commit.

## Review Focus

1. **The same renewal order fails twice, or the hook fires twice** (a gateway webhook replay). Expected: one event, the attempt count goes up, and no second "payment failed" email is scheduled. Owned by Task 2.
2. **The customer pays between scheduling and sending.** Expected: the job sees the paid order and skips. The email log records `skipped` with the code `already_paid`, and the event becomes `recovered` only through the WCS hook. Owned by Task 4.
3. **The order or subscription is deleted or trashed before a job runs.** Expected: the job does nothing, logs one warning, and doesn't fatal. The event is left as it was. Owned by Tasks 3 and 4.
4. **A multi-currency store.** Expected: dashboard and report revenue are shown per currency (for example `€120.00 · $80.00`) and never added together. CSV has a currency column. Owned by Task 6.
5. **A large store with 10,000 events.** Expected: list and report queries are paginated and use indexes. CSV streams in 500-row pages, with flat memory (checked by asserting the repository is called in pages). Owned by Tasks 5 and 6.

---

### Task 1: Schema v2, migrations on every request, and the event, attempt and audit repositories

**Files:**
- Modify: `src/Database/Schema.php` (bump `VERSION` to `'2'`; add `KEY created_at (created_at)` to the log table; add `KEY recovered_at (recovered_at)` to events)
- Modify: `src/Database/Migrator.php` (store `wcspr_db_version` with autoload **true**; register the check on `init` priority 5 for every request, not only `admin_init`; log `$wpdb->last_error` after each `dbDelta`)
- Create: `src/Recovery/EventStatus.php`, `src/Database/EventRepository.php`, `src/Database/AttemptRepository.php`, `src/Database/AuditRepository.php`
- Modify: `src/Core/Plugin.php` (services `event.repository`, `attempt.repository`, `audit.repository`)
- Test: `tests/Unit/Database/EventRepositoryTest.php`, `AttemptRepositoryTest.php`, `AuditRepositoryTest.php`, and update `SchemaTest`/`MigratorTest`

**Interfaces:**
- Produces:
  - `final class EventStatus { const PENDING='pending'; RETRYING='retrying'; RECOVERED='recovered'; UNRECOVERED='unrecovered'; CANCELLED='cancelled'; MANUALLY_RESOLVED='manually_resolved'; static all(): string[]; static open(): string[] /* pending, retrying */; static is_final(string $s): bool; }`
  - `EventRepository`:
    - `find(int $id): ?array`
    - `find_by_renewal_order(int $order_id): ?array`
    - `insert(array $row): int` — returns 0 on duplicate key. Uses `INSERT IGNORE`, then reads the row back. Never throws on duplicate.
    - `update_status(int $id, array $from_statuses, string $to, ?string $recovered_at = null): bool` — conditional `UPDATE … WHERE id=%d AND status IN (…)`. Both `$from_statuses` and `$to` must be in `EventStatus::all()`, otherwise it throws `\InvalidArgumentException`. Returns false when no row changed. This is the race guard. In the tasks below, "open → X" means `update_status( $id, EventStatus::open(), X )`.
    - `paginate(array $filters, int $page, int $per_page): array{items,total}`. Filters: `status` (allowlist), `date_from` / `date_to` (Y-m-d, on `detected_at`, inclusive day bounds in UTC), `customer_id`, `subscription_id`, `order_id`. `per_page` is clamped 1–100. Ordered `detected_at DESC, id DESC`.
    - `metrics(string $from_utc, string $to_utc): array{total:int, by_status:array<string,int>, recovered_revenue:array<string,string>}` — revenue as a decimal string per currency.
    - `breakdown(string $field, string $from_utc, string $to_utc): array<string,int>`, where `$field` is in the allowlist `gateway_id|failure_code|status`.
    - `stream(array $filters, int $after_id, int $limit): array` — keyset pagination.
    - `anonymize_customer(int $customer_id): int`
    - `delete_older_than(string $utc, int $limit): int`
  - `AttemptRepository`:
    - `record(int $event_id, string $source, int $order_id, string $result): int` — `attempt_no` = MAX+1 in a single `INSERT … SELECT`. The unique key `(event_id, attempt_no)` prevents duplicates. On a duplicate-key error, retry once.
    - `for_event(int $event_id): array`
  - `AuditRepository`:
    - `record(int $user_id, string $action, string $object_type, int $object_id, array $context): bool` — context is passed through `Redactor::redact_context`; `ip_hash` is `hash_hmac('sha256', REMOTE_ADDR, wp_salt('auth'))`, or empty.
    - `recent(int $limit): array`
    - `for_object(string $type, int $id): array`
  - All SQL uses `$wpdb->prepare`, and table names come only from `Schema::table()`.

- [ ] **Step 1: Write failing tests.**
  - `test_insert_duplicate_renewal_order_returns_existing_id`
  - `test_update_status_is_conditional` — `pending→recovered` succeeds once; a second call returns false.
  - `test_paginate_filters_and_clamps`
  - `test_paginate_date_bounds_inclusive_utc`
  - `test_metrics_groups_revenue_by_currency` — EUR 120.00 and USD 80.00 are never summed.
  - `test_breakdown_rejects_unknown_field` — throws `\InvalidArgumentException`.
  - `test_stream_uses_keyset_pagination` — SQL contains `id > %d ORDER BY id ASC LIMIT %d`.
  - `test_attempt_number_increments`
  - `test_audit_context_is_redacted` — a card number in the context does not survive.
  - `test_migrator_runs_on_init_for_non_admin_requests`
  - `test_db_version_autoloaded`
  - `test_dbdelta_error_is_logged`
  - `test_schema_v2_has_new_indexes`
- [ ] **Step 2:** Run `composer test -- --filter "Repository|Schema|Migrator"`. Expected: FAIL.
- [ ] **Step 3:** Implement. Use the `FakeWpdb` test double from `tests/Unit/Support/`; extend it if needed.
- [ ] **Step 4:** Run the tests. Expected: PASS. Lint and analyze are clean.
- [ ] **Step 5:** Commit: `feat: add event, attempt and audit repositories with schema v2`.

### Task 2: Failure detection and recovery from the WCS hooks

**Files:**
- Create: `src/Detection/WcsListener.php`, `src/Detection/EventFactory.php`
- Modify: `src/Core/Plugin.php` (service `detection.listener`)
- Test: `tests/Unit/Detection/WcsListenerTest.php`, `EventFactoryTest.php`

**Interfaces:**
- Consumes: `EventRepository`, `AttemptRepository`, `AuditRepository` (Task 1), the `logger` service, and `Core\Requirements`.
- Produces:
  - `WcsListener implements Registrable`. `register()` adds the two verified hooks at priority 20, with 2 arguments each. It registers nothing when `function_exists('wcs_get_subscription')` is false at `register()` time, which runs on `plugins_loaded:20`.
  - Methods: `on_renewal_failed($subscription, $last_order): void` and `on_renewal_complete($subscription, $last_order): void`.
  - Fires `do_action( 'wcspr_event_detected', int $event_id, bool $is_new )` and `do_action( 'wcspr_event_recovered', int $event_id )`. Later tasks and Pro hook onto these.
  - `EventFactory::from_renewal( $subscription, $order ): array` returns a row with:
    - `subscription_id` ← `$subscription->get_id()`
    - `renewal_order_id` ← `$order->get_id()`
    - `customer_id` ← `$subscription->get_customer_id()`
    - `gateway_id` ← `$order->get_payment_method()`, through `sanitize_key`
    - `amount` ← `wc_format_decimal( $order->get_total(), 4 )`
    - `currency` ← `$order->get_currency()`, which must match `^[A-Z]{3}$`, otherwise `''`
    - `failure_code` and `failure_message` from `apply_filters( 'wcspr_failure_reason', array( 'code' => '', 'message' => '' ), $order, $subscription )`. The code goes through `sanitize_key` (max 64 characters). The message goes through `sanitize_text_field`, is truncated to 255 characters, then redacted.
    - `status` = `pending`, and `detected_at` = `updated_at` = now in UTC.

    Free has no gateway-specific reason parsing. Document that Pro adapters fill this in.
- Behaviour:
  - **Failed hook, first time:** insert the event and record attempt 1 (`source=wcs_retry`, `result=failed`). Fire `wcspr_event_detected( $id, true )`.
  - **Failed hook for an existing open event:** record the next attempt, then `update_status( $id, [pending, retrying] → retrying )`. Fire `wcspr_event_detected( $id, false )`.
  - **Failed hook for an existing final event** (recovered, unrecovered, cancelled, or manually resolved): log `info` and change nothing.
  - **Complete hook:** look the event up by renewal order. If there is none, return without doing anything, because a renewal that never failed is not ours. Otherwise run `update_status( id, open → recovered, now )` and record an attempt (`result=paid`). Fire `wcspr_event_recovered` only when the conditional update changed a row.
  - Wrap each handler in `try/catch (\Throwable)`. Log at `error` and never rethrow, so a payment request is never broken by this plugin.
- Verify first, and cite in the commit body: confirm `WC_Subscription::get_customer_id()`, `WC_Order::get_payment_method()`, `get_total()` and `get_currency()` in `vendor/php-stubs/woocommerce-stubs`.

- [ ] **Step 1: Write failing tests** (Review Focus 1):
  - `test_first_failure_creates_event_and_attempt`
  - `test_repeat_failure_same_order_increments_attempt_not_event` — fire the hook twice and assert 1 event, 2 attempts, `wcspr_event_detected` with `is_new=false` the second time.
  - `test_failure_on_final_event_is_ignored`
  - `test_complete_marks_recovered_once` — two complete calls produce one `wcspr_event_recovered`.
  - `test_complete_for_unknown_order_is_noop`
  - `test_listener_not_registered_without_wcs`
  - `test_handler_exception_logged_not_thrown`
  - `test_factory_rejects_bad_currency`
  - `test_failure_reason_filter_is_sanitized_and_redacted` — a filter returns `sk_live_x` in the message, which is stored redacted.
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run. Expected: PASS. Lint and analyze are clean.
- [ ] **Step 5:** Commit: `feat: detect failed renewals and record recovery from WCS hooks`.

### Task 3: Follow-up scheduling and the unrecovered cutoff

**Files:**
- Create: `src/Recovery/FollowUpScheduler.php`, `src/Recovery/StateCheck.php`
- Modify: `src/Admin/Settings.php` (keys `reminder_days`, `final_notice_days`, `recovery_window_days`, plus their fields and validation, as in Global Constraints)
- Modify: `src/Core/Plugin.php` (service `followup.scheduler`)
- Test: `tests/Unit/Recovery/FollowUpSchedulerTest.php`, `StateCheckTest.php`, plus additions to `SettingsTest`

**Interfaces:**
- Consumes: the `wcspr_event_detected` and `wcspr_event_recovered` actions (Task 2), `EventRepository`, `Settings`, and the logger.
- Produces:
  - `FollowUpScheduler implements Registrable`.
    - On `wcspr_event_detected` with `is_new=true`, schedule three jobs, all in group `wcspr` with `$unique=true`:
      - `as_enqueue_async_action('wcspr_send_recovery_email', array('event_id'=>$id, 'template'=>'failed'), 'wcspr', true)`
      - `as_schedule_single_action( detected + reminder_days*DAY_IN_SECONDS, 'wcspr_send_recovery_email', array('event_id'=>$id,'template'=>'reminder'), 'wcspr', true )`
      - the same call for `'final'` at `final_notice_days`
    - Also schedule `as_schedule_single_action( detected + recovery_window_days*DAY, 'wcspr_mark_unrecovered', array('event_id'=>$id), 'wcspr', true )`.
    - On `wcspr_event_recovered`, call `as_unschedule_action` for every job for that event, with the same args and group.
    - Hooks `wcspr_mark_unrecovered` → `mark_unrecovered(int $event_id): void`.
  - `StateCheck::evaluate( array $event ): string`. Returns one of `'ok'`, `'already_paid'`, `'order_missing'`, `'subscription_missing'`, `'subscription_inactive'`, `'event_closed'`.
    - It reads `wc_get_order( renewal_order_id )` (false or trashed gives `order_missing`), then `->is_paid()`.
    - It reads `wcs_get_subscription( subscription_id )`. Inactive means its status is in `cancelled|expired|trash`, read with `get_status()`; verify that in the stubs.
    - It is reused by Task 4.
- `mark_unrecovered`:
  - If `StateCheck` gives `already_paid`, do nothing. The WCS hook owns recovery (rule 3), so log `warning` "paid but no recovery hook seen".
  - If it gives `subscription_inactive`, run `update_status(open → cancelled)`.
  - If it gives `ok`, run `update_status(open → unrecovered)`.
  - If the order or subscription is missing, log a `warning` and leave the event unchanged (Review Focus 3).
  - Write an audit row for every status change, with `user_id` 0 and `action` `auto_status`.
- If Action Scheduler is unavailable, log `error` once per request and schedule nothing. Free requires WooCommerce, and WooCommerce bundles AS, so this is a defensive branch.

- [ ] **Step 1: Write failing tests:**
  - `test_new_event_schedules_three_emails_and_cutoff_with_unique`
  - `test_repeat_detection_schedules_nothing`
  - `test_recovery_unschedules_all_jobs`
  - `test_cutoff_marks_unrecovered`
  - `test_cutoff_cancelled_when_subscription_inactive`
  - `test_cutoff_paid_order_does_not_set_recovered`
  - `test_cutoff_missing_order_leaves_event_and_warns`
  - `test_settings_delays_ordering_enforced`
  - `test_settings_delays_clamped`
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run. Expected: PASS. Lint and analyze are clean.
- [ ] **Step 5:** Commit: `feat: schedule recovery follow-ups and unrecovered cutoff`.

### Task 4: Recovery emails

**Files:**
- Create: `src/Email/RecoveryEmail.php` (abstract `WC_Email` subclass), `src/Email/PaymentFailedEmail.php`, `src/Email/PaymentReminderEmail.php`, `src/Email/FinalNoticeEmail.php`, `src/Email/EmailRegistrar.php`, `src/Email/EmailDispatcher.php`, `src/Database/EmailLogRepository.php`
- Create: `templates/emails/wcspr-recovery.php`, `templates/emails/plain/wcspr-recovery.php`
- Modify: `src/Core/Plugin.php` (services `email.registrar`, `email.dispatcher`, `email.log`)
- Test: `tests/Unit/Email/EmailDispatcherTest.php`, `RecoveryEmailTest.php`, `EmailLogRepositoryTest.php`

**Interfaces:**
- Consumes: `StateCheck` (Task 3), `EventRepository`, the logger, and `RateLimiter`.
- Produces:
  - Email ids: `wcspr_payment_failed`, `wcspr_payment_reminder`, `wcspr_final_notice`. The dispatcher maps template keys `failed|reminder|final` to them.
  - `customer_email = true`. Default subjects and headings are translatable, and their placeholders are `{site_title}`, `{order_number}` and `{subscription_number}`.
  - Template variables: `email_heading`, `order`, `subscription`, `pay_url` (`$order->get_checkout_payment_url()`), `update_payment_url` (`$subscription->get_change_payment_method_url()`), `amount_html` (`wc_price( total, array('currency'=>…) )`), `additional_content`, `sent_to_admin` = false, `plain_text`, `email`.
  - The templates use WooCommerce's `emails/email-header.php` and `emails/email-footer.php` via `do_action('woocommerce_email_header'|'woocommerce_email_footer', …)`. Verify those action names in WC `class-wc-emails.php` and cite them.
  - `template_base` = `WCSPR_PATH . 'templates/'`, and the template names are `emails/wcspr-recovery.php` and `emails/plain/wcspr-recovery.php`. This lets themes override them through WC's standard locate.
  - Templates escape everything. The copy states amounts and links factually, with no urgency language that misstates consequences, and it never claims the account is suspended unless WCS has done so.
  - `EmailRegistrar implements Registrable` adds the three classes on `woocommerce_email_classes`, keyed by class name.
  - `EmailDispatcher implements Registrable` hooks `wcspr_send_recovery_email` with `( int $event_id, string $template )`, 2 args. Rejects any template outside the allowlist. Steps:
    1. Load the event. Missing, or `is_final`, logs `skipped/event_closed`.
    2. Run `StateCheck`. Anything other than `ok` logs `skipped/<code>` and sends nothing (Review Focus 2 and 3).
    3. If the email is disabled in WC settings, log `skipped/disabled`.
    4. Otherwise call `trigger( $order, $subscription )`. Log `sent`, or `failed/send_false` when `send()` returns false.

    Exceptions are caught, logged at `error`, and recorded as `failed/exception`.
  - `EmailLogRepository::record( int $event_id, string $template, string $status /* sent|failed|skipped */, string $code ): bool` and `for_event( int $event_id ): array`. No recipient address or body is stored.
  - Test email: admin-post action `wcspr_test_email`, with a nonce, cap `SETTINGS`, and `RateLimiter` at 5 per 600 s per user. It sends the chosen template to **the current user's own email only**. It uses a preview built from the most recent real event if one exists. If none exists, it shows an admin notice "No failed payment exists yet to preview" and sends nothing, so there is no fake order. Redirect back with a notice.
- Verify first, and cite: the `WC_Email::init_form_fields()` signature, how `WC_Email` locates templates through `template_base` (WC source `get_template()`/`locate_template`), and `WC_Order::is_paid()` in the stubs.

- [ ] **Step 1: Write failing tests:**
  - `test_dispatch_skips_when_already_paid_and_logs` (Review Focus 2)
  - `test_dispatch_skips_when_order_missing` (Review Focus 3)
  - `test_dispatch_skips_closed_event`
  - `test_dispatch_rejects_unknown_template`
  - `test_send_false_logged_failed`
  - `test_exception_logged_not_thrown`
  - `test_templates_escape_all_dynamic_values` — use the spy style from Phase 2's `SettingsTest`.
  - `test_email_log_stores_no_address`
  - `test_registrar_adds_three_classes`
  - `test_test_email_requires_nonce_cap_and_rate_limit`
  - `test_test_email_without_events_sends_nothing`
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run. Expected: PASS. Lint and analyze are clean.
- [ ] **Step 5:** Commit: `feat: add recovery emails with pre-send state checks`.

### Task 5: Failed Payments tab, event detail, manual status and customer history

**Files:**
- Create: `src/Admin/EventsListTable.php`, `src/Admin/EventsTablePresenter.php`, `src/Admin/EventDetail.php`, `src/Admin/ManualStatusHandler.php`
- Create: `templates/admin/tab-failed-payments.php`, `templates/admin/event-detail.php`
- Modify: `src/Admin/Tabs.php` (add `failed-payments` with cap `VIEW`, placed after `dashboard`), `src/Core/Plugin.php`
- Test: `tests/Unit/Admin/EventsTablePresenterTest.php`, `ManualStatusHandlerTest.php`, `EventDetailTest.php`, `TabsTest` updates

**Interfaces:**
- Consumes: `EventRepository`, `AttemptRepository`, `EmailLogRepository`, `AuditRepository`, `Guard`, `Request`, and `EventStatus`.
- Produces:
  - List columns:
    - detected (site time)
    - subscription (`#id`, linked to `get_edit_order_url` when the user can `edit_shop_orders`; verify in the stubs)
    - renewal order (the same way)
    - customer (display name, read at render time via `get_userdata`; `—` if the user was deleted)
    - gateway
    - amount (`wc_price` with currency)
    - status badge (`wcspr-badge--{status}`, allowlisted)
    - attempts
  - Filters: status (enum), `date_from`/`date_to` (`Request::date`), `customer_id`, and search. The search box accepts an order or subscription number (an int that matches either id), or an email. An email is resolved to a user id via `get_user_by('email')`; an unknown email matches no rows. 20 rows per page.
  - Detail view (`tab=failed-payments&event=<id>`, cap `VIEW`): the event fields, attempts, email log, audit trail, and a link to "all events for this customer" (the `customer_id` filter).
  - `ManualStatusHandler` hooks `admin_post_wcspr_update_status`.
    - Checks: `check_admin_referer('wcspr_update_status_<id>')`, then `Guard::require_cap( MANAGE )`.
    - Allowed targets: `manually_resolved`, `unrecovered`, `cancelled`, `recovered`.
    - Allowed only from open statuses. `unrecovered` may also move to `manually_resolved`.
    - `recovered` is allowed only if `wc_get_order( renewal_order_id )` exists and `is_paid()` is true (rule 3). Otherwise it fails with a notice.
    - Writes an audit row (`manual_status`, with from/to), and on `recovered` fires `wcspr_event_recovered`.
    - Redirects with a `wcspr_notice` code. The message comes from a fixed allowlist, never echoed from the request.
  - The status form shows only when the user has `MANAGE`. Support staff (`VIEW` only) see the data read-only.

- [ ] **Step 1: Write failing tests:**
  - `test_presenter_escapes_and_allowlists_status`
  - `test_presenter_customer_deleted_shows_dash`
  - `test_email_search_resolves_to_customer_id`
  - `test_unknown_email_matches_nothing`
  - `test_manual_status_requires_nonce_and_manage_cap`
  - `test_manual_recovered_requires_paid_order`
  - `test_manual_invalid_transition_rejected`
  - `test_manual_change_audited`
  - `test_support_staff_sees_no_status_form`
  - `test_notice_code_allowlisted`
  - `test_list_paginates_large_result` (Review Focus 5) — the repository is asked for page N with `per_page` 20, and total 10,000 renders pagination.
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run. Expected: PASS. Lint and analyze are clean.
- [ ] **Step 5:** Commit: `feat: add failed payments history, detail and manual status`.

### Task 6: Dashboard metrics, Reports tab and CSV export

**Files:**
- Create: `src/Reports/Metrics.php`, `src/Reports/CsvExporter.php`, `src/Reports/CsvCell.php`
- Create: `templates/admin/tab-reports.php`
- Modify: `templates/admin/tab-dashboard.php` (real metrics, with the empty state kept for 0 events), `src/Admin/Tabs.php` (add `reports`, cap `VIEW`), `src/Core/Plugin.php`
- Test: `tests/Unit/Reports/MetricsTest.php`, `CsvExporterTest.php`, `CsvCellTest.php`, and a dashboard template test

**Interfaces:**
- Consumes: `EventRepository::metrics`, `breakdown`, `stream` (Task 1), and `AuditRepository::recent`.
- Produces:
  - `Metrics::for_range( string $from_ymd, string $to_ymd ): array`, which returns the following keys:
    - `total`, `recovered`, `pending` (pending + retrying), `unrecovered`
    - `success_rate`: recovered ÷ (recovered + unrecovered + cancelled + manually_resolved) as a percentage, one decimal place. It is `null` when the denominator is 0, and the template shows `—`.
    - `revenue` (currency ⇒ decimal string)
    - `recent_events` (5)
    - `recent_activity` (10 audit rows)
    - The default range is the last 30 days in site time, converted to UTC bounds.
  - Dashboard: cards for Total failed / Recovered / Pending / Success rate / Revenue recovered (one line per currency, `wc_price`), then recent events and recent activity. With 0 events in range it keeps the existing empty state. No fake numbers.
  - Reports tab:
    - date range filter (`Request::date`)
    - recovered vs unrecovered
    - breakdown tables by gateway and by failure code (`(none)` for empty)
    - a per-customer link into the Failed Payments filter
  - CSV export:
    - Route: `admin_post_wcspr_export_csv`, with `check_admin_referer('wcspr_export_csv')` and `Guard::require_cap( EXPORT )`.
    - Accepts the same filters as the list.
    - Headers: `Content-Type: text/csv; charset=utf-8`, `Content-Disposition: attachment; filename="wcspr-failed-payments-<Y-m-d>.csv"`, `X-Content-Type-Options: nosniff`.
    - Streams rows in 500-row keyset pages (Review Focus 5).
    - Columns: `event_id, detected_at_utc, status, subscription_id, renewal_order_id, customer_id, gateway, amount, currency, failure_code, attempts, recovered_at_utc`. There is no email or name column (rule 5 and data minimization).
    - Every cell passes through `CsvCell::safe( string ): string`, which prefixes `'` when the cell starts with `=`, `+`, `-`, `@`, a tab or a CR.
    - Write rows with `fputcsv` to `php://output`.
    - The audit row `csv_export` stores the filter set and the row count.

- [ ] **Step 1: Write failing tests:**
  - `test_success_rate_null_when_no_closed_events`
  - `test_success_rate_one_decimal`
  - `test_revenue_never_summed_across_currencies` (Review Focus 4)
  - `test_dashboard_empty_state_when_zero`
  - `test_dashboard_renders_each_currency_separately`
  - `test_csv_formula_injection_guarded` — `=cmd`, `+1`, `-1`, `@x`, tab and CR are prefixed; a plain `-` inside text isn't.
  - `test_csv_requires_nonce_and_export_cap`
  - `test_csv_streams_in_pages_of_500` — the repository `stream` is called with `after_id` advancing.
  - `test_csv_has_no_pii_columns`
  - `test_csv_export_audited`
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run. Expected: PASS. Lint and analyze are clean.
- [ ] **Step 5:** Commit: `feat: add recovery metrics, reports and safe CSV export`.

### Task 7: Privacy exporter and eraser, and recovery-data retention

**Files:**
- Create: `src/Privacy/PrivacyHandler.php`
- Modify: `src/Logging/RetentionCleanup.php` (also delete events older than `event_retention_days`, cascading to their attempts and email logs), `src/Admin/Settings.php` (key `event_retention_days`: int clamped 30–3650, default 730), `src/Core/Plugin.php`
- Test: `tests/Unit/Privacy/PrivacyHandlerTest.php`, and updates to `RetentionCleanupTest` and `SettingsTest`

**Interfaces:**
- Consumes: `EventRepository::paginate`, `anonymize_customer`, `delete_older_than`; `AttemptRepository`; `EmailLogRepository`.
- Produces:
  - `PrivacyHandler implements Registrable`, which adds an exporter and an eraser under the key `smart-payment-recovery`. Before writing them, verify the eraser registration array key names (`eraser_friendly_name` vs `exporter_friendly_name`) in WP core `wp-admin/includes/ajax-actions.php`, and cite the file. This item was unverified during planning.
  - The exporter resolves the email to a user with `get_user_by('email')`. An unknown email returns `done=true` with empty `data`. It pages through events, 50 per page: `group_id='wcspr-payment-recovery'`, `group_label` "Payment recovery". Each item has `item_id='wcspr-event-<id>'` and data: detected date, status, subscription number, order number, amount with currency.
  - The eraser calls `anonymize_customer(user_id)`, setting `customer_id=0` on the user's events, and returns `items_removed = count > 0` and `items_retained=false`. Amounts and order ids are kept, because they are the store's financial records. The eraser's `messages` explain that, in translatable text.
  - Retention: delete in batches of 500, with a maximum of 20 batches per run. Delete child rows first (attempts and emails for those event ids), using a prepared `IN` with `implode( ',', array_fill( 0, n, '%d' ) )`.

- [ ] **Step 1: Write failing tests:**
  - `test_export_unknown_email_returns_done_empty`
  - `test_export_pages_and_shape`
  - `test_erase_anonymizes_and_reports_counts`
  - `test_retention_deletes_children_first_in_batches`
  - `test_event_retention_setting_clamped`
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run. Expected: PASS. Lint and analyze are clean.
- [ ] **Step 5:** Commit: `feat: add privacy export/erase and recovery data retention`.

### Task 8: Email tab, the Upsell class and the Pro Features tab

**Files:**
- Create: `src/Upsell/Upsell.php`, `templates/admin/tab-emails.php`, `templates/admin/tab-pro.php`
- Modify: `src/Admin/Tabs.php` (add `emails` with cap `SETTINGS` and `pro` with cap `VIEW`, last in order), `src/Core/Plugin.php`
- Test: `tests/Unit/Upsell/UpsellTest.php`, and tests for the two templates

**Interfaces:**
- Consumes: `Settings::upgrade_url()` from Phase 2 (a constant plus an https-checked filter).
- Produces:
  - `Upsell::features(): array<string, array{title:string, description:string, anchor:string}>`. One entry for each Pro area in master-prompt §4:
    - `smart-retries`
    - `card-expiry`
    - `ai-emails`
    - `churn-scoring`
    - `send-time`
    - `sms-whatsapp`
    - `email-marketing`
    - `advanced-reporting`
    - `win-back`
    - `save-offers`
    - `priority-alerts`

    Descriptions are translatable, factual and present tense about the Pro edition ("Available in Pro: …"). They never say the feature works in Free.
  - `Upsell::url( string $feature ): string` builds `Settings::upgrade_url() . '#' . anchor`. Unknown features use the bare URL.
  - `Upsell::badge(): string` returns `<span class="wcspr-badge wcspr-badge--pro">Pro</span>`, escaped.
  - Pro tab: a grid of cards, each with a badge, title, description and an "Learn more" link (`target="_blank" rel="noopener noreferrer"`). **There is no Pro code, no disabled fake controls, and no licence prompt in Free.** This satisfies WP.org guideline 5 and rule 6.
  - Email tab, cap `SETTINGS`:
    - a table of the three emails with enabled/disabled state (read from WC settings);
    - a "Manage" link to `admin.php?page=wc-settings&tab=email&section=<lowercased class name>` (verify the WC section-slug format in the WC source or stubs, and cite it);
    - a test-email form per template, posting to `wcspr_test_email` from Task 4;
    - the current delay settings shown read-only, with a link to the Settings tab.

- [ ] **Step 1: Write failing tests:**
  - `test_features_cover_all_pro_areas` — exactly the 11 keys listed.
  - `test_feature_urls_use_upgrade_url_and_anchor`
  - `test_pro_tab_contains_no_form_or_input` — the output has no `<form`, `<input` or `disabled`.
  - `test_pro_links_noopener`
  - `test_email_tab_requires_settings_cap`
  - `test_email_tab_escapes`
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run. Expected: PASS. Lint and analyze are clean.
- [ ] **Step 5:** Commit: `feat: add email management tab and Pro features page`.

### Task 9: Phase 3a verification and report

**Files:**
- Create: `docs/phase-3a-report.md`
- Modify: `CLAUDE.md` (Status line for Phase 3a)

- [ ] **Step 1:** Run `composer test`, `composer lint`, `composer analyze` and `composer test:perf`, and paste the real summaries. Expected: all green; the integration suite is skipped, and the report says why.
- [ ] **Step 2:** Run a grep audit of `plugins/smart-payment-recovery/`:
  - Any WCS symbol other than the verified list in Global Constraints. Expected: none, or each one cited.
  - `postmeta`, `wc_orders` or `posts` in SQL. Expected: none.
  - `declare_compatibility`. Expected: none.
  - Unprepared `$wpdb->` calls. Expected: none, apart from the documented DROP in the Uninstaller.
- [ ] **Step 3:** Write the report with these sections, in order:
  1. Summary.
  2. What was built.
  3. Files.
  4. Test results.
  5. Grep audit.
  6. Known gaps: no WCS sandbox run; integration tests not run; Phase 3b blocked on the WCS source; no browser check; WCS's own on-hold email may be sent alongside ours. That overlap is documented, not suppressed, because suppressing it needs unverified WCS email APIs.
  7. Decisions made during execution.
  8. Carry to 3b / 4.
- [ ] **Step 4:** Commit: `docs: add phase 3a report`.
- [ ] **Step 5:** The final whole-branch review is run by the controller, before the report is finalized, as in Phase 2.
