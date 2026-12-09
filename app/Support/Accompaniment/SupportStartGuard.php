<?php

namespace App\Support\Accompaniment;

use App\Models\Accompaniment;
use App\Models\TimetableActivitySessionParticipant;
use Illuminate\Support\Carbon;

/**
 * O diário depende do início do acompanhamento (E13, incremento D): o início não se move
 * para DEPOIS de uma sessão em que o aluno ficou registado sob este profissional — a sessão
 * ficaria antes do acompanhamento que a justifica. Liga-se ao ponto de extensão
 * `StartMoveGuard`; a frase é fixa, sem nomes nem texto.
 */
final class SupportStartGuard
{
    public const KEY = 'support-sessions';

    public static function register(): void
    {
        StartMoveGuard::register(self::check(...), self::KEY);
    }

    public static function check(Accompaniment $accompaniment, Carbon $newStart): ?string
    {
        $recorded = TimetableActivitySessionParticipant::query()
            ->where('student_id', $accompaniment->student_id)
            ->whereHas('session', fn ($sessions) => $sessions
                ->where('user_id', $accompaniment->user_id)
                ->whereDate('occurs_on', '<', $newStart->toDateString()))
            ->exists();

        return $recorded
            ? (string) __('O início não pode passar para depois de sessões de apoio em que o aluno ficou registado: antecipa a data ou mantém-na.')
            : null;
    }
}
