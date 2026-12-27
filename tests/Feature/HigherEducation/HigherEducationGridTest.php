<?php

namespace Tests\Feature\HigherEducation;

use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationGrid;
use App\Models\HigherEducationGridCell;
use App\Models\HigherEducationScoreEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationGrids;
use Tests\TestCase;

/**
 * Grelha de correção por questões (entrega 1), pelo mesmo percurso HTTP do docente. Só dados fictícios.
 * O regime-modelo: duas provas 50/50, mínimo 8 em 20 em cada, limiar 9,50.
 */
class HigherEducationGridTest extends TestCase
{
    use BuildsHigherEducationGrids;
    use RefreshDatabase;

    #[Test]
    public function thirty_points_become_twenty_scale_and_a_correction_stays_coherent(): void
    {
        $this->higherUnit();
        $grid = $this->grid(0, ['10', '8', '12']);
        $this->cells($grid, [0 => ['8', '6', '10']])->assertOk();

        // Gravar as células não classifica ninguém.
        $this->assertNull($this->componentScore(0));
        $row = $this->reviewRows($grid)[0];
        $this->assertSame(['24.00', '30.00', '16.00', 'create'], [$row['obtained'], $row['applicable'], $row['value'], $row['action']]);

        $this->confirm($grid)->assertSessionHasNoErrors();
        $this->assertSame('16.00', $this->componentScore(0)->score);

        $this->cells($grid, [0 => [2 => '7']])->assertOk();
        $this->assertSame('16.00', $this->componentScore(0)->score);
        $row = $this->reviewRows($grid)[0];
        $this->assertSame(['update', '14.00', 'grid'], [$row['action'], $row['value'], $row['current']['origin']]);

        $this->confirm($grid)->assertSessionHasNoErrors();
        $score = $this->componentScore(0);
        $this->assertSame(['14.00', '21.00', '30.00'], [$score->score, $score->raw_points, $score->raw_max]);
        $this->assertSame('14.00', $this->resultFor()['components'][0]['score']);
        $this->assertSame(['16.00', '14.00'], $this->inTenant($this->heOrganization, fn () => HigherEducationScoreEvent::query()->orderByDesc('id')->take(1)->get()
            ->map(fn (HigherEducationScoreEvent $event): array => [$event->previous_value, $event->new_value])->first()));
    }

    #[Test]
    public function two_components_weigh_once(): void
    {
        $this->higherUnit();
        $first = $this->grid(0, ['20']);
        $second = $this->grid(1, ['20']);
        $this->cells($first, [0 => ['16']]);
        $this->cells($second, [0 => ['12']]);
        $this->confirm($first);
        $this->confirm($second);

        $this->assertSame('14.00', $this->resultFor()['average']);
    }

    #[Test]
    public function exact_fractions_reach_nine_and_a_half_without_rounding_the_parts(): void
    {
        $this->higherUnit();
        $first = $this->grid(0, ['30']);
        $second = $this->grid(1, ['30']);
        $this->cells($first, [0 => ['14']]);
        $this->cells($second, [0 => ['14,5']]);
        $this->confirm($first);
        $this->confirm($second);

        $this->assertSame('9.33', $this->componentScore(0)->score);
        $result = $this->resultFor();
        $this->assertSame('9.50', $result['average']);
    }

    #[Test]
    public function component_minimums_of_the_regime_apply_to_grid_results(): void
    {
        $this->higherUnit(2);
        $first = $this->grid(0, ['20']);
        $second = $this->grid(1, ['20']);
        $this->cells($first, [0 => ['7,9'], 1 => ['8']]);
        $this->cells($second, [0 => ['11,1'], 1 => ['11']]);
        $this->confirm($first);
        $this->confirm($second);

        $failed = $this->resultFor(0);
        $this->assertSame(['9.50', 'exam_required', ['component_minimum']], [$failed['average'], $failed['periodic_state'], $failed['reasons']]);
        $passed = $this->resultFor(1);
        $this->assertNotContains('component_minimum', $passed['reasons']);
        $this->assertTrue($passed['components'][0]['meets_minimum']);
    }

