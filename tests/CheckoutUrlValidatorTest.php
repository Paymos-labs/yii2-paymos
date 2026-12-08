<?php

declare(strict_types=1);

namespace Paymos\Yii2\Tests;

use Paymos\Yii2\CheckoutUrlValidator;
use Paymos\Yii2\Exception\CheckoutUrlException;
use PHPUnit\Framework\TestCase;

final class CheckoutUrlValidatorTest extends TestCase
{
    public function testValidCheckoutUrlAccepted(): void
    {
        $url = 'https://checkout.paymos.io/i/inv_74BPZFhr9qy9Uz2fbRkdJX';
        $this->assertSame($url, CheckoutUrlValidator::validateCheckoutUrl($url));
        $this->assertTrue(CheckoutUrlValidator::isValidCheckoutUrl($url));
        $this->assertSame($url, CheckoutUrlValidator::extractFromInvoice(['payment_url' => $url]));
    }

    public function testOpenRedirectSsrfAndInjectionAttacksRejected(): void
    {
        $malicious = [
            '',
            'http://checkout.paymos.io/i/inv_1',
            'javascript:alert(1)',
            'https://evil.example/i/inv_1',
            'https://checkout.paymos.io.evil.example/i/inv_1',
            'https://evil-checkout.paymos.io/i/inv_1',
            'https://api.paymos.io/i/inv_1',
            'https://checkout.paymos.io@evil.example/i/inv_1',
            'https://user:pass@checkout.paymos.io/i/inv_1',
            'https://checkout.paymos.io:8443/i/inv_1',
            'https://checkout.paymos.io:443/i/inv_1',
            'https://checkout.paymos.io:/i/inv_1',
            'https://checkout.paymos.io\\@evil.example/i/inv_1',
            "https://checkout.paymos.io/i/inv_1\r\nLocation: https://evil.example",
            'https://checkout.paymos.io/i/inv_1%0d%0aSet-Cookie:a=b',
            'https://checkout.paymos.io/i/inv_1%00',
            'https://checkout.paymos.io/i/../admin',
            'https://checkout.paymos.io/i/%2e%2e/admin',
            'https://checkout.paymos.io//evil.example/i/inv_1',
            'https://checkout.paymos.io/%2f/evil.example',
            'https://checkout.paymos.io/',
            'https://checkout.paymos.io',
            'https://127.0.0.1/i/inv_1',
            'http://169.254.169.254/latest/meta-data/',
        ];

        foreach ($malicious as $badUrl) {
            $this->assertFalse(
                CheckoutUrlValidator::isValidCheckoutUrl($badUrl),
                'Must reject malicious checkout URL: ' . $badUrl
            );
        }
    }

    public function testRetiredCheckoutUrlFieldIsNeverAccepted(): void
    {
        $this->expectException(CheckoutUrlException::class);
        CheckoutUrlValidator::extractFromInvoice([
            'checkout_url' => 'https://checkout.paymos.io/i/inv_legacy',
        ]);
    }

    public function testApiBaseUrlStrictOriginPinning(): void
    {
        $this->assertSame('https://api.paymos.io', CheckoutUrlValidator::validateApiBaseUrl('https://api.paymos.io'));
        $this->assertSame('https://api.paymos.io', CheckoutUrlValidator::validateApiBaseUrl('https://api.paymos.io/'));
        $this->assertSame('https://api.paymos.io', CheckoutUrlValidator::validateApiBaseUrl(''));

        $this->assertFalse(CheckoutUrlValidator::isValidApiBaseUrl('http://api.paymos.io'));
        $this->assertFalse(CheckoutUrlValidator::isValidApiBaseUrl('https://sandbox-api.paymos.io'));
        $this->assertFalse(CheckoutUrlValidator::isValidApiBaseUrl('https://api.sandbox.paymos.io'));
        $this->assertFalse(CheckoutUrlValidator::isValidApiBaseUrl('https://evil.example'));
        $this->assertFalse(CheckoutUrlValidator::isValidApiBaseUrl('https://api.paymos.io:8443'));
        $this->assertFalse(CheckoutUrlValidator::isValidApiBaseUrl('https://api.paymos.io:/'));
        $this->assertFalse(CheckoutUrlValidator::isValidApiBaseUrl('https://api.paymos.io%00'));
        $this->assertFalse(CheckoutUrlValidator::isValidApiBaseUrl('https://api.paymos.io@evil.example'));
        $this->assertFalse(CheckoutUrlValidator::isValidApiBaseUrl('https://api.paymos.io/v1'));
        $this->assertFalse(CheckoutUrlValidator::isValidApiBaseUrl('https://api.paymos.io?x=1'));
        $this->assertFalse(CheckoutUrlValidator::isValidApiBaseUrl('http://169.254.169.254'));
    }
}
