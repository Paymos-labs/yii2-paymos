<?php

declare(strict_types=1);

namespace Paymos\Yii2\Dto;

/**
 * Immutable snapshot of a merchant order's live state used for anti-cart-mutation
 * verification and idempotent state transitions.
 */
final class OrderSnapshot
{
    public function __construct(
        public readonly string $externalOrderId,
        public readonly string $amount,
        public readonly string $currency,
        public readonly ?string $invoiceId = null,
        public readonly bool $isPaid = false,
        public readonly bool $isTerminalUnpaid = false,
        public readonly bool $isRefunded = false,
        public readonly ?string $activeRefundWithdrawalId = null
    ) {
    }
}
