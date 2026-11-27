# Smart Payment Recovery for WooCommerce — Architecture & Roadmap (Phase 1 design)

Date: 2026-11-27 · Status: **awaiting approval** · Source of truth for features: `master-prompt.docx`

## 1. Intent

Recover failed WooCommerce Subscriptions renewal payments and reduce involuntary churn, sold as a
Free edition (WordPress.org) and a licensed Pro add-on (private distribution). Quality bar:
commercial, secure, no fake functionality, nothing claimed that wasn't verified.

**Goals:** reliable failure detection, safe retries that never double-charge, recovery
communication, honest reporting, strict Free/Pro boundary, WP.org-compliant Free.
**Non-goals:** our own payment processing, storing card data, supporting non-WCS subscription plugins (v1).
**Anti-goals (failure even if it "works"):** a double charge; marking a payment recovered that
the gateway didn't confirm; Free shipping locked premium code; fighting WCS over subscription status.

## 2. Decisions (approved 2026-11-27)

| # | Decision |
|---|---|
| AD-1 | **Pro is an add-on to Free.** Pro declares `Requires Plugins: smart-payment-recovery` and only adds modules through Free's extension points. Free is the single event processor. |
| AD-2 | **WCS owns retry charging.** WooCommerce Subscriptions' retry system is the only thing that charges a card. We configure its rules via its filters, observe its retries, and own detection, communication, grace policy, reporting. |
| AD-3 | **PHP 7.4+**, **WP 6.5+** (needed for `Requires Plugins`). WC / WCS minimums set to the versions we actually test in Phase 3 (rule 10). |
| AD-4 | Public name **"Smart Payment Recovery for WooCommerce"**, slug/text domain `smart-payment-recovery`; Pro: `smart-payment-recovery-pro`. |
| AD-5 | Monorepo with both plugins (layout §4). |

### Consequences of AD-1 for the spec's activation rules (§2 of master prompt)
- Rules 1 & 9 (never two copies / never double-process): satisfied structurally — only Free
  registers the detection hooks; Pro has no detection code.
- Rules 2 & 4 (auto-deactivate / auto-reactivate Free): **not applicable** under the add-on
  model; documented as a deliberate deviation in `FREE_VS_PRO.md`.
- Rule 5 (Free deactivated → Pro deactivated): WP 6.5 dependency handling blocks deactivating
  Free while Pro is active; Pro additionally self-guards (no-op + notice) if Free is missing/outdated.
- Rules 6, 7, 10 (no fatals, min versions): Pro checks `WCSPR_VERSION` against a minimum before
  loading any module; Free checks WC + WCS presence/versions before registering anything.

### Consequences of AD-2
- Free "basic retry schedule" = an admin UI that writes retry rules into WCS through its
  rule filter (intervals, max attempts, subscription status during retries). No Action
  Scheduler job of ours ever calls a gateway.
- If the store disables WCS retries, we still detect + communicate and show an admin notice
  that retries are off.
- To avoid duplicate customer emails, we offer to suppress WCS's own retry emails when ours are on.
- Pro "smart retries" (time-of-day jitter, backoff, skip permanent declines, max attempts)
  are implemented as **dynamic per-order WCS retry rules**, not as a separate charger.
- Pro "manual retry" triggers WCS's own retry/renewal-payment mechanism after a state re-check,
  with idempotency (rule 4 of CLAUDE.md).
- **Every WCS hook/filter named below must be verified against WCS source before use** (Context7
  needs `/mcp` authorization; otherwise WCS source in the test site). Names in §6 are candidates.

## 3. Approaches considered

- Retry ownership: (a) WCS owns charging — **chosen**, lowest double-charge risk, least
  code that touches money; (b) we own retries — more control, but we'd carry all charge safety
  and must disable WCS retries; (c) configurable — doubles the test matrix.
- Editions: (a) add-on — **chosen**, no duplicated classes, WP.org-friendly; (b) superset
  with auto-deactivation — literal to spec, but needs version-guarded shared code and is fragile.

## 4. Repository layout

