<?php

namespace App\Models;

/**
 * As quatro etapas dos avisos de fim do período experimental Pro, pela ordem
 * em que acontecem. O calendário está em App\Support\Trial\TrialReminderSchedule;
 * aqui só fica o que cada etapa É.
 *
 * Só duas levam email (7 dias antes e o fim); este é o único sítio que o diz.
 */
enum TrialReminderStage: string
{
    case SevenDays = 'seven_days';
    case ThreeDays = 'three_days';
    case OneDay = 'one_day';
    case Ended = 'ended';

    public function sendsEmail(): bool
    {
        return match ($this) {
            self::SevenDays, self::Ended => true,
            self::ThreeDays, self::OneDay => false,
        };
    }

    /** Quantos dias antes do fim a etapa começa (0 = no próprio fim). */
    public function daysBefore(): int
    {
        return match ($this) {
            self::SevenDays => 7,
            self::ThreeDays => 3,
            self::OneDay => 1,
            self::Ended => 0,
        };
    }

    /** O nome da etapa no Backoffice. */
    public function label(): string
    {
        return match ($this) {
            self::SevenDays => __('7 dias antes'),
            self::ThreeDays => __('3 dias antes'),
            self::OneDay => __('1 dia antes'),
            self::Ended => __('Fim do período'),
        };
    }

    public function order(): int
    {
        return match ($this) {
            self::SevenDays => 1,
            self::ThreeDays => 2,
            self::OneDay => 3,
            self::Ended => 4,
        };
    }
}
