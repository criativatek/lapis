/**
 * Os alunos de um momento num domínio (ou no resultado global), como o servidor os envia
 * (`ClassDomainStudentReading`), e a âncora de leitura de uma medida (`ReadingAnchorPresenter`).
 *
 * NADA SE CALCULA AQUI: valores, bandas e a linha entre positivo e negativo chegam decididos. Um
 * critério só descreve como a lista foi pedida.
 */
export type CriterionCode = 'below_positive' | 'persistent_below_positive' | 'at_or_above_positive' | 'free_selection';

export type ReadingStudent = {
    enrollment_ulid: string;
    name: string;
    class_number: number | null;
    has_value: boolean;
    value: string | null;
    band_code: string | null;
    band_label: string | null;
    is_negative: boolean | null;
    persistent_below_positive: boolean | null;
    /** Falso em quem já saiu da turma: não entra numa estratégia nova. */
    in_class: boolean;
};

export type ReadingCriterion = {
    code: CriterionCode;
    label: string;
    eligible: boolean;
    reason: string | null;
    count: number | null;
    of: number;
};

export type StudentReading = {
    state: 'ready' | 'unavailable';
    reason: string | null;
    point: { key: string; kind: string | null; label: string | null };
    domain: { ulid: string; name: string | null } | null;
    negative_line: { known: boolean; reason: string | null; text: string | null };
    denominator: number;
    with_value: number;
    students: ReadingStudent[];
    criteria: Record<CriterionCode, ReadingCriterion>;
};

/** Os alunos que um critério escolhe. A escolha livre não escolhe ninguém por si. */
export function studentsMatching(criterion: CriterionCode, students: ReadingStudent[]): string[] {
    const matches: Record<CriterionCode, (student: ReadingStudent) => boolean> = {
        below_positive: (student) => student.is_negative === true,
        persistent_below_positive: (student) => student.persistent_below_positive === true,
        at_or_above_positive: (student) => student.is_negative === false,
        free_selection: () => false,
    };

    return students.filter((student) => student.in_class && matches[criterion](student)).map((student) => student.enrollment_ulid);
}

/** O formulário de «Estratégias e Medidas» aberto a partir desta leitura. Só chaves: o servidor relê tudo. */
export function strategyHref(classUlid: string, reading: StudentReading, criterion: CriterionCode, enrollmentUlids: string[]): string {
    const query = new URLSearchParams();

    enrollmentUlids.forEach((ulid) => query.append('alunos[]', ulid));
    query.set('leitura', reading.point.key);
    query.set('criterio', criterion);

    if (reading.domain) {
        query.set('dominio_leitura', reading.domain.ulid);
    }

    return `/classes/${classUlid}/interventions?${query.toString()}`;
}

/** As chaves com que um formulário pré-preenchido grava a leitura de que nasce. */
export type ReadingAnchorKeys = { leitura: string; criterio: CriterionCode; dominio: string | null };

/** As palavras com que o formulário a mostra. */
export type ReadingSummary = { source: string | null; domain: string | null; criterion_label: string; date: string };

export type ReadingAnchorView = {
    source_kind: 'moment' | 'live';
    source_label: string;
    point_label: string | null;
    moment_reference_date: string | null;
    read_on: string;
    domain: string | null;
    criterion: CriterionCode;
    criterion_label: string;
    reads_values: boolean;
    values: { enrollment_id: number; has_value: boolean; value: string | null; band_label: string | null }[] | null;
    warning: string;
};
