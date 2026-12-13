<?php

namespace App\Support\Interventions;

use App\Models\CatalogueFamily;
use App\Models\EvaluationAdaptationCode;
use App\Models\InterventionContext;
use App\Models\InterventionType;
use App\Models\LegalMappingMode;
use App\Models\MeasureGroup;
use App\Models\SupportMeasureCode;

/**
 * THE CHOICE OF A MEASURE, ORGANISED IN FIVE GROUPS (contributo 3, 2026-12-13).
 *
 * Two things live here, and both are READINGS of a framework — nothing is
 * stored:
 *
 *  - where a pedagogical type sits among the five groups, with the legal
 *    reference that puts it there (`forType()`), added to every row of
 *    InterventionType::catalogue();
 *  - the ENTRIES for what the law names but no pedagogical type stands for
 *    («A frequência do ano de escolaridade por disciplinas», «As pausas
 *    vigiadas»…) — `entries()`. Without them a teacher reading «art. 10.º,
 *    n.º 4, al. a)» in a report would not find it where measures are chosen.
 *    An entry's value is `measure:<code>` or `adaptation:<code>`; choosing one
 *    records the SAME thing «Adicionar medida» of the Caracterização already
 *    records — type «Outro» stamped with the measure's designation and framed
 *    by hand with that code (CataloguePick). No new code, no second catalogue.
 *
 * The shortcuts (tempo suplementar, leitura de enunciados, sala separada) are
 * a number on the row they point at: the client marks that row, never a copy.
 */
final class MeasureCatalogue
{
    public const MEASURE_PREFIX = 'measure:';

    public const ADAPTATION_PREFIX = 'adaptation:';

    /**
     * The pedagogical types offered as shortcuts, in the order they are shown.
     *
     * @var list<InterventionType>
     */
    public const SHORTCUT_TYPES = [
        InterventionType::ExtraTime,
        InterventionType::StatementReading,
        InterventionType::SeparateRoomAssessment,
    ];

    /**
     * The group, the legal designation, the references and the explanation of
     * one pedagogical type, as `$framework` reads it.
     *
     * A contextual mapping is NOT placed in a legal group: it stays a teaching
     * strategy until the teacher confirms it (see CatalogueFamily), and saying
     * otherwise in the picker would decide it for them.
     *
     * @return array{group: string, group_label: string, group_order: int, subgroup_label: string|null, legal_label: string|null, short_citation: string|null, references: list<array{article: string, number: ?string, subparagraph: ?string, short_citation: string}>, description: string|null, note: string|null, shortcut: int|null}
     */
    public static function forType(InterventionLegalFramework $framework, InterventionType $type): array
    {
        $mapping = $framework->mappingFor($type);
        $group = MeasureGroup::Other;
        $references = [];
        $legalLabel = null;
        $description = null;

        if ($mapping->mode === LegalMappingMode::Direct && $mapping->measure !== null) {
            $level = $framework->levelFor($mapping->measure);
            $reference = $framework->legalReferenceFor($mapping->measure);

            if ($level !== null) {
                $group = MeasureGroup::forLevel($level);
                $references = $reference === null ? [] : [$reference];
                $legalLabel = $framework->measureLabel($mapping->measure);
                $description = MeasureDescriptions::forMeasure($mapping->measure);
            }
        } elseif ($mapping->mode === LegalMappingMode::EvaluationOnly && $mapping->evaluationAdaptation !== null) {
            $references = $framework->adaptationReferencesFor($mapping->evaluationAdaptation);
            $group = $references === [] ? MeasureGroup::Other : MeasureGroup::Assessment;
            $legalLabel = $references === [] ? null : $framework->adaptationLabel($mapping->evaluationAdaptation);
            $description = MeasureDescriptions::forAdaptation($mapping->evaluationAdaptation);
        }

        $shortcut = $framework->hasLegalTaxonomy() ? array_search($type, self::SHORTCUT_TYPES, true) : false;

        return [
            'group' => $group->value,
            'group_label' => $framework->groupLabel($group),
            'group_order' => (int) array_search($group, MeasureGroup::cases(), true),
            'subgroup_label' => self::subgroupLabel($framework, $group, $references),
            'legal_label' => $legalLabel,
            'short_citation' => ($references[0] ?? null)?->shortCitation(),
            'references' => self::referencesPayload($references),
            'description' => $description,
            'note' => $mapping->mode === LegalMappingMode::Contextual && $mapping->measure !== null
                ? self::contextualNote($framework, $mapping->measure)
                : null,
            'shortcut' => $shortcut === false ? null : $shortcut + 1,
        ];
    }

