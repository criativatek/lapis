<?php

namespace App\Actions\Timetable;

use App\Models\Accompaniment;
use App\Models\Student;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Accompaniment\StudentAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Os participantes de um apoio do horário, com as datas de entrada e de saída
 * (E13, EE08). O pedido traz a lista COMPLETA (os que lá estão e os que já
 * saíram, cada um com as suas datas); isto reconcilia a base de dados com ela.
 *
 *  - Só pode ENTRAR um aluno que o autor alcança (`StudentAccess::maySupport`:
 *    turma que leciona sem ser como observador, ou acompanhamento vigente).
 *    Um aluno que não cumpre, ou que não existe, responde da mesma forma.
 *  - Quem já lá estava e não mudou não se reconfirma: uma data de saída, ou um
 *    acompanhamento que entretanto terminou, nunca impede corrigir um apoio.
 *  - Um participante que deixa a lista NÃO se apaga se já esteve em alguma
 *    sessão: sai (`ends_on` = ontem), e as sessões anteriores ficam com ele.
 *  - Datas: a saída é inclusiva e nunca anterior à entrada; o mesmo aluno não
 *    tem dois períodos que se cruzem.
 *
 * Audita contagens (entradas e saídas), nunca nomes.
 */
final class SyncActivityParticipants
{
    public function __construct(
        private readonly StudentAccess $access,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @param  list<array{ulid: string|null, student: string, starts_on: string, ends_on: string|null}>  $desired
     */
    public function sync(TimetableActivity $activity, User $author, array $desired): void
    {
        DB::transaction(function () use ($activity, $author, $desired): void {
            $existing = $activity->participants()->lockForUpdate()->get()->keyBy('ulid');
            $students = Student::query()
                ->whereIn('ulid', array_values(array_unique(array_column($desired, 'student'))))
                ->get()
                ->keyBy('ulid');

            $keep = [];
            $added = 0;
            $ended = 0;
            $periods = [];

            foreach ($desired as $entry) {
                $student = $students->get($entry['student']);
                $row = $entry['ulid'] === null ? null : $existing->get($entry['ulid']);

                if ($entry['ulid'] !== null && $row === null) {
                    $this->refuse();
                }

                if ($student === null || ($row !== null && (int) $row->student_id !== (int) $student->getKey())) {
                    $this->refuse();
                }

                if ($entry['ends_on'] !== null && $entry['ends_on'] < $entry['starts_on']) {
                    throw ValidationException::withMessages(['participants' => __('A saída de um aluno não pode ser anterior à entrada.')]);
                }

                $this->assertNoOverlap($periods, (int) $student->getKey(), $entry['starts_on'], $entry['ends_on']);

                if ($row === null) {
                    if (! $this->access->maySupport($author, $student)) {
                        $this->refuse();
                    }

                    $created = new TimetableActivityParticipant;
                    $created->forceFill([
                        'timetable_activity_id' => $activity->getKey(),
                        'student_id' => $student->getKey(),
                        'starts_on' => $entry['starts_on'],
                        'ends_on' => $entry['ends_on'],
                    ])->save();
                    $keep[$created->getKey()] = true;
                    $added++;

                    continue;
                }

                $keep[$row->getKey()] = true;

                if ($row->ends_on === null && $entry['ends_on'] !== null) {
                    $ended++;
                }

                $row->forceFill(['starts_on' => $entry['starts_on'], 'ends_on' => $entry['ends_on']]);

                if ($row->isDirty()) {
                    $row->save();
                }
            }

            foreach ($existing as $row) {
                if (isset($keep[$row->getKey()])) {
                    continue;
                }

                if ($this->hasHistory($activity, $row)) {
                    $yesterday = Accompaniment::tenantToday()->subDay()->toDateString();
                    $limit = $yesterday < $row->starts_on->toDateString() ? $row->starts_on->toDateString() : $yesterday;

                    if ($row->ends_on === null || $row->ends_on->toDateString() > $limit) {
                        $row->forceFill(['ends_on' => $limit])->save();
                    }
                } else {
                    $row->delete();
                }

                $ended++;
            }

            if ($added > 0) {
                $this->audit->record('support.participant_added', $activity, summary: __('Participantes acrescentados a um apoio.'), properties: ['count' => $added]);
            }

            if ($ended > 0) {
                $this->audit->record('support.participant_removed', $activity, summary: __('Participantes retirados de um apoio.'), properties: ['count' => $ended]);
            }
        });
    }

    /**
     * Já esteve em alguma sessão deste apoio? Então a linha é história.
     */
    private function hasHistory(TimetableActivity $activity, TimetableActivityParticipant $participant): bool
    {
        return TimetableActivitySessionParticipant::query()
            ->where('student_id', $participant->student_id)
            ->whereHas('session', fn ($sessions) => $sessions->where('timetable_activity_id', $activity->getKey()))
            ->exists();
    }

    /**
     * @param  array<int, list<array{string, string|null}>>  $periods
     */
    private function assertNoOverlap(array &$periods, int $studentId, string $startsOn, ?string $endsOn): void
    {
        foreach ($periods[$studentId] ?? [] as [$otherStart, $otherEnd]) {
            if (($endsOn === null || $endsOn >= $otherStart) && ($otherEnd === null || $otherEnd >= $startsOn)) {
                throw ValidationException::withMessages(['participants' => __('O mesmo aluno não pode ter dois períodos que se cruzam no mesmo apoio.')]);
            }
        }

        $periods[$studentId][] = [$startsOn, $endsOn];
    }

    private function refuse(): never
    {
        throw ValidationException::withMessages(['participants' => __('O aluno indicado não existe ou não pode ser acrescentado a este apoio.')]);
    }
}
