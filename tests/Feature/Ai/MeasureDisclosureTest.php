<?php

namespace Tests\Feature\Ai;

use App\Models\EvaluationAdaptationCode;
use App\Models\InterventionPurpose;
use App\Models\InterventionType;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Services\Interventions\Ai\InterventionStrategySuggester;
use App\Services\Progress\Ai\FollowupContext;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Privacy\FreeTextGuard;
use App\Support\Privacy\MeasureDisclosure;
use App\Support\Privacy\Pseudonyms;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * EVERY ITEM OF EVERY CATALOGUE IS CLASSIFIED — «GENERALISE» WITH A LABEL, OR
 * «WITHHOLD» — AND AN ITEM NOBODY CLASSIFIED FAILS HERE.
 *
 * The classification is `MeasureDisclosure`'s constants, written by hand and not
 * derived from the catalogue (a rule that read the catalogue would pass for any
 * catalogue). This file compares those lists with the enums in both directions,
 * walks the whole catalogue through the two contexts that mention measures, and
 * asserts that nothing leaves except the closed vocabulary: a withheld item
 * leaves no trace at all, not even a count (`AiReservedMeasuresEquivalenceTest`
 * proves that the whole request is the same with and without it).
 */
class MeasureDisclosureTest extends TestCase
{
    private const SECRET_INTERVENTION_FIELDS = ['objective' => 'OBJETIVO-SECRETO', 'title' => 'TITULO-SECRETO'];

    // ------------------------------------------------------------ the lists

    #[Test]
    public function every_catalogue_item_is_classified_and_nothing_else_is(): void
    {
        $catalogues = MeasureDisclosure::catalogues();

        $maps = [
            'types' => MeasureDisclosure::TYPES,
            'measures' => MeasureDisclosure::MEASURES,
            'adaptations' => MeasureDisclosure::ADAPTATIONS,
            'evidence_kinds' => MeasureDisclosure::EVIDENCE_KINDS,
        ];

        foreach ($maps as $name => $map) {
            $codes = $catalogues[$name];
            $classified = array_keys($map);

            sort($codes);
            sort($classified);

            $this->assertSame(
                $codes,
                $classified,
                "A catalogue item of «{$name}» is unclassified, or the classification names one that no longer exists. "
                .'Decide, in MeasureDisclosure: a generic label, or null (withheld).',
            );
        }
    }

    #[Test]
    public function a_generalised_label_belongs_to_the_closed_vocabulary(): void
    {
        foreach ([MeasureDisclosure::TYPES, MeasureDisclosure::MEASURES, MeasureDisclosure::ADAPTATIONS] as $map) {
            foreach ($map as $code => $label) {
                if ($label !== null) {
                    $this->assertTrue(MeasureDisclosure::isVocabulary($label), "«{$code}» is generalised to «{$label}», which is not in the vocabulary.");
                }
            }
        }
    }

    #[Test]
    public function the_vocabulary_says_nothing_a_special_category_would(): void
    {
        $guard = new FreeTextGuard;

        foreach (MeasureDisclosure::vocabulary() as $label) {
            $this->assertNull($guard->firstSensitiveTerm($label), "«{$label}» would be refused as a special-category term.");

            // And never the designation of a withheld item.
            foreach (MeasureDisclosure::withheldDesignations() as $designation) {
                $this->assertNotSame(mb_strtolower($designation), mb_strtolower($label));
            }
        }
    }

