<?php

namespace Tests\Support;

use ClarionApp\EloquentMultiChainBridge\Commands\NewBlock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;

/**
 * Applies a published payload on a database connection through the
 * bridge's real receive path, the datastream:new-block command, as one
 * block, the way the chain delivers it to a node, and says whether the
 * receiving database took it.
 */
final class ReplicatesRows
{
    /**
     * Apply one payload ({tableName, tableData} as JSON) on $connection.
     * Returns null when the block applied and the row it names is present
     * in its table afterwards, or the receiver's refusal (the error's class
     * and message; for a database refusal the driver's own message, without
     * the statement, whose values vary) when it refused the payload.
     */
    public static function apply(string $raw, string $connection): ?string
    {
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection($connection);

        try {
            $block = ['vout' => [['items' => [['data' => bin2hex($raw)]]]]];
            Artisan::registerCommand(app()->make(NewBlock::class));
            try {
                $exit = Artisan::call('datastream:new-block', ['data' => json_encode($block)]);
            } catch (QueryException $e) {
                return get_class($e).': '.($e->getPrevious()?->getMessage() ?? $e->getMessage());
            } catch (\Throwable $e) {
                return get_class($e).': '.$e->getMessage();
            }
            Assert::assertSame(0, $exit, 'the block applied');

            $decoded = json_decode($raw, true);
            $table = (string) ($decoded['tableName'] ?? '');
            $id = $decoded['tableData']['id'] ?? null;
            if ($table !== '' && $id !== null) {
                Assert::assertNotNull(
                    DB::connection($connection)->table($table)->where('id', $id)->first(),
                    "the replicated row {$id} is present in {$table} on {$connection}"
                );
            }

            return null;
        } finally {
            DB::setDefaultConnection($previous);
        }
    }
}
