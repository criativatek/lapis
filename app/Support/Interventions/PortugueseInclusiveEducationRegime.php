<?php

namespace App\Support\Interventions;

use App\Models\CatalogueFamily;
use App\Models\EvaluationAdaptationCode;
use App\Models\InterventionType;
use App\Models\LegalMappingMode;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use Carbon\CarbonInterface;

/**
 * What every wording of the Portuguese inclusive-education regime has in
 * common — Decreto-Lei n.º 54/2018 is ONE diploma that was amended, and each
 * subclass is the text of its articles during one period.
 *
 * The shared part is mechanics: the period arithmetic, the family a mapping
 * implies, and the payload the UI reads. The JURIDICAL part — which measures a
 * version names, at which level, in which article and with which designation —
 * lives in exactly one place per version, its `measures()` table, and
 * `levelFor()`, `legalReferenceFor()` and the dropdown payload are all derived
 * from it. That is what stops the level a form offers, the level the server
 * validates and the citation a report prints from being three copies that can
 * drift.
 */
abstract class PortugueseInclusiveEducationRegime implements InterventionLegalFramework
{
    /**
     * Every measure this version names (or names as revoked), keyed by the
     * measure's stable code.
     *
     * `level` is null for a measure this version no longer places — the
     * reference then says why (revoked, reclassified). A code that is absent
     * from the table was never named by this version at all.
     *
     * @return array<string, array{level: SupportMeasureLevel|null, reference: LegalReference, label?: string}>
     */
    abstract protected function measures(): array;

    public function title(): string
    {
        return __('Regime jurídico da educação inclusiva');
    }

    public function jurisdiction(): string
    {
        return 'PT';
    }

    public function hasLegalTaxonomy(): bool
    {
        return true;
    }

    /**
     * Real effective dates, never a blanket `true`: a record dated outside this
     * version's window resolves to ANOTHER version (or to none), and framing it
     * under this one would be a retroactive — or premature — reinterpretation.
     */
    public function coversDate(CarbonInterface $date): bool
    {
        return ValidityWindow::covers($this->validFrom(), $this->validUntil(), $date);
    }

    /**
     * A Direct mapping means the type IS a named measure, so it is a legal
     * measure. Contextual does NOT: «Apoio em pequeno grupo» is good teaching
     * that a teacher may or may not have mobilised as a measure, and calling it
     * one before the teacher confirms would be the app deciding a legal fact.
     */
    public function familyFor(InterventionType $type): CatalogueFamily
    {
        return match ($this->mappingFor($type)->mode) {
            LegalMappingMode::Direct => CatalogueFamily::LegalMeasure,
            LegalMappingMode::EvaluationOnly => CatalogueFamily::EvaluationAdaptation,
            LegalMappingMode::Contextual,
            LegalMappingMode::None => CatalogueFamily::PedagogicalStrategy,
        };
    }

    public function levelFor(SupportMeasureCode $measure): ?SupportMeasureLevel
    {
        return $this->measures()[$measure->value]['level'] ?? null;
    }

    public function legalReferenceFor(SupportMeasureCode $measure): ?LegalReference
    {
        return $this->measures()[$measure->value]['reference'] ?? null;
    }

    public function measureLabel(SupportMeasureCode $measure): string
    {
        return $this->measures()[$measure->value]['label'] ?? $measure->label();
    }

    /**
     * A mapping that proposes `$measure`, at the level THIS version gives it.
     * Only built for measures the version places, so the level is never a
     * guess.
     */
    protected function direct(SupportMeasureCode $measure): LegalMapping
    {
        return LegalMapping::direct($measure, $this->placed($measure));
    }

    protected function contextual(SupportMeasureCode $measure): LegalMapping
    {
        return LegalMapping::contextual($measure, $this->placed($measure));
    }

    private function placed(SupportMeasureCode $measure): SupportMeasureLevel
    {
        return $this->levelFor($measure)
            ?? throw new \LogicException("A versão {$this->code()} não coloca a medida {$measure->value} em nenhum nível.");
    }

    /**
     * Only measures this version still names are offered. A revoked or
     * superseded one keeps resolving for history — legalReferenceFor() still
     * answers for it — but never appears in a dropdown again.
     *
     * @return array<int, array{value: string, label: string, measures: array<int, array{value: string, label: string, article: string, citation: string, designation: string}>}>
     */
    public function supportMeasureLevels(): array
    {
        return array_map(function (SupportMeasureLevel $level) {
            $measures = array_values(array_filter(
                SupportMeasureCode::cases(),
                fn (SupportMeasureCode $measure) => $this->levelFor($measure) === $level
                    && ($this->legalReferenceFor($measure)?->status->isSelectable() ?? false),
            ));

            return [
                'value' => $level->value,
                'label' => $level->label(),
                'measures' => array_map(function (SupportMeasureCode $measure) {
                    $reference = $this->legalReferenceFor($measure);

                    return [
                        'value' => $measure->value,
                        'label' => $this->measureLabel($measure),
                        'article' => $reference->article ?? '',
                        'citation' => $reference?->citation() ?? '',
                        'designation' => $reference->designation ?? '',
                    ];
                }, $measures),
            ];
        }, SupportMeasureLevel::cases());
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function evaluationAdaptations(): array
    {
        return array_map(
            fn (EvaluationAdaptationCode $code) => ['value' => $code->value, 'label' => $code->label()],
            EvaluationAdaptationCode::cases(),
        );
    }
}
