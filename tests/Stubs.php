<?php

declare(strict_types=1);

/**
 * Fallback Yii2 & PHPUnit shims (loaded ONLY when real vendor packages are absent)
 * plus shared deterministic test doubles for both PHPUnit (CI) and standalone `tests/run.php`.
 */

namespace yii\base {
    if (!class_exists(Exception::class)) {
        class Exception extends \Exception
        {
        }
    }

    if (!class_exists(InvalidConfigException::class)) {
        class InvalidConfigException extends Exception
        {
        }
    }

    if (!interface_exists(Configurable::class)) {
        interface Configurable
        {
        }
    }

    if (!class_exists(BaseObject::class)) {
        class BaseObject implements Configurable
        {
            /**
             * @param array<string, mixed> $config
             */
            public function __construct($config = [])
            {
                if (!empty($config)) {
                    \Yii::configure($this, $config);
                }
                $this->init();
            }

            public function init()
            {
            }

            public function __set($name, $value)
            {
                $setter = 'set' . $name;
                if (method_exists($this, $setter)) {
                    $this->$setter($value);

                    return;
                }
                throw new \RuntimeException('Setting unknown property: ' . static::class . '::' . $name);
            }

            public function __get($name)
            {
                $getter = 'get' . $name;
                if (method_exists($this, $getter)) {
                    return $this->$getter();
                }
                throw new \RuntimeException('Getting unknown property: ' . static::class . '::' . $name);
            }
        }
    }

    if (!class_exists(Component::class)) {
        class Component extends BaseObject
        {
        }
    }

    if (!class_exists(Controller::class)) {
        class Controller extends Component
        {
            public string $id;
            /** @var mixed */
            public $request = 'request';
            /** @var mixed */
            public $response = 'response';

            /** @param array<string, mixed> $config */
            public function __construct($id, $module = null, $config = [])
            {
                $this->id = (string) $id;
                parent::__construct($config);
            }
        }
    }

    if (!class_exists(Action::class)) {
        class Action extends Component
        {
            public string $id;
            public $controller;

            /** @param array<string, mixed> $config */
            public function __construct($id, $controller, $config = [])
            {
                $this->id = (string) $id;
                $this->controller = $controller;
                parent::__construct($config);
            }
        }
    }
}

namespace yii\web {
    if (!class_exists(Controller::class)) {
        class Controller extends \yii\base\Controller
        {
            public $enableCsrfValidation = true;
        }
    }

    if (!class_exists(HeaderCollection::class)) {
        class HeaderCollection
        {
            /** @var array<string, list<string>> */
            private array $headers = [];

            public function set($name, $value = '')
            {
                $this->headers[strtolower((string) $name)] = [(string) $value];

                return $this;
            }

            public function add($name, $value = '')
            {
                $this->headers[strtolower((string) $name)][] = (string) $value;

                return $this;
            }

            public function get($name, $default = null, $first = true)
            {
                $key = strtolower((string) $name);
                if (!isset($this->headers[$key])) {
                    return $default;
                }

                return $first ? ($this->headers[$key][0] ?? $default) : $this->headers[$key];
            }

            public function has($name): bool
            {
                return isset($this->headers[strtolower((string) $name)]);
            }
        }
    }

    if (!class_exists(Request::class)) {
        class Request extends \yii\base\Component
        {
            private string $_rawBody = '';
            private ?HeaderCollection $_headers = null;
            private string $_method = 'GET';

            public function setRawBody($rawBody): void
            {
                $this->_rawBody = (string) $rawBody;
            }

            public function getRawBody()
            {
                return $this->_rawBody;
            }

            public function getHeaders()
            {
                if ($this->_headers === null) {
                    $this->_headers = new HeaderCollection();
                }

                return $this->_headers;
            }

            public function setMethod(string $method): void
            {
                $this->_method = strtoupper($method);
            }

            public function getMethod()
            {
                return $this->_method;
            }
        }
    }

