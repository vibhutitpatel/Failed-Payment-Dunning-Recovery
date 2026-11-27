---
name: spr-payment-recovery-safety
description: Use for ANY code that detects failed payments, schedules or executes payment retries, talks to a payment gateway, handles webhooks, reads payment tokens/card expiry, marks an order/subscription recovered, changes subscription status (grace period, pause, cancel), or creates recovery coupons. Triggers: "retry", "failed payment", "renewal", "gateway adapter", "Stripe", "PayPal", "Authorize.Net", "webhook", "payment token", "card expiry", "grace period", "pause subscription", "mark recovered", "idempotency", "win-back coupon".
---

# Smart Payment Recovery — Payment Safety Rules

Money moves here. These rules override convenience. Load `wp-dev-skills:wp-woocommerce` and
`wp-dev-skills:wp-background-processing` alongside this skill.

## 0. Verify every API before using it

Never guess a WooCommerce, WooCommerce Subscriptions or gateway method/hook signature.
Before writing a call, confirm it with Context7 (if enabled), the plugin source in
`vendor/`/stubs, or official docs, and note the source + version in a code comment or PR.
If it cannot be verified, stop and tell the user. Do not implement it.

## 1. WooCommerce Subscriptions has its OWN retry system

WCS ships an automatic failed-payment retry manager (enabled via the `wcs_is_retry_enabled`
filter, rules via `wcs_default_retry_rules`). Running our retries on top of it **will double-charge
attempts**. The architecture must pick one owner per store:
- either our plugin disables WCS retries (documented, admin-visible, reversible), or
- our plugin observes WCS retries and only adds communication/analytics.
This is an open decision. Record it in `CLAUDE.md` once approved. Verify hook names against the
installed WCS version first.

## 2. Retry execution invariants

1. **Idempotency key per attempt**: `{subscription_id}:{renewal_order_id}:{attempt_no}`. It is stored
   with a UNIQUE index, inserted *before* the charge, and a duplicate insert means abort.
2. **Re-check state immediately before charging**: the order still needs payment
   (`$order->needs_payment()`), the subscription is not cancelled/expired/manually paid, the amount
   equals the renewal order total, and the gateway is unchanged or supports the new token.
3. **Charge only through gateway-sanctioned paths**: the WCS renewal/scheduled-payment flow or the
   gateway adapter's verified retry method. Never construct gateway API calls that bypass the
   customer's mandate (SCA/3DS, PayPal billing agreement).
4. **Amount never comes from request input.** Read it from the order object only.
5. **Recovered = confirmed.** Mark recovered only after WooCommerce reports the order paid
   (`payment_complete` / status transition) or a *verified* webhook confirms it. A gateway
   "pending/processing" response is not recovery.
6. **Permanent failures stop retries**: e.g. stolen/lost card, invalid account, do-not-honor
   variants as mapped per gateway adapter. The mapping lives in the adapter, not in core.
7. **Retry timing**: jitter the hour/minute between attempts, respect the max attempts setting,
   and use exponential backoff (Pro). Schedule with Action Scheduler using a unique group
   `wcspr` and `as_has_scheduled_action()` to prevent duplicates.
8. **Job locking**: a short-lived lock (option/transient with owner + expiry) per subscription
   while an attempt runs. Stale locks expire, so never block forever.

## 3. Gateway adapters

- Interface `GatewayAdapterInterface` with capability methods (`supports_retry()`,
  `supports_token_update()`, `get_token_expiry()`, `classify_failure()`, `verify_webhook()`).
- One adapter per gateway plugin (Stripe for WooCommerce, WooCommerce PayPal Payments,
  Authorize.Net). Detect the installed gateway plugin + version before enabling features.
- Unsupported operations return an explicit "unsupported" result and are documented in
  `GATEWAY_COMPATIBILITY.md`. Never silently fall back.

## 4. Webhooks

- Verify signatures with the gateway's documented method (e.g. Stripe signing secret with
  timestamp tolerance). Reject on failure with no side effects, and log without the payload secrets.
- Replay protection: store the processed event IDs (unique index) and reject old timestamps.
- REST route `permission_callback` must do the signature check (never `__return_true` with
  no verification).

## 5. Card data & tokens

- Never store or log PAN, CVV, full token secrets, or raw gateway payloads containing them.
- Card expiry comes from `WC_Payment_Token_CC::get_expiry_month()/get_expiry_year()` (verify)
  or the adapter. Store only token ID, last4, brand and expiry.

## 6. Subscription status changes

- Grace period / pause / cancel must use WCS APIs (`$subscription->update_status()` etc.) and
  only when the gateway supports the required change (check `$subscription->payment_method_supports()` —
  verify name). Never write statuses directly to the DB.

## 7. Coupons (Pro win-back)

- Unique code, single use per customer, expiry date, minimum eligibility checks, and generation
  rate-limited per subscription. Never let the request choose the discount amount.

## 8. Test safety (hard rule)

- Sandbox/test-mode gateway keys only. Code paths that run retries in tests must assert
  test mode or a local/staging host. Never run against production keys or real customers.
- Never copy production DB/customer data into this repo, fixtures or test sites.
