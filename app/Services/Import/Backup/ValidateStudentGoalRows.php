<?php

namespace App\Services\Import\Backup;

use App\Models\GoalArea;
use App\Models\GoalAutonomyLevel;
use App\Models\GoalIndicatorType;
use App\Models\GoalPerformance;
use App\Models\GoalReviewDecision;
use App\Models\GoalScaleLevel;
use App\Models\GoalStatus;
use DateTimeImmutable;
use Illuminate\Support\Str;

/**
 * Schema v36 (E13, EE10) — valida a coleção `student_goals` de um backup: a lista branca é
 * exatamente o que StudentGoalBackupRows escreve; `id`, `organization_id`, `student_id`,
 * `created_by` e qualquer id de utilizador caem mesmo que um ficheiro editado à mão os
 * traga. Ausente num backup ≤35 ⇒ nenhuma linha, nunca um erro.
 *
 * O mesmo rigor da aplicação: um valor só num indicador numérico e dentro dos limites do
 * tipo, um nível da escala só numa escala qualitativa, listas fechadas. Uma observação ou
 * uma revisão inválida cai SOZINHA (com uma frase fixa); um objetivo inválido cai com as
 * suas. Os motivos são frases fixas — nunca o texto do objetivo nem o nome do aluno.
 */
final class ValidateStudentGoalRows
{
    private const TEXT_MAX = 2000;

    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    public function validate(array $decoded, array &$rowIssues): array
    {
        $rowsIn = $decoded['student_goals'] ?? [];

        if (! is_array($rowsIn)) {
            return [];
        }

        $seen = [];
        $valid = [];

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $goal = $this->goal($row, $rowIssues);

            if ($goal === null) {
                continue;
            }

            $goalUlid = (string) $goal['ulid'];

            if (isset($seen[$goalUlid])) {
                $rowIssues[] = ['domain' => 'student_goals', 'ulid' => $goalUlid, 'reason' => (string) __('Objetivo duplicado neste ficheiro.')];

                continue;
            }

            $seen[$goalUlid] = true;
            $valid[] = $goal;
        }

        return $valid;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function goal(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $type = is_string($row['indicator_type'] ?? null) ? GoalIndicatorType::tryFrom($row['indicator_type']) : null;
        $status = is_string($row['status'] ?? null) ? GoalStatus::tryFrom($row['status']) : null;
        $area = $row['area'] ?? null;
        $startsOn = $this->date($row['starts_on'] ?? null);
        $dueOn = $this->date($row['due_on'] ?? null);
        $statusOn = $this->date($row['status_changed_on'] ?? null);
        $unit = $row['indicator_unit'] ?? null;
        $target = $row['indicator_target'] ?? null;

        $valid = $this->isUlid($ulid)
            && $this->isUlid($row['accompaniment_ulid'] ?? null)
            && $type !== null
            && $status !== null
            && ($area === null || (is_string($area) && GoalArea::tryFrom($area) !== null))
            && $this->text($row['description'] ?? null, required: true)
            && $this->text($row['initial_situation'] ?? null)
            && $this->text($row['expected_outcome'] ?? null)
            && $this->text($row['strategies'] ?? null)
            && $this->text($row['monitoring_criteria'] ?? null)
            && $startsOn !== null
            && (($row['due_on'] ?? null) === null || $dueOn !== null)
            && ($dueOn === null || $dueOn >= $startsOn)
            && (($row['status_changed_on'] ?? null) === null || $statusOn !== null)
            && ($unit === null || (is_string($unit) && mb_strlen($unit) <= 40 && $type === GoalIndicatorType::Frequency))
            && ($target === null || ($type->isNumeric() && $this->number($target, $type)))
            && (! array_key_exists('share_with_class_teachers', $row) || is_bool($row['share_with_class_teachers']))
            && (! array_key_exists('exporter_responsible', $row) || is_bool($row['exporter_responsible']));

        if (! $valid) {
            $rowIssues[] = ['domain' => 'student_goals', 'ulid' => is_string($ulid) && $this->isUlid($ulid) ? $ulid : null, 'reason' => (string) __('Objetivo individual com campos em falta ou inválidos.')];

            return null;
        }

        return [
            'ulid' => $ulid,
            'accompaniment_ulid' => $row['accompaniment_ulid'],
            'author_email' => is_string($row['author_email'] ?? null) ? $row['author_email'] : null,
            'area' => $area,
            'description' => trim((string) $row['description']),
            'initial_situation' => $this->blankToNull($row['initial_situation'] ?? null),
            'expected_outcome' => $this->blankToNull($row['expected_outcome'] ?? null),
            'starts_on' => $startsOn,
            'due_on' => $dueOn,
            'strategies' => $this->blankToNull($row['strategies'] ?? null),
            'monitoring_criteria' => $this->blankToNull($row['monitoring_criteria'] ?? null),
            'indicator_type' => $type->value,
            'indicator_unit' => $this->blankToNull($unit),
            'indicator_target' => $target === null ? null : (string) $target,
            'status' => $status->value,
            'status_changed_on' => $statusOn,
            'share_with_class_teachers' => ($row['share_with_class_teachers'] ?? false) === true,
            'exporter_responsible' => ($row['exporter_responsible'] ?? false) === true,
            'observations' => $this->observations($row['observations'] ?? [], $type, (string) $ulid, $rowIssues),
            'reviews' => $this->reviews($row['reviews'] ?? [], (string) $ulid, $rowIssues),
            // Schema v37 — the exporter's sessions where the goal was worked (absent ⇒ none).
            'worked_in_occurrence_ulids' => $this->ulidList($row['worked_in_occurrence_ulids'] ?? []),
            // Schema v50 (EE06) — the measures that serve the goal (absent ⇒ none).
            'measure_ulids' => $this->ulidList($row['measure_ulids'] ?? []),
            // Schema v40 — the goal this one continues (§10.19). Absent, malformed or itself ⇒ none:
            // an optional link never fails the row, it is just not restored.
            'continued_from_goal_ulid' => $this->isUlid($row['continued_from_goal_ulid'] ?? null) && $row['continued_from_goal_ulid'] !== $ulid
                ? $row['continued_from_goal_ulid']
                : null,
        ];
    }