```
/
├─ CLAUDE.md, master-prompt.docx, docs/ (architecture, specs, the §17 docs)
├─ plugins/
│  ├─ smart-payment-recovery/            FREE
│  │  ├─ smart-payment-recovery.php      bootstrap only (header, constants, requirement check, boot)
│  │  ├─ src/  (PSR-4 SmartPaymentRecovery\)
│  │  │   Core/       Plugin, Container, Requirements, Activator, Deactivator, Capabilities
│  │  │   Database/   Schema, Migrator, repositories (Events, Attempts, Emails, Audit, Log)
│  │  │   Detection/  WcsListener (failure + recovery), EventFactory
│  │  │   Retry/      RetryRulesProvider (WCS rule filter), RetryObserver
│  │  │   Grace/      GracePolicy
│  │  │   Email/      WC_Email subclasses, Mailer, TestEmail
│  │  │   Gateways/   GatewayAdapterInterface, capability registry, Stripe/PPCP/AuthNet adapters (read-only capability detection in Free)
│  │  │   Admin/      Menu, tab controllers, list tables, Settings (Settings API), Notices
│  │  │   Reports/    Metrics, CsvExporter (formula-injection guard)
│  │  │   Rest/       wcspr/v1 controllers (admin-only, cap-checked)
│  │  │   Security/   Request, Nonce, RateLimiter, Redactor
│  │  │   Logging/    Logger (WC_Logger-backed + DB table), levels, redaction
│  │  │   Privacy/    exporter, eraser, retention cleanup
│  │  │   Upsell/     Upsell (feature list, URLs, badges, locked tabs) — no premium code
│  │  │   Extension/  public hooks/interfaces Pro uses (module registry, tab registry)
│  │  ├─ assets/{css,js}/  templates/  languages/  readme.txt  uninstall.php
│  └─ smart-payment-recovery-pro/        PRO
│     ├─ smart-payment-recovery-pro.php
│     └─ src/ (PSR-4 SmartPaymentRecovery\Pro\)
│         Licensing/ Updater/ SmartRetry/ CardExpiry/ AI/ Messaging/ Integrations/ Analytics/
│         ABTesting/ Winback/ SaveOffers/ Alerts/ Churn/ SendTime/
├─ tests/{Unit,Integration,Security,e2e}/
├─ bin/  build-zips, install-wp-tests
└─ composer.json, phpcs.xml.dist, phpstan.neon.dist, phpunit.xml.dist, package.json
```

