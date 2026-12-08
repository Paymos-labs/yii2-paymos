# Changelog

All notable changes to `paymos/yii2-paymos` will be documented in this file.

## [1.0.0] - 2026-12-08

### Added

- `PaymosComponent` (`yii\base\Component`) backed by `paymos/php-sdk` (`^1.13`) with strict Payment-key validation (`pk_test_*` / `pk_live_*`, paired `sk_*`, `prj_*`, `whsec_*`), `isTestMode()` derived strictly from key prefix, and canonical `https://api.paymos.io` pinning.
- `CurrencyPrecision` and `AmountGuard` covering all 45 Paymos fiat currencies (`JPY`/`KRW`/`VND`/`CLP` 0dp, `BHD`/`KWD` 3dp, 39 currencies 2dp), 4 stablecoins (`USDT`, `USDC`, `USD1`, `DAI` 2dp), 1 gold-backed asset (`XAUT` 6dp), 13 mainnet deposit networks (11 withdrawal networks), and integer minor-unit arithmetic with zero floating-point drift.
- `CheckoutUrlValidator` strictly pinning hosted checkout redirects to `https://checkout.paymos.io` and defending against open redirect, SSRF, userinfo, port smuggling, backslash, and CRLF attacks.
- `WebhookSignatureVerifier` implementing canonical raw-body HMAC-SHA256 `X-Webhook-Signature` (`t=<unix>,v1=<hex>`) verification with constant-time `hash_equals`, 300s replay & future clock-skew bounds, multiple `v1=` tokens, and dual-secret rotation (`webhookSecret` + `previousWebhookSecret`).
- `WebhookHandler` and `WebhookAction` (`yii\base\Action`) with 1 MiB body guard, raw-body verification prior to `json_decode`, commit-aware `event_id` deduplication (`YiiCacheEventStore`, `YiiDbEventStore`, `ArrayEventStore`), mutex locking (`YiiMutexLock`, `ArrayLock`), live API reverse verification, `project_id` / `is_test` isolation, and anti-cart-mutation checks across invoice and async refund webhooks.
- `RefundService` for deterministic, idempotent full refunds via `POST /v1/refunds` without premature order refund marking.
- Full PHPUnit and standalone test suite pinning all 4 canonical `sdk-conformance/contract.json` signing and webhook vectors.
