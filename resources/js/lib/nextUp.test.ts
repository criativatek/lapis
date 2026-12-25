import { describe, expect, it } from 'vitest';
import type { DashboardData, DayItem, QueueItem } from './dashboard';
import { buildNextUp } from './nextUp';
import type { NextUpStep } from './nextUp';

const turma = { ulid: 'c7a', label: '7.º A', subject: 'Português', tone: 'blue' };

const at = (time: string, minutes = 0): string => new Date(Date.parse(`2026-10-26T${time}:00+00:00`) + minutes * 60_000).toISOString();

const lesson = (state: DayItem['state'], startsAt: string, key = 'l1'): DayItem => ({
    kind: 'lesson', key, starts_at: at(startsAt), ends_at: at(startsAt, 50), start_time: startsAt, end_time: null,
    title: '7.º A', subtitle: 'Português', class: turma, lesson: null, session: null, state, href: `/lessons/${key}`,
});

function data(items: DayItem[] = []): DashboardData {
    return {
        context: { date: '2026-10-26', now: '2026-10-26T10:00:00+00:00' },
        day: { available: true, items },
        pending: { summaries: { recent: [] } },
    } as unknown as DashboardData;
}

const task = (kind: QueueItem['kind'], title = 'Tarefa', key: string = kind): QueueItem => ({
    key, kind, title, detail: 'Nome de Aluno', action: 'Abrir', href: `/t/${key}`, class: turma, emphasis: 'ink', count: 1,
});

const step: NextUpStep = { id: 'student', name: 'Aluno inscrito', description: 'Inscreva o primeiro aluno.', cta: { label: 'Inscrever aluno', href: '/classes/c7a' } };

describe('buildNextUp', () => {
    it('sem nada para sugerir não há bloco', () => {
        expect(buildNextUp({ data: data([lesson('done', '08:30')]), queue: [], step: null, stepBlocks: false })).toBeNull();
    });

    it('a aula a começar dentro de uma hora passa à frente da tarefa, que fica em «Depois»', () => {
        const next = buildNextUp({ data: data([lesson('upcoming', '10:45')]), queue: [task('correction')], step: null, stepBlocks: false });

        expect(next?.main.action).toBe('Abrir a aula');
        expect(next?.main.detail).toBe('Começa às 10:45');
        expect(next?.later.map((entry) => entry.key)).toEqual(['correction']);
    });

    it('a aula a decorrer é a ação principal', () => {
        expect(buildNextUp({ data: data([lesson('current', '09:30')]), queue: [task('correction')], step: null, stepBlocks: false })?.main.detail).toBe('A decorrer');
    });

    it('a aula com o sumário preparado com antecedência continua a ser sugerida', () => {
        // O servidor marca-a como `done` por ter sumário: decide a hora.
        for (const [startsAt, detail] of [['09:30', 'A decorrer'], ['10:45', 'Começa às 10:45']] as const) {
            const next = buildNextUp({ data: data([lesson('done', startsAt)]), queue: [task('correction')], step: null, stepBlocks: false });

            expect(next?.main.action).toBe('Abrir a aula');
            expect(next?.main.detail).toBe(detail);
        }
    });

    it('uma aula não lecionada não é sugerida', () => {
        const absent = { ...lesson('done', '09:30'), lesson: { outcome: 'teacher_absent' } as DayItem['lesson'] };
        const notHeld = { ...lesson('done', '10:30', 'l2'), lesson: { outcome: 'not_held' } as DayItem['lesson'] };

        expect(buildNextUp({ data: data([absent, notHeld]), queue: [], step: null, stepBlocks: false })).toBeNull();
    });

    it('uma aula longe não passa à frente da tarefa', () => {
        const next = buildNextUp({ data: data([lesson('upcoming', '15:00')]), queue: [task('correction')], step: null, stepBlocks: false });

        expect(next?.main.key).toBe('correction');
        expect(next?.later.map((entry) => entry.kind)).toEqual(['lesson']);
    });

    it('os primeiros passos vão para «Depois» quando já há trabalho, e à frente quando falta a turma', () => {
        const queue = [task('correction')];

        expect(buildNextUp({ data: data(), queue, step, stepBlocks: false })?.later.map((entry) => entry.kind)).toEqual(['step']);
        expect(buildNextUp({ data: data(), queue, step, stepBlocks: true })?.main.action).toBe('Inscrever aluno');
    });

    it('nunca mais de duas linhas «Depois»; conta as pendências por mostrar', () => {
        const queue = ['a', 'b', 'c', 'd'].map((key) => task('correction', key, key));
        const next = buildNextUp({ data: data([lesson('upcoming', '10:30')]), queue, step, stepBlocks: false });

        expect(next?.later).toHaveLength(2);
        expect(next?.remaining).toBe(3);
    });

    it('nunca escreve o nome de um aluno de uma medida nem o título de uma atividade', () => {
        const activity: DayItem = { ...lesson('current', '09:30'), kind: 'activity', title: 'Apoio a Aluno Fictício', class: null };
        const next = buildNextUp({ data: data([activity]), queue: [task('review', 'Rever a medida de Aluno Fictício — 7.º A')], step: null, stepBlocks: false });

        expect(JSON.stringify(next)).not.toContain('Aluno');
        expect(next?.main.action).toBe('Abrir a atividade');
        expect(next?.later[0]?.title).toBe('Rever 1 medida — 7.º A');
    });
});
