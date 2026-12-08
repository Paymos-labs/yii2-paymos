<?php

declare(strict_types=1);

namespace Paymos\Yii2\Tests;

use Paymos\Http\HttpResponse;
use Paymos\Http\MockTransport;
use Paymos\Yii2\Dto\OrderSnapshot;
use Paymos\Yii2\PaymosComponent;
use Paymos\Yii2\Storage\ArrayEventStore;
use Paymos\Yii2\Tests\Doubles\InMemoryOrderAdapter;
use Paymos\Yii2\Tests\Doubles\TestWebRequest;
use Paymos\Yii2\WebhookAction;
use Paymos\Yii2\WebhookSignatureVerifier;
use PHPUnit\Framework\TestCase;
use yii\web\Controller;
use yii\web\Response;

final class WebhookActionTest extends TestCase
{
    public function testWebhookActionProcessesSignedPostRawBodyAndRejectsGet(): void
    {
        $now = 1700000000;
        $secret = 'whsec_action_test';
        $liveInvoice = [
            'invoice_id' => 'inv_act_1',
            'project_id' => 'prj_act_1',
            'status' => 'paid',
            'is_test' => true,
            'order' => ['external_id' => 'ORD-ACT-1', 'amount' => '1500', 'currency' => 'JPY'],
        ];

        $transport = new MockTransport([
            new HttpResponse(200, json_encode($liveInvoice, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), [
                'Content-Type' => 'application/json',
            ]),
        ]);

        $component = new PaymosComponent([
            'apiKey' => 'pk_test_act',
            'apiSecret' => 'sk_test_act',
            'projectId' => 'prj_act_1',
            'webhookSecret' => $secret,
            'httpTransport' => $transport,
            'clock' => static fn (): int => $now,
        ]);

        $adapter = new InMemoryOrderAdapter();
        $adapter->register(new OrderSnapshot('ORD-ACT-1', '1500', 'JPY', 'inv_act_1'));
        $store = new ArrayEventStore(null, static fn (): int => $now);

        $controller = new Controller('paymos-webhook', null, [
            'request' => new TestWebRequest('', [], 'GET'),
            'response' => new Response(['charset' => 'UTF-8']),
        ]);
        $controller->enableCsrfValidation = false;

        // 1. GET request rejected with 405 Method Not Allowed (C1: explicit UTF-8 charset avoids Yii::$app->charset warning)
        $getResponse = new Response(['charset' => 'UTF-8']);
        $getAction = new WebhookAction('webhook', $controller, [
            'paymos' => $component,
            'orderAdapter' => $adapter,
            'eventStore' => $store,
            'request' => new TestWebRequest('', [], 'GET'),
            'response' => $getResponse,
        ]);
        $resGet = $getAction->run();
        $this->assertSame(405, $resGet->statusCode);
        $this->assertSame(Response::FORMAT_JSON, $resGet->format);
        $this->assertSame('POST', $resGet->getHeaders()->get('Allow'));

        // 2. Duplicate X-Webhook-Signature headers fail closed with 401 malformed_signature_header (M2)
        $rawBody = json_encode([
            'event_id' => 'evt_act_1',
            'event_type' => 'invoice.paid',
            'version' => 1,
            'occurred_at' => $now,
            'data' => $liveInvoice,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $sigHeader = WebhookSignatureVerifier::computeSignatureHeader($rawBody, $now, $secret);

        $dupHeaderResponse = new Response(['charset' => 'UTF-8']);
        $dupHeaderAction = new WebhookAction('webhook', $controller, [
            'paymos' => $component,
            'orderAdapter' => $adapter,
            'eventStore' => $store,
            'request' => new TestWebRequest($rawBody, ['X-Webhook-Signature' => [$sigHeader, $sigHeader]], 'POST'),
            'response' => $dupHeaderResponse,
        ]);
        $resDup = $dupHeaderAction->run();
        $this->assertSame(401, $resDup->statusCode);
        $this->assertSame('malformed_signature_header', $resDup->data['outcome']);
        $this->assertCount(0, $transport->requests());

        // 3. Signed POST request reads exact raw body and settles order
        $postResponse = new Response(['charset' => 'UTF-8']);
        $postAction = new WebhookAction('webhook', $controller, [
            'paymos' => $component,
            'orderAdapter' => $adapter,
            'eventStore' => $store,
            'request' => new TestWebRequest($rawBody, ['X-Webhook-Signature' => $sigHeader], 'POST'),
            'response' => $postResponse,
        ]);

        $resPost = $postAction->run();
        $this->assertSame(200, $resPost->statusCode);
        $this->assertSame(Response::FORMAT_JSON, $resPost->format);
        $this->assertTrue($resPost->data['received']);
        $this->assertSame('paid', $resPost->data['outcome']);
        $this->assertTrue($adapter->ordersByExternalId['ORD-ACT-1']->isPaid);
    }
}
