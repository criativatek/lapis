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
 * Portugal's inclusive-education regime in the wording that applied until
 * 2026-12-31 — Decreto-Lei n.º 54/2018 as amended by Lei n.º 116/2019 and
 * Decreto-Lei n.º 62/2023. One implementation of InterventionLegalFramework,
 * not the core of the module.
 *
 * It is bounded in time like any other version: in force from 2018-07-11 to
 * 2026-12-31, now HISTORICAL. It is not retired: it is what answers for every
 * measure whose `started_on` falls in that window, today and in ten years. A
 * record dated before 2018-07-11 resolves to NO framework rather than to this
 * one — the regime did not exist, and saying it did would be the retroactive
 * reinterpretation the module is built to prevent.
 *
 * The wording that follows it — Decreto-Lei n.º 208/2026, effective on
 * 2027-01-01 — is PortugalInclusiveEducationFramework2027, its own version
 * with its own code. Nothing here was edited to accommodate it, apart from the
 * end date.
 *
 * None of the match() arms has a default. A new intervention type without a
 * decided reading fails the tests rather than silently defaulting to "no legal
 * framing", which is the mistake that would be hardest to notice.
 */
final class PortugalInclusiveEducationFramework extends PortugueseInclusiveEducationRegime
{
    /**
     * Named for the diploma, not for its position in time. The previous code
     * was 'pt-inclusive-education-current', which would have become a lie the
     * day a second version arrived — and worse, a lie stamped onto rows.
     * Nothing has stored it yet, so renaming it now is free; after the first
     * snapshot is written it would not be.
     */
    public function code(): string
    {
        return 'pt-inclusive-education-2018';
    }

    public function legalReference(): string
    {
        return __('Decreto-Lei n.º 54/2018, de 6 de julho, alterado pela Lei n.º 116/2019, de 13 de setembro, e pelo Decreto-Lei n.º 62/2023, de 25 de julho');
    }

    /**
     * The consolidated text in the Diário da República: it keeps every wording,
     * this one included. (Checked on 2026-12-17; the address often quoted,
     * …/2018-115652962, answers with an error page.)
     */
    public function officialSources(): array
    {
        return [
            ['label' => (string) __('Decreto-Lei n.º 54/2018 (texto consolidado, Diário da República)'), 'url' => 'https://diariodarepublica.pt/dr/legislacao-consolidada/decreto-lei/2018-115654476'],
        ];
    }

    public function validFrom(): CarbonInterface
    {
        return CarbonImmutable::parse('2018-07-11');
    }

    /**
     * The last day of the 2018 wording: Decreto-Lei n.º 208/2026 produces
     * effects on 2027-01-01 (its article 8.º), and a limit is inclusive.
     */
    public function validUntil(): CarbonInterface
    {
        return CarbonImmutable::parse('2026-12-31');
    }

    public function wording(): string
    {
        return __('DL 54/2018, na redação do DL 62/2023');
    }

    /**
     * Active while its last day has not passed, Historical after it — and
     * Historical is still APPLICABLE: the registry skips only drafts and
     * versions not yet in force. A fixed Historical would say, for the weeks
     * before 2027, that the wording every record of today is read under
     * is no longer in force.
     */
    public function status(): LegalFrameworkStatus
    {
        return CarbonImmutable::today()->greaterThan($this->validUntil())
            ? LegalFrameworkStatus::Historical
            : LegalFrameworkStatus::Active;
    }