    #[Test]
    public function partial_correction_is_provisional_and_never_a_zero(): void
    {
        $this->higherUnit();
        $grid = $this->grid(0, ['20', '20', '60']);
        $this->cells($grid, [0 => ['18', '14']]);

        $row = $this->reviewRows($grid)[0];
        $this->assertSame(['incomplete', null, '32.00', '40.00', '60.00', '80.0', 'none'], [$row['status'], $row['value'], $row['obtained'], $row['corrected'], $row['pending'], $row['percent'], $row['action']]);
        $this->confirm($grid, [['enrollment' => $this->heEnrollments[0]->ulid, 'key' => $row['key'], 'revision' => null]])->assertSessionHasErrors('confirm');
        $this->assertNull($this->componentScore(0));
    }

    #[Test]
    public function blank_zero_not_applicable_absent_and_excused_are_distinct(): void
    {
        $this->higherUnit(4);
        $grid = $this->grid(0, ['10', '10']);
        $this->cells($grid, [0 => ['blank', '0'], 1 => ['na', '8']]);
        $this->statuses($grid, [2 => 'absent', 3 => 'excused']);

        $rows = $this->reviewRows($grid);
        $this->assertSame(['complete', '0.00', '0.00', '20.00'], [$rows[0]['status'], $rows[0]['value'], $rows[0]['obtained'], $rows[0]['applicable']]);
        $this->assertSame(['complete', '16.00', '10.00'], [$rows[1]['status'], $rows[1]['value'], $rows[1]['applicable']]);
        $this->assertSame(['absent', 'create'], [$rows[2]['status'], $rows[2]['action']]);
        $this->assertSame(['excused', 'none'], [$rows[3]['status'], $rows[3]['action']]);

        $this->confirm($grid)->assertSessionHasNoErrors();
        $this->assertSame('0.00', $this->componentScore(0)->score);
        $this->assertSame(['absent', null], [$this->componentScore(2)->status, $this->componentScore(2)->score]);
        $this->assertNull($this->componentScore(3));
        $this->assertSame('exam_required', $this->resultFor(2)['periodic_state']);
    }

    #[Test]
    public function the_server_refuses_a_score_above_the_maximum_and_a_negative_one(): void
    {
        $this->higherUnit();
        $grid = $this->grid(0, ['10', '10']);

        $results = $this->cells($grid, [0 => ['11', '5']])->assertOk()->json('cells');
        $this->assertSame(['error', 'saved'], array_column($results, 'result'));
        $this->assertStringContainsString('excede a cotação', $results[0]['message']);
        $this->assertSame('error', $this->cells($grid, [0 => ['-1']])->json('cells.0.result'));
        $this->assertSame(1, $this->inTenant($this->heOrganization, fn () => HigherEducationGridCell::query()->count()));
    }

    #[Test]
    public function a_stale_window_gets_a_conflict_and_never_overwrites(): void
    {
        $this->higherUnit();
        $grid = $this->grid(0, ['20']);
        $this->cells($grid, [0 => ['10']]);

        $stale = $this->put("/superior/grelhas/{$grid->ulid}/celulas", $this->cellPayload($grid, 0, 0, '12', 0))->assertOk()->json('cells.0');
        $this->assertSame(['conflict', '10.00', 1], [$stale['result'], $stale['points'], $stale['version']]);
        // O mesmo valor reenviado (ligação que falhou) não é um conflito.
        $this->assertSame('saved', $this->put("/superior/grelhas/{$grid->ulid}/celulas", $this->cellPayload($grid, 0, 0, '10', 0))->json('cells.0.result'));
        // Limpar mantém a versão a subir: um pedido antigo nunca volta a valer.
        $this->cells($grid, [0 => ['']]);
        $this->assertSame('conflict', $this->put("/superior/grelhas/{$grid->ulid}/celulas", $this->cellPayload($grid, 0, 0, '12', 1))->json('cells.0.result'));
    }

    #[Test]
    public function a_manual_value_is_only_replaced_with_confirmation_and_keeps_history(): void
    {
        $this->higherUnit();
        $this->grade('15', null)->assertSessionHasNoErrors();
        $grid = $this->grid(0, ['20']);
        $this->cells($grid, [0 => ['16']]);

        $row = $this->reviewRows($grid)[0];
        $this->assertSame(['replace', '15.00', 'manual', 'Docente Fictícia Superior'], [$row['action'], $row['current']['value'], $row['current']['origin'], $row['current']['by']]);
        $request = ['enrollment' => $row['enrollment'], 'key' => $row['key'], 'revision' => $row['revision']];
        $this->confirm($grid, [$request])->assertSessionHasErrors('confirm');
        $this->assertSame('15.00', $this->componentScore(0)->score);

        $this->confirm($grid, [[...$request, 'replace' => true]])->assertSessionHasNoErrors();
        $this->assertSame('16.00', $this->componentScore(0)->score);
        $event = $this->inTenant($this->heOrganization, fn () => HigherEducationScoreEvent::query()->orderByDesc('id')->first());
        $this->assertSame(['corrected', '15.00', '16.00', $this->heTeacher->id], [$event->action, $event->previous_value, $event->new_value, $event->recorded_by]);
    }