    if (!class_exists(Response::class)) {
        class Response extends \yii\base\Component
        {
            public const FORMAT_JSON = 'json';

            public ?string $charset = null;
            public string $format = 'html';
            public int $statusCode = 200;
            public mixed $data = null;
            private ?HeaderCollection $_headers = null;

            public function getHeaders()
            {
                if ($this->_headers === null) {
                    $this->_headers = new HeaderCollection();
                }

                return $this->_headers;
            }
        }
    }
}

namespace yii\caching {
    if (!interface_exists(CacheInterface::class)) {
        interface CacheInterface
        {
            public function get($key);
            public function set($key, $value, $duration = null, $dependency = null);
            public function delete($key);
            public function flush();
        }
    }

    if (!class_exists(ArrayCache::class)) {
        class ArrayCache extends \yii\base\Component implements CacheInterface
        {
            /** @var array<string, mixed> */
            private array $cache = [];

            public function get($key)
            {
                $k = (string) $key;

                return array_key_exists($k, $this->cache) ? $this->cache[$k] : false;
            }

            public function set($key, $value, $duration = null, $dependency = null)
            {
                $this->cache[(string) $key] = $value;

                return true;
            }

            public function delete($key)
            {
                unset($this->cache[(string) $key]);

                return true;
            }

            public function flush()
            {
                $this->cache = [];

                return true;
            }
        }
    }
}

namespace yii\mutex {
    if (!class_exists(Mutex::class)) {
        abstract class Mutex extends \yii\base\Component
        {
            public bool $autoRelease = true;

            /** @var list<string> */
            private array $_locks = [];

            public function acquire($name, $timeout = 0)
            {
                if ($this->acquireLock($name, $timeout)) {
                    $this->_locks[] = (string) $name;

                    return true;
                }

                return false;
            }

            public function release($name)
            {
                if ($this->releaseLock($name)) {
                    $index = array_search((string) $name, $this->_locks, true);
                    if ($index !== false) {
                        unset($this->_locks[$index]);
                    }

                    return true;
                }

                return false;
            }

            abstract protected function acquireLock($name, $timeout = 0);
            abstract protected function releaseLock($name);
        }
    }
}

namespace yii\db {
    if (!class_exists(Exception::class)) {
        class Exception extends \yii\base\Exception
        {
        }
    }

    if (!class_exists(IntegrityException::class)) {
        class IntegrityException extends Exception
        {
        }
    }

    if (!class_exists(Command::class)) {
        class Command extends \yii\base\Component
        {
            public function insert($table, $columns)
            {
                return $this;
            }

            public function update($table, $columns, $condition = '', $params = [])
            {
                return $this;
            }

            public function delete($table, $condition = '', $params = [])
            {
                return $this;
            }

            public function queryOne($fetchMode = null)
            {
                return false;
            }

            public function execute()
            {
                return 0;
            }
        }
    }

    if (!class_exists(Connection::class)) {
        class Connection extends \yii\base\Component
        {
            public function createCommand($sql = null, $params = [])
            {
                return new Command();
            }

            public function quoteTableName($name)
            {
                return (string) $name;
            }
        }
    }
}

namespace yii\di {
    use yii\base\InvalidConfigException;

