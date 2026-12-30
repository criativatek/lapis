<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * A migração que acrescenta o estado `withdrawn` à regra de estados dos pedidos de acesso
 * experimental (`ea_requests_status_check`, só em MySQL/MariaDB): idempotente, reversível sem
 * retirados e capaz de terminar uma execução que falhou a meio (regra ausente → só cria).
 *
 * SEM DDL DEPOIS DE CRIAR DADOS: em MySQL um ALTER TABLE confirma a transação do teste, e os dados
 * criados ficariam para os testes seguintes. Por isso o teste com DDL não cria dados, e o que cria
 * dados (a recusa com retirados) recusa-se antes de qualquer DDL. Em SQLite não há regra: a migração
 * não faz nada e só se verifica que corre.
 */
class ExperimentalAccessRequestStatusMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2027_03_22_000100_allow_withdrawn_experimental_access_requests.php');
    }

    private function mysql(): bool
    {
        return DB::connection()->getDriverName() === 'mysql';
    }

    /** A cláusula atual da regra (ou null se não existir) e quantas regras com esse nome há na tabela. */
    private function rule(): array
    {
        $rows = DB::select(
            'SELECT cc.CHECK_CLAUSE AS clause FROM information_schema.CHECK_CONSTRAINTS cc
               JOIN information_schema.TABLE_CONSTRAINTS tc
                 ON tc.CONSTRAINT_SCHEMA = cc.CONSTRAINT_SCHEMA AND tc.CONSTRAINT_NAME = cc.CONSTRAINT_NAME
              WHERE cc.CONSTRAINT_SCHEMA = DATABASE() AND cc.CONSTRAINT_NAME = ? AND tc.TABLE_NAME = ?',
            ['ea_requests_status_check', 'experimental_access_requests'],
        );

        return [$rows === [] ? null : (string) $rows[0]->clause, count($rows)];
    }

    #[Test]
    public function the_status_rule_is_idempotent_reversible_and_finishes_a_half_run(): void
    {
        $migration = $this->migration();

        if (! $this->mysql()) {
            // Sem regra a trocar: sobe e desce sem fazer nada.
            $migration->up();
            $migration->up();
            $migration->down();
            $migration->up();
            $this->assertTrue(true);

            return;
        }

        // Depois das migrações, a regra já aceita `withdrawn`; subir de novo não muda nada.
        [$clause, $count] = $this->rule();
        $this->assertStringContainsString('withdrawn', (string) $clause);
        $migration->up();
        $this->assertSame([$clause, 1], $this->rule());
        $this->assertSame(1, $count);

        // Descer repõe a regra sem `withdrawn`; descer de novo não muda nada.
        $migration->down();
        [$down, $downCount] = $this->rule();
        $this->assertStringNotContainsString('withdrawn', (string) $down);
        $this->assertStringContainsString('cancelled', (string) $down);
        $this->assertSame(1, $downCount);
        $migration->down();
        $this->assertSame([$down, 1], $this->rule());

        // Subir volta a aceitar `withdrawn`.
        $migration->up();
        $this->assertStringContainsString('withdrawn', (string) $this->rule()[0]);

        // Uma execução que falhou entre retirar e criar a regra: sem regra, a migração só a cria.
        DB::statement('ALTER TABLE experimental_access_requests DROP CHECK ea_requests_status_check');
        $this->assertSame([null, 0], $this->rule());
        $migration->up();
        [$recreated, $recreatedCount] = $this->rule();
        $this->assertStringContainsString('withdrawn', (string) $recreated);
        $this->assertSame(1, $recreatedCount);

        // O mesmo na descida.
        DB::statement('ALTER TABLE experimental_access_requests DROP CHECK ea_requests_status_check');
        $migration->down();
        $this->assertStringNotContainsString('withdrawn', (string) $this->rule()[0]);
        $migration->up();
        $this->assertStringContainsString('withdrawn', (string) $this->rule()[0]);
    }

    #[Test]
    public function the_reversal_refuses_with_withdrawn_requests_before_any_ddl(): void
    {
        $teacher = User::factory()->create(['name' => 'Professora Fictícia da Migração']);
        DB::table('experimental_access_requests')->insert([
            'ulid' => (string) Str::ulid(),
            'organization_id' => $teacher->personalOrganization()->getKey(),
            'user_id' => $teacher->getKey(),
            'module_key' => 'accompaniment',
            'status' => 'withdrawn',
            'pending_module_key' => null,
            'decided_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $before = $this->mysql() ? $this->rule() : null;

        try {
            $this->migration()->down();
            $this->fail('A migração devia recusar reverter com pedidos retirados.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('withdrawn', $exception->getMessage());
        }

        if ($this->mysql()) {
            $this->assertSame($before, $this->rule());
        }
    }
}
