<?php

namespace Tests\Feature\Classes;

use App\Models\AcademicYear;
use App\Models\ClassTeachingEndReason;
use App\Models\ClassTeachingPeriod;
use App\Models\ClassTeachingStartReason;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Classes\ClassTeachingHistory;
use App\Support\Retention\RetentionPolicy;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * O HISTÓRICO DA RESPONSABILIDADE POR UMA TURMA (`class_teaching_periods`).
 *
 * Três coisas a provar: que TODOS os caminhos que ligam ou desligam um professor de uma turma
 * deixam um período escrito, com a razão e o autor; que o registo é só registo — um período
 * terminado não dá acesso a nada; e que a única leitura nova, em «Turmas a Reatribuir», mostra
 * o nome e a data, só ao responsável.
 *
 * O restauro de uma cópia tem o seu teste em DataImportTest (precisa do circuito do backup).
 */
class ClassTeachingHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio fixa-se ANTES de criar dados: os períodos comparam instantes.
        $this->travelTo(Carbon::parse('2027-01-11 10:00:00', 'Europe/Lisbon'));
    }

    // ------------------------------------------------------------------ apoio

    /** @return array{Organization, User} */
    private function institutionalOrganization(): array
    {
        $owner = User::factory()->withoutOrganization()->create();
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

    private function member(Organization $organization, array $attributes = []): User
    {
        $member = User::factory()->create($attributes);
        $organization->members()->attach($member, ['joined_at' => now()]);

        return $member;
    }

    private function schoolClass(Organization $organization, ?User $teacher = null, string $role = 'owner'): SchoolClass
    {
        return app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $teacher, $role): SchoolClass {
            $class = SchoolClass::factory()->recycle($organization)->create();

            if ($teacher !== null) {
                $class->teachers()->attach($teacher, ['role' => $role]);
            }

            return $class;
        });
    }

    /** @return Collection<int, ClassTeachingPeriod> */
    private function periods(SchoolClass $class): Collection
    {
        return ClassTeachingPeriod::query()->where('class_id', $class->id)->orderBy('id')->get();
    }

    private function teaches(SchoolClass $class, User $user): bool
    {
        return DB::table('class_teachers')->where('class_id', $class->id)->where('user_id', $user->id)->exists();
    }

    private function signedIn(User $user, Organization $organization): static
    {
        return $this->actingAs($user)->withSession(['organization_id' => $organization->id]);
    }

    // ------------------------------------------------- abrir: cada caminho real

    #[Test]
    public function creating_a_class_opens_a_period_for_its_creator(): void
    {
        $teacher = User::factory()->create();
        $organization = $teacher->personalOrganization();
        $context = app(CurrentOrganization::class)->runFor($organization, fn () => [
            'year' => AcademicYear::factory()->recycle($organization)->create(['starts_on' => '2026-09-14', 'ends_on' => '2027-06-30'])->id,
            'subject' => Subject::factory()->recycle($organization)->create()->id,
        ]);

        $this->actingAs($teacher)->post('/classes', [
            'label' => '7.º A',
            'academic_year_id' => $context['year'],
            'subject_id' => $context['subject'],
            'grade_level' => '7.º',
        ])->assertRedirect();

        $class = SchoolClass::withoutGlobalScope('organization')->where('organization_id', $organization->id)->firstOrFail();
        $periods = $this->periods($class);

        $this->assertCount(1, $periods);
        $this->assertSame($teacher->id, $periods[0]->user_id);
        $this->assertSame('owner', $periods[0]->role);
        $this->assertSame(ClassTeachingStartReason::ClassCreated, $periods[0]->start_reason);
        $this->assertSame($teacher->id, $periods[0]->started_by);
        $this->assertTrue($periods[0]->started_at->equalTo(now()));
        $this->assertTrue($periods[0]->isCurrent());
        $this->assertNull($periods[0]->end_reason);
        $this->assertNull($periods[0]->ended_by);
    }

    #[Test]
    public function assigning_an_orphaned_class_opens_a_period_naming_the_owner_who_assigned_it(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $newTeacher = $this->member($organization);
        $class = $this->schoolClass($organization);

        $this->signedIn($owner, $organization)
            ->post("/classes/reassignment/{$class->ulid}/assign", ['member' => $newTeacher->id])
            ->assertRedirect();

        $periods = $this->periods($class);

        $this->assertCount(1, $periods);
        $this->assertSame($newTeacher->id, $periods[0]->user_id);
        $this->assertSame('owner', $periods[0]->role);
        $this->assertSame(ClassTeachingStartReason::Assigned, $periods[0]->start_reason);
        $this->assertSame($owner->id, $periods[0]->started_by);
        $this->assertTrue($periods[0]->isCurrent());
    }

    #[Test]
    public function a_link_created_with_no_stated_reason_is_still_recorded(): void
    {
        [$organization] = $this->institutionalOrganization();
        $teacher = $this->member($organization);

        $class = $this->schoolClass($organization, $teacher, 'co_teacher');

        $periods = $this->periods($class);

        $this->assertCount(1, $periods);
        $this->assertSame('co_teacher', $periods[0]->role);
        $this->assertSame(ClassTeachingStartReason::Other, $periods[0]->start_reason);
        $this->assertNull($periods[0]->started_by);
    }

    // ------------------------------------------------ fechar: cada caminho real

    #[Test]
    public function leaving_the_organization_ends_the_period_and_keeps_it(): void
    {
        [$organization] = $this->institutionalOrganization();
        $teacher = $this->member($organization);
        $class = $this->schoolClass($organization, $teacher);
        $otherClass = $this->schoolClass($organization, $teacher, 'co_teacher');
        $startedAt = now();

        $this->travelTo(Carbon::parse('2027-02-01 09:30:00', 'Europe/Lisbon'));

        $this->signedIn($teacher, $organization)->post('/organizations/leave')->assertRedirect(route('dashboard'));

        $this->assertFalse($this->teaches($class, $teacher));

        foreach ([[$class, 'owner'], [$otherClass, 'co_teacher']] as [$taught, $role]) {
            $periods = $this->periods($taught);

            $this->assertCount(1, $periods);
            $this->assertSame($teacher->id, $periods[0]->user_id);
            $this->assertSame($role, $periods[0]->role);
            $this->assertTrue($periods[0]->started_at->equalTo($startedAt));
            $this->assertTrue($periods[0]->ended_at->equalTo(now()));
            $this->assertSame(ClassTeachingEndReason::MemberLeft, $periods[0]->end_reason);
            $this->assertSame($teacher->id, $periods[0]->ended_by);
        }
    }

    #[Test]
    public function removing_a_member_ends_the_period_naming_the_owner_who_removed_them(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $teacher = $this->member($organization);
        $colleague = $this->member($organization);
        $class = $this->schoolClass($organization, $teacher);
        app(CurrentOrganization::class)->runFor($organization, fn () => $class->teachers()->attach($colleague, ['role' => 'co_teacher']));

        $this->travelTo(Carbon::parse('2027-02-01 09:30:00', 'Europe/Lisbon'));

        $this->signedIn($owner, $organization)->delete('/team/members', ['member' => $teacher->id])->assertRedirect();

        $periods = $this->periods($class)->keyBy('user_id');

        $this->assertCount(2, $periods);
        $this->assertTrue($periods[$teacher->id]->ended_at->equalTo(now()));
        $this->assertSame(ClassTeachingEndReason::MemberRemoved, $periods[$teacher->id]->end_reason);
        $this->assertSame($owner->id, $periods[$teacher->id]->ended_by);

        // O período do colega que fica não é tocado.
        $this->assertTrue($periods[$colleague->id]->isCurrent());
        $this->assertTrue($this->teaches($class, $colleague));
    }

    #[Test]
    public function a_departure_only_ends_the_periods_of_that_organization(): void
    {
        [$organization] = $this->institutionalOrganization();
        [$otherOrganization] = $this->institutionalOrganization();
        $teacher = $this->member($organization);
        $otherOrganization->members()->attach($teacher, ['joined_at' => now()]);
        $class = $this->schoolClass($organization, $teacher);
        $elsewhere = $this->schoolClass($otherOrganization, $teacher);

        $this->signedIn($teacher, $organization)->post('/organizations/leave')->assertRedirect();

        $this->assertFalse($this->periods($class)[0]->isCurrent());
        $this->assertTrue($this->periods($elsewhere)[0]->isCurrent());
        $this->assertTrue($this->teaches($elsewhere, $teacher));
    }

    // ------------------------------------------------------- a forma do registo

    #[Test]
    public function the_same_person_leaving_and_being_reassigned_leaves_two_periods(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $teacher = $this->member($organization);
        $class = $this->schoolClass($organization, $teacher);
        $firstStart = now();

        $this->travelTo(Carbon::parse('2027-02-01 09:30:00', 'Europe/Lisbon'));
        $left = now();
        $this->signedIn($teacher, $organization)->post('/organizations/leave')->assertRedirect();

        $this->travelTo(Carbon::parse('2027-03-01 09:30:00', 'Europe/Lisbon'));
        $organization->members()->attach($teacher, ['joined_at' => now()]);
        $this->signedIn($owner, $organization)
            ->post("/classes/reassignment/{$class->ulid}/assign", ['member' => $teacher->id])
            ->assertRedirect();

        $periods = $this->periods($class);

        $this->assertCount(2, $periods);
        $this->assertSame([$teacher->id, $teacher->id], $periods->pluck('user_id')->all());

        $this->assertTrue($periods[0]->started_at->equalTo($firstStart));
        $this->assertTrue($periods[0]->ended_at->equalTo($left));
        $this->assertSame(ClassTeachingEndReason::MemberLeft, $periods[0]->end_reason);

        $this->assertTrue($periods[1]->started_at->equalTo(now()));
        $this->assertTrue($periods[1]->isCurrent());
        $this->assertSame(ClassTeachingStartReason::Assigned, $periods[1]->start_reason);
        $this->assertSame($owner->id, $periods[1]->started_by);
    }

    #[Test]
    public function a_role_change_ends_one_period_and_opens_another(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $teacher = $this->member($organization);
        $class = $this->schoolClass($organization, $teacher);

        $this->travelTo(Carbon::parse('2027-02-01 09:30:00', 'Europe/Lisbon'));

        // Nenhum caminho do produto muda o papel hoje; se um o fizer, o histórico acompanha.
        app(ClassTeachingHistory::class)->changing(
            ClassTeachingEndReason::RoleChanged,
            ClassTeachingStartReason::RoleChanged,
            $owner,
            fn () => app(CurrentOrganization::class)->runFor(
                $organization,
                fn () => $class->teachers()->updateExistingPivot($teacher->id, ['role' => 'co_teacher']),
            ),
        );

        $periods = $this->periods($class);

        $this->assertCount(2, $periods);
        $this->assertSame('owner', $periods[0]->role);
        $this->assertTrue($periods[0]->ended_at->equalTo(now()));
        $this->assertSame(ClassTeachingEndReason::RoleChanged, $periods[0]->end_reason);
        $this->assertSame($owner->id, $periods[0]->ended_by);
        $this->assertSame('co_teacher', $periods[1]->role);
        $this->assertSame(ClassTeachingStartReason::RoleChanged, $periods[1]->start_reason);
        $this->assertTrue($periods[1]->isCurrent());

        // Mudar outra coluna da ligação (a cor) não é uma mudança de responsabilidade.
        app(CurrentOrganization::class)->runFor(
            $organization,
            fn () => $class->teachers()->updateExistingPivot($teacher->id, ['identity_tone' => 'rose']),
        );

        $this->assertCount(2, $this->periods($class));
    }

    #[Test]
    public function a_link_written_outside_the_model_is_still_remembered_when_it_ends(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $teacher = $this->member($organization);
        $class = $this->schoolClass($organization);

        DB::table('class_teachers')->insert([
            'class_id' => $class->id,
            'user_id' => $teacher->id,
            'role' => 'owner',
            'created_at' => '2026-11-02 08:00:00',
            'updated_at' => '2026-11-02 08:00:00',
        ]);
        $this->assertCount(0, $this->periods($class));

        $this->signedIn($owner, $organization)->delete('/team/members', ['member' => $teacher->id])->assertRedirect();

        $periods = $this->periods($class);

        $this->assertCount(1, $periods);
        $this->assertSame('2026-11-02 08:00:00', $periods[0]->started_at->toDateTimeString());
        $this->assertSame(ClassTeachingStartReason::Other, $periods[0]->start_reason);
        $this->assertTrue($periods[0]->ended_at->equalTo(now()));
        $this->assertSame(ClassTeachingEndReason::MemberRemoved, $periods[0]->end_reason);
        $this->assertSame($owner->id, $periods[0]->ended_by);
    }

    #[Test]
    public function a_clock_running_backwards_never_inverts_a_period(): void
    {
        [$organization] = $this->institutionalOrganization();
        $teacher = $this->member($organization);
        $class = $this->schoolClass($organization, $teacher);
        $startedAt = now();

        $this->travelTo(Carbon::parse('2027-01-05 09:30:00', 'Europe/Lisbon'));
        app(CurrentOrganization::class)->runFor($organization, fn () => $class->teachers()->detach($teacher));

        $period = $this->periods($class)[0];

        $this->assertTrue($period->ended_at->equalTo($startedAt));
        $this->assertSame(ClassTeachingEndReason::Other, $period->end_reason);
        $this->assertNull($period->ended_by);
    }

    #[Test]
    public function the_reason_of_one_operation_never_leaks_into_the_next(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $teacher = $this->member($organization);
        $history = app(ClassTeachingHistory::class);

        try {
            $history->starting(ClassTeachingStartReason::Assigned, $owner, function () use ($history, $owner): void {
                $history->ending(ClassTeachingEndReason::MemberRemoved, $owner, fn () => throw new RuntimeException('falhou a meio'));
            });
            $this->fail('A operação devia ter falhado.');
        } catch (RuntimeException $exception) {
            $this->assertSame('falhou a meio', $exception->getMessage());
        }

        // Depois de uma operação falhada, a ligação seguinte não herda a razão nem o autor.
        $class = $this->schoolClass($organization, $teacher);
        app(CurrentOrganization::class)->runFor($organization, fn () => $class->teachers()->detach($teacher));

        $period = $this->periods($class)[0];

        $this->assertSame(ClassTeachingStartReason::Other, $period->start_reason);
        $this->assertNull($period->started_by);
        $this->assertSame(ClassTeachingEndReason::Other, $period->end_reason);
        $this->assertNull($period->ended_by);
    }

    // ----------------------------------------------- registo, não regra de acesso

    #[Test]
    public function an_ended_period_gives_no_access_to_anything(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $formerMember = $this->member($organization);
        $detachedColleague = $this->member($organization);
        $class = $this->schoolClass($organization, $formerMember);
        app(CurrentOrganization::class)->runFor($organization, fn () => $class->teachers()->attach($detachedColleague, ['role' => 'co_teacher']));

        $this->signedIn($formerMember, $organization)->get("/classes/{$class->ulid}")->assertOk();
        $this->signedIn($detachedColleague, $organization)->get("/classes/{$class->ulid}")->assertOk();

        // Um sai da organização; o outro fica nela mas deixa de estar ligado à turma.
        $this->signedIn($formerMember, $organization)->post('/organizations/leave')->assertRedirect();
        app(CurrentOrganization::class)->runFor($organization, fn () => $class->teachers()->detach($detachedColleague));

        $this->assertSame(2, ClassTeachingPeriod::query()->where('class_id', $class->id)->ended()->count());

        // Quem saiu já não chega à turma: a organização nem sequer é a dele (404), tal como antes.
        $this->signedIn($formerMember->fresh(), $organization)->get("/classes/{$class->ulid}")->assertNotFound();
        $this->signedIn($formerMember->fresh(), $organization)->put("/classes/{$class->ulid}", ['label' => 'Outra'])->assertNotFound();

        // Quem continua na organização mas já não leciona a turma é recusado (403), tal como antes.
        $this->signedIn($detachedColleague, $organization)->get("/classes/{$class->ulid}")->assertForbidden();
        $this->signedIn($detachedColleague, $organization)->put("/classes/{$class->ulid}", ['label' => 'Outra'])->assertForbidden();

        app(CurrentOrganization::class)->runFor($organization, function () use ($class, $formerMember, $detachedColleague, $owner): void {
            foreach ([$formerMember, $detachedColleague, $owner] as $user) {
                $this->assertFalse($user->fresh()->can('view', $class->fresh()));
                $this->assertFalse($user->fresh()->can('update', $class->fresh()));
            }

            $this->assertTrue(SchoolClass::query()->needingReassignment()->whereKey($class->id)->exists());
        });
    }

    // ----------------------------------------------------- fim de vida da turma

    #[Test]
    public function permanently_deleting_a_class_takes_its_history_with_it(): void
    {
        $teacher = User::factory()->create();
        $organization = $teacher->personalOrganization();
        $class = app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $teacher): SchoolClass {
            $class = SchoolClass::factory()->recycle($organization)->create(['status' => 'preparation']);
            $class->teachers()->attach($teacher, ['role' => 'owner']);

            return $class;
        });
        $this->assertCount(1, $this->periods($class));

        $this->actingAs($teacher)->delete("/classes/{$class->ulid}")->assertRedirect('/classes');

        $this->assertDatabaseMissing('classes', ['id' => $class->id]);
        $this->assertCount(0, $this->periods($class));
    }

    #[Test]
    public function executing_an_account_closure_leaves_the_history_as_it_is(): void
    {
        [$organization] = $this->institutionalOrganization();
        $teacher = $this->member($organization);
        $institutionalClass = $this->schoolClass($organization, $teacher);
        $personalClass = $this->schoolClass($teacher->personalOrganization(), $teacher);
        $before = ClassTeachingPeriod::query()->orderBy('id')->get()->toArray();
        $this->assertCount(2, $before);

        // O encerramento foi pedido há tempo suficiente para a janela de recuperação ter acabado.
        $days = app(RetentionPolicy::class)->personalAccountClosureDays();
        $teacher->forceFill([
            'closure_requested_at' => now()->subDays($days + 1),
            'scheduled_deletion_at' => now()->subDay(),
        ])->save();

        $this->artisan('retention:execute')->assertSuccessful();

        $this->assertNotNull($teacher->refresh()->anonymized_at);
        // A anonimização não desliga ninguém das turmas, logo não fecha nem apaga períodos:
        // o registo guarda só identificadores, e a conta já não identifica ninguém.
        $this->assertSame($before, ClassTeachingPeriod::query()->orderBy('id')->get()->toArray());
        $this->assertTrue($this->teaches($institutionalClass, $teacher));
        $this->assertTrue($this->teaches($personalClass, $teacher));
    }

    // ------------------------------------------------- «Turmas a Reatribuir»

    #[Test]
    public function the_reassignment_page_tells_the_owner_who_taught_each_class_last(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $first = $this->member($organization, ['name' => 'Rui Anterior']);
        $last = $this->member($organization, ['name' => 'Marta Última']);
        $observer = $this->member($organization, ['name' => 'Olga Observadora']);
        $class = $this->schoolClass($organization, $first);
        $neverTaught = $this->schoolClass($organization);

        // O primeiro titular sai; a turma é atribuída a outra pessoa, com um observador.
        $this->travelTo(Carbon::parse('2027-02-01 09:30:00', 'Europe/Lisbon'));
        $this->signedIn($first, $organization)->post('/organizations/leave')->assertRedirect();
        $this->signedIn($owner, $organization)
            ->post("/classes/reassignment/{$class->ulid}/assign", ['member' => $last->id])
            ->assertRedirect();
        app(CurrentOrganization::class)->runFor($organization, fn () => $class->teachers()->attach($observer, ['role' => 'observer']));

        // Mais tarde saem os dois: primeiro a titular, depois a observadora (às 23:30 de Lisboa).
        $this->travelTo(Carbon::parse('2027-03-15 16:00:00', 'Europe/Lisbon'));
        $this->signedIn($owner, $organization)->delete('/team/members', ['member' => $last->id])->assertRedirect();
        $this->travelTo(Carbon::parse('2027-03-20 23:30:00', 'Europe/Lisbon'));
        $this->signedIn($owner, $organization)->delete('/team/members', ['member' => $observer->id])->assertRedirect();

        $this->signedIn($owner, $organization)->get('/classes/reassignment')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('classes/reassignment/Index')
                ->has('classes', 2)
                ->where('classes', function ($classes) use ($class, $neverTaught): bool {
                    $byUlid = collect($classes)->keyBy('ulid');

                    // Só o último período de quem LECIONAVA: nem o titular anterior, nem a observadora.
                    $this->assertSame(
                        [['name' => 'Marta Última', 'until' => '2027-03-15']],
                        $byUlid[$class->ulid]['previous_teachers'],
                    );
                    // Uma turma que nunca teve professor não tem nada a mostrar.
                    $this->assertSame([], $byUlid[$neverTaught->ulid]['previous_teachers']);

                    return true;
                }));
    }

    #[Test]
    public function the_date_is_the_day_in_the_organizations_own_clock(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $organization->forceFill(['timezone' => 'Atlantic/Azores'])->save();
        $teacher = $this->member($organization, ['name' => 'Rui Anterior']);
        $class = $this->schoolClass($organization, $teacher);

        // 00:30 em Lisboa a 2 de fevereiro ainda é dia 1 nos Açores.
        $this->travelTo(Carbon::parse('2027-02-02 00:30:00', 'Europe/Lisbon'));
        $this->signedIn($owner, $organization)->delete('/team/members', ['member' => $teacher->id])->assertRedirect();

        $this->signedIn($owner, $organization)->get('/classes/reassignment')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('classes.0.ulid', $class->ulid)
                ->where('classes.0.previous_teachers.0.until', '2027-02-01'));
    }

    #[Test]
    public function a_previous_teacher_who_is_no_longer_identifiable_is_not_named(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $teacher = $this->member($organization, ['name' => 'Rui Anterior']);
        $class = $this->schoolClass($organization, $teacher);

        $this->signedIn($owner, $organization)->delete('/team/members', ['member' => $teacher->id])->assertRedirect();

        // A conta é encerrada e anonimizada mais tarde: a linha fica, o nome não.
        $teacher->forceFill(['name' => 'Conta encerrada', 'anonymized_at' => now()])->save();

        $this->signedIn($owner, $organization)->get('/classes/reassignment')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('classes.0.ulid', $class->ulid)
                ->where('classes.0.previous_teachers', [['name' => null, 'until' => '2027-01-11']]));
    }

    #[Test]
    public function only_the_owner_reads_the_previous_teacher_and_only_of_their_own_organization(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        [$otherOrganization, $otherOwner] = $this->institutionalOrganization();
        $teacher = $this->member($organization, ['name' => 'Rui Anterior']);
        $colleague = $this->member($organization);
        $otherTeacher = $this->member($otherOrganization, ['name' => 'Sara Alheia']);
        $class = $this->schoolClass($organization, $teacher);
        $otherClass = $this->schoolClass($otherOrganization, $otherTeacher);

        $this->signedIn($owner, $organization)->delete('/team/members', ['member' => $teacher->id])->assertRedirect();
        $this->signedIn($otherOwner, $otherOrganization)->delete('/team/members', ['member' => $otherTeacher->id])->assertRedirect();

        // Um membro que não é o responsável não abre a página, e quem saiu também não.
        $this->signedIn($colleague, $organization)->get('/classes/reassignment')->assertForbidden();
        $this->signedIn($teacher->fresh(), $organization)->get('/classes/reassignment')->assertForbidden();

        $this->signedIn($owner, $organization)->get('/classes/reassignment')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('classes', 1)
                ->where('classes.0.ulid', $class->ulid)
                ->where('classes.0.previous_teachers', [['name' => 'Rui Anterior', 'until' => '2027-01-11']]));

        $this->signedIn($otherOwner, $otherOrganization)->get('/classes/reassignment')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('classes', 1)
                ->where('classes.0.ulid', $otherClass->ulid)
                ->where('classes.0.previous_teachers', [['name' => 'Sara Alheia', 'until' => '2027-01-11']]));
    }

    // --------------------------------------------------------------- a migração

    #[Test]
    public function the_migration_backfills_one_current_period_per_existing_link(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $teacher = $this->member($organization);
        $colleague = $this->member($organization);
        $class = $this->schoolClass($organization, $teacher);
        $undated = $this->schoolClass($organization);
        app(CurrentOrganization::class)->runFor($organization, fn () => $class->teachers()->attach($colleague, ['role' => 'observer']));

        DB::table('class_teachers')->where('class_id', $class->id)->where('user_id', $teacher->id)
            ->update(['created_at' => '2026-09-14 08:00:00']);
        DB::table('class_teachers')->where('class_id', $class->id)->where('user_id', $colleague->id)
            ->update(['created_at' => '2026-10-01 08:00:00']);
        // Uma ligação sem data própria conta a partir da criação da turma.
        DB::table('classes')->where('id', $undated->id)->update(['created_at' => '2026-09-01 07:00:00']);
        DB::table('class_teachers')->insert(['class_id' => $undated->id, 'user_id' => $owner->id, 'role' => 'owner', 'created_at' => null, 'updated_at' => null]);

        // O estado de antes da migração: ligações sem histórico nenhum. (Apaga-se as linhas em vez
        // de reverter a migração: em MySQL um DROP confirma a transação do teste e deixaria estes
        // dados na base para os testes seguintes.)
        DB::table('class_teaching_periods')->delete();

        $migration = $this->migration();
        $migration->up();

        $rows = DB::table('class_teaching_periods')->orderBy('id')->get();

        $this->assertCount(3, $rows);
        $expected = [
            [$class->id, $teacher->id, 'owner', '2026-09-14 08:00:00'],
            [$class->id, $colleague->id, 'observer', '2026-10-01 08:00:00'],
            [$undated->id, $owner->id, 'owner', '2026-09-01 07:00:00'],
        ];

        foreach ($expected as $index => [$classId, $userId, $role, $startedAt]) {
            $this->assertSame($classId, (int) $rows[$index]->class_id);
            $this->assertSame($userId, (int) $rows[$index]->user_id);
            $this->assertSame($role, $rows[$index]->role);
            $this->assertSame($startedAt, Carbon::parse($rows[$index]->started_at)->toDateTimeString());
            $this->assertSame('backfilled', $rows[$index]->start_reason);
            $this->assertNull($rows[$index]->ended_at);
            $this->assertNull($rows[$index]->end_reason);
            $this->assertNull($rows[$index]->started_by);
            $this->assertNull($rows[$index]->ended_by);
        }

        // Correr outra vez não duplica nada.
        $migration->up();
        $this->assertSame(3, DB::table('class_teaching_periods')->count());

        // O período preenchido fecha-se como qualquer outro.
        $this->signedIn($owner, $organization)->delete('/team/members', ['member' => $teacher->id])->assertRedirect();
        $ended = DB::table('class_teaching_periods')->where('class_id', $class->id)->where('user_id', $teacher->id)->get();
        $this->assertCount(1, $ended);
        $this->assertSame('member_removed', $ended[0]->end_reason);

        // Com um período terminado, a reversão recusa-se: essa memória não se reconstrói.
        try {
            $migration->down();
            $this->fail('A reversão devia ter sido recusada.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('não é reversível', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasTable('class_teaching_periods'));
    }

    #[Test]
    public function the_reversal_works_without_ended_periods_and_up_is_idempotent(): void
    {
        // Sem dados criados por este teste: o DROP do MySQL confirma a transação em curso.
        $migration = $this->migration();

        $migration->down();
        $this->assertFalse(Schema::hasTable('class_teaching_periods'));
        $migration->down();

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasTable('class_teaching_periods'));
        $this->assertSame(0, DB::table('class_teaching_periods')->count());
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_28_000100_create_class_teaching_periods_table.php');
    }
}
