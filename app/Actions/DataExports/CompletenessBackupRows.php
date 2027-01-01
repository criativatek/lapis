<?php

namespace App\Actions\DataExports;

use App\Models\AcademicCalendarException;
use App\Models\AcademicYear;
use App\Models\AssessmentProfileVersion;
use App\Models\CalendarEvent;
use App\Models\ClassCharacterisation;
use App\Models\DomainAppreciationDecision;
use App\Models\Enrollment;
use App\Models\EnrollmentCharacterisation;
use App\Models\EnrollmentCharacterisationSourceMeasure;
use App\Models\ExternalSubjectResult;
use App\Models\LessonSequence;
use App\Models\LessonSequenceItem;
use App\Models\ScaleLevel;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentDistinction;
use App\Models\SubjectParticipation;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Schema v62 — o que a cópia deixava de fora sem motivo escrito (inventário de 31/12/2026):
 *
 *  - a caracterização pedagógica de cada aluno (com as medidas de origem) e a da turma;
 *  - as decisões do professor por domínio («neste domínio a minha leitura é outra»);
 *  - as janelas de não frequência de uma disciplina (`subject_participations`) — sem elas um
 *    restauro voltava a contar o aluno nos resultados dessa disciplina;
 *  - os resultados obtidos fora do sistema (`external_subject_results`);
 *  - os acontecimentos do calendário do exportador e as exceções do calendário escolar
 *    (feriados, interrupções, dias não letivos) dos anos que o ficheiro leva;
 *  - as sequências de aulas do exportador;
 *  - as marcas «são alunos diferentes» entre dois alunos que o ficheiro leva.
 *
 * O ÂMBITO É O DO RESTO DA CÓPIA: as inscrições e as turmas que o ficheiro já leva (as turmas
 * que o exportador leciona), os anos que já leva e, para o que é pessoal (calendário e
 * sequências), só o que é do próprio exportador. Nada de outra organização: todas as consultas
 * correm debaixo do âmbito da organização corrente.
 *
 * O TEXTO CIFRADO EM REPOUSO É LIDO EM CLARO, como em todas as outras coleções (os casts
 * `encrypted` decifram-no ao ler): a cópia não é cifrada (docs/backup-schema.md, «Texto livre»).
 *
 * Nunca leva `id`, `organization_id` nem ids de utilizador: as referências são ulids e os autores
 * são emails, como no resto do ficheiro.
 *
 * @phpstan-type ScaleLevelRef array{scale: array{ulid: string, name: string, is_system: bool}, code: string}
 */
