<?php

namespace Tests\Feature\Reports;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Report;
use App\Models\ReportScopeKind;
use App\Models\ReportType;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Reporting\CreateReport;
use App\Services\Reporting\FinalizeReport;
use App\Services\Reporting\MomentReportBasis;
use App\Services\Reporting\Narrative\OutsidePeriods;
use App\Services\Reporting\ReportCapabilities;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\ClassRecordsComposer;
use App\Services\Reporting\Sections\RecordsScopeComposer;
use App\Services\Reporting\Sections\StudentRecordsComposer;
use App\Services\Reporting\Source\ClassReportSource;
use App\Services\Reporting\Source\RecordsReportSource;
use App\Services\Reporting\Source\StudentReportSource;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * V1 — OS RELATÓRIOS DE PERÍODO LEEM OS REGISTOS PELA DATA DA OCORRÊNCIA.
 *
 * A interface nunca preencheu `evidence_records.academic_period_id` (o formulário e a grelha de TPC
 * gravam-no a null), e os três leitores filtravam por essa coluna: todos os relatórios de período
 * saíam sem registos. Os registos destes testes são criados como a interface os cria — com o período
 * a null — e um deles passa mesmo pela rota.
 *
 * Calendário da demonstração: 1.º Semestre de 14/09/2026 a 29/01/2027; 2.º Semestre de 01/02/2027
 * a 16/06/2027. Ficam fora de qualquer período 30 e 31 de janeiro e de 17 a 30 de junho.
 */
class RecordsByPeriodDatesTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test', 'name' => 'Ana Martins']);
        $this->seed(DemoDataSeeder::class);
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    private function schoolClass(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    private function period(int $sequence): AcademicPeriod
    {
        return $this->asTenant(fn (): AcademicPeriod => $this->schoolClass()
            ->academicYear->periods()->where('sequence', $sequence)->firstOrFail());
    }

    private function enrollment(): Enrollment
    {
        return $this->asTenant(fn (): Enrollment => Enrollment::query()
            ->where('class_id', $this->schoolClass()->id)->orderBy('id')->firstOrFail());
    }

    /**
     * Como o EvidenceController::store: sem `academic_period_id`.
     *
     * @param  array<string, mixed>  $extra
     */
    private function recordOn(string $occurredAt, array $extra = []): EvidenceRecord
    {
        return $this->asTenant(fn (): EvidenceRecord => EvidenceRecord::create([
            'class_id' => $this->schoolClass()->id,
            'enrollment_id' => $this->enrollment()->id,
            'occurred_at' => $occurredAt,
            'kind' => EvidenceKind::Lateness,
            'description' => '',
            'created_by' => $this->teacher->id,
            ...$extra,
        ]));
    }

    private function periodReport(string $type, int $sequence, ?int $enrollmentId = null): Report
    {
        if ($type === 'records') {
            // Como a produção o cria: o CreateReport grava TAMBÉM as datas do período em
            // starts_on/ends_on (revisão da #407) — o relatório tem de seguir o período, não essa cópia.
            return $this->asTenant(fn (): Report => app(CreateReport::class)->forRecords(
                year: $this->schoolClass()->academicYear,
                author: $this->teacher,
                class: $this->schoolClass(),
                period: $this->period($sequence),
            ));
        }

        return $this->asTenant(function () use ($type, $sequence, $enrollmentId): Report {
            $class = $this->schoolClass();
            $period = $this->period($sequence);

            return Report::factory()->create([
                'organization_id' => $class->organization_id,
                'type' => $type,
                'class_id' => $class->id,
                'enrollment_id' => $enrollmentId,
                'academic_year_id' => $class->academic_year_id,
                'academic_period_id' => $period->id,
                'scope_kind' => ReportScopeKind::Period,
                'scope_label' => $period->label,
                'created_by' => $this->teacher->id,
            ]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function classRecords(Report $report): array
    {
        return $this->asTenant(fn (): array => app(ClassReportSource::class)->factsFor($report->fresh())['records']);
    }

    /**
     * @return array<string, mixed>
     */
    private function studentRecords(Report $report): array
    {
        return $this->asTenant(fn (): array => app(StudentReportSource::class)->factsFor($report->fresh())['records']);
    }

    /**
     * @return array<string, mixed>
     */
    private function recordsReport(Report $report): array
    {
        return $this->asTenant(fn (): array => app(RecordsReportSource::class)->factsFor($report->fresh()));
    }

    /** O que já lá está da demonstração, para que as contas sejam só destes testes. */
    private function baseline(): void
    {
        $this->asTenant(fn () => EvidenceRecord::query()->where('class_id', $this->schoolClass()->id)->forceDelete());
    }

    // ------------------------------------------------------------ the defect

    #[Test]
    public function a_record_made_through_the_form_has_no_period_and_still_enters_the_period_report(): void
    {
        $this->baseline();
        $class = $this->schoolClass();

        $this->actingAs($this->teacher)
            ->withSession(['organization_id' => $this->teacher->personalOrganization()->id])
            ->post("/classes/{$class->ulid}/records", [
                'kind' => EvidenceKind::Note->value,
                'occurred_at' => '2026-12-10',
                'description' => 'Observação de teste.',
                'enrollment_ids' => [$this->enrollment()->id],
            ])->assertSessionHasNoErrors();

        $record = $this->asTenant(fn (): EvidenceRecord => EvidenceRecord::query()->where('class_id', $class->id)->sole());
        $this->assertNull($record->academic_period_id, 'O defeito de partida: a interface não grava o período.');

        $this->assertSame(1, $this->classRecords($this->periodReport('class', 1))['total']);
        $this->assertSame(1, $this->studentRecords($this->periodReport('student', 1, $this->enrollment()->id))['total']);
        $this->assertSame(1, $this->recordsReport($this->periodReport('records', 1))['total']);
        $this->assertSame(0, $this->classRecords($this->periodReport('class', 2))['total']);
    }

    // ------------------------------------------------------------ the limits

    #[Test]
    public function both_limits_of_the_period_are_included_whole_day(): void
    {
        $this->baseline();
        $this->recordOn('2026-09-14 00:00:00'); // primeiro instante do 1.º Semestre
        $this->recordOn('2027-01-29 18:45:00'); // fim do último dia: um whereBetween sobre a data deixava-o de fora
        $this->recordOn('2027-01-30 08:00:00'); // dia seguinte: fora
        $this->recordOn('2027-02-01 00:00:00'); // primeiro instante do 2.º Semestre

        $this->assertSame(2, $this->classRecords($this->periodReport('class', 1))['total']);
        $this->assertSame(1, $this->classRecords($this->periodReport('class', 2))['total']);
        $this->assertSame(2, $this->studentRecords($this->periodReport('student', 1, $this->enrollment()->id))['total']);
        $this->assertSame(2, $this->recordsReport($this->periodReport('records', 1))['total']);
    }

    #[Test]
    public function the_date_decides_even_when_an_imported_record_carries_a_period(): void
    {
        $this->baseline();
        // Uma cópia antiga podia trazer a coluna preenchida. Coerente, conta igual:
        $this->recordOn('2026-11-03 10:00:00', ['academic_period_id' => $this->period(1)->id]);
        // Incoerente (a data é do 2.º Semestre): decide a data da ocorrência.
        $this->recordOn('2027-03-03 10:00:00', ['academic_period_id' => $this->period(1)->id]);

        $this->assertSame(1, $this->classRecords($this->periodReport('class', 1))['total']);
        $this->assertSame(1, $this->classRecords($this->periodReport('class', 2))['total']);
    }

    #[Test]
    public function a_retroactive_record_counts_in_the_period_it_happened_in(): void
    {
        $this->baseline();
        // Registado hoje (15/12), sobre um acontecimento de outubro.
        $this->recordOn('2026-10-02 09:00:00');

        $this->assertSame(1, $this->classRecords($this->periodReport('class', 1))['total']);
    }

    #[Test]
    public function a_change_to_the_period_dates_is_read_when_the_report_is_composed(): void
    {
        $this->baseline();
        $this->recordOn('2027-01-30 10:00:00');
        $report = $this->periodReport('class', 1);

        $this->assertSame(0, $this->classRecords($report)['total']);

        $this->asTenant(fn () => $this->period(1)->update(['ends_on' => '2027-01-31']));

        $this->assertSame(1, $this->classRecords($report)['total']);
    }

    // ------------------------------------------------------ outside every period

    #[Test]
    public function records_outside_every_period_are_counted_apart_and_said_out_loud(): void
    {
        $this->baseline();
        $this->recordOn('2026-12-10 10:00:00');
        $this->recordOn('2027-01-30 10:00:00'); // interrupção entre semestres
        $this->recordOn('2027-06-20 10:00:00'); // depois do 2.º Semestre, ainda no ano letivo

        $class = $this->classRecords($report = $this->periodReport('class', 1));
        $this->assertSame(1, $class['total']);
        $this->assertSame(2, $class['outside_periods']);

        $student = $this->studentRecords($this->periodReport('student', 1, $this->enrollment()->id));
        $this->assertSame(1, $student['total']);
        $this->assertSame(2, $student['outside_periods']);

        $records = $this->recordsReport($this->periodReport('records', 1));
        $this->assertSame(1, $records['total']);
        $this->assertSame(2, $records['filters']['outside_periods']);

        // A frase existe, e diz o número e o motivo — nada mais.
        $sentence = OutsidePeriods::sentence(2);
        $this->assertSame('Não entram neste relatório dois registos com data fora dos períodos letivos (por exemplo, numa interrupção letiva), por não pertencerem a nenhum período.', $sentence);
        $this->assertNull(OutsidePeriods::sentence(0));

        $this->assertStringContainsString($sentence, $this->composedBody(ClassRecordsComposer::class, $report));
        $this->assertStringContainsString($sentence, $this->composedBody(StudentRecordsComposer::class, $this->periodReport('student', 1, $this->enrollment()->id)));
        $this->assertStringContainsString($sentence, $this->composedBody(RecordsScopeComposer::class, $this->periodReport('records', 1)));
    }

    #[Test]
    public function a_report_without_a_period_keeps_every_record_of_the_year(): void
    {
        $this->baseline();
        $this->recordOn('2026-12-10 10:00:00');
        $this->recordOn('2027-01-30 10:00:00');
        $this->recordOn('2027-06-20 10:00:00');

        $report = $this->asTenant(function (): Report {
            $class = $this->schoolClass();

            return Report::factory()->create([
                'organization_id' => $class->organization_id,
                'type' => 'records',
                'class_id' => $class->id,
                'academic_year_id' => $class->academic_year_id,
                'academic_period_id' => null,
                'scope_kind' => ReportScopeKind::Year,
                'scope_label' => 'Ano letivo',
                'created_by' => $this->teacher->id,
            ]);
        });

        $facts = $this->recordsReport($report);

        // O que cai numa interrupção não desaparece da informação do ano.
        $this->assertSame(3, $facts['total']);
        $this->assertArrayNotHasKey('outside_periods', $facts['filters']);
        $this->assertArrayNotHasKey('outside_periods', $this->classRecords($report));
    }

    #[Test]
    public function a_records_report_created_as_in_production_counts_what_falls_outside_every_period(): void
    {
        $this->baseline();
        $this->recordOn('2026-12-10 10:00:00');
        $this->recordOn('2027-01-30 10:00:00');
        $this->recordOn('2027-06-20 10:00:00');

        $report = $this->periodReport('records', 1);
        $this->assertNotNull($report->starts_on, 'O CreateReport grava as datas do período no relatório.');

        $facts = $this->recordsReport($report);

        $this->assertSame(1, $facts['total']);
        $this->assertSame(2, $facts['filters']['outside_periods'], 'O intervalo gravado no relatório não pode cortar esta contagem.');
    }

    #[Test]
    public function a_records_report_follows_the_period_when_its_dates_are_corrected_later(): void
    {
        $this->baseline();
        $this->recordOn('2027-01-30 10:00:00');
        $report = $this->periodReport('records', 1);

        $this->assertSame(0, $this->recordsReport($report)['total']);

        $this->asTenant(fn () => $this->period(1)->update(['ends_on' => '2027-01-31']));

        // Como os relatórios de turma e de aluno: decide o período, não a cópia congelada das datas.
        $this->assertSame(1, $this->recordsReport($report)['total']);
    }

    #[Test]
    public function records_of_another_class_and_deleted_records_neither_enter_nor_count_outside(): void
    {
        $this->baseline();
        $this->recordOn('2026-12-10 10:00:00');
        $this->recordOn('2027-01-30 10:00:00');
        // Apagado (eliminação reversível): não entra nem conta.
        $this->recordOn('2026-12-11 10:00:00')->delete();
        $this->recordOn('2027-01-31 10:00:00')->delete();

        $otherClass = $this->asTenant(fn (): SchoolClass => SchoolClass::factory()->recycle($this->teacher->personalOrganization())->create([
            'academic_year_id' => $this->schoolClass()->academic_year_id,
            'subject_id' => $this->schoolClass()->subject_id,
            'label' => '7.º Z',
        ]));
        foreach (['2026-12-10 10:00:00', '2027-01-30 10:00:00'] as $date) {
            $this->asTenant(fn () => EvidenceRecord::create([
                'class_id' => $otherClass->id,
                'enrollment_id' => null,
                'occurred_at' => $date,
                'kind' => EvidenceKind::Lateness,
                'description' => '',
                'created_by' => $this->teacher->id,
            ]));
        }

        foreach ([$this->classRecords($this->periodReport('class', 1)), $this->recordsReport($this->periodReport('records', 1))] as $facts) {
            $this->assertSame(1, $facts['total']);
            $this->assertSame(1, $facts['outside_periods'] ?? $facts['filters']['outside_periods']);
        }
    }

    #[Test]
    public function a_report_whose_period_no_longer_exists_keeps_the_old_reading(): void
    {
        $this->baseline();
        $this->recordOn('2026-12-10 10:00:00');
        $this->recordOn('2026-12-11 10:00:00', ['academic_period_id' => $this->period(1)->id]);
        // Um período que deixou de existir: o relatório aponta para um id que já não encontra
        // (as chaves estrangeiras impedem-no na base de dados, por isso simula-se em memória).
        $report = $this->periodReport('class', 1);
        $report->academic_period_id = $this->period(1)->id;
        $report->setRelation('academicPeriod', null);

        // Sem fresh(): o relatório em memória é o que diz que o período desapareceu.
        $records = $this->asTenant(fn (): array => app(ClassReportSource::class)->factsFor($report)['records']);

        // Sem datas, nada se atribui ao período; só o que tiver a coluna preenchida.
        $this->assertSame(1, $records['total']);
        $this->assertArrayNotHasKey('outside_periods', $records);
    }

    #[Test]
    public function a_finalized_period_report_never_changes_when_records_arrive_later(): void
    {
        $this->baseline();
        $this->recordOn('2026-12-10 10:00:00');

        $draft = $this->asTenant(fn (): Report => app(CreateReport::class)->forClass(
            class: $this->schoolClass(),
            author: $this->teacher,
            period: $this->period(1),
        ));
        $finalized = $this->asTenant(fn (): Report => app(FinalizeReport::class)->finalize($draft, $this->teacher));
        $hash = $finalized->document_hash;
        $document = $finalized->document;

        $this->recordOn('2026-12-12 10:00:00');
        $this->recordOn('2027-01-30 10:00:00');

        $again = $this->asTenant(fn (): Report => Report::query()->findOrFail($finalized->id));
        $this->assertSame($hash, $again->document_hash);
        $this->assertSame($document, $again->document);
    }

    // -------------------------------------------- the moment branch is untouched

    #[Test]
    public function a_report_on_a_moment_still_reads_the_moment_window_and_nothing_else(): void
    {
        $this->baseline();
        $class = $this->schoolClass();

        $this->actingAs($this->teacher)
            ->withSession(['organization_id' => $this->teacher->personalOrganization()->id])
            ->post("/classes/{$class->ulid}/pauta-avaliacao/{$this->period(1)->ulid}/guardar", [
                'moment_label' => 'Final do 1.º Semestre',
                'effective_at' => '2026-12-01',
                'scope' => 'accumulated',
            ])->assertSessionHasNoErrors();

        $moment = $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->orderByDesc('id')->firstOrFail());
        [$from, $to] = app(MomentReportBasis::class)->window($moment);

        // Dentro da janela, no último dia da janela, e depois dela mas ainda no período.
        $this->recordOn(Carbon::parse($from)->addDay()->setTime(10, 0)->toDateTimeString());
        $this->recordOn(Carbon::parse($to)->setTime(20, 0)->toDateTimeString());
        $this->recordOn(Carbon::parse($to)->addDays(3)->setTime(10, 0)->toDateTimeString(), ['academic_period_id' => $this->period(1)->id]);

        $report = $this->asTenant(fn (): Report => Report::factory()->create([
            'organization_id' => $class->organization_id,
            'type' => 'class',
            'class_id' => $class->id,
            'academic_year_id' => $class->academic_year_id,
            'academic_period_id' => $this->period(1)->id,
            'assessment_moment_id' => $moment->id,
            'scope_kind' => ReportScopeKind::Moment,
            'scope_label' => 'Final do 1.º Semestre',
            'created_by' => $this->teacher->id,
        ]));

        // A leitura de sempre do momento: dia a dia, entre os limites da janela.
        $expected = $this->asTenant(fn (): int => EvidenceRecord::query()->forClass($class->id)
            ->whereDate('occurred_at', '>=', $from)->whereDate('occurred_at', '<=', $to)->count());

        $records = $this->classRecords($report);

        $this->assertSame(2, $expected);
        $this->assertSame($expected, $records['total'], 'O ramo do momento continua a ler só a janela do momento.');
        $this->assertArrayNotHasKey('outside_periods', $records, 'A nota é só do ramo do período.');
    }

    /**
     * @param  class-string  $composer
     */
    private function composedBody(string $composer, Report $report): string
    {
        return $this->asTenant(function () use ($composer, $report): string {
            $fresh = $report->fresh();
            $source = match ($fresh->type) {
                ReportType::Student => StudentReportSource::class,
                ReportType::Records => RecordsReportSource::class,
                default => ClassReportSource::class,
            };

            $context = new ReportContext(
                report: $fresh,
                facts: app($source)->factsFor($fresh),
                identity: [],
                capabilities: $this->createStub(ReportCapabilities::class),
                generatedOn: Carbon::parse('2026-12-15 12:00:00'),
            );

            return (string) app($composer)->compose($context)->body;
        });
    }
}
