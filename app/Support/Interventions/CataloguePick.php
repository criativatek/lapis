<?php

namespace App\Support\Interventions;

use App\Models\EvaluationAdaptationCode;
use App\Models\InterventionType;
use App\Models\SupportMeasureCode;

/**
 * One choice made in the measure picker: a pedagogical type, or an entry for a
 * measure or adaptation no type stands for (MeasureCatalogue::entries()).
 *
 * An entry is recorded exactly as «Adicionar medida» of the Caracterização has
 * always recorded a measure with no type of its own: type «Outro», the
 * designation stamped as the type label, and the measure (or adaptation)
 * framed by hand. Nothing new is stored and no code is invented.
 */
final readonly class CataloguePick
{
    private function __construct(
        public InterventionType $type,
        public ?SupportMeasureCode $measure = null,
        public ?EvaluationAdaptationCode $adaptation = null,
    ) {}

    public static function tryFrom(mixed $value): ?self
    {
        if (! is_string($value)) {
            return null;
        }

        if (str_starts_with($value, MeasureCatalogue::MEASURE_PREFIX)) {
            $measure = SupportMeasureCode::tryFrom(substr($value, strlen(MeasureCatalogue::MEASURE_PREFIX)));

            return $measure === null ? null : new self(InterventionType::Other, measure: $measure);
        }

        if (str_starts_with($value, MeasureCatalogue::ADAPTATION_PREFIX)) {
            $adaptation = EvaluationAdaptationCode::tryFrom(substr($value, strlen(MeasureCatalogue::ADAPTATION_PREFIX)));

            return $adaptation === null || $adaptation === EvaluationAdaptationCode::Other
                ? null
                : new self(InterventionType::Other, adaptation: $adaptation);
        }

        $type = InterventionType::tryFrom($value);

        return $type === null ? null : new self($type);
    }

    public static function from(string $value): self
    {
        return self::tryFrom($value) ?? throw new \ValueError("Escolha desconhecida no catálogo: {$value}");
    }

    /** An entry for a legal measure or an adaptation, not a pedagogical type. */
    public function isEntry(): bool
    {
        return $this->measure !== null || $this->adaptation !== null;
    }

    /** The designation stamped on the record: the type's, or the entry's in this wording. */
    public function label(InterventionLegalFramework $framework): string
    {
        return match (true) {
            $this->measure !== null => $framework->measureLabel($this->measure),
            $this->adaptation !== null => $framework->adaptationLabel($this->adaptation),
            default => $this->type->label(),
        };
    }

    /**
     * Whether `$framework` offers this entry — a measure it places at a level,
     * or an adaptation it names or keeps as a practical option. A type is
     * always offered.
     */
    public function isOfferedBy(InterventionLegalFramework $framework): bool
    {
        if ($this->measure !== null) {
            return $framework->hasLegalTaxonomy()
                && $framework->levelFor($this->measure) !== null
                && ($framework->legalReferenceFor($this->measure)?->status->isSelectable() ?? false);
        }

        if ($this->adaptation !== null) {
            return $framework->hasLegalTaxonomy()
                && ($framework->adaptationReferencesFor($this->adaptation) !== []
                    || in_array($this->adaptation, PortugueseInclusiveEducationRegime::PRACTICAL_ADAPTATIONS, true));
        }

        return true;
    }
}
