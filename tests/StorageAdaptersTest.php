<?php

declare(strict_types=1);

namespace Paymos\Yii2\Tests;

use Paymos\Yii2\Contracts\EventStoreInterface;
use Paymos\Yii2\Contracts\LockInterface;
use Paymos\Yii2\Storage\YiiCacheEventStore;
use Paymos\Yii2\Storage\YiiDbEventStore;
use Paymos\Yii2\Storage\YiiMutexLock;
use Paymos\Yii2\Tests\Doubles\FakeDbConnection;
use Paymos\Yii2\Tests\Doubles\InMemoryYiiMutex;
use PHPUnit\Framework\TestCase;
use yii\base\InvalidConfigException;
use yii\caching\ArrayCache;
use yii\db\Exception as DbException;
use yii\di\Instance;

final class StorageAdaptersTest extends TestCase
{
    public function testYiiCacheEventStoreAndYiiMutexLockCommitAwareBehavior(): void
    {
        $cache = new ArrayCache();
        $mutex = new InMemoryYiiMutex();
        $lock = new YiiMutexLock($mutex);
        $store = new YiiCacheEventStore($cache, $lock);

        // Claim acquires mutex without committing
        $this->assertTrue($store->remember('evt_cache_1', 3600));
        $this->assertFalse($store->isCommitted('evt_cache_1'));

        // Concurrent worker gets false while lock held, and isCommitted is still false (-> 409)
        $this->assertFalse($store->remember('evt_cache_1', 3600));
        $this->assertFalse($store->isCommitted('evt_cache_1'));

        // Transient failure releases lock without committing -> retry succeeds!
        $store->release('evt_cache_1');
        $this->assertTrue($store->remember('evt_cache_1', 3600));

        // M3: Commit stores string '1' (compatible with Redis Cache::$serializer = false)
        $store->commit('evt_cache_1', 3600);
        $store->release('evt_cache_1');
        $this->assertSame('1', $cache->get(YiiCacheEventStore::cacheKey('evt_cache_1')));
        $this->assertTrue($store->isCommitted('evt_cache_1'));
        $this->assertFalse($store->remember('evt_cache_1', 3600));

        // Legacy boolean true cache value is also recognized
        $cache->set(YiiCacheEventStore::cacheKey('evt_legacy_bool'), true, 3600);
        $this->assertTrue($store->isCommitted('evt_legacy_bool'));
    }

    public function testYiiDbEventStoreCommitAwareAndStaleClaimRecovery(): void
    {
        $now = 1700000000;
        $db = new FakeDbConnection();
        $store = new YiiDbEventStore($db, '{{%paymos_webhook_events}}', 300, static function () use (&$now): int {
            return $now;
        });

        // Claim inserts in_progress row
        $this->assertTrue($store->remember('evt_db_1', 3600));
        $this->assertFalse($store->isCommitted('evt_db_1'));

        // Concurrent claim fails with IntegrityException while not committed
        $this->assertFalse($store->remember('evt_db_1', 3600));
        $this->assertFalse($store->isCommitted('evt_db_1'));

        // Release deletes owned uncommitted in_progress row so retry succeeds
        $store->release('evt_db_1');
        $this->assertTrue($store->remember('evt_db_1', 3600));

        // Commit updates status to committed; release must NOT delete committed row
        $store->commit('evt_db_1', 3600);
        $store->release('evt_db_1');
        $this->assertTrue($store->isCommitted('evt_db_1'));
        $this->assertFalse($store->remember('evt_db_1', 3600));

        // Crashed worker stale in_progress claim is reaped after staleClaimSeconds
        $this->assertTrue($store->remember('evt_db_crash', 3600));
        $this->assertFalse($store->remember('evt_db_crash', 3600));
        $now += 301;
        $this->assertTrue($store->remember('evt_db_crash', 3600));
    }

