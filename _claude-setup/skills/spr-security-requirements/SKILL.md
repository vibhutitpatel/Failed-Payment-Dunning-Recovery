---
name: spr-security-requirements
description: Use whenever writing or reviewing code that handles requests, renders output, queries the DB, defines REST/AJAX endpoints, checks permissions, stores settings/secrets, calls external APIs (AI, Twilio, WhatsApp, Mailchimp, Klaviyo, licence server), writes logs, exports CSV, or handles personal data/privacy. Also before any commit or PR. Triggers: "endpoint", "REST route", "AJAX", "admin form", "save settings", "capability", "nonce", "sanitize", "escape", "wpdb", "API key", "log", "CSV export", "privacy exporter", "security review".
---

# Smart Payment Recovery — Security Requirements

Map of master-prompt §8 to concrete code rules. For a full audit run
`wp-dev-skills:wp-plugin-audit`. For a deep scan run `claude-security:claude-security`.

## Per-change checklist (all must hold)

**Input**: every `$_GET/$_POST/$_REQUEST/$_COOKIE/$_SERVER` value goes through `wp_unslash()` and then
a type-specific sanitizer (`absint`, `sanitize_text_field`, `sanitize_email`, `esc_url_raw`,
`sanitize_key`). Amounts use `wc_format_decimal()` and are validated ≥ 0. Currencies use an allowlist
from `get_woocommerce_currencies()`. Dates are parsed strictly. REST args declare
`type`, `required`, `sanitize_callback`, `validate_callback`, `enum` where possible.

**Output**: escape late, at the echo point: `esc_html`, `esc_attr`, `esc_url`, `wp_kses_post`
(email bodies), `wp_json_encode` + `wp_add_inline_script` / `wp_localize_script` for JS data.
Translations use `esc_html__()` / `esc_attr__()`.

**SQL**: always use `$wpdb->prepare()`. Table names come from a fixed internal map, and
`ORDER BY`/column names come from an allowlist. No string-concatenated user input. Use `%i`
for identifiers only when WP ≥ 6.2 is required.

**AuthZ**: custom capabilities (draft list below), checked server-side on every handler
(admin-post, AJAX, REST `permission_callback`, list-table bulk actions, CSV export).
Never infer permission from UI visibility or a role name.

| Capability | Admin | Shop Manager | Support staff |
|---|---|---|---|
| `wcspr_view_recovery` | ✓ | ✓ | ✓ |
| `wcspr_manage_recovery` (manual status, manual retry) | ✓ | ✓ | – |
| `wcspr_manage_settings` | ✓ | ✓ | – |
| `wcspr_view_logs` | ✓ | configurable | – |
| `wcspr_export_reports` | ✓ | ✓ | – |
| `wcspr_manage_license` (Pro) | ✓ | – | – |

**CSRF**: nonce for every state-changing admin form/AJAX request (`check_admin_referer`,
`check_ajax_referer`). REST uses cookie auth with an `X-WP-Nonce` header *plus* a capability check.
A nonce is never treated as authorization.

**Secrets**: API keys go in autoload=no options, are never sent to the browser, are masked in the UI,
and are redacted by the logger. Allow overriding via `wp-config.php` constants. HTTPS only for
outbound calls, with an explicit `timeout`, and errors handled (`is_wp_error`).

**Logging**: the central logger strips CR/LF and control characters (log injection), applies a
redaction list (keys, tokens, emails optional, card data always) and levels, and has a retention cleanup job.
Failed authorization attempts are logged without sensitive data.

**Files**: CSV exports are streamed with the correct headers and guarded against formula injection
(prefix cells starting with `= + - @` with `'`). No uploads unless justified. No `eval`,
`unserialize` on untrusted data (use JSON), `include` of variable paths, `exec/shell_exec`.

**Privacy**: register `wp_privacy_personal_data_exporters` / `_erasers` for recovery data, add
retention settings and a privacy-policy suggestion text (`wp_add_privacy_policy_content`). Messaging
(SMS/WhatsApp/marketing sync) requires recorded consent, and opt-out is honoured.

**Rate limiting**: manual retry, test email, AI generation and outbound messaging are throttled
per user/subscription.

## Wording rule

Never claim the plugin "prevents all attacks" or is "100% secure" in code comments, docs,
readme or UI copy.

## Before declaring a change done

1. `composer lint` (PHPCS WordPress-Extra + WordPress-Docs + WooCommerce) is clean on changed files.
2. `composer analyze` (PHPStan) has no new errors.
3. Security tests for the changed surface exist (see `spr-testing-qa`).
