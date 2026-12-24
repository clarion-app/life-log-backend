<?php

namespace Tests\Integration\Upgrade;

use Carbon\CarbonImmutable;
use ClarionApp\LifeLogBackend\Contracts\FailureKind;
use ClarionApp\LifeLogBackend\Exceptions\HealthServiceFailure;
use ClarionApp\LifeLogBackend\External\HealthServiceRegistry;
use ClarionApp\LifeLogBackend\Models\AccountAuthorization;
use ClarionApp\LifeLogBackend\Models\ConnectedAccount;
use ClarionApp\LifeLogBackend\Models\ServiceCredential;
use ClarionApp\LifeLogBackend\Sync\RequestBudget;
use ClarionApp\LifeLogBackend\Sync\SyncLock;
use ClarionApp\LifeLogBackend\Sync\TokenRefreshCoordinator;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\FileStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Tests\Support\AnsweringGoogleTransport;
use Tests\Support\UpgradeTestCase;

/**
 * What the package keeps in the cache to coordinate work, on the stores
 * nodes use (database, file): the per-account sync lock (non-blocking,
 * lapsing at sync_lock_seconds), the token refresh lock (a second caller
 * waits up to token_refresh_wait_seconds and reuses the first caller's
 * result, or gives up with ServiceUnavailable; the lock lapses at
 * token_refresh_lock_seconds) and the request budget (minute and day
 * counters with TTLs of 120 s and 48 h, added before they are incremented,
 * the minute rolled back when the day refuses, the incremental reserve
 * backfill cannot use). Locks and keys are reached through the store's own
 * API, so each line's prefix and lock naming apply. Waiting is faked
 * (Sleep::fake with the clock moved), never real.
 */
class CacheCoordinationTest extends UpgradeTestCase
{
    private const ACCOUNT = '4d5e6f7a-8b9c-4d0e-9f1a-2b3c4d5e6f7a';

    private ?string $cacheDirectory = null;

