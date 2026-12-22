<?php

namespace Tests\Feature\Classes;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\Subject;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * «TRAZER ALUNOS DE UMA TURMA ANTERIOR» (0.272.0).
 *
 * O aluno é o mesmo, só a inscrição é nova; o ano anterior fica intacto e nada
 * da turma de origem (registos, medidas, objetivos, classificações, faltas) é
 * copiado. A pesquisa nunca sai das turmas do próprio professor e da própria
 * organização, e o servidor volta a verificar tudo o que recebe.
 */
class PreviousClassStudentsTest extends TestCase
{
    use RefreshDatabase;

    private const string TODAY = '2026-12-03';

    protected User $teacher;

    protected Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio pára ANTES de existirem dados (a subscrição pessoal nasce com `starts_at = now()`).
        $this->travelTo(Carbon::parse(self::TODAY.' 10:00', 'Europe/Lisbon'));

        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();
    }

    protected function year(Organization $organization, string $label): AcademicYear
    {
        $years = [
            '2026/2027' => ['2026-09-14', '2027-06-30'],
            '2025/2026' => ['2025-09-15', '2026-06-30'],
        ];

        return app(CurrentOrganization::class)->runFor($organization, fn (): AcademicYear => AcademicYear::query()->where('label', $label)->first()
            ?? AcademicYear::factory()->recycle($organization)->create([
                'label' => $label,
                'starts_on' => $years[$label][0],
                'ends_on' => $years[$label][1],
            ]));
    }

    protected function makeClass(
        string $label,
        string $yearLabel = '2026/2027',
        bool $support = false,
        ?User $teacher = null,
        ?Organization $organization = null,
        string $role = 'owner',
    ): SchoolClass {
        $organization ??= $this->organization;
        $teacher ??= $this->teacher;
        $year = $this->year($organization, $yearLabel);

        return app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $teacher, $label, $support, $year, $role): SchoolClass {
            $class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->getKey(),
                'subject_id' => Subject::factory()->recycle($organization)->create()->getKey(),
                'label' => $label,
                'is_support_class' => $support,
            ]);
            $class->teachers()->attach($teacher, ['role' => $role]);

            return $class;
        });
    }

    protected function enrol(
        SchoolClass $class,
        string $name,
        ?int $number = null,
        ?Organization $organization = null,
        EnrollmentStatus $status = EnrollmentStatus::Active,
    ): Enrollment {
        $organization ??= $this->organization;

        return app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $class, $name, $number, $status): Enrollment {
            $student = Student::factory()->recycle($organization)->create();

            StudentIdentity::create([
                'student_id' => $student->getKey(),
                'organization_id' => $organization->getKey(),
                'display_name' => $name,
                'school_number' => '00'.$number,
            ]);

            return Enrollment::factory()->recycle($organization)->create([
                'class_id' => $class->getKey(),
                'student_id' => $student->getKey(),
                'class_number' => $number,
                'status' => $status,
                'enrolled_on' => '2025-09-15',
            ]);
        });
    }

    /**
     * @param  list<string>  $studentUlids
     */
    protected function bring(SchoolClass $target, SchoolClass $source, array $studentUlids, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->teacher)
            ->from("/classes/{$target->ulid}")
            ->post("/classes/{$target->ulid}/previous-students", [
                'source_class' => $source->ulid,
                'student_ulids' => $studentUlids,
            ]);
    }

    protected function ulidOf(Enrollment $enrollment): string
    {
        return app(CurrentOrganization::class)->runFor(
            Organization::findOrFail($enrollment->organization_id),
            fn (): string => Student::query()->findOrFail($enrollment->student_id)->ulid,
        );
    }

    /**
     * @return list<int>
     */
    protected function activeStudentIdsIn(SchoolClass $class): array
    {
        return DB::table('enrollments')
            ->where('class_id', $class->getKey())
            ->where('status', EnrollmentStatus::Active->value)
            ->orderBy('student_id')
            ->pluck('student_id')
            ->map(intval(...))
            ->all();
    }

    #[Test]
    public function the_same_student_gets_a_new_enrollment_and_nobody_is_created(): void
    {
        $source = $this->makeClass('7.º A', '2025/2026');
        $target = $this->makeClass('8.º A');
        $ana = $this->enrol($source, 'Ana Costa', 3);
        $rui = $this->enrol($source, 'Rui Dias', 4);

        $studentsBefore = DB::table('students')->count();
        $identitiesBefore = DB::table('student_identities')->count();

        $this->bring($target, $source, [$this->ulidOf($ana), $this->ulidOf($rui)])
            ->assertSessionHasNoErrors()
            ->assertRedirect("/classes/{$target->ulid}");

        $this->assertSame($studentsBefore, DB::table('students')->count());
        $this->assertSame($identitiesBefore, DB::table('student_identities')->count());
        $this->assertSame([$ana->student_id, $rui->student_id], $this->activeStudentIdsIn($target));

        $new = Enrollment::query()->where('class_id', $target->id)->where('student_id', $ana->student_id)->firstOrFail();
        $this->assertNotSame($ana->id, $new->id);
        $this->assertSame(EnrollmentStatus::Active, $new->status);
        // Entra hoje (dentro do ano letivo), sem número herdado.
        $this->assertSame(self::TODAY, $new->enrolled_on->toDateString());
        $this->assertNull($new->class_number);

        $this->actingAs($this->teacher)->get("/classes/{$target->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('students', 2)
                // Sem número na turma, a ordem entre os dois não está definida: confere-se o conjunto.
                ->where('students', fn ($students): bool => collect($students)->pluck('name')->sort()->values()->all() === ['Ana Costa', 'Rui Dias']));
    }

    #[Test]
    public function the_previous_year_stays_exactly_as_it_was_and_nothing_is_copied(): void
    {
        $source = $this->makeClass('7.º A', '2025/2026');
        $target = $this->makeClass('8.º A');
        $ana = $this->enrol($source, 'Ana Costa', 3);

        app(CurrentOrganization::class)->runFor($this->organization, fn () => EvidenceRecord::create([
            'class_id' => $source->id,
            'enrollment_id' => $ana->id,
            'kind' => EvidenceKind::Difficulty,
            'occurred_at' => '2026-03-01',
            'description' => 'Observação do ano anterior.',
            'created_by' => $this->teacher->id,
        ]));

        $tables = ['evidence_records', 'interventions', 'instruments', 'classifications', 'lessons', 'student_goals', 'accompaniments'];
        $before = array_map(fn (string $table): int => DB::table($table)->count(), $tables);
        $oldRow = (array) DB::table('enrollments')->where('id', $ana->id)->first();
        $oldClass = (array) DB::table('classes')->where('id', $source->id)->first();

        $this->bring($target, $source, [$this->ulidOf($ana)])->assertSessionHasNoErrors();

        $this->assertSame($before, array_map(fn (string $table): int => DB::table($table)->count(), $tables));
        $this->assertSame($oldRow, (array) DB::table('enrollments')->where('id', $ana->id)->first());
        $this->assertSame($oldClass, (array) DB::table('classes')->where('id', $source->id)->first());
        $this->assertSame(1, DB::table('evidence_records')->where('enrollment_id', $ana->id)->count());
        $this->assertSame(0, DB::table('evidence_records')
            ->whereIn('enrollment_id', DB::table('enrollments')->where('class_id', $target->id)->select('id'))->count());
    }

    #[Test]
    public function a_partial_selection_only_brings_the_chosen_ones(): void
    {
        $source = $this->makeClass('7.º A', '2025/2026');
        $target = $this->makeClass('8.º A');
        $ana = $this->enrol($source, 'Ana Costa', 3);
        $this->enrol($source, 'Rui Dias', 4);
        $this->enrol($source, 'Eva Lopes', 5);

        $this->bring($target, $source, [$this->ulidOf($ana)])->assertSessionHasNoErrors();

        $this->assertSame([$ana->student_id], $this->activeStudentIdsIn($target));
    }

    #[Test]
    public function the_whole_class_can_be_brought_in_one_go(): void
    {
        $source = $this->makeClass('7.º A', '2025/2026');
        $target = $this->makeClass('8.º A');
        $ulids = [];
        $ids = [];
        foreach (['Ana Costa', 'Rui Dias', 'Eva Lopes'] as $index => $name) {
            $enrollment = $this->enrol($source, $name, $index + 1);
            $ulids[] = $this->ulidOf($enrollment);
            $ids[] = $enrollment->student_id;
        }
        sort($ids);

        $this->bring($target, $source, $ulids)->assertSessionHasNoErrors();

        $this->assertSame($ids, $this->activeStudentIdsIn($target));
        $this->assertDatabaseHas('audit_events', ['event' => 'enrollment.previous_class_reused']);
    }

    #[Test]
    public function the_audit_keeps_only_ids_and_a_count_never_a_name(): void
    {
        $source = $this->makeClass('7.º A', '2025/2026');
        $target = $this->makeClass('8.º A');
        $ana = $this->enrol($source, 'Ana Costa', 3);

        $this->bring($target, $source, [$this->ulidOf($ana)])->assertSessionHasNoErrors();

        $entry = DB::table('audit_events')->where('event', 'enrollment.previous_class_reused')->first();
        $this->assertNotNull($entry);
        $payload = json_encode($entry);
        $this->assertStringNotContainsString('Ana', (string) $payload);
        $this->assertStringContainsString('source_class_id', (string) $payload);
    }

    #[Test]
    public function a_student_already_active_in_the_target_is_never_duplicated(): void
    {
        $source = $this->makeClass('7.º A', '2025/2026');
        $target = $this->makeClass('8.º A');
        $ana = $this->enrol($source, 'Ana Costa', 3);
        $rui = $this->enrol($source, 'Rui Dias', 4);

        $this->bring($target, $source, [$this->ulidOf($ana)])->assertSessionHasNoErrors();
        $this->bring($target, $source, [$this->ulidOf($ana), $this->ulidOf($rui)])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('enrollments')->where('class_id', $target->id)->where('student_id', $ana->student_id)->count());
        $this->assertSame([$ana->student_id, $rui->student_id], $this->activeStudentIdsIn($target));

        // Só repetidos: recusa com mensagem, sem criar nada.
        $this->bring($target, $source, [$this->ulidOf($ana)])->assertSessionHasErrors('student_ulids');
        $this->assertSame(2, DB::table('enrollments')->where('class_id', $target->id)->count());
    }

    #[Test]
    public function students_who_left_the_source_class_are_not_listed_nor_accepted(): void
    {
        $source = $this->makeClass('7.º A', '2025/2026');
        $target = $this->makeClass('8.º A');
        $this->enrol($source, 'Ana Costa', 3);
        $gone = $this->enrol($source, 'Rui Dias', 4, status: EnrollmentStatus::TransferredOut);

        $this->actingAs($this->teacher)
            ->getJson("/classes/{$target->ulid}/previous-classes/{$source->ulid}/students")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Ana Costa');

        $this->bring($target, $source, [$this->ulidOf($gone)])->assertSessionHasErrors('student_ulids');
        $this->assertSame([], $this->activeStudentIdsIn($target));
    }

    #[Test]
    public function a_student_of_another_organization_never_appears_nor_can_be_brought(): void
    {
        $stranger = User::factory()->create();
        $otherOrganization = $stranger->personalOrganization();
        $foreignSource = $this->makeClass('7.º X', '2025/2026', teacher: $stranger, organization: $otherOrganization);
        $foreign = $this->enrol($foreignSource, 'Estranho', 1, $otherOrganization);
        $source = $this->makeClass('7.º A', '2025/2026');
        $target = $this->makeClass('8.º A');
        $this->enrol($source, 'Ana Costa', 3);

        $this->actingAs($this->teacher)
            ->getJson("/classes/{$target->ulid}/previous-classes/{$foreignSource->ulid}/students")
            ->assertNotFound();

        // Turma de origem alheia.
        $this->bring($target, $foreignSource, [$this->ulidOf($foreign)])->assertSessionHasErrors('student_ulids');
        // Turma de origem própria, ULID de outra organização.
        $this->bring($target, $source, [$this->ulidOf($foreign)])->assertSessionHasErrors('student_ulids');

        $this->assertSame([], $this->activeStudentIdsIn($target));

        $this->actingAs($this->teacher)->get("/classes/{$target->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('previousClasses', 1)
                ->where('previousClasses.0.label', '7.º A'));
    }

    #[Test]
    public function a_colleagues_class_and_an_observed_class_are_not_origins(): void
    {
        $colleague = User::factory()->create();
        $target = $this->makeClass('8.º A');
        // Mesma organização, outro professor: pessoal não tem colegas — usa-se uma turma sem o professor.
        $colleaguesClass = $this->makeClass('7.º B', '2025/2026', teacher: $colleague);
        $observed = $this->makeClass('7.º C', '2025/2026', role: 'observer');
        $enrollment = $this->enrol($colleaguesClass, 'Aluno Alheio', 1);
        $observedEnrollment = $this->enrol($observed, 'Aluno Observado', 2);

        $this->bring($target, $colleaguesClass, [$this->ulidOf($enrollment)])->assertSessionHasErrors('student_ulids');
        $this->bring($target, $observed, [$this->ulidOf($observedEnrollment)])->assertSessionHasErrors('student_ulids');
        $this->assertSame([], $this->activeStudentIdsIn($target));
    }

    #[Test]
    public function only_classes_of_earlier_years_in_the_same_organization_are_offered(): void
    {
        $target = $this->makeClass('8.º A');
        $this->makeClass('7.º A', '2025/2026');
        $this->makeClass('8.º B'); // mesmo ano: não é «anterior»
        $this->makeClass('Apoio', '2025/2026', support: true); // turma de apoio nunca é origem

        $this->actingAs($this->teacher)->get("/classes/{$target->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('previousClasses', 1)
                ->where('previousClasses.0.label', '7.º A')
                ->where('previousClasses.0.academic_year', '2025/2026'));
    }

    #[Test]
    public function the_offer_exists_only_in_an_empty_normal_class(): void
    {
        $source = $this->makeClass('7.º A', '2025/2026');
        $this->enrol($source, 'Ana Costa', 3);
        $target = $this->makeClass('8.º A');
        $support = $this->makeClass('Apoio', support: true);
        $withStudents = $this->makeClass('8.º B');
        $this->enrol($withStudents, 'Já aqui', 1);

        foreach ([[$target, 1], [$support, 0], [$withStudents, 0]] as [$class, $expected]) {
            $this->actingAs($this->teacher)->get("/classes/{$class->ulid}")
                ->assertInertia(fn (AssertableInertia $page) => $page->has('previousClasses', $expected));
        }
    }

    #[Test]
    public function a_support_class_has_no_such_door_and_keeps_its_own(): void
    {
        $source = $this->makeClass('7.º A', '2025/2026');
        $ana = $this->enrol($source, 'Ana Costa', 3);
        $support = $this->makeClass('Apoio', support: true);

        $this->bring($support, $source, [$this->ulidOf($ana)])->assertNotFound();
        $this->actingAs($this->teacher)
            ->getJson("/classes/{$support->ulid}/previous-classes/{$source->ulid}/students")
            ->assertNotFound();

        // A pesquisa de apoio continua a recusar alunos de outros anos.
        $this->actingAs($this->teacher)
            ->getJson("/classes/{$support->ulid}/existing-students?q=ana")
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->assertSame([], $this->activeStudentIdsIn($support));
    }

    #[Test]
    public function an_observer_or_an_archived_target_cannot_bring_students(): void
    {
        $source = $this->makeClass('7.º A', '2025/2026');
        $ana = $this->enrol($source, 'Ana Costa', 3);

        $observerTarget = $this->makeClass('8.º A', role: 'observer');
        $this->bring($observerTarget, $source, [$this->ulidOf($ana)])->assertForbidden();

        $archived = $this->makeClass('8.º B');
        DB::table('classes')->where('id', $archived->id)->update(['archived_at' => now()]);
        $this->bring($archived->fresh(), $source, [$this->ulidOf($ana)])->assertForbidden();

        $stranger = User::factory()->create();
        $target = $this->makeClass('8.º C');
        // Outra pessoa, outra organização: a turma nem existe para ela.
        $this->bring($target, $source, [$this->ulidOf($ana)], $stranger)->assertNotFound();

        $this->assertSame([], $this->activeStudentIdsIn($target));
    }

    #[Test]
    public function an_archived_origin_class_is_fine(): void
    {
        $source = $this->makeClass('7.º A', '2025/2026');
        $ana = $this->enrol($source, 'Ana Costa', 3);
        DB::table('classes')->where('id', $source->id)->update(['archived_at' => now()]);
        $target = $this->makeClass('8.º A');

        $this->bring($target, $source, [$this->ulidOf($ana)])->assertSessionHasNoErrors();

        $this->assertSame([$ana->student_id], $this->activeStudentIdsIn($target));
    }

    #[Test]
    public function an_empty_selection_is_refused(): void
    {
        $source = $this->makeClass('7.º A', '2025/2026');
        $target = $this->makeClass('8.º A');

        $this->bring($target, $source, [])->assertSessionHasErrors('student_ulids');
    }

    #[Test]
    public function the_existing_student_search_is_offered_only_to_a_teacher_who_already_has_students(): void
    {
        $first = $this->makeClass('7.º A');

        // Primeira turma, nenhum aluno em lado nenhum: a pesquisa seria uma caixa vazia.
        $this->actingAs($this->teacher)->get("/classes/{$first->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canReuseStudents', false));

        $this->enrol($first, 'Ana Costa', 3);
        $second = $this->makeClass('7.º B');

        $this->actingAs($this->teacher)->get("/classes/{$second->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canReuseStudents', true));
    }
}
