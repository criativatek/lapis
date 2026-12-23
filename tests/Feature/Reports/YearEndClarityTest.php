<?php

namespace Tests\Feature\Reports;

use App\Domain\Reporting\SectionCatalogue;
use App\Domain\Reporting\SectionKey;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\Report;
use App\Models\ReportType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Reports\Concerns\BuildsYearEndReports;
use Tests\TestCase;

/**
 * O relatório do fim do ano diz o que cada secção é, sem repetir nem esconder.
 *
 * – as secções de estatística de período dizem, em frase própria, que não são a avaliação contínua anual;
 * – a síntese final só recapitula o que o encerramento guardou;
 * – as tabelas só trazem colunas e linhas que dizem alguma coisa.
 */
class YearEndClarityTest extends TestCase
{
    use BuildsYearEndReports;
    use RefreshDatabase;

    private const SENTENCE = 'Esta secção apresenta a leitura estatística registada no fecho do 2.º Semestre; não corresponde à avaliação contínua anual.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpYearEnd();
    }

    private function body(Report $report, SectionKey $key): string
    {
        return (string) $this->section($report, $key)->body;
    }

    // ------------------------------------------------ A. estatística de período

    #[Test]
    public function period_statistics_sections_open_by_saying_what_they_are_in_a_year_end_report(): void
    {
        $moment = $this->yearFinal();

        $classKeys = [SectionKey::OverallAssessment, SectionKey::ClassDistribution, SectionKey::DomainResults, SectionKey::ClassEvolution];
        $report = $this->reportOn($moment, array_map(fn (SectionKey $key): string => $key->value, $classKeys), 'class');

        $checked = 0;
        foreach ($classKeys as $key) {
            $section = $this->section($report, $key);
            $this->assertStringContainsString('leitura estatística no fecho do 2.º Semestre', $section->heading);
            $this->assertStringNotContainsString('(último período)', $section->heading);

            if ($section->body !== null || $section->data !== null) {
                $this->assertStringStartsWith(self::SENTENCE, (string) $section->body, $key->value);
                $checked++;
            }
        }
        $this->assertGreaterThanOrEqual(2, $checked);

        $enrollmentId = $this->synthesisStudents($moment)[0]['enrollment_id'];
        $studentKeys = [SectionKey::StudentSynthesis, SectionKey::StudentDomainPerformance, SectionKey::StudentEvolution, SectionKey::StudentClassification];
        $student = $this->reportOn($moment, array_map(fn (SectionKey $key): string => $key->value, $studentKeys), 'student', ['enrollment_id' => $enrollmentId]);

        foreach ($studentKeys as $key) {
            $section = $this->section($student, $key);

            if ($section->body !== null || $section->data !== null) {
                $this->assertStringStartsWith(self::SENTENCE, (string) $section->body, $key->value);
            }
        }
    }

    #[Test]
    public function the_sentence_is_generated_once_and_only_in_year_end_reports(): void
    {
        $yearFinal = $this->yearFinal();
        $periodFinal = $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->where('kind', AssessmentMomentKind::PeriodFinal)->firstOrFail());

        $other = $this->reportOn($periodFinal, ['overall_assessment'], 'class');
        $this->assertStringNotContainsString('não corresponde à avaliação contínua anual', $this->body($other, SectionKey::OverallAssessment));

        // Regenerar não a duplica.
        $report = $this->reportOn($yearFinal, ['overall_assessment'], 'class');
        $section = $this->section($report, SectionKey::OverallAssessment);
        $this->as()->post("/reports/{$report->ulid}/seccoes/{$section->ulid}/gerar")->assertSessionHasNoErrors();

        $this->assertSame(1, substr_count($this->body($report, SectionKey::OverallAssessment), 'não corresponde à avaliação contínua anual'));
    }

    // ------------------------------------------------------ B. síntese final

    #[Test]
    public function the_final_synthesis_is_on_by_default_and_recaps_only_the_year_end_facts(): void
    {
        $moment = $this->yearFinal();
        $this->as()->post('/reports', ['type' => 'class', 'class_id' => $this->schoolClass()->id, 'moment' => $moment->ulid])->assertSessionHasNoErrors();
        $report = $this->asTenant(fn () => Report::query()->latest('id')->firstOrFail());

        $section = $this->section($report, SectionKey::FinalSynthesis);
        $this->assertTrue($section->included);
        $this->assertSame('Síntese final e perspetivas', $section->heading);
        $this->assertSame(
            'Em síntese, no encerramento do ano letivo, 6 alunos têm avaliação contínua anual registada. Nenhuma classificação final estava confirmada pelo professor. '
            .'A média da avaliação contínua anual (dos valores individuais registados no encerramento, e não das classificações finais) é de 71,5%, com 6 alunos considerados e 0 alunos sem resultado; resultados parciais: 2 alunos.',
            $section->body,
        );
        $this->assertStringNotContainsString('resultado médio', (string) $section->body);

        $student = $this->synthesisStudents($moment)[0];
        $individual = $this->as()->post('/reports', ['type' => 'student', 'class_id' => $this->schoolClass()->id, 'moment' => $moment->ulid, 'enrollment_id' => $student['enrollment_id']]);
        $individual->assertSessionHasNoErrors();
        $studentReport = $this->asTenant(fn () => Report::query()->latest('id')->firstOrFail());
        $recap = $this->body($studentReport, SectionKey::FinalSynthesis);

        $this->assertStringContainsString('Em síntese, no encerramento do ano letivo, a avaliação contínua anual foi de ', $recap);
        $this->assertStringContainsString('ainda não estava confirmada pelo professor', $recap);
        $this->assertStringNotContainsString('atribuída pelo professor', $recap);
    }

    #[Test]
    public function with_a_tampered_synthesis_the_recap_has_no_results_at_all(): void
    {
        $moment = $this->yearFinal();
        $this->rewriteSynthesis($moment, fn (array $synthesis): array => $synthesis, reseal: false);
        DB::table('assessment_moments')->where('id', $moment->id)->update(['synthesis_hash' => str_repeat('0', 64)]);

        $report = $this->reportOn($this->fresh($moment), ['final_synthesis'], 'class');

        $this->assertNull($this->section($report, SectionKey::FinalSynthesis)->body);
    }

    // ------------------------------------------------ D. compactação e clareza

    #[Test]
    public function confirmed_decisions_get_a_distribution_table_and_unconfirmed_ones_a_row(): void
    {
        $moment = $this->yearFinal();
        $students = $this->synthesisStudents($moment);
        $confirm = [$students[0]['enrollment_id'] => 'Bom', $students[1]['enrollment_id'] => 'Bom', $students[2]['enrollment_id'] => 'Suficiente'];
        $this->rewriteSynthesis($moment, function (array $synthesis) use ($confirm): array {
            foreach ($synthesis['students'] as &$student) {
                if (isset($confirm[$student['enrollment_id']])) {
                    $student['decision'] = ['status' => 'confirmed', 'level' => ['code' => '3', 'label' => $confirm[$student['enrollment_id']]], 'value' => '3'];
                }
            }

            return $synthesis;
        });

        $report = $this->reportOn($this->fresh($moment), ['year_end_continuous', 'final_synthesis'], 'class');

        $decisions = collect($this->tables($report, SectionKey::YearEndContinuous))->firstWhere('caption', 'Decisões do professor');
        $this->assertSame([['Bom', '2'], ['Suficiente', '1'], ['Por confirmar', '3']], $decisions['rows']);
        $this->assertStringContainsString('Três classificações finais estavam confirmadas pelo professor: Bom (2 alunos) e Suficiente (1 aluno).', $this->body($report, SectionKey::FinalSynthesis));
    }

    #[Test]
    public function declared_weights_keep_their_table_and_column_and_the_period_noun_follows_the_configuration(): void
    {
        $moment = $this->yearFinal();
        $this->rewriteSynthesis($moment, function (array $synthesis): array {
            $synthesis['weights_declared'] = true;
            foreach ($synthesis['units'] as $index => &$unit) {
                $unit['weight_percent'] = $index === 0 ? '40' : '60';
            }
            foreach ($synthesis['students'] as &$student) {
                foreach ($student['units'] as $index => &$part) {
                    $part['weight_percent'] = $index === 0 ? '40' : '60';
                }
            }

            return $synthesis;
        });

        $report = $this->reportOn($this->fresh($moment), ['year_end_continuous'], 'class');
        $weights = collect($this->tables($report, SectionKey::YearEndContinuous))->firstWhere('caption', 'Pesos dos semestres');
        $this->assertSame(['Semestre', 'Peso'], $weights['headers']);
        $this->assertSame([['1.º Semestre', '40%'], ['2.º Semestre', '60%']], $weights['rows']);
        $this->assertStringNotContainsString('não tinham pesos definidos', $this->body($report, SectionKey::YearEndContinuous));

        $enrollmentId = $this->synthesisStudents($this->fresh($moment))[0]['enrollment_id'];
        $student = $this->reportOn($this->fresh($moment), ['student_year_end'], 'student', ['enrollment_id' => $enrollmentId]);
        $units = collect($this->tables($student, SectionKey::StudentYearEnd))->firstWhere('caption', 'Contribuição de cada semestre');
        $this->assertSame(['Semestre', 'Peso', 'Resultado'], $units['headers']);

        // Outro tipo de período: o ano diz «períodos», e quando não é nenhum conhecido, «unidades».
        $this->rewriteSynthesis($this->fresh($moment), function (array $synthesis): array {
            $synthesis['weights_declared'] = false;

            return $synthesis;
        });

        DB::table('academic_periods')->update(['kind' => 'term']);
        $term = $this->reportOn($this->fresh($moment), ['year_end_continuous'], 'class');
        $this->assertStringContainsString('Os períodos não tinham pesos definidos.', $this->body($term, SectionKey::YearEndContinuous));

        DB::table('academic_periods')->update(['kind' => 'other']);
        $other = $this->reportOn($this->fresh($moment), ['year_end_continuous'], 'class');
        $this->assertStringContainsString('As unidades não tinham pesos definidos.', $this->body($other, SectionKey::YearEndContinuous));
    }

    #[Test]
    public function the_domain_table_shows_each_domain_with_its_mean_and_coverage(): void
    {
        $moment = $this->yearFinal();
        $domain = $moment->synthesis['domains'][0]['name'];
        $blank = array_slice(array_column($this->synthesisStudents($moment), 'enrollment_id'), 0, 2);
        $this->rewriteSynthesis($moment, function (array $synthesis) use ($domain, $blank): array {
            foreach ($synthesis['students'] as &$student) {
                foreach ($student['domains'] as &$reading) {
                    if ($reading['name'] === $domain && in_array($student['enrollment_id'], $blank, true)) {
                        $reading['value'] = null;
                    }
                }
            }

            return $synthesis;
        });

        $report = $this->reportOn($this->fresh($moment), ['year_end_continuous'], 'class');
        $coverage = collect($this->tables($report, SectionKey::YearEndContinuous))->firstWhere('caption', 'Avaliação contínua anual por domínio (de 6 alunos com avaliação contínua anual)');

        $this->assertSame(['Domínio', 'Média da avaliação contínua', 'Alunos com resultado', 'Sem resultado'], $coverage['headers']);
        $this->assertSame([$domain, '4', '2'], [$coverage['rows'][0][0], $coverage['rows'][0][2], $coverage['rows'][0][3]]);
        $other = $moment->synthesis['domains'][1]['name'];
        $withOther = collect($this->synthesisStudents($this->fresh($moment)))->filter(fn (array $student): bool => collect($student['domains'])->firstWhere('name', $other)['value'] !== null)->count();
        $this->assertSame([$other, (string) $withOther, (string) (6 - $withOther)], [$coverage['rows'][1][0], $coverage['rows'][1][2], $coverage['rows'][1][3]]);
    }

    #[Test]
    public function the_nominal_notes_column_appears_only_when_a_note_says_something(): void
    {
        $moment = $this->yearFinal();
        $first = $this->synthesisStudents($moment)[0]['enrollment_id'];

        // A demonstração tem alunos com ingresso tardio (sem resultado no 1.º semestre): há notas, e só essas.
        $withNotes = $this->reportOn($moment, ['year_end_students'], 'class', ['name_students' => true]);
        $table = collect($this->tables($withNotes, SectionKey::YearEndStudents))->firstWhere('caption', 'Por aluno');
        $this->assertSame('Notas', $table['headers'][5]);
        $this->assertSame(['—', 'sem resultado no 1.º Semestre'], array_values(array_unique(array_column($table['rows'], 5))));
        $this->assertSame(['Por confirmar'], array_values(array_unique(array_column($table['rows'], 4))));

        // Sem nenhuma nota a dizer, a coluna não se imprime.
        $this->rewriteSynthesis($moment, function (array $synthesis): array {
            foreach ($synthesis['students'] as &$student) {
                foreach ($student['units'] as &$part) {
                    $part['value'] ??= '50';
                    $part['counted'] = true;
                }
            }

            return $synthesis;
        });

        $plain = $this->reportOn($this->fresh($moment), ['year_end_students'], 'class', ['name_students' => true]);
        $table = collect($this->tables($plain, SectionKey::YearEndStudents))->firstWhere('caption', 'Por aluno');
        $this->assertNotContains('Notas', $table['headers']);
        $this->assertCount(5, $table['rows'][0]);

        // Uma unidade que não contou e outra sem resultado ficam à vista, com o nome da unidade.
        $this->rewriteSynthesis($this->fresh($moment), function (array $synthesis) use ($first): array {
            foreach ($synthesis['students'] as &$student) {
                if ($student['enrollment_id'] === $first) {
                    $student['units'][1]['value'] = null;
                    $student['units'][1]['counted'] = false;
                }
            }

            return $synthesis;
        });

        $noted = $this->reportOn($this->fresh($moment), ['year_end_students'], 'class', ['name_students' => true]);
        $table = collect($this->tables($noted, SectionKey::YearEndStudents))->firstWhere('caption', 'Por aluno');
        $this->assertSame('sem resultado no 2.º Semestre', collect($table['rows'])->first(fn (array $row): bool => $row[5] !== '—')[5]);
    }

    #[Test]
    public function the_student_decision_reads_por_confirmar_where_a_proposal_exists_and_never_sem_decisao(): void
    {
        $moment = $this->yearFinal();
        $enrollmentId = $this->synthesisStudents($moment)[0]['enrollment_id'];
        $report = $this->reportOn($moment, ['student_year_end'], 'student', ['enrollment_id' => $enrollmentId]);

        $written = $this->everythingWritten($report);
        $this->assertStringNotContainsString('Sem decisão', $written);

        $domains = collect($this->tables($report, SectionKey::StudentYearEnd))->firstWhere('caption', 'Por domínio');
        // Nenhuma decisão por domínio confirmada: a coluna seria «Por confirmar» em todas as linhas e sai.
        $this->assertSame(['Domínio', 'Avaliação contínua', 'Proposta'], $domains['headers']);
        foreach ($domains['rows'] as $row) {
            $this->assertNotContains('Informação indisponível', $row, 'Um domínio sem resultado diz «—» na proposta.');
        }
    }

    #[Test]
    public function the_year_end_catalogue_flags_the_period_statistics_sections(): void
    {
        $class = collect(SectionCatalogue::for(ReportType::SchoolClass))->filter(fn ($definition): bool => $definition->periodStatistics)->map(fn ($definition): string => $definition->key->value)->values()->all();
        $this->assertSame(['overall_assessment', 'class_distribution', 'domain_results', 'class_evolution'], $class);
    }

    #[Test]
    public function the_teachers_decisions_are_listed_in_the_order_of_the_scale(): void
    {
        $moment = $this->yearFinal();
        $levels = [['4', 'Bom'], ['3', 'Suficiente'], ['5', 'Muito Bom'], ['3', 'Suficiente'], ['2', 'Insuficiente']];

        // Decisões confirmadas no encerramento, por uma ordem que NÃO é a da escala.
        $this->rewriteSynthesis($moment, function (array $synthesis) use ($levels): array {
            foreach ($synthesis['students'] as $index => &$student) {
                if (isset($levels[$index])) {
                    $student['decision'] = ['status' => 'confirmed', 'level' => ['code' => $levels[$index][0], 'label' => $levels[$index][1]], 'value' => $levels[$index][0]];
                }
            }

            return $synthesis;
        });

        $report = $this->reportOn($this->fresh($moment), ['year_end_continuous']);
        $table = collect($this->tables($report, SectionKey::YearEndContinuous))->firstWhere('caption', 'Decisões do professor');

        $this->assertSame([['Insuficiente', '1'], ['Suficiente', '2'], ['Bom', '1'], ['Muito Bom', '1'], ['Por confirmar', '1']], $table['rows']);
    }

    #[Test]
    public function a_decision_different_from_the_proposal_shows_both_and_an_equal_one_only_the_decision(): void
    {
        $moment = $this->yearFinal();
        $students = $this->synthesisStudents($moment);
        [$different, $equal] = [$students[0], $students[1]];

        $this->rewriteSynthesis($moment, function (array $synthesis) use ($different, $equal): array {
            foreach ($synthesis['students'] as &$student) {
                if ($student['enrollment_id'] === $different['enrollment_id']) {
                    $student['level'] = ['code' => '3', 'label' => 'Suficiente'];
                    $student['decision'] = ['status' => 'confirmed', 'level' => ['code' => '4', 'label' => 'Bom'], 'value' => '4'];
                }
                if ($student['enrollment_id'] === $equal['enrollment_id']) {
                    $student['level'] = ['code' => '4', 'label' => 'Bom'];
                    $student['decision'] = ['status' => 'confirmed', 'level' => ['code' => '4', 'label' => 'Bom'], 'value' => '4'];
                }
            }

            return $synthesis;
        });

        $moment = $this->fresh($moment);
        $differentBody = (string) $this->section($this->reportOn($moment, ['student_year_end'], 'student', ['enrollment_id' => $different['enrollment_id']]), SectionKey::StudentYearEnd)->body;
        $this->assertStringContainsString('A classificação proposta era Suficiente; a classificação final atribuída pelo professor foi Bom.', $differentBody);

        $equalBody = (string) $this->section($this->reportOn($moment, ['student_year_end'], 'student', ['enrollment_id' => $equal['enrollment_id']]), SectionKey::StudentYearEnd)->body;
        $this->assertStringContainsString('A classificação final atribuída pelo professor foi Bom.', $equalBody);
        $this->assertStringNotContainsString('proposta', $equalBody);
    }

    // ------------------------------------------------------ terminologia da janela

    #[Test]
    public function year_long_sections_say_the_academic_year_and_period_sections_name_the_period(): void
    {
        $yearFinal = $this->yearFinal();
        $report = $this->reportOn($yearFinal, ['class_records', 'interventions_summary', 'class_self_assessment', 'overall_assessment', 'class_distribution'], 'class');

        // Registos e medidas leem o ano letivo inteiro (MomentReportBasis::window).
        $this->assertSame('Não foram encontrados registos relativos ao ano letivo.', $this->body($report, SectionKey::ClassRecords));
        $this->assertSame('Não foram registadas intervenções no ano letivo.', $this->body($report, SectionKey::InterventionsSummary));

        // A autoavaliação e a estatística leem só o último período: nomeiam-no.
        $this->assertSame('Não foi registada autoavaliação no 2.º Semestre.', $this->body($report, SectionKey::ClassSelfAssessment));
        $this->assertStringContainsString('Ainda não foram atribuídas classificações no 2.º Semestre.', $this->body($report, SectionKey::ClassDistribution));

        foreach ([SectionKey::ClassRecords, SectionKey::InterventionsSummary, SectionKey::ClassSelfAssessment, SectionKey::OverallAssessment, SectionKey::ClassDistribution] as $key) {
            $this->assertStringNotContainsString('período analisado', $this->body($report, $key), $key->value);
        }

        $student = $this->reportOn($yearFinal, ['student_records'], 'student', ['enrollment_id' => $this->synthesisStudents($yearFinal)[0]['enrollment_id']]);
        $this->assertStringContainsString('no ano letivo', $this->body($student, SectionKey::StudentRecords));
        $this->assertStringNotContainsString('período analisado', $this->body($student, SectionKey::StudentRecords));
    }

    #[Test]
    public function a_normal_report_still_says_the_analysed_period(): void
    {
        $this->yearFinal();
        $periodFinal = $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->where('kind', AssessmentMomentKind::PeriodFinal)->firstOrFail());
        $report = $this->reportOn($periodFinal, ['class_records', 'interventions_summary', 'class_self_assessment'], 'class');

        $this->assertSame('Não foram encontrados registos relativos ao período analisado.', $this->body($report, SectionKey::ClassRecords));
        $this->assertSame('Não foram registadas intervenções no período analisado.', $this->body($report, SectionKey::InterventionsSummary));
        $this->assertSame('Não foi registada autoavaliação no período analisado.', $this->body($report, SectionKey::ClassSelfAssessment));
    }
}
