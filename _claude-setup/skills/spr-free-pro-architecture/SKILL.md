---
name: spr-free-pro-architecture
description: Use for ANY work touching the Free/Pro split of WooCommerce Smart Payment Recovery — plugin bootstrap, main plugin files, autoloading, edition detection, activation/deactivation coordination, the single-processor lock, the Upsell class, locked Pro tabs, licensing client, Pro updater, version/compatibility checks, multisite activation. Triggers: "bootstrap", "main plugin file", "activate Pro", "deactivate Free", "edition", "upsell", "Pro badge", "locked feature", "license", "updater", "compatibility check", "network activate".
---

# Smart Payment Recovery — Free/Pro Architecture

Project-specific rules. Generic WordPress patterns live in `wp-dev-skills:*` skills; load
those too (`wp-multisite`, `wp-database`, `wp-background-processing`).

## Identity (fixed — never change without user approval)

| Item | Free | Pro |
|---|---|---|
| Slug / folder | `wc-smart-payment-recovery` | `wc-smart-payment-recovery-pro` |
| Text domain | `wc-smart-payment-recovery` | `wc-smart-payment-recovery-pro` |
| Root namespace | `WCSmartPaymentRecovery` | `WCSmartPaymentRecovery\Pro` |
| Function/option/hook prefix | `wcspr_` | `wcspr_pro_` |
| Constant prefix | `WCSPR_` | `WCSPR_PRO_` |
| Capability prefix | `wcspr_` | (reuses Free caps + `wcspr_pro_*` for Pro-only ops) |
| Distribution | WordPress.org | Private domain ZIP |

## Edition model — OPEN DECISION

The master prompt's activation rules conflict. Rule 2 says "deactivate Free when Pro
activates", rule 5 says "deactivating Free deactivates Pro", and §2 says "Pro depends on
Free". Until the user approves one of these, do NOT write activation-coordination code:

- **Model A, add-on:** Pro requires Free to be active. Free stays active and keeps owning core
  processing, and Pro registers premium modules into Free's container. Rules 2 and 4 are
  reinterpreted as "Free's *duplicate* processors stand down", not that the Free plugin is deactivated.
- **Model B, superset:** Pro bundles the core library and Free is auto-deactivated. Shared code
  must then be version-guarded so only one copy of each class loads.

Record the approved model in `CLAUDE.md` → "Architecture decisions" and update this section.

## Invariants (apply under either model)

1. **One processor per event.** Exactly one edition registers failed-payment listeners and
   retry jobs. Enforce with a runtime "processor owner" check (e.g. a filter
   `wcspr_processing_owner` resolved once on `plugins_loaded`), AND an idempotency key per event
   in the DB (unique index), so a race can never double-process.
2. **No premium code in Free.** Free contains feature *definitions* (title, description,
   badge, upgrade URL) only. No disabled/obfuscated premium logic (WP.org trialware rule).
3. **Pro never redeclares Free classes.** Pro classes live under `\Pro\`. If Pro needs to
   change Free behaviour, it uses Free's hooks/filters or container bindings.
4. **Fail safe, never fatal.** Every bootstrap checks: PHP version, WP version, WooCommerce
   active + min version, WooCommerce Subscriptions active + min version, and (Pro) Free/core
   version compatibility. On failure: show an admin notice, load nothing else, and return.
5. **Load order.** Bootstrap on `plugins_loaded` (priority after WooCommerce). Declare HPOS
   compatibility on `before_woocommerce_init` via
   `\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true )`
   — only after HPOS tests pass.
6. **Multisite.** Activation hooks handle `$network_wide`; per-site tables use `$wpdb->prefix`.
   Never auto-deactivate plugins network-wide from a single-site request.
7. **Licence expiry never removes data or core features.** Expired licence means no Pro
   updates and (per the approved policy) Pro modules stop *new* premium actions. Recovery history stays readable.

## Upsell class (Free)

Single source of truth: `WCSmartPaymentRecovery\Admin\Upsell`.
- `get_features(): array` — id → title, description, tab, badge label, upgrade URL.
- Base URL from a filterable constant/option (`wcspr_upgrade_base_url`, default placeholder
  `https://YOUR-DOMAIN.com/payment-recovery/`). Append `utm_*` args with `add_query_arg()`.
- All links pass through `esc_url()`. Locked controls are rendered disabled, with a badge, and
  **link out** — they never submit to a handler.
- Hide all upsell UI when Pro is active and licensed.

## Licensing & updates (Pro only)

- Server base URL from a constant/option. Do not hard-code it, and use HTTPS only (`wp_remote_post`
  with `timeout` ≤ 15 and `sslverify` true).
- Store the licence key in an autoload=no option. Never echo it back in full (mask all but the last 4 characters).
- Cache validation results in a transient, and degrade gracefully when the server is down
  (keep the last known status within a grace window, and log the failure).
- Update checks via `pre_set_site_transient_update_plugins` + `plugins_api`. Download URLs
  must be short-lived/signed by the server, and never embed the licence key in a public page.
- `wp-dev-skills:wp-freemius` does NOT apply. This project uses its own licensing server.

## Before finishing any change here

- [ ] Both editions activate/deactivate cleanly in every combination (Free only, Pro only,
      both, missing WooCommerce, missing WCS, outdated Free).
- [ ] No class/function/constant collision between editions (`grep` both trees).
- [ ] Integration tests for coexistence exist and pass (see `spr-testing-qa`).
