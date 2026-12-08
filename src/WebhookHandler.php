<?php

declare(strict_types=1);

namespace Paymos\Yii2;

use Paymos\Exception\ApiException;
use Paymos\Exception\NotFoundException;
use Paymos\Plugin\InvoiceReverseVerifier;
use Paymos\Plugin\StatusMapper;
use Paymos\Plugin\VerifiedRefund;
use Paymos\Webhook\WebhookEvent;
use Paymos\Yii2\Contracts\EventStoreInterface;
use Paymos\Yii2\Contracts\LockInterface;
use Paymos\Yii2\Contracts\OrderAdapterInterface;
use Paymos\Yii2\Dto\OrderSnapshot;
use Paymos\Yii2\Dto\PaymentEvent;
use Paymos\Yii2\Dto\WebhookHandlingResult;
use Paymos\Yii2\Exception\WebhookVerificationException;
use yii\base\InvalidConfigException;

/**
 * Security-hardened Paymos webhook processor for Yii2.
 *
 * Processing pipeline:
 *  1. Enforce 1 MiB max body size before any crypto or JSON work.
 *  2. Verify `X-Webhook-Signature` HMAC-SHA256 on EXACT raw bytes BEFORE `json_decode`
 *     (300s replay & future clock-skew window, dual-secret rotation, constant-time `hash_equals`).
 *  3. Acquire commit-aware `event_id` claim (strictly from signed body, never unsigned headers)
 *     and optional per-order mutex lock inside the exception boundary; only commit `event_id`
 *     AFTER business mutation succeeds, and only release owned claims in isolated `finally` blocks.
 *  4. Reverse-verify live state against `https://api.paymos.io` (`GET /v1/invoices/{id}` or
 *     `GET /v1/refunds/{id}` + `GET /v1/invoices/{invoice_id}`) before mutating any order/refund.
 *  5. Enforce strict `project_id`, `is_test` (Sandbox vs Production), and `order.external_id`
 *     isolation plus exact `AmountGuard` currency + minor-unit anti-cart-mutation checks.
 */
final class WebhookHandler
{
    public const MAX_BODY_BYTES = 1048576; // 1 MiB
    public const LOG_CATEGORY = 'paymos-yii2';

    private PaymosComponent $component;
    private OrderAdapterInterface $orders;
    private EventStoreInterface $eventStore;
    private ?LockInterface $orderLock;
    private int $dedupTtlSeconds;
    private int $orderLockTimeoutSeconds;

    public function __construct(
        PaymosComponent $component,
        OrderAdapterInterface $orders,
        EventStoreInterface $eventStore,
        ?LockInterface $orderLock = null,
        int $dedupTtlSeconds = EventStoreInterface::DEFAULT_TTL_SECONDS,
        int $orderLockTimeoutSeconds = 0
    ) {
        if ($dedupTtlSeconds < 1) {
            throw new \InvalidArgumentException('dedupTtlSeconds must be a positive integer.');
        }

        $this->component = $component;
        $this->orders = $orders;
        $this->eventStore = $eventStore;
        $this->orderLock = $orderLock;
        $this->dedupTtlSeconds = $dedupTtlSeconds;
        $this->orderLockTimeoutSeconds = max(0, $orderLockTimeoutSeconds);
    }

    /**
     * Process a raw incoming Paymos webhook HTTP payload.
     */
    public function handle(string $rawBody, string $signatureHeader, ?int $now = null): WebhookHandlingResult
    {
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            return new WebhookHandlingResult(413, 'payload_too_large', false, false, null, null, 'Webhook payload exceeds maximum allowed size.');
        }

        if (trim($signatureHeader) === '') {
            return new WebhookHandlingResult(401, 'missing_signature', false, false, null, null, 'Missing X-Webhook-Signature header.');
        }

        try {
            $verifier = $this->component->createWebhookVerifier();
        } catch (InvalidConfigException $e) {
            self::logError('Paymos webhook secret is not configured: ' . $e->getMessage());

            return new WebhookHandlingResult(500, 'webhook_secret_not_configured', false, false, null, null, 'Webhook secret is not configured.');
        }

