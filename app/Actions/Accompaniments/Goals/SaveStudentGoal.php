<?php

namespace App\Actions\Accompaniments\Goals;

use App\Models\Accompaniment;
use App\Models\GoalIndicatorType;
use App\Models\GoalStatus;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cria e edita um objetivo individual (E13). Quem chama já autorizou
 * (StudentGoalPolicy::create / write) e já validou (StudentGoalRules).
 *
 * A ÂNCORA é o acompanhamento VIGENTE de quem cria; a autoria fica para sempre. Os
 * responsáveis são só profissionais que acompanham HOJE o aluno (ou que já eram
 * responsáveis do objetivo) — nunca nomes em texto livre; por omissão, quem cria.
 *
 * A AUDITORIA não leva texto: só que campos mudaram e contagens.
 */
class SaveStudentGoal
{
    public function __construct(protected AuditLog $audit) {}

    /**
     * @param  array<string, mixed>  $data  validado por StudentGoalRules::goal
     */
    public function create(Student $student, Accompaniment $anchor, User $by, array $data): StudentGoal
    {
        return DB::transaction(function () use ($student, $anchor, $by, $data): StudentGoal {
            $goal = new StudentGoal;
            $goal->fill($this->attributes($data));
            $goal->forceFill([
                'student_id' => $student->getKey(),
                'accompaniment_id' => $anchor->getKey(),
                'created_by' => $by->getKey(),
                'starts_on' => $data['starts_on'] ?? $anchor::tenantToday()->toDateString(),
                'status' => GoalStatus::InProgress,
            ]);
            $goal->save();

            $responsibles = array_key_exists('responsibles', $data) && is_array($data['responsibles'])
                ? $this->allowedResponsibles($goal, $data['responsibles'])
                : [(int) $by->getKey()];
            $goal->responsibles()->sync($responsibles);

            $this->audit->record(
                'student_goal.created',
                $goal,
                causer: $by,
                summary: __('Objetivo individual criado.'),
                properties: [
                    'indicator_type' => $goal->indicator_type->value,
                    'shared' => $goal->share_with_class_teachers,
                    'responsibles' => count($responsibles),
                ],
            );

            return $goal;
        });
    }

    /**
     * @param  array<string, mixed>  $data  validado por StudentGoalRules::goal
     */
    public function update(StudentGoal $goal, User $by, array $data): StudentGoal
    {
        return DB::transaction(function () use ($goal, $by, $data): StudentGoal {
            $goal->fill($this->attributes($data));

            if (isset($data['starts_on']) && $data['starts_on'] !== '') {
                $goal->starts_on = $data['starts_on'];
            }

            $changed = array_values(array_diff(array_keys($goal->getDirty()), ['updated_at']));
            $responsiblesChanged = false;

            if (array_key_exists('responsibles', $data) && is_array($data['responsibles'])) {
                $result = $goal->responsibles()->sync($this->allowedResponsibles($goal, $data['responsibles']));
                $responsiblesChanged = $result['attached'] !== [] || $result['detached'] !== [];
            }

            if ($changed === [] && ! $responsiblesChanged) {
                return $goal;
            }

            $goal->forceFill(['updated_by' => $by->getKey()])->save();

            $this->audit->record(
                'student_goal.updated',
                $goal,
                causer: $by,
                summary: __('Objetivo individual atualizado.'),
                properties: ['fields' => [...$changed, ...($responsiblesChanged ? ['responsibles'] : [])]],
            );

            return $goal;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $type = GoalIndicatorType::tryFrom((string) ($data['indicator_type'] ?? '')) ?? GoalIndicatorType::Narrative;

        return [
            'description' => trim((string) $data['description']),
            'area' => $data['area'] ?? null,
            'initial_situation' => $this->nullIfBlank($data['initial_situation'] ?? null),
            'expected_outcome' => $this->nullIfBlank($data['expected_outcome'] ?? null),
            'due_on' => $this->nullIfBlank($data['due_on'] ?? null),
            'strategies' => $this->nullIfBlank($data['strategies'] ?? null),
            'monitoring_criteria' => $this->nullIfBlank($data['monitoring_criteria'] ?? null),
            'indicator_type' => $type,
            'indicator_unit' => $type === GoalIndicatorType::Frequency ? $this->nullIfBlank($data['indicator_unit'] ?? null) : null,
            'indicator_target' => $type->isNumeric() ? $this->nullIfBlank(isset($data['indicator_target']) ? (string) $data['indicator_target'] : null) : null,
            'share_with_class_teachers' => (bool) ($data['share_with_class_teachers'] ?? false),
        ];
    }

    /**
     * Só profissionais que acompanham HOJE o aluno, ou que já eram responsáveis deste
     * objetivo. Qualquer outro id é recusado — nunca guardado em silêncio.
     *
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    private function allowedResponsibles(StudentGoal $goal, array $ids): array
    {
        $ids = array_values(array_unique(array_map(fn ($id): int => (int) $id, $ids)));

        $allowed = Accompaniment::query()
            ->current()
            ->where('student_id', $goal->student_id)
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->merge($goal->exists ? $goal->responsibles()->pluck('users.id')->map(fn ($id): int => (int) $id) : [])
            ->unique()
            ->all();

        if (array_diff($ids, $allowed) !== []) {
            throw ValidationException::withMessages([
                'responsibles' => (string) __('Só pode indicar profissionais que acompanham hoje este aluno.'),
            ]);
        }

        return $ids;
    }

    private function nullIfBlank(mixed $value): ?string
    {
        $value = $value === null ? '' : trim((string) $value);

        return $value === '' ? null : $value;
    }
}
