<?php

namespace Tests\Integration\Upgrade;

use PHPUnit\Framework\Attributes\Test;
use Tests\Support\UpgradeFixtures;
use Tests\Support\UpgradeScenarios;
use Tests\Support\UpgradeTestCase;

/**
 * A node's own rows written on Laravel 11 (tests/Fixtures/upgrade/
 * saved-state.json: the credential and the account's tokens encrypted under
 * the fixture's test key, the sync state with its cursor and back-off, the
 * backfill states, a pending connection attempt, raw readings and sessions,
 * the rollup queue and the sync attempts) are inserted as they were stored,
 * and the package carries on from them as a Laravel 11 node did: the same
 * Google requests (the saved token, the saved cursor's page, the saved
 * backfill's next window), the pending connection taken once, the same
 * rollup, promotions and prunes, and the same rows after every step.
 */
class SavedStateReadbackTest extends UpgradeTestCase
{
    use UpgradeScenarios;

    #[Test]
    public function the_package_continues_from_laravel_11_rows_as_laravel_11_did(): void
    {
        $fixture = UpgradeFixtures::load('saved-state.json');
        $saved = $fixture['saved'];

        $authorization = $saved['tables']['life_log_account_authorizations'][0];
        $this->assertStringNotContainsString('saved-access-token', $authorization['access_token'], 'premise: the saved token is stored encrypted');
        $this->assertNotNull($saved['tables']['life_log_account_sync_states'][0]['cursor'], 'premise: the saved sync stopped with a cursor');
        $this->assertNotNull($saved['tables']['life_log_account_sync_states'][0]['next_attempt_at'], 'premise: the saved sync left a back-off');

        $readback = UpgradeFixtures::asFixture($this->runReadbackScenario($saved));

        $resumed = $readback[1]['requests'][0] ?? null;
        $this->assertNotNull($resumed, 'the sweep after the back-off syncs the account');
        $this->assertSame('Bearer saved-access-token', $resumed['authorization'], 'the token encrypted on Laravel 11 is read back and used');
        $this->assertStringContainsString('pageToken=saved-page-2', $resumed['uri'], 'the sync resumes from the page the saved cursor names');

        [$expected] = UpgradeFixtures::normaliseIds($fixture['readback']);
        [$actual] = UpgradeFixtures::normaliseIds($readback);

        $this->assertSame(array_column($expected, 'step'), array_column($actual, 'step'), 'the same steps, in the same order');
        foreach ($expected as $i => $step) {
            $this->assertSame($step, $actual[$i], "step \"{$step['step']}\" carries on as on Laravel 11");
        }
    }
}
