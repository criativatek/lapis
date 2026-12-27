<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentOrigin;
use App\Models\AuditEvent;
use App\Models\ClassificationScope;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\ItemDomainAllocation;
use App\Models\ResultState;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\ClassCohort;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\InstrumentCompleteness;
use App\Services\Assessment\InstrumentPointsSummary;
use App\Services\Assessment\Moments\ConsolidateAssessmentMoment;
use App\Services\Assessment\ProfileVersionComparison;
use App\Services\Assessment\RecordScores;
use App\Support\Assessment\CorrectionWorkflowException;
use App\Support\Assessment\PercentageDisplay;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Inertia\Support\SessionKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * R7: a cotação de uma correção concluída não muda em silêncio. Tudo aqui passa
 * pelos pedidos HTTP — a recusa é do servidor, não do ecrã.
 */
class InstrumentStructureLockTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    /** Um elemento da demonstração com domínios e resultados, no estado pedido. */
    private function instrument(InstrumentStatus $status): Instrument
    {
        return $this->asTenant(function () use ($status): Instrument {
            $instrument = SchoolClass::where('label', '7.º A')->firstOrFail()->instruments()
                ->whereHas('items.domainAllocations')
                ->whereHas('academicPeriod', fn ($period) => $period->whereDate('starts_on', '<=', now()->toDateString()))
                ->whereDate('applied_on', '<=', now()->toDateString())
                ->orderBy('applied_on')
                ->firstOrFail();
            $instrument->update(['status' => $status]);

            return $instrument;
        });
    }

    /** O que o formulário de edição devolveria sem mexer em nada. */
    private function payload(Instrument $instrument): array
    {
        $response = $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}/edit");
        $response->assertOk();
        $data = $response->viewData('page')['props']['instrument'];

        return [
            ...collect($data)->only([
                'title', 'academic_period_id', 'instrument_type_id', 'applied_on', 'purpose',
                'counts_toward_classification', 'total_points', 'allow_bonus', 'groups',
            ])->all(),
            'items' => collect($data['items'])->map(fn (array $item): array => collect($item)->except('has_scores')->all())->all(),
            'submission_intent' => 'prepare',
        ];
    }

    private function save(Instrument $instrument, array $payload): TestResponse
    {
        return $this->actingAs($this->teacher)
            ->from("/instruments/{$instrument->ulid}/edit")
            ->put("/instruments/{$instrument->ulid}", $payload);
    }

    /**
     * O primeiro «Guardar» de uma alteração que muda resultados não escreve:
     * devolve o impacto. Devolve-o, depois de verificar que nada mudou.
     *
     * @return array<string, mixed>
     */
    private function previewImpact(Instrument $instrument, array $payload): array
    {
        $before = $this->structure($instrument);

        $this->save($instrument, $payload)->assertSessionHasErrors('impact');
        $impact = session(SessionKey::FLASH_DATA)['structureImpact'] ?? null;

        $this->assertIsArray($impact);
        $this->assertSame($before, $this->structure($instrument), 'Mostrar o impacto não pode escrever nada.');

        return $impact;
    }

    /** Mostra o impacto e confirma-o, como o ecrã faz. */
    private function saveConfirmed(Instrument $instrument, array $payload): TestResponse
    {
        $impact = $this->previewImpact($instrument, $payload);

        return $this->save($instrument, [...$payload, 'impact_fingerprint' => $impact['fingerprint']]);
    }

    /** Tudo o que entra no cálculo, tal como está guardado. */
    private function structure(Instrument $instrument): array
    {
        return $this->asTenant(function () use ($instrument): array {
            $fresh = $instrument->fresh();

            return [
                'total' => $fresh->total_points,
                'bonus' => $fresh->allow_bonus,
                'items' => $fresh->items()->with('domainAllocations')->get()->map(fn ($item): array => [
                    $item->ulid,
                    $item->points_possible,
                    $item->is_bonus,
                    $item->domainAllocations->sortBy('domain_id')->map(fn ($a): array => [(int) $a->domain_id, (string) $a->allocation_percent])->values()->all(),
                ])->all(),
            ];
        });
    }

    /** Passa 1 ponto da segunda questão para a primeira: o total mantém-se, o resultado não. */
    private function movePoint(array $payload): array
    {
        $payload['items'][0]['points_possible'] += 1;
        $payload['items'][1]['points_possible'] -= 1;

        return $payload;
    }

    /** @return iterable<string, array{string}> */
    public static function structuralChanges(): iterable
    {
        yield 'cotação de duas questões' => ['points'];
        yield 'bónus numa questão' => ['bonus'];
        yield 'domínios retirados' => ['domains'];
        yield 'questão acrescentada' => ['added'];
        yield 'questão retirada' => ['removed'];
        // T1: o que decide se, quando e para quem o elemento conta.
        yield 'deixa de contar para a classificação' => ['counts'];
        yield 'passa a diagnóstica' => ['purpose'];
        yield 'outra data' => ['applied_on'];
        yield 'outro período' => ['period'];
    }

    #[Test]
    #[DataProvider('structuralChanges')]
    public function a_completed_correction_refuses_a_structural_change(string $kind): void
    {
        $instrument = $this->instrument(InstrumentStatus::Completed);

        if ($kind === 'removed') {
            // Uma questão com notas já não se retirava; esta fica sem notas para a
            // recusa ser a do fecho.
            $this->asTenant(fn () => $instrument->items()->get()->last()->scores()->delete());
        }

        $before = $this->structure($instrument);
        $placement = $this->placement($instrument);
        $payload = $this->payload($instrument);

        match ($kind) {
            'points' => $payload = $this->movePoint($payload),
            'bonus' => $payload['items'][0]['is_bonus'] = true,
            'domains' => $payload['items'][0]['domains'] = [],
            'added' => $payload['items'][] = ['ulid' => null, 'group_index' => 0, 'code' => 'Q99', 'label' => '', 'points_possible' => 0, 'is_bonus' => true, 'domains' => []],
            'removed' => array_pop($payload['items']),
            'counts' => $payload['counts_toward_classification'] = false,
            'purpose' => $payload['purpose'] = 'diagnostic',
            'applied_on' => $payload['applied_on'] = Carbon::parse($payload['applied_on'])->subDay()->toDateString(),
            'period' => $payload['academic_period_id'] = $this->otherPeriodId($instrument),
        };

        if (in_array($kind, ['bonus', 'added', 'removed'], true)) {
            // Para que a recusa seja a do fecho e não a da soma das cotações.
            $payload['allow_bonus'] = true;
        }

        $this->save($instrument, $payload)->assertSessionHasErrors('items');

        $this->assertStringContainsString('Reabrir correção', session('errors')->first('items'));
        $this->assertSame($before, $this->structure($instrument));
        $this->assertSame($placement, $this->placement($instrument));
        $this->assertSame(InstrumentStatus::Completed, $this->asTenant(fn () => $instrument->fresh()->status));
    }

    /** O período, a data, a finalidade e a contagem, tal como estão guardados (T1). */
    private function placement(Instrument $instrument): array
    {
        return $this->asTenant(function () use ($instrument): array {
            $fresh = $instrument->fresh();

            return [$fresh->academic_period_id, $fresh->applied_on->toDateString(), $fresh->purpose, (bool) $fresh->counts_toward_classification];
        });
    }

    private function otherPeriodId(Instrument $instrument): int
    {
        return $this->asTenant(fn (): int => (int) AcademicPeriod::query()
            ->where('academic_year_id', $instrument->schoolClass->academic_year_id)
            ->whereKeyNot($instrument->academic_period_id)
            ->orderBy('sequence')
            ->firstOrFail()->id);
    }

    #[Test]
    public function a_completed_correction_still_accepts_titles_contents_and_criteria_without_touching_the_weights(): void
    {
        $instrument = $this->instrument(InstrumentStatus::Completed);

        // Uma repartição que não sobrevive à ida e volta em pontos (33,3333 %).
        $this->asTenant(function () use ($instrument): void {
            $item = $instrument->items()->with('domainAllocations')->firstOrFail();
            $first = $item->domainAllocations->first();
            $other = $instrument->items()->with('domainAllocations')->get()
                ->flatMap->domainAllocations->pluck('domain_id')->first(fn ($id) => $id !== $first->domain_id);
            $this->assertNotNull($other);
            $item->domainAllocations->each->delete();
            ItemDomainAllocation::create(['instrument_item_id' => $item->id, 'domain_id' => $first->domain_id, 'allocation_percent' => '33.3333']);
            ItemDomainAllocation::create(['instrument_item_id' => $item->id, 'domain_id' => $other, 'allocation_percent' => '66.6667']);
        });

        $before = $this->structure($instrument);
        $payload = $this->payload($instrument);
        $payload['title'] = 'Teste com título novo';
        $payload['items'][0]['label'] = 'Conteúdo novo';
        $payload['items'][0]['criterion_note'] = 'Critério novo';
        $points = $payload['items'][0]['points_possible'];

        foreach ($payload['items'][0]['domains'] as &$allocation) {
            $allocation['allocation_percent'] = round($points * $allocation['allocation_percent'] / 100, 2) / $points * 100;
        }
        unset($allocation);

        $this->save($instrument, $payload)->assertSessionHasNoErrors();

        $this->assertSame($before, $this->structure($instrument));
        $this->asTenant(function () use ($instrument): void {
            $this->assertSame('Teste com título novo', $instrument->fresh()->title);
            $this->assertSame('Critério novo', $instrument->items()->firstOrFail()->criterion_note);
        });
    }

    #[Test]
    public function the_teacher_reopens_the_correction_and_then_changes_the_points(): void
    {
        $instrument = $this->instrument(InstrumentStatus::Completed);
        $payload = $this->movePoint($this->payload($instrument));

        $this->save($instrument, $payload)->assertSessionHasErrors('items');

        $this->actingAs($this->teacher)->post("/instruments/{$instrument->ulid}/reopen")->assertSessionHasNoErrors();
        $this->saveConfirmed($instrument, $payload)->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(
            $payload['items'][0]['points_possible'],
            (float) $this->asTenant(fn () => $instrument->items()->firstOrFail()->points_possible),
            0.0001,
        );
    }

    #[Test]
    public function a_published_element_refuses_the_change_and_cannot_be_reopened(): void
    {
        $instrument = $this->instrument(InstrumentStatus::Published);
        $before = $this->structure($instrument);

        $this->save($instrument, $this->movePoint($this->payload($instrument)))->assertSessionHasErrors('items');
        $this->assertStringContainsString('publicado', session('errors')->first('items'));

        $this->actingAs($this->teacher)->post("/instruments/{$instrument->ulid}/reopen")->assertSessionHasErrors('status');
        $this->assertSame($before, $this->structure($instrument));
    }

    #[Test]
    public function a_consolidated_moment_is_named_in_the_refusal_and_stays_intact(): void
    {
        $instrument = $this->instrument(InstrumentStatus::Completed);

        $this->asTenant(function () use ($instrument): void {
            app(ConsolidateAssessmentMoment::class)->captureAndConsolidate(
                $instrument->schoolClass,
                $instrument->academicPeriod,
                ClassificationScope::Period,
                'Intercalar',
                Carbon::parse('2026-12-15'),
                $this->teacher,
                SheetMomentKind::Interim,
                AssessmentMomentOrigin::EvaluationSheet,
            );
        });

        $frozen = fn (): array => $this->asTenant(fn (): array => AssessmentMoment::query()
            ->where('class_id', $instrument->class_id)
            ->with(['periodSheet', 'accumulatedSheet'])
            ->orderBy('id')->get()
            ->map(fn (AssessmentMoment $moment): array => [
                $moment->status->value, $moment->basis_hash, $moment->periodSheet?->payload, $moment->accumulatedSheet?->payload,
            ])->all());

        $before = $frozen();
        $this->assertNotEmpty($before);
        $payload = $this->movePoint($this->payload($instrument));

        $this->save($instrument, $payload)->assertSessionHasErrors('items');
        $this->assertStringContainsString('momento de avaliação consolidado', session('errors')->first('items'));

        // Consolidar não fecha nada (product-direction §3.4): reabre e altera.
        // O impacto nomeia o momento, que guarda o que leu.
        $this->actingAs($this->teacher)->post("/instruments/{$instrument->ulid}/reopen")->assertSessionHasNoErrors();
        $impact = $this->previewImpact($instrument, $payload);
        $this->assertNotEmpty($impact['moments']);
        $this->save($instrument, [...$payload, 'impact_fingerprint' => $impact['fingerprint']])->assertSessionHasNoErrors();

        $this->assertSame($before, $frozen());
    }

    #[Test]
    public function assigning_a_missing_domain_is_refused_while_the_correction_is_completed(): void
    {
        $instrument = $this->instrument(InstrumentStatus::Completed);
        [$group, $domain] = $this->asTenant(function () use ($instrument): array {
            $item = $instrument->items()->with(['domainAllocations', 'group'])->firstOrFail();
            $domain = $item->domainAllocations->first()->domain_id;
            $item->domainAllocations->each->delete();

            return [$item->group->ulid, $domain];
        });
        $before = $this->structure($instrument);
        $assignment = ['assignments' => [['group' => $group, 'domain_id' => $domain]]];

        $this->actingAs($this->teacher)->post("/instruments/{$instrument->ulid}/domains", $assignment)
            ->assertSessionHasErrors('assignments');
        $this->assertSame($before, $this->structure($instrument));

        $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}")
            ->assertInertia(fn ($page) => $page->where('domainAssignment.locked_reason', fn ($reason) => str_contains((string) $reason, 'Reabrir correção')));

        // Reaberta, associa-se — depois de ver o impacto (as notas passam a contar).
        $this->actingAs($this->teacher)->post("/instruments/{$instrument->ulid}/reopen");
        $this->actingAs($this->teacher)->post("/instruments/{$instrument->ulid}/domains", $assignment)->assertSessionHasErrors('impact');
        $this->assertSame($before, $this->structure($instrument));
        $impact = session(SessionKey::FLASH_DATA)['structureImpact'];
        $this->actingAs($this->teacher)->post("/instruments/{$instrument->ulid}/domains", [...$assignment, 'impact_fingerprint' => $impact['fingerprint']])->assertSessionHasNoErrors();
        $this->assertNotSame($before, $this->structure($instrument));
    }

    #[Test]
    public function after_reopening_a_change_that_moves_results_shows_who_and_what_changes_and_applies_only_the_confirmed_impact(): void
    {
        $instrument = $this->instrument(InstrumentStatus::Completed);
        $this->actingAs($this->teacher)->post("/instruments/{$instrument->ulid}/reopen")->assertSessionHasNoErrors();
        $this->assertNull($this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}/edit")->viewData('page')['props']['structure_lock']);

        $payload = $this->movePoint($this->payload($instrument));
        $elementBefore = $this->elementPercentages($instrument);

        // T3: reaberta a correção, o aviso não desaparece — passa a ser o impacto.
        $impact = $this->previewImpact($instrument, $payload);

        $this->assertGreaterThan(0, $impact['affected_enrollment_count']);
        $this->assertSame($impact['affected_enrollment_count'], count($impact['rows']));
        $this->assertSame(64, strlen($impact['fingerprint']));
        $readings = collect($impact['rows'])->flatMap(fn (array $row): array => array_column($row['cells'], 'reading'))->unique()->values()->all();
        $this->assertContains('Neste elemento', $readings);
        $this->assertTrue(collect($readings)->contains(fn (string $reading): bool => str_contains($reading, '— período')));
        $this->assertTrue(collect($readings)->contains(fn (string $reading): bool => str_contains($reading, 'desempenho acumulado')));

        foreach ($impact['rows'] as $row) {
            $this->assertNotSame('', $row['name']);
            foreach ($row['cells'] as $cell) {
                $this->assertNotSame($cell['before'], $cell['after']);
            }
        }

        // Outro impacto (outra impressão digital) não se aplica: volta a mostrar-se.
        $before = $this->structure($instrument);
        $this->save($instrument, [...$payload, 'impact_fingerprint' => str_repeat('a', 64)])->assertSessionHasErrors('impact');
        $this->assertStringContainsString('mudaram desde', session('errors')->first('impact'));
        $this->assertSame($before, $this->structure($instrument));

        $this->save($instrument, [...$payload, 'impact_fingerprint' => $impact['fingerprint']])->assertSessionHasNoErrors();
        $this->assertNotSame($before, $this->structure($instrument));

        // O antes e o depois que se mostraram são os do motor, aluno a aluno.
        $elementAfter = $this->elementPercentages($instrument);
        $shown = collect($impact['rows'])->mapWithKeys(fn (array $row): array => [
            $row['class_number'] => collect($row['cells'])->first(fn (array $cell): bool => $cell['reading'] === 'Neste elemento' && $cell['domain'] === null),
        ]);
        $changed = 0;

        foreach ($elementBefore as $classNumber => $was) {
            $now = $elementAfter[$classNumber];

            if ($was === $now) {
                $this->assertNull($shown->get($classNumber), "Aluno n.º {$classNumber}: mostrado como alterado sem mudar.");

                continue;
            }

            $changed++;
            $this->assertSame($was, $shown->get($classNumber)['before'] ?? null);
            $this->assertSame($now, $shown->get($classNumber)['after'] ?? null);
        }
        // Passar um ponto de cotação de Q2 para Q1 mantém a cotação total: a classificação do elemento
        // (pontos obtidos / cotação aplicável, ADR-0022) só muda a quem uma dessas questões ficou fora da
        // cotação. O que muda sempre é o desempenho por domínio, neste elemento e nos períodos.
        // Aqui todos os alunos com as duas questões classificadas (nenhuma fica fora da cotação): para eles a
        // classificação do elemento não muda, e «Neste elemento» não a mostra como alterada.
        $bothAssessed = $this->asTenant(fn (): array => StudentItemScore::query()
            ->whereIn('instrument_item_id', Instrument::findOrFail($instrument->id)->items()->orderBy('sequence')->limit(2)->pluck('id'))
            ->get()->groupBy('enrollment_id')
            ->filter(fn ($cells): bool => $cells->count() === 2 && $cells->every(fn ($cell): bool => $cell->result_state === ResultState::Assessed))
            ->keys()->map(fn ($id): int => (int) $id)->all());
        $this->assertNotEmpty($bothAssessed);
        foreach ($this->asTenant(fn (): array => Enrollment::query()->whereIn('id', $bothAssessed)->pluck('class_number')->all()) as $number) {
            $this->assertSame($elementBefore[(int) $number], $elementAfter[(int) $number], "Aluno n.º {$number}: a cotação total não mudou.");
            $this->assertNull($shown->get((int) $number), "Aluno n.º {$number}: «Neste elemento» não mudou.");
        }
        $domainCells = collect($impact['rows'])->flatMap(fn (array $row): array => $row['cells'])
            ->filter(fn (array $cell): bool => $cell['reading'] === 'Neste elemento' && $cell['domain'] !== null);
        $this->assertNotEmpty($domainCells);

        // T4: a auditoria guarda o antes, o depois e quantos alunos mudaram.
        $event = $this->asTenant(fn () => AuditEvent::query()->where('event', 'instrument.updated')->where('subject_id', $instrument->id)->latest('id')->firstOrFail());
        $this->assertTrue($event->properties['structure_changed']);
        $this->assertSame($impact['affected_enrollment_count'], $event->properties['affected_enrollment_count']);
        $this->assertSame($impact['fingerprint'], $event->properties['impact_fingerprint']);
        $this->assertNotSame($event->properties['structure_before']['items'], $event->properties['structure_after']['items']);
        $this->assertStringContainsString('com confirmação', $event->summary);
    }

    #[Test]
    public function a_question_added_together_with_a_change_of_points_can_be_confirmed(): void
    {
        $instrument = $this->instrument(InstrumentStatus::InCorrection);
        $payload = $this->movePoint($this->payload($instrument));
        // Uma questão nova recebe um ulid novo a cada passagem: a impressão
        // digital não pode depender dele, senão nunca se confirmaria.
        $payload['items'][] = ['ulid' => null, 'group_index' => 0, 'code' => 'Q99', 'label' => '', 'points_possible' => 0, 'is_bonus' => true, 'domains' => []];
        $payload['allow_bonus'] = true;
        $count = $this->asTenant(fn (): int => $instrument->items()->count());

        $this->saveConfirmed($instrument, $payload)->assertSessionHasNoErrors();

        $this->assertSame($count + 1, $this->asTenant(fn (): int => $instrument->items()->count()));
    }

    #[Test]
    public function a_change_that_moves_no_result_is_saved_without_confirmation_and_still_audited(): void
    {
        $instrument = $this->instrument(InstrumentStatus::InCorrection);
        $payload = $this->payload($instrument);
        $this->assertFalse($payload['allow_bonus']);
        // Permitir bónus sem nenhuma questão de bónus não muda nenhum resultado.
        $payload['allow_bonus'] = true;

        $this->save($instrument, $payload)->assertSessionHasNoErrors();

        $this->assertTrue($this->asTenant(fn () => $instrument->fresh()->allow_bonus));
        $event = $this->asTenant(fn () => AuditEvent::query()->where('event', 'instrument.updated')->where('subject_id', $instrument->id)->latest('id')->firstOrFail());
        $this->assertSame(0, $event->properties['affected_enrollment_count']);
        $this->assertFalse($event->properties['structure_before']['allow_bonus']);
        $this->assertTrue($event->properties['structure_after']['allow_bonus']);
    }

    #[Test]
    public function reopening_keeps_the_no_bonus_zero_of_a_student_who_left_without_an_exit_date_and_says_so(): void
    {
        $instrument = $this->instrument(InstrumentStatus::Completed);
        [$enrollmentId, $itemId] = $this->asTenant(function () use ($instrument): array {
            $item = $instrument->items()->firstOrFail();
            $enrollment = $instrument->schoolClass->enrollments()->orderBy('class_number')->firstOrFail();
            StudentItemScore::query()->updateOrCreate(
                ['instrument_item_id' => $item->id, 'enrollment_id' => $enrollment->id],
                ['instrument_id' => $instrument->id, 'result_state' => ResultState::Assessed, 'points_earned' => 0, 'state_reason' => InstrumentCompleteness::BONUS_NOT_AWARDED],
            );
            // Saiu da turma sem data de saída: já não aceita notas neste elemento.
            $enrollment->forceFill(['status' => EnrollmentStatus::Left, 'left_on' => null])->save();

            return [$enrollment->id, $item->id];
        });

        $this->actingAs($this->teacher)->post("/instruments/{$instrument->ulid}/reopen")
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->asTenant(function () use ($instrument, $enrollmentId, $itemId): void {
            $this->assertSame(InstrumentStatus::InCorrection, $instrument->fresh()->status);
            $kept = StudentItemScore::query()->where('enrollment_id', $enrollmentId)->where('instrument_item_id', $itemId)->firstOrFail();
            $this->assertSame(InstrumentCompleteness::BONUS_NOT_AWARDED, $kept->state_reason);
            $this->assertSame(ResultState::Assessed, $kept->result_state);
            $event = AuditEvent::query()->where('event', 'instrument.correction_reopened')->latest('id')->firstOrFail();
            $this->assertSame(1, $event->properties['bonus_cells_kept_for_former_students']);
        });
        $this->assertStringContainsString('sem bónus atribuído', session(SessionKey::FLASH_DATA)['toast']['message']);
    }

    #[Test]
    public function an_element_of_an_earlier_period_read_by_a_later_accumulated_moment_is_warned(): void
    {
        $instrument = $this->instrument(InstrumentStatus::Completed);
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00'));

        $this->asTenant(function () use ($instrument): void {
            $later = AcademicPeriod::query()
                ->where('academic_year_id', $instrument->schoolClass->academic_year_id)
                ->where('sequence', '>', $instrument->academicPeriod->sequence)
                ->orderBy('sequence')->firstOrFail();
            // O intervalo do momento é o do período seguinte: não contém a data
            // do elemento, mas o desempenho acumulado lê-o (T6).
            $this->assertFalse($later->starts_on->lte($instrument->applied_on));

            app(ConsolidateAssessmentMoment::class)->captureAndConsolidate(
                $instrument->schoolClass,
                $later,
                ClassificationScope::Accumulated,
                'Intercalar do período seguinte',
                Carbon::parse('2027-03-01'),
                $this->teacher,
                SheetMomentKind::Interim,
                AssessmentMomentOrigin::EvaluationSheet,
            );
        });

        $lock = $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}/edit")->viewData('page')['props']['structure_lock'];
        $this->assertStringContainsString('momento de avaliação consolidado', (string) $lock);
    }

    #[Test]
    public function the_edit_screen_says_upfront_that_the_correction_is_closed_and_offers_to_reopen(): void
    {
        $completed = $this->instrument(InstrumentStatus::Completed);
        $props = $this->actingAs($this->teacher)->get("/instruments/{$completed->ulid}/edit")->viewData('page')['props'];
        $this->assertStringContainsString('Reabrir correção', (string) $props['structure_lock']);
        $this->assertTrue($props['can_reopen']);

        $this->asTenant(fn () => $completed->update(['status' => InstrumentStatus::Published]));
        $props = $this->actingAs($this->teacher)->get("/instruments/{$completed->ulid}/edit")->viewData('page')['props'];
        $this->assertStringContainsString('publicado', (string) $props['structure_lock']);
        $this->assertFalse($props['can_reopen']);
    }

    #[Test]
    public function an_archived_element_still_counts_and_so_refuses_a_structural_change(): void
    {
        $instrument = $this->instrument(InstrumentStatus::Archived);
        $before = $this->structure($instrument);

        $this->save($instrument, $this->movePoint($this->payload($instrument)))->assertSessionHasErrors('items');
        $this->assertStringContainsString('arquivado', session('errors')->first('items'));
        $this->assertSame($before, $this->structure($instrument));
    }

    #[Test]
    public function recording_scores_rereads_the_state_under_the_lock_and_refuses_a_correction_closed_meanwhile(): void
    {
        $instrument = $this->instrument(InstrumentStatus::InCorrection);

        $this->asTenant(function () use ($instrument): void {
            // Este pedido leu o elemento «em correção»; outro separador concluiu-o entretanto.
            $stale = Instrument::query()->findOrFail($instrument->id);
            Instrument::query()->whereKey($instrument->id)->update(['status' => InstrumentStatus::Completed->value]);
            $item = $stale->items()->firstOrFail();
            $enrollment = $stale->schoolClass->enrollments()->where('status', EnrollmentStatus::Active->value)->firstOrFail();

            try {
                app(RecordScores::class)->save($stale, [[
                    'enrollment_id' => $enrollment->id,
                    'instrument_item_id' => $item->id,
                    'result_state' => ResultState::Pending->value,
                ]], $this->teacher);
                $this->fail('Uma correção concluída entretanto não aceita notas.');
            } catch (CorrectionWorkflowException $exception) {
                $this->assertStringContainsString('Reabra a correção', $exception->getMessage());
            }
        });
    }

    /**
     * O resultado de cada aluno neste elemento, como o motor o dá, no formato
     * do impacto — por número de turma.
     *
     * @return array<int, string>
     */
    private function elementPercentages(Instrument $instrument): array
    {
        return $this->asTenant(function () use ($instrument): array {
            $fresh = Instrument::query()->with(['items.domainAllocations', 'schoolClass'])->findOrFail($instrument->id);
            $enrollments = ClassCohort::enrollmentsFor($fresh->schoolClass);
            $outcomes = app(ClassResultsCalculator::class)->forInstrumentCohort($fresh->schoolClass, $fresh, $enrollments);
            // «Neste elemento» é a classificação do elemento (ADR-0022): pontos obtidos / cotação aplicável.
            $points = app(InstrumentPointsSummary::class)->forInstrumentWithOutcomes($fresh, $enrollments, StudentItemScore::query()->where('instrument_id', $fresh->id)->get(), $outcomes, InstrumentPointsSummary::profileDomainIdsOf($fresh));
            $byNumber = [];

            foreach ($enrollments as $enrollmentId => $enrollment) {
                $value = isset($outcomes[$enrollmentId]) && ($points[$enrollmentId]['applies'] ?? true) ? ($points[$enrollmentId]['percent_exact'] ?? null) : null;
                $byNumber[(int) $enrollment->class_number] = $value === null
                    ? '—'
                    : str_replace('.', ',', ProfileVersionComparison::trimZeros((string) PercentageDisplay::truncate($value))).'%';
            }

            return $byNumber;
        });
    }
}