class CompletenessBackupRows
{
    /**
     * @param  Collection<int, SchoolClass>  $classes
     * @param  Collection<int, Enrollment>  $enrollments
     * @param  Collection<int, Student>  $students
     * @return array{rows: array<string, array<int, array<string, mixed>>>, references: array{scale_level_ids: array<int, int>, domain_ids: array<int, int>, profile_version_ids: array<int, int>, subject_ids: array<int, int>, academic_year_ids: array<int, int>}}
     */
    public function for(User $user, Collection $classes, Collection $enrollments, Collection $students): array
    {
        $enrollmentIds = $enrollments->pluck('id');
        $enrollmentUlids = $enrollments->pluck('ulid', 'id');
        $classUlids = $classes->pluck('ulid', 'id');

        $emails = [];
        $emailOf = function (?int $userId) use (&$emails): ?string {
            if ($userId === null) {
                return null;
            }

            if (! array_key_exists($userId, $emails)) {
                $emails[$userId] = User::query()->withoutGlobalScopes()->whereKey($userId)->value('email');
            }

            return $emails[$userId] === null ? null : (string) $emails[$userId];
        };

        $enrollmentCharacterisations = EnrollmentCharacterisation::query()
            ->whereIn('enrollment_id', $enrollmentIds)
            ->with(['sourceMeasures' => fn ($query) => $query->orderBy('id')])
            ->orderBy('id')
            ->get()
            ->filter(fn (EnrollmentCharacterisation $characterisation): bool => $characterisation->hasAnySection() || $characterisation->sourceMeasures->isNotEmpty())
            ->map(fn (EnrollmentCharacterisation $characterisation): array => [
                'ulid' => (string) $characterisation->ulid,
                'enrollment_ulid' => (string) $enrollmentUlids->get($characterisation->enrollment_id),
                'summary' => $characterisation->summary,
                'strengths' => $characterisation->strengths,
                'interests' => $characterisation->interests,
                'needs' => $characterisation->needs,
                'barriers' => $characterisation->barriers,
                'participation' => $characterisation->participation,
                'updated_by_email' => $emailOf($characterisation->updated_by),
                'last_updated_at' => $characterisation->last_updated_at?->toIso8601String(),
                'source_measures' => $characterisation->sourceMeasures->map(fn (EnrollmentCharacterisationSourceMeasure $measure): array => [
                    'ulid' => (string) $measure->ulid,
                    'support_measure_level' => $measure->support_measure_level?->value,
                    'support_measure_code' => $measure->support_measure_code?->value,
                    'original_code' => (string) $measure->raw_token,
                    // A redação pela qual `original_code` foi lido. Aditivo e opcional (v62).
                    'legal_framework_code' => $measure->legal_framework_code,
                    'unresolved_annotations' => $measure->unresolved_annotations,
                    'confirmed_by_email' => $emailOf($measure->confirmed_by),
                    'confirmed_at' => $measure->confirmed_at?->toIso8601String(),
                ])->values()->all(),
            ])
            ->values()
            ->all();

        $classCharacterisations = ClassCharacterisation::query()
            ->whereIn('class_id', $classes->pluck('id'))
            ->orderBy('id')
            ->get()
            ->filter(fn (ClassCharacterisation $characterisation): bool => $characterisation->hasAnySection())
            ->map(fn (ClassCharacterisation $characterisation): array => [
                'ulid' => (string) $characterisation->ulid,
                'class_ulid' => (string) $classUlids->get($characterisation->class_id),
                'summary' => $characterisation->summary,
                'updated_by_email' => $emailOf($characterisation->updated_by),
                'last_updated_at' => $characterisation->last_updated_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $decisions = DomainAppreciationDecision::query()
            ->whereIn('enrollment_id', $enrollmentIds)
            ->with(['academicPeriod:id,ulid', 'domain:id,ulid', 'scaleLevel.scale'])
            ->orderBy('id')
            ->get();

        $participations = SubjectParticipation::query()
            ->whereIn('enrollment_id', $enrollmentIds)
            ->orderBy('enrollment_id')
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get();

        $externalResults = ExternalSubjectResult::query()
            ->whereIn('enrollment_id', $enrollmentIds)
            ->with(['period.academicPeriod:id,ulid', 'scaleLevel.scale'])
            ->orderBy('id')
            ->get();
        $versionUlids = AssessmentProfileVersion::query()
            ->whereIn('id', $externalResults->map(fn (ExternalSubjectResult $result): ?int => $result->period?->assessment_profile_version_id)->filter()->unique())
            ->pluck('ulid', 'id');

        $calendarEvents = CalendarEvent::query()
            ->where('user_id', $user->getKey())
            ->with('schoolClasses:id')
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get();

        $sequences = LessonSequence::query()
            ->where('user_id', $user->getKey())
            ->with(['items', 'subject:id,ulid', 'academicYear:id,ulid'])
            ->orderBy('id')
            ->get();

        $studentUlids = $students->pluck('ulid', 'id');
        $distinctions = $studentUlids->isEmpty() ? collect() : StudentDistinction::query()
            ->whereIn('student_low_id', $studentUlids->keys())
            ->whereIn('student_high_id', $studentUlids->keys())
            ->orderBy('id')
            ->get();

        return [
            'rows' => [
                'enrollment_characterisations' => $enrollmentCharacterisations,
                'class_characterisations' => $classCharacterisations,
                'domain_appreciation_decisions' => $decisions
                    ->filter(fn (DomainAppreciationDecision $decision): bool => $decision->academicPeriod !== null && $decision->domain !== null && $decision->scaleLevel?->scale !== null)
                    ->map(fn (DomainAppreciationDecision $decision): array => [
                        'ulid' => (string) $decision->ulid,
                        'enrollment_ulid' => (string) $enrollmentUlids->get($decision->enrollment_id),
                        'academic_period_ulid' => (string) $decision->academicPeriod?->ulid,
                        'scope' => $decision->scope->value,
                        'domain_ulid' => (string) $decision->domain?->ulid,
                        'scale_level' => $this->scaleLevelRef($decision->scaleLevel),
                        'decided_by_email' => $emailOf((int) $decision->decided_by),
                    ])->values()->all(),
                'subject_participations' => $participations->map(fn (SubjectParticipation $participation): array => [
                    'ulid' => (string) $participation->ulid,
                    'enrollment_ulid' => (string) $enrollmentUlids->get($participation->enrollment_id),
                    'state' => $participation->state->value,
                    'reason' => $participation->reason->value,
                    'reason_detail' => $participation->reason_detail,
                    'note' => $participation->note,
                    'effective_from' => $participation->effective_from->toDateString(),
                    'effective_until' => $participation->effective_until?->toDateString(),
                ])->values()->all(),
                'external_subject_results' => $externalResults
                    ->filter(fn (ExternalSubjectResult $result): bool => $result->period_id === null || ($result->period !== null && $versionUlids->has($result->period->assessment_profile_version_id) && $result->period->academicPeriod !== null))
                    ->map(fn (ExternalSubjectResult $result): array => [
                        'ulid' => (string) $result->ulid,
                        'enrollment_ulid' => (string) $enrollmentUlids->get($result->enrollment_id),
                        // The profile-version period the result belongs to (version + academic period), or null: the whole year.
                        'period' => $result->period === null ? null : [
                            'version_ulid' => (string) $versionUlids->get($result->period->assessment_profile_version_id),
                            'academic_period_ulid' => (string) $result->period->academicPeriod?->ulid,
                        ],
                        'origin' => $result->origin,
                        'scale_level' => $result->scaleLevel?->scale === null ? null : $this->scaleLevelRef($result->scaleLevel),
                        'level_code' => $result->level_code,
                        'numeric_value' => $result->numeric_value === null ? null : (string) $result->numeric_value,
                        'recorded_on' => $result->recorded_on->toDateString(),
                        'note' => $result->note,
                    ])->values()->all(),
                'calendar_events' => $calendarEvents->map(fn (CalendarEvent $event): array => [
                    'ulid' => (string) $event->ulid,
                    'author_email' => (string) $user->email,
                    'type' => $event->type->value,
                    'title' => $event->title,
                    'starts_on' => $event->starts_on->toDateString(),
                    'ends_on' => $event->ends_on->toDateString(),
                    'starts_at' => $this->time($event->starts_at),
                    'ends_at' => $this->time($event->ends_at),
                    'description' => $event->description,
                    // Only the classes this same file carries: another class's ulid would point at nothing.
                    'class_ulids' => $event->schoolClasses->pluck('id')
                        ->filter(fn (int $classId): bool => $classUlids->has($classId))
                        ->map(fn (int $classId): string => (string) $classUlids->get($classId))
                        ->values()->all(),
                ])->values()->all(),
                'lesson_sequences' => $sequences
                    ->filter(fn (LessonSequence $sequence): bool => $sequence->subject !== null && $sequence->academicYear !== null)
                    ->map(fn (LessonSequence $sequence): array => [
                        'ulid' => (string) $sequence->ulid,
                        'author_email' => (string) $user->email,
                        'subject_ulid' => (string) $sequence->subject?->ulid,
                        'academic_year_ulid' => (string) $sequence->academicYear?->ulid,
                        'grade_level' => $sequence->grade_level,
                        'name' => $sequence->name,
                        'items' => $sequence->items->map(fn (LessonSequenceItem $item): array => [
                            'ulid' => (string) $item->ulid,
                            'position' => (int) $item->position,
                            'summary' => (string) $item->summary,
                            'private_notes' => $item->private_notes,
                            'resources' => $item->resources,
                            'homework' => $item->homework,
                        ])->values()->all(),
                    ])->values()->all(),
                'student_distinctions' => $distinctions->map(fn (StudentDistinction $distinction): array => [
                    'student_ulids' => [(string) $studentUlids->get($distinction->student_low_id), (string) $studentUlids->get($distinction->student_high_id)],
                ])->values()->all(),
            ],
            // What the rest of the file has to carry for these rows to resolve on restore: the scale levels
            // (and so their scales), the domains, the profile versions, the subjects and the years.
            'references' => [
                'scale_level_ids' => $decisions->pluck('scale_level_id')->merge($externalResults->pluck('scale_level_id'))->filter()->map(fn (mixed $id): int => (int) $id)->unique()->values()->all(),
                'domain_ids' => $decisions->pluck('domain_id')->filter()->map(fn (mixed $id): int => (int) $id)->unique()->values()->all(),
                'profile_version_ids' => $externalResults->map(fn (ExternalSubjectResult $result): ?int => $result->period?->assessment_profile_version_id)->filter()->map(fn (mixed $id): int => (int) $id)->unique()->values()->all(),
                'subject_ids' => $sequences->pluck('subject_id')->filter()->map(fn (mixed $id): int => (int) $id)->unique()->values()->all(),
                'academic_year_ids' => $sequences->pluck('academic_year_id')->filter()->map(fn (mixed $id): int => (int) $id)->unique()->values()->all(),
            ],
        ];
    }

    /**
     * Schema v62 — the exceptions to the school calendar (holidays, breaks, non-teaching days) of the years the
     * file carries. They are the structure of the year, like its periods: they travel with it.
     *
     * @param  Collection<int, AcademicYear>  $academicYears
     * @return array<int, array<string, mixed>>
     */
    public function calendarExceptions(Collection $academicYears): array
    {
        $yearUlids = $academicYears->pluck('ulid', 'id');

        if ($yearUlids->isEmpty()) {
            return [];
        }

        return AcademicCalendarException::query()
            ->whereIn('academic_year_id', $yearUlids->keys())
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get()
            ->map(fn (AcademicCalendarException $exception): array => [
                'ulid' => (string) $exception->ulid,
                'academic_year_ulid' => (string) $yearUlids->get($exception->academic_year_id),
                'type' => $exception->type->value,
                'title' => $exception->title,
                'starts_on' => $exception->starts_on->toDateString(),
                'ends_on' => $exception->ends_on->toDateString(),
                'note' => $exception->note,
                'source' => $exception->source->value,
            ])
            ->values()
            ->all();
    }

    /**
     * @return ScaleLevelRef
     */
    private function scaleLevelRef(?ScaleLevel $level): array
    {
        $scale = $level?->scale;

        return [
            'scale' => ['ulid' => (string) $scale?->ulid, 'name' => (string) $scale?->name, 'is_system' => (bool) $scale?->isSystem()],
            'code' => (string) $level?->code,
        ];
    }

    private function time(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return substr($value, 0, 5);
    }
}
