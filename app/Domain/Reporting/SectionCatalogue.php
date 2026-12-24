<?php

namespace App\Domain\Reporting;

use App\Models\ReportType;

/**
 * THE STRUCTURE OF EACH REPORT TYPE, IN ONE PLACE.
 *
 * The order here is the order on the page, in the editor, in the preview, in
 * the PDF and in the Word file. There is no second list anywhere: a section
 * added here appears everywhere, and one removed here disappears from new
 * reports without touching a single finalized document — those carry their own
 * copy of the structure they were written with (§38).
 *
 * WHAT IS BASE AND WHAT IS NOT (§4). A section is Base when the sentences it
 * produces are descriptions of data that already exists: how many students,
 * which domain averaged highest, what the teacher stated about the planning.
 * A section requires `report_pedagogical_analysis` when producing it means
 * INTERPRETING — naming a difficulty, characterising an attitude, proposing a
 * measure. The line is §13's: a low result in Escrita supports «resultados
 * menos consistentes no domínio da Escrita» and does not support «falta de
 * estudo», and no plan changes that.
 *
 * The class structure follows the reference document's four blocks (§5) and
 * expands them, keeping their order: what the class is, how it did, why, and
 * what comes next.
 */
class SectionCatalogue
{
    /** The capability that separates a descriptive report from an analytical one. */
    public const PEDAGOGICAL_MODULE = 'report_pedagogical_analysis';

