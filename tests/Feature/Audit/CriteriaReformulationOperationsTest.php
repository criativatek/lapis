<?php

namespace Tests\Feature\Audit;

use App\Actions\ConfigSharing\DuplicateAssessmentProfile;
use App\Domain\Assessment\Bc;
use App\Models\AssessmentProfile;
use App\Models\Domain;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\InstrumentType;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\Subject;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\CompleteCorrection;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\InstrumentStructureLock;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\ReassociateClassDomains;
use App\Services\Assessment\RecordScores;
use App\Support\Assessment\InstrumentValidationException;
use App\Support\Assessment\ProfileMigrationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Audit\Concerns\CriteriaReformulationFixture;
use Tests\TestCase;

/**
 * AUDITORIA — operações sobre domínios, ponderações e associações (14.1).
 * Cada teste OBSERVA o comportamento atual; o nome diz o que se observou.
 */
class CriteriaReformulationOperationsTest extends TestCase
{
    use CriteriaReformulationFixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFixture();
    }

    /** Média ponderada dos domínios com valor, como o motor (renormaliza). */
    private function weighted(array $domainValues, array $weights): string
    {
        $sum = '0';
        $weightSum = '0';
        foreach ($weights as $name => $weight) {
            if (($domainValues[$name] ?? null) === null) {
                continue;
            }
            $sum = Bc::add($sum, Bc::mul(Bc::of($domainValues[$name]), Bc::of((string) $weight)));
            $weightSum = Bc::add($weightSum, Bc::of((string) $weight));
        }

        return Bc::round(Bc::div($sum, $weightSum), 6, 'half_up');
    }

    /** @return list<array<string, mixed>> os itens de um elemento no formato do InstrumentBuilder */
    private function itemsPayload(Instrument $instrument, array $overrides = []): array
    {
        return $this->inTenant(function () use ($instrument, $overrides): array {
            $instrument = Instrument::whereKey($instrument->id)->with('items.domainAllocations')->firstOrFail();

            return $instrument->items->sortBy('sequence')->values()->map(fn ($item): array => [
                'ulid' => $item->ulid,
                'code' => $item->code,
                'label' => $item->label,
                'points_possible' => (float) $item->points_possible,
                'is_bonus' => (bool) $item->is_bonus,
                'domains' => $overrides[$item->code] ?? $item->domainAllocations->map(fn ($a): array => ['domain_id' => (int) $a->domain_id, 'allocation_percent' => (float) $a->allocation_percent])->values()->all(),
            ])->all();
        });
    }

    private function updateItems(Instrument $instrument, array $items): Instrument
    {
        return $this->inTenant(function () use ($instrument, $items): Instrument {
            $current = Instrument::whereKey($instrument->id)->firstOrFail();

            return app(InstrumentBuilder::class)->update($current, [
                'title' => $current->title,
                'academic_period_id' => $current->academic_period_id,
                'instrument_type_id' => $current->instrument_type_id,
                'applied_on' => $current->applied_on->toDateString(),
                'counts_toward_classification' => true,
                'purpose' => 'summative',
                'total_points' => (float) $current->total_points,
                'allow_bonus' => (bool) $current->allow_bonus,
            ], $items);
        });
    }

    #[Test]
    public function s01_renaming_a_domain_in_the_profile_creates_a_new_identity_and_needs_a_reassociation(): void
    {
        $before = $this->periodResults();
        $scores = $this->scoresDump();
        $t4 = $this->elementClassifications($this->tests['T4']);
        $domainsBefore = $this->inTenant(fn (): int => Domain::count());

        $version = $this->newVersion([
            ['name' => 'Oralidade e Escuta', 'weight' => 20],
            ['name' => 'Leitura', 'weight' => 20],
            ['name' => 'Educação Literária', 'weight' => 20],
            ['name' => 'Gramática', 'weight' => 20],
            ['name' => 'Escrita', 'weight' => 20],
        ]);

        // Renomear no formulário do perfil cria um domínio NOVO (o código deriva do nome).
        $this->assertSame($domainsBefore + 1, $this->inTenant(fn (): int => Domain::count()));
        $this->migrate($version);
        $afterMigration = $this->periodResults();

        $state = $this->inTenant(fn () => app(ReassociateClassDomains::class)->state($this->freshClass()));
        $this->assertSame(['Oralidade'], array_column($state['sources'], 'name'));
        // Sem sugestão: o nome mudou, por isso a correspondência por nome igual falha.
        $this->assertNull($state['sources'][0]['suggested_target_id']);
        $this->assertNull($afterMigration[1]['domains']['Oralidade e Escuta']);
        $this->assertNotSame($before[1]['global'], $afterMigration[1]['global']);

        $this->reassociate([$this->domainIds()['OR'] => $this->domainIdByName('Oralidade e Escuta')]);
        $after = $this->periodResults();

        // Depois da reassociação os números voltam exatamente aos de partida.
        foreach ($before as $number => $row) {
            $this->assertSame($row['global'], $after[$number]['global']);
        }
        $this->assertSame($scores, $this->scoresDump());
        $this->assertSame($t4, $this->elementClassifications($this->tests['T4']));

        $this->record('S01-renomear', ['before' => $before, 'after_migration_only' => $afterMigration, 'after_reassociation' => $after, 'state' => $state['sources']]);
    }

    #[Test]
    public function s02_correcting_an_accent_in_a_domain_name_keeps_the_old_label(): void
    {
        $this->inTenant(function (): void {
            $subject = Subject::factory()->recycle($this->teacher->personalOrganization())->create(['name' => 'Francês (auditoria)']);
            $profile = app(ProfileBuilder::class)->create(
                ['name' => 'Francês 8 — auditoria', 'academic_year_id' => $this->profile->academic_year_id, 'subject_id' => $subject->id],
                Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id,
                [['name' => 'Expressao oral', 'weight' => 50], ['name' => 'Compreensao', 'weight' => 50]],
                ['8.º'],
            );
            app(ActivateProfileVersion::class)->activate($profile->refresh()->draftVersion(), $this->teacher);
            $this->profile = $profile->refresh();
        });

        $v2 = $this->newVersion([['name' => 'Expressão oral', 'weight' => 50], ['name' => 'Compreensão', 'weight' => 50]]);

        $labels = $this->inTenant(fn (): array => Domain::whereIn('id', $v2->domains()->pluck('domain_id'))->orderBy('id')->pluck('name')->all());
        $this->record('S02-acento', ['labels_after_correction' => $labels]);

        // OBSERVADO: a correção ortográfica não chega ao rótulo (firstOrCreate pelo código).
        $this->assertSame(['Expressao oral', 'Compreensao'], $labels);
    }

    #[Test]
    public function s03_changing_only_the_weights_recalculates_and_preserves_every_evidence(): void
    {
        $before = $this->periodResults();
        $scores = $this->scoresDump();
        $allocations = $this->allocationsDump();
        $elements = array_map(fn ($i) => $this->elementClassifications($i), $this->tests);

        $weights = ['Oralidade' => 10, 'Leitura' => 30, 'Educação Literária' => 20, 'Gramática' => 10, 'Escrita' => 30];
        $this->migrate($this->newVersion(array_map(fn ($n, $w) => ['name' => $n, 'weight' => $w], array_keys($weights), $weights)));
        $after = $this->periodResults();

        foreach ($after as $number => $row) {
            // Os desempenhos por domínio não mudam; só a média ponderada.
            $this->assertSame($before[$number]['domains'], $row['domains']);
            $this->assertSame($this->weighted($row['domains'], $weights), $row['global']);
            $this->assertLessThanOrEqual(100, (float) $row['global']);
        }
        $this->assertSame($scores, $this->scoresDump());
        $this->assertSame($allocations, $this->allocationsDump());
        $this->assertSame($elements, array_map(fn ($i) => $this->elementClassifications($i), $this->tests));

        $this->record('S03-ponderacoes', ['before' => $before, 'after' => $after]);
    }

    #[Test]
    public function s04_a_new_domain_without_evidence_is_left_out_and_the_weights_renormalise(): void
    {
        $weights = ['Oralidade' => 20, 'Leitura' => 20, 'Educação Literária' => 20, 'Gramática' => 20, 'Escrita' => 10, 'Projeto' => 10];
        $this->migrate($this->newVersion(array_map(fn ($n, $w) => ['name' => $n, 'weight' => $w], array_keys($weights), $weights)));
        $after = $this->periodResults();

        foreach ($after as $row) {
            $this->assertNull($row['domains']['Projeto']);
            $this->assertSame($this->weighted($row['domains'], $weights), $row['global']);
        }

        $this->record('S04-novo-dominio', ['after' => $after, 'note' => 'Projeto sem elementos: sai e os pesos renormalizam sobre 90.']);
    }

    #[Test]
    public function s05_example_b_a_domain_created_by_mistake_is_removed_with_no_trace_in_the_results(): void
    {
        $before = $this->periodResults();
        $mistake = [...self::FIVE_DOMAINS, ['name' => 'Criado por engano', 'weight' => 10]];
        $mistake[4]['weight'] = 10;
        $this->migrate($this->newVersion($mistake));
        $withMistake = $this->periodResults();

        $this->migrate($this->newVersion(self::FIVE_DOMAINS));
        $after = $this->periodResults();

        $state = $this->inTenant(fn () => app(ReassociateClassDomains::class)->state($this->freshClass()));
        $this->assertSame([], $state['sources']);
        $this->assertSame($before, $after);
        $this->assertNotSame($before[1]['global'], $withMistake[1]['global']);

        $this->record('S05-eliminar-engano', ['before' => $before, 'with_mistake' => $withMistake, 'after' => $after, 'versions' => 3]);
    }

    #[Test]
    public function s06_removing_a_used_domain_keeps_its_scores_and_leaves_them_out_of_the_period(): void
    {
        $before = $this->periodResults();
        $scores = $this->scoresDump();
        $t4 = $this->elementClassifications($this->tests['T4']);

        $this->migrate($this->newVersion([
            ['name' => 'Oralidade', 'weight' => 25], ['name' => 'Leitura', 'weight' => 25],
            ['name' => 'Educação Literária', 'weight' => 25], ['name' => 'Escrita', 'weight' => 25],
        ]));
        $after = $this->periodResults();
        $state = $this->inTenant(fn () => app(ReassociateClassDomains::class)->state($this->freshClass()));

        $this->assertSame($scores, $this->scoresDump());
        $this->assertArrayNotHasKey('Gramática', $after[1]['domains']);
        // ADR-0022: a classificação do elemento continua a somar a questão de Gramática.
        $this->assertSame($t4, $this->elementClassifications($this->tests['T4']));
        $this->assertSame('Gramática', $state['sources'][0]['name']);
        $this->assertSame(3, $state['sources'][0]['element_count']);
        $this->assertSame(3, $state['sources'][0]['item_count']);
        $this->assertTrue($state['sources'][0]['has_scores']);

        $this->record('S06-retirar-usado', ['before' => $before, 'after' => $after, 'element_T4' => $t4, 'source' => $state['sources'][0]]);
    }

    #[Test]
    public function s10_fixing_one_wrong_association_in_one_element_depends_on_its_state(): void
    {
        $d = $this->domainIds();
        $before = $this->periodResults();
        $scores = $this->scoresDump();
        $t3 = $this->elementClassifications($this->tests['T3']);

        // (a) Em correção: muda já, as pontuações ficam.
        $this->updateItems($this->tests['T3'], $this->itemsPayload($this->tests['T3'], ['Q1' => [['domain_id' => $d['LE'], 'allocation_percent' => 100]]]));
        $afterA = $this->periodResults();
        $this->assertSame($scores, $this->scoresDump());
        $this->assertSame($t3, $this->elementClassifications($this->tests['T3']));
        $this->assertNotSame($before[3]['domains']['Leitura'], $afterA[3]['domains']['Leitura']);

        // (b) Concluída: recusa até «Reabrir correção».
        $this->inTenant(fn () => app(CompleteCorrection::class)->complete(Instrument::whereKey($this->tests['T1']->id)->firstOrFail(), $this->teacher));
        $refusedCompleted = false;
        try {
            $this->updateItems($this->tests['T1'], $this->itemsPayload($this->tests['T1'], ['Q2' => [['domain_id' => $d['LE'], 'allocation_percent' => 100]]]));
        } catch (InstrumentValidationException) {
            $refusedCompleted = true;
        }
        $this->assertTrue($refusedCompleted);
        $this->inTenant(fn () => app(CompleteCorrection::class)->reopen(Instrument::whereKey($this->tests['T1']->id)->firstOrFail(), $this->teacher));
        $this->updateItems($this->tests['T1'], $this->itemsPayload($this->tests['T1'], ['Q2' => [['domain_id' => $d['LE'], 'allocation_percent' => 100]]]));

        // (c) Publicada: recusa e não se reabre — não há caminho para corrigir a associação.
        $this->inTenant(fn () => Instrument::whereKey($this->tests['T5']->id)->firstOrFail()->forceFill(['status' => InstrumentStatus::Published])->save());
        $refusedPublished = false;
        try {
            $this->updateItems($this->tests['T5'], $this->itemsPayload($this->tests['T5'], ['Q2' => [['domain_id' => $d['LE'], 'allocation_percent' => 100]]]));
        } catch (InstrumentValidationException) {
            $refusedPublished = true;
        }
        $this->assertTrue($refusedPublished);
        $this->assertFalse($this->inTenant(fn () => app(InstrumentStructureLock::class)->canBeReopened(Instrument::whereKey($this->tests['T5']->id)->firstOrFail())));
        $this->assertSame($scores, $this->scoresDump());

        $this->record('S10-associacao-errada', ['before' => $before, 'after_in_correction_fix' => $afterA, 'completed_refused_until_reopen' => $refusedCompleted, 'published_refused_no_reopen' => $refusedPublished]);
    }

    #[Test]
    public function s11_the_class_reassociation_rewrites_published_elements_that_the_element_lock_protects(): void
    {
        $this->inTenant(fn () => Instrument::whereKey($this->tests['T4']->id)->firstOrFail()->forceFill(['status' => InstrumentStatus::Published])->save());
        $d = $this->domainIds();

        $this->migrate($this->newVersion([
            ['name' => 'Oralidade', 'weight' => 25], ['name' => 'Leitura', 'weight' => 25],
            ['name' => 'Educação Literária', 'weight' => 25], ['name' => 'Escrita', 'weight' => 25],
        ]));
        $beforeT4 = $this->allocationsDump($this->tests['T4']->id);
        $this->reassociate([$d['GR'] => $d['ES']]);
        $afterT4 = $this->allocationsDump($this->tests['T4']->id);

        // OBSERVADO: a reassociação da turma passa por cima do bloqueio de um elemento publicado.
        $this->assertNotEquals($beforeT4, $afterT4);
        $this->assertSame((int) $d['ES'], (int) collect($afterT4)->firstWhere('code', 'Q2')['domain_id']);

        $this->record('S11-publicado-reassociado', ['T4_before' => $beforeT4, 'T4_after' => $afterT4]);
    }

    #[Test]
    public function s12_the_class_reassociation_moves_every_element_with_no_exception(): void
    {
        $d = $this->domainIds();
        $this->migrate($this->newVersion([
            ['name' => 'Oralidade', 'weight' => 25], ['name' => 'Leitura', 'weight' => 25],
            ['name' => 'Educação Literária', 'weight' => 25], ['name' => 'Escrita', 'weight' => 25],
        ]));
        $this->reassociate([$d['GR'] => $d['ES']]);

        $ids = collect($this->tests)->pluck('id')->all();
        $grammarLeft = collect($this->allocationsDump())->whereIn('instrument_id', $ids)->where('domain_id', $d['GR'])->count();
        $this->assertSame(0, $grammarLeft); // T1, T2 e T4: todas, sem exceções possíveis
        $this->record('S12-sem-excecoes', ['grammar_allocations_left' => $grammarLeft]);
    }

    #[Test]
    public function s14_going_back_to_the_previous_version_is_refused(): void
    {
        $v1 = $this->freshClass()->profileVersion;
        $this->migrate($this->newVersion([
            ['name' => 'Oralidade', 'weight' => 10], ['name' => 'Leitura', 'weight' => 30],
            ['name' => 'Educação Literária', 'weight' => 20], ['name' => 'Gramática', 'weight' => 10], ['name' => 'Escrita', 'weight' => 30],
        ]));

        $this->expectException(ProfileMigrationException::class);
        $this->migrate($v1->refresh());
    }

    #[Test]
    public function s19_two_long_domain_names_with_the_same_first_32_letters_break_the_save(): void
    {
        $this->expectException(QueryException::class);

        $this->newVersion([
            ['name' => 'Compreensão e expressão oral em contexto escolar', 'weight' => 50],
            ['name' => 'Compreensão e expressão oral em contexto social', 'weight' => 50],
        ]);
    }

    #[Test]
    public function s20_two_names_differing_only_in_punctuation_or_case_break_the_save(): void
    {
        $this->expectException(QueryException::class);

        $this->newVersion([['name' => 'Leitura', 'weight' => 50], ['name' => 'leitura.', 'weight' => 50]]);
    }

    #[Test]
    public function s21_lowering_a_cotacao_below_a_recorded_mark_is_refused(): void
    {
        $items = $this->itemsPayload($this->tests['T4']);
        $items[0]['points_possible'] = 10.0; // havia 54 pontos lançados em Q1 (60)
        $items[1]['points_possible'] = 90.0;

        $this->expectException(InstrumentValidationException::class);
        $this->updateItems($this->tests['T4'], $items);
    }

    #[Test]
    public function s22_removing_a_scored_question_is_refused(): void
    {
        $items = $this->itemsPayload($this->tests['T1']);
        array_pop($items);

        $this->expectException(InstrumentValidationException::class);
        $this->updateItems($this->tests['T1'], $items);
    }

    #[Test]
    public function s23_changing_the_split_of_a_question_between_two_domains(): void
    {
        $d = $this->domainIds();
        $before = $this->periodResults();
        $t2 = $this->elementClassifications($this->tests['T2']);

        $this->updateItems($this->tests['T2'], $this->itemsPayload($this->tests['T2'], ['Q2' => [
            ['domain_id' => $d['LE'], 'allocation_percent' => 70], ['domain_id' => $d['EL'], 'allocation_percent' => 30],
        ]]));
        $after = $this->periodResults();

        $this->assertSame($t2, $this->elementClassifications($this->tests['T2']));
        $sums = collect($this->allocationsDump())->groupBy(fn ($r) => $r['instrument_id'].':'.$r['code'])->map(fn ($rows) => $rows->sum(fn ($r) => (float) $r['allocation_percent']));
        $this->assertTrue($sums->every(fn ($sum) => abs($sum - 100) < 0.0001));

        $this->record('S23-reparticao', ['before' => $before, 'after' => $after, 'element_T2' => $t2]);
    }

    #[Test]
    public function s24_a_question_without_domain_counts_for_the_element_and_not_for_the_period(): void
    {
        $d = $this->domainIds();
        $t6 = $this->inTenant(function () use ($d): Instrument {
            $instrument = app(InstrumentBuilder::class)->create($this->freshClass(), [
                'academic_period_id' => $this->period1->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Teste T6 (questão sem domínio)', 'applied_on' => '2026-12-15', 'status' => 'in_correction',
                'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 100,
            ], [
                ['code' => 'Q1', 'points_possible' => 50, 'domains' => [['domain_id' => $d['LE'], 'allocation_percent' => 100]]],
                ['code' => 'Q2', 'points_possible' => 50, 'domains' => []],
            ]);
            $items = $instrument->items->keyBy('code');
            $first = $this->freshClass()->enrollments()->where('class_number', 1)->firstOrFail();
            app(RecordScores::class)->save($instrument, [
                ['enrollment_id' => $first->id, 'instrument_item_id' => $items['Q1']->id, 'result_state' => ResultState::Assessed->value, 'points_earned' => 25],
                ['enrollment_id' => $first->id, 'instrument_item_id' => $items['Q2']->id, 'result_state' => ResultState::Assessed->value, 'points_earned' => 50],
            ], $this->teacher);

            return $instrument->refresh();
        });

        $element = $this->elementClassifications($t6)[1];
        $period = $this->periodResults();
        $this->assertSame('75.000000', $element); // (25 + 50) / 100

        $this->updateItems($t6, $this->itemsPayload($t6, ['Q2' => [['domain_id' => $d['ES'], 'allocation_percent' => 100]]]));
        $afterAssign = $this->periodResults();
        $this->assertNotSame($period[1]['domains']['Escrita'], $afterAssign[1]['domains']['Escrita']);
        $this->assertSame($element, $this->elementClassifications($t6)[1]);

        $this->record('S24-sem-dominio', ['element' => $element, 'period_before_assign' => $period[1], 'period_after_assign' => $afterAssign[1]]);
    }

    #[Test]
    public function s25_a_bonus_in_a_removed_domain_never_takes_anything_above_100_or_below_0(): void
    {
        $d = $this->domainIds();
        $t7 = $this->inTenant(function () use ($d): Instrument {
            $instrument = app(InstrumentBuilder::class)->create($this->freshClass(), [
                'academic_period_id' => $this->period1->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Teste T7 (bónus)', 'applied_on' => '2026-12-16', 'status' => 'in_correction',
                'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 100, 'allow_bonus' => true,
            ], [
                ['code' => 'Q1', 'points_possible' => 20, 'domains' => [['domain_id' => $d['GR'], 'allocation_percent' => 100]]],
                ['code' => 'Q2', 'points_possible' => 80, 'domains' => [['domain_id' => $d['ES'], 'allocation_percent' => 100]]],
                ['code' => 'B1', 'points_possible' => 10, 'is_bonus' => true, 'domains' => [['domain_id' => $d['GR'], 'allocation_percent' => 100]]],
            ]);
            $items = $instrument->items->keyBy('code');
            $first = $this->freshClass()->enrollments()->where('class_number', 1)->firstOrFail();
            app(RecordScores::class)->save($instrument, [
                ['enrollment_id' => $first->id, 'instrument_item_id' => $items['Q1']->id, 'result_state' => ResultState::Assessed->value, 'points_earned' => 15],
                ['enrollment_id' => $first->id, 'instrument_item_id' => $items['Q2']->id, 'result_state' => ResultState::Assessed->value, 'points_earned' => 78],
                ['enrollment_id' => $first->id, 'instrument_item_id' => $items['B1']->id, 'result_state' => ResultState::Assessed->value, 'points_earned' => 10],
            ], $this->teacher);

            return $instrument->refresh();
        });

        $beforeElement = $this->elementClassifications($t7)[1];
        $this->migrate($this->newVersion([
            ['name' => 'Oralidade', 'weight' => 25], ['name' => 'Leitura', 'weight' => 25],
            ['name' => 'Educação Literária', 'weight' => 25], ['name' => 'Escrita', 'weight' => 25],
        ]));
        $afterElement = $this->elementClassifications($t7)[1];
        $period = $this->periodResults();

        foreach ([$beforeElement, $afterElement, $period[1]['global']] as $value) {
            $this->assertNotNull($value);
            $this->assertGreaterThanOrEqual(0, (float) $value);
            $this->assertLessThanOrEqual(100, (float) $value);
        }

        $this->record('S25-bonus-retirado', ['element_before' => $beforeElement, 'element_after_removal' => $afterElement, 'period' => $period[1]]);
    }

    #[Test]
    public function s28_weight_zero_takes_a_domain_out_of_the_calculation_and_back_without_losing_anything(): void
    {
        $before = $this->periodResults();
        $this->migrate($this->newVersion([
            ['name' => 'Oralidade', 'weight' => 25], ['name' => 'Leitura', 'weight' => 25],
            ['name' => 'Educação Literária', 'weight' => 25], ['name' => 'Gramática', 'weight' => 0], ['name' => 'Escrita', 'weight' => 25],
        ]));
        $zero = $this->periodResults();
        $outside = $this->inTenant(fn () => app(ReassociateClassDomains::class)->outsideCount($this->freshClass()));

        $this->assertSame(0, $outside); // a Gramática continua no perfil: nada fica «fora»
        $this->assertNotNull($zero[1]['domains']['Gramática']); // e o desempenho continua visível
        $this->assertSame($this->weighted($zero[1]['domains'], ['Oralidade' => 25, 'Leitura' => 25, 'Educação Literária' => 25, 'Gramática' => 0, 'Escrita' => 25]), $zero[1]['global']);

        $this->migrate($this->newVersion(self::FIVE_DOMAINS));
        $this->assertSame($before, $this->periodResults());

        $this->record('S28-peso-zero', ['before' => $before, 'weight_zero' => $zero]);
    }

    #[Test]
    public function s38_a_removed_domain_comes_back_by_name_without_any_reassociation(): void
    {
        $before = $this->periodResults();
        $this->migrate($this->newVersion([
            ['name' => 'Oralidade', 'weight' => 25], ['name' => 'Leitura', 'weight' => 25],
            ['name' => 'Educação Literária', 'weight' => 25], ['name' => 'Escrita', 'weight' => 25],
        ]));
        $this->migrate($this->newVersion(self::FIVE_DOMAINS));

        $this->assertSame(0, $this->inTenant(fn () => app(ReassociateClassDomains::class)->outsideCount($this->freshClass())));
        $this->assertSame($before, $this->periodResults());
        $this->record('S38-recuperar-dominio', ['restored_identically' => true, 'versions' => 3]);
    }

    #[Test]
    public function s18_applying_a_duplicate_profile_with_the_same_domain_names_needs_no_reassociation(): void
    {
        $before = $this->periodResults();
        $copy = $this->inTenant(function (): AssessmentProfile {
            $copy = app(DuplicateAssessmentProfile::class)->handle(AssessmentProfile::whereKey($this->profile->id)->firstOrFail(), 'Português 8 — cópia', $this->teacher);
            app(ActivateProfileVersion::class)->activate($copy->refresh()->draftVersion(), $this->teacher);

            return $copy->refresh();
        });
        $this->migrate($this->inTenant(fn () => AssessmentProfile::whereKey($copy->id)->firstOrFail()->currentVersion));

        $this->assertSame(0, $this->inTenant(fn () => app(ReassociateClassDomains::class)->outsideCount($this->freshClass())));
        $this->assertSame($before, $this->periodResults());
        $this->record('S18-duplicado', ['same_results' => true]);
    }
}
