<?php

declare(strict_types=1);

namespace Paymos\Yii2\Tests;

use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use Paymos\Yii2\Exception\RefundException;
use Paymos\Yii2\PaymosComponent;
use Paymos\Yii2\RefundService;
use PHPUnit\Framework\TestCase;

final class RefundServiceTest extends TestCase
{
    public function testDeterministicIdempotencyKeysAndRetryAttemptIncrement(): void
    {
        $k0a = RefundService::buildIdempotencyKey('ORD-1001', 'inv_abc123', 0);
        $k0b = RefundService::buildIdempotencyKey('ORD-1001', 'inv_abc123', 0);
        $k1 = RefundService::buildIdempotencyKey('ORD-1001', 'inv_abc123', 1);
        $kOtherInvoice = RefundService::buildIdempotencyKey('ORD-1001', 'inv_xyz789', 0);

        $this->assertSame($k0a, $k0b, 'Timeout retries MUST produce the exact same idempotency key');
        $this->assertNotSame($k0a, $k1, 'Retry after confirmed failed/cancelled MUST increment suffix');
        $this->assertNotSame($k0a, $kOtherInvoice);
        $this->assertTrue(strlen($k0a) <= 200);
        $this->assertTrue(str_ends_with($k1, '_r1'));
    }

    public function testInitiateFullRefundPendingStatusNeverMarksCompletedPrematurely(): void
    {
        $transport = new MockTransport([
            new HttpResponse(201, json_encode([
                'withdrawal_id' => 'wdr_pending_1',
                'invoice_id' => 'inv_100',
                'project_id' => 'prj_shop_1',
                'type' => 'refund',
                'mode' => 'full',
                'is_test' => true,
                'external_order_id' => RefundService::buildIdempotencyKey('ORD-100', 'inv_100', 0),
                'status' => 'created',
                'amount' => '49.90',
                'currency' => 'USDT',
                'network' => 'TRC20',
                'first_sender' => 'TSenderWallet111111111111111111111',
                'created_at' => 1700000000,
            ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']),
            new HttpResponse(200, json_encode([
                'withdrawal_id' => 'wdr_done_1',
                'invoice_id' => 'inv_101',
                'project_id' => 'prj_shop_1',
                'type' => 'refund',
                'mode' => 'full',
                'is_test' => true,
                'external_order_id' => RefundService::buildIdempotencyKey('ORD-101', 'inv_101', 0),
                'status' => 'completed',
                'amount' => '10.00',
                'currency' => 'USDC',
                'network' => 'ERC20',
                'first_sender' => '0x1111111111111111111111111111111111111111',
                'created_at' => 1700000000,
            ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']),
        ]);

        $component = new PaymosComponent([
            'apiKey' => 'pk_test_shop',
            'apiSecret' => 'sk_test_shop',
            'projectId' => 'prj_shop_1',
            'httpTransport' => $transport,
            'clock' => static fn (): int => 1700000000,
        ]);

        $service = $component->createRefundService();

        // Async pending refund -> isPending() true, isCompleted() false!
        $pending = $service->initiateFullRefund('inv_100', 'ORD-100');
        $this->assertSame('wdr_pending_1', $pending->withdrawalId);
        $this->assertTrue($pending->isPending());
        $this->assertFalse($pending->isCompleted());
        $this->assertFalse($pending->isFailed());

        $sentBody = json_decode($transport->requests()[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('inv_100', $sentBody['invoice_id']);
        $this->assertSame('full', $sentBody['mode']);
        $this->assertSame(RefundService::buildIdempotencyKey('ORD-100', 'inv_100', 0), $sentBody['external_order_id']);
        $this->assertArrayNotHasKey('amount', $sentBody, 'Refund amount is server-calculated');

        // Completed refund -> isCompleted() true
        $completed = $service->initiateFullRefund('inv_101', 'ORD-101');
        $this->assertTrue($completed->isCompleted());
        $this->assertFalse($completed->isPending());
    }

    public function testVerifyRefundEnforcesProjectAndEnvironmentIsolation(): void
    {
        $refundData = [
            'withdrawal_id' => 'wdr_ver_1',
            'invoice_id' => 'inv_ver_1',
            'project_id' => 'prj_shop_1',
            'type' => 'refund',
            'mode' => 'full',
            'external_order_id' => 'yii2_refund_1',
            'status' => 'completed',
            'is_test' => true,
            'amount' => '15.00',
            'currency' => 'USDT',
            'network' => 'ERC20',
            'first_sender' => '0x2222222222222222222222222222222222222222',
            'destination_address' => '0x2222222222222222222222222222222222222222',
        ];
        $invoiceData = [
            'invoice_id' => 'inv_ver_1',
            'project_id' => 'prj_shop_1',
            'is_test' => true,
            'status' => 'paid',
        ];

        $headers = ['Content-Type' => 'application/json'];
        $transport = new MockTransport([
            new HttpResponse(200, json_encode($refundData, JSON_THROW_ON_ERROR), $headers),
            new HttpResponse(200, json_encode($invoiceData, JSON_THROW_ON_ERROR), $headers),
            // Second call: live component receives sandbox refund -> MUST reject
            new HttpResponse(200, json_encode($refundData, JSON_THROW_ON_ERROR), $headers),
            new HttpResponse(200, json_encode($invoiceData, JSON_THROW_ON_ERROR), $headers),
        ]);

        $sandbox = new PaymosComponent([
            'apiKey' => 'pk_test_shop',
            'apiSecret' => 'sk_test_shop',
            'projectId' => 'prj_shop_1',
            'httpTransport' => $transport,
            'clock' => static fn (): int => 1700000000,
        ]);

        $verified = $sandbox->createRefundService()->verifyRefund('wdr_ver_1', 'inv_ver_1');
        $this->assertSame('wdr_ver_1', $verified->withdrawalId());
        $this->assertSame('completed', $verified->status());

        $live = new PaymosComponent([
            'apiKey' => 'pk_live_shop',
            'apiSecret' => 'sk_live_shop',
            'projectId' => 'prj_shop_1',
            'httpTransport' => $transport,
            'clock' => static fn (): int => 1700000000,
        ]);

        $this->expectException(RefundException::class);
        $live->createRefundService()->verifyRefund('wdr_ver_1', 'inv_ver_1');
    }

    public function testL3InitiateFullRefundRejectsMismatchedInvoiceModeOrEnvironment(): void
    {
        $headers = ['Content-Type' => 'application/json'];
        $base = [
            'withdrawal_id' => 'wdr_bad_1',
            'invoice_id' => 'inv_100',
            'project_id' => 'prj_shop_1',
            'mode' => 'full',
            'is_test' => true,
            'status' => 'created',
        ];

        $badResponses = [
            array_merge($base, ['invoice_id' => 'inv_OTHER']),
            array_merge($base, ['mode' => 'overpayment']),
            array_merge($base, ['is_test' => false]),
            array_merge($base, ['project_id' => 'prj_OTHER']),
        ];

        foreach ($badResponses as $idx => $resp) {
            $component = new PaymosComponent([
                'apiKey' => 'pk_test_shop',
                'apiSecret' => 'sk_test_shop',
                'projectId' => 'prj_shop_1',
                'httpTransport' => new MockTransport([
                    new HttpResponse(201, json_encode($resp, JSON_THROW_ON_ERROR), $headers),
                ]),
            ]);

            $threw = false;
            try {
                $component->createRefundService()->initiateFullRefund('inv_100', 'ORD-100');
            } catch (RefundException) {
                $threw = true;
            }
            $this->assertTrue($threw, "Expected RefundException for mismatched response #{$idx}");
        }
    }
}
