<?php

namespace Tests\Feature\StudentProgress;

use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\HomeworkStatus;
use App\Models\Lesson;
use App\Models\LessonAttendance;
use App\Models\LessonStatus;
use App\Models\Module;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Assessment\Progress\BuildStudentProgress;
use App\Services\Progress\Ai\FollowupContext;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Evidence\Concerns\BuildsFollowupFixtures;
use Tests\Feature\Usage\Concerns\SetsUsageCoverage;
use Tests\TestCase;

/**
 * «Registos neste período» na Evolução do aluno (0.322.0): os cinco indicadores
 * do Panorama da turma, para um aluno, contados pelo mesmo contador — por isso
 * iguais, ao número, aos do Panorama para a mesma janela. Sem classificação, sem
 * ordem por contagem; fora do contexto da IA e da impressão.
 */
class StudentRecordIndicatorsTest extends TestCase
{
    use BuildsFollowupFixtures, RefreshDatabase, SetsUsageCoverage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFollowupFixtures();
    }

    private function page(Enrollment $enrollment, array $query = [], ?SchoolClass $class = null): TestResponse
    {
        $class ??= $this->schoolClass;
        $suffix = $query === [] ? '' : '?'.http_build_query($query);

        return $this->asTeacher()->get("/classes/{$class->ulid}/evolucao/{$enrollment->ulid}{$suffix}");
    }

    /**
     * The DEFERRED prop, loaded the way the browser loads it.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function indicators(Enrollment $enrollment, array $query = [], ?SchoolClass $class = null): array
    {
        $loaded = null;
        $response = $this->page($enrollment, $query, $class)->assertOk();
        $response->assertInertia(function (Assert $page) use (&$loaded): void {
            $page->component('student-progress/Show')->loadDeferredProps(function (Assert $deferred) use (&$loaded): void {
                $loaded = $deferred->toArray()['props']['recordIndicators'] ?? null;
            });
        });
        $this->assertIsArray($loaded);

        return $loaded;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function panoramaRow(Enrollment $enrollment, array $query = []): array
    {
        $panorama = $this->asTeacher()->get('/records?'.http_build_query(['tab' => 'panorama', 'class' => $this->schoolClass->ulid, ...$query]))
            ->assertOk()->inertiaProps('panorama');

        return collect($panorama['rows'])->firstWhere('ulid', $enrollment->ulid);
    }

    private function taughtLesson(string $startsAt, array $absent, array $present = []): Lesson
    {
        $lesson = $this->makeLesson([
            'starts_at' => $startsAt,
            'status' => LessonStatus::Taught,
            'outcome' => 'taught',
            'attendance_recorded_at' => $startsAt,
        ]);

        $this->inTenant($this->organization, function () use ($lesson, $absent, $present): void {
            foreach ([['absent', $absent], ['present', $present]] as [$status, $enrollments]) {
                foreach ($enrollments as $enrollment) {
                    LessonAttendance::create(['lesson_id' => $lesson->id, 'enrollment_id' => $enrollment->id, 'student_id' => $enrollment->student_id, 'status' => $status]);
                }
            }
        });

        return $lesson;
    }

    private function toBase(): void
    {
        $this->inTenant($this->organization, function (): void {
            OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $this->organization->id)->delete();
            OrganizationSubscription::withoutGlobalScope('organization')->create([
                'organization_id' => $this->organization->id,
                'plan_id' => Plan::query()->where('key', 'base')->firstOrFail()->id,
                'status' => SubscriptionStatus::Active,
                'starts_at' => now()->subMonth(),
            ]);
        });
        app(Entitlements::class)->flush();
    }

    /** Ana: 1 TPC, 2 atrasos, 1 incidente e 1 falta no 1.º período; mais registos fora dele. */
    private function ana(): Enrollment
    {
        $ana = $this->enroll('Ana Costa', ['class_number' => 1]);
        $rui = $this->enroll('Rui Sousa', ['class_number' => 2]);

        $this->record($ana, EvidenceKind::Homework, '2026-10-01', HomeworkStatus::NotDone);
        $this->record($ana, EvidenceKind::Homework, '2026-10-02', HomeworkStatus::Done);
        $this->record($ana, EvidenceKind::Lateness, '2026-10-05');
        $this->record($ana, EvidenceKind::Lateness, '2026-10-06');
        $this->record($ana, EvidenceKind::Incident, '2026-10-07');
        // 2.º período e depois do ano: só o modo «Ano letivo» conta o primeiro.
        $this->record($ana, EvidenceKind::Lateness, '2027-02-10');
        $this->record($ana, EvidenceKind::MissingMaterial, '2027-02-11');
        // Do Rui: nunca do Ana.
        $this->record($rui, EvidenceKind::Incident, '2026-10-08');
        $this->taughtLesson('2026-10-08 08:30:00', [$ana], [$rui]);

        return $ana;
    }

    #[Test]
    public function the_counts_are_the_panoramas_for_the_same_student_and_window(): void
    {
        $ana = $this->ana();

        foreach ([[], ['mode' => 'year'], ['mode' => 'range', 'from' => '2026-10-02', 'to' => '2026-10-06'], ['mode' => 'period', 'period' => $this->secondPeriod->ulid]] as $window) {
            $row = $this->panoramaRow($ana, $window);
            $prefixed = [];
            foreach ($window as $key => $value) {
                $prefixed['reg_'.$key] = $value;
            }
            $card = $this->indicators($ana, $prefixed);

            foreach (['homework_not_done', 'missing_material', 'lateness', 'incidents', 'absences'] as $key) {
                $this->assertSame($row['counts'][$key], $card['indicators'][$key]['count'], "{$key} em ".json_encode($window));
                $this->assertSame($row['missing'][$key] ?? 'ok', $card['indicators'][$key]['state'], "{$key} em ".json_encode($window));
            }
            $this->assertSame($row['absence_days'], $card['absence_days']);
        }
    }

    #[Test]
    public function the_default_window_is_the_period_in_course_and_the_numbers_are_the_known_ones(): void
    {
        $card = $this->indicators($this->ana());

        $this->assertSame('period', $card['window']['mode']);
        $this->assertTrue($card['window']['is_current']);
        $this->assertSame($this->firstPeriod->ulid, $card['window']['period']);
        $this->assertSame(1, $card['indicators']['homework_not_done']['count']);
        $this->assertSame(0, $card['indicators']['missing_material']['count']);
        $this->assertSame(2, $card['indicators']['lateness']['count']);
        $this->assertSame(1, $card['indicators']['incidents']['count']);
        $this->assertSame(1, $card['indicators']['absences']['count']);
        $this->assertSame(1, $card['absence_days']);
        $this->assertNull($card['indicators']['missing_material']['href']);
        $this->assertStringContainsString('case_category=lateness', $card['indicators']['lateness']['href']);
        $this->assertStringContainsString('case_student='.Enrollment::query()->where('class_number', 1)->firstOrFail()->ulid, $card['indicators']['lateness']['href']);
        $this->assertStringContainsString('tab=panorama', $card['links']['panorama']);
    }

    #[Test]
    public function the_whole_academic_year_is_a_window_of_its_own(): void
    {
        $card = $this->indicators($this->ana(), ['reg_mode' => 'year']);

        $this->assertSame('year', $card['window']['mode']);
        $this->assertSame(3, $card['indicators']['lateness']['count']);
        $this->assertSame(1, $card['indicators']['missing_material']['count']);
        $this->assertStringContainsString('mode=year', $card['indicators']['lateness']['href']);
        $this->assertStringContainsString('Ano letivo', (string) $card['window']['label']);
    }

    #[Test]
    public function the_pages_own_period_parameter_is_neither_read_nor_changed(): void
    {
        $ana = $this->ana();
        $other = $this->secondPeriod->ulid;

        // `period` is the assessment's: it must not move the records window.
        $card = $this->indicators($ana, ['period' => $other]);
        $this->assertSame($this->firstPeriod->ulid, $card['window']['period']);

        $card = $this->indicators($ana, ['reg_period' => $other]);
        $this->assertSame($other, $card['window']['period']);
        $this->assertSame(1, $card['indicators']['lateness']['count']);

        // The deferred request refuses a period the year does not have.
        $page = $this->page($ana)->inertiaPage();
        $this->asTeacher()->get("/classes/{$this->schoolClass->ulid}/evolucao/{$ana->ulid}?reg_period=01hzzzzzzzzzzzzzzzzzzzzzzz", [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => $page['version'],
            'X-Inertia-Partial-Component' => 'student-progress/Show',
            'X-Inertia-Partial-Data' => 'recordIndicators',
        ])->assertNotFound();
    }

    #[Test]
    public function without_a_current_period_it_asks_for_a_choice_instead_of_assuming_one(): void
    {
        $ana = $this->ana();
        $this->travelTo(Carbon::parse('2026-12-21 10:00:00', 'Europe/Lisbon'));

        $card = $this->indicators($ana);

        $this->assertTrue($card['window']['needs_window']);
        $this->assertNull($card['window']['period']);
        $this->assertNull($card['indicators']);

        $this->assertNotNull($this->indicators($ana, ['reg_mode' => 'year'])['indicators']);
        $this->assertNull($this->indicators($ana, ['reg_mode' => 'range', 'reg_from' => '2026-10-10', 'reg_to' => '2026-10-01'])['indicators']);
    }

    #[Test]
    public function no_information_is_said_apart_from_zero(): void
    {
        $ana = $this->enroll('Ana Costa', ['class_number' => 1]);

        // Nothing marked, nothing attendance: «sem informação» — but lateness, material and incidents are zero.
        $card = $this->indicators($ana);
        $this->assertSame('no_data', $card['indicators']['homework_not_done']['state']);
        $this->assertNull($card['indicators']['homework_not_done']['count']);
        $this->assertSame('no_data', $card['indicators']['absences']['state']);
        $this->assertSame('ok', $card['indicators']['lateness']['state']);
        $this->assertSame(0, $card['indicators']['lateness']['count']);

        $this->record($ana, EvidenceKind::Homework, '2026-10-01', HomeworkStatus::Done);
        $this->taughtLesson('2026-10-08 08:30:00', [], [$ana]);

        $card = $this->indicators($ana);
        $this->assertSame(0, $card['indicators']['homework_not_done']['count']);
        $this->assertSame('ok', $card['indicators']['homework_not_done']['state']);
        $this->assertSame(0, $card['indicators']['absences']['count']);
    }

    #[Test]
    public function a_student_out_of_the_class_for_the_whole_window_has_no_information_not_zero(): void
    {
        $left = $this->enroll('Rui Sousa', ['class_number' => 2, 'enrolled_on' => '2026-09-01', 'left_on' => '2026-09-10', 'status' => 'left']);

        $card = $this->indicators($left);

        $this->assertSame('outside', $card['indicators']['lateness']['state']);
        $this->assertNull($card['indicators']['lateness']['count']);
    }

    #[Test]
    public function without_the_lessons_module_absences_do_not_apply_and_without_records_there_is_no_card(): void
    {
        $ana = $this->ana();
        $this->toBase();

        // Base has records and no lessons.
        $card = $this->indicators($ana);
        $this->assertSame('not_applicable', $card['indicators']['absences']['state']);
        $this->assertNull($card['indicators']['absences']['count']);
        $this->assertSame(2, $card['indicators']['lateness']['count']);
        $this->assertTrue($this->page($ana)->inertiaProps('recordIndicatorsAvailable'));

        // No access to the records module at all: no card, no prop, nothing deferred.
        $this->inTenant($this->organization, function (): void {
            OrganizationModuleOverride::withoutGlobalScope('organization')->create([
                'organization_id' => $this->organization->id,
                'module_id' => Module::query()->where('key', 'records')->firstOrFail()->id,
                'enabled' => false,
            ]);
        });
        app(Entitlements::class)->flush();

        $response = $this->page($ana)->assertOk();
        $this->assertNull($response->inertiaProps('recordIndicatorsAvailable'));
        $this->assertNull($response->inertiaProps('recordIndicators'));
        $response->assertInertia(fn (Assert $page) => $page->missing('recordIndicators')->missing('recordIndicatorsAvailable'));
    }

    #[Test]
    public function another_class_a_class_not_taught_and_another_organization_are_not_found(): void
    {
        $ana = $this->ana();
        $other = $this->secondClass();
        $outsider = $this->enroll('Bia Reis', ['class_number' => 1], $other);

        // An enrolment of another class under this class's URL.
        $this->asTeacher()->get("/classes/{$this->schoolClass->ulid}/evolucao/{$outsider->ulid}")->assertNotFound();

        $colleague = $this->colleagueTeaching();
        $foreign = $this->inTenant($this->organization, function () use ($colleague): SchoolClass {
            $class = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $this->schoolClass->academic_year_id,
                'subject_id' => Subject::factory()->recycle($this->organization)->create()->id,
            ]);
            $class->teachers()->attach($colleague, ['role' => 'owner']);

            return $class;
        });
        $theirs = $this->enroll('Eva Lima', ['class_number' => 1], $foreign);
        $this->page($theirs, [], $foreign)->assertForbidden();

        $stranger = User::factory()->create();
        $this->actingAs($stranger)->withSession(['organization_id' => $stranger->personalOrganization()->id])
            ->get("/classes/{$this->schoolClass->ulid}/evolucao/{$ana->ulid}")
            ->assertNotFound();
    }

    #[Test]
    public function the_existing_records_section_the_ai_context_and_the_print_are_unchanged(): void
    {
        $ana = $this->ana();

        $plain = $this->page($ana)->assertOk()->inertiaProps('records');
        $inYear = $this->page($ana, ['reg_mode' => 'year'])->assertOk()->inertiaProps('records');

        // Every record of the enrolment, with no window: the card's window never reaches it.
        $this->assertEquals($plain, $inYear);
        $this->assertSame(7, $plain['total']);

        $progress = app(BuildStudentProgress::class)->for($this->schoolClass, $ana, null);
        $this->assertArrayNotHasKey('recordIndicators', $progress);
        $this->assertEquals($plain, $progress['records']);
        $context = json_encode(FollowupContext::build($progress, [], [], 'Português', null), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('recordIndicators', $context);
        $this->assertStringNotContainsString('reg_', $context);

        $print = $this->asTeacher()->get("/classes/{$this->schoolClass->ulid}/evolucao/{$ana->ulid}/imprimir")->assertOk();
        $this->assertNull($print->inertiaProps('recordIndicators'));
        $this->assertNull($print->inertiaProps('recordIndicatorsAvailable'));
    }

    #[Test]
    public function the_card_adds_no_query_to_the_page_itself(): void
    {
        $ana = $this->ana();
        $count = function () use ($ana): int {
            $queries = 0;
            DB::listen(function ($query) use (&$queries): void {
                if (! str_contains($query->sql, 'usage_events') && ! str_contains($query->sql, 'usage_collection_periods')) {
                    $queries++;
                }
            });
            $this->page($ana)->assertOk();

            return $queries;
        };

        $this->assertLessThan(120, $count());
    }
}
