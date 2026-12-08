<?php

declare(strict_types=1);

namespace Paymos\Yii2;

use Paymos\Exception\ApiException;
use Paymos\Plugin\RefundStates;
use Paymos\Plugin\VerifiedRefund;
use Paymos\Yii2\Dto\RefundResult;
use Paymos\Yii2\Exception\RefundException;

/**
 * Idempotent full-refund service built on `paymos/php-sdk` (`POST /v1/refunds`).
 *
 * Paymos calculates the exact refund amount and destination address server-side (returning
 * funds to the sender of the first saved invoice deposit) and executes refunds asynchronously
 * as blockchain withdrawals. Callers MUST NOT mark an order refunded prematurely when
 * `RefundResult::isPending()` is true — wait for a reverse-verified `withdrawal.completed` webhook.
 */
final class RefundService
{
    private PaymosComponent $component;

    public function __construct(PaymosComponent $component)
    {
        $this->component = $component;
    }

    /**
     * Derive a deterministic idempotency key (`external_order_id`, <= 200 UTF-16 code units)
     * for full refunds per (order, invoice).
     *
     * Attempt 0 produces an identical key across network-timeout retries so Paymos returns
     * HTTP 200 with the existing refund instead of sending a duplicate payout. Increment
     * `$retryAttempt` ONLY after a prior refund withdrawal reached confirmed `failed` or `cancelled`.
     */
    public static function buildIdempotencyKey(
        string $externalOrderId,
        string $invoiceId,
        int $retryAttempt = 0
    ): string {
        $order = trim($externalOrderId);
        $invoice = trim($invoiceId);

        if ($order === '' || $invoice === '') {
            throw new \InvalidArgumentException('externalOrderId and invoiceId must be non-empty strings.');
        }
        if ($retryAttempt < 0) {
            throw new \InvalidArgumentException('retryAttempt must be a non-negative integer.');
        }

        $safeOrder = preg_replace('/[^A-Za-z0-9_-]/', '', $order) ?: 'order';
        $digest = substr(hash('sha256', $order . '|' . $invoice), 0, 16);
        $prefix = 'yii2_refund_';
        $suffix = '_' . $digest . ($retryAttempt > 0 ? '_r' . $retryAttempt : '');
        $maxOrderLen = max(1, 200 - strlen($prefix) - strlen($suffix));

        return $prefix . substr($safeOrder, 0, $maxOrderLen) . $suffix;
    }

    /**
     * Initiate an idempotent server-calculated full refund via `POST /v1/refunds`.
     *
     * @throws RefundException
     */
    public function initiateFullRefund(
        string $invoiceId,
        string $externalOrderId,
        int $retryAttempt = 0
    ): RefundResult {
        $inv = trim($invoiceId);
        $ord = trim($externalOrderId);
        if ($inv === '' || $ord === '') {
            throw new \InvalidArgumentException('invoiceId and externalOrderId are required.');
        }

        $idempotencyKey = self::buildIdempotencyKey($ord, $inv, $retryAttempt);

        try {
            $response = $this->component->getClient()->refunds()->create($inv, RefundStates::FULL, $idempotencyKey);
        } catch (ApiException $e) {
            throw new RefundException(
                sprintf('Paymos refund creation failed (%d %s): %s', $e->statusCode(), $e->errorCode(), $e->getMessage()),
                $e->statusCode(),
                $e
            );
        }

        $withdrawalId = is_string($response['withdrawal_id'] ?? null) ? trim($response['withdrawal_id']) : '';
        if ($withdrawalId === '') {
            throw new RefundException('Paymos refund response is missing withdrawal_id.');
        }

        $echoedInvoiceId = is_string($response['invoice_id'] ?? null) ? trim($response['invoice_id']) : '';
        if ($echoedInvoiceId !== $inv) {
            throw new RefundException('Paymos refund response invoice_id does not match requested invoice.');
        }

        $echoedMode = is_string($response['mode'] ?? null) ? strtolower(trim($response['mode'])) : '';
        if ($echoedMode !== RefundStates::FULL) {
            throw new RefundException('Paymos refund response mode does not match requested full refund.');
        }

        if (!isset($response['is_test']) || !is_bool($response['is_test']) || $response['is_test'] !== $this->component->isTestMode()) {
            throw new RefundException('Paymos refund response environment (is_test) does not match configured component.');
        }

        if (array_key_exists('project_id', $response) && $response['project_id'] !== null) {
            if (!is_string($response['project_id']) || trim($response['project_id']) !== $this->component->projectId) {
                throw new RefundException('Paymos refund response project_id does not match configured project.');
            }
        }

        $status = is_string($response['status'] ?? null) && trim($response['status']) !== ''
            ? strtolower(trim($response['status']))
            : RefundStates::CREATED;

        return new RefundResult(
            withdrawalId: $withdrawalId,
            invoiceId: $echoedInvoiceId,
            externalOrderId: is_string($response['external_order_id'] ?? null) && trim($response['external_order_id']) !== ''
                ? trim($response['external_order_id'])
                : $idempotencyKey,
            mode: $echoedMode,
            status: $status,
            amount: is_string($response['amount'] ?? null) ? $response['amount'] : null,
            currency: is_string($response['currency'] ?? null) ? $response['currency'] : null,
            network: is_string($response['network'] ?? null) ? $response['network'] : null,
            firstSender: is_string($response['first_sender'] ?? null) ? $response['first_sender'] : null,
            raw: $response
        );
    }

