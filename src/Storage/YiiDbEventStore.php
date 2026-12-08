<?php

declare(strict_types=1);

namespace Paymos\Yii2\Storage;

use Paymos\Yii2\Contracts\EventStoreInterface;
use yii\base\BaseObject;
use yii\base\InvalidConfigException;
use yii\db\Connection;
use yii\db\IntegrityException;
use yii\di\Instance;

/**
 * Durable commit-aware Paymos webhook event store backed by a Yii2 DB connection.
 *
 * Extends `yii\base\BaseObject` with configurable public properties (`$db`, `$tableName`,
 * `$staleClaimSeconds`, `$clock`) and avoids concrete Yii2 class constructor type hints so
 * Yii2 DI cleanly resolves the configured `'db'` application component.
 *
 * Recommended table schema (`{{%paymos_webhook_events}}`):
 *   - `event_id`     VARCHAR(128) PRIMARY KEY
 *   - `status`       VARCHAR(16)  NOT NULL  ('in_progress' | 'committed')
 *   - `created_at`   INTEGER      NOT NULL
 *   - `committed_at` INTEGER      NULL
 *   - `expires_at`   INTEGER      NOT NULL
 *
 * Only `yii\db\IntegrityException` is treated as a primary-key contention conflict; real
 * database outages propagate cleanly. Per-claim ownership (`created_at`) ensures a slow
 * worker can never release another worker's newer active claim.
 */
final class YiiDbEventStore extends BaseObject implements EventStoreInterface
{
    public const DEFAULT_TABLE = '{{%paymos_webhook_events}}';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMMITTED = 'committed';
    public const DEFAULT_STALE_CLAIM_SECONDS = 300;

    private const TABLE_NAME_REGEX = '/\A(?:\{\{%?[A-Za-z0-9_]+\}\}|[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)?)\z/';

    /** @var Connection|string|array<string, mixed> Yii2 DB component ID, config array, or instance. */
    public mixed $db = 'db';

    public string $tableName = self::DEFAULT_TABLE;
    public int $staleClaimSeconds = self::DEFAULT_STALE_CLAIM_SECONDS;

    /** @var callable|null */
    public mixed $clock = null;

    private ?Connection $resolvedDb = null;

    /** @var array<string, int> normalizedEventId => claimedAtUnix owned by this worker instance */
    private array $ownedClaims = [];

    /**
     * Supports Yii2 DI `Container::build()` (`Configurable` last-parameter `$config`),
     * direct config arrays (`new YiiDbEventStore(['db' => 'db', ...])`), zero-arg instantiation,
     * and positional calls (`new YiiDbEventStore($db, $tableName, $staleClaimSeconds, $clock)`).
     *
     * @param array<string, mixed> $config
     */
    public function __construct(
        mixed $dbOrConfig = [],
        ?string $tableName = null,
        ?int $staleClaimSeconds = null,
        ?callable $clock = null,
        array $config = []
    ) {
        if ($dbOrConfig === [] && $tableName === null && $staleClaimSeconds === null && $clock === null) {
            parent::__construct($config);

            return;
        }

        if (
            is_array($dbOrConfig)
            && !isset($dbOrConfig['class'])
            && $tableName === null
            && $staleClaimSeconds === null
            && $clock === null
            && $config === []
        ) {
            parent::__construct($dbOrConfig);

            return;
        }

        $this->db = $dbOrConfig;
        if ($tableName !== null) {
            $this->tableName = $tableName;
        }
        if ($staleClaimSeconds !== null) {
            $this->staleClaimSeconds = $staleClaimSeconds;
        }
        if ($clock !== null) {
            $this->clock = $clock;
        }
        parent::__construct($config);
    }

    /**
     * @throws InvalidConfigException
     */
    public function init(): void
    {
        parent::init();

        $this->tableName = trim($this->tableName);
        if (preg_match(self::TABLE_NAME_REGEX, $this->tableName) !== 1) {
            throw new InvalidConfigException('YiiDbEventStore::$tableName contains an invalid SQL table identifier.');
        }

        $this->staleClaimSeconds = max(30, $this->staleClaimSeconds);

        if ($this->clock !== null && !is_callable($this->clock)) {
            throw new InvalidConfigException('YiiDbEventStore::$clock must be null or callable.');
        }
    }

    public function getTableName(): string
    {
        return $this->tableName;
    }

