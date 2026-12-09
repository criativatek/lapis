<?php

namespace App\Models;

/**
 * The stable identity of a support measure a teacher may frame an intervention
 * under.
 *
 * A code here is a NAME, not a classification. Which level a measure sits at,
 * which article names it, and whether it is still in force are all properties
 * of a legal framework VERSION, and live in the framework — see
 * InterventionLegalFramework::levelFor() and ::legalReferenceFor(). That
 * separation is what lets a diploma move a measure between levels, or revoke
 * it, without rewriting a single stored row (§2).
 *
 * Codes are stable: renaming a label is safe, changing a code is not, since the
 * code is what history stores.
 *
 * The list names every measure of Decreto-Lei n.º 54/2018 in the two wordings
 * the application encodes: the one given by Lei n.º 116/2019 and Decreto-Lei
 * n.º 62/2023 (articles 8.º, 9.º and 10.º, until 2026-12-31) and the one given
 * by Decreto-Lei n.º 208/2026, de 3 de novembro, which produces effects on
 * 2027-01-01. A catalogue that can only express some of the measures in force
 * makes the missing ones unrecordable — a worse failure than offering a
 * measure some teacher never uses. A code is never removed: one the 2027
 * wording no longer lists keeps resolving for the records made under the 2018
 * one, and which versions name it is the frameworks' business, not this
 * enum's.
 *
 * «Percursos curriculares diferenciados» exists at TWO levels in 2027 —
 * selective (article 9.º, n.º 2, alínea a)) and additional (article 10.º,
 * n.º 4, alínea f)) — so the level can no longer be read off the designation.
 * They are two codes: `differentiated_curricular_paths` (selective, the one
 * every earlier record holds) and `additional_differentiated_curricular_paths`.
 */
enum SupportMeasureCode: string
{
    // Article 8.º — universal, in the order the diploma lists them.
    case PedagogicalDifferentiation = 'pedagogical_differentiation';
    case CurricularAccommodation = 'curricular_accommodation';
    case CurricularEnrichment = 'curricular_enrichment';
    case ProSocialBehaviourPromotion = 'pro_social_behaviour_promotion';
    case AcademicFocusSmallGroup = 'academic_focus_small_group';

    // Article 9.º — selective.
    case DifferentiatedCurricularPaths = 'differentiated_curricular_paths';
    case NonSignificantCurricularAdaptation = 'non_significant_curricular_adaptation';
    case PsychopedagogicalSupport = 'psychopedagogical_support';
    case AnticipationLearningReinforcement = 'anticipation_learning_reinforcement';
    case TutorialSupport = 'tutorial_support';

    // Article 10.º — additional.
    case SubjectBySubjectYearAttendance = 'subject_by_subject_year_attendance';
    case SignificantCurricularAdaptation = 'significant_curricular_adaptation';
    case IndividualTransitionPlan = 'individual_transition_plan';
    case StructuredTeachingMethodologies = 'structured_teaching_methodologies';
    case PersonalSocialAutonomySkills = 'personal_social_autonomy_skills';

    // Decreto-Lei n.º 208/2026 — named only by the 2027 wording. Each is in
    // the order the diploma prints it at its own level.
    case PsychopedagogicalTutoring = 'psychopedagogical_tutoring';
    case FlexibleAttendanceRegime = 'flexible_attendance_regime';
    case AdditionalDifferentiatedCurricularPaths = 'additional_differentiated_curricular_paths';

    /**
     * The name shown on screen.
     *
     * Close to the diploma's own wording but not bound to it: the legal
     * designation, verbatim, is carried by LegalReference::$designation, so the
     * UI may read naturally while a report can still quote the law exactly.
     */
    public function label(): string
    {
        return match ($this) {
            self::PedagogicalDifferentiation => __('Diferenciação pedagógica'),
            self::CurricularAccommodation => __('Acomodações curriculares'),
            self::CurricularEnrichment => __('Enriquecimento curricular'),
            self::ProSocialBehaviourPromotion => __('Promoção do comportamento pró-social'),
            self::AcademicFocusSmallGroup => __('Intervenção com foco académico ou comportamental em pequenos grupos'),

            self::DifferentiatedCurricularPaths => __('Percursos curriculares diferenciados'),
            self::NonSignificantCurricularAdaptation => __('Adaptações curriculares não significativas'),
            self::PsychopedagogicalSupport => __('Apoio psicopedagógico'),
            self::AnticipationLearningReinforcement => __('Antecipação e reforço das aprendizagens'),
            self::TutorialSupport => __('Apoio tutorial'),

            self::SubjectBySubjectYearAttendance => __('Frequência do ano de escolaridade por disciplinas'),
            self::SignificantCurricularAdaptation => __('Adaptações curriculares significativas'),
            self::IndividualTransitionPlan => __('Plano individual de transição'),
            self::StructuredTeachingMethodologies => __('Desenvolvimento de metodologias e estratégias de ensino estruturado'),
            self::PersonalSocialAutonomySkills => __('Desenvolvimento de competências de autonomia pessoal e social'),

            self::PsychopedagogicalTutoring => __('Tutorias psicopedagógicas e outros tipos de apoio tutorial preventivo e temporário'),
            self::FlexibleAttendanceRegime => __('Gestão flexível e temporária do regime de assiduidade'),
            self::AdditionalDifferentiatedCurricularPaths => __('Desenvolvimento de percursos curriculares diferenciados'),
        };
    }
}
