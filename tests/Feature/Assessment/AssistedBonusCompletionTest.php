<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicPeriod;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\InstrumentType;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\SubjectParticipation;
use App\Models\SubjectParticipationReason;
use App\Models\SubjectParticipationState;
use App\Services\Assessment\CompleteCorrection;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\InstrumentCompleteness;
use App\Services\Assessment\RecordScores;
use App\Support\Assessment\CorrectionWorkflowException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

/**
 * Conclusão assistida dos bónus vazios (decisão do responsável, 23/12/2026).
 *
 * Três estados: obrigatórias por corrigir → recusa; só bónus vazios → o professor
 * confirma «Concluir sem atribuir bónus» e as células vazias recebem 0 com marca
 * própria; tudo decidido → conclui como sempre. «Vazio não é zero» mantém-se: o 0
 * só nasce de uma decisão expressa, distingue-se de um 0 escrito à mão e desfaz-se
 * ao reabrir.
 */
class AssistedBonusCompletionTest extends CorrectionWorkflowTest
{
    /**
     * Two mandatory questions (50 + 50) and one bonus question (5), «Criatividade».
     */
    protected function withBonus(SchoolClass $class): Instrument
    {
        return app(InstrumentBuilder::class)->create($class, [
            'academic_period_id' => AcademicPeriod::where('academic_year_id', $class->academic_year_id)->firstOrFail()->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => 'Texto de opinião',
            'applied_on' => '2026-10-15',
            'status' => 'prepared',
            'counts_toward_classification' => true,
            'purpose' => 'summative',
            'total_points' => 100,
            'allow_bonus' => true,
        ], [
            ['code' => 'Q1', 'points_possible' => 50],
            ['code' => 'Q2', 'points_possible' => 50],
            ['code' => 'B', 'label' => 'Criatividade', 'points_possible' => 5, 'is_bonus' => true],
        ]);
    }

    /**
     * @param  array<int, array<string, int|float|string|null>>  $plan  enrollment id => [code => points | state]
     */
    protected function mark(Instrument $instrument, array $plan): void
    {
        $items = $instrument->items()->get()->keyBy('code');
        $cells = [];
        foreach ($plan as $enrollmentId => $marks) {
            foreach ($marks as $code => $mark) {
                $cells[] = is_string($mark)
                    ? ['enrollment_id' => $enrollmentId, 'instrument_item_id' => $items[$code]->id, 'result_state' => $mark, 'lock_version' => 0]
                    : ['enrollment_id' => $enrollmentId, 'instrument_item_id' => $items[$code]->id, 'result_state' => 'assessed', 'points_earned' => (float) $mark, 'lock_version' => 0];
            }
        }
        app(RecordScores::class)->save($instrument, $cells, $this->user);
    }

