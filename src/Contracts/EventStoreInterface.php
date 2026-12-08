<?php

declare(strict_types=1);

namespace Paymos\Yii2\Contracts;

use Paymos\Webhook\CommitAwareEventStoreInterface;

/**
 * Commit-aware webhook event deduplication store.
 *
 * `remember()` acquires an in-flight claim without permanently marking the event committed.
 * `commit()` persists the deduplication marker ONLY after business processing succeeds.
 * `release()` releases an uncommitted in-flight claim (in a `finally` block) so transient
 * errors remain safely retryable by Paymos.
 */
interface EventStoreInterface extends CommitAwareEventStoreInterface
{
    public const DEFAULT_TTL_SECONDS = 604800; // 7 days

    /**
     * Attempt to claim an event_id for processing.
     *
     * @param string $eventId
     * @param int    $ttlSeconds
     */
    public function remember($eventId, $ttlSeconds): bool;

    /**
     * Return true ONLY after commit() succeeded for this event_id.
     *
     * @param string $eventId
     */
    public function isCommitted($eventId): bool;

    /**
     * Permanently mark event_id as processed after handler completion.
     */
    public function commit(string $eventId, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): void;

    /**
     * Release any in-flight lock/claim for event_id without committing.
     */
    public function release(string $eventId): void;
}
