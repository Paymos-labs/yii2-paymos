<?php

declare(strict_types=1);

namespace Paymos\Yii2\Storage;

use Paymos\Yii2\Contracts\LockInterface;
use yii\base\BaseObject;
use yii\base\InvalidConfigException;
use yii\di\Instance;
use yii\mutex\Mutex;

/**
 * Yii2 Mutex adapter implementing LockInterface.
 *
 * Extends `yii\base\BaseObject` with no concrete Yii2 class in its constructor signature
 * so Yii2 DI (`Yii::$container->get(YiiMutexLock::class)` and `Instance::ensure`) cleanly
 * resolves the configured `'mutex'` application component instead of instantiating an
 * unconfigured mutex object.
 *
 * Hashes lock identifiers with SHA-256 so mutex names stay bounded and safe across
 * MySQL, PostgreSQL, Redis, and FileMutex drivers.
 */
final class YiiMutexLock extends BaseObject implements LockInterface
{
    private const LOCK_PREFIX = 'paymos_lock_';

    /** @var Mutex|string|array<string, mixed> Yii2 mutex component ID, config array, or instance. */
    public mixed $mutex = 'mutex';

    private ?Mutex $resolved = null;

    /**
     * Supports Yii2 config arrays (`['mutex' => 'mutex']`), zero-arg DI instantiation,
     * and direct positional calls (`new YiiMutexLock($mutex)` or `new YiiMutexLock('mutex')`).
     */
    public function __construct(mixed $config = [])
    {
        if (is_array($config) && !isset($config['class'])) {
            parent::__construct($config);
        } else {
            $this->mutex = $config;
            parent::__construct([]);
        }
    }

    public function acquire(string $name, int $timeoutSeconds = 0): bool
    {
        $normalized = trim($name);
        if ($normalized === '') {
            return false;
        }

        return $this->resolveMutex()->acquire(self::lockKey($normalized), max(0, $timeoutSeconds));
    }

    public function release(string $name): bool
    {
        $normalized = trim($name);
        if ($normalized === '') {
            return false;
        }

        return $this->resolveMutex()->release(self::lockKey($normalized));
    }

    public static function lockKey(string $name): string
    {
        return self::LOCK_PREFIX . hash('sha256', $name);
    }

    /**
     * @throws InvalidConfigException
     */
    private function resolveMutex(): Mutex
    {
        if ($this->resolved === null) {
            /** @var Mutex $instance */
            $instance = Instance::ensure($this->mutex, Mutex::class);
            $this->resolved = $instance;
        }

        return $this->resolved;
    }
}
