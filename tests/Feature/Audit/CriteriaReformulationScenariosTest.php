<?php

namespace Tests\Feature\Audit;

use App\Domain\Assessment\Bc;
use App\Models\AssessmentProfileVersion;
use App\Models\ClassDomainReassociation;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\Instrument;
use App\Models\Scale;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\ConfirmClassification;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\ProposeClassifications;
use App\Services\Assessment\ReassociateClassDomains;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Audit\Concerns\CriteriaReformulationFixture;
use Tests\TestCase;

/**
 * AUDITORIA — exemplos obrigatórios (16) e cenários pedagógicos (14.3).
 */
class CriteriaReformulationScenariosTest extends TestCase
{
    use CriteriaReformulationFixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFixture();
    }

    private function propose(): void
    {
        $this->inTenant(fn () => app(ProposeClassifications::class)->forPeriod($this->freshClass(), $this->period1, ClassificationScope::Period));
    }

    /** @return array<int, array<string, mixed>> */
    private function classifications(): array
    {
        return $this->inTenant(fn (): array => Classification::query()->where('academic_period_id', $this->period1->id)->where('scope', ClassificationScope::Period)
            ->with('enrollment')->get()->mapWithKeys(fn (Classification $c): array => [(int) $c->enrollment->class_number => [
                'status' => $c->status->value,
                'version_id' => $c->assessment_profile_version_id,
                'proposed_normalized_value' => $c->proposed_normalized_value,
                'proposed_scale_level_id' => $c->proposed_scale_level_id,
                'final_scale_level_id' => $c->final_scale_level_id,
                'updated_at' => (string) $c->updated_at,
            ]])->sortKeys()->all());
    }

    /** Os pontos (já ponderados pela alocação) de um conjunto de domínios, como o motor os agrupa. */
    private function pooled(int $classNumber, array $domainIds): string
    {
        $rows = DB::table('student_item_scores')
            ->join('enrollments', 'enrollments.id', '=', 'student_item_scores.enrollment_id')
            ->join('instrument_items', 'instrument_items.id', '=', 'student_item_scores.instrument_item_id')
            ->join('item_domain_allocations', 'item_domain_allocations.instrument_item_id', '=', 'instrument_items.id')
            ->where('enrollments.class_id', $this->class->id)
            ->where('enrollments.class_number', $classNumber)
            ->where('student_item_scores.result_state', 'assessed')
            ->whereIn('item_domain_allocations.domain_id', $domainIds)
            ->get(['student_item_scores.points_earned', 'instrument_items.points_possible', 'item_domain_allocations.allocation_percent']);

        $earned = '0';
        $possible = '0';
        foreach ($rows as $row) {
            $fraction = Bc::div(Bc::of((string) $row->allocation_percent), '100');
            $earned = Bc::add($earned, Bc::mul(Bc::of((string) $row->points_earned), $fraction));
            $possible = Bc::add($possible, Bc::mul(Bc::of((string) $row->points_possible), $fraction));
        }

        return Bc::round(Bc::mul(Bc::div($earned, $possible), '100'), 6, 'half_up');
    }

    #[Test]
    public function s07_example_a_fusion_of_leitura_and_educacao_literaria_with_five_corrected_tests(): void
    {
        $before = $this->periodResults();
        $scores = $this->scoresDump();
        $elements = array_map(fn ($i) => $this->elementClassifications($i), $this->tests);
        $d = $this->domainIds();

        // Valor «pela média das duas percentagens antigas» (alternativa), para comparação.
        $averageOfOld = [];
        foreach ($before as $n => $row) {
            $averageOfOld[$n] = Bc::round(Bc::div(Bc::add(Bc::of($row['domains']['Leitura']), Bc::of($row['domains']['Educação Literária'])), '2'), 6, 'half_up');
        }

        ['intermediate' => $intermediate, 'record' => $record] = $this->fuseExampleA();
        $after = $this->periodResults();
        $lel = $this->domainIdByName('Leitura e Educação Literária');

        // Evidências intactas; cada elemento com o mesmo número.
        $this->assertSame($scores, $this->scoresDump());
        $this->assertSame($elements, array_map(fn ($i) => $this->elementClassifications($i), $this->tests));

        // T2-Q2 (50/50) fundiu-se numa só linha a 100 %; nenhuma questão passa de 100 %.
        $t2q2 = collect($this->allocationsDump($this->tests['T2']->id))->where('code', 'Q2')->values();
        $this->assertCount(1, $t2q2);
        $this->assertSame((int) $lel, (int) $t2q2[0]['domain_id']);
        $this->assertEqualsWithDelta(100.0, (float) $t2q2[0]['allocation_percent'], 0.0001);
        $sums = collect($this->allocationsDump())->groupBy(fn ($r) => $r['instrument_id'].':'.$r['code'])->map(fn ($rows) => $rows->sum(fn ($r) => (float) $r['allocation_percent']));
        $this->assertTrue($sums->every(fn ($sum) => abs($sum - 100) < 0.0001));

        foreach ($after as $n => $row) {
            // O domínio fundido = pontos de Leitura + Educação Literária sobre a cotação somada.
            $this->assertSame($this->pooled($n, [$lel]), $row['domains']['Leitura e Educação Literária']);
            // A média final = 20 OR + 30 LEL + 20 GR + 30 ES.
            $expected = Bc::round(Bc::div(Bc::add(Bc::add(Bc::mul(Bc::of($row['domains']['Oralidade']), '20'), Bc::mul(Bc::of($row['domains']['Leitura e Educação Literária']), '30')), Bc::add(Bc::mul(Bc::of($row['domains']['Gramática']), '20'), Bc::mul(Bc::of($row['domains']['Escrita']), '30'))), '100'), 6, 'half_up');
            $this->assertSame($expected, $row['global']);
            $this->assertLessThanOrEqual(100, (float) $row['global']);
            $this->assertGreaterThanOrEqual(0, (float) $row['global']);
        }

        // Ingresso tardio e falta continuam como estavam (nunca zero).
        $this->assertNull($this->elementClassifications($this->tests['T1'])[4]);
        $this->assertNull($this->elementClassifications($this->tests['T3'])[2]);

        $this->record('S07-exemplo-A-fusao', [
            'before' => $before,
            'intermediate_after_migration_only' => $intermediate,
            'after' => $after,
            'merged_domain_pooled' => array_map(fn ($r) => $r['domains']['Leitura e Educação Literária'], $after),
            'merged_domain_if_average_of_old' => $averageOfOld,
            'reassociation_questions' => count(array_unique(array_column($record->allocations_before, 'instrument_item_id'))),
        ]);
    }

    #[Test]
    public function s08_between_the_migration_and_the_reassociation_the_open_proposals_are_rewritten_with_two_domains_missing(): void
    {
        $this->propose();
        $initial = $this->classifications();

        $version = $this->newVersion([
            ['name' => 'Oralidade', 'weight' => 20], ['name' => 'Leitura e Educação Literária', 'weight' => 30],
            ['name' => 'Gramática', 'weight' => 20], ['name' => 'Escrita', 'weight' => 30],
        ]);
        $this->migrate($version);
        $intermediate = $this->classifications();
        $d = $this->domainIds();
        $lel = $this->domainIdByName('Leitura e Educação Literária');
        $this->reassociate([$d['LE'] => $lel, $d['EL'] => $lel]);
        $final = $this->classifications();

        // As propostas abertas foram gravadas no estado intermédio (sem Leitura nem EL).
        $this->assertNotSame(array_column($initial, 'proposed_normalized_value'), array_column($intermediate, 'proposed_normalized_value'));
        $this->assertNotSame(array_column($intermediate, 'proposed_normalized_value'), array_column($final, 'proposed_normalized_value'));

        $this->record('S08-estado-intermedio', ['initial' => $initial, 'intermediate' => $intermediate, 'final' => $final]);
    }

    #[Test]
    public function s09_example_c_splitting_a_merged_domain_is_not_possible_in_one_class_operation(): void
    {
        $original = $this->periodResults();
        $this->fuseExampleA();

        $v3 = $this->newVersion([
            ['name' => 'Oralidade', 'weight' => 20], ['name' => 'Leitura', 'weight' => 15], ['name' => 'Educação Literária', 'weight' => 15],
            ['name' => 'Gramática', 'weight' => 20], ['name' => 'Escrita', 'weight' => 30],
        ]);
        $this->migrate($v3);
        $state = $this->inTenant(fn () => app(ReassociateClassDomains::class)->state($this->freshClass()));
        $this->assertSame(['Leitura e Educação Literária'], array_column($state['sources'], 'name'));

        // O mapeamento é «um domínio de origem → UM destino»: dividir não se exprime.
        $d = $this->domainIds();
        $lel = $this->domainIdByName('Leitura e Educação Literária');
        $this->reassociate([$lel => $d['LE']]);
        $afterOneTarget = $this->periodResults();
        foreach ($afterOneTarget as $row) {
            $this->assertNull($row['domains']['Educação Literária']); // tudo foi para Leitura
        }

        // A divisão faz-se elemento a elemento, questão a questão (aqui só T3-Q1 para mostrar).
        $this->inTenant(function () use ($d): void {
            $t3 = Instrument::whereKey($this->tests['T3']->id)->with('items.domainAllocations')->firstOrFail();
            app(InstrumentBuilder::class)->update($t3, [
                'title' => $t3->title, 'academic_period_id' => $t3->academic_period_id, 'instrument_type_id' => $t3->instrument_type_id,
                'applied_on' => $t3->applied_on->toDateString(), 'counts_toward_classification' => true, 'purpose' => 'summative',
                'total_points' => 100.0, 'allow_bonus' => false,
            ], $t3->items->sortBy('sequence')->values()->map(fn ($item): array => [
                'ulid' => $item->ulid, 'code' => $item->code, 'label' => $item->label, 'points_possible' => (float) $item->points_possible,
                'domains' => $item->code === 'Q1' ? [['domain_id' => $d['EL'], 'allocation_percent' => 100]] : $item->domainAllocations->map(fn ($a) => ['domain_id' => (int) $a->domain_id, 'allocation_percent' => (float) $a->allocation_percent])->all(),
            ])->all());
        });
        $afterOneQuestion = $this->periodResults();
        $this->assertNotNull($afterOneQuestion[1]['domains']['Educação Literária']);

        $this->record('S09-exemplo-C-divisao', ['original' => $original, 'after_one_target' => $afterOneTarget, 'after_fixing_T3_Q1' => $afterOneQuestion, 'questions_to_fix_by_hand' => ['T1-Q2', 'T2-Q2 (50 %)', 'T3-Q1', 'T5-Q2']]);
    }

    #[Test]
    public function s13_undoing_a_fusion_does_not_restore_the_original_results(): void
    {
        $original = $this->periodResults();
        ['record' => $record] = $this->fuseExampleA();

        $this->migrate($this->newVersion(self::FIVE_DOMAINS));
        $d = $this->domainIds();
        $lel = $this->domainIdByName('Leitura e Educação Literária');
        $this->reassociate([$lel => $d['LE']]);
        $reverted = $this->periodResults();

        $this->assertNotSame($original, $reverted);
        foreach ($reverted as $row) {
            $this->assertNull($row['domains']['Educação Literária']);
        }

        // A informação para repor existe no registo imutável, mas não há ação que a use.
        $stored = $this->inTenant(fn () => ClassDomainReassociation::whereKey($record->id)->firstOrFail());
        $t2q2Before = collect($stored->allocations_before)->where('item_code', 'Q2')->where('instrument_id', $this->tests['T2']->id)->pluck('domain_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $this->assertSame(collect([$d['LE'], $d['EL']])->sort()->values()->all(), $t2q2Before);

        $this->record('S13-reverter-fusao', ['original' => $original, 'reverted' => $reverted, 'allocations_before_kept_for_T2_Q2' => $t2q2Before]);
    }

    #[Test]
    public function s15_a_confirmed_classification_survives_the_fusion_and_the_open_ones_follow_it(): void
    {
        $this->propose();
        $proposal = $this->inTenant(fn () => Classification::query()->where('academic_period_id', $this->period1->id)->where('scope', ClassificationScope::Period)
            ->whereHas('enrollment', fn ($q) => $q->where('class_number', 1))->firstOrFail());
        $this->inTenant(fn () => app(ConfirmClassification::class)->confirm($proposal, $this->teacher, $proposal->proposed_scale_level_id));
        $before = $this->classifications();
        $confirmedRow = DB::table('classifications')->where('id', $proposal->id)->first();

        $this->fuseExampleA();
        $after = $this->classifications();

        $this->assertEquals($confirmedRow, DB::table('classifications')->where('id', $proposal->id)->first());
        $this->assertSame($before[1], $after[1]);
        $this->assertNotSame($before[2]['version_id'], $after[2]['version_id']);

        $this->record('S15-confirmada-preservada', ['before' => $before, 'after' => $after]);
    }

    #[Test]
    public function s16_a_saved_sheet_stays_as_saved_while_the_live_sheet_follows_the_new_criteria(): void
    {
        $class = $this->freshClass();
        $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/pauta-avaliacao/{$this->period1->ulid}/guardar", [
            'moment_label' => $this->inTenant(fn (): string => app(CaptureEvaluationSheet::class)->suggestedLabel($this->period1)),
            'effective_at' => '2026-12-18',
            'scope' => 'period',
        ])->assertSessionHasNoErrors();
        $moments = DB::table('assessment_moments')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $live = $this->periodResults();

        $this->fuseExampleA();

        $this->assertNotEmpty($moments);
        $this->assertSame($moments, DB::table('assessment_moments')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertNotSame($live, $this->periodResults());

        $this->record('S16-pauta-guardada', ['moments' => count($moments), 'live_before' => $live, 'live_after' => $this->periodResults()]);
    }

    #[Test]
    public function s17_a_shared_profile_other_classes_stay_on_the_old_version_until_each_one_is_migrated(): void
    {
        $classB = $this->inTenant(function () {
            $b = $this->makeClass('8.º Y', $this->freshClass()->profileVersion);
            $this->makeFiveTests($b);

            return $b;
        });
        $beforeB = $this->periodResults($classB);

        $this->fuseExampleA();

        $this->assertSame($beforeB, $this->periodResults($classB));
        $this->assertSame(0, $this->inTenant(fn () => app(ReassociateClassDomains::class)->outsideCount($this->freshClass($classB))));
        $this->assertNotSame($this->freshClass()->assessment_profile_version_id, $this->freshClass($classB)->assessment_profile_version_id);

        $this->record('S17-perfil-partilhado', ['class_B_unchanged' => true, 'class_B_version' => $this->freshClass($classB)->profileVersion->version_number]);
    }

    #[Test]
    public function s26_editing_an_element_that_still_has_a_removed_domain_through_the_form(): void
    {
        $d = $this->domainIds();
        $this->migrate($this->newVersion([
            ['name' => 'Oralidade', 'weight' => 25], ['name' => 'Leitura', 'weight' => 25],
            ['name' => 'Educação Literária', 'weight' => 25], ['name' => 'Escrita', 'weight' => 25],
        ]));
        $t1 = $this->inTenant(fn () => Instrument::whereKey($this->tests['T1']->id)->with('items.domainAllocations')->firstOrFail());

        $response = $this->actingAs($this->teacher)->put("/instruments/{$t1->ulid}", [
            'submission_intent' => 'save',
            'title' => 'Teste T1 (título corrigido)',
            'academic_period_id' => $t1->academic_period_id,
            'instrument_type_id' => $t1->instrument_type_id,
            'applied_on' => $t1->applied_on->toDateString(),
            'purpose' => 'summative',
            'counts_toward_classification' => true,
            'total_points' => 100,
            'allow_bonus' => false,
            'items' => $t1->items->sortBy('sequence')->values()->map(fn ($item) => [
                'ulid' => $item->ulid, 'code' => $item->code, 'label' => $item->label, 'points_possible' => (float) $item->points_possible,
                'domains' => $item->domainAllocations->map(fn ($a) => ['domain_id' => (int) $a->domain_id, 'allocation_percent' => (float) $a->allocation_percent])->values()->all(),
            ])->all(),
        ]);

        $bag = session('errors');
        $errors = is_array($bag) ? $bag : ($bag?->getBag('default')->toArray() ?? []);
        $title = DB::table('instruments')->where('id', $t1->id)->value('title');
        $this->record('S26-editar-com-dominio-retirado', ['status' => $response->status(), 'errors' => $errors, 'title_now' => $title, 'gramatica_id' => $d['GR']]);

        // OBSERVADO (ver o registo): o servidor recusa o domínio retirado que o próprio formulário oferece.
        $this->assertNotEmpty($errors);
        $this->assertSame('Teste T1', $title);
    }

    #[Test]
    public function s32_example_d_replacing_the_whole_profile_after_a_period_recalculates_that_period_too(): void
    {
        $this->propose();
        foreach ([1, 2] as $number) {
            $proposal = $this->inTenant(fn () => Classification::query()->where('academic_period_id', $this->period1->id)->where('scope', ClassificationScope::Period)
                ->whereHas('enrollment', fn ($q) => $q->where('class_number', $number))->firstOrFail());
            $this->inTenant(fn () => app(ConfirmClassification::class)->confirm($proposal, $this->teacher, $proposal->proposed_scale_level_id));
        }
        $confirmed = DB::table('classifications')->whereNotNull('confirmed_at')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $before = $this->periodResults();

        // Um perfil novo, com outra organização dos critérios.
        $new = $this->inTenant(function (): AssessmentProfileVersion {
            $profile = app(ProfileBuilder::class)->create(
                ['name' => 'Português 8 — critérios do departamento', 'academic_year_id' => $this->profile->academic_year_id, 'subject_id' => $this->profile->subject_id],
                Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id,
                [['name' => 'Compreensão', 'weight' => 40], ['name' => 'Expressão', 'weight' => 40], ['name' => 'Gramática', 'weight' => 20]],
                ['8.º'],
            );

            return app(ActivateProfileVersion::class)->activate($profile->refresh()->draftVersion(), $this->teacher);
        });
        $this->migrate($new);
        $d = $this->domainIds();
        $comp = $this->domainIdByName('Compreensão');
        $expr = $this->domainIdByName('Expressão');
        $this->reassociate([$d['LE'] => $comp, $d['EL'] => $comp, $d['OR'] => $expr, $d['ES'] => $expr]);
        $after = $this->periodResults();

        // As decisões confirmadas ficam; o 1.º período «vivo» passa a ler os critérios novos.
        $this->assertEquals($confirmed, DB::table('classifications')->whereNotNull('confirmed_at')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertArrayHasKey('Compreensão', $after[1]['domains']);
        $this->assertNotSame($before[3]['global'], $after[3]['global']);

        $this->record('S32-exemplo-D-substituicao', ['before' => $before, 'after' => $after, 'confirmed_kept' => count($confirmed)]);
    }
}
