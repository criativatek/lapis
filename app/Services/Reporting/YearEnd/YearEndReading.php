<?php

namespace App\Services\Reporting\YearEnd;

use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;

/**
 * A AVALIAÇÃO CONTÍNUA QUE O FINAL DO ANO CONGELOU, lida para um relatório.
 *
 * SÓ LÊ E COMPARA. Não há cálculo: os valores são as cadeias decimais que o
 * momento guardou (CaptureYearSynthesis), copiadas tal e qual, e a comparação
 * entre versões é de igualdade de cadeias — nunca aritmética, nunca `float`
 * (§24.4). Nada se reconstrói a partir de dados vivos: se o momento não tem
 * síntese, ou se o hash não confere, a leitura diz que não está disponível e porquê.
 *
 * AS LACUNAS FICAM À VISTA. Quem não tem leitura, unidades sem peso, unidades
 * sem resultado e decisões por confirmar vêm listadas, para que nenhuma secção
 * as converta em zeros ou as esconda.
 */
class YearEndReading
{
    /** Estados da decisão em que o professor já fixou a classificação. */
    protected const CONFIRMED = ['confirmed', 'published'];

    /**
     * @return array<string, mixed>
     */
    public function for(AssessmentMoment $moment): array
    {
        if ($moment->kind !== AssessmentMomentKind::YearFinal) {
            return ['available' => false, 'reason' => 'not_year_final'];
        }

        if (! $moment->hasSynthesis() || $moment->synthesis === null) {
            return ['available' => false, 'reason' => 'no_synthesis'];
        }

        if (! $moment->synthesisIsIntact()) {
            return ['available' => false, 'reason' => 'not_intact'];
        }

        $synthesis = $moment->synthesis;
        $students = array_values((array) ($synthesis['students'] ?? []));
        $units = array_values((array) ($synthesis['units'] ?? []));

        return [
            'available' => true,
            'reason' => null,
            'provenance' => [
                'label' => $moment->label,
                'version' => (int) $moment->version,
                'reference_date' => $moment->reference_date->toDateString(),
                'confirmed_on' => $moment->confirmed_at->toDateString(),
                'hash_prefix' => substr((string) $moment->synthesis_hash, 0, 12),
                'weights_declared' => (bool) ($synthesis['weights_declared'] ?? false),
                'units' => $units,
                'domains' => array_values((array) ($synthesis['domains'] ?? [])),
            ],
            'students' => $students,
            'original' => $this->original($moment, $students),
            'gaps' => $this->gaps($moment, $units, $students),
        ];
    }

