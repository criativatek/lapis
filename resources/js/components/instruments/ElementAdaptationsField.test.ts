import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import ElementAdaptationsField from './ElementAdaptationsField.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({ setup: (_, { slots }) => () => h('a', slots.default?.()) }),
}));

const reading = (on: string, name: string) => ({
    on,
    count: 1,
    students: [{ number: 4, name, adaptations: ['Tempo suplementar'] }],
    class_wide: [],
    by_adaptation: [{ label: 'Tempo suplementar', reference: null, curricular: false, class_wide: false, how: [], students: [{ number: 4, name, how: [] }] }],
});

const reply = (adaptations: unknown) => ({ ok: true, json: () => Promise.resolve({ adaptations }) });

describe('ElementAdaptationsField', () => {
    const fetchMock = vi.fn();

    beforeEach(() => {
        vi.useFakeTimers();
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    it('asks nothing without a date, and reads the chosen one before anything is saved', async () => {
        fetchMock.mockResolvedValue(reply(reading('2027-01-14', 'Bruno')));
        const wrapper = mount(ElementAdaptationsField, { props: { classUlid: 'cls', date: '' } });
        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).not.toHaveBeenCalled();

        await wrapper.setProps({ date: '2027-01-14' });
        await vi.advanceTimersByTimeAsync(400);
        await flushPromises();

        expect(fetchMock.mock.calls[0][0]).toBe('/classes/cls/instruments/adaptacoes?data=2027-01-14');
        expect(wrapper.text()).toContain('1 aluno desta turma tem adaptações à avaliação em vigor a 14/01/2027');
    });

    it('keeps the reading that came with the page and never shows the list of another date', async () => {
        const wrapper = mount(ElementAdaptationsField, {
            props: { classUlid: 'cls', date: '2027-01-14', elementUlid: 'el', initial: reading('2027-01-14', 'Bruno'), initialDate: '2027-01-14' },
        });
        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).not.toHaveBeenCalled();

        let late: (value: unknown) => void = () => undefined;
        fetchMock.mockReturnValueOnce(new Promise((resolve) => {
            late = resolve;
        }));
        await wrapper.setProps({ date: '2027-02-01' });
        expect(wrapper.text()).not.toContain('14/01/2027');
        await vi.advanceTimersByTimeAsync(400);
        expect(fetchMock.mock.calls[0][0]).toContain('elemento=el');

        // Muda outra vez antes da resposta: a atrasada é deitada fora.
        fetchMock.mockResolvedValueOnce(reply(null));
        await wrapper.setProps({ date: '2027-03-01' });
        await vi.advanceTimersByTimeAsync(400);
        late(reply(reading('2027-02-01', 'Bruno')));
        await flushPromises();
        expect(wrapper.find('[data-testid="assessment-adaptations"]').exists()).toBe(false);
    });

    it('says when it could not read, without getting in the way, and tries again', async () => {
        fetchMock.mockRejectedValueOnce(new Error('rede')).mockResolvedValueOnce(reply(reading('2027-01-14', 'Bruno')));
        const wrapper = mount(ElementAdaptationsField, { props: { classUlid: 'cls', date: '2027-01-14' } });
        await vi.advanceTimersByTimeAsync(400);
        await flushPromises();
        expect(wrapper.text()).toContain('Pode continuar a preparar o elemento.');

        await wrapper.get('button').trigger('click');
        await flushPromises();
        expect(wrapper.find('[data-testid="assessment-adaptations"]').exists()).toBe(true);
    });
});