    if (!class_exists(Instance::class)) {
        class Instance
        {
            /**
             * @param mixed $reference
             * @param string|null $type
             * @return mixed
             * @throws InvalidConfigException
             */
            public static function ensure($reference, $type = null, $container = null)
            {
                if (is_array($reference)) {
                    $class = $reference['class'] ?? null;
                    if (!is_string($class) || !class_exists($class)) {
                        throw new InvalidConfigException('Object configuration must specify a valid "class".');
                    }
                    unset($reference['class']);
                    $component = self::buildLikeYii2Container($class, $reference);
                } elseif (is_string($reference)) {
                    if (isset(\Yii::$app) && method_exists(\Yii::$app, 'has') && \Yii::$app->has($reference)) {
                        $component = \Yii::$app->get($reference);
                    } elseif (class_exists($reference)) {
                        $component = self::buildLikeYii2Container($reference, []);
                    } else {
                        throw new InvalidConfigException("Unknown component ID or class: {$reference}");
                    }
                } else {
                    $component = $reference;
                }

                if ($type !== null && !($component instanceof $type)) {
                    throw new InvalidConfigException(
                        sprintf('Invalid component type: expected %s.', $type)
                    );
                }

                return $component;
            }

            /**
             * Mirror real yiisoft/yii2 yii\di\Container::build():
             * when a class implements yii\base\Configurable (including BaseObject subclasses),
             * Yii2 ALWAYS injects `$config` as the LAST constructor parameter.
             *
             * @param class-string $class
             * @param array<string, mixed> $config
             */
            private static function buildLikeYii2Container(string $class, array $config): object
            {
                $reflection = new \ReflectionClass($class);
                $constructor = $reflection->getConstructor();
                if ($constructor === null) {
                    $object = $reflection->newInstance();
                    if ($config !== []) {
                        \Yii::configure($object, $config);
                    }

                    return $object;
                }

                $dependencies = [];
                foreach ($constructor->getParameters() as $param) {
                    if ($param->isDefaultValueAvailable()) {
                        $dependencies[] = $param->getDefaultValue();
                    } else {
                        $dependencies[] = null;
                    }
                }

                if ($reflection->implementsInterface(\yii\base\Configurable::class) && count($dependencies) > 0) {
                    $dependencies[count($dependencies) - 1] = $config;
                }

                return $reflection->newInstanceArgs($dependencies);
            }
        }
    }
}

namespace {
    if (!class_exists(\Yii::class)) {
        class Yii
        {
            public static ?object $app = null;

            /** @var list<array{level: string, message: string, category: string}> */
            public static array $logs = [];

            /**
             * @param object $object
             * @param array<string, mixed> $properties
             */
            public static function configure(object $object, array $properties): object
            {
                foreach ($properties as $name => $value) {
                    $object->$name = $value;
                }

                return $object;
            }

            public static function info(string $message, string $category = 'application'): void
            {
                self::$logs[] = ['level' => 'info', 'message' => $message, 'category' => $category];
            }

            public static function warning(string $message, string $category = 'application'): void
            {
                self::$logs[] = ['level' => 'warning', 'message' => $message, 'category' => $category];
            }

            public static function error(string $message, string $category = 'application'): void
            {
                self::$logs[] = ['level' => 'error', 'message' => $message, 'category' => $category];
            }
        }
    }
}

namespace PHPUnit\Framework {
    if (!class_exists(AssertionFailedError::class)) {
        class AssertionFailedError extends \RuntimeException
        {
        }
    }

