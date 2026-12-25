<?php

namespace App\Support\Privacy;

use App\Models\EvaluationAdaptationCode;
use App\Models\EvidenceKind;
use App\Models\InterventionType;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use BackedEnum;

/**
 * WHAT THE NAME OF A MEASURE IS ALLOWED TO SAY TO A THIRD PARTY.
 *
 * THE DESIGNATION IS ITSELF INFORMATION. «Apoio psicopedagógico», «Adaptação
 * curricular significativa», «Tempo suplementar», «Instrumentos de apoio à
 * classificação — dislexia e perturbação da linguagem»: each is application
 * text and none is free text, and each tells whoever reads it that a child has a
 * psychological, a health or a specific educational need. Sending the
 * designation to a general-purpose engine is sending that fact, and the fact is
 * special-category data (ADR-0006, contract §2). Protecting it cannot depend on
 * the teacher noticing, request by request, that the field they are about to
 * send is one of those — so the protection is HERE, in the architecture: no
 * AI context takes a measure's name from the measure.
 *
 * TWO OUTCOMES, EXPLICIT FOR EVERY ITEM OF EVERY CATALOGUE:
 *
 *   a label     the designation is GENERALISED to one of a closed vocabulary
 *               (`vocabulary()`). A label is allowed only where it keeps the
 *               pedagogical use — «a support of this family has been tried», so a
 *               suggestion does not repeat it — and cannot be read as a statement
 *               about health, disability, protection, social or family context.
 *   null        the item is WITHHELD. Nothing about it leaves, not even a
 *               generic word, and NOT EVEN THAT IT EXISTS: no count, no line,
 *               no date, no state, no domain, no effectiveness, no review, and
 *               no total that would give the count back by subtraction. A
 *               request about a student who has withheld measures is the same
 *               request as one about a student who has none (see
 *               `authorisedInterventions()`).
 *
 * The rule of thumb that decided each line, written down so a reviewer can
 * disagree with a line rather than with a mood:
 *
 *   - a UNIVERSAL measure (artigo 8.º) or an ordinary teaching strategy is
 *     generalised; every pupil can have one;
 *   - a SELECTIVE or ADDITIONAL measure (artigos 9.º and 10.º), a psychological
 *     or psychopedagogical measure, an adaptation of the assessment process, an
 *     attention, behaviour or integration regulation, and every «Outro» is
 *     WITHHELD: the existence of the measure is what reveals the need;
 *   - an unknown code is WITHHELD. A catalogue item nobody classified fails
 *     `MeasureDisclosureTest`, and until somebody does it fails closed here.
 *
 * WHERE IT IS APPLIED: by every AI context that talks about measures, and
 * nowhere else may a context read a measure's name
 * (`AiSensitiveInformationArchitectureTest`). The exclusion happens BEFORE any
 * aggregation, count, sort, row limit, alert, positive point or serialisation,
 * so a withheld measure can neither be seen nor take the place of one that may
 * be sent.
 *
 * FREE TEXT IS THE OTHER HALF, AND IT IS NOT FULLY COVERED. A designation that a
 * teacher typed into a sentence cannot be generalised without rewriting the
 * sentence, so the designations of every WITHHELD item that are unambiguous are
 * also handed to `FreeTextGuard` (`withheldDesignations()`), which refuses the
 * request instead. The designations that are also ordinary teaching vocabulary
 * (`ORDINARY_IN_FREE_TEXT`) are NOT refused in free text, and a title written by
 * a teacher is never checked against the catalogue: what a teacher writes
 * deliberately in a text that goes to a writing assistant is theirs to decide.
 * Nothing in this class makes a free-text context free of measure names.
 */
final class MeasureDisclosure
{
    /** The five words a measure may be reduced to. Nothing else leaves. */
    public const SUPPORT = 'Apoio pedagógico';

    public const LANGUAGE = 'Apoio às competências de língua';

    public const STUDY = 'Apoio ao estudo e à organização';

    public const DIFFERENTIATION = 'Diferenciação pedagógica';

    public const SOCIAL = 'Promoção de competências sociais';

