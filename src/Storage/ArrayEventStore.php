<?php

declare(strict_types=1);

namespace Paymos\Yii2\Storage;

use Paymos\Yii2\Contracts\EventStoreInterface;
use Paymos\Yii2\Contracts\LockInterface;

/**
 * In-memory commit-aware event store for unit tests and single-process CLI tools.
 */
final class ArrayEventStore implements EventStoreInterface
{
    /** @var array<string, int> eventId => expiry unix timestamp */
    private array $committed = [];

    private LockInterface $lock;

    /** @var callable */
    private $clock;

    public function __construct(?LockInterface $lock = null, ?callable $clock = null)
    {
        $this->lock = $lock ?? new ArrayLock();
        $this->clock = $clock ?? static fn (): int => time();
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

        $lockKey = self::lockKey($id);
        if (!$this->lock->acquire($lockKey, 0)) {
            return false;
        }

        if ($this->isCommitted($id)) {
            $this->lock->release($lockKey);

            return false;
        }

        return true;
    }

    public function isCommitted($eventId): bool
    {
        $id = trim((string) $eventId);
        if ($id === '' || !isset($this->committed[$id])) {
            return false;
        }

        $now = (int) ($this->clock)();
        if ($this->committed[$id] <= $now) {
            unset($this->committed[$id]);

            return false;
        }

        return true;
    }

    public function commit(string $eventId, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): void
    {
        $id = trim($eventId);
        if ($id === '') {
            return;
        }

        $now = (int) ($this->clock)();
        $this->committed[$id] = $now + max(1, $ttlSeconds);
    }

    public function release(string $eventId): void
    {
        $id = trim($eventId);
        if ($id === '') {
            return;
        }

        $this->lock->release(self::lockKey($id));
    }

    public static function lockKey(string $eventId): string
    {
        return 'paymos_webhook_inflight_' . hash('sha256', $eventId);
    }
}
