<?php

namespace App\Models;

/**
 * The severity grade of a disciplinary occurrence (EvidenceKind::Incident) —
 * G2 through G6. G1 ("Comportamento meritório") is a positive-behaviour
 * EvidenceKind of its own, not a severity level here.
 *
 * TWO READINGS OF G2 (desenho técnico da advertência, §1.2). The value never
 * changes; only how it reads. A record carries the scheme it was written under
 * (`evidence_records.severity_scheme`):
 * - null → the 2026-08 scheme: «Advertência / Falta de material (G2)» — every
 *   G2 written before this version keeps it, with no reclassification;
 * - '2026-12' → «Advertência (G2)»: the warning is a consequence, the facts
 *   (lateness, missing material…) are records of their own.
 * G3–G6 read the same in both. Logic compares the VALUE, never the label.
 */
enum DisciplinarySeverity: string
{
    case Grade2 = 'g2';
    case Grade3 = 'g3';
    case Grade4 = 'g4';
    case Grade5 = 'g5';
    case Grade6 = 'g6';

    /** The scheme every incident written from this version on carries. */
    public const string CURRENT_SCHEME = '2026-12';

    /**
     * The label a NEW record reads with (the form's options). For a stored
     * record, use EvidenceRecord::severityLabel(), which knows its scheme.
     */
    public function label(): string
    {
        return $this->labelFor(self::CURRENT_SCHEME);
    }

    public function labelFor(?string $scheme): string
    {
        return match ($this) {
            self::Grade2 => $scheme === null
                ? __('Advertência / Falta de material (G2)')
                : __('Advertência (G2)'),
            self::Grade3 => __('Perturbação ligeira da aula (G3)'),
            self::Grade4 => __('Indisciplina / Falta de respeito (G4)'),
            self::Grade5 => __('Infração grave (G5)'),
            self::Grade6 => __('Infração muito grave (G6)'),
        };
    }
}