    /**
     * @return array<string, array{0: string, 1: string|null, 2: string|null}>
     */
    protected function cells(Instrument $instrument): array
    {
        return DB::table('student_item_scores')->where('instrument_id', $instrument->id)->orderBy('id')->get()
            // Números normalizados: o SQLite devolve «0», o MySQL «0.0000».
            ->mapWithKeys(fn ($row) => [$row->enrollment_id.':'.$row->instrument_item_id => [$row->result_state, $row->points_earned === null ? null : number_format((float) $row->points_earned, 4, '.', ''), $row->state_reason]])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function completion(Instrument $instrument): array
    {
        return app(InstrumentCompleteness::class)->completion($instrument);
    }

    #[Test]
    public function os_tres_estados_bloqueado_so_bonus_e_pronto(): void
    {
        $this->inTenant(function (): void {
            $class = $this->schoolClass();
            [$a, $b] = [$this->enroll($class), $this->enroll($class)];
            $instrument = $this->withBonus($class);

            $this->mark($instrument, [$a->id => ['Q1' => 40, 'Q2' => 45]]);
            $state = $this->completion($instrument);
            $this->assertSame(InstrumentCompleteness::COMPLETION_BLOCKED, $state['state']);
            $this->assertSame(1, $state['mandatory_pending_students'], 'O aluno B tem obrigatórias por corrigir.');

            $this->mark($instrument, [$b->id => ['Q1' => 30, 'Q2' => 30, 'B' => 2]]);
            $state = $this->completion($instrument);
            $this->assertSame(InstrumentCompleteness::COMPLETION_BONUS_ONLY, $state['state']);
            $this->assertSame(1, $state['bonus_pending_students']);
            $this->assertSame(1, $state['bonus_pending_cells']);
            $this->assertSame([['item_ulid' => $instrument->items()->where('code', 'B')->value('ulid'), 'code' => 'B', 'label' => 'Criatividade', 'students' => 1, 'cells' => 1]], $state['bonus_pending']);

            $this->mark($instrument, [$a->id => ['B' => 0]]);
            $this->assertSame(InstrumentCompleteness::COMPLETION_READY, $this->completion($instrument)['state']);
        });
    }

    #[Test]
    public function so_bonus_o_botao_fica_disponivel_e_a_grelha_recebe_a_sintese(): void
    {
        $this->inTenant(function (): void {
            $class = $this->schoolClass();
            $a = $this->enroll($class);
            $instrument = $this->withBonus($class);
            $this->mark($instrument, [$a->id => ['Q1' => 40, 'Q2' => 45]]);

            $props = $this->actingAs($this->user)->get("/instruments/{$instrument->ulid}")->viewData('page')['props']['instrument'];

            $this->assertTrue($props['can_complete']);
            $this->assertSame(0, $props['pending_count'], 'Bónus vazios não contam como «por avaliar».');
            $this->assertSame([], $props['pending_students']);
            $this->assertSame('bonus_only', $props['completion']['state']);
            $this->assertSame(1, $props['completion']['bonus_pending_students']);
            $this->assertSame(64, strlen($props['completion']['bonus_fingerprint']));
        });
    }

    #[Test]
    public function sem_confirmacao_recusa_e_nao_grava_nada(): void
    {
        $this->inTenant(function (): void {
            $class = $this->schoolClass();
            $a = $this->enroll($class);
            $instrument = $this->withBonus($class);
            $this->mark($instrument, [$a->id => ['Q1' => 40, 'Q2' => 45]]);
            $before = $this->cells($instrument);

            $this->actingAs($this->user)->post("/instruments/{$instrument->ulid}/complete")->assertSessionHasErrors('status');

            $this->assertSame($before, $this->cells($instrument));
            $this->assertSame(InstrumentStatus::InCorrection, $instrument->fresh()->status);
        });
    }

    #[Test]
    public function com_confirmacao_regista_zero_marcado_so_nas_celulas_de_bonus_vazias_e_conclui(): void
    {
        $this->inTenant(function (): void {
            $class = $this->schoolClass();
            [$a, $b, $c] = [$this->enroll($class), $this->enroll($class), $this->enroll($class)];
            $instrument = $this->withBonus($class);
            $bonus = $instrument->items()->where('code', 'B')->firstOrFail();
            $this->mark($instrument, [
                $a->id => ['Q1' => 40, 'Q2' => 45],          // bónus vazio
                $b->id => ['Q1' => 30, 'Q2' => 30, 'B' => 3], // bónus atribuído
                $c->id => ['Q1' => 'absent', 'Q2' => 'absent', 'B' => 'not_applicable'], // estados válidos
            ]);
            $before = $this->cells($instrument);
            $fingerprint = $this->completion($instrument)['bonus_fingerprint'];

            $this->actingAs($this->user)
                ->post("/instruments/{$instrument->ulid}/complete", ['confirm_empty_bonus' => true, 'bonus_fingerprint' => $fingerprint])
                ->assertSessionHasNoErrors();

            $after = $this->cells($instrument);
            $this->assertSame(InstrumentStatus::Completed, $instrument->fresh()->status);
            $this->assertSame(['assessed', '0.0000', InstrumentCompleteness::BONUS_NOT_AWARDED], $after[$a->id.':'.$bonus->id]);
            unset($after[$a->id.':'.$bonus->id]);
            $this->assertSame($before, $after, 'Todos os outros valores e estados ficam intactos.');
            $this->assertDatabaseHas('audit_events', ['event' => 'instrument.correction_completed']);
            $this->assertStringContainsString('1 célula(s) de bónus', (string) DB::table('audit_events')->where('event', 'instrument.correction_completed')->value('summary'));
        });
    }

    #[Test]
    public function uma_confirmacao_desatualizada_e_recusada_sem_gravar(): void
    {
        $this->inTenant(function (): void {
            $class = $this->schoolClass();
            [$a, $b] = [$this->enroll($class), $this->enroll($class)];
            $instrument = $this->withBonus($class);
            $this->mark($instrument, [$a->id => ['Q1' => 40, 'Q2' => 45], $b->id => ['Q1' => 30, 'Q2' => 30, 'B' => 3]]);
            $fingerprint = $this->completion($instrument)['bonus_fingerprint'];

            // Outra aba apaga o bónus do B: passam a ser 2 células vazias, não 1.
            $bonus = $instrument->items()->where('code', 'B')->firstOrFail();
            $row = StudentItemScore::where('instrument_item_id', $bonus->id)->where('enrollment_id', $b->id)->firstOrFail();
            app(RecordScores::class)->save($instrument, [['enrollment_id' => $b->id, 'instrument_item_id' => $bonus->id, 'result_state' => 'pending', 'lock_version' => $row->lock_version]], $this->user);
            $before = $this->cells($instrument);

            $this->actingAs($this->user)
                ->post("/instruments/{$instrument->ulid}/complete", ['confirm_empty_bonus' => true, 'bonus_fingerprint' => $fingerprint])
                ->assertSessionHasErrors('status');

            $this->assertSame($before, $this->cells($instrument));
            $this->assertSame(InstrumentStatus::InCorrection, $instrument->fresh()->status);
        });
    }

    #[Test]
    public function com_obrigatorias_por_corrigir_a_recusa_e_rigorosa_e_nada_e_gravado(): void
    {
        $this->inTenant(function (): void {
            $class = $this->schoolClass();
            [$a, $b] = [$this->enroll($class), $this->enroll($class)];
            $instrument = $this->withBonus($class);
            $this->mark($instrument, [$a->id => ['Q1' => 40, 'Q2' => 45], $b->id => ['Q1' => 30]]);
            $before = $this->cells($instrument);

            try {
                app(CompleteCorrection::class)->complete($instrument, $this->user, true, str_repeat('0', 64));
                $this->fail('Devia recusar.');
            } catch (CorrectionWorkflowException $exception) {
                $this->assertSame('Ainda existe 1 aluno com questões obrigatórias por corrigir.', $exception->getMessage());
            }

            $this->assertSame($before, $this->cells($instrument));
        });
    }

    #[Test]
    public function um_aluno_que_entrou_depois_nao_recebe_zero(): void
    {
        $this->inTenant(function (): void {
            $class = $this->schoolClass();
            $a = $this->enroll($class);
            $late = $this->enroll($class, '2026-11-01'); // depois de 15/10: o elemento não se aplica
            $instrument = $this->withBonus($class);
            $this->mark($instrument, [$a->id => ['Q1' => 40, 'Q2' => 45]]);

            app(CompleteCorrection::class)->complete($instrument, $this->user, true, $this->completion($instrument)['bonus_fingerprint']);

            $this->assertSame(0, StudentItemScore::where('enrollment_id', $late->id)->count());
        });
    }

    #[Test]
    public function a_grelha_nao_consegue_forjar_a_marca_e_editar_tira_a_marca(): void
    {
        $this->inTenant(function (): void {
            $class = $this->schoolClass();
            $a = $this->enroll($class);
            $instrument = $this->withBonus($class);
            $bonus = $instrument->items()->where('code', 'B')->firstOrFail();
            $this->mark($instrument, [$a->id => ['Q1' => 40, 'Q2' => 45]]);

            $this->actingAs($this->user)->post("/instruments/{$instrument->ulid}/scores", ['cells' => [[
                'enrollment_id' => $a->id, 'instrument_item_id' => $bonus->id, 'result_state' => 'assessed',
                'points_earned' => 0, 'lock_version' => 0, 'state_reason' => InstrumentCompleteness::BONUS_NOT_AWARDED,
            ]]]);

            $this->assertNull(StudentItemScore::where('instrument_item_id', $bonus->id)->where('enrollment_id', $a->id)->value('state_reason'));
        });
    }

    #[Test]
    public function reabrir_repoe_vazias_so_as_celulas_ainda_marcadas(): void
    {
        $this->inTenant(function (): void {
            $class = $this->schoolClass();
            [$a, $b] = [$this->enroll($class), $this->enroll($class)];
            $instrument = $this->withBonus($class);
            $bonus = $instrument->items()->where('code', 'B')->firstOrFail();
            $this->mark($instrument, [$a->id => ['Q1' => 40, 'Q2' => 45], $b->id => ['Q1' => 30, 'Q2' => 30]]);

            app(CompleteCorrection::class)->complete($instrument, $this->user, true, $this->completion($instrument)['bonus_fingerprint']);
            app(CompleteCorrection::class)->reopen($instrument->fresh(), $this->user);
            $this->assertSame(0, StudentItemScore::where('instrument_item_id', $bonus->id)->count(), 'Reabrir devolve a decisão: as duas voltam a vazias.');

            // De novo, mas agora o professor altera a do B para 1 antes de reabrir.
            app(CompleteCorrection::class)->complete($instrument->fresh(), $this->user, true, $this->completion($instrument)['bonus_fingerprint']);
            app(CompleteCorrection::class)->reopen($instrument->fresh(), $this->user);
            app(CompleteCorrection::class)->complete($instrument->fresh(), $this->user, true, $this->completion($instrument)['bonus_fingerprint']);
            $instrument->fresh()->update(['status' => InstrumentStatus::InCorrection]);
            $row = StudentItemScore::where('instrument_item_id', $bonus->id)->where('enrollment_id', $b->id)->firstOrFail();
            $this->actingAs($this->user)->post("/instruments/{$instrument->ulid}/scores", ['cells' => [[
                'enrollment_id' => $b->id, 'instrument_item_id' => $bonus->id, 'result_state' => 'assessed',
                'points_earned' => 1, 'lock_version' => $row->lock_version, 'state_reason' => InstrumentCompleteness::BONUS_NOT_AWARDED,
            ]]]);
            $instrument->fresh()->update(['status' => InstrumentStatus::Completed]);

            app(CompleteCorrection::class)->reopen($instrument->fresh(), $this->user);

            $this->assertNull(StudentItemScore::where('instrument_item_id', $bonus->id)->where('enrollment_id', $a->id)->first(), 'A ainda marcada: volta a vazia.');
            $this->assertSame(1.0, (float) StudentItemScore::where('instrument_item_id', $bonus->id)->where('enrollment_id', $b->id)->value('points_earned'), 'A do B foi editada: fica como o professor a deixou.');
        });
    }

    #[Test]
    public function um_segundo_envio_nao_grava_outra_vez(): void
    {
        $this->inTenant(function (): void {
            $class = $this->schoolClass();
            $a = $this->enroll($class);
            $instrument = $this->withBonus($class);
            $this->mark($instrument, [$a->id => ['Q1' => 40, 'Q2' => 45]]);
            $fingerprint = $this->completion($instrument)['bonus_fingerprint'];

            $this->actingAs($this->user)->post("/instruments/{$instrument->ulid}/complete", ['confirm_empty_bonus' => true, 'bonus_fingerprint' => $fingerprint]);
            $after = $this->cells($instrument);
            $this->actingAs($this->user)->post("/instruments/{$instrument->ulid}/complete", ['confirm_empty_bonus' => true, 'bonus_fingerprint' => $fingerprint])->assertSessionHasErrors('status');

            $this->assertSame($after, $this->cells($instrument));
        });
    }

    #[Test]
    public function a_ausencia_integral_nao_pede_bonus_nem_recebe_zero(): void
    {
        $this->inTenant(function (): void {
            $class = $this->schoolClass();
            [$present, $absent, $mixed] = [$this->enroll($class), $this->enroll($class), $this->enroll($class)];
            $instrument = $this->withBonus($class);
            $bonus = $instrument->items()->where('code', 'B')->firstOrFail();
            $this->mark($instrument, [
                $present->id => ['Q1' => 40, 'Q2' => 45],
                $absent->id => ['Q1' => 'absent', 'Q2' => 'absent_justified'],
                // Falta e dispensa: a dispensa não é aplicável, continua a ser ausência integral.
                $mixed->id => ['Q1' => 'absent', 'Q2' => 'exempt'],
            ]);

            $state = $this->completion($instrument);
            $this->assertSame(InstrumentCompleteness::COMPLETION_BONUS_ONLY, $state['state']);
            $this->assertSame([['enrollment_id' => $present->id, 'instrument_item_id' => $bonus->id]], $state['empty_bonus_cells']);
            $this->assertSame(1, $state['bonus_pending_students']);
            $this->assertSame([], $state['blocking_enrollment_ids']);

            app(CompleteCorrection::class)->complete($instrument, $this->user, true, $state['bonus_fingerprint']);

            $this->assertSame(InstrumentStatus::Completed, $instrument->fresh()->status);
            $this->assertSame(0, StudentItemScore::where('instrument_item_id', $bonus->id)->whereIn('enrollment_id', [$absent->id, $mixed->id])->count(), 'Quem faltou a tudo nunca recebe um 0 «classificado».');
        });
    }

    #[Test]
    public function so_ausentes_com_bonus_em_branco_conclui_sem_confirmacao(): void
    {
        $this->inTenant(function (): void {
            $class = $this->schoolClass();
            $a = $this->enroll($class);
            $instrument = $this->withBonus($class);
            $this->mark($instrument, [$a->id => ['Q1' => 'absent', 'Q2' => 'absent']]);
            $before = $this->cells($instrument);

            $this->assertSame(InstrumentCompleteness::COMPLETION_READY, $this->completion($instrument)['state']);
            $this->assertTrue(app(InstrumentCompleteness::class)->for($instrument)['complete']);
            $this->actingAs($this->user)->post("/instruments/{$instrument->ulid}/complete")->assertSessionHasNoErrors();

            $this->assertSame(InstrumentStatus::Completed, $instrument->fresh()->status);
            $this->assertSame($before, $this->cells($instrument));
        });
    }

    #[Test]
    public function uma_ausencia_parcial_continua_a_pedir_a_decisao_sobre_o_bonus(): void
    {
        $this->inTenant(function (): void {
            $class = $this->schoolClass();
            $a = $this->enroll($class);
            $instrument = $this->withBonus($class);
            $this->mark($instrument, [$a->id => ['Q1' => 'absent', 'Q2' => 45]]);

            $state = $this->completion($instrument);
            $this->assertSame(InstrumentCompleteness::COMPLETION_BONUS_ONLY, $state['state']);
            $this->assertSame(1, $state['bonus_pending_cells']);
        });
    }

    #[Test]
    public function quem_nao_frequentava_na_data_nao_bloqueia_nem_recebe_zero(): void
    {
        $this->inTenant(function (): void {
            $class = $this->schoolClass();
            [$a, $away] = [$this->enroll($class), $this->enroll($class)];
            $instrument = $this->withBonus($class);
            SubjectParticipation::create([
                'enrollment_id' => $away->id, 'state' => SubjectParticipationState::NotAttending,
                'reason' => SubjectParticipationReason::AlternativeSubject, 'reason_detail' => 'PLNM',
                'effective_from' => '2026-10-01', 'effective_until' => null,
            ]);
            $this->mark($instrument, [$a->id => ['Q1' => 40, 'Q2' => 45]]);

            $state = $this->completion($instrument);
            $this->assertSame(InstrumentCompleteness::COMPLETION_BONUS_ONLY, $state['state']);
            $this->assertSame(0, $state['mandatory_pending_students']);
            $this->assertSame(1, $state['bonus_pending_cells']);

            app(CompleteCorrection::class)->complete($instrument, $this->user, true, $state['bonus_fingerprint']);

            $this->assertSame(0, StudentItemScore::where('enrollment_id', $away->id)->count());
        });
    }
}
