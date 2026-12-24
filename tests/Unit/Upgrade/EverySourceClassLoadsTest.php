<?php

namespace Tests\Unit\Upgrade;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every PHP file of the package's source directory, and every migration
 * the package ships, loads on the framework line the tests run on. A method
 * whose signature no longer matches the framework class or interface it
 * overrides or implements is a fatal error when its class loads, whether
 * or not a test uses that class, so each file is loaded in its own PHP
 * process, with deprecations left out, and must end with exit 0 and
 * nothing on stderr.
 *
 * Files are found by name only, relative to the package:
 * - a file under src/ (ClarionApp\LifeLogBackend\ maps to it) must declare
 *   the class its path names;
 * - a file under database/migrations/ returns an anonymous migration and is
 *   required in the child, which must exit 0;
 * - a new file fails the inventory so it is decided by hand.
 *
 * Four controllers extend App\Http\Controllers\Controller, which the host
 * application provides; the child defines the same stub the suite's
 * TestCase defines before loading anything.
 *
 * Also: the __construct(), handle() and __invoke() parameters over every
 * class that are typed with a class or interface and have a default value,
 * computed by reflection. The framework's container treats such defaults
 * differently on later lines (from Laravel 12 it passes the default instead
 * of building the class), so each is decided by hand:
 * - AccountSyncRunner and BackfillRunner are built by the container (scoped
 *   bindings); each of their nullable class-typed parameters falls back to
 *   app(<the same class>) when it is null, so the container passing the
 *   default gives the instance it would have built;
 * - GoogleHealthService is built with `new` by the provider's registry
 *   closure, which passes the client itself; a null recorder falls back to
 *   app(UnmappedTypeRecorder::class);
 * - the others are events and value objects (a date, an enum, a cursor, a
 *   projector) the package always builds with `new` or a named
 *   constructor, never through the container.
 */
class EverySourceClassLoadsTest extends TestCase
{
    private const NAMESPACE = 'ClarionApp\\LifeLogBackend\\';