    /**
     * Normalize event_id so identifiers exceeding 128 bytes are deterministically hashed
     * (`sha256:<hex>`, 71 bytes) instead of failing claims with infinite HTTP 409 loops.
     */
    public static function normalizeEventId(string $eventId): string
    {
        $id = trim($eventId);
        if ($id === '') {
            return '';
        }

        if (strlen($id) > 128) {
            return 'sha256:' . hash('sha256', $id);
        }

        return $id;
    }

    public function remember($eventId, $ttlSeconds): bool
    {
        $key = self::normalizeEventId((string) $eventId);
        if ($key === '') {
            return false;
        }

        $db = $this->resolveDb();
        $now = $this->now();
        $expiresAt = $now + max(1, (int) $ttlSeconds);
        $staleBefore = $now - $this->staleClaimSeconds;

        // Reap an expired committed row or an abandoned crashed in_progress claim for this event_id.
        $db->createCommand()
            ->delete(
                $this->tableName,
                [
                    'and',
                    ['event_id' => $key],
                    [
                        'or',
                        ['and', ['status' => self::STATUS_IN_PROGRESS], ['<=', 'created_at', $staleBefore]],
                        ['and', ['status' => self::STATUS_COMMITTED], ['<=', 'expires_at', $now]],
                    ],
                ]
            )
            ->execute();

        try {
            $db->createCommand()
                ->insert($this->tableName, [
                    'event_id' => $key,
                    'status' => self::STATUS_IN_PROGRESS,
                    'created_at' => $now,
                    'committed_at' => null,
                    'expires_at' => $expiresAt,
                ])
                ->execute();

            $this->ownedClaims[$key] = $now;

            return true;
        } catch (IntegrityException) {
            // Unique primary-key conflict: another worker owns in_progress or event is already committed.
            return false;
        }
    }

    public function isCommitted($eventId): bool
    {
        $key = self::normalizeEventId((string) $eventId);
        if ($key === '') {
            return false;
        }

        $db = $this->resolveDb();
        $now = $this->now();
        $quotedTable = $db->quoteTableName($this->tableName);

        $row = $db->createCommand(
            "SELECT status, expires_at FROM {$quotedTable} WHERE event_id = :event_id",
            [':event_id' => $key]
        )->queryOne();

        if (!is_array($row)) {
            return false;
        }

        return ($row['status'] ?? null) === self::STATUS_COMMITTED
            && (int) ($row['expires_at'] ?? 0) > $now;
    }

    public function commit(string $eventId, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): void
    {
        $key = self::normalizeEventId($eventId);
        if ($key === '') {
            return;
        }

        $db = $this->resolveDb();
        $now = $this->now();
        $expiresAt = $now + max(1, $ttlSeconds);

        $updated = $db->createCommand()
            ->update(
                $this->tableName,
                [
                    'status' => self::STATUS_COMMITTED,
                    'committed_at' => $now,
                    'expires_at' => $expiresAt,
                ],
                ['event_id' => $key]
            )
            ->execute();

        if ($updated === 0) {
            try {
                $db->createCommand()
                    ->insert($this->tableName, [
                        'event_id' => $key,
                        'status' => self::STATUS_COMMITTED,
                        'created_at' => $now,
                        'committed_at' => $now,
                        'expires_at' => $expiresAt,
                    ])
                    ->execute();
            } catch (IntegrityException) {
                // Already inserted concurrently.
            }
        }

        unset($this->ownedClaims[$key]);
    }

    public function release(string $eventId): void
    {
        $key = self::normalizeEventId($eventId);
        if ($key === '' || !isset($this->ownedClaims[$key])) {
            return;
        }

        $claimedAt = $this->ownedClaims[$key];
        unset($this->ownedClaims[$key]);

        $this->resolveDb()
            ->createCommand()
            ->delete($this->tableName, [
                'event_id' => $key,
                'status' => self::STATUS_IN_PROGRESS,
                'created_at' => $claimedAt,
            ])
            ->execute();
    }

    private function now(): int
    {
        if (is_callable($this->clock)) {
            return (int) ($this->clock)();
        }

        return time();
    }

    /**
     * @throws InvalidConfigException
     */
    private function resolveDb(): Connection
    {
        if ($this->resolvedDb === null) {
            /** @var Connection $instance */
            $instance = Instance::ensure($this->db, Connection::class);
            $this->resolvedDb = $instance;
        }

        return $this->resolvedDb;
    }
}
