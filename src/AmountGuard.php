<?php

declare(strict_types=1);

namespace Paymos\Yii2;

use Paymos\Plugin\AmountGuard as SdkAmountGuard;

/**
 * Exact monetary comparison & anti-cart-mutation guard built on integer minor-unit
 * digit-string arithmetic and `Paymos\Plugin\AmountGuard`.
 *
 * Zero floating-point arithmetic is used in comparisons.
 */
final class AmountGuard
{
    public static function normalizeDecimal(string|int|float $amount): ?string
    {
        return SdkAmountGuard::normalizeDecimal($amount);
    }

    /**
     * Compare two decimal amounts for exact equality in a given supported Paymos currency
     * using arbitrary-precision integer minor-unit conversion (zero float drift).
     */
    public static function equalsInCurrency(string $left, string $right, string $currency): bool
    {
        if (!CurrencyPrecision::isSupportedCurrency($currency)) {
            return false;
        }

        try {
            $leftMinor = CurrencyPrecision::toMinorUnits($left, $currency);
            $rightMinor = CurrencyPrecision::toMinorUnits($right, $currency);
        } catch (\InvalidArgumentException) {
            return false;
        }

        return $leftMinor === $rightMinor;
    }

    /**
     * Compare two arbitrary decimal strings for exact canonical equality.
     */
    public static function equalsDecimal(string $left, string $right): bool
    {
        return SdkAmountGuard::amountsEqual($left, $right);
    }

    /**
     * 3-way anti-cart-mutation check across:
     *   1. Live API invoice snapshot (`GET /v1/invoices/{id}`)
     *   2. Current live local order total & currency
     *   3. Verified webhook event order snapshot (when present)
     *
     * Rejects zero/negative amounts, currency mismatches, precision overflow, and any
     * amount drift down to the smallest minor unit (e.g. 0.000001 XAUT or 0.001 KWD).
     */
    public static function isSafeToComplete(
        string $invoiceAmount,
        string $invoiceCurrency,
        string $currentOrderAmount,
        string $currentOrderCurrency,
        ?string $eventOrderAmount = null,
        ?string $eventOrderCurrency = null
    ): bool {
        $resolvedEventAmount = $eventOrderAmount ?? $invoiceAmount;
        $resolvedEventCurrency = $eventOrderCurrency ?? $invoiceCurrency;

        $invCur = CurrencyPrecision::normalizeCurrency($invoiceCurrency);
        $ordCur = CurrencyPrecision::normalizeCurrency($currentOrderCurrency);
        $evtCur = CurrencyPrecision::normalizeCurrency($resolvedEventCurrency);

        if ($invCur === '' || $invCur !== $ordCur || $invCur !== $evtCur) {
            return false;
        }

        if (!CurrencyPrecision::isSupportedCurrency($invCur)) {
            return false;
        }

        try {
            $invMinor = CurrencyPrecision::toMinorUnits($invoiceAmount, $invCur);
            $ordMinor = CurrencyPrecision::toMinorUnits($currentOrderAmount, $invCur);
            $evtMinor = CurrencyPrecision::toMinorUnits($resolvedEventAmount, $invCur);
        } catch (\InvalidArgumentException) {
            return false;
        }

        if ($invMinor === '0' || $invMinor !== $ordMinor || $invMinor !== $evtMinor) {
            return false;
        }

        return SdkAmountGuard::isSafeToComplete(
            $invoiceAmount,
            $invCur,
            $currentOrderAmount,
            $ordCur,
            $resolvedEventAmount,
            $evtCur
        );
    }

    public static function mismatchSummary(
        string $invoiceAmount,
        string $invoiceCurrency,
        string $currentOrderAmount,
        string $currentOrderCurrency,
        string $eventOrderAmount = '',
        string $eventOrderCurrency = ''
    ): string {
        return SdkAmountGuard::mismatchSummary(
            $invoiceAmount,
            $invoiceCurrency,
            $currentOrderAmount,
            $currentOrderCurrency,
            $eventOrderAmount,
            $eventOrderCurrency
        );
    }
}