    /** @var list<int> milliseconds of each faked sleep */
    private array $sleeps = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.stores.database' => [
            'driver' => 'database',
            'connection' => null,
            'table' => 'cache',
            'lock_connection' => null,
            'lock_table' => 'cache_locks',
        ]]);
        $this->cacheDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'life-log-coordination-'.bin2hex(random_bytes(6));
        config(['cache.stores.file' => [
            'driver' => 'file',
            'path' => $this->cacheDirectory,
            'lock_path' => $this->cacheDirectory,
        ]]);

        $this->freezeCaptureClock();
        Sleep::fake(syncWithCarbon: true);
        Sleep::whenFakingSleep(function ($duration) {
            $this->sleeps[] = (int) $duration->totalMilliseconds;
            // The clock the package reads is moved with the sleep.
            CarbonImmutable::setTestNow(\Illuminate\Support\Carbon::now()->toImmutable());
        });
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

    /** Whether the lock $name is free: taken and given back if it is. */
    private function lockIsFree(string $name): bool
    {
        $lock = Cache::lock($name);
        if (! $lock->get()) {
            return false;
        }
        $lock->release();

        return true;
    }

    // ------------------------------------------------------------------
    // SyncLock
    // ------------------------------------------------------------------

    #[Test]
    #[DataProvider('stores')]
    public function the_sync_lock_skips_while_held_and_is_released_after_a_run(string $store, string $class): void
    {
        $this->useStore($store, $class);
        $locks = $this->app->make(SyncLock::class);

        $other = Cache::lock('life-log:sync:'.self::ACCOUNT, 900);
        $this->assertTrue($other->get(), 'premise: another run holds the account\'s sync lock');

        $ran = false;
        $this->assertNull($locks->attempt(self::ACCOUNT, function () use (&$ran) {
            $ran = true;

            return 'ran';
        }), 'a held lock: attempt() answers null');
        $this->assertFalse($ran, 'and does not run');
        $this->assertSame([], $this->sleeps, 'and does not wait');

        $other->release();
        $this->assertSame('ran', $locks->attempt(self::ACCOUNT, fn () => 'ran'), 'a free lock: the run happens');
        $this->assertTrue($this->lockIsFree('life-log:sync:'.self::ACCOUNT), 'and the lock is released after it');
    }

    #[Test]
    #[DataProvider('stores')]
    public function the_sync_lock_lapses_at_sync_lock_seconds(string $store, string $class): void
    {
        $this->useStore($store, $class);

        $seen = [];
        $this->app->make(SyncLock::class)->attempt(self::ACCOUNT, function () use (&$seen) {
            // A run that outlives its lock (the process stalled or died).
            $this->tickClock(899);
            $seen[899] = $this->lockIsFree('life-log:sync:'.self::ACCOUNT);
            $this->tickClock(1);
            $seen[900] = $this->lockIsFree('life-log:sync:'.self::ACCOUNT);
        });

        $this->assertSame([899 => false, 900 => true], $seen, 'held at 899 s, free at 900 s (life-log.sync_lock_seconds)');
    }

    // ------------------------------------------------------------------
    // TokenRefreshCoordinator
    // ------------------------------------------------------------------

    /** A Google account whose stored token has expired, its credential stored. */
    private function expiredAccount(): ConnectedAccount
    {
        $this->seedPeople();
        ServiceCredential::create([
            'external_service' => 'google-health',
            'client_id' => 'upgrade-client-id',
            'client_secret' => 'upgrade-client-secret',
            'redirect_uri' => 'https://life-log.example.test/callback',
            'secret_updated_at' => now(),
        ]);
        DB::table('life_log_connected_accounts')->insert([
            'id' => self::ACCOUNT,
            'user_id' => self::USER_ID,
            'external_service' => 'google-health',
            'sync_state' => 'normal',
            'connected_at' => '2026-12-01 00:00:00',
            'created_at' => '2026-12-01 00:00:00',
            'updated_at' => '2026-12-01 00:00:00',
        ]);
        AccountAuthorization::create([
            'connected_account_id' => self::ACCOUNT,
            'access_token' => 'old-access-token',
            'refresh_token' => 'old-refresh-token',
            'expires_at' => now()->subMinute(),
            'credential_version' => 1,
        ]);

        return ConnectedAccount::query()->findOrFail(self::ACCOUNT);
    }

    #[Test]
    #[DataProvider('stores')]
    public function a_second_refresh_waits_for_the_first_and_reuses_its_result(string $store, string $class): void
    {
        $this->useStore($store, $class);
        config(['life-log.token_refresh_wait_seconds' => 2]);
        $account = $this->expiredAccount();
        $service = $this->app->make(HealthServiceRegistry::class)->resolve('google-health');

        $first = Cache::lock('life-log:token-refresh:'.self::ACCOUNT, 30);
        $this->assertTrue($first->get(), 'premise: another caller is refreshing this account');

        // The other caller finishes during the third wait: it stores the
        // renewed token and lets the lock go.
        $renewedUntil = CarbonImmutable::parse('2026-12-23 13:34:56', 'UTC');
        Sleep::whenFakingSleep(function () use ($first, $renewedUntil) {
            if (count($this->sleeps) === 3) {
                AccountAuthorization::query()->where('connected_account_id', self::ACCOUNT)->first()
                    ->forceFill(['access_token' => 'renewed-by-the-first-caller', 'expires_at' => $renewedUntil])->save();
                $first->release();
            }
        });
        $this->google->take();

        $result = $this->app->make(TokenRefreshCoordinator::class)->renew($account, $service);

        $this->assertTrue($result->renewed, 'the second caller answers renewed');
        $this->assertSame($renewedUntil->format('Y-m-d H:i:s'), $result->expiresAt?->format('Y-m-d H:i:s'), 'with the first caller\'s expiry');
        $this->assertSame([], $this->google->take(), 'and makes no token request of its own');
        $this->assertSame([250, 250, 250], $this->sleeps, 'it waited three 250 ms polls');
        $this->assertTrue($this->lockIsFree('life-log:token-refresh:'.self::ACCOUNT), 'and released the lock');
    }

    #[Test]
    #[DataProvider('stores')]
    public function a_second_refresh_gives_up_after_the_wait_with_service_unavailable(string $store, string $class): void
    {
        $this->useStore($store, $class);
        config(['life-log.token_refresh_wait_seconds' => 2]);
        $account = $this->expiredAccount();
        $service = $this->app->make(HealthServiceRegistry::class)->resolve('google-health');

        $first = Cache::lock('life-log:token-refresh:'.self::ACCOUNT, 30);
        $this->assertTrue($first->get(), 'premise: another caller is refreshing this account and never finishes');
        $this->google->take();

        try {
            $this->app->make(TokenRefreshCoordinator::class)->renew($account, $service);
            $this->fail('the second caller gives up');
        } catch (HealthServiceFailure $failure) {
            $this->assertSame(FailureKind::ServiceUnavailable, $failure->kind, 'with ServiceUnavailable');
            $this->assertSame('Timed out waiting for another token refresh to finish for this account.', $failure->getMessage());
        }

        $this->assertSame(array_fill(0, 7, 250), $this->sleeps, 'after seven 250 ms polls: the 2 s window less the poll it does not take');
        $this->assertSame([], $this->google->take(), 'and makes no token request');
    }

    #[Test]
    #[DataProvider('stores')]
    public function the_refresh_lock_lapses_at_token_refresh_lock_seconds(string $store, string $class): void
    {
        $this->useStore($store, $class);
        $account = $this->expiredAccount();
        $service = $this->app->make(HealthServiceRegistry::class)->resolve('google-health');

        $seen = [];
        $this->google->answerWith(function (RequestInterface $request) use (&$seen) {
            // The token request is made while the coordinator holds the lock.
            $this->tickClock(29);
            $seen[29] = $this->lockIsFree('life-log:token-refresh:'.self::ACCOUNT);
            $this->tickClock(1);
            $seen[30] = $this->lockIsFree('life-log:token-refresh:'.self::ACCOUNT);

            return AnsweringGoogleTransport::defaultAnswer($request);
        });

        $result = $this->app->make(TokenRefreshCoordinator::class)->renew($account, $service);

        $this->assertTrue($result->renewed, 'premise: the coordinator refreshed the token itself');
        $this->assertSame([29 => false, 30 => true], $seen, 'held at 29 s, free at 30 s (life-log.token_refresh_lock_seconds)');
    }

    // ------------------------------------------------------------------
    // RequestBudget
    // ------------------------------------------------------------------

    private static function minuteKey(CarbonImmutable $at): string
    {
        return 'life-log:budget:google-health:min:'.$at->format('YmdHi');
    }

    private static function dayKey(CarbonImmutable $at): string
    {
        return 'life-log:budget:google-health:day:'.$at->format('Ymd');
    }

    #[Test]
    #[DataProvider('stores')]
    public function the_budget_counters_live_120_seconds_and_48_hours_from_their_first_use(string $store, string $class): void
    {
        $this->useStore($store, $class);
        $budget = $this->app->make(RequestBudget::class);
        $start = CarbonImmutable::now();

        $this->assertTrue($budget->reserveIncremental('google-health', 1), 'premise: the first request is granted');
        $this->tickClock(3);
        $this->assertTrue($budget->reserveIncremental('google-health', 2), 'premise: a second reservation in the same minute is granted');

        $this->assertSame(3, (int) Cache::get(self::minuteKey($start)), 'the minute counter adds both reservations');
        $this->assertSame(3, (int) Cache::get(self::dayKey($start)), 'the day counter adds both reservations');
        $this->assertSame(99997, $budget->remaining('google-health'), 'and the minute\'s remaining budget is the ceiling less them');

        // The counter's lifetime is set by the first add and kept by the
        // increments that follow it.
        $this->freezeClockAt($start->addSeconds(119)->format('Y-m-d H:i:s'));
        $this->assertSame(3, (int) Cache::get(self::minuteKey($start)), 'the minute counter is kept at 119 s');
        $this->freezeClockAt($start->addSeconds(120)->format('Y-m-d H:i:s'));
        $this->assertNull(Cache::get(self::minuteKey($start)), 'and gone at 120 s');

        $this->freezeClockAt($start->addHours(48)->subSecond()->format('Y-m-d H:i:s'));
        $this->assertSame(3, (int) Cache::get(self::dayKey($start)), 'the day counter is kept until 48 h');
        $this->freezeClockAt($start->addHours(48)->format('Y-m-d H:i:s'));
        $this->assertNull(Cache::get(self::dayKey($start)), 'and gone at 48 h');
    }

    #[Test]
    #[DataProvider('stores')]
    public function a_day_refusal_after_the_minute_was_counted_takes_the_minute_back(string $store, string $class): void
    {
        $this->useStore($store, $class);
        config(['life-log.budget.per_day' => 10]);
        $budget = $this->app->make(RequestBudget::class);
        $now = CarbonImmutable::now();
        Cache::put(self::dayKey($now), 9, 3600);

        // Another worker spends the day's last request between this
        // reservation's check and its increment of the day counter.
        $dayReads = 0;
        Event::listen(RetrievingKey::class, function (RetrievingKey $event) use (&$dayReads, $now) {
            if ($event->key === self::dayKey($now) && ++$dayReads === 2) {
                Cache::increment(self::dayKey($now));
            }
        });

        $this->assertFalse($budget->reserveIncremental('google-health', 1), 'the reservation is refused');
        $this->assertSame(2, $dayReads, 'premise: the day counter was read for the check and again before its increment');
        $this->assertSame(0, (int) Cache::get(self::minuteKey($now)), 'the minute increment is taken back');
        $this->assertSame(10, (int) Cache::get(self::dayKey($now)), 'the day counter holds the other worker\'s request only');
    }

    #[Test]
    #[DataProvider('stores')]
    public function backfill_cannot_spend_the_incremental_reserve(string $store, string $class): void
    {
        $this->useStore($store, $class);
        config(['life-log.budget.per_minute' => 10, 'life-log.budget.incremental_reserve' => 4]);
        $budget = $this->app->make(RequestBudget::class);

        $granted = [];
        for ($i = 0; $i < 7; $i++) {
            $granted[] = $budget->reserveBackfill('google-health', 1);
        }
        $this->assertSame([true, true, true, true, true, true, false], $granted, 'backfill gets 6 of 10, the 4 reserved left');

        $incremental = [];
        for ($i = 0; $i < 5; $i++) {
            $incremental[] = $budget->reserveIncremental('google-health', 1);
        }
        $this->assertSame([true, true, true, true, false], $incremental, 'incremental syncs get the 4 reserved and no more');
        $this->assertSame(10, (int) Cache::get(self::minuteKey(CarbonImmutable::now())), 'the minute counter is at the ceiling');
    }
}
