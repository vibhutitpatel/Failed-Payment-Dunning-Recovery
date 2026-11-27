# CLAUDE.md — WooCommerce Smart Payment Recovery (Free + Pro)

Commercial WooCommerce plugin that detects failed subscription renewal payments, retries them
safely, and runs customer recovery communication. Two editions: **Free** (WordPress.org) and
**Pro** (private distribution, licensed). The full product spec is `master-prompt.docx` in the repo root.
It is the source of truth for features.

## Status

- Phase 1 (audit and architecture): **in progress**. **No feature code until the user approves the
  development plan.** See `docs/ENVIRONMENT_READINESS.md`.
- Open architecture decisions (must be resolved before Phase 2), recorded below once decided.

## Architecture decisions

| # | Decision | Status |
|---|---|---|
| AD-1 | Pro is an **add-on** to Free (`Requires Plugins`); Free is the only event processor | **decided 2026-11-27** |
| AD-2 | **WCS owns retry charging**; we configure WCS retry rules via filters and handle detection, comms, grace, reports | **decided 2026-11-27** |
| AD-3 | PHP **7.4+**, WP **6.5+**; WC/WCS minimums = versions actually tested | **decided 2026-11-27** |
| AD-4 | Name "Smart Payment Recovery for WooCommerce", slug/text domain `smart-payment-recovery` (Pro: `smart-payment-recovery-pro`) | **decided 2026-11-27** |
| AD-5 | Repo layout: monorepo with both plugins (below, with new slugs) | proposed |

