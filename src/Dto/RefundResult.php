<?php

declare(strict_types=1);

namespace Paymos\Yii2\Dto;

use Paymos\Plugin\RefundStates;

/**
 * Immutable result returned by RefundService::initiateFullRefund().
 *
 * Paymos refunds execute as asynchronous blockchain withdrawals; callers MUST check
 * `isCompleted()` vs `isPending()` and wait for a reverse-verified `withdrawal.completed`
 * webhook before marking an order fully refunded when Paymos returns an in-flight status.
 */
final class RefundResult
{
    /**
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public readonly string $withdrawalId,
        public readonly string $invoiceId,
        public readonly string $externalOrderId,
        public readonly string $mode,
        public readonly string $status,
        public readonly ?string $amount,
        public readonly ?string $currency,
        public readonly ?string $network,
        public readonly ?string $firstSender,
        public readonly array $raw = []
    ) {
    }

    public function cashState(): string
    {
        return RefundStates::cashState(strtolower(trim($this->status)));
    }

    public function isCompleted(): bool
    {
        return $this->cashState() === RefundStates::COMPLETED;
    }

    public function isPending(): bool
    {
        $state = $this->cashState();

        return $state === RefundStates::CREATED || $state === RefundStates::PROCESSING;
    }

    public function isFailed(): bool
    {
        $state = $this->cashState();

        return $state === RefundStates::FAILED || $state === RefundStates::CANCELLED;
    }
}
