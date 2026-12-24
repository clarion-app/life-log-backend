<?php

namespace Tests\Support;

use Carbon\CarbonImmutable;
use ClarionApp\LifeLogBackend\Jobs\BackfillConnectedAccountJob;
use ClarionApp\LifeLogBackend\Jobs\SyncConnectedAccountJob;
use ClarionApp\LifeLogBackend\Sync\SyncTrigger;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Http\Message\RequestInterface;

/**
 * The fixed sequences the upgrade fixtures were captured from, shared by
 * the generator (tests/Fixtures/upgrade/GenerateUpgradeFixtures.php) and the
 * pins that compare against them. Each runs the package's real paths
 * (routes, jobs, commands) with the clock frozen, so its output depends on
 * the framework line and the package only. Used by UpgradeTestCase classes.
 */
trait UpgradeScenarios
{
    /** The redirect address the scenarios configure for Google. */
    protected static string $redirectUri = 'https://life-log.example.test/callback';

    /** Columns stored encrypted under the application key. */
    protected static array $encryptedColumns = [
        'life_log_account_authorizations' => ['access_token', 'refresh_token'],
        'life_log_service_credentials' => ['client_secret'],
    ];

    /** The six bridged tables, as a receiving node is read. */
    protected static array $bridgedTables = [
        'life_log_service_credentials',
        'life_log_connected_accounts',
        'life_log_locations',
        'life_log_entries',
        'life_log_health_metrics',
        'life_log_health_sessions',
    ];

    /** The per-node tables a node keeps for itself, in the order they are restored. */
    protected static array $savedTables = [
        'life_log_service_credentials',
        'life_log_connected_accounts',
        'life_log_account_authorizations',
        'life_log_account_sync_states',
        'life_log_account_backfill_states',
        'life_log_sync_attempts',
        'life_log_connection_attempts',
        'life_log_raw_measurements',
        'life_log_raw_health_sessions',
        'life_log_measurement_rollup_queue',
        'life_log_unmapped_type_records',
    ];

    // ------------------------------------------------------------------
    // Schedule
    // ------------------------------------------------------------------

    /** The resolved schedule's events, as a scheduler on this node sees them. */
    protected function scheduleEvents(): array
    {
        $events = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            $events[] = [
                'class' => get_class($event),
                // The PHP binary is replaced by "php", as the mutex name does.
                'command' => Event::normalizeCommand((string) $event->command),
                'description' => $event->description,
                'expression' => $event->getExpression(),
                'timezone' => is_string($event->timezone) ? $event->timezone : (string) $event->timezone?->getName(),
                'without_overlapping' => $event->withoutOverlapping,
                'expires_at' => $event->expiresAt,
                'on_one_server' => $event->onOneServer,
                'run_in_background' => $event->runInBackground,
                'mutex_name' => $event->mutexName(),
            ];
        }

