<?php

namespace Tests\Integration\Upgrade;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UpgradeScenarios;
use Tests\Support\UpgradeTestCase;

/**
 * Every package route answers fixed inputs as it did on Laravel 11
 * (tests/Fixtures/upgrade/responses.json): status, Content-Type and JSON
 * body, for successes, refusals and not-found answers, signed in (and once
 * signed out). The health-metric list keeps its hand-built {data, meta}
 * answer, with no paginator links. The resource routes are reached by path
 * and by route name; the others have no name and are reached by path in
 * both data sets. Ids are compared by first appearance; the authorisation
 * address's random state is replaced by a marker.
 */
class ResponseGoldenTest extends UpgradeTestCase
{
    use UpgradeScenarios;

    public static function reachedBy(): array
    {
        return ['by path' => [false], 'by route name' => [true]];
    }

    #[Test]
    #[DataProvider('reachedBy')]
    public function every_answer_equals_the_laravel_11_answer(bool $byName): void
    {
        $fixture = UpgradeFixtures::load('responses.json');
        [$expected] = UpgradeFixtures::normaliseIds($fixture['answers']);

        [$actual] = UpgradeFixtures::normaliseIds(UpgradeFixtures::asFixture($this->runResponsesScenario($byName)));

        $this->assertSame(array_column($expected, 'request'), array_column($actual, 'request'), 'the same requests, in the same order');
        foreach ($expected as $i => $answer) {
            $this->assertSame($answer, $actual[$i], "{$answer['request']} answers as on Laravel 11");
        }

        $paged = array_values(array_filter($actual, fn ($a) => $a['request'] === 'GET health-metric?page=1'))[0];
        $this->assertSame(['data', 'meta'], array_keys($paged['body']), 'the paged health-metric answer is {data, meta}, with no paginator links');
    }
}
