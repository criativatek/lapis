<?php

namespace App\Actions\Accompaniments;

use App\Models\ExternalActivityKind;
use App\Models\Student;
use App\Models\StudentExternalActivity;
use App\Models\StudentPedagogicalProfile;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Grava o PERFIL PEDAGÓGICO de um aluno (docs/domain-model.md §10.20): interesses,
 * potencialidades e a lista de atividades externas, num só gesto. Quem chama já decidiu o
 * acesso (StudentPolicy::keepPedagogicalProfile) e validou a forma
 * (SavePedagogicalProfileRequest).
 *
 *  - BLOQUEIO OTIMISTA: a gravação traz a `lock_version` que o ecrã tinha; outra gravação
 *    entretanto recusa esta, com o texto preservado no ecrã (a regra do caderno da turma).
 *    A linha do aluno fica bloqueada durante a gravação, para que dois primeiros registos
 *    simultâneos não criem dois perfis.
 *  - AUTORIA POR PARTE: só a parte que mudou fica com quem a mudou e quando. Sem história
 *    campo a campo — o perfil é o estado de hoje, não um diário.
 *  - ATIVIDADES: as que vêm com `ulid` atualizam-se (só se mudaram); as que deixam de vir
 *    saem; as novas criam-se. Um `ulid` que não é deste perfil recusa o pedido.
 *  - Nada mudou: nada se grava, a versão não sobe e não há auditoria. Um perfil vazio nunca
 *    se cria só por abrir e guardar o formulário.
 *  - AUDITORIA SEM TEXTO: que partes mudaram e quantas atividades — nunca o que lá está.
 */
class SavePedagogicalProfile
{
    public function __construct(protected AuditLog $audit) {}

    /**
     * @param  array{interests?: string|null, strengths?: string|null, activities?: list<array<string, mixed>>|null, lock_version: int}  $data
     */
    public function save(Student $student, User $by, array $data): ?StudentPedagogicalProfile
    {
        $result = DB::transaction(function () use ($student, $by, $data): ?array {
            Student::query()->whereKey($student->getKey())->lockForUpdate()->first();

            $profile = StudentPedagogicalProfile::query()
                ->where('student_id', $student->getKey())
                ->lockForUpdate()
                ->first();

            $version = (int) $data['lock_version'];

            if (($profile === null ? 0 : $profile->lock_version) !== $version) {
                throw ValidationException::withMessages([
                    'lock_version' => (string) __('Este perfil foi alterado entretanto, noutro separador ou por outra pessoa. O seu texto continua aqui: copie-o antes de recarregar a página.'),
                ]);
            }

            $now = now();
            $isNew = $profile === null;
            $profile ??= (new StudentPedagogicalProfile)->forceFill([
                'student_id' => $student->getKey(),
                'created_by' => $by->getKey(),
                'lock_version' => 0,
            ]);

            $parts = [];

            foreach (['interests', 'strengths'] as $part) {
                $value = $this->text($data[$part] ?? null);

                if ($value !== ($isNew ? null : $profile->{$part})) {
                    $profile->forceFill([
                        $part => $value,
                        "{$part}_updated_by" => $by->getKey(),
                        "{$part}_updated_at" => $now,
                    ]);
                    $parts[] = $part;
                }
            }

            $existing = $isNew ? collect() : $profile->activities()->get()->keyBy('ulid');
            $incoming = $data['activities'] ?? [];
            $plan = $this->planActivities($existing->all(), $incoming);

            if ($plan['added'] + $plan['changed'] + $plan['removed'] > 0) {
                $profile->forceFill(['activities_updated_by' => $by->getKey(), 'activities_updated_at' => $now]);
                $parts[] = 'activities';
            }

            if ($parts === []) {
                return null;
            }

            $profile->forceFill(['lock_version' => $profile->lock_version + 1])->save();

            foreach ($plan['remove'] as $activity) {
                $activity->delete();
            }

            foreach ($plan['write'] as $position => [$activity, $fields]) {
                if ($activity === null) {
                    (new StudentExternalActivity)->forceFill($fields + [
                        'student_pedagogical_profile_id' => $profile->getKey(),
                        'position' => $position,
                        'created_by' => $by->getKey(),
                    ])->save();

                    continue;
                }

                // Só uma mudança de conteúdo conta como edição; mudar só a posição não.
                $activity->forceFill($this->differs($activity, $fields)
                    ? $fields + ['position' => $position, 'updated_by' => $by->getKey()]
                    : ['position' => $position]);

                if ($activity->isDirty()) {
                    $activity->save();
                }
            }

            return [
                'profile' => $profile,
                'properties' => [
                    'student_id' => (int) $student->getKey(),
                    'parts' => $parts,
                    'created' => $isNew,
                    'activities_added' => $plan['added'],
                    'activities_changed' => $plan['changed'],
                    'activities_removed' => $plan['removed'],
                ],
            ];
        });

        if ($result === null) {
            return null;
        }

        $this->audit->record(
            'student_profile.updated',
            $result['profile'],
            causer: $by,
            summary: __('Perfil pedagógico do aluno atualizado.'),
            properties: $result['properties'],
        );

        return $result['profile'];
    }