    /**
     * The decisions that matter, pinned one by one so that changing one is a
     * visible act in review rather than an edit of a list.
     */
    #[Test]
    public function the_decisions_that_matter_are_pinned(): void
    {
        $withheld = [
            InterventionType::PsychopedagogicalSupport,
            InterventionType::SignificantCurricularAdaptation,
            InterventionType::NonSignificantCurricularAdaptation,
            InterventionType::ExtraTime,
            InterventionType::StatementReading,
            InterventionType::SeparateRoomAssessment,
            InterventionType::ClassificationSupportInstruments,
            InterventionType::AttentionRegulation,
            InterventionType::BehaviourRegulation,
            InterventionType::ClassIntegration,
            InterventionType::Other,
        ];

        foreach ($withheld as $type) {
            $this->assertNull(MeasureDisclosure::forIntervention(['type_code' => $type->value]), $type->value.' must be withheld.');
        }

        $this->assertSame(MeasureDisclosure::SUPPORT, MeasureDisclosure::forIntervention(['type_code' => 'individual_support']));
        $this->assertSame(MeasureDisclosure::LANGUAGE, MeasureDisclosure::forIntervention(['type_code' => 'oral_skills_support']));
        $this->assertSame(MeasureDisclosure::STUDY, MeasureDisclosure::forIntervention(['type_code' => 'time_management_support']));
        $this->assertSame(MeasureDisclosure::DIFFERENTIATION, MeasureDisclosure::forIntervention(['type_code' => 'pedagogical_differentiation']));

        // Every selective and additional measure is withheld; only artigo 8.º is generalised.
        foreach (SupportMeasureCode::cases() as $code) {
            $universal = in_array($code->value, [
                'pedagogical_differentiation', 'curricular_accommodation', 'curricular_enrichment',
                'pro_social_behaviour_promotion', 'academic_focus_small_group',
            ], true);

            $this->assertSame(
                $universal,
                MeasureDisclosure::forIntervention(['support_measure_code' => $code->value]) !== null,
                $code->value,
            );
        }

        // Every adaptation of the assessment process is withheld.
        foreach (EvaluationAdaptationCode::cases() as $code) {
            $this->assertNull(MeasureDisclosure::forIntervention(['evaluation_adaptation_code' => $code->value]), $code->value);
        }
    }

    #[Test]
    public function the_most_restrictive_part_of_an_intervention_wins(): void
    {
        // An ordinary-looking type, framed as a selective measure: withheld.
        $this->assertNull(MeasureDisclosure::forIntervention([
            'type_code' => 'tutorial_support', 'support_measure_code' => 'tutorial_support', 'support_measure_level' => SupportMeasureLevel::Selective->value,
        ]));
        // The level alone withholds, whatever the type reads like.
        $this->assertNull(MeasureDisclosure::forIntervention(['type_code' => 'individual_support', 'support_measure_level' => 'additional']));
        // An adaptation alongside an ordinary type withholds the whole row.
        $this->assertNull(MeasureDisclosure::forIntervention(['type_code' => 'individual_support', 'evaluation_adaptation_code' => 'extra_time']));
        // A universal measure keeps the family.
        $this->assertSame(MeasureDisclosure::SUPPORT, MeasureDisclosure::forIntervention([
            'type_code' => 'individual_support', 'support_measure_code' => 'academic_focus_small_group', 'support_measure_level' => 'universal',
        ]));
        // A second legal measure, stored only in the relation, withholds the row.
        $this->assertNull(MeasureDisclosure::forIntervention([
            'type_code' => 'individual_support',
            'support_measures' => [['code' => 'curricular_accommodation', 'level' => 'universal'], ['code' => 'psychopedagogical_support', 'level' => 'selective']],
        ]));
        // A measure of an accompaniment, or legally framed without saying how, is withheld.
        $this->assertNull(MeasureDisclosure::forIntervention(['type_code' => 'individual_support', 'belongs_to_support_record' => true]));
        $this->assertNull(MeasureDisclosure::forIntervention(['type_code' => 'individual_support', 'legal_framed' => true]));
        // Nothing structured: counted, never named. And an unknown code fails closed.
        $this->assertNull(MeasureDisclosure::forIntervention(['type' => 'Apoio individualizado']));
        $this->assertNull(MeasureDisclosure::forIntervention(['type_code' => 'a_code_nobody_classified']));
    }

    #[Test]
    public function the_kinds_of_record_that_say_more_than_a_result_are_withheld(): void
    {
        $this->assertNull(MeasureDisclosure::evidenceKind('support'));
        $this->assertNull(MeasureDisclosure::evidenceKind('contact'));
        $this->assertSame('Dificuldade', MeasureDisclosure::evidenceKind('difficulty'));
        $this->assertNull(MeasureDisclosure::evidenceKind('a_kind_nobody_classified'));
    }

    #[Test]
    public function a_label_handed_in_from_outside_is_checked_against_the_vocabulary(): void
    {
        $result = MeasureDisclosure::onlyVocabulary(['Apoio psicopedagógico', 'Apoio pedagógico', 'Apoio pedagógico', 'Tempo suplementar']);

        $this->assertSame(['Apoio pedagógico'], $result['labels']);
        $this->assertSame(2, $result['withheld']);
    }

