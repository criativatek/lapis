/**
 * «A seguir» (bc-8): junta a próxima aula, a tarefa seguinte e os primeiros
 * passos numa só ação principal, com um máximo de duas linhas «Depois».
 *
 * Puro e determinístico: só ordena o que o Painel já recebe. Nunca diz nomes de
 * alunos (o ecrã pode estar projetado) e por isso escreve o seu próprio texto em
 * vez de copiar o da fila de pendências.
 */

import type { DashboardData, DayItem, QueueItem } from '@/lib/dashboard';
import { dateLabel } from '@/lib/dashboard';

/** A partir de quantos minutos antes a aula passa à frente da tarefa. Parâmetro por validar com professores. */
export const LESSON_WINDOW_MINUTES = 60;

const LATER_LIMIT = 2;

export type NextUpEntry = {
    key: string;
    kind: 'lesson' | 'task' | 'step';
    /** De onde vem a sugestão, dito ao professor. */
    origin: string;
    title: string;
    detail: string | null;
    action: string;
    href: string;
};

export type NextUp = {
    main: NextUpEntry;
    later: NextUpEntry[];
    /** Pendências que este bloco não mostra: continuam no cartão «Pendentes». */
    remaining: number;
};

/** O passo de preparação (ou o primeiro passo) por dar, já filtrado do que o professor dispensou. */
export type NextUpStep = {
    id: string;
    name: string;
    description: string;
    cta: { label: string; href: string };
};

export type NextUpInput = {
    data: DashboardData;
    queue: QueueItem[];
    step: NextUpStep | null;
    /** Sem ano letivo ou sem turma: o passo vem antes de tudo o resto. */
    stepBlocks: boolean;
};

/** Uma aula (ou sessão) que não se dá não se sugere abrir. */
function isNotTaught(item: DayItem): boolean {
    const outcome = item.lesson?.outcome ?? null;

    return (outcome !== null && outcome !== 'taught') || item.session?.status === 'not_held';
}

function lessonEntry(item: DayItem, current: boolean): NextUpEntry {
    const isLesson = item.kind === 'lesson';
    // O título de uma atividade é texto livre e pode nomear um aluno: fica de fora.
    const subject = isLesson ? (item.class?.label ?? item.title) : (item.class?.label ?? 'Atividade do horário');

    return {
        key: `lesson-${item.key}`,
        kind: 'lesson',
        origin: 'Do seu horário',
        title: `${subject} · ${item.start_time}`,
        detail: current
            ? `A decorrer${item.end_time ? ` até às ${item.end_time}` : ''}`
            : `Começa às ${item.start_time}`,
        action: isLesson ? 'Abrir a aula' : 'Abrir a atividade',
        href: item.href,
    };
}

function taskEntry(item: QueueItem, today: string, data: DashboardData): NextUpEntry {
    const entry = { key: item.key, kind: 'task' as const, href: item.href, action: item.action };
    const label = item.class?.label;

    switch (item.kind) {
        case 'summary': {
            const lesson = data.pending.summaries.recent.find((candidate) => `summary-${candidate.ulid}` === item.key);

            return {
                ...entry,
                origin: 'Sumário por registar',
                title: item.title,
                detail: lesson ? `${lesson.date === today ? 'Hoje' : dateLabel(lesson.date, today)}, ${lesson.start_time}` : null,
            };
        }

        case 'review':
            return { ...entry, origin: 'Medida por rever', title: label ? `Rever 1 medida — ${label}` : 'Rever 1 medida', detail: 'A data de revisão já passou' };
        case 'correction':
            return { ...entry, origin: 'Da correção por concluir', title: item.title, detail: item.detail };
        case 'classifications':
            return { ...entry, origin: 'Das classificações', title: item.title, detail: 'A decisão é do professor' };
        case 'alerts':
            return { ...entry, origin: 'Dos registos', title: item.title, detail: null };
        case 'summaries_older':
            return { ...entry, origin: 'Sumários por registar', title: item.title, detail: 'Há mais de catorze dias' };
    }
}

export function buildNextUp({ data, queue, step, stepBlocks }: NextUpInput): NextUp | null {
    const today = data.context.date;
    const now = Date.parse(data.context.now);
    const items = data.day.available ? data.day.items : [];

    // Pela hora e não pelo estado: o servidor dá por `done` a aula com o sumário
    // preparado com antecedência, que continua a ser a aula a abrir.
    const taught = items.filter((item) => !isNotTaught(item));
    const current = taught.find(
        (item) => Date.parse(item.starts_at) <= now && item.ends_at !== null && Date.parse(item.ends_at) > now,
    );
    const next = taught.find((item) => Date.parse(item.starts_at) > now);
    const lesson = current ?? next;
    const lessonIsSoon = current !== undefined || (next !== undefined && Date.parse(next.starts_at) - now <= LESSON_WINDOW_MINUTES * 60_000);

    const lessonLine = lesson ? lessonEntry(lesson, lesson === current) : null;
    const tasks = queue.map((item) => taskEntry(item, today, data));
    const stepLine: NextUpEntry | null = step
        ? { key: `step-${step.id}`, kind: 'step', origin: 'Preparação', title: step.name, detail: step.description, action: step.cta.label, href: step.cta.href }
        : null;

    const ordered = [
        stepBlocks ? stepLine : null,
        lessonIsSoon ? lessonLine : null,
        tasks[0] ?? null,
        lessonIsSoon ? null : lessonLine,
        stepBlocks ? null : stepLine,
    ].filter((entry): entry is NextUpEntry => entry !== null);

    const [main, ...rest] = ordered;

    if (main === undefined) {
        return null;
    }

    const later = rest.slice(0, LATER_LIMIT);
    const shownTasks = [main, ...later].filter((entry) => entry.kind === 'task').length;

    return { main, later, remaining: tasks.length - shownTasks };
}
