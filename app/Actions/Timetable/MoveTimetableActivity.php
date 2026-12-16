<?php

namespace App\Actions\Timetable;

use App\Models\TimetableActivity;
use App\Models\TimetableActivitySession;
use App\Models\User;
use App\Services\Timetable\ActivityClashes;
use App\Services\Timetable\ActivityOccurrences;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mover uma «outra atividade» recorrente para outro dia e hora (0.276.0): o
 * arrastar da grelha e o «Mover…». O que já aconteceu NUNCA se reescreve.
 *
 * Não há um mecanismo de versões para as atividades (o das aulas é
 * `ReviseRecurringLessonSlot`), mas há o que ele usa: a VIGÊNCIA. Mover é por
 * isso a mesma coisa que o domínio já faz ao eliminar um bloco com histórico
 * (`RemoveTimetableActivity`) seguida de uma atividade nova:
 *
 *  - a atividade em vigor fecha na VÉSPERA da data de aplicação (hoje, por
 *    omissão; nunca antes de hoje, nunca antes do dia seguinte à última sessão
 *    com registos). As suas sessões — realizadas ou não, com registos ou sem
 *    eles — ficam ligadas a ela, ao dia e à hora em que aconteceram, e as
 *    semanas passadas continuam a mostrá-la onde estava;
 *  - uma atividade nova, com a mesma configuração, nasce no dia e hora de
 *    destino a partir da data de aplicação e acaba onde a antiga acabava. A
 *    numeração continua a contagem (sem registos copiados);
 *  - se a atividade ainda nem tinha começado nessa data (a vigência abre nela ou
 *    depois), não há história: muda-se no lugar, como a edição de sempre.
 *
 * A sobreposição de duas atividades do mesmo professor continua recusada; as
 * aulas coincidentes dão só o aviso do controlador.
 */
final class MoveTimetableActivity
{
    public function __construct(
        private readonly CurrentOrganization $currentOrganization,
        private readonly ActivityClashes $clashes,
        private readonly CopyTimetableActivity $copy,
        private readonly ReconcileActivitySessions $reconcile,
        private readonly ActivityOccurrences $occurrences,
    ) {}

    /**
     * @param  array{day_of_week: int, starts_at: string, ends_at: string}  $target
     * @return array{outcome: 'unchanged'|'updated'|'versioned', activity: TimetableActivity, effective_from: string, preserved: Collection<int, TimetableActivitySession>, skipped: int}
     */
    public function execute(TimetableActivity $activity, User $author, array $target, ?string $from): array
    {
        return DB::transaction(function () use ($activity, $author, $target, $from): array {
            /** @var TimetableActivity $locked */
            $locked = TimetableActivity::query()->whereKey($activity->getKey())->lockForUpdate()->firstOrFail();
            $today = $this->currentOrganization->get()->today()->toDateString();
            $effective = max($from ?? $today, $today);

            // A última sessão com registos: a nova posição começa depois dela.
            $lastRecorded = $locked->sessions()->withRecords()->max('occurs_on');

            if (is_string($lastRecorded) && substr($lastRecorded, 0, 10) >= $effective) {
                $effective = CarbonImmutable::parse(substr($lastRecorded, 0, 10))->addDay()->toDateString();
            }

            $endsOn = $locked->ends_on?->toDateString();

            if ($endsOn !== null && $endsOn < $effective) {
                throw ValidationException::withMessages(['effective_from' => __('Esta atividade já terminou: não há nada a mover.')]);
            }

            $samePlace = $locked->day_of_week === $target['day_of_week']
                && substr($locked->starts_at, 0, 5) === $target['starts_at']
                && substr($locked->ends_at, 0, 5) === $target['ends_at'];

            if ($samePlace) {
                return ['outcome' => 'unchanged', 'activity' => $locked, 'effective_from' => $effective, 'preserved' => collect(), 'skipped' => 0];
            }

            $startsOn = $locked->starts_on?->toDateString();

            // Ainda não começou: não há passado a preservar.
            if ($startsOn !== null && $startsOn >= $effective) {
                $clash = $this->clashes->find($author, $target['day_of_week'], $target['starts_at'], $target['ends_at'], $startsOn, $endsOn, (int) $locked->getKey());

                if ($clash !== null) {
                    throw ValidationException::withMessages(['starts_at' => $this->clashes->message($clash)]);
                }

                $locked->forceFill($target)->save();

                return ['outcome' => 'updated', 'activity' => $locked, 'effective_from' => $effective, 'preserved' => $this->reconcile->afterEdit($locked), 'skipped' => 0];
            }

            $numberingStart = $this->nextNumberingStart($locked, $effective);
            $lastDay = CarbonImmutable::parse($effective)->subDay()->toDateString();

            // Fecha-se primeiro, para a nova não colidir com a antiga; os participantes só saem
            // depois de copiados para a nova.
            $locked->forceFill(['ends_on' => $lastDay])->save();

            ['activity' => $moved, 'skipped' => $skipped] = $this->copy->replicate($locked, $author, $target, $effective, $endsOn, $numberingStart);

            $this->leave($locked, $lastDay, $effective);

            return ['outcome' => 'versioned', 'activity' => $moved, 'effective_from' => $effective, 'preserved' => collect(), 'skipped' => $skipped];
        });
    }

    /**
     * Os participantes da atividade fechada saem com ela, na véspera (a história de quem lá esteve
     * fica nas sessões), e só se apagam as sessões VAZIAS da data de aplicação em diante.
     */
    private function leave(TimetableActivity $activity, string $lastDay, string $effective): void
    {
        foreach ($activity->participants()->get() as $participant) {
            $limit = $lastDay < $participant->starts_on->toDateString() ? $participant->starts_on->toDateString() : $lastDay;

            if ($participant->ends_on === null || $participant->ends_on->toDateString() > $limit) {
                $participant->forceFill(['ends_on' => $limit])->save();
            }
        }

        $activity->sessions()->withoutRecords()->whereDate('occurs_on', '>=', $effective)->delete();
    }

    /**
     * A numeração das sessões continua onde ia no ano letivo da data de aplicação (a contagem é por
     * atividade e por ano): o maior número já dado, mais um, e nunca abaixo do inicial.
     */
    private function nextNumberingStart(TimetableActivity $activity, string $effective): int
    {
        if (! $activity->numbering_enabled) {
            return (int) $activity->numbering_start;
        }

        $yearId = $this->occurrences->academicYearFor($activity, $effective)?->getKey();

        $highest = TimetableActivitySession::query()
            ->where('timetable_activity_id', $activity->getKey())
            ->when(
                $yearId === null,
                fn ($query) => $query->whereNull('academic_year_id'),
                fn ($query) => $query->where('academic_year_id', $yearId),
            )
            ->max('session_number');

        return max((int) $activity->numbering_start, ((int) $highest) + 1);
    }
}