    /**
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function observations(mixed $rows, GoalIndicatorType $type, string $goalUlid, array &$rowIssues): array
    {
        if (! is_array($rows)) {
            return [];
        }

        $valid = [];
        $seen = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $value = $row['value'] ?? null;
            $scale = $row['scale_level'] ?? null;
            $autonomy = $row['autonomy_level'] ?? null;
            $performance = $row['performance'] ?? null;
            $note = $row['note'] ?? null;
            $observedOn = $this->date($row['observed_on'] ?? null);
            $ulid = $row['ulid'] ?? null;

            $ok = $this->isUlid($ulid) && ! isset($seen[$ulid])
                && $observedOn !== null
                && ($value === null || ($type->isNumeric() && $this->number($value, $type)))
                && ($scale === null || ($type === GoalIndicatorType::QualitativeScale && is_string($scale) && GoalScaleLevel::tryFrom($scale) !== null))
                && ($autonomy === null || (is_string($autonomy) && GoalAutonomyLevel::tryFrom($autonomy) !== null))
                && ($performance === null || (is_string($performance) && GoalPerformance::tryFrom($performance) !== null))
                && $this->text($note)
                && (($row['occurrence_ulid'] ?? null) === null || $this->isUlid($row['occurrence_ulid']))
                // Uma observação vazia não é um facto.
                && ($value !== null || $scale !== null || $autonomy !== null || $performance !== null || $this->blankToNull($note) !== null);

            if (! $ok) {
                $rowIssues[] = ['domain' => 'student_goals', 'ulid' => $goalUlid, 'reason' => (string) __('Uma observação de um objetivo individual tinha campos inválidos e ficou de fora.')];

                continue;
            }

            $seen[$ulid] = true;
            $valid[] = [
                'ulid' => $ulid,
                'observed_on' => $observedOn,
                'value' => $value === null ? null : (string) $value,
                'scale_level' => $scale,
                'autonomy_level' => $autonomy,
                'performance' => $performance,
                'note' => $this->blankToNull($note),
                'occurrence_ulid' => $row['occurrence_ulid'] ?? null,
            ];
        }

        return $valid;
    }

    /**
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function reviews(mixed $rows, string $goalUlid, array &$rowIssues): array
    {
        if (! is_array($rows)) {
            return [];
        }

        $valid = [];
        $seen = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $ulid = $row['ulid'] ?? null;
            $reviewedOn = $this->date($row['reviewed_on'] ?? null);
            $decision = is_string($row['decision'] ?? null) ? GoalReviewDecision::tryFrom($row['decision']) : null;

            if (! $this->isUlid($ulid) || isset($seen[$ulid]) || $reviewedOn === null || $decision === null || ! $this->text($row['grounds'] ?? null)) {
                $rowIssues[] = ['domain' => 'student_goals', 'ulid' => $goalUlid, 'reason' => (string) __('Uma revisão de um objetivo individual tinha campos inválidos e ficou de fora.')];

                continue;
            }

            $seen[$ulid] = true;
            $valid[] = [
                'ulid' => $ulid,
                'reviewed_on' => $reviewedOn,
                'decision' => $decision->value,
                'grounds' => $this->blankToNull($row['grounds'] ?? null),
            ];
        }

        return $valid;
    }

    /**
     * Uma lista de ulids; o que não for um ulid cai sozinho (nunca o objetivo).
     *
     * @return list<string>
     */
    private function ulidList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_slice(array_values($values), 0, 500),
            fn (mixed $value): bool => $this->isUlid($value),
        )));
    }

    private function number(mixed $raw, GoalIndicatorType $type): bool
    {
        if (! is_numeric($raw)) {
            return false;
        }

        $bounds = $type->numericBounds();
        $number = (float) $raw;

        return $bounds !== null
            && $number >= $bounds['min'] && $number <= $bounds['max']
            && (! $bounds['integer'] || floor($number) === $number);
    }

    private function text(mixed $value, bool $required = false): bool
    {
        if ($value === null) {
            return ! $required;
        }

        return is_string($value) && mb_strlen($value) <= self::TEXT_MAX && (! $required || trim($value) !== '');
    }

    private function blankToNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value ? $value : null;
    }

    private function isUlid(mixed $value): bool
    {
        return is_string($value) && Str::isUlid($value);
    }
}
