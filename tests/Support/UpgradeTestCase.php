<?php

namespace Tests\Support;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use ClarionApp\Backend\Models\User;
use ClarionApp\ContactsBackend\Models\Contact;
use ClarionApp\LifeLogBackend\Models\ConnectedAccount;
use ClarionApp\LifeLogBackend\Models\Entry;
use ClarionApp\LifeLogBackend\Models\HealthMetric;
use ClarionApp\LifeLogBackend\Models\HealthSession;
use ClarionApp\LifeLogBackend\Models\Location;
use ClarionApp\LifeLogBackend\Models\ServiceCredential;
use ClarionApp\MultiChain\Facades\MultiChain;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * Base of the upgrade pins and their fixture generator.
 *
 * Builds on the suite's own TestCase (SQLite :memory:, every table declared
 * by hand, no migration run), and adds: a fixed test application key, the
 * tables the existing tests never needed (locations, entries, contacts and
 * their pivots; the framework's jobs, cache and cache_locks for the
 * database queue and cache store pins), the six bridged models' data
 * streams, the package's life-log.* settings set explicitly, a second node's
 * database for replicated payloads, and AnsweringGoogleTransport bound
 * before anything resolves the Google client, so nothing reaches Google.
 */
abstract class UpgradeTestCase extends TestCase
{
    /** The package's route prefix (from composer.json extra.clarion.app-name). */
    public const PREFIX = '/api/clarion-app/life-log';

    /** A second node's database, for replicated payloads. */
    public const RECEIVER = 'receiver';

    /** The people the scenarios sign in as. */
    public const USER_ID = '5a0c7e1f-3b2d-4c6e-8f90-1a2b3c4d5e6f';
    public const OTHER_USER_ID = '7c2e9a3b-5d4f-4e80-9a12-3c4d5e6f7a8b';

    /** A contact the scenarios attach to entries and locations. */
    public const CONTACT_ID = '9e4a1c5d-7f6b-4a02-8c34-5e6f7a8b9c0d';

    /** The data stream each bridged model is registered to on a node. */
    public const STREAMS = [
        Location::class => 'life_log_locations',
        Entry::class => 'life_log_entries',
        HealthMetric::class => 'life_log_health_metrics',
        HealthSession::class => 'life_log_health_sessions',
        ConnectedAccount::class => 'life_log_connected_accounts',
        ServiceCredential::class => 'life_log_service_credentials',
    ];

    protected AnsweringGoogleTransport $google;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('app.key', UpgradeFixtures::APP_KEY);

        $app['config']->set('cache.default', 'array');

        $app['config']->set('queue.default', 'sync');
        $app['config']->set('queue.connections.database', [
            'driver' => 'database',
            'connection' => null,
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
            'after_commit' => false,
        ]);
        $app['config']->set('queue.connections.null', ['driver' => 'null']);
        $app['config']->set('queue.failed.driver', 'null');

        $app['config']->set('broadcasting.default', 'null');

