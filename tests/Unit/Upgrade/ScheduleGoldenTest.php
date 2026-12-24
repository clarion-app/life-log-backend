<?php

namespace Tests\Unit\Upgrade;

use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UpgradeScenarios;
use Tests\Support\UpgradeTestCase;

/**
 * The schedule the package registers resolves, on the framework line the
 * suite runs on, to the events it resolved to on Laravel 11
 * (tests/Fixtures/upgrade/schedule.json): the nine commands, their
 * expressions, the overlap guard with its 1440-minute expiry, and the same
 * mutex names, which a scheduler on another line must agree on.
 */
class ScheduleGoldenTest extends UpgradeTestCase
{
    use UpgradeScenarios;

    #[Test]
    public function the_resolved_schedule_equals_the_one_resolved_on_laravel_11(): void
    {
        $fixture = UpgradeFixtures::load('schedule.json');
        $this->assertCount(9, $fixture['events'], 'premise: the fixture holds the nine scheduled commands');

        $events = UpgradeFixtures::asFixture($this->scheduleEvents());

        $this->assertSame(
            array_column($fixture['events'], 'command'),
            array_column($events, 'command'),
            'the same commands are scheduled, in the same order, as on Laravel 11'
        );
        foreach ($fixture['events'] as $i => $expected) {
            $this->assertSame($expected, $events[$i], "scheduled command {$expected['command']} resolves as on Laravel 11");
        }
    }
}
