# Development Environment Readiness Report

Project: WooCommerce Smart Payment Recovery (Free + Pro) · Date: 2026-11-27 · Phase 1 audit

Everything below was checked by running a command or calling a tool in this session.
Nothing is assumed from the master prompt.

## 0. Where things run

| Location | What it is | What Claude can do there |
|---|---|---|
| Your PC (Windows, `D:\wp\AI Plugins\Failed Payment  Dunning Recovery`) | the real repo | list, read and write files only. **No shell**, so local tools could not be executed or verified |
| Cloud workspace (Linux) | Claude's sandbox | run commands. **Outbound network blocked** (Packagist returned 403), so no `composer install` / `npm install` |

Existing repo contents: `.git` (branch `main`, remote `github.com/vibhuti-crescentek/Failed-Payment-Dunning-Recovery`),
`.gitattributes`, `master-prompt.docx`. No plugin code, no `.claude/` folder, no CLAUDE.md before this audit.

## 1. Installed skills (relevant)

| Area | Skills available |
|---|---|
| WordPress core dev | `wp-dev-skills:` wp-coding-standards, wp-database, wp-background-processing, wp-email-templates, wp-i18n-workflow, wp-multisite, wp-build-tools, wp-phpstan-stubs |
| WooCommerce / payments | `wp-dev-skills:wp-woocommerce` (gateways, HPOS, WC CRUD, subscriptions hooks) |
| Security | `wp-dev-skills:wp-plugin-audit`, `claude-security:claude-security`, `claude-security:threat-model`, `claude-security:attack-surface-analysis` |
| Testing / QA | `wp-dev-skills:wp-plugin-testing`, `wp-dev-skills:wp-ci-qa`, `superpowers:test-driven-development`, `superpowers:verification-before-completion`, `superpowers:systematic-debugging` |
| Free/Pro & release | `wp-dev-skills:wp-org-submission`, `wp-dev-skills:wp-plugin-release`, (`wp-freemius`, not applicable: own licensing server) |
| Workflow | `superpowers:brainstorming`, `writing-plans`, `executing-plans`, `subagent-driven-development`, `requesting-code-review`, `wp-dev-skills:wp-github-flow`, `feature-dev:feature-dev`, `code-review:code-review` |
| Browser / admin | `wp-dev-skills:wp-admin-browser` (expects **Chrome DevTools MCP**, not installed, see §3) |

## 2. Project skills: missing before audit, now created in `.claude/skills/`

| Skill | Purpose |
|---|---|
| `spr-free-pro-architecture` | identity/prefixes, edition model, single-processor invariant, Upsell class, licensing/updater rules |
| `spr-payment-recovery-safety` | idempotent retries, WCS retry-system conflict, gateway adapters, webhooks, token/card rules, sandbox-only |
| `spr-security-requirements` | master-prompt §8 as a code checklist + capability matrix |
| `spr-testing-qa` | test layers, fixed command names, data/credential rules, compatibility matrix |
| `spr-wporg-compliance` | Free-edition WP.org risks (trialware, upsells, trademark/slug, readme, packaging) |

> **Action needed:** remote tools may not write into `.claude/`, so these skills and
> `settings.json` were written to `_claude-setup/`. Move them once from the repo root (PowerShell):
> `New-Item -ItemType Directory -Force .claude | Out-Null; Copy-Item -Recurse -Force _claude-setup\* .claude\; Remove-Item -Recurse _claude-setup`

Automatic use: each skill's `description` carries trigger phrases, and `CLAUDE.md` has a
task→skill routing table. `.claude/settings.json` denies Claude reads of `.env*`, `wp-config.php`,
SQL dumps and `auth.json`.

## 3. MCP servers / connectors

| Server | Status | Notes |
|---|---|---|
| **GitHub** | ⚠️ not usable | No GitHub MCP connector. `gh` CLI present (2.89) but **token invalid** (`gh auth status` fails). Remote exists |
| **Context7** | ⚠️ connected at account level, **not enabled in this chat** | Needed to verify WC/WCS/gateway APIs (rule: never guess APIs). Enable it for this chat |
| **Playwright** | ❌ failing on your PC | Local plugin MCP `playwright` keeps retrying: `'npx' is not recognized`, so Node.js is not on PATH on Windows. In the cloud workspace, Playwright 1.63 + `@playwright/mcp` + Chrome are installed, but there is no WordPress site to test against |
| Chrome DevTools MCP | ❌ not present | Required by `wp-admin-browser`. Playwright can substitute |
| Claude in Chrome / built-in browser | available (deferred) | for manual admin checks on a local site |
| Google Sheets | connected | not needed for this project |

## 4. Development tools

