import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import Index from './Index.vue';

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => reactive({ ...data, errors: {}, processing: false, post: vi.fn() }),
}));

const wrappers: VueWrapper[] = [];

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    document.body.innerHTML = '';
});

function mountPage(classes: Record<string, unknown>[]) {
    const wrapper = mount(Index, {
        props: {
            classes,
            members: [{ id: 7, name: 'Beatriz Teste', email: 'beatriz@example.test' }],
        } as never,
    });
    wrappers.push(wrapper);

    return wrapper;
}

const baseClass = { ulid: 'class-1', label: '7.º A', subject: 'Matemática', academic_year: '2026/2027' };

describe('classes/reassignment/Index — turmas a reatribuir', () => {
    it('shows who taught the class last, and until when', () => {
        const wrapper = mountPage([{ ...baseClass, previous_teachers: [{ name: 'Rui Teste', until: '2027-01-12' }] }]);

        const lines = wrapper.findAll('[data-testid="previous-teacher"]');

        expect(lines).toHaveLength(1);
        expect(lines[0].text()).toBe('Lecionada por Rui Teste até 12/01/2027');
    });

    it('does not name a teacher who can no longer be identified', () => {
        const wrapper = mountPage([{ ...baseClass, previous_teachers: [{ name: null, until: '2027-01-12' }] }]);

        expect(wrapper.get('[data-testid="previous-teacher"]').text()).toBe(
            'Lecionada por um professor que já não está na organização até 12/01/2027',
        );
    });

    it('says nothing about a previous teacher when there is no history', () => {
        const withEmpty = mountPage([{ ...baseClass, previous_teachers: [] }]);
        const withoutKey = mountPage([baseClass]);

        expect(withEmpty.find('[data-testid="previous-teacher"]').exists()).toBe(false);
        expect(withoutKey.find('[data-testid="previous-teacher"]').exists()).toBe(false);
        expect(withEmpty.text()).toContain('7.º A');
    });

    it('lists the whole history of the class, oldest first, behind a disclosure', () => {
        const wrapper = mountPage([
            {
                ...baseClass,
                previous_teachers: [{ name: 'Rui Teste', until: '2027-01-12' }],
                history: [
                    { name: null, role: 'Titular', started_on: '2026-09-14', ended_on: '2026-11-02', start_reason: 'Criou a turma', end_reason: 'Saiu da organização' },
                    { name: 'Rui Teste', role: 'Substituto(a)', started_on: '2026-11-03', ended_on: null, start_reason: 'Início de substituição', end_reason: null },
                ],
            },
        ]);

        const history = wrapper.get('[data-testid="class-history"]');

        expect(history.get('summary').text()).toBe('Histórico da turma (2)');
        expect(history.findAll('li').map((line) => line.text())).toEqual([
            'um professor que já não está na organização — Titular · de 14/09/2026 a 02/11/2026 · Criou a turma; Saiu da organização',
            'Rui Teste — Substituto(a) · desde 03/11/2026 · Início de substituição',
        ]);
        expect(mountPage([baseClass]).find('[data-testid="class-history"]').exists()).toBe(false);
    });

    it('keeps the empty state when no class needs reassignment', () => {
        const wrapper = mountPage([]);

        expect(wrapper.text()).toContain('Sem turmas por reatribuir.');
    });
});
