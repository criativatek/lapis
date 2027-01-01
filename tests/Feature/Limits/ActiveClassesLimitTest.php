<?php

namespace Tests\Feature\Limits;

use App\Models\AcademicYear;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Organizations\ChangeOrganizationPlan;
use App\Services\StudentEnrollmentService;
use App\Support\Limits\LimitKey;
use App\Support\Limits\Limits;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\PublishesPlanVersions;
use Tests\TestCase;

/**
 * `active_classes` enforcement (§Lote 3) at the one place it can be grown —
 * `ClassService::create()`, reached in production through `classes.store`
 * (`ClassController::store`) — exercised here through the real HTTP route,
 * the same way `ClassTest`/`ActiveEnrollmentTest` already do for the rest of
 * the classes feature.
 */
class ActiveClassesLimitTest extends TestCase
{
    use PublishesPlanVersions;
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    /**
     * @return array{year: int, subject: int}
     */
    protected function context(): array
    {
        return app(CurrentOrganization::class)->runFor($this->user->personalOrganization(), fn (): array => [
            'year' => AcademicYear::factory()->recycle($this->user->personalOrganization())
                ->create(['starts_on' => '2026-09-14', 'ends_on' => '2027-06-30'])->id,
            'subject' => Subject::factory()->recycle($this->user->personalOrganization())->create()->id,
        ]);
    }

    protected function postClass(array $context, string $label): TestResponse
    {
        return $this->actingAs($this->user)->post('/classes', [
            'label' => $label,
            'academic_year_id' => $context['year'],
            'subject_id' => $context['subject'],
        ]);
    }

