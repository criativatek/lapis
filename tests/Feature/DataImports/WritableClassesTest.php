<?php

namespace Tests\Feature\DataImports;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\Import\Backup\WritableClasses;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A passagem final do plano (WritableClasses::enforce) sobre linhas que os testes de ponta a ponta não
 * exercitam: âncoras de leitura de uma medida, sumários e assiduidade de uma aula, células de uma grelha e o
 * que depende de uma linha recusada. Só dados fictícios.
 */
class WritableClassesTest extends TestCase
{
    use RefreshDatabase;

    private const string NOT_TAUGHT = 'Não leciona esta turma: não pode restaurar dados para ela.';

    #[Test]
    public function what_lands_in_a_class_the_member_does_not_teach_is_refused_and_so_is_what_hangs_from_it(): void
    {
        [$institution, $head, $teacher, $member] = $this->people();
        [$theirs, $theirEnrollment] = $this->classWith($institution, $teacher, '7.º A');
        [$mine] = $this->classWith($institution, $member, '8.º B');
        [$interventionUlid, $lessonUlid] = $this->recordsIn($institution, $theirs);

        $rows = $this->rows($interventionUlid, $lessonUlid, (string) $theirEnrollment->ulid, (string) $mine->ulid);
        $result = $this->enforce($institution, $member, $rows);

        foreach (['intervention_reading_anchors', 'lesson_summaries', 'lesson_attendances', 'higher_education_grids', 'self_assessments', 'self_assessment_responses'] as $domain) {
            $this->assertSame(['invalid', self::NOT_TAUGHT], [$result[$domain][0]['classification'], $result[$domain][0]['reason']], $domain);
        }
    }

    #[Test]
    public function the_teacher_keeps_the_rows_and_the_head_who_does_not_teach_does_not(): void
    {
        [$institution, $head, $teacher] = $this->people();
        [$theirs, $theirEnrollment] = $this->classWith($institution, $teacher, '7.º A');
        [$interventionUlid, $lessonUlid] = $this->recordsIn($institution, $theirs);
        $rows = $this->rows($interventionUlid, $lessonUlid, (string) $theirEnrollment->ulid, (string) $theirs->ulid);
        // An archived class with nothing to do with these rows: the pass runs, and must not touch them.
        $this->archivedClassIn($institution, $teacher);

        $this->assertSame($rows, $this->enforce($institution, $teacher, $rows));
        $refused = $this->enforce($institution, $head, $rows);
        $this->assertSame(['invalid', self::NOT_TAUGHT], [$refused['lesson_summaries'][0]['classification'], $refused['lesson_summaries'][0]['reason']]);
    }

    #[Test]
    public function a_row_of_another_organization_is_never_located_in_this_one(): void
    {
        [$institution, , $teacher, $member] = $this->people();
        [$theirs, $theirEnrollment] = $this->classWith($institution, $teacher, '7.º A');
        [$interventionUlid, $lessonUlid] = $this->recordsIn($institution, $theirs);
        $rows = $this->rows($interventionUlid, $lessonUlid, (string) $theirEnrollment->ulid, (string) $theirs->ulid);

        // The same ulids, seen from another organization where the member is the head: nothing is located there.
        $other = Organization::factory()->institutional()->create(['owner_id' => $member->id]);
        $other->members()->attach($member, ['joined_at' => now()]);
        // A class refused there, so the pass runs: the ulids of the first organization still locate nothing.
        $this->archivedClassIn($other, $member);

        $this->assertSame($rows, $this->enforce($other, $member, $rows));
    }

    /** @return array{Organization, User, User, User} */
    private function people(): array
    {
        $head = User::factory()->withoutOrganization()->create();
        $institution = Organization::factory()->institutional()->create(['owner_id' => $head->id]);
        $teacher = User::factory()->create();
        $member = User::factory()->create();
        $institution->members()->attach([$head->id => ['joined_at' => now()], $teacher->id => ['joined_at' => now()], $member->id => ['joined_at' => now()]]);

        return [$institution, $head, $teacher, $member];
    }

    /** @return array{SchoolClass, Enrollment} */
    private function classWith(Organization $organization, User $teacher, string $label): array
    {
        return app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $teacher, $label): array {
            $year = AcademicYear::query()->first() ?? AcademicYear::factory()->recycle($organization)->create(['label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31']);
            $class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->id,
                'subject_id' => Subject::factory()->recycle($organization)->create(['name' => 'Disciplina '.$label])->id,
                'label' => $label,
            ]);
            $class->teachers()->attach($teacher, ['role' => 'owner']);
            $enrollment = Enrollment::factory()->recycle($organization)->create([
                'class_id' => $class->id, 'student_id' => Student::factory()->recycle($organization)->create()->id, 'enrolled_on' => '2025-09-01',
            ]);

            return [$class, $enrollment];
        });
    }

    private function archivedClassIn(Organization $organization, User $teacher): void
    {
        [$class] = $this->classWith($organization, $teacher, 'Arquivada '.$organization->id);
        app(CurrentOrganization::class)->runFor($organization, fn () => $class->forceFill(['archived_at' => now()])->save());
    }

    /** @return array{string, string} an existing measure and an existing lesson of the class */
    private function recordsIn(Organization $organization, SchoolClass $class): array
    {
        $interventionUlid = strtolower((string) Str::ulid());
        $lessonUlid = strtolower((string) Str::ulid());
        DB::table('interventions')->insert(['ulid' => $interventionUlid, 'organization_id' => $organization->id, 'class_id' => $class->id, 'title' => 'Medida fictícia', 'started_on' => '2025-10-01']);
        DB::table('lessons')->insert(['ulid' => $lessonUlid, 'organization_id' => $organization->id, 'class_id' => $class->id, 'starts_at' => '2025-10-02 08:30:00']);

        return [$interventionUlid, $lessonUlid];
    }

    /**
     * Rows the plans would leave `new`, as the file names them: an anchor of the measure, a summary and an
     * attendance of the lesson, a grid of a class the member writes with a cell of the colleague's student, and a
     * self-assessment of the colleague's student with one answer.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function rows(string $interventionUlid, string $lessonUlid, string $theirEnrollmentUlid, string $gridClassUlid): array
    {
        $selfAssessment = strtolower((string) Str::ulid());

        return [
            'intervention_reading_anchors' => [['ulid' => strtolower((string) Str::ulid()), 'classification' => 'new', 'reason' => null, 'measure_ulid' => $interventionUlid]],
            'lesson_summaries' => [['ulid' => strtolower((string) Str::ulid()), 'classification' => 'new', 'reason' => null, 'lesson_ulid' => $lessonUlid]],
            'lesson_attendances' => [['ulid' => strtolower((string) Str::ulid()), 'classification' => 'new', 'reason' => null, 'lesson_ulid' => $lessonUlid]],
            'higher_education_grids' => [['ulid' => strtolower((string) Str::ulid()), 'classification' => 'new', 'reason' => null, 'class_ulid' => $gridClassUlid, 'cells' => [['enrollment_ulid' => $theirEnrollmentUlid]]]],
            'self_assessments' => [['ulid' => $selfAssessment, 'classification' => 'new', 'reason' => null, 'enrollment_ulid' => $theirEnrollmentUlid]],
            'self_assessment_responses' => [['classification' => 'new', 'reason' => null, 'self_assessment_ulid' => $selfAssessment]],
        ];
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $rows
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function enforce(Organization $organization, User $actor, array $rows): array
    {
        return app(CurrentOrganization::class)->runFor($organization, fn (): array => (new WritableClasses($organization, $actor))->enforce($rows, $rows, collect(), collect()));
    }
}
