<?php

namespace Tests\Feature\Accompaniment\Concerns;

use App\Models\Organization;
use App\Models\Student;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySession;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * O andaime dos testes dos apoios e do diário (E13, incremento D): um apoio à
 * terça-feira com participantes, e os pedidos que o professor faz. SÓ DADOS
 * FICTÍCIOS. Junta-se a BuildsAccompanimentFixtures (o relógio fixa-se com
 * `freezeToday()` ANTES de criar dados).
 *
 * As terças-feiras de 2026-10-15 em diante: 13/10 (passada), 20/10, 27/10.
 */
trait BuildsSupportFixtures
{
    use BuildsAccompanimentFixtures;

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function support(User $author, Organization $organization, array $attributes = []): TimetableActivity
    {
        return $this->inTenant($organization, fn (): TimetableActivity => TimetableActivity::create($attributes + [
            'user_id' => $author->id,
            'kind' => 'student_support',
            'modality' => 'group_support',
            'location' => null,
            'title' => 'Apoio Tutorial',
            'day_of_week' => 2,
            'starts_at' => '10:00',
            'ends_at' => '10:45',
            'starts_on' => '2026-09-14',
            'ends_on' => null,
        ]));
    }

    protected function join(Organization $organization, TimetableActivity $activity, Student $student, string $from = '2026-09-14', ?string $to = null): TimetableActivityParticipant
    {
        return $this->inTenant($organization, function () use ($activity, $student, $from, $to): TimetableActivityParticipant {
            $participant = new TimetableActivityParticipant;
            $participant->forceFill([
                'timetable_activity_id' => $activity->id,
                'student_id' => $student->id,
                'starts_on' => $from,
                'ends_on' => $to,
            ])->save();

            return $participant;
        });
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function saveSession(User $author, Organization $organization, TimetableActivity $activity, string $date, string $action = 'done', array $extra = []): TestResponse
    {
        return $this->actAs($author, $organization)->post('/acompanhamento/diario/sessoes', [
            'activity_ulid' => $activity->ulid,
            'occurs_on' => $date,
            'action' => $action,
        ] + $extra);
    }

    protected function sessionOf(Organization $organization, TimetableActivity $activity, string $date): ?TimetableActivitySession
    {
        return $this->inTenant($organization, fn (): ?TimetableActivitySession => TimetableActivitySession::query()
            ->where('timetable_activity_id', $activity->id)
            ->whereDate('occurs_on', $date)
            ->first());
    }
}
