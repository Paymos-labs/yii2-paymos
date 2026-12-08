<?php

declare(strict_types=1);

namespace Paymos\Yii2\Dto;

/**
 * Immutable result returned by PaymosComponent::createInvoice().
 */
final class InvoiceResult
{
    /**
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public readonly string $invoiceId,
        public readonly string $paymentUrl,
        public readonly string $status,
        public readonly string $amount,
        public readonly string $currency,
        public readonly string $externalOrderId,
        public readonly bool $isTest,
        public readonly array $raw = []
    ) {
    }
}
