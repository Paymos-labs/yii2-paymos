<?php

declare(strict_types=1);

namespace Paymos\Yii2;

use Paymos\Client;
use Paymos\ClientConfig;
use Paymos\Http\TransportInterface;
use Paymos\Plugin\CredentialSet;
use Paymos\Plugin\InvoicePresentation;
use Paymos\Plugin\InvoiceReplacement;
use Paymos\Plugin\InvoiceReplacementResult;
use Paymos\Yii2\Dto\InvoiceResult;
use Paymos\Yii2\Dto\OrderSnapshot;
use Paymos\Yii2\Exception\CheckoutUrlException;
use yii\base\Component;
use yii\base\InvalidConfigException;

/**
 * Official Yii2 application component for the Paymos custodial crypto payment processor.
 *
 * Configure under `components` in your Yii2 config:
 * ```php
 * 'paymos' => [
 *     'class' => \Paymos\Yii2\PaymosComponent::class,
 *     'apiKey' => getenv('PAYMOS_API_KEY'),
 *     'apiSecret' => getenv('PAYMOS_API_SECRET'),
 *     'projectId' => getenv('PAYMOS_PROJECT_ID'),
 *     'webhookSecret' => getenv('PAYMOS_WEBHOOK_SECRET'),
 *     'previousWebhookSecret' => getenv('PAYMOS_PREVIOUS_WEBHOOK_SECRET') ?: null,
 * ],
 * ```
 *
 * Sandbox vs Production is determined strictly by the `pk_test_` / `pk_live_` key prefix;
 * both environments use the single canonical API origin `https://api.paymos.io`.
 */
class PaymosComponent extends Component
{
    public const DEFAULT_API_BASE_URL = CheckoutUrlValidator::CANONICAL_API_BASE_URL;
    public const DEFAULT_WEBHOOK_TOLERANCE_SECONDS = WebhookSignatureVerifier::DEFAULT_TOLERANCE_SECONDS;
    public const DEFAULT_TIMEOUT_SECONDS = 30;

    public string $apiKey = '';
    public string $apiSecret = '';
    public string $projectId = '';
    public string $webhookSecret = '';
    public ?string $previousWebhookSecret = null;
    public string $apiBaseUrl = self::DEFAULT_API_BASE_URL;
    public int $webhookToleranceSeconds = self::DEFAULT_WEBHOOK_TOLERANCE_SECONDS;
    public int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS;
    public ?string $defaultNetwork = null;

    private ?TransportInterface $httpTransport = null;

    /** @var callable|null */
    private $clock = null;

