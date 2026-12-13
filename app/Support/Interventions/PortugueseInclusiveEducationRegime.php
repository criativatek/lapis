<?php

namespace App\Support\Interventions;

use App\Models\CatalogueFamily;
use App\Models\EvaluationAdaptationCode;
use App\Models\InterventionType;
use App\Models\LegalMappingMode;
use App\Models\MeasureGroup;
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

    /**
     * Every adaptation to the assessment process this version names in its
     * artigo 28.º, keyed by the adaptation's stable code, IN THE ORDER THE
     * ARTICLE PRINTS THEM (n.º 2, then the secondary-school lists of n.os 5
     * and 6). `references` holds every alínea that names it — the first is the
     * one shown; the others are found by a search. `label`, when present, is
     * the name this wording gives it on screen.
     *
     * A code absent from the table is not named by this wording: it is either
     * one of the catalogue's practical options with no legal reference (the
     * fifth group), or an alínea another wording introduced.
     *
     * @return array<string, array{references: non-empty-list<LegalReference>, label?: string}>
     */
    abstract protected function adaptations(): array;

    /**
     * The adaptations of the catalogue no wording of the law names: practical
     * options teachers use, kept in the fifth group with no article of their
     * own. Never given one here.
     *
     * @var list<EvaluationAdaptationCode>
     */
    public const PRACTICAL_ADAPTATIONS = [
        EvaluationAdaptationCode::TestReading,
        EvaluationAdaptationCode::InstructionComprehensionSupport,
        EvaluationAdaptationCode::SimplifiedWording,
        EvaluationAdaptationCode::ResponseFormatAdaptation,
        EvaluationAdaptationCode::InstrumentAdaptation,
        EvaluationAdaptationCode::DirectAnswerQuestions,
        EvaluationAdaptationCode::Other,
    ];

    /**
     * The three adaptations teachers use most (contributo 3): offered as
     * shortcuts at the top of the choice. A shortcut marks the SAME catalogue
     * option — nothing is duplicated in the data.
     *
     * @var list<EvaluationAdaptationCode>
     */
    public const SHORTCUT_ADAPTATIONS = [
        EvaluationAdaptationCode::ExtraTime,
        EvaluationAdaptationCode::StatementReading,
        EvaluationAdaptationCode::SeparateRoom,
    ];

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

    public function adaptationReferencesFor(EvaluationAdaptationCode $adaptation): array
    {
        return $this->adaptations()[$adaptation->value]['references'] ?? [];
    }

    public function adaptationLabel(EvaluationAdaptationCode $adaptation): string
    {
        return $this->adaptations()[$adaptation->value]['label'] ?? $adaptation->label();
    }

    public function groupLabel(MeasureGroup $group): string
    {
        return match ($group) {
            MeasureGroup::Universal => __('Medidas universais — artigo 8.º'),
            MeasureGroup::Selective => __('Medidas seletivas — artigo 9.º'),
            MeasureGroup::Additional => __('Medidas adicionais — artigo 10.º'),
            MeasureGroup::Assessment => __('Adaptações ao processo de avaliação — artigo 28.º'),
            MeasureGroup::Other => __('Outras acomodações e estratégias pedagógicas'),
        };
    }

    /**
     * O artigo 28.º tem três listas, nas duas redações: o n.º 2, para todas as crianças e jovens, e os n.os 5 e 6,
     * próprios do ensino secundário (avaliação externa). As alíneas novas de 2027 cabem nas mesmas listas (n.º 2, k)
     * e l); n.º 6, e) e f)), por isso os rótulos servem às duas.
     */
    public function adaptationListLabel(LegalReference $reference): ?string
    {
        if ($reference->article !== '28.º') {
            return null;
        }

        if ($reference->number === '2') {
            return __('Avaliação interna e externa (n.º 2)');
        }

        if (in_array($reference->number, ['5', '6'], true)) {
            return __('Ensino secundário — avaliação externa (n.os 5 e 6)');
        }

        return null;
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
                'group' => MeasureGroup::forLevel($level)->value,
                'group_label' => $this->groupLabel(MeasureGroup::forLevel($level)),
                'measures' => array_map(function (SupportMeasureCode $measure) {
                    $reference = $this->legalReferenceFor($measure);

                    return [
                        'value' => $measure->value,
                        'label' => $this->measureLabel($measure),
                        'article' => $reference->article ?? '',
                        'citation' => $reference?->citation() ?? '',
                        'short_citation' => $reference?->shortCitation() ?? '',
                        'designation' => $reference->designation ?? '',
                        'description' => MeasureDescriptions::forMeasure($measure),
                    ];
                }, $measures),
            ];
        }, SupportMeasureLevel::cases());
    }

    /**
     * The adaptations this wording offers: first those its artigo 28.º names,
     * in the article's order, then the practical options with no legal
     * reference. One named only by ANOTHER wording is not offered here (a
     * record that holds it keeps reading it, through adaptationReferencesFor()
     * of its own wording).
     *
     * @return list<array{value: string, label: string, group: string, group_label: string, citation: string|null, short_citation: string|null, designation: string|null, description: string|null, references: list<array{article: string, number: ?string, subparagraph: ?string, short_citation: string}>, shortcut: int|null}>
     */
    public function evaluationAdaptations(): array
    {
        $legal = array_map(EvaluationAdaptationCode::from(...), array_keys($this->adaptations()));

        return array_map(function (EvaluationAdaptationCode $code): array {
            $references = $this->adaptationReferencesFor($code);
            $primary = $references[0] ?? null;
            $group = $primary === null ? MeasureGroup::Other : MeasureGroup::Assessment;
            $shortcut = array_search($code, self::SHORTCUT_ADAPTATIONS, true);

            return [
                'value' => $code->value,
                'label' => $this->adaptationLabel($code),
                'group' => $group->value,
                'group_label' => $this->groupLabel($group),
                'citation' => $primary?->citation(),
                'short_citation' => $primary?->shortCitation(),
                'designation' => $primary?->designation,
                'description' => MeasureDescriptions::forAdaptation($code),
                'references' => array_map(fn (LegalReference $reference): array => [
                    ...$reference->parts(),
                    'short_citation' => $reference->shortCitation(),
                ], $references),
                'shortcut' => $shortcut === false ? null : $shortcut + 1,
            ];
        }, [...$legal, ...self::PRACTICAL_ADAPTATIONS]);
    }
}
