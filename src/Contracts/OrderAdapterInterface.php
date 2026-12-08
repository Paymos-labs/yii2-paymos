<?php

declare(strict_types=1);

namespace Paymos\Yii2\Contracts;

use Paymos\Yii2\Dto\OrderSnapshot;
use Paymos\Yii2\Dto\PaymentEvent;

/**
 * Adapter interface bridging Paymos webhook processing to a Yii2 application's
 * ActiveRecord Order / Payment models.
 */
interface OrderAdapterInterface
{
    /**
     * Find the local order associated with an incoming Paymos invoice webhook.
     *
     * Returning null causes WebhookHandler to respond HTTP 409 so Paymos retries
     * if the webhook raced ahead of the checkout transaction commit.
     */
    public function findOrderByExternalId(string $externalOrderId, ?string $invoiceId = null): ?OrderSnapshot;

    /**
     * Find the local order associated with an incoming Paymos refund withdrawal webhook.
     */
    public function findOrderByRefund(
        string $withdrawalId,
        ?string $invoiceId = null,
        ?string $refundExternalOrderId = null
    ): ?OrderSnapshot;

    /**
     * Finalize the order as paid.
     *
     * Invoked ONLY after raw-body HMAC signature verification, commit-aware deduplication,
     * live GET /v1/invoices/{id} reverse verification, project_id & is_test isolation,
     * and exact AmountGuard currency/minor-unit verification all succeed.
     *
     * @param array<string, mixed> $verifiedInvoice Live invoice payload fetched from api.paymos.io.
     */
    public function markOrderPaid(
        OrderSnapshot $order,
        PaymentEvent $event,
        array $verifiedInvoice,
        bool $isOverpaid
    ): void;

    /**
     * Handle a reverse-verified final underpayment (`invoice.underpaid`).
     *
     * @param array<string, mixed> $verifiedInvoice
     */
    public function markOrderUnderpaid(
        OrderSnapshot $order,
        PaymentEvent $event,
        array $verifiedInvoice
    ): void;

    /**
     * Handle a reverse-verified expired invoice (`invoice.expired`).
     *
     * @param array<string, mixed> $verifiedInvoice
     */
    public function markOrderExpired(
        OrderSnapshot $order,
        PaymentEvent $event,
        array $verifiedInvoice
    ): void;

    /**
     * Handle a reverse-verified cancelled invoice (`invoice.cancelled`).
     *
     * @param array<string, mixed> $verifiedInvoice
     */
    public function markOrderCancelled(
        OrderSnapshot $order,
        PaymentEvent $event,
        array $verifiedInvoice
    ): void;

    /**
     * Record a manual-review flag on the order without marking it paid
     * (e.g. cart-mutation amount/currency mismatch or `invoice.paid_late`).
     *
     * @param array<string, mixed> $context
     */
    public function flagOrderForManualReview(
        OrderSnapshot $order,
        PaymentEvent $event,
        string $reason,
        array $context = []
    ): void;

    /**
     * Finalize an asynchronous full refund after reverse-verified `withdrawal.completed`.
     *
     * @param array<string, mixed> $verifiedRefund Live refund payload fetched from api.paymos.io.
     */
    public function markRefundCompleted(
        OrderSnapshot $order,
        PaymentEvent $event,
        array $verifiedRefund
    ): void;

    /**
     * Handle a failed, cancelled, or completion-rewound full refund after live reverse verification.
     *
     * @param array<string, mixed> $verifiedRefund Live refund payload fetched from api.paymos.io.
     */
    public function markRefundFailed(
        OrderSnapshot $order,
        PaymentEvent $event,
        string $reason,
        array $verifiedRefund
    ): void;
}
