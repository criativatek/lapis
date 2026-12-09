<?php

namespace App\Support\Interventions;

/**
 * Whether a measure is still named by the version of the law that cites it.
 *
 * A measure is never deleted from the catalogue when a diploma revokes it:
 * interventions recorded under it are history, and history must keep resolving
 * to a label and a citation. Revoking it here stops it being OFFERED, without
 * touching a single stored row.
 */
enum LegalReferenceStatus: string
{
    /** Named and in force in this version. */
    case Active = 'active';

    /** Revoked by this version — still readable, no longer offered. */
    case Revoked = 'revoked';

    /**
     * Replaced by another measure in this version. `supersededBy` on the
     * reference says by which, so a report can explain the continuity rather
     * than showing a gap.
     */
    case Superseded = 'superseded';

    /**
     * Still in the diploma, but no longer as a measure: the 2027 wording keeps
     * «a diferenciação pedagógica» as the foundation of the universal measures
     * (article 8.º, n.º 3) instead of listing it among them. Not a revocation —
     * the practice stands — and not a replacement by another measure.
     */
    case Reclassified = 'reclassified';

    public function label(): string
    {
        return match ($this) {
            self::Active => __('Em vigor'),
            self::Revoked => __('Revogada'),
            self::Superseded => __('Substituída'),
            self::Reclassified => __('Deixou de ser uma medida'),
        };
    }

    /** Whether a teacher may still choose this measure today. */
    public function isSelectable(): bool
    {
        return $this === self::Active;
    }
}