Full design: `docs/superpowers/specs/2026-11-27-smart-payment-recovery-architecture-design.md`.
The slugs/namespace in the layout below are superseded by that design (`SmartPaymentRecovery\`).

## Proposed repository layout (AD-5, pending approval)

```
/                                   repo root (git)
├─ CLAUDE.md, master-prompt.docx, docs/
├─ plugins/
│  ├─ wc-smart-payment-recovery/        FREE  (WordPress.org)
│  │  ├─ wc-smart-payment-recovery.php  bootstrap only
│  │  ├─ src/   (PSR-4: WCSmartPaymentRecovery\)
│  │  │   Admin/ Core/ Database/ Detection/ Retry/ Email/ Gateways/ Reports/ Rest/ Security/ Logging/ Privacy/
│  │  ├─ assets/{css,js}/  templates/  languages/  readme.txt  uninstall.php
│  └─ wc-smart-payment-recovery-pro/    PRO   (private ZIP)
│     ├─ wc-smart-payment-recovery-pro.php
│     └─ src/   (PSR-4: WCSmartPaymentRecovery\Pro\)
│         Licensing/ Updater/ SmartRetry/ CardExpiry/ AI/ Messaging/ Integrations/ Analytics/ ABTesting/ Winback/ SaveOffers/ Alerts/
├─ tests/{Unit,Integration,Security,e2e}/
├─ bin/   build-zips, install-wp-tests
└─ composer.json, phpcs.xml.dist, phpstan.neon.dist, phpunit.xml.dist, package.json
```

## Skills — use automatically

| When the task involves… | Load |
|---|---|
| Bootstrap, editions, activation coordination, Upsell, licensing, updater | `spr-free-pro-architecture` |
| Failed-payment detection, retries, gateways, webhooks, tokens, grace/pause, coupons | `spr-payment-recovery-safety` + `wp-dev-skills:wp-woocommerce` |
| Any request handling, output, SQL, REST/AJAX, caps, secrets, logs, CSV, privacy | `spr-security-requirements` |
| Tests, CI, sandbox, "is it done?" | `spr-testing-qa` + `wp-dev-skills:wp-plugin-testing` |
| Free readme/header/upsell/packaging/WP.org | `spr-wporg-compliance` + `wp-dev-skills:wp-org-submission` |
| Custom tables, migrations | `wp-dev-skills:wp-database` |
| Action Scheduler jobs | `wp-dev-skills:wp-background-processing` |
| Emails | `wp-dev-skills:wp-email-templates` |
| Strings / POT | `wp-dev-skills:wp-i18n-workflow` |
| PHPCS setup/fixes | `wp-dev-skills:wp-coding-standards` |
| JS/CSS build | `wp-dev-skills:wp-build-tools` |
| Multisite | `wp-dev-skills:wp-multisite` |
| Security audit before merge/release | `wp-dev-skills:wp-plugin-audit`, then `claude-security:claude-security` |
| Releases / version bumps | `wp-dev-skills:wp-plugin-release` |
| Git commits / PRs | `wp-dev-skills:wp-github-flow` |
| New feature planning | `superpowers:brainstorming` → `superpowers:writing-plans` |
| Implementation | `superpowers:test-driven-development`, `superpowers:verification-before-completion` |
| Bugs | `superpowers:systematic-debugging` |

`wp-dev-skills:wp-freemius` does **not** apply (own licensing server).

## Development rules (non-negotiable)

1. No fake functionality, empty critical methods, or placeholder return values in business logic.
2. Never guess an API. Verify WooCommerce / WCS / gateway hooks and methods (Context7, vendor
   source, official docs) before use, and cite the source in the PR. If it can't be verified, stop and ask.
3. Never mark a payment recovered until WooCommerce/the gateway confirms it.
4. Never charge twice: idempotency key + unique DB index + pre-charge state re-check.
5. Never store or log PAN, CVV, raw tokens, API secrets or licence keys.
6. Strict Free/Pro boundary. No premium code in Free, and Pro never redeclares Free classes.
7. Never modify WordPress, WooCommerce or third-party plugin files.
8. Keep PHP / CSS / JS separate. Enqueue assets only on plugin screens.
9. Never silently swallow errors. Log through the central logger with redaction.
10. Do not declare compatibility (HPOS, WP/WC versions, gateways) unless it was actually tested.
11. Never claim absolute security in code, docs or UI.
12. Work phase by phase (master-prompt §18). Report files changed, tests run and failures, honestly.

## Coding standards

- PHP: WordPress Coding Standards (WordPress-Extra + WordPress-Docs) + WooCommerce sniffs,
  PHPStan (level to be agreed, starting at 5) with WordPress + WooCommerce stubs.
- OOP, namespaces, Composer PSR-4 autoload (classmap fallback allowed for WP.org builds),
  constructor DI via a small container, and hooks registered in dedicated `register()` methods.
- Prefixes: `wcspr_` (Free), `wcspr_pro_` (Pro); REST namespace `wcspr/v1`.
- Settings API for settings, `WP_List_Table` for admin tables, Action Scheduler for jobs
  (WP-Cron fallback only when AS is unavailable), dbDelta + a versioned schema option for tables.
- All strings translatable with the correct text domain.

## Security requirements (summary — full list in `spr-security-requirements`)

Sanitize every input · escape late · `$wpdb->prepare()` everywhere · custom capabilities checked
server-side on every action · nonces for CSRF (never as authZ) · webhook signature + replay checks ·
secrets server-side only and redacted · CSV formula-injection guard · privacy exporters/erasers ·
retention cleanup · rate limits on manual retry/test email/AI/messaging.

## Testing instructions

```
composer install
composer lint            # PHPCS
composer analyze         # PHPStan
composer test            # PHPUnit (unit + integration)
npm run test:e2e         # Playwright against a LOCAL test site
```
(Scripts are created in Phase 2 — names are fixed now.)

**Test data and credentials, hard rules:**
- Sandbox/test-mode gateway keys only, from a git-ignored `.env.testing` or CI secrets.
- No production databases, customer exports, real emails/phone numbers or live keys on any
  machine or site used by PHPUnit, Playwright or Claude tools.
- Mail → Mailpit or `pre_wp_mail`. HTTP to external APIs → mocked via `pre_http_request`.
- Never trigger a real payment retry against a live customer.

## Environment notes

- Project folder is on the developer's Windows PC: `D:\wp\AI Plugins\Failed Payment  Dunning Recovery`
  (note the double space). Remote: `github.com/vibhuti-crescentek/Failed-Payment-Dunning-Recovery`.
- Run `scripts/check-dev-env.ps1` to verify local tooling.
