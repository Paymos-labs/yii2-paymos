<?php

declare(strict_types=1);

namespace Paymos\Yii2\Tests;

use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use Paymos\Yii2\Dto\OrderSnapshot;
use Paymos\Yii2\Exception\CheckoutUrlException;
use Paymos\Yii2\PaymosComponent;
use PHPUnit\Framework\TestCase;
use yii\base\InvalidConfigException;

final class PaymosComponentTest extends TestCase
{
    public function testTestModeDerivedStrictlyFromKeyPrefix(): void
    {
        $sandbox = new PaymosComponent([
            'apiKey' => 'pk_test_abc123',
            'apiSecret' => 'sk_test_xyz789',
            'projectId' => 'prj_demo_1',
            'webhookSecret' => 'whsec_test_1',
        ]);
        $this->assertTrue($sandbox->isTestMode());
        $this->assertSame('sandbox', $sandbox->getEnvironment());

        $live = new PaymosComponent([
            'apiKey' => 'pk_live_abc123',
            'apiSecret' => 'sk_live_xyz789',
            'projectId' => 'prj_demo_1',
            'webhookSecret' => 'whsec_live_1',
            'previousWebhookSecret' => 'whsec_live_prev',
        ]);
        $this->assertFalse($live->isTestMode());
        $this->assertSame('live', $live->getEnvironment());
    }

    public function testInvalidConfigurationsRejectedOnInit(): void
    {
        $invalidConfigs = [
            // Payout key rejected
            ['apiKey' => 'rk_live_abc', 'apiSecret' => 'sk_live_abc', 'projectId' => 'prj_1'],
            // Wrong key prefix
            ['apiKey' => 'invalid_key', 'apiSecret' => 'sk_live_abc', 'projectId' => 'prj_1'],
            // Sandbox key with live secret
            ['apiKey' => 'pk_test_abc', 'apiSecret' => 'sk_live_abc', 'projectId' => 'prj_1'],
            // Live key with sandbox secret
            ['apiKey' => 'pk_live_abc', 'apiSecret' => 'sk_test_abc', 'projectId' => 'prj_1'],
            // Invalid project prefix
            ['apiKey' => 'pk_test_abc', 'apiSecret' => 'sk_test_abc', 'projectId' => 'proj_1'],
            // Invalid webhook secret prefix
            ['apiKey' => 'pk_test_abc', 'apiSecret' => 'sk_test_abc', 'projectId' => 'prj_1', 'webhookSecret' => 'bad_secret'],
            // Invalid previous webhook secret prefix
            ['apiKey' => 'pk_test_abc', 'apiSecret' => 'sk_test_abc', 'projectId' => 'prj_1', 'webhookSecret' => 'whsec_1', 'previousWebhookSecret' => 'bad_prev'],
            // Untrusted API base URL
            ['apiKey' => 'pk_test_abc', 'apiSecret' => 'sk_test_abc', 'projectId' => 'prj_1', 'apiBaseUrl' => 'https://evil.example'],
            // Negative tolerance
            ['apiKey' => 'pk_test_abc', 'apiSecret' => 'sk_test_abc', 'projectId' => 'prj_1', 'webhookToleranceSeconds' => -1],
            // Unsupported default network
            ['apiKey' => 'pk_test_abc', 'apiSecret' => 'sk_test_abc', 'projectId' => 'prj_1', 'defaultNetwork' => 'BITCOIN'],
        ];

        foreach ($invalidConfigs as $idx => $cfg) {
            $threw = false;
            try {
                new PaymosComponent($cfg);
            } catch (InvalidConfigException) {
                $threw = true;
            }
            $this->assertTrue($threw, "Expected InvalidConfigException for invalid config #{$idx}");
        }
    }

