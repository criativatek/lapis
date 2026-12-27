<?php

namespace App\Services\HigherEducation\StudentList;

final readonly class ClassifiedRow
{
    /**
     * @param  string|null  $number  Exatamente como escrito (aparado); null se vazio.
     * @param  list<int>  $relatedLines  Outras linhas da lista envolvidas (conflito, repetição, duplicado).
     * @param  list<string>  $warnings  Avisos que não mudam a categoria (p. ex. «012» vs «12»).
     * @param  bool  $unambiguousAssociation  Ficha pendente cujo número identifica UMA só ficha da instituição: pode
     *                                        entrar na confirmação coletiva. Entra na impressão digital, para que
     *                                        uma mudança de inequivocidade desde a pré-visualização seja recusada.
     * @param  int|null  $sameRecordAsLine  Outra linha da lista aponta para a mesma ficha e representa o estudante:
     *                                      esta pode declarar-se «o mesmo» dessa linha.
     * @param  bool  $mayUseRecord  Só com `$sameRecordAsLine`: a outra linha cria ficha nova, por isso a ficha
     *                              existente continua livre para esta.
     * @param  bool  $requiresNewRecordChoice  Há uma ficha com este número que o docente não pode usar: a ficha nova
     *                                         só se cria com escolha explícita.
     */
    public function __construct(
        public int $lineNumber,
        public string $name,
        public ?string $number,
        public RowCategory $category,
        public string $reason,
        public EnrollmentAction $action,
        public array $relatedLines = [],
        public ?RowMatch $match = null,
        public array $warnings = [],
        public bool $unambiguousAssociation = false,
        public ?int $sameRecordAsLine = null,
        public bool $mayUseRecord = false,
        public bool $requiresNewRecordChoice = false,
        /** A inscrição anulada desta unidade a que a linha diz respeito: pode repor-se. */
        public ?string $annulledEnrollment = null,
    ) {}

    public function needsDecision(): bool
    {
        return $this->action === EnrollmentAction::PendingDecision;
    }

    public function countsToEnroll(): bool
    {
        return $this->action === EnrollmentAction::CreateStudent || $this->action === EnrollmentAction::AssociateExisting;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'line_number' => $this->lineNumber,
            'name' => $this->name,
            'number' => $this->number,
            'category' => $this->category->value,
            'reason' => $this->reason,
            'action' => $this->action->value,
            'needs_decision' => $this->needsDecision(),
            'related_lines' => $this->relatedLines,
            'match' => $this->match?->toArray(),
            'warnings' => $this->warnings,
            'unambiguous_association' => $this->unambiguousAssociation,
            'same_record_as_line' => $this->sameRecordAsLine,
            'may_use_record' => $this->mayUseRecord,
            'requires_new_record_choice' => $this->requiresNewRecordChoice,
            'annulled_enrollment' => $this->annulledEnrollment,
        ];
    }
}
