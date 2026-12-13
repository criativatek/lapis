<?php

namespace App\Models;

/**
 * The five groups every place that chooses or reads a measure is organised
 * by (contributo 3 de validação experimental, 2026-12-13).
 *
 * Under the Portuguese regime they are, in order: the universal measures
 * (artigo 8.º), the selective measures (artigo 9.º), the additional measures
 * (artigo 10.º), the adaptations to the assessment process (artigo 28.º) and
 * — with no article, because none names them — the other accommodations and
 * teaching strategies a teacher records. The LABELS, with their articles, are
 * the framework's (InterventionLegalFramework::groupLabel()): this enum only
 * fixes the identity and the order, and stores nothing — the group of a record
 * is always derived from its stored level and codes, never persisted.
 */
enum MeasureGroup: string
{
    case Universal = 'universal';
    case Selective = 'selective';
    case Additional = 'additional';
    case Assessment = 'assessment';
    case Other = 'other';

    public static function forLevel(SupportMeasureLevel $level): self
    {
        return match ($level) {
            SupportMeasureLevel::Universal => self::Universal,
            SupportMeasureLevel::Selective => self::Selective,
            SupportMeasureLevel::Additional => self::Additional,
        };
    }

    /** The label with no jurisdiction: what a framework without a legal taxonomy shows. */
    public function neutralLabel(): string
    {
        return match ($this) {
            self::Universal => __('Medidas universais'),
            self::Selective => __('Medidas seletivas'),
            self::Additional => __('Medidas adicionais'),
            self::Assessment => __('Adaptações ao processo de avaliação'),
            self::Other => __('Outras acomodações e estratégias pedagógicas'),
        };
    }
}
