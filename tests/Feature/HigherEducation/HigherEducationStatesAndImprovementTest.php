<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\HigherEducation\ConcludeImprovementRecords;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationScoreEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

/**
 * E2 — estados e melhoria das duas UC locais (dados fictícios). Regras confirmadas pela
 * docente: o acréscimo de melhoria aplica-se também a quem já está aprovado, até 1,5, antes
 * do arredondamento, não compensa mínimos, teto 20. Um resultado que ainda pode mudar por
 * uma decisão pendente nunca se apresenta como concluído.
 */
class HigherEducationStatesAndImprovementTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    #[Test]
    public function an_approved_student_without_an_improvement_decision_is_provisional_not_concluded(): void
    {
        $this->higherUnit();
        $this->grade('14.00', '14.00')->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertSame('approved', $result['periodic_state']);
        $this->assertSame(14, $result['periodic_final'], 'o resultado atual');
        $this->assertSame('pending', $result['improvement_state']);
        $this->assertSame('provisional', $result['conclusion'], '«Aprovado · melhoria por decidir»: ainda pode mudar');
    }

    #[Test]
    public function the_confirmed_examples_conclude_once_the_improvement_is_decided(): void
    {
        $this->higherUnit(students: 2);
        $this->grade('14.00', '14.00', ['value' => '1.50', 'justification' => 'Trabalho adicional fictício'])->assertSessionHasNoErrors();
        $this->grade('9.00', '9.00', ['value' => '0.50', 'justification' => 'Trabalho adicional fictício'], student: 1)->assertSessionHasNoErrors();

        $first = $this->resultFor(0);
        $this->assertSame('15.50', $first['adjusted']);
        $this->assertSame(16, $first['periodic_final']);
        $this->assertSame('1.50', $first['improvement_applied']);
        $this->assertSame('concluded', $first['conclusion']);

        $second = $this->resultFor(1);
        $this->assertSame('9.50', $second['adjusted']);
        $this->assertSame(10, $second['periodic_final']);
        $this->assertSame('concluded', $second['conclusion']);
    }

    #[Test]
    public function the_assigned_and_the_applied_improvement_differ_at_the_cap_of_twenty(): void
    {
        $this->higherUnit();
        $this->grade('19.00', '19.00', ['value' => '1.50', 'justification' => 'Trabalho adicional fictício'])->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertSame('1.50', $result['improvement'], 'atribuído');
        $this->assertSame('1.00', $result['improvement_applied'], 'efetivo');
        $this->assertSame('20.00', $result['adjusted']);
        $this->assertSame(20, $result['periodic_final']);
    }

    #[Test]
    public function below_the_threshold_with_zero_decided_is_not_approved_in_continuous_assessment_and_goes_to_exam(): void
    {
        // T06: depois da decisão, nunca «falta decidir a melhoria».
        $this->higherUnit();
        $this->grade('9.00', '9.00', ['value' => '0', 'justification' => 'Sem trabalho adicional'])->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertSame('exam_required', $result['periodic_state']);
        $this->assertSame(['global_minimum'], $result['reasons']);
        $this->assertSame('zero', $result['improvement_state']);
        $this->assertSame('exam_pending', $result['conclusion']);
    }

    #[Test]
    public function missing_scores_mean_insufficient_information_never_a_result(): void
    {
        $this->higherUnit();
        $this->grade('12.00', null)->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertSame('awaiting_scores', $result['improvement_state']);
        $this->assertSame('insufficient', $result['conclusion']);
        $this->assertNull($result['periodic_final']);
    }

    #[Test]
    public function concluding_the_improvement_records_shows_the_counts_and_only_writes_zero_for_eligible_students_without_a_decision(): void
    {
        $this->higherUnit(students: 6);
        $this->grade('14.00', '14.00', ['value' => '1.00', 'justification' => 'Trabalho fictício'], student: 0)->assertSessionHasNoErrors(); // atribuído
        $this->grade('12.00', '12.00', ['value' => '0', 'justification' => 'Sem trabalho'], student: 1)->assertSessionHasNoErrors();        // zero
        $this->grade('15.00', '13.00', student: 2)->assertSessionHasNoErrors();                                                             // aprovado, sem decisão
        $this->grade('9.00', '9.00', student: 3)->assertSessionHasNoErrors();                                                               // abaixo, sem decisão
        $this->grade('7.00', '15.00', student: 4)->assertSessionHasNoErrors();                                                              // mínimo falhado: não aplicável
        $this->grade('12.00', null, student: 5)->assertSessionHasNoErrors();                                                                // prova por lançar

        $closing = $this->unitProps()['improvementClosing'];
        $this->assertSame(['assigned' => 1, 'zero' => 1, 'pending' => 2, 'not_applicable' => 1, 'awaiting_scores' => 1], $closing['counts']);
        $pending = $closing['pending'];
        $this->assertEqualsCanonicalizing([$this->heEnrollments[2]->ulid, $this->heEnrollments[3]->ulid], $pending);

        $operation = (string) Str::ulid();
        $this->heAct()->post($this->concludeUrl(), ['operation' => $operation, 'pending' => $pending, 'fingerprint' => $closing['fingerprint']])->assertSessionHasNoErrors();

        $values = DB::table('higher_education_improvements')->pluck('value', 'enrollment_id')->map(fn ($value) => number_format((float) $value, 2, '.', ''))->all();
        $this->assertSame('1.00', $values[$this->heEnrollments[0]->id], 'atribuído intacto');
        $this->assertSame('0.00', $values[$this->heEnrollments[1]->id]);
        $this->assertSame('0.00', $values[$this->heEnrollments[2]->id]);
        $this->assertSame('0.00', $values[$this->heEnrollments[3]->id]);
        $this->assertArrayNotHasKey($this->heEnrollments[4]->id, $values, 'não aplicável: nada registado');
        $this->assertArrayNotHasKey($this->heEnrollments[5]->id, $values, 'por lançar: nada registado');

        $events = DB::table('higher_education_score_events')->where('operation_ulid', $operation)->get();
        $this->assertCount(2, $events);
        $this->assertSame([HigherEducationScoreEvent::ACTION_IMPROVEMENT_BULK_ZERO], $events->pluck('action')->unique()->values()->all());
        $this->assertNotNull($events->first()->recorded_by);
        $this->assertNotNull($events->first()->created_at);

        $this->assertSame('concluded', $this->resultFor(2)['conclusion'], 'aprovado com 14, agora concluído');
        $this->assertSame('exam_pending', $this->resultFor(3)['conclusion'], 'abaixo do limiar: segue para exame');
    }

    #[Test]
    public function repeating_the_same_conclusion_or_a_stale_preview_never_duplicates_or_overwrites(): void
    {
        $this->higherUnit(students: 2);
        $this->grade('14.00', '14.00')->assertSessionHasNoErrors();
        $this->grade('13.00', '13.00', student: 1)->assertSessionHasNoErrors();
        $preview = $this->unitProps()['improvementClosing'];
        $pending = $preview['pending'];
        $operation = (string) Str::ulid();

        // Entretanto, outra janela atribui 1,00 ao segundo estudante.
        $this->grade('13.00', '13.00', ['value' => '1.00', 'justification' => 'Trabalho fictício'], student: 1)->assertSessionHasNoErrors();

        // A pré-visualização já não corresponde: recusado, nada escrito.
        $this->heAct()->post($this->concludeUrl(), ['operation' => $operation, 'pending' => $pending, 'fingerprint' => $preview['fingerprint']])->assertSessionHasErrors('conclude');
        $this->assertSame(1, DB::table('higher_education_improvements')->count());

        // Com a pré-visualização atual: só o primeiro; repetir a operação não duplica nada.
        $current = $this->unitProps()['improvementClosing'];
        $this->heAct()->post($this->concludeUrl(), ['operation' => $operation, 'pending' => $current['pending'], 'fingerprint' => $current['fingerprint']])->assertSessionHasNoErrors();
        // Repetir a mesma operação (falha de ligação, duplo clique): não duplica nada.
        $this->heAct()->post($this->concludeUrl(), ['operation' => $operation, 'pending' => $current['pending'], 'fingerprint' => $current['fingerprint']])->assertSessionHasNoErrors();

        $this->assertSame(2, DB::table('higher_education_improvements')->count());
        $this->assertSame(0, bccomp('1.00', (string) DB::table('higher_education_improvements')->where('enrollment_id', $this->heEnrollments[1]->id)->value('value'), 2));
        $this->assertSame(1, DB::table('higher_education_score_events')->where('action', HigherEducationScoreEvent::ACTION_IMPROVEMENT_BULK_ZERO)->count());
    }

    #[Test]
    public function a_conclusion_confirmed_over_a_stale_preview_is_refused_even_when_the_pending_list_did_not_change(): void
    {
        // Revisão externa da #381: a pré-visualização mostrava um estudante aprovado com 14; noutra janela
        // uma classificação é corrigida e a média passa a 9 (mínimos cumpridos). Continua elegível e sem
        // decisão — a lista de pendentes é igual —, mas a consequência do zero mudou: agora segue para exame.
        $this->higherUnit();
        $this->grade('14.00', '14.00')->assertSessionHasNoErrors();
        $preview = $this->unitProps()['improvementClosing'];

        $this->grade('9.00', '9.00')->assertSessionHasNoErrors();
        $this->assertSame($preview['pending'], $this->unitProps()['improvementClosing']['pending'], 'a lista de pendentes não mudou');

        $this->heAct()->post($this->concludeUrl(), [
            'operation' => (string) Str::ulid(),
            'pending' => $preview['pending'],
            'fingerprint' => $preview['fingerprint'] ?? null,
        ])->assertSessionHasErrors('conclude');

        $this->assertSame(0, DB::table('higher_education_improvements')->count(), 'nada foi registado');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function changesAfterThePreview(): array
    {
        return [
            'nota que muda a aprovação' => ['grade'],
            'falta corrigida noutra prova' => ['absence'],
            'melhoria registada noutra janela' => ['improvement'],
            'tentativa de exame registada' => ['exam'],
        ];
    }

    #[Test]
    #[DataProvider('changesAfterThePreview')]
    public function any_relevant_change_after_the_preview_refuses_the_conclusion(string $change): void
    {
        $this->higherUnit(students: 3);
        $this->grade('14.00', '14.00')->assertSessionHasNoErrors();
        $this->grade('12.00', '12.00', student: 1)->assertSessionHasNoErrors();
        $this->grade('6.00', '7.00', student: 2)->assertSessionHasNoErrors();
        $preview = $this->unitProps()['improvementClosing'];

        match ($change) {
            'grade' => $this->grade('9.00', '9.00')->assertSessionHasNoErrors(),
            'absence' => $this->grade('14.00', null, secondStatus: 'absent')->assertSessionHasNoErrors(),
            'improvement' => $this->grade('12.00', '12.00', ['value' => '0.50', 'justification' => 'Fictícia'], student: 1)->assertSessionHasNoErrors(),
            'exam' => $this->examAttempt('12.00', student: 2)->assertSessionHasNoErrors(),
        };

        $this->heAct()->post($this->concludeUrl(), [
            'operation' => (string) Str::ulid(),
            'pending' => $preview['pending'],
            'fingerprint' => $preview['fingerprint'] ?? null,
        ])->assertSessionHasErrors('conclude');

        $this->assertSame(0, DB::table('higher_education_score_events')->where('action', HigherEducationScoreEvent::ACTION_IMPROVEMENT_BULK_ZERO)->count(), "nada registado: {$change}");
    }

    #[Test]
    public function a_regime_without_improvement_never_leaves_decisions_pending(): void
    {
        // Orientação do responsável: a regra das UC locais (acréscimo de melhoria, também para aprovados)
        // nunca se aplica a um regime que não a configurou. Melhoria máxima 0 = este regime não tem acréscimo.
        $this->higherUnit();
        $this->saveRegime(['improvement_max' => '0', 'components' => $this->currentComponents()])->assertSessionHasNoErrors();
        $this->grade('14.00', '14.00')->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertSame('not_offered', $result['improvement_state']);
        $this->assertSame('concluded', $result['conclusion'], 'aprovado e concluído: nada fica à espera de uma decisão de melhoria');
        $this->assertSame(0, $this->unitProps()['improvementClosing']['counts']['pending']);
    }

    #[Test]
    public function every_history_action_fits_the_action_column(): void
    {
        // Revisão da #381: «improvement_concluded_zero» (26) não cabia em string(24) — erro 1406 em MySQL estrito.
        foreach (HigherEducationScoreEvent::ACTIONS as $action) {
            $this->assertLessThanOrEqual(24, strlen($action), $action);
        }
        // E nenhuma ação escrita no código fica fora da lista fechada.
        $written = [];
        foreach (array_merge(glob(app_path('Actions/HigherEducation/*.php')) ?: [], glob(app_path('Services/HigherEducation/*.php')) ?: []) as $file) {
            preg_match_all("/'action' => '([a-z_]+)'/", (string) file_get_contents($file), $matches);
            $written = [...$written, ...$matches[1]];
        }
        $this->assertSame([], array_values(array_diff(array_unique($written), HigherEducationScoreEvent::ACTIONS)));
    }

    #[Test]
    public function without_improvement_a_student_below_the_threshold_goes_straight_to_exam(): void
    {
        $this->higherUnit();
        $this->saveRegime(['improvement_max' => '0', 'components' => $this->currentComponents()])->assertSessionHasNoErrors();
        $this->grade('9.00', '9.00')->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertSame('exam_required', $result['periodic_state']);
        $this->assertSame(['global_minimum'], $result['reasons']);
        $this->assertSame('exam_pending', $result['conclusion']);
    }

    #[Test]
    public function the_collective_conclusion_only_touches_active_enrollments(): void
    {
        $this->higherUnit(students: 2);
        $this->grade('14.00', '14.00')->assertSessionHasNoErrors();
        $this->grade('13.00', '13.00', student: 1)->assertSessionHasNoErrors();
        DB::table('enrollments')->where('id', $this->heEnrollments[1]->id)->update(['status' => 'left']);

        $closing = $this->unitProps()['improvementClosing'];
        $this->assertSame([$this->heEnrollments[0]->ulid], $closing['pending']);
        $this->assertSame(1, $closing['counts']['pending']);
        $this->heAct()->post($this->concludeUrl(), ['operation' => (string) Str::ulid(), 'pending' => $closing['pending'], 'fingerprint' => $closing['fingerprint']])->assertSessionHasNoErrors();

        $this->assertSame(0, DB::table('higher_education_improvements')->where('enrollment_id', $this->heEnrollments[1]->id)->count(), 'a inscrição que saiu não recebe o zero coletivo');
    }

    #[Test]
    public function a_considered_attempt_decided_before_the_attempts_changed_is_stale_and_must_be_decided_again(): void
    {
        $this->higherUnit();
        $this->grade('6.00', '7.00')->assertSessionHasNoErrors();
        $this->examAttempt('11.00')->assertSessionHasNoErrors();
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames", ['enrollment' => $this->heEnrollments[0]->ulid, 'season' => 'special', 'score' => '13.00', 'status' => 'recorded'])->assertSessionHasNoErrors();
        [, $special] = $this->inTenant($this->heOrganization, fn () => HigherEducationExamAttempt::query()->orderBy('id')->get()->all());
        $this->heAct()->post($this->decisionUrl(), ['enrollment' => $this->heEnrollments[0]->ulid, 'attempt' => $special->ulid, 'reason' => 'Regulamento fictício'])->assertSessionHasNoErrors();
        $this->assertSame(13, $this->resultFor()['simulated_final']);

        // Uma tentativa nova (ou corrigida) depois da decisão: a decisão deixa de se aplicar.
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames", ['enrollment' => $this->heEnrollments[0]->ulid, 'season' => 'appeal', 'score' => '15.00', 'status' => 'recorded'])->assertSessionHasNoErrors();
        $result = $this->resultFor();
        $this->assertSame('teacher_decision', $result['exam_state']);
        $this->assertNull($result['simulated_final']);
        $this->assertSame('provisional', $result['conclusion']);
        $this->assertTrue($result['exam_decision']['stale']);
        $this->assertFalse($result['exam_decision']['in_force']);
    }

    #[Test]
    public function the_generic_template_brings_no_rule_of_the_local_units_and_the_improvement_cap_is_bounded(): void
    {
        // Sem classificações: substituir pelo modelo genérico, que não traz nenhuma regra das UC locais.
        $this->higherUnit();
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/regime/modelo", ['template' => 'two_exams', 'replace' => true, 'revision' => $this->heRegimeRevision()])->assertSessionHasNoErrors();
        $regime = $this->unitProps()['regime'];

        $this->assertSame('0.00', $regime['improvement_max'], 'sem acréscimo de melhoria');
        $this->assertNull($regime['portfolio_cap'], 'sem carteira');
        foreach ($regime['components'] as $component) {
            $this->assertNull($component['minimum_value'], 'sem mínimos por prova');
            $this->assertFalse($component['allows_portfolio']);
        }

        $this->saveRegime(['improvement_max' => '5.01', 'components' => $this->currentComponents()])->assertSessionHasErrors('improvement_max');
    }

    #[Test]
    public function the_preview_says_how_many_students_without_improvement_stay_below_the_threshold(): void
    {
        $this->higherUnit(students: 3);
        $this->grade('14.00', '14.00')->assertSessionHasNoErrors();
        $this->grade('9.00', '9.00', student: 1)->assertSessionHasNoErrors();
        $this->grade('9.20', '9.40', student: 2)->assertSessionHasNoErrors();

        $closing = $this->unitProps()['improvementClosing'];
        $this->assertSame(3, $closing['counts']['pending']);
        $this->assertSame(2, $closing['pending_below_threshold'], 'sem acréscimo, ficam abaixo do limiar e seguem para exame');
    }

    #[Test]
    public function the_justification_of_a_collective_zero_identifies_the_operation(): void
    {
        $this->higherUnit();
        $this->grade('14.00', '14.00')->assertSessionHasNoErrors();
        $closing = $this->unitProps()['improvementClosing'];
        $this->heAct()->post($this->concludeUrl(), ['operation' => (string) Str::ulid(), 'pending' => $closing['pending'], 'fingerprint' => $closing['fingerprint']])->assertSessionHasNoErrors();

        $improvement = $this->inTenant($this->heOrganization, fn () => HigherEducationImprovement::query()->sole());
        $this->assertSame(__(ConcludeImprovementRecords::JUSTIFICATION), $improvement->justification);
    }

    #[Test]
    public function two_approved_attempts_with_different_grades_wait_for_a_recorded_teacher_decision(): void
    {
        // T12: as UC locais não dizem qual tentativa conta — decide o docente, com motivo.
        $this->higherUnit();
        $this->grade('6.00', '7.00')->assertSessionHasNoErrors();
        $this->examAttempt('11.00')->assertSessionHasNoErrors();
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames", ['enrollment' => $this->heEnrollments[0]->ulid, 'season' => 'special', 'score' => '13.00', 'status' => 'recorded'])->assertSessionHasNoErrors();

        $result = $this->resultFor();
        $this->assertSame('teacher_decision', $result['exam_state']);
        $this->assertSame('provisional', $result['conclusion']);
        $this->assertNull($result['simulated_final']);

        [$normal, $special] = $this->inTenant($this->heOrganization, fn () => HigherEducationExamAttempt::query()->orderBy('id')->get()->all());

        // Sem motivo: recusado.
        $this->heAct()->post($this->decisionUrl(), ['enrollment' => $this->heEnrollments[0]->ulid, 'attempt' => $special->ulid, 'reason' => ''])->assertSessionHasErrors('reason');

        $this->heAct()->post($this->decisionUrl(), ['enrollment' => $this->heEnrollments[0]->ulid, 'attempt' => $special->ulid, 'reason' => 'A época especial substitui a normal (regulamento fictício)'])->assertSessionHasNoErrors();
        $result = $this->resultFor();
        $this->assertSame('approved', $result['exam_state']);
        $this->assertSame(13, $result['simulated_final']);
        $this->assertSame($special->ulid, $result['considered_attempt']);
        $this->assertSame('concluded', $result['conclusion']);
        $this->assertSame('A época especial substitui a normal (regulamento fictício)', $result['exam_decision']['reason']);
        $this->assertNotNull($result['exam_decision']['by']);

        // Mudar de decisão sobre uma revisão antiga: recusado; sobre a atual: aceite e registado.
        $this->heAct()->post($this->decisionUrl(), ['enrollment' => $this->heEnrollments[0]->ulid, 'attempt' => $normal->ulid, 'reason' => 'Outra janela'])->assertSessionHasErrors('conflicts.exam_decision');
        $this->heAct()->post($this->decisionUrl(), ['enrollment' => $this->heEnrollments[0]->ulid, 'attempt' => $normal->ulid, 'reason' => 'Correção da decisão', 'revision' => $result['exam_decision']['revision']])->assertSessionHasNoErrors();
        $this->assertSame(11, $this->resultFor()['simulated_final']);
        $this->assertSame(2, DB::table('higher_education_score_events')->where('subject', HigherEducationScoreEvent::SUBJECT_EXAM_DECISION)->count());
    }

    #[Test]
    public function there_is_no_free_choice_when_the_rule_already_determines_the_exam_result(): void
    {
        $this->higherUnit();
        $this->grade('6.00', '7.00')->assertSessionHasNoErrors();
        $this->examAttempt('8.00')->assertSessionHasNoErrors(); // não aprovada
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames", ['enrollment' => $this->heEnrollments[0]->ulid, 'season' => 'appeal', 'score' => '12.00', 'status' => 'recorded'])->assertSessionHasNoErrors();
        [$failed, $approved] = $this->inTenant($this->heOrganization, fn () => HigherEducationExamAttempt::query()->orderBy('id')->get()->all());

        $this->assertSame('approved', $this->resultFor()['exam_state'], 'uma só aprovada: a regra decide');
        $this->heAct()->post($this->decisionUrl(), ['enrollment' => $this->heEnrollments[0]->ulid, 'attempt' => $approved->ulid, 'reason' => 'Tentativa'])->assertSessionHasErrors('attempt');
        $this->heAct()->post($this->decisionUrl(), ['enrollment' => $this->heEnrollments[0]->ulid, 'attempt' => $failed->ulid, 'reason' => 'Tentativa'])->assertSessionHasErrors('attempt');
        $this->assertSame(0, DB::table('higher_education_score_events')->where('subject', HigherEducationScoreEvent::SUBJECT_EXAM_DECISION)->count());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function currentComponents(): array
    {
        return array_map(fn ($component) => [
            'ulid' => $component->ulid, 'label' => $component->label, 'weight' => '50.00', 'minimum_value' => '8.00',
            'minimum_base' => '20.00', 'max_score' => '20.00', 'allows_portfolio' => (bool) $component->allows_portfolio,
        ], $this->heComponents);
    }

    private function concludeUrl(): string
    {
        return "/superior/unidades/{$this->heClass->ulid}/melhorias/concluir";
    }

    private function decisionUrl(): string
    {
        return "/superior/unidades/{$this->heClass->ulid}/exames/decisao";
    }
}