    /**
     * Sections the writing assistant is not allowed near (§34 of the IA brief).
     *
     * NOT «SECTIONS WITH TABLES». Almost every section carries structured data
     * beside its text, and that data is never sent anywhere and never touched —
     * the tables are safe by construction. What is listed here is text that is
     * not prose in the first place:
     *
     *   identification   states who and what the document is about. Rewording
     *                    the sentence that fixes the subject of a report is a
     *                    change of identity, not of style.
     *
     *   scope            states the stretch of time everything below is true
     *                    of. §3 forbids changing the temporal scope, and the
     *                    safest way to honour that is not to offer it.
     *
     *   timeline         is a listing, and its lead sentence exists to say how
     *                    many rows follow and whether they name anybody. Its
     *                    rows are the teacher's own words about a child, which
     *                    this module has never been allowed to rephrase.
     *
     *   attendance       (turma e individual) is a table of counts read
     *                    straight from `lesson_attendances` — «12 presenças,
     *                    2 faltas, 1 aula sem registo» is not a sentence a
     *                    writing assistant may touch, because rewording it is
     *                    the one way a fabricated number could sneak into an
     *                    otherwise mechanical count.
     *
     *   student_measures (medidas do relatório individual, EE21) separa o previsto, o
     *                    registado sobre a aplicação e a apreciação. Reescrever a frase
     *                    é a maneira de um bloco passar a concluir pelo outro, e os
     *                    textos são do professor sobre um aluno.
     *
     *   students_requiring_attention (alunos que requerem acompanhamento particular)
     *                    compõe «— <aluno>: <nota do professor>»: texto livre sobre um
     *                    aluno concreto, ligado ao seu nome, que o próprio modelo cifra
     *                    por ser sensível (`Report::casts()`). É a razão que já exclui
     *                    `records_timeline`, com o nome colado à nota. A composição, a
     *                    edição manual, a consulta e a exportação ficam intactas.
     *
     *   interventions_summary, student_records
     *                    compõem, sem IA, contagens e rótulos de intervenções («foram
     *                    registadas três intervenções dirigidas ao aluno», «intervenções
     *                    de <tipo>», o título de uma medida destacada). Essas frases
     *                    contam e nomeiam também as medidas que `MeasureDisclosure` retira
     *                    de todos os contextos de IA, e o texto composto não distingue
     *                    umas das outras: não há filtragem fiável do texto já composto,
     *                    por isso a reescrita por IA fica desligada nestas duas secções
     *                    (a edição manual é integral). Texto que o professor acrescente à
     *                    mão nelas continua a ser dele; só deixa de poder ser reescrito.
     *
     *   class_records, records_summary, records_distribution
     *                    compõem, sem IA, a contagem e a repartição dos registos do
     *                    caderno por tipo, valência e mês: incluem as ocorrências
     *                    disciplinares («18 ocorrências disciplinares envolvendo 7 alunos»)
     *                    e os registos de apoio e de contacto, que nenhum contexto de IA
     *                    pode conter nem contar. Os números seguem mascarados, mas a
     *                    existência e o tipo não, e o texto composto não separa o que pode
     *                    ser dito do que não pode: por isso a reescrita por IA fica
     *                    desligada nestas três secções, enquanto não houver composição
     *                    própria sem esses tipos. A composição convencional, a edição
     *                    manual, a consulta e a exportação ficam intactas.
     *
     *   synthesis_*      (a síntese de avaliação do acompanhamento, E13) — TODAS as
     *                    secções. Dados sobre um aluno acompanhado nunca chegam a
     *                    um motor de IA (D9), e cada frase é a composição
     *                    determinística do que foi registado: reescrevê-la é a
     *                    maneira de uma conclusão que os registos não sustentam
     *                    entrar no documento. Coberto também por
     *                    AccompanimentAiExclusionTest e por `{report}` nunca
     *                    resolver uma síntese.
     *
     *   handover_*       (a síntese de passagem de testemunho, E15-6) — TODAS as
     *                    secções. É um documento sobre a turma inteira, com sumários,
     *                    medidas e, se o autor o escolher, nomes de alunos; compõe-se
     *                    sem IA e nenhuma parte dele é enviada a um motor — nem a nota
     *                    de quem passa a turma, que é texto livre sobre alunos.
     *                    ReportWritingAssistant recusa o tipo inteiro, além desta lista.
     *
     * A key not on this list is rewritable. The list is short because the
     * question «is this prose?» has an obvious answer for everything else.
     *
     * @var list<SectionKey>
     */
    protected const NOT_REWRITABLE = [
        SectionKey::ClassIdentification,
        SectionKey::StudentIdentification,
        SectionKey::RecordsScope,
        SectionKey::SchoolScope,
        SectionKey::RecordsTimeline,
        SectionKey::StudentsRequiringAttention,
        SectionKey::ClassAttendance,
        SectionKey::ClassLessons,
        SectionKey::StudentAttendance,
        SectionKey::StudentMeasures,
        SectionKey::InterventionsSummary,
        SectionKey::StudentRecords,
        SectionKey::ClassRecords,
        SectionKey::RecordsSummary,
        SectionKey::RecordsDistribution,
        SectionKey::SynthesisScope,
        SectionKey::SynthesisInterventions,
        SectionKey::SynthesisActivities,
        SectionKey::SynthesisGoals,
        SectionKey::SynthesisMeasures,
        SectionKey::SynthesisObservations,
        SectionKey::SynthesisNextSteps,
        SectionKey::HandoverScope,
        SectionKey::HandoverClass,
        SectionKey::HandoverWork,
        SectionKey::HandoverAssessment,
        SectionKey::HandoverMeasures,
        SectionKey::HandoverStudents,
        SectionKey::HandoverPending,
        SectionKey::HandoverNote,
        SectionKey::YearEndContinuous,
        SectionKey::YearEndStudents,
        SectionKey::StudentYearEnd,
    ];

    /**
     * NOT REWRITABLE IN ONE TYPE OF REPORT ONLY — a block of its own, apart
     * from `NOT_REWRITABLE` (which holds in every report).
     *
     *   student / behaviour_attitude (comportamento e atitude, relatório individual)
     *                    é um juízo sobre a conduta de UM aluno concreto, com a
     *                    observação livre do professor (decisão do responsável,
     *                    22/12/2026). No relatório de turma a mesma secção descreve
     *                    a turma e continua reescrevível. A composição, a consulta,
     *                    a edição manual, a impressão e a exportação ficam intactas.
     *
     * @var array<string, list<SectionKey>> report type value => keys
     */
    protected const NOT_REWRITABLE_IN = [
        'student' => [SectionKey::BehaviourAttitude],
    ];

