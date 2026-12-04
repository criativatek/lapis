<?php

namespace App\Models;

/**
 * Que fluxo, já existente, confirmou o momento. Não há uma operação de
 * consolidação à parte (product-direction §3.2.5).
 */
enum AssessmentMomentOrigin: string
{
    case EvaluationSheet = 'evaluation_sheet';
    case InovarExport = 'inovar_export';
    case InterimAssessment = 'interim_assessment';
    case ClassificationPublish = 'classification_publish';

    public function label(): string
    {
        return match ($this) {
            self::EvaluationSheet => 'Pauta guardada',
            self::InovarExport => 'Grelha do Inovar',
            self::InterimAssessment => 'Avaliação intercalar',
            self::ClassificationPublish => 'Classificações publicadas',
        };
    }
}