### Cloud workspace (verified)
| Tool | Status |
|---|---|
| PHP 8.3.6 (mysqli, intl, mbstring, sodium, zip, gd…) | ✅ |
| Composer | ✅ (no network → cannot install packages) |
| git 2.43, gh 2.89, Node 22, npm 10, yarn 1.22, jq | ✅ |
| Docker 29.9 client | ✅ (image pulls will fail without network) |
| Playwright 1.63 + Chrome for Testing | ✅ |
| **PHP_CodeSniffer / phpcbf** | ❌ missing |
| **WordPress Coding Standards** | ❌ missing |
| **PHPStan** (+ wordpress/woocommerce stubs) | ❌ missing |
| **PHPUnit** (+ WP test suite, Brain Monkey) | ❌ missing |
| **WP-CLI** | ❌ missing |
| MySQL/MariaDB client & server | ❌ missing (needed for WP integration tests) |
| SVN | ❌ missing (needed only for WP.org deploys) |

### Your Windows PC: **not verified**
No shell access from this session. Confirmed indirectly: **Node/npx is not on PATH** (from the
Playwright MCP error). Run `scripts\check-dev-env.ps1` and share the output.

## 5. Security testing readiness: ⚠️ partial

Ready: security skills (wp-plugin-audit, claude-security), written security rules, secret-file
deny list, `.gitignore` for env/SQL/CSV dumps, sandbox-only policy in CLAUDE.md and skills.
Not ready: no PHPUnit/WP test suite to run security tests, no local WP+WC+WCS test site, no
sandbox gateway accounts confirmed (Stripe test mode, PayPal sandbox, Authorize.Net sandbox),
no mail catcher, no webhook tunnel/simulator (e.g. Stripe CLI).
Production-data rule: no production credentials or customer data were seen or touched. None
exist in the repo.

## 6. WordPress.org compliance readiness: ⚠️ not ready (expected at this stage)

Rules documented in `spr-wporg-compliance`. Missing: PHPCS/WPCS, Plugin Check plugin, readme.txt.
**Risk to decide now:** the "WooCommerce"/"wc-" name and slug may conflict with trademark rules.
The Free/Pro activation rules also need careful design so Free never contains locked premium code.

## 7. Decisions needed before Phase 2 (development plan approval)

1. **AD-1 Edition model.** The master prompt's rules 2/4/5 conflict with "Pro depends on Free".
   - A (recommended): Pro = add-on that requires Free. Free stays active, and duplicate processing is
     prevented by a processor-owner check. This is the simplest model, it is WP.org-friendly and it rules out double processing.
   - B: Pro = superset that auto-deactivates Free. It needs version-guarded shared code.
2. **AD-2 Retry ownership.** WooCommerce Subscriptions already retries failed payments. Either
   our plugin takes over retries (and disables WCS retries) or it only handles communication/analytics on top of WCS retries.
3. **AD-3 Minimum versions** (proposal: PHP 7.4+, or 8.1+ to simplify; WP 6.5+ for `Requires Plugins`;
   WC/WCS = latest − 2 majors).
4. **AD-4 Public name/slug** (e.g. "Smart Payment Recovery for WooCommerce").
5. **AD-5 Monorepo layout** (proposed in CLAUDE.md).
6. Licensing server: is the server already built, or does it need to be specified as well?
7. Do you have a **WooCommerce Subscriptions** licence for the test site? It's a paid plugin and not in this environment.

## 8. Recommended next steps

0. Move `_claude-setup/` into `.claude/` (command in §2), then restart Claude so the skills load.
1. On your PC: install Node.js LTS (fixes the Playwright MCP), then restart the Claude desktop app.
2. Run `scripts\check-dev-env.ps1` and send the output.
3. Fix GitHub auth (`gh auth login`) or connect the GitHub connector. Enable **Context7** for this chat.
4. Enable network access for package installs (Settings) **or** run `composer install` locally.
   Then add (Phase 2, after approval): `squizlabs/php_codesniffer`, `wp-coding-standards/wpcs`,
   `phpcompatibility/phpcompatibility-wp`, `woocommerce/woocommerce-sniffs`, `phpstan/phpstan`,
   `szepeviktor/phpstan-wordpress`, `php-stubs/woocommerce-stubs`, `phpunit/phpunit`,
   `yoast/phpunit-polyfills`, `brain/monkey`, plus WP-CLI.
5. Create a local test site (wp-env or Docker/LocalWP) with WooCommerce + WooCommerce Subscriptions,
   Stripe test mode, PayPal sandbox and Mailpit, using **generated data only**.
6. Answer the decisions in §7. Then I'll produce the detailed Phase 1 architecture and
   implementation plan for approval before any plugin code is written.