    /**
     * The code of an `InterventionType` → its generalised label, or null.
     *
     * @var array<string, string|null>
     */
    public const TYPES = [
        InterventionType::LearningReinforcement->value => self::SUPPORT,
        InterventionType::IndividualSupport->value => self::SUPPORT,
        InterventionType::SmallGroupSupport->value => self::SUPPORT,
        InterventionType::PedagogicalDifferentiation->value => self::DIFFERENTIATION,
        InterventionType::CurricularAccommodation->value => self::DIFFERENTIATION,
        // Selective and additional measures: the measure is the disclosure.
        InterventionType::NonSignificantCurricularAdaptation->value => null,
        InterventionType::SignificantCurricularAdaptation->value => null,
        // A psychologist is a clinical context, whatever the word «pedagógico».
        InterventionType::PsychopedagogicalSupport->value => null,
        InterventionType::TutorialSupport->value => self::SUPPORT,
        InterventionType::StatementInterpretationSupport->value => self::LANGUAGE,
        InterventionType::TextInterpretationSupport->value => self::LANGUAGE,
        InterventionType::WritingOrganizationSupport->value => self::LANGUAGE,
        InterventionType::TextPlanningSupport->value => self::LANGUAGE,
        InterventionType::TextRevisionSupport->value => self::LANGUAGE,
        InterventionType::GrammarSystematisation->value => self::LANGUAGE,
        InterventionType::OralSkillsSupport->value => self::LANGUAGE,
        // Adaptations of the assessment process: the need is what they reveal.
        InterventionType::StatementReading->value => null,
        InterventionType::AssessmentInstrumentAdaptation->value => null,
        InterventionType::ExtraTime->value => null,
        InterventionType::SeparateRoomAssessment->value => null,
        InterventionType::DirectAnswerQuestions->value => null,
        InterventionType::ClassificationSupportInstruments->value => null,
        InterventionType::StudyOrganizationSupport->value => self::STUDY,
        InterventionType::TimeManagementSupport->value => self::STUDY,
        InterventionType::AutonomyPromotion->value => self::STUDY,
        // Artigo 10.º of the 2018 wording: an additional measure.
        InterventionType::PersonalSocialAutonomySkills->value => null,
        // Attention and behaviour regulation read as a clinical or a disciplinary profile.
        InterventionType::AttentionRegulation->value => null,
        InterventionType::BehaviourRegulation->value => null,
        // «Integração» reads as social context (migration, isolation, protection).
        InterventionType::ClassIntegration->value => null,
        // Free: nobody classified what the teacher wrote.
        InterventionType::Other->value => null,
    ];

    /**
     * The code of a `SupportMeasureCode` → its generalised label, or null.
     *
     * ONLY ARTIGO 8.º (UNIVERSAL) IS GENERALISED. Naming a selective or an
     * additional measure is naming the level of support a child is under, which
     * is the very thing that must not leave — including the ones that read
     * like ordinary teaching («Apoio tutorial» framed as artigo 9.º).
     *
     * @var array<string, string|null>
     */
    public const MEASURES = [
        SupportMeasureCode::PedagogicalDifferentiation->value => self::DIFFERENTIATION,
        SupportMeasureCode::CurricularAccommodation->value => self::DIFFERENTIATION,
        SupportMeasureCode::CurricularEnrichment->value => self::DIFFERENTIATION,
        SupportMeasureCode::ProSocialBehaviourPromotion->value => self::SOCIAL,
        SupportMeasureCode::AcademicFocusSmallGroup->value => self::SUPPORT,
        SupportMeasureCode::DifferentiatedCurricularPaths->value => null,
        SupportMeasureCode::NonSignificantCurricularAdaptation->value => null,
        SupportMeasureCode::PsychopedagogicalSupport->value => null,
        SupportMeasureCode::AnticipationLearningReinforcement->value => null,
        SupportMeasureCode::TutorialSupport->value => null,
        SupportMeasureCode::SubjectBySubjectYearAttendance->value => null,
        SupportMeasureCode::SignificantCurricularAdaptation->value => null,
        SupportMeasureCode::IndividualTransitionPlan->value => null,
        SupportMeasureCode::StructuredTeachingMethodologies->value => null,
        SupportMeasureCode::PersonalSocialAutonomySkills->value => null,
        SupportMeasureCode::PsychopedagogicalTutoring->value => null,
        SupportMeasureCode::FlexibleAttendanceRegime->value => null,
        SupportMeasureCode::AdditionalDifferentiatedCurricularPaths->value => null,
    ];

