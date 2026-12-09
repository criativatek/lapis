<?php

namespace App\Actions\Timetable;

use App\Models\SessionNotHeldReason;
use App\Models\SessionPresence;

/**
 * O que o professor pode dizer, além do sumário e da ação, ao guardar uma
 * sessão de apoio (E13, EE09). TUDO É OPCIONAL: o pedido «Realizada — todos
 * presentes» não leva nenhum destes campos, e o que não vem não se toca.
 *
 * `participants` indexa pelo ULID do aluno; cada entrada só leva o que o
 * professor mexeu (a presença, a observação individual, a partilha com os
 * professores da turma). `interventionUlids` (`null` = não mexer) são as
 * medidas ativas dos participantes a que a sessão se liga.
 */
final readonly class ActivitySessionDetails
{
    /**
     * @param  array<string, array{presence?: SessionPresence, observation?: string|null, share?: bool}>  $participants
     * @param  list<string>|null  $interventionUlids
     * @param  array{date: string, starts_at: string, ends_at: string}|null  $reschedule
     */
    public function __construct(
        public bool $nextStepsGiven = false,
        public ?string $nextSteps = null,
        public ?bool $shareNextSteps = null,
        public bool $durationGiven = false,
        public ?int $durationMinutes = null,
        public ?SessionNotHeldReason $notHeldReason = null,
        public ?array $reschedule = null,
        public array $participants = [],
        public ?array $interventionUlids = null,
    ) {}

    /**
     * Há conteúdo que justifique criar a sessão mesmo sem sumário?
     */
    public function hasContent(): bool
    {
        return ($this->nextStepsGiven && $this->nextSteps !== null)
            || $this->participants !== []
            || ($this->durationGiven && $this->durationMinutes !== null)
            || ($this->interventionUlids !== null && $this->interventionUlids !== []);
    }
}
