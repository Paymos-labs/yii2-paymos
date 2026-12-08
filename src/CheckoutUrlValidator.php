<?php

declare(strict_types=1);

namespace Paymos\Yii2;

use Paymos\Yii2\Exception\CheckoutUrlException;

/**
 * Strict origin pinning for Paymos hosted checkout redirects (`https://checkout.paymos.io`)
 * and the Paymos Merchant API origin (`https://api.paymos.io`).
 *
 * Defends against open-redirect, SSRF, userinfo confusion, explicit port smuggling,
 * backslash host confusion, and CRLF header injection.
 */
final class CheckoutUrlValidator
{
    public const ALLOWED_CHECKOUT_HOST = 'checkout.paymos.io';
    public const ALLOWED_API_HOST = 'api.paymos.io';
    public const CANONICAL_API_BASE_URL = 'https://api.paymos.io';

    private const MAX_URL_LENGTH = 2048;

    /**
     * Validate and return a trusted hosted checkout URL pinned strictly to
     * `https://checkout.paymos.io` (HTTPS-only, exact host, no userinfo/port/CRLF/backslash).
     */
    public static function validateCheckoutUrl(?string $url): string
    {
        if ($url === null || $url === '') {
            throw new CheckoutUrlException('Paymos checkout URL is missing.');
        }

        if (
            strlen($url) > self::MAX_URL_LENGTH
            || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1
            || preg_match('/%0[0ad]/i', $url) === 1
        ) {
            throw new CheckoutUrlException('Paymos checkout URL contains forbidden characters.');
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new CheckoutUrlException('Paymos checkout URL is not a valid URL.');
        }

        $authority = self::extractRawAuthority($url);
        if ($authority === null || strtolower($authority) !== self::ALLOWED_CHECKOUT_HOST) {
            throw new CheckoutUrlException('Paymos checkout URL authority must be strictly checkout.paymos.io without userinfo or port.');
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new CheckoutUrlException('Paymos checkout URL could not be parsed.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');

        if ($scheme !== 'https') {
            throw new CheckoutUrlException('Paymos checkout URL must use HTTPS.');
        }

        if ($host !== self::ALLOWED_CHECKOUT_HOST) {
            throw new CheckoutUrlException('Paymos checkout URL host must be strictly checkout.paymos.io.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new CheckoutUrlException('Paymos checkout URL must not contain userinfo.');
        }

        if (isset($parts['port'])) {
            throw new CheckoutUrlException('Paymos checkout URL must not specify an explicit port.');
        }

        if ($path === '' || $path === '/' || !str_starts_with($path, '/') || str_starts_with($path, '//')) {
            throw new CheckoutUrlException('Paymos checkout URL must contain a valid checkout path.');
        }

        $decodedPath = rawurldecode($path);
        if (
            str_contains($path, '..')
            || str_contains($decodedPath, '..')
            || str_starts_with($decodedPath, '//')
            || preg_match('/[\x00-\x1F\x7F\\\\]/', $decodedPath) === 1
        ) {
            throw new CheckoutUrlException('Paymos checkout URL path contains forbidden traversal or control characters.');
        }

        return $url;
    }

    public static function isValidCheckoutUrl(?string $url): bool
    {
        try {
            self::validateCheckoutUrl($url);

            return true;
        } catch (CheckoutUrlException) {
            return false;
        }
    }

    /**
     * Extract and strictly validate the canonical `payment_url` from a Paymos invoice payload.
     * Never reads legacy `checkout_url`.
     *
     * @param array<string, mixed> $invoice
     */
    public static function extractFromInvoice(array $invoice): string
    {
        $url = $invoice['payment_url'] ?? null;
        if (!is_string($url)) {
            throw new CheckoutUrlException('Paymos invoice payload is missing payment_url.');
        }

        return self::validateCheckoutUrl($url);
    }

    /**
     * Validate and normalize the canonical Paymos Merchant API base URL (`https://api.paymos.io`).
     * Single API origin serves both Sandbox (`pk_test_*`) and Production (`pk_live_*`).
     */
    public static function validateApiBaseUrl(?string $url): string
    {
        if ($url === null || trim($url) === '') {
            return self::CANONICAL_API_BASE_URL;
        }

        $raw = $url;
        if (
            strlen($raw) > self::MAX_URL_LENGTH
            || preg_match('/[\x00-\x20\x7F\\\\]/', $raw) === 1
            || preg_match('/%0[0ad]/i', $raw) === 1
            || filter_var($raw, FILTER_VALIDATE_URL) === false
        ) {
            throw new CheckoutUrlException('Paymos API base URL is invalid.');
        }

        $authority = self::extractRawAuthority($raw);
        if ($authority === null || strtolower($authority) !== self::ALLOWED_API_HOST) {
            throw new CheckoutUrlException('Paymos API base URL must be strictly https://api.paymos.io.');
        }

        $parts = parse_url($raw);
        if (!is_array($parts)) {
            throw new CheckoutUrlException('Paymos API base URL could not be parsed.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');

        if (
            $scheme !== 'https'
            || $host !== self::ALLOWED_API_HOST
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || ($path !== '' && $path !== '/')
        ) {
            throw new CheckoutUrlException('Paymos API base URL must be strictly https://api.paymos.io.');
        }

        return self::CANONICAL_API_BASE_URL;
    }

    public static function isValidApiBaseUrl(?string $url): bool
    {
        try {
            self::validateApiBaseUrl($url);

            return true;
        } catch (CheckoutUrlException) {
            return false;
        }
    }

    /**
     * Extract the exact raw authority segment between `https://` and the first `/`, `?`, or `#`
     * so empty-port colons (`https://host:/`), userinfo, or port smuggling cannot slip past `parse_url()`.
     */
    private static function extractRawAuthority(string $url): ?string
    {
        if (preg_match('/\Ahttps:\/\/([^\/?#]+)(?:[\/?#]|\z)/i', $url, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }
}