    #[Test]
    public function a_score_cleared_by_hand_can_still_receive_the_grid(): void
    {
        $this->higherUnit();
        $this->grade('15', null);
        $this->grade(null, null)->assertSessionHasNoErrors();
        $grid = $this->grid(0, ['20']);
        $this->cells($grid, [0 => ['11']]);

        $this->confirm($grid)->assertSessionHasNoErrors();
        $this->assertSame('11.00', $this->componentScore(0)->score);
    }

    #[Test]
    public function a_conference_that_is_out_of_date_writes_nothing(): void
    {
        $this->higherUnit();
        $grid = $this->grid(0, ['20']);
        $this->cells($grid, [0 => ['16']]);
        $row = $this->reviewRows($grid)[0];
        $this->grade('9', null);

        $this->confirm($grid, [['enrollment' => $row['enrollment'], 'key' => $row['key'], 'revision' => $row['revision'], 'replace' => true]])->assertSessionHasErrors('confirm');
        $this->assertSame('9.00', $this->componentScore(0)->score);
    }

    #[Test]
    public function a_closed_year_keeps_the_value_and_shows_the_proposed_impact(): void
    {
        $this->higherUnit();
        $grid = $this->grid(0, ['20']);
        $this->cells($grid, [0 => ['12']]);
        $this->confirm($grid);
        $this->cells($grid, [0 => ['18']]);
        $this->inTenant($this->heOrganization, fn () => $this->heClass->academicYear()->update(['status' => 'closed']));

        $row = $this->reviewRows($grid)[0];
        $this->assertSame(['update', '12.00', '18.00'], [$row['action'], $row['current']['value'], $row['value']]);
        $this->confirm($grid, [['enrollment' => $row['enrollment'], 'key' => $row['key'], 'revision' => $row['revision']]])->assertSessionHasErrors('confirm');
        $this->assertSame('12.00', $this->componentScore(0)->score);

        $this->inTenant($this->heOrganization, fn () => $this->heClass->academicYear()->update(['status' => 'active']));
        $this->confirm($grid)->assertSessionHasNoErrors();
        $this->assertSame('18.00', $this->componentScore(0)->score);
    }

