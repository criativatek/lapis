<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * A migração que regista o levantar de uma recusa (`decline_lifted_at`, `decline_lifted_by`):
 * aditiva, idempotente, reversível sem recusas levantadas e capaz de terminar uma execução que falhou
 * entre a coluna e a chave estrangeira.
 *
 * SEM DDL DEPOIS DE CRIAR DADOS (em MySQL um ALTER TABLE confirma a transação do teste): o teste com
 * DDL não cria dados; o que cria dados recusa-se antes de qualquer DDL.
 */
class ExperimentalAccessRequestDeclineLiftMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2027_03_22_000200_add_decline_lift_to_experimental_access_requests.php');
    }

    private function foreignKeys(): int
    {
        return collect(Schema::getForeignKeys('experimental_access_requests'))
            ->filter(fn (array $key): bool => $key['columns'] === ['decline_lifted_by'])
            ->count();
    }

    #[Test]
    public function it_is_idempotent_reversible_and_finishes_a_half_run(): void
    {
        $migration = $this->migration();

        $this->assertTrue(Schema::hasColumns('experimental_access_requests', ['decline_lifted_at', 'decline_lifted_by']));
        $this->assertSame(1, $this->foreignKeys());

        // Outra vez: nada muda.
        $migration->up();
        $this->assertSame(1, $this->foreignKeys());

        $migration->down();
        $this->assertFalse(Schema::hasColumn('experimental_access_requests', 'decline_lifted_at'));
        $this->assertFalse(Schema::hasColumn('experimental_access_requests', 'decline_lifted_by'));
        $migration->down();

        // Uma execução que parou depois das colunas: a seguinte cria só a chave.
        Schema::table('experimental_access_requests', function ($table): void {
            $table->timestamp('decline_lifted_at')->nullable();
            $table->unsignedBigInteger('decline_lifted_by')->nullable();
        });
        $this->assertSame(0, $this->foreignKeys());
        $migration->up();
        $this->assertSame(1, $this->foreignKeys());
    }

    #[Test]
    public function it_refuses_to_revert_with_a_lifted_decline(): void
    {
        $user = User::factory()->create(['name' => 'Professora Fictícia']);

        DB::table('experimental_access_requests')->insert([
            'ulid' => (string) Str::ulid(),
            'organization_id' => $user->personalOrganization()->id,
            'user_id' => $user->id,
            'module_key' => 'accompaniment',
            'status' => 'declined',
            'pending_module_key' => null,
            'decided_at' => now(),
            'decline_lifted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Recusa-se antes de qualquer DDL: as colunas ficam.
        try {
            $this->migration()->down();
            $this->fail('A reversão devia ser recusada com uma recusa levantada.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('lifted declines', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('experimental_access_requests', 'decline_lifted_at'));
    }
}
