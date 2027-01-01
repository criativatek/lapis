<?php

namespace App\Services\Enrollments;

use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\SchoolClass;
use App\Support\Audit\PlatformAuthorship;

/**
 * What the class page and the owner's page of exceptions need to say about the
 * students who no longer attend a class, and about the history of the
 * exceptions granted on them (E09). One place, so the two pages cannot drift:
 * the owner's page shows ONLY this, never anything about the assessment.
 */
class FormerStudentsPayload
{
    /** The audit events that make up the history of exceptions and exits. */
    public const HISTORY_EVENTS = [
        'enrollment.late_assessment_authorized' => 'Avaliações após a saída autorizadas',
        'enrollment.late_assessment_revoked' => 'Autorização de avaliações após a saída retirada',
        'enrollment.reactivated' => 'Inscrição reativada',
        'enrollment.exit_date_recorded' => 'Data de saída registada',
    ];

    /** Bounded: the page is a consultation, not the audit log. */
    public const HISTORY_LIMIT = 50;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function students(SchoolClass $class, bool $withReasons = true): array
    {
        return $class->enrollments()
            ->whereNot('status', EnrollmentStatus::Active)
            ->with('student.identity')
            ->inClassOrder()
            ->get()
            ->map(fn (Enrollment $enrollment): array => [
                'ulid' => $enrollment->ulid,
                'name' => optional($enrollment->student->identity)->display_name ?? '(sem identidade)',
                'class_number' => $enrollment->class_number,
                // The reason when the roll gave one, the status otherwise —
                // «Mudou de turma», never «moved_class».
                'state_label' => $enrollment->status_reason?->label() ?? $enrollment->status->label(),
                // The state itself, for a sentence that needs a state («consta como
                // Transferido») and not the reason («Transferência»).
                'status_label' => $enrollment->status->label(),
                // The date the student left, when somebody recorded it. Never
                // inferred: without it, older assessments cannot be proven older.
                'left_on' => $enrollment->left_on?->toDateString(),
                'enrolled_on' => $enrollment->enrolled_on->toDateString(),
                // The exceptional authorization to enter assessments after
                // leaving, when there is one. The author's name is not sent
                // here — the history says who did what.
                'late_assessment' => $enrollment->late_assessment_authorized_at === null ? null : [
                    'authorized_at' => $enrollment->late_assessment_authorized_at->toIso8601String(),
                    // The justification is read only by whoever may see the history;
                    // an observer still sees THAT an authorization is in force.
                    'reason' => $withReasons ? $enrollment->late_assessment_reason : null,
                ],
            ])
            ->values()
            ->all();
    }

    /**
     * The class's own audit events about exceptions and exits, newest first.
     *
     * Read inside the tenant (AuditEvent carries the organization scope) and
     * deliberately NOT through `scopeVisibleTo`: that scope shows a member only
     * what they caused, whereas this list is for whoever may decide on the
     * class, and the caller has already asked the policy. One query for the
     * events (the causer and the student names come from two more, constant in
     * the number of events).
     *
     * @return array<int, array<string, mixed>>
     */
    public function history(SchoolClass $class): array
    {
        $events = AuditEvent::query()
            ->whereIn('event', array_keys(self::HISTORY_EVENTS))
            ->where('subject_type', 'Enrollment')
            ->whereIn('subject_id', Enrollment::query()->where('class_id', $class->getKey())->select('id'))
            ->with('causer')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(self::HISTORY_LIMIT)
            ->get();

        $enrollments = Enrollment::query()
            ->whereKey($events->pluck('subject_id')->unique()->all())
            ->with('student.identity')
            ->get()
            ->keyBy('id');

        return $events->map(fn (AuditEvent $event): array => [
            'ulid' => $event->ulid,
            'at' => $event->created_at->toIso8601String(),
            'event' => $event->event,
            'label' => self::HISTORY_EVENTS[$event->event],
            'student' => optional($enrollments->get($event->subject_id)?->student?->identity)->display_name ?? '(sem identidade)',
            // Em acesso técnico o autor é o administrador: nunca o nome dele.
            'by' => isset($event->properties['acting_as_user_id'])
                ? PlatformAuthorship::SUPPORT_AUTHOR
                : $event->causer?->name,
            // The justification lives ONLY in `properties.reason`, never in the
            // summary: the generic activity pages show the summary.
            'reason' => is_string($event->properties['reason'] ?? null) ? $event->properties['reason'] : null,
            'left_on' => is_string($event->properties['left_on'] ?? null) ? $event->properties['left_on'] : null,
        ])->values()->all();
    }
}
