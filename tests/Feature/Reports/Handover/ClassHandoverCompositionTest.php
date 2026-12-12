<?php

namespace Tests\Feature\Reports\Handover;

use App\Domain\Reporting\SectionCatalogue;
use App\Domain\Reporting\SectionKey;
use App\Models\ClassCharacterisation;
use App\Models\ClassificationStatus;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\InstrumentStatus;
use App\Models\InterventionStatus;
use App\Models\RecordFollowupCase;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\ReportType;
use App\Services\Reporting\ComposeReport;
use App\Services\Reporting\Source\ClassHandoverSource;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Reports\Handover\Concerns\BuildsHandoverFixtures;
use Tests\TestCase;

/**
 * A COMPOSIÇÃO da síntese de passagem de testemunho (E15-6): o que cada bloco diz, de onde
 * o lê, e que os mesmos dados dão o mesmo documento. Sem IA, sem relógio dentro dos
 * composers, sem uma consulta por aluno.
 */
class ClassHandoverCompositionTest extends TestCase
{
    use BuildsHandoverFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // O relógio pára aqui, ANTES de qualquer dado (26/10/2026, 16:40 em Lisboa).
        $this->bootHandoverFixtures();
    }

    /** @return list<array<string, mixed>> */
    private function snapshot(Report $report): array
    {
        return $this->inTenant($this->organization, fn (): array => $report->sections()->get()
            ->map(fn (ReportSection $section): array => [
                'key' => $section->key,
                'heading' => $section->heading,
                'included' => $section->included,
                'body' => $section->body,
                'data' => $section->data,
                'sources' => $section->sources,
            ])->all());
    }

    private function populate(): void
    {
        $ana = $this->enroll('Ana Costa', ['class_number' => 1]);
        $this->enroll('Rui Pires', ['class_number' => 2]);
        $this->summarise($this->lessonFor($this->schoolClass, '2026-10-20 10:00:00', 50, ['status' => 'taught', 'outcome' => 'taught', 'lesson_number' => 11]), 'Leitura orientada do capítulo 3.');
        $this->lessonFor($this->schoolClass, '2026-10-22 10:00:00');
        $this->instrumentFor($this->schoolClass, 'Ficha de leitura', '2026-10-20', InstrumentStatus::InCorrection);
        $this->instrumentFor($this->schoolClass, 'Teste de novembro', '2026-11-05', InstrumentStatus::Prepared);
        $this->classificationFor($ana, ClassificationStatus::Proposed);
        $this->measure(['review_on' => '2026-10-20'], [$ana]);
    }

    // ------------------------------------------------------------ o documento

    #[Test]
    public function it_is_a_report_of_the_existing_engine_with_eight_fixed_sections(): void
    {
        $report = $this->handover();

        $this->assertSame(ReportType::ClassHandover, $report->type);
        $this->assertTrue($report->type->belongsToReports());
        $this->assertFalse($report->type->hasTemplates());
        $this->assertSame('reports', $report->type->module(), 'o plano mínimo dos relatórios da turma');
        $this->assertSame('Passagem de testemunho · 7.º A · de 01/09/2026 a 26/10/2026', $report->title);
        $this->assertSame('De 01/09/2026 a 26/10/2026', $report->scope_label);
        $this->assertSame($this->schoolClass->id, $report->class_id);
        $this->assertNull($report->enrollment_id);
        $this->assertNull($report->student_id);
        $this->assertNull($report->template_key);

        $this->assertSame(
            ['handover_scope', 'handover_class', 'handover_work', 'handover_assessment', 'handover_measures', 'handover_students', 'handover_pending', 'handover_note'],
            array_column($this->snapshot($report), 'key'),
        );
    }

    #[Test]
    public function the_same_data_composes_the_same_document(): void
    {
        $this->populate();

        $first = $this->handover(['name_students' => true]);
        $second = $this->handover(['name_students' => true]);

        $this->assertEquals($this->snapshot($first), $this->snapshot($second), 'dois documentos dos mesmos dados');

        $before = $this->snapshot($first);
        $this->inTenant($this->organization, fn () => app(ComposeReport::class)->generate($first->fresh()));

        $this->assertEquals($before, $this->snapshot($first), 'regenerar sem dados novos não muda uma letra');
        $this->assertSame(
            array_column($before, 'body'),
            array_column($this->snapshot($second), 'body'),
            'o texto é o mesmo, à letra',
        );
    }

    #[Test]
    public function an_empty_class_says_so_in_every_block_instead_of_dropping_it(): void
    {
        $report = $this->handover();

        $this->assertStringContainsString('a turma tem 0 alunos ativos', $this->bodyOf($report, SectionKey::HandoverClass));
        $this->assertStringContainsString('Não há caracterização da turma registada.', $this->bodyOf($report, SectionKey::HandoverClass));
        $this->assertStringContainsString('Não há aulas registadas entre 01/09/2026 e 26/10/2026.', $this->bodyOf($report, SectionKey::HandoverWork));
        $this->assertStringContainsString('Não há sumários registados no período de referência.', $this->bodyOf($report, SectionKey::HandoverWork));
        $this->assertStringContainsString('Não há elementos de avaliação com data no período de referência.', $this->bodyOf($report, SectionKey::HandoverAssessment));
        $this->assertStringContainsString('Não há classificações registadas.', $this->bodyOf($report, SectionKey::HandoverAssessment));
        $this->assertStringContainsString('Não há momentos de avaliação consolidados.', $this->bodyOf($report, SectionKey::HandoverAssessment));
        $this->assertStringContainsString('não há medidas planeadas ou em curso', $this->bodyOf($report, SectionKey::HandoverMeasures));
        $this->assertStringContainsString('Não há adaptações à avaliação abertas.', $this->bodyOf($report, SectionKey::HandoverMeasures));
        $this->assertStringContainsString('não há alertas dos registos por tratar', $this->bodyOf($report, SectionKey::HandoverStudents));
        $this->assertStringContainsString('a aplicação não regista pendências nesta turma', $this->bodyOf($report, SectionKey::HandoverPending));

        // A nota é do autor: sem ela, a secção não tem conteúdo e não se imprime.
        $this->assertSame('', $this->bodyOf($report, SectionKey::HandoverNote));
        $this->assertFalse($this->sectionOf($report, SectionKey::HandoverNote)->hasContent());
    }

    // --------------------------------------------------------------- os blocos

    #[Test]
    public function the_scope_states_the_class_the_subject_the_year_the_interval_and_the_author(): void
    {
        $report = $this->handover(from: '2026-09-15', to: '2026-10-20');
        $body = $this->bodyOf($report, SectionKey::HandoverScope);
        $class = $this->inTenant($this->organization, fn () => $this->schoolClass->fresh(['subject', 'academicYear']));

        $this->assertStringContainsString('turma 7.º A, de '.$class->subject->name.', no ano letivo '.$class->academicYear->label, $body);
        $this->assertStringContainsString('Período de referência: de 15/09/2026 a 20/10/2026.', $body);
        $this->assertStringContainsString('Preparada por '.$this->teacher->name.'.', $body);
        $this->assertStringContainsString('são os de 26/10/2026, o dia em que o documento foi gerado', $body);
        $this->assertContains(['Período de referência', '15/09/2026 a 20/10/2026'], $this->tablesOf($report, SectionKey::HandoverScope)['']);
    }

    #[Test]
    public function the_class_situation_counts_active_students_late_entries_and_departures_of_the_interval(): void
    {
        $this->enroll('Ana Costa');
        $this->enroll('Rui Pires');
        $this->enroll('Entrou Tarde', ['enrolled_on' => '2026-10-12', 'is_late_entry' => true]);
        $this->enroll('Entrou Antes Do Intervalo', ['enrolled_on' => '2026-09-10', 'is_late_entry' => true]);
        $this->enroll('Saiu No Intervalo', ['status' => 'transferred_out', 'left_on' => '2026-10-16']);
        $this->enroll('Saiu Antes', ['status' => 'left', 'left_on' => '2026-09-20']);
        $this->enroll('Saiu Sem Data', ['status' => 'left', 'left_on' => null]);
        $this->inTenant($this->organization, fn () => ClassCharacterisation::create([
            'class_id' => $this->schoolClass->id, 'summary' => "Turma participativa,\ncom ritmos de trabalho distintos.", 'updated_by' => $this->teacher->id, 'last_updated_at' => now(),
        ]));

        $report = $this->handover(from: '2026-10-01', to: '2026-10-26');
        $body = $this->bodyOf($report, SectionKey::HandoverClass);

        $this->assertStringContainsString('A 26/10/2026, a turma tem 4 alunos ativos.', $body);
        $this->assertStringContainsString('No período de referência entrou 1 aluno depois do início e saiu 1 aluno.', $body);
        $this->assertStringContainsString('Há 1 saída sem data registada.', $body);
        $this->assertStringContainsString('Caracterização da turma registada: «Turma participativa, com ritmos de trabalho distintos.»', $body);
        $this->assertStringNotContainsString('.».', $body, 'a pontuação do texto citado não se duplica');
        $this->assertSame(
            [['Alunos ativos', '4'], ['Entradas depois do início, no período', '1'], ['Saídas no período', '1'], ['Saídas sem data registada', '1']],
            $this->tablesOf($report, SectionKey::HandoverClass)[''],
        );
    }

    #[Test]
    public function the_work_block_counts_the_lessons_of_the_interval_and_lists_the_latest_summaries(): void
    {
        $taught = ['status' => 'taught', 'outcome' => 'taught', 'outcome_recorded_at' => '2026-10-26 09:00:00', 'outcome_recorded_by' => $this->teacher->id];

        $this->summarise($this->lessonFor($this->schoolClass, '2026-09-10 10:00:00', 50, $taught + ['lesson_number' => 3]), 'ANTES-DO-INTERVALO');
        $this->summarise($this->lessonFor($this->schoolClass, '2026-10-06 10:00:00', 50, $taught + ['lesson_number' => 9]), 'Texto narrativo: categorias da narrativa.');
        $this->summarise($this->lessonFor($this->schoolClass, '2026-10-13 10:00:00', 50, $taught + ['lesson_number' => 10]), "Leitura orientada\ndo capítulo 3.");
        $this->summarise($this->lessonFor($this->schoolClass, '2026-10-20 10:00:00', 50, $taught + ['lesson_number' => 11]), str_repeat('Oficina de escrita. ', 40));
        $this->lessonFor($this->schoolClass, '2026-10-21 10:00:00', 50, ['outcome' => 'teacher_absent', 'outcome_reason' => 'other', 'outcome_recorded_at' => '2026-10-21 12:00:00', 'outcome_recorded_by' => $this->teacher->id]);
        $this->lessonFor($this->schoolClass, '2026-10-22 10:00:00', 50, ['outcome' => 'not_held', 'outcome_cause' => 'weather_closure', 'outcome_recorded_at' => '2026-10-22 12:00:00', 'outcome_recorded_by' => $this->teacher->id]);
        $this->lessonFor($this->schoolClass, '2026-10-23 10:00:00', 50, ['outcome' => 'class_external_activity', 'outcome_note' => 'NOTA-DA-ATIVIDADE', 'outcome_recorded_at' => '2026-10-23 12:00:00', 'outcome_recorded_by' => $this->teacher->id]);
        $this->lessonFor($this->schoolClass, '2026-10-26 08:30:00');                 // terminada, por registar
        $this->lessonFor($this->schoolClass, '2026-10-26 17:30:00');                 // ainda não começou: não conta
        $this->lessonFor($this->schoolClass, '2026-11-03 10:00:00');                 // depois do intervalo

        $report = $this->handover(from: '2026-10-01', to: '2026-10-26');
        $body = $this->bodyOf($report, SectionKey::HandoverWork);
        $tables = $this->tablesOf($report, SectionKey::HandoverWork);

        $this->assertStringContainsString('Entre 01/10/2026 e 26/10/2026 estavam previstas 7 aulas: 3 lecionadas, 1 com a turma noutra atividade letiva, 2 não lecionadas e 1 por registar.', $body);
        $this->assertStringContainsString('Último número de lição: 11 (20/10/2026).', $body);
        $this->assertStringContainsString('há 3 aulas com sumário, listadas na tabela «Últimos sumários»', $body);
        $this->assertSame(
            [['Previstas', '7'], ['Lecionadas', '3'], ['Turma noutra atividade letiva', '1'], ['Não lecionadas', '2'], ['Por registar', '1']],
            $tables['Aulas no período de referência'],
        );

        // Do mais recente para o mais antigo, numa só linha, cortado no limite.
        $summaries = $tables['Últimos sumários'];
        $this->assertSame(['20/10/2026', '13/10/2026', '06/10/2026'], array_column($summaries, 0));
        $this->assertSame(['11', '10', '9'], array_column($summaries, 1));
        $this->assertSame('Leitura orientada do capítulo 3.', $summaries[1][2]);
        $this->assertSame(ClassHandoverSource::SUMMARY_EXCERPT, mb_strlen($summaries[0][2]));
        $this->assertStringEndsWith('…', $summaries[0][2]);

        $this->assertStringNotContainsString('ANTES-DO-INTERVALO', $this->everythingIn($report));
        $this->assertStringNotContainsString('NOTA-DA-ATIVIDADE', $this->everythingIn($report));
    }

    #[Test]
    public function only_the_most_recent_summaries_are_listed_and_the_text_says_how_many_there_are(): void
    {
        for ($day = 1; $day <= ClassHandoverSource::SUMMARY_LIMIT + 2; $day++) {
            $date = sprintf('2026-10-%02d 10:00:00', $day);
            $this->summarise($this->lessonFor($this->schoolClass, $date, 50, ['status' => 'taught', 'outcome' => 'taught', 'lesson_number' => $day]), "Sumário {$day}.");
        }

        $report = $this->handover();
        $summaries = $this->tablesOf($report, SectionKey::HandoverWork)['Últimos sumários'];

        $this->assertCount(ClassHandoverSource::SUMMARY_LIMIT, $summaries);
        $this->assertSame('Sumário 12.', $summaries[0][2]);
        $this->assertStringContainsString('há 12 aulas com sumário; a tabela «Últimos sumários» lista os 10 mais recentes', $this->bodyOf($report, SectionKey::HandoverWork));
    }

    #[Test]
    public function the_assessment_block_lists_elements_done_and_to_come_with_the_state_of_the_correction(): void
    {
        $ana = $this->enroll('Ana Costa');
        $rui = $this->enroll('Rui Pires');
        $this->instrumentFor($this->schoolClass, 'Teste de setembro', '2026-09-25', InstrumentStatus::Completed);
        $this->instrumentFor($this->schoolClass, 'Ficha de leitura', '2026-10-20', InstrumentStatus::InCorrection);
        $this->instrumentFor($this->schoolClass, 'Trabalho aplicado', '2026-10-22', InstrumentStatus::Prepared);
        $this->instrumentFor($this->schoolClass, 'Teste de novembro', '2026-11-05', InstrumentStatus::Prepared);
        $this->instrumentFor($this->schoolClass, 'RASCUNHO-QUE-NAO-ENTRA', '2026-10-10', InstrumentStatus::Draft);
        $this->instrumentFor($this->schoolClass, 'ANULADO-QUE-NAO-ENTRA', '2026-10-11', InstrumentStatus::Cancelled);
        $this->instrumentFor($this->schoolClass, 'ANTES-DO-INTERVALO', '2026-09-05', InstrumentStatus::Completed);
        $this->classificationFor($ana, ClassificationStatus::Proposed);
        $this->classificationFor($rui, ClassificationStatus::Confirmed, ['confirmed_by' => $this->teacher->id, 'confirmed_at' => '2026-10-20 10:00:00']);
        $this->classificationFor($rui, ClassificationStatus::Published, ['scope' => 'accumulated']);

        $report = $this->handover(from: '2026-09-15', to: '2026-10-26');
        $body = $this->bodyOf($report, SectionKey::HandoverAssessment);
        $tables = $this->tablesOf($report, SectionKey::HandoverAssessment);

        $this->assertStringContainsString('No período de referência têm data 3 elementos de avaliação', $body);
        $this->assertStringContainsString('Está marcado 1 elemento de avaliação para depois de 26/10/2026.', $body);
        $this->assertStringContainsString('Classificações: 1 proposta por confirmar, 1 confirmada por publicar e 1 publicada.', $body);
        $this->assertStringContainsString('Este documento não lista resultados por aluno', $body);

        $done = $tables['Elementos de avaliação no período de referência'];
        $this->assertSame(['Teste de setembro', 'Ficha de leitura', 'Trabalho aplicado'], array_column($done, 1));
        $this->assertSame(['Concluída', '0 de 2 alunos corrigidos', 'Por iniciar'], array_column($done, 4));
        $this->assertSame([['05/11/2026', 'Teste de novembro']], array_map(fn (array $row): array => [$row[0], $row[1]], $tables['Elementos de avaliação por realizar']));

        $everything = $this->everythingIn($report);
        $this->assertStringNotContainsString('RASCUNHO-QUE-NAO-ENTRA', $everything);
        $this->assertStringNotContainsString('ANULADO-QUE-NAO-ENTRA', $everything);
        $this->assertStringNotContainsString('ANTES-DO-INTERVALO', $everything);
        // Nenhuma nota por aluno: nem o valor proposto nem o final, nem um nome.
        $this->assertStringNotContainsString('3.000', $everything);
        $this->assertStringNotContainsString('Ana Costa', $everything);
    }

    #[Test]
    public function the_assessment_block_names_the_profile_in_force_when_the_class_has_one(): void
    {
        $ana = $this->enroll('Ana Costa');
        $classification = $this->classificationFor($ana, ClassificationStatus::Proposed);
        $version = $this->inTenant($this->organization, function () use ($classification) {
            $this->schoolClass->update(['assessment_profile_version_id' => $classification->assessment_profile_version_id]);

            return $classification->profileVersion()->with('profile')->firstOrFail();
        });

        $withProfile = $this->bodyOf($this->handover(), SectionKey::HandoverAssessment);

        $this->assertStringContainsString('Perfil de avaliação em vigor: «'.$version->profile->name.'», versão '.$version->version_number.'.', $withProfile);

        $this->inTenant($this->organization, fn () => $this->schoolClass->update(['assessment_profile_version_id' => null]));

        $this->assertStringContainsString(
            'A turma não tem perfil de avaliação atribuído.',
            $this->bodyOf($this->handover(class: $this->inTenant($this->organization, fn () => $this->schoolClass->fresh())), SectionKey::HandoverAssessment),
        );
    }

    #[Test]
    public function measures_come_out_by_designation_and_count_and_name_students_only_when_asked(): void
    {
        $ana = $this->enroll('Ana Costa', ['class_number' => 1]);
        $rui = $this->enroll('Rui Pires', ['class_number' => 2]);
        $eva = $this->enroll('Eva Dias', ['class_number' => 3]);
        $gone = $this->enroll('Saiu Da Turma', ['class_number' => 4, 'status' => 'left', 'left_on' => '2026-10-10']);

        $this->measure([], [$ana]);                                                              // em curso, individual
        $this->measure(['status' => InterventionStatus::New], [$rui, $eva]);                     // planeada, grupo
        $this->measure(['intervention_type' => 'pedagogical_differentiation']);                 // em curso, turma inteira
        $this->measure(['status' => InterventionStatus::Concluded, 'concluded_on' => '2026-10-20', 'intervention_type' => 'individual_support'], [$ana]);
        $this->measure(['status' => InterventionStatus::Suspended, 'intervention_type' => 'small_group_support'], [$rui]);
        $this->measure(['available_for_reports' => false, 'intervention_type' => 'learning_reinforcement'], [$eva]);
        $this->measure([], [$gone]);                                                             // aluno que saiu
        $this->measure(['intervention_type' => 'curricular_accommodation', 'evaluation_adaptation_code' => 'extra_time'], [$ana]);

        $counted = $this->handover();
        $body = $this->bodyOf($counted, SectionKey::HandoverMeasures);
        $tables = $this->tablesOf($counted, SectionKey::HandoverMeasures);
        $labels = array_column($tables['Medidas planeadas ou em curso'], 0);

        $this->assertStringContainsString('A 26/10/2026, 3 alunos ativos têm medidas planeadas ou em curso e há 1 medida para toda a turma.', $body);
        $this->assertStringContainsString('Adaptações à avaliação abertas: 1 aluno com adaptações.', $body);
        $this->assertContains(['Apoio tutorial', 'Em curso', '1 aluno'], $tables['Medidas planeadas ou em curso']);
        $this->assertContains(['Apoio tutorial', 'Planeada', '2 alunos'], $tables['Medidas planeadas ou em curso']);
        $this->assertContains(['Diferenciação pedagógica', 'Em curso', 'Toda a turma'], $tables['Medidas planeadas ou em curso']);
        $this->assertNotContains('Apoio individual', $labels, 'uma medida concluída já não se aplica a quem chega');
        $this->assertNotContains('Apoio em pequeno grupo', $labels, 'nem uma suspensa');
        $this->assertNotContains('Reforço das aprendizagens', $labels, 'nem uma que o professor tirou dos relatórios');
        $this->assertCount(1, $tables['Adaptações à avaliação']);
        $this->assertSame('1', $tables['Adaptações à avaliação'][0][1]);
        $this->assertArrayNotHasKey('Medidas por aluno', $tables);
        $this->assertArrayNotHasKey('Adaptações à avaliação por aluno', $tables);

        $everything = $this->everythingIn($counted);

        foreach (['Ana Costa', 'Rui Pires', 'Eva Dias', 'Saiu Da Turma', 'TITULO-LIVRE-DA-MEDIDA', 'DESCRICAO-LIVRE-DA-MEDIDA', 'OBJETIVO-LIVRE-DA-MEDIDA'] as $private) {
            $this->assertStringNotContainsString($private, $everything);
        }

        $named = $this->handover(['name_students' => true]);
        $byStudent = $this->tablesOf($named, SectionKey::HandoverMeasures);

        $this->assertSame(['Ana Costa', 'Rui Pires', 'Eva Dias'], array_column($byStudent['Medidas por aluno'], 1));
        $this->assertStringContainsString('Apoio tutorial (Em curso)', $byStudent['Medidas por aluno'][0][2]);
        $this->assertStringContainsString('Apoio tutorial (Planeada, em grupo)', $byStudent['Medidas por aluno'][1][2]);
        $this->assertSame(['Ana Costa'], array_column($byStudent['Adaptações à avaliação por aluno'], 1));
        $this->assertStringNotContainsString('Saiu Da Turma', $this->everythingIn($named));
        $this->assertStringNotContainsString('DESCRICAO-LIVRE-DA-MEDIDA', $this->everythingIn($named), 'com nomes ou sem eles, nunca o texto livre de uma medida');
    }

    #[Test]
    public function students_to_follow_are_the_record_alerts_still_to_handle_and_nothing_else(): void
    {
        $ana = $this->enroll('Ana Costa', ['class_number' => 1]);
        $rui = $this->enroll('Rui Pires', ['class_number' => 2]);

        $this->inTenant($this->organization, function () use ($ana, $rui): void {
            foreach (['2026-10-01', '2026-10-02', '2026-10-05', '2026-10-06'] as $date) {
                EvidenceRecord::create(['class_id' => $this->schoolClass->id, 'enrollment_id' => $ana->id, 'occurred_at' => $date, 'kind' => EvidenceKind::Lateness, 'description' => 'DESCRICAO-DO-REGISTO', 'created_by' => $this->teacher->id]);
            }
            RecordFollowupCase::create([
                'class_id' => $this->schoolClass->id, 'enrollment_id' => $ana->id, 'academic_period_id' => $this->firstPeriod->id,
                'category' => 'lateness', 'alerted_at' => '2026-10-05 10:00:00', 'alerted_count' => 3,
            ]);
            // Duas ocorrências: abaixo do limiar, não é um alerta.
            foreach (['2026-10-01', '2026-10-02'] as $date) {
                EvidenceRecord::create(['class_id' => $this->schoolClass->id, 'enrollment_id' => $rui->id, 'occurred_at' => $date, 'kind' => EvidenceKind::Lateness, 'description' => 'Atraso.', 'created_by' => $this->teacher->id]);
            }
        });

        $counted = $this->handover();

        $this->assertStringContainsString('A 26/10/2026 há 1 alerta dos registos por tratar (', $this->bodyOf($counted, SectionKey::HandoverStudents));
        $this->assertStringContainsString('Este documento não identifica os alunos', $this->bodyOf($counted, SectionKey::HandoverStudents));
        $this->assertArrayNotHasKey('Alertas por tratar', $this->tablesOf($counted, SectionKey::HandoverStudents));
        $this->assertStringNotContainsString('Ana Costa', $this->everythingIn($counted));
        $this->assertStringNotContainsString('DESCRICAO-DO-REGISTO', $this->everythingIn($counted));

        $named = $this->handover(['name_students' => true]);
        $rows = $this->tablesOf($named, SectionKey::HandoverStudents)['Alertas por tratar'];

        $this->assertCount(1, $rows);
        $this->assertSame(['1', 'Ana Costa'], [$rows[0][0], $rows[0][1]]);
        $this->assertSame(['4', '1.º Período'], [$rows[0][3], $rows[0][4]]);
        $this->assertStringNotContainsString('Rui Pires', $this->everythingIn($named));
        $this->assertStringNotContainsString('DESCRICAO-DO-REGISTO', $this->everythingIn($named));
    }

    #[Test]
    public function pending_work_is_what_the_dashboard_would_say_about_this_class(): void
    {
        $ana = $this->enroll('Ana Costa');
        $rui = $this->enroll('Rui Pires');
        $this->lessonFor($this->schoolClass, '2026-10-23 10:00:00');                                // terminada, sem sumário
        $this->lessonFor($this->schoolClass, '2026-10-05 10:00:00');                                // idem, mais antiga
        $this->summarise($this->lessonFor($this->schoolClass, '2026-10-22 10:00:00'));               // com sumário
        $this->instrumentFor($this->schoolClass, 'Ficha de leitura', '2026-10-20', InstrumentStatus::InCorrection);
        $this->instrumentFor($this->schoolClass, 'Teste aplicado', '2026-10-22', InstrumentStatus::Prepared);
        $this->classificationFor($ana, ClassificationStatus::Proposed);
        $this->classificationFor($rui, ClassificationStatus::Confirmed, ['confirmed_by' => $this->teacher->id, 'confirmed_at' => '2026-10-20 10:00:00']);
        $this->measure(['review_on' => '2026-10-23'], [$ana]);
        $this->measure(['review_on' => '2026-11-20'], [$rui]);

        // Outra turma do mesmo professor: as pendências dela não são desta.
        $other = $this->anotherClass('8.º D');
        $this->lessonFor($other, '2026-10-23 11:00:00');
        $this->instrumentFor($other, 'FICHA-DA-OUTRA-TURMA', '2026-10-20', InstrumentStatus::InCorrection);

        $report = $this->handover();
        $tables = $this->tablesOf($report, SectionKey::HandoverPending);

        $this->assertSame([
            ['Aulas terminadas sem sumário', '2'],
            ['Elementos em correção com alunos por corrigir', '1'],
            ['Elementos aplicados sem correção iniciada', '1'],
            ['Classificações propostas por confirmar', '1'],
            ['Classificações confirmadas por publicar', '1'],
            ['Momentos de avaliação por consolidar', '0'],
            ['Alertas dos registos por tratar', '0'],
            ['Medidas com a revisão em atraso', '1'],
        ], $tables['Pendências']);
        $this->assertSame([['20/10/2026', 'Ficha de leitura', '2 de 2 alunos']], $tables['Elementos em correção']);
        $this->assertStringContainsString('Aulas terminadas sem sumário: 2.', $this->bodyOf($report, SectionKey::HandoverPending));
        $this->assertStringNotContainsString('FICHA-DA-OUTRA-TURMA', $this->everythingIn($report));
    }

    #[Test]
    public function the_authors_note_is_printed_as_written_and_only_when_there_is_one(): void
    {
        $report = $this->handover();

        $this->inTenant($this->organization, function () use ($report): void {
            $report->update(['teacher_input' => ['handover_note' => "  O 7.º A responde bem a trabalho de pares.\n\nFalta devolver as fichas de leitura.  "]]);
            app(ComposeReport::class)->generate($report->fresh());
        });

        $section = $this->sectionOf($report, SectionKey::HandoverNote);

        $this->assertSame("O 7.º A responde bem a trabalho de pares.\n\nFalta devolver as fichas de leitura.", $section->body);
        $this->assertSame(['teacher_input'], $section->sources, 'a nota é do professor, não um facto apurado');
        $this->assertTrue($section->hasContent());
    }

    // ------------------------------------------------------- planos e desempenho

    #[Test]
    public function a_block_whose_module_the_plan_lacks_does_not_exist(): void
    {
        $this->lessonFor($this->schoolClass, '2026-10-23 10:00:00');
        $this->downgradeToBase();

        $report = $this->handover();
        $keys = array_column($this->snapshot($report), 'key');

        $this->assertNotContains('handover_work', $keys, 'sem o módulo das aulas não há bloco das aulas');
        $this->assertContains('handover_assessment', $keys);
        $this->assertContains('handover_pending', $keys);
        $this->assertStringNotContainsString('sem sumário', $this->everythingIn($report), 'nem a linha dos sumários nas pendências');
    }

    #[Test]
    public function no_section_of_the_handover_is_rewritable_by_the_writing_assistant(): void
    {
        $this->assertSame([], SectionCatalogue::rewritableKeysFor(ReportType::ClassHandover));
    }

    #[Test]
    public function the_number_of_queries_does_not_grow_with_the_class(): void
    {
        $queriesToCompose = function (): int {
            // As duas medições partem do mesmo ponto: os direitos do plano resolvem-se uma
            // vez por pedido e ficam em memória — sem isto, uma contaria a resolução e a
            // outra não.
            app(Entitlements::class)->flush();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->handover(['name_students' => true]);
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $populate = function (int $students, int $offset): void {
            for ($index = 1; $index <= $students; $index++) {
                $enrollment = $this->enroll("Aluno {$offset}-{$index}", ['class_number' => $offset + $index]);
                $this->measure([], [$enrollment]);
                $this->classificationFor($enrollment, ClassificationStatus::Proposed);
                $this->summarise($this->lessonFor(
                    $this->schoolClass,
                    sprintf('2026-10-%02d %02d:00:00', $index, 8 + intdiv($offset, 100)),
                    50,
                    ['status' => 'taught', 'outcome' => 'taught', 'lesson_number' => $offset + $index],
                ));
                $this->instrumentFor($this->schoolClass, "Ficha {$offset}-{$index}", '2026-10-20', InstrumentStatus::InCorrection);
            }
        };

        $populate(3, 0);
        // Uma primeira composição, fora da medição: aquece o que só se carrega uma vez
        // por processo (as relações já carregadas no modelo da turma).
        $queriesToCompose();
        $small = $queriesToCompose();

        $populate(12, 100);
        $large = $queriesToCompose();

        $this->assertSame($small, $large, 'uma turma cinco vezes maior custa as mesmas consultas: nenhuma por aluno, por aula ou por elemento');
    }
}