    /**
     * A versão original (1) da cadeia, comparada com esta, quando esta é uma retificação.
     *
     * @param  list<array<string, mixed>>  $students
     * @return array<string, mixed>|null
     */
    protected function original(AssessmentMoment $moment, array $students): ?array
    {
        if ((int) $moment->version <= 1) {
            return null;
        }

        $about = [
            'version' => (int) $moment->version,
            'reason' => $moment->rectification_reason,
            'rectified_on' => $moment->confirmed_at->toDateString(),
        ];

        $root = AssessmentMoment::query()
            ->whereKey($moment->chainRootId())
            ->first();

        if (! $root instanceof AssessmentMoment || ! $root->hasSynthesis() || $root->synthesis === null) {
            return [...$about, 'available' => false, 'reason_unavailable' => 'no_synthesis', 'differences' => []];
        }

        if (! $root->synthesisIsIntact()) {
            return [...$about, 'available' => false, 'reason_unavailable' => 'not_intact', 'differences' => []];
        }

        return [
            ...$about,
            'available' => true,
            'reason_unavailable' => null,
            'original_label' => $root->label,
            'differences' => $this->differences(array_values((array) ($root->synthesis['students'] ?? [])), $students),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $before
     * @param  list<array<string, mixed>>  $after
     * @return list<array<string, mixed>>
     */
    protected function differences(array $before, array $after): array
    {
        $beforeById = [];
        foreach ($before as $student) {
            $beforeById[(int) $student['enrollment_id']] = $student;
        }

        $afterById = [];
        foreach ($after as $student) {
            $afterById[(int) $student['enrollment_id']] = $student;
        }

        $differences = [];

        foreach ($after as $student) {
            $enrollmentId = (int) $student['enrollment_id'];
            $original = $beforeById[$enrollmentId] ?? null;
            $changes = $original === null
                ? [['field' => 'presence', 'original' => 'absent', 'current' => 'present']]
                : $this->changes($original, $student);

            if ($changes !== []) {
                $differences[] = $this->identity($student) + ['changes' => $changes];
            }
        }

        foreach ($before as $student) {
            if (! isset($afterById[(int) $student['enrollment_id']])) {
                $differences[] = $this->identity($student) + ['changes' => [['field' => 'presence', 'original' => 'present', 'current' => 'absent']]];
            }
        }

        return $differences;
    }

    /**
     * @param  array<string, mixed>  $original
     * @param  array<string, mixed>  $current
     * @return list<array{field: string, original: string|null, current: string|null}>
     */
    protected function changes(array $original, array $current): array
    {
        $fields = [
            'value' => fn (array $student): ?string => $this->text($student['value'] ?? null),
            'proposal' => fn (array $student): ?string => $this->text($student['proposal'] ?? null),
            'level' => fn (array $student): ?string => $this->text($student['level']['label'] ?? null),
            'decision_status' => fn (array $student): ?string => $this->text($student['decision']['status'] ?? null),
            'decision_level' => fn (array $student): ?string => $this->text($student['decision']['level']['label'] ?? null),
            'decision_value' => fn (array $student): ?string => $this->text($student['decision']['value'] ?? null),
        ];

        $changes = [];

        foreach ($fields as $field => $read) {
            $before = $read($original);
            $after = $read($current);

            if ($before !== $after) {
                $changes[] = ['field' => $field, 'original' => $before, 'current' => $after];
            }
        }

        // Quando a proposta tem nível, a mudança diz-se pelo nível: o valor bruto da escala
        // («3» → «2») repetiria a mesma mudança numa forma que o professor não lê.
        $fieldsChanged = array_column($changes, 'field');
        if (in_array('level', $fieldsChanged, true)) {
            $changes = array_values(array_filter($changes, fn (array $change): bool => $change['field'] !== 'proposal'));
        }

        return $changes;
    }

    /**
     * @param  list<array<string, mixed>>  $units
     * @param  list<array<string, mixed>>  $students
     * @return array<string, mixed>
     */
    protected function gaps(AssessmentMoment $moment, array $units, array $students): array
    {
        $inSynthesis = [];
        foreach ($students as $student) {
            $inSynthesis[(int) $student['enrollment_id']] = true;
        }

        $statisticsAvailable = $moment->hasStatistics() && $moment->statisticsAreIntact();
        $without = [];

        if ($statisticsAvailable) {
            foreach ((array) ($moment->statistics['students'] ?? []) as $row) {
                if (is_array($row) && ! isset($inSynthesis[(int) ($row['enrollment_id'] ?? 0)])) {
                    $without[] = [
                        'enrollment_id' => (int) $row['enrollment_id'],
                        'class_number' => $row['class_number'] ?? null,
                        'name' => (string) ($row['name_snapshot'] ?? $row['name'] ?? ''),
                    ];
                }
            }
        }

        $unitGaps = [];
        $unconfirmed = [];

        foreach ($students as $student) {
            $missing = [];
            $notCounted = [];

            foreach ((array) ($student['units'] ?? []) as $part) {
                if (($part['value'] ?? null) === null) {
                    $missing[] = (string) $part['label'];
                } elseif (! ($part['counted'] ?? false)) {
                    $notCounted[] = (string) $part['label'];
                }
            }

            if ($missing !== [] || $notCounted !== []) {
                $unitGaps[] = $this->identity($student) + ['without_result' => $missing, 'not_counted' => $notCounted];
            }

            if (! in_array($student['decision']['status'] ?? null, self::CONFIRMED, true)) {
                $unconfirmed[] = $this->identity($student);
            }
        }

        return [
            'statistics_available' => $statisticsAvailable,
            'students_without_reading' => $without,
            'units_without_weight' => array_values(array_map(
                fn (array $unit): string => (string) $unit['label'],
                array_filter($units, fn (array $unit): bool => ($unit['weight_percent'] ?? null) === null),
            )),
            'students_unit_gaps' => $unitGaps,
            'decisions_unconfirmed' => $unconfirmed,
        ];
    }

    /**
     * @param  array<string, mixed>  $student
     * @return array{enrollment_id: int, class_number: mixed, name: string}
     */
    protected function identity(array $student): array
    {
        return [
            'enrollment_id' => (int) $student['enrollment_id'],
            'class_number' => $student['class_number'] ?? null,
            'name' => (string) ($student['name'] ?? ''),
        ];
    }

    protected function text(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
