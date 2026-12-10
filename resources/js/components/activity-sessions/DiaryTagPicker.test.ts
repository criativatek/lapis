import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { DiaryTagOption } from '@/lib/diaryTags';
import DiaryTagPicker from './DiaryTagPicker.vue';

function tag(ulid: string, label: string, extra: Partial<DiaryTagOption> = {}): DiaryTagOption {
    return { ulid, label, area: null, area_label: null, default_sentence: null, system: true, favourite: false, hidden: false, archived: false, last_used_on: null, ...extra };
}

const library = [
    tag('fav', 'Leitura a pares', { favourite: true, system: false }),
    ...Array.from({ length: 10 }, (_, index) => tag(`t${index}`, `Etiqueta ${index}`)),
    tag('far', 'Exercícios com dinheiro'),
];

function mountPicker(modelValue: string[] = []) {
    return mount(DiaryTagPicker, { props: { library, areas: [], modelValue } });
}

describe('DiaryTagPicker', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('shows the favourites and recent ones first, toggles with one tap and keeps the order of the choice', async () => {
        const wrapper = mount(DiaryTagPicker, { props: { library, areas: [], modelValue: [] } });

        expect(wrapper.findAll('[data-tag]')).toHaveLength(8);
        expect(wrapper.find('[data-tag="fav"]').text()).toContain('Leitura a pares');
        expect(wrapper.find('[data-tag="far"]').exists()).toBe(false);

        await wrapper.find('[data-tag="t2"]').trigger('click');
        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([['t2']]);

        await wrapper.setProps({ modelValue: ['t2'] });
        await wrapper.find('[data-tag="fav"]').trigger('click');
        expect(wrapper.emitted('update:modelValue')?.[1]).toEqual([['t2', 'fav']]);
        expect(wrapper.find('[data-tag="t2"]').attributes('aria-pressed')).toBe('true');
    });

    it('finds any tag by searching, without accents or capitals', async () => {
        const wrapper = mount(DiaryTagPicker, { props: { library, areas: [], modelValue: [] } });

        await wrapper.find('[data-testid="diary-tag-search"]').setValue('EXERCICIOS');

        expect(wrapper.findAll('[data-tag]').map((button) => button.attributes('data-tag'))).toEqual(['far']);
    });

    it('keeps showing a chosen tag that left the library (archived or hidden)', () => {
        const wrapper = mount(DiaryTagPicker, { props: { library, areas: [], modelValue: ['old'], extra: [{ ulid: 'old', label: 'Arquivada' }] } });

        expect(wrapper.find('[data-tag="old"]').text()).toBe('Arquivada');
    });

    it('creates a personal tag inline and chooses it, without leaving the form', async () => {
        const fetchMock = vi.fn().mockResolvedValue({
            ok: true,
            status: 201,
            json: async () => ({ tag: tag('new', 'Jogo das sílabas', { system: false, area: 'reading' }) }),
        });
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = mount(DiaryTagPicker, { props: { library, areas: [{ value: 'reading', label: 'Leitura' }], modelValue: ['t1'] } });

        await wrapper.find('[data-testid="diary-tag-new"]').trigger('click');
        await wrapper.find('[data-testid="diary-tag-new-label"]').setValue('Jogo das sílabas');
        await wrapper.find('[data-testid="diary-tag-create-confirm"]').trigger('click');
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith('/acompanhamento/etiquetas', expect.objectContaining({ method: 'POST' }));
        expect(JSON.parse(fetchMock.mock.calls[0][1].body)).toEqual({ label: 'Jogo das sílabas', area: null });
        expect(wrapper.emitted('created')?.[0]?.[0]).toMatchObject({ ulid: 'new' });
        expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([['t1', 'new']]);
        expect(wrapper.find('[data-testid="diary-tag-create"]').exists()).toBe(false);
    });

    it('shows the refusal and keeps the inline form open when the name is refused', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, status: 422, json: async () => ({ errors: { label: ['Escreva o nome da etiqueta.'] } }) }));
        const wrapper = mount(DiaryTagPicker, { props: { library, areas: [], modelValue: [] } });

        await wrapper.find('[data-testid="diary-tag-new"]').trigger('click');
        await wrapper.find('[data-testid="diary-tag-new-label"]').setValue('x');
        await wrapper.find('[data-testid="diary-tag-create-confirm"]').trigger('click');
        await flushPromises();

        expect(wrapper.text()).toContain('Escreva o nome da etiqueta.');
        expect(wrapper.find('[data-testid="diary-tag-create"]').exists()).toBe(true);
        expect(wrapper.emitted('update:modelValue')).toBeUndefined();
    });

    it('keeps every chip at least 44 px tall', () => {
        const wrapper = mountPicker();

        for (const button of wrapper.findAll('[data-tag]')) {
            expect(button.classes()).toContain('min-h-11');
        }
    });
});