    /**
     * The code of an `EvaluationAdaptationCode` → its generalised label, or null.
     *
     * EVERY ONE IS WITHHELD. An adaptation of the assessment process is
     * recorded because a child needs it — more time, a reader, a room apart,
     * sign language, accessible formats. «Tempo suplementar» alone is enough for
     * a reader to conclude a need, and there is no word that keeps the
     * pedagogical use of the fact and drops the inference.
     *
     * @var array<string, string|null>
     */
    public const ADAPTATIONS = [
        EvaluationAdaptationCode::StatementReading->value => null,
        EvaluationAdaptationCode::TestReading->value => null,
        EvaluationAdaptationCode::InstructionComprehensionSupport->value => null,
        EvaluationAdaptationCode::SimplifiedWording->value => null,
        EvaluationAdaptationCode::ResponseFormatAdaptation->value => null,
        EvaluationAdaptationCode::InstrumentAdaptation->value => null,
        EvaluationAdaptationCode::ExtraTime->value => null,
        EvaluationAdaptationCode::SeparateRoom->value => null,
        EvaluationAdaptationCode::DirectAnswerQuestions->value => null,
        EvaluationAdaptationCode::ClassificationSupportInstruments->value => null,
        EvaluationAdaptationCode::DiversifiedCollectionInstruments->value => null,
        EvaluationAdaptationCode::AccessibleFormats->value => null,
        EvaluationAdaptationCode::SignLanguageInterpretation->value => null,
        EvaluationAdaptationCode::SupportProducts->value => null,
        EvaluationAdaptationCode::AnswerTranscription->value => null,
        EvaluationAdaptationCode::SupervisedBreaks->value => null,
        EvaluationAdaptationCode::ColourCoding->value => null,
        EvaluationAdaptationCode::RemoteProfessionalAptitudeExam->value => null,
        EvaluationAdaptationCode::LeavingTheRoom->value => null,
        EvaluationAdaptationCode::SpaceOrMaterialAdaptation->value => null,
        EvaluationAdaptationCode::DictionaryConsultation->value => null,
        EvaluationAdaptationCode::AdaptedTests->value => null,
        EvaluationAdaptationCode::SecondLanguageExam->value => null,
        EvaluationAdaptationCode::TeacherAccompaniment->value => null,
        EvaluationAdaptationCode::DigitalTests->value => null,
        EvaluationAdaptationCode::EnlargedTests->value => null,
        EvaluationAdaptationCode::Other->value => null,
    ];

    /**
     * The code of an `EvidenceKind` → the label under which that kind of record
     * may be counted, or null.
     *
     * NEITHER IS A COUNT OF DISCIPLINARY OCCURRENCES, until a specific ground for
     * sending it is approved: it is withheld, and from the total, like the two
     * below.
     *
     * A COUNT OF «APOIO» OR «CONTACTO» RECORDS IS NOT A PEDAGOGICAL INDICATOR.
     * It says that somebody supported the child outside the classroom, or
     * spoke to the family, and a model asked about results needs neither. Both
     * are withheld, and withheld from the TOTAL too — otherwise the difference
     * between the total and the sum of the kinds would say what the kinds do
     * not.
     *
     * @var array<string, string|null>
     */
    public const EVIDENCE_KINDS = [
        EvidenceKind::Homework->value => 'Trabalho de casa',
        // A count of disciplinary occurrences (and the gravest severity) is not
        // sent to any AI context while no specific, approved ground exists for it.
        EvidenceKind::Incident->value => null,
        // Conduct in the other direction: kept out as well, or its count would give
        // the disciplinary one back by subtraction from the total.
        EvidenceKind::PositiveBehaviour->value => null,
        EvidenceKind::Participation->value => 'Participação',
        EvidenceKind::Progress->value => 'Progresso',
        EvidenceKind::Difficulty->value => 'Dificuldade',
        EvidenceKind::Support->value => null,
        EvidenceKind::Contact->value => null,
        EvidenceKind::Activity->value => 'Atividade',
        EvidenceKind::Note->value => 'Observação',
        EvidenceKind::Lateness->value => 'Atraso',
        EvidenceKind::MissingMaterial->value => 'Falta de material',
        // Fase 1 dos registos — retidos até haver um fundamento aprovado para os enviar: a
        // observação comportamental é conduta (como as duas acima), o empenho é uma apreciação
        // sobre o aluno, e o equipamento indisponível não é um indicador pedagógico.
        EvidenceKind::BehaviourObservation->value => null,
        EvidenceKind::Engagement->value => null,
        EvidenceKind::EquipmentUnavailable->value => null,
    ];

