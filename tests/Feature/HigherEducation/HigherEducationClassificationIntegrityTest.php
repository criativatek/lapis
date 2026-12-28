<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\HigherEducationComponent;
use App\Models\HigherEducationComponentScore;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationRegime;
use App\Models\HigherEducationScoreEvent;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\TestCase;

/**
 * E1 — integridade das classificações do Ensino Superior. Dados fictícios.
 *
 * A proteção está no servidor: os pedidos daqui são feitos diretamente às rotas, sem
 * passar pela interface, como faria um separador antigo, um duplo clique ou um cliente
 * que repete o pedido depois de uma falha de ligação.
 */
class HigherEducationClassificationIntegrityTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    private SchoolClass $class;

    private Enrollment $first;

    private Enrollment $second;

    private HigherEducationComponent $examOne;

    private HigherEducationComponent $examTwo;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->teacher, $this->organization] = $this->personalAccount('Docente Teste Integridade');
        $this->grant();
        $this->actAs($this->teacher, $this->organization)->post('/superior/anos', ['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31'])->assertSessionHasNoErrors();
        $year = $this->inTenant($this->organization, fn () => AcademicYear::query()->where('education_level', EducationLevel::Higher)->sole());
        $this->actAs($this->teacher, $this->organization)->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Unidade Fictícia', 'label' => 'Turma Teste'])->assertSessionHasNoErrors();
        $this->class = $this->inTenant($this->organization, fn () => SchoolClass::query()->where('academic_year_id', $year->id)->sole());
        $this->actAs($this->teacher, $this->organization)->post($this->unit('regime/modelo'), ['template' => 'two_exams_minimums_improvement'])->assertSessionHasNoErrors();
        foreach (['Estudante Fictício A', 'Estudante Fictício B'] as $index => $name) {
            $this->actAs($this->teacher, $this->organization)->post($this->unit('estudantes'), ['name' => $name, 'number' => 'F0'.($index + 1)])->assertSessionHasNoErrors();
        }
        [$this->first, $this->second] = $this->inTenant($this->organization, fn () => $this->class->enrollments()->orderBy('id')->get()->all());
        [$this->examOne, $this->examTwo] = $this->inTenant($this->organization, fn () => $this->regime()->components()->orderBy('position')->get()->all());
    }

    #[Test]
    public function only_the_cells_sent_are_written_and_each_write_is_kept_in_the_history(): void
    {
        $this->saveScores([$this->cell($this->first, $this->examOne, '14.50'), $this->cell($this->first, $this->examTwo, '12.00')])->assertSessionHasNoErrors();
        $this->saveScores([$this->cell($this->second, $this->examOne, '9.00')])->assertSessionHasNoErrors();

        $this->assertSame('14.50', $this->score($this->first, $this->examOne)?->score);
        $this->assertSame('12.00', $this->score($this->first, $this->examTwo)?->score);
        $this->assertNull($this->score($this->second, $this->examTwo));

        $events = $this->events();
        $this->assertCount(3, $events);
        $recorded = $events->firstWhere('enrollment_id', $this->second->id);
        $this->assertSame('recorded', $recorded->action);
        $this->assertNull($recorded->previous_value);
        $this->assertSame('9.00', $recorded->new_value);
        $this->assertSame('20.00', $recorded->max_score);
        $this->assertSame($this->teacher->id, $recorded->recorded_by);
        $this->assertNotNull($recorded->created_at);
    }

    #[Test]
    public function a_stale_tab_cannot_overwrite_a_more_recent_score_and_nothing_of_its_request_is_saved(): void
    {
        // Duas janelas abrem a página com a célula vazia (revisão nula).
        $this->saveScores([$this->cell($this->first, $this->examOne, '14.00')])->assertSessionHasNoErrors();

        // A janela antiga envia outro valor para a mesma célula e um valor válido noutra.
        $this->saveScores([
            $this->cell($this->first, $this->examOne, '11.00'),
            $this->cell($this->second, $this->examOne, '16.00'),
        ])->assertSessionHasErrors("conflicts.scores.{$this->first->ulid}.{$this->examOne->ulid}");

        $this->assertSame('14.00', $this->score($this->first, $this->examOne)?->score);
        $this->assertNull($this->score($this->second, $this->examOne), 'Tudo ou nada: o envio com um conflito não grava nenhuma célula.');
        $this->assertCount(1, $this->events());
    }

    #[Test]
    public function a_request_without_a_revision_cannot_replace_an_existing_score(): void
    {
        $this->saveScores([$this->cell($this->first, $this->examOne, '14.00')])->assertSessionHasNoErrors();

        $this->saveScores([['enrollment' => $this->first->ulid, 'component' => $this->examOne->ulid, 'score' => '0.00', 'status' => 'recorded']])
            ->assertSessionHasErrors("conflicts.scores.{$this->first->ulid}.{$this->examOne->ulid}");

        $this->assertSame('14.00', $this->score($this->first, $this->examOne)?->score);
    }

    #[Test]
    public function a_correction_sent_with_the_current_revision_is_saved_with_the_previous_value(): void
    {
        $this->saveScores([$this->cell($this->first, $this->examOne, '14.00')])->assertSessionHasNoErrors();
        $revision = $this->revision($this->first, $this->examOne);

        $this->saveScores([$this->cell($this->first, $this->examOne, '15.00', revision: $revision)])->assertSessionHasNoErrors();

        $this->assertSame('15.00', $this->score($this->first, $this->examOne)?->score);
        $correction = $this->events()->last();
        $this->assertSame('corrected', $correction->action);
        $this->assertSame('14.00', $correction->previous_value);
        $this->assertSame('15.00', $correction->new_value);
        $this->assertGreaterThan($revision, $this->revision($this->first, $this->examOne));
    }

    #[Test]
    public function a_double_click_or_a_retry_after_a_lost_response_changes_nothing(): void
    {
        $operation = (string) Str::ulid();
        $payload = [$this->cell($this->first, $this->examOne, '14.00')];

        $this->saveScores($payload, operation: $operation)->assertSessionHasNoErrors();
        // O mesmo pedido outra vez (duplo clique ou nova tentativa depois de a ligação cair).
        $this->saveScores($payload, operation: $operation)->assertSessionHasNoErrors();
        // O mesmo valor sem identificador de operação também não é uma alteração.
        $this->saveScores($payload)->assertSessionHasNoErrors();

        $this->assertCount(1, $this->events());
        $this->assertSame('14.00', $this->score($this->first, $this->examOne)?->score);
    }

    #[Test]
    public function a_retried_operation_never_undoes_a_later_change_made_elsewhere(): void
    {
        $operation = (string) Str::ulid();
        $this->saveScores([$this->cell($this->first, $this->examOne, '14.00')], operation: $operation)->assertSessionHasNoErrors();
        $this->saveScores([$this->cell($this->first, $this->examOne, '17.00', revision: $this->revision($this->first, $this->examOne))])->assertSessionHasNoErrors();

        // A resposta do primeiro pedido perdeu-se e o cliente repete-o mais tarde.
        $this->saveScores([$this->cell($this->first, $this->examOne, '14.00')], operation: $operation)->assertSessionHasNoErrors();

        $this->assertSame('17.00', $this->score($this->first, $this->examOne)?->score);
        $this->assertCount(2, $this->events());
    }

    #[Test]
    public function marking_an_absence_keeps_the_previous_score_in_the_history_and_it_can_be_restored(): void
    {
        $this->saveScores([$this->cell($this->first, $this->examOne, '14.50')])->assertSessionHasNoErrors();
        $this->saveScores([['enrollment' => $this->first->ulid, 'component' => $this->examOne->ulid, 'score' => null, 'status' => 'absent', 'revision' => $this->revision($this->first, $this->examOne)]])->assertSessionHasNoErrors();

        $absence = $this->events()->last();
        $this->assertSame('marked_absent', $absence->action);
        $this->assertSame('14.50', $absence->previous_value);
        $this->assertSame('recorded', $absence->previous_status);
        $this->assertSame('absent', $this->score($this->first, $this->examOne)?->status);
        $this->assertNull($this->score($this->first, $this->examOne)?->score);

        // Anular a falta repõe o valor guardado no histórico.
        $this->saveScores([$this->cell($this->first, $this->examOne, $absence->previous_value, revision: $this->revision($this->first, $this->examOne))])->assertSessionHasNoErrors();
        $this->assertSame('14.50', $this->score($this->first, $this->examOne)?->score);
        $this->assertSame('absence_cancelled', $this->events()->last()->action);
    }

    #[Test]
    public function zero_no_score_and_absence_are_three_different_things(): void
    {
        $this->saveScores([
            $this->cell($this->first, $this->examOne, '0'),
            ['enrollment' => $this->second->ulid, 'component' => $this->examOne->ulid, 'score' => null, 'status' => 'absent'],
        ])->assertSessionHasNoErrors();

        $this->assertSame('0.00', $this->score($this->first, $this->examOne)?->score);
        $this->assertSame('recorded', $this->score($this->first, $this->examOne)?->status);
        $this->assertSame('absent', $this->score($this->second, $this->examOne)?->status);
        $this->assertNull($this->score($this->first, $this->examTwo), 'Sem classificação não é zero: a linha não existe.');

        // Uma falta não aceita classificação.
        $this->saveScores([['enrollment' => $this->second->ulid, 'component' => $this->examTwo->ulid, 'score' => '5', 'status' => 'absent']])
            ->assertSessionHasErrors("scores.{$this->second->ulid}.{$this->examTwo->ulid}");
    }

    #[Test]
    public function clearing_and_recording_again_never_reuses_an_old_revision(): void
    {
        $this->saveScores([$this->cell($this->first, $this->examOne, '14.00')])->assertSessionHasNoErrors();
        $seenByOldTab = $this->revision($this->first, $this->examOne);

        $this->saveScores([['enrollment' => $this->first->ulid, 'component' => $this->examOne->ulid, 'score' => null, 'status' => 'recorded', 'revision' => $seenByOldTab]])->assertSessionHasNoErrors();
        $this->assertNull($this->score($this->first, $this->examOne));
        $this->assertSame('cleared', $this->events()->last()->action);
        $this->assertSame('14.00', $this->events()->last()->previous_value);

        $this->saveScores([$this->cell($this->first, $this->examOne, '10.00', revision: $this->revision($this->first, $this->examOne))])->assertSessionHasNoErrors();

        // A janela antiga ainda vê a primeira revisão: o seu pedido é um conflito.
        $this->saveScores([$this->cell($this->first, $this->examOne, '19.00', revision: $seenByOldTab)])
            ->assertSessionHasErrors("conflicts.scores.{$this->first->ulid}.{$this->examOne->ulid}");
        $this->assertSame('10.00', $this->score($this->first, $this->examOne)?->score);
    }

    #[Test]
    public function more_than_two_decimals_are_refused_and_never_rounded_by_the_database(): void
    {
        $this->saveScores([$this->cell($this->first, $this->examOne, '9.495')])->assertSessionHasErrors('scores.0.score');
        $this->saveScores([$this->cell($this->first, $this->examOne, '47.495')])->assertSessionHasErrors('scores.0.score');
        $this->saveImprovements([['enrollment' => $this->first->ulid, 'value' => '0.555', 'justification' => 'Fictícia']])->assertSessionHasErrors('improvements.0.value');

        $this->assertNull($this->score($this->first, $this->examOne));
        $this->assertCount(0, $this->events());
    }

    #[Test]
    public function values_beyond_what_the_columns_hold_are_a_validation_error_and_not_a_server_error(): void
    {
        $this->saveScores([$this->cell($this->first, $this->examOne, '100000')])->assertSessionHasErrors('scores.0.score');
        $this->saveScores([$this->cell($this->first, $this->examOne, '21')])->assertSessionHasErrors("scores.{$this->first->ulid}.{$this->examOne->ulid}");
        $this->saveScores([$this->cell($this->first, $this->examOne, '-1')])->assertSessionHasErrors('scores.0.score');
    }

    #[Test]
    public function one_invalid_cell_undoes_the_whole_partial_submission(): void
    {
        $this->saveScores([
            $this->cell($this->first, $this->examOne, '12.00'),
            $this->cell($this->second, $this->examOne, '25.00'),
        ])->assertSessionHasErrors("scores.{$this->second->ulid}.{$this->examOne->ulid}");

        $this->assertNull($this->score($this->first, $this->examOne));
        $this->assertCount(0, $this->events());
    }

    #[Test]
    public function the_history_cannot_be_edited_or_deleted(): void
    {
        $this->saveScores([$this->cell($this->first, $this->examOne, '14.00')])->assertSessionHasNoErrors();
        $event = $this->events()->sole();

        $this->inTenant($this->organization, function () use ($event): void {
            try {
                $event->update(['new_value' => '20.00']);
                $this->fail('O histórico foi alterado.');
            } catch (LogicException) {
            }
            try {
                $event->delete();
                $this->fail('O histórico foi apagado.');
            } catch (LogicException) {
            }
        });

        $this->assertSame('14.00', $this->events()->sole()->new_value);
    }

    #[Test]
    public function an_improvement_is_versioned_and_kept_in_the_history_like_a_score(): void
    {
        $this->saveImprovements([['enrollment' => $this->first->ulid, 'value' => '1.00', 'justification' => 'Trabalho fictício']])->assertSessionHasNoErrors();
        $revision = $this->inTenant($this->organization, fn () => (int) HigherEducationScoreEvent::query()->where('subject', 'improvement')->max('id'));

        // Uma janela antiga, que não via a melhoria, tenta registar outra.
        $this->saveImprovements([['enrollment' => $this->first->ulid, 'value' => '0.50', 'justification' => 'Outra']])
            ->assertSessionHasErrors("conflicts.improvements.{$this->first->ulid}");

        $this->saveImprovements([['enrollment' => $this->first->ulid, 'value' => '1.50', 'justification' => 'Trabalho fictício revisto', 'revision' => $revision]])->assertSessionHasNoErrors();

        $current = $this->inTenant($this->organization, fn () => HigherEducationImprovement::query()->where('enrollment_id', $this->first->id)->sole());
        $this->assertSame('1.50', $current->value);
        $last = $this->events()->last();
        $this->assertSame('improvement_corrected', $last->action);
        $this->assertSame('1.00', $last->previous_value);
        $this->assertSame('1.50', $last->new_value);
        $this->assertSame('Trabalho fictício revisto', $last->justification);

        // A justificação é texto livre sobre o estudante: em repouso, nunca em claro.
        $raw = DB::table('higher_education_score_events')->where('id', $last->id)->value('justification');
        $this->assertNotSame('Trabalho fictício revisto', $raw);
        $this->assertStringNotContainsString('fictício', (string) $raw);
    }

    #[Test]
    public function the_structure_stays_frozen_after_a_score_was_recorded_even_if_it_was_cleared_afterwards(): void
    {
        $this->saveScores([$this->cell($this->first, $this->examOne, '14.00')])->assertSessionHasNoErrors();
        $this->saveScores([['enrollment' => $this->first->ulid, 'component' => $this->examOne->ulid, 'score' => null, 'status' => 'recorded', 'revision' => $this->revision($this->first, $this->examOne)]])->assertSessionHasNoErrors();

        $this->actAs($this->teacher, $this->organization)
            ->put($this->unit('regime'), $this->regimePayload(['components' => [
                $this->componentPayload($this->examOne, ['max_score' => '100.00', 'minimum_base' => '100.00', 'minimum_value' => '40.00']),
                $this->componentPayload($this->examTwo),
            ]]))
            ->assertSessionHasErrors('components');
        $this->assertSame('20.00', $this->inTenant($this->organization, fn () => $this->examOne->fresh()->max_score));
    }

    #[Test]
    public function the_template_never_replaces_an_existing_regime_without_an_explicit_request(): void
    {
        $this->actAs($this->teacher, $this->organization)->put($this->unit('regime'), $this->regimePayload(['global_minimum' => '10.00']))->assertSessionHasNoErrors();

        // Duplo clique em «Aplicar modelo», ou um separador antigo.
        $this->actAs($this->teacher, $this->organization)->post($this->unit('regime/modelo'))->assertSessionHasErrors('template');
        $this->assertSame('10.00', $this->regime()->global_minimum);

        // Substituição expressa sobre uma revisão antiga: recusada.
        $this->actAs($this->teacher, $this->organization)->post($this->unit('regime/modelo'), ['replace' => true, 'revision' => 1])->assertSessionHasErrors('regime');

        // Substituição expressa sobre a revisão atual, sem classificações: aceite.
        $this->actAs($this->teacher, $this->organization)->post($this->unit('regime/modelo'), ['replace' => true, 'revision' => $this->regime()->revision])->assertSessionHasNoErrors();
        $this->assertSame('9.50', $this->regime()->global_minimum);
    }

    #[Test]
    public function a_regime_saved_over_a_stale_revision_is_refused_and_each_save_raises_the_revision(): void
    {
        $initial = $this->regime()->revision;
        $this->actAs($this->teacher, $this->organization)->put($this->unit('regime'), $this->regimePayload(['global_minimum' => '10.00']))->assertSessionHasNoErrors();
        $this->assertSame($initial + 1, $this->regime()->revision);

        $this->actAs($this->teacher, $this->organization)->put($this->unit('regime'), $this->regimePayload(['global_minimum' => '9.00'], revision: $initial))->assertSessionHasErrors('regime');
        $this->actAs($this->teacher, $this->organization)->put($this->unit('regime'), [...$this->regimePayload(['global_minimum' => '9.00']), 'revision' => null])->assertSessionHasErrors('regime');
        $this->assertSame('10.00', $this->regime()->global_minimum);
    }

    #[Test]
    public function regime_weights_minimums_scores_and_limits_are_validated(): void
    {
        $cases = [
            'components.0.weight' => ['components' => [$this->componentPayload($this->examOne, ['weight' => '150.00']), $this->componentPayload($this->examTwo, ['weight' => '-50.00'])]],
            'components.0.minimum_value' => ['components' => [$this->componentPayload($this->examOne, ['minimum_value' => '25.00']), $this->componentPayload($this->examTwo)]],
            'global_minimum' => ['global_minimum' => '9.505'],
            'exam_minimum' => ['exam_minimum' => '25.00'],
            'exam_max_score' => ['exam_max_score' => '100000'],
            'portfolio_cap' => ['portfolio_cap' => '1000'],
        ];

        foreach ($cases as $field => $override) {
            $this->actAs($this->teacher, $this->organization)->put($this->unit('regime'), $this->regimePayload($override))->assertSessionHasErrors($field);
        }
        $this->assertSame(1, $this->regime()->revision, 'Nenhum pedido inválido alterou o regime.');
    }

    #[Test]
    public function an_exam_correction_keeps_the_previous_value_and_a_stale_correction_is_refused(): void
    {
        $this->actAs($this->teacher, $this->organization)->post($this->unit('exames'), ['enrollment' => $this->first->ulid, 'season' => 'normal', 'score' => '9.00', 'status' => 'recorded'])->assertSessionHasNoErrors();
        $attempt = $this->inTenant($this->organization, fn () => HigherEducationExamAttempt::query()->sole());
        $revision = $this->inTenant($this->organization, fn () => (int) HigherEducationScoreEvent::query()->where('exam_attempt_id', $attempt->id)->max('id'));

        $this->actAs($this->teacher, $this->organization)->put("/superior/exames/{$attempt->ulid}", ['score' => '10.00', 'status' => 'recorded', 'revision' => $revision])->assertSessionHasNoErrors();
        $this->actAs($this->teacher, $this->organization)->put("/superior/exames/{$attempt->ulid}", ['score' => '12.00', 'status' => 'recorded', 'revision' => $revision])->assertSessionHasErrors('conflicts.exam');
        $this->actAs($this->teacher, $this->organization)->put("/superior/exames/{$attempt->ulid}", ['score' => '10.005', 'status' => 'recorded'])->assertSessionHasErrors('score');

        $this->assertSame('10.00', $this->inTenant($this->organization, fn () => $attempt->fresh()->score));
        $correction = $this->events()->last();
        $this->assertSame('exam_corrected', $correction->action);
        $this->assertSame('9.00', $correction->previous_value);
        $this->assertSame('10.00', $correction->new_value);
    }

    #[Test]
    public function the_unit_page_gives_each_cell_its_revision_and_history(): void
    {
        $this->saveScores([$this->cell($this->first, $this->examOne, '14.00')])->assertSessionHasNoErrors();
        $this->saveScores([$this->cell($this->first, $this->examOne, '15.00', revision: $this->revision($this->first, $this->examOne))])->assertSessionHasNoErrors();
        $revision = $this->revision($this->first, $this->examOne);

        $this->actAs($this->teacher, $this->organization)->get($this->unit(''))->assertOk()->assertInertia(fn ($page) => $page
            ->where("revisions.scores.{$this->first->ulid}.{$this->examOne->ulid}", $revision)
            ->where('revisions.regime', $this->regime()->revision)
            ->where("history.scores.{$this->first->ulid}.{$this->examOne->ulid}.0.action", 'corrected')
            ->where("history.scores.{$this->first->ulid}.{$this->examOne->ulid}.0.previous_value", '14.00')
            ->where("history.scores.{$this->first->ulid}.{$this->examOne->ulid}.1.action", 'recorded'));
    }

    #[Test]
    public function a_number_already_enrolled_in_the_unit_is_refused_on_manual_enrollment(): void
    {
        $this->actAs($this->teacher, $this->organization)->post($this->unit('estudantes'), ['name' => 'Outra Pessoa Fictícia', 'number' => 'f01'])
            ->assertSessionHasErrors('number');
        $this->assertSame(2, $this->inTenant($this->organization, fn () => $this->class->enrollments()->count()));
    }

    /**
     * @param  list<array<string, mixed>>  $scores
     */
    private function saveScores(array $scores, ?string $operation = null): TestResponse
    {
        return $this->actAs($this->teacher, $this->organization)->put($this->unit('classificacoes'), array_filter(['scores' => $scores, 'improvements' => [], 'operation' => $operation], fn ($value) => $value !== null));
    }

    /**
     * @param  list<array<string, mixed>>  $improvements
     */
    private function saveImprovements(array $improvements): TestResponse
    {
        return $this->actAs($this->teacher, $this->organization)->put($this->unit('classificacoes'), ['scores' => [], 'improvements' => $improvements]);
    }

    /**
     * @return array<string, mixed>
     */
    private function cell(Enrollment $enrollment, HigherEducationComponent $component, string $score, ?int $revision = null): array
    {
        return ['enrollment' => $enrollment->ulid, 'component' => $component->ulid, 'score' => $score, 'status' => 'recorded', 'portfolio_points' => null, 'revision' => $revision];
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function regimePayload(array $override = [], ?int $revision = null): array
    {
        return [
            'revision' => $revision ?? $this->regime()->revision,
            'global_minimum' => '9.50', 'improvement_max' => '1.50', 'exam_minimum' => '9.50', 'exam_max_score' => '20.00', 'portfolio_cap' => '5.00', 'criteria' => [],
            'components' => [$this->componentPayload($this->examOne), $this->componentPayload($this->examTwo)],
            ...$override,
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function componentPayload(HigherEducationComponent $component, array $override = []): array
    {
        return [
            'ulid' => $component->ulid, 'label' => $component->label, 'weight' => '50.00', 'minimum_value' => '8.00',
            'minimum_base' => '20.00', 'max_score' => '20.00', 'allows_portfolio' => (bool) $component->allows_portfolio,
            ...$override,
        ];
    }

    private function unit(string $path): string
    {
        return rtrim("/superior/unidades/{$this->class->ulid}/{$path}", '/');
    }

    private function regime(): HigherEducationRegime
    {
        return $this->inTenant($this->organization, fn () => HigherEducationRegime::query()->where('class_id', $this->class->id)->sole());
    }

    private function score(Enrollment $enrollment, HigherEducationComponent $component): ?HigherEducationComponentScore
    {
        return $this->inTenant($this->organization, fn () => HigherEducationComponentScore::query()->where('enrollment_id', $enrollment->id)->where('component_id', $component->id)->first());
    }

    private function revision(Enrollment $enrollment, HigherEducationComponent $component): ?int
    {
        $revision = $this->inTenant($this->organization, fn () => HigherEducationScoreEvent::query()->where('enrollment_id', $enrollment->id)->where('component_id', $component->id)->max('id'));

        return $revision === null ? null : (int) $revision;
    }

    /**
     * @return Collection<int, HigherEducationScoreEvent>
     */
    private function events(): Collection
    {
        return $this->inTenant($this->organization, fn () => HigherEducationScoreEvent::query()->orderBy('id')->get());
    }

    private function grant(): void
    {
        $this->teacher->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($this->organization, $this->teacher, ['higher_education'], 90, 'Piloto fictício');
        $this->acceptHigherEducationConditions($this->organization);
        $this->teacher->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();
    }
}