        $currentTime = $now ?? $this->component->now();

        try {
            $event = $verifier->verifyAndDecode($rawBody, $signatureHeader, $currentTime);
        } catch (WebhookVerificationException $e) {
            return new WebhookHandlingResult(401, $e->getReasonCode(), false, false, null, null, $e->getMessage());
        } catch (\JsonException) {
            return new WebhookHandlingResult(400, 'invalid_json', false, false, null, null, 'Invalid JSON webhook body.');
        } catch (\RuntimeException $e) {
            return new WebhookHandlingResult(400, 'invalid_envelope', false, false, null, null, $e->getMessage());
        }

        $eventId = $event->eventId;
        $eventType = $event->normalizedEventType();

        $claimed = false;
        $acquiredOrderLockKey = null;
        try {
            // Deduplicate strictly on signed body `event_id` (commit-aware).
            if (!$this->eventStore->remember($eventId, $this->dedupTtlSeconds)) {
                if ($this->eventStore->isCommitted($eventId)) {
                    return new WebhookHandlingResult(200, 'duplicate', true, true, $eventId, $eventType);
                }

                return new WebhookHandlingResult(409, 'in_progress', false, false, $eventId, $eventType, 'Webhook event is currently being processed by another worker.');
            }
            $claimed = true;

            $orderLockKey = $this->deriveOrderLockKey($event);
            if ($this->orderLock !== null && $orderLockKey !== null) {
                if (!$this->orderLock->acquire($orderLockKey, $this->orderLockTimeoutSeconds)) {
                    return new WebhookHandlingResult(409, 'order_locked', false, false, $eventId, $eventType, 'Order is currently locked by another webhook delivery.');
                }
                $acquiredOrderLockKey = $orderLockKey;
            }

            if ($event->isInvoiceEvent()) {
                return $this->handleInvoiceEvent($event, $eventId, $eventType);
            }

            if ($event->isWithdrawalEvent()) {
                return $this->handleWithdrawalEvent($event, $eventId, $eventType);
            }

            $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

            return new WebhookHandlingResult(200, 'ignored', true, false, $eventId, $eventType);
        } catch (NotFoundException $e) {
            self::logWarning(sprintf('Paymos reverse-verification returned 404 for %s (%s): %s', $eventType, $eventId, $e->getMessage()));

            return new WebhookHandlingResult(409, 'upstream_not_found', false, false, $eventId, $eventType, 'Resource not found in configured Paymos account/environment.');
        } catch (ApiException $e) {
            self::logError(sprintf('Paymos API error during webhook %s (%s): %d %s', $eventType, $eventId, $e->statusCode(), $e->getMessage()));

            return new WebhookHandlingResult(503, 'upstream_unavailable', false, false, $eventId, $eventType, 'Unable to reverse-verify event with Paymos API.');
        } catch (\Throwable $e) {
            self::logError(sprintf('Error handling Paymos webhook %s (%s): %s', $eventType, $eventId, $e->getMessage()));

            return new WebhookHandlingResult(500, 'handler_error', false, false, $eventId, $eventType, 'Internal error processing Paymos webhook.');
        } finally {
            if ($acquiredOrderLockKey !== null && $this->orderLock !== null) {
                try {
                    $this->orderLock->release($acquiredOrderLockKey);
                } catch (\Throwable $e) {
                    self::logError(sprintf('Failed to release Paymos order lock %s: %s', $acquiredOrderLockKey, $e->getMessage()));
                }
            }
            if ($claimed) {
                try {
                    $this->eventStore->release($eventId);
                } catch (\Throwable $e) {
                    self::logError(sprintf('Failed to release Paymos event claim %s: %s', $eventId, $e->getMessage()));
                }
            }
        }
    }

    private function handleInvoiceEvent(PaymentEvent $event, string $eventId, string $eventType): WebhookHandlingResult
    {
        $invoiceId = $event->invoiceId();
        $externalOrderId = $event->externalOrderId();

        if ($invoiceId === null) {
            return new WebhookHandlingResult(400, 'missing_invoice_id', false, false, $eventId, $eventType, 'Invoice webhook is missing data.invoice_id.');
        }

        // Normalize `invoice.overpaid` alias to canonical Paymos `invoice.paid_over`
        $canonicalType = $eventType === 'invoice.overpaid' ? 'invoice.paid_over' : $eventType;
        $action = StatusMapper::invoiceAction($canonicalType, $event->status());

        if (in_array($action, [
            StatusMapper::ACTION_IGNORE,
            StatusMapper::ACTION_AWAITING_PAYMENT,
            StatusMapper::ACTION_CONFIRMING,
        ], true)) {
            $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

            return new WebhookHandlingResult(
                200,
                $action === StatusMapper::ACTION_IGNORE ? 'ignored' : 'pending',
                true,
                false,
                $eventId,
                $eventType
            );
        }

        $order = $this->orders->findOrderByExternalId($externalOrderId ?? '', $invoiceId);
        if ($order === null) {
            return new WebhookHandlingResult(409, 'order_not_found', false, false, $eventId, $eventType, 'Order not found yet; retry later.');
        }

        // Defense-in-depth idempotency: never double-settle or regress an already-paid order.
        if ($action !== StatusMapper::ACTION_NOTE_PAID_LATE && $order->isPaid) {
            $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

            return new WebhookHandlingResult(200, 'already_paid', true, false, $eventId, $eventType);
        }

        // Live reverse verification against GET /v1/invoices/{id} on https://api.paymos.io
        $sdkPayload = $event->payload;
        $sdkPayload['event_type'] = $canonicalType;
        $expected = [
            'project_id' => $this->component->projectId,
            'external_order_id' => $order->externalOrderId,
            'environment' => $this->component->getEnvironment(),
        ];
        if ($order->invoiceId !== null && trim($order->invoiceId) !== '') {
            $expected['invoice_id'] = trim($order->invoiceId);
        }

        $verifier = new InvoiceReverseVerifier($this->component->getClient());
        $verification = $verifier->verify(new WebhookEvent($sdkPayload), $expected);
        if (!$verification->isVerified()) {
            $reason = $verification->reason();
            $liveInvoice = $verification->invoice();

            self::logError(sprintf(
                'Paymos invoice webhook %s reverse-verification failed (%s) for invoice %s.',
                $eventId,
                $reason,
                $invoiceId
            ));

            // Strictly verify project_id, is_test, external_order_id, and invoice_id BEFORE
            // allowing an amount/currency mismatch on payment completion to flag manual review.
            if (
                $action === StatusMapper::ACTION_PAYMENT_COMPLETE
                && ($reason === 'amount_mismatch' || $reason === 'currency_mismatch')
                && $this->isInvoiceBindingValid($liveInvoice, $order, $event)
            ) {
                $this->orders->flagOrderForManualReview($order, $event, $reason, $liveInvoice);
                $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

                return new WebhookHandlingResult(200, 'manual_review', true, false, $eventId, $eventType, $reason);
            }

            return new WebhookHandlingResult(409, 'verification_failed', false, false, $eventId, $eventType, $reason);
        }

        $verifiedInvoice = $verification->invoice();

        if ($action === StatusMapper::ACTION_NOTE_PAID_LATE) {
            if (
                !isset($verifiedInvoice['paid_late_at'])
                || !is_int($verifiedInvoice['paid_late_at'])
                || $verifiedInvoice['paid_late_at'] <= 0
            ) {
                return new WebhookHandlingResult(409, 'verification_failed', false, false, $eventId, $eventType, 'missing_paid_late_at');
            }

            $this->orders->flagOrderForManualReview($order, $event, 'paid_late', $verifiedInvoice);
            $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

            return new WebhookHandlingResult(200, 'paid_late_noted', true, false, $eventId, $eventType);
        }

        if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE) {
            $liveOrder = is_array($verifiedInvoice['order'] ?? null) ? $verifiedInvoice['order'] : [];
            $eventOrder = is_array($event->data['order'] ?? null) ? $event->data['order'] : [];

            $invoiceAmount = is_string($liveOrder['amount'] ?? null) ? $liveOrder['amount'] : '';
            $invoiceCurrency = is_string($liveOrder['currency'] ?? null) ? $liveOrder['currency'] : '';
            $eventAmount = is_string($eventOrder['amount'] ?? null) ? $eventOrder['amount'] : $invoiceAmount;
            $eventCurrency = is_string($eventOrder['currency'] ?? null) ? $eventOrder['currency'] : $invoiceCurrency;

            if (!AmountGuard::isSafeToComplete(
                $invoiceAmount,
                $invoiceCurrency,
                $order->amount,
                $order->currency,
                $eventAmount,
                $eventCurrency
            )) {
                $summary = AmountGuard::mismatchSummary(
                    $invoiceAmount,
                    $invoiceCurrency,
                    $order->amount,
                    $order->currency,
                    $eventAmount,
                    $eventCurrency
                );
                self::logError($summary);

                $this->orders->flagOrderForManualReview($order, $event, 'amount_mismatch', [
                    'summary' => $summary,
                    'invoice' => $verifiedInvoice,
                ]);
                $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

                return new WebhookHandlingResult(200, 'manual_review', true, false, $eventId, $eventType, 'amount_mismatch');
            }

            $isOverpaid = $canonicalType === 'invoice.paid_over';
            $this->orders->markOrderPaid($order, $event, $verifiedInvoice, $isOverpaid);
            $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

            return new WebhookHandlingResult(200, $isOverpaid ? 'paid_over' : 'paid', true, false, $eventId, $eventType);
        }

        if ($order->isTerminalUnpaid) {
            $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

            return new WebhookHandlingResult(200, 'already_terminal_unpaid', true, false, $eventId, $eventType);
        }

        if ($canonicalType === 'invoice.underpaid') {
            $this->orders->markOrderUnderpaid($order, $event, $verifiedInvoice);
            $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

            return new WebhookHandlingResult(200, 'underpaid', true, false, $eventId, $eventType);
        }

        if ($canonicalType === 'invoice.expired') {
            $this->orders->markOrderExpired($order, $event, $verifiedInvoice);
            $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

            return new WebhookHandlingResult(200, 'expired', true, false, $eventId, $eventType);
        }

        if ($canonicalType === 'invoice.cancelled') {
            $this->orders->markOrderCancelled($order, $event, $verifiedInvoice);
            $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

            return new WebhookHandlingResult(200, 'cancelled', true, false, $eventId, $eventType);
        }

        $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

        return new WebhookHandlingResult(200, 'ignored', true, false, $eventId, $eventType);
    }

    private function handleWithdrawalEvent(PaymentEvent $event, string $eventId, string $eventType): WebhookHandlingResult
    {
        if (!$event->isRefundWithdrawal()) {
            $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

            return new WebhookHandlingResult(200, 'ignored', true, false, $eventId, $eventType);
        }

        $withdrawalId = $event->withdrawalId();
        if ($withdrawalId === null) {
            return new WebhookHandlingResult(400, 'missing_withdrawal_id', false, false, $eventId, $eventType, 'Refund webhook is missing data.withdrawal_id.');
        }

        $eventIsTest = $event->isTest();
        if ($eventIsTest !== null && $eventIsTest !== $this->component->isTestMode()) {
            return new WebhookHandlingResult(409, 'verification_failed', false, false, $eventId, $eventType, 'environment_mismatch');
        }

        $isRewound = ($eventType === 'withdrawal.completion_rewound');
        $withdrawalAction = StatusMapper::withdrawalAction($eventType, $event->status());

        if (!$isRewound && in_array($withdrawalAction, [StatusMapper::ACTION_IGNORE, StatusMapper::ACTION_PROCESSING], true)) {
            $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

            return new WebhookHandlingResult(200, 'refund_pending', true, false, $eventId, $eventType);
        }

        $invoiceId = $event->invoiceId();
        $refundExternalOrderId = is_string($event->data['external_order_id'] ?? null)
            ? trim($event->data['external_order_id'])
            : null;

        $order = $this->orders->findOrderByRefund($withdrawalId, $invoiceId, $refundExternalOrderId);
        if ($order === null) {
            return new WebhookHandlingResult(409, 'order_not_found', false, false, $eventId, $eventType, 'Refund order not found yet; retry later.');
        }

        if ($order->activeRefundWithdrawalId !== null && trim($order->activeRefundWithdrawalId) !== '' && trim($order->activeRefundWithdrawalId) !== $withdrawalId) {
            return new WebhookHandlingResult(409, 'verification_failed', false, false, $eventId, $eventType, 'withdrawal_reference_mismatch');
        }

        // Live reverse verification against GET /v1/refunds/{id} AND GET /v1/invoices/{invoice_id}
        $client = $this->component->getClient();
        $liveRefund = $client->refunds()->get($withdrawalId);
        $resolvedInvoiceId = is_string($liveRefund['invoice_id'] ?? null) && trim($liveRefund['invoice_id']) !== ''
            ? trim($liveRefund['invoice_id'])
            : ($invoiceId ?? '');

        if ($resolvedInvoiceId === '') {
            return new WebhookHandlingResult(409, 'verification_failed', false, false, $eventId, $eventType, 'missing_invoice_id');
        }

        $liveInvoice = $client->invoices()->get($resolvedInvoiceId);

        try {
            $verifiedRefund = VerifiedRefund::fromApi(
                $liveRefund,
                $liveInvoice,
                new \DateTimeImmutable('@' . $this->component->now())
            );
        } catch (\UnexpectedValueException $e) {
            self::logError(sprintf('Paymos refund evidence invalid for %s: %s', $withdrawalId, $e->getMessage()));

            return new WebhookHandlingResult(409, 'verification_failed', false, false, $eventId, $eventType, 'refund_evidence_invalid');
        }

        if (
            $verifiedRefund->withdrawalId() !== $withdrawalId
            || $verifiedRefund->projectId() !== $this->component->projectId
            || $verifiedRefund->environment() !== $this->component->getEnvironment()
            || ($order->invoiceId !== null && trim($order->invoiceId) !== '' && $verifiedRefund->invoiceId() !== trim($order->invoiceId))
        ) {
            return new WebhookHandlingResult(409, 'verification_failed', false, false, $eventId, $eventType, 'refund_binding_mismatch');
        }

        // Verify live invoice's order.external_id matches the matched local order.
        $liveInvoiceOrder = is_array($liveInvoice['order'] ?? null) ? $liveInvoice['order'] : null;
        $liveExternalOrderId = is_array($liveInvoiceOrder) && is_string($liveInvoiceOrder['external_id'] ?? null)
            ? trim($liveInvoiceOrder['external_id'])
            : '';

        if ($liveExternalOrderId !== '' && $liveExternalOrderId !== $order->externalOrderId) {
            return new WebhookHandlingResult(409, 'verification_failed', false, false, $eventId, $eventType, 'external_order_mismatch');
        }
        if (($order->invoiceId === null || trim($order->invoiceId) === '') && $liveExternalOrderId !== $order->externalOrderId) {
            return new WebhookHandlingResult(409, 'verification_failed', false, false, $eventId, $eventType, 'external_order_mismatch');
        }

        // Overpayment refunds return only the buyer's excess payment; the order stays paid.
        if ($verifiedRefund->mode() !== 'full') {
            $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

            return new WebhookHandlingResult(200, 'ignored_overpayment_refund', true, false, $eventId, $eventType);
        }

        $liveStatus = strtolower(trim($verifiedRefund->status()));

        if ($isRewound) {
            if ($liveStatus === 'completed') {
                $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

                return new WebhookHandlingResult(200, 'already_recompleted', true, false, $eventId, $eventType);
            }

            if ($liveStatus === 'failed' || $liveStatus === 'cancelled') {
                $this->orders->markRefundFailed($order, $event, $liveStatus, $liveRefund);
                $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

                return new WebhookHandlingResult(200, 'refund_failed', true, false, $eventId, $eventType);
            }

            // Refund is still in-flight (created/signed/pending_review/cancelling); never mark
            // failed prematurely so the store cannot trigger a duplicate outbound payout.
            $this->orders->flagOrderForManualReview($order, $event, 'refund_completion_rewound', $liveRefund);
            $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

            return new WebhookHandlingResult(200, 'refund_rewound_review', true, false, $eventId, $eventType);
        }

        if ($withdrawalAction === StatusMapper::ACTION_COMPLETED) {
            if ($liveStatus !== 'completed') {
                return new WebhookHandlingResult(409, 'verification_failed', false, false, $eventId, $eventType, 'status_mismatch');
            }
            if ($order->isRefunded) {
                $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

                return new WebhookHandlingResult(200, 'already_refunded', true, false, $eventId, $eventType);
            }

            $this->orders->markRefundCompleted($order, $event, $liveRefund);
            $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

            return new WebhookHandlingResult(200, 'refund_completed', true, false, $eventId, $eventType);
        }

        if ($withdrawalAction === StatusMapper::ACTION_FAILED && $liveStatus !== 'failed') {
            return new WebhookHandlingResult(409, 'verification_failed', false, false, $eventId, $eventType, 'status_mismatch');
        }
        if ($withdrawalAction === StatusMapper::ACTION_CANCELLED && $liveStatus !== 'cancelled') {
            return new WebhookHandlingResult(409, 'verification_failed', false, false, $eventId, $eventType, 'status_mismatch');
        }

        if ($order->isRefunded) {
            $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

            return new WebhookHandlingResult(200, 'already_refunded', true, false, $eventId, $eventType);
        }

        $this->orders->markRefundFailed($order, $event, $liveStatus, $liveRefund);
        $this->eventStore->commit($eventId, $this->dedupTtlSeconds);

        return new WebhookHandlingResult(200, 'refund_failed', true, false, $eventId, $eventType);
    }

    /**
     * Assert strict project, environment, external_order_id, and invoice_id binding on a
     * live invoice before allowing an amount/currency mismatch to trigger manual review.
     *
     * @param array<string, mixed> $liveInvoice
     */
    private function isInvoiceBindingValid(array $liveInvoice, OrderSnapshot $order, PaymentEvent $event): bool
    {
        if (($liveInvoice['project_id'] ?? null) !== $this->component->projectId) {
            return false;
        }
        if (($liveInvoice['is_test'] ?? null) !== $this->component->isTestMode()) {
            return false;
        }
        $eventIsTest = $event->isTest();
        if ($eventIsTest !== null && $eventIsTest !== $this->component->isTestMode()) {
            return false;
        }
        if (
            !isset($liveInvoice['order'])
            || !is_array($liveInvoice['order'])
            || ($liveInvoice['order']['external_id'] ?? null) !== $order->externalOrderId
        ) {
            return false;
        }
        if (
            $order->invoiceId !== null
            && trim($order->invoiceId) !== ''
            && ($liveInvoice['invoice_id'] ?? null) !== trim($order->invoiceId)
        ) {
            return false;
        }
        if (!in_array($liveInvoice['status'] ?? null, ['paid', 'paid_over'], true)) {
            return false;
        }

        return true;
    }

    private function deriveOrderLockKey(PaymentEvent $event): ?string
    {
        if ($event->isInvoiceEvent()) {
            $key = $event->externalOrderId() ?? $event->invoiceId();

            return $key !== null ? 'paymos_order_' . $key : null;
        }

        if ($event->isRefundWithdrawal()) {
            $key = $event->invoiceId() ?? $event->withdrawalId();

            return $key !== null ? 'paymos_refund_' . $key : null;
        }

        return null;
    }

    private static function logWarning(string $message): void
    {
        if (class_exists(\Yii::class, false)) {
            \Yii::warning($message, self::LOG_CATEGORY);
        }
    }

    private static function logError(string $message): void
    {
        if (class_exists(\Yii::class, false)) {
            \Yii::error($message, self::LOG_CATEGORY);
        }
    }
}
