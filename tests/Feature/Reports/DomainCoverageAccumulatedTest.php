<?php

namespace Tests\Feature\Reports;

use App\Actions\SubjectParticipation\MarkNotAttendingSubject;
use App\Domain\Reporting\SectionKey;
use App\Models\AssessmentMoment;
use App\Models\Enrollment;
use App\Models\Report;
use App\Models\ReportStatus;
use App\Models\SubjectParticipationReason;
use App\Services\Reporting\Export\SectionTables;
use App\Support\Hashing\CanonicalPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Reports\Concerns\BuildsYearEndReports;
use Tests\TestCase;

/**
 * M1 DA REVISÃO INDEPENDENTE DA #379 — «COM RESULTADO» E «SEM RESULTADO» NA MESMA POPULAÇÃO DA MÉDIA.
 *
 * A média acumulada de um domínio conta toda a progressão (H1: quem já não frequenta mas tem evidência
 * conta). As contagens têm de ser das mesmas linhas. A intervenção no motor (autorizada a título
 * excecional pelo responsável) só acrescenta a contagem `accumulated_students_with_result`; um momento
 * congelado antes dela não se reescreve — quando a contagem não se pode determinar com rigor, «n/d» e
 * uma nota.
 *
 * Sobre os dados do cenário de demonstração (7.º A): um ingresso tardio, domínios com populações
 * diferentes, e aqui um aluno que deixa de frequentar a disciplina a meio do 2.º semestre.
 */