    /**
     * The reading of each pedagogical type under this regime.
     *
     * «Apoio individualizado» and «Promoção da autonomia» map to None on
     * purpose: they are ordinary teaching strategies whose everyday meaning is
     * far broader than any formal measure, so equating them automatically would
     * put words in the teacher's mouth. The formal measures they are sometimes
     * confused with exist as their own types — «Apoio psicopedagógico», «Apoio
     * tutorial» and «Desenvolvimento de competências de autonomia pessoal e
     * social» — chosen deliberately, and those do carry a direct mapping.
     */
    public function mappingFor(InterventionType $type): LegalMapping
    {
        return match ($type) {
            // Direct: the type IS the measure.
            InterventionType::PedagogicalDifferentiation => $this->direct(SupportMeasureCode::PedagogicalDifferentiation),
            InterventionType::CurricularAccommodation => $this->direct(SupportMeasureCode::CurricularAccommodation),
            InterventionType::NonSignificantCurricularAdaptation => $this->direct(SupportMeasureCode::NonSignificantCurricularAdaptation),
            InterventionType::SignificantCurricularAdaptation => $this->direct(SupportMeasureCode::SignificantCurricularAdaptation),
            InterventionType::PsychopedagogicalSupport => $this->direct(SupportMeasureCode::PsychopedagogicalSupport),
            InterventionType::TutorialSupport => $this->direct(SupportMeasureCode::TutorialSupport),
            InterventionType::PersonalSocialAutonomySkills => $this->direct(SupportMeasureCode::PersonalSocialAutonomySkills),

            // Contextual: plausible, but also ordinary practice — suggestion only.
            InterventionType::LearningReinforcement => $this->contextual(SupportMeasureCode::AnticipationLearningReinforcement),
            InterventionType::SmallGroupSupport => $this->contextual(SupportMeasureCode::AcademicFocusSmallGroup),

            // Assessment adaptations: a code, never a measure level.
            InterventionType::StatementReading => LegalMapping::evaluation(EvaluationAdaptationCode::StatementReading),
            InterventionType::AssessmentInstrumentAdaptation => LegalMapping::evaluation(EvaluationAdaptationCode::InstrumentAdaptation),
            InterventionType::ExtraTime => LegalMapping::evaluation(EvaluationAdaptationCode::ExtraTime),
            InterventionType::SeparateRoomAssessment => LegalMapping::evaluation(EvaluationAdaptationCode::SeparateRoom),
            InterventionType::DirectAnswerQuestions => LegalMapping::evaluation(EvaluationAdaptationCode::DirectAnswerQuestions),
            InterventionType::ClassificationSupportInstruments => LegalMapping::evaluation(EvaluationAdaptationCode::ClassificationSupportInstruments),

            // Ordinary pedagogical practice.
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
     * Article, número and alínea for each measure, with the diploma's own
     * wording as `designation`.
     *
     * The alíneas follow the order the diploma prints them, which is why the
     * enum cases are declared in that order rather than alphabetically. The
     * three measures introduced in 2027 are absent: this version never named
     * them, so asking it about one answers null.
     *
     * @return array<string, array{level: SupportMeasureLevel|null, reference: LegalReference, label?: string}>
     */
    protected function measures(): array
    {
        return [
            SupportMeasureCode::PedagogicalDifferentiation->value => ['level' => SupportMeasureLevel::Universal, 'reference' => new LegalReference('8.º', '2', 'a)', 'A diferenciação pedagógica')],
            SupportMeasureCode::CurricularAccommodation->value => ['level' => SupportMeasureLevel::Universal, 'reference' => new LegalReference('8.º', '2', 'b)', 'As acomodações curriculares')],
            SupportMeasureCode::CurricularEnrichment->value => ['level' => SupportMeasureLevel::Universal, 'reference' => new LegalReference('8.º', '2', 'c)', 'O enriquecimento curricular')],
            SupportMeasureCode::ProSocialBehaviourPromotion->value => ['level' => SupportMeasureLevel::Universal, 'reference' => new LegalReference('8.º', '2', 'd)', 'A promoção do comportamento pró-social')],
            SupportMeasureCode::AcademicFocusSmallGroup->value => ['level' => SupportMeasureLevel::Universal, 'reference' => new LegalReference('8.º', '2', 'e)', 'A intervenção com foco académico ou comportamental em pequenos grupos')],

            SupportMeasureCode::DifferentiatedCurricularPaths->value => ['level' => SupportMeasureLevel::Selective, 'reference' => new LegalReference('9.º', '2', 'a)', 'Os percursos curriculares diferenciados')],
            SupportMeasureCode::NonSignificantCurricularAdaptation->value => ['level' => SupportMeasureLevel::Selective, 'reference' => new LegalReference('9.º', '2', 'b)', 'As adaptações curriculares não significativas')],
            SupportMeasureCode::PsychopedagogicalSupport->value => ['level' => SupportMeasureLevel::Selective, 'reference' => new LegalReference('9.º', '2', 'c)', 'O apoio psicopedagógico')],
            SupportMeasureCode::AnticipationLearningReinforcement->value => ['level' => SupportMeasureLevel::Selective, 'reference' => new LegalReference('9.º', '2', 'd)', 'A antecipação e o reforço das aprendizagens')],
            SupportMeasureCode::TutorialSupport->value => ['level' => SupportMeasureLevel::Selective, 'reference' => new LegalReference('9.º', '2', 'e)', 'O apoio tutorial')],

            SupportMeasureCode::SubjectBySubjectYearAttendance->value => ['level' => SupportMeasureLevel::Additional, 'reference' => new LegalReference('10.º', '4', 'a)', 'A frequência do ano de escolaridade por disciplinas')],
            SupportMeasureCode::SignificantCurricularAdaptation->value => ['level' => SupportMeasureLevel::Additional, 'reference' => new LegalReference('10.º', '4', 'b)', 'As adaptações curriculares significativas')],
            SupportMeasureCode::IndividualTransitionPlan->value => ['level' => SupportMeasureLevel::Additional, 'reference' => new LegalReference('10.º', '4', 'c)', 'O plano individual de transição')],
            SupportMeasureCode::StructuredTeachingMethodologies->value => ['level' => SupportMeasureLevel::Additional, 'reference' => new LegalReference('10.º', '4', 'd)', 'O desenvolvimento de metodologias e estratégias de ensino estruturado')],
            SupportMeasureCode::PersonalSocialAutonomySkills->value => ['level' => SupportMeasureLevel::Additional, 'reference' => new LegalReference('10.º', '4', 'e)', 'O desenvolvimento de competências de autonomia pessoal e social')],
        ];
    }

    /**
     * Artigo 28.º, na redação anterior a 2027.
     *
     * Redação anterior a 2027 (texto consolidado com a Lei n.º 116/2019 e o Decreto-Lei n.º 62/2023):
     * n.º 2, alíneas a) a j), para todos os alunos; n.º 5, a) a h), e n.º 6, a) a d), no ensino secundário
     * (avaliação externa). Os instrumentos de apoio à classificação (dislexia ou perturbação específica da
     * linguagem) só constam do n.º 6, c). Fonte e verificação: docs/legal-frameworks.md.
     *
     * @return array<string, array{references: non-empty-list<LegalReference>, label?: string}>
     */
    protected function adaptations(): array
    {
        $r = static fn (string $number, string $subparagraph, string $designation): LegalReference => new LegalReference('28.º', $number, $subparagraph, $designation);

        return [
            EvaluationAdaptationCode::DiversifiedCollectionInstruments->value => ['references' => [$r('2', 'a)', 'A diversificação dos instrumentos de recolha de informação, tais como, inquéritos, entrevistas, registos vídeo ou áudio')]],
            EvaluationAdaptationCode::AccessibleFormats->value => ['references' => [$r('2', 'b)', 'Os enunciados em formatos acessíveis, nomeadamente braille, tabelas e mapas em relevo, daisy, digital')]],
            EvaluationAdaptationCode::SignLanguageInterpretation->value => ['references' => [$r('2', 'c)', 'A interpretação em LGP'), $r('5', 'f)', 'A presença de intérprete de língua gestual portuguesa')]],
            EvaluationAdaptationCode::SupportProducts->value => ['references' => [$r('2', 'd)', 'A utilização de produtos de apoio'), $r('5', 'a)', 'A utilização de produtos de apoio')]],
            EvaluationAdaptationCode::ExtraTime->value => ['references' => [$r('2', 'e)', 'O tempo suplementar para realização da prova'), $r('6', 'd)', 'A utilização de tempo suplementar')], 'label' => __('Tempo suplementar para realização da prova')],
            EvaluationAdaptationCode::AnswerTranscription->value => ['references' => [$r('2', 'f)', 'A transcrição das respostas'), $r('5', 'd)', 'A transcrição das respostas')]],
            EvaluationAdaptationCode::StatementReading->value => ['references' => [$r('2', 'g)', 'A leitura de enunciados'), $r('5', 'e)', 'A leitura de enunciados')]],
            EvaluationAdaptationCode::SeparateRoom->value => ['references' => [$r('2', 'h)', 'A utilização de sala separada')], 'label' => __('Utilização de sala separada')],
            EvaluationAdaptationCode::SupervisedBreaks->value => ['references' => [$r('2', 'i)', 'As pausas vigiadas')]],
            EvaluationAdaptationCode::ColourCoding->value => ['references' => [$r('2', 'j)', 'O código de identificação de cores nos enunciados')]],
            EvaluationAdaptationCode::LeavingTheRoom->value => ['references' => [$r('5', 'b)', 'A saída da sala durante a realização da prova/exame')]],
            EvaluationAdaptationCode::SpaceOrMaterialAdaptation->value => ['references' => [$r('5', 'c)', 'A adaptação do espaço ou do material')]],
            EvaluationAdaptationCode::DictionaryConsultation->value => ['references' => [$r('5', 'g)', 'A consulta de dicionário de língua portuguesa')]],
            EvaluationAdaptationCode::AdaptedTests->value => ['references' => [$r('5', 'h)', 'A realização de provas adaptadas')]],
            EvaluationAdaptationCode::SecondLanguageExam->value => ['references' => [$r('6', 'a)', 'A realização de exame de português língua segunda (PL2)')]],
            EvaluationAdaptationCode::TeacherAccompaniment->value => ['references' => [$r('6', 'b)', 'O acompanhamento por um docente')]],
            EvaluationAdaptationCode::ClassificationSupportInstruments->value => ['references' => [$r('6', 'c)', 'A utilização de instrumentos de apoio à aplicação de critérios de classificação de provas para alunos com dislexia ou perturbação específica da linguagem, conforme previsto no Regulamento das provas de avaliação externa')]],
        ];
    }
}