    private ?Client $client = null;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(#[\SensitiveParameter] $config = [])
    {
        parent::__construct($config);
    }

    /**
     * Validate all configured credentials and origin constraints on component initialization.
     *
     * @throws InvalidConfigException
     */
    public function init(): void
    {
        parent::init();

        $this->apiKey = trim($this->apiKey);
        $this->apiSecret = trim($this->apiSecret);
        $this->projectId = trim($this->projectId);
        $this->webhookSecret = trim($this->webhookSecret);
        $this->previousWebhookSecret = $this->previousWebhookSecret !== null
            ? (trim($this->previousWebhookSecret) !== '' ? trim($this->previousWebhookSecret) : null)
            : null;
        $this->defaultNetwork = $this->defaultNetwork !== null
            ? (trim($this->defaultNetwork) !== '' ? strtoupper(trim($this->defaultNetwork)) : null)
            : null;

        $this->validateCredentials();
    }

    /**
     * Redact secrets and client credentials from var_dump / print_r / Yii2 debug dumps.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $maskedKey = '';
        if ($this->apiKey !== '') {
            if (str_starts_with($this->apiKey, 'pk_test_')) {
                $maskedKey = 'pk_test_***';
            } elseif (str_starts_with($this->apiKey, 'pk_live_')) {
                $maskedKey = 'pk_live_***';
            } else {
                $maskedKey = '***';
            }
        }

        return [
            'apiKey' => $maskedKey,
            'apiSecret' => $this->apiSecret !== '' ? '[REDACTED]' : '',
            'projectId' => $this->projectId,
            'webhookSecret' => $this->webhookSecret !== '' ? '[REDACTED]' : '',
            'previousWebhookSecret' => $this->previousWebhookSecret !== null ? '[REDACTED]' : null,
            'apiBaseUrl' => $this->apiBaseUrl,
            'webhookToleranceSeconds' => $this->webhookToleranceSeconds,
            'timeoutSeconds' => $this->timeoutSeconds,
            'defaultNetwork' => $this->defaultNetwork,
            'isTestMode' => $this->isTestMode(),
            'hasClient' => $this->client !== null,
        ];
    }

    /**
     * Derived strictly from the Paymos Payment key prefix (`pk_test_*` = Sandbox, `pk_live_*` = Production).
     */
    public function isTestMode(): bool
    {
        return str_starts_with($this->apiKey, 'pk_test_');
    }

    public function getEnvironment(): string
    {
        return $this->isTestMode() ? 'sandbox' : 'live';
    }

    public function getHttpTransport(): ?TransportInterface
    {
        return $this->httpTransport;
    }

    public function setHttpTransport(?TransportInterface $transport): void
    {
        $this->httpTransport = $transport;
        $this->client = null;
    }

    public function getClock(): ?callable
    {
        return $this->clock;
    }

    public function setClock(?callable $clock): void
    {
        $this->clock = $clock;
        $this->client = null;
    }

    public function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    /**
     * Return the lazily created and cached `Paymos\Client` instance from `paymos/php-sdk`.
     */
    public function getClient(): Client
    {
        if ($this->client === null) {
            $config = new ClientConfig(
                $this->apiKey,
                $this->apiSecret,
                $this->apiBaseUrl,
                $this->timeoutSeconds
            );
            $this->client = new Client($config, $this->httpTransport, $this->clock);
        }

        return $this->client;
    }

    /**
     * Inject a pre-configured `Paymos\Client` (useful for deterministic testing).
     */
    public function setClient(?Client $client): void
    {
        $this->client = $client;
    }

    /**
     * Build a raw-body HMAC-SHA256 webhook verifier with dual-secret rotation support.
     *
     * @throws InvalidConfigException When webhookSecret is not configured.
     */
    public function createWebhookVerifier(): WebhookSignatureVerifier
    {
        if ($this->webhookSecret === '') {
            throw new InvalidConfigException('Paymos webhookSecret must be configured to verify webhooks.');
        }

        return new WebhookSignatureVerifier(
            $this->webhookSecret,
            $this->previousWebhookSecret,
            $this->webhookToleranceSeconds
        );
    }

    /**
     * Create a RefundService bound to this PaymosComponent.
     */
    public function createRefundService(): RefundService
    {
        return new RefundService($this);
    }

    /**
     * Create a Paymos hosted checkout invoice via `POST /v1/invoices` and strictly validate
     * the returned `payment_url` against `https://checkout.paymos.io`.
     *
     * Rules enforced:
     *  - Amounts are formatted via `CurrencyPrecision::formatAmount()` (45 fiat + 5 crypto assets).
     *  - `network` is ALWAYS omitted for fiat currencies; for crypto assets, included only when
     *    compatible with the asset's canonical deposit networks. Unknown network codes throw.
     *  - Optional `products[]` are normalized all-or-nothing via `InvoicePresentation`.
     *
     * @param list<array{title: string, description?: ?string, quantity: int, unit_amount: string|int|float}> $products
     */
    public function createInvoice(
        string $externalOrderId,
        string|int|float $amount,
        string $currency,
        ?string $network = null,
        ?string $clientId = null,
        array $products = [],
        ?int $customerFeePercent = null
    ): InvoiceResult {
        $extOrderId = trim($externalOrderId);
        if ($extOrderId === '' || preg_match('/[\x00-\x1F\x7F]/', $extOrderId) === 1 || self::utf16Length($extOrderId) > 128) {
            throw new \InvalidArgumentException('externalOrderId must be a non-empty string up to 128 UTF-16 code units.');
        }

        $normalizedCurrency = CurrencyPrecision::normalizeCurrency($currency);
        $formattedAmount = CurrencyPrecision::formatAmount($amount, $normalizedCurrency);

        $payload = [
            'project_id' => $this->projectId,
            'amount' => $formattedAmount,
            'currency' => $normalizedCurrency,
            'external_order_id' => $extOrderId,
        ];

        $requestedNetwork = $network !== null ? CurrencyPrecision::normalizeNetwork($network) : ($this->defaultNetwork ?? '');
        if ($requestedNetwork !== '') {
            if (!CurrencyPrecision::isSupportedDepositNetwork($requestedNetwork)) {
                throw new \InvalidArgumentException("Unsupported Paymos deposit network: {$requestedNetwork}");
            }
            if (CurrencyPrecision::isNetworkCompatibleWithCurrency($normalizedCurrency, $requestedNetwork)) {
                $payload['network'] = $requestedNetwork;
            }
        }

        $sanitizedClientId = self::sanitizeClientId($clientId);
        if ($sanitizedClientId !== null) {
            $payload['client_id'] = $sanitizedClientId;
        }

        if ($customerFeePercent !== null) {
            if ($customerFeePercent < 0 || $customerFeePercent > 100) {
                throw new \InvalidArgumentException('customerFeePercent must be an integer between 0 and 100.');
            }
            $payload['customer_fee_percent'] = $customerFeePercent;
        }

        if ($products !== []) {
            $normalizedProducts = [];
            $allValid = true;
            foreach ($products as $item) {
                if (
                    !is_array($item)
                    || !isset($item['title'])
                    || !is_string($item['title'])
                    || (isset($item['description']) && !is_string($item['description']))
                    || !array_key_exists('quantity', $item)
                    || !isset($item['unit_amount'])
                    || (!is_string($item['unit_amount']) && !is_int($item['unit_amount']) && !is_float($item['unit_amount']))
                ) {
                    $allValid = false;
                    break;
                }

                try {
                    $unitAmount = CurrencyPrecision::formatAmount($item['unit_amount'], $normalizedCurrency, true);
                } catch (\InvalidArgumentException) {
                    $allValid = false;
                    break;
                }

                $normalized = InvoicePresentation::normalizeProduct(
                    $item['title'],
                    $item['description'] ?? null,
                    $item['quantity'],
                    $unitAmount
                );
                if ($normalized === null) {
                    $allValid = false;
                    break;
                }
                $normalizedProducts[] = $normalized;
            }
            if ($allValid && count($normalizedProducts) > 0 && count($normalizedProducts) <= InvoicePresentation::MAX_ITEMS) {
                $payload['products'] = $normalizedProducts;
            }
        }

        $response = $this->getClient()->invoices()->create($payload);

        $invoiceId = is_string($response['invoice_id'] ?? null) ? trim($response['invoice_id']) : '';
        if ($invoiceId === '') {
            throw new CheckoutUrlException('Paymos invoice creation response is missing invoice_id.');
        }

        $paymentUrl = CheckoutUrlValidator::extractFromInvoice($response);

        return new InvoiceResult(
            invoiceId: $invoiceId,
            paymentUrl: $paymentUrl,
            status: is_string($response['status'] ?? null) ? strtolower(trim($response['status'])) : 'awaiting_client',
            amount: $formattedAmount,
            currency: $normalizedCurrency,
            externalOrderId: $extOrderId,
            isTest: is_bool($response['is_test'] ?? null) ? $response['is_test'] : $this->isTestMode(),
            raw: $response
        );
    }

    /**
     * Fetch live invoice state from `GET /v1/invoices/{id}`.
     *
     * @return array<string, mixed>
     */
    public function getInvoice(string $invoiceId): array
    {
        $id = trim($invoiceId);
        if ($id === '') {
            throw new \InvalidArgumentException('invoiceId must be a non-empty string.');
        }

        return $this->getClient()->invoices()->get($id);
    }

    /**
     * Cancel an unpaid invoice (`awaiting_client`) via `POST /v1/invoices/{id}/cancel`.
     *
     * @return array<string, mixed>
     */
    public function cancelInvoice(string $invoiceId, string $reason): array
    {
        $id = trim($invoiceId);
        if ($id === '') {
            throw new \InvalidArgumentException('invoiceId must be a non-empty string.');
        }

        return $this->getClient()->invoices()->cancel($id, $reason);
    }

    /**
     * Fail-closed closure of a prior invoice before issuing a replacement invoice for the same order.
     */
    public function closePriorInvoice(
        string $invoiceId,
        string $recordedStatus = '',
        string $reason = InvoiceReplacement::DEFAULT_REASON
    ): InvoiceReplacementResult {
        return (new InvoiceReplacement($this->getClient()))->close($invoiceId, $recordedStatus, $reason);
    }

    /**
     * Live reverse-verify an invoice against an expected OrderSnapshot (useful on storefront
     * return URLs so buyers can never spoof order completion via query parameters).
     *
     * @return array{verified: bool, reason: string, status: string, invoice: array<string, mixed>}
     */
    public function verifyInvoiceForOrder(string $invoiceId, OrderSnapshot $order): array
    {
        $id = trim($invoiceId);
        if ($id === '') {
            return ['verified' => false, 'reason' => 'missing_invoice_id', 'status' => '', 'invoice' => []];
        }

        $invoice = $this->getInvoice($id);

        foreach (['invoice_id', 'project_id', 'status'] as $field) {
            if (!isset($invoice[$field]) || !is_string($invoice[$field]) || trim($invoice[$field]) === '') {
                return ['verified' => false, 'reason' => 'api_missing_or_invalid_' . $field, 'status' => '', 'invoice' => $invoice];
            }
        }

        $status = strtolower(trim($invoice['status']));

        if ($invoice['invoice_id'] !== $id) {
            return ['verified' => false, 'reason' => 'invoice_mismatch', 'status' => $status, 'invoice' => $invoice];
        }
        if ($order->invoiceId !== null && trim($order->invoiceId) !== '' && $invoice['invoice_id'] !== trim($order->invoiceId)) {
            return ['verified' => false, 'reason' => 'invoice_mismatch', 'status' => $status, 'invoice' => $invoice];
        }
        if ($invoice['project_id'] !== $this->projectId) {
            return ['verified' => false, 'reason' => 'project_mismatch', 'status' => $status, 'invoice' => $invoice];
        }
        if (!isset($invoice['is_test']) || !is_bool($invoice['is_test']) || $invoice['is_test'] !== $this->isTestMode()) {
            return ['verified' => false, 'reason' => 'environment_mismatch', 'status' => $status, 'invoice' => $invoice];
        }
        if (!isset($invoice['order']) || !is_array($invoice['order'])) {
            return ['verified' => false, 'reason' => 'api_missing_or_invalid_order', 'status' => $status, 'invoice' => $invoice];
        }
        foreach (['external_id', 'amount', 'currency'] as $field) {
            if (!isset($invoice['order'][$field]) || !is_string($invoice['order'][$field]) || trim($invoice['order'][$field]) === '') {
                return ['verified' => false, 'reason' => 'api_missing_or_invalid_order_' . $field, 'status' => $status, 'invoice' => $invoice];
            }
        }
        if ($invoice['order']['external_id'] !== $order->externalOrderId) {
            return ['verified' => false, 'reason' => 'external_order_mismatch', 'status' => $status, 'invoice' => $invoice];
        }

        if (!AmountGuard::isSafeToComplete(
            $invoice['order']['amount'],
            $invoice['order']['currency'],
            $order->amount,
            $order->currency
        )) {
            return ['verified' => false, 'reason' => 'amount_mismatch', 'status' => $status, 'invoice' => $invoice];
        }

        return ['verified' => true, 'reason' => '', 'status' => $status, 'invoice' => $invoice];
    }

    /**
     * @throws InvalidConfigException
     */
    private function validateCredentials(): void
    {
        if ($this->apiKey === '' || strlen($this->apiKey) > 512 || preg_match('/[\x00-\x1F\x7F]/', $this->apiKey) === 1) {
            throw new InvalidConfigException('Paymos apiKey must be a valid Payment key (pk_test_* or pk_live_*).');
        }
        if (str_starts_with($this->apiKey, 'rk_')) {
            throw new InvalidConfigException('Payout keys (rk_*) cannot be used here; configure a Paymos Payment key (pk_test_* or pk_live_*).');
        }
        if (!str_starts_with($this->apiKey, 'pk_test_') && !str_starts_with($this->apiKey, 'pk_live_')) {
            throw new InvalidConfigException('Paymos apiKey must start with pk_test_ (Sandbox) or pk_live_ (Production).');
        }

        if ($this->apiSecret === '' || strlen($this->apiSecret) > 512 || preg_match('/[\x00-\x1F\x7F]/', $this->apiSecret) === 1) {
            throw new InvalidConfigException('Paymos apiSecret must be a valid secret (sk_test_* or sk_live_*).');
        }
        $expectedSecretPrefix = $this->isTestMode() ? 'sk_test_' : 'sk_live_';
        if (!str_starts_with($this->apiSecret, $expectedSecretPrefix)) {
            throw new InvalidConfigException(
                $this->isTestMode()
                    ? 'Sandbox apiKey (pk_test_*) must be paired with a Sandbox apiSecret (sk_test_*).'
                    : 'Production apiKey (pk_live_*) must be paired with a Production apiSecret (sk_live_*).'
            );
        }

        if (
            $this->projectId === ''
            || strlen($this->projectId) > 512
            || preg_match('/[\x00-\x1F\x7F]/', $this->projectId) === 1
            || !str_starts_with($this->projectId, 'prj_')
        ) {
            throw new InvalidConfigException('Paymos projectId must start with prj_.');
        }

        try {
            $this->apiBaseUrl = CheckoutUrlValidator::validateApiBaseUrl($this->apiBaseUrl);
        } catch (CheckoutUrlException $e) {
            throw new InvalidConfigException($e->getMessage(), 0, $e);
        }

        if ($this->webhookSecret !== '') {
            if (
                strlen($this->webhookSecret) > 512
                || preg_match('/[\x00-\x1F\x7F]/', $this->webhookSecret) === 1
                || !str_starts_with($this->webhookSecret, 'whsec_')
            ) {
                throw new InvalidConfigException('Paymos webhookSecret must start with whsec_.');
            }
        }

        if ($this->previousWebhookSecret !== null) {
            if (
                strlen($this->previousWebhookSecret) > 512
                || preg_match('/[\x00-\x1F\x7F]/', $this->previousWebhookSecret) === 1
                || !str_starts_with($this->previousWebhookSecret, 'whsec_')
            ) {
                throw new InvalidConfigException('Paymos previousWebhookSecret must start with whsec_.');
            }
        }

        if ($this->webhookToleranceSeconds < 0) {
            throw new InvalidConfigException('Paymos webhookToleranceSeconds must be a non-negative integer.');
        }

        if ($this->timeoutSeconds < 1) {
            throw new InvalidConfigException('Paymos timeoutSeconds must be at least 1.');
        }

        if ($this->defaultNetwork !== null && !CurrencyPrecision::isSupportedDepositNetwork($this->defaultNetwork)) {
            throw new InvalidConfigException("Paymos defaultNetwork is not a supported deposit network: {$this->defaultNetwork}");
        }

        try {
            CredentialSet::normalizeEnvironment($this->getEnvironment(), [
                'api_key' => $this->apiKey,
                'api_secret' => $this->apiSecret,
                'project_id' => $this->projectId,
                'webhook_secret' => $this->webhookSecret !== '' ? $this->webhookSecret : 'whsec_unconfigured',
                'base_url' => $this->apiBaseUrl,
            ]);
        } catch (\InvalidArgumentException $e) {
            throw new InvalidConfigException($e->getMessage(), 0, $e);
        }
    }

    private static function sanitizeClientId(?string $clientId): ?string
    {
        if ($clientId === null) {
            return null;
        }

        $clean = str_replace("\0", '', strip_tags($clientId));
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', '', $clean);
        if (!is_string($clean)) {
            return null;
        }

        $clean = trim($clean);
        if ($clean === '' || preg_match('//u', $clean) !== 1) {
            return null;
        }

        $chars = preg_split('//u', $clean, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($chars)) {
            return null;
        }

        $units = 0;
        $out = '';
        foreach ($chars as $ch) {
            $cost = strlen($ch) === 4 ? 2 : 1;
            if ($units + $cost > 200) {
                break;
            }
            $units += $cost;
            $out .= $ch;
        }

        $out = trim($out);

        return $out !== '' ? $out : null;
    }

    private static function utf16Length(string $value): int
    {
        $chars = preg_match_all('/./us', $value);
        $astral = preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $value);
        if ($chars === false || $astral === false) {
            return PHP_INT_MAX;
        }

        return $chars + $astral;
    }
}
