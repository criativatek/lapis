<?php

namespace App\Support\Demo;

use App\Domain\Assessment\CalculationEngine;
use App\Domain\Assessment\CalculationRule;
use App\Domain\Assessment\ScaleBand;
use App\Models\AcademicPeriod;
use App\Models\AssessmentProfileVersion;
use App\Models\ClassificationScope;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\ItemDomainAllocation;
use App\Models\ProfileVersionDomain;
use App\Models\Scale;
use App\Models\ScaleLevel;
use App\Models\SchoolClass;
use App\Models\SubjectParticipation;
use App\Services\Assessment\ClassCohort;
use App\Services\Assessment\ClassResultsCalculator;
use Illuminate\Support\Collection;

/**
 * A MOLDURA DO CÁLCULO da turma de demonstração, congelada no snapshot.
 *
 * O recálculo livre (`DemoCalculator`) não pode consultar a base de dados — não
 * há turma nenhuma lá — e também não pode ADIVINHAR o que a base de dados teria
 * dito: a regra do perfil já normalizada, as bandas da escala, que elementos
 * contam, por que ordem vêm os alunos e os itens, com que identificadores.
 * Tudo isso é lido UMA VEZ, no gerador, pelos mesmos métodos que a pauta real
 * usa (`calculationConfiguration()`, `instrumentsInScope()`,
 * `ClassCohort::enrollmentsFor()`), e escrito aqui como dados simples.
 *
 * Os FACTOS que o professor pode alterar — células e ponderações — não estão
 * aqui: vêm sempre do cenário, com as alterações aplicadas.
 */
final class DemoCalculationFrame
{
    /**
     * No gerador, sobre a base em memória acabada de semear.
     *
     * @param  array<int|string, int|string>  $keyByEnrollment  id da inscrição => chave do aluno no cenário
     * @param  array<string, Instrument>  $instruments  chave do elemento => instrumento
     * @param  array<string, int>  $domainIds  chave do domínio => id
     * @return array<string, mixed>
     */
    public static function capture(SchoolClass $class, AcademicPeriod $period, AssessmentProfileVersion $version, array $keyByEnrollment, array $instruments, array $domainIds): array
    {
        $reader = new class(app(CalculationEngine::class)) extends ClassResultsCalculator
        {
            /**
             * @return array{0: CalculationRule, 1: array<int, string>, 2: list<ScaleBand>}
             */
            public function configurationOf(AssessmentProfileVersion $version): array
            {
                return $this->calculationConfiguration($version);
            }
        };

        [$rule, $domainWeights, $scaleBands] = $reader->configurationOf($version);
        $instrumentKeys = array_flip(array_map(fn (Instrument $instrument): int => (int) $instrument->getKey(), $instruments));
        $domainKeys = array_flip($domainIds);

        $counted = $reader->instrumentsInScope($class, $period, ClassificationScope::Period);
        $enrollments = ClassCohort::enrollmentsFor($class)->values();
        $windows = ClassCohort::windowsFor($enrollments->map(fn (Enrollment $enrollment): int => (int) $enrollment->getKey()));

        /** @var Scale $scale */
        $scale = $version->scale()->with('levels')->firstOrFail();

        $profileDomains = ProfileVersionDomain::query()
            ->where('assessment_profile_version_id', $version->getKey())
            ->with('domain')
            ->orderBy('sequence')
            ->get();

        return [
            'rule' => [
                'absence_mode' => $rule->absenceMode,
                'rounding_mode' => $rule->roundingMode,
                'rounding_scale' => $rule->roundingScale,
                'rounding_stage' => $rule->roundingStage,
            ],
            // Os valores crus que a pauta (`BuildEvaluationSheet`) passa ao resolvedor.
            'sheet_rounding' => [
                'mode' => $version->rounding_mode ?? 'half_up',
                'scale' => $version->rounding_scale ?? 0,
            ],
            // A ORDEM em que o perfil entrega os pesos ao motor (as chaves).
            'weight_order' => array_map(fn (int|string $domainId): string => (string) $domainKeys[(int) $domainId], array_keys($domainWeights)),
            'scale_bands' => array_map(fn (ScaleBand $band): array => [
                'id' => (int) $band->id,
                'band_min' => $band->bandMin,
                'band_max' => $band->bandMax,
            ], $scaleBands),
            'scale' => [
                'id' => (int) $scale->getKey(),
                'name' => (string) $scale->name,
                'kind' => (string) $scale->kind,
                'min_value' => $scale->min_value,
                'max_value' => $scale->max_value,
                'levels' => $scale->levels->map(fn (ScaleLevel $level): array => [
                    'id' => (int) $level->getKey(),
                    'code' => $level->code,
                    'label' => $level->label,
                    'sequence' => (int) $level->sequence,
                    'numeric_value' => $level->numeric_value,
                    'band_min_normalized' => $level->band_min_normalized,
                    'band_max_normalized' => $level->band_max_normalized,
                    'is_negative' => (bool) $level->is_negative,
                ])->values()->all(),
            ],
            'profile_domains' => $profileDomains->map(fn (ProfileVersionDomain $profileDomain): array => [
                'key' => (string) $domainKeys[(int) $profileDomain->domain_id],
                'domain_id' => (int) $profileDomain->domain_id,
                'name' => (string) $profileDomain->domain?->name,
                'sequence' => (int) $profileDomain->sequence,
            ])->values()->all(),
            'instruments' => $counted->map(fn (Instrument $instrument): array => [
                'key' => (string) $instrumentKeys[(int) $instrument->getKey()],
                'id' => (int) $instrument->getKey(),
                'title' => (string) $instrument->title,
                'applied_on' => $instrument->applied_on->toDateString(),
                'items' => $instrument->items->map(fn (InstrumentItem $item): array => [
                    'id' => (int) $item->getKey(),
                    'code' => (string) $item->code,
                    'points_possible' => (string) $item->points_possible,
                    'is_bonus' => (bool) $item->is_bonus,
                    'allocations' => $item->domainAllocations->map(fn (ItemDomainAllocation $allocation): array => [
                        'domain_id' => (int) $allocation->domain_id,
                        'allocation_percent' => (string) $allocation->allocation_percent,
                    ])->values()->all(),
                ])->values()->all(),
            ])->values()->all(),
            'enrollments' => $enrollments->map(fn (Enrollment $enrollment): array => [
                'id' => (int) $enrollment->getKey(),
                'key' => (string) $keyByEnrollment[(string) $enrollment->getKey()],
                'class_number' => $enrollment->class_number,
                'name' => (string) (optional($enrollment->student->identity)->display_name ?? '(sem identidade)'),
                'enrolled_on' => $enrollment->enrolled_on->toDateString(),
                'left_on' => $enrollment->left_on?->toDateString(),
                // A completude do elemento pergunta se a inscrição ainda aceita classificações.
                'status' => $enrollment->status->value,
                'late_assessment_authorized_at' => $enrollment->late_assessment_authorized_at?->toIso8601String(),
                'windows' => self::plainWindows($windows->get((int) $enrollment->getKey())),
            ])->values()->all(),
        ];
    }

    /**
     * @param  Collection<int, SubjectParticipation>|null  $windows
     * @return list<array{from: string, until: string|null}>
     */
    private static function plainWindows(?Collection $windows): array
    {
        $plain = [];

        foreach ($windows ?? [] as $window) {
            $plain[] = [
                'from' => $window->effective_from->toDateString(),
                'until' => $window->effective_until?->toDateString(),
            ];
        }

        return $plain;
    }
}
