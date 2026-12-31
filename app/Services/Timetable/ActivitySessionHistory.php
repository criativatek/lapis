<?php

namespace App\Services\Timetable;

use App\Models\AcademicYear;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityKind;
use App\Models\TimetableActivitySession;
use App\Models\User;
use App\Support\SupportSessions\ReservedAreas;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * O histórico das sessões das «outras atividades» de UM professor (0.170.0): só
 * as sessões COM registos (texto ou estado), filtradas por atividade e por
 * período. É a mesma consulta para o ecrã e para a exportação — um ficheiro
 * construído a partir de outra acabaria por discordar do ecrã.
 *
 * O filtro de atividade aceita o ulid de um bloco (aberto ou fechado) ou
 * `title:<designação>` para as sessões órfãs, que já não têm bloco e se
 * identificam pela cópia da designação.
 */
final class ActivitySessionHistory
{
    public const string ORPHAN_PREFIX = 'title:';

    /**
     * O período por omissão: o ano letivo de hoje (ou o mais recente que já
     * começou); `[null, null]` sem anos letivos.
     *
     * @return array{0: string|null, 1: string|null}
     */
    public function defaultPeriod(CarbonImmutable $today): array
    {
        $year = AcademicYear::containing($today->toDateString())
            ?? AcademicYear::query()->forSchool()->whereDate('starts_on', '<=', $today->toDateString())->orderByDesc('starts_on')->first();

        return $year === null
            ? [null, null]
            : [$year->starts_on->toDateString(), $year->ends_on->toDateString()];
    }

    /**
     * @return Builder<TimetableActivitySession>
     */
    public function query(
        User $teacher,
        ?string $activity,
        ?string $from,
        ?string $to,
        ?string $student = null,
        ?string $status = null,
        bool $supportsOnly = false,
    ): Builder {
        $query = TimetableActivitySession::query()
            ->where('user_id', $teacher->getKey())
            ->withRecords()
            ->with(['activity', 'schoolClass'])
            ->orderByDesc('occurs_on')
            ->orderByDesc('starts_at')
            ->orderByDesc('id');

        // O diário de intervenção (E13): só os apoios a alunos, filtráveis por
        // aluno participante e por estado.
        if ($supportsOnly) {
            $query->where('activity_kind', TimetableActivityKind::StudentSupport->value);
        }

        // Numa sessão de suporte, os apoios da Educação Especial e Inclusão ficam de fora (área
        // reservada): as outras atividades continuam a ler-se e a exportar-se.
        if (! ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT)) {
            ReservedAreas::excludeSupportSessions($query);
        }

        if ($student !== null && $student !== '') {
            $query->whereHas('participants.student', fn (Builder $students) => $students->where('ulid', $student));
        }

        if ($status !== null && $status !== '') {
            $query->where('status', $status);
        }

        if ($from !== null) {
            $query->whereDate('occurs_on', '>=', $from);
        }

        if ($to !== null) {
            $query->whereDate('occurs_on', '<=', $to);
        }

        if ($activity !== null && $activity !== '') {
            if (str_starts_with($activity, self::ORPHAN_PREFIX)) {
                $query->whereNull('timetable_activity_id')
                    ->where('activity_title', substr($activity, strlen(self::ORPHAN_PREFIX)));
            } else {
                // Uma atividade que não é deste professor nunca resolve: o
                // filtro fica vazio, e não confirma que ela existe.
                $id = TimetableActivity::query()
                    ->where('user_id', $teacher->getKey())
                    ->where('ulid', $activity)
                    ->value('id');
                $query->where('timetable_activity_id', $id ?? 0);
            }
        }

        return $query;
    }

    /**
     * As atividades que se podem escolher no filtro: todos os blocos do
     * professor (abertos ou fechados) e as designações das sessões órfãs.
     *
     * @return list<array{value: string, label: string}>
     */
    public function options(User $teacher): array
    {
        $options = [];

        $activities = TimetableActivity::query()
            ->where('user_id', $teacher->getKey())
            ->orderBy('title')
            ->orderBy('id')
            ->get()
            ->reject(fn (TimetableActivity $activity): bool => ! ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT)
                && ReservedAreas::isSupportActivity($activity));

        foreach ($activities as $activity) {
            $options[] = [
                'value' => $activity->ulid,
                'label' => $activity->title.' · '.$activity->kind->label(),
            ];
        }

        $orphans = TimetableActivitySession::query()
            ->where('user_id', $teacher->getKey())
            ->whereNull('timetable_activity_id')
            ->when(! ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT), fn (Builder $reserved) => ReservedAreas::excludeSupportSessions($reserved))
            ->withRecords()
            ->select('activity_title')
            ->distinct()
            ->orderBy('activity_title')
            ->get();

        foreach ($orphans as $orphan) {
            $options[] = [
                'value' => self::ORPHAN_PREFIX.$orphan->activity_title,
                'label' => $orphan->activity_title.' · atividade já sem horário',
            ];
        }

        return $options;
    }
}
