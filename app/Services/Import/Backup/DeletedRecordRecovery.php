<?php

namespace App\Services\Import\Backup;

use App\Models\AssessmentProfile;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Instrument;
use App\Models\Intervention;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Whether a record the teacher deleted in the destination AFTER the export may
 * be brought back by express choice at restore time, and how to call it on
 * screen. It decides only recoverability: the plan never recovers anything
 * unless the teacher selected the row, and what is recovered is the record AS IT
 * WAS when it was deleted (a plain `restore()`), never overwritten by the file.
 *
 * The rules are the application's own for the same record:
 *
 * - logbook records, strategies and elements of assessment: the actor teaches
 *   the class (the `update` policy on the class — the gate every controller of
 *   these records passes), the class still exists and so does the student's
 *   enrolment, when the record has one;
 * - a homework marking: no CURRENT marking may exist for the same student and
 *   day (the application keeps one per student and day);
 * - an assessment profile: the actor owns the destination organization (the
 *   same rule as deleting one) and no LIVE profile has the same identity
 *   (year, subject, name — the unique index also counts the deleted ones).
 *
 * Everything is read inside the destination organization, explicitly: a record
 * of another organization is never looked at. The label is read from the record
 * in the DESTINATION (never from the file) and only when the actor may act on
 * it; otherwise it is neutral and carries no content.
 */
class DeletedRecordRecovery
{
    /**
     * @return array{recoverable: bool, label: string, blocked_reason: string|null}
     */
    public function assess(Model $record, User $actor, Organization $destination): array
    {
        return match (true) {
            $record instanceof EvidenceRecord => $this->evidence($record, $actor, $destination),
            $record instanceof Intervention => $this->intervention($record, $actor, $destination),
            $record instanceof Instrument => $this->instrument($record, $actor, $destination),
            $record instanceof AssessmentProfile => $this->profile($record, $actor, $destination),
            default => ['recoverable' => false, 'label' => $this->t('Registo'), 'blocked_reason' => $this->t('Este tipo de registo não pode ser recuperado.')],
        };
    }

    /**
     * @return array{recoverable: bool, label: string, blocked_reason: string|null}
     */
    private function evidence(EvidenceRecord $record, User $actor, Organization $destination): array
    {
        $neutral = $this->t('Registo pedagógico');
        $class = $this->classOf($record->class_id, $destination);
        $teaches = $class !== null && $this->teaches($actor, $class);
        $label = $neutral;

        if ($teaches) {
            $label = $this->evidenceLabel($record, $class, $destination);
        }

        $blocked = $this->classBlock($class, $teaches) ?? $this->enrollmentBlock($record->enrollment_id, $destination);

        if ($blocked === null && $record->kind === EvidenceKind::Homework && $record->enrollment_id !== null) {
            $hasCurrent = EvidenceRecord::query()
                ->where('organization_id', $destination->getKey())
                ->where('class_id', $record->class_id)
                ->where('kind', EvidenceKind::Homework->value)
                ->where('enrollment_id', $record->enrollment_id)
                ->whereDate('occurred_at', $record->occurred_at->toDateString())
                ->whereKeyNot($record->getKey())
                ->exists();

            if ($hasCurrent) {
                $blocked = $this->t('Já existe uma marcação atual para este aluno nesse dia.');
            }
        }

        return ['recoverable' => $blocked === null, 'label' => $label, 'blocked_reason' => $blocked];
    }

    /**
     * @return array{recoverable: bool, label: string, blocked_reason: string|null}
     */
    private function intervention(Intervention $record, User $actor, Organization $destination): array
    {
        $class = $this->classOf($record->class_id, $destination);
        $teaches = $class !== null && $this->teaches($actor, $class);
        $label = $teaches ? trim($record->title.' · '.$class->label, ' ·') : $this->t('Estratégia ou medida');
        $blocked = $this->classBlock($class, $teaches) ?? $this->enrollmentBlock($record->enrollment_id, $destination);

        return ['recoverable' => $blocked === null, 'label' => $label, 'blocked_reason' => $blocked];
    }

