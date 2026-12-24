<?php

namespace Tests\Integration\Upgrade;

use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UpgradeScenarios;
use Tests\Support\UpgradeTestCase;
use Tests\Support\UuidShape;

/**
 * What the bridge publishes for the six bridged models, written through the
 * package's real paths, equals what it published on Laravel 11
 * (tests/Fixtures/upgrade/replicated-payloads.json): for every step the
 * same publications, in order, with the same stream, key, table and every
 * column with its value and JSON type. Ids are drawn afresh on every run, so
 * they are compared by first appearance and their shape is asserted.
 */
class ReplicatedPayloadGoldenTest extends UpgradeTestCase
{
    use UpgradeScenarios;

    #[Test]
    public function each_step_publishes_what_it_published_on_laravel_11(): void
    {
        $fixture = UpgradeFixtures::load('replicated-payloads.json');
        [$expected] = UpgradeFixtures::normaliseIds(self::publicationsOf($fixture['steps']));

        $steps = UpgradeFixtures::asFixture($this->runReplicationScenario());
        [$actual, $ids] = UpgradeFixtures::normaliseIds(self::publicationsOf($steps));

        $this->assertSame(array_keys($expected), array_keys($actual), 'the same steps, in the same order');
        foreach ($expected as $step => $publications) {
            $this->assertSame($publications, $actual[$step], "step \"{$step}\" publishes what it published on Laravel 11");
        }

        [, $fixtureIds] = UpgradeFixtures::normaliseIds(self::publicationsOf($fixture['steps']));
        $this->assertCount(count($fixtureIds), $ids, 'as many distinct ids as on Laravel 11');
        foreach ($ids as $id) {
            $this->assertSame(4, UuidShape::versionNibble($id), "{$id} is version 4");
            $this->assertTrue(UuidShape::hasRfc4122Variant($id), "{$id} has the RFC 4122 variant");
        }

        $streams = [];
        foreach ($steps as $step) {
            foreach ($step['publications'] as $publication) {
                $streams[$publication['stream']] = $publication['entry']['tableName'];
            }
        }
        ksort($streams);
        $this->assertSame([
            'life_log_connected_accounts' => 'life_log_connected_accounts',
            'life_log_entries' => 'life_log_entries',
            'life_log_health_metrics' => 'life_log_health_metrics',
            'life_log_health_sessions' => 'life_log_health_sessions',
            'life_log_locations' => 'life_log_locations',
            'life_log_service_credentials' => 'life_log_service_credentials',
        ], $streams, 'only the six bridged models publish; the per-node tables never do');
    }

    /** @return array<string, list<array{stream: string, key: string, entry: array}>> step => publications without the raw JSON */
    private static function publicationsOf(array $steps): array
    {
        $out = [];
        foreach ($steps as $step) {
            $out[$step['step']] = array_map(
                fn (array $publication) => [
                    'stream' => $publication['stream'],
                    'key' => $publication['key'],
                    'entry' => $publication['entry'],
                ],
                $step['publications'],
            );
        }

        return $out;
    }
}