    #[Test]
    public function an_archived_unit_is_read_only(): void
    {
        $this->higherUnit();
        $grid = $this->grid(0, ['20']);
        $this->inTenant($this->heOrganization, fn () => $this->heClass->update(['archived_at' => now()]));

        $this->cells($grid, [0 => ['18']])->assertForbidden();
        $this->heAct()->get("/superior/grelhas/{$grid->ulid}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('canEdit', false));
    }

    #[Test]
    public function an_exam_grid_is_one_attempt_and_never_touches_the_other_seasons(): void
    {
        $this->higherUnit();
        $this->grade('5', '5', ['value' => '0', 'justification' => 'Sem acréscimo']);
        $this->examAttempt('6')->assertSessionHasNoErrors();
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/grelhas", ['season' => 'appeal', 'applied_on' => '2027-02-15'])->assertSessionHasNoErrors();
        $grid = $this->inTenant($this->heOrganization, fn () => HigherEducationGrid::query()->sole());
        $this->structure($grid, ['50', '50'])->assertSessionHasNoErrors();
        $this->cells($grid, [0 => ['40', '33']]);
        $this->confirm($grid)->assertSessionHasNoErrors();

        $attempts = fn () => $this->inTenant($this->heOrganization, fn () => HigherEducationExamAttempt::query()->orderBy('id')->get()->map(fn ($attempt) => [$attempt->season, $attempt->score])->all());
        $this->assertSame([['normal', '6.00'], ['appeal', '14.60']], $attempts());

        $this->cells($grid, [0 => [1 => '35']]);
        $this->confirm($grid)->assertSessionHasNoErrors();
        $this->assertSame([['normal', '6.00'], ['appeal', '15.00']], $attempts());
        $this->assertSame(15, $this->resultFor()['simulated_final']);
    }

    #[Test]
    public function a_manual_exam_attempt_of_the_same_season_needs_confirmation(): void
    {
        $this->higherUnit();
        $this->grade('5', '5', ['value' => '0', 'justification' => 'Sem acréscimo']);
        $this->examAttempt('6');
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/grelhas", ['season' => 'normal']);
        $grid = $this->inTenant($this->heOrganization, fn () => HigherEducationGrid::query()->sole());
        $this->structure($grid, ['20']);
        $this->cells($grid, [0 => ['11']]);

        $row = $this->reviewRows($grid)[0];
        $this->assertSame(['replace', 'manual'], [$row['action'], $row['current']['origin']]);
        $this->confirm($grid, [['enrollment' => $row['enrollment'], 'key' => $row['key'], 'revision' => $row['revision'], 'replace' => true]])->assertSessionHasNoErrors();
        $this->assertSame(['11.00'], $this->inTenant($this->heOrganization, fn () => HigherEducationExamAttempt::query()->pluck('score')->all()));
    }

    #[Test]
    public function creating_again_returns_the_same_grid_and_the_structure_is_protected(): void
    {
        $this->higherUnit();
        $grid = $this->grid(0, ['10', '10']);
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/grelhas", ['component' => $this->heComponents[0]->ulid])->assertRedirect("/superior/grelhas/{$grid->ulid}");
        $this->cells($grid, [0 => ['9']]);

        // Nem remover a questão corrigida, nem descer a cotação abaixo do que já está lançado.
        $this->structure($grid, ['5', '10'])->assertSessionHasErrors('items.0.max_points');
        $item = $this->items($grid)[1];
        $this->heAct()->put("/superior/grelhas/{$grid->ulid}/questoes", ['revision' => $grid->fresh()->revision, 'items' => [['ulid' => $item->ulid, 'label' => 'Q2', 'max_points' => '10']]])->assertSessionHasErrors('items');
        $this->heAct()->delete("/superior/grelhas/{$grid->ulid}")->assertSessionHasErrors('grid');
        // A soma declarada tem de coincidir.
        $this->structure($grid, ['10', '10'], expected: '30')->assertSessionHasErrors('expected_total');
        // Uma prova com grelha não se remove do regime sem eliminar a grelha.
        $this->saveRegime(['components' => [[
            'ulid' => $this->heComponents[1]->ulid, 'label' => 'PE2', 'weight' => '100', 'minimum_value' => null, 'minimum_base' => '20', 'max_score' => '20', 'allows_portfolio' => false,
        ]]])->assertSessionHasErrors('components');
    }

    #[Test]
    public function a_grid_of_another_organization_or_another_teacher_is_closed(): void
    {
        $this->higherUnit();
        $grid = $this->grid(0, ['20']);
        $owner = [$this->heTeacher, $this->heOrganization, $this->heClass, $this->heComponents, $this->heEnrollments];

        $this->higherUnit();
        $foreign = fn (): TestResponse => $this->heAct()->get("/superior/grelhas/{$grid->ulid}");
        $foreign()->assertNotFound();
        $this->heAct()->put("/superior/grelhas/{$grid->ulid}/celulas", ['cells' => [], 'students' => []])->assertNotFound();
        $this->heAct()->post("/superior/grelhas/{$grid->ulid}/confirmar", ['rows' => []])->assertNotFound();
        $this->heAct()->post("/superior/unidades/{$owner[2]->ulid}/grelhas", ['component' => $owner[3][0]->ulid])->assertNotFound();
        // Uma prova de outra unidade não serve nesta.
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/grelhas", ['component' => $owner[3][0]->ulid])->assertSessionHasErrors('grid');

        // Um colega da mesma organização que não leciona a unidade.
        [$this->heTeacher, $this->heOrganization, $this->heClass] = $owner;
        $colleague = $this->plainUser('Colega Fictício');
        $this->heOrganization->members()->attach($colleague, ['joined_at' => now()]);
        $this->actAs($colleague, $this->heOrganization)->get("/superior/grelhas/{$grid->ulid}")->assertForbidden();
        $this->actAs($colleague, $this->heOrganization)->put("/superior/grelhas/{$grid->ulid}/celulas", ['cells' => [], 'students' => []])->assertForbidden();
    }
}
