<?php

declare(strict_types=1);

namespace Paymos\Yii2;

/**
 * Canonical Paymos currency precision, 45 supported fiat currencies,
 * 5 supported crypto settlement assets (4 stablecoins + 1 gold-backed asset XAUT),
 * and 13 mainnet deposit networks (11 withdrawal networks; NEAR and SUI are deposit-only).
 *
 * Uses pure integer minor-unit digit-string arithmetic with zero floating-point drift.
 */
final class CurrencyPrecision
{
    /**
     * All 45 Paymos-supported ISO 4217 fiat invoicing currencies and their exact minor units.
     *
     * @var array<string, int>
     */
    public const FIAT_DECIMALS = [
        // Zero-decimal fiat currencies (4)
        'JPY' => 0,
        'KRW' => 0,
        'VND' => 0,
        'CLP' => 0,

        // Three-decimal fiat currencies (2)
        'BHD' => 3,
        'KWD' => 3,

        // Two-decimal fiat currencies (39)
        'USD' => 2,
        'EUR' => 2,
        'GBP' => 2,
        'CHF' => 2,
        'CAD' => 2,
        'AUD' => 2,
        'NZD' => 2,
        'PLN' => 2,
        'CZK' => 2,
        'DKK' => 2,
        'SEK' => 2,
        'NOK' => 2,
        'HUF' => 2,
        'RUB' => 2,
        'UAH' => 2,
        'GEL' => 2,
        'CNY' => 2,
        'HKD' => 2,
        'INR' => 2,
        'IDR' => 2,
        'MYR' => 2,
        'PHP' => 2,
        'THB' => 2,
        'PKR' => 2,
        'SGD' => 2,
        'BRL' => 2,
        'MXN' => 2,
        'ARS' => 2,
        'TRY' => 2,
        'AED' => 2,
        'ILS' => 2,
        'NGN' => 2,
        'ZAR' => 2,
        'BDT' => 2,
        'BMD' => 2,
        'LKR' => 2,
        'MMK' => 2,
        'SAR' => 2,
        'TWD' => 2,
    ];

    /**
     * Four supported USD-pegged stablecoins.
     *
     * @var list<string>
     */
    public const STABLECOINS = ['USDT', 'USDC', 'USD1', 'DAI'];

    /**
     * Gold-backed asset (Tether Gold, never classified as a stablecoin).
     *
     * @var list<string>
     */
    public const GOLD_BACKED_ASSETS = ['XAUT'];

    /**
     * Precision (minor units) for Paymos crypto settlement assets:
     * 4 stablecoins (USDT, USDC, USD1, DAI = 2dp) and 1 gold-backed asset (XAUT = 6dp).
     *
     * @var array<string, int>
     */
    public const CRYPTO_DECIMALS = [
        'USDT' => 2,
        'USDC' => 2,
        'USD1' => 2,
        'DAI' => 2,
        'XAUT' => 6,
    ];

    /**
     * All 13 canonical mainnet deposit networks.
     *
     * @var list<string>
     */
    public const DEPOSIT_NETWORKS = [
        'TRC20',
        'ERC20',
        'BEP20',
        'POLYGON',
        'ARBITRUM',
        'OPTIMISM',
        'BASE',
        'TON',
        'AVAX',
        'SOL',
        'NEAR',
        'PLASMA',
        'SUI',
    ];

    /**
     * All 11 canonical mainnet withdrawal networks (NEAR and SUI are deposit-only).
     *
     * @var list<string>
     */
    public const WITHDRAWAL_NETWORKS = [
        'TRC20',
        'ERC20',
        'BEP20',
        'POLYGON',
        'ARBITRUM',
        'OPTIMISM',
        'BASE',
        'TON',
        'AVAX',
        'SOL',
        'PLASMA',
    ];

    /**
     * Deposit networks supported per crypto settlement asset.
     *
     * @var array<string, list<string>>
     */
    public const CRYPTO_ASSET_NETWORKS = [
        'USDT' => ['TRC20', 'ERC20', 'BEP20', 'POLYGON', 'ARBITRUM', 'OPTIMISM', 'TON', 'AVAX', 'SOL', 'NEAR', 'PLASMA'],
        'USDC' => ['ERC20', 'BEP20', 'POLYGON', 'ARBITRUM', 'OPTIMISM', 'BASE', 'AVAX', 'SOL', 'NEAR', 'SUI'],
        'USD1' => ['ERC20', 'SOL'],
        'DAI' => ['ERC20'],
        'XAUT' => ['ERC20'],
    ];

