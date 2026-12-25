<?php

namespace App\Domain\Assessment;

use App\Models\ResultState;
use DateTimeInterface;

/**
 * PORQUE É QUE UM ELEMENTO NÃO SE APLICA A UM ALUNO — o leitor único do motivo (DEC-RESP-20261225-L, 13.6).
 *
 * O motor só sabe que o elemento não conta (`not_applicable_to_enrollment` ou a célula «Não aplicável»);
 * as superfícies precisam de dizer porquê, e diziam-no cada uma à sua maneira («Não abrangido», «Fora do
 * período de matrícula», «entrou depois», nada…). Aqui decide-se o motivo e a palavra com que se diz,
 * e mais nada: NÃO CALCULA e não decide se o elemento conta — isso continua a ser
 * `ElementEligibility::appliesTo`, e `forDates()` devolve null exatamente quando ela devolve true.
 *
 * Os quatro motivos:
 *  - `late_entry`: o aluno entrou na turma depois da data do elemento (a);
 *  - `left`: o aluno já tinha saído da turma nessa data (b);
 *  - `not_attending`: inscrito, mas sem frequentar a disciplina nessa data (c);
 *  - `teacher`: o professor marcou a célula «Não aplicável» (d).
 *
 * O texto tem o par em TypeScript em `resources/js/lib/notApplicable.ts`; mudar um é mudar o outro.
 */
enum NotApplicableReason: string
{
    case LateEntry = 'late_entry';
    case Left = 'left';
    case NotAttending = 'not_attending';
    case Teacher = 'teacher';

    /** A palavra do estado, em todas as superfícies. */
    public const LABEL = 'Não aplicável';

    /**
     * O motivo pelas datas, ou null quando o elemento se aplica — a mesma pergunta que
     * `ElementEligibility::appliesTo`, com a resposta «porquê não».
     *
     * Com mais do que um motivo (entrou depois E tinha uma janela de não frequência), diz-se o da
     * inscrição primeiro: é o que o professor reconhece na grelha.
     *
     * @param  iterable<array{from: string, until: ?string}>  $nonAttendanceWindows  as janelas de não frequência DESTA inscrição, com datas `Y-m-d`
     */
    public static function forDates(
        DateTimeInterface $enrolledOn,
        ?DateTimeInterface $leftOn,
        iterable $nonAttendanceWindows,
        DateTimeInterface $appliedOn,
    ): ?self {
        return self::ofEnrolment($enrolledOn, $leftOn, $appliedOn)
            ?? (ElementEligibility::wasAttendingOn($nonAttendanceWindows, $appliedOn->format('Y-m-d')) ? null : self::NotAttending);
    }

    /**
     * Quando JÁ SE SABE que o elemento não se aplica pelas datas (o motor disse
     * `not_applicable_to_enrollment`): se a inscrição cobre a data, foi a frequência que o excluiu.
     * Não precisa das janelas — e por isso não as lê.
     */
    public static function ofExcludedByDates(DateTimeInterface $enrolledOn, ?DateTimeInterface $leftOn, DateTimeInterface $appliedOn): self
    {
        return self::ofEnrolment($enrolledOn, $leftOn, $appliedOn) ?? self::NotAttending;
    }

    /** O motivo de uma célula que o professor marcou. */
    public static function ofState(ResultState $state): ?self
    {
        return $state === ResultState::NotApplicable ? self::Teacher : null;
    }

    private static function ofEnrolment(DateTimeInterface $enrolledOn, ?DateTimeInterface $leftOn, DateTimeInterface $appliedOn): ?self
    {
        if ($enrolledOn > $appliedOn) {
            return self::LateEntry;
        }

        if ($leftOn !== null && $leftOn < $appliedOn) {
            return self::Left;
        }

        return null;
    }

    /** O motivo, em palavras do professor: «entrou depois». */
    public function detail(): string
    {
        return match ($this) {
            self::LateEntry => 'entrou depois',
            self::Left => 'já tinha saído',
            self::NotAttending => 'não frequentava a disciplina',
            self::Teacher => 'marcado pelo professor',
        };
    }

    /** «Não aplicável — entrou depois». */
    public function label(): string
    {
        return self::LABEL.' — '.$this->detail();
    }

    /** O rótulo de um motivo que chega como texto (payload, fotografia); sem motivo conhecido, só «Não aplicável». */
    public static function labelFor(?string $reason): string
    {
        return self::tryFrom((string) $reason)?->label() ?? self::LABEL;
    }
}