    /**
     * @return array{recoverable: bool, label: string, blocked_reason: string|null}
     */
    private function instrument(Instrument $record, User $actor, Organization $destination): array
    {
        $class = $this->classOf($record->class_id, $destination);
        $teaches = $class !== null && $this->teaches($actor, $class);
        $label = $teaches ? trim($record->title.' · '.$class->label, ' ·') : $this->t('Elemento de avaliação');

        return ['recoverable' => $this->classBlock($class, $teaches) === null, 'label' => $label, 'blocked_reason' => $this->classBlock($class, $teaches)];
    }

    /**
     * @return array{recoverable: bool, label: string, blocked_reason: string|null}
     */
    private function profile(AssessmentProfile $record, User $actor, Organization $destination): array
    {
        $owns = $actor->owns($destination);
        $label = $owns ? $record->name : $this->t('Perfil de avaliação');
        $blocked = null;

        if (! $owns) {
            $blocked = $this->t('Só o responsável da organização pode recuperar um perfil de avaliação.');
        } else {
            $twin = AssessmentProfile::query()
                ->where('organization_id', $destination->getKey())
                ->where('academic_year_id', $record->academic_year_id)
                ->where('subject_id', $record->subject_id)
                ->where('name', $record->name)
                ->whereKeyNot($record->getKey())
                ->exists();

            if ($twin) {
                $blocked = $this->t('Já existe um perfil de avaliação atual com o mesmo nome, ano letivo e disciplina.');
            }
        }

        return ['recoverable' => $blocked === null, 'label' => $label, 'blocked_reason' => $blocked];
    }

    private function classOf(?int $classId, Organization $destination): ?SchoolClass
    {
        if ($classId === null) {
            return null;
        }

        return SchoolClass::query()->withoutGlobalScopes()
            ->where('organization_id', $destination->getKey())->whereKey($classId)->first();
    }

    private function teaches(User $actor, SchoolClass $class): bool
    {
        // `hasWriteRole` e não `update`: a turma arquivada tem a sua própria razão em `classBlock`.
        return Gate::forUser($actor)->allows('hasWriteRole', $class);
    }

    private function classBlock(?SchoolClass $class, bool $teaches): ?string
    {
        if ($class === null) {
            return $this->t('A turma deste registo já não existe.');
        }

        if (! $teaches) {
            return $this->t('Só quem leciona a turma pode recuperar este registo.');
        }

        // A mesma regra do resto do restauro (BuildImportPlan): uma turma arquivada não recebe dados.
        // O plano é reconstruído na confirmação, por isso uma seleção forjada também cai aqui.
        return $class->isArchived() ? $this->t('Turma arquivada: reative-a antes de restaurar dados para ela.') : null;
    }

    private function enrollmentBlock(?int $enrollmentId, Organization $destination): ?string
    {
        if ($enrollmentId === null) {
            return null;
        }

        $exists = Enrollment::query()->withoutGlobalScopes()
            ->where('organization_id', $destination->getKey())->whereKey($enrollmentId)->exists();

        return $exists ? null : $this->t('A inscrição do aluno deste registo já não existe.');
    }

    private function evidenceLabel(EvidenceRecord $record, SchoolClass $class, Organization $destination): string
    {
        $parts = [$record->kind->label(), $record->occurred_at->format('d/m/Y'), $class->label];

        if ($record->enrollment_id !== null) {
            $enrollment = Enrollment::query()->withoutGlobalScopes()
                ->where('organization_id', $destination->getKey())->whereKey($record->enrollment_id)->first();
            $name = $enrollment?->student?->identity?->display_name;

            if (is_string($name) && $name !== '') {
                $parts[] = $name;
            }
        }

        return implode(' · ', $parts);
    }

    private function t(string $key): string
    {
        return (string) __($key);
    }
}
