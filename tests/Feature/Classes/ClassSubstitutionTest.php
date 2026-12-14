<?php

namespace Tests\Feature\Classes;

use App\Models\AuditEvent;
use App\Models\ClassSubstitution;
use App\Models\ClassSubstitutionEndReason;
use App\Models\ClassSubstitutionKind;
use App\Models\ClassTeachingEndReason;
use App\Models\ClassTeachingPeriod;
use App\Models\ClassTeachingStartReason;
use App\Models\DataExport;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Policies\SchoolClassPolicy;
use App\Services\Classes\ClassTeachingHistory;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use ZipArchive;

/**
 * SUBSTITUIÇÃO DE DOCENTES NUMA TURMA de uma instituição (product-direction §2.7).
 *
 * O que estes testes provam: só o responsável da organização gere substituições; o substituto
 * recebe exatamente o que um coprofessor recebe e distingue-se dele; o fim previsto nunca
 * retira acesso e o fim efetivo retira-o no dia seguinte ao último dia, COM OU SEM AGENDADOR;
 * a passagem de titularidade, com e sem acesso de consulta para a passagem de testemunho; e que
 * tudo fica no histórico e na auditoria, sem nomes.
 *
 * O que o substituto NÃO recebe (o que é pessoal de cada professor) está em
 * ClassSubstitutionPrivacyTest.
 */
class ClassSubstitutionTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $owner;

    private User $titular;

    private User $substitute;

    private SchoolClass $class;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio fixa-se ANTES de criar dados: segunda-feira, 11 de janeiro de 2027.
        $this->travelTo(Carbon::parse('2027-01-11 10:00:00', 'Europe/Lisbon'));

        [$this->organization, $this->owner] = $this->institutionalOrganization();
        $this->titular = $this->member($this->organization, ['name' => 'Teresa Titular']);
        $this->substitute = $this->member($this->organization, ['name' => 'Sílvio Substituto']);
        $this->class = $this->schoolClass($this->organization, $this->titular);
    }

    // ------------------------------------------------------------------ apoio

    /** @return array{Organization, User} */
    private function institutionalOrganization(): array
    {
        $owner = User::factory()->withoutOrganization()->create(['name' => 'Rosa Responsável']);
        $organization = Organization::factory()->institutional()->create(['owner_id' => $owner->id]);
        $organization->members()->attach($owner, ['joined_at' => now()]);

        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->id,
            'plan_id' => Plan::where('key', 'institutional')->firstOrFail()->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::now(),
        ]);

        return [$organization, $owner];
    }

    /** @param  array<string, mixed>  $attributes */
    private function member(Organization $organization, array $attributes = []): User
    {
        $member = User::factory()->create($attributes);
        $organization->members()->attach($member, ['joined_at' => now()]);

        return $member;
    }

    private function schoolClass(Organization $organization, ?User $teacher = null, string $role = 'owner'): SchoolClass
    {
        return $this->inTenant($organization, function () use ($organization, $teacher, $role): SchoolClass {
            $class = SchoolClass::factory()->recycle($organization)->create(['status' => 'active']);

            if ($teacher !== null) {
                $class->teachers()->attach($teacher, ['role' => $role]);
            }

            return $class;
        });
    }

    private function inTenant(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }

    private function attach(User $user, string $role): void
    {
        $this->inTenant($this->organization, fn () => $this->class->teachers()->attach($user, ['role' => $role]));
    }

    private function signedIn(User $user, ?Organization $organization = null): static
    {
        return $this->actingAs($user)->withSession(['organization_id' => ($organization ?? $this->organization)->id]);
    }

    private function role(User $user, ?SchoolClass $class = null): ?string
    {
        $role = DB::table('class_teachers')->where('class_id', ($class ?? $this->class)->id)->where('user_id', $user->id)->value('role');

        return is_string($role) ? $role : null;
    }

    /** Começa uma substituição temporária pela rota do responsável e devolve-a. */
    private function startSubstitution(?string $expectedEndOn = null, ?string $endsOn = null, ?User $substitute = null): ClassSubstitution
    {
        $this->signedIn($this->owner)
            ->post("/classes/substitutions/{$this->class->ulid}", [
                'member' => ($substitute ?? $this->substitute)->id,
                'expected_end_on' => $expectedEndOn,
                'ends_on' => $endsOn,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        return ClassSubstitution::query()->where('class_id', $this->class->id)->latest('id')->firstOrFail();
    }

    /** @return Collection<int, ClassTeachingPeriod> */
    private function periods(User $user): Collection
    {
        return ClassTeachingPeriod::query()->where('class_id', $this->class->id)->where('user_id', $user->id)->orderBy('id')->get();
    }

    /** @return Collection<int, AuditEvent> */
    private function audit(string $event): Collection
    {
        return $this->inTenant($this->organization, fn () => AuditEvent::where('event', $event)->orderBy('id')->get());
    }

    // --------------------------------------------------- quem pode: a matriz

    #[Test]
    public function only_the_head_of_the_organization_manages_substitutions(): void
    {
        $coTeacher = $this->member($this->organization);
        $observer = $this->member($this->organization);
        $unrelated = $this->member($this->organization);
        $this->attach($coTeacher, 'co_teacher');
        $this->attach($observer, 'observer');
        $substitution = $this->startSubstitution();
        $ulid = $this->class->ulid;

        $requests = [
            ['get', '/classes/substitutions', []],
            ['get', "/classes/substitutions/{$ulid}", []],
            ['post', "/classes/substitutions/{$ulid}", ['member' => $unrelated->id]],
            ['post', "/classes/substitutions/{$ulid}/transfer", ['member' => $unrelated->id]],
            ['put', "/classes/substitutions/{$ulid}/{$substitution->ulid}", ['ends_on' => '2027-02-01']],
            ['delete', "/classes/substitutions/{$ulid}/{$substitution->ulid}", []],
        ];

        $before = [DB::table('class_teachers')->count(), ClassSubstitution::query()->get()->toArray()];

        // Quem leciona a turma — titular incluído — e os outros membros não gerem substituições.
        foreach ([$this->titular, $this->substitute, $coTeacher, $observer, $unrelated] as $actor) {
            foreach ($requests as [$method, $uri, $payload]) {
                $this->signedIn($actor)->{$method}($uri, $payload)->assertForbidden();
            }
        }

        // O responsável de OUTRA instituição não encontra a turma (404), nem a vê na sua lista.
        [$otherOrganization, $otherOwner] = $this->institutionalOrganization();
        foreach (array_slice($requests, 1) as [$method, $uri, $payload]) {
            $this->signedIn($otherOwner, $otherOrganization)->{$method}($uri, $payload)->assertNotFound();
        }
        $this->signedIn($otherOwner, $otherOrganization)->get('/classes/substitutions')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('classes', 0));

        // Uma conta pessoal não tem substituições: a página não existe para ela (o módulo
        // institucional não faz parte do plano), e nenhuma escrita passa.
        $personal = User::factory()->create();
        foreach ($requests as [$method, $uri, $payload]) {
            $status = $this->actingAs($personal)->withSession(['organization_id' => $personal->personalOrganization()->id])
                ->{$method}($uri, $payload)->getStatusCode();
            $this->assertContains($status, [403, 404], "{$method} {$uri}");
        }

        $this->assertSame($before, [DB::table('class_teachers')->count(), ClassSubstitution::query()->get()->toArray()]);

        // O responsável abre as duas páginas — sem lecionar a turma, e sem que ela se lhe abra.
        $this->signedIn($this->owner)->get('/classes/substitutions')->assertOk();
        $this->signedIn($this->owner)->get("/classes/substitutions/{$ulid}")->assertOk();
        $this->signedIn($this->owner)->get("/classes/{$ulid}")->assertForbidden();
    }

    #[Test]
    public function nothing_is_written_during_a_support_session(): void
    {
        $substitution = $this->startSubstitution();
        $other = $this->member($this->organization);
        $ulid = $this->class->ulid;
        $before = [DB::table('class_teachers')->orderBy('id')->get()->toArray(), ClassSubstitution::query()->get()->toArray()];

        $support = fn (User $user) => $this->actingAs($user)->withSession(['organization_id' => $this->organization->id, 'impersonator_id' => 999]);

        $support($this->owner)->post("/classes/substitutions/{$ulid}", ['member' => $other->id])->assertForbidden();
        $support($this->owner)->post("/classes/substitutions/{$ulid}/transfer", ['member' => $other->id])->assertForbidden();
        $support($this->owner)->put("/classes/substitutions/{$ulid}/{$substitution->ulid}", ['ends_on' => '2027-02-01'])->assertForbidden();
        $support($this->owner)->delete("/classes/substitutions/{$ulid}/{$substitution->ulid}")->assertForbidden();
        $support($this->substitute)->delete("/classes/{$ulid}/substitution")->assertForbidden();

        $this->assertEquals($before, [DB::table('class_teachers')->orderBy('id')->get()->toArray(), ClassSubstitution::query()->get()->toArray()]);
    }

    // ------------------------------------------------ substituição temporária

    #[Test]
    public function a_temporary_substitute_teaches_the_class_and_the_titular_keeps_everything(): void
    {
        $coTeacher = $this->member($this->organization);
        $this->attach($coTeacher, 'co_teacher');

        $substitution = $this->startSubstitution('2027-02-05');

        // A ligação é a de quem leciona sem ser titular; o titular não perde nada.
        $this->assertSame('co_teacher', $this->role($this->substitute));
        $this->assertSame('owner', $this->role($this->titular));

        $this->assertSame(ClassSubstitutionKind::Temporary, $substitution->kind);
        $this->assertSame('2027-01-11', $substitution->starts_on->toDateString());
        $this->assertSame('2027-02-05', $substitution->expected_end_on->toDateString());
        $this->assertNull($substitution->ends_on);
        $this->assertSame($this->owner->id, $substitution->created_by);
        $this->assertTrue($substitution->isCurrent());

        // As permissões são, uma a uma, as de um coprofessor — nenhuma inventada.
        $policy = app(SchoolClassPolicy::class);
        $this->assertSame(
            $policy->abilitiesFor($coTeacher, $this->class),
            $policy->abilitiesFor($this->substitute, $this->class),
        );
        $this->inTenant($this->organization, function (): void {
            foreach (['view', 'update', 'manageRoster', 'assess', 'writeRecords', 'archive', 'restore'] as $ability) {
                $this->assertTrue($this->substitute->can($ability, $this->class), $ability);
            }
            // O que é só do titular continua a ser só do titular.
            foreach (['delete', 'applyProfileVersion'] as $ability) {
                $this->assertFalse($this->substitute->can($ability, $this->class), $ability);
                $this->assertTrue($this->titular->can($ability, $this->class), $ability);
            }
        });

        $this->signedIn($this->substitute)->get("/classes/{$this->class->ulid}")->assertOk();
        $this->signedIn($this->substitute)->put("/classes/{$this->class->ulid}", ['label' => '7.º Substituído'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('7.º Substituído', $this->class->fresh()->label);
        $this->signedIn($this->titular)->get("/classes/{$this->class->ulid}")->assertOk();

        // No histórico da responsabilidade: um período de substituição, com quem a iniciou.
        $period = $this->periods($this->substitute)->sole();
        $this->assertSame('co_teacher', $period->role);
        $this->assertSame(ClassTeachingStartReason::Substitution, $period->start_reason);
        $this->assertSame($this->owner->id, $period->started_by);
        $this->assertSame('Substituto(a)', $period->roleLabel());
        $this->assertTrue($this->periods($this->titular)->sole()->isCurrent());

        // Na auditoria: só identificadores e datas.
        $event = $this->audit('class.substitution_started')->sole();
        $this->assertSame($this->owner->id, $event->causer_id);
        $this->assertSame($this->class->id, $event->subject_id);
        $this->assertNull($event->summary);
        $this->assertSameJsonPayload([
            'substitution' => $substitution->ulid,
            'kind' => 'temporary',
            'user_id' => $this->substitute->id,
            'starts_on' => '2027-01-11',
            'expected_end_on' => '2027-02-05',
            'ends_on' => null,
            'end_reason' => null,
        ], $event->properties);
        $this->assertStringNotContainsString('Substituto', (string) json_encode($event->properties));
    }

    #[Test]
    public function the_substitute_is_shown_as_a_substitute_and_not_as_a_co_teacher(): void
    {
        $coTeacher = $this->member($this->organization, ['name' => 'Carla Coprofessora']);
        $this->attach($coTeacher, 'co_teacher');

        // Sem substituição, as páginas da turma não ganham nada de novo.
        $this->signedIn($this->titular)->get("/classes/{$this->class->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('classAccess.substitution'));

        $this->startSubstitution('2027-02-05', '2027-02-12');

        // O substituto lê quem substitui e até quando.
        $this->signedIn($this->substitute)->get("/classes/{$this->class->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('classAccess.observer', false)
                ->where('classAccess.canUpdate', true)
                ->where('classAccess.substitution.mine', [
                    'kind' => 'temporary',
                    'titular' => 'Teresa Titular',
                    'expected_end_on' => '2027-02-05',
                    'ends_on' => '2027-02-12',
                ])
                ->where('classAccess.substitution.team', [
                    ['name' => 'Teresa Titular', 'role' => 'Titular', 'self' => false],
                    ['name' => 'Carla Coprofessora', 'role' => 'Coprofessor(a)', 'self' => false],
                    ['name' => 'Sílvio Substituto', 'role' => 'Substituto(a)', 'self' => true],
                ]));

        // Os professores da turma leem «Substituto(a)», e nada sobre si próprios.
        $this->signedIn($this->titular)->get("/classes/{$this->class->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('classAccess.substitution.mine', null)
                ->where('classAccess.substitution.team.2', ['name' => 'Sílvio Substituto', 'role' => 'Substituto(a)', 'self' => false]));

        // O responsável vê os papéis e as datas, nunca o conteúdo da turma.
        $this->signedIn($this->owner)->get("/classes/substitutions/{$this->class->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('classes/substitutions/Show')
                ->where('schoolClass.titulars', ['Teresa Titular'])
                ->where('schoolClass.open', true)
                ->where('schoolClass.teachers', [
                    ['name' => 'Teresa Titular', 'role' => 'Titular'],
                    ['name' => 'Carla Coprofessora', 'role' => 'Coprofessor(a)'],
                    ['name' => 'Sílvio Substituto', 'role' => 'Substituto(a)'],
                ])
                ->where('schoolClass.substitutions.0.kind', 'temporary')
                ->where('schoolClass.substitutions.0.name', 'Sílvio Substituto')
                ->where('schoolClass.substitutions.0.expected_end_on', '2027-02-05')
                ->where('schoolClass.substitutions.0.ends_on', '2027-02-12')
                ->where('today', '2027-01-11')
                ->missing('schoolClass.enrollments')
                ->missing('schoolClass.lessons'));
    }

    #[Test]
    public function a_substitution_that_cannot_be_started_is_refused_with_the_reason(): void
    {
        $coTeacher = $this->member($this->organization);
        $this->attach($coTeacher, 'co_teacher');
        $start = fn (SchoolClass $class, array $payload) => $this->signedIn($this->owner)->post("/classes/substitutions/{$class->ulid}", $payload);

        // Quem não é membro da organização não é candidato.
        $start($this->class, ['member' => User::factory()->create()->id])->assertNotFound();
        // Quem já está ligado à turma, com qualquer papel.
        $start($this->class, ['member' => $coTeacher->id])->assertSessionHasErrors(['member' => 'Essa pessoa já está ligada a esta turma.']);
        $start($this->class, ['member' => $this->titular->id])->assertSessionHasErrors('member');
        // Datas no passado.
        $start($this->class, ['member' => $this->substitute->id, 'expected_end_on' => '2027-01-10'])->assertSessionHasErrors(['member' => 'A data não pode ser anterior a hoje.']);
        $start($this->class, ['member' => $this->substitute->id, 'ends_on' => '2027-01-10'])->assertSessionHasErrors('member');
        $start($this->class, ['member' => $this->substitute->id, 'ends_on' => 'amanhã'])->assertSessionHasErrors('ends_on');

        // Uma turma sem titular não tem quem substituir; uma turma sem professor resolve-se em «Turmas a reatribuir».
        $withoutTitular = $this->schoolClass($this->organization, $coTeacher, 'co_teacher');
        $start($withoutTitular, ['member' => $this->substitute->id])->assertSessionHasErrors('member');
        $orphan = $this->schoolClass($this->organization);
        $start($orphan, ['member' => $this->substitute->id])->assertSessionHasErrors('member');

        // Uma turma arquivada só se consulta.
        $archived = $this->schoolClass($this->organization, $this->titular);
        DB::table('classes')->where('id', $archived->id)->update(['archived_at' => now()]);
        $start($archived, ['member' => $this->substitute->id])->assertSessionHasErrors(['member' => 'Esta turma está arquivada ou encerrada: não aceita substituições.']);
        $this->signedIn($this->owner)->post("/classes/substitutions/{$archived->ulid}/transfer", ['member' => $this->substitute->id])->assertSessionHasErrors('member');
        $this->signedIn($this->owner)->get("/classes/substitutions/{$archived->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('schoolClass.open', false));

        $this->assertSame(0, ClassSubstitution::query()->count());
        $this->assertNull($this->role($this->substitute));
    }

    // ------------------------------------------- fim previsto e fim efetivo

    #[Test]
    public function the_expected_end_never_removes_access_and_becomes_a_pending_item(): void
    {
        $this->startSubstitution('2027-01-15');

        $this->travelTo(Carbon::parse('2027-01-13 09:00:00', 'Europe/Lisbon'));
        $this->signedIn($this->owner)->get('/classes/substitutions')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('classes.0.substitutions.0.pending', ['tone' => 'info', 'label' => 'Fim previsto em 2 dias']));

        // Passa o fim previsto, o agendador corre, o substituto trabalha: nada lhe é retirado.
        $this->travelTo(Carbon::parse('2027-03-01 09:00:00', 'Europe/Lisbon'));
        $this->artisan('classes:end-due-substitutions')->assertSuccessful();

        $this->signedIn($this->substitute)->get("/classes/{$this->class->ulid}")->assertOk();
        $this->signedIn($this->substitute)->put("/classes/{$this->class->ulid}", ['label' => 'Ainda cá'])->assertSessionHasNoErrors();
        $this->assertSame('co_teacher', $this->role($this->substitute));
        $this->assertTrue(ClassSubstitution::query()->sole()->isCurrent());

        // Fica uma pendência para o responsável.
        $this->signedIn($this->owner)->get('/classes/substitutions')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('classes.0.substitutions.0.pending', ['tone' => 'warning', 'label' => 'Fim previsto ultrapassado']));
    }

    #[Test]
    public function access_ends_after_the_last_day_even_if_the_scheduler_never_runs(): void
    {
        // O fim efetivo marca-se com antecedência: 20 de janeiro é o ÚLTIMO dia de acesso.
        $substitution = $this->startSubstitution('2027-01-15', '2027-01-20');

        // No último dia, ao fim da noite, ainda leciona a turma.
        $this->travelTo(Carbon::parse('2027-01-20 23:30:00', 'Europe/Lisbon'));
        $this->signedIn($this->substitute)->get("/classes/{$this->class->ulid}")->assertOk();
        $this->assertSame('co_teacher', $this->role($this->substitute));

        // No dia seguinte NENHUM comando correu. O primeiro pedido do substituto já não passa:
        // nem a ler, nem a escrever, nem a turma lhe aparece na lista.
        $this->travelTo(Carbon::parse('2027-01-21 00:10:00', 'Europe/Lisbon'));
        $this->signedIn($this->substitute)->put("/classes/{$this->class->ulid}", ['label' => 'Fora de prazo'])->assertForbidden();
        $this->signedIn($this->substitute)->get("/classes/{$this->class->ulid}")->assertForbidden();
        $this->signedIn($this->substitute)->get('/classes?ano=todos')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('classes', 0));

        $this->assertNotSame('Fora de prazo', $this->class->fresh()->label);
        $this->assertNull($this->role($this->substitute));
        $this->assertSame('owner', $this->role($this->titular));

        $substitution->refresh();
        $this->assertSame(ClassSubstitutionEndReason::Expired, $substitution->end_reason);
        $this->assertTrue($substitution->ended_at->equalTo(now()));
        $this->assertNull($substitution->ended_by);

        $period = $this->periods($this->substitute)->sole();
        $this->assertSame(ClassTeachingEndReason::SubstitutionEnded, $period->end_reason);
        $this->assertNull($period->ended_by);

        // A cessação automática fica auditada sem autor.
        $event = $this->audit('class.substitution_ended')->sole();
        $this->assertNull($event->causer_id);
        $this->assertSame('expired', $event->properties['end_reason']);
        $this->assertSame($this->substitute->id, $event->properties['user_id']);
    }

    #[Test]
    public function the_scheduled_command_ends_due_substitutions_and_only_those(): void
    {
        $other = $this->member($this->organization);
        $due = $this->startSubstitution(null, '2027-01-20');
        $later = $this->startSubstitution(null, '2027-01-25', $other);
        $openEnded = $this->startSubstitution('2027-01-12', null, $this->member($this->organization));

        $this->travelTo(Carbon::parse('2027-01-20 12:00:00', 'Europe/Lisbon'));
        $this->artisan('classes:end-due-substitutions')->assertSuccessful();
        $this->assertSame(3, ClassSubstitution::query()->current()->count());

        $this->travelTo(Carbon::parse('2027-01-21 03:00:00', 'Europe/Lisbon'));
        $this->artisan('classes:end-due-substitutions')
            ->expectsOutputToContain('1 substituição(ões) terminada(s)')
            ->assertSuccessful();

        // Sem nenhum pedido da própria pessoa: a ligação já saiu.
        $this->assertNull($this->role($this->substitute));
        $this->assertSame(ClassSubstitutionEndReason::Expired, $due->fresh()->end_reason);
        $this->assertTrue($later->fresh()->isCurrent());
        $this->assertTrue($openEnded->fresh()->isCurrent());
        $this->assertSame('co_teacher', $this->role($other));

        // Correr outra vez não faz nada.
        $this->artisan('classes:end-due-substitutions')->expectsOutputToContain('0 substituição(ões)')->assertSuccessful();
    }

    #[Test]
    public function the_last_day_is_the_organizations_own_day(): void
    {
        $this->organization->forceFill(['timezone' => 'Atlantic/Azores'])->save();
        $this->startSubstitution(null, '2027-01-20');

        // 00:30 de dia 21 em Lisboa ainda é dia 20 nos Açores: o acesso mantém-se.
        $this->travelTo(Carbon::parse('2027-01-21 00:30:00', 'Europe/Lisbon'));
        $this->artisan('classes:end-due-substitutions')->assertSuccessful();
        $this->signedIn($this->substitute)->get("/classes/{$this->class->ulid}")->assertOk();

        // Uma hora depois já é dia 21 também nos Açores.
        $this->travelTo(Carbon::parse('2027-01-21 01:30:00', 'Europe/Lisbon'));
        $this->signedIn($this->substitute)->get("/classes/{$this->class->ulid}")->assertForbidden();
    }

    #[Test]
    public function the_head_changes_the_dates_and_the_new_dates_are_the_ones_that_count(): void
    {
        $substitution = $this->startSubstitution('2027-01-15', '2027-01-20');
        $uri = "/classes/substitutions/{$this->class->ulid}/{$substitution->ulid}";

        // Uma data anterior a hoje não se marca.
        $this->signedIn($this->owner)->put($uri, ['ends_on' => '2027-01-10'])->assertSessionHasErrors('ends_on');

        // Prolonga o acesso e retira o fim previsto.
        $this->signedIn($this->owner)->put($uri, ['expected_end_on' => null, 'ends_on' => '2027-02-10'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $substitution->refresh();
        $this->assertNull($substitution->expected_end_on);
        $this->assertSame('2027-02-10', $substitution->ends_on->toDateString());

        $event = $this->audit('class.substitution_changed')->sole();
        $this->assertSame($this->owner->id, $event->causer_id);
        $this->assertSame('2027-01-20', $event->properties['previous_ends_on']);
        $this->assertSame('2027-02-10', $event->properties['ends_on']);

        // O dia que antes cortava o acesso já não o corta; o novo corta.
        $this->travelTo(Carbon::parse('2027-01-25 09:00:00', 'Europe/Lisbon'));
        $this->signedIn($this->substitute)->get("/classes/{$this->class->ulid}")->assertOk();
        $this->travelTo(Carbon::parse('2027-02-11 09:00:00', 'Europe/Lisbon'));
        $this->signedIn($this->substitute)->get("/classes/{$this->class->ulid}")->assertForbidden();

        // Uma substituição terminada já não se altera, e a de outra turma não se alcança por esta.
        $this->signedIn($this->owner)->put($uri, ['ends_on' => '2027-03-01'])->assertSessionHasErrors('ends_on');
        $otherClass = $this->schoolClass($this->organization, $this->titular);
        $this->signedIn($this->owner)->put("/classes/substitutions/{$otherClass->ulid}/{$substitution->ulid}", ['ends_on' => '2027-03-01'])->assertNotFound();
    }

    #[Test]
    public function the_head_ends_a_substitution_at_once_and_the_substitute_may_leave_on_their_own(): void
    {
        $byHead = $this->startSubstitution('2027-02-05');
        $leaver = $this->member($this->organization);
        $own = $this->startSubstitution(null, null, $leaver);

        $this->signedIn($this->owner)->delete("/classes/substitutions/{$this->class->ulid}/{$byHead->ulid}")->assertRedirect();

        $this->assertNull($this->role($this->substitute));
        $this->signedIn($this->substitute)->get("/classes/{$this->class->ulid}")->assertForbidden();
        $this->assertSame(ClassSubstitutionEndReason::Ended, $byHead->fresh()->end_reason);
        $this->assertSame($this->owner->id, $byHead->fresh()->ended_by);
        $this->assertSame($this->owner->id, $this->periods($this->substitute)->sole()->ended_by);

        // Quem não tem uma substituição em vigor nesta turma não tem de onde sair.
        foreach ([$this->titular, $this->substitute, $this->owner] as $actor) {
            $this->signedIn($actor)->delete("/classes/{$this->class->ulid}/substitution")->assertNotFound();
        }
        $this->assertSame('owner', $this->role($this->titular));

        // O próprio substituto sai, sem depender do responsável.
        $this->signedIn($leaver)->delete("/classes/{$this->class->ulid}/substitution")->assertRedirect(route('classes.index'));
        $this->assertNull($this->role($leaver));
        $this->assertSame(ClassSubstitutionEndReason::Withdrawn, $own->fresh()->end_reason);
        $this->assertSame($leaver->id, $own->fresh()->ended_by);
        $this->assertSame(ClassTeachingEndReason::SubstitutionEnded, $this->periods($leaver)->sole()->end_reason);

        // Terminar duas vezes não faz nada.
        $this->signedIn($this->owner)->delete("/classes/substitutions/{$this->class->ulid}/{$byHead->ulid}")->assertRedirect();
        $this->assertCount(2, $this->audit('class.substitution_ended'));
    }

    // ------------------------------------------------ passagem de titularidade

    #[Test]
    public function ownership_passes_to_another_member_and_the_previous_titular_leaves_the_class(): void
    {
        $newTitular = $this->member($this->organization, ['name' => 'Nuno Novo']);

        $this->signedIn($this->owner)
            ->post("/classes/substitutions/{$this->class->ulid}/transfer", ['member' => $newTitular->id])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('owner', $this->role($newTitular));
        $this->assertNull($this->role($this->titular));
        $this->assertSame(0, ClassSubstitution::query()->count());

        $this->signedIn($newTitular)->get("/classes/{$this->class->ulid}")->assertOk();
        $this->signedIn($this->titular)->get("/classes/{$this->class->ulid}")->assertForbidden();
        $this->inTenant($this->organization, function () use ($newTitular): void {
            $this->assertTrue($newTitular->can('delete', $this->class));
            $this->assertTrue($newTitular->can('applyProfileVersion', $this->class));
            $this->assertFalse(SchoolClass::query()->needingReassignment()->whereKey($this->class->id)->exists());
        });

        $previous = $this->periods($this->titular)->sole();
        $this->assertSame(ClassTeachingEndReason::OwnershipTransfer, $previous->end_reason);
        $this->assertSame($this->owner->id, $previous->ended_by);
        $received = $this->periods($newTitular)->sole();
        $this->assertSame('owner', $received->role);
        $this->assertSame(ClassTeachingStartReason::OwnershipTransfer, $received->start_reason);
        $this->assertSame($this->owner->id, $received->started_by);

        $event = $this->audit('class.ownership_transferred')->sole();
        $this->assertNull($event->summary);
        $this->assertSameJsonPayload(
            ['to_id' => $newTitular->id, 'from_ids' => [$this->titular->id], 'handover_until' => null],
            $event->properties,
        );

        // Quem já é titular não recebe a titularidade outra vez.
        $this->signedIn($this->owner)
            ->post("/classes/substitutions/{$this->class->ulid}/transfer", ['member' => $newTitular->id])
            ->assertSessionHasErrors(['member' => 'Essa pessoa já é titular desta turma.']);
    }

    #[Test]
    public function the_previous_titular_may_keep_read_only_access_for_a_bounded_handover(): void
    {
        $newTitular = $this->member($this->organization, ['name' => 'Nuno Novo']);
        $transfer = fn (array $payload) => $this->signedIn($this->owner)->post("/classes/substitutions/{$this->class->ulid}/transfer", $payload);

        // A passagem de testemunho é sempre delimitada: sem data não se faz.
        $transfer(['member' => $newTitular->id, 'handover' => true])->assertSessionHasErrors('handover_ends_on');
        $transfer(['member' => $newTitular->id, 'handover' => true, 'handover_ends_on' => '2027-01-10'])->assertSessionHasErrors('member');
        $this->assertSame('owner', $this->role($this->titular));

        $transfer(['member' => $newTitular->id, 'handover' => true, 'handover_ends_on' => '2027-01-25'])
            ->assertSessionHasNoErrors()->assertRedirect();

        // O anterior titular fica com o papel de observador que já existia: consulta, não altera.
        $this->assertSame('owner', $this->role($newTitular));
        $this->assertSame('observer', $this->role($this->titular));
        $this->signedIn($this->titular)->get("/classes/{$this->class->ulid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('classAccess.observer', true)
                ->where('classAccess.canUpdate', false)
                ->where('classAccess.substitution.mine.kind', 'handover')
                ->where('classAccess.substitution.mine.ends_on', '2027-01-25')
                ->where('classAccess.substitution.team', [
                    ['name' => 'Teresa Titular', 'role' => 'Passagem de testemunho (consulta)', 'self' => true],
                    ['name' => 'Nuno Novo', 'role' => 'Titular', 'self' => false],
                ]));
        $this->signedIn($this->titular)->put("/classes/{$this->class->ulid}", ['label' => 'Já não é minha'])->assertForbidden();

        $handover = ClassSubstitution::query()->sole();
        $this->assertSame(ClassSubstitutionKind::Handover, $handover->kind);
        $this->assertSame($this->titular->id, $handover->user_id);
        $this->assertSame('2027-01-25', $handover->ends_on->toDateString());

        $periods = $this->periods($this->titular);
        $this->assertCount(2, $periods);
        $this->assertSame(ClassTeachingEndReason::OwnershipTransfer, $periods[0]->end_reason);
        $this->assertSame('observer', $periods[1]->role);
        $this->assertSame(ClassTeachingStartReason::Handover, $periods[1]->start_reason);
        $this->assertSame('Passagem de testemunho (consulta)', $periods[1]->roleLabel());
        $this->assertSame('2027-01-25', $this->audit('class.ownership_transferred')->sole()->properties['handover_until']);

        // O responsável prorroga; a passagem de testemunho nunca fica sem fim.
        $uri = "/classes/substitutions/{$this->class->ulid}/{$handover->ulid}";
        $this->signedIn($this->owner)->put($uri, ['ends_on' => null])->assertSessionHasErrors('ends_on');
        $this->signedIn($this->owner)->put($uri, ['ends_on' => '2027-01-28'])->assertSessionHasNoErrors();

        // Cessa pela mesma garantia: depois do último dia, sem agendador.
        $this->travelTo(Carbon::parse('2027-01-28 22:00:00', 'Europe/Lisbon'));
        $this->signedIn($this->titular)->get("/classes/{$this->class->ulid}")->assertOk();
        $this->travelTo(Carbon::parse('2027-01-29 08:00:00', 'Europe/Lisbon'));
        $this->signedIn($this->titular)->get("/classes/{$this->class->ulid}")->assertForbidden();

        $this->assertNull($this->role($this->titular));
        $this->assertSame(ClassSubstitutionEndReason::Expired, $handover->fresh()->end_reason);
        $this->assertSame(ClassTeachingEndReason::HandoverEnded, $this->periods($this->titular)[1]->end_reason);
        $this->assertSame('owner', $this->role($newTitular));
    }

    #[Test]
    public function the_substitute_may_become_the_titular(): void
    {
        $substitution = $this->startSubstitution('2027-02-05', '2027-02-12');

        $this->travelTo(Carbon::parse('2027-01-18 10:00:00', 'Europe/Lisbon'));
        $this->signedIn($this->owner)
            ->post("/classes/substitutions/{$this->class->ulid}/transfer", ['member' => $this->substitute->id])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('owner', $this->role($this->substitute));
        $this->assertNull($this->role($this->titular));

        // A substituição termina por ter passado a titular, e o fim efetivo que estava marcado já não corta nada.
        $substitution->refresh();
        $this->assertSame(ClassSubstitutionEndReason::BecameOwner, $substitution->end_reason);
        $this->assertSame($this->owner->id, $substitution->ended_by);

        $periods = $this->periods($this->substitute);
        $this->assertCount(2, $periods);
        $this->assertSame(ClassTeachingEndReason::SubstitutionEnded, $periods[0]->end_reason);
        $this->assertSame('owner', $periods[1]->role);
        $this->assertSame(ClassTeachingStartReason::OwnershipTransfer, $periods[1]->start_reason);

        $this->travelTo(Carbon::parse('2027-03-01 10:00:00', 'Europe/Lisbon'));
        $this->artisan('classes:end-due-substitutions')->assertSuccessful();
        $this->signedIn($this->substitute)->get("/classes/{$this->class->ulid}")->assertOk();
        $this->assertSame('owner', $this->role($this->substitute));
    }

    // ------------------------------------ saída e remoção de membros, fim de vida

    #[Test]
    public function a_substitute_who_leaves_or_is_removed_from_the_organization_ends_the_substitution(): void
    {
        $removed = $this->member($this->organization);
        $left = $this->startSubstitution('2027-02-05');
        $byRemoval = $this->startSubstitution(null, '2027-02-12', $removed);

        $this->signedIn($this->substitute)->post('/organizations/leave')->assertRedirect(route('dashboard'));
        $this->signedIn($this->owner)->delete('/team/members', ['member' => $removed->id])->assertRedirect();

        foreach ([[$left, $this->substitute, ClassTeachingEndReason::MemberLeft], [$byRemoval, $removed, ClassTeachingEndReason::MemberRemoved]] as [$substitution, $user, $reason]) {
            $this->assertNull($this->role($user));
            $this->assertSame(ClassSubstitutionEndReason::LinkRemoved, $substitution->fresh()->end_reason);
            $this->assertFalse($substitution->fresh()->isCurrent());
            // No histórico fica a razão verdadeira: saiu, ou foi removido.
            $this->assertSame($reason, $this->periods($user)->sole()->end_reason);
        }

        $this->assertSame('owner', $this->role($this->titular));
    }

    #[Test]
    public function a_titular_who_leaves_while_substituted_leaves_a_class_that_still_has_a_teacher(): void
    {
        $substitution = $this->startSubstitution('2027-02-05');

        $this->signedIn($this->owner)->delete('/team/members', ['member' => $this->titular->id])->assertRedirect();

        // A turma continua com quem a leciona: não cai em «Turmas a reatribuir».
        $this->assertNull($this->role($this->titular));
        $this->assertSame('co_teacher', $this->role($this->substitute));
        $this->assertTrue($substitution->fresh()->isCurrent());
        $this->inTenant($this->organization, fn () => $this->assertFalse(
            SchoolClass::query()->needingReassignment()->whereKey($this->class->id)->exists(),
        ));

        // O substituto lê que está em substituição, sem um titular para nomear.
        $this->signedIn($this->substitute)->get("/classes/{$this->class->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('classAccess.substitution.mine.titular', null));
        $this->signedIn($this->owner)->get("/classes/substitutions/{$this->class->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('schoolClass.titulars', []));

        // E o responsável resolve passando-lhe a titularidade.
        $this->signedIn($this->owner)
            ->post("/classes/substitutions/{$this->class->ulid}/transfer", ['member' => $this->substitute->id])
            ->assertSessionHasNoErrors();
        $this->assertSame('owner', $this->role($this->substitute));
    }

    #[Test]
    public function a_substitution_in_an_archived_class_still_ends_on_its_day(): void
    {
        $this->startSubstitution(null, '2027-01-20');
        $this->signedIn($this->titular)->post("/classes/{$this->class->ulid}/archive")->assertRedirect();
        $this->assertTrue($this->class->fresh()->isArchived());

        // Arquivada, a turma consulta-se — e o substituto consulta-a enquanto durar a substituição.
        $this->signedIn($this->substitute)->get("/classes/{$this->class->ulid}")->assertOk();

        $this->travelTo(Carbon::parse('2027-01-21 09:00:00', 'Europe/Lisbon'));
        $this->signedIn($this->substitute)->get("/classes/{$this->class->ulid}")->assertForbidden();
        $this->assertNull($this->role($this->substitute));
    }

    #[Test]
    public function permanently_deleting_a_class_takes_its_substitutions_with_it(): void
    {
        $class = $this->inTenant($this->organization, function (): SchoolClass {
            $class = SchoolClass::factory()->recycle($this->organization)->create(['status' => 'preparation']);
            $class->teachers()->attach($this->titular, ['role' => 'owner']);

            return $class;
        });
        $this->signedIn($this->owner)->post("/classes/substitutions/{$class->ulid}", ['member' => $this->substitute->id])->assertSessionHasNoErrors();
        $this->assertSame(1, ClassSubstitution::query()->where('class_id', $class->id)->count());

        $this->signedIn($this->titular)->delete("/classes/{$class->ulid}")->assertRedirect('/classes');

        $this->assertDatabaseMissing('classes', ['id' => $class->id]);
        $this->assertSame(0, ClassSubstitution::query()->where('class_id', $class->id)->count());
        $this->assertSame(0, ClassTeachingPeriod::query()->where('class_id', $class->id)->count());
    }

    // -------------------------------------------------------------- histórico

    #[Test]
    public function the_head_reads_the_whole_history_of_a_class_in_order_without_naming_closed_accounts(): void
    {
        $newTitular = $this->member($this->organization, ['name' => 'Nuno Novo']);
        $substitution = $this->startSubstitution('2027-01-20');

        $this->travelTo(Carbon::parse('2027-01-22 10:00:00', 'Europe/Lisbon'));
        $this->signedIn($this->owner)->delete("/classes/substitutions/{$this->class->ulid}/{$substitution->ulid}");

        $this->travelTo(Carbon::parse('2027-02-01 10:00:00', 'Europe/Lisbon'));
        $this->signedIn($this->owner)->post("/classes/substitutions/{$this->class->ulid}/transfer", [
            'member' => $newTitular->id, 'handover' => true, 'handover_ends_on' => '2027-02-05',
        ])->assertSessionHasNoErrors();

        $this->travelTo(Carbon::parse('2027-02-06 10:00:00', 'Europe/Lisbon'));
        $this->artisan('classes:end-due-substitutions')->assertSuccessful();

        // A conta do substituto é encerrada e anonimizada mais tarde: a linha fica, o nome não.
        $this->substitute->forceFill(['name' => 'Conta encerrada', 'anonymized_at' => now()])->save();

        $expected = [
            ['name' => 'Teresa Titular', 'role' => 'Titular', 'started_on' => '2027-01-11', 'ended_on' => '2027-02-01', 'start_reason' => 'Ligação à turma', 'end_reason' => 'A titularidade passou a outra pessoa'],
            ['name' => null, 'role' => 'Substituto(a)', 'started_on' => '2027-01-11', 'ended_on' => '2027-01-22', 'start_reason' => 'Início de substituição', 'end_reason' => 'Fim da substituição, por decisão do responsável'],
            ['name' => 'Teresa Titular', 'role' => 'Passagem de testemunho (consulta)', 'started_on' => '2027-02-01', 'ended_on' => '2027-02-06', 'start_reason' => 'Passagem de testemunho', 'end_reason' => 'Fim da passagem de testemunho, na data marcada'],
            ['name' => 'Nuno Novo', 'role' => 'Titular', 'started_on' => '2027-02-01', 'ended_on' => null, 'start_reason' => 'Recebeu a titularidade', 'end_reason' => null],
        ];

        $this->signedIn($this->owner)->get("/classes/substitutions/{$this->class->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('history', $expected));

        // «Turmas a reatribuir» mostra o mesmo histórico completo, e não só o último professor.
        $this->signedIn($this->owner)->delete('/team/members', ['member' => $newTitular->id])->assertRedirect();
        $this->signedIn($this->owner)->get('/classes/reassignment')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('classes.0.ulid', $this->class->ulid)
                ->where('classes.0.previous_teachers', [['name' => 'Nuno Novo', 'until' => '2027-02-06']])
                ->has('classes.0.history', 4)
                ->where('classes.0.history.1.name', null)
                ->where('classes.0.history.3.end_reason', 'Foi removido(a) da organização'));
    }

    #[Test]
    public function the_history_says_how_each_substitution_ended(): void
    {
        $endings = [
            // Três seguidas da mesma pessoa, com fins diferentes: cada período lê a sua.
            ['2027-01-11', 'Fim da substituição, na data marcada', function (ClassSubstitution $substitution): void {
                $this->travelTo(Carbon::parse('2027-01-14 10:00:00', 'Europe/Lisbon'));
                $this->artisan('classes:end-due-substitutions')->assertSuccessful();
            }],
            ['2027-01-15', 'Fim da substituição, por decisão do responsável', fn (ClassSubstitution $substitution) => $this->signedIn($this->owner)
                ->delete("/classes/substitutions/{$this->class->ulid}/{$substitution->ulid}")->assertSessionHasNoErrors()],
            ['2027-01-18', 'Fim da substituição, por decisão do(a) próprio(a)', fn (ClassSubstitution $substitution) => $this->signedIn($this->substitute)
                ->delete("/classes/{$this->class->ulid}/substitution")->assertSessionHasNoErrors()],
        ];

        foreach ($endings as [$day, , $end]) {
            $this->travelTo(Carbon::parse("{$day} 11:00:00", 'Europe/Lisbon'));
            $end($this->startSubstitution(null, $day === '2027-01-11' ? '2027-01-13' : null));
        }

        $history = app(ClassTeachingHistory::class)->timelinesOf([$this->class->id], 'Europe/Lisbon')[$this->class->id];

        $this->assertSame(
            array_map(fn (array $ending): string => $ending[1], $endings),
            array_values(array_column(array_filter($history, fn (array $period): bool => $period['role'] === 'Substituto(a)'), 'end_reason')),
        );
    }

    // ------------------------------------------------------ lista de turmas

    #[Test]
    public function the_class_list_tells_only_the_substitute_that_the_class_is_a_substitution(): void
    {
        $substitution = $this->startSubstitution('2027-01-25', '2027-01-30');
        $own = $this->schoolClass($this->organization, $this->substitute);

        $rows = function (User $user): Collection {
            /** @var array{props: array{classes: list<array<string, mixed>>}} $page */
            $page = $this->signedIn($user)->get('/classes?ano=todos')->assertOk()->viewData('page');

            return collect($page['props']['classes'])->pluck('substitution', 'ulid');
        };

        $this->assertSame(['expected_end_on' => '2027-01-25', 'ends_on' => '2027-01-30'], $rows($this->substitute)[$this->class->ulid]);
        $this->assertNull($rows($this->substitute)[$own->ulid]);
        $this->assertNull($rows($this->titular)[$this->class->ulid]);

        // Terminada e reassociada como coprofessor: já não é substituição.
        $this->signedIn($this->owner)->delete("/classes/substitutions/{$this->class->ulid}/{$substitution->ulid}");
        $this->attach($this->substitute, 'co_teacher');
        $this->assertNull($rows($this->substitute)[$this->class->ulid]);
    }

    // --------------------------------------------------- exportação pessoal

    #[Test]
    public function the_personal_export_follows_the_link_and_never_carries_the_substitution(): void
    {
        Storage::fake('local');
        $export = function (User $user): array {
            $this->signedIn($user)->post('/data-exports')->assertRedirect();
            $row = DataExport::withoutGlobalScope('organization')->where('requested_by', $user->id)->latest('id')->firstOrFail();
            $zip = new ZipArchive;
            $this->assertTrue($zip->open(Storage::disk('local')->path($row->disk_path)));
            $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
            $zip->close();

            return $json;
        };

        $substitution = $this->startSubstitution();

        // Enquanto leciona a turma, o substituto exporta-a como qualquer professor dela — a
        // regra de sempre, a da ligação. A substituição em si é registo da organização.
        $during = $export($this->substitute);
        $this->assertContains($this->class->ulid, array_column($during['classes'], 'ulid'));
        $this->assertArrayNotHasKey('class_substitutions', $during);
        $this->assertStringNotContainsString($substitution->ulid, (string) json_encode($during));

        // Terminada a substituição, a turma deixa de entrar na exportação dele.
        $this->signedIn($this->owner)->delete("/classes/substitutions/{$this->class->ulid}/{$substitution->ulid}");
        $this->assertNotContains($this->class->ulid, array_column($export($this->substitute)['classes'], 'ulid'));
    }
}
