<?php

namespace Tests\Feature\InternalDemo;

use App\Actions\InternalDemo\ProvisionInternalDemoAccount;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\Organization;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Support\Commercial\EffectiveSubscriptions;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A conta de demonstração interna: o comando que a cria (`lapis:demo-account:create`) e o que a
 * confere (`lapis:demo-account:verify`). SÓ DADOS FICTÍCIOS.
 */
class InternalDemoAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-31 10:00:00', 'Europe/Lisbon'));
        $this->operator = User::factory()->create(['email' => 'operadora-ficticia@example.test']);
        $this->operator->forceFill(['is_platform_admin' => true])->save();
    }

    /** @return array{0: int, 1: string} */
    private function create(bool $apply = true): array
    {
        $arguments = $apply ? ['--apply' => true, '--operator-id' => $this->operator->id] : [];
        $code = Artisan::call('lapis:demo-account:create', $arguments);

        return [$code, Artisan::output()];
    }

    private function demo(): Organization
    {
        return Organization::query()->where('is_internal_demo', true)->sole();
    }

    /** A «7.º A», dentro do `runFor` da demonstração. */
    private function seventhA(): SchoolClass
    {
        return SchoolClass::query()->with('academicYear')->where('label', ProvisionInternalDemoAccount::CLASS_LABEL)->sole();
    }

    #[Test]
    public function without_apply_it_only_describes_and_writes_nothing(): void
    {
        $organizations = Organization::query()->count();
        $users = User::query()->count();
        $audit = AuditEvent::query()->withoutGlobalScopes()->count();

        [$code, $output] = $this->create(apply: false);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('modo=descrever', $output);
        $this->assertStringContainsString('passo_organizacao=criar', $output);
        $this->assertStringContainsString('passo_relatorio=criar', $output);
        $this->assertStringContainsString('RESULTADO=DESCRITO (nada alterado)', $output);
        $this->assertSame($organizations, Organization::query()->count());
        $this->assertSame($users, User::query()->count());
        $this->assertSame($audit, AuditEvent::query()->withoutGlobalScopes()->count());
    }

    #[Test]
    public function applying_needs_a_platform_administrator(): void
    {
        $this->operator->forceFill(['is_platform_admin' => false])->save();

        [$code, $output] = $this->create();

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('operador_invalido', $output);
        $this->assertSame(0, Organization::query()->where('is_internal_demo', true)->count());

        $this->assertNotSame(0, Artisan::call('lapis:demo-account:create', ['--apply' => true]));
        $this->assertSame(0, Organization::query()->where('is_internal_demo', true)->count());
    }

    #[Test]
    public function it_creates_a_marked_teacher_account_with_fictitious_data_and_audits_it(): void
    {
        [$code, $output] = $this->create();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('RESULTADO=OK', $output);

        $organization = $this->demo();
        $teacher = $organization->owner;
        $this->assertNotNull($teacher);

        // A marca, e as duas que dela decorrem, escritas pelos seus escritores próprios.
        $this->assertTrue($organization->isInternalDemo());
        $this->assertTrue($organization->is_test_account);
        $this->assertSame('test', $organization->usage_classification);
        $this->assertSame(ProvisionInternalDemoAccount::ORGANIZATION_NAME, $organization->name);

        // Uma conta de professor comum: não é da equipa, endereço reservado que nunca entrega, Pro em vigor.
        $this->assertFalse($teacher->isPlatformAdmin());
        $this->assertFalse((bool) $teacher->is_support_technician);
        $this->assertStringEndsWith('.invalid', $teacher->email);
        $this->assertNotNull($teacher->email_verified_at);
        $this->assertSame([$teacher->id], DB::table('organization_memberships')->where('organization_id', $organization->id)->pluck('user_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame('pro', app(EffectiveSubscriptions::class)->inForce([$organization->id])->get($organization->id)?->plan?->key);

        app(CurrentOrganization::class)->runFor($organization, function (): void {
            // A «7.º A» do guião da IA; o cenário alargado tem as suas turmas à parte (InternalDemoScenarioTest).
            $class = $this->seventhA();
            $this->assertFalse((bool) $class->is_support_class);
            $this->assertFalse($class->academicYear->isHigherEducation());
            $this->assertSame('2026/2027', $class->academicYear->label);
            $this->assertSame(6, $class->enrollments()->count());

            // Todos os alunos da organização, e não só os da «7.º A».
            $names = StudentIdentity::query()->orderBy('display_name')->pluck('display_name')->all();
            $this->assertGreaterThan(6, count($names));
            foreach ($names as $name) {
                $this->assertMatchesRegularExpression('/^Fict[ií]ci[oa] \d+$/u', $name);
            }

            $this->assertSame(2, $class->instruments()->count());
            // Nenhuma data no futuro.
            foreach (Instrument::query()->pluck('applied_on') as $appliedOn) {
                $this->assertLessThanOrEqual('2026-12-31', Carbon::parse($appliedOn)->toDateString());
            }

            $this->assertTrue(Report::query()->where('class_id', $class->id)->sole()->isDraft());
        });

        // O rasto, em nome de quem correu.
        $event = AuditEvent::query()->withoutGlobalScopes()->where('event', 'admin.internal_demo_account_provisioned')->sole();
        $this->assertSame($this->operator->id, (int) $event->causer_id);
        $this->assertNull($event->organization_id);

        // Nunca imprime o endereço, nomes nem palavra-passe; só identificadores técnicos.
        $this->assertStringNotContainsString('@', $output);
        $this->assertStringNotContainsString('Fictíci', $output);
        $this->assertStringNotContainsString('Docente', $output);
        $this->assertStringNotContainsString('password', mb_strtolower($output));
        $this->assertStringContainsString('organizacao_ulid='.$organization->ulid, $output);
        $this->assertMatchesRegularExpression('/^turma_ulid=[0-9a-z]{26}\r?$/m', $output);
        $this->assertMatchesRegularExpression('/^aluno_ulid=[0-9a-z]{26}\r?$/m', $output);
        $this->assertMatchesRegularExpression('/^relatorio_ulid=[0-9a-z]{26}\r?$/m', $output);

        // A palavra-passe não é nenhuma das evidentes: ninguém a conhece.
        foreach (['password', 'demonstracao', ''] as $guess) {
            $this->assertFalse(Hash::check($guess, (string) $teacher->getAuthPassword()));
        }
    }

    #[Test]
    public function running_it_again_creates_nothing_more(): void
    {
        $this->create();
        $counts = fn (): array => [
            Organization::query()->count(),
            User::query()->count(),
            DB::table('classes')->count(),
            DB::table('enrollments')->count(),
            DB::table('instruments')->count(),
            DB::table('reports')->count(),
            AuditEvent::query()->withoutGlobalScopes()->count(),
        ];
        $before = $counts();

        [$code, $output] = $this->create();

        $this->assertSame(0, $code, $output);
        $this->assertSame($before, $counts());
        $this->assertStringNotContainsString('=criado', $output);
        $this->assertStringContainsString('passo_organizacao=existe', $output);

        [, $described] = $this->create(apply: false);
        $this->assertStringNotContainsString('=criar', $described);
    }

    #[Test]
    public function it_completes_a_partial_scenario_without_duplicating_it(): void
    {
        $this->create();
        $organization = $this->demo();

        app(CurrentOrganization::class)->runFor($organization, function (): void {
            Report::query()->delete();
        });

        [$code, $output] = $this->create();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('passo_relatorio=criado', $output);
        $this->assertStringContainsString('passo_turma=existe', $output);
        app(CurrentOrganization::class)->runFor($organization, function (): void {
            $class = $this->seventhA();
            $this->assertSame(1, Report::query()->where('class_id', $class->id)->count());
            $this->assertSame(6, $class->enrollments()->count());
        });
    }

    #[Test]
    public function completed_in_a_later_period_it_gives_that_period_results_too(): void
    {
        $this->create();
        $this->travelTo(Carbon::parse('2027-02-10 10:00:00', 'Europe/Lisbon'));

        [$code, $output] = $this->create();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('passo_elemento_periodo_em_curso=criado', $output);
        app(CurrentOrganization::class)->runFor($this->demo(), function (): void {
            $class = $this->seventhA();
            $second = $class->instruments()->whereHas('academicPeriod', fn ($period) => $period->where('sequence', 2))->sole();
            $this->assertSame('2027-02-10', Carbon::parse($second->applied_on)->toDateString());
            $this->assertSame(3, $class->instruments()->count());
        });
    }

    #[Test]
    public function before_the_fourteenth_of_september_it_stays_in_the_year_that_is_ending(): void
    {
        $this->travelTo(Carbon::parse('2026-09-05 10:00:00', 'Europe/Lisbon'));

        [$code, $output] = $this->create();

        $this->assertSame(0, $code, $output);
        app(CurrentOrganization::class)->runFor($this->demo(), function (): void {
            $this->assertSame('2025/2026', $this->seventhA()->academicYear->label);
            foreach (Instrument::query()->pluck('applied_on') as $appliedOn) {
                $this->assertLessThanOrEqual('2026-09-05', Carbon::parse($appliedOn)->toDateString());
            }
            foreach (Enrollment::query()->pluck('enrolled_on') as $enrolledOn) {
                $this->assertLessThanOrEqual('2026-09-05', Carbon::parse($enrolledOn)->toDateString());
            }
        });
    }

    #[Test]
    public function an_unexpected_failure_prints_only_its_class(): void
    {
        $this->mock(ProvisionInternalDemoAccount::class, function ($mock): void {
            $mock->shouldReceive('apply')->andThrow(new \RuntimeException("insert into users values ('conta@exemplo.invalid', 'hash-secreto')"));
        });

        [$code, $output] = $this->create();

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('RESULTADO=ERRO motivo=RuntimeException', $output);
        $this->assertStringNotContainsString('@', $output);
        $this->assertStringNotContainsString('hash-secreto', $output);
    }

    #[Test]
    public function it_refuses_when_the_account_belongs_to_another_organization(): void
    {
        $this->create();
        $teacher = $this->demo()->owner ?? $this->fail('Sem conta.');
        $other = User::factory()->create()->personalOrganization() ?? $this->fail('Sem organização.');
        DB::table('organization_memberships')->insert([
            'organization_id' => $other->id,
            'user_id' => $teacher->id,
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        [$code, $output] = $this->create();

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('pertence a outra organização', $output);
        $this->assertSame(1, Artisan::call('lapis:demo-account:verify'));
        $this->assertStringContainsString('problema=conta_membro_de_outras', Artisan::output());
    }

    #[Test]
    public function it_never_takes_over_an_existing_account_with_the_same_address(): void
    {
        User::factory()->create(['email' => ProvisionInternalDemoAccount::EMAIL]);

        [$code, $output] = $this->create();

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('RESULTADO=ERRO', $output);
        $this->assertSame(0, Organization::query()->where('is_internal_demo', true)->count());

        [$describedCode, $described] = $this->create(apply: false);
        $this->assertNotSame(0, $describedCode);
        $this->assertStringContainsString('RESULTADO=IMPEDIDO', $described);
    }

    #[Test]
    public function it_refuses_when_the_marked_organization_has_another_member(): void
    {
        $this->create();
        $intruder = User::factory()->create();
        DB::table('organization_memberships')->insert([
            'organization_id' => $this->demo()->id,
            'user_id' => $intruder->id,
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        [$code, $output] = $this->create();

        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('mais do que um membro', $output);
    }

    #[Test]
    public function verify_reports_ok_after_creation_and_writes_nothing(): void
    {
        $this->create();
        $audit = AuditEvent::query()->withoutGlobalScopes()->count();

        $code = Artisan::call('lapis:demo-account:verify');
        $output = Artisan::output();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('RESULTADO=OK', $output);
        $this->assertStringContainsString('comercial_na_listagem_e_csv=0', $output);
        $this->assertStringContainsString('utilizacao_eventos=0', $output);
        $this->assertStringContainsString('alunos_todos_ficticios=1', $output);
        $this->assertStringNotContainsString('@', $output);
        $this->assertSame($audit, AuditEvent::query()->withoutGlobalScopes()->count());
    }

    #[Test]
    public function verify_fails_without_the_account_or_when_a_mark_drifts(): void
    {
        $this->assertSame(1, Artisan::call('lapis:demo-account:verify'));
        $this->assertStringContainsString('RESULTADO=NAO_CONFORME', Artisan::output());

        $this->create();
        $this->demo()->forceFill(['usage_classification' => 'real'])->save();

        $this->assertSame(1, Artisan::call('lapis:demo-account:verify'));
        $output = Artisan::output();
        $this->assertStringContainsString('problema=classificacao_utilizacao_teste', $output);
        $this->assertStringContainsString('RESULTADO=NAO_CONFORME', $output);
    }

    #[Test]
    public function the_backoffice_cannot_drop_the_marks_nor_give_the_account_a_password(): void
    {
        $this->create();
        $organization = $this->demo();
        $teacher = $organization->owner;
        $this->assertNotNull($teacher);
        $hash = (string) $teacher->getAuthPassword();

        $this->actingAs($this->operator)
            ->post("/admin/accounts/{$organization->ulid}/test-account", ['is_test_account' => false])
            ->assertSessionHasErrors('is_test_account');
        $this->assertTrue($organization->fresh()?->is_test_account);

        $this->actingAs($this->operator)
            ->post("/admin/accounts/{$organization->ulid}/temporary-password")
            ->assertSessionHasErrors('account');
        $this->actingAs($this->operator)
            ->post("/admin/accounts/{$organization->ulid}/reset-password")
            ->assertSessionHasErrors('account');
        $this->assertSame($hash, (string) $teacher->fresh()?->getAuthPassword());

        // O nome, o endereço e os privilégios são fixos.
        $this->actingAs($this->operator)
            ->post("/admin/accounts/{$organization->ulid}/toggle-admin")
            ->assertSessionHasErrors('account');
        $this->actingAs($this->operator)
            ->put("/admin/accounts/{$organization->ulid}/user", ['name' => 'Outro Nome', 'email' => 'outro@example.test'])
            ->assertSessionHasErrors('account');
        $this->assertFalse((bool) $teacher->fresh()?->is_platform_admin);
        $this->assertSame(ProvisionInternalDemoAccount::EMAIL, $teacher->fresh()?->email);

        $this->actingAs($this->operator)
            ->get("/admin/accounts/{$organization->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('account.is_internal_demo', true));
    }
}
