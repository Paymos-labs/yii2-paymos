<?php

declare(strict_types=1);

namespace Paymos\Yii2\Tests;

use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use Paymos\Yii2\Dto\OrderSnapshot;
use Paymos\Yii2\PaymosComponent;
use Paymos\Yii2\Storage\ArrayEventStore;
use Paymos\Yii2\Storage\ArrayLock;
use Paymos\Yii2\Tests\Doubles\InMemoryOrderAdapter;
use Paymos\Yii2\WebhookHandler;
use Paymos\Yii2\WebhookSignatureVerifier;
use PHPUnit\Framework\TestCase;

final class WebhookHandlerTest extends TestCase
{
    private const NOW = 1700000000;
    private const SECRET = 'whsec_handler_secret';

    private function makeComponent(MockTransport $transport, bool $live = false): PaymosComponent
    {
        return new PaymosComponent([
            'apiKey' => $live ? 'pk_live_shop' : 'pk_test_shop',
            'apiSecret' => $live ? 'sk_live_shop' : 'sk_test_shop',
            'projectId' => 'prj_shop_1',
            'webhookSecret' => self::SECRET,
            'httpTransport' => $transport,
            'clock' => static fn (): int => self::NOW,
        ]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function jsonResponse(int $status, array $body): HttpResponse
    {
        return new HttpResponse($status, json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), [
            'Content-Type' => 'application/json',
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{raw: string, sig: string}
     */
    private function sign(array $payload, string $secret = self::SECRET, int $ts = self::NOW): array
    {
        $raw = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return [
            'raw' => $raw,
            'sig' => WebhookSignatureVerifier::computeSignatureHeader($raw, $ts, $secret),
        ];
    }

    public function testInvoicePaidAndOverpaidLifecycleWithReverseVerification(): void
    {
        foreach ([
            ['invoice.paid', 'paid', false, 'paid'],
            ['invoice.paid_over', 'paid_over', true, 'paid_over'],
            ['invoice.overpaid', 'paid_over', true, 'paid_over'],
        ] as [$eventType, $apiStatus, $expectedOverpaid, $expectedOutcome]) {
            $liveInvoice = [
                'invoice_id' => 'inv_100',
                'project_id' => 'prj_shop_1',
                'status' => $apiStatus,
                'is_test' => true,
                'order' => ['external_id' => 'ORD-100', 'amount' => '49.90', 'currency' => 'USD'],
            ];
            $transport = new MockTransport([$this->jsonResponse(200, $liveInvoice)]);
            $adapter = new InMemoryOrderAdapter();
            $adapter->register(new OrderSnapshot('ORD-100', '49.90', 'USD', 'inv_100'));
            $store = new ArrayEventStore(null, static fn (): int => self::NOW);

            $handler = new WebhookHandler($this->makeComponent($transport), $adapter, $store);
            $signed = $this->sign([
                'event_id' => 'evt_' . $eventType,
                'event_type' => $eventType,
                'version' => 1,
                'occurred_at' => self::NOW,
                'data' => $liveInvoice,
            ]);

            $res = $handler->handle($signed['raw'], $signed['sig'], self::NOW);
            $this->assertSame(200, $res->httpStatus);
            $this->assertSame($expectedOutcome, $res->outcome);
            $this->assertTrue($res->accepted);
            $this->assertCount(1, $adapter->calls);
            $this->assertSame('paid', $adapter->calls[0]['action']);
            $this->assertSame($expectedOverpaid, $adapter->calls[0]['extra']['isOverpaid']);
            $this->assertTrue($store->isCommitted('evt_' . $eventType));
        }
    }

    public function testUnderpaidExpiredCancelledAndPaidLateHandling(): void
    {
        foreach ([
            ['invoice.underpaid', 'underpaid', 'underpaid'],
            ['invoice.expired', 'expired', 'expired'],
            ['invoice.cancelled', 'cancelled', 'cancelled'],
        ] as [$eventType, $apiStatus, $expectedAction]) {
            $liveInvoice = [
                'invoice_id' => 'inv_term',
                'project_id' => 'prj_shop_1',
                'status' => $apiStatus,
                'is_test' => true,
                'order' => ['external_id' => 'ORD-TERM', 'amount' => '15.00', 'currency' => 'USD'],
            ];
            $transport = new MockTransport([$this->jsonResponse(200, $liveInvoice)]);
            $adapter = new InMemoryOrderAdapter();
            $adapter->register(new OrderSnapshot('ORD-TERM', '15.00', 'USD', 'inv_term'));
            $store = new ArrayEventStore(null, static fn (): int => self::NOW);

            $handler = new WebhookHandler($this->makeComponent($transport), $adapter, $store);
            $signed = $this->sign([
                'event_id' => 'evt_' . $apiStatus,
                'event_type' => $eventType,
                'version' => 1,
                'occurred_at' => self::NOW,
                'data' => $liveInvoice,
            ]);

            $res = $handler->handle($signed['raw'], $signed['sig'], self::NOW);
            $this->assertSame(200, $res->httpStatus);
            $this->assertSame($expectedAction, $res->outcome);
            $this->assertSame($expectedAction, $adapter->calls[0]['action']);
        }

        // invoice.paid_late flags manual review without marking paid
        $lateInvoice = [
            'invoice_id' => 'inv_late',
            'project_id' => 'prj_shop_1',
            'status' => 'expired',
            'is_test' => true,
            'paid_late_at' => self::NOW + 60,
            'order' => ['external_id' => 'ORD-LATE', 'amount' => '20.00', 'currency' => 'USD'],
        ];
        $transport = new MockTransport([$this->jsonResponse(200, $lateInvoice)]);
        $adapter = new InMemoryOrderAdapter();
        $adapter->register(new OrderSnapshot('ORD-LATE', '20.00', 'USD', 'inv_late', false, true));
        $store = new ArrayEventStore(null, static fn (): int => self::NOW);
        $handler = new WebhookHandler($this->makeComponent($transport), $adapter, $store);

        $signed = $this->sign([
            'event_id' => 'evt_late_1',
            'event_type' => 'invoice.paid_late',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $lateInvoice,
        ]);
        $res = $handler->handle($signed['raw'], $signed['sig'], self::NOW);
        $this->assertSame(200, $res->httpStatus);
        $this->assertSame('paid_late_noted', $res->outcome);
        $this->assertSame('manual_review', $adapter->calls[0]['action']);
        $this->assertSame('paid_late', $adapter->calls[0]['extra']['reason']);
    }

    public function testReverseVerificationRejectsProjectEnvironmentAndStatusSpoofing(): void
    {
        // 1. Cross-project spoofing
        $foreignProject = [
            'invoice_id' => 'inv_proj',
            'project_id' => 'prj_OTHER_MERCHANT',
            'status' => 'paid',
            'is_test' => false,
            'order' => ['external_id' => 'ORD-1', 'amount' => '100.00', 'currency' => 'USD'],
        ];
        $store1 = new ArrayEventStore(null, static fn (): int => self::NOW);
        $adapter1 = new InMemoryOrderAdapter();
        $adapter1->register(new OrderSnapshot('ORD-1', '100.00', 'USD', 'inv_proj'));
        $handler1 = new WebhookHandler($this->makeComponent(new MockTransport([$this->jsonResponse(200, $foreignProject)]), true), $adapter1, $store1);
        $signed1 = $this->sign([
            'event_id' => 'evt_proj_spoof',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $foreignProject,
        ]);
        $res1 = $handler1->handle($signed1['raw'], $signed1['sig'], self::NOW);
        $this->assertSame(409, $res1->httpStatus);
        $this->assertSame('project_mismatch', $res1->error);
        $this->assertCount(0, $adapter1->calls);
        $this->assertFalse($store1->isCommitted('evt_proj_spoof'));

        // 2. Sandbox-to-live spoofing (is_test: true delivered to live pk_live_* component)
        $sandboxData = [
            'invoice_id' => 'inv_env',
            'project_id' => 'prj_shop_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'ORD-2', 'amount' => '100.00', 'currency' => 'USD'],
        ];
        $store2 = new ArrayEventStore(null, static fn (): int => self::NOW);
        $adapter2 = new InMemoryOrderAdapter();
        $adapter2->register(new OrderSnapshot('ORD-2', '100.00', 'USD', 'inv_env'));
        $handler2 = new WebhookHandler($this->makeComponent(new MockTransport([$this->jsonResponse(200, $sandboxData)]), true), $adapter2, $store2);
        $signed2 = $this->sign([
            'event_id' => 'evt_env_spoof',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $sandboxData,
        ]);
        $res2 = $handler2->handle($signed2['raw'], $signed2['sig'], self::NOW);
        $this->assertSame(409, $res2->httpStatus);
        $this->assertSame('environment_mismatch', $res2->error);
        $this->assertCount(0, $adapter2->calls);
        $this->assertFalse($store2->isCommitted('evt_env_spoof'));

        // 3. Status spoofing (webhook claims paid, live API says awaiting_payment)
        $webhookClaim = [
            'invoice_id' => 'inv_spoof',
            'project_id' => 'prj_shop_1',
            'status' => 'paid',
            'is_test' => false,
            'order' => ['external_id' => 'ORD-3', 'amount' => '100.00', 'currency' => 'USD'],
        ];
        $livePending = array_merge($webhookClaim, ['status' => 'awaiting_payment']);
        $store3 = new ArrayEventStore(null, static fn (): int => self::NOW);
        $adapter3 = new InMemoryOrderAdapter();
        $adapter3->register(new OrderSnapshot('ORD-3', '100.00', 'USD', 'inv_spoof'));
        $handler3 = new WebhookHandler($this->makeComponent(new MockTransport([$this->jsonResponse(200, $livePending)]), true), $adapter3, $store3);
        $signed3 = $this->sign([
            'event_id' => 'evt_status_spoof',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $webhookClaim,
        ]);
        $res3 = $handler3->handle($signed3['raw'], $signed3['sig'], self::NOW);
        $this->assertSame(409, $res3->httpStatus);
        $this->assertSame('status_mismatch', $res3->error);
        $this->assertCount(0, $adapter3->calls);
        $this->assertFalse($store3->isCommitted('evt_status_spoof'));
    }

    public function testAmountTamperingAndCartMutationFlagsManualReviewNeverMarksPaid(): void
    {
        $cheapInvoice = [
            'invoice_id' => 'inv_cart',
            'project_id' => 'prj_shop_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'ORD-CART', 'amount' => '10.00', 'currency' => 'USD'],
        ];
        $transport = new MockTransport([$this->jsonResponse(200, $cheapInvoice)]);
        $adapter = new InMemoryOrderAdapter();
        // Buyer mutated cart to $100.00 after opening $10.00 invoice
        $adapter->register(new OrderSnapshot('ORD-CART', '100.00', 'USD', 'inv_cart'));
        $store = new ArrayEventStore(null, static fn (): int => self::NOW);

        $handler = new WebhookHandler($this->makeComponent($transport), $adapter, $store);
        $signed = $this->sign([
            'event_id' => 'evt_cart_mut',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $cheapInvoice,
        ]);

        $res = $handler->handle($signed['raw'], $signed['sig'], self::NOW);
        $this->assertSame(200, $res->httpStatus);
        $this->assertSame('manual_review', $res->outcome);
        $this->assertCount(1, $adapter->calls);
        $this->assertSame('manual_review', $adapter->calls[0]['action']);
        $this->assertFalse($adapter->ordersByExternalId['ORD-CART']->isPaid);
    }

    public function testCommitAwareDeduplicationIsRetryableOnFailureAndDeduplicatedAfterSuccess(): void
    {
        $liveInvoice = [
            'invoice_id' => 'inv_retry',
            'project_id' => 'prj_shop_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'ORD-RETRY', 'amount' => '25.00', 'currency' => 'USD'],
        ];
        $transport = new MockTransport([
            $this->jsonResponse(200, $liveInvoice),
            $this->jsonResponse(200, $liveInvoice),
        ]);
        $adapter = new InMemoryOrderAdapter();
        $adapter->register(new OrderSnapshot('ORD-RETRY', '25.00', 'USD', 'inv_retry'));
        $adapter->throwOnNextMarkPaid = new \RuntimeException('Transient DB deadlock');
        $store = new ArrayEventStore(null, static fn (): int => self::NOW);

        $handler = new WebhookHandler($this->makeComponent($transport), $adapter, $store);
        $signed = $this->sign([
            'event_id' => 'evt_retry_1',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $liveInvoice,
        ]);

        // Attempt 1: handler throws -> HTTP 500, event_id NOT committed, lock released!
        $res1 = $handler->handle($signed['raw'], $signed['sig'], self::NOW);
        $this->assertSame(500, $res1->httpStatus);
        $this->assertSame('handler_error', $res1->outcome);
        $this->assertFalse($store->isCommitted('evt_retry_1'));

        // Attempt 2: Paymos retries SAME event_id -> succeeds and commits!
        $res2 = $handler->handle($signed['raw'], $signed['sig'], self::NOW);
        $this->assertSame(200, $res2->httpStatus);
        $this->assertSame('paid', $res2->outcome);
        $this->assertTrue($store->isCommitted('evt_retry_1'));
        $this->assertCount(1, $adapter->calls);
        $this->assertCount(2, $transport->requests());

        // Attempt 3: duplicate redelivery -> HTTP 200 duplicate:true with ZERO extra API calls!
        $res3 = $handler->handle($signed['raw'], $signed['sig'], self::NOW);
        $this->assertSame(200, $res3->httpStatus);
        $this->assertTrue($res3->duplicate);
        $this->assertSame('duplicate', $res3->outcome);
        $this->assertCount(1, $adapter->calls);
        $this->assertCount(2, $transport->requests());
    }

    public function testInFlightEventLockAndOrderLockContentionReturn409WithoutCommit(): void
    {
        $eventLock = new ArrayLock();
        $store = new ArrayEventStore($eventLock, static fn (): int => self::NOW);
        $orderLock = new ArrayLock();
        $adapter = new InMemoryOrderAdapter();
        $adapter->register(new OrderSnapshot('ORD-LOCK', '10.00', 'USD', 'inv_lock'));

        $handler = new WebhookHandler($this->makeComponent(new MockTransport([])), $adapter, $store, $orderLock);
        $payload = [
            'event_id' => 'evt_lock_1',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => [
                'invoice_id' => 'inv_lock',
                'project_id' => 'prj_shop_1',
                'status' => 'paid',
                'is_test' => true,
                'order' => ['external_id' => 'ORD-LOCK', 'amount' => '10.00', 'currency' => 'USD'],
            ],
        ];
        $signed = $this->sign($payload);

        // Case 1: event_id lock already held -> 409 in_progress
        $eventLock->acquire(ArrayEventStore::lockKey('evt_lock_1'));
        $res1 = $handler->handle($signed['raw'], $signed['sig'], self::NOW);
        $this->assertSame(409, $res1->httpStatus);
        $this->assertSame('in_progress', $res1->outcome);
        $this->assertFalse($store->isCommitted('evt_lock_1'));
        $eventLock->release(ArrayEventStore::lockKey('evt_lock_1'));

        // Case 2: per-order lock already held -> 409 order_locked and event_id lock released
        $orderLock->acquire('paymos_order_ORD-LOCK');
        $res2 = $handler->handle($signed['raw'], $signed['sig'], self::NOW);
        $this->assertSame(409, $res2->httpStatus);
        $this->assertSame('order_locked', $res2->outcome);
        $this->assertFalse($store->isCommitted('evt_lock_1'));
        $this->assertFalse($eventLock->isHeld(ArrayEventStore::lockKey('evt_lock_1')));
    }

    public function testAsyncRefundWebhookLifecycleCompletedFailedAndOverpaymentIgnored(): void
    {
        $liveInvoice = [
            'invoice_id' => 'inv_ref_1',
            'project_id' => 'prj_shop_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'ORD-REF-1', 'amount' => '50.00', 'currency' => 'USDT'],
        ];
        $liveRefundCompleted = [
            'withdrawal_id' => 'wdr_ref_1',
            'invoice_id' => 'inv_ref_1',
            'project_id' => 'prj_shop_1',
            'type' => 'refund',
            'mode' => 'full',
            'external_order_id' => 'yii2_refund_ORD-REF-1_abc',
            'status' => 'completed',
            'is_test' => true,
            'amount' => '50.00',
            'currency' => 'USDT',
            'network' => 'TRC20',
            'first_sender' => 'TBuyerWalletAddress111111111111111',
            'destination_address' => 'TBuyerWalletAddress111111111111111',
            'created_at' => self::NOW,
        ];

        $transport = new MockTransport([
            $this->jsonResponse(200, $liveRefundCompleted),
            $this->jsonResponse(200, $liveInvoice),
        ]);
        $adapter = new InMemoryOrderAdapter();
        $adapter->register(new OrderSnapshot('ORD-REF-1', '50.00', 'USDT', 'inv_ref_1', true, false, false, 'wdr_ref_1'));
        $store = new ArrayEventStore(null, static fn (): int => self::NOW);

        $handler = new WebhookHandler($this->makeComponent($transport), $adapter, $store);
        $signedCompleted = $this->sign([
            'event_id' => 'evt_ref_done',
            'event_type' => 'withdrawal.completed',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $liveRefundCompleted,
        ]);

        $res = $handler->handle($signedCompleted['raw'], $signedCompleted['sig'], self::NOW);
        $this->assertSame(200, $res->httpStatus);
        $this->assertSame('refund_completed', $res->outcome);
        $this->assertCount(1, $adapter->calls);
        $this->assertSame('refund_completed', $adapter->calls[0]['action']);
        $this->assertTrue($adapter->ordersByExternalId['ORD-REF-1']->isRefunded);

        // Refund failure path
        $liveInvoice2 = array_merge($liveInvoice, [
            'order' => ['external_id' => 'ORD-REF-2', 'amount' => '50.00', 'currency' => 'USDT'],
        ]);
        $liveRefundFailed = array_merge($liveRefundCompleted, ['withdrawal_id' => 'wdr_ref_2', 'status' => 'failed']);
        $transport2 = new MockTransport([
            $this->jsonResponse(200, $liveRefundFailed),
            $this->jsonResponse(200, $liveInvoice2),
        ]);
        $adapter2 = new InMemoryOrderAdapter();
        $adapter2->register(new OrderSnapshot('ORD-REF-2', '50.00', 'USDT', 'inv_ref_1', true, false, false, 'wdr_ref_2'));
        $store2 = new ArrayEventStore(null, static fn (): int => self::NOW);
        $handler2 = new WebhookHandler($this->makeComponent($transport2), $adapter2, $store2);
        $signedFailed = $this->sign([
            'event_id' => 'evt_ref_fail',
            'event_type' => 'withdrawal.failed',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $liveRefundFailed,
        ]);

        $res2 = $handler2->handle($signedFailed['raw'], $signedFailed['sig'], self::NOW);
        $this->assertSame(200, $res2->httpStatus);
        $this->assertSame('refund_failed', $res2->outcome);
        $this->assertSame('refund_failed', $adapter2->calls[0]['action']);
        $this->assertSame('failed', $adapter2->calls[0]['extra']['reason']);

        // Overpayment refund does not refund order
        $liveInvoice3 = array_merge($liveInvoice, [
            'order' => ['external_id' => 'ORD-REF-3', 'amount' => '50.00', 'currency' => 'USDT'],
        ]);
        $liveOverpayRefund = array_merge($liveRefundCompleted, ['withdrawal_id' => 'wdr_over_1', 'mode' => 'overpayment']);
        $transport3 = new MockTransport([
            $this->jsonResponse(200, $liveOverpayRefund),
            $this->jsonResponse(200, $liveInvoice3),
        ]);
        $adapter3 = new InMemoryOrderAdapter();
        $adapter3->register(new OrderSnapshot('ORD-REF-3', '50.00', 'USDT', 'inv_ref_1', true));
        $store3 = new ArrayEventStore(null, static fn (): int => self::NOW);
        $handler3 = new WebhookHandler($this->makeComponent($transport3), $adapter3, $store3);
        $signedOver = $this->sign([
            'event_id' => 'evt_ref_over',
            'event_type' => 'withdrawal.completed',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $liveOverpayRefund,
        ]);

        $res3 = $handler3->handle($signedOver['raw'], $signedOver['sig'], self::NOW);
        $this->assertSame(200, $res3->httpStatus);
        $this->assertSame('ignored_overpayment_refund', $res3->outcome);
        $this->assertCount(0, $adapter3->calls);
    }

    public function testPayloadSizeLimitAndMissingSignatureRejected(): void
    {
        $handler = new WebhookHandler(
            $this->makeComponent(new MockTransport([])),
            new InMemoryOrderAdapter(),
            new ArrayEventStore()
        );

        $oversized = str_repeat('x', WebhookHandler::MAX_BODY_BYTES + 1);
        $resLarge = $handler->handle($oversized, 't=1700000000,v1=' . str_repeat('a', 64), self::NOW);
        $this->assertSame(413, $resLarge->httpStatus);

        $resMissingSig = $handler->handle('{}', '', self::NOW);
        $this->assertSame(401, $resMissingSig->httpStatus);
    }

    public function testUpstreamErrorsUnconfiguredSecretStaleRegressionAndRefundRewind(): void
    {
        // 1. Unconfigured webhook secret -> HTTP 500 fail-closed
        $unconfigured = new PaymosComponent([
            'apiKey' => 'pk_test_shop',
            'apiSecret' => 'sk_test_shop',
            'projectId' => 'prj_shop_1',
        ]);
        $handlerNoSecret = new WebhookHandler($unconfigured, new InMemoryOrderAdapter(), new ArrayEventStore());
        $resNoSecret = $handlerNoSecret->handle('{}', 't=1700000000,v1=' . str_repeat('a', 64), self::NOW);
        $this->assertSame(500, $resNoSecret->httpStatus);
        $this->assertSame('webhook_secret_not_configured', $resNoSecret->outcome);

        // 2. Upstream 503 during reverse-verify -> HTTP 503, event_id NOT committed (retryable)
        $invoiceData = [
            'invoice_id' => 'inv_503',
            'project_id' => 'prj_shop_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'ORD-503', 'amount' => '30.00', 'currency' => 'USD'],
        ];
        $transport503 = new MockTransport([
            $this->jsonResponse(503, ['type' => 'about:blank', 'title' => 'Unavailable', 'status' => 503, 'detail' => 'Try later']),
        ]);
        $adapter503 = new InMemoryOrderAdapter();
        $adapter503->register(new OrderSnapshot('ORD-503', '30.00', 'USD', 'inv_503'));
        $store503 = new ArrayEventStore(null, static fn (): int => self::NOW);
        $handler503 = new WebhookHandler($this->makeComponent($transport503), $adapter503, $store503);
        $signed503 = $this->sign([
            'event_id' => 'evt_503',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $invoiceData,
        ]);
        $res503 = $handler503->handle($signed503['raw'], $signed503['sig'], self::NOW);
        $this->assertSame(503, $res503->httpStatus);
        $this->assertFalse($store503->isCommitted('evt_503'));

        // 3. Stale invoice.expired after order already paid -> 200 already_paid, never regresses
        $adapterPaid = new InMemoryOrderAdapter();
        $adapterPaid->register(new OrderSnapshot('ORD-PAID', '30.00', 'USD', 'inv_paid', true));
        $storePaid = new ArrayEventStore(null, static fn (): int => self::NOW);
        $handlerPaid = new WebhookHandler($this->makeComponent(new MockTransport([])), $adapterPaid, $storePaid);
        $signedStale = $this->sign([
            'event_id' => 'evt_stale_exp',
            'event_type' => 'invoice.expired',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => [
                'invoice_id' => 'inv_paid',
                'project_id' => 'prj_shop_1',
                'status' => 'expired',
                'is_test' => true,
                'order' => ['external_id' => 'ORD-PAID', 'amount' => '30.00', 'currency' => 'USD'],
            ],
        ]);
        $resStale = $handlerPaid->handle($signedStale['raw'], $signedStale['sig'], self::NOW);
        $this->assertSame(200, $resStale->httpStatus);
        $this->assertSame('already_paid', $resStale->outcome);
        $this->assertCount(0, $adapterPaid->calls);

        // 4. H1: withdrawal.completion_rewound with in-flight live status ('signed') MUST flag manual review
        // (NEVER call markRefundFailed prematurely), whereas terminal 'failed' calls markRefundFailed
        $rewoundRefund = [
            'withdrawal_id' => 'wdr_rw_1',
            'invoice_id' => 'inv_rw_1',
            'project_id' => 'prj_shop_1',
            'type' => 'refund',
            'mode' => 'full',
            'external_order_id' => 'yii2_refund_rw',
            'status' => 'signed',
            'is_test' => true,
            'amount' => '50.00',
            'currency' => 'USDT',
            'network' => 'TRC20',
            'first_sender' => 'TBuyerWallet1111111111111111111111',
            'destination_address' => 'TBuyerWallet1111111111111111111111',
        ];
        $rewoundInvoice = [
            'invoice_id' => 'inv_rw_1',
            'project_id' => 'prj_shop_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'ORD-RW', 'amount' => '50.00', 'currency' => 'USDT'],
        ];
        $transportRw = new MockTransport([
            $this->jsonResponse(200, $rewoundRefund),
            $this->jsonResponse(200, $rewoundInvoice),
        ]);
        $adapterRw = new InMemoryOrderAdapter();
        $adapterRw->register(new OrderSnapshot('ORD-RW', '50.00', 'USDT', 'inv_rw_1', true, false, true, 'wdr_rw_1'));
        $storeRw = new ArrayEventStore(null, static fn (): int => self::NOW);
        $handlerRw = new WebhookHandler($this->makeComponent($transportRw), $adapterRw, $storeRw);
        $signedRw = $this->sign([
            'event_id' => 'evt_rw_inflight',
            'event_type' => 'withdrawal.completion_rewound',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $rewoundRefund,
        ]);
        $resRw = $handlerRw->handle($signedRw['raw'], $signedRw['sig'], self::NOW);
        $this->assertSame(200, $resRw->httpStatus);
        $this->assertSame('refund_rewound_review', $resRw->outcome);
        $this->assertSame('manual_review', $adapterRw->calls[0]['action']);
        $this->assertSame('refund_completion_rewound', $adapterRw->calls[0]['extra']['reason']);

        // Rewound refund whose live status subsequently reached 'failed' -> markRefundFailed
        $rewoundFailed = array_merge($rewoundRefund, ['status' => 'failed']);
        $transportRwFail = new MockTransport([
            $this->jsonResponse(200, $rewoundFailed),
            $this->jsonResponse(200, $rewoundInvoice),
        ]);
        $adapterRwFail = new InMemoryOrderAdapter();
        $adapterRwFail->register(new OrderSnapshot('ORD-RW', '50.00', 'USDT', 'inv_rw_1', true, false, true, 'wdr_rw_1'));
        $handlerRwFail = new WebhookHandler($this->makeComponent($transportRwFail), $adapterRwFail, new ArrayEventStore(null, static fn (): int => self::NOW));
        $signedRwFail = $this->sign([
            'event_id' => 'evt_rw_failed',
            'event_type' => 'withdrawal.completion_rewound',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $rewoundRefund,
        ]);
        $resRwFail = $handlerRwFail->handle($signedRwFail['raw'], $signedRwFail['sig'], self::NOW);
        $this->assertSame(200, $resRwFail->httpStatus);
        $this->assertSame('refund_failed', $resRwFail->outcome);
        $this->assertSame('refund_failed', $adapterRwFail->calls[0]['action']);
        $this->assertSame('failed', $adapterRwFail->calls[0]['extra']['reason']);
    }

    public function testC3AmountMismatchOnForeignProjectWrongEnvOrNonPaymentActionNeverFlagsManualReview(): void
    {
        // Case 1: Foreign project_id + mismatched webhook vs API amount -> 409 (NOT manual_review, NOT committed)
        $webhookForeign = [
            'invoice_id' => 'inv_c3_1',
            'project_id' => 'prj_FOREIGN',
            'status' => 'paid',
            'is_test' => false,
            'order' => ['external_id' => 'ORD-C3-1', 'amount' => '100.00', 'currency' => 'USD'],
        ];
        $apiForeign = array_merge($webhookForeign, [
            'order' => ['external_id' => 'ORD-C3-1', 'amount' => '10.00', 'currency' => 'USD'],
        ]);
        $adapter1 = new InMemoryOrderAdapter();
        $adapter1->register(new OrderSnapshot('ORD-C3-1', '100.00', 'USD', 'inv_c3_1'));
        $store1 = new ArrayEventStore(null, static fn (): int => self::NOW);
        $handler1 = new WebhookHandler($this->makeComponent(new MockTransport([$this->jsonResponse(200, $apiForeign)]), true), $adapter1, $store1);
        $signed1 = $this->sign([
            'event_id' => 'evt_c3_foreign_proj',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $webhookForeign,
        ]);
        $res1 = $handler1->handle($signed1['raw'], $signed1['sig'], self::NOW);
        $this->assertSame(409, $res1->httpStatus);
        $this->assertSame('verification_failed', $res1->outcome);
        $this->assertCount(0, $adapter1->calls);
        $this->assertFalse($store1->isCommitted('evt_c3_foreign_proj'));

        // Case 2: Sandbox invoice into live component + mismatched amount -> 409 (NOT manual_review)
        $webhookSandbox = [
            'invoice_id' => 'inv_c3_2',
            'project_id' => 'prj_shop_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'ORD-C3-2', 'amount' => '100.00', 'currency' => 'USD'],
        ];
        $apiSandbox = array_merge($webhookSandbox, [
            'order' => ['external_id' => 'ORD-C3-2', 'amount' => '10.00', 'currency' => 'USD'],
        ]);
        $adapter2 = new InMemoryOrderAdapter();
        $adapter2->register(new OrderSnapshot('ORD-C3-2', '100.00', 'USD', 'inv_c3_2'));
        $store2 = new ArrayEventStore(null, static fn (): int => self::NOW);
        $handler2 = new WebhookHandler($this->makeComponent(new MockTransport([$this->jsonResponse(200, $apiSandbox)]), true), $adapter2, $store2);
        $signed2 = $this->sign([
            'event_id' => 'evt_c3_sandbox_env',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $webhookSandbox,
        ]);
        $res2 = $handler2->handle($signed2['raw'], $signed2['sig'], self::NOW);
        $this->assertSame(409, $res2->httpStatus);
        $this->assertCount(0, $adapter2->calls);
        $this->assertFalse($store2->isCommitted('evt_c3_sandbox_env'));

        // Case 3: Non-payment event (invoice.expired) with mismatched amount -> 409 (NOT manual_review)
        $webhookExpired = [
            'invoice_id' => 'inv_c3_3',
            'project_id' => 'prj_shop_1',
            'status' => 'expired',
            'is_test' => true,
            'order' => ['external_id' => 'ORD-C3-3', 'amount' => '100.00', 'currency' => 'USD'],
        ];
        $apiExpired = array_merge($webhookExpired, [
            'order' => ['external_id' => 'ORD-C3-3', 'amount' => '10.00', 'currency' => 'USD'],
        ]);
        $adapter3 = new InMemoryOrderAdapter();
        $adapter3->register(new OrderSnapshot('ORD-C3-3', '100.00', 'USD', 'inv_c3_3'));
        $store3 = new ArrayEventStore(null, static fn (): int => self::NOW);
        $handler3 = new WebhookHandler($this->makeComponent(new MockTransport([$this->jsonResponse(200, $apiExpired)])), $adapter3, $store3);
        $signed3 = $this->sign([
            'event_id' => 'evt_c3_expired_mismatch',
            'event_type' => 'invoice.expired',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $webhookExpired,
        ]);
        $res3 = $handler3->handle($signed3['raw'], $signed3['sig'], self::NOW);
        $this->assertSame(409, $res3->httpStatus);
        $this->assertCount(0, $adapter3->calls);
        $this->assertFalse($store3->isCommitted('evt_c3_expired_mismatch'));
    }

    public function testH3StorageExceptionReturns500WithoutReleasingUnclaimedAndOrderLockReleaseFailureStillReleasesEvent(): void
    {
        // Case 1: EventStore::remember() throws -> structured HTTP 500 and release() NOT called
        $releaseCalls = 0;
        $throwingStore = new class ($releaseCalls) implements \Paymos\Yii2\Contracts\EventStoreInterface {
            public function __construct(private int &$releaseCalls)
            {
            }

            public function remember($eventId, $ttlSeconds): bool
            {
                throw new \RuntimeException('Redis down');
            }

            public function isCommitted($eventId): bool
            {
                return false;
            }

            public function commit(string $eventId, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): void
            {
            }

            public function release(string $eventId): void
            {
                $this->releaseCalls++;
            }
        };

        $handler1 = new WebhookHandler($this->makeComponent(new MockTransport([])), new InMemoryOrderAdapter(), $throwingStore);
        $signed1 = $this->sign([
            'event_id' => 'evt_h3_store_err',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => ['invoice_id' => 'inv_1'],
        ]);
        $res1 = $handler1->handle($signed1['raw'], $signed1['sig'], self::NOW);
        $this->assertSame(500, $res1->httpStatus);
        $this->assertSame('handler_error', $res1->outcome);
        $this->assertSame(0, $releaseCalls, 'Unclaimed event_id MUST NOT call eventStore->release()');

        // Case 2: orderLock->release() throws in finally -> eventStore->release() MUST still run!
        $eventLock = new ArrayLock();
        $store2 = new ArrayEventStore($eventLock, static fn (): int => self::NOW);
        $throwingReleaseOrderLock = new class implements \Paymos\Yii2\Contracts\LockInterface {
            public function acquire(string $name, int $timeoutSeconds = 0): bool
            {
                return true;
            }

            public function release(string $name): bool
            {
                throw new \RuntimeException('Mutex connection dropped during release');
            }
        };

        $liveInvoice = [
            'invoice_id' => 'inv_h3_2',
            'project_id' => 'prj_shop_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'ORD-H3-2', 'amount' => '10.00', 'currency' => 'USD'],
        ];
        $adapter2 = new InMemoryOrderAdapter();
        $adapter2->register(new OrderSnapshot('ORD-H3-2', '10.00', 'USD', 'inv_h3_2'));
        $handler2 = new WebhookHandler(
            $this->makeComponent(new MockTransport([$this->jsonResponse(200, $liveInvoice)])),
            $adapter2,
            $store2,
            $throwingReleaseOrderLock
        );
        $signed2 = $this->sign([
            'event_id' => 'evt_h3_release_iso',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $liveInvoice,
        ]);
        $res2 = $handler2->handle($signed2['raw'], $signed2['sig'], self::NOW);
        $this->assertSame(200, $res2->httpStatus);
        $this->assertFalse($eventLock->isHeld(ArrayEventStore::lockKey('evt_h3_release_iso')));
    }

    public function testM1PaidLateRequiresPositiveTimestampAndRefundCrossChecksEnvAndExternalOrder(): void
    {
        // 1. invoice.paid_late without paid_late_at -> 409 missing_paid_late_at
        $lateWithoutTs = [
            'invoice_id' => 'inv_late_no_ts',
            'project_id' => 'prj_shop_1',
            'status' => 'expired',
            'is_test' => true,
            'order' => ['external_id' => 'ORD-LATE-2', 'amount' => '20.00', 'currency' => 'USD'],
        ];
        $adapter1 = new InMemoryOrderAdapter();
        $adapter1->register(new OrderSnapshot('ORD-LATE-2', '20.00', 'USD', 'inv_late_no_ts', false, true));
        $store1 = new ArrayEventStore(null, static fn (): int => self::NOW);
        $handler1 = new WebhookHandler($this->makeComponent(new MockTransport([$this->jsonResponse(200, $lateWithoutTs)])), $adapter1, $store1);
        $signed1 = $this->sign([
            'event_id' => 'evt_late_no_ts',
            'event_type' => 'invoice.paid_late',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $lateWithoutTs,
        ]);
        $res1 = $handler1->handle($signed1['raw'], $signed1['sig'], self::NOW);
        $this->assertSame(409, $res1->httpStatus);
        $this->assertSame('missing_paid_late_at', $res1->error);
        $this->assertCount(0, $adapter1->calls);
        $this->assertFalse($store1->isCommitted('evt_late_no_ts'));

        // 2. Refund webhook with mismatched event is_test rejected immediately (zero API calls)
        $transport2 = new MockTransport([]);
        $handler2 = new WebhookHandler($this->makeComponent($transport2, true), new InMemoryOrderAdapter(), new ArrayEventStore(null, static fn (): int => self::NOW));
        $signed2 = $this->sign([
            'event_id' => 'evt_ref_env_bad',
            'event_type' => 'withdrawal.completed',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => [
                'withdrawal_id' => 'wdr_env_1',
                'invoice_id' => 'inv_env_1',
                'type' => 'refund',
                'status' => 'completed',
                'is_test' => true, // sandbox event into live component
            ],
        ]);
        $res2 = $handler2->handle($signed2['raw'], $signed2['sig'], self::NOW);
        $this->assertSame(409, $res2->httpStatus);
        $this->assertSame('environment_mismatch', $res2->error);
        $this->assertCount(0, $transport2->requests());

        // 3. Refund webhook where live invoice order.external_id mismatches local order -> 409 external_order_mismatch
        $refundLive = [
            'withdrawal_id' => 'wdr_ext_1',
            'invoice_id' => 'inv_ext_1',
            'project_id' => 'prj_shop_1',
            'type' => 'refund',
            'mode' => 'full',
            'external_order_id' => 'yii2_refund_ext',
            'status' => 'completed',
            'is_test' => true,
            'amount' => '10.00',
            'currency' => 'USDT',
            'network' => 'TRC20',
            'first_sender' => 'TBuyerWallet1111111111111111111111',
            'destination_address' => 'TBuyerWallet1111111111111111111111',
        ];
        $invoiceWrongOrder = [
            'invoice_id' => 'inv_ext_1',
            'project_id' => 'prj_shop_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'ORD-DIFFERENT', 'amount' => '10.00', 'currency' => 'USDT'],
        ];
        $adapter3 = new InMemoryOrderAdapter();
        $adapter3->register(new OrderSnapshot('ORD-LOCAL', '10.00', 'USDT', 'inv_ext_1', true, false, false, 'wdr_ext_1'));
        $handler3 = new WebhookHandler(
            $this->makeComponent(new MockTransport([$this->jsonResponse(200, $refundLive), $this->jsonResponse(200, $invoiceWrongOrder)])),
            $adapter3,
            new ArrayEventStore(null, static fn (): int => self::NOW)
        );
        $signed3 = $this->sign([
            'event_id' => 'evt_ref_ext_bad',
            'event_type' => 'withdrawal.completed',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $refundLive,
        ]);
        $res3 = $handler3->handle($signed3['raw'], $signed3['sig'], self::NOW);
        $this->assertSame(409, $res3->httpStatus);
        $this->assertSame('external_order_mismatch', $res3->error);
        $this->assertCount(0, $adapter3->calls);

        // 4. Refund webhook when local order has invoiceId === null and live invoice lacks order.external_id -> 409
        $invoiceMissingOrder = [
            'invoice_id' => 'inv_ext_1',
            'project_id' => 'prj_shop_1',
            'status' => 'paid',
            'is_test' => true,
        ];
        $adapter4 = new InMemoryOrderAdapter();
        $adapter4->register(new OrderSnapshot('ORD-LOCAL-4', '10.00', 'USDT', null, true, false, false, 'wdr_ext_1'));
        $handler4 = new WebhookHandler(
            $this->makeComponent(new MockTransport([$this->jsonResponse(200, $refundLive), $this->jsonResponse(200, $invoiceMissingOrder)])),
            $adapter4,
            new ArrayEventStore(null, static fn (): int => self::NOW)
        );
        $signed4 = $this->sign([
            'event_id' => 'evt_ref_ext_missing',
            'event_type' => 'withdrawal.completed',
            'version' => 1,
            'occurred_at' => self::NOW,
            'data' => $refundLive,
        ]);
        $res4 = $handler4->handle($signed4['raw'], $signed4['sig'], self::NOW);
        $this->assertSame(409, $res4->httpStatus);
        $this->assertSame('external_order_mismatch', $res4->error);
        $this->assertCount(0, $adapter4->calls);

        // NEW-L3: Non-string `data.type` in PaymentEvent::isRefundWithdrawal() never warns or throws
        $evArrayType = new \Paymos\Yii2\Dto\PaymentEvent(
            'evt_non_str_type',
            'withdrawal.completed',
            1,
            self::NOW,
            ['type' => ['unexpected'], 'withdrawal_id' => 'wdr_1'],
            [],
            self::NOW
        );
        $this->assertFalse($evArrayType->isRefundWithdrawal());
    }
}
