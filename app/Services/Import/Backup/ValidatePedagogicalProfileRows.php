<?php

namespace App\Services\Import\Backup;

use App\Models\ExternalActivityKind;
use Illuminate\Support\Str;

/**
 * Schema v39 (E13, contributo 1, decisão 5) — valida a coleção `student_pedagogical_profiles`
 * de um backup: a lista branca é exatamente o que PedagogicalProfileBackupRows escreve. Ausente
 * num backup ≤38 ⇒ nenhuma linha, nunca um erro.
 *
 * Uma atividade de outro tipo que não `extracurricular` (o tipo reservado
 * `technical_intervention`, ou qualquer outro) fica de fora, com uma frase fixa: nunca se
 * restaura o que hoje não se pode registar. Os motivos nunca levam o texto nem o nome do aluno.
 */
final class ValidatePedagogicalProfileRows
{
    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    public function validate(array $decoded, array &$rowIssues): array
    {
        $rowsIn = $decoded['student_pedagogical_profiles'] ?? [];

        if (! is_array($rowsIn)) {
            return [];
        }

        $seen = [];
        $seenStudents = [];
        $seenActivities = [];
        $valid = [];

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $ulid = $row['ulid'] ?? null;

            if (! $this->isUlid($ulid)
                || ! $this->isUlid($row['student_ulid'] ?? null)
                || ! is_string($row['author_email'] ?? null)
                || ! $this->optionalText($row['interests'] ?? null, 2000)
                || ! $this->optionalText($row['strengths'] ?? null, 2000)
                || ! $this->optionalInstant($row['interests_updated_at'] ?? null)
                || ! $this->optionalInstant($row['strengths_updated_at'] ?? null)
                || ! $this->optionalInstant($row['activities_updated_at'] ?? null)
                || ! is_array($row['activities'] ?? [])
            ) {
                $rowIssues[] = ['domain' => 'student_pedagogical_profiles', 'ulid' => is_string($ulid) && Str::isUlid($ulid) ? $ulid : null, 'reason' => (string) __('Perfil pedagógico com campos em falta ou inválidos.')];

                continue;
            }

            if (isset($seen[$ulid]) || isset($seenStudents[$row['student_ulid']])) {
                $rowIssues[] = ['domain' => 'student_pedagogical_profiles', 'ulid' => $ulid, 'reason' => (string) __('Perfil pedagógico duplicado neste ficheiro.')];

                continue;
            }

            $activities = [];

            foreach (array_values($row['activities'] ?? []) as $activity) {
                $checked = is_array($activity) ? $this->activity($activity) : null;

                if ($checked === null || isset($seenActivities[$checked['ulid']])) {
                    $rowIssues[] = ['domain' => 'student_pedagogical_profiles', 'ulid' => $ulid, 'reason' => (string) __('Uma atividade de um perfil pedagógico tinha campos inválidos, ou um tipo que não se regista, e ficou de fora.')];

                    continue;
                }

                $seenActivities[$checked['ulid']] = true;
                $activities[] = $checked;
            }

            $interests = $this->text($row['interests'] ?? null);
            $strengths = $this->text($row['strengths'] ?? null);

            if ($interests === null && $strengths === null && $activities === []) {
                continue;
            }

            $seen[$ulid] = true;
            $seenStudents[$row['student_ulid']] = true;
            $valid[] = [
                'ulid' => $ulid,
                'student_ulid' => $row['student_ulid'],
                'author_email' => $row['author_email'],
                'interests' => $interests,
                'interests_updated_at' => $interests === null ? null : ($row['interests_updated_at'] ?? null),
                'strengths' => $strengths,
                'strengths_updated_at' => $strengths === null ? null : ($row['strengths_updated_at'] ?? null),
                'activities_updated_at' => $activities === [] ? null : ($row['activities_updated_at'] ?? null),
                'activities' => $activities,
            ];
        }

        return $valid;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{ulid: string, kind: string, label: string, weekday: int|null, starts_at: string|null, ends_at: string|null, note: string|null}|null
     */
    private function activity(array $row): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $label = $this->text($row['label'] ?? null);
        $weekday = $row['weekday'] ?? null;
        $startsAt = $row['starts_at'] ?? null;
        $endsAt = $row['ends_at'] ?? null;

        if (! $this->isUlid($ulid)
            || ExternalActivityKind::tryFrom((string) ($row['kind'] ?? '')) === null
            || $label === null || mb_strlen($label) > 120
            || ! $this->optionalText($row['note'] ?? null, 300)
            || ($weekday !== null && (! is_int($weekday) || $weekday < 1 || $weekday > 7))
            || ($startsAt !== null && ! $this->isTime($startsAt))
            || ($endsAt !== null && ! $this->isTime($endsAt))
            || (($startsAt === null) !== ($endsAt === null))
            || ($startsAt !== null && ($weekday === null || $endsAt <= $startsAt))
        ) {
            return null;
        }

        return [
            'ulid' => $ulid,
            'kind' => (string) $row['kind'],
            'label' => $label,
            'weekday' => $weekday,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'note' => $this->text($row['note'] ?? null),
        ];
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private function optionalText(mixed $value, int $max): bool
    {
        return $value === null || (is_string($value) && mb_strlen($value) <= $max);
    }

    private function optionalInstant(mixed $value): bool
    {
        return $value === null || (is_string($value) && strtotime($value) !== false);
    }

    /** @phpstan-assert-if-true string $value */
    private function isTime(mixed $value): bool
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
    }

    /** @phpstan-assert-if-true string $value */
    private function isUlid(mixed $value): bool
    {
        return is_string($value) && Str::isUlid($value);
    }
}
