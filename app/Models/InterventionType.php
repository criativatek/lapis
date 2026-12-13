<?php

namespace App\Models;

use App\Support\Interventions\InterventionLegalFramework;
use App\Support\Interventions\MeasureCatalogue;

/**
 * The catalogue of intervention types — what a teacher did, and which
 * transversal context it belongs to (§5, §6 of the module brief).
 *
 * **This enum is international and knows no law.** «Apoio à organização da
 * escrita» means the same thing in Lisbon and in Lyon; what differs is whether
 * some jurisdiction frames it legally, and that lives entirely behind
 * InterventionLegalFramework. There is deliberately no InterventionTypePortugal
 * and no InterventionType2027: legislation changes are a new framework, never a
 * fork of the pedagogical catalogue.
 *
 * The type code is the only thing an intervention stores. Context is derived
 * here, never persisted, exactly as EvidenceKind::group() derives the Registos
 * grouping — so a type's classification is defined in one place and history
 * cannot drift from it. That indirection is safe because the CODES are stable:
 * a label may be reworded freely, but changing or reusing a code rewrites the
 * meaning of every intervention already recorded under it (§17).
 *
 * Neither match() below has a default. Adding a case without deciding its
 * context is a test failure, not a silent fallback into "learning".
 */
enum InterventionType: string
{
    // Aprendizagem.
    case LearningReinforcement = 'learning_reinforcement';
    case IndividualSupport = 'individual_support';
    case SmallGroupSupport = 'small_group_support';
    case PedagogicalDifferentiation = 'pedagogical_differentiation';
    case CurricularAccommodation = 'curricular_accommodation';
    case NonSignificantCurricularAdaptation = 'non_significant_curricular_adaptation';
    case SignificantCurricularAdaptation = 'significant_curricular_adaptation';
    case PsychopedagogicalSupport = 'psychopedagogical_support';
    case TutorialSupport = 'tutorial_support';
    case StatementInterpretationSupport = 'statement_interpretation_support';
    case TextInterpretationSupport = 'text_interpretation_support';
    case WritingOrganizationSupport = 'writing_organization_support';
    case TextPlanningSupport = 'text_planning_support';
    case TextRevisionSupport = 'text_revision_support';
    case GrammarSystematisation = 'grammar_systematisation';
    case OralSkillsSupport = 'oral_skills_support';

    // Avaliação.
    case StatementReading = 'statement_reading';
    case AssessmentInstrumentAdaptation = 'assessment_instrument_adaptation';
    case ExtraTime = 'extra_time';
    case SeparateRoomAssessment = 'separate_room_assessment';
    case DirectAnswerQuestions = 'direct_answer_questions';
    case ClassificationSupportInstruments = 'classification_support_instruments';

    // Métodos de estudo e autonomia.
    case StudyOrganizationSupport = 'study_organization_support';
    case TimeManagementSupport = 'time_management_support';
    case AutonomyPromotion = 'autonomy_promotion';
    case PersonalSocialAutonomySkills = 'personal_social_autonomy_skills';

    // Atenção e autorregulação.
    case AttentionRegulation = 'attention_regulation';

    // Comportamento.
    case BehaviourRegulation = 'behaviour_regulation';

    // Integração.
    case ClassIntegration = 'class_integration';

    // Outro.
    case Other = 'other';

    /**
     * Doubles as the intervention's visible title: the brief is explicit that a
     * teacher should never be made to type one (§3.1).
     */
    public function label(): string
    {
        return match ($this) {
            // Renamed to the designation Decreto-Lei n.º 54/2018 actually uses
            // for the selective measure this type maps onto (artigo 9.º,
            // alínea d)). The code stays `learning_reinforcement`: history is
            // anchored to the code, never to the wording (§13.2).
            //
            // What the rename does and does not touch, precisely. A stored
            // `title` is a snapshot taken at write time, so a record made
            // before this keeps saying «Reforço das aprendizagens». Anything
            // that reads the enum LIVE does not: StudentReportSource groups by
            // type and labels the group from here, so a report REGENERATED
            // over an old record now reads «Antecipação e reforço das
            // aprendizagens». That is the intended outcome of a decided
            // correction — the measure always was artigo 9.º, alínea d) — but
            // it is a change to how old records are described, not merely to
            // new ones, and it is written down here so nobody discovers it
            // from a report.
            self::LearningReinforcement => __('Antecipação e reforço das aprendizagens'),
            self::IndividualSupport => __('Apoio individualizado'),
            self::SmallGroupSupport => __('Apoio em pequeno grupo'),
            self::PedagogicalDifferentiation => __('Diferenciação pedagógica'),
            self::CurricularAccommodation => __('Acomodação curricular'),
            self::NonSignificantCurricularAdaptation => __('Adaptação curricular não significativa'),
            self::SignificantCurricularAdaptation => __('Adaptação curricular significativa'),
            self::PsychopedagogicalSupport => __('Apoio psicopedagógico'),
            self::TutorialSupport => __('Apoio tutorial'),
            self::StatementInterpretationSupport => __('Apoio à interpretação de enunciados'),
            self::TextInterpretationSupport => __('Apoio à interpretação textual'),
            self::WritingOrganizationSupport => __('Apoio à organização da escrita'),
            self::TextPlanningSupport => __('Apoio à planificação textual'),
            self::TextRevisionSupport => __('Apoio à revisão textual'),
            self::GrammarSystematisation => __('Sistematização gramatical'),
            self::OralSkillsSupport => __('Apoio à oralidade'),

            // Spelled out to keep it apart from «Apoio à interpretação de
            // enunciados», which is teaching, not an assessment adaptation. The
            // code stays `statement_reading`: history is anchored to the code,
            // never to the wording (§13.2).
            self::StatementReading => __('Leitura de enunciados em situação de avaliação'),
            self::AssessmentInstrumentAdaptation => __('Adaptação do elemento de avaliação'),
            // "Tempo suplementar", matching EvaluationAdaptationCode::ExtraTime,
            // so the same thing is not called two names across the screen. The
            // code stays `extra_time`.
            self::ExtraTime => __('Tempo suplementar em situação de avaliação'),
            self::SeparateRoomAssessment => __('Realização de prova em sala à parte'),
            self::DirectAnswerQuestions => __('Questões de resposta direta'),
            // An adaptation to the assessment PROCESS, deliberately recorded as
            // its own type so a teacher can register it at all. It carries no
            // measure level, here or anywhere: see EvaluationAdaptationCode.
            self::ClassificationSupportInstruments => __('Instrumentos de apoio à classificação — dislexia e perturbação da linguagem'),

            self::StudyOrganizationSupport => __('Apoio à organização do estudo'),
            self::TimeManagementSupport => __('Apoio à gestão do tempo'),
            self::AutonomyPromotion => __('Promoção da autonomia'),
            self::PersonalSocialAutonomySkills => __('Desenvolvimento de competências de autonomia pessoal e social'),

            self::AttentionRegulation => __('Regulação da atenção/concentração'),
            self::BehaviourRegulation => __('Regulação comportamental'),
            self::ClassIntegration => __('Integração/adaptação à turma'),
            self::Other => __('Outro'),
        };
    }