    public function testC2InstanceEnsureSupportsClassNameAndConfigArrayWithoutBlankComponents(): void
    {
        // Class-name resolution via Yii DI container MUST keep component ID strings (never instantiate blank Connection/Mutex)
        $dbStoreByClass = Instance::ensure(YiiDbEventStore::class, EventStoreInterface::class);
        $this->assertTrue($dbStoreByClass instanceof YiiDbEventStore);
        $this->assertSame('db', $dbStoreByClass->db);

        $cacheStoreByClass = Instance::ensure(YiiCacheEventStore::class, EventStoreInterface::class);
        $this->assertTrue($cacheStoreByClass instanceof YiiCacheEventStore);
        $this->assertSame('cache', $cacheStoreByClass->cache);

        $mutexLockByClass = Instance::ensure(YiiMutexLock::class, LockInterface::class);
        $this->assertTrue($mutexLockByClass instanceof YiiMutexLock);
        $this->assertSame('mutex', $mutexLockByClass->mutex);

        // Config-array instantiation MUST configure public properties cleanly
        $fakeDb = new FakeDbConnection();
        $dbStoreByConfig = Instance::ensure([
            'class' => YiiDbEventStore::class,
            'db' => $fakeDb,
            'tableName' => '{{%custom_paymos_events}}',
            'staleClaimSeconds' => 120,
        ], EventStoreInterface::class);
        $this->assertTrue($dbStoreByConfig instanceof YiiDbEventStore);
        $this->assertSame($fakeDb, $dbStoreByConfig->db);
        $this->assertSame('{{%custom_paymos_events}}', $dbStoreByConfig->getTableName());
        $this->assertSame(120, $dbStoreByConfig->staleClaimSeconds);

        $cache = new ArrayCache();
        $mutex = new InMemoryYiiMutex();
        $mutexLockByConfig = Instance::ensure([
            'class' => YiiMutexLock::class,
            'mutex' => $mutex,
        ], LockInterface::class);
        $this->assertTrue($mutexLockByConfig instanceof YiiMutexLock);
        $this->assertTrue($mutexLockByConfig->acquire('cfg_lock'));
        $this->assertFalse($mutexLockByConfig->acquire('cfg_lock'));
        $this->assertTrue($mutexLockByConfig->release('cfg_lock'));

        $cacheStoreByConfig = Instance::ensure([
            'class' => YiiCacheEventStore::class,
            'cache' => $cache,
            'lock' => $mutexLockByConfig,
        ], EventStoreInterface::class);
        $this->assertTrue($cacheStoreByConfig instanceof YiiCacheEventStore);
        $this->assertSame($cache, $cacheStoreByConfig->cache);
        $this->assertSame($mutexLockByConfig, $cacheStoreByConfig->lock);
        $this->assertTrue($cacheStoreByConfig->remember('evt_cfg_1', 600));
        $cacheStoreByConfig->commit('evt_cfg_1', 600);
        $cacheStoreByConfig->release('evt_cfg_1');
        $this->assertTrue($cacheStoreByConfig->isCommitted('evt_cfg_1'));

        // Explicitly verify real Yii2 Configurable contract: last constructor parameter accepts array $config
        foreach ([YiiDbEventStore::class, YiiCacheEventStore::class] as $cls) {
            $ref = new \ReflectionClass($cls);
            $this->assertTrue($ref->implementsInterface(\yii\base\Configurable::class));
            $params = $ref->getConstructor()->getParameters();
            $last = $params[count($params) - 1];
            $this->assertSame('config', $last->getName());
            $this->assertTrue($last->isDefaultValueAvailable());
            $this->assertSame([], $last->getDefaultValue());
        }

        // Direct positional config array with 'class' key (for $cache / $db component itself) works cleanly
        $directClassCacheStore = new YiiCacheEventStore(['class' => ArrayCache::class]);
        $this->assertSame(['class' => ArrayCache::class], $directClassCacheStore->cache);
        $directClassDbStore = new YiiDbEventStore(['class' => FakeDbConnection::class]);
        $this->assertSame(['class' => FakeDbConnection::class], $directClassDbStore->db);
    }

    public function testNewL2YiiCacheEventStoreReleasesMutexIfSecondIsCommittedCheckThrows(): void
    {
        $mutex = new InMemoryYiiMutex();
        $lock = new YiiMutexLock($mutex);

        $flakyCache = new class extends ArrayCache {
            private int $getCalls = 0;

            public function get($key)
            {
                $this->getCalls++;
                if ($this->getCalls === 2) {
                    throw new \RuntimeException('Redis read timeout on second check');
                }

                return false;
            }
        };

        $store = new YiiCacheEventStore($flakyCache, $lock);
        $threw = false;
        try {
            $store->remember('evt_flaky_cache', 3600);
        } catch (\RuntimeException) {
            $threw = true;
        }
        $this->assertTrue($threw);
        $this->assertSame([], $mutex->locks, 'Mutex lock MUST be released when second isCommitted() throws');
    }

    public function testH2YiiDbEventStorePropagatesNonIntegrityDbOutageAndProtectsClaimOwnership(): void
    {
        $now = 1700000000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $db = new FakeDbConnection();
        $workerA = new YiiDbEventStore($db, '{{%paymos_webhook_events}}', 300, $clock);
        $workerB = new YiiDbEventStore($db, '{{%paymos_webhook_events}}', 300, $clock);

        // Worker A acquires claim at t=1700000000
        $this->assertTrue($workerA->remember('evt_own_1', 3600));

        // Worker B fails remember() and calling release() MUST NOT delete Worker A's claim
        $this->assertFalse($workerB->remember('evt_own_1', 3600));
        $workerB->release('evt_own_1');
        $this->assertFalse($workerB->remember('evt_own_1', 3600));

        // Stale claim reaped at t+301 by Worker B; slow Worker A's late release() MUST NOT delete Worker B's newer claim!
        $now += 301;
        $this->assertTrue($workerB->remember('evt_own_1', 3600));
        $workerA->release('evt_own_1');
        $this->assertArrayHasKey('evt_own_1', $db->rows);
        $this->assertSame($now, $db->rows['evt_own_1']['created_at']);

        // Non-integrity DB outage exception MUST propagate instead of being swallowed as duplicate
        $db->throwOnNextExecute = new DbException('Database connection lost');
        $this->expectException(DbException::class);
        $workerA->remember('evt_db_outage', 3600);
    }

    public function testM3YiiDbEventStoreNormalizesLongEventIdsAndValidatesTableName(): void
    {
        $db = new FakeDbConnection();
        $store = new YiiDbEventStore($db, '{{%paymos_webhook_events}}', 300, static fn (): int => 1700000000);

        $longEventId = 'evt_' . str_repeat('a', 200);
        $expectedKey = 'sha256:' . hash('sha256', $longEventId);
        $this->assertSame($expectedKey, YiiDbEventStore::normalizeEventId($longEventId));

        $this->assertTrue($store->remember($longEventId, 3600));
        $this->assertArrayHasKey($expectedKey, $db->rows);
        $store->commit($longEventId, 3600);
        $this->assertTrue($store->isCommitted($longEventId));
        $this->assertFalse($store->remember($longEventId, 3600));

        // Invalid SQL table identifier rejected
        $this->expectException(InvalidConfigException::class);
        new YiiDbEventStore(['db' => $db, 'tableName' => 'events; DROP TABLE users--']);
    }
}