    protected function seedActiveClasses(int $count): void
    {
        $organization = $this->user->personalOrganization();

        app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $count): void {
            SchoolClass::factory()->recycle($organization)->count($count)->create(['status' => 'active']);
        });
    }

    protected function activeClassCount(): int
    {
        return app(Limits::class)->usageFor($this->user->personalOrganization()->fresh(), LimitKey::ActiveClasses);
    }

    /**
     * The actual `errors.limit` message(s) flashed to the session by the
     * request just made — read the same way `assertSessionHasErrors()` does
     * internally (`session.store`), never via `Limits` directly, so this
     * proves what a real HTTP response handed the teacher.
     *
     * @return array<int, string>
     */
    protected function limitErrorMessages(): array
    {
        return app('session.store')->get('errors')->getBag('default')->get('limit');
    }

    // ------------------------------------------------------- 1 / 2: o limite

    #[Test]
    public function base_with_seven_active_classes_can_create_the_eighth(): void
    {
        $this->seedActiveClasses(7);
        $context = $this->context();

        $this->postClass($context, '7.º A')->assertRedirect();

        $this->assertSame(8, $this->activeClassCount());
    }

    #[Test]
    public function base_with_eight_active_classes_is_blocked_from_a_ninth(): void
    {
        $this->seedActiveClasses(8);
        $context = $this->context();

        $this->postClass($context, '7.º A')
            ->assertRedirect()
            ->assertSessionHasErrors('limit');

        // The teacher sees the real configured limit and an explicit
        // assurance that nothing already on record was touched — not a
        // generic "operation failed" message (§Tarefa 1).
        $messages = $this->limitErrorMessages();
        $this->assertNotEmpty($messages);
        $this->assertStringContainsString('8', $messages[0], 'quotes the real configured limit');
        $this->assertStringContainsString('turmas', $messages[0]);
        $this->assertStringContainsString('mantidos', $messages[0], 'confirms existing data is kept');
        $this->assertStringContainsString('arquive', $messages[0], 'says what frees a place');

        // ...and the blocked attempt really did create nothing: usage and
        // the raw row count agree, in the SAME test as the message check.
        $this->assertSame(8, $this->activeClassCount(), 'the blocked attempt created nothing');
        $this->assertSame(
            8,
            SchoolClass::withoutGlobalScope('organization')
                ->where('organization_id', $this->user->personalOrganization()->getKey())
                ->count(),
            'no class row exists beyond the 8 seeded ones',
        );
    }

    // ------------------------------------------------------- 3: o que conta

    #[Test]
    public function a_closed_or_archived_class_does_not_count_towards_usage(): void
    {
        $organization = $this->user->personalOrganization();

        app(CurrentOrganization::class)->runFor($organization, function () use ($organization): void {
            SchoolClass::factory()->recycle($organization)->count(3)->create(['status' => 'active']);
            SchoolClass::factory()->recycle($organization)->count(4)->create(['status' => 'closed']);
            SchoolClass::factory()->recycle($organization)->count(4)->create(['status' => 'archived']);
        });

        $this->assertSame(3, $this->activeClassCount());
    }

    // ------------------------------------------ turmas arquivadas e restauro

    /** @param  array<string, mixed>  $attributes */
    protected function ownedClass(array $attributes = []): SchoolClass
    {
        $organization = $this->user->personalOrganization();

        return app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $attributes): SchoolClass {
            $class = SchoolClass::factory()->recycle($organization)->create(['status' => 'active', ...$attributes]);
            $class->teachers()->attach($this->user, ['role' => 'owner']);

            return $class;
        });
    }

    protected function isArchived(SchoolClass $class): bool
    {
        return SchoolClass::withoutGlobalScope('organization')->whereKey($class->id)->whereNotNull('archived_at')->exists();
    }

    #[Test]
    public function an_archived_class_does_not_count_towards_usage(): void
    {
        $this->seedActiveClasses(3);
        $this->ownedClass(['archived_at' => now()]);
        $this->ownedClass(['status' => 'preparation', 'archived_at' => now()]);

        $this->assertSame(3, $this->activeClassCount());
    }

    #[Test]
    public function archiving_a_class_at_the_limit_frees_a_place(): void
    {
        $this->seedActiveClasses(7);
        $class = $this->ownedClass();
        $context = $this->context();

        $this->postClass($context, '7.º A')->assertSessionHasErrors('limit');

        $this->actingAs($this->user)->post("/classes/{$class->ulid}/archive")->assertSessionHasNoErrors();
        $this->postClass($context, '7.º A')->assertSessionHasNoErrors();

        $this->assertSame(8, $this->activeClassCount());
    }

    #[Test]
    public function restoring_an_archived_class_without_room_is_refused_and_says_why(): void
    {
        $this->seedActiveClasses(8);
        $class = $this->ownedClass(['label' => '7.º R', 'archived_at' => now()]);

        $this->actingAs($this->user)->delete("/classes/{$class->ulid}/archive")->assertSessionHasErrors('limit');

        $message = $this->limitErrorMessages()[0];
        $this->assertStringContainsString('7.º R', $message);
        $this->assertStringContainsString('8', $message);
        $this->assertStringContainsString('continua arquivada', $message);
        $this->assertTrue($this->isArchived($class));
        $this->assertSame(8, $this->activeClassCount());
        $this->assertDatabaseMissing('audit_events', ['event' => 'class.restored']);
    }

    #[Test]
    public function restoring_an_archived_class_with_room_succeeds(): void
    {
        $this->seedActiveClasses(7);
        $class = $this->ownedClass(['archived_at' => now()]);

        $this->actingAs($this->user)->delete("/classes/{$class->ulid}/archive")->assertSessionHasNoErrors();

        $this->assertFalse($this->isArchived($class));
        $this->assertSame(8, $this->activeClassCount());
    }

    #[Test]
    public function an_unlimited_plan_restores_any_number_of_archived_classes(): void
    {
        app(ChangeOrganizationPlan::class)->to($this->user->personalOrganization()->fresh(), Plan::where('key', 'pro')->firstOrFail());
        $this->seedActiveClasses(20);
        $class = $this->ownedClass(['archived_at' => now()]);

        $this->actingAs($this->user)->delete("/classes/{$class->ulid}/archive")->assertSessionHasNoErrors();

        $this->assertSame(21, $this->activeClassCount());
    }

    /** @return array{SchoolClass, SchoolClass} uma turma ativa com um aluno e uma arquivada com outro */
    protected function classesWithStudents(int $studentLimit): array
    {
        $organization = $this->user->personalOrganization();
        $active = $this->ownedClass();
        $archived = $this->ownedClass(['label' => '7.º R']);

        app(CurrentOrganization::class)->runFor($organization->fresh(), function () use ($active, $archived): void {
            app(StudentEnrollmentService::class)->enrollNew($active, ['name' => 'Aluno Fictício Um']);
            app(StudentEnrollmentService::class)->enrollNew($archived, ['name' => 'Aluno Fictício Dois']);
        });
        SchoolClass::withoutGlobalScope('organization')->whereKey($archived->id)->update(['archived_at' => now()]);
        // O limite em prova contrata-se depois: as duas inscrições fazem-se com as turmas ativas.
        $this->contractNewLimitsFor($organization, 'base', ['active_students' => $studentLimit]);

        return [$active, $archived->fresh()];
    }

    protected function activeStudentCount(): int
    {
        return app(Limits::class)->usageFor($this->user->personalOrganization()->fresh(), LimitKey::ActiveStudents);
    }

    #[Test]
    public function students_only_in_archived_classes_do_not_count(): void
    {
        $this->classesWithStudents(2);

        $this->assertSame(1, $this->activeStudentCount());
    }

    #[Test]
    public function archiving_a_class_frees_places_for_new_students(): void
    {
        [$active] = $this->classesWithStudents(2);
        $organization = $this->user->personalOrganization()->fresh();

        // Com o aluno da turma arquivada fora da contagem, cabe mais um — e só mais um.
        app(CurrentOrganization::class)->runFor($organization, function () use ($active): void {
            app(StudentEnrollmentService::class)->enrollNew($active->fresh(), ['name' => 'Aluno Fictício Três']);
        });

        $this->assertSame(2, $this->activeStudentCount());
    }

    #[Test]
    public function restoring_a_class_without_room_for_its_students_is_refused(): void
    {
        [, $archived] = $this->classesWithStudents(1);

        $this->actingAs($this->user)->delete("/classes/{$archived->ulid}/archive")->assertSessionHasErrors('limit');

        $message = $this->limitErrorMessages()[0];
        $this->assertStringContainsString('7.º R', $message);
        $this->assertStringContainsString('alunos ativos', $message);
        $this->assertStringContainsString('continua arquivada', $message);
        $this->assertTrue($this->isArchived($archived));
        $this->assertSame(1, $this->activeStudentCount());
    }

    #[Test]
    public function restoring_a_class_with_room_for_its_students_succeeds(): void
    {
        [, $archived] = $this->classesWithStudents(2);

        $this->actingAs($this->user)->delete("/classes/{$archived->ulid}/archive")->assertSessionHasNoErrors();

        $this->assertSame(2, $this->activeStudentCount());
    }

    #[Test]
    public function activating_a_class_that_already_counts_is_never_refused_by_the_limit(): void
    {
        $this->seedActiveClasses(12);
        $class = $this->ownedClass(['status' => 'preparation']);

        $this->actingAs($this->user)->post("/classes/{$class->ulid}/activate")->assertSessionHasNoErrors();
    }

    #[Test]
    public function activating_a_closed_class_without_room_is_refused(): void
    {
        $this->seedActiveClasses(8);
        $class = $this->ownedClass(['status' => 'closed']);

        $this->actingAs($this->user)->post("/classes/{$class->ulid}/activate")->assertSessionHasErrors('limit');

        $this->assertSame('closed', SchoolClass::withoutGlobalScope('organization')->findOrFail($class->id)->status->value);
        $this->assertSame(8, $this->activeClassCount());
    }

    // ------------------------------------------------- 4 / 5: acima do limite

    #[Test]
    public function an_organization_already_above_eight_keeps_every_class(): void
    {
        $this->seedActiveClasses(12);

        $this->assertSame(
            12,
            SchoolClass::withoutGlobalScope('organization')
                ->where('organization_id', $this->user->personalOrganization()->getKey())
                ->count(),
        );
    }

    #[Test]
    public function an_organization_already_above_eight_cannot_create_another_class(): void
    {
        $this->seedActiveClasses(12);
        $context = $this->context();

        $this->postClass($context, '7.º A')->assertSessionHasErrors('limit');

        $this->assertSame(12, $this->activeClassCount());
    }

    // ---------------------------------------------------- 6: reduzir liberta

    #[Test]
    public function dropping_back_to_seven_allows_creating_up_to_eight_again(): void
    {
        $this->seedActiveClasses(8);
        $organization = $this->user->personalOrganization();

        // No archive UI exists yet (§Lote 3) — this is the status transition
        // the resolver itself reacts to, applied directly as a stand-in.
        $oneClassId = SchoolClass::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->value('id');
        SchoolClass::withoutGlobalScope('organization')->whereKey($oneClassId)->update(['status' => 'closed']);

        $context = $this->context();
        $this->postClass($context, '7.º A')->assertRedirect();

        $this->assertSame(8, $this->activeClassCount());
    }

    // -------------------------------------------------- 7 / 8: ilimitado

    #[Test]
    public function a_pro_organization_is_unlimited_even_with_many_classes(): void
    {
        $organization = $this->user->personalOrganization();
        app(ChangeOrganizationPlan::class)->to($organization->fresh(), Plan::where('key', 'pro')->firstOrFail());
        $this->seedActiveClasses(50);

        $context = $this->context();
        $this->postClass($context, '7.º A')->assertRedirect();

        $this->assertSame(51, $this->activeClassCount());
    }

    #[Test]
    public function an_institutional_organization_defaults_to_unlimited(): void
    {
        $organization = $this->user->personalOrganization();
        app(ChangeOrganizationPlan::class)->to($organization->fresh(), Plan::where('key', 'institutional')->firstOrFail());
        $this->seedActiveClasses(50);

        $context = $this->context();
        $this->postClass($context, '7.º A')->assertRedirect();

        $this->assertSame(51, $this->activeClassCount());
    }

    // --------------------------------------------------------- 9: zero real

    #[Test]
    public function a_finite_zero_limit_blocks_the_very_first_class(): void
    {
        // Proves LimitValue::finite(0) is a real, distinct state — never
        // confused with null/false/unlimited — reached the same way any other
        // Base limit is: through the persisted plan configuration. Since
        // ADR-0008 that configuration is PUBLISHED as a version rather than
        // written over the plan, and the organization is moved onto it
        // explicitly, because grandfathering means a new version reaches
        // nobody until somebody puts them on it.
        $zeroed = $this->publishNextVersionOf('base', limits: ['active_classes' => 0, 'active_students' => 300]);

        app(ChangeOrganizationPlan::class)->to($this->user->personalOrganization()->fresh(), $zeroed);

        $context = $this->context();
        $this->postClass($context, '7.º A')->assertSessionHasErrors('limit');

        $this->assertSame(0, $this->activeClassCount());
    }

    // ---------------------------------------------- 10: o boundary HTTP

    #[Test]
    public function the_http_route_itself_is_blocked_not_only_the_underlying_service(): void
    {
        // Classes are seeded directly (bypassing ClassService entirely) so
        // this test isolates the ROUTE's own enforcement: even though
        // nothing called assertCanIncreaseFor() to get to 8, classes.store
        // still refuses the 9th.
        $this->seedActiveClasses(8);
        $context = $this->context();

        $response = $this->postClass($context, '7.º A');

        $response->assertRedirect();
        $response->assertSessionHasErrors('limit');
        $this->assertSame(8, $this->activeClassCount());
    }
}
