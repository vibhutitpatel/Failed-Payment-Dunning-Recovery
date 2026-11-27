---
name: spr-testing-qa
description: Use when writing, running or planning tests for WooCommerce Smart Payment Recovery (Free or Pro) — PHPUnit unit/integration tests, security tests, Free/Pro coexistence tests, gateway sandbox tests, Playwright admin UI checks, CI setup, or before claiming any feature is complete. Triggers: "test", "PHPUnit", "integration test", "sandbox", "staging", "Playwright", "CI", "does it work", "verify", "test data", "fixtures".
---

# Smart Payment Recovery — Testing & QA

Generic setup patterns live in `wp-dev-skills:wp-plugin-testing`. Use
`superpowers:test-driven-development` for new behaviour and
`superpowers:verification-before-completion` before claiming success.

## Test layers

| Layer | Tooling | Lives in | Covers |
|---|---|---|---|
| Unit | PHPUnit + Brain Monkey | `tests/Unit` | pure logic: retry scheduler maths, failure classification, churn score, idempotency key, Upsell URLs, sanitizers |
| Integration | PHPUnit + WP test suite + WooCommerce + WCS | `tests/Integration` | activation/deactivation, dbDelta + migrations, hooks firing, HPOS on/off, multisite, Free/Pro coexistence, caps |
| Security | PHPUnit integration | `tests/Security` | XSS output, SQLi payloads, CSRF (missing/invalid nonce), capability denial per role, REST permission callbacks, webhook forgery & replay, duplicate retry, secret leakage in logs/REST/JS |
| E2E/UI | Playwright against local wp-env/Docker site | `tests/e2e` | admin tabs, locked Pro features link out, list tables, CSV download, notices |
| Gateway | Manual + scripted, sandbox only | `docs/TESTING.md` | Stripe test mode, PayPal sandbox, Authorize.Net sandbox |

## Commands (once composer.json/package.json exist — keep these names)

```
composer lint        # phpcs
composer lint:fix    # phpcbf
composer analyze     # phpstan
composer test        # phpunit (all suites)
composer test:unit
composer test:integration
npm run test:e2e     # playwright
```
Never report "tests pass" without running the command and reading the output. A run that
prints nothing or exits early is a failure to investigate, not a pass.

## Data & credential rules (hard)

- Test sites use generated data only (`wp wc` / WCS factories / project seed scripts).
  **Never import production databases, customer exports or real order data.**
- Gateway keys: sandbox/test-mode only, loaded from a git-ignored `.env.testing` or the CI
  secret store. Production keys must never be present on a machine running Playwright,
  PHPUnit or any Claude tool.
- Emails in tests go to a mail catcher (Mailpit) or `pre_wp_mail`. Never real inboxes.
- SMS/WhatsApp tests use Twilio test credentials / magic numbers only.
- AI provider tests mock HTTP via `pre_http_request`. Live AI calls only with an explicit
  user instruction and a non-customer prompt.

## Required coverage before a phase is "done"

Each feature in master-prompt §16 (functional + security lists) has at least one test
mapped to it in `docs/TESTING.md`'s traceability table. Report failures honestly, with output.

## Compatibility matrix (declare only what was actually run)

PHP: 7.4 (min, to be confirmed) / 8.1 / 8.3 · WP: min supported + latest · WooCommerce: min + latest ·
WCS: min + latest · HPOS on/off · single site + multisite. CI via GitHub Actions matrix.