    if (!class_exists(TestCase::class)) {
        abstract class TestCase
        {
            private ?string $expectedExceptionClass = null;
            private ?string $expectedExceptionMessagePart = null;

            protected function setUp(): void
            {
            }

            protected function tearDown(): void
            {
            }

            public function runTestMethod(string $method): void
            {
                $this->expectedExceptionClass = null;
                $this->expectedExceptionMessagePart = null;
                $this->setUp();
                try {
                    $this->$method();
                    if ($this->expectedExceptionClass !== null) {
                        throw new AssertionFailedError(
                            "Failed asserting that exception of type \"{$this->expectedExceptionClass}\" is thrown."
                        );
                    }
                } catch (\Throwable $e) {
                    if ($this->expectedExceptionClass === null) {
                        throw $e;
                    }
                    if (!($e instanceof $this->expectedExceptionClass)) {
                        throw new AssertionFailedError(
                            sprintf(
                                'Failed asserting that exception %s ("%s") is an instance of %s.',
                                $e::class,
                                $e->getMessage(),
                                $this->expectedExceptionClass
                            ),
                            0,
                            $e
                        );
                    }
                    if (
                        $this->expectedExceptionMessagePart !== null
                        && !str_contains($e->getMessage(), $this->expectedExceptionMessagePart)
                    ) {
                        throw new AssertionFailedError(
                            sprintf(
                                'Failed asserting that exception message "%s" contains "%s".',
                                $e->getMessage(),
                                $this->expectedExceptionMessagePart
                            ),
                            0,
                            $e
                        );
                    }
                } finally {
                    $this->tearDown();
                }
            }

            protected function expectException(string $class): void
            {
                $this->expectedExceptionClass = $class;
            }

            protected function expectExceptionMessage(string $substring): void
            {
                $this->expectedExceptionMessagePart = $substring;
            }

            protected function assertSame(mixed $expected, mixed $actual, string $message = ''): void
            {
                if ($expected !== $actual) {
                    throw new AssertionFailedError(
                        ($message !== '' ? $message . ': ' : '')
                        . 'Failed asserting that ' . var_export($actual, true)
                        . ' is identical to ' . var_export($expected, true)
                    );
                }
            }

            protected function assertNotSame(mixed $expected, mixed $actual, string $message = ''): void
            {
                if ($expected === $actual) {
                    throw new AssertionFailedError(
                        ($message !== '' ? $message . ': ' : '')
                        . 'Failed asserting that two values are not identical.'
                    );
                }
            }

            protected function assertTrue(mixed $condition, string $message = ''): void
            {
                if ($condition !== true) {
                    throw new AssertionFailedError($message !== '' ? $message : 'Failed asserting that value is true.');
                }
            }

            protected function assertFalse(mixed $condition, string $message = ''): void
            {
                if ($condition !== false) {
                    throw new AssertionFailedError($message !== '' ? $message : 'Failed asserting that value is false.');
                }
            }

            protected function assertNull(mixed $actual, string $message = ''): void
            {
                if ($actual !== null) {
                    throw new AssertionFailedError(
                        ($message !== '' ? $message . ': ' : '') . 'Failed asserting that value is null.'
                    );
                }
            }

            protected function assertNotNull(mixed $actual, string $message = ''): void
            {
                if ($actual === null) {
                    throw new AssertionFailedError(
                        ($message !== '' ? $message . ': ' : '') . 'Failed asserting that value is not null.'
                    );
                }
            }

            protected function assertCount(int $expectedCount, array|\Countable $haystack, string $message = ''): void
            {
                $actual = count($haystack);
                if ($expectedCount !== $actual) {
                    throw new AssertionFailedError(
                        ($message !== '' ? $message . ': ' : '')
                        . "Failed asserting that count {$actual} matches expected {$expectedCount}."
                    );
                }
            }

            protected function assertArrayHasKey(int|string $key, array $array, string $message = ''): void
            {
                if (!array_key_exists($key, $array)) {
                    throw new AssertionFailedError(
                        ($message !== '' ? $message . ': ' : '') . "Failed asserting that array has key '{$key}'."
                    );
                }
            }

            protected function assertArrayNotHasKey(int|string $key, array $array, string $message = ''): void
            {
                if (array_key_exists($key, $array)) {
                    throw new AssertionFailedError(
                        ($message !== '' ? $message . ': ' : '') . "Failed asserting that array does not have key '{$key}'."
                    );
                }
            }

            protected function assertStringContainsString(string $needle, string $haystack, string $message = ''): void
            {
                if (!str_contains($haystack, $needle)) {
                    throw new AssertionFailedError(
                        ($message !== '' ? $message . ': ' : '') . "Failed asserting that '{$haystack}' contains '{$needle}'."
                    );
                }
            }

            protected function assertContains(mixed $needle, iterable $haystack, string $message = ''): void
            {
                foreach ($haystack as $item) {
                    if ($item === $needle) {
                        return;
                    }
                }
                throw new AssertionFailedError(
                    ($message !== '' ? $message . ': ' : '') . 'Failed asserting that iterable contains expected value.'
                );
            }

            protected function assertNotContains(mixed $needle, iterable $haystack, string $message = ''): void
            {
                foreach ($haystack as $item) {
                    if ($item === $needle) {
                        throw new AssertionFailedError(
                            ($message !== '' ? $message . ': ' : '') . 'Failed asserting that iterable does not contain value.'
                        );
                    }
                }
            }

            protected function fail(string $message = ''): never
            {
                throw new AssertionFailedError($message !== '' ? $message : 'Test failed.');
            }
        }
    }
}

