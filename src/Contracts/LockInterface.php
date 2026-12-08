<?php

declare(strict_types=1);

namespace Paymos\Yii2\Contracts;

/**
 * Mutex lock contract used to serialize concurrent Paymos webhook deliveries
 * and per-order state transitions.
 */
interface LockInterface
{
    /**
     * Acquire a named lock.
     *
     * @param string $name           Logical lock identifier.
     * @param int    $timeoutSeconds Seconds to wait (0 = non-blocking).
     */
    public function acquire(string $name, int $timeoutSeconds = 0): bool;

    /**
     * Release a previously acquired lock.
     */
    public function release(string $name): bool;
}
