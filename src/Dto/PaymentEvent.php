<?php

declare(strict_types=1);

namespace Paymos\Yii2\Dto;

use Paymos\Webhook\WebhookEvent;

/**
 * Verified Paymos webhook envelope DTO decoded strictly after raw-body HMAC-SHA256 verification.
 */
final class PaymentEvent
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public readonly string $eventId,
        public readonly string $eventType,
        public readonly int $version,
        public readonly int $occurredAt,
        public readonly array $data,
        public readonly array $payload,
        public readonly int $signatureTimestamp
    ) {
    }

    public function toSdkEvent(): WebhookEvent
    {
        return new WebhookEvent($this->payload);
    }

    public function normalizedEventType(): string
    {
        return strtolower(trim($this->eventType));
    }

    public function isInvoiceEvent(): bool
    {
        return str_starts_with($this->normalizedEventType(), 'invoice.');
    }

    public function isWithdrawalEvent(): bool
    {
        return str_starts_with($this->normalizedEventType(), 'withdrawal.');
    }

    public function isRefundWithdrawal(): bool
    {
        if (!$this->isWithdrawalEvent()) {
            return false;
        }

        $type = is_string($this->data['type'] ?? null) ? strtolower(trim($this->data['type'])) : '';
        if ($type === 'refund') {
            return true;
        }

        return is_string($this->data['invoice_id'] ?? null) && trim($this->data['invoice_id']) !== '';
    }

    public function invoiceId(): ?string
    {
        $val = $this->data['invoice_id'] ?? null;

        return is_string($val) && trim($val) !== '' ? trim($val) : null;
    }

    public function withdrawalId(): ?string
    {
        $val = $this->data['withdrawal_id'] ?? null;

        return is_string($val) && trim($val) !== '' ? trim($val) : null;
    }

    public function projectId(): ?string
    {
        $val = $this->data['project_id'] ?? null;

        return is_string($val) && trim($val) !== '' ? trim($val) : null;
    }

    public function externalOrderId(): ?string
    {
        if (is_array($this->data['order'] ?? null)) {
            $val = $this->data['order']['external_id'] ?? null;
            if (is_string($val) && trim($val) !== '') {
                return trim($val);
            }
        }

        $topLevel = $this->data['external_order_id'] ?? null;

        return is_string($topLevel) && trim($topLevel) !== '' ? trim($topLevel) : null;
    }

    public function status(): ?string
    {
        $val = $this->data['status'] ?? null;

        return is_string($val) && trim($val) !== '' ? strtolower(trim($val)) : null;
    }

    public function isTest(): ?bool
    {
        $val = $this->data['is_test'] ?? null;

        return is_bool($val) ? $val : null;
    }
}