    /**
     * Every label a measure may be reduced to.
     *
     * @return list<string>
     */
    public static function vocabulary(): array
    {
        return [self::SUPPORT, self::LANGUAGE, self::STUDY, self::DIFFERENTIATION, self::SOCIAL];
    }

    public static function isVocabulary(string $label): bool
    {
        return in_array(trim($label), self::vocabulary(), strict: true);
    }

    /**
     * The label an intervention may travel under, or null when it travels
     * under none.
     *
     * THE MOST RESTRICTIVE OF ITS PARTS WINS. An intervention can carry a
     * pedagogical type, a legal measure and an adaptation at once; if any of
     * them is withheld the intervention is withheld, and a selective or
     * additional LEVEL withholds it whatever its type reads like.
     *
     * @param  array<string, mixed>  $row  an intervention row of `BuildStudentProgress`
     */
    public static function forIntervention(array $row): ?string
    {
        $type = self::code($row['type_code'] ?? null);
        $adaptation = self::code($row['evaluation_adaptation_code'] ?? null);

        // Every legal measure, the one the row stores and the ones it is
        // framed under, each with its level.
        $measures = [];

        if (($single = self::code($row['support_measure_code'] ?? null)) !== null) {
            $measures[] = ['code' => $single, 'level' => self::code($row['support_measure_level'] ?? null)];
        }

        foreach ((array) ($row['support_measures'] ?? []) as $measure) {
            if (is_array($measure)) {
                $measures[] = ['code' => self::code($measure['code'] ?? null), 'level' => self::code($measure['level'] ?? null)];
            }
        }

        // Nothing structured to read: only a title the teacher typed. Counted,
        // never named. Same for a measure that belongs to a support record, and
        // for one that is legally framed without saying how.
        if ($type === null && $adaptation === null && $measures === []) {
            return null;
        }

        if (($row['belongs_to_support_record'] ?? false) === true) {
            return null;
        }

        if (($row['legal_framed'] ?? false) === true && $measures === []) {
            return null;
        }

        if ($adaptation !== null && self::lookup(self::ADAPTATIONS, $adaptation) === null) {
            return null;
        }

        // The level alone withholds, whatever the type reads like; so does a
        // legal measure that is not universal, and an unknown one.
        $level = self::code($row['support_measure_level'] ?? null);

        if ($level !== null && $level !== SupportMeasureLevel::Universal->value) {
            return null;
        }

        $labels = [];

        if ($type !== null) {
            $label = self::lookup(self::TYPES, $type);

            if ($label === null) {
                return null;
            }

            $labels[] = $label;
        }

        foreach ($measures as $measure) {
            $label = $measure['code'] === null ? null : self::lookup(self::MEASURES, $measure['code']);

            if ($label === null || ($measure['level'] !== null && $measure['level'] !== SupportMeasureLevel::Universal->value)) {
                return null;
            }

            $labels[] = $label;
        }

        return $labels[0] ?? null;
    }