    private const LOADER = <<<'PHP'
        require $argv[1];
        if (! class_exists('App\Http\Controllers\Controller')) {
            eval('namespace App\Http\Controllers { class Controller { } }');
        }
        if ($argv[2] === 'class') {
            $class = $argv[3];
            $loaded = class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class);
            fwrite(STDOUT, $loaded ? 'loaded' : 'missing');
        } else {
            $migration = require $argv[3];
            fwrite(STDOUT, $migration instanceof Illuminate\Database\Migrations\Migration ? 'loaded' : 'not a migration');
        }
        PHP;

    private static function packageRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<string> every PHP file under $relativeRoot of the package, relative to it, sorted */
    private static function filesUnder(string $relativeRoot): array
    {
        $root = self::packageRoot().DIRECTORY_SEPARATOR.$relativeRoot;
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $entry) {
            if ($entry->getExtension() === 'php') {
                $files[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($root) + 1));
            }
        }
        sort($files);

        return $files;
    }

    /** @return array<string, string> path under src/ => class */
    private static function sourceClasses(): array
    {
        $classes = [];
        foreach (self::filesUnder('src') as $relative) {
            $classes[$relative] = self::NAMESPACE.str_replace('/', '\\', substr($relative, 0, -4));
        }

        return $classes;
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function loadableFiles(): array
    {
        $sets = [];
        foreach (self::sourceClasses() as $relative => $class) {
            $sets['src/'.$relative] = ['src/'.$relative, 'class', $class];
        }
        foreach (self::filesUnder('database/migrations') as $relative) {
            $path = 'database/migrations/'.$relative;
            $sets[$path] = [$path, 'migration', self::packageRoot().DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'migrations'.DIRECTORY_SEPARATOR.$relative];
        }

        return $sets;
    }

    #[Test]
    public function the_source_directory_holds_the_known_files(): void
    {
        $this->assertSame([
            'Commands/BackfillAccountCommand.php',
            'Commands/BackfillAccountsCommand.php',
            'Commands/ProbeNotWornExclusionCommand.php',
            'Commands/PromoteMeasurementsCommand.php',
            'Commands/PromoteSessionsCommand.php',
            'Commands/PruneConnectionAttemptsCommand.php',
            'Commands/PruneRawMeasurementsCommand.php',
            'Commands/PruneRawSessionsCommand.php',
            'Commands/PruneSyncAttemptsCommand.php',
            'Commands/RollupMeasurementsCommand.php',
            'Commands/SyncAccountCommand.php',
            'Commands/SyncAccountsCommand.php',
            'Commands/SyncVocabularyClassificationsCommand.php',
            'Connection/AccountDisconnector.php',
            'Connection/ConnectionAttemptFactory.php',
            'Connection/ConnectionAttemptVerifier.php',
            'Connection/ConnectionCompleter.php',
            'Connection/ConnectionProjector.php',
            'Connection/GrantedScopeResolver.php',
            'Connection/RedirectUriValidator.php',
            'Contracts/ExternalHealthService.php',
            'Contracts/FailureKind.php',
            'Controllers/ConnectedAccountController.php',
            'Controllers/EntryController.php',
            'Controllers/HealthMetricController.php',
            'Controllers/LocationController.php',
            'Controllers/ServiceCredentialController.php',
            'Credentials/CredentialVerifier.php',
            'Credentials/ServiceCredentialProvider.php',
            'Credentials/VerificationOutcome.php',
            'Events/ConnectedAccountNeedsAttention.php',
            'Events/ConnectedAccountStatusChanged.php',
            'Exceptions/DuplicateServiceRegistrationException.php',
            'Exceptions/HealthServiceFailure.php',
            'Exceptions/ImplausibleTimestampException.php',
            'Exceptions/ServiceNotConfiguredException.php',
            'Exceptions/UnconvertibleUnitException.php',
            'Exceptions/UnknownServiceException.php',
            'External/AuthorizationGrant.php',
            'External/ConnectionResult.php',
            'External/DisconnectResult.php',
            'External/HealthServiceRegistry.php',
            'External/PageCursor.php',
            'External/RenewalResult.php',
            'External/ResultPage.php',
            'External/TranslatedMeasurement.php',
            'External/TranslatedSession.php',
            'Google/Api/ApiVersion.php',
            'Google/Api/GoogleErrorMapper.php',
            'Google/Api/GoogleHealthClient.php',
            'Google/Api/ScopeInsufficientException.php',
            'Google/GoogleHealthService.php',
            'Google/Mapping/AggregateSource.php',
            'Google/Mapping/DataTypeMap.php',
            'Google/Mapping/MeasurementTranslator.php',
            'Google/Mapping/SessionTranslator.php',
            'Google/Mapping/UnitMap.php',
            'Google/Oauth/GoogleOauthFlow.php',
            'Google/Oauth/ScopeBundle.php',
            'Google/Paging/GoogleCursor.php',
            'Google/Probe/NotWornExclusionProbe.php',
            'Google/Probe/NotWornExclusionResult.php',
            'Jobs/BackfillConnectedAccountJob.php',
            'Jobs/SyncConnectedAccountJob.php',
            'LifeLogBackendServiceProvider.php',
            'Models/AccountAuthorization.php',
            'Models/AccountBackfillState.php',
            'Models/AccountSyncState.php',
            'Models/ConnectedAccount.php',
            'Models/ConnectionAttempt.php',
            'Models/Entry.php',
            'Models/HealthMetric.php',
            'Models/HealthSession.php',
            'Models/Location.php',
            'Models/MeasurementRollupQueue.php',
            'Models/MeasurementTypeClassification.php',
            'Models/RawHealthSession.php',
            'Models/RawMeasurement.php',
            'Models/ServiceCredential.php',
            'Models/SyncAttempt.php',
            'Models/UnmappedTypeRecord.php',
            'Services/DirectMeasurementPromoter.php',
            'Services/HourlyMeasurementRollup.php',
            'Services/RawMeasurementWriter.php',
            'Services/RawSessionWriter.php',
            'Services/SessionPromoter.php',
            'Services/UnmappedTypeRecorder.php',
            'Support/Decimal4.php',
            'Support/MeasurementBucket.php',
            'Support/RecordedAtValidator.php',
            'Support/UnitConverter.php',
            'Sync/AccountSyncRunner.php',
            'Sync/BackfillResult.php',
            'Sync/BackfillRunner.php',
            'Sync/BackfillTypeOutcome.php',
            'Sync/BackfillWindow.php',
            'Sync/FailurePolicy.php',
            'Sync/FailureResponse.php',
            'Sync/NeedsAttentionReason.php',
            'Sync/RequestBudget.php',
            'Sync/SyncAttemptRecorder.php',
            'Sync/SyncLock.php',
            'Sync/SyncOutcome.php',
            'Sync/SyncResult.php',
            'Sync/SyncTrigger.php',
            'Sync/SyncWindow.php',
            'Sync/TokenRefreshCoordinator.php',
            'Sync/TypeSegment.php',
            'Sync/WindowPlanner.php',
            'Vocabulary/MeasurementType.php',
            'Vocabulary/ReplicationMode.php',
            'Vocabulary/SessionType.php',
            'Vocabulary/SummaryValue.php',
            'Vocabulary/Vocabulary.php',
        ], self::filesUnder('src'), 'a new source file is added to this inventory once it is decided how it loads');
    }

    #[Test]
    public function the_migrations_directory_holds_the_known_files(): void
    {
        $this->assertSame([
            '2024_08_22_000000_create_life_log_locations_table.php',
            '2024_08_22_000001_create_life_log_health_metrics_table.php',
            '2024_08_22_000002_create_life_log_entries_table.php',
            '2024_08_22_000003_create_life_log_contact_entry_table.php',
            '2024_08_22_000004_create_life_log_contact_location_table.php',
            '2026_07_19_000001_create_life_log_raw_measurements_table.php',
            '2026_07_19_000002_create_life_log_measurement_type_classifications_table.php',
            '2026_07_19_000003_create_life_log_measurement_rollup_queue_table.php',
            '2026_07_19_000004_add_provenance_to_life_log_health_metrics_table.php',
            '2026_07_19_000005_widen_life_log_health_metrics_value_column.php',
            '2026_07_19_000006_create_life_log_raw_health_sessions_table.php',
            '2026_07_19_000007_create_life_log_health_sessions_table.php',
            '2026_07_19_000008_create_life_log_unmapped_type_records_table.php',
            '2026_07_20_000001_create_life_log_connected_accounts_table.php',
            '2026_07_20_000002_create_life_log_account_sync_states_table.php',
            '2026_07_20_000003_create_life_log_sync_attempts_table.php',
            '2026_07_21_000001_create_life_log_service_credentials_table.php',
            '2026_07_21_000002_create_life_log_connection_attempts_table.php',
            '2026_07_21_000003_create_life_log_account_authorizations_table.php',
            '2026_07_21_000004_add_needs_attention_reason_to_life_log_account_sync_states_table.php',
            '2026_07_22_000001_create_life_log_account_backfill_states_table.php',
            '2026_07_22_000002_add_scale_indexes_and_promoted_at_to_life_log_raw_measurements_table.php',
        ], self::filesUnder('database/migrations'), 'a new migration is added to this inventory once it is decided how it loads');
    }

    #[Test]
    #[DataProvider('loadableFiles')]
    public function the_file_loads_in_its_own_process(string $relative, string $kind, string $target): void
    {
        [$exit, $stdout, $stderr] = self::loadInChild($kind, $target);

        $this->assertSame('', trim($stderr), "{$relative} loads with nothing on stderr");
        $this->assertSame(0, $exit, "{$relative} loads with exit 0");
        $this->assertSame('loaded', $stdout, $kind === 'class' ? "{$relative} declares {$target}" : "{$relative} returns a migration");
    }

    #[Test]
    public function the_class_typed_defaults_are_the_decided_ones(): void
    {
        // Reflection loads the classes into this process, where a fatal
        // error would end the whole run, so only once each has loaded in a
        // child of its own.
        $unloadable = [];
        foreach (self::sourceClasses() as $relative => $class) {
            [$exit, $stdout, $stderr] = self::loadInChild('class', $class);
            if ($exit !== 0 || $stdout !== 'loaded' || trim($stderr) !== '') {
                $unloadable[] = $relative;
            }
        }
        $this->assertSame([], $unloadable, 'every class loads in a child process first (see its own data set)');

        if (! class_exists('App\Http\Controllers\Controller')) {
            eval('namespace App\Http\Controllers { class Controller { } }');
        }

        $found = [];
        foreach (self::sourceClasses() as $class) {
            $reflection = new \ReflectionClass($class);
            foreach (['__construct', 'handle', '__invoke'] as $name) {
                if (! $reflection->hasMethod($name)) {
                    continue;
                }
                $method = $reflection->getMethod($name);
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                foreach ($method->getParameters() as $parameter) {
                    if (! $parameter->isDefaultValueAvailable() || ! self::hasClassType($parameter->getType())) {
                        continue;
                    }
                    $found[] = "{$class}::{$name}() \${$parameter->getName()}";
                }
            }
        }
        sort($found);

        $this->assertSame([
            'ClarionApp\\LifeLogBackend\\Events\\ConnectedAccountStatusChanged::__construct() $projector',
            'ClarionApp\\LifeLogBackend\\External\\AuthorizationGrant::__construct() $expiresAt',
            'ClarionApp\\LifeLogBackend\\External\\RenewalResult::__construct() $expiresAt',
            'ClarionApp\\LifeLogBackend\\External\\ResultPage::__construct() $nextCursor',
            'ClarionApp\\LifeLogBackend\\Google\\Api\\GoogleHealthClient::__construct() $aggregateSource',
            'ClarionApp\\LifeLogBackend\\Google\\GoogleHealthService::__construct() $httpClient',
            'ClarionApp\\LifeLogBackend\\Google\\GoogleHealthService::__construct() $unmappedRecorder',
            'ClarionApp\\LifeLogBackend\\Sync\\AccountSyncRunner::__construct() $budget',
            'ClarionApp\\LifeLogBackend\\Sync\\AccountSyncRunner::__construct() $credentials',
            'ClarionApp\\LifeLogBackend\\Sync\\AccountSyncRunner::__construct() $planner',
            'ClarionApp\\LifeLogBackend\\Sync\\AccountSyncRunner::__construct() $tokenRefresh',
            'ClarionApp\\LifeLogBackend\\Sync\\BackfillRunner::__construct() $budget',
            'ClarionApp\\LifeLogBackend\\Sync\\BackfillRunner::__construct() $planner',
            'ClarionApp\\LifeLogBackend\\Sync\\FailureResponse::__construct() $needsAttentionReason',
            'ClarionApp\\LifeLogBackend\\Sync\\SyncResult::__construct() $failureKind',
            'ClarionApp\\LifeLogBackend\\Sync\\SyncResult::__construct() $finishedAt',
            'ClarionApp\\LifeLogBackend\\Sync\\SyncResult::__construct() $startedAt',
        ], $found);
    }

    /**
     * Loads one class, or requires one migration file, in a child PHP
     * process with deprecations left out.
     *
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private static function loadInChild(string $kind, string $target): array
    {
        $reporting = E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED;
        $command = [
            PHP_BINARY,
            '-d', 'error_reporting='.$reporting,
            '-d', 'display_errors=stderr',
            '-d', 'log_errors=0',
            '-r', self::LOADER,
            self::packageRoot().DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php',
            $kind,
            $target,
        ];

        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::packageRoot());
        if (! is_resource($process)) {
            return [-1, '', 'the child process could not be started'];
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    private static function hasClassType(?\ReflectionType $type): bool
    {
        if ($type instanceof \ReflectionNamedType) {
            return ! $type->isBuiltin();
        }
        if ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType) {
            foreach ($type->getTypes() as $inner) {
                if (self::hasClassType($inner)) {
                    return true;
                }
            }
        }

        return false;
    }
}
