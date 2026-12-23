<?php

namespace App\Services\Reporting\YearEnd;

use App\Models\AcademicPeriodKind;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;

/**
 * A AVALIAÇÃO CONTÍNUA QUE O FINAL DO ANO CONGELOU, lida para um relatório.
 *
 * SÓ LÊ E COMPARA. Não há cálculo: os valores são as cadeias decimais que o
 * momento guardou (CaptureYearSynthesis), copiadas tal e qual, e a comparação
 * entre versões é de igualdade de cadeias — nunca aritmética, nunca `float`
 * (§24.4). Nada se reconstrói a partir de dados vivos: se o momento não tem
 * síntese, ou se o hash não confere, a leitura diz que não está disponível e porquê.
 *
 * O MOTIVO DA RETIFICAÇÃO NÃO SAI DAQUI. É texto livre do professor, para o histórico interno: pode
 * citar outros alunos, e um relatório individual ou de turma não é o sítio dele. Daqui só saem a
 * versão e a data (rastreabilidade) e o que mudou, aluno a aluno.
 *
 * ALTERAÇÕES POSTERIORES SEM RETIFICAÇÃO DO FECHO (`later_changes`): uma leitura VIVA, só
 * informativa, das classificações do último período alteradas depois do encerramento sem que o
 * registo do encerramento tenha sido retificado. Nunca substitui nem recalcula o que o fecho guardou.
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
        $gaps = $this->gaps($moment, $units, $students);

        return [
            'available' => true,
            'reason' => null,
            'provenance' => [
                'label' => $moment->label,
                'version' => (int) $moment->version,
                'reference_date' => $moment->reference_date->toDateString(),
                'confirmed_on' => $moment->confirmed_at->toDateString(),
                'period_label' => $this->periodLabel($moment),
                'period_noun' => $this->periodNoun($moment),
                'scale_kind' => $this->scaleKind($moment),
                'hash_prefix' => substr((string) $moment->synthesis_hash, 0, 12),
                'weights_declared' => (bool) ($synthesis['weights_declared'] ?? false),
                'units' => $units,
                'domains' => array_values((array) ($synthesis['domains'] ?? [])),
            ],
            'students' => $students,
            'original' => $this->original($moment, $students),
            'gaps' => $gaps,
            'later_changes' => $this->laterChanges($moment, $students),
            'indicators' => YearEndIndicators::for(
                $students,
                array_values((array) ($synthesis['domains'] ?? [])),
                ($gaps['statistics_available'] ?? false) ? count((array) $gaps['students_without_reading']) : null,
            ),
        ];
    }

    protected function periodLabel(AssessmentMoment $moment): ?string
    {
        $snapshot = data_get($moment->statistics, 'period.label_snapshot');

        if (is_string($snapshot) && $snapshot !== '') {
            return $snapshot;
        }

        $label = $moment->academicPeriod?->label;

        return $label === null ? null : (string) $label;
    }

    /**
     * Como se chama, neste ano, cada unidade temporal — pelo tipo do período que está configurado
     * (semestre, período, trimestre), e «unidade» só quando o tipo é outro ou não se conhece.
     *
     * @return array{singular: string, plural: string, article: string}
     */
    protected function periodNoun(AssessmentMoment $moment): array
    {
        return match ($moment->academicPeriod?->kind) {
            AcademicPeriodKind::Semester => ['singular' => 'semestre', 'plural' => 'semestres', 'article' => 'Os'],
            AcademicPeriodKind::Term => ['singular' => 'período', 'plural' => 'períodos', 'article' => 'Os'],
            AcademicPeriodKind::Trimester => ['singular' => 'trimestre', 'plural' => 'trimestres', 'article' => 'Os'],
            default => ['singular' => 'unidade', 'plural' => 'unidades', 'article' => 'As'],
        };
    }

    /** `level`, `numeric` ou `percentage`: o que a escala do perfil diz, sem inferir nada; null se não se conhece. */
    protected function scaleKind(AssessmentMoment $moment): ?string
    {
        $kind = $moment->profileVersion?->scale?->kind;

        return is_string($kind) && $kind !== '' ? $kind : null;
    }

    /**
     * As classificações do período alteradas DEPOIS do encerramento, sem retificação do fecho.
     *
     * Só informa: lê-se a classificação em vigor (nunca uma substituída), por inscrição, e diz-se
     * quando e como mudou. Nada se recalcula. Uma retificação da classificação conta como tal;
     * uma confirmação posterior (sem retificação) conta como confirmação.
     *
     * @param  list<array<string, mixed>>  $students
     * @return list<array<string, mixed>>
     */
    protected function laterChanges(AssessmentMoment $moment, array $students): array
    {
        if ($moment->academic_period_id === null || $students === []) {
            return [];
        }

        $identities = [];
        $closing = [];
        foreach ($students as $student) {
            $identities[(int) $student['enrollment_id']] = $this->identity($student);
            $closing[(int) $student['enrollment_id']] = $student;
        }

        $closedAt = $moment->confirmed_at;

        $rows = Classification::query()
            ->where('scope', ClassificationScope::Period)
            ->where('academic_period_id', $moment->academic_period_id)
            ->whereIn('enrollment_id', array_keys($identities))
            ->where('status', '!=', ClassificationStatus::Superseded)
            ->where(function ($query) use ($closedAt): void {
                $query->where('rectified_at', '>', $closedAt)->orWhere('confirmed_at', '>', $closedAt);
            })
            ->with('finalScaleLevel')
            ->get();

        $changes = [];

        foreach ($rows as $row) {
            $rectified = $row->rectified_at !== null && $row->rectified_at->greaterThan($closedAt);
            $when = $rectified ? $row->rectified_at : $row->confirmed_at;
            $current = [
                'status' => $row->status->value,
                'level' => $row->finalScaleLevel === null ? null : ['code' => $row->finalScaleLevel->code, 'label' => $row->finalScaleLevel->label],
                'value' => $row->final_value === null ? null : (string) $row->final_value,
            ];
            $atClosing = $closing[(int) $row->enrollment_id];
            $nature = $this->laterNature($atClosing, $current, $rectified);

            // Confirmar de novo o mesmo valor que o encerramento já guardava não altera nada.
            if ($nature === null) {
                continue;
            }

            $changes[] = $identities[(int) $row->enrollment_id] + [
                'kind' => $rectified ? 'rectified_after_closing' : 'confirmed_after_closing',
                'nature' => $nature,
                'date' => $when->toDateString(),
                // O que o encerramento guardou deste aluno, para dizer «de quê para quê».
                'at_closing' => [
                    'decision' => $atClosing['decision'] ?? null,
                    'proposal' => $atClosing['proposal'] ?? null,
                    'level' => $atClosing['level'] ?? null,
                ],
                'current' => $current,
            ];
        }

        usort($changes, fn (array $a, array $b): int => [(int) ($a['class_number'] ?? PHP_INT_MAX), $a['enrollment_id']] <=> [(int) ($b['class_number'] ?? PHP_INT_MAX), $b['enrollment_id']]);

        return $changes;
    }

    /**
     * A NATUREZA DE UMA ALTERAÇÃO POSTERIOR, comparada com o que o encerramento guardou deste aluno:
     *
     *  - `rectified`: a classificação foi retificada;
     *  - `confirmed`: estava por confirmar no encerramento e foi confirmada com o valor da proposta
     *    (ou sem proposta com que comparar) — confirmar não é alterar;
     *  - `confirmed_changed`: estava por confirmar e foi confirmada com valor DIFERENTE da proposta;
     *  - `changed`: já estava decidida no encerramento e foi decidida de novo com outro valor.
     *
     * null: já estava decidida e ficou com o mesmo valor — nada mudou.
     *
     * @param  array<string, mixed>  $atClosing
     * @param  array<string, mixed>  $current
     */
    protected function laterNature(array $atClosing, array $current, bool $rectified): ?string
    {
        $decision = $atClosing['decision'] ?? null;
        $decided = is_array($decision) && in_array($decision['status'] ?? null, self::CONFIRMED, true);

        if ($rectified) {
            return 'rectified';
        }

        if ($decided) {
            return $this->sameClassification($decision['level'] ?? null, $decision['value'] ?? null, $current) ? null : 'changed';
        }

        // Sem proposta guardada não há valor com que comparar: confirmada, sem alteração identificável.
        if (($atClosing['proposal'] ?? null) === null && ($atClosing['level'] ?? null) === null) {
            return 'confirmed';
        }

        return $this->sameClassification($atClosing['level'] ?? null, $atClosing['proposal'] ?? null, $current) ? 'confirmed' : 'confirmed_changed';
    }

    /**
     * O mesmo nível (pelo código) ou, sem níveis, o mesmo valor decimal. Só compara; nunca calcula.
     *
     * @param  array<string, mixed>|null  $level
     * @param  array<string, mixed>  $current
     */
    protected function sameClassification(?array $level, mixed $value, array $current): bool
    {
        if ($level !== null && isset($current['level']['code'])) {
            return (string) $level['code'] === (string) $current['level']['code'];
        }

        $currentValue = $current['value'] ?? null;

        if ($value === null || $currentValue === null) {
            return $value === $currentValue;
        }

        return is_numeric((string) $value) && is_numeric((string) $currentValue)
            ? bccomp((string) $value, (string) $currentValue, 6) === 0
            : (string) $value === (string) $currentValue;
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

        // Sem o motivo (texto livre do histórico interno): ver a nota da classe.
        $about = [
            'version' => (int) $moment->version,
            'rectified_on' => $moment->confirmed_at->toDateString(),
        ];

        $root = AssessmentMoment::query()
            ->whereKey($moment->chainRootId())
            ->first();

        if (! $root instanceof AssessmentMoment || ! $root->hasSynthesis() || $root->synthesis === null) {
            return [...$about, 'available' => false, 'reason_unavailable' => 'no_synthesis', 'differences' => [], 'affected_count' => 0];
        }

        if (! $root->synthesisIsIntact()) {
            return [...$about, 'available' => false, 'reason_unavailable' => 'not_intact', 'differences' => [], 'affected_count' => 0];
        }

        $differences = $this->differences(array_values((array) ($root->synthesis['students'] ?? [])), $students);

        return [
            ...$about,
            'available' => true,
            'reason_unavailable' => null,
            'original_label' => $root->label,
            'differences' => $differences,
            'affected_count' => count($differences),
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
