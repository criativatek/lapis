<?php

namespace App\Actions\Timetable;

use App\Models\TimetableActivity;
use App\Models\TimetableActivityKind;
use App\Models\TimetableActivityParticipant;
use App\Models\User;
use App\Services\Timetable\ActivityClashes;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Copiar» e «Colar aqui» (0.276.0): uma atividade nova, igual à de origem, noutro
 * dia e hora.
 *
 * COPIA a CONFIGURAÇÃO: tipo, designação, turma referida, modalidade, local,
 * numeração e participantes (só os que ainda estão ou entram, e só os que o autor
 * ainda pode apoiar), e a duração, que é a do destino pedido. NUNCA copia
 * sessões, presenças, observações, objetivos nem qualquer outro registo
 * histórico: a cópia nasce sem história.
 *
 * VIGÊNCIA: a cópia começa na data de aplicação (por omissão hoje) — nunca antes
 * de hoje, porque as semanas que já decorreram não são suas — e acaba onde a de
 * origem acaba. Duas atividades do mesmo professor continuam a não poder pisar-se.
 */
final class CopyTimetableActivity
{
    public function __construct(
        private readonly CurrentOrganization $currentOrganization,
        private readonly ActivityClashes $clashes,
        private readonly StudentAccess $access,
        private readonly Entitlements $entitlements,
    ) {}

    /**
     * @param  array{day_of_week: int, starts_at: string, ends_at: string}  $target
     * @return array{activity: TimetableActivity, skipped: int, starts_on: string}
     */
    public function execute(TimetableActivity $source, User $author, array $target, ?string $from): array
    {
        $today = $this->currentOrganization->get()->today()->toDateString();
        $startsOn = max($from ?? $today, $today, $source->starts_on?->toDateString() ?? $today);
        $endsOn = $source->ends_on?->toDateString();

        if ($endsOn !== null && $endsOn < $startsOn) {
            throw ValidationException::withMessages(['effective_from' => __('A atividade de origem já terminou: não há período a copiar.')]);
        }

        return DB::transaction(function () use ($source, $author, $target, $startsOn, $endsOn): array {
            ['activity' => $copy, 'skipped' => $skipped] = $this->replicate($source, $author, $target, $startsOn, $endsOn, (int) $source->numbering_start);

            return ['activity' => $copy, 'skipped' => $skipped, 'starts_on' => $startsOn];
        });
    }

    /**
     * Cria a atividade com a configuração da de origem, no destino e na vigência dados. Escreve
     * pelas mesmas regras de sempre: sobreposição de atividades recusada, participantes só os que
     * o autor alcança.
     *
     * @param  array{day_of_week: int, starts_at: string, ends_at: string}  $target
     * @return array{activity: TimetableActivity, skipped: int}
     */
    public function replicate(TimetableActivity $source, User $author, array $target, string $startsOn, ?string $endsOn, int $numberingStart): array
    {
        $clash = $this->clashes->find($author, $target['day_of_week'], $target['starts_at'], $target['ends_at'], $startsOn, $endsOn, null);

        if ($clash !== null) {
            throw ValidationException::withMessages(['starts_at' => $this->clashes->message($clash)]);
        }

        $copy = TimetableActivity::create([
            'user_id' => $author->getKey(),
            'kind' => $source->kind->value,
            'modality' => $source->modality?->value,
            'location' => $source->location,
            'title' => $source->title,
            'class_id' => $source->class_id,
            'day_of_week' => $target['day_of_week'],
            'starts_at' => $target['starts_at'],
            'ends_at' => $target['ends_at'],
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'numbering_enabled' => $source->numbering_enabled,
            'numbering_start' => $numberingStart,
        ]);

        return ['activity' => $copy, 'skipped' => $this->carryParticipants($source, $copy, $author, $startsOn)];
    }

    /**
     * Os participantes que continuam a contar a partir de `$from`, com a entrada nunca antes dela.
     * Devolve quantos ficaram de fora (já saíram, ou o autor já não os pode apoiar).
     */
    private function carryParticipants(TimetableActivity $source, TimetableActivity $copy, User $author, string $from): int
    {
        if ($source->kind !== TimetableActivityKind::StudentSupport || ! $this->entitlements->allows('accompaniment')) {
            return 0;
        }

        $skipped = 0;

        /** @var TimetableActivityParticipant $participant */
        foreach ($source->participants()->with('student')->orderBy('starts_on')->orderBy('id')->get() as $participant) {
            $endsOn = $participant->ends_on?->toDateString();

            if ($endsOn !== null && $endsOn < $from) {
                continue;
            }

            if (! $this->access->maySupport($author, $participant->student)) {
                $skipped++;

                continue;
            }

            $row = new TimetableActivityParticipant;
            $row->forceFill([
                'timetable_activity_id' => $copy->getKey(),
                'student_id' => $participant->student_id,
                'starts_on' => max($participant->starts_on->toDateString(), $from),
                'ends_on' => $endsOn,
            ])->save();
        }

        return $skipped;
    }
}
