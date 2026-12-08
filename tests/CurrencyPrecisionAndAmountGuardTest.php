<?php

declare(strict_types=1);

namespace Paymos\Yii2\Tests;

use Paymos\Yii2\AmountGuard;
use Paymos\Yii2\CurrencyPrecision;
use PHPUnit\Framework\TestCase;

final class CurrencyPrecisionAndAmountGuardTest extends TestCase
{
    public function testAll45FiatCurrenciesAndExactMinorUnits(): void
    {
        $this->assertCount(45, CurrencyPrecision::FIAT_DECIMALS);

        foreach (['JPY', 'KRW', 'VND', 'CLP'] as $zeroDp) {
            $this->assertTrue(CurrencyPrecision::isSupportedFiat($zeroDp));
            $this->assertSame(0, CurrencyPrecision::decimalsFor($zeroDp));
        }

        foreach (['BHD', 'KWD'] as $threeDp) {
            $this->assertTrue(CurrencyPrecision::isSupportedFiat($threeDp));
            $this->assertSame(3, CurrencyPrecision::decimalsFor($threeDp));
        }

        $twoDpCount = 0;
        foreach (CurrencyPrecision::FIAT_DECIMALS as $code => $decimals) {
            $this->assertTrue(CurrencyPrecision::isSupportedCurrency($code));
            $this->assertFalse(CurrencyPrecision::isSupportedCrypto($code));
            if ($decimals === 2) {
                $twoDpCount++;
            }
        }
        $this->assertSame(39, $twoDpCount);
    }

    public function testCryptoAssetsPrecisionAndNetworkMatrix(): void
    {
        // 4 stablecoins (2dp) + 1 gold-backed asset XAUT (6dp, never a stablecoin)
        $this->assertCount(4, CurrencyPrecision::STABLECOINS);
        $this->assertCount(1, CurrencyPrecision::GOLD_BACKED_ASSETS);
        $this->assertNotContains('XAUT', CurrencyPrecision::STABLECOINS);
        $this->assertContains('XAUT', CurrencyPrecision::GOLD_BACKED_ASSETS);

        foreach (['USDT', 'USDC', 'USD1', 'DAI'] as $stablecoin) {
            $this->assertSame(2, CurrencyPrecision::decimalsFor($stablecoin));
        }
        $this->assertSame(6, CurrencyPrecision::decimalsFor('XAUT'));

        // 13 mainnet deposit networks vs 11 withdrawal networks (NEAR and SUI are deposit-only)
        $this->assertCount(13, CurrencyPrecision::DEPOSIT_NETWORKS);
        $this->assertCount(11, CurrencyPrecision::WITHDRAWAL_NETWORKS);
        $this->assertTrue(CurrencyPrecision::isSupportedDepositNetwork('NEAR'));
        $this->assertTrue(CurrencyPrecision::isSupportedDepositNetwork('SUI'));
        $this->assertFalse(CurrencyPrecision::isSupportedWithdrawalNetwork('NEAR'));
        $this->assertFalse(CurrencyPrecision::isSupportedWithdrawalNetwork('SUI'));
        $this->assertTrue(CurrencyPrecision::isSupportedWithdrawalNetwork('PLASMA'));

        // Asset-network matrix checks
        $this->assertTrue(CurrencyPrecision::isNetworkCompatibleWithCurrency('USDT', 'TRC20'));
        $this->assertTrue(CurrencyPrecision::isNetworkCompatibleWithCurrency('USDT', 'PLASMA'));
        $this->assertTrue(CurrencyPrecision::isNetworkCompatibleWithCurrency('USDC', 'SUI'));
        $this->assertTrue(CurrencyPrecision::isNetworkCompatibleWithCurrency('USD1', 'SOL'));
        $this->assertTrue(CurrencyPrecision::isNetworkCompatibleWithCurrency('XAUT', 'ERC20'));
        $this->assertFalse(CurrencyPrecision::isNetworkCompatibleWithCurrency('USDC', 'TRC20'));
        $this->assertFalse(CurrencyPrecision::isNetworkCompatibleWithCurrency('XAUT', 'SOL'));
        $this->assertFalse(CurrencyPrecision::isNetworkCompatibleWithCurrency('USD', 'TRC20'));
    }

