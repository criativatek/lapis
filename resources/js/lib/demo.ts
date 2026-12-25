import type { DemoEditor } from '@/lib/demoRecalculation';
import type { EvaluationSheetDomain, EvaluationSheetStudent } from '@/types';
import type { Dimension, ResultsAvailability, ResultsContext, ResultsReport } from '@/types/resultsAnalysis';

/**
 * A turma de demonstração: tipos e leitura do snapshot.
 *
 * NADA AQUI CALCULA UMA NOTA. Percentagens, níveis e avisos de cobertura vêm
 * todos do motor real: do snapshot (`lapis:demo:build`) ou do recálculo livre
 * no servidor (`demoRecalculation.ts`). Estas funções só põem lado a lado o
 * que o motor deu antes e depois — comparar dois valores não é recalcular nenhum.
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
    /** Só nos elementos devolvidos pelo recálculo livre: `pending` foi contado sobre as células alteradas. */
    recalculated?: boolean;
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
    /** Por disciplina, os domínios do exemplo que JÁ EXISTEM lá (pelo código), com o nome que têm: posição no exemplo => nome. */
    subjectDomains: Record<string, Record<string, string>>;
    existingProfiles: { ulid: string; name: string }[];
    defaultName: string | null;
};

/** O nome como a deteção de duplicados o compara: sem maiúsculas, sem acentos e sem espaços a mais (como o servidor e a colação da base de dados). */
export function normalizedProfileName(name: string): string {
    return name.trim().replace(/\s+/gu, ' ').normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase('pt-PT');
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
    /** Os factos do cenário que «Experimente alterar» mostra como ponto de partida. */
    editor: DemoEditor;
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

/** As páginas da demonstração. As três últimas são as experiências. */
export type DemoPage = 'pauta' | 'dominios' | 'avaliacao' | 'evolucao' | 'reuniao';

/** As páginas onde as variações pré-calculadas têm efeito (as outras mostram só o exemplo original). */
export const DEMO_VARIATION_PAGES: readonly DemoPage[] = ['pauta', 'dominios', 'avaliacao'];

/** A ligação de uma página da demonstração, com ou sem variação. */
export function demoHref(page: DemoPage, variationKey: string | null): string {
    const base = `/demonstracao/${page}`;

    return variationKey === null || !DEMO_VARIATION_PAGES.includes(page) ? base : `${base}?variacao=${encodeURIComponent(variationKey)}`;
}

/** A ligação da evolução de um dos alunos que o gerador leu. */
export function demoStudentHref(studentKey: string): string {
    return `/demonstracao/evolucao?aluno=${encodeURIComponent(studentKey)}`;
}

/**
 * A etiqueta de plano de uma funcionalidade, lida das entitlements no gerador.
 * Só existe quando a funcionalidade não está no primeiro plano; nunca é texto fixo.
 */
export type DemoPlanFeature = {
    label: string;
    module: string;
    plan_key: string | null;
    plan_name: string | null;
    is_entry_plan: boolean;
};

export type DemoPlans = Record<string, DemoPlanFeature>;

export function planTag(plans: DemoPlans, feature: string): string | null {
    const entry = plans[feature];

    if (entry === undefined || entry.plan_name === null || entry.is_entry_plan) {
        return null;
    }

    return entry.plan_name;
}

/**
 * EXPERIÊNCIA A — a análise de um elemento, tal como o BuildResultsAnalysis a
 * devolveu no gerador (sem ligações, sem notas do professor, sem dados
 * individuais). O mesmo contrato da página real `instruments/Results`.
 */
export type DemoAnalysis = {
    key: string;
    availability: ResultsAvailability;
    context: Omit<ResultsContext, 'instrument' | 'class'> & {
        instrument: Omit<ResultsContext['instrument'], 'ulid'>;
        class: { label: string };
    };
    dimensions: Dimension[];
    report: ResultsReport | null;
};

/** EXPERIÊNCIA B — o que o BuildStudentProgress deu para um aluno, sem identificadores. */
export type DemoEvolution = { direction: 'up' | 'down' | 'flat'; points: string } | null;

export type DemoProgressInstrument = {
    title: string;
    type: string | null;
    applied_on: string;
    status: string;
    counts_toward_classification: boolean;
    result: string | null;
    scale_label: string | null;
    evolution: DemoEvolution;
};

export type DemoProgressDomain = {
    domain_id: number;
    name: string;
    weighted_average: string | null;
    accumulated_average: string | null;
    coverage: 'none' | 'partial' | 'complete';
};

export type DemoHighlight = { domain_id: number; name: string; value: string } | null;

export type DemoProgress = {
    key: string;
    note: string | null;
    student: {
        name: string;
        class_number: number | null;
        is_late_entry: boolean;
        enrolled_on: string;
        status_label: string;
    };
    reading: { kind: string; label: string; caption: string };
    headline: {
        value: string | null;
        band: { code?: string; label?: string } | null;
        coverage: 'none' | 'partial' | 'complete';
    };
    domains: {
        rows: DemoProgressDomain[];
        highlights: { highest: DemoHighlight; lowest: DemoHighlight; largest_rise: DemoHighlight; largest_fall: DemoHighlight };
    };
    classComparison: { student: string; class: string; students_with_result: number; difference: string } | null;
    records: { total: number };
    interventions: { total?: number } | unknown[];
    recentInstruments: DemoProgressInstrument[];
};

export type DemoProgressStudent = { key: string; name: string; class_number: number | null; note: string | null };

/** «subiu 4,2 p.p.» — a palavra e o número, para a cor nunca ser a única informação. */
export function evolutionText(evolution: DemoEvolution): string {
    if (evolution === null) {
        return 'Sem comparação';
    }

    const points = Math.abs(Number(evolution.points)).toLocaleString('pt-PT', { minimumFractionDigits: 1, maximumFractionDigits: 1 });

    switch (evolution.direction) {
        case 'up':
            return `Subiu ${points} p.p.`;
        case 'down':
            return `Desceu ${points} p.p.`;
        default:
            return 'Igual';
    }
}

/** Os elementos pela ordem em que foram aplicados (o serviço devolve-os do mais recente para o mais antigo). */
export function chronological(instruments: DemoProgressInstrument[]): DemoProgressInstrument[] {
    return [...instruments].sort((left, right) => left.applied_on.localeCompare(right.applied_on));
}

/** EXPERIÊNCIA C — o relatório de turma, o array do ReportDocumentBuilder (o mesmo do PDF). */
export type DemoReportBlock = { kind: string; text?: string; lead?: string | null; items?: string[] };

export type DemoReportTable = { caption: string | null; headers: string[]; rows: string[][]; numeric?: number[] };

export type DemoReportDocument = {
    title: string;
    subtitle: string;
    draft_note: string | null;
    notices: string[] | null;
    identity: { name: string; header_lines: string[]; footer_note: string | null } | null;
    sections: { heading: string; blocks: DemoReportBlock[]; tables: DemoReportTable[] }[];
    meta: { author: string | null; signature_caption: string; status: string };
};

/**
 * O Quadro Síntese sem tom de cor nos níveis: as mesmas apreciações e os mesmos
 * números, com `is_negative` a nulo para a tabela não pintar ninguém de
 * vermelho (DESIGN.md: o vermelho nunca classifica um aluno). Como a pauta da
 * demonstração, que não recebe as bandas.
 */
export function withoutLevelTone<T>(value: T): T {
    if (Array.isArray(value)) {
        return value.map((entry) => withoutLevelTone(entry)) as T;
    }

    if (value !== null && typeof value === 'object') {
        return Object.fromEntries(
            Object.entries(value as Record<string, unknown>).map(([key, entry]) => [key, key === 'is_negative' ? null : withoutLevelTone(entry)]),
        ) as T;
    }

    return value;
}
