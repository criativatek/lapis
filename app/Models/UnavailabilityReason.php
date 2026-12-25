<?php

namespace App\Models;

/**
 * Porque é que o equipamento não estava disponível (EvidenceKind::EquipmentUnavailable). Todos
 * os motivos são não imputáveis ao aluno: este registo nunca é um incumprimento.
 */
enum UnavailabilityReason: string
{
    case Broken = 'broken';
    case NotAssigned = 'not_assigned';
    case Technical = 'technical';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Broken => __('Avariado'),
            self::NotAssigned => __('Ainda não atribuído'),
            self::Technical => __('Dificuldade técnica'),
            self::Other => __('Outra situação não imputável ao aluno'),
        };
    }

    /**
     * O motivo dentro de uma frase, em minúsculas: «… não estava disponível (avariado).».
     */
    public function phrase(): string
    {
        return match ($this) {
            self::Broken => 'avariado',
            self::NotAssigned => 'ainda não atribuído',
            self::Technical => 'dificuldade técnica',
            self::Other => 'outra situação não imputável ao aluno',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $reason): array => ['value' => $reason->value, 'label' => $reason->label()], self::cases());
    }
}