    #[Test]
    public function every_withheld_designation_is_either_refused_or_declared_ordinary_in_free_text(): void
    {
        $declared = [...MeasureDisclosure::REFUSED_IN_FREE_TEXT, ...MeasureDisclosure::ORDINARY_IN_FREE_TEXT];
        $catalogue = MeasureDisclosure::withheldCatalogueDesignations();

        sort($declared);
        sort($catalogue);

        $this->assertSame(
            array_values(array_unique($catalogue)),
            array_values(array_unique($declared)),
            'A withheld designation is on neither list (or a list names one the catalogue no longer has). '
            .'Decide: refused in free text, or ordinary vocabulary.',
        );
        $this->assertSame([], array_values(array_intersect(MeasureDisclosure::REFUSED_IN_FREE_TEXT, MeasureDisclosure::ORDINARY_IN_FREE_TEXT)));
    }

    #[Test]
    public function an_unambiguous_designation_is_refused_in_free_text_and_an_ordinary_one_is_not(): void
    {
        $guard = new FreeTextGuard;

        $this->assertContains('Apoio psicopedagógico', MeasureDisclosure::withheldDesignations());

        foreach (MeasureDisclosure::REFUSED_IN_FREE_TEXT as $designation) {
            $this->assertNotNull(
                $guard->firstSensitiveTerm('O professor registou: '.mb_strtolower($designation).' durante o período.'),
                "«{$designation}» is withheld from structured context but a text may name it.",
            );
        }

        foreach ([...MeasureDisclosure::ORDINARY_IN_FREE_TEXT, 'Apoio individualizado', 'Apoio pedagógico', 'Diferenciação pedagógica'] as $ordinary) {
            $this->assertNull($guard->firstSensitiveTerm($ordinary), $ordinary);
        }
    }

    // --------------------------------------------- the whole catalogue, walked

    /**
     * Every designation the application can write about a measure, from every
     * catalogue, by every label it has ever had.
     *
     * @return list<string>
     */
    private function everyDesignation(): array
    {
        $all = [];

        foreach (InterventionType::cases() as $case) {
            $all[] = $case->label();
        }
        foreach (SupportMeasureCode::cases() as $case) {
            $all[] = $case->label();
        }
        foreach (EvaluationAdaptationCode::cases() as $case) {
            $all[] = $case->label();
        }

        // Wordings that stored snapshots carry from before a rename.
        $all = [...$all, 'Reforço das aprendizagens', 'Leitura de enunciados', 'Apoio psicopedagógico'];

        // The vocabulary itself is allowed to be sent, and some labels coincide with it.
        return array_values(array_filter(
            array_unique($all),
            fn (string $label): bool => ! MeasureDisclosure::isVocabulary($label),
        ));
    }

