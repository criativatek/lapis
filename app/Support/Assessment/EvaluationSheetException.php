<?php

namespace App\Support\Assessment;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use RuntimeException;

/**
 * A refused evaluation-sheet snapshot, and the reason in words a teacher can
 * act on.
 *
 * Every message names the real boundary rather than saying «data inválida»,
 * because the fix is always a different date and the teacher needs to know
 * which one. The boundary is read from the period's own starts_on/ends_on and
 * never inferred from its name — a school that calls its periods something
 * else must not be silently mis-validated (§6).
 */
class EvaluationSheetException extends RuntimeException
{
    public static function periodOutsideClass(): self
    {
        return new self('Este período não pertence ao ano letivo desta turma.');
    }

    public static function beforePeriodStart(AcademicPeriod $period): self
    {
        return new self("A data de referência é anterior ao início de «{$period->label}», que começa a "
            .$period->starts_on->format('d/m/Y').'.');
    }

    public static function afterPeriodEnd(AcademicPeriod $period): self
    {
        return new self("A data de referência é posterior ao fim de «{$period->label}», que termina a "
            .$period->ends_on->format('d/m/Y').'.');
    }

    public static function inTheFuture(): self
    {
        return new self('Não é possível guardar uma pauta com uma data de referência futura.');
    }

    /** O campo do formulário a que a recusa diz respeito, quando não é a data de referência. */
    public ?string $field = null;

    public function onField(string $field): self
    {
        $this->field = $field;

        return $this;
    }

    public static function intervalInverted(): self
    {
        return (new self('A data inicial do intervalo não pode ser posterior à data final.'))->onField('interval_starts_on');
    }

    public static function intervalOutsideYear(AcademicYear $year, string $field): self
    {
        return (new self('As datas do intervalo têm de estar dentro do ano letivo «'.$year->label.'», de '
            .$year->starts_on->format('d/m/Y').' a '.$year->ends_on->format('d/m/Y').'.'))->onField($field);
    }

    public static function intervalInTheFuture(): self
    {
        return (new self('A data final do intervalo não pode ser futura: não é possível guardar uma leitura de um momento que ainda não chegou.'))->onField('interval_ends_on');
    }

    public static function intervalIncomplete(): self
    {
        return (new self('Indique a data inicial e a data final do intervalo.'))->onField('interval_starts_on');
    }
}
