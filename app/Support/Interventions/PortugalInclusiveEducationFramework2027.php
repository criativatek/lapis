<?php

namespace App\Support\Interventions;

use App\Models\EvaluationAdaptationCode;
use App\Models\InterventionType;
use App\Models\LegalFrameworkStatus;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Portugal's inclusive-education regime in the wording given by Decreto-Lei
 * n.º 208/2026, de 3 de novembro (the third amendment to Decreto-Lei
 * n.º 54/2018), which entered into force on 2026-11-04 and PRODUCES EFFECTS ON
 * 2027-01-01 (article 8.º). Published in the Diário da República, 1.ª série,
 * n.º 212: https://files.diariodarepublica.pt/1s/2026/11/21300/0000300050.pdf
 *
 * It is a version of the same regime, with its own code, so every record keeps
 * the wording it was made under:
 *
 *  - a measure whose `started_on` is 2027-01-01 or later is read here;
 *  - one dated up to 2026-12-31 stays under PortugalInclusiveEducationFramework,
 *    however late it is edited. Nothing is converted, re-stamped or
 *    reclassified.
 *
 * What the 2027 wording changes in the lists (the full table, article by
 * article, is in docs/legal-frameworks.md):
 *
 *  - universal measures (article 8.º, n.º 4): «a diferenciação pedagógica» is
 *    no longer one of them — it becomes the foundation on which they rest
 *    (n.º 3) — and the list gains «as tutorias psicopedagógicas e outros tipos
 *    de apoio tutorial preventivo e temporário»; two designations are longer;
 *  - selective measures (article 9.º, n.º 2): a sixth, «a gestão flexível e
 *    temporária do regime de assiduidade…»;
 *  - additional measures (article 10.º, n.º 4): «o plano individual de
 *    transição» is revoked as a measure (DL 208/2026, article 6.º), the
 *    structured-teaching one is renamed, and «o desenvolvimento de percursos
 *    curriculares diferenciados» is added — a SECOND «percursos curriculares
 *    diferenciados», at a different level from the selective one.
 *
 * Deliberately NOT modelled here: everything that depends on regulation the
 * diploma leaves to later acts (the SNAI, the ELAI, the PDI template, the
 * statistical indicators), and the documents themselves. This class only says
 * which measures exist, at which level, and where the diploma names them.
 *
 * Status Active, not Future: the diploma is published and in force, and the
 * registry's date check — `coversDate()`, starting on 2027-01-01 — is what
 * keeps it away from every earlier record. A `Future` status would be applied
 * to NOTHING, including a measure a teacher plans today for February.
 */
final class PortugalInclusiveEducationFramework2027 extends PortugueseInclusiveEducationRegime
{
    public function code(): string
    {
        return 'pt-inclusive-education-2027';
    }

    public function legalReference(): string
    {
        return __('Decreto-Lei n.º 54/2018, de 6 de julho, alterado pela Lei n.º 116/2019, de 13 de setembro, e pelos Decretos-Leis n.os 62/2023, de 25 de julho, e 208/2026, de 3 de novembro');
    }

    public function wording(): string
    {
        return __('DL 54/2018, na redação do DL 208/2026');
    }

    /** Article 8.º of Decreto-Lei n.º 208/2026: «produz efeitos a 1 de janeiro de 2027». */
    public function validFrom(): CarbonInterface
    {
        return CarbonImmutable::parse('2027-01-01');
    }

    public function validUntil(): ?CarbonInterface
    {
        return null;
    }

    public function status(): LegalFrameworkStatus
    {
        return LegalFrameworkStatus::Active;
    }

