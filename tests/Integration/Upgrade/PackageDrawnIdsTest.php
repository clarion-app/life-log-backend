<?php

namespace Tests\Integration\Upgrade;

use Carbon\CarbonImmutable;
use ClarionApp\Backend\Models\User;
use ClarionApp\LifeLogBackend\Jobs\SyncConnectedAccountJob;
use ClarionApp\LifeLogBackend\Sync\SyncTrigger;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UpgradeScenarios;
use Tests\Support\UpgradeTestCase;
use Tests\Support\UuidShape;

/**
 * The ids the package draws itself stay random version 4 ids on every
 * framework line: no model uses the framework's HasUuids (whose ids became
 * version 7 on Laravel 12); the connection flow's attempts, accounts and
 * authorisations (Str::uuid()) and a bridged record created without an id
 * (the bridge's creating hook) are version 4 with the RFC 4122 variant and
 * no time prefix; the per-node tables' integer keys count up by one.
 *
 * A random id's first 48 bits read as a time within a day of now by chance
 * about once in 16 000, so at most 2 such ids are allowed per kind (0.03
 * expected); an ordered or time-based generator gives every one of them.
 */
class PackageDrawnIdsTest extends UpgradeTestCase
{
    use UpgradeScenarios;

    private const PEOPLE = 100;

    #[Test]
    public function no_model_draws_its_id_through_has_uuids(): void
    {
        $directory = dirname(__DIR__, 3).'/src/Models';
        $models = [];
        foreach (scandir($directory) as $file) {
            if (str_ends_with($file, '.php')) {
                $models[] = 'ClarionApp\\LifeLogBackend\\Models\\'.substr($file, 0, -4);
            }
        }
        $this->assertCount(16, $models, 'premise: the sixteen models');

        foreach ($models as $model) {
            $this->assertNotContains(HasUuids::class, class_uses_recursive($model), "{$model} draws no id through HasUuids");
        }
    }

    #[Test]
    public function the_connection_flow_and_the_bridge_draw_random_version_4_ids(): void
    {
        $this->freezeClockAt(CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'));
        $this->seedPeople();
        $this->signInAs();
        $this->storeGoogleCredential()->assertStatus(201);

        $this->disableBridge();
        for ($i = 0; $i < self::PEOPLE; $i++) {
            $user = new User();
            $user->forceFill([
                'id' => sprintf('%08d-0000-4000-8000-000000000000', $i),
                'name' => 'Person '.$i,
                'email' => "person{$i}@example.test",
                'password' => 'not-a-real-password-hash',
            ])->save();
            $this->actingAs($user);
            [, $state] = $this->beginGoogleConnection();
            $this->completeGoogleConnection($state)->assertStatus(201);
        }
        $this->signInAs();
        for ($i = 0; $i < self::PEOPLE; $i++) {
            $this->postJson(self::PREFIX.'/health-metric', [
                'type' => 'weight', 'value' => $i, 'recorded_at' => '2026-12-22 00:00:00',
            ])->assertStatus(201);
        }

        $kinds = [
            'connection attempts' => DB::table('life_log_connection_attempts')->pluck('id')->all(),
            'connected accounts' => DB::table('life_log_connected_accounts')->pluck('id')->all(),
            'account authorisations' => DB::table('life_log_account_authorizations')->pluck('id')->all(),
            'bridged records created without an id' => DB::table('life_log_health_metrics')->pluck('id')->all(),
        ];
        $now = time();
        $all = [];
        foreach ($kinds as $kind => $ids) {
            $this->assertCount(self::PEOPLE, $ids, "premise: one id per {$kind}");
            $timePrefixed = 0;
            foreach ($ids as $id) {
                $this->assertTrue(UuidShape::isUuid($id), "{$kind}: {$id} is a UUID");
                $this->assertSame(4, UuidShape::versionNibble($id), "{$kind}: {$id} is version 4");
                $this->assertTrue(UuidShape::hasRfc4122Variant($id), "{$kind}: {$id} has the RFC 4122 variant");
                $timePrefixed += UuidShape::hasNoTimePrefix($id, $now) ? 0 : 1;
            }
            $this->assertLessThanOrEqual(2, $timePrefixed, "{$kind}: ids whose first 48 bits read as a time within a day of now");
            $all = array_merge($all, $ids);
        }
        $this->assertCount(count($all), array_unique($all), 'every id is distinct');
    }

    #[Test]
    public function the_per_node_tables_count_their_keys_up_by_one(): void
    {
        $this->freezeCaptureClock();
        $this->seedPeople();
        $this->signInAs();
        $this->storeGoogleCredential()->assertStatus(201);
        [, $state] = $this->beginGoogleConnection();
        $account = $this->completeGoogleConnection($state)->assertStatus(201)->json('id');

        $this->tickClock(7200);
        $this->google->answerWith(self::readingsAnswer(CarbonImmutable::now()->subMinutes(30)));
        SyncConnectedAccountJob::dispatch($account, SyncTrigger::Scheduled);

        $this->assertSame([1, 2, 3, 4, 5], DB::table('life_log_raw_measurements')->orderByRaw('rowid')->pluck('id')->all(), 'the sync\'s five readings are numbered 1 to 5 in the order written');
        $this->assertSame([1], DB::table('life_log_raw_health_sessions')->pluck('id')->all(), 'its session is number 1');
        $this->assertSame([1], DB::table('life_log_sync_attempts')->pluck('id')->all(), 'its attempt is number 1');
    }
}