    private const WIRE_DECIMAL_REGEX = '/\A(?:0|[1-9][0-9]{0,19})(?:\.[0-9]{1,18})?\z/';

    public static function normalizeCurrency(string $currency): string
    {
        return strtoupper(trim($currency));
    }

    public static function normalizeNetwork(string $network): string
    {
        return strtoupper(trim($network));
    }

    public static function isSupportedFiat(string $currency): bool
    {
        return array_key_exists(self::normalizeCurrency($currency), self::FIAT_DECIMALS);
    }

    public static function isSupportedCrypto(string $currency): bool
    {
        return array_key_exists(self::normalizeCurrency($currency), self::CRYPTO_DECIMALS);
    }

    public static function isSupportedCurrency(string $currency): bool
    {
        $code = self::normalizeCurrency($currency);

        return array_key_exists($code, self::FIAT_DECIMALS)
            || array_key_exists($code, self::CRYPTO_DECIMALS);
    }

    public static function isSupportedDepositNetwork(string $network): bool
    {
        return in_array(self::normalizeNetwork($network), self::DEPOSIT_NETWORKS, true);
    }

    public static function isSupportedWithdrawalNetwork(string $network): bool
    {
        return in_array(self::normalizeNetwork($network), self::WITHDRAWAL_NETWORKS, true);
    }

    /**
     * Returns true only when `$currency` is a supported crypto asset AND `$network`
     * is an enabled deposit network for that asset. Always false for fiat currencies.
     */
    public static function isNetworkCompatibleWithCurrency(string $currency, string $network): bool
    {
        $code = self::normalizeCurrency($currency);
        $net = self::normalizeNetwork($network);

        if (!isset(self::CRYPTO_ASSET_NETWORKS[$code]) || $net === '') {
            return false;
        }

        return in_array($net, self::CRYPTO_ASSET_NETWORKS[$code], true);
    }

    /**
     * Exact decimal precision (minor units) for any supported Paymos fiat or crypto currency.
     */
    public static function decimalsFor(string $currency): int
    {
        $code = self::normalizeCurrency($currency);
        if (isset(self::FIAT_DECIMALS[$code])) {
            return self::FIAT_DECIMALS[$code];
        }
        if (isset(self::CRYPTO_DECIMALS[$code])) {
            return self::CRYPTO_DECIMALS[$code];
        }

        throw new \InvalidArgumentException("Unsupported Paymos currency: {$code}");
    }

    /**
     * Format a monetary amount as an exact Paymos wire decimal string at the currency's
     * canonical minor-unit precision, rejecting precision overflow, negative numbers,
     * and non-finite floats without floating-point rounding drift for string/int inputs.
     */
    public static function formatAmount(string|int|float $amount, string $currency, bool $allowZero = false): string
    {
        $decimals = self::decimalsFor($currency);
        $minor = self::toMinorUnits($amount, $currency);

        if (!$allowZero && $minor === '0') {
            throw new \InvalidArgumentException('Paymos amount must be strictly positive.');
        }

        $formatted = self::fromMinorUnits($minor, $currency);
        if (preg_match(self::WIRE_DECIMAL_REGEX, $formatted) !== 1) {
            throw new \InvalidArgumentException('Paymos amount exceeds wire decimal format limits.');
        }

        // Preserve exact precision for 0dp, 2dp, 3dp, 6dp currencies
        if ($decimals === 0 && str_contains($formatted, '.')) {
            throw new \InvalidArgumentException('Zero-decimal currency cannot contain fractional digits.');
        }

        return $formatted;
    }