    /**
     * The reading of each pedagogical type under the 2027 wording.
     *
     * Same as 2018 except «Diferenciação pedagógica»: it is no longer a named
     * measure, so the type maps to nothing and is ordinary practice — which is
     * what the diploma says it is (article 8.º, n.º 3). Records made under the
     * 2018 wording keep the framing they were given.
     */
    public function mappingFor(InterventionType $type): LegalMapping
    {
        return match ($type) {
            InterventionType::CurricularAccommodation => $this->direct(SupportMeasureCode::CurricularAccommodation),
            InterventionType::NonSignificantCurricularAdaptation => $this->direct(SupportMeasureCode::NonSignificantCurricularAdaptation),
            InterventionType::SignificantCurricularAdaptation => $this->direct(SupportMeasureCode::SignificantCurricularAdaptation),
            InterventionType::PsychopedagogicalSupport => $this->direct(SupportMeasureCode::PsychopedagogicalSupport),
            InterventionType::TutorialSupport => $this->direct(SupportMeasureCode::TutorialSupport),
            InterventionType::PersonalSocialAutonomySkills => $this->direct(SupportMeasureCode::PersonalSocialAutonomySkills),

            InterventionType::LearningReinforcement => $this->contextual(SupportMeasureCode::AnticipationLearningReinforcement),
            InterventionType::SmallGroupSupport => $this->contextual(SupportMeasureCode::AcademicFocusSmallGroup),

            InterventionType::StatementReading => LegalMapping::evaluation(EvaluationAdaptationCode::StatementReading),
            InterventionType::AssessmentInstrumentAdaptation => LegalMapping::evaluation(EvaluationAdaptationCode::InstrumentAdaptation),
            InterventionType::ExtraTime => LegalMapping::evaluation(EvaluationAdaptationCode::ExtraTime),
            InterventionType::SeparateRoomAssessment => LegalMapping::evaluation(EvaluationAdaptationCode::SeparateRoom),
            InterventionType::DirectAnswerQuestions => LegalMapping::evaluation(EvaluationAdaptationCode::DirectAnswerQuestions),
            InterventionType::ClassificationSupportInstruments => LegalMapping::evaluation(EvaluationAdaptationCode::ClassificationSupportInstruments),

            InterventionType::PedagogicalDifferentiation,
            InterventionType::IndividualSupport,
            InterventionType::AutonomyPromotion,
            InterventionType::StatementInterpretationSupport,
            InterventionType::TextInterpretationSupport,
            InterventionType::WritingOrganizationSupport,
            InterventionType::TextPlanningSupport,
            InterventionType::TextRevisionSupport,
            InterventionType::GrammarSystematisation,
            InterventionType::OralSkillsSupport,
            InterventionType::StudyOrganizationSupport,
            InterventionType::TimeManagementSupport,
            InterventionType::AttentionRegulation,
            InterventionType::BehaviourRegulation,
            InterventionType::ClassIntegration,
            InterventionType::Other => LegalMapping::none(),
        };
    }

