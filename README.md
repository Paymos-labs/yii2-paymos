# Paymos for Yii2 (`paymos/yii2-paymos`)

![Yii2 Framework + Paymos](https://raw.githubusercontent.com/Paymos-labs/yii2-paymos/v1.0.0/docs/images/paymos-yii2-hero.png)

Official [Paymos](https://paymos.io) custodial crypto payment gateway extension for **Yii Framework 2.0** (`yiisoft/yii2 ^2.0.45`), powered by [`paymos/php-sdk`](https://github.com/Paymos-labs/php-sdk).

Accept **4 stablecoins (`USDT`, `USDC`, `USD1`, `DAI`)** and **1 gold-backed asset (`XAUT`)** across **13 mainnet deposit networks** (`TRC20`, `ERC20`, `BEP20`, `POLYGON`, `ARBITRUM`, `OPTIMISM`, `BASE`, `TON`, `AVAX`, `SOL`, `NEAR`, `PLASMA`, `SUI`; withdrawals are supported on **11 networks**, with `NEAR` and `SUI` deposit-only) and price invoices in **45 fiat currencies** or crypto.

- **Pricing**: **1.0%** standard incoming processing fee per settled transfer (Enterprise **0.3%** on request), with **no Paymos withdrawal commission** (subsidised payout network fee applies). See [paymos.io/pricing](https://paymos.io/pricing).
- **Single API Origin**: Both Sandbox (`pk_test_*` / `sk_test_*`) and Production (`pk_live_*` / `sk_live_*`) use `https://api.paymos.io`. Hosted checkout redirects are strictly pinned to `https://checkout.paymos.io`.

### Hosted Checkout & Merchant Dashboard

| Hosted QR Checkout | Paid Invoice & Refund Controls |
|---|---|
| ![Paymos Hosted Checkout QR](https://raw.githubusercontent.com/Paymos-labs/yii2-paymos/v1.0.0/docs/images/paymos-checkout-qr.png) | ![Paymos Merchant Dashboard](https://raw.githubusercontent.com/Paymos-labs/yii2-paymos/v1.0.0/docs/images/paymos-dashboard-paid.png) |

## Requirements

- PHP `>= 8.1`
- Yii Framework `^2.0.45` (`yiisoft/yii2`)
- `paymos/php-sdk ^1.13`
- A [Paymos](https://paymos.io) merchant account and project (`prj_*`)

## Installation

Install via Composer:

```bash
composer require paymos/yii2-paymos
```

## Configuration

Register `PaymosComponent` in your Yii2 application config (`config/web.php` or `config/main.php`):

```php
'components' => [
    'paymos' => [
        'class' => \Paymos\Yii2\PaymosComponent::class,
        'apiKey' => getenv('PAYMOS_API_KEY'),          // pk_test_* (Sandbox) or pk_live_* (Production)
        'apiSecret' => getenv('PAYMOS_API_SECRET'),    // sk_test_* or sk_live_* (must match apiKey env)
        'projectId' => getenv('PAYMOS_PROJECT_ID'),    // prj_*
        'webhookSecret' => getenv('PAYMOS_WEBHOOK_SECRET'), // whsec_*
        // Optional during secret rotation windows:
        'previousWebhookSecret' => getenv('PAYMOS_PREVIOUS_WEBHOOK_SECRET') ?: null,
        // Canonical API origin (pinned to https://api.paymos.io):
        'apiBaseUrl' => 'https://api.paymos.io',
        // Replay & clock-skew tolerance in seconds (default 300s):
        'webhookToleranceSeconds' => 300,
    ],
    'cache' => [
        'class' => \yii\caching\FileCache::class,
    ],
    'mutex' => [
        'class' => \yii\mutex\FileMutex::class, // Or MysqlMutex / PgsqlMutex / RedisMutex in multi-node setups
    ],
],
```

> **Credential safety**: `PaymosComponent` rejects Payout keys (`rk_*`), rejects mismatched Sandbox/Production key-secret pairs, enforces `prj_*` and `whsec_*` prefixes, derives `isTestMode()` strictly from `pk_test_`, and pins `apiBaseUrl` strictly to `https://api.paymos.io`.

## Creating Hosted Checkout Invoices

```php
use Yii;

/** @var \Paymos\Yii2\PaymosComponent $paymos */
$paymos = Yii::$app->get('paymos');

$invoice = $paymos->createInvoice(
    externalOrderId: (string) $order->number,
    amount: $order->total_amount, // Exact decimal string recommended, e.g. '49.90', '1500', '12.345', '0.004250'
    currency: $order->currency,   // Any of 45 supported fiat currencies or USDT, USDC, USD1, DAI, XAUT
    products: [
        [
            'title' => 'Annual Subscription',
            'description' => '12-month workspace access',
            'quantity' => 1,
            'unit_amount' => '49.90',
        ],
    ]
);

// Persist $invoice->invoiceId on your order before redirecting.
// $invoice->paymentUrl is strictly verified against https://checkout.paymos.io.
return $this->redirect($invoice->paymentUrl);
```

- **Fiat invoices** (`USD`, `EUR`, `GBP`, `JPY`, `KWD`, `BHD`, etc.) always omit `network`; Paymos locks the exchange rate when the buyer selects an asset and network on hosted checkout.
- **Crypto invoices** (`USDT`, `USDC`, `USD1`, `DAI`, `XAUT`) optionally lock a compatible deposit network (for example `'TRC20'` for `USDT` or `'ERC20'` for `XAUT`).
- **Minor-unit precision**: `CurrencyPrecision` enforces exact ISO 4217 minor units for all 45 fiat currencies (`JPY`/`KRW`/`VND`/`CLP` = 0 decimals, `BHD`/`KWD` = 3 decimals, remaining 39 = 2 decimals) and crypto assets (`USDT`/`USDC`/`USD1`/`DAI` = 2 decimals, gold-backed `XAUT` = 6 decimals) using pure integer minor-unit digit-string arithmetic with zero floating-point drift.

## Receiving Webhooks Safely (`WebhookAction` & `OrderAdapterInterface`)

1. Implement `\Paymos\Yii2\Contracts\OrderAdapterInterface` to connect your ActiveRecord Order model:

```php
namespace app\services;

use Paymos\Yii2\Contracts\OrderAdapterInterface;
use Paymos\Yii2\Dto\OrderSnapshot;
use Paymos\Yii2\Dto\PaymentEvent;

final class PaymosOrderAdapter implements OrderAdapterInterface
{
    public function findOrderByExternalId(string $externalOrderId, ?string $invoiceId = null): ?OrderSnapshot
    {
        // Load your ActiveRecord Order and return an immutable OrderSnapshot
    }

    public function findOrderByRefund(string $withdrawalId, ?string $invoiceId = null, ?string $refundExternalOrderId = null): ?OrderSnapshot
    {
        // Load the order associated with the refund withdrawal_id or invoice_id
    }

    public function markOrderPaid(OrderSnapshot $order, PaymentEvent $event, array $verifiedInvoice, bool $isOverpaid): void
    {
        // Mark order paid inside a DB transaction
    }

    public function markOrderUnderpaid(OrderSnapshot $order, PaymentEvent $event, array $verifiedInvoice): void {}
    public function markOrderExpired(OrderSnapshot $order, PaymentEvent $event, array $verifiedInvoice): void {}
    public function markOrderCancelled(OrderSnapshot $order, PaymentEvent $event, array $verifiedInvoice): void {}
    public function flagOrderForManualReview(OrderSnapshot $order, PaymentEvent $event, string $reason, array $context = []): void {}
    public function markRefundCompleted(OrderSnapshot $order, PaymentEvent $event, array $verifiedRefund): void {}
    public function markRefundFailed(OrderSnapshot $order, PaymentEvent $event, string $reason, array $verifiedRefund): void {}
}
```

2. Mount `WebhookAction` on a dedicated controller with **`$enableCsrfValidation = false`**:

```php
namespace app\controllers;

use app\services\PaymosOrderAdapter;
use Paymos\Yii2\Storage\YiiCacheEventStore;
use Paymos\Yii2\Storage\YiiMutexLock;
use Paymos\Yii2\WebhookAction;
use yii\web\Controller;

final class PaymosWebhookController extends Controller
{
    /**
     * Paymos webhooks are server-to-server POST requests authenticated via
     * X-Webhook-Signature HMAC-SHA256 over the exact raw request body.
     */
    public $enableCsrfValidation = false;

    public function actions(): array
    {
        return [
            'index' => [
                'class' => WebhookAction::class,
                'paymos' => 'paymos',
                'orderAdapter' => PaymosOrderAdapter::class,
                'eventStore' => YiiCacheEventStore::class, // Or YiiDbEventStore for durable SQL dedup
                'orderLock' => YiiMutexLock::class,
            ],
        ];
    }
}
```

### Optional Durable SQL Event Store (`YiiDbEventStore`)

For multi-instance deployments where cache flushes must never lose deduplication state, use `Paymos\Yii2\Storage\YiiDbEventStore` with a migration creating `{{%paymos_webhook_events}}`:

```php
$this->createTable('{{%paymos_webhook_events}}', [
    'event_id' => $this->string(128)->notNull(),
    'status' => $this->string(16)->notNull(),
    'created_at' => $this->integer()->notNull(),
    'committed_at' => $this->integer()->null(),
    'expires_at' => $this->integer()->notNull(),
    'PRIMARY KEY([[event_id]])',
]);
```

## Idempotent Full Refunds (`RefundService`)

Paymos refunds are server-calculated (`POST /v1/refunds`) and settle asynchronously on-chain back to the sender of the first saved invoice deposit:

```php
$refunds = Yii::$app->get('paymos')->createRefundService();
$result = $refunds->initiateFullRefund($order->paymos_invoice_id, $order->number);

if ($result->isPending()) {
    // Store $result->withdrawalId and keep the order in "refund pending".
    // Finalize only after a reverse-verified `withdrawal.completed` webhook arrives.
} elseif ($result->isCompleted()) {
    // Refund completed immediately.
}
```

## Security Guarantees

- **Canonical API Request Signing**: Uses `paymos/php-sdk` (`X-Request-Timestamp` + `Authorization: HMAC-SHA256 <apiKey>:<signature>`).
- **Raw-Body Webhook Verification**: Verifies `X-Webhook-Signature` (`t=<unix>,v1=<hex>`) over exact `Request::getRawBody()` bytes **before** `json_decode(..., JSON_THROW_ON_ERROR)`, with constant-time `hash_equals`, 300-second replay & future clock-skew rejection, multiple `v1=` tokens, and dual-secret rotation (`webhookSecret` + `previousWebhookSecret`).
- **Commit-Aware Deduplication & Mutex Locking**: Deduplicates on the signed payload's `event_id` and commits the marker **only after** order/refund persistence succeeds. Transient DB failures release the lock without committing so Paymos retries cleanly.
- **Live Reverse Verification & Isolation**: Never trusts webhook payloads alone — fetches live state from `https://api.paymos.io` (`GET /v1/invoices/{id}` or `GET /v1/refunds/{id}` + `GET /v1/invoices/{invoice_id}`), enforces strict `project_id` and `is_test` (Sandbox vs Production) isolation, and runs 3-way `AmountGuard` anti-cart-mutation checks.
- **Strict Origin Pinning**: Rejects any API base URL other than `https://api.paymos.io` and any checkout redirect URL other than `https://checkout.paymos.io` (blocks HTTP, userinfo, explicit ports, backslashes, path traversal, and CRLF header injection).

## Testing

With Composer dependencies installed:

```bash
vendor/bin/phpunit
```

Offline standalone runner (requires only PHP 8.1+ and sibling `php-sdk` or `vendor/`):

```bash
php tests/run.php
```

## Documentation & Video Walkthroughs

- Website: [paymos.io](https://paymos.io)
- API & Integration Overview: [paymos.io/docs/overview](https://paymos.io/docs/overview)
- Webhooks Specification: [paymos.io/docs/webhooks](https://paymos.io/docs/webhooks)
- Supported Currencies & Networks: [paymos.io/docs/supported-currencies](https://paymos.io/docs/supported-currencies)
- Pricing: [paymos.io/pricing](https://paymos.io/pricing)
- Official Paymos YouTube Walkthroughs:
  - [Paymos Overview & Merchant Onboarding](https://www.youtube.com/watch?v=SU3B0VGn7ng)
  - [Crypto Refunds, Overpayments & Underpayments Handled Cleanly](https://www.youtube.com/watch?v=_zjv4i6DSo8)
  - [Merchant API & Webhooks Integration Guide](https://www.youtube.com/watch?v=aHQfHszuRBo)

## License

MIT — see [LICENSE](LICENSE).
