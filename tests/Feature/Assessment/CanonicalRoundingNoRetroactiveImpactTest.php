<?php

namespace Tests\Feature\Assessment;

use App\Domain\Assessment\CalculationEngine;
use App\Domain\Assessment\CalculationOutcome;
use App\Domain\Assessment\CalculationRule;
use App\Models\AcademicYear;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentOrigin;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\Domain;
use App\Models\Instrument;
use App\Models\InstrumentType;
use App\Models\Organization;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\ScaleLevel;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\BuildEvaluationSheet;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\ConfirmClassification;
use App\Services\Assessment\Export\EvaluationSheetCsvWriter;
use App\Services\Assessment\Export\EvaluationSheetDocument;
use App\Services\Assessment\FormalProposalBasis;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\Moments\ConsolidateAssessmentMoment;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\ProposeClassifications;
use App\Services\Assessment\RecordScores;
use App\Services\StudentEnrollmentService;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\InstrumentTypesSeeder;
use Database\Seeders\SystemScalesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Assessment\CalculationEngineV11;
use Tests\TestCase;

/**
 * D-3 (DEC-RESP-20261225-L) sem impacto retroativo: o arredondamento a seis casas não toca no que
 * já foi confirmado nem nos momentos consolidados, e só muda as propostas abertas que estão num
 * limite — para cima.
 *
 * O «ANTES» É O MOTOR COM TRUNCAGEM. Sem bónus nem desconto, a v1.2 truncava exatamente como a
 * cópia congelada da v1.1, que é a da produção; propõe-se, confirma-se e consolida-se com ela. O
 * «depois» é o motor desta alteração. Uma turma fictícia, três domínios (30/50/20), um elemento
 * Leitura /60, Escrita /30, Gramática /20, e cinco alunos:
 *   1 e 2 — 47/18/16, exato 69,5 (truncagem: 69,499999 → 69, Suficiente); o 1 fica confirmado;
 *   3     — 55/12/2, exato 49,5 (truncagem: 49,499999 → 49, Insuficiente), aberto;
 *   4 e 5 — 55/20/13, exato 73,8333…, típico (proposta 74 nos dois motores); o 4 fica confirmado.
 */
class CanonicalRoundingNoRetroactiveImpactTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    private const MARKS = [
        1 => [47, 18, 16],
        2 => [47, 18, 16],
        3 => [55, 12, 2],
        4 => [55, 20, 13],
        5 => [55, 20, 13],
    ];

    #[Test]
    public function o_confirmado_e_o_consolidado_ficam_e_so_as_propostas_abertas_num_limite_sobem(): void
    {
        $this->travelTo(Carbon::parse('2027-01-10 10:00:00'));
        $this->scenario();

        $this->asTenant(function (): void {
            $class = SchoolClass::where('label', '8.º D3')->firstOrFail();
            $period = $class->academicYear->periods()->firstOrFail();
            $enrollments = $class->enrollments()->get()->keyBy('class_number');
            $find = fn (int $number): Classification => Classification::query()
                ->where('enrollment_id', $enrollments[$number]->id)
                ->where('academic_period_id', $period->id)
                ->where('scope', ClassificationScope::Period)
                ->whereNot('status', ClassificationStatus::Superseded)
                ->firstOrFail();
            $level = fn (string $code): int => ScaleLevel::query()
                ->where('scale_id', Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id)
                ->where('code', $code)->firstOrFail()->id;

            // ANTES: o motor que trunca propõe, o professor confirma 1 e 4 e consolida o momento.
            $this->useTruncatingEngine();
            app(ProposeClassifications::class)->forPeriod($class, $period);
            app(ConfirmClassification::class)->confirm($find(1), $this->teacher);
            app(ConfirmClassification::class)->confirm($find(4), $this->teacher);
            $sheets = app(CaptureEvaluationSheet::class);
            [, $moment] = app(ConsolidateAssessmentMoment::class)->captureAndConsolidate(
                $class, $period, ClassificationScope::Period, $sheets->suggestedLabel($period, SheetMomentKind::Final),
                Carbon::parse('2026-12-18'), $this->teacher, SheetMomentKind::Final, AssessmentMomentOrigin::ClassificationPublish,
            );

            $this->assertSame(['69.499999', '69', $level('3')], $this->proposal($find(1)));
            $this->assertSame(['69.499999', '69', $level('3')], $this->proposal($find(2)));
            $this->assertSame(['49.499999', '49', $level('2')], $this->proposal($find(3)));
            $this->assertSame(['73.833332', '74', $level('4')], $this->proposal($find(4)));
            $this->assertSame(['73.833332', '74', $level('4')], $this->proposal($find(5)));

            $frozen = fn (): array => [
                1 => $this->decision($find(1)),
                4 => $this->decision($find(4)),
            ];
            $consolidated = fn (): array => $this->momentState($moment);
            $frozenBefore = $frozen();
            $consolidatedBefore = $consolidated();
            $this->assertSame('69.499999', $this->sheetRow($moment, $enrollments[1]->id)['overall']['normalized_value']);

            // DEPOIS: o motor desta alteração. Ver a pauta viva, voltar a propor, ler o momento.
            $this->useCurrentEngine();
            $live = collect(app(BuildEvaluationSheet::class)->for($class, $period)['students'])->keyBy('enrollment_id');

            // Na pauta viva, só as propostas abertas num limite ficam desatualizadas, e a de hoje sobe.
            $this->assertTrue($live[$enrollments[2]->id]['classification']['proposal_is_stale']);
            $this->assertSame(['69.500000', '70', '4'], $this->current($live[$enrollments[2]->id]));
            $this->assertTrue($live[$enrollments[3]->id]['classification']['proposal_is_stale']);
            $this->assertSame(['49.500000', '50', '3'], $this->current($live[$enrollments[3]->id]));
            $this->assertFalse($live[$enrollments[5]->id]['classification']['proposal_is_stale']);
            $this->assertSame(['73.833334', '74', '4'], $this->current($live[$enrollments[5]->id]));
            $this->assertFalse($live[$enrollments[4]->id]['classification']['proposal_is_stale']);

            // O confirmado num limite: a pauta viva põe a proposta de hoje (70, Bom) ao lado da
            // decisão, e marca-a como desatualizada (D3 da análise: a marca não olha ao estado).
            // É só leitura: a decisão, a proposta guardada e o snapshot ficam (verificado abaixo).
            $confirmedOnBoundary = $live[$enrollments[1]->id]['classification'];
            $this->assertSame('confirmed', $confirmedOnBoundary['status']);
            $this->assertTrue($confirmedOnBoundary['proposal_is_stale']);
            $this->assertSame(['69.500000', '70', '4'], $this->current($live[$enrollments[1]->id]));
            $this->assertSame('3', $confirmedOnBoundary['final_scale_level_code']);

            $counts = app(ProposeClassifications::class)->forPeriod($class, $period);
            $this->assertSame(2, $counts['skipped_frozen']);
            $this->assertSame(3, $counts['updated']);
            $this->assertSame(0, $counts['created']);

            // O CONFIRMADO NÃO MUDA: proposta, decisão, snapshot, hash. Nem o momento consolidado.
            $this->assertSame($frozenBefore, $frozen());
            $this->assertSame($consolidatedBefore, $consolidated());
            $this->assertSame('69.499999', $this->sheetRow($moment, $enrollments[1]->id)['overall']['normalized_value']);
            $this->assertSame(
                $consolidatedBefore['period_document'],
                $this->documentRows(EvaluationSheetDocument::fromSnapshot($moment->fresh()->periodSheet)),
            );

            // AS ABERTAS NUM LIMITE SOBEM PARA A PROPOSTA DO VALOR EXATO; a típica só na sexta casa.
            $this->assertSame(['69.500000', '70', $level('4')], $this->proposal($find(2)));
            $this->assertSame(['49.500000', '50', $level('3')], $this->proposal($find(3)));
            $this->assertSame(['73.833334', '74', $level('4')], $this->proposal($find(5)));
            $this->assertSame(ClassificationStatus::Proposed, $find(2)->status);

            // E a de hoje pode ser confirmada: já não está desatualizada.
            app(ConfirmClassification::class)->confirm($find(2), $this->teacher);
            $this->assertSame('69.500000', (string) $find(2)->snapshot->result_normalized_value);
            $this->assertSame('70', $this->trimmed((string) $find(2)->snapshot->result_value));
        });
    }

    private function useTruncatingEngine(): void
    {
        app()->instance(CalculationEngine::class, new class extends CalculationEngine
        {
            public function calculate(array $scores, array $domainWeights, CalculationRule $rule, array $scaleBands = []): CalculationOutcome
            {
                return (new CalculationEngineV11)->calculate($scores, $domainWeights, $rule, $scaleBands);
            }
        });
        $this->forgetConsumers();
    }

    private function useCurrentEngine(): void
    {
        app()->forgetInstance(CalculationEngine::class);
        $this->forgetConsumers();
    }

    private function forgetConsumers(): void
    {
        foreach ([BuildEvaluationSheet::class, ClassResultsCalculator::class, ProposeClassifications::class, FormalProposalBasis::class, ConfirmClassification::class, CaptureEvaluationSheet::class, ConsolidateAssessmentMoment::class] as $service) {
            app()->forgetInstance($service);
        }
    }

    /**
     * @return array{0: string|null, 1: string|null, 2: int|null}
     */
    private function proposal(Classification $classification): array
    {
        return [
            $classification->proposed_normalized_value === null ? null : (string) $classification->proposed_normalized_value,
            $classification->proposed_value === null ? null : $this->trimmed((string) $classification->proposed_value),
            $classification->proposed_scale_level_id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decision(Classification $classification): array
    {
        $snapshot = $classification->snapshot;

        return [
            'status' => $classification->status->value,
            'proposal' => $this->proposal($classification),
            'final_value' => $classification->final_value === null ? null : (string) $classification->final_value,
            'final_scale_level_id' => $classification->final_scale_level_id,
            'lock_version' => $classification->lock_version,
            'snapshot_id' => $snapshot?->id,
            'snapshot_hash' => $snapshot?->payload_hash,
            'snapshot_engine' => $snapshot?->engine_version,
            'snapshot_normalized' => $snapshot === null ? null : (string) $snapshot->result_normalized_value,
            'snapshot_value' => $snapshot === null ? null : (string) $snapshot->result_value,
            'snapshot_level' => $snapshot?->result_scale_level_id,
            'snapshot_payload' => $snapshot?->payload,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function momentState(AssessmentMoment $moment): array
    {
        $fresh = $moment->fresh();

        return [
            'moment' => $fresh->only(['id', 'version', 'status', 'statistics_hash']),
            'statistics' => $fresh->statistics,
            'period_hash' => $fresh->periodSheet?->payload_hash,
            'period_payload' => $fresh->periodSheet?->payload,
            'accumulated_hash' => $fresh->accumulatedSheet?->payload_hash,
            'accumulated_payload' => $fresh->accumulatedSheet?->payload,
            'period_document' => $fresh->periodSheet === null ? null : $this->documentRows(EvaluationSheetDocument::fromSnapshot($fresh->periodSheet)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sheetRow(AssessmentMoment $moment, int $enrollmentId): array
    {
        return collect($moment->fresh()->periodSheet->payload['students'])->firstWhere('enrollment_id', $enrollmentId);
    }

    /** O momento como o professor o lê e exporta: o CSV da pauta guardada. */
    private function documentRows(EvaluationSheetDocument $document): string
    {
        return app(EvaluationSheetCsvWriter::class)->write($document);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{0: mixed, 1: string, 2: mixed}
     */
    private function current(array $row): array
    {
        return [
            $row['classification']['current_normalized_value'],
            $this->trimmed((string) $row['classification']['current_value']),
            $row['classification']['current_scale_level_code'],
        ];
    }

    private function trimmed(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    private function scenario(): void
    {
        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();
        $this->seed(SystemScalesSeeder::class);
        $this->seed(InstrumentTypesSeeder::class);

        $this->asTenant(function (): void {
            $year = AcademicYear::create([
                'label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30',
                'status' => 'active', 'country_code' => 'PT',
            ]);
            $year->periods()->create([
                'label' => '1.º Período', 'kind' => 'term', 'sequence' => 1,
                'starts_on' => '2026-09-14', 'ends_on' => '2026-12-19', 'status' => 'open',
            ]);
            $subject = Subject::factory()->recycle($this->organization)->create(['name' => 'Português']);
            $profile = app(ProfileBuilder::class)->create(
                ['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Perfil fictício', 'description' => 'D-3'],
                Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id,
                [['name' => 'Leitura', 'weight' => 30], ['name' => 'Escrita', 'weight' => 50], ['name' => 'Gramática', 'weight' => 20]],
                ['8.º'],
            );
            $version = app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $this->teacher);
            $class = SchoolClass::create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '8.º D3',
                'grade_level' => '8.º', 'status' => 'active', 'assessment_profile_version_id' => $version->id,
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);
            foreach (array_keys(self::MARKS) as $number) {
                app(StudentEnrollmentService::class)->enrollNew($class, ['name' => "Ficticio {$number}", 'class_number' => $number, 'enrolled_on' => '2026-09-14']);
            }

            $allocation = fn (string $name): array => [['domain_id' => Domain::where('name', $name)->firstOrFail()->id, 'allocation_percent' => 100]];
            $instrument = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $year->periods()->firstOrFail()->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Teste D-3', 'applied_on' => '2026-10-15', 'status' => 'in_correction',
                'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 110,
            ], [
                ['code' => 'L', 'points_possible' => 60, 'domains' => $allocation('Leitura')],
                ['code' => 'E', 'points_possible' => 30, 'domains' => $allocation('Escrita')],
                ['code' => 'G', 'points_possible' => 20, 'domains' => $allocation('Gramática')],
            ]);

            $this->record($instrument, $class);
        });
    }

    private function record(Instrument $instrument, SchoolClass $class): void
    {
        $items = $instrument->items()->orderBy('sequence')->get()->values();
        $enrollments = $class->enrollments()->get()->keyBy('class_number');
        $cells = [];

        foreach (self::MARKS as $number => $marks) {
            foreach ($marks as $position => $points) {
                $cells[] = [
                    'enrollment_id' => $enrollments[$number]->id,
                    'instrument_item_id' => $items[$position]->id,
                    'result_state' => ResultState::Assessed->value,
                    'points_earned' => (float) $points,
                ];
            }
        }

        app(RecordScores::class)->save($instrument, $cells, $this->teacher);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }
}
