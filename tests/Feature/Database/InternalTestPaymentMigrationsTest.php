<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * As duas migrações dos pedidos de transferência: a coluna `expires_at` e o estado
 * `internal_test` (com a regra de que um teste não tem data de pagamento).
 *
 * Idempotentes, reversíveis e capazes de terminar uma execução que falhou a meio.
 * Em SQLite não há regras CHECK: a segunda migração não faz nada e só se verifica
 * que corre; a primeira mexe na coluna nos dois motores.
 *
 * SEM DDL DEPOIS DE CRIAR DADOS, como o teste da migração dos pedidos de acesso
 * experimental: em MySQL um ALTER TABLE confirma a transação do teste. O teste que
 * cria dados recusa-se antes de qualquer DDL.
 */
class InternalTestPaymentMigrationsTest extends TestCase
{
    use RefreshDatabase;

    private function migration(string $name): object
    {
        return require database_path("migrations/{$name}.php");
    }

    private function mysql(): bool
    {
        return DB::connection()->getDriverName() === 'mysql';
    }

    /** @return array{0: string|null, 1: int} */
    private function rule(string $name): array
    {
        $rows = DB::select(
            'SELECT cc.CHECK_CLAUSE AS clause FROM information_schema.CHECK_CONSTRAINTS cc
               JOIN information_schema.TABLE_CONSTRAINTS tc
                 ON tc.CONSTRAINT_SCHEMA = cc.CONSTRAINT_SCHEMA AND tc.CONSTRAINT_NAME = cc.CONSTRAINT_NAME
              WHERE cc.CONSTRAINT_SCHEMA = DATABASE() AND cc.CONSTRAINT_NAME = ? AND tc.TABLE_NAME = ?',
            [$name, 'subscription_payments'],
        );

        return [$rows === [] ? null : (string) $rows[0]->clause, count($rows)];
    }

    #[Test]
    public function the_expiry_column_is_additive_idempotent_and_reversible(): void
    {
        $migration = $this->migration('2027_03_31_000100_add_expires_at_to_subscription_payments');

        $this->assertTrue(Schema::hasColumn('subscription_payments', 'expires_at'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('subscription_payments', 'expires_at'));

        $migration->down();
        $this->assertFalse(Schema::hasColumn('subscription_payments', 'expires_at'));
        $migration->down();
        $this->assertFalse(Schema::hasColumn('subscription_payments', 'expires_at'));

        $migration->up();
        $this->assertTrue(Schema::hasColumn('subscription_payments', 'expires_at'));
    }

    #[Test]
    public function the_status_rules_are_idempotent_reversible_and_finish_a_half_run(): void
    {
        $migration = $this->migration('2027_03_31_000200_allow_internal_test_subscription_payments');

        if (! $this->mysql()) {
            $migration->up();
            $migration->up();
            $migration->down();
            $migration->up();
            $this->assertTrue(true);

            return;
        }

        [$status, $count] = $this->rule('subscription_payments_status_check');
        $this->assertStringContainsString('internal_test', (string) $status);
        $this->assertSame(1, $count);
        $this->assertStringContainsString('paid_at', (string) $this->rule('subscription_payments_internal_test_check')[0]);

        $migration->up();
        $this->assertSame([$status, 1], $this->rule('subscription_payments_status_check'));

        $migration->down();
        [$down] = $this->rule('subscription_payments_status_check');
        $this->assertStringNotContainsString('internal_test', (string) $down);
        $this->assertStringContainsString('cancelled', (string) $down);
        $this->assertSame([null, 0], $this->rule('subscription_payments_internal_test_check'));
        $migration->down();
        $this->assertSame([$down, 1], $this->rule('subscription_payments_status_check'));

        $migration->up();
        $this->assertStringContainsString('internal_test', (string) $this->rule('subscription_payments_status_check')[0]);
        $this->assertSame(1, $this->rule('subscription_payments_internal_test_check')[1]);

        // Uma execução que falhou entre retirar e criar a regra de estados: só a cria.
        DB::statement('ALTER TABLE subscription_payments DROP CHECK subscription_payments_status_check');
        $migration->up();
        $this->assertStringContainsString('internal_test', (string) $this->rule('subscription_payments_status_check')[0]);
        $this->assertSame(1, $this->rule('subscription_payments_status_check')[1]);
    }

    #[Test]
    public function the_reversal_refuses_with_marked_tests_before_any_ddl(): void
    {
        $organization = User::factory()->create(['name' => 'Docente Fictícia da Migração'])->personalOrganization();
        DB::table('subscription_payments')->insert([
            'ulid' => strtolower((string) Str::ulid()),
            'organization_id' => $organization->getKey(),
            'amount_cents' => 2990,
            'currency' => 'EUR',
            'status' => 'internal_test',
            'provider' => 'bank_transfer',
            'provider_reference' => 'LPRO-TSTMGR',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $before = $this->mysql() ? $this->rule('subscription_payments_status_check') : null;

        try {
            $this->migration('2027_03_31_000200_allow_internal_test_subscription_payments')->down();
            $this->fail('a descida devia recusar com testes marcados');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('internal tests', $exception->getMessage());
        }

        if ($this->mysql()) {
            $this->assertSame($before, $this->rule('subscription_payments_status_check'));
        }
    }

    #[Test]
    public function mysql_refuses_a_test_with_a_payment_date(): void
    {
        if (! $this->mysql()) {
            $this->markTestSkipped('As regras CHECK só existem em MySQL/MariaDB.');
        }

        $organization = User::factory()->create()->personalOrganization();

        $this->expectException(QueryException::class);
        DB::table('subscription_payments')->insert([
            'ulid' => strtolower((string) Str::ulid()),
            'organization_id' => $organization->getKey(),
            'amount_cents' => 2990,
            'currency' => 'EUR',
            'status' => 'internal_test',
            'paid_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
