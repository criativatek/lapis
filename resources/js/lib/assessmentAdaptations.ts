import type { RequestPhase } from '@/lib/collaborationRequests';

/**
 * As adaptações à avaliação em vigor à data de um elemento, como o servidor as decide
 * (App\Services\Interventions\ElementAdaptations). O cliente só as apresenta: nunca calcula
 * quem tem o quê nem a partir de quando.
 */
export type AdaptationCollaboration = {
    request_href: string | null;
    /** `counterpart`: só nos pedidos diretos a um colega noutra conta (0.260.0) — o nome do colega. */
    requests: { href: string; status_label: string; phase: RequestPhase; counterpart?: string }[];
};

export type AdaptedStudent = { number: number | null; name: string; how: string[] };

/** Uma adaptação e os alunos que a têm — é assim que se prepara uma prova. */
export type AdaptationGroup = {
    label: string;
    reference: string | null;
    curricular: boolean;
    class_wide: boolean;
    /** «Como se avalia» de uma adaptação da turma inteira. */
    how: string[];
    students: AdaptedStudent[];
};

export type AssessmentAdaptations = {
    /** A data do elemento a que a leitura diz respeito. */
    on?: string;
    count: number;
    students: { number: number | null; name: string; adaptations: string[]; collaboration?: AdaptationCollaboration }[];
    class_wide: string[];
    by_adaptation: AdaptationGroup[];
    /** A folha de preparação; só num elemento já gravado. */
    sheet_href?: string;
    exceptions?: AdaptationExceptions;
};

/**
 * Uma adaptação de um aluno neste elemento e, só quando o professor a registou, a exceção à
 * aplicação. `exception: null` quer dizer «sem registo», nunca «foi aplicada».
 */
export type AdaptationExceptionRecord = {
    enrollment_ulid: string;
    number: number | null;
    name: string;
    label: string;
    measure: string;
    code: string;
    /** A medida ainda está em vigor à data do elemento. */
    in_force: boolean;
    exception: { outcome: string; outcome_label: string; note: string | null; lock_version: number } | null;
};

export type AdaptationExceptions = {
    element: string;
    can_write: boolean;
    /** Só a partir do dia do elemento. */
    can_add: boolean;
    records: AdaptationExceptionRecord[];
};

export function exceptionKey(record: Pick<AdaptationExceptionRecord, 'enrollment_ulid' | 'measure' | 'code'>): string {
    return `${record.enrollment_ulid}:${record.measure}:${record.code}`;
}

/** O marcador de uma linha da grelha: as adaptações desse aluno à data do elemento. */
export type MarkerAdaptation = { label: string; reference: string | null; how: string[] };

/** «14/01/2027», sem passar por um instante (o fuso nunca muda o dia). */
export function dayLabel(date: string): string {
    const [year, month, day] = date.split('-');

    return `${day}/${month}/${year}`;
}

export function studentLabel(student: { number: number | null; name: string }): string {
    return student.number === null ? student.name : `n.º ${student.number} ${student.name}`;
}

export function adaptationsHeadline({ count, class_wide: classWide, on }: Pick<AssessmentAdaptations, 'count' | 'class_wide' | 'on'>): string {
    const when = on ? ` em vigor a ${dayLabel(on)}` : '';

    if (count === 0 && classWide.length === 0) {
        return 'Exceções registadas à aplicação de adaptações';
    }

    if (count === 0) {
        return `Esta turma tem adaptações à avaliação para toda a turma${when}`;
    }

    const students = count === 1
        ? `1 aluno desta turma tem adaptações à avaliação${when}`
        : `${count} alunos desta turma têm adaptações à avaliação${when}`;

    return classWide.length > 0 ? `${students}, e há adaptações para toda a turma` : students;
}

/** O indicador discreto do Painel: «3 alunos com adaptações». */
export function adaptationsIndicator({ students, class_wide: classWide }: { students: number; class_wide: boolean }): string {
    if (students === 0) {
        return classWide ? 'Adaptações para toda a turma' : '';
    }

    return students === 1 ? '1 aluno com adaptações' : `${students} alunos com adaptações`;
}

/**
 * A OPÇÃO DE ESCONDER O MARCADOR, por pessoa, neste browser: quem corrige com o ecrã à vista de
 * outros. Só apresentação; sem `localStorage` vale apenas nesta visita.
 */
const MARKER_PREFIX = 'lapis.grid.adaptation-markers.v1';

export function markersKey(userId: number): string {
    return `${MARKER_PREFIX}:${userId}`;
}

export function readMarkersHidden(key: string): boolean {
    try {
        return window.localStorage.getItem(key) === 'hidden';
    } catch {
        return false;
    }
}

export function writeMarkersHidden(key: string, hidden: boolean): void {
    try {
        if (hidden) {
            window.localStorage.setItem(key, 'hidden');
        } else {
            window.localStorage.removeItem(key);
        }
    } catch {
        // Sem persistência a opção vale nesta visita.
    }
}