class DomainCoverageAccumulatedTest extends TestCase
{
    use BuildsYearEndReports;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpYearEnd();
    }

    /** O aluno n.º 1 deixa de frequentar a disciplina a 2027-03-01: a evidência anterior continua dele. */
    private function oneStudentStopsAttending(): Enrollment
    {
        return $this->asTenant(function (): Enrollment {
            $enrollment = $this->schoolClass()->enrollments()->where('class_number', 1)->firstOrFail();
            app(MarkNotAttendingSubject::class)->execute($enrollment, SubjectParticipationReason::AlternativeSubject, '2027-03-01', reasonDetail: 'PLNM');

            return $enrollment;
        });
    }

    /** @return list<array<string, mixed>> */
    private function domainRows(Report $report): array
    {
        return array_values((array) ($this->section($report, SectionKey::DomainResults)->data['domains'] ?? []));
    }

    /**
     * Quantos alunos da LEITURA (só quem frequenta) têm média acumulada no domínio.
     *
     * @return array<int, int>
     */
    private function readingCounts(AssessmentMoment $moment): array
    {
        $counts = [];

        foreach ((array) ($moment->statistics['students'] ?? []) as $student) {
            foreach ((array) ($student['domains'] ?? []) as $cell) {
                if (($cell['accumulated_average'] ?? null) !== null) {
                    $counts[(int) $cell['domain_id']] = ($counts[(int) $cell['domain_id']] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    /** Simula um momento congelado ANTES da contagem existir: tira-a e volta a selar, como estava. */
    private function asAnOldMoment(AssessmentMoment $moment): AssessmentMoment
    {
        $statistics = $moment->statistics;
        foreach ($statistics['domain_statistics'] as $index => $domain) {
            unset($statistics['domain_statistics'][$index]['accumulated_students_with_result']);
        }

        DB::table('assessment_moments')->where('id', $moment->id)->update([
            'statistics' => json_encode($statistics),
            'statistics_hash' => CanonicalPayload::hash($statistics),
        ]);

        $old = $this->fresh($moment);
        $this->assertTrue($old->hasStatistics());

        return $old;
    }

    #[Test]
    public function a_student_who_left_with_evidence_is_counted_with_a_result_never_as_without_one(): void
    {
        $this->oneStudentStopsAttending();
        $moment = $this->yearFinal();

        $report = $this->reportOn($moment, ['domain_results']);
        $reading = $this->readingCounts($moment);
        $statistics = collect($moment->statistics['domain_statistics'])->keyBy('domain_id');
        $someoneOutsideTheReading = false;

        foreach ($this->domainRows($report) as $index => $row) {
            $domain = $statistics->values()[$index];
            $covered = (int) $domain['students_with_result'] + (int) $domain['students_without_result'];
            $inTheMean = (int) $domain['accumulated_students_with_result'];

            // A MESMA POPULAÇÃO DA MÉDIA: com resultado = quem entra nela; sem resultado = o resto dessas linhas.
            $this->assertSame($inTheMean, $row['students_with_result'], $row['label']);
            $this->assertSame($covered - $inTheMean, $row['students_without_result'], $row['label']);
            $this->assertFalse($row['coverage_unknown'], $row['label']);
            $this->assertGreaterThanOrEqual($reading[(int) $domain['domain_id']] ?? 0, $inTheMean);

            $someoneOutsideTheReading = $someoneOutsideTheReading || $inTheMean > ($reading[(int) $domain['domain_id']] ?? 0);
        }

        // O cenário do revisor existe mesmo: o aluno que saiu entra na média de pelo menos um domínio, e a
        // contagem antiga (só quem frequenta) tê-lo-ia dado como «sem resultado».
        $this->assertTrue($someoneOutsideTheReading, 'O aluno que saiu devia entrar na média de algum domínio.');
    }

    #[Test]
    public function the_late_entry_and_the_different_populations_of_each_domain_keep_their_own_counts(): void
    {
        $moment = $this->yearFinal();
        $report = $this->reportOn($moment, ['domain_results']);
        $reading = $this->readingCounts($moment);
        $statistics = array_values($moment->statistics['domain_statistics']);

        $withs = [];
        foreach ($this->domainRows($report) as $index => $row) {
            // Sem ninguém fora da leitura, a contagem do motor é a dos alunos da leitura — o ingresso
            // tardio incluído quando tem resultado, nunca contado como zero.
            $this->assertSame($reading[(int) $statistics[$index]['domain_id']] ?? 0, $row['students_with_result'], $row['label']);
            $this->assertSame((int) $statistics[$index]['accumulated_students_with_result'], $row['students_with_result']);
            $withs[] = $row['students_with_result'];
        }

        $this->assertGreaterThan(1, count(array_unique($withs)), 'Os domínios do cenário têm populações diferentes.');
    }

    #[Test]
    public function an_old_moment_without_the_count_shows_a_dash_and_says_why_only_when_it_cannot_be_exact(): void
    {
        // Sem ninguém fora da leitura: a contagem dos alunos da leitura é exata, e é a que se mostra.
        $exact = $this->asAnOldMoment($this->yearFinal());
        foreach ($this->domainRows($this->reportOn($exact, ['domain_results'])) as $row) {
            $this->assertFalse($row['coverage_unknown']);
            $this->assertIsInt($row['students_without_result']);
        }
    }

    #[Test]
    public function an_old_moment_with_a_student_who_left_shows_a_dash_with_a_note_instead_of_a_wrong_count(): void
    {
        $this->oneStudentStopsAttending();
        $old = $this->asAnOldMoment($this->yearFinal());

        $report = $this->reportOn($old, ['domain_results']);
        $rows = $this->domainRows($report);
        $unknown = array_values(array_filter($rows, fn (array $row): bool => $row['coverage_unknown']));

        $this->assertNotEmpty($unknown);
        foreach ($unknown as $row) {
            $this->assertNull($row['students_with_result']);
            $this->assertNull($row['students_without_result']);
        }

        $body = (string) $this->section($report, SectionKey::DomainResults)->body;
        $this->assertStringContainsString('o número de alunos sem resultado não se pode indicar com rigor (n/d)', $body);

        // O PDF e o Word mostram «n/d» nessa coluna: nunca um número, nem o «—» que quer dizer zero.
        $table = collect(SectionTables::for(SectionKey::DomainResults->value, $this->section($report, SectionKey::DomainResults)->data))
            ->firstWhere('caption', 'Resultados por domínio');
        $this->assertIsArray($table);
        $dashed = 0;
        foreach ($table['rows'] as $line) {
            if (in_array($line[0], array_column($unknown, 'label'), true)) {
                $this->assertSame('n/d', $line[3]);
                $dashed++;
            }
        }
        $this->assertSame(count($unknown), $dashed);
        $this->as()->get("/reports/{$report->ulid}/pdf")->assertOk();
        $this->as()->get("/reports/{$report->ulid}/word")->assertOk();
    }

    #[Test]
    public function a_finalized_report_is_never_recomposed_when_its_moment_lacks_the_count(): void
    {
        $this->oneStudentStopsAttending();
        $moment = $this->yearFinal();
        $report = $this->reportOn($moment, ['domain_results', 'year_end_continuous']);

        $this->as()->post("/reports/{$report->ulid}/finalizar")->assertSessionHasNoErrors()->assertRedirect();
        $issued = $this->asTenant(fn (): Report => Report::query()->findOrFail($report->id));
        $this->assertSame(ReportStatus::Finalized, $issued->status);
        [$hash, $document] = [$issued->document_hash, $issued->document];

        // O momento passa a não ter a contagem (como um antigo): o documento emitido não muda.
        $this->asAnOldMoment($moment);
        $this->as()->get("/reports/{$report->ulid}")->assertOk();
        $this->as()->get("/reports/{$report->ulid}/pdf")->assertOk();
        $this->as()->get("/reports/{$report->ulid}/word")->assertOk();

        $after = $this->asTenant(fn (): Report => Report::query()->findOrFail($report->id));
        $this->assertSame($hash, $after->document_hash);
        $this->assertEquals($document, $after->document);
        $this->assertTrue($after->isIntact());
    }
}