    /** Whether the writing assistant may be offered for this section at all. */
    public static function isRewritable(SectionKey $key): bool
    {
        return ! in_array($key, self::NOT_REWRITABLE, strict: true);
    }

    /** Whether the writing assistant may be offered for this section in a report of this type. */
    public static function isRewritableIn(ReportType $type, SectionKey $key): bool
    {
        return self::isRewritable($key)
            && ! in_array($key, self::NOT_REWRITABLE_IN[$type->value] ?? [], strict: true);
    }

    /**
     * The keys of every section of this type that may be reworded.
     *
     * @return list<string>
     */
    public static function rewritableKeysFor(ReportType $type): array
    {
        return array_values(array_map(
            fn (SectionDefinition $definition): string => $definition->key->value,
            array_filter(
                self::for($type),
                fn (SectionDefinition $definition): bool => self::isRewritableIn($type, $definition->key),
            ),
        ));
    }

    /**
     * @return list<SectionDefinition>
     */
    public static function for(ReportType $type): array
    {
        return match ($type) {
            ReportType::SchoolClass => self::classSections(),
            ReportType::Student => self::studentSections(),
            ReportType::Records => self::recordsSections(),
            ReportType::School => self::schoolSections(),
            ReportType::AccompanimentSynthesis => self::synthesisSections(),
            ReportType::ClassHandover => self::handoverSections(),
        };
    }