    /**
     * Convert a plain non-negative decimal amount into an exact arbitrary-precision
     * integer minor-unit digit string (e.g. "10.50" USD -> "1050", "0.004250" XAUT -> "4250").
     */
    public static function toMinorUnits(string|int|float $amount, string $currency): string
    {
        $decimals = self::decimalsFor($currency);

        if (is_int($amount)) {
            if ($amount < 0) {
                throw new \InvalidArgumentException('Paymos amount must be non-negative.');
            }
            $raw = (string) $amount;
        } elseif (is_float($amount)) {
            if (!is_finite($amount) || $amount < 0.0) {
                throw new \InvalidArgumentException('Paymos amount must be a finite non-negative number.');
            }
            $raw = self::floatToExactDecimalString($amount);
        } else {
            $raw = trim($amount);
            if ($raw === '' || preg_match('/\A[+]?(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)\z/', $raw) !== 1) {
                throw new \InvalidArgumentException("Invalid Paymos decimal amount: {$raw}");
            }
            if ($raw[0] === '+') {
                $raw = substr($raw, 1);
            }
        }

        $dotPos = strpos($raw, '.');
        if ($dotPos === false) {
            $intPart = $raw;
            $fracPart = '';
        } else {
            $intPart = substr($raw, 0, $dotPos);
            $fracPart = substr($raw, $dotPos + 1);
        }

        if ($intPart === '') {
            $intPart = '0';
        }

        if (strlen($fracPart) > $decimals) {
            $overflow = substr($fracPart, $decimals);
            if (ltrim($overflow, '0') !== '') {
                $code = self::normalizeCurrency($currency);
                throw new \InvalidArgumentException(
                    "Amount {$raw} exceeds {$decimals} decimal places allowed for {$code}."
                );
            }
            $fracPart = substr($fracPart, 0, $decimals);
        }

        $paddedFrac = $decimals > 0 ? str_pad($fracPart, $decimals, '0', STR_PAD_RIGHT) : '';
        $combined = ltrim($intPart . $paddedFrac, '0');

        return $combined === '' ? '0' : $combined;
    }

    /**
     * Convert a non-negative integer minor-unit count back into a canonical decimal string
     * padded to the currency's exact minor-unit precision.
     */
    public static function fromMinorUnits(int|string $minorUnits, string $currency): string
    {
        $decimals = self::decimalsFor($currency);

        if (is_int($minorUnits)) {
            if ($minorUnits < 0) {
                throw new \InvalidArgumentException('Minor units must be non-negative.');
            }
            $digits = (string) $minorUnits;
        } else {
            $digits = trim($minorUnits);
            if (preg_match('/\A[0-9]+\z/', $digits) !== 1) {
                throw new \InvalidArgumentException('Minor units must be a non-negative integer string.');
            }
            $digits = ltrim($digits, '0');
            if ($digits === '') {
                $digits = '0';
            }
        }

        if ($decimals === 0) {
            return $digits;
        }

        if (strlen($digits) <= $decimals) {
            $padded = str_pad($digits, $decimals + 1, '0', STR_PAD_LEFT);
            $intPart = substr($padded, 0, 1);
            $fracPart = substr($padded, 1);
        } else {
            $splitAt = strlen($digits) - $decimals;
            $intPart = substr($digits, 0, $splitAt);
            $fracPart = substr($digits, $splitAt);
        }

        return $intPart . '.' . $fracPart;
    }

    /**
     * Convert a finite non-negative float into its shortest exact decimal string
     * (expanding scientific notation without silent rounding) so excess fractional
     * precision is rejected consistently with string inputs.
     */
    private static function floatToExactDecimalString(float $value): string
    {
        if ($value === 0.0) {
            return '0';
        }

        $encoded = json_encode($value);
        if (!is_string($encoded) || $encoded === '') {
            throw new \InvalidArgumentException('Unable to convert float amount to decimal string.');
        }

        if (!str_contains($encoded, 'e') && !str_contains($encoded, 'E')) {
            return $encoded;
        }

        if (preg_match('/\A([0-9]+)(?:\.([0-9]+))?[eE]([+-]?[0-9]+)\z/', $encoded, $m) !== 1) {
            throw new \InvalidArgumentException("Invalid float amount representation: {$encoded}");
        }

        $intDigits = $m[1];
        $fracDigits = $m[2];
        $exponent = (int) $m[3];
        $allDigits = $intDigits . $fracDigits;
        $pointPos = strlen($intDigits) + $exponent;

        if ($pointPos <= 0) {
            return '0.' . str_repeat('0', -$pointPos) . $allDigits;
        }

        if ($pointPos >= strlen($allDigits)) {
            return $allDigits . str_repeat('0', $pointPos - strlen($allDigits));
        }

        return substr($allDigits, 0, $pointPos) . '.' . substr($allDigits, $pointPos);
    }
}
