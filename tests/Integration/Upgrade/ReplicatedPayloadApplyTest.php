<?php

namespace Tests\Integration\Upgrade;

use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReplicatesRows;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UpgradeScenarios;
use Tests\Support\UpgradeTestCase;

/**
 * Payloads a Laravel 11 node published (tests/Fixtures/upgrade/
 * replicated-payloads.json), applied on a node through the bridge's real
 * receive path (datastream:new-block), are taken or refused exactly as a
 * Laravel 11 node took or refused them, and leave the rows a Laravel 11
 * node held after each step. A refusal recorded there (the health
 * session's summary_values, an array the receiver cannot bind) is the
 * receiver's known, line-independent limit and must stay the same. The
 * payloads made on this line apply the same way.
 */
class ReplicatedPayloadApplyTest extends UpgradeTestCase
{
    use UpgradeScenarios;

    #[Test]
    public function laravel_11_payloads_apply_as_they_did_on_laravel_11(): void
    {
        $fixture = UpgradeFixtures::load('replicated-payloads.json');
        $this->assertContains(
            'Error: Object of class stdClass could not be converted to string',
            array_merge(...array_column($fixture['steps'], 'refusals')),
            'premise: the fixture records the receiver refusing the health session payload'
        );

        $this->addNode(self::RECEIVER);
        foreach ($fixture['steps'] as $step) {
            $refusals = [];
            foreach ($step['publications'] as $publication) {
                $refusals[] = ReplicatesRows::apply($publication['raw'], self::RECEIVER);
            }
            $this->assertSame($step['refusals'], $refusals, "after step \"{$step['step']}\" each payload is taken or refused as on Laravel 11");

            $receiver = [];
            foreach (self::$bridgedTables as $table) {
                $receiver[$table] = $this->tableRows($table, self::RECEIVER);
            }
            $this->assertSame($step['receiver'], UpgradeFixtures::asFixture($receiver), "after step \"{$step['step']}\" the receiving node holds the rows a Laravel 11 node held");
        }
    }

    #[Test]
    public function payloads_made_now_apply_as_laravel_11_payloads_did(): void
    {
        $fixture = UpgradeFixtures::load('replicated-payloads.json');
        [$expected] = UpgradeFixtures::normaliseIds(self::appliedOf($fixture['steps']));

        [$actual] = UpgradeFixtures::normaliseIds(self::appliedOf(UpgradeFixtures::asFixture($this->runReplicationScenario())));

        $this->assertSame(array_keys($expected), array_keys($actual), 'the same steps, in the same order');
        foreach ($expected as $step => $applied) {
            $this->assertSame($applied, $actual[$step], "after step \"{$step}\" the receiving node took, refused and holds what a Laravel 11 node did");
        }
    }

    /** @return array<string, array{refusals: list<?string>, receiver: array}> */
    private static function appliedOf(array $steps): array
    {
        $out = [];
        foreach ($steps as $step) {
            $out[$step['step']] = ['refusals' => $step['refusals'], 'receiver' => $step['receiver']];
        }

        return $out;
    }
}