    /**
     * @return list<SectionDefinition>
     */
    protected static function classSections(): array
    {
        return [
            new SectionDefinition(
                SectionKey::ClassIdentification,
                'Identificação e caracterização da turma',
            ),
            new SectionDefinition(
                SectionKey::OverallAssessment,
                'Síntese da avaliação global',
                yearEndIncluded: false,
                yearEndHeading: 'Síntese da avaliação global — leitura estatística no fecho do {period}',
                periodStatistics: true,
            ),
            new SectionDefinition(
                SectionKey::ClassDistribution,
                'Distribuição das classificações atribuídas',
                yearEndIncluded: false,
                yearEndHeading: 'Distribuição das classificações atribuídas — leitura estatística no fecho do {period}',
                periodStatistics: true,
            ),
            new SectionDefinition(
                SectionKey::DomainResults,
                'Análise dos resultados por domínio',
                yearEndIncluded: false,
                yearEndHeading: 'Análise dos resultados por domínio — leitura estatística no fecho do {period}',
                periodStatistics: true,
            ),
            new SectionDefinition(
                SectionKey::ClassEvolution,
                'Evolução da turma',
                yearEndIncluded: false,
                yearEndHeading: 'Evolução da turma — leitura estatística no fecho do {period}',
                periodStatistics: true,
            ),
            // Só tem conteúdo num relatório sobre o momento «final do ano»: copia a avaliação
            // contínua que o encerramento congelou, sem a recalcular. A versão por aluno
            // nomeia-os, por isso nasce desligada (§28, §57).
            new SectionDefinition(
                SectionKey::YearEndContinuous,
                'Avaliação contínua do ano (registada no encerramento)',
                yearEndOnly: true,
            ),
            new SectionDefinition(
                SectionKey::YearEndStudents,
                'Avaliação contínua do ano por aluno',
                defaultIncluded: false,
                mayNameStudents: true,
                yearEndOnly: true,
            ),
            // Off by default: the reference structure does not ask for it, and
            // a student's own reading of themselves is not something a class
            // report needs unless the teacher wants it there (§45).
            new SectionDefinition(
                SectionKey::ClassSelfAssessment,
                'Autoavaliação dos alunos',
                defaultIncluded: false,
            ),
            new SectionDefinition(
                SectionKey::ClassRecords,
                'Registos do período',
                yearEndHeading: 'Registos do ano letivo',
            ),
            // Uma linha por aluno — a mesma razão que já desliga
            // `RecordsTimeline` e `StudentsRequiringAttention` por omissão:
            // nomear cada aluno numa tabela de turma é uma decisão do
            // professor, não um ponto de partida (§28, §57). Requer o módulo
            // `lessons`: a assiduidade vive nas Aulas, não na avaliação.
            new SectionDefinition(
                SectionKey::ClassAttendance,
                'Assiduidade',
                module: 'lessons',
                defaultIncluded: false,
                mayNameStudents: true,
            ),
            // Contagens de aulas e detalhe cronológico (0.146.0). Não nomeia
            // alunos nem traz o motivo de uma ausência do professor.
            new SectionDefinition(
                SectionKey::ClassLessons,
                'Aulas previstas e lecionadas',
                module: 'lessons',
            ),
            // The teacher's own statement about the planning. Descriptive, not
            // inferred — the system knows nothing about it until they say so,
            // and then it only writes the sentence (§18).
            new SectionDefinition(
                SectionKey::PlanningCompliance,
                'Cumprimento da planificação',
                needsTeacherInput: true,
            ),
            // What was actually registered in Intervenções. Listing real
            // records is description; proposing new ones is not (§19).
            new SectionDefinition(
                SectionKey::InterventionsSummary,
                'Estratégias e medidas implementadas',
            ),
            new SectionDefinition(
                SectionKey::BehaviourAttitude,
                'Comportamento e atitude face às aprendizagens',
                module: self::PEDAGOGICAL_MODULE,
                needsTeacherInput: true,
            ),
            new SectionDefinition(
                SectionKey::Difficulties,
                'Principais dificuldades identificadas',
                module: self::PEDAGOGICAL_MODULE,
                needsTeacherInput: true,
            ),
            new SectionDefinition(
                SectionKey::ImprovementProposals,
                'Propostas de superação das dificuldades',
                module: self::PEDAGOGICAL_MODULE,
                needsTeacherInput: true,
            ),
            // OFF BY DEFAULT AND NAMES PEOPLE. A class report is aggregate
            // until a teacher decides otherwise; this is the one section that
            // can put a minor's name on it, and it is never ticked for them
            // (§28, §57).
            new SectionDefinition(
                SectionKey::StudentsRequiringAttention,
                'Alunos que requerem acompanhamento particular',
                module: self::PEDAGOGICAL_MODULE,
                defaultIncluded: false,
                needsTeacherInput: true,
                mayNameStudents: true,
            ),
            new SectionDefinition(
                SectionKey::FinalSynthesis,
                'Síntese final e perspetivas',
            ),
        ];
    }

