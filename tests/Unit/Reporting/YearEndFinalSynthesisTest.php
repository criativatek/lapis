<?php

namespace Tests\Unit\Reporting;

use App\Models\Report;
use App\Models\ReportScopeKind;
use App\Models\ReportType;
use App\Services\Reporting\ReportCapabilities;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\FinalSynthesisComposer;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A SÍNTESE FINAL DE UM RELATÓRIO DO FIM DO ANO NÃO APRESENTA UMA MÉDIA DE PERÍODO COMO RESULTADO ANUAL.
 *
 * Só recapitula o que o encerramento guardou: a avaliação contínua anual e as classificações finais
 * confirmadas — contagens, sem média da turma. Sem a leitura do ano, não há resultados na síntese
 * (nunca se recai na estatística do último período).
 */
class YearEndFinalSynthesisTest extends TestCase
{
    /** A estatística do último período, que NUNCA deve aparecer numa síntese do fim do ano. */
    private const PERIOD_STATISTICS = [
        'summary' => ['primary_average' => '66.7', 'success' => ['placed' => 6, 'rate' => '83.3']],
        'domains' => [
            ['label' => 'Leitura', 'period_average' => '80', 'students_with_result' => 6, 'students_without_result' => 0],
            ['label' => 'Escrita', 'period_average' => '60', 'students_with_result' => 6, 'students_without_result' => 0],
        ],
        'student' => ['primary_average' => '77.8', 'assigned' => ['label' => 'Bom']],
    ];

    /**
     * @param  list<array<string, mixed>>  $students
     * @return array<string, mixed>
     */
    private function yearEnd(array $students, ?string $scaleKind = 'level'): array
    {
        return ['available' => true, 'reason' => null, 'provenance' => ['scale_kind' => $scaleKind], 'students' => $students];
    }

    private function row(int $id, string $value, ?string $decision, ?string $proposal = 'Suficiente'): array
    {
        return [
            'enrollment_id' => $id,
            'name' => 'Aluno '.$id,
            'value' => $value,
            'proposal' => $proposal === null ? null : '3',
            'level' => $proposal === null ? null : ['code' => '3', 'label' => $proposal],
            'decision' => $decision === null
                ? ['status' => 'proposed', 'level' => null, 'value' => null]
                : ['status' => 'confirmed', 'level' => ['code' => '4', 'label' => $decision], 'value' => '4'],
        ];
    }

    #[Test]
    public function the_class_recap_counts_confirmed_classifications_and_has_no_average(): void
    {
        $text = $this->recap(ReportType::SchoolClass, [
            ...self::PERIOD_STATISTICS,
            'year_end' => $this->yearEnd([
                $this->row(1, '76.3', 'Bom'),
                $this->row(2, '51.0', 'Suficiente'),
                $this->row(3, '80.0', 'Bom'),
                $this->row(4, '40.0', null),
            ]),
        ]);

        $this->assertStringContainsString('Em síntese, no encerramento do ano letivo, 4 alunos têm avaliação contínua anual registada.', $text);
        $this->assertStringContainsString('Três classificações finais estavam confirmadas pelo professor: Bom (2 alunos) e Suficiente (1 aluno).', $text);
        foreach (['66,7%', '83,3%', 'resultado médio', 'taxa de sucesso', 'Leitura', 'Escrita'] as $period) {
            $this->assertStringNotContainsString($period, $text, 'A síntese do ano repetiu a estatística do período.');
        }
    }

    #[Test]
    public function the_class_recap_says_so_when_nothing_was_confirmed(): void
    {
        $text = $this->recap(ReportType::SchoolClass, [
            ...self::PERIOD_STATISTICS,
            'year_end' => $this->yearEnd([$this->row(1, '76.3', null), $this->row(2, '51.0', null)]),
        ]);

        $this->assertStringContainsString('Nenhuma classificação final estava confirmada pelo professor.', $text);
    }

    #[Test]
    public function the_student_recap_states_the_annual_value_and_the_confirmed_classification(): void
    {
        $text = $this->recap(ReportType::Student, [
            ...self::PERIOD_STATISTICS,
            'year_end' => $this->yearEnd([$this->row(7, '76.3', 'Bom'), $this->row(8, '10.0', null)]),
        ], enrollmentId: 7);

        $this->assertStringContainsString('a avaliação contínua anual do aluno, registada no encerramento do ano letivo, foi de 76,3%.', $text);
        $this->assertStringContainsString('A classificação final atribuída pelo professor foi Bom.', $text);
        $this->assertStringNotContainsString('77,8%', $text, 'A média acumulada do período apareceu como resultado anual.');
    }

    #[Test]
    public function an_unconfirmed_student_recap_gives_the_proposal_as_a_proposal(): void
    {
        $text = $this->recap(ReportType::Student, [
            ...self::PERIOD_STATISTICS,
            'year_end' => $this->yearEnd([$this->row(8, '32.5', null, 'Insuficiente')]),
        ], enrollmentId: 8);

        $this->assertStringContainsString('foi de 32,5%.', $text);
        $this->assertStringContainsString('A classificação final ainda não estava confirmada pelo professor; a classificação proposta era Insuficiente.', $text);
        $this->assertStringNotContainsString('atribuída pelo professor', $text);
    }

    #[Test]
    public function without_the_annual_reading_the_recap_has_no_results_and_never_falls_back_to_the_period(): void
    {
        foreach ([ReportType::SchoolClass, ReportType::Student] as $type) {
            foreach (['no_synthesis', 'not_intact'] as $reason) {
                $text = $this->recap($type, [
                    ...self::PERIOD_STATISTICS,
                    'year_end' => ['available' => false, 'reason' => $reason],
                ], enrollmentId: 7);

                $this->assertSame('', $text, "{$type->value} / {$reason}");
            }
        }
    }

    #[Test]
    public function the_teachers_own_text_is_carried_through_after_the_year_end_recap(): void
    {
        $report = new class extends Report
        {
            public function input(string $key, mixed $default = null): mixed
            {
                return $key === 'final_note' ? 'No próximo ano reforçar a escrita' : $default;
            }
        };
        $report->type = ReportType::SchoolClass;
        $report->scope_kind = ReportScopeKind::Moment;

        $text = (string) (new FinalSynthesisComposer)->compose($this->context($report, [
            ...self::PERIOD_STATISTICS,
            'year_end' => ['available' => false, 'reason' => 'no_synthesis'],
        ]))->body;

        $this->assertSame('No próximo ano reforçar a escrita.', $text);
    }

    private function report(ReportType $type, ?int $enrollmentId = null): Report
    {
        $report = new Report;
        $report->type = $type;
        $report->scope_kind = ReportScopeKind::Moment;
        $report->scope_label = 'Final do ano letivo';
        $report->enrollment_id = $enrollmentId;

        return $report;
    }

    /** @param array<string, mixed> $facts */
    private function recap(ReportType $type, array $facts, ?int $enrollmentId = null): string
    {
        return (string) (new FinalSynthesisComposer)->compose($this->context($this->report($type, $enrollmentId), $facts))->body;
    }

    /** @param array<string, mixed> $facts */
    private function context(Report $report, array $facts): ReportContext
    {
        return new ReportContext(
            report: $report,
            facts: $facts,
            identity: [],
            capabilities: $this->createStub(ReportCapabilities::class),
            generatedOn: Carbon::parse('2027-06-30 12:00:00'),
        );
    }
}
