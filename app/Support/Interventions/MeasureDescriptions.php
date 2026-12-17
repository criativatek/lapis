<?php

namespace App\Support\Interventions;

use App\Models\EvaluationAdaptationCode;
use App\Models\SupportMeasureCode;

/**
 * One short sentence that says, in a teacher's words, what a measure or an
 * adaptation is — shown under its name where it is chosen, so that the choice
 * can be made without the diploma open beside it.
 *
 * Deliberately NOT the law: the legal designation, verbatim, is the
 * LegalReference's; these sentences are Lapispro's own, sober and general, and
 * say nothing a wording of the law would have to confirm (no level, no
 * article, no procedure). That is also why they are not versioned: a sentence
 * that would differ between two wordings does not belong here.
 */
final class MeasureDescriptions
{
    public static function forMeasure(SupportMeasureCode $code): string
    {
        return match ($code) {
            SupportMeasureCode::PedagogicalDifferentiation => __('Adequar estratégias, ritmos e materiais aos diferentes perfis da turma.'),
            SupportMeasureCode::CurricularAccommodation => __('Ajustes ao acesso ao currículo — organização, recursos, tempos, formas de participação — sem mudar as aprendizagens esperadas.'),
            SupportMeasureCode::CurricularEnrichment => __('Atividades que alargam ou aprofundam as aprendizagens previstas.'),
            SupportMeasureCode::ProSocialBehaviourPromotion => __('Promoção de comportamentos de cooperação, relação com os outros e participação.'),
            SupportMeasureCode::AcademicFocusSmallGroup => __('Trabalho em pequenos grupos, com foco em aprendizagens ou em comportamento.'),
            SupportMeasureCode::PsychopedagogicalTutoring => __('Tutoria preventiva e temporária, de natureza psicopedagógica ou de outro tipo.'),
            SupportMeasureCode::DifferentiatedCurricularPaths => __('Percurso com organização curricular própria.'),
            SupportMeasureCode::NonSignificantCurricularAdaptation => __('Alterações ao currículo que não comprometem as aprendizagens previstas nos documentos curriculares.'),
            SupportMeasureCode::PsychopedagogicalSupport => __('Apoio de natureza psicopedagógica.'),
            SupportMeasureCode::AnticipationLearningReinforcement => __('Trabalhar antes ou reforçar depois as aprendizagens da aula.'),
            SupportMeasureCode::TutorialSupport => __('Acompanhamento por um professor tutor.'),
            SupportMeasureCode::FlexibleAttendanceRegime => __('Assiduidade gerida de forma flexível e temporária, em percursos curriculares diferenciados.'),
            SupportMeasureCode::SubjectBySubjectYearAttendance => __('Frequência do ano de escolaridade disciplina a disciplina.'),
            SupportMeasureCode::SignificantCurricularAdaptation => __('Alterações ao currículo com introdução de outras aprendizagens substitutivas.'),
            SupportMeasureCode::IndividualTransitionPlan => __('Plano de preparação da transição para a vida pós-escolar.'),
            SupportMeasureCode::StructuredTeachingMethodologies => __('Ensino estruturado: organização previsível do espaço, do tempo e das tarefas.'),
            SupportMeasureCode::PersonalSocialAutonomySkills => __('Desenvolvimento da autonomia pessoal e social.'),
            SupportMeasureCode::AdditionalDifferentiatedCurricularPaths => __('Percurso orientado para o enriquecimento e o aprofundamento das aprendizagens, que pode flexibilizar a progressão, mediante aprovação ministerial.'),
        };
    }

    public static function forAdaptation(EvaluationAdaptationCode $code): ?string
    {
        return match ($code) {
            EvaluationAdaptationCode::DiversifiedCollectionInstruments => (string) __('Avaliar também por inquéritos, entrevistas, registos vídeo ou áudio.'),
            EvaluationAdaptationCode::AccessibleFormats => (string) __('Enunciados em braille, relevo, digitais ou com outro formato acessível.'),
            EvaluationAdaptationCode::SignLanguageInterpretation => (string) __('Interpretação dos enunciados e das respostas em língua gestual portuguesa.'),
            EvaluationAdaptationCode::SupportProducts => (string) __('Uso de produtos de apoio durante a prova (por exemplo, tecnologia de apoio).'),
            EvaluationAdaptationCode::ExtraTime => (string) __('Mais tempo para realizar a prova.'),
            EvaluationAdaptationCode::AnswerTranscription => (string) __('As respostas do aluno são transcritas por outra pessoa.'),
            EvaluationAdaptationCode::StatementReading => (string) __('Os enunciados são lidos em voz alta ao aluno.'),
            EvaluationAdaptationCode::SeparateRoom => (string) __('A prova é realizada numa sala à parte.'),
            EvaluationAdaptationCode::SupervisedBreaks => (string) __('Interrupções vigiadas durante a prova.'),
            EvaluationAdaptationCode::ColourCoding => (string) __('Cores nos enunciados para identificar partes ou instruções.'),
            EvaluationAdaptationCode::ClassificationSupportInstruments => (string) __('Critérios de classificação aplicados com instrumentos de apoio, para dislexia ou perturbação da linguagem.'),
            EvaluationAdaptationCode::RemoteProfessionalAptitudeExam => (string) __('Provas de aptidão profissional prestadas à distância, por meios eletrónicos.'),
            EvaluationAdaptationCode::LeavingTheRoom => (string) __('Ensino secundário, avaliação externa.'),
            EvaluationAdaptationCode::SpaceOrMaterialAdaptation => (string) __('Ensino secundário, avaliação externa.'),
            EvaluationAdaptationCode::DictionaryConsultation => (string) __('Ensino secundário, avaliação externa.'),
            EvaluationAdaptationCode::AdaptedTests => (string) __('Ensino secundário, avaliação externa.'),
            EvaluationAdaptationCode::SecondLanguageExam => (string) __('Ensino secundário, avaliação externa, com autorização do Júri Nacional de Exames.'),
            EvaluationAdaptationCode::TeacherAccompaniment => (string) __('Ensino secundário, avaliação externa, com autorização do Júri Nacional de Exames.'),
            EvaluationAdaptationCode::DigitalTests => (string) __('Ensino secundário, avaliação externa, com autorização do Júri Nacional de Exames.'),
            EvaluationAdaptationCode::EnlargedTests => (string) __('Ensino secundário, avaliação externa, com autorização do Júri Nacional de Exames.'),
            EvaluationAdaptationCode::TestReading,
            EvaluationAdaptationCode::InstructionComprehensionSupport,
            EvaluationAdaptationCode::SimplifiedWording,
            EvaluationAdaptationCode::ResponseFormatAdaptation,
            EvaluationAdaptationCode::InstrumentAdaptation,
            EvaluationAdaptationCode::DirectAnswerQuestions,
            EvaluationAdaptationCode::Other => null,
        };
    }
}