namespace Paymos\Yii2\Tests\Doubles {
    use Paymos\Yii2\Contracts\OrderAdapterInterface;
    use Paymos\Yii2\Dto\OrderSnapshot;
    use Paymos\Yii2\Dto\PaymentEvent;
    use yii\db\Command;
    use yii\db\Connection;
    use yii\mutex\Mutex;
    use yii\web\HeaderCollection;
    use yii\web\Request;

    /**
     * In-memory Yii2 Mutex double compatible with both real yiisoft/yii2 and offline stubs.
     */
    final class InMemoryYiiMutex extends Mutex
    {
        /** @var array<string, bool> */
        public array $locks = [];

        protected function acquireLock($name, $timeout = 0)
        {
            $key = (string) $name;
            if (!empty($this->locks[$key])) {
                return false;
            }
            $this->locks[$key] = true;

            return true;
        }

        protected function releaseLock($name)
        {
            $key = (string) $name;
            if (!isset($this->locks[$key])) {
                return false;
            }
            unset($this->locks[$key]);

            return true;
        }
    }

    /**
     * Controllable Yii2 web Request double compatible with real yii\web\Request and stubs.
     */
    final class TestWebRequest extends Request
    {
        private string $testRawBody = '';
        private string $testMethod = 'POST';
        private HeaderCollection $testHeaders;

        /**
         * @param array<string, string|list<string>> $headers
         */
        public function __construct(string $rawBody = '', array $headers = [], string $method = 'POST')
        {
            parent::__construct([]);
            $this->testRawBody = $rawBody;
            $this->testMethod = strtoupper($method);
            $this->testHeaders = new HeaderCollection();
            foreach ($headers as $k => $v) {
                if (is_array($v)) {
                    foreach ($v as $item) {
                        $this->testHeaders->add($k, $item);
                    }
                } else {
                    $this->testHeaders->set($k, $v);
                }
            }
        }

        public function getRawBody()
        {
            return $this->testRawBody;
        }

        public function getHeaders()
        {
            return $this->testHeaders;
        }

        public function getMethod()
        {
            return $this->testMethod;
        }
    }

    /**
     * In-memory Yii2 DB Command double backing FakeDbConnection for YiiDbEventStore tests.
     */
    final class FakeDbCommand extends Command
    {
        private FakeDbConnection $conn;
        private ?string $sql;

        /** @var array<string, mixed> */
        private array $boundParams;

        private ?string $op = null;
        private string $table = '';

        /** @var array<string, mixed> */
        private array $columns = [];

        private mixed $condition = null;

        /**
         * @param array<string, mixed> $params
         */
        public function __construct(FakeDbConnection $conn, ?string $sql = null, array $params = [])
        {
            parent::__construct([]);
            $this->conn = $conn;
            $this->sql = $sql;
            $this->boundParams = $params;
        }

        public function insert($table, $columns)
        {
            $this->op = 'insert';
            $this->table = (string) $table;
            $this->columns = is_array($columns) ? $columns : [];

            return $this;
        }

        public function update($table, $columns, $condition = '', $params = [])
        {
            $this->op = 'update';
            $this->table = (string) $table;
            $this->columns = is_array($columns) ? $columns : [];
            $this->condition = $condition;

            return $this;
        }

        public function delete($table, $condition = '', $params = [])
        {
            $this->op = 'delete';
            $this->table = (string) $table;
            $this->condition = $condition;

            return $this;
        }

        public function queryOne($fetchMode = null)
        {
            $eventId = (string) ($this->boundParams[':event_id'] ?? '');
            if ($eventId === '' || !isset($this->conn->rows[$eventId])) {
                return false;
            }

            return $this->conn->rows[$eventId];
        }

