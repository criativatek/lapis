<?php

namespace Tests\Feature\Ai;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Real concurrency on MySQL: several processes, each with its own connection,
 * ask for the last of the balance at the same time.
 *
 * The rows are committed through a second connection, outside the test's own
 * transaction, in a month no other test uses, and removed afterwards.
 */
#[Group('serial')]
class AiGlobalBudgetConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    private const MONTH = '2037-01';

    #[Test]
    public function simultaneous_processes_cannot_spend_the_same_balance(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Row locks need MySQL; SQLite has the deterministic equivalent in AiGlobalBudgetTest.');
        }

        $connection = config('database.connections.'.config('database.default'));
        config(['database.connections.budget_outside' => $connection]);
        $outside = DB::connection('budget_outside');
        $clean = function () use ($outside): void {
            $outside->table('ai_budget_operations')->where('month', self::MONTH)->delete();
            $outside->table('ai_budget_months')->where('month', self::MONTH)->delete();
        };
        $clean();

        try {
            // Room for exactly one maximum (100 cents) out of 1000; alerts and
            // the first-refusal note already given, so only the ledger is written.
            $outside->table('ai_budget_months')->insert([
                'month' => self::MONTH, 'reserved_micros' => 0, 'settled_micros' => 8_900_000,
                'alert_level' => 100, 'exhausted_at' => '2037-01-01 00:00:00',
            ]);

            // Hold the month's row so that every process is queued on it before
            // any of them can read the balance.
            $outside->beginTransaction();
            $outside->table('ai_budget_months')->where('month', self::MONTH)->lockForUpdate()->first();

            $processes = [];
            for ($i = 0; $i < 5; $i++) {
                $pipes = [];
                $process = proc_open(
                    [PHP_BINARY, base_path('tests/Support/reserve_ai_budget.php')],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    base_path(),
                    array_merge(getenv(), [
                        'APP_ENV' => 'testing',
                        'APP_KEY' => (string) config('app.key'),
                        'DB_CONNECTION' => 'mysql',
                        'DB_HOST' => (string) $connection['host'],
                        'DB_PORT' => (string) $connection['port'],
                        'DB_DATABASE' => (string) $connection['database'],
                        'DB_USERNAME' => (string) $connection['username'],
                        'DB_PASSWORD' => (string) $connection['password'],
                        'CACHE_STORE' => 'array',
                    ]),
                );
                $this->assertIsResource($process);
                $processes[] = [$process, $pipes];
            }

            // Wait until each one has said it is about to reserve.
            foreach ($processes as [, $pipes]) {
                $this->assertSame('ready', trim((string) fgets($pipes[1])));
            }
            usleep(1_000_000);
            $outside->commit();

            $results = [];
            foreach ($processes as [$process, $pipes]) {
                $results[] = trim((string) stream_get_contents($pipes[1])).trim((string) stream_get_contents($pipes[2]));
                proc_close($process);
            }

            sort($results);
            $this->assertSame(['refused', 'refused', 'refused', 'refused', 'reserved'], $results);
            $this->assertSame(1, $outside->table('ai_budget_operations')->where('month', self::MONTH)->count());
            $this->assertSame(1_000_000, (int) $outside->table('ai_budget_months')->where('month', self::MONTH)->value('reserved_micros'));
        } finally {
            if ($outside->transactionLevel() > 0) {
                $outside->rollBack();
            }
            $clean();
            DB::purge('budget_outside');
        }
    }
}
