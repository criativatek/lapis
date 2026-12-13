<?php

namespace App\Models;

/**
 * An adaptation to the assessment process (§12.3 of the module brief).
 *
 * Deliberately separate from SupportMeasureLevel: using one of these says
 * nothing about whether the student is under universal, selective or additional
 * measures. A teacher may read a statement aloud to a whole class as ordinary
 * practice. The app records the adaptation and leaves the level unspecified —
 * it never infers one from the other.
 *
 * These are operational adaptations, not legal categories. Adding one to an
 * intervention never implies a formal measure of any level.
 */
enum EvaluationAdaptationCode: string
{
    case StatementReading = 'statement_reading';
    case TestReading = 'test_reading';
    case InstructionComprehensionSupport = 'instruction_comprehension_support';
    case SimplifiedWording = 'simplified_wording';
    case ResponseFormatAdaptation = 'response_format_adaptation';
    case InstrumentAdaptation = 'instrument_adaptation';
    case ExtraTime = 'extra_time';
    case SeparateRoom = 'separate_room';
    case DirectAnswerQuestions = 'direct_answer_questions';

    /**
     * Instruments that support the classification of a student with dyslexia or
     * a language disorder — the specific grids and criteria a teacher applies
     * when classifying, so that the disorder is not itself what is graded.
     *
     * It is an adaptation to the assessment PROCESS and nothing else. It is not
     * universal, not selective and not additional, and using it says nothing
     * about the student's formal status: a teacher may apply it to a student
     * under no measure at all. Its existence does not depend on any future
     * diploma — it describes something teachers do under the regime in force.
     */
    case ClassificationSupportInstruments = 'classification_support_instruments';

    // Completing the list of artigo 28.º of Decreto-Lei n.º 54/2018 (contributo
    // 3, 2026-12-13). Which alínea each one is, in which wording, and whether a
    // wording names it at all is the framework's business
    // (PortugueseInclusiveEducationRegime::adaptations()), never this enum's.
    case DiversifiedCollectionInstruments = 'diversified_collection_instruments';
    case AccessibleFormats = 'accessible_formats';
    case SignLanguageInterpretation = 'sign_language_interpretation';
    case SupportProducts = 'support_products';
    case AnswerTranscription = 'answer_transcription';
    case SupervisedBreaks = 'supervised_breaks';
    case ColourCoding = 'colour_coding';
    case RemoteProfessionalAptitudeExam = 'remote_professional_aptitude_exam';
    case LeavingTheRoom = 'leaving_the_room';
    case SpaceOrMaterialAdaptation = 'space_or_material_adaptation';
    case DictionaryConsultation = 'dictionary_consultation';
    case AdaptedTests = 'adapted_tests';
    case SecondLanguageExam = 'second_language_exam';
    case TeacherAccompaniment = 'teacher_accompaniment';
    case DigitalTests = 'digital_tests';
    case EnlargedTests = 'enlarged_tests';

    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::StatementReading => __('Leitura de enunciados'),
            self::TestReading => __('Leitura da prova'),
            self::InstructionComprehensionSupport => __('Apoio na compreensão das instruções'),
            self::SimplifiedWording => __('Simplificação da formulação dos enunciados'),
            self::ResponseFormatAdaptation => __('Adaptação do formato da resposta'),
            self::InstrumentAdaptation => __('Adaptação do elemento de avaliação'),
            self::ExtraTime => __('Tempo suplementar'),
            self::SeparateRoom => __('Realização da prova em sala à parte'),
            self::DirectAnswerQuestions => __('Questões de resposta direta'),
            self::ClassificationSupportInstruments => __('Instrumentos de apoio à classificação — dislexia e perturbação da linguagem'),
            self::DiversifiedCollectionInstruments => __('Diversificação dos instrumentos de recolha de informação'),
            self::AccessibleFormats => __('Enunciados em formatos acessíveis'),
            self::SignLanguageInterpretation => __('Interpretação em LGP'),
            self::SupportProducts => __('Utilização de produtos de apoio'),
            self::AnswerTranscription => __('Transcrição das respostas'),
            self::SupervisedBreaks => __('Pausas vigiadas'),
            self::ColourCoding => __('Código de identificação de cores nos enunciados'),
            self::RemoteProfessionalAptitudeExam => __('Prestação à distância das provas de aptidão profissional'),
            self::LeavingTheRoom => __('Saída da sala durante a realização da prova/exame'),
            self::SpaceOrMaterialAdaptation => __('Adaptação do espaço ou do material'),
            self::DictionaryConsultation => __('Consulta de dicionário de língua portuguesa'),
            self::AdaptedTests => __('Realização de provas adaptadas'),
            self::SecondLanguageExam => __('Realização de exame de português língua segunda (PL2)'),
            self::TeacherAccompaniment => __('Acompanhamento por um docente'),
            self::DigitalTests => __('Realização de provas digitais, com ou sem figuras'),
            self::EnlargedTests => __('Realização de provas ampliadas'),
            self::Other => __('Outra'),
        };
    }
}