    /**
     * The entries for the measures and adaptations this wording names that no
     * pedagogical type maps onto directly — in the shape of a catalogue row,
     * so the picker draws them like any other.
     *
     * @return list<array<string, mixed>>
     */
    public static function entries(InterventionLegalFramework $framework): array
    {
        if (! $framework->hasLegalTaxonomy()) {
            return [];
        }

        $coveredMeasures = [];
        $coveredAdaptations = [];

        foreach (InterventionType::cases() as $type) {
            $mapping = $framework->mappingFor($type);

            if ($mapping->mode === LegalMappingMode::Direct && $mapping->measure !== null) {
                $coveredMeasures[$mapping->measure->value] = true;
            }

            if ($mapping->mode === LegalMappingMode::EvaluationOnly && $mapping->evaluationAdaptation !== null) {
                $coveredAdaptations[$mapping->evaluationAdaptation->value] = true;
            }
        }

        $entries = [];

        foreach ($framework->supportMeasureLevels() as $level) {
            foreach ($level['measures'] as $measure) {
                if (isset($coveredMeasures[$measure['value']])) {
                    continue;
                }

                $code = SupportMeasureCode::from($measure['value']);
                $entries[] = self::measureEntry($framework, $code);
            }
        }

        foreach ($framework->evaluationAdaptations() as $adaptation) {
            $code = EvaluationAdaptationCode::from($adaptation['value']);

            if (isset($coveredAdaptations[$code->value]) || $code === EvaluationAdaptationCode::Other) {
                continue;
            }

            $entries[] = self::adaptationEntry($framework, $code);
        }

        return $entries;
    }

