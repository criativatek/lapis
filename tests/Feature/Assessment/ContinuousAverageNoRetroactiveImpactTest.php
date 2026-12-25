<?php

namespace Tests\Feature\Assessment;

use App\Domain\Assessment\Bc;
use App\Models\AcademicYear;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentOrigin;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\Domain;
use App\Models\InstrumentType;
use App\Models\Organization;
use App\Models\ProfileVersionPeriod;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\ScaleLevel;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\BuildClassSynopsis;
use App\Services\Assessment\BuildEvaluationSheet;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\ConfirmClassification;
use App\Services\Assessment\ContinuousAssessment;
use App\Services\Assessment\DecisionScaleReader;
use App\Services\Assessment\FormalProposalBasis;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\Moments\ConsolidateAssessmentMoment;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\ProposeClassifications;
use App\Services\Assessment\RecordScores;
use App\Services\Assessment\ScaleProposalResolver;
use App\Services\StudentEnrollmentService;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\InstrumentTypesSeeder;
use Database\Seeders\SystemScalesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * D-3 na avaliação contínua, sem impacto retroativo.
 *
 * A proposta do 2.º semestre é a avaliação contínua (FormalProposalBasis): 40 % do 1.º, 60 % do
 * 2.º. Um aluno com 27/40 (67,5 %) e 85/120 (70,833333 %) tem exatamente 69,5. ANTES, a média
 * truncada dava 69,4999998: proposta 69 e NENHUM nível (cai entre as bandas 69,499999 e
 * 69,500000). Dois alunos assim; o 1 é confirmado e consolidado com a média antiga, o 2 fica
 * aberto. DEPOIS, com a média canónica: o confirmado, o snapshot e o momento ficam byte a byte, e
 * a proposta aberta passa a 69,500000, 70, Bom.
 */
class ContinuousAverageNoRetroactiveImpactTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    #[Test]
    public function a_media_antiga_confirmada_fica_e_so_a_proposta_aberta_ganha_o_nivel(): void
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));
        $this->scenario();

        $this->asTenant(function (): void {
            $class = SchoolClass::where('label', '8.º D3C')->firstOrFail();
            $second = $class->academicYear->periods()->where('sequence', 2)->firstOrFail();
            $enrollments = $class->enrollments()->get()->keyBy('class_number');
            $find = fn (int $number): Classification => Classification::query()
                ->where('enrollment_id', $enrollments[$number]->id)
                ->where('academic_period_id', $second->id)
                ->where('scope', ClassificationScope::Period)
                ->whereNot('status', ClassificationStatus::Superseded)
                ->firstOrFail();
            $level = fn (string $code): int => ScaleLevel::query()
                ->where('scale_id', Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id)
                ->where('code', $code)->firstOrFail()->id;

            // ANTES: a média truncada a dez casas, como estava.
            $this->useTruncatedAverage();
            app(ProposeClassifications::class)->forPeriod($class, $second);
            $this->assertSame(['69', null], [$this->trimmed((string) $find(1)->proposed_value), $find(1)->proposed_scale_level_id]);
            $this->assertSame(['69', null], [$this->trimmed((string) $find(2)->proposed_value), $find(2)->proposed_scale_level_id]);

            // Sem nível proposto, o professor diz o nível; confirma o 1 e consolida o semestre.
            app(ConfirmClassification::class)->confirm($find(1), $this->teacher, finalScaleLevelId: $level('3'));
            $sheets = app(CaptureEvaluationSheet::class);
            [, $moment] = app(ConsolidateAssessmentMoment::class)->captureAndConsolidate(
                $class, $second, ClassificationScope::Period, $sheets->suggestedLabel($second, SheetMomentKind::Final),
                Carbon::parse('2027-06-19'), $this->teacher, SheetMomentKind::Final, AssessmentMomentOrigin::ClassificationPublish,
            );
            $this->assertSame('69.4999998000', $find(1)->snapshot->payload['normalized_value']);

            $frozenBefore = $this->decision($find(1));
            $momentBefore = $this->momentState($moment);

            // DEPOIS: a média canónica.
            $this->useCurrentAverage();
            $live = collect(app(BuildEvaluationSheet::class)->for($class, $second)['students'])->keyBy('enrollment_id');
            $this->assertSame('69.500000', $live[$enrollments[2]->id]['classification']['current_normalized_value']);
            $this->assertSame('4', $live[$enrollments[2]->id]['classification']['current_scale_level_code']);
            $this->assertTrue($live[$enrollments[2]->id]['classification']['proposal_is_stale']);

            $counts = app(ProposeClassifications::class)->forPeriod($class, $second);
            $this->assertSame(1, $counts['skipped_frozen']);
            $this->assertSame(1, $counts['updated']);

            // O confirmado, o snapshot e o momento: byte a byte.
            $this->assertSame($frozenBefore, $this->decision($find(1)));
            $this->assertSame($momentBefore, $this->momentState($moment));

            // A aberta: a proposta do valor exato, com nível.
            $this->assertSame(
                ['69.500000', '70', $level('4')],
                [(string) $find(2)->proposed_normalized_value, $this->trimmed((string) $find(2)->proposed_value), $find(2)->proposed_scale_level_id],
            );
        });
    }

    /**
     * A média de antes: a mesma, sem o arredondamento canónico (a divisão a dez casas).
     */
    private function useTruncatedAverage(): void
    {
        app()->instance(ContinuousAssessment::class, new class(app(ScaleProposalResolver::class), app(DecisionScaleReader::class)) extends ContinuousAssessment
        {
            protected function forStudent(int $enrollmentId, array $units, array $formalByPeriod, ?Scale $scale, string $roundingMode, int $roundingScale, array $decisions): array
            {
                $row = parent::forStudent($enrollmentId, $units, $formalByPeriod, $scale, $roundingMode, $roundingScale, $decisions);
                $weightedSum = '0';
                $weightTotal = '0';

                foreach ($row['units'] as $unit) {
                    if ($unit['normalized_value'] === null) {
                        continue;
                    }

                    $weight = Bc::of((string) $unit['weight_percent']);
                    $weightedSum = Bc::add($weightedSum, Bc::mul(Bc::of((string) $unit['normalized_value']), $weight));
                    $weightTotal = Bc::add($weightTotal, $weight);
                }

                if (! Bc::isZero($weightTotal)) {
                    $row['normalized_value'] = Bc::div($weightedSum, $weightTotal);
                }

                return $row;
            }
        });
        $this->forgetConsumers();
    }

    private function useCurrentAverage(): void
    {
        app()->forgetInstance(ContinuousAssessment::class);
        $this->forgetConsumers();
    }

    private function forgetConsumers(): void
    {
        foreach ([FormalProposalBasis::class, ProposeClassifications::class, ConfirmClassification::class, BuildEvaluationSheet::class, CaptureEvaluationSheet::class, ConsolidateAssessmentMoment::class, ClassResultsCalculator::class, BuildClassSynopsis::class] as $service) {
            app()->forgetInstance($service);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decision(Classification $classification): array
    {
        $snapshot = $classification->snapshot;

        return [
            'status' => $classification->status->value,
            'proposed' => [(string) $classification->proposed_normalized_value, (string) $classification->proposed_value, $classification->proposed_scale_level_id],
            'final' => [(string) $classification->final_value, $classification->final_scale_level_id],
            'lock_version' => $classification->lock_version,
            'snapshot' => [$snapshot?->id, $snapshot?->payload_hash, $snapshot?->payload, (string) $snapshot?->result_normalized_value, (string) $snapshot?->result_value, $snapshot?->result_scale_level_id],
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
            'period' => [$fresh->periodSheet?->payload_hash, $fresh->periodSheet?->payload],
            'accumulated' => [$fresh->accumulatedSheet?->payload_hash, $fresh->accumulatedSheet?->payload],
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
            $first = $year->periods()->create([
                'label' => '1.º Semestre', 'kind' => 'semester', 'sequence' => 1,
                'starts_on' => '2026-09-14', 'ends_on' => '2027-01-29', 'status' => 'open',
            ]);
            $second = $year->periods()->create([
                'label' => '2.º Semestre', 'kind' => 'semester', 'sequence' => 2,
                'starts_on' => '2027-02-01', 'ends_on' => '2027-06-30', 'status' => 'open',
            ]);
            $subject = Subject::factory()->recycle($this->organization)->create(['name' => 'Português']);
            $profile = app(ProfileBuilder::class)->create(
                ['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Perfil fictício', 'description' => 'D-3 contínua'],
                Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id,
                [['name' => 'Leitura', 'weight' => 100]],
                ['8.º'],
            );
            $version = app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $this->teacher);
            foreach ([[$first, '40'], [$second, '60']] as [$period, $weight]) {
                ProfileVersionPeriod::create([
                    'assessment_profile_version_id' => $version->id,
                    'academic_period_id' => $period->id,
                    'period_weight_percent' => $weight,
                    'contributes_to_accumulated' => true,
                ]);
            }
            $class = SchoolClass::create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '8.º D3C',
                'grade_level' => '8.º', 'status' => 'active', 'assessment_profile_version_id' => $version->id,
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);
            foreach ([1, 2] as $number) {
                app(StudentEnrollmentService::class)->enrollNew($class, ['name' => "Ficticio {$number}", 'class_number' => $number, 'enrolled_on' => '2026-09-14']);
            }

            $allocation = [['domain_id' => Domain::where('name', 'Leitura')->firstOrFail()->id, 'allocation_percent' => 100]];
            foreach ([[$first, 'Teste 1', '2026-10-15', 40, 27.0], [$second, 'Teste 2', '2027-03-15', 120, 85.0]] as [$period, $title, $date, $points, $earned]) {
                $instrument = app(InstrumentBuilder::class)->create($class, [
                    'academic_period_id' => $period->id,
                    'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                    'title' => $title, 'applied_on' => $date, 'status' => 'in_correction',
                    'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => $points,
                ], [
                    ['code' => 'Q', 'points_possible' => $points, 'domains' => $allocation],
                ]);
                $item = $instrument->items()->firstOrFail();
                app(RecordScores::class)->save($instrument, $class->enrollments()->get()->map(fn ($enrollment): array => [
                    'enrollment_id' => $enrollment->id,
                    'instrument_item_id' => $item->id,
                    'result_state' => ResultState::Assessed->value,
                    'points_earned' => $earned,
                ])->values()->all(), $this->teacher);
            }
        });
    }

    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }
}
