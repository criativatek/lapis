<?php

namespace Tests\Feature\Database;

use App\Models\BillingProfile;
use App\Models\FounderSeat;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Support\Commercial\FounderSeats;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * VÁRIOS COMPRADORES AO MESMO TEMPO, sem um único erro 500.
 *
 * O SQLite não tem concorrência nem bloqueios de intervalo: só o MySQL, com um
 * processo por comprador, mostra um deadlock. Opt-in, como as outras garantias:
 *
 *     FOUNDER_MYSQL_SCRATCH=1 php artisan test --filter=FounderCheckoutConcurrency
 */
class FounderCheckoutConcurrencyMysqlTest extends TestCase
{
    private const DATABASE = 'lapis_founder_concurrency';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('FOUNDER_MYSQL_SCRATCH') !== '1') {
            $this->markTestSkipped('Defina FOUNDER_MYSQL_SCRATCH=1 para correr as garantias de MySQL.');
        }

        try {
            (new PDO('mysql:host=127.0.0.1;port='.env('DB_PORT', '3306'), 'root', ''))
                ->exec('CREATE DATABASE IF NOT EXISTS `'.self::DATABASE.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (PDOException) {
            $this->markTestSkipped('Não há MySQL à escuta em 127.0.0.1:'.env('DB_PORT', '3306').'.');
        }

        Config::set('database.connections.founder_concurrency', array_merge((array) config('database.connections.mysql'), [
            'host' => '127.0.0.1', 'port' => env('DB_PORT', '3306'), 'database' => self::DATABASE,
            'username' => 'root', 'password' => '', 'url' => null,
        ]));
        DB::setDefaultConnection('founder_concurrency');
        $this->artisan('migrate:fresh', ['--database' => 'founder_concurrency', '--force' => true])->assertExitCode(0);
        $this->seed(EntitlementsSeeder::class);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('sqlite');

        parent::tearDown();
    }

    #[Test]
    public function buyers_from_different_accounts_never_deadlock(): void
    {
        foreach (range(1, 5) as $round) {
            $buyers = User::factory()->count(6)->create();

            $this->assertAllSucceed($this->buyInParallel($buyers->pluck('id')->all()), "ronda {$round}");
        }

        $this->assertSame(30, FounderSeat::query()->count());
        $this->assertSame(30, BillingProfile::withoutGlobalScopes()->count());
    }

    #[Test]
    public function expired_reservations_coming_back_while_others_buy_never_fail(): void
    {
        $seats = app(FounderSeats::class);
        $returning = User::factory()->count(3)->create();

        foreach ($returning as $user) {
            $seats->claim($user->personalOrganization()->fresh());
        }

        FounderSeat::query()->update(['reserved_until' => Carbon::parse('2020-01-01')]);
        $new = User::factory()->count(5)->create();

        $this->assertAllSucceed($this->buyInParallel([...$returning->pluck('id'), ...$new->pluck('id')]), 'regresso');
        $this->assertSame(8, FounderSeat::query()->count());
    }

    #[Test]
    public function a_double_submission_of_one_account_gets_one_reference(): void
    {
        $user = User::factory()->create();

        $outputs = $this->buyInParallel([$user->id, $user->id, $user->id]);

        $this->assertAllSucceed($outputs, 'duplo envio');
        $this->assertCount(1, array_unique($outputs));
        $this->assertSame(1, SubscriptionPayment::withoutGlobalScopes()->count());
    }

    /**
     * @param  list<int>  $userIds
     * @return list<string>
     */
    private function buyInParallel(array $userIds): array
    {
        $startAt = microtime(true) + 8;
        $environment = [
            'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1',
            'DB_PORT' => (string) env('DB_PORT', '3306'), 'DB_DATABASE' => self::DATABASE, 'DB_USERNAME' => 'root',
            'DB_PASSWORD' => '', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'null', 'BILLING_BANK_IBAN' => 'PT50000000000000000000000',
        ];

        $processes = array_map(function (int $userId) use ($startAt, $environment): Process {
            $process = new Process([PHP_BINARY, base_path('tests/Support/founder_checkout_worker.php'), (string) $userId, (string) $startAt], base_path(), $environment, timeout: 300);
            $process->start();

            return $process;
        }, $userIds);

        return array_map(function (Process $process): string {
            $process->wait();

            return trim($process->getOutput().$process->getErrorOutput());
        }, $processes);
    }

    /** @param list<string> $outputs */
    private function assertAllSucceed(array $outputs, string $context): void
    {
        foreach ($outputs as $output) {
            $this->assertStringStartsWith('OK ', $output, $context);
        }
    }
}