    /**
     * The transversal area this type belongs to — derived, never stored.
     */
    public function context(): InterventionContext
    {
        return match ($this) {
            self::LearningReinforcement,
            self::IndividualSupport,
            self::SmallGroupSupport,
            self::PedagogicalDifferentiation,
            self::CurricularAccommodation,
            self::NonSignificantCurricularAdaptation,
            self::SignificantCurricularAdaptation,
            self::PsychopedagogicalSupport,
            self::TutorialSupport,
            self::StatementInterpretationSupport,
            self::TextInterpretationSupport,
            self::WritingOrganizationSupport,
            self::TextPlanningSupport,
            self::TextRevisionSupport,
            self::GrammarSystematisation,
            self::OralSkillsSupport => InterventionContext::Learning,

            self::StatementReading,
            self::AssessmentInstrumentAdaptation,
            self::ExtraTime,
            self::SeparateRoomAssessment,
            self::DirectAnswerQuestions,
            self::ClassificationSupportInstruments => InterventionContext::Evaluation,

            self::StudyOrganizationSupport,
            self::TimeManagementSupport,
            self::AutonomyPromotion,
            self::PersonalSocialAutonomySkills => InterventionContext::StudyAutonomy,

            self::AttentionRegulation => InterventionContext::AttentionSelfRegulation,
            self::BehaviourRegulation => InterventionContext::Behavior,
            self::ClassIntegration => InterventionContext::Integration,
            self::Other => InterventionContext::Other,
        };
    }

    /**
     * «Outro» carries no meaning of its own, so it is the one type where the
     * teacher must say what was done (§8).
     */
    public function requiresDescription(): bool
    {
        return $this === self::Other;
    }

    /**
     * The catalogue as the UI consumes it: every type with its label, its
     * derived context, and whatever the given framework proposes for it.
     *
     * The framework is a parameter rather than something this enum reaches for,
     * because the same type reads differently under different law — and under
     * NullLegalFramework it simply reads as itself, with no framing at all.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function catalogue(InterventionLegalFramework $framework): array
    {
        return array_map(function (self $type) use ($framework) {
            $family = $framework->familyFor($type);
            $mapping = $framework->mappingFor($type);
            $reference = $mapping->measure !== null ? $framework->legalReferenceFor($mapping->measure) : null;

            return [
                'value' => $type->value,
                // A pedagogical type, as opposed to an entry for a measure or
                // an adaptation no type stands for (MeasureCatalogue::entries()).
                'kind' => 'type',
                'label' => $type->label(),
                'context' => $type->context()->value,
                'context_label' => $type->context()->label(),
                'requires_description' => $type->requiresDescription(),
                // The family is the framework's reading, not the type's own:
                // under NullLegalFramework nothing is a legal measure, because
                // there is no law to make one.
                'family' => $family->value,
                'family_label' => $family->label(),
                'may_carry_measure_level' => $family->mayCarryMeasureLevel(),
                'legal_mapping' => $mapping->toPayload(),
                // The contract the presentation layer declares and prefers
                // over deriving these itself. The taxonomy is domain and
                // belongs to the server; the page groups, colours and labels
                // from what arrives here and decides none of it.
                //
                // Every field is null when there is nothing true to put in it.
                // A page that omits an element is correct; a page showing an
                // invented category is not.
                'presentation' => [
                    'family' => $family->value,
                    'legal_level' => $family->mayCarryMeasureLevel() ? $mapping->level()?->value : null,
                    'legal_level_label' => $family->mayCarryMeasureLevel() ? $mapping->level()?->label() : null,
                    'legal_framework' => $framework->hasLegalTaxonomy() ? $framework->legalReference() : null,
                    'article' => $reference?->citation(),
                    'status' => $reference?->status->value,
                    // Only when the diploma's own wording differs from the
                    // label this catalogue shows.
                    'display_label' => $reference !== null && $reference->designation !== $type->label()
                        ? $reference->designation
                        : null,
                ],
                // Which of the five groups it sits in, the legal designation
                // and reference that put it there, a short explanation and,
                // for the three most used adaptations, its shortcut position.
                ...MeasureCatalogue::forType($framework, $type),
            ];
        }, self::cases());
    }
}