    /**
     * @param  array<string, StudentExternalActivity>  $existing  por ulid
     * @param  list<array<string, mixed>>  $incoming
     * @return array{write: array<int, array{0: StudentExternalActivity|null, 1: array{kind: ExternalActivityKind, label: string, weekday: int|null, starts_at: string|null, ends_at: string|null, note: string|null}}>, remove: list<StudentExternalActivity>, added: int, changed: int, removed: int}
     */
    private function planActivities(array $existing, array $incoming): array
    {
        $write = [];
        $kept = [];
        $added = 0;
        $changed = 0;

        foreach ($incoming as $position => $row) {
            $fields = $this->activityFields($row);
            $ulid = is_string($row['ulid'] ?? null) && $row['ulid'] !== '' ? (string) $row['ulid'] : null;

            if ($ulid === null) {
                $write[$position] = [null, $fields];
                $added++;

                continue;
            }

            $activity = $existing[$ulid] ?? null;

            if ($activity === null || isset($kept[$ulid])) {
                throw ValidationException::withMessages([
                    'activities' => (string) __('Uma das atividades já não existe neste perfil. Recarregue a página e tente outra vez.'),
                ]);
            }

            $kept[$ulid] = true;

            if ($this->differs($activity, $fields)) {
                $changed++;
            }

            $write[$position] = [$activity, $fields];
        }

        $remove = array_values(array_filter($existing, fn (StudentExternalActivity $activity): bool => ! isset($kept[$activity->ulid])));

        return ['write' => $write, 'remove' => $remove, 'added' => $added, 'changed' => $changed, 'removed' => count($remove)];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{kind: ExternalActivityKind, label: string, weekday: int|null, starts_at: string|null, ends_at: string|null, note: string|null}
     */
    private function activityFields(array $row): array
    {
        $weekday = $row['weekday'] ?? null;
        $startsAt = $this->text($row['starts_at'] ?? null);
        $endsAt = $this->text($row['ends_at'] ?? null);

        return [
            // Hoje só há um tipo; o pedido já recusou qualquer outro.
            'kind' => ExternalActivityKind::Extracurricular,
            'label' => (string) $this->text($row['label'] ?? null),
            'weekday' => $weekday === null || $weekday === '' ? null : (int) $weekday,
            'starts_at' => $startsAt === null ? null : substr($startsAt, 0, 5),
            'ends_at' => $endsAt === null ? null : substr($endsAt, 0, 5),
            'note' => $this->text($row['note'] ?? null),
        ];
    }

    /**
     * @param  array{kind: ExternalActivityKind, label: string, weekday: int|null, starts_at: string|null, ends_at: string|null, note: string|null}  $fields
     */
    private function differs(StudentExternalActivity $activity, array $fields): bool
    {
        // O tipo não entra: hoje só há um (ExternalActivityKind), e o pedido recusa os outros.
        return $activity->label !== $fields['label']
            || $activity->weekday !== $fields['weekday']
            || ($activity->starts_at === null ? null : substr($activity->starts_at, 0, 5)) !== $fields['starts_at']
            || ($activity->ends_at === null ? null : substr($activity->ends_at, 0, 5)) !== $fields['ends_at']
            || $activity->note !== $fields['note'];
    }

    private function text(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }
}