    /**
     * The measures of articles 8.º (n.º 4), 9.º (n.º 2) and 10.º (n.º 4) in the
     * wording of Decreto-Lei n.º 208/2026, plus the two the catalogue holds
     * that this wording no longer lists, kept so a record made before 2027
     * still resolves for label and citation.
     *
     * @return array<string, array{level: SupportMeasureLevel|null, reference: LegalReference, label?: string}>
     */
    protected function measures(): array
    {
        return [
            // Artigo 8.º, n.º 4 — medidas universais («entre outras»).
            SupportMeasureCode::CurricularAccommodation->value => ['level' => SupportMeasureLevel::Universal, 'reference' => new LegalReference('8.º', '4', 'a)', 'As acomodações curriculares')],
            SupportMeasureCode::CurricularEnrichment->value => ['level' => SupportMeasureLevel::Universal, 'reference' => new LegalReference('8.º', '4', 'b)', 'O enriquecimento curricular')],
            SupportMeasureCode::ProSocialBehaviourPromotion->value => [
                'level' => SupportMeasureLevel::Universal,
                'reference' => new LegalReference('8.º', '4', 'c)', 'A promoção do comportamento pró-social e do desenvolvimento pessoal e interpessoal'),
                'label' => __('Promoção do comportamento pró-social e do desenvolvimento pessoal e interpessoal'),
            ],
            SupportMeasureCode::AcademicFocusSmallGroup->value => ['level' => SupportMeasureLevel::Universal, 'reference' => new LegalReference('8.º', '4', 'd)', 'A intervenção com foco académico ou comportamental em pequenos grupos')],
            SupportMeasureCode::PsychopedagogicalTutoring->value => ['level' => SupportMeasureLevel::Universal, 'reference' => new LegalReference('8.º', '4', 'e)', 'As tutorias psicopedagógicas e outros tipos de apoio tutorial preventivo e temporário')],
            // Artigo 8.º, n.º 3: já não é uma das medidas listadas, é o
            // fundamento em que assentam («assenta na diferenciação pedagógica»).
            SupportMeasureCode::PedagogicalDifferentiation->value => [
                'level' => null,
                'reference' => new LegalReference('8.º', '3', null, 'A diferenciação pedagógica', LegalReferenceStatus::Reclassified),
            ],

            // Artigo 9.º, n.º 2 — medidas seletivas.
            SupportMeasureCode::DifferentiatedCurricularPaths->value => ['level' => SupportMeasureLevel::Selective, 'reference' => new LegalReference('9.º', '2', 'a)', 'Os percursos curriculares diferenciados')],
            SupportMeasureCode::NonSignificantCurricularAdaptation->value => ['level' => SupportMeasureLevel::Selective, 'reference' => new LegalReference('9.º', '2', 'b)', 'As adaptações curriculares não significativas')],
            SupportMeasureCode::PsychopedagogicalSupport->value => ['level' => SupportMeasureLevel::Selective, 'reference' => new LegalReference('9.º', '2', 'c)', 'O apoio psicopedagógico')],
            SupportMeasureCode::AnticipationLearningReinforcement->value => ['level' => SupportMeasureLevel::Selective, 'reference' => new LegalReference('9.º', '2', 'd)', 'A antecipação e o reforço das aprendizagens')],
            SupportMeasureCode::TutorialSupport->value => ['level' => SupportMeasureLevel::Selective, 'reference' => new LegalReference('9.º', '2', 'e)', 'O apoio tutorial')],
            SupportMeasureCode::FlexibleAttendanceRegime->value => ['level' => SupportMeasureLevel::Selective, 'reference' => new LegalReference('9.º', '2', 'f)', 'A gestão flexível e temporária do regime de assiduidade aplicável a percursos curriculares diferenciados de carácter temporário, quando adequado à oferta educativa')],

            // Artigo 10.º, n.º 4 — medidas adicionais.
            SupportMeasureCode::SubjectBySubjectYearAttendance->value => ['level' => SupportMeasureLevel::Additional, 'reference' => new LegalReference('10.º', '4', 'a)', 'A frequência do ano de escolaridade por disciplinas')],
            SupportMeasureCode::SignificantCurricularAdaptation->value => ['level' => SupportMeasureLevel::Additional, 'reference' => new LegalReference('10.º', '4', 'b)', 'As adaptações curriculares significativas')],
            // Alínea c) revogada pelo artigo 6.º do Decreto-Lei n.º 208/2026.
            SupportMeasureCode::IndividualTransitionPlan->value => [
                'level' => null,
                'reference' => new LegalReference('10.º', '4', 'c)', 'O plano individual de transição', LegalReferenceStatus::Revoked),
            ],
            SupportMeasureCode::StructuredTeachingMethodologies->value => [
                'level' => SupportMeasureLevel::Additional,
                'reference' => new LegalReference('10.º', '4', 'd)', 'A implementação de metodologias e estratégias de ensino estruturado'),
                'label' => __('Implementação de metodologias e estratégias de ensino estruturado'),
            ],
            SupportMeasureCode::PersonalSocialAutonomySkills->value => ['level' => SupportMeasureLevel::Additional, 'reference' => new LegalReference('10.º', '4', 'e)', 'O desenvolvimento de competências de autonomia pessoal e social')],
            SupportMeasureCode::AdditionalDifferentiatedCurricularPaths->value => ['level' => SupportMeasureLevel::Additional, 'reference' => new LegalReference('10.º', '4', 'f)', 'O desenvolvimento de percursos curriculares diferenciados')],
        ];
    }
}