    /**
     * Fetch live refund snapshot via `GET /v1/refunds/{id}`.
     *
     * @return array<string, mixed>
     */
    public function getRefund(string $withdrawalId): array
    {
        $id = trim($withdrawalId);
        if ($id === '') {
            throw new \InvalidArgumentException('withdrawalId must be a non-empty string.');
        }

        return $this->component->getClient()->refunds()->get($id);
    }

    /**
     * Reverse-verify a refund against fresh `GET /v1/refunds/{id}` and `GET /v1/invoices/{invoice_id}`
     * calls, enforcing strict project_id and environment (`is_test`) isolation.
     *
     * @throws RefundException
     */
    public function verifyRefund(string $withdrawalId, ?string $expectedInvoiceId = null): VerifiedRefund
    {
        $id = trim($withdrawalId);
        if ($id === '') {
            throw new \InvalidArgumentException('withdrawalId must be a non-empty string.');
        }

        try {
            $liveRefund = $this->component->getClient()->refunds()->get($id);
            $resolvedInvoiceId = is_string($liveRefund['invoice_id'] ?? null) && trim($liveRefund['invoice_id']) !== ''
                ? trim($liveRefund['invoice_id'])
                : trim((string) $expectedInvoiceId);

            if ($resolvedInvoiceId === '') {
                throw new RefundException('Live refund response is missing invoice_id.');
            }

            $liveInvoice = $this->component->getClient()->invoices()->get($resolvedInvoiceId);
            $checkedAt = (new \DateTimeImmutable('@' . $this->component->now()));
            $verified = VerifiedRefund::fromApi($liveRefund, $liveInvoice, $checkedAt);
        } catch (ApiException $e) {
            throw new RefundException(
                sprintf('Paymos refund verification API error (%d): %s', $e->statusCode(), $e->getMessage()),
                $e->statusCode(),
                $e
            );
        } catch (\UnexpectedValueException $e) {
            throw new RefundException('Paymos refund evidence failed consistency verification: ' . $e->getMessage(), 0, $e);
        }

        if (
            $verified->withdrawalId() !== $id
            || $verified->projectId() !== $this->component->projectId
            || $verified->environment() !== $this->component->getEnvironment()
            || ($expectedInvoiceId !== null && trim($expectedInvoiceId) !== '' && $verified->invoiceId() !== trim($expectedInvoiceId))
        ) {
            throw new RefundException('Paymos refund verification binding mismatch (project, environment, or invoice).');
        }

        return $verified;
    }
}
