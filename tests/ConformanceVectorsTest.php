<?php

declare(strict_types=1);

namespace Paymos\Yii2\Tests;

use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use Paymos\Http\RequestSigner;
use Paymos\Webhook\WebhookVerifier;
use Paymos\Yii2\PaymosComponent;
use Paymos\Yii2\WebhookSignatureVerifier;
use PHPUnit\Framework\TestCase;

/**
 * Pins ALL 4 canonical test vectors from `plugins/sdk-conformance/contract.json`
 * (post_signing, post_empty_body_signing, get_query_signing, webhook) plus TON vectors.
 */
final class ConformanceVectorsTest extends TestCase
{
    public function testCanonicalPostSigningVector(): void
    {
        $body = '{"amount":"10.00"}';
        $auth = RequestSigner::authorizationHeader(
            'pk_test_key',
            'sk_test_secret',
            '1700000000',
            'POST',
            '/v1/invoices',
            '',
            $body
        );
        $this->assertSame('HMAC-SHA256 pk_test_key:AS+pbf8GlSGee9Oh5XhpasBpXB488AGEoqjDMx+dwak=', $auth);

        // Verify live PaymosComponent::getClient() emits exact canonical headers over transport
        $transport = new MockTransport([
            new HttpResponse(201, '{"invoice_id":"inv_vec_1"}', ['Content-Type' => 'application/json']),
        ]);
        $component = new PaymosComponent([
            'apiKey' => 'pk_test_key',
            'apiSecret' => 'sk_test_secret',
            'projectId' => 'prj_vec_1',
            'httpTransport' => $transport,
            'clock' => static fn (): int => 1700000000,
        ]);

        $component->getClient()->invoices()->create(['amount' => '10.00']);
        $requests = $transport->requests();
        $this->assertCount(1, $requests);
        $this->assertSame('1700000000', $requests[0]['headers']['X-Request-Timestamp']);
        $this->assertSame(
            'HMAC-SHA256 pk_test_key:AS+pbf8GlSGee9Oh5XhpasBpXB488AGEoqjDMx+dwak=',
            $requests[0]['headers']['Authorization']
        );
    }

    public function testCanonicalPostEmptyBodySigningVector(): void
    {
        $auth = RequestSigner::authorizationHeader(
            'pk_test_key',
            'sk_test_secret',
            '1700000000',
            'POST',
            '/v1/invoices/inv_74BPZFhr9qy9Uz2fbRkdJX/cancel',
            '',
            ''
        );

        $this->assertSame(
            'HMAC-SHA256 pk_test_key:3vOr/bIyVDPQWapX33E1H5tdzAseP+orHIX0q/HNuR8=',
            $auth
        );
    }

    public function testCanonicalGetQuerySigningVector(): void
    {
        $auth = RequestSigner::authorizationHeader(
            'pk_test_key',
            'sk_test_secret',
            '1700000000',
            'GET',
            '/v1/invoices',
            '?limit=50&project_id=prj%2Fa&status=paid&status=paid_over',
            ''
        );

        $this->assertSame(
            'HMAC-SHA256 pk_test_key:O8M5GGSzzJAgj5w1jDViIWS4njJvohvnZi7+twuG+e0=',
            $auth
        );
    }

    public function testCanonicalWebhookVector(): void
    {
        $rawBody = '{"event_id":"evt_123","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_123"}}';
        $header = 't=1700000000,v1=ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff,v1=8f62822925c2d12af1b822edcc1e9392ce064c20d003cbbc11f131485348005b';

        // Extension verifier
        $verifier = new WebhookSignatureVerifier('whsec_test_secret', null, 300);
        $this->assertTrue($verifier->verify($rawBody, $header, 1700000000));

        $event = $verifier->verifyAndDecode($rawBody, $header, 1700000000);
        $this->assertSame('evt_123', $event->eventId);
        $this->assertSame('invoice.paid', $event->eventType);
        $this->assertSame(1, $event->version);
        $this->assertSame(1700000000, $event->occurredAt);
        $this->assertSame('inv_123', $event->invoiceId());

        // Cross-check parity with paymos/php-sdk WebhookVerifier
        $sdkDecoded = (new WebhookVerifier('whsec_test_secret', 300))->decodeVerifiedPayload($header, $rawBody, 1700000000);
        $this->assertSame('evt_123', $sdkDecoded['event_id']);
        $this->assertSame('inv_123', $sdkDecoded['data']['invoice_id']);
    }

    public function testCanonicalTonWebhookVectorsRawAndFriendly(): void
    {
        $verifier = new WebhookSignatureVerifier('whsec_sdk_fixture', null, 300);

        $rawInvoiceBody = '{"event_id":"evt_invoice_raw","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_1","status":"paid","is_test":false,"payment":{"network":"TON","currency":"USDT","address":"0:ca6e321c7cce9ecedf0a8ca2492ec8592494aa5fb5ce0387dff96ef6af982a3e","contract_address":"0:b113a994b5024a16719f69139328eb759596c38a25f59028b146fecdc3621dfe","expected":"10.50"}}}';
        $rawInvoiceHeader = 't=1700000000,v1=a4fa25190387f446a419bb30ab7e77845a420ca711044b55c4e2cc9cb0face4c';
        $ev1 = $verifier->verifyAndDecode($rawInvoiceBody, $rawInvoiceHeader, 1700000000);
        $this->assertSame('evt_invoice_raw', $ev1->eventId);
        $this->assertSame('TON', $ev1->data['payment']['network']);

        $friendlyRefundBody = '{"event_id":"evt_refund_friendly","event_type":"withdrawal.completed","version":1,"occurred_at":1700000000,"data":{"withdrawal_id":"wdr_2","invoice_id":"inv_1","mode":"overpayment","external_order_id":"refund-order-1","status":"completed","is_final":true,"is_test":false,"amount":"10.50","currency":"USDT","network":"TON","destination_address":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA","first_sender":"UQDKbjIcfM6ezt8KjKJJLshZJJSqX7XOA4ff-W72r5gqPuwA","created_at":1700000000,"completed_at":1700000000,"type":"refund","project_id":"prj_1"}}';
        $friendlyRefundHeader = 't=1700000000,v1=12091805f2b1ef4272463081317ebe8397d0f435f7cc614b28f621dd76af3a1b';
        $ev2 = $verifier->verifyAndDecode($friendlyRefundBody, $friendlyRefundHeader, 1700000000);
        $this->assertSame('evt_refund_friendly', $ev2->eventId);
        $this->assertTrue($ev2->isRefundWithdrawal());
        $this->assertSame('wdr_2', $ev2->withdrawalId());
    }
}
