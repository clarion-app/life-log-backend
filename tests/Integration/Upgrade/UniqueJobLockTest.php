<?php

namespace Tests\Integration\Upgrade;

use ClarionApp\LifeLogBackend\Jobs\BackfillConnectedAccountJob;
use ClarionApp\LifeLogBackend\Jobs\SyncConnectedAccountJob;
use ClarionApp\LifeLogBackend\Sync\SyncTrigger;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\FileStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UpgradeTestCase;

/**
 * The two per-account jobs are unique per account, on the stores nodes use:
 * a second dispatch while the first is queued or running is dropped; the
 * lock is the framework's unique-job lock under the store's own prefix;
 * with no uniqueFor, a lock a dead worker never released stays until the
 * database store's default lock timeout (86 400 s) and forever on the file
 * store; a worker that runs the job releases it. The queued payload
 * carries the package's own fields, and the two sweeps delay each account's
 * job by its crc32 jitter (the commands set the delay, not the jobs).
 *
 * The database queue and cache tables are declared by UpgradeTestCase on
 * the in-memory database; the file store lives in a fresh temporary
 * directory, removed afterwards.
 */
class UniqueJobLockTest extends UpgradeTestCase
{
    private const ACCOUNT = '1f2e3d4c-5b6a-4978-8695-a4b3c2d1e0f9';
    private const OTHER_ACCOUNT = '2a3b4c5d-6e7f-4809-9a1b-2c3d4e5f6a7b';
    private const THIRD_ACCOUNT = '3c4d5e6f-7a8b-4c9d-8e0f-1a2b3c4d5e6f';