    /**
     * What may be said about a set of interventions: the distinct generalised
     * labels, and how many interventions have none.
     *
     * THE COUNT OF WITHHELD ROWS IS FOR LOCAL USE (the audit trail) AND MUST NOT
     * BE WRITTEN INTO ANY REQUEST.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{labels: list<string>, withheld: int}
     */
    public static function summarise(array $rows): array
    {
        $labels = [];
        $withheld = 0;

        foreach ($rows as $row) {
            $label = self::forIntervention($row);

            if ($label === null) {
                $withheld++;

                continue;
            }

            $labels[$label] = true;
        }

        return ['labels' => array_keys($labels), 'withheld' => $withheld];
    }

    /**
     * Re-checks a list of labels that somebody else assembled: a label that is
     * not in the closed vocabulary is not sent, it is counted.
     *
     * DEFENCE IN DEPTH, NOT THE PRIMARY GUARD. A caller that passes the
     * designation of a catalogue item (the way it used to) gets it withheld here.
     *
     * @param  list<string>  $labels
     * @return array{labels: list<string>, withheld: int}
     */
    public static function onlyVocabulary(array $labels): array
    {
        $kept = [];
        $withheld = 0;

        foreach ($labels as $label) {
            if (self::isVocabulary($label)) {
                $kept[trim($label)] = true;
            } else {
                $withheld++;
            }
        }

        return ['labels' => array_keys($kept), 'withheld' => $withheld];
    }

    /**
     * The interventions an AI context may speak about, as the same shape
     * `BuildStudentProgress::interventions()` returns — and nothing else.
     *
     * A WITHHELD ROW IS REMOVED BEFORE ANYTHING IS COUNTED. `total`,
     * `individual` and `needing_review` are recomputed from the rows that stay,
     * so they cannot give the withheld ones back by subtraction, and a caller
     * that later applies a row limit takes the first N of what may be sent
     * rather than the first N of everything. A student whose interventions are
     * all withheld comes out exactly like a student with none.
     *
     * @param  array<string, mixed>  $interventions  the `interventions` block of `BuildStudentProgress`
     * @return array{total: int, individual: int, needing_review: int, rows: list<array<string, mixed>>}
     */
    public static function authorisedInterventions(array $interventions): array
    {
        $rows = [];

        foreach ((array) ($interventions['rows'] ?? []) as $row) {
            if (is_array($row) && self::forIntervention($row) !== null) {
                $rows[] = $row;
            }
        }

        return [
            'total' => count($rows),
            'individual' => count(array_filter($rows, fn (array $row): bool => ($row['is_individual'] ?? false) === true)),
            'needing_review' => count(array_filter($rows, fn (array $row): bool => ($row['needs_review'] ?? false) === true)),
            'rows' => $rows,
        ];
    }

    /** The label under which a kind of record may be counted, or null when it is withheld. */
    public static function evidenceKind(mixed $code): ?string
    {
        $code = self::code($code);

        return $code === null ? null : self::lookup(self::EVIDENCE_KINDS, $code);
    }

    /**
     * The designations of withheld measures that a free text may NOT name: each
     * is unambiguous — it denotes a measure, a legal level or an adaptation of
     * the assessment process, and nothing else. `FreeTextGuard` refuses a text
     * that contains one, because a sentence cannot be generalised without being
     * rewritten.
     *
     * Written out rather than read from the enums: the guard is used by code
     * that has no translator, and a list in a file is reviewed where a call to
     * `label()` is not. `MeasureDisclosureTest` compares both lists below with
     * the labels of the catalogue, so a new or renamed designation fails until
     * somebody puts it on one of the two.
     *
     * @var list<string>
     */
    public const REFUSED_IN_FREE_TEXT = [
        'Adaptação curricular não significativa',
        'Adaptação curricular significativa',
        'Adaptações curriculares não significativas',
        'Adaptações curriculares significativas',
        'Apoio psicopedagógico',
        'Tutorias psicopedagógicas e outros tipos de apoio tutorial preventivo e temporário',
        'Leitura de enunciados em situação de avaliação',
        'Tempo suplementar em situação de avaliação',
        'Tempo suplementar',
        'Realização de prova em sala à parte',
        'Realização da prova em sala à parte',
        'Instrumentos de apoio à classificação — dislexia e perturbação da linguagem',
        'Desenvolvimento de competências de autonomia pessoal e social',
        'Regulação da atenção/concentração',
        'Regulação comportamental',
        'Integração/adaptação à turma',
        'Percursos curriculares diferenciados',
        'Desenvolvimento de percursos curriculares diferenciados',
        'Frequência do ano de escolaridade por disciplinas',
        'Plano individual de transição',
        'Desenvolvimento de metodologias e estratégias de ensino estruturado',
        'Gestão flexível e temporária do regime de assiduidade',
        'Enunciados em formatos acessíveis',
        'Interpretação em LGP',
        'Utilização de produtos de apoio',
        'Transcrição das respostas',
        'Pausas vigiadas',
        'Código de identificação de cores nos enunciados',
        'Realização de provas adaptadas',
        'Realização de provas ampliadas',
        'Realização de exame de português língua segunda (PL2)',
    ];

