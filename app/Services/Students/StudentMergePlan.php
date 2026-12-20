<?php

namespace App\Services\Students;

/**
 * O QUE UNIR DOIS REGISTOS FARIA, decidido por PlanStudentMerge e lido de duas maneiras: o ecrã
 * de revisão mostra-o, e MergeStudents executa-o (depois de o recalcular e de comparar a
 * `signature` com a que o utilizador reviu).
 *
 * Não leva texto escrito por pessoas, só ids, contagens e frases fechadas; os nomes só aparecem
 * nos cartões (`kept`, `absorbed`), que o ecrã mostra a quem pode unir.
 */
final readonly class StudentMergePlan
{
    /**
     * @param  array<string, mixed>  $kept  o cartão do registo que fica
     * @param  array<string, mixed>  $absorbed  o cartão do registo absorvido
     * @param  array<string, mixed>  $identity  o que acontece à identificação
     * @param  list<string>  $blockers  o que impede: enquanto houver, não se une
     * @param  list<string>  $attention  o que pede atenção, sem impedir
     * @param  list<string>  $notes  o que acontece, dito por palavras
     * @param  list<int>  $removedEnrollmentIds  as inscrições vazias que saem
     * @param  list<array{keep: int, drop: int}>  $sessionPairs  participantes de sessão em duplicado
     * @param  array<string, int>  $moved  tabela → quantas linhas passam
     * @param  'none'|'move'|'merge'  $profile
     */
    public function __construct(
        public int $keptId,
        public int $absorbedId,
        public array $kept,
        public array $absorbed,
        public array $identity,
        public array $blockers,
        public array $attention,
        public array $notes,
        public array $removedEnrollmentIds,
        public array $sessionPairs,
        public array $moved,
        public string $profile,
        public string $suggestedName,
        public string $signature,
    ) {}

    public function isBlocked(): bool
    {
        return $this->blockers !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kept' => $this->kept,
            'absorbed' => $this->absorbed,
            'identity' => $this->identity,
            'blockers' => $this->blockers,
            'attention' => $this->attention,
            'notes' => $this->notes,
            // O que passa do registo absorvido para o que fica, por tipo de dado (só contagens).
            'moved' => $this->moved,
            'suggestedName' => $this->suggestedName,
            'signature' => $this->signature,
        ];
    }
}