        public function execute()
        {
            if ($this->conn->throwOnNextExecute !== null) {
                $err = $this->conn->throwOnNextExecute;
                $this->conn->throwOnNextExecute = null;
                throw $err;
            }

            if ($this->op === 'insert') {
                $id = (string) ($this->columns['event_id'] ?? '');
                if (isset($this->conn->rows[$id])) {
                    throw new \yii\db\IntegrityException("Duplicate primary key for event_id={$id}");
                }
                $this->conn->rows[$id] = $this->columns;

                return 1;
            }

            if ($this->op === 'update') {
                $id = is_array($this->condition) ? (string) ($this->condition['event_id'] ?? '') : '';
                if ($id === '' || !isset($this->conn->rows[$id])) {
                    return 0;
                }
                $this->conn->rows[$id] = array_merge($this->conn->rows[$id], $this->columns);

                return 1;
            }

            if ($this->op === 'delete') {
                $deleted = 0;
                foreach ($this->conn->rows as $id => $row) {
                    if ($this->matchesCondition($row, $this->condition)) {
                        unset($this->conn->rows[$id]);
                        $deleted++;
                    }
                }

                return $deleted;
            }

            return 0;
        }

        /**
         * @param array<string, mixed> $row
         */
        private function matchesCondition(array $row, mixed $cond): bool
        {
            if (!is_array($cond) || $cond === []) {
                return false;
            }

            if (isset($cond[0]) && is_string($cond[0])) {
                $op = strtolower($cond[0]);
                if ($op === 'and') {
                    for ($i = 1; $i < count($cond); $i++) {
                        if (!$this->matchesCondition($row, $cond[$i])) {
                            return false;
                        }
                    }

                    return true;
                }
                if ($op === 'or') {
                    for ($i = 1; $i < count($cond); $i++) {
                        if ($this->matchesCondition($row, $cond[$i])) {
                            return true;
                        }
                    }

                    return false;
                }
                if ($op === '<=') {
                    $col = (string) $cond[1];

                    return isset($row[$col]) && $row[$col] <= $cond[2];
                }
            }

            foreach ($cond as $col => $val) {
                if (($row[$col] ?? null) !== $val) {
                    return false;
                }
            }

            return true;
        }
    }

    /**
     * In-memory Yii2 DB Connection double requiring zero PDO drivers.
     */
    final class FakeDbConnection extends Connection
    {
        /** @var array<string, array<string, mixed>> */
        public array $rows = [];

        public ?\Throwable $throwOnNextExecute = null;

        public function createCommand($sql = null, $params = [])
        {
            return new FakeDbCommand($this, $sql, is_array($params) ? $params : []);
        }

        public function quoteTableName($name)
        {
            return (string) $name;
        }
    }

    /**
     * Deterministic in-memory OrderAdapterInterface double for testing all webhook scenarios.
     */
    final class InMemoryOrderAdapter implements OrderAdapterInterface
    {
        /** @var array<string, OrderSnapshot> */
        public array $ordersByExternalId = [];

        /** @var array<string, OrderSnapshot> */
        public array $ordersByInvoiceId = [];

        /** @var array<string, OrderSnapshot> */
        public array $ordersByWithdrawalId = [];

        /** @var list<array{action: string, orderId: string, eventId: string, extra?: mixed}> */
        public array $calls = [];

        public ?\Throwable $throwOnNextMarkPaid = null;

        public function register(OrderSnapshot $order): void
        {
            $this->ordersByExternalId[$order->externalOrderId] = $order;
            if ($order->invoiceId !== null) {
                $this->ordersByInvoiceId[$order->invoiceId] = $order;
            }
            if ($order->activeRefundWithdrawalId !== null) {
                $this->ordersByWithdrawalId[$order->activeRefundWithdrawalId] = $order;
            }
        }

        public function findOrderByExternalId(string $externalOrderId, ?string $invoiceId = null): ?OrderSnapshot
        {
            if ($externalOrderId !== '' && isset($this->ordersByExternalId[$externalOrderId])) {
                return $this->ordersByExternalId[$externalOrderId];
            }
            if ($invoiceId !== null && $invoiceId !== '' && isset($this->ordersByInvoiceId[$invoiceId])) {
                return $this->ordersByInvoiceId[$invoiceId];
            }

            return null;
        }