    /**
     * The designations of withheld measures that are ALSO ordinary teaching or
     * test-design vocabulary, and that a text may therefore name: refusing «apoio
     * tutorial» or «questões de resposta direta» would refuse a report about an
     * ordinary class. They are withheld from structured context all the same —
     * there the designation is read as the measure.
     *
     * @var list<string>
     */
    public const ORDINARY_IN_FREE_TEXT = [
        'Apoio tutorial',
        'Antecipação e reforço das aprendizagens',
        'Questões de resposta direta',
        'Leitura de enunciados',
        'Leitura da prova',
        'Apoio na compreensão das instruções',
        'Simplificação da formulação dos enunciados',
        'Adaptação do formato da resposta',
        'Adaptação do elemento de avaliação',
        'Diversificação dos instrumentos de recolha de informação',
        'Saída da sala durante a realização da prova/exame',
        'Adaptação do espaço ou do material',
        'Consulta de dicionário de língua portuguesa',
        'Acompanhamento por um docente',
        'Realização de provas digitais, com ou sem figuras',
        'Prestação à distância das provas de aptidão profissional',
    ];

    /**
     * What `FreeTextGuard` refuses: see `REFUSED_IN_FREE_TEXT`.
     *
     * @return list<string>
     */
    public static function withheldDesignations(): array
    {
        return self::REFUSED_IN_FREE_TEXT;
    }

    /**
     * The designation, from the catalogue itself, of every WITHHELD item of
     * more than one word — what the two lists above have to cover exactly.
     * Needs the translator, so it is for tests and tooling, not for the guard.
     *
     * @return list<string>
     */
    public static function withheldCatalogueDesignations(): array
    {
        $designations = [];

        foreach ([
            [self::TYPES, InterventionType::class],
            [self::MEASURES, SupportMeasureCode::class],
            [self::ADAPTATIONS, EvaluationAdaptationCode::class],
        ] as [$map, $enum]) {
            foreach ($map as $code => $generalised) {
                $label = $generalised === null ? $enum::tryFrom((string) $code)?->label() : null;

                if ($label !== null && str_contains($label, ' ')) {
                    $designations[$label] = true;
                }
            }
        }

        return array_keys($designations);
    }

    /**
     * The catalogues this class has to classify, with the codes each actually
     * has — what `MeasureDisclosureTest` compares the maps against.
     *
     * @return array<string, list<string>>
     */
    public static function catalogues(): array
    {
        return [
            'types' => array_map(fn (InterventionType $case): string => $case->value, InterventionType::cases()),
            'measures' => array_map(fn (SupportMeasureCode $case): string => $case->value, SupportMeasureCode::cases()),
            'adaptations' => array_map(fn (EvaluationAdaptationCode $case): string => $case->value, EvaluationAdaptationCode::cases()),
            'evidence_kinds' => array_map(fn (EvidenceKind $case): string => $case->value, EvidenceKind::cases()),
        ];
    }

    /**
     * A code that is not in the map is withheld: an unclassified item fails
     * closed (the test is what makes somebody classify it).
     *
     * @param  array<string, string|null>  $map
     */
    private static function lookup(array $map, string $code): ?string
    {
        return $map[$code] ?? null;
    }

    private static function code(mixed $value): ?string
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}
