<?php

namespace App\Services\Import\Backup;

use App\Models\CollaborationRequestEventType;
use App\Models\CollaborationRequestKind;
use App\Models\CollaborationRequestStatus;
use DateTimeImmutable;
use Illuminate\Support\Str;

/**
 * Schema v42 (E14) — valida a coleção `collaboration_requests` de um backup: a lista branca é
 * exatamente o que CollaborationRequestBackupRows escreve. Ausente num backup ≤41 ⇒ nenhuma
 * linha, nunca um erro.
 *
 * Só pedidos EXTERNOS viajam: os estados possíveis são os de um pedido externo (preparado,
 * enviado, respondido, concluído, retirado). O contexto é exatamente um — o acompanhamento,
 * ou a turma com o aluno. Os motivos nunca levam o texto nem o nome do aluno.
 *
 * Schema v44 — os eventos podem ser `due_changed` (quem pede alterou ou retirou o prazo). A
 * lista fechada é a do enum; um tipo que esta versão não conhece (de um ficheiro posterior,
 * que de resto é recusado antes) deixa o evento de fora, nunca o grava.
 *
 * Schema v46 (E14-3, E14-5) — o momento (`moment_on` e, opcionalmente, `moment_starts_at` e
 * `moment_ends_at`, as duas horas juntas e o fim depois do início), a data da concretização
 * (`completed_on`) e eventos `moment_changed`. Ausentes num backup ≤45 ⇒ nulos, nunca um erro.
 */
final class ValidateCollaborationRequestRows
{
    private const EXTERNAL_STATUSES = ['prepared', 'sent', 'answered', 'completed', 'withdrawn'];

    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    public function validate(array $decoded, array &$rowIssues): array
    {
        $rowsIn = $decoded['collaboration_requests'] ?? [];

        if (! is_array($rowsIn)) {
            return [];
        }

        $seen = [];
        $valid = [];

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $ulid = $row['ulid'] ?? null;
            $byAccompaniment = $this->isUlid($row['accompaniment_ulid'] ?? null);
            $byClass = $this->isUlid($row['class_ulid'] ?? null);

            if (! $this->isUlid($ulid)
                || ! is_string($row['author_email'] ?? null)
                || $byAccompaniment === $byClass
                || ! $this->isUlid($row['student_ulid'] ?? null)
                || CollaborationRequestKind::tryFrom((string) ($row['kind'] ?? '')) === null
                || ! $this->kindOther($row)
                || ! in_array($row['status'] ?? null, self::EXTERNAL_STATUSES, true)
                || ! $this->optionalText($row['external_recipient'] ?? null, 200)
                || ! $this->optionalText($row['purpose'] ?? null, 2000)
                || ! $this->optionalText($row['observations'] ?? null, 2000)
                || ! $this->optionalText($row['strategies_tried'] ?? null, 2000)
                || (($row['due_on'] ?? null) !== null && $this->date($row['due_on']) === null)
                || ! $this->moment($row)
                || (($row['completed_on'] ?? null) !== null && $this->date($row['completed_on']) === null)
                || ! is_array($row['events'] ?? [])
            ) {
                $rowIssues[] = ['domain' => 'collaboration_requests', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => (string) __('Campos obrigatórios em falta ou inválidos.')];

                continue;
            }

            if (isset($seen[$ulid])) {
                $rowIssues[] = ['domain' => 'collaboration_requests', 'ulid' => $ulid, 'reason' => (string) __('Pedido duplicado neste ficheiro.')];

                continue;
            }

            $events = [];

            foreach ((array) ($row['events'] ?? []) as $event) {
                if (! is_array($event)
                    || CollaborationRequestEventType::tryFrom((string) ($event['type'] ?? '')) === null
                    // Só os pedidos diretos entre contas pessoais têm este tipo; um pedido interno nunca o tem.
                    || $event['type'] === CollaborationRequestEventType::StudentChanged->value
                    || ! $this->status($event['from_status'] ?? null)
                    || ! $this->status($event['to_status'] ?? null)
                    || ! $this->optionalText($event['note'] ?? null, 2000)
                    || ! is_string($event['occurred_at'] ?? null) || strtotime($event['occurred_at']) === false
                ) {
                    continue;
                }

                $events[] = [
                    'type' => $event['type'],
                    'from_status' => $event['from_status'] ?? null,
                    'to_status' => $event['to_status'] ?? null,
                    'note' => $this->clean($event['note'] ?? null),
                    'occurred_at' => $event['occurred_at'],
                ];
            }

            $seen[$ulid] = true;
            $valid[] = [
                'ulid' => $ulid,
                'author_email' => $row['author_email'],
                'accompaniment_ulid' => $byAccompaniment ? $row['accompaniment_ulid'] : null,
                'class_ulid' => $byClass ? $row['class_ulid'] : null,
                'student_ulid' => $row['student_ulid'],
                'kind' => $row['kind'],
                'kind_other' => $row['kind'] === CollaborationRequestKind::Other->value ? $this->clean($row['kind_other'] ?? null) : null,
                'external_recipient' => $this->clean($row['external_recipient'] ?? null),
                'purpose' => $this->clean($row['purpose'] ?? null),
                'observations' => $this->clean($row['observations'] ?? null),
                'strategies_tried' => $this->clean($row['strategies_tried'] ?? null),
                'due_on' => $row['due_on'] ?? null,
                'moment_on' => $row['moment_on'] ?? null,
                'moment_starts_at' => $row['moment_starts_at'] ?? null,
                'moment_ends_at' => $row['moment_ends_at'] ?? null,
                'completed_on' => $row['completed_on'] ?? null,
                'status' => $row['status'],
                'status_changed_at' => is_string($row['status_changed_at'] ?? null) && strtotime($row['status_changed_at']) !== false ? $row['status_changed_at'] : null,
                'created_at' => is_string($row['created_at'] ?? null) && strtotime($row['created_at']) !== false ? $row['created_at'] : null,
                'events' => $events,
            ];
        }

