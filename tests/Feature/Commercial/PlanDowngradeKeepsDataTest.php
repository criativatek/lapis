<?php

namespace Tests\Feature\Commercial;

use App\Models\Organization;
use App\Models\Plan;
use App\Models\User;
use App\Services\Organizations\ChangeOrganizationPlan;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * DESCER DE PLANO NUNCA APAGA DADOS (Matriz §19; Termos, «Planos e condições comerciais»).
 *
 * A comparação é genérica de propósito: fotografa TODAS as tabelas, linha a linha, antes
 * e depois. Uma tabela criada amanhã entra sozinha — não há lista para esquecer de atualizar.
 * Só ficam de fora as que a própria mudança de plano escreve (subscrições e auditoria) e
 * as de infraestrutura (sessões, cache, filas).
 */
class PlanDowngradeKeepsDataTest extends TestCase
{
    use RefreshDatabase;

    private const WRITTEN_BY_THE_CHANGE = ['organization_subscriptions', 'audit_events', 'audit_log', 'audit_logs'];

    private const INFRASTRUCTURE = ['cache', 'cache_locks', 'jobs', 'sessions'];

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->organization = $teacher->personalOrganization();
        $this->seed(DemoDataSeeder::class);
    }

    /** @return array<string, array{string, string}> */
    public static function downgrades(): array
    {
        return [
            'Pro para Base' => ['pro', 'base'],
            'Institucional para Base' => ['institutional', 'base'],
            'Institucional para Pro' => ['institutional', 'pro'],
        ];
    }

    #[Test]
    #[DataProvider('downgrades')]
    public function changing_to_a_smaller_plan_keeps_every_row(string $from, string $to): void
    {
        $this->moveTo($from);
        $before = $this->snapshot();

        $this->travel(1)->days();
        $this->moveTo($to);

        $this->assertNotEmpty($before['students']);
        $this->assertSame($before, $this->snapshot());
    }

    #[Test]
    public function the_end_of_the_trial_keeps_every_row(): void
    {
        $this->moveTo('base');
        $teacher = User::where('email', 'ana.martins@lapis.test')->firstOrFail();
        app(ChangeOrganizationPlan::class)->startProTrial(
            $this->organization,
            $teacher,
            Plan::where('key', 'pro')->firstOrFail(),
            Plan::where('key', 'base')->firstOrFail(),
            30,
        );
        $before = $this->snapshot();

        $this->travel(31)->days();

        $this->assertSame('base', app(ChangeOrganizationPlan::class)->inForce($this->organization)?->plan->key);
        $this->assertSame($before, $this->snapshot());
    }

    #[Test]
    public function suspending_and_reactivating_keeps_every_row(): void
    {
        $this->moveTo('pro');
        $before = $this->snapshot();

        app(ChangeOrganizationPlan::class)->suspend($this->organization);
        $this->assertSame($before, $this->snapshot());

        $this->travel(1)->days();
        app(ChangeOrganizationPlan::class)->reactivate($this->organization);
        $this->assertSame($before, $this->snapshot());
    }

    private function moveTo(string $planKey): void
    {
        app(ChangeOrganizationPlan::class)->to($this->organization, Plan::where('key', $planKey)->firstOrFail());
    }

    /** @return array<string, list<string>> */
    private function snapshot(): array
    {
        $ignored = [...self::WRITTEN_BY_THE_CHANGE, ...self::INFRASTRUCTURE];
        $snapshot = [];

        // Só a base deste processo: sem esquema, o MySQL lista as de todas, incluindo as
        // dos outros processos paralelos (onde um rollback de planos recria `module_plan`).
        foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false) as $table) {
            if (in_array($table, $ignored, true)) {
                continue;
            }

            $rows = DB::table($table)->get()->map(fn (object $row): string => (string) json_encode($row))->all();
            sort($rows);
            $snapshot[$table] = $rows;
        }

        ksort($snapshot);

        return $snapshot;
    }
}