        // The package's own defaults, set explicitly so no environment
        // variable of the machine running the suite changes them.
        $app['config']->set('life-log.sync_overlap_hours', 72);
        $app['config']->set('life-log.sync_backoff_minutes', [60, 240, 240, 240]);
        $app['config']->set('life-log.sync_max_consecutive_failures', 5);
        $app['config']->set('life-log.sync_max_pages_per_run', 200);
        $app['config']->set('life-log.sync_jitter_seconds', 900);
        $app['config']->set('life-log.backfill_jitter_seconds', 600);
        $app['config']->set('life-log.sync_lock_seconds', 900);
        $app['config']->set('life-log.sync_attempt_retention_days', 30);
        $app['config']->set('life-log.token_refresh_lock_seconds', 30);
        $app['config']->set('life-log.token_refresh_wait_seconds', 10);
        $app['config']->set('life-log.rollup_batch_size', 500);
        $app['config']->set('life-log.value_max', '999999999999.9999');
        $app['config']->set('life-log.raw_retention_days', 30);
        $app['config']->set('life-log.raw_session_retention_days', 30);
        $app['config']->set('life-log.google.aggregate_source', 'local_rollup');
        $app['config']->set('life-log.budget', [
            'per_minute' => 100000,
            'per_day' => 80000000,
            'incremental_reserve' => 5000,
            'max_requests_per_backfill_run' => 500,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Before anything resolves the OAuth flow or the Google service.
        $this->google = AnsweringGoogleTransport::bind($this->app);

        // A no-op chain, in case the bridge is turned on without a recorder.
        $this->app->instance('multichain', new RecordingPayloadMultiChain());
        MultiChain::clearResolvedInstance('multichain');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        Sleep::fake(false);
        parent::tearDown();
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        self::declareUpgradeTables();
    }

    /**
     * The tables the existing TestCase does not declare, column for column
     * as the package migrations (and contacts-backend's for contacts, the
     * framework's for jobs and the database cache store) declare them, and
     * the six data streams registered.
     */
    public static function declareUpgradeTables(): void
    {
        Schema::create('contacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('name');
            $table->enum('type', ['personal', 'business']);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('life_log_locations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->decimal('latitude', 10, 8);
            $table->decimal('longitude', 11, 8);
            $table->string('description')->nullable();
            $table->timestamp('visited_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        });

        Schema::create('life_log_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('title');
            $table->text('content');
            $table->timestamp('entry_date');
            $table->uuid('location_id')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('location_id')->references('id')->on('life_log_locations')->onDelete('set null');
        });

        Schema::create('life_log_contact_entry', function (Blueprint $table) {
            $table->uuid('contact_id');
            $table->uuid('entry_id');

            $table->foreign('contact_id')->references('id')->on('contacts')->onDelete('cascade');
            $table->foreign('entry_id')->references('id')->on('life_log_entries')->onDelete('cascade');

            $table->primary(['contact_id', 'entry_id']);
        });

        Schema::create('life_log_contact_location', function (Blueprint $table) {
            $table->uuid('contact_id');
            $table->uuid('location_id');

            $table->foreign('contact_id')->references('id')->on('contacts')->onDelete('cascade');
            $table->foreign('location_id')->references('id')->on('life_log_locations')->onDelete('cascade');

            $table->primary(['contact_id', 'location_id']);
        });

        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        Schema::create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        Schema::create('cache_locks', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration');
        });

        $rows = [];
        foreach (self::STREAMS as $class => $stream) {
            $rows[] = ['class_name' => $class, 'data_stream' => $stream];
        }
        DB::table('data_stream_registries')->insertOrIgnore($rows);
    }

    /** A second, empty node database on connection $name, every table declared. */
    protected function addNode(string $name): void
    {
        config(["database.connections.{$name}" => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]]);
        DB::purge($name);

        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection($name);
        try {
            $this->defineDatabaseMigrations();
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    /** Turn the bridge on with a recording stand-in in place of MultiChain. */
    protected function enableUpgradeBridge(): RecordingPayloadMultiChain
    {
        $recorder = new RecordingPayloadMultiChain();
        $this->app->instance('multichain', $recorder);
        // The facade caches the resolved instance.
        MultiChain::clearResolvedInstance('multichain');
        config(['eloquent-multichain-bridge.disabled' => false]);

        return $recorder;
    }

    protected function disableBridge(): void
    {
        config(['eloquent-multichain-bridge.disabled' => true]);
    }

    /**
     * The two people and the contact, written with the bridge off (the
     * user model is bridged too), on the default connection.
     */
    protected function seedPeople(): void
    {
        $disabled = config('eloquent-multichain-bridge.disabled');
        $this->disableBridge();
        try {
            foreach ([self::USER_ID => 'person@example.test', self::OTHER_USER_ID => 'other@example.test'] as $id => $email) {
                if (User::query()->whereKey($id)->exists()) {
                    continue;
                }
                $user = new User();
                $user->forceFill([
                    'id' => $id,
                    'name' => 'Test User',
                    'email' => $email,
                    'password' => 'not-a-real-password-hash',
                ])->save();
            }
            if (! Contact::query()->whereKey(self::CONTACT_ID)->exists()) {
                $contact = new Contact();
                $contact->forceFill([
                    'id' => self::CONTACT_ID,
                    'user_id' => self::USER_ID,
                    'name' => 'A Contact',
                    'type' => 'personal',
                ])->save();
            }
        } finally {
            config(['eloquent-multichain-bridge.disabled' => $disabled]);
        }
    }

    /** Act as $id (seeded by seedPeople()). */
    protected function signInAs(string $id = self::USER_ID): User
    {
        $user = User::query()->findOrFail($id);
        $this->actingAs($user);

        return $user;
    }

    /** Freeze the clock at the capture instant (UTC). */
    protected function freezeCaptureClock(): void
    {
        $this->freezeClockAt(UpgradeFixtures::CAPTURE_INSTANT);
    }

    protected function freezeClockAt(string $instant): void
    {
        $now = Carbon::parse($instant, 'UTC');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now->toImmutable());
    }

    protected function tickClock(int $seconds = 1): void
    {
        $now = Carbon::now()->addSeconds($seconds);
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now->toImmutable());
    }
}