        public function findOrderByRefund(
            string $withdrawalId,
            ?string $invoiceId = null,
            ?string $refundExternalOrderId = null
        ): ?OrderSnapshot {
            if ($withdrawalId !== '' && isset($this->ordersByWithdrawalId[$withdrawalId])) {
                return $this->ordersByWithdrawalId[$withdrawalId];
            }
            if ($invoiceId !== null && $invoiceId !== '' && isset($this->ordersByInvoiceId[$invoiceId])) {
                return $this->ordersByInvoiceId[$invoiceId];
            }

            return null;
        }

        public function markOrderPaid(OrderSnapshot $order, PaymentEvent $event, array $verifiedInvoice, bool $isOverpaid): void
        {
            if ($this->throwOnNextMarkPaid !== null) {
                $err = $this->throwOnNextMarkPaid;
                $this->throwOnNextMarkPaid = null;
                throw $err;
            }

            $this->calls[] = [
                'action' => 'paid',
                'orderId' => $order->externalOrderId,
                'eventId' => $event->eventId,
                'extra' => ['isOverpaid' => $isOverpaid],
            ];
            $this->register(new OrderSnapshot(
                $order->externalOrderId,
                $order->amount,
                $order->currency,
                $order->invoiceId,
                true,
                false,
                $order->isRefunded,
                $order->activeRefundWithdrawalId
            ));
        }

        public function markOrderUnderpaid(OrderSnapshot $order, PaymentEvent $event, array $verifiedInvoice): void
        {
            $this->calls[] = ['action' => 'underpaid', 'orderId' => $order->externalOrderId, 'eventId' => $event->eventId];
            $this->register(new OrderSnapshot(
                $order->externalOrderId,
                $order->amount,
                $order->currency,
                $order->invoiceId,
                false,
                true
            ));
        }

        public function markOrderExpired(OrderSnapshot $order, PaymentEvent $event, array $verifiedInvoice): void
        {
            $this->calls[] = ['action' => 'expired', 'orderId' => $order->externalOrderId, 'eventId' => $event->eventId];
            $this->register(new OrderSnapshot(
                $order->externalOrderId,
                $order->amount,
                $order->currency,
                $order->invoiceId,
                false,
                true
            ));
        }

        public function markOrderCancelled(OrderSnapshot $order, PaymentEvent $event, array $verifiedInvoice): void
        {
            $this->calls[] = ['action' => 'cancelled', 'orderId' => $order->externalOrderId, 'eventId' => $event->eventId];
            $this->register(new OrderSnapshot(
                $order->externalOrderId,
                $order->amount,
                $order->currency,
                $order->invoiceId,
                false,
                true
            ));
        }

        public function flagOrderForManualReview(OrderSnapshot $order, PaymentEvent $event, string $reason, array $context = []): void
        {
            $this->calls[] = [
                'action' => 'manual_review',
                'orderId' => $order->externalOrderId,
                'eventId' => $event->eventId,
                'extra' => ['reason' => $reason],
            ];
        }

        public function markRefundCompleted(OrderSnapshot $order, PaymentEvent $event, array $verifiedRefund): void
        {
            $this->calls[] = ['action' => 'refund_completed', 'orderId' => $order->externalOrderId, 'eventId' => $event->eventId];
            $this->register(new OrderSnapshot(
                $order->externalOrderId,
                $order->amount,
                $order->currency,
                $order->invoiceId,
                $order->isPaid,
                $order->isTerminalUnpaid,
                true,
                $order->activeRefundWithdrawalId
            ));
        }

        public function markRefundFailed(OrderSnapshot $order, PaymentEvent $event, string $reason, array $verifiedRefund): void
        {
            $this->calls[] = [
                'action' => 'refund_failed',
                'orderId' => $order->externalOrderId,
                'eventId' => $event->eventId,
                'extra' => ['reason' => $reason],
            ];
        }
    }
}
