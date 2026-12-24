<?php

namespace App\Services\HigherEducation\StudentList;

/**
 * Decisão explícita do docente sobre uma linha. Mais do que uma marcada ao
 * mesmo tempo é incoerente e a linha continua pendente.
 */
final readonly class RowDecision
{
    public function __construct(
        /** Associar à ficha existente (associação pendente ou duplicado possível com ficha). */
        public bool $confirmAssociation = false,
        /** «É outra pessoa»: inscrição nova apesar do duplicado possível. */
        public bool $isOtherPerson = false,
        /** «É o mesmo estudante já inscrito»: nada a fazer. */
        public bool $isSameEnrolled = false,
    ) {}

    /** @param  array<string, mixed>  $input  Chaves confirm_association, is_other_person, is_same_enrolled. */
    public static function fromArray(array $input): self
    {
        return new self(
            confirmAssociation: filter_var($input['confirm_association'] ?? false, FILTER_VALIDATE_BOOLEAN),
            isOtherPerson: filter_var($input['is_other_person'] ?? false, FILTER_VALIDATE_BOOLEAN),
            isSameEnrolled: filter_var($input['is_same_enrolled'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );
    }

    public function isAmbiguous(): bool
    {
        return count(array_filter([$this->confirmAssociation, $this->isOtherPerson, $this->isSameEnrolled])) > 1;
    }
}
