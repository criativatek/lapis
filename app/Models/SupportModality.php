<?php

namespace App\Models;

/**
 * A modalidade de um apoio do horário (E13, EE08): lista fechada e curta. Os
 * valores são estáveis (estão na CHECK da tabela e no backup); o rótulo é o que
 * o professor lê.
 */
enum SupportModality: string
{
    case IndividualSupport = 'individual_support';
    case GroupSupport = 'group_support';
    case InClassIntervention = 'in_class_intervention';
    case ProfessionalCollaboration = 'professional_collaboration';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::IndividualSupport => 'Apoio individual',
            self::GroupSupport => 'Apoio em grupo',
            self::InClassIntervention => 'Intervenção em contexto de sala',
            self::ProfessionalCollaboration => 'Sessão de colaboração entre profissionais',
            self::Other => 'Outra',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $modality): string => $modality->value, self::cases());
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $modality): array => ['value' => $modality->value, 'label' => $modality->label()], self::cases());
    }
}