    /**
     * @return list<SectionDefinition>
     */
    protected static function studentSections(): array
    {
        return [
            new SectionDefinition(
                SectionKey::StudentIdentification,
                'Identificação',
            ),
            new SectionDefinition(
                SectionKey::StudentSynthesis,
                'Síntese global',
                yearEndIncluded: false,
                yearEndHeading: 'Síntese global — leitura estatística no fecho do {period}',
                periodStatistics: true,
            ),
            new SectionDefinition(
                SectionKey::StudentDomainPerformance,
                'Desempenho por domínio',
                yearEndIncluded: false,
                yearEndHeading: 'Desempenho por domínio — leitura estatística no fecho do {period}',
                periodStatistics: true,
            ),
            new SectionDefinition(
                SectionKey::StudentEvolution,
                'Evolução',
                yearEndIncluded: false,
                yearEndHeading: 'Evolução — leitura estatística no fecho do {period}',
                periodStatistics: true,
            ),
            new SectionDefinition(
                SectionKey::StudentClassification,
                'Classificação atribuída',
                yearEndIncluded: false,
                yearEndHeading: 'Classificação atribuída — leitura estatística no fecho do {period}',
                periodStatistics: true,
            ),
            new SectionDefinition(
                SectionKey::StudentYearEnd,
                'Avaliação contínua do ano (registada no encerramento)',
                yearEndOnly: true,
            ),
            new SectionDefinition(
                SectionKey::StudentSelfAssessment,
                'Autoavaliação',
            ),
            new SectionDefinition(
                SectionKey::StudentRecords,
                'Registos e intervenções',
            ),
            // OPCIONAL E DESLIGADA (EE21): leva o que foi escrito sobre as medidas do aluno, e
            // num relatório que sai para a família isso é uma decisão do professor.
            new SectionDefinition(
                SectionKey::StudentMeasures,
                'Medidas: previsto, aplicação e apreciação',
                module: 'interventions',
                defaultIncluded: false,
            ),
            // A report about ONE student already names them (§28 does not
            // apply here the way it does on the class report), so this stays
            // on by default like `StudentRecords`. Still gated on `lessons`:
            // a Base organization without Aulas has no attendance to show.
            new SectionDefinition(
                SectionKey::StudentAttendance,
                'Assiduidade',
                module: 'lessons',
            ),
            new SectionDefinition(
                SectionKey::BehaviourAttitude,
                'Comportamento e atitude face às aprendizagens',
                module: self::PEDAGOGICAL_MODULE,
                needsTeacherInput: true,
            ),
            new SectionDefinition(
                SectionKey::Difficulties,
                'Dificuldades identificadas',
                module: self::PEDAGOGICAL_MODULE,
                needsTeacherInput: true,
            ),
            new SectionDefinition(
                SectionKey::ImprovementProposals,
                'Estratégias e propostas de superação',
                module: self::PEDAGOGICAL_MODULE,
                needsTeacherInput: true,
            ),
            new SectionDefinition(
                SectionKey::FinalSynthesis,
                'Síntese final',
            ),
        ];
    }

    /**
     * @return list<SectionDefinition>
     */
    protected static function recordsSections(): array
    {
        return [
            new SectionDefinition(
                SectionKey::RecordsScope,
                'Âmbito do relatório',
            ),
            new SectionDefinition(
                SectionKey::RecordsSummary,
                'Síntese',
            ),
            new SectionDefinition(
                SectionKey::RecordsDistribution,
                'Distribuição por categoria',
            ),
            // The «detalhado» mode of §23. Off by default because a
            // chronological listing is long and, when it names students, is the
            // most identifying thing this module produces.
            new SectionDefinition(
                SectionKey::RecordsTimeline,
                'Cronologia detalhada',
                defaultIncluded: false,
                mayNameStudents: true,
            ),
            new SectionDefinition(
                SectionKey::FinalSynthesis,
                'Síntese final',
                defaultIncluded: false,
            ),
        ];
    }

    /**
     * @return list<SectionDefinition>
     */
    protected static function schoolSections(): array
    {
        return [
            new SectionDefinition(SectionKey::SchoolScope, 'Identificação e âmbito'),
            // Before any figure: how much of the school this actually describes.
            // A distribution over 3 of 40 classes is not a school's results, and
            // saying so first is not a caveat, it is the finding (§27).
            new SectionDefinition(SectionKey::SchoolCoverage, 'Cobertura dos dados'),
            new SectionDefinition(SectionKey::SchoolOverview, 'Turmas, alunos e disciplinas'),
            new SectionDefinition(SectionKey::SchoolResults, 'Classificações atribuídas e taxa de sucesso'),
            new SectionDefinition(SectionKey::SchoolByYear, 'Resultados por ano de escolaridade'),
            new SectionDefinition(SectionKey::SchoolBySubject, 'Resultados por disciplina'),
            new SectionDefinition(
                SectionKey::SchoolCharacterization,
                'Comportamento e atitude — síntese das caracterizações',
            ),
            // Never optional. Whatever else a school-wide report says, it says
            // what could not be compared and why (§26).
            new SectionDefinition(SectionKey::SchoolComparability, 'Notas de comparabilidade'),
            new SectionDefinition(SectionKey::FinalSynthesis, 'Síntese final', defaultIncluded: false),
        ];
    }