Prefixes: options/hooks/tables `wcspr_` (Free), `wcspr_pro_` (Pro); REST `wcspr/v1`;
namespace `SmartPaymentRecovery\` (renamed from `WCSmartPaymentRecovery` to match AD-4 — **my call**).
Free vendor deps (if any) are prefixed/scoped; WP.org build uses a classmap autoloader.

## 5. Data model (Free; Pro adds its own `wcspr_pro_*` tables)

All via `dbDelta` + `wcspr_db_version` option; per-site tables on multisite (`$wpdb->prefix`).
No customer PII duplicated — we store IDs and read names/emails from WC at render time.

| Table | Key columns | Notes |
|---|---|---|
| `wcspr_events` | id, subscription_id, renewal_order_id, customer_id, gateway_id, amount (decimal 19,4), currency, failure_code, failure_message (redacted, truncated), status, detected_at, recovered_at, updated_at | **UNIQUE(renewal_order_id)** = dedupe; status ∈ pending, retrying, recovered, unrecovered, cancelled, manually_resolved; indexes on (status, detected_at), customer_id, subscription_id |
| `wcspr_attempts` | id, event_id, attempt_no, source (wcs_retry / manual / customer_payment), order_id, result, created_at | UNIQUE(event_id, attempt_no) |
| `wcspr_emails` | id, event_id, template, status, error_code, sent_at | delivery attempts as reported by `wp_mail`; no bodies, no addresses |
| `wcspr_audit` | id, user_id, action, object_type, object_id, context (JSON, redacted), ip_hash, created_at | admin actions + failed authZ |
| `wcspr_log` | id, level, channel, message, context, event_id, created_at | central logger; retention cleanup |

Recovery = renewal order reaches a paid status reported by WooCommerce (rule 3). Never set by us.

## 6. Free feature design (Phase 3)

- **Detection:** listen to WCS renewal-failure and renewal-complete hooks (candidates:
  `woocommerce_subscription_renewal_payment_failed`, `woocommerce_subscription_renewal_payment_complete`),
  plus WCS retry hooks to log attempts. Idempotent insert keyed on renewal order. Works with HPOS
  (WC CRUD only, no postmeta SQL).
- **Retry config:** intervals + max attempts + subscription status during retries, written into
  WCS rules via its default-rules filter. Validation: ascending intervals, caps on count/intervals.
- **Recovery emails:** `WC_Email` subclasses (failure notice, reminder, final notice), editable
  subject/heading/body, placeholders, link to the renewal order's pay page and/or change-payment-method
  page (both WCS/WC URLs, logged-in customer only). Test email: cap-checked, nonce, rate-limited,
  sends to the current admin only. Sent via Action Scheduler jobs with unique action args.
- **Grace period:** expressed through WCS retry-rule status ("keep active for N days, then on-hold").
  We do not change subscription status directly; a grace-expiry job only updates our event state and
  triggers the final-notice email.
- **Dashboard / reports:** totals, recovered count/revenue, pending, success %, recent events, recent
  activity; date filters, breakdown by failure reason and gateway, customer history, CSV export
  (streamed, paginated, formula-guarded, cap `wcspr_export_reports`).
- **Manual status update:** cap `wcspr_manage_recovery`, nonce, audit-logged; cannot set "recovered" unless the
  order is actually paid (otherwise "manually_resolved").
- **Capabilities** (matrix from `spr-security-requirements`): `wcspr_view_recovery` (admin, shop manager,
  support staff), `wcspr_manage_recovery`, `wcspr_manage_settings`, `wcspr_export_reports` (admin, shop manager),
  `wcspr_view_logs` (admin; shop manager configurable). Support staff = new role `wcspr_support` (read +
  `wcspr_view_recovery`) — **my call**. Granted on activation, filterable.
- **Upsell / Pro Features tab:** one `Upsell` class; locked items link to configurable sales URLs;
  no premium code paths in Free (WP.org guideline 5: no trialware).
- **Admin UI:** native WP admin, tabbed page under WooCommerce menu, `WP_List_Table`, assets enqueued
  only on our screen, no inline CSS/JS.

## 7. Pro (Phase 4–5) — summary

Bootstrap checks Free version → registers modules through Free's `Extension` registry. Licensing
against our server (activation/validation/deactivation, signed responses, cached status, grace on
downtime, never disables data access on expiry). Updater via `pre_set_site_transient_update_plugins`
with authenticated downloads. Modules: smart retry rules (dynamic WCS rules), manual retry, card expiry
(WC payment tokens' expiry fields only), AI emails (provider abstraction, review/approve, non-AI fallback),
churn score (explainable, labelled as prediction), send-time suggestion, Twilio SMS/WhatsApp (opt-in
only), Mailchimp/Klaviyo (consented events), advanced reports, A/B tests, win-back coupons, save offers
(pause/downgrade only where WCS allows), priority alerts. Licensing server API contract is an open item.

## 8. Gateway reality (documented honestly)

Retries are executed by WCS calling each gateway's `scheduled_subscription_payment` handler. Our
adapters only **detect capabilities** (supports subscriptions, payment-method change, token expiry
data, webhook confirmation) and map failure codes to permanent/temporary for Pro. Stripe, PayPal
Payments and Authorize.Net support is listed as "planned" until tested in sandbox; unsupported
operations are stated in `GATEWAY_COMPATIBILITY.md`. Async confirmations (e.g. SCA, webhooks) are
handled by the gateway plugin; we only react to resulting order status changes.

## 9. Key risks

1. WCS API names/behaviour unverified → verify before Phase 3; stop and ask if unverifiable.
2. No WCS licence/test site yet → integration tests blocked (see §11).
3. Duplicate emails with WCS's own retry emails → suppression setting, default on when ours enabled.
4. PHP 7.4 locally is EOL → also test on PHP 8.2/8.3 in CI.
5. WP.org review of upsell UI → follow `spr-wporg-compliance`.

## 10. Roadmap

| Phase | Output | Done when |
|---|---|---|
| 2 Free foundation | composer + PHPCS/PHPStan/PHPUnit setup, bootstrap, Requirements, Container, activation (tables, caps), Logger, Security utils, admin menu + empty-state dashboard, Settings API skeleton | lint/analyze/unit tests green; activates on a WP+WC site without WCS showing a clear notice |
| 3a Free recovery (verified APIs) | detection, recovery history, manual status, recovery emails, dashboard metrics, reports, CSV, privacy, Upsell tab | unit tests green; integration on WP+WC+WCS sandbox when available; HPOS declared only after tested |
| 3b Retry config + grace | WCS retry-rule settings, grace period | blocked until licensed WCS plugin source is available to verify its retry APIs (decided 2026-11-27) |
| 4 Pro core | bootstrap, licensing, updater, Pro tabs, smart retry, manual retry, card expiry | licence + update tests against a mock server |
| 5 Integrations/AI | AI, Twilio/WhatsApp, Mailchimp/Klaviyo, churn, send-time, win-back, save offers, alerts, A/B | HTTP mocked tests + sandbox runs |
| 6 Security/QA | audit, static analysis, security tests, WP.org Plugin Check | no critical/high open |
| 7 Release | ZIPs, docs (§17), checklists | install/uninstall verified |

Each phase is planned (writing-plans), built test-first, and reported with files changed + test output.

## 11. Open items (needed, not blocking Phase 2)

1. Test site with WooCommerce **Subscriptions** (paid) — do you have a licence? Phase 3 needs it.
2. Local WordPress + MySQL for integration tests (LocalWP, XAMPP or Docker — none detected on PATH).
3. Licensing server: existing (send API docs) or to be specified by us?
4. Pro sales URL(s) for the Upsell class (placeholder `https://YOUR-DOMAIN.com/payment-recovery/` until then).
5. Node.js LTS (needed for asset build + Playwright), `gh` CLI auth, and authorizing Context7 via `/mcp`.

## 12. Calls I made (please check)

- Namespace `SmartPaymentRecovery\`; keep `wcspr_` prefixes.
- Plugin admin page under the WooCommerce menu.
- Emails built as `WC_Email` subclasses so they use the store's WC email styling.
- No customer PII copied into our tables.
- Free ships Stripe/PPCP/AuthNet capability detection (read-only); smart failure-code mapping is Pro.