    /**
     * Every combination of the codes a row can hold.
     *
     * @return list<array<string, mixed>>
     */
    private function everyRow(): array
    {
        $rows = [];

        foreach (InterventionType::cases() as $type) {
            $rows[] = $this->row(['type_code' => $type->value, 'type' => $type->label()]);
        }
        foreach (SupportMeasureCode::cases() as $code) {
            $rows[] = $this->row(['type_code' => 'other', 'type' => 'Outro', 'support_measure_code' => $code->value]);
            $rows[] = $this->row(['support_measure_code' => $code->value, 'type' => $code->label()]);
        }
        foreach (EvaluationAdaptationCode::cases() as $code) {
            $rows[] = $this->row(['type_code' => 'individual_support', 'evaluation_adaptation_code' => $code->value, 'type' => $code->label()]);
        }
        foreach (SupportMeasureLevel::cases() as $level) {
            $rows[] = $this->row(['type_code' => 'individual_support', 'support_measure_level' => $level->value, 'type' => 'Apoio individualizado']);
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $parts
     * @return array<string, mixed>
     */
    private function row(array $parts): array
    {
        return $parts + [
            'type' => null, 'type_code' => null, 'support_measure_code' => null, 'support_measure_level' => null,
            'evaluation_adaptation_code' => null, 'support_measures' => [], 'legal_framed' => false, 'belongs_to_support_record' => false,
            'domain' => 'Leitura', 'status' => 'Em curso', 'effectiveness' => null, 'started_on' => '2026-10-03',
            'followup_count' => 1, ...self::SECRET_INTERVENTION_FIELDS,
        ];
    }

    #[Test]
    public function the_followup_context_sends_no_designation_for_any_catalogue_item_or_combination(): void
    {
        $designations = $this->everyDesignation();
        $rows = $this->everyRow();

        foreach (array_chunk($rows, 1) as [$row]) {
            $text = $this->followupText([$row]);

            $this->assertNoDesignation($designations, $text, json_encode($row, JSON_UNESCAPED_UNICODE) ?: '');
            $this->assertStringNotContainsString('OBJETIVO-SECRETO', $text);
            $this->assertStringNotContainsString('TITULO-SECRETO', $text);
        }

        // And all at once, which is how a real student has them.
        $text = $this->followupText($rows);
        $this->assertNoDesignation($designations, $text, 'all rows');
    }

    #[Test]
    public function the_followup_context_sends_only_the_vocabulary_and_withheld_rows_leave_no_trace(): void
    {
        $text = $this->followupText([
            $this->row(['type_code' => 'individual_support']),
            $this->row(['type_code' => 'psychopedagogical_support']),
            $this->row(['type_code' => 'extra_time']),
        ]);

        $this->assertStringContainsString('tipo '.MeasureDisclosure::SUPPORT, $text);
        // One line, one in the total: the two withheld rows are neither shown nor counted.
        $this->assertSame(1, substr_count($text, 'tipo '));
        $this->assertStringContainsString("Intervenções registadas: 1\n", $text);
        $this->assertStringNotContainsString('não designado', $text);
        $this->assertSame(
            $this->followupText([$this->row(['type_code' => 'individual_support'])]),
            $text,
        );
        // The month of the start, not the day.
        $this->assertStringContainsString('início 2026-10', $text);
        $this->assertStringNotContainsString('2026-10-03', $text);
    }

    #[Test]
    public function the_followup_context_counts_only_the_kinds_of_record_it_may_name(): void
    {
        $text = $this->followupText([], [
            'total' => 12,
            'kinds' => [
                ['value' => 'difficulty', 'label' => 'Dificuldade', 'count' => 3],
                ['value' => 'support', 'label' => 'Apoio', 'count' => 5],
                ['value' => 'contact', 'label' => 'Contacto', 'count' => 4],
            ],
        ]);

        $this->assertStringContainsString('Dificuldade: 3', $text);
        $this->assertStringNotContainsString('Apoio: 5', $text);
        $this->assertStringNotContainsString('Contacto', $text);
        // The total is of what is named, so it cannot reveal what is not.
        $this->assertStringContainsString('Total de registos: 3', $text);
    }

    #[Test]
    public function the_strategy_context_sends_no_designation_for_any_catalogue_item_or_combination(): void
    {
        $designations = $this->everyDesignation();
        $suggester = app(InterventionStrategySuggester::class);
        $context = new ReflectionMethod($suggester, 'context');

        $summary = MeasureDisclosure::summarise($this->everyRow());

        $payload = $context->invoke(
            $suggester,
            'Leitura',
            InterventionPurpose::Improvement,
            'O resultado é 55%.',
            $summary['labels'],
            null,
            Pseudonyms::none(),
        );

        $text = $payload->text;

        $this->assertNoDesignation($designations, $text, 'strategy context');
        $this->assertGreaterThan(0, $summary['withheld']);
        // Withheld strategies are not counted in the request, however many there are.
        $this->assertStringNotContainsString('sem designação enviada', $text);
        $this->assertStringNotContainsString((string) $summary['withheld'], $text);
    }

    // ----------------------------------------------------------------- helpers

    /**
     * @param  list<string>  $designations
     */
    private function assertNoDesignation(array $designations, string $text, string $where): void
    {
        $folded = mb_strtolower($text);

        foreach ($designations as $designation) {
            $this->assertStringNotContainsString(
                mb_strtolower($designation),
                $folded,
                "«{$designation}» reached the engine ({$where}).",
            );
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>|null  $records
     */
    private function followupText(array $rows, ?array $records = null): string
    {
        $progress = [
            'student' => ['name' => 'Ana Sá', 'is_late_entry' => false],
            'headline' => ['value' => 55.0],
            'reading' => ['label' => 'Em consolidação'],
            'selectedPeriod' => ['label' => '2.º período'],
            'interventions' => ['total' => count($rows), 'needing_review' => 0, 'rows' => $rows],
            'records' => $records,
        ];

        return FollowupContext::build($progress, [], [], 'Português', '7.º ano')
            ->toPayload(app(AiPayloadSanitizer::class))->text;
    }
}
