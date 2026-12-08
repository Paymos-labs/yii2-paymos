<?php

declare(strict_types=1);

namespace Paymos\Yii2\Storage;

use Paymos\Yii2\Contracts\EventStoreInterface;
use Paymos\Yii2\Contracts\LockInterface;
use yii\base\BaseObject;
use yii\base\InvalidConfigException;
use yii\caching\CacheInterface;
use yii\di\Instance;

/**
 * Commit-aware Paymos webhook event store backed by Yii2 Cache + Mutex.
 *
 * Extends `yii\base\BaseObject` with configurable public `$cache` and `$lock` properties
 * and avoids concrete Yii2 class constructor type hints so Yii2 DI resolves configured
 * application `'cache'` and `'mutex'` components cleanly.
 *
 * Stores string `'1'` in cache (compatible with Redis `Cache::$serializer = false`) and
 * accepts both `'1'` and `true` on read.
 */
final class YiiCacheEventStore extends BaseObject implements EventStoreInterface
{
    private const CACHE_PREFIX = 'paymos_webhook_event_';
    private const LOCK_PREFIX = 'paymos_webhook_inflight_';

    /** @var CacheInterface|string|array<string, mixed> Yii2 cache component ID, config array, or instance. */
    public mixed $cache = 'cache';

    /** @var LockInterface|string|array<string, mixed>|null Optional lock (defaults to YiiMutexLock('mutex')). */
    public mixed $lock = null;

    private ?CacheInterface $resolvedCache = null;
    private ?LockInterface $resolvedLock = null;

    /** @var array<string, string> eventId => lockName */
    private array $heldLocks = [];

    /**
     * Supports Yii2 DI `Container::build()` (`Configurable` last-parameter `$config`),
     * direct config arrays (`new YiiCacheEventStore(['cache' => 'cache', 'lock' => ...])`),
     * zero-arg instantiation, and positional calls (`new YiiCacheEventStore($cache, $lock)`).
     *
     * @param array<string, mixed> $config
     */
    public function __construct(mixed $cacheOrConfig = [], mixed $lock = null, array $config = [])
    {
        if ($cacheOrConfig === [] && $lock === null) {
            parent::__construct($config);

            return;
        }

        if (is_array($cacheOrConfig) && !isset($cacheOrConfig['class']) && $lock === null && $config === []) {
            parent::__construct($cacheOrConfig);

            return;
        }

        $this->cache = $cacheOrConfig;
        $this->lock = $lock;
        parent::__construct($config);
    }

    public function remember($eventId, $ttlSeconds): bool
    {
        $id = trim((string) $eventId);
        if ($id === '') {
            return false;
        }

        if ($this->isCommitted($id)) {
            return false;
        }

        $lock = $this->resolveLock();
        $lockKey = self::lockKey($id);
        if (!$lock->acquire($lockKey, 0)) {
            return false;
        }

        try {
            if ($this->isCommitted($id)) {
                $lock->release($lockKey);

                return false;
            }
        } catch (\Throwable $e) {
            $lock->release($lockKey);
            throw $e;
        }

        $this->heldLocks[$id] = $lockKey;

        return true;
    }

    public function isCommitted($eventId): bool
    {
        $id = trim((string) $eventId);
        if ($id === '') {
            return false;
        }

        $value = $this->resolveCache()->get(self::cacheKey($id));

        return $value === '1' || $value === true;
    }

    public function commit(string $eventId, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): void
    {
        $id = trim($eventId);
        if ($id === '') {
            return;
        }

        $this->resolveCache()->set(self::cacheKey($id), '1', max(1, $ttlSeconds));
    }

    public function release(string $eventId): void
    {
        $id = trim($eventId);
        if ($id === '' || !isset($this->heldLocks[$id])) {
            return;
        }

        $lockKey = $this->heldLocks[$id];
        unset($this->heldLocks[$id]);
        $this->resolveLock()->release($lockKey);
    }

    public static function cacheKey(string $eventId): string
    {
        return self::CACHE_PREFIX . hash('sha256', $eventId);
    }

    public static function lockKey(string $eventId): string
    {
        return self::LOCK_PREFIX . hash('sha256', $eventId);
    }

    /**
     * @throws InvalidConfigException
     */
    private function resolveCache(): CacheInterface
    {
        if ($this->resolvedCache === null) {
            /** @var CacheInterface $instance */
            $instance = Instance::ensure($this->cache, CacheInterface::class);
            $this->resolvedCache = $instance;
        }

        return $this->resolvedCache;
    }

    /**
     * @throws InvalidConfigException
     */
    private function resolveLock(): LockInterface
    {
        if ($this->resolvedLock === null) {
            if ($this->lock === null) {
                $this->resolvedLock = new YiiMutexLock('mutex');
            } else {
                /** @var LockInterface $instance */
                $instance = Instance::ensure($this->lock, LockInterface::class);
                $this->resolvedLock = $instance;
            }
        }

        return $this->resolvedLock;
    }
}