    private ?string $cacheDirectory = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);
        config(['cache.stores.database' => [
            'driver' => 'database',
            'connection' => null,
            'table' => 'cache',
            'lock_connection' => null,
            'lock_table' => 'cache_locks',
        ]]);
        $this->cacheDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'life-log-unique-'.bin2hex(random_bytes(6));
        config(['cache.stores.file' => [
            'driver' => 'file',
            'path' => $this->cacheDirectory,
            'lock_path' => $this->cacheDirectory,
        ]]);

        $this->freezeCaptureClock();
        $this->seedPeople();
        // Three people's Google accounts, none with a stored authorisation,
        // so a job that runs fails at its first fetch without a request.
        foreach ([self::ACCOUNT, self::OTHER_ACCOUNT, self::THIRD_ACCOUNT] as $i => $id) {
            DB::table('life_log_connected_accounts')->insert([
                'id' => $id,
                'user_id' => sprintf('0000000%d-0000-4000-8000-000000000000', $i + 1),
                'external_service' => 'google-health',
                'sync_state' => 'normal',
                'connected_at' => '2026-12-01 00:00:00',
                'created_at' => '2026-12-01 00:00:00',
                'updated_at' => '2026-12-01 00:00:00',
            ]);
        }
    }

    protected function tearDown(): void
    {
        if ($this->cacheDirectory !== null && is_dir($this->cacheDirectory)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->cacheDirectory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->cacheDirectory);
        }
        parent::tearDown();
    }

    public static function stores(): array
    {
        return ['database' => ['database', DatabaseStore::class], 'file' => ['file', FileStore::class]];
    }

    private function useStore(string $store, string $class): void
    {
        config(['cache.default' => $store]);
        Cache::forgetDriver($store);
        $this->assertInstanceOf($class, Cache::store()->getStore(), "premise: the default cache store is the {$store} store");
    }

    private static function syncKey(string $account): string
    {
        return 'laravel_unique_job:'.SyncConnectedAccountJob::class.':'.$account;
    }

    private static function backfillKey(string $account): string
    {
        return 'laravel_unique_job:'.BackfillConnectedAccountJob::class.':backfill:'.$account;
    }

    /** @return list<array{display: string, account: string}> the queued jobs, oldest first */
    private function queued(): array
    {
        return DB::table('jobs')->orderBy('id')->get()->map(function ($row) {
            $payload = json_decode($row->payload, true);

            return [
                'display' => $payload['displayName'],
                'account' => unserialize($payload['data']['command'])->connectedAccountId,
            ];
        })->all();
    }

    private function lockIsFree(string $name): bool
    {
        $lock = Cache::lock($name);
        if (! $lock->get()) {
            return false;
        }
        $lock->release();

        return true;
    }

    #[Test]
    #[DataProvider('stores')]
    public function a_second_dispatch_for_the_same_account_is_dropped(string $store, string $class): void
    {
        $this->useStore($store, $class);

        SyncConnectedAccountJob::dispatch(self::ACCOUNT, SyncTrigger::Scheduled);
        SyncConnectedAccountJob::dispatch(self::ACCOUNT, SyncTrigger::OnDemand);
        BackfillConnectedAccountJob::dispatch(self::ACCOUNT);
        BackfillConnectedAccountJob::dispatch(self::ACCOUNT);
        SyncConnectedAccountJob::dispatch(self::OTHER_ACCOUNT, SyncTrigger::Scheduled);

        $this->assertSame([
            ['display' => SyncConnectedAccountJob::class, 'account' => self::ACCOUNT],
            ['display' => BackfillConnectedAccountJob::class, 'account' => self::ACCOUNT],
            ['display' => SyncConnectedAccountJob::class, 'account' => self::OTHER_ACCOUNT],
        ], $this->queued(), 'one sync and one backfill per account; the repeats are dropped');
    }

    #[Test]
    #[DataProvider('stores')]
    public function the_lock_is_the_unique_job_lock_under_the_store_prefix(string $store, string $class): void
    {
        $this->useStore($store, $class);

        SyncConnectedAccountJob::dispatch(self::ACCOUNT, SyncTrigger::Scheduled);
        BackfillConnectedAccountJob::dispatch(self::ACCOUNT);

        $this->assertFalse($this->lockIsFree(self::syncKey(self::ACCOUNT)), 'the sync job holds laravel_unique_job:<class>:<account id>');
        $this->assertFalse($this->lockIsFree(self::backfillKey(self::ACCOUNT)), 'the backfill job holds laravel_unique_job:<class>:backfill:<account id>');
        $this->assertTrue($this->lockIsFree(self::syncKey(self::OTHER_ACCOUNT)), 'another account\'s lock is free');

        if ($store === 'database') {
            $prefix = Cache::store('database')->getStore()->getPrefix();
            $this->assertSame(
                [$prefix.self::syncKey(self::ACCOUNT), $prefix.self::backfillKey(self::ACCOUNT)],
                DB::table('cache_locks')->orderByRaw('rowid')->pluck('key')->all(),
                'the database store keeps the two locks under its own prefix'
            );
        }
    }

    #[Test]
    public function a_lock_a_dead_worker_left_frees_86400_seconds_later_on_the_database_store(): void
    {
        $this->useStore('database', DatabaseStore::class);

        SyncConnectedAccountJob::dispatch(self::ACCOUNT, SyncTrigger::Scheduled);
        BackfillConnectedAccountJob::dispatch(self::ACCOUNT);
        // A worker took both and died: the rows are gone, the locks stay.
        DB::table('jobs')->delete();

        $this->tickClock(86399);
        SyncConnectedAccountJob::dispatch(self::ACCOUNT, SyncTrigger::Scheduled);
        BackfillConnectedAccountJob::dispatch(self::ACCOUNT);
        $this->assertSame([], $this->queued(), 'still held 86 399 s after it was taken');

        $this->tickClock(1);
        SyncConnectedAccountJob::dispatch(self::ACCOUNT, SyncTrigger::Scheduled);
        BackfillConnectedAccountJob::dispatch(self::ACCOUNT);
        $this->assertSame([
            ['display' => SyncConnectedAccountJob::class, 'account' => self::ACCOUNT],
            ['display' => BackfillConnectedAccountJob::class, 'account' => self::ACCOUNT],
        ], $this->queued(), 'free 86 400 s after it was taken: the next dispatch is queued');
    }

    #[Test]
    public function a_lock_a_dead_worker_left_is_never_freed_on_the_file_store(): void
    {
        $this->useStore('file', FileStore::class);

        SyncConnectedAccountJob::dispatch(self::ACCOUNT, SyncTrigger::Scheduled);
        BackfillConnectedAccountJob::dispatch(self::ACCOUNT);
        DB::table('jobs')->delete();

        foreach ([86400, 86400 * 365 * 10] as $seconds) {
            $this->tickClock($seconds);
            SyncConnectedAccountJob::dispatch(self::ACCOUNT, SyncTrigger::Scheduled);
            BackfillConnectedAccountJob::dispatch(self::ACCOUNT);
            $this->assertSame([], $this->queued(), "still held {$seconds} s later");
        }
        $this->assertFalse($this->lockIsFree(self::syncKey(self::ACCOUNT)), 'the sync lock is still held');
        $this->assertFalse($this->lockIsFree(self::backfillKey(self::ACCOUNT)), 'the backfill lock is still held');
    }

    #[Test]
    #[DataProvider('stores')]
    public function a_worker_runs_each_job_and_releases_its_lock(string $store, string $class): void
    {
        $this->useStore($store, $class);

        SyncConnectedAccountJob::dispatch(self::ACCOUNT, SyncTrigger::Scheduled);
        BackfillConnectedAccountJob::dispatch(self::ACCOUNT);

        foreach ([1, 0] as $left) {
            $this->artisan('queue:work', [
                'connection' => 'database',
                '--once' => true,
                '--queue' => 'default',
                '--sleep' => 0,
                '--timeout' => 0,
                '--tries' => 1,
            ])->assertExitCode(0)->run();
            $this->assertSame($left, DB::table('jobs')->count(), 'the worker took one job');
        }

        $this->assertSame(
            ['scheduled', 'backfill'],
            DB::table('life_log_sync_attempts')->orderBy('id')->pluck('trigger')->all(),
            'both jobs ran: each recorded its attempt'
        );
        $this->assertTrue($this->lockIsFree(self::syncKey(self::ACCOUNT)), 'the sync lock was released');
        $this->assertTrue($this->lockIsFree(self::backfillKey(self::ACCOUNT)), 'the backfill lock was released');

        SyncConnectedAccountJob::dispatch(self::ACCOUNT, SyncTrigger::Scheduled);
        $this->assertCount(1, $this->queued(), 'the next dispatch is queued');
    }

    #[Test]
    public function the_queued_payload_carries_the_package_fields(): void
    {
        $this->useStore('database', DatabaseStore::class);

        SyncConnectedAccountJob::dispatch(self::ACCOUNT, SyncTrigger::Scheduled);
        BackfillConnectedAccountJob::dispatch(self::OTHER_ACCOUNT);
        BackfillConnectedAccountJob::dispatch(self::THIRD_ACCOUNT, 'steps');

        $rows = DB::table('jobs')->orderBy('id')->get()->all();
        $this->assertCount(3, $rows, 'premise: three jobs queued');

        $expected = [
            [SyncConnectedAccountJob::class, 1, 600, ['connectedAccountId' => self::ACCOUNT, 'trigger' => SyncTrigger::Scheduled, 'tries' => 1, 'timeout' => 600]],
            [BackfillConnectedAccountJob::class, 1, 1200, ['connectedAccountId' => self::OTHER_ACCOUNT, 'type' => null, 'tries' => 1, 'timeout' => 1200]],
            [BackfillConnectedAccountJob::class, 1, 1200, ['connectedAccountId' => self::THIRD_ACCOUNT, 'type' => 'steps', 'tries' => 1, 'timeout' => 1200]],
        ];
        foreach ($rows as $i => $row) {
            [$class, $maxTries, $timeout, $fields] = $expected[$i];
            $payload = json_decode($row->payload, true);
            $this->assertSame('default', $row->queue, "{$class} goes to the default queue");
            $this->assertSame($class, $payload['displayName']);
            $this->assertSame($maxTries, $payload['maxTries'], "{$class} is tried once");
            $this->assertSame($timeout, $payload['timeout'], "{$class} times out after {$timeout} s");

            $command = unserialize($payload['data']['command']);
            $this->assertInstanceOf($class, $command);
            // Declared by the job class itself, not by the framework traits
            // it uses (whose fields may differ between lines).
            $fromTraits = [];
            foreach (class_uses_recursive($class) as $trait) {
                foreach ((new \ReflectionClass($trait))->getProperties() as $property) {
                    $fromTraits[] = $property->getName();
                }
            }
            $own = [];
            foreach ((new \ReflectionClass($class))->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() === $class && ! $property->isStatic() && ! in_array($property->getName(), $fromTraits, true)) {
                    $own[$property->getName()] = $property->getValue($command);
                }
            }
            ksort($own);
            ksort($fields);
            $this->assertSame($fields, $own, "{$class} carries the package's own fields");
        }
    }

    #[Test]
    public function the_sweeps_delay_each_job_by_its_crc32_jitter(): void
    {
        $this->useStore('database', DatabaseStore::class);
        $now = now()->getTimestamp();

        $this->artisan('life-log:sync-accounts')->assertExitCode(0);
        $this->assertSame(
            [self::ACCOUNT => 60, self::OTHER_ACCOUNT => 107, self::THIRD_ACCOUNT => 691],
            $this->delays($now, SyncConnectedAccountJob::class),
            'each sync job waits abs(crc32(id)) % 900 s, as on Laravel 11'
        );

        $this->artisan('life-log:backfill-accounts')->assertExitCode(0);
        $this->assertSame(
            [self::ACCOUNT => 360, self::OTHER_ACCOUNT => 107, self::THIRD_ACCOUNT => 91],
            $this->delays($now, BackfillConnectedAccountJob::class),
            'each backfill job waits abs(crc32(id)) % 600 s, as on Laravel 11'
        );
    }

    /** @return array<string, int> account id => available_at minus $now, for the queued $class jobs, by account id */
    private function delays(int $now, string $class): array
    {
        $delays = [];
        foreach (DB::table('jobs')->orderBy('id')->get() as $row) {
            $payload = json_decode($row->payload, true);
            if ($payload['displayName'] !== $class) {
                continue;
            }
            $delays[unserialize($payload['data']['command'])->connectedAccountId] = $row->available_at - $now;
        }
        ksort($delays);

        return $delays;
    }
}