    public function testFormattingAndMinorUnitArithmeticWithZeroFloatDrift(): void
    {
        // 0dp fiat
        $this->assertSame('1500', CurrencyPrecision::formatAmount('1500', 'JPY'));
        $this->assertSame('1500', CurrencyPrecision::formatAmount('1500.00', 'JPY'));
        $this->assertSame('1500', CurrencyPrecision::toMinorUnits('1500', 'JPY'));
        $this->assertSame('1500', CurrencyPrecision::fromMinorUnits(1500, 'JPY'));

        // 3dp fiat
        $this->assertSame('12.345', CurrencyPrecision::formatAmount('12.345', 'KWD'));
        $this->assertSame('12.300', CurrencyPrecision::formatAmount('12.3', 'BHD'));
        $this->assertSame('12345', CurrencyPrecision::toMinorUnits('12.345', 'KWD'));
        $this->assertSame('0.005', CurrencyPrecision::fromMinorUnits(5, 'BHD'));

        // 2dp fiat & stablecoins
        $this->assertSame('10.50', CurrencyPrecision::formatAmount('10.5', 'USD'));
        $this->assertSame('0.30', CurrencyPrecision::formatAmount('0.30', 'USDT'));
        $this->assertSame('1050', CurrencyPrecision::toMinorUnits('010.500', 'USD'));

        // 6dp gold-backed XAUT (sub-cent precision preserved)
        $this->assertSame('0.004250', CurrencyPrecision::formatAmount('0.00425', 'XAUT'));
        $this->assertSame('0.000001', CurrencyPrecision::formatAmount('0.000001', 'XAUT'));
        $this->assertSame('4250', CurrencyPrecision::toMinorUnits('0.004250', 'XAUT'));
        $this->assertSame('0.004250', CurrencyPrecision::fromMinorUnits('4250', 'XAUT'));

        // Arbitrary precision beyond PHP_INT_MAX (no float or int overflow)
        $huge = '99999999999999999.99';
        $this->assertSame('9999999999999999999', CurrencyPrecision::toMinorUnits($huge, 'USD'));
        $this->assertSame($huge, CurrencyPrecision::formatAmount($huge, 'USD'));
        $this->assertTrue(AmountGuard::equalsInCurrency('99999999999999999.99', '99999999999999999.99', 'USD'));
        $this->assertFalse(AmountGuard::equalsInCurrency('99999999999999999.99', '99999999999999999.98', 'USD'));

        // Exact floats work without silent rounding (L2)
        $this->assertSame('49.90', CurrencyPrecision::formatAmount(49.9, 'USD'));
        $this->assertSame('12.345', CurrencyPrecision::formatAmount(12.345, 'KWD'));
        $this->assertSame('1500', CurrencyPrecision::formatAmount(1500.0, 'JPY'));
        $this->assertSame('0.004250', CurrencyPrecision::formatAmount(0.00425, 'XAUT'));
        $this->assertSame('0.000001', CurrencyPrecision::formatAmount(0.000001, 'XAUT'));
    }

    public function testPrecisionOverflowAndInvalidAmountsThrow(): void
    {
        foreach ([
            ['1500.5', 'JPY'],
            [1500.5, 'JPY'],
            ['10.001', 'USD'],
            [10.009, 'USD'],
            ['10.0001', 'KWD'],
            ['0.0000001', 'XAUT'],
            [0.0000001, 'XAUT'],
            ['-5.00', 'USD'],
            [-1.0, 'USD'],
            ['0', 'USD'],
            ['0.000000', 'XAUT'],
            ['1e5', 'USD'],
            ['abc', 'USD'],
            ['10.00', 'BTC'],
        ] as [$amount, $currency]) {
            $threw = false;
            try {
                CurrencyPrecision::formatAmount($amount, $currency);
            } catch (\InvalidArgumentException) {
                $threw = true;
            }
            $this->assertTrue($threw, "Expected InvalidArgumentException for {$amount} {$currency}");
        }
    }

    public function testAmountGuardThreeWayAntiCartMutationCheck(): void
    {
        $this->assertTrue(AmountGuard::isSafeToComplete('49.90', 'USD', '49.9', 'usd', '49.90', 'USD'));
        $this->assertTrue(AmountGuard::isSafeToComplete('0.004250', 'XAUT', '0.00425', 'XAUT', '0.004250', 'XAUT'));
        $this->assertTrue(AmountGuard::isSafeToComplete('12.345', 'KWD', '12.345', 'KWD'));

        // Smallest possible drift rejected
        $this->assertFalse(AmountGuard::isSafeToComplete('49.90', 'USD', '49.91', 'USD', '49.90', 'USD'));
        $this->assertFalse(AmountGuard::isSafeToComplete('0.004250', 'XAUT', '0.004251', 'XAUT'));
        $this->assertFalse(AmountGuard::isSafeToComplete('12.345', 'KWD', '12.344', 'KWD'));

        // Currency mismatch rejected
        $this->assertFalse(AmountGuard::isSafeToComplete('49.90', 'USD', '49.90', 'EUR', '49.90', 'USD'));

        // Tampered webhook event snapshot rejected
        $this->assertFalse(AmountGuard::isSafeToComplete('49.90', 'USD', '49.90', 'USD', '10.00', 'USD'));

        // Zero and unsupported currency rejected
        $this->assertFalse(AmountGuard::isSafeToComplete('0.00', 'USD', '0.00', 'USD'));
        $this->assertFalse(AmountGuard::isSafeToComplete('1.00', 'BTC', '1.00', 'BTC'));
    }
}