    public function testCreateInvoiceOmitsNetworkForFiatAndPinsCheckoutUrl(): void
    {
        $transport = new MockTransport([
            new HttpResponse(201, json_encode([
                'invoice_id' => 'inv_100',
                'project_id' => 'prj_shop_1',
                'status' => 'awaiting_client',
                'is_test' => true,
                'payment_url' => 'https://checkout.paymos.io/i/inv_100',
            ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']),
        ]);

        $component = new PaymosComponent([
            'apiKey' => 'pk_test_shop',
            'apiSecret' => 'sk_test_shop',
            'projectId' => 'prj_shop_1',
            'defaultNetwork' => 'TRC20',
            'httpTransport' => $transport,
            'clock' => static fn (): int => 1700000000,
        ]);

        $result = $component->createInvoice(
            externalOrderId: 'ORD-100',
            amount: '49.9',
            currency: 'USD',
            products: [
                ['title' => 'Pro Plan', 'description' => 'Monthly license', 'quantity' => 1, 'unit_amount' => '49.90'],
            ],
            customerFeePercent: 100
        );

        $this->assertSame('inv_100', $result->invoiceId);
        $this->assertSame('https://checkout.paymos.io/i/inv_100', $result->paymentUrl);
        $this->assertSame('49.90', $result->amount);
        $this->assertSame('USD', $result->currency);
        $this->assertTrue($result->isTest);

        $sentBody = json_decode($transport->requests()[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('prj_shop_1', $sentBody['project_id']);
        $this->assertSame('49.90', $sentBody['amount']);
        $this->assertSame('USD', $sentBody['currency']);
        $this->assertSame(100, $sentBody['customer_fee_percent']);
        $this->assertArrayNotHasKey('network', $sentBody, 'Fiat invoices MUST omit network');
        $this->assertCount(1, $sentBody['products']);
    }

    public function testCreateInvoiceIncludesCompatibleCryptoNetworkAndRejectsUntrustedPaymentUrl(): void
    {
        $transport = new MockTransport([
            new HttpResponse(201, json_encode([
                'invoice_id' => 'inv_xaut_1',
                'status' => 'awaiting_client',
                'is_test' => true,
                'payment_url' => 'https://checkout.paymos.io/i/inv_xaut_1',
            ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']),
            new HttpResponse(201, json_encode([
                'invoice_id' => 'inv_evil_1',
                'status' => 'awaiting_client',
                'is_test' => true,
                'payment_url' => 'https://evil.example/i/inv_evil_1',
            ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']),
        ]);

        $component = new PaymosComponent([
            'apiKey' => 'pk_test_shop',
            'apiSecret' => 'sk_test_shop',
            'projectId' => 'prj_shop_1',
            'httpTransport' => $transport,
        ]);

        $xaut = $component->createInvoice('ORD-XAUT', '0.00425', 'XAUT', 'ERC20');
        $this->assertSame('0.004250', $xaut->amount);
        $sentBody = json_decode($transport->requests()[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('ERC20', $sentBody['network']);
        $this->assertSame('0.004250', $sentBody['amount']);

        $this->expectException(CheckoutUrlException::class);
        $component->createInvoice('ORD-EVIL', '10.00', 'USDT', 'TRC20');
    }

    public function testVerifyInvoiceForOrderLiveReverseVerification(): void
    {
        $headers = ['Content-Type' => 'application/json'];
        $transport = new MockTransport([
            new HttpResponse(200, json_encode([
                'invoice_id' => 'inv_ok',
                'project_id' => 'prj_shop_1',
                'status' => 'paid',
                'is_test' => false,
                'order' => ['external_id' => 'ORD-55', 'amount' => '12.345', 'currency' => 'KWD'],
            ], JSON_THROW_ON_ERROR), $headers),
            new HttpResponse(200, json_encode([
                'invoice_id' => 'inv_ok',
                'project_id' => 'prj_shop_1',
                'status' => 'paid',
                'is_test' => true, // Sandbox invoice in live component!
                'order' => ['external_id' => 'ORD-55', 'amount' => '12.345', 'currency' => 'KWD'],
            ], JSON_THROW_ON_ERROR), $headers),
        ]);

        $live = new PaymosComponent([
            'apiKey' => 'pk_live_shop',
            'apiSecret' => 'sk_live_shop',
            'projectId' => 'prj_shop_1',
            'httpTransport' => $transport,
        ]);

        $order = new OrderSnapshot('ORD-55', '12.345', 'KWD', 'inv_ok');

        $ok = $live->verifyInvoiceForOrder('inv_ok', $order);
        $this->assertTrue($ok['verified']);
        $this->assertSame('paid', $ok['status']);

        $spoofed = $live->verifyInvoiceForOrder('inv_ok', $order);
        $this->assertFalse($spoofed['verified']);
        $this->assertSame('environment_mismatch', $spoofed['reason']);
    }

    public function testClosePriorInvoiceCancelsOpenAndFailsClosedOnConfirming(): void
    {
        $headers = ['Content-Type' => 'application/json'];
        $transport = new MockTransport([
            new HttpResponse(200, json_encode(['invoice_id' => 'inv_old_1', 'status' => 'cancelled'], JSON_THROW_ON_ERROR), $headers),
            new HttpResponse(409, json_encode([
                'type' => 'about:blank',
                'title' => 'Conflict',
                'status' => 409,
                'detail' => 'Invoice cannot be cancelled.',
                'code' => 'invoice_cannot_be_cancelled',
            ], JSON_THROW_ON_ERROR), $headers),
            new HttpResponse(200, json_encode(['invoice_id' => 'inv_old_2', 'status' => 'confirming'], JSON_THROW_ON_ERROR), $headers),
        ]);

        $component = new PaymosComponent([
            'apiKey' => 'pk_test_shop',
            'apiSecret' => 'sk_test_shop',
            'projectId' => 'prj_shop_1',
            'httpTransport' => $transport,
        ]);

        $closed = $component->closePriorInvoice('inv_old_1', '', 'superseded_by_new_checkout');
        $this->assertTrue($closed->isClosed());

        $blocked = $component->closePriorInvoice('inv_old_2', '', 'superseded_by_new_checkout');
        $this->assertFalse($blocked->isClosed());
    }

    public function testCreateInvoiceOmitsIncompatibleCryptoNetworkAndRejectsUnknownNetwork(): void
    {
        $transport = new MockTransport([
            new HttpResponse(201, json_encode([
                'invoice_id' => 'inv_usdc_1',
                'status' => 'awaiting_client',
                'is_test' => true,
                'payment_url' => 'https://checkout.paymos.io/i/inv_usdc_1',
            ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']),
        ]);

        $component = new PaymosComponent([
            'apiKey' => 'pk_test_shop',
            'apiSecret' => 'sk_test_shop',
            'projectId' => 'prj_shop_1',
            'defaultNetwork' => 'TRC20',
            'httpTransport' => $transport,
        ]);

        // USDC is not supported on TRC20 -> network omitted cleanly
        $component->createInvoice('ORD-USDC-1', '10.00', 'USDC');
        $sentBody = json_decode($transport->requests()[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('network', $sentBody);

        // Unknown network code -> throws InvalidArgumentException
        $this->expectException(\InvalidArgumentException::class);
        $component->createInvoice('ORD-BAD-NET', '10.00', 'USDT', 'NOT_A_NETWORK');
    }

    public function testH4DebugInfoRedactsAllSecretsEvenAfterClientInit(): void
    {
        $sandbox = new PaymosComponent([
            'apiKey' => 'pk_test_secretkeyvalue',
            'apiSecret' => 'sk_test_supersecretvalue',
            'projectId' => 'prj_debug_1',
            'webhookSecret' => 'whsec_primary_secret_123',
            'previousWebhookSecret' => 'whsec_previous_secret_456',
        ]);
        // Force Client creation so internal ClientConfig exists too
        $sandbox->getClient();

        $live = new PaymosComponent([
            'apiKey' => 'pk_live_prodkeyvalue',
            'apiSecret' => 'sk_live_prodsecretvalue',
            'projectId' => 'prj_debug_2',
            'webhookSecret' => 'whsec_live_secret_789',
        ]);
        $live->getClient();

        foreach ([$sandbox, $live] as $comp) {
            $printed = print_r($comp, true);
            ob_start();
            var_dump($comp);
            $dumped = (string) ob_get_clean();

            foreach ([$printed, $dumped] as $out) {
                $this->assertFalse(str_contains($out, 'sk_test_'), 'Debug dump must never leak sk_test_');
                $this->assertFalse(str_contains($out, 'sk_live_'), 'Debug dump must never leak sk_live_');
                $this->assertFalse(str_contains($out, 'whsec_'), 'Debug dump must never leak whsec_');
                $this->assertStringContainsString('[REDACTED]', $out);
            }
        }
    }

    public function testM5MalformedProductsFallbackCleanlyToAmountOnlyWithoutTypeError(): void
    {
        $headers = ['Content-Type' => 'application/json'];
        $transport = new MockTransport([
            new HttpResponse(201, json_encode([
                'invoice_id' => 'inv_m5_1',
                'status' => 'awaiting_client',
                'is_test' => true,
                'payment_url' => 'https://checkout.paymos.io/i/inv_m5_1',
            ], JSON_THROW_ON_ERROR), $headers),
            new HttpResponse(201, json_encode([
                'invoice_id' => 'inv_m5_2',
                'status' => 'awaiting_client',
                'is_test' => true,
                'payment_url' => 'https://checkout.paymos.io/i/inv_m5_2',
            ], JSON_THROW_ON_ERROR), $headers),
            new HttpResponse(201, json_encode([
                'invoice_id' => 'inv_m5_3',
                'status' => 'awaiting_client',
                'is_test' => true,
                'payment_url' => 'https://checkout.paymos.io/i/inv_m5_3',
            ], JSON_THROW_ON_ERROR), $headers),
        ]);

        $component = new PaymosComponent([
            'apiKey' => 'pk_test_shop',
            'apiSecret' => 'sk_test_shop',
            'projectId' => 'prj_shop_1',
            'httpTransport' => $transport,
        ]);

        // Non-array element, array unit_amount, non-string description — none should throw TypeError
        $component->createInvoice('ORD-M5-1', '10.00', 'USD', null, null, ['not-an-array']);
        $component->createInvoice('ORD-M5-2', '10.00', 'USD', null, null, [['title' => 'Item', 'quantity' => 1, 'unit_amount' => ['bad']]]);
        $component->createInvoice('ORD-M5-3', '10.00', 'USD', null, null, [['title' => 123, 'description' => ['bad'], 'quantity' => 1, 'unit_amount' => '10.00']]);

        foreach ($transport->requests() as $req) {
            $body = json_decode($req['body'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertArrayNotHasKey('products', $body);
        }
    }

    public function testNewL1ExternalOrderIdEnforces128Utf16CodeUnitLimit(): void
    {
        $transport = new MockTransport([
            new HttpResponse(201, json_encode([
                'invoice_id' => 'inv_len_128',
                'status' => 'awaiting_client',
                'is_test' => true,
                'payment_url' => 'https://checkout.paymos.io/i/inv_len_128',
            ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']),
        ]);

        $component = new PaymosComponent([
            'apiKey' => 'pk_test_shop',
            'apiSecret' => 'sk_test_shop',
            'projectId' => 'prj_shop_1',
            'httpTransport' => $transport,
        ]);

        // 128 chars succeeds
        $ok = $component->createInvoice(str_repeat('a', 128), '10.00', 'USD');
        $this->assertSame('inv_len_128', $ok->invoiceId);

        // 129 chars rejected
        $this->expectException(\InvalidArgumentException::class);
        $component->createInvoice(str_repeat('a', 129), '10.00', 'USD');
    }
}
