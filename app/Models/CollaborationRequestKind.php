<?php

namespace App\Models;

/**
 * O tipo de um pedido de colaboração (E14). Vocabulário curto e GERAL: serve a
 * articulação entre quaisquer profissionais, não só a Educação Especial. Nenhum tipo é
 * um procedimento legal: um pedido de «apreciação de necessidades pedagógicas» NÃO é o
 * procedimento de identificação da necessidade de medidas previsto na lei.
 */
enum CollaborationRequestKind: string
{
    case Observation = 'observation';
    case Consultation = 'consultation';
    case Support = 'support';
    case Collaboration = 'collaboration';
    case NeedsAppraisal = 'needs_appraisal';
    case AssessmentAdaptations = 'assessment_adaptations';

    public function label(): string
    {
        return match ($this) {
            self::Observation => __('Observação'),
            self::Consultation => __('Consultoria'),
            self::Support => __('Apoio'),
            self::Collaboration => __('Colaboração'),
            self::NeedsAppraisal => __('Apreciação de necessidades pedagógicas'),
            self::AssessmentAdaptations => __('Articulação para aplicação de adaptações à avaliação'),
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $case): array => ['value' => $case->value, 'label' => $case->label()], self::cases());
    }
}