    /**
     * @return array<string, mixed>
     */
    private static function measureEntry(InterventionLegalFramework $framework, SupportMeasureCode $code): array
    {
        $level = $framework->levelFor($code);
        $reference = $framework->legalReferenceFor($code);
        $group = $level === null ? MeasureGroup::Other : MeasureGroup::forLevel($level);
        $family = CatalogueFamily::LegalMeasure;
        $label = $framework->measureLabel($code);

        return self::row(
            value: self::MEASURE_PREFIX.$code->value,
            kind: 'measure',
            label: $label,
            context: InterventionContext::Learning,
            family: $family,
            mapping: [
                'mode' => LegalMappingMode::Direct->value,
                'level' => $level?->value,
                'level_label' => $level?->label(),
                'measure' => $code->value,
                'measure_label' => $label,
                'evaluation_adaptation' => null,
                'evaluation_adaptation_label' => null,
            ],
            framework: $framework,
            group: $group,
            references: $reference === null ? [] : [$reference],
            description: MeasureDescriptions::forMeasure($code),
            legalLevel: $level?->value,
            legalLevelLabel: $level?->label(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function adaptationEntry(InterventionLegalFramework $framework, EvaluationAdaptationCode $code): array
    {
        $references = $framework->adaptationReferencesFor($code);
        $group = $references === [] ? MeasureGroup::Other : MeasureGroup::Assessment;
        $label = $framework->adaptationLabel($code);

        // No shortcut here: the three shortcut adaptations all have a type of
        // their own, and the shortcut points at that row — never at a copy.
        return self::row(
            value: self::ADAPTATION_PREFIX.$code->value,
            kind: 'adaptation',
            label: $label,
            context: InterventionContext::Evaluation,
            family: CatalogueFamily::EvaluationAdaptation,
            mapping: [
                'mode' => LegalMappingMode::EvaluationOnly->value,
                'level' => null,
                'level_label' => null,
                'measure' => null,
                'measure_label' => null,
                'evaluation_adaptation' => $code->value,
                'evaluation_adaptation_label' => $label,
            ],
            framework: $framework,
            group: $group,
            references: $references,
            description: MeasureDescriptions::forAdaptation($code),
            legalLevel: null,
            legalLevelLabel: null,
        );
    }

    /**
     * @param  array<string, mixed>  $mapping
     * @param  list<LegalReference>  $references
     * @return array<string, mixed>
     */
    private static function row(
        string $value,
        string $kind,
        string $label,
        InterventionContext $context,
        CatalogueFamily $family,
        array $mapping,
        InterventionLegalFramework $framework,
        MeasureGroup $group,
        array $references,
        ?string $description,
        ?string $legalLevel,
        ?string $legalLevelLabel,
    ): array {
        $primary = $references[0] ?? null;

        return [
            'value' => $value,
            'kind' => $kind,
            'label' => $label,
            'context' => $context->value,
            'context_label' => $context->label(),
            'requires_description' => false,
            'family' => $family->value,
            'family_label' => $family->label(),
            'may_carry_measure_level' => $family->mayCarryMeasureLevel(),
            'legal_mapping' => $mapping,
            'presentation' => [
                'family' => $family->value,
                'legal_level' => $legalLevel,
                'legal_level_label' => $legalLevelLabel,
                'legal_framework' => $framework->legalReference(),
                'article' => $primary?->citation(),
                'status' => $primary?->status->value,
                'display_label' => null,
            ],
            'group' => $group->value,
            'group_label' => $framework->groupLabel($group),
            'group_order' => (int) array_search($group, MeasureGroup::cases(), true),
            'subgroup_label' => self::subgroupLabel($framework, $group, $references),
            'legal_label' => $primary === null ? null : $label,
            'short_citation' => $primary?->shortCitation(),
            'references' => self::referencesPayload($references),
            'description' => $description,
            'note' => null,
            'shortcut' => null,
        ];
    }

    /**
     * The list an assessment adaptation belongs to, read off its first
     * reference — the same one that orders it — so the sub-labels follow the
     * legal order and never split a run.
     *
     * @param  list<LegalReference>  $references
     */
    private static function subgroupLabel(InterventionLegalFramework $framework, MeasureGroup $group, array $references): ?string
    {
        if ($group !== MeasureGroup::Assessment || $references === []) {
            return null;
        }

        return $framework->adaptationListLabel($references[0]);
    }

    /**
     * A contextual suggestion stays a teaching strategy until the teacher
     * confirms it, and the legal measure it points at is offered on its own,
     * by name, in its legal group — the two can read the same («Antecipação e
     * reforço das aprendizagens»). The note says where the measure is, so the
     * teacher who means the measure picks it there.
     */
    private static function contextualNote(InterventionLegalFramework $framework, SupportMeasureCode $measure): ?string
    {
        $level = $framework->levelFor($measure);

        if ($level === null) {
            return null;
        }

        $reference = $framework->legalReferenceFor($measure);
        $where = $framework->groupLabel(MeasureGroup::forLevel($level));

        if ($reference?->subparagraph !== null) {
            $where .= ', '.__('alínea').' '.$reference->subparagraph;
        }

        return __('Se for a :measure, escolha-a em :where.', [
            'measure' => mb_strtolower($level->label()),
            'where' => $where,
        ]);
    }

    /**
     * @param  list<LegalReference>  $references
     * @return list<array{article: string, number: ?string, subparagraph: ?string, short_citation: string}>
     */
    private static function referencesPayload(array $references): array
    {
        return array_map(fn (LegalReference $reference): array => [
            ...$reference->parts(),
            'short_citation' => $reference->shortCitation(),
        ], $references);
    }
}