    /**
     * A SÍNTESE DE AVALIAÇÃO (E13, contributo 1, decisão 1). Compõe, não conclui: cada
     * secção é a frase determinística do que foi registado no intervalo, ao lado dos
     * factos que a sustentam, e o profissional edita-a antes de finalizar. Todas
     * Base dentro do módulo `accompaniment`; nenhuma reescrevível pela IA.
     *
     * @return list<SectionDefinition>
     */
    protected static function synthesisSections(): array
    {
        return [
            new SectionDefinition(SectionKey::SynthesisScope, 'Identificação e âmbito'),
            new SectionDefinition(SectionKey::SynthesisInterventions, 'Intervenção realizada'),
            new SectionDefinition(SectionKey::SynthesisActivities, 'Atividades'),
            new SectionDefinition(SectionKey::SynthesisGoals, 'Objetivos e evolução observada'),
            new SectionDefinition(SectionKey::SynthesisMeasures, 'Medidas, implementação e decisões'),
            new SectionDefinition(SectionKey::SynthesisObservations, 'Observações'),
            new SectionDefinition(SectionKey::SynthesisNextSteps, 'Próximos passos'),
        ];
    }

    /**
     * A SÍNTESE DE PASSAGEM DE TESTEMUNHO (E15-6). Para quem assume a turma: o que está
     * registado, pela ordem em que se precisa — o que é a turma, o que se deu, como está
     * a avaliação, que medidas correm, quem precisa de atenção, o que ficou por fazer —
     * e, no fim, a nota de quem a passa. Compõe, não conclui, e não usa IA. Cada bloco
     * pede o módulo de onde lê: sem ele, o bloco não existe (em vez de sair vazio).
     *
     * @return list<SectionDefinition>
     */
    protected static function handoverSections(): array
    {
        return [
            new SectionDefinition(SectionKey::HandoverScope, 'Identificação e período de referência'),
            new SectionDefinition(SectionKey::HandoverClass, 'Situação da turma'),
            new SectionDefinition(SectionKey::HandoverWork, 'Trabalho realizado', module: 'lessons'),
            new SectionDefinition(SectionKey::HandoverAssessment, 'Avaliação', module: 'instruments'),
            // SEM `mayNameStudents`, de propósito. Estas duas secções vêm ligadas por
            // omissão e, por omissão, só CONTAM: os nomes só existem nos factos quando o
            // autor ligou `name_students` (ClassHandoverSource). A regra do catálogo —
            // uma secção que pode identificar alunos nunca vem ligada (§28, §57) —
            // fica inteira: o que aqui se liga por omissão não identifica ninguém.
            new SectionDefinition(SectionKey::HandoverMeasures, 'Medidas e estratégias em curso', module: 'interventions'),
            new SectionDefinition(SectionKey::HandoverStudents, 'Alunos a acompanhar', module: 'records'),
            new SectionDefinition(SectionKey::HandoverPending, 'Pendências conhecidas'),
            new SectionDefinition(SectionKey::HandoverNote, 'Nota de quem passa a turma', needsTeacherInput: true),
        ];
    }

    /**
     * The definition of one section within one type, or null when that type

     * does not have it.
     */
    public static function find(ReportType $type, SectionKey $key): ?SectionDefinition
    {
        foreach (self::for($type) as $definition) {
            if ($definition->key === $key) {
                return $definition;
            }
        }

        return null;
    }
}
