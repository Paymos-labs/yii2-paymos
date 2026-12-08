<?php

declare(strict_types=1);

namespace Paymos\Yii2;

use Paymos\Yii2\Contracts\EventStoreInterface;
use Paymos\Yii2\Contracts\LockInterface;
use Paymos\Yii2\Contracts\OrderAdapterInterface;
use Paymos\Yii2\Exception\WebhookVerificationException;
use Paymos\Yii2\Storage\YiiCacheEventStore;
use yii\base\Action;
use yii\base\InvalidConfigException;
use yii\di\Instance;
use yii\web\Request;
use yii\web\Response;

/**
 * Standalone Yii2 controller action for receiving signed Paymos webhooks.
 *
 * IMPORTANT — Requirements for mounting `WebhookAction`:
 *  1. Disable CSRF validation (`public $enableCsrfValidation = false;`) on the host controller
 *     because Paymos webhook POST requests are server-to-server and authenticated via
 *     `X-Webhook-Signature` (HMAC-SHA256 over the exact raw request body from `Request::getRawBody()`).
 *  2. When using the default `YiiCacheEventStore` (i.e. `$eventStore = null`), ensure BOTH the
 *     `'cache'` (`yii\caching\CacheInterface`) AND `'mutex'` (`yii\mutex\Mutex`, e.g. `FileMutex`,
 *     `MysqlMutex`, `PgsqlMutex`, or `RedisMutex`) components are configured in your Yii2 application.
 *     Alternatively, configure `'eventStore' => \Paymos\Yii2\Storage\YiiDbEventStore::class` for
 *     durable SQL-backed deduplication without requiring `'mutex'`.
 *
 * ```php
 * final class PaymosWebhookController extends \yii\web\Controller
 * {
 *     public $enableCsrfValidation = false;
 *
 *     public function actions(): array
 *     {
 *         return [
 *             'index' => [
 *                 'class' => \Paymos\Yii2\WebhookAction::class,
 *                 'paymos' => 'paymos',
 *                 'orderAdapter' => \app\services\PaymosOrderAdapter::class,
 *             ],
 *         ];
 *     }
 * }
 * ```
 */
class WebhookAction extends Action
{
    /** @var PaymosComponent|string|array<string, mixed> */
    public PaymosComponent|string|array $paymos = 'paymos';

    /** @var OrderAdapterInterface|string|array<string, mixed>|null */
    public OrderAdapterInterface|string|array|null $orderAdapter = null;

    /** @var EventStoreInterface|string|array<string, mixed>|null */
    public EventStoreInterface|string|array|null $eventStore = null;

    /** @var LockInterface|string|array<string, mixed>|null */
    public LockInterface|string|array|null $orderLock = null;

    public int $dedupTtlSeconds = EventStoreInterface::DEFAULT_TTL_SECONDS;
    public int $orderLockTimeoutSeconds = 0;

    public ?Request $request = null;
    public ?Response $response = null;

    /**
     * @throws InvalidConfigException
     */
    public function init(): void
    {
        parent::init();

        if ($this->orderAdapter === null) {
            throw new InvalidConfigException('WebhookAction::$orderAdapter must be configured.');
        }
    }

    /**
     * @throws InvalidConfigException
     */
    public function run(): Response
    {
        $request = $this->resolveRequest();
        $response = $this->resolveResponse();
        $response->format = Response::FORMAT_JSON;

        if (strtoupper($request->getMethod()) !== 'POST') {
            $response->getHeaders()->set('Allow', 'POST');
            $response->statusCode = 405;
            $response->data = [
                'received' => false,
                'outcome' => 'method_not_allowed',
                'error' => 'Only HTTP POST is accepted for Paymos webhooks.',
            ];

            return $response;
        }

        // Fail closed if duplicate X-Webhook-Signature headers are supplied.
        $rawHeaders = $request->getHeaders()->get(WebhookSignatureVerifier::SIGNATURE_HEADER, [], false);
        if (is_array($rawHeaders)) {
            if (count($rawHeaders) > 1) {
                $response->statusCode = 401;
                $response->data = [
                    'received' => false,
                    'outcome' => WebhookVerificationException::REASON_MALFORMED_HEADER,
                    'error' => 'Multiple X-Webhook-Signature headers are not allowed.',
                ];

                return $response;
            }
            $signatureHeader = isset($rawHeaders[0]) && is_string($rawHeaders[0]) ? $rawHeaders[0] : '';
        } elseif (is_string($rawHeaders)) {
            $signatureHeader = $rawHeaders;
        } else {
            $signatureHeader = '';
        }

        /** @var PaymosComponent $paymos */
        $paymos = Instance::ensure($this->paymos, PaymosComponent::class);

        /** @var OrderAdapterInterface $adapter */
        $adapter = Instance::ensure($this->orderAdapter, OrderAdapterInterface::class);

        $eventStore = $this->eventStore !== null
            ? Instance::ensure($this->eventStore, EventStoreInterface::class)
            : new YiiCacheEventStore();

        $orderLock = $this->orderLock !== null
            ? Instance::ensure($this->orderLock, LockInterface::class)
            : null;

        /** @var EventStoreInterface $eventStore */
        /** @var LockInterface|null $orderLock */
        $handler = new WebhookHandler(
            $paymos,
            $adapter,
            $eventStore,
            $orderLock,
            $this->dedupTtlSeconds,
            $this->orderLockTimeoutSeconds
        );

        // Read EXACT raw bytes from Yii2 Request::getRawBody() BEFORE any JSON decoding.
        $rawBody = (string) $request->getRawBody();

        $result = $handler->handle($rawBody, $signatureHeader);

        $response->statusCode = $result->httpStatus;
        $response->data = $result->toResponseBody();

        return $response;
    }

    /**
     * @throws InvalidConfigException
     */
    private function resolveRequest(): Request
    {
        if ($this->request !== null) {
            return $this->request;
        }

        if (class_exists(\Yii::class, false) && isset(\Yii::$app)) {
            $req = \Yii::$app->getRequest();
            if ($req instanceof Request) {
                return $req;
            }
        }

        throw new InvalidConfigException('WebhookAction requires an active yii\\web\\Request.');
    }

    /**
     * @throws InvalidConfigException
     */
    private function resolveResponse(): Response
    {
        if ($this->response !== null) {
            return $this->response;
        }

        if (class_exists(\Yii::class, false) && isset(\Yii::$app)) {
            $res = \Yii::$app->getResponse();
            if ($res instanceof Response) {
                return $res;
            }
        }

        throw new InvalidConfigException('WebhookAction requires an active yii\\web\\Response.');
    }
}
