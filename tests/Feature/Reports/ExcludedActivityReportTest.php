<?php

namespace Tests\Feature\Reports;

use App\Models\AcademicPeriod;
use App\Models\ActivityEvaluation;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Organization;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Reporting\CreateReport;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Q9 — «Excluir dos relatórios» tem de excluir: uma atividade excluída não entra em nenhuma
 * contagem nem em nenhum texto do relatório de registos, do de turma e do de aluno.
 */
class ExcludedActivityReportTest extends TestCase
{
    use RefreshDatabase;

    private const EXCLUDED = 'Atividade XQEXCLUIDA no auditório.';

    private const INCLUDED = 'Atividade XQINCLUIDA na biblioteca.';

    private const UNSET = 'Atividade XQSEMESCOLHA no pátio.';

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->organization = $this->teacher->personalOrganization();

        $this->travelTo(Carbon::parse('2027-06-30 12:00:00'));

        // Só os registos deste ficheiro contam.
        $this->asTenant(fn () => EvidenceRecord::query()->forceDelete());
    }

    #[Test]
    public function the_records_report_leaves_an_excluded_activity_out_of_counts_and_text(): void
    {
        $this->activity(self::EXCLUDED, false);
        $this->activity(self::INCLUDED, true);
        $this->activity(self::UNSET, null);

        $report = $this->recordsReport();

        $this->assertStringNotContainsString('XQEXCLUIDA', $this->everythingIn($report));
        $this->assertStringContainsString('XQINCLUIDA', $this->everythingIn($report));
        $this->assertStringContainsString('XQSEMESCOLHA', $this->everythingIn($report));

        $summary = $this->dataOf($report, 'records_distribution');
        $this->assertSame(2, collect($summary['kinds'])->firstWhere('kind', 'activity')['records']);
        $this->assertCount(2, $this->dataOf($report, 'records_timeline')['rows']);
    }

    #[Test]
    public function the_timeline_introduction_agrees_with_the_number_of_records(): void
    {
        $this->activity(self::INCLUDED, true);
        $this->activity(self::EXCLUDED, false);

        $this->assertStringStartsWith(
            'Listagem cronológica de um registo',
            $this->bodyOf($this->recordsReport(), 'records_timeline'),
        );

        $this->activity(self::UNSET, null);

        $this->assertStringStartsWith(
            'Listagem cronológica dos dois registos',
            $this->bodyOf($this->recordsReport(), 'records_timeline'),
        );
    }

    #[Test]
    public function the_class_report_counts_only_the_included_activity(): void
    {
        $this->activity(self::EXCLUDED, false);
        $this->activity(self::INCLUDED, true);

        $this->assertSame(1, $this->dataOf($this->classReport(), 'class_records')['total']);
    }

    #[Test]
    public function the_class_report_with_only_an_excluded_activity_reads_as_an_empty_logbook(): void
    {
        $this->activity(self::EXCLUDED, false);

        $report = $this->classReport();

        $this->assertNull($this->dataOf($report, 'class_records'));
        $this->assertStringNotContainsStringIgnoringCase('foram efetuados', $this->bodyOf($report, 'class_records'));
    }

    #[Test]
    public function the_student_report_counts_only_the_included_activity(): void
    {
        $this->activity(self::EXCLUDED, false);
        $this->activity(self::INCLUDED, true);

        $body = $this->bodyOf($this->studentReport(), 'student_records');

        $this->assertStringContainsString('atividade (um registo)', $body);
        $this->assertStringNotContainsString('dois registos', $body);
    }

    #[Test]
    public function the_student_report_with_only_an_excluded_activity_does_not_mention_it(): void
    {
        $this->activity(self::EXCLUDED, false);

        $this->assertStringNotContainsString('atividade (', $this->bodyOf($this->studentReport(), 'student_records'));
    }

    #[Test]
    public function only_an_activity_can_be_excluded_from_reports(): void
    {
        // Um restauro antigo gravou `false` em todos os tipos: não os faz desaparecer.
        $this->record(EvidenceKind::Note, 'Observação XQRESTAURADA.', ['activity_include_in_report' => false]);

        $report = $this->recordsReport();

        $this->assertStringContainsString('XQRESTAURADA', $this->everythingIn($report));
        $this->assertSame(1, $this->dataOf($this->classReport(), 'class_records')['total']);
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    private function schoolClass(): SchoolClass
    {
        return SchoolClass::where('label', '7.º A')->firstOrFail();
    }

    private function period(): AcademicPeriod
    {
        return $this->schoolClass()->academicYear->periods()->where('sequence', 1)->firstOrFail();
    }

    private function enrollment(): Enrollment
    {
        return $this->schoolClass()->enrollments()->orderBy('class_number')->firstOrFail();
    }

    private function activity(string $description, ?bool $include): void
    {
        $this->record(EvidenceKind::Activity, $description, [
            'activity_evaluation' => ActivityEvaluation::cases()[0],
            'activity_include_in_report' => $include,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function record(EvidenceKind $kind, string $description, array $attributes): void
    {
        $this->asTenant(fn () => EvidenceRecord::create([
            'class_id' => $this->schoolClass()->id,
            'enrollment_id' => $this->enrollment()->id,
            'academic_period_id' => $this->period()->id,
            'occurred_at' => $this->period()->starts_on->copy()->addDays(3),
            'kind' => $kind,
            'description' => $description,
            'created_by' => $this->teacher->id,
            ...$attributes,
        ]));
    }

    private function recordsReport(): Report
    {
        return $this->asTenant(fn (): Report => app(CreateReport::class)->forRecords(
            year: $this->schoolClass()->academicYear,
            author: $this->teacher,
            class: $this->schoolClass(),
            period: $this->period(),
            options: ['detailed' => true, 'name_students' => true],
            sectionKeys: ['records_scope', 'records_summary', 'records_distribution', 'records_timeline'],
        ));
    }

    private function classReport(): Report
    {
        return $this->asTenant(fn (): Report => app(CreateReport::class)->forClass(
            class: $this->schoolClass(),
            author: $this->teacher,
            period: $this->period(),
        ));
    }

    private function studentReport(): Report
    {
        return $this->asTenant(fn (): Report => app(CreateReport::class)->forStudent(
            enrollment: $this->enrollment(),
            author: $this->teacher,
            period: $this->period(),
        ));
    }

    private function bodyOf(Report $report, string $key): string
    {
        return $this->asTenant(fn (): string => (string) $report->sections()->where('key', $key)->firstOrFail()->body);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function dataOf(Report $report, string $key): ?array
    {
        return $this->asTenant(fn (): ?array => $report->sections()->where('key', $key)->firstOrFail()->data);
    }

    private function everythingIn(Report $report): string
    {
        return $this->asTenant(fn (): string => $report->sections()->get()
            ->map(fn (ReportSection $section): string => $section->body.' '.json_encode($section->data, JSON_UNESCAPED_UNICODE))
            ->implode("\n"));
    }
}
