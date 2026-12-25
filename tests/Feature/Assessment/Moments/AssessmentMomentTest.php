<?php

namespace Tests\Feature\Assessment\Moments;

use App\Domain\Export\GeneratedExportFile;
use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\AssessmentMomentOrigin;
use App\Models\AssessmentMomentStatus;
use App\Models\AuditEvent;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\EvaluationSheetExport;
use App\Models\InterimAssessment;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\BuildEvaluationSheet;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\ConfirmClassification;
use App\Services\Assessment\Moments\AssessmentMomentBasis;
use App\Services\Assessment\ProposeClassifications;
use App\Support\Assessment\AssessmentInterval;
use App\Support\Hashing\CanonicalPayload;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Consolidação histórica da avaliação (E08, primeira etapa).
 *
 * Um momento é um CABEÇALHO que aponta para conteúdo congelado que já existe.
 * O que se defende aqui: guardar consolida (sem segunda operação), as duas
 * leituras nascem juntas ou não nascem, retificar preserva a versão anterior,
 * e consolidar não fecha nada.
 */
class AssessmentMomentTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio ANTES de qualquer dado: os dados nascem na data do teste,
        // seja qual for o dia em que a suite corre.
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        // O relógio ANTES de qualquer dado: o «1.º Semestre» da demonstração
        // vai de 14/09/2026 a 29/01/2027 e uma data futura é recusada.
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback, ?User $user = null): mixed
    {
        return app(CurrentOrganization::class)->runFor(($user ?? $this->teacher)->personalOrganization(), $callback);
    }

    /** @return array{SchoolClass, AcademicPeriod} */
    private function context(): array
    {
        return $this->asTenant(function (): array {
            $schoolClass = SchoolClass::where('label', '7.º A')->firstOrFail();

            return [$schoolClass, $schoolClass->academicYear->periods()->where('sequence', 1)->firstOrFail()];
        });
    }

    private function save(?string $label = null, string $scope = 'period', ?string $moment = null): TestResponse
    {
        [$class, $period] = $this->context();

        return $this->actingAs($this->teacher)->post(
            "/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar",
            array_filter([
                'moment_label' => $label ?? $this->structuralTitle(),
                'effective_at' => $period->starts_on->copy()->addDays(30)->toDateString(),
                'scope' => $scope,
                'moment' => $moment,
            ]),
        );
    }

    private function structuralTitle(): string
    {
        [, $period] = $this->context();

        return app(CaptureEvaluationSheet::class)->suggestedLabel($period);
    }

    private function saveInterim(string $name = 'Intercalar de novembro'): TestResponse
    {
        [$class, $period] = $this->context();

        return $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/avaliacoes-intercalares", [
            'academic_period_id' => $period->id,
            'reference_date' => '2026-11-15',
            'name' => $name,
        ]);
    }

    private function moment(): AssessmentMoment
    {
        return $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->orderByDesc('id')->firstOrFail());
    }

    private function rectify(AssessmentMoment $moment, string $reason = 'Corrigi a classificação da Carolina.', ?User $as = null): TestResponse
    {
        [$class] = $this->context();

        return $this->actingAs($as ?? $this->teacher)->post(
            "/classes/{$class->ulid}/momentos/{$moment->ulid}/retificar",
            ['reason' => $reason],
        );
    }

    /** Uma alteração real e posterior: confirma um nível para a Carolina. */
    private function decideCarolinasClassification(): void
    {
        [$class, $period] = $this->context();

        $this->asTenant(function () use ($class, $period): void {
            app(ProposeClassifications::class)->forPeriod($class, $period);

            $carolina = Classification::query()
                ->where('academic_period_id', $period->id)
                ->get()
                ->first(fn (Classification $classification): bool => $classification->enrollment->student->identity->display_name === 'Carolina Nunes');

            $levelFour = $class->profileVersion->scale->levels()->where('code', '4')->firstOrFail();

            app(ConfirmClassification::class)->confirm($carolina, $this->teacher, $levelFour->id);
        });
    }

    /** Uma nota corrigida depois: muda o que qualquer leitura de hoje diz. */
    private function correctAScore(): void
    {
        $this->asTenant(function (): void {
            StudentItemScore::query()
                ->where('result_state', 'assessed')
                ->orderBy('id')
                ->firstOrFail()
                ->update(['points_earned' => 1]);
        });
    }

    // ----------------------------------------------------- guardar consolida

    #[Test]
    public function saving_a_sheet_creates_one_moment_with_both_readings(): void
    {
        $this->save()->assertRedirect();

        $this->asTenant(function (): void {
            $this->assertSame(1, AssessmentMoment::query()->count());
            $this->assertSame(2, EvaluationSheetExport::query()->count());

            $moment = AssessmentMoment::query()->with(['periodSheet', 'accumulatedSheet'])->firstOrFail();

            $this->assertSame(ClassificationScope::Period, $moment->periodSheet->scope);
            $this->assertSame(ClassificationScope::Accumulated, $moment->accumulatedSheet->scope);
            $this->assertSame($moment->periodSheet->moment_label, $moment->accumulatedSheet->moment_label);
            $this->assertSame($moment->label, $moment->periodSheet->moment_label);
            $this->assertSame(
                $moment->periodSheet->effective_at->toDateString(),
                $moment->accumulatedSheet->effective_at->toDateString(),
            );
            $this->assertSame($moment->reference_date->toDateString(), $moment->periodSheet->effective_at->toDateString());
            $this->assertNull($moment->interim_assessment_id);
            $this->assertSame(AssessmentMomentOrigin::EvaluationSheet, $moment->origin);
            $this->assertSame(1, $moment->version);
            $this->assertSame(AssessmentMomentStatus::Valid, $moment->status);
            $this->assertNull($moment->root_id);
            $this->assertSame($this->teacher->id, $moment->confirmed_by);
        });
    }

    #[Test]
    public function saving_the_accumulated_scope_pairs_it_with_a_period_companion(): void
    {
        $this->save(scope: 'accumulated')->assertRedirect();

        $moment = $this->moment()->load(['periodSheet', 'accumulatedSheet']);

        $this->assertSame(ClassificationScope::Period, $moment->periodSheet->scope);
        $this->assertSame(ClassificationScope::Accumulated, $moment->accumulatedSheet->scope);
    }

    #[Test]
    public function the_basis_copies_the_rules_the_payloads_do_not_carry(): void
    {
        $this->save()->assertRedirect();

        [$class] = $this->context();
        $moment = $this->moment();

        $version = $this->asTenant(fn () => $class->profileVersion()->with('profile')->firstOrFail());

        $this->assertSame($version->id, $moment->assessment_profile_version_id);
        $this->assertSame($version->ulid, $moment->basis['profile']['version_ulid']);
        $this->assertSame($version->version_number, $moment->basis['profile']['version_number']);
        $this->assertSame($version->profile->name, $moment->basis['profile']['profile_name']);
        $this->assertSame($version->scale->name, $moment->basis['profile']['scale']['name']);
        $this->assertArrayHasKey('rounding_mode', $moment->basis['profile']);
        $this->assertArrayHasKey('absence_mode', $moment->basis['profile']);
        $this->assertArrayHasKey('period_weights', $moment->basis['profile']);
        $this->assertNotEmpty($moment->basis['engine_version']);
        $this->assertSame($moment->periodSheet->payload_hash, $moment->basis['content']['period_sheet']['payload_hash']);
        $this->assertSame($moment->accumulatedSheet->payload_hash, $moment->basis['content']['accumulated_sheet']['payload_hash']);
        $this->assertSame(CanonicalPayload::hash($moment->basis), $moment->basis_hash);

        // Os pesos dos domínios já viajam no payload: não se duplicam.
        $this->assertArrayNotHasKey('domains', $moment->basis['profile']);
    }

    #[Test]
    public function the_basis_builder_is_deterministic(): void
    {
        $this->save()->assertRedirect();

        [$class] = $this->context();
        $moment = $this->moment();

        $again = $this->asTenant(fn (): array => app(AssessmentMomentBasis::class)->build($class, $moment->periodSheet, $moment->accumulatedSheet));

        $this->assertSame($moment->basis_hash, $again['hash']);
    }

    #[Test]
    public function saving_records_a_single_consolidation_event_without_text(): void
    {
        $this->save('Reunião de avaliação — dezembro')->assertRedirect();

        $events = AuditEvent::query()->where('event', 'assessment_moment.consolidated')->get();

        $this->assertCount(1, $events);

        $properties = $events->first()->properties;
        [$class, $period] = $this->context();

        $this->assertSame('custom', $properties['kind']);
        $this->assertSame('evaluation_sheet', $properties['origin']);
        $this->assertSame($class->id, $properties['class_id']);
        $this->assertSame($period->id, $properties['academic_period_id']);
        $this->assertSame(1, $properties['version']);
        $this->assertStringNotContainsString('Reunião', json_encode($properties, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function a_failing_companion_rolls_everything_back(): void
    {
        $this->app->bind(CaptureEvaluationSheet::class, fn ($app) => new class($app->make(BuildEvaluationSheet::class)) extends CaptureEvaluationSheet
        {
            public function capture(
                SchoolClass $class,
                AcademicPeriod $period,
                ClassificationScope $scope,
                string $momentLabel,
                Carbon $effectiveAt,
                User $author,
                string $adapter = 'snapshot',
                array $extraWarnings = [],
                ?GeneratedExportFile $file = null,
                SheetMomentKind $moment = SheetMomentKind::Final,
                ?AssessmentInterval $interval = null,
                array $extraPayload = [],
            ): EvaluationSheetExport {
                $export = parent::capture($class, $period, $scope, $momentLabel, $effectiveAt, $author, $adapter, $extraWarnings, $file, $moment, $interval, $extraPayload);

                if ($scope === ClassificationScope::Period) {
                    throw new RuntimeException('a segunda captura falhou');
                }

                return $export;
            }
        });

        $this->withoutExceptionHandling();

        try {
            $this->save();
            $this->fail('A falha da companheira devia propagar-se.');
        } catch (RuntimeException $exception) {
            $this->assertSame('a segunda captura falhou', $exception->getMessage());
        }

        $this->asTenant(function (): void {
            $this->assertSame(0, EvaluationSheetExport::query()->count());
            $this->assertSame(0, AssessmentMoment::query()->count());
        });
        $this->assertSame(0, AuditEvent::query()->where('event', 'assessment_moment.consolidated')->count());
    }

    // ------------------------------------------------------------- os tipos

    #[Test]
    public function a_structural_title_is_a_period_final_and_an_own_title_is_custom(): void
    {
        $this->save()->assertRedirect();
        $this->assertSame(AssessmentMomentKind::PeriodFinal, $this->moment()->kind);

        $this->save('Conselho de Turma — dezembro')->assertRedirect();
        $this->assertSame(AssessmentMomentKind::Custom, $this->moment()->kind);
    }

    #[Test]
    public function the_interim_tab_is_an_interim_moment(): void
    {
        [, $period] = $this->context();
        $title = app(CaptureEvaluationSheet::class)->suggestedLabel($period, SheetMomentKind::Interim);

        $this->save($title, moment: 'interim')->assertRedirect();

        $this->assertSame(AssessmentMomentKind::Interim, $this->moment()->kind);
    }

    // ------------------------------------------------------ avaliação intercalar

    #[Test]
    public function capturing_an_interim_creates_the_moment_without_a_second_event(): void
    {
        $this->saveInterim()->assertRedirect();

        $moment = $this->moment();
        $interim = $this->asTenant(fn (): InterimAssessment => InterimAssessment::query()->firstOrFail());

        $this->assertSame(AssessmentMomentKind::Interim, $moment->kind);
        $this->assertSame(AssessmentMomentOrigin::InterimAssessment, $moment->origin);
        $this->assertSame($interim->id, $moment->interim_assessment_id);
        $this->assertNull($moment->period_sheet_id);
        $this->assertNull($moment->accumulated_sheet_id);
        $this->assertSame('Intercalar de novembro', $moment->label);
        $this->assertSame('2026-11-15', $moment->reference_date->toDateString());
        $this->assertSame($interim->snapshot_hash, $moment->basis['content']['interim_assessment']['snapshot_hash']);

        $this->assertSame(0, AuditEvent::query()->where('event', 'assessment_moment.consolidated')->count());
        $created = AuditEvent::query()->where('event', 'interim_assessment.created')->get();
        $this->assertCount(1, $created);
        $this->assertSame($moment->id, $created->first()->properties['assessment_moment_id']);
    }

    #[Test]
    public function an_interim_with_a_moment_is_never_deleted_it_is_annulled(): void
    {
        $this->saveInterim()->assertRedirect();

        [$class] = $this->context();
        $interim = $this->asTenant(fn (): InterimAssessment => InterimAssessment::query()->firstOrFail());

        $this->actingAs($this->teacher)
            ->from("/classes/{$class->ulid}/avaliacoes-intercalares/{$interim->ulid}")
            ->delete("/classes/{$class->ulid}/avaliacoes-intercalares/{$interim->ulid}")
            ->assertSessionHasErrors('delete');

        $this->asTenant(function (): void {
            $this->assertSame(1, InterimAssessment::query()->count());
            $this->assertSame(1, AssessmentMoment::query()->count());
        });
        $this->assertSame(0, AuditEvent::query()->where('event', 'interim_assessment.deleted')->count());
    }

    #[Test]
    public function an_interim_kept_before_the_consolidation_has_no_moment_and_can_still_be_deleted(): void
    {
        $this->saveInterim()->assertRedirect();

        [$class] = $this->context();
        $interim = $this->asTenant(fn (): InterimAssessment => InterimAssessment::query()->firstOrFail());
        // Uma fotografia anterior à consolidação histórica: sem cabeçalho.
        $this->asTenant(fn (): mixed => AssessmentMoment::query()->delete());

        $this->actingAs($this->teacher)
            ->delete("/classes/{$class->ulid}/avaliacoes-intercalares/{$interim->ulid}")
            ->assertRedirect();

        $this->asTenant(function (): void {
            $this->assertSame(0, InterimAssessment::query()->count());
            $this->assertSame(0, AssessmentMoment::query()->count());
        });
        $this->assertSame(1, AuditEvent::query()->where('event', 'interim_assessment.deleted')->count());
    }

    #[Test]
    public function deleting_an_interim_that_belongs_to_a_rectification_chain_is_refused(): void
    {
        $this->saveInterim()->assertRedirect();
        $first = $this->moment();

        $this->correctAScore();
        $this->rectify($first)->assertSessionHasNoErrors();

        [$class] = $this->context();

        foreach ([$first, $this->moment()] as $moment) {
            $interim = $this->asTenant(fn (): InterimAssessment => InterimAssessment::query()->findOrFail($moment->interim_assessment_id));

            $this->actingAs($this->teacher)
                ->delete("/classes/{$class->ulid}/avaliacoes-intercalares/{$interim->ulid}")
                ->assertSessionHasErrors('delete');
        }

        $this->asTenant(function (): void {
            $this->assertSame(2, InterimAssessment::query()->count());
            $this->assertSame(2, AssessmentMoment::query()->count());
        });
        $this->assertSame(0, AuditEvent::query()->where('event', 'interim_assessment.deleted')->count());
    }

    // ------------------------------------------------- consolidar não fecha nada

    #[Test]
    public function consolidating_freezes_the_content_and_closes_nothing(): void
    {
        $this->save()->assertRedirect();

        $before = $this->asTenant(fn () => EvaluationSheetExport::query()->orderBy('id')->get()->map->payload_hash->all());

        // A pauta viva continua editável: uma classificação nova é aceite.
        $this->decideCarolinasClassification();

        $exports = $this->asTenant(fn () => EvaluationSheetExport::query()->orderBy('id')->get());

        $this->assertSame($before, $exports->map->payload_hash->all());
        $this->assertTrue($exports->every(fn (EvaluationSheetExport $export): bool => $export->isIntact()));
        $this->assertSame(1, $this->asTenant(fn (): int => AssessmentMoment::query()->count()));

        // E guardar outra vez é possível: nenhum fecho foi escrito.
        $this->save('Conselho de Turma — janeiro')->assertRedirect();
        $this->assertSame(2, $this->asTenant(fn (): int => AssessmentMoment::query()->count()));
    }

    // ----------------------------------------------------------- retificação

    #[Test]
    public function rectifying_creates_version_two_and_keeps_version_one_intact(): void
    {
        $this->save()->assertRedirect();
        $first = $this->moment();
        $oldHashes = [$first->periodSheet->payload_hash, $first->accumulatedSheet->payload_hash];

        $this->decideCarolinasClassification();

        $this->rectify($first, 'Corrigi a classificação da Carolina.')->assertSessionHasNoErrors()->assertRedirect();

        $this->asTenant(function () use ($first, $oldHashes): void {
            $this->assertSame(2, AssessmentMoment::query()->count());

            $old = AssessmentMoment::query()->findOrFail($first->id);
            $new = AssessmentMoment::query()->where('rectifies_id', $first->id)->firstOrFail();

            $this->assertSame(AssessmentMomentStatus::Superseded, $old->status);
            $this->assertNotNull($old->superseded_at);
            $this->assertSame([$old->periodSheet->payload_hash, $old->accumulatedSheet->payload_hash], $oldHashes);
            $this->assertTrue($old->periodSheet->isIntact());
            $this->assertTrue($old->accumulatedSheet->isIntact());

            $this->assertSame(2, $new->version);
            $this->assertSame(AssessmentMomentStatus::Valid, $new->status);
            $this->assertSame($old->id, $new->root_id);
            $this->assertSame($old->id, $new->rectifies_id);
            $this->assertSame('Corrigi a classificação da Carolina.', $new->rectification_reason);
            $this->assertSame($old->label, $new->label);
            $this->assertSame($old->kind, $new->kind);
            $this->assertSame($old->reference_date->toDateString(), $new->reference_date->toDateString());
            $this->assertNotSame($old->period_sheet_id, $new->period_sheet_id);
            $this->assertNotSame($old->periodSheet->payload_hash, $new->periodSheet->payload_hash);
            $this->assertSame(1, AssessmentMoment::query()->where('status', 'valid')->count());
        });
    }

    #[Test]
    public function a_third_version_keeps_a_single_valid_one_and_the_root(): void
    {
        $this->save()->assertRedirect();
        $first = $this->moment();
        $this->decideCarolinasClassification();
        $this->rectify($first)->assertSessionHasNoErrors();
        $second = $this->moment();

        // Uma terceira alteração: outra confirmação, noutro aluno.
        $this->asTenant(function (): void {
            [$class, $period] = $this->context();
            $other = Classification::query()
                ->where('academic_period_id', $period->id)
                ->get()
                ->first(fn (Classification $c): bool => $c->status->value === 'proposed' && $c->enrollment->student->identity->display_name !== 'Carolina Nunes');
            $level = $class->profileVersion->scale->levels()->where('code', '3')->firstOrFail();
            app(ConfirmClassification::class)->confirm($other, $this->teacher, $level->id);
        });

        $this->rectify($second, 'Ajuste da classificação de outro aluno.')->assertSessionHasNoErrors();

        $this->asTenant(function () use ($first): void {
            $this->assertSame(3, AssessmentMoment::query()->count());
            $this->assertSame(1, AssessmentMoment::query()->where('status', 'valid')->count());
            $this->assertSame(2, AssessmentMoment::query()->where('root_id', $first->id)->count());
            $this->assertSame(3, AssessmentMoment::query()->orderByDesc('id')->firstOrFail()->version);
        });
    }

    #[Test]
    public function a_reason_is_required_and_at_least_ten_characters(): void
    {
        $this->save()->assertRedirect();
        $moment = $this->moment();
        $this->decideCarolinasClassification();

        $this->rectify($moment, '')->assertSessionHasErrors('reason');
        $this->rectify($moment, 'curto')->assertSessionHasErrors('reason');

        $this->assertSame(1, $this->asTenant(fn (): int => AssessmentMoment::query()->count()));
    }

    #[Test]
    public function a_superseded_version_cannot_be_rectified_again(): void
    {
        $this->save()->assertRedirect();
        $first = $this->moment();
        $this->decideCarolinasClassification();
        $this->rectify($first)->assertSessionHasNoErrors();

        $this->rectify($first, 'Tentativa sobre a versão antiga.')->assertSessionHasErrors('reason');

        $this->assertSame(2, $this->asTenant(fn (): int => AssessmentMoment::query()->count()));
        $this->assertSame(1, $this->asTenant(fn (): int => AssessmentMoment::query()->where('status', 'valid')->count()));
    }

    #[Test]
    public function rectifying_with_nothing_changed_is_refused_and_writes_nothing(): void
    {
        $this->save()->assertRedirect();
        $moment = $this->moment();
        $exports = $this->asTenant(fn (): int => EvaluationSheetExport::query()->count());

        $response = $this->rectify($moment);

        $response->assertSessionHasErrors('reason');
        $this->assertStringContainsString('Nada mudou', session('errors')->first('reason'));

        $this->asTenant(function () use ($exports): void {
            $this->assertSame(1, AssessmentMoment::query()->count());
            $this->assertSame($exports, EvaluationSheetExport::query()->count());
            $this->assertSame(AssessmentMomentStatus::Valid, AssessmentMoment::query()->firstOrFail()->status);
        });
        $this->assertSame(0, AuditEvent::query()->where('event', 'assessment_moment.rectified')->count());
    }

    /**
     * Revisão da #493: um momento consolidado ANTES das chaves de apresentação do 13.6 (o motivo de «não
     * aplicável» e o porquê do ⚠ sem valor) continua a ser reconhecido como «nada mudou».
     */
    #[Test]
    public function an_old_moment_without_the_presentation_keys_is_still_recognised_as_unchanged(): void
    {
        $this->save()->assertRedirect();
        $moment = $this->moment();

        $stripped = 0;
        $this->asTenant(function () use (&$stripped): void {
            foreach (EvaluationSheetExport::query()->get() as $export) {
                $payload = $this->withoutKeys($export->payload, ['unassessed', 'not_applicable_reason'], $stripped);
                // Como uma pauta guardada antes destas chaves existirem: íntegra, só sem elas.
                DB::table('evaluation_sheet_exports')->where('id', $export->id)->update([
                    'payload' => json_encode($payload),
                    'payload_hash' => CanonicalPayload::hash($payload),
                ]);
            }
        });
        $this->assertGreaterThan(0, $stripped, 'a turma de demonstração tem estas chaves (Filipe entrou depois)');

        $response = $this->rectify($moment);

        $response->assertSessionHasErrors('reason');
        $this->assertStringContainsString('Nada mudou', session('errors')->first('reason'));
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  list<string>  $keys
     * @return array<array-key, mixed>
     */
    private function withoutKeys(array $value, array $keys, int &$stripped): array
    {
        foreach ($value as $key => $child) {
            if (is_string($key) && in_array($key, $keys, true)) {
                unset($value[$key]);
                $stripped++;

                continue;
            }

            if (is_array($child)) {
                $value[$key] = $this->withoutKeys($child, $keys, $stripped);
            }
        }

        return $value;
    }

    #[Test]
    public function rectifying_an_interim_captures_a_new_photograph_on_the_same_date(): void
    {
        $this->saveInterim()->assertRedirect();
        $first = $this->moment();

        $this->correctAScore();

        $this->rectify($first)->assertSessionHasNoErrors();

        $second = $this->moment();

        $this->assertSame(2, $second->version);
        $this->assertSame('2026-11-15', $second->reference_date->toDateString());
        $this->assertNotSame($first->interim_assessment_id, $second->interim_assessment_id);
        $this->assertSame(
            AssessmentMomentStatus::Superseded,
            $this->asTenant(fn (): AssessmentMomentStatus => AssessmentMoment::query()->findOrFail($first->id)->status),
        );
        $this->assertSame('Intercalar de novembro', $second->interimAssessment->name);
    }

    #[Test]
    public function rectifying_audits_ids_but_never_the_reason_or_titles(): void
    {
        $this->save('Reunião de avaliação — dezembro')->assertRedirect();
        $first = $this->moment();
        $this->decideCarolinasClassification();

        $this->rectify($first, 'Motivo confidencial da retificação.')->assertSessionHasNoErrors();

        $event = AuditEvent::query()->where('event', 'assessment_moment.rectified')->firstOrFail();

        $this->assertSame($first->id, $event->properties['previous_moment_id']);
        $this->assertSame(2, $event->properties['version']);
        $this->assertSame('custom', $event->properties['kind']);

        foreach (AuditEvent::query()->whereIn('event', ['assessment_moment.rectified', 'assessment_moment.consolidated'])->get() as $audited) {
            $dump = json_encode([$audited->properties, $audited->summary], JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('confidencial', $dump);
            $this->assertStringNotContainsString('Reunião', $dump);
        }
    }

    #[Test]
    public function a_colleague_of_another_organization_cannot_rectify_and_nothing_is_written(): void
    {
        $this->save()->assertRedirect();
        $moment = $this->moment();
        $this->decideCarolinasClassification();

        $stranger = User::factory()->create();

        $this->rectify($moment, 'Tentativa de uma pessoa de fora.', $stranger)->assertNotFound();

        $this->assertSame(1, $this->asTenant(fn (): int => AssessmentMoment::query()->count()));
        $this->assertSame(0, AuditEvent::query()->where('event', 'assessment_moment.rectified')->count());
    }

    #[Test]
    public function a_moment_cannot_be_rectified_through_another_class_of_the_same_organization(): void
    {
        $this->save()->assertRedirect();
        $moment = $this->moment();
        $this->decideCarolinasClassification();

        $otherClass = $this->asTenant(function (): SchoolClass {
            $original = SchoolClass::where('label', '7.º A')->firstOrFail();

            $class = SchoolClass::create([
                'academic_year_id' => $original->academic_year_id,
                'subject_id' => $original->subject_id,
                'grade_level' => $original->grade_level,
                'label' => '7.º B',
                'status' => 'preparation',
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            return $class;
        });

        $this->actingAs($this->teacher)
            ->post("/classes/{$otherClass->ulid}/momentos/{$moment->ulid}/retificar", ['reason' => 'Pela turma errada, de propósito.'])
            ->assertNotFound();

        $this->assertSame(1, $this->asTenant(fn (): int => AssessmentMoment::query()->count()));
    }

    // ------------------------------------------------------------- o modelo

    #[Test]
    public function the_model_is_immutable_apart_from_being_superseded(): void
    {
        $this->save()->assertRedirect();
        $moment = $this->moment();

        foreach (['label' => 'Outro título', 'period_sheet_id' => 999, 'version' => 7, 'rectification_reason' => 'x'] as $column => $value) {
            $fresh = $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->findOrFail($moment->id));

            try {
                $fresh->forceFill([$column => $value])->save();
                $this->fail("Alterar {$column} devia lançar.");
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        // Só valid → superseded.
        $fresh = $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->findOrFail($moment->id));
        $fresh->forceFill(['status' => AssessmentMomentStatus::Superseded, 'superseded_at' => now()])->save();
        $this->assertSame(
            AssessmentMomentStatus::Superseded,
            $this->asTenant(fn (): AssessmentMomentStatus => AssessmentMoment::query()->findOrFail($moment->id)->status),
        );

        $this->expectException(LogicException::class);
        $fresh = $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->findOrFail($moment->id));
        $fresh->forceFill(['status' => AssessmentMomentStatus::Valid])->save();
    }

    // ---------------------------------------------------- consulta e histórico

    #[Test]
    public function the_history_lists_moments_with_versions_and_no_loose_companion(): void
    {
        $this->save()->assertRedirect();
        $first = $this->moment();
        $this->decideCarolinasClassification();
        $this->rectify($first)->assertSessionHasNoErrors();

        // Uma pauta guardada antes da consolidação: sem cabeçalho.
        [$class, $period] = $this->context();
        $legacy = $this->asTenant(fn (): EvaluationSheetExport => app(CaptureEvaluationSheet::class)->capture(
            $class,
            $period,
            ClassificationScope::Period,
            'Pauta antiga',
            Carbon::parse('2026-11-01'),
            $this->teacher,
        ));

        $response = $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/historico");
        $response->assertOk();
        /** @var array<string, mixed> $props */
        $props = $response->viewData('page')['props'];

        $this->assertCount(1, $props['moments']);
        $versions = $props['moments'][0]['versions'];
        $this->assertCount(2, $versions);
        $this->assertSame([2, 1], array_column($versions, 'version'));
        $this->assertSame(['valid', 'superseded'], array_column($versions, 'status'));
        $this->assertTrue($versions[0]['is_valid']);
        $this->assertSame('Corrigi a classificação da Carolina.', $versions[0]['rectification_reason']);
        $this->assertCount(2, $versions[0]['readings']);
        $this->assertSame(['period', 'accumulated'], array_column($versions[0]['readings'], 'scope'));
        $this->assertSame('period_final', $versions[0]['kind']);
        $this->assertStringStartsWith('Final — ', $versions[0]['kind_label']);

        // Só a antiga fica nas entradas soltas; as companheiras nunca.
        $this->assertSame([$legacy->ulid], array_column($props['entries'], 'ulid'));
    }

    #[Test]
    public function an_old_sheet_without_a_header_still_opens_without_a_moment_banner(): void
    {
        [$class, $period] = $this->context();
        $legacy = $this->asTenant(fn (): EvaluationSheetExport => app(CaptureEvaluationSheet::class)->capture(
            $class,
            $period,
            ClassificationScope::Period,
            'Pauta antiga',
            Carbon::parse('2026-11-01'),
            $this->teacher,
        ));

        $response = $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/historico/{$legacy->ulid}");
        $response->assertOk();
        $props = $response->viewData('page')['props'];

        $this->assertNull($props['moment']);
        $this->assertNotNull($props['snapshot']);
    }

    #[Test]
    public function an_open_sheet_says_its_moment_reading_version_and_the_valid_one(): void
    {
        $this->save()->assertRedirect();
        $first = $this->moment();
        $firstPeriodUlid = $first->periodSheet->ulid;
        $firstAccumulatedUlid = $first->accumulatedSheet->ulid;
        $this->decideCarolinasClassification();
        $this->rectify($first)->assertSessionHasNoErrors();
        $second = $this->moment();

        [$class] = $this->context();

        // A versão substituída, na leitura do período.
        $response = $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/historico/{$firstPeriodUlid}");
        $banner = $response->viewData('page')['props']['moment'];

        $this->assertSame(1, $banner['version']);
        $this->assertFalse($banner['is_valid']);
        $this->assertSame('period', $banner['reading']);
        $this->assertSame($firstAccumulatedUlid, $banner['other_reading']['ulid']);
        $this->assertSame('Leitura acumulada do ano', $banner['other_reading']['reading_label']);
        $this->assertSame($second->periodSheet->ulid, $banner['valid_version']['sheet_ulid']);
        $this->assertSame('Corrigi a classificação da Carolina.', $banner['superseded_by']['reason']);

        // A válida, na leitura acumulada.
        $response = $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/historico/{$second->accumulatedSheet->ulid}");
        $banner = $response->viewData('page')['props']['moment'];

        $this->assertTrue($banner['is_valid']);
        $this->assertSame('accumulated', $banner['reading']);
        $this->assertNull($banner['valid_version']);
        $this->assertNull($banner['superseded_by']);
    }

    #[Test]
    public function an_interim_page_says_the_version_of_its_moment(): void
    {
        $this->saveInterim()->assertRedirect();
        $first = $this->moment();
        $oldInterimUlid = $first->interimAssessment->ulid;
        $this->correctAScore();
        $this->rectify($first)->assertSessionHasNoErrors();
        $second = $this->moment();

        [$class] = $this->context();

        $response = $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/avaliacoes-intercalares/{$oldInterimUlid}");
        $banner = $response->viewData('page')['props']['moment'];

        $this->assertSame(1, $banner['version']);
        $this->assertFalse($banner['is_valid']);
        $this->assertSame($second->interimAssessment->ulid, $banner['valid_version']['interim_ulid']);
    }

    #[Test]
    public function moments_are_isolated_between_organizations(): void
    {
        $this->save()->assertRedirect();

        $stranger = User::factory()->create();

        $count = $this->asTenant(fn (): int => AssessmentMoment::query()->count(), $stranger);

        $this->assertSame(0, $count);
    }
}
