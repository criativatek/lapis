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
    /** Um registo anterior à consolidação histórica, ao qual só se acrescentou o cabeçalho. */
    case LegacyConversion = 'legacy_conversion';

    public function label(): string
    {
        return match ($this) {
            self::EvaluationSheet => 'Pauta guardada',
            self::InovarExport => 'Grelha do Inovar',
            self::InterimAssessment => 'Avaliação intercalar',
            self::ClassificationPublish => 'Classificações publicadas',
            self::LegacyConversion => 'Histórico anterior à consolidação',
        };
    }

    public function isLegacy(): bool
    {
        return $this === self::LegacyConversion;
    }
}
