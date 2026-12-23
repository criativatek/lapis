import type { EvaluationSheetDomain, EvaluationSheetStudent } from '@/types';

/**
 * A turma de demonstração: tipos e leitura do snapshot.
 *
 * NADA AQUI CALCULA UMA NOTA. Percentagens, níveis e avisos de cobertura vêm
 * todos do snapshot, que o motor real gerou (`lapis:demo:build`). Estas funções
 * só põem lado a lado o que o motor deu antes e depois de uma variação
 * pré-calculada — comparar dois valores não é recalcular nenhum.
 */

export type DemoScaleLevel = {
    code: string;
    label: string;
    sequence: number;
    is_negative: boolean;
    band_min_normalized: string | null;
    band_max_normalized: string | null;
};

export type DemoScale = { name: string; levels: DemoScaleLevel[] };

export type DemoDomain = { key: string; domain_id: number; name: string; weight_percent: string };

export type DemoStudent = { key: string; number: number; name: string; enrolled_on: string };

export type DemoInstrument = {
    key: string;
    title: string;
    type: string | null;
    applied_on: string;
    purpose: string | null;
    is_diagnostic: boolean;
    counts: boolean;
    status: string;
    status_label: string;
    pending: number;
    completion_refused: string | null;
    items: { code: string; label: string; points: number; bonus: boolean }[];
};

export type DemoSheet = {
    domains: EvaluationSheetDomain[];
    students: EvaluationSheetStudent[];
    scale: { name: string; kind: string; levels: { code: string; label: string; sequence: number; is_negative: boolean }[] } | null;
};

export type DemoChange = { student: string | null; text: string };

export type DemoVariationSummary = { key: string; title: string; summary: string | null };

export type DemoVariation = DemoVariationSummary & {
    changes: DemoChange[];
    domains: DemoDomain[];
    instruments: DemoInstrument[];
    sheet: DemoSheet;
};

export type DemoTeacherDecisionExample = {
    student: string;
    decided_level_code: string;
    reason: string;
} | null;

export type DemoClass = { label: string; subject: string; grade_level: string; academic_year: string; period: string };

/**
 * «Usar este perfil como ponto de partida» (D13): o que o diálogo precisa para
 * rever a estrutura e escolher o destino. Chega por recarga parcial, só quando
 * o diálogo abre. `reason` diz porque a ação não está disponível (módulo,
 * plano suspenso, permissão, sem ano letivo, sem disciplina); `null` = disponível.
 */
export type DemoProfileStarter = {
    reason: 'module' | 'read_only' | 'permission' | 'no_year' | 'no_subject' | null;
    message: string | null;
    structure: { domains: { name: string; weight: string }[]; scale: string; subject: string; grade_level: string };
    academicYears: { id: number; label: string }[];
    subjects: { id: number; label: string }[];
    existingProfiles: { ulid: string; name: string }[];
    defaultName: string | null;
};

/** O nome como a deteção de duplicados o compara: sem maiúsculas e sem espaços a mais (igual ao servidor). */
export function normalizedProfileName(name: string): string {
    return name.trim().replace(/\s+/gu, ' ').toLocaleLowerCase('pt-PT');
}

export type DemoPageProps = {
    notice: string | null;
    demoClass: DemoClass;
    rules: { absence_mode: string; rounding_mode: string; rounding_scale: number };
    scale: DemoScale;
    domains: DemoDomain[];
    students: DemoStudent[];
    studentKeys: Record<string, string>;
    instruments: DemoInstrument[];
    sheet: DemoSheet;
    teacherDecisionExample: DemoTeacherDecisionExample;
    variations: DemoVariationSummary[];
    variation: DemoVariation | null;
    /** Opcional: só existe depois de o diálogo «Usar este perfil como ponto de partida» a pedir. */
    profileStarter?: DemoProfileStarter;
};

/** O que o motor deu a um aluno, para pôr lado a lado. */
export type DemoReading = {
    normalized: string | null;
    level: string | null;
    levelLabel: string | null;
    coverageWarning: boolean;
};

export type DemoComparison = {
    enrollmentId: number;
    number: number | null;
    name: string;
    before: DemoReading;
    after: DemoReading;
    levelChanged: boolean;
    coverageChanged: boolean;
};

function reading(student: EvaluationSheetStudent): DemoReading {
    return {
        normalized: student.overall.normalized_value,
        level: student.overall.scale_level_code ?? null,
        levelLabel: student.overall.scale_level_label,
        coverageWarning: student.overall.has_coverage_warning,
    };
}

/**
 * Os alunos cujo resultado global, nível ou aviso de cobertura o motor deu
 * diferente entre as duas pautas — e só esses, pela ordem do número.
 */
export function compareSheets(before: DemoSheet, after: DemoSheet): DemoComparison[] {
    const afterById = new Map(after.students.map((student) => [student.enrollment_id, student]));
    const changes: DemoComparison[] = [];

    for (const student of before.students) {
        const counterpart = afterById.get(student.enrollment_id);

        if (counterpart === undefined) {
            continue;
        }

        const previous = reading(student);
        const next = reading(counterpart);

        if (
            previous.normalized === next.normalized &&
            previous.level === next.level &&
            previous.coverageWarning === next.coverageWarning
        ) {
            continue;
        }

        changes.push({
            enrollmentId: student.enrollment_id,
            number: student.class_number,
            name: student.name,
            before: previous,
            after: next,
            levelChanged: previous.level !== next.level,
            coverageChanged: previous.coverageWarning !== next.coverageWarning,
        });
    }

    return changes.sort((left, right) => (left.number ?? 0) - (right.number ?? 0));
}

/** «49,5 % a 69,4 %» — a banda de um nível, tal como o snapshot a traz. */
export function bandLabel(level: DemoScaleLevel): string {
    if (level.band_min_normalized === null || level.band_max_normalized === null) {
        return '—';
    }

    const format = (value: string): string =>
        Number(value).toLocaleString('pt-PT', { minimumFractionDigits: 1, maximumFractionDigits: 1, roundingMode: 'trunc' } as Intl.NumberFormatOptions);

    return `${format(level.band_min_normalized)} % a ${format(level.band_max_normalized)} %`;
}

/** A contagem de alunos por nível proposto, pela ordem da escala. */
export function levelDistribution(sheet: DemoSheet, scale: DemoScale): { code: string; label: string; count: number }[] {
    return [...scale.levels]
        .sort((left, right) => left.sequence - right.sequence)
        .map((level) => ({
            code: level.code,
            label: level.label,
            count: sheet.students.filter((student) => (student.overall.scale_level_code ?? null) === level.code).length,
        }));
}

/** A ligação de uma página da demonstração, com ou sem variação. */
export function demoHref(page: 'pauta' | 'dominios', variationKey: string | null): string {
    const base = `/demonstracao/${page}`;

    return variationKey === null ? base : `${base}?variacao=${encodeURIComponent(variationKey)}`;
}
