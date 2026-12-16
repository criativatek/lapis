import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import ActivityPlaceDialog from './ActivityPlaceDialog.vue';
import type { TimetableActivity } from './types';

const posts = vi.hoisted(() => [] as Array<{ url: string; data: Record<string, unknown> }>);

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        useForm: (initial: Record<string, unknown>) => {
            const form: Record<string, unknown> = reactive({
                ...initial,
                errors: {},
                processing: false,
                clearErrors: () => {},
                post: (url: string) => posts.push({ url, data: { ...(form as object) } }),
            });

            return form;
        },
    };
});

const ACTIVITY = {
    ulid: 'act-1',
    kind: 'student_support',
    kind_label: 'Apoio',
    title: 'Apoio Tutorial',
    day_of_week: 2,
    starts_at: '10:00',
    ends_at: '10:45',
    starts_on: '2026-09-14',
    ends_on: null,
    school_class: null,
} as TimetableActivity;

async function open(props: Record<string, unknown> = {}) {
    const wrapper = mount(ActivityPlaceDialog, {
        props: { open: true, mode: 'move', activity: ACTIVITY, today: '2026-10-15', ...props },
        attachTo: document.body,
    });
    await nextTick();

    return wrapper;
}

const field = (id: string): HTMLInputElement => document.body.querySelector(`#${id}`) as HTMLInputElement;

afterEach(() => {
    posts.length = 0;
    document.body.innerHTML = '';
});

describe('ActivityPlaceDialog', () => {
    it('Mover: abre com o dia e as horas atuais e a data de hoje, e pede ao servidor para mover', async () => {
        await open();

        expect(document.body.textContent).toContain('Mover «Apoio Tutorial»');
        expect(field('place-day').value).toBe('2');
        expect(field('place-start').value).toBe('10:00');
        expect(field('place-end').value).toBe('10:45');
        expect(field('place-from').value).toBe('2026-10-15');
        expect(field('place-from').getAttribute('min')).toBe('2026-10-15');

        field('place-day').value = '4';
        field('place-day').dispatchEvent(new Event('change'));
        field('place-start').value = '11:00';
        field('place-start').dispatchEvent(new Event('input'));
        await nextTick();
        (document.body.querySelector('form') as HTMLFormElement).dispatchEvent(new Event('submit'));

        expect(posts).toHaveLength(1);
        expect(posts[0].url).toBe('/timetable-activities/act-1/move');
        expect(posts[0].data).toMatchObject({ day_of_week: 4, starts_at: '11:00', effective_from: '2026-10-15' });
    });

    it('Copiar para…: diz que não leva registos e usa a rota de copiar da área do Acompanhamento', async () => {
        await open({ mode: 'copy', endpoint: '/acompanhamento/horarios/atividades' });

        expect(document.body.textContent).toContain('Copiar «Apoio Tutorial» para…');
        expect(document.body.textContent).toContain('Não leva sessões, presenças nem outros registos.');

        (document.body.querySelector('form') as HTMLFormElement).dispatchEvent(new Event('submit'));
        expect(posts[0].url).toBe('/acompanhamento/horarios/atividades/act-1/copiar');
    });

    it('avisa de coincidências sem impedir, e distingue as que o servidor recusa', async () => {
        const wrapper = await open({
            busy: [
                { key: 'lesson-1', day_of_week: 2, starts_at: '10:15', ends_at: '11:00', label: 'a sua aula 5.º A' },
                { key: 'activity-act-1', day_of_week: 2, starts_at: '10:00', ends_at: '10:45', label: 'a própria', refused: true },
            ],
        });

        const notice = document.body.querySelector('[data-testid="place-clash"]');
        expect(notice?.textContent).toContain('a sua aula 5.º A');
        // Ao mover, a própria atividade não conta como coincidência.
        expect(notice?.textContent).not.toContain('a própria');
        expect(notice?.textContent).toContain('Pode guardar na mesma');
        expect((document.body.querySelector('button[type="submit"]') as HTMLButtonElement).disabled).toBe(false);
        wrapper.unmount();
    });
});
