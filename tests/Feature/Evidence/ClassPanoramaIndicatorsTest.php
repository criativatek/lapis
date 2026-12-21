<?php

namespace Tests\Feature\Evidence;

use App\Models\AcademicYear;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\HomeworkStatus;
use App\Models\Lesson;
use App\Models\LessonAttendance;
use App\Models\LessonStatus;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\RecordFollowupCase;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Evidence\Followup\AssessmentPeriodTimeline;
use App\Services\Evidence\Followup\FollowupWindow;
use App\Services\Evidence\Followup\RecordFollowupCounter;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Evidence\Concerns\BuildsFollowupFixtures;
use Tests\Feature\Usage\Concerns\SetsUsageCoverage;
use Tests\TestCase;

/**
 * The panorama's strip of indicators (0.321.0): the disciplinary incidents
 * counted by the same counter — and never a follow-up category — the distinct
 * students behind each number, the whole-year window, and «sem informação»
 * said apart from «0».
 */
class ClassPanoramaIndicatorsTest extends TestCase
{
    use BuildsFollowupFixtures, RefreshDatabase, SetsUsageCoverage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFollowupFixtures();
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function records(array $query = []): TestResponse
    {
        return $this->asTeacher()->get('/records?'.http_build_query($query));
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function panorama(array $query = []): array
    {
        $panorama = $this->records(['tab' => 'panorama', 'class' => $this->schoolClass->ulid, ...$query])->assertOk()->inertiaProps('panorama');
        $this->assertIsArray($panorama);

        return $panorama;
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

    #[Test]
    public function incidents_are_counted_per_student_inside_the_window_by_the_same_counter(): void
    {
        $ana = $this->enroll('Ana Costa', ['class_number' => 1]);
        $rui = $this->enroll('Rui Sousa', ['class_number' => 2]);
        $eva = $this->enroll('Eva Lima', ['class_number' => 3]);

        $this->record($ana, EvidenceKind::Incident, '2026-10-01');
        $this->record($ana, EvidenceKind::Incident, '2026-10-01');
        $this->record($rui, EvidenceKind::Incident, '2026-12-16');
        // Outside the period (the second one) and class-wide: not Ana's, not counted.
        $this->record($rui, EvidenceKind::Incident, '2027-01-10');
        $this->inTenant($this->organization, fn () => EvidenceRecord::create([
            'class_id' => $this->schoolClass->id, 'enrollment_id' => null, 'occurred_at' => '2026-10-02',
            'kind' => EvidenceKind::Incident->value, 'description' => '', 'created_by' => $this->teacher->id,
        ]));
        // Another kind is not an incident.
        $this->record($eva, EvidenceKind::Note, '2026-10-03');

        $panorama = $this->panorama();
        $rows = collect($panorama['rows'])->keyBy('ulid');

        $this->assertSame(2, $rows[$ana->ulid]['counts']['incidents']);
        $this->assertSame(1, $rows[$rui->ulid]['counts']['incidents']);
        $this->assertSame(0, $rows[$eva->ulid]['counts']['incidents']);
        $this->assertTrue($rows[$ana->ulid]['has_occurrences']);
        $this->assertFalse($rows[$eva->ulid]['has_occurrences']);
        $this->assertSame(3, $panorama['totals']['incidents']);
        $this->assertSame(['occurrences' => 3, 'students' => 2, 'state' => 'ok'], $panorama['indicators']['incidents']);

        // The counter is the one source: the same number straight from it.
        $counter = app(RecordFollowupCounter::class);
        $window = FollowupWindow::forPeriod($this->firstPeriod, AssessmentPeriodTimeline::forYear($this->schoolClass->academic_year_id));
        $this->assertSame(3, $this->inTenant($this->organization, fn () => $counter->indicatorOccurrences([$this->schoolClass->id], $window)->where('evidence_records.kind', 'incident')->count()));
    }

    #[Test]
    public function an_indicator_counts_distinct_students_not_rows(): void
    {
        $ana = $this->enroll('Ana Costa', ['class_number' => 1]);
        $rui = $this->enroll('Rui Sousa', ['class_number' => 2]);
        $this->enroll('Eva Lima', ['class_number' => 3]);

        foreach (['2026-10-01', '2026-10-02', '2026-10-05'] as $date) {
            $this->record($ana, EvidenceKind::Lateness, $date);
        }
        $this->record($rui, EvidenceKind::Lateness, '2026-10-06');
        $this->record($rui, EvidenceKind::MissingMaterial, '2026-10-06');

        $indicators = $this->panorama()['indicators'];

        $this->assertSame(['occurrences' => 4, 'students' => 2, 'state' => 'ok'], $indicators['lateness']);
        $this->assertSame(['occurrences' => 1, 'students' => 1, 'state' => 'ok'], $indicators['missing_material']);
        $this->assertSame(['occurrences' => 0, 'students' => 0, 'state' => 'ok'], $indicators['incidents']);
    }

    #[Test]
    public function an_incident_never_becomes_a_case_an_alert_a_status_or_a_message(): void
    {
        $ana = $this->enroll('Ana Costa', ['class_number' => 1]);

        foreach (['2026-10-01', '2026-10-02', '2026-10-05', '2026-10-06'] as $date) {
            $this->record($ana, EvidenceKind::Incident, $date);
        }

        $panorama = $this->panorama();
        $row = $panorama['rows'][0];

        $this->assertSame(4, $row['counts']['incidents']);
        $this->assertArrayNotHasKey('incidents', $row['statuses']);
        $this->assertSame(0, RecordFollowupCase::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, $this->alertCount());

        $search = $this->records(['tab' => 'search', 'class' => $this->schoolClass->ulid])->assertOk();
        $this->assertNotContains('incidents', collect($search->inertiaProps('tiles'))->pluck('category')->all());
        $this->assertSame([], $search->inertiaProps('alerts'));

        // The category list refuses incidents as a follow-up view.
        $this->records(['tab' => 'search', 'class' => $this->schoolClass->ulid, 'view' => 'incidents'])->assertOk();
    }

    #[Test]
    public function the_incident_detail_lists_dates_and_descriptions_without_any_inovar_action(): void
    {
        $ana = $this->enroll('Ana Costa', ['class_number' => 1]);
        $rui = $this->enroll('Rui Sousa', ['class_number' => 2]);
        $first = $this->record($ana, EvidenceKind::Incident, '2026-10-05');
        $this->inTenant($this->organization, fn () => $first->update(['description' => 'Interrompeu a aula']));
        $this->record($ana, EvidenceKind::Incident, '2026-10-01');
        $this->record($rui, EvidenceKind::Incident, '2026-10-02');

        $detail = $this->records([
            'tab' => 'panorama', 'class' => $this->schoolClass->ulid,
            'case_class' => $this->schoolClass->ulid, 'case_student' => $ana->ulid, 'case_category' => 'incidents',
        ])->assertOk()->inertiaProps('openCase');

        $this->assertSame('incidents', $detail['kind']);
        $this->assertSame(2, $detail['count']);
        $this->assertSame(['2026-10-01', '2026-10-05'], array_column($detail['incidents'], 'date'));
        $this->assertSame('Interrompeu a aula', $detail['incidents'][1]['description']);
        $this->assertSame('Ocorrência disciplinar', $detail['category_label']);
        foreach (['message', 'confirmation', 'can_confirm', 'status', 'history'] as $key) {
            $this->assertArrayNotHasKey($key, $detail);
        }
    }

    #[Test]
    public function the_whole_academic_year_is_a_window_of_its_own_and_a_plain_consultation(): void
    {
        $ana = $this->enroll('Ana Costa', ['class_number' => 1]);
        $this->record($ana, EvidenceKind::Incident, '2026-09-20');
        $this->record($ana, EvidenceKind::Incident, '2027-02-10');
        $this->record($ana, EvidenceKind::Lateness, '2027-05-10');
        $this->record($ana, EvidenceKind::Homework, '2027-06-10', HomeworkStatus::NotDone);
        // Outside the year (it ends on 30/06/2027): never counted.
        $this->record($ana, EvidenceKind::Lateness, '2027-07-10');

        $this->assertSame(1, $this->panorama()['totals']['incidents']);

        $response = $this->records(['tab' => 'panorama', 'class' => $this->schoolClass->ulid, 'mode' => 'year'])->assertOk();
        $panorama = $response->inertiaProps('panorama');

        $this->assertSame('year', $response->inertiaProps('filters.mode'));
        $this->assertSame(2, $panorama['totals']['incidents']);
        $this->assertSame(1, $panorama['totals']['lateness']);
        $this->assertSame(1, $panorama['totals']['homework_not_done']);
        $this->assertFalse($panorama['meta']['is_period']);
        $this->assertNull($panorama['rows'][0]['statuses']['lateness']);
        $this->assertStringContainsString('Ano letivo', (string) $response->inertiaProps('context.window_label'));
        $this->assertStringContainsString('01/09/2026 a 30/06/2027', (string) $response->inertiaProps('context.window_label'));

        // The search takes the same window.
        $search = $this->records(['tab' => 'search', 'class' => $this->schoolClass->ulid, 'mode' => 'year', 'searched' => '1', 'kind' => 'incident'])->assertOk();
        $this->assertSame(2, $search->inertiaProps('results.total'));
    }

    #[Test]
    public function in_the_whole_year_a_student_enrolled_on_the_first_day_of_the_first_period_is_not_partial(): void
    {
        // O ano começa a 01/09 e o 1.º período a 14/09: quem entra a 14/09 está lá desde o início.
        $this->enroll('Ana Costa', ['class_number' => 1, 'enrolled_on' => '2026-09-14']);
        $this->enroll('Bruno Dias', ['class_number' => 2, 'enrolled_on' => '2026-10-05']);

        $rows = collect($this->records(['tab' => 'panorama', 'class' => $this->schoolClass->ulid, 'mode' => 'year'])
            ->assertOk()->inertiaProps('panorama.rows'))->keyBy('name');

        $this->assertFalse($rows['Ana Costa']['partial']);
        $this->assertTrue($rows['Bruno Dias']['partial']);
    }

    #[Test]
    public function without_a_current_period_the_panorama_waits_for_a_choice_and_the_year_is_still_offered(): void
    {
        $this->enroll('Ana Costa', ['class_number' => 1]);
        $this->travelTo(Carbon::parse('2026-12-21 10:00:00', 'Europe/Lisbon'));

        $response = $this->records(['tab' => 'panorama', 'class' => $this->schoolClass->ulid])->assertOk();
        $this->assertNull($response->inertiaProps('panorama'));
        $this->assertTrue($response->inertiaProps('context.needs_window'));

        $this->assertNotNull($this->records(['tab' => 'panorama', 'class' => $this->schoolClass->ulid, 'mode' => 'year'])->inertiaProps('panorama'));
    }

    #[Test]
    public function no_information_is_said_apart_from_zero_for_the_whole_class(): void
    {
        $ana = $this->enroll('Ana Costa', ['class_number' => 1]);
        $this->enroll('Rui Sousa', ['class_number' => 2]);

        // Nothing homework, nothing attendance: «sem informação», never «0».
        $indicators = $this->panorama()['indicators'];
        $this->assertSame('no_data', $indicators['homework_not_done']['state']);
        $this->assertSame('no_data', $indicators['absences']['state']);
        // Lateness, material and incidents are written when they happen: zero is zero.
        $this->assertSame('ok', $indicators['lateness']['state']);
        $this->assertSame('ok', $indicators['incidents']['state']);

        $this->record($ana, EvidenceKind::Homework, '2026-10-01', HomeworkStatus::Done);
        $this->taughtLesson('2026-10-08 08:30:00', [], [$ana]);

        $indicators = $this->panorama()['indicators'];
        $this->assertSame(['occurrences' => 0, 'students' => 0, 'state' => 'ok'], $indicators['homework_not_done']);
        $this->assertSame(['occurrences' => 0, 'students' => 0, 'state' => 'ok'], $indicators['absences']);

        // Without the lessons module the attendance does not apply.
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

        $this->assertSame('not_applicable', $this->panorama()['indicators']['absences']['state']);
    }

    #[Test]
    public function a_student_out_of_the_class_for_the_whole_window_has_no_information_not_zero(): void
    {
        $left = $this->enroll('Rui Sousa', ['class_number' => 2, 'enrolled_on' => '2026-09-01', 'left_on' => '2026-09-10', 'status' => 'left']);
        $this->enroll('Ana Costa', ['class_number' => 1]);
        // Something counted keeps the student in the table: only what is zero is «sem informação».
        $this->record($left, EvidenceKind::Incident, '2026-09-20');

        $row = collect($this->panorama()['rows'])->firstWhere('ulid', $left->ulid);

        $this->assertSame(1, $row['counts']['incidents']);
        $this->assertNull($row['counts']['lateness']);
        $this->assertSame('outside', $row['missing']['lateness']);
        $this->assertNull($row['counts']['missing_material']);
        $this->assertArrayNotHasKey('incidents', $row['missing']);

        $ana = collect($this->panorama()['rows'])->firstWhere('number', 1);
        $this->assertSame(0, $ana['counts']['lateness']);
        $this->assertArrayNotHasKey('lateness', $ana['missing']);
    }

    #[Test]
    public function another_class_another_organization_and_a_class_not_taught_never_leak_into_the_numbers(): void
    {
        $ana = $this->enroll('Ana Costa', ['class_number' => 1]);
        $this->record($ana, EvidenceKind::Incident, '2026-10-01');

        $other = $this->secondClass();
        $outsider = $this->enroll('Bia Reis', ['class_number' => 1], $other);
        $this->record($outsider, EvidenceKind::Incident, '2026-10-01', null, $other);
        $this->record($outsider, EvidenceKind::Incident, '2026-10-02', null, $other);

        $this->assertSame(1, $this->panorama()['totals']['incidents']);

        // A colleague's class, and a stranger's organization: not found.
        $colleague = $this->colleagueTeaching();
        $foreign = $this->inTenant($this->organization, function () use ($colleague): SchoolClass {
            $class = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $this->schoolClass->academic_year_id,
                'subject_id' => Subject::factory()->recycle($this->organization)->create()->id,
            ]);
            $class->teachers()->attach($colleague, ['role' => 'owner']);

            return $class;
        });
        $this->records(['tab' => 'panorama', 'class' => $foreign->ulid])->assertNotFound();
        $this->records([
            'tab' => 'panorama', 'class' => $this->schoolClass->ulid,
            'case_class' => $foreign->ulid, 'case_student' => $ana->ulid, 'case_category' => 'incidents',
        ])->assertNotFound();

        $stranger = User::factory()->create();
        $this->actingAs($stranger)->withSession(['organization_id' => $stranger->personalOrganization()->id])
            ->get('/records?'.http_build_query(['tab' => 'panorama', 'class' => $this->schoolClass->ulid, 'case_class' => $this->schoolClass->ulid, 'case_student' => $ana->ulid, 'case_category' => 'incidents']))
            ->assertNotFound();
    }

    #[Test]
    public function a_link_that_names_only_the_class_lands_in_the_year_of_that_class(): void
    {
        $older = $this->inTenant($this->organization, function (): SchoolClass {
            $year = AcademicYear::factory()->recycle($this->organization)->create(['starts_on' => '2025-09-01', 'ends_on' => '2026-06-30']);
            $class = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $year->id,
                'subject_id' => Subject::factory()->recycle($this->organization)->create()->id,
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            return $class;
        });

        $response = $this->records(['tab' => 'panorama', 'class' => $older->ulid])->assertOk();

        $this->assertSame($older->ulid, $response->inertiaProps('filters.class'));
    }
}
