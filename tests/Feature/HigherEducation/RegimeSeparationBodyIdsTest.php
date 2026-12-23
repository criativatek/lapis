<?php

namespace Tests\Feature\HigherEducation;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\LessonSequence;
use App\Models\Organization;
use App\Models\RecordFollowupCategory;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * Todas as rotas da escola que recebem o id (ou ulid) de uma turma ou inscrição NO CORPO do pedido:
 * a escola passa, o superior é recusado e, na recusa, nenhuma tabela muda. Mais o DELETE de relatórios
 * do superior, o `derive` e a listagem. Dados fictícios.
 */
class RegimeSeparationBodyIdsTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private Organization $organization;

    private User $head;

    private User $teacher;

    private User $colleague;

    private SchoolClass $schoolClass;

    private SchoolClass $unit;

    private Student $student;

    private Enrollment $schoolEnrollment;

    private Enrollment $unitEnrollment;

    private AcademicYear $higherYear;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Corpo');
        $this->teacher = $this->plainUser('Docente Corpo');
        $this->colleague = $this->plainUser('Colega Corpo');
        $this->organization = $this->institution($this->head, [$this->teacher, $this->colleague]);
        $this->schoolClass = $this->makeClass($this->organization, '8.º Corpo', [$this->teacher->id => 'owner']);
        $this->unit = $this->inTenant($this->organization, function (): SchoolClass {
            $this->higherYear = AcademicYear::factory()->recycle($this->organization)->create([
                'label' => '2026/2027 · Instituto Corpo', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'education_level' => EducationLevel::Higher,
            ]);
            $unit = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $this->higherYear->id, 'subject_id' => Subject::factory()->recycle($this->organization)->create()->id, 'label' => 'UC Corpo', 'grade_level' => null,
            ]);
            $unit->teachers()->attach($this->teacher->id, ['role' => 'owner']);

            return $unit;
        });
        $this->student = $this->enrolled($this->organization, $this->schoolClass, 'Estudante Fictício Corpo', number: 2);
        $this->inTenant($this->organization, function (): void {
            $this->schoolEnrollment = Enrollment::query()->where('class_id', $this->schoolClass->id)->sole();
            $this->unitEnrollment = Enrollment::factory()->recycle($this->organization)->create(['class_id' => $this->unit->id, 'student_id' => $this->student->id, 'status' => 'active']);
        });
    }

    /** @return array<string, int> */
    private function snapshot(): array
    {
        $counts = [];

        // Só as tabelas da base de dados do teste: em MySQL, a listagem traz também as de
        // outras bases do mesmo servidor (que aqui não existem).
        $schema = DB::connection()->getDriverName() === 'mysql' ? DB::connection()->getDatabaseName() : null;
        foreach (Schema::getTables($schema) as $tableInfo) {
            $name = $tableInfo['name'];
            $counts[$name] = DB::table($name)->count();
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $unitBody
     * @param  array<string, mixed>  $schoolBody
     */
    private function bothWays(string $method, string $uri, string $key, array $unitBody, array $schoolBody, ?int $refusalStatus = null): void
    {
        $before = $this->snapshot();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $refused = $this->actAs($this->teacher, $this->organization)->{$method}($uri, $unitBody);
        $writes = $this->writesSince();
        DB::disableQueryLog();
        if ($refusalStatus !== null) {
            $refused->assertStatus($refusalStatus);
        } else {
            in_array($refused->getStatusCode(), [403, 404], true) ? $this->addToAssertionCount(1) : $refused->assertInvalid([$key]);
        }
        $this->assertSame($before, $this->snapshot(), "Nada pode ser gravado quando {$uri} recusa a UC.");
        $this->assertSame([], $writes, "{$uri} executou escritas ao recusar a UC (um UPDATE não muda contagens).");

        $this->actAs($this->teacher, $this->organization)->{$method}($uri, $schoolBody)->assertValid([$key]);
    }

    /**
     * As escritas (INSERT/UPDATE/DELETE) feitas durante o pedido, sem as tabelas técnicas da sessão e da cache.
     *
     * @return list<string>
     */
    private function writesSince(): array
    {
        $ignored = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];

        return array_values(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $sql): bool => preg_match('/^\s*(insert into|update|delete from)\s+[`"]?(\w+)[`"]?/i', $sql, $match) === 1 && ! in_array(strtolower($match[2]), $ignored, true),
        ));
    }

    private function sequence(): LessonSequence
    {
        return $this->inTenant($this->organization, fn () => LessonSequence::query()->create([
            'user_id' => $this->teacher->id, 'subject_id' => $this->schoolClass->subject_id, 'academic_year_id' => $this->schoolClass->academic_year_id, 'grade_level' => null, 'name' => 'Sequência fictícia',
        ]));
    }

    #[Test]
    public function the_lesson_and_timetable_routes_with_a_class_in_the_body(): void
    {
        $slot = fn (int $classId): array => ['class_id' => $classId, 'day_of_week' => 2, 'starts_at' => '10:00', 'ends_at' => '10:50'];

        // A autorização do pedido não encontra a UC entre as turmas da escola: 403, sempre (nunca um 404 ou um 422).
        $this->bothWays('post', '/lesson-slots', 'class_id', $slot($this->unit->id), $slot($this->schoolClass->id), 403);

        $row = fn (int $classId): array => ['rows' => [['class_id' => $classId, 'day_of_week' => 2, 'starts_at' => '10:00', 'ends_at' => '10:50', 'include' => true]]];
        $this->bothWays('post', '/timetable-imports/confirm', 'rows.0.class_id', $row($this->unit->id), $row($this->schoolClass->id));

        $sequence = $this->sequence();
        $apply = fn (int $classId): array => ['class_id' => $classId, 'from' => '2026-10-20', 'plan_token' => str_repeat('a', 64)];
        $this->bothWays('post', "/lessons/sequences/{$sequence->ulid}/preview", 'class_id', $apply($this->unit->id), $apply($this->schoolClass->id));
        $this->bothWays('post', "/lessons/sequences/{$sequence->ulid}/apply", 'class_id', $apply($this->unit->id), $apply($this->schoolClass->id));
    }

    #[Test]
    public function inserting_a_lesson_is_refused_on_a_unit_and_saves_nothing(): void
    {
        foreach (['/lessons/insert/preview', '/lessons/insert'] as $uri) {
            $this->bothWays('post', $uri, 'class', ['class' => $this->unit->ulid, 'insert_at' => '2026-10-20'], ['class' => $this->schoolClass->ulid, 'insert_at' => '2026-10-20']);
        }
    }

    #[Test]
    public function the_subject_participation_routes_with_an_enrolment_in_the_body(): void
    {
        $mark = fn (int $enrollmentId): array => ['enrollment_id' => $enrollmentId, 'effective_from' => '2026-10-20', 'reason' => 'other'];
        $base = "/classes/{$this->schoolClass->ulid}";

        $this->bothWays('post', "{$base}/participations", 'enrollment_id', $mark($this->unitEnrollment->id), $mark($this->schoolEnrollment->id));
        $this->bothWays('post', "{$base}/participations/reactivations", 'enrollment_id', ['enrollment_id' => $this->unitEnrollment->id, 'effective_from' => '2026-10-20'], ['enrollment_id' => $this->schoolEnrollment->id, 'effective_from' => '2026-10-20']);
        $this->bothWays('post', "{$base}/external-results", 'enrollment_id', ['enrollment_id' => $this->unitEnrollment->id], ['enrollment_id' => $this->schoolEnrollment->id]);
    }

    #[Test]
    public function the_class_group_routes_with_enrolments_in_the_body(): void
    {
        $base = "/classes/{$this->schoolClass->ulid}/groups";

        $this->bothWays('post', "{$base}/assignments", 'assignments.0.enrollment_id', ['assignments' => [['enrollment_id' => $this->unitEnrollment->id, 'class_group_id' => null]], 'effective_from' => '2026-10-20'], ['assignments' => [['enrollment_id' => $this->schoolEnrollment->id, 'class_group_id' => null]], 'effective_from' => '2026-10-20']);
        $this->bothWays('post', "{$base}/moves", 'enrollment_id', ['enrollment_id' => $this->unitEnrollment->id, 'effective_from' => '2026-10-20'], ['enrollment_id' => $this->schoolEnrollment->id, 'effective_from' => '2026-10-20']);
        $this->bothWays('post', "{$base}/swaps", 'first_enrollment_id', ['first_enrollment_id' => $this->unitEnrollment->id, 'second_enrollment_id' => $this->unitEnrollment->id, 'effective_from' => '2026-10-20'], ['first_enrollment_id' => $this->schoolEnrollment->id, 'second_enrollment_id' => $this->schoolEnrollment->id, 'effective_from' => '2026-10-20']);
    }

    #[Test]
    public function the_correction_import_refuses_a_unit(): void
    {
        $file = fn () => UploadedFile::fake()->createWithContent('correcao.csv', "a,b\n1,2\n");

        $before = $this->snapshot();
        $this->actAs($this->teacher, $this->organization)->post('/imports/correction', ['class_id' => $this->unit->id, 'source' => 'plickers', 'file' => $file()])->assertSessionHasErrors('class_id');
        $this->assertSame($before, $this->snapshot());

        $this->actAs($this->teacher, $this->organization)->post('/imports/correction', ['class_id' => $this->schoolClass->id, 'source' => 'plickers', 'file' => $file()])->assertSessionDoesntHaveErrors('class_id');
    }

    #[Test]
    public function the_record_followup_confirmation_refuses_a_unit_and_saves_nothing(): void
    {
        $period = $this->inTenant($this->organization, fn () => AcademicPeriod::factory()->recycle($this->organization)->create(['academic_year_id' => $this->schoolClass->academic_year_id]));
        $unitPeriod = $this->inTenant($this->organization, fn () => AcademicPeriod::factory()->recycle($this->organization)->create(['academic_year_id' => $this->higherYear->id]));
        $body = fn (SchoolClass $class, Enrollment $enrollment): array => ['class' => $class->ulid, 'student' => $enrollment->ulid, 'category' => RecordFollowupCategory::cases()[0]->value, 'period' => $class->is($this->unit) ? $unitPeriod->ulid : $period->ulid, 'occurrences' => []];

        $before = $this->snapshot();
        $this->actAs($this->teacher, $this->organization)->post('/records/acompanhamento/confirmacoes', $body($this->unit, $this->unitEnrollment))->assertNotFound();
        $this->assertSame($before, $this->snapshot());

        $this->actAs($this->teacher, $this->organization)->post('/records/acompanhamento/confirmacoes', $body($this->schoolClass, $this->schoolEnrollment))->assertRedirect();
    }

    #[Test]
    public function derive_and_the_listing_follow_the_school_regime(): void
    {
        $report = $this->inTenant($this->organization, fn () => Report::factory()->recycle($this->organization)->records()->create(['created_by' => $this->teacher->id, 'academic_year_id' => $this->schoolClass->academic_year_id]));
        $unitPeriod = $this->inTenant($this->organization, fn () => AcademicPeriod::factory()->recycle($this->organization)->create(['academic_year_id' => $this->higherYear->id]));

        $before = $this->snapshot();
        $this->actAs($this->teacher, $this->organization)->post("/reports/{$report->ulid}/derivar", ['academic_period_id' => $unitPeriod->id])->assertSessionHasErrors('academic_period_id');
        $this->assertSame($before, $this->snapshot());

        // R5: um relatório sem turma, com ano do superior (importado), não aparece na lista.
        $this->inTenant($this->organization, fn () => Report::factory()->recycle($this->organization)->records()->create(['created_by' => $this->teacher->id, 'academic_year_id' => $this->higherYear->id]));
        $this->actAs($this->teacher, $this->organization)->get('/reports')->assertInertia(fn ($page) => $page->has('reports', 1));
    }

    #[Test]
    public function an_incoherent_year_and_class_pair_counts_as_higher_education(): void
    {
        $report = $this->inTenant($this->organization, fn () => Report::factory()->recycle($this->organization)->create([
            'class_id' => $this->unit->id, 'academic_year_id' => $this->schoolClass->academic_year_id, 'created_by' => $this->teacher->id,
        ]));

        $this->assertTrue($this->inTenant($this->organization, fn () => $report->fresh()->isHigherEducation()));
        $this->actAs($this->teacher, $this->organization)->get("/reports/{$report->ulid}")->assertForbidden();
    }

    #[Test]
    public function only_the_author_deletes_a_draft_higher_education_report_and_a_finalized_one_stays(): void
    {
        $draft = $this->inTenant($this->organization, fn () => Report::factory()->recycle($this->organization)->create(['class_id' => $this->unit->id, 'created_by' => $this->teacher->id]));
        $other = $this->inTenant($this->organization, fn () => Report::factory()->recycle($this->organization)->create(['class_id' => $this->unit->id, 'created_by' => $this->teacher->id]));
        $finalized = $this->inTenant($this->organization, fn () => Report::factory()->recycle($this->organization)->finalized()->create(['class_id' => $this->unit->id, 'created_by' => $this->teacher->id]));
        $exists = fn (Report $report): bool => $this->inTenant($this->organization, fn () => Report::query()->whereKey($report->id)->exists());

        $this->actAs($this->colleague, $this->organization)->delete("/reports/{$other->ulid}")->assertStatus(403);
        $this->assertTrue($exists($other));

        $this->actAs($this->teacher, $this->organization)->delete("/reports/{$finalized->ulid}")->assertStatus(403);
        $this->assertTrue($exists($finalized));

        $this->actAs($this->teacher, $this->organization)->delete("/reports/{$draft->ulid}")->assertRedirect();
        $this->assertFalse($exists($draft));
        $this->assertTrue($exists($other));
    }
}