        return $valid;
    }

    /**
     * O momento é válido: ausente, só o dia, ou o dia com as duas horas («HH:MM») e o fim
     * depois do início.
     *
     * @param  array<mixed>  $row
     */
    private function moment(array $row): bool
    {
        $on = $row['moment_on'] ?? null;
        $starts = $row['moment_starts_at'] ?? null;
        $ends = $row['moment_ends_at'] ?? null;

        if ($on === null) {
            return $starts === null && $ends === null;
        }

        if ($this->date($on) === null) {
            return false;
        }

        if ($starts === null && $ends === null) {
            return true;
        }

        return $this->time($starts) && $this->time($ends) && $ends > $starts;
    }

    /** @phpstan-assert-if-true string $value */
    private function time(mixed $value): bool
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
    }

    private function status(mixed $value): bool
    {
        return $value === null || (is_string($value) && CollaborationRequestStatus::tryFrom($value) !== null);
    }

    /**
     * v54: a especificação de «Outros» (até 120 caracteres) é obrigatória nesse tipo. Num backup
     * anterior à v54 não existe: um «Outros» é impossível aí (o tipo é novo), e qualquer outro
     * tipo não a traz. Aceita-se sempre, em qualquer tipo, o que couber no limite (é ignorado).
     *
     * @param  array<string, mixed>  $row
     */
    private function kindOther(array $row): bool
    {
        $other = $row['kind_other'] ?? null;

        if (! $this->optionalText($other, 120)) {
            return false;
        }

        return $row['kind'] !== CollaborationRequestKind::Other->value || $this->clean($other) !== null;
    }

    private function optionalText(mixed $value, int $max): bool
    {
        return $value === null || (is_string($value) && mb_strlen($value) <= $max);
    }

    private function clean(mixed $value): ?string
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

    /** @phpstan-assert-if-true string $value */
    private function isUlid(mixed $value): bool
    {
        return is_string($value) && Str::isUlid($value);
    }
}