        return $events;
    }

    // ------------------------------------------------------------------
    // Shared steps
    // ------------------------------------------------------------------

    /** Status, Content-Type and decoded body of an answer. */
    protected function answerOf(TestResponse $response): array
    {
        $content = (string) $response->getContent();
        $decoded = json_decode($content, true);

        return [
            'status' => $response->getStatusCode(),
            'content_type' => $response->headers->get('Content-Type'),
            'body' => ($content !== '' && json_last_error() === JSON_ERROR_NONE) ? $decoded : $content,
        ];
    }

    protected function storeGoogleCredential(string $secret = 'upgrade-client-secret'): TestResponse
    {
        return $this->postJson(UpgradeTestCase::PREFIX.'/service-credentials', [
            'external_service' => 'google-health',
            'client_id' => 'upgrade-client-id',
            'client_secret' => $secret,
            'redirect_uri' => self::$redirectUri,
        ]);
    }

    /**
     * Begin a Google connection through the route; returns the answer and
     * the state the authorisation address carries back to the callback.
     *
     * @return array{0: TestResponse, 1: string}
     */
    protected function beginGoogleConnection(): array
    {
        $response = $this->postJson(UpgradeTestCase::PREFIX.'/connected-accounts', [
            'external_service' => 'google-health',
        ]);
        $query = [];
        parse_str((string) parse_url((string) $response->json('authorization_url'), PHP_URL_QUERY), $query);

        return [$response, (string) ($query['state'] ?? '')];
    }

    protected function completeGoogleConnection(string $state): TestResponse
    {
        return $this->postJson(UpgradeTestCase::PREFIX.'/connected-accounts/callback', [
            'external_service' => 'google-health',
            'state' => $state,
            'code' => 'upgrade-authorization-code',
            'redirect_uri' => self::$redirectUri,
        ]);
    }

    /** The token endpoint answering with $access/$refresh, valid for a day; data reads as by default. */
    protected static function tokenAnswer(string $access, string $refresh): \Closure
    {
        return function (RequestInterface $request) use ($access, $refresh) {
            if (str_starts_with((string) $request->getUri(), 'https://oauth2.googleapis.com/token')) {
                return AnsweringGoogleTransport::json(200, [
                    'access_token' => $access,
                    'refresh_token' => $refresh,
                    'expires_in' => 86400,
                    'scope' => implode(' ', array_map(
                        fn ($bundle) => $bundle->scopeString(),
                        \ClarionApp\LifeLogBackend\Google\Oauth\ScopeBundle::all(),
                    )),
                ]);
            }

            return AnsweringGoogleTransport::defaultAnswer($request);
        };
    }

    /**
     * Google answering every data read with readings taken at $at: two step
     * counts, two heart rates, a weight and a sleep session that ended then;
     * workouts and calories empty.
     */
    protected static function readingsAnswer(CarbonImmutable $at): \Closure
    {
        $ms = fn (int $offset) => ($at->getTimestamp() + $offset) * 1000;

        return function (RequestInterface $request) use ($ms, $at) {
            $uri = (string) $request->getUri();
            $points = match (true) {
                str_contains($uri, '/dataTypes/stepCount:') => [
                    ['dataType' => 'stepCount', 'startedAtMs' => $ms(0), 'endedAtMs' => $ms(60), 'value' => [['intVal' => 120]], 'unit' => 'steps'],
                    ['dataType' => 'stepCount', 'startedAtMs' => $ms(60), 'endedAtMs' => $ms(120), 'value' => [['intVal' => 95]], 'unit' => 'steps'],
                ],
                str_contains($uri, '/dataTypes/heartRateBpm:') => [
                    ['dataType' => 'heartRateBpm', 'startedAtMs' => $ms(0), 'endedAtMs' => $ms(0), 'value' => [['fpVal' => 72.5]], 'unit' => 'bpm'],
                    ['dataType' => 'heartRateBpm', 'startedAtMs' => $ms(60), 'endedAtMs' => $ms(60), 'value' => [['fpVal' => 74.0]], 'unit' => 'bpm'],
                ],
                str_contains($uri, '/dataTypes/weight:') => [
                    ['dataType' => 'weight', 'startedAtMs' => $ms(0), 'endedAtMs' => $ms(0), 'value' => [['fpVal' => 70.25]], 'unit' => 'kg'],
                ],
                default => null,
            };
            if ($points !== null) {
                return AnsweringGoogleTransport::json(200, ['dataset' => [['point' => $points]], 'nextPageToken' => null]);
            }
            if (str_contains($uri, '/sleepSessions:')) {
                return AnsweringGoogleTransport::json(200, [
                    'sleepSessions' => [[
                        'dataType' => 'sleepSession',
                        'id' => 'sleep-'.$at->getTimestamp(),
                        'startedAtMs' => $ms(-28800),
                        'endedAtMs' => $ms(0),
                        'summaryValues' => ['asleepDuration' => 27000, 'duration' => 28800],
                    ]],
                    'nextPageToken' => null,
                ]);
            }

            return AnsweringGoogleTransport::defaultAnswer($request);
        };
    }

    /**
     * Every row of $table on $connection in storage order (SQLite's rowid,
     * which follows the order the rows were written in). With $decrypt, a
     * column stored encrypted is shown as "decrypted: <value>" when it
     * decrypts under the application key, so a pin sees the value and not
     * the ciphertext, whose random IV differs on every write.
     */
    protected function tableRows(string $table, ?string $connection = null, bool $decrypt = false): array
    {
        $rows = array_map(
            fn ($row) => (array) $row,
            DB::connection($connection)->table($table)->orderByRaw('rowid')->get()->all(),
        );
        if (! $decrypt) {
            return $rows;
        }
        foreach ($rows as $i => $row) {
            foreach (self::$encryptedColumns[$table] ?? [] as $column) {
                if (! isset($row[$column])) {
                    continue;
                }
                try {
                    $rows[$i][$column] = 'decrypted: '.Crypt::decryptString((string) $row[$column]);
                } catch (\Throwable) {
                    // Kept as stored: it is not a value encrypted under this key.
                }
            }
        }

        return $rows;
    }

    // ------------------------------------------------------------------
    // Replicated payloads
    // ------------------------------------------------------------------

    /**
     * The six bridged models written through the package's real paths
     * (routes, the sync job, the rollup and promotion commands) on this node
     * with the bridge enabled and a recording chain; each step's
     * publications applied on a second node (UpgradeTestCase::RECEIVER)
     * through the real datastream:new-block, with the receiver's refusal
     * recorded where it refuses one, and that node's bridged rows read after
     * each step.
     *
     * @return list<array{step: string, publications: list<array>, refusals: list<?string>, receiver: array<string, list<array>>}>
     */
    protected function runReplicationScenario(): array
    {
        $this->freezeCaptureClock();
        $this->seedPeople();
        $this->signInAs();
        $this->addNode(UpgradeTestCase::RECEIVER);
        $chain = $this->enableUpgradeBridge();

        $ids = [];
        $steps = [
            'a service credential is stored' => function () {
                $this->storeGoogleCredential()->assertStatus(201);
            },
            'the credential secret is rotated' => function () {
                $this->putJson(UpgradeTestCase::PREFIX.'/service-credentials/google-health', [
                    'client_secret' => 'upgrade-client-secret-2',
                ])->assertStatus(200);
            },
            'a Google account is connected' => function () use (&$ids) {
                [, $state] = $this->beginGoogleConnection();
                $ids['account'] = $this->completeGoogleConnection($state)->assertStatus(201)->json('id');
            },
            'a location is recorded' => function () use (&$ids) {
                $ids['location'] = $this->postJson(UpgradeTestCase::PREFIX.'/location', [
                    'latitude' => 51.5007,
                    'longitude' => -0.1246,
                    'description' => 'A bridge',
                    'visited_at' => '2026-12-22 09:30:00',
                    'contacts' => [UpgradeTestCase::CONTACT_ID],
                ])->assertStatus(201)->json('id');
            },
            'the location is changed' => function () use (&$ids) {
                $this->putJson(UpgradeTestCase::PREFIX.'/location/'.$ids['location'], [
                    'latitude' => '48.85837',
                    'longitude' => '2.294481',
                    'description' => 'A tower',
                    'visited_at' => null,
                ])->assertStatus(200);
            },
            'an entry is written' => function () use (&$ids) {
                $ids['entry'] = $this->postJson(UpgradeTestCase::PREFIX.'/entry', [
                    'title' => 'A day out',
                    'content' => "Walked across.\nAte well — très bien.",
                    'entry_date' => '2026-12-22 18:00:00',
                    'location_id' => $ids['location'],
                    'contacts' => [UpgradeTestCase::CONTACT_ID],
                ])->assertStatus(201)->json('id');
            },
            'the entry is changed' => function () use (&$ids) {
                $this->putJson(UpgradeTestCase::PREFIX.'/entry/'.$ids['entry'], [
                    'title' => 'A long day out',
                    'content' => 'Walked further.',
                    'entry_date' => '2026-12-22',
                    'location_id' => null,
                ])->assertStatus(200);
            },
            'health metrics are entered' => function () use (&$ids) {
                $values = ['12.34565', 0.1 + 0.2, '-5.5', '999999999999.9999', '1e3', '1E-5', 1 / 3, 7];
                foreach ($values as $i => $value) {
                    $ids['metric'.$i] = $this->postJson(UpgradeTestCase::PREFIX.'/health-metric', [
                        'type' => 'weight',
                        'value' => $value,
                        'recorded_at' => '2026-12-22 0'.$i.':00:00',
                    ] + ($i === 0 ? ['source' => 'scale', 'unit' => 'kg'] : []))->assertStatus(201)->json('id');
                }
            },
            'a health metric is changed' => function () use (&$ids) {
                $this->putJson(UpgradeTestCase::PREFIX.'/health-metric/'.$ids['metric0'], [
                    'type' => 'weight',
                    'value' => '70.00005',
                    'recorded_at' => '2026-12-22T01:30:00Z',
                    'unit' => null,
                ])->assertStatus(200);
            },
            'a sync brings readings' => function () use (&$ids) {
                $this->tickClock(7200);
                $this->google->answerWith(self::readingsAnswer(CarbonImmutable::now()->subMinutes(30)));
                SyncConnectedAccountJob::dispatch($ids['account'], SyncTrigger::OnDemand);
                $this->google->answerWith(null);
            },
            'the hourly rollup writes metrics' => function () {
                $this->artisan('life-log:sync-vocabulary')->assertExitCode(0);
                $this->artisan('life-log:rollup')->assertExitCode(0);
            },
            'direct readings are promoted' => function () {
                $this->artisan('life-log:promote-measurements')->assertExitCode(0);
            },
            'sessions are promoted' => function () {
                $this->artisan('life-log:promote-sessions')->assertExitCode(0);
            },
            'the rollup runs again with nothing new' => function () {
                $this->artisan('life-log:rollup')->assertExitCode(0);
            },
            'a health metric is removed' => function () use (&$ids) {
                $this->deleteJson(UpgradeTestCase::PREFIX.'/health-metric/'.$ids['metric1'])->assertStatus(204);
            },
            'the entry is removed' => function () use (&$ids) {
                $this->deleteJson(UpgradeTestCase::PREFIX.'/entry/'.$ids['entry'])->assertStatus(204);
            },
            'the location is removed' => function () use (&$ids) {
                $this->deleteJson(UpgradeTestCase::PREFIX.'/location/'.$ids['location'])->assertStatus(204);
            },
            'the account is disconnected' => function () use (&$ids) {
                $this->deleteJson(UpgradeTestCase::PREFIX.'/connected-accounts/'.$ids['account'])->assertStatus(200);
            },
            'the credential is removed' => function () {
                $this->deleteJson(UpgradeTestCase::PREFIX.'/service-credentials/google-health')->assertStatus(200);
            },
        ];

        $out = [];
        foreach ($steps as $label => $run) {
            $this->tickClock();
            $chain->take();
            $run();
            $publications = $chain->take();
            $refusals = [];
            foreach ($publications as $publication) {
                $refusals[] = ReplicatesRows::apply($publication['raw'], UpgradeTestCase::RECEIVER);
            }
            $receiver = [];
            foreach (self::$bridgedTables as $table) {
                $receiver[$table] = $this->tableRows($table, UpgradeTestCase::RECEIVER);
            }
            $out[] = [
                'step' => $label,
                'publications' => $publications,
                'refusals' => $refusals,
                'receiver' => $receiver,
            ];
        }
        $this->google->take();

        return $out;
    }

    // ------------------------------------------------------------------
    // Saved per-node state
    // ------------------------------------------------------------------

    /**
     * A node's own state as the real flows write it: a credential stored
     * through the route, an account connected through the routes, a sync
     * that brings readings, a second sync whose second page fails (a cursor,
     * a failure count and a back-off left behind), a backfill that finds
     * older step counts, and a second person's connection begun and not yet
     * completed. Returns every per-node table's raw rows, the clock at the
     * end, and the pending connection's state (a test value).
     */
    protected function captureSavedState(): array
    {
        $this->freezeCaptureClock();
        $this->seedPeople();
        $this->signInAs();

        $this->storeGoogleCredential()->assertStatus(201);

        $this->tickClock(60);
        $this->google->answerWith(self::tokenAnswer('saved-access-token', 'saved-refresh-token'));
        [, $state] = $this->beginGoogleConnection();
        $accountId = $this->completeGoogleConnection($state)->assertStatus(201)->json('id');

        $this->tickClock(7200);
        $this->google->answerWith(self::readingsAnswer(CarbonImmutable::now()->subMinutes(45)));
        SyncConnectedAccountJob::dispatch($accountId, SyncTrigger::Scheduled);

        $this->tickClock(3600);
        $readings = self::readingsAnswer(CarbonImmutable::now()->subMinutes(20));
        $this->google->answerWith(function (RequestInterface $request) use ($readings) {
            $uri = (string) $request->getUri();
            if (str_contains($uri, '/dataTypes/stepCount:')) {
                if (str_contains($uri, 'pageToken=')) {
                    return AnsweringGoogleTransport::json(503, ['error' => ['code' => 503, 'status' => 'UNAVAILABLE']]);
                }
                $page = json_decode((string) $readings($request)->getBody(), true);
                $page['nextPageToken'] = 'saved-page-2';

                return AnsweringGoogleTransport::json(200, $page);
            }

            return $readings($request);
        });
        SyncConnectedAccountJob::dispatch($accountId, SyncTrigger::Scheduled);

        $this->tickClock(60);
        $older = self::readingsAnswer(CarbonImmutable::now()->subDays(5));
        $this->google->answerWith(function (RequestInterface $request) use ($older) {
            if (str_contains((string) $request->getUri(), '/dataTypes/stepCount:')) {
                return $older($request);
            }

            return AnsweringGoogleTransport::defaultAnswer($request);
        });
        BackfillConnectedAccountJob::dispatch($accountId);
        $this->google->answerWith(null);

        $this->tickClock(60);
        $this->signInAs(UpgradeTestCase::OTHER_USER_ID);
        [$begun, $pending] = $this->beginGoogleConnection();
        $begun->assertStatus(201);
        $this->google->take();

        $tables = [];
        foreach (self::$savedTables as $table) {
            $tables[$table] = $this->tableRows($table);
        }

        return [
            'clock' => CarbonImmutable::now()->format('Y-m-d H:i:s'),
            'pending_connection_state' => $pending,
            'tables' => $tables,
        ];
    }

    /**
     * The saved rows inserted as they were stored, on a node that has none,
     * and the package carried on from them: the sweep before and after the
     * back-off (the sync resuming from the saved cursor with the saved,
     * encrypted token), the backfill sweep (continuing from where the saved
     * backfill stopped), the pending connection completed twice (taken
     * once), the rollup and both promotions, and the prunes a month later.
     * After each step: the Google requests made, any answers, and every
     * table's rows (encrypted columns decrypted).
     */
    protected function runReadbackScenario(array $saved): array
    {
        $this->freezeClockAt($saved['clock']);
        $this->seedPeople();
        $this->signInAs();

        foreach (self::$savedTables as $table) {
            foreach ($saved['tables'][$table] ?? [] as $row) {
                DB::table($table)->insert($row);
            }
        }

        $backOffEnds = (string) DB::table('life_log_account_sync_states')->whereNotNull('next_attempt_at')->value('next_attempt_at');

        $steps = [
            'the sweep before the back-off ends' => function () {
                $this->artisan('life-log:sync-accounts')->assertExitCode(0);

                return [];
            },
            'the sweep once the back-off ended' => function () use ($backOffEnds) {
                $this->freezeClockAt($backOffEnds);
                $this->artisan('life-log:sync-accounts')->assertExitCode(0);

                return [];
            },
            'the backfill sweep' => function () {
                $this->artisan('life-log:backfill-accounts')->assertExitCode(0);

                return [];
            },
            'the pending connection is completed twice' => function () use ($saved) {
                $this->signInAs(UpgradeTestCase::OTHER_USER_ID);
                $first = $this->answerOf($this->completeGoogleConnection($saved['pending_connection_state']));
                $second = $this->answerOf($this->completeGoogleConnection($saved['pending_connection_state']));
                $this->signInAs();

                return ['answers' => [$first, $second]];
            },
            'the rollup and both promotions' => function () {
                $this->artisan('life-log:sync-vocabulary')->assertExitCode(0);
                $this->artisan('life-log:rollup')->assertExitCode(0);
                $this->artisan('life-log:promote-measurements')->assertExitCode(0);
                $this->artisan('life-log:promote-sessions')->assertExitCode(0);

                return [];
            },
            'the prunes a month later' => function () {
                $this->freezeClockAt(CarbonImmutable::now()->addDays(31)->format('Y-m-d H:i:s'));
                foreach (['prune-sync-attempts', 'prune-connection-attempts', 'prune-raw-measurements', 'prune-raw-sessions'] as $command) {
                    $this->artisan('life-log:'.$command)->assertExitCode(0);
                }

                return [];
            },
        ];

        $out = [];
        foreach ($steps as $label => $run) {
            $this->google->take();
            $extra = $run();
            $tables = [];
            foreach ([...self::$savedTables, 'life_log_health_metrics', 'life_log_health_sessions'] as $table) {
                $tables[$table] = $this->tableRows($table, null, true);
            }
            $out[] = ['step' => $label, 'requests' => $this->google->take(), 'tables' => $tables] + $extra;
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Responses
    // ------------------------------------------------------------------

    /**
     * Each package route's answers for fixed inputs, signed in: success,
     * refusals and not-found, in a fixed order, the bridge off and the
     * clock moving on one second per request. With $byName the resource
     * routes are reached through their route names; the others by path.
     *
     * @return list<array{request: string, status: int, content_type: ?string, body: mixed}>
     */
    protected function runResponsesScenario(bool $byName): array
    {
        $this->freezeCaptureClock();
        $this->seedPeople();
        config(['queue.default' => 'null']);

        $out = [];
        $record = function (string $label, TestResponse $response) use (&$out) {
            $answer = $this->answerOf($response);
            if (is_array($answer['body']) && isset($answer['body']['authorization_url'])) {
                $answer['body']['authorization_url'] = self::maskState($answer['body']['authorization_url']);
            }
            $out[] = ['request' => $label] + $answer;
            $this->tickClock();

            return $response;
        };
        $url = function (string $resource, string $action, ?string $id = null) use ($byName): string {
            if ($byName) {
                return route("{$resource}.{$action}", $id === null ? [] : [str_replace('-', '_', $resource) => $id], false);
            }

            return UpgradeTestCase::PREFIX.'/'.$resource.($id === null ? '' : '/'.$id);
        };
        $missing = 'f0e1d2c3-b4a5-4968-8776-655443322110';
        $p = UpgradeTestCase::PREFIX;

        $record('GET entry: signed out', $this->getJson($url('entry', 'index')));
        $this->signInAs();

        // Locations
        $record('GET location: none yet', $this->getJson($url('location', 'index')));
        $location = $record('POST location', $this->postJson($url('location', 'store'), [
            'latitude' => 51.5007, 'longitude' => -0.1246, 'description' => 'A bridge',
            'visited_at' => '2026-12-22 09:30:00', 'contacts' => [UpgradeTestCase::CONTACT_ID],
        ]))->json('id');
        $record('POST location: latitude out of range', $this->postJson($url('location', 'store'), ['latitude' => 100, 'longitude' => 0]));
        $record('POST location: unknown contact', $this->postJson($url('location', 'store'), ['latitude' => 1, 'longitude' => 2, 'contacts' => [$missing]]));
        $record('GET location/{id}', $this->getJson($url('location', 'show', $location)));
        $record('GET location/{id}: not found', $this->getJson($url('location', 'show', $missing)));
        $record('PUT location/{id}', $this->putJson($url('location', 'update', $location), [
            'latitude' => '48.85837', 'longitude' => '2.294481', 'description' => null, 'contacts' => [],
        ]));
        $record('PUT location/{id}: not found', $this->putJson($url('location', 'update', $missing), ['latitude' => 1, 'longitude' => 2]));

        // Entries
        $entry = $record('POST entry', $this->postJson($url('entry', 'store'), [
            'title' => 'A day out', 'content' => 'Walked — très bien.', 'entry_date' => '2026-12-22 18:00:00',
            'location_id' => $location, 'contacts' => [UpgradeTestCase::CONTACT_ID],
        ]))->json('id');
        $record('POST entry: no title', $this->postJson($url('entry', 'store'), ['content' => 'x', 'entry_date' => '2026-12-22']));
        $record('POST entry: unknown location', $this->postJson($url('entry', 'store'), [
            'title' => 'x', 'content' => 'x', 'entry_date' => 'not a date', 'location_id' => $missing,
        ]));
        $record('GET entry', $this->getJson($url('entry', 'index')));
        $record('GET entry/{id}', $this->getJson($url('entry', 'show', $entry)));
        $record('GET entry/{id}: not found', $this->getJson($url('entry', 'show', $missing)));
        $record('PUT entry/{id}', $this->putJson($url('entry', 'update', $entry), [
            'title' => 'A long day out', 'content' => 'Walked further.', 'entry_date' => '2026-12-22',
        ]));
        $record('GET location: with one', $this->getJson($url('location', 'index')));

        // Health metrics
        $metrics = [];
        foreach (['12.34565', 0.1 + 0.2, '-5.5', '999999999999.9999', 7] as $i => $value) {
            $metrics[] = $record("POST health-metric: value {$i}", $this->postJson($url('health-metric', 'store'), [
                'type' => $i === 4 ? 'steps' : 'weight', 'value' => $value, 'recorded_at' => '2026-12-22 0'.$i.':00:00',
            ] + ($i === 0 ? ['source' => 'scale', 'unit' => 'kg'] : [])))->json('id');
        }
        $record('POST health-metric: value not a number', $this->postJson($url('health-metric', 'store'), [
            'type' => 'weight', 'value' => 'heavy', 'recorded_at' => '2026-12-22',
        ]));
        $record('GET health-metric', $this->getJson($url('health-metric', 'index')));
        $record('GET health-metric?page=1', $this->getJson($url('health-metric', 'index').'?page=1'));
        $record('GET health-metric?per_page=2&page=2', $this->getJson($url('health-metric', 'index').'?per_page=2&page=2'));
        $record('GET health-metric?per_page=0', $this->getJson($url('health-metric', 'index').'?per_page=0'));
        $record('GET health-metric?source=manual&page=1', $this->getJson($url('health-metric', 'index').'?source=manual&page=1'));
        $record('GET health-metric?source=scale', $this->getJson($url('health-metric', 'index').'?source=scale'));
        $record('GET health-metric?page=0', $this->getJson($url('health-metric', 'index').'?page=0'));
        $record('GET health-metric/{id}', $this->getJson($url('health-metric', 'show', $metrics[0])));
        $record('PUT health-metric/{id}', $this->putJson($url('health-metric', 'update', $metrics[0]), [
            'type' => 'weight', 'value' => '70.00005', 'recorded_at' => '2026-12-22T01:30:00Z', 'unit' => null,
        ]));
        $record('GET health-metric/{id}: not found', $this->getJson($url('health-metric', 'show', $missing)));
        $record('DELETE health-metric/{id}', $this->deleteJson($url('health-metric', 'destroy', $metrics[1])));
        $record('DELETE health-metric/{id}: removed already', $this->deleteJson($url('health-metric', 'destroy', $metrics[1])));

        // Service credentials
        $record('GET service-credentials: none', $this->getJson($p.'/service-credentials'));
        $record('POST service-credentials: no client id', $this->postJson($p.'/service-credentials', [
            'external_service' => 'google-health', 'client_secret' => 's', 'redirect_uri' => self::$redirectUri,
        ]));
        $record('POST service-credentials: unknown service', $this->postJson($p.'/service-credentials', [
            'external_service' => 'nowhere', 'client_id' => 'c', 'client_secret' => 's', 'redirect_uri' => self::$redirectUri,
        ]));
        $record('POST service-credentials: plain http redirect', $this->postJson($p.'/service-credentials', [
            'external_service' => 'google-health', 'client_id' => 'c', 'client_secret' => 's', 'redirect_uri' => 'http://life-log.example.test/callback',
        ]));
        $record('POST service-credentials', $this->storeGoogleCredential());
        $record('POST service-credentials: configured already', $this->storeGoogleCredential());
        $record('GET service-credentials', $this->getJson($p.'/service-credentials'));
        $record('PUT service-credentials/{service}: not found', $this->putJson($p.'/service-credentials/nowhere', ['client_id' => 'c']));
        $record('PUT service-credentials/{service}: secret rotated', $this->putJson($p.'/service-credentials/google-health', [
            'client_secret' => 'upgrade-client-secret-2', 'redirect_uri' => 'HTTPS://Life-Log.Example.Test:443/callback',
        ]));
        $record('PUT service-credentials/{service}: bad redirect', $this->putJson($p.'/service-credentials/google-health', [
            'redirect_uri' => 'https://life-log.example.test/callback?x=1',
        ]));
        $record('POST service-credentials/{service}/verify', $this->postJson($p.'/service-credentials/google-health/verify'));
        $record('POST service-credentials/{service}/verify: not found', $this->postJson($p.'/service-credentials/nowhere/verify'));

        // Connected accounts
        $record('GET connected-accounts: none', $this->getJson($p.'/connected-accounts'));
        $record('POST connected-accounts: unknown service', $this->postJson($p.'/connected-accounts', ['external_service' => 'nowhere']));
        $record('POST connected-accounts: no service', $this->postJson($p.'/connected-accounts', []));
        [$begun, $state] = $this->beginGoogleConnection();
        $record('POST connected-accounts', $begun);
        $record('POST connected-accounts/callback: wrong state', $this->postJson($p.'/connected-accounts/callback', [
            'external_service' => 'google-health', 'state' => str_repeat('0', 64), 'code' => 'c', 'redirect_uri' => self::$redirectUri,
        ]));
        $record('POST connected-accounts/callback: missing code', $this->postJson($p.'/connected-accounts/callback', [
            'external_service' => 'google-health', 'state' => $state, 'redirect_uri' => self::$redirectUri,
        ]));
        $account = $record('POST connected-accounts/callback', $this->completeGoogleConnection($state))->json('id');
        $record('POST connected-accounts/callback: used already', $this->completeGoogleConnection($state));
        $record('GET connected-accounts', $this->getJson($p.'/connected-accounts'));
        $record('GET connected-accounts/{id}', $this->getJson($p.'/connected-accounts/'.$account));
        $record('GET connected-accounts/{id}: not found', $this->getJson($p.'/connected-accounts/'.$missing));
        $record('POST connected-accounts/{id}/sync', $this->postJson($p.'/connected-accounts/'.$account.'/sync'));
        $record('POST connected-accounts/{id}/sync: not found', $this->postJson($p.'/connected-accounts/'.$missing.'/sync'));
        $record('DELETE service-credentials/{service}', $this->deleteJson($p.'/service-credentials/google-health'));
        $record('GET connected-accounts/{id}: needs attention', $this->getJson($p.'/connected-accounts/'.$account));
        $record('POST connected-accounts/{id}/sync: needs attention', $this->postJson($p.'/connected-accounts/'.$account.'/sync'));
        $record('DELETE service-credentials/{service}: not found', $this->deleteJson($p.'/service-credentials/google-health'));
        $record('DELETE connected-accounts/{id}', $this->deleteJson($p.'/connected-accounts/'.$account));
        $record('DELETE connected-accounts/{id}: not found', $this->deleteJson($p.'/connected-accounts/'.$account));

        // Removals and another person's records
        $this->signInAs(UpgradeTestCase::OTHER_USER_ID);
        $record('GET entry/{id}: another person\'s', $this->getJson($url('entry', 'show', $entry)));
        $record('DELETE location/{id}: another person\'s', $this->deleteJson($url('location', 'destroy', $location)));
        $this->signInAs();
        $record('DELETE entry/{id}', $this->deleteJson($url('entry', 'destroy', $entry)));
        $record('DELETE entry/{id}: removed already', $this->deleteJson($url('entry', 'destroy', $entry)));
        $record('DELETE location/{id}', $this->deleteJson($url('location', 'destroy', $location)));
        $record('GET location: removed', $this->getJson($url('location', 'index')));

        $this->google->take();

        return $out;
    }

    /** The authorisation address with its random state replaced by a marker. */
    protected static function maskState(string $url): string
    {
        $parts = explode('?', $url, 2);
        if (count($parts) !== 2) {
            return $url;
        }
        parse_str($parts[1], $query);
        if (isset($query['state']) && is_string($query['state']) && strlen($query['state']) === 64 && ctype_xdigit($query['state'])) {
            $query['state'] = '<state>';
        }

        return $parts[0].'?'.http_build_query($query);
    }
}
