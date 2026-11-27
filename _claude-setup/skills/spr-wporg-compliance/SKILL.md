---
name: spr-wporg-compliance
description: Use when working on the FREE edition's readme.txt, plugin header, upsell UI, admin notices, external HTTP calls, bundled libraries, licensing text, packaging, or when preparing a Free release/WordPress.org submission. Triggers: "readme.txt", "WordPress.org", "WP.org", "plugin header", "upsell", "admin notice", "external service", "phone home", "release zip", "guidelines".
---

# Smart Payment Recovery — WordPress.org Compliance (Free edition)

Load `wp-dev-skills:wp-org-submission` for the submission/SVN mechanics and reviewer catalog.
This skill lists the project-specific risk points.

## Hard rules for the Free plugin

1. **GPLv2-or-later** for all code and bundled assets, with the `License` + `License URI` headers set.
2. **No trialware / locked code.** Free ships no premium logic, disabled or otherwise.
   Pro features appear only as descriptions + upgrade links (see `spr-free-pro-architecture`).
3. **Upsells are informational, not nagging.** Upgrade prompts stay on the plugin's own pages.
   Any site-wide notice must be dismissible, and dismissal is persisted per user. No dashboard hijacking.
4. **No external calls without disclosure.** Free makes no calls to our servers. Any
   third-party call (none planned for Free) must be opt-in and documented under
   `== External services ==` in readme.txt.
5. **No tracking without explicit opt-in.**
6. **Use WordPress-bundled libraries** (jQuery, wp-element, Chart libraries only if not
   bundled — then include the unminified source or a link to it).
7. **Prefix everything** with `wcspr_` / `WCSPR_` / the `WCSmartPaymentRecovery` namespace. Nonces, options,
   transients, AJAX actions, REST namespace (`wcspr/v1`), CSS classes, JS globals.
8. **Escape, sanitize, nonce, capability**: see `spr-security-requirements` (top rejection causes).
9. **Don't deactivate other plugins** from Free. Edition coordination logic lives in Pro.
10. **Trademarks**: the "WooCommerce" name in the plugin name/slug may be restricted by
    WordPress.org/Automattic trademark rules. Confirm the naming policy before submission
    (e.g. "Smart Payment Recovery for WooCommerce"). The slug `wc-smart-payment-recovery` may be
    rejected — **open item for the user.**
11. **readme.txt**: `Requires at least`, `Tested up to` (actually tested), `Requires PHP`,
    `Stable tag` matching the header, `WC requires at least` / `WC tested up to` in the main file
    header, plus `Requires Plugins: woocommerce` (WP 6.5+ dependency header).
12. **Packaging**: the Free ZIP excludes tests, `vendor` dev deps, `node_modules`, `.claude/`,
    `CLAUDE.md`, `.github/`, source maps (unless needed), and any Pro files.

## Pre-submission check

Run the Plugin Check plugin (`wp plugin check wc-smart-payment-recovery`) on a clean site,
plus PHPCS with WordPress-Extra. Fix all errors and review the warnings.
