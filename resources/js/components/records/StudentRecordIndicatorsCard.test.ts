import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { StudentRecordIndicators } from '@/lib/recordFollowup';
import StudentRecordIndicatorsCard from './StudentRecordIndicatorsCard.vue';

const routerGet = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
        router: { get: routerGet },
    };
});

type Indicators = NonNullable<StudentRecordIndicators['indicators']>;

function data(overrides: Partial<StudentRecordIndicators> = {}, indicators: Partial<Indicators> = {}): StudentRecordIndicators {
    return {
        window: {
            mode: 'period',
            period: 'p1',
            from: null,
            to: null,
            label: '1.º Período (14/09/2026 a 16/12/2026)',
            is_current: true,
            needs_window: false,
            problem: null,
            periods: [
                { ulid: 'p1', label: '1.º Período', starts_on: '2026-09-14', ends_on: '2026-12-16' },
                { ulid: 'p2', label: '2.º Período', starts_on: '2027-01-04', ends_on: '2027-03-26' },
            ],
        },
        indicators: {
            homework_not_done: { state: 'ok', count: 1, href: '/records?case_category=homework_not_done' },
            missing_material: { state: 'ok', count: 0, href: null },
            lateness: { state: 'ok', count: 2, href: '/records?case_category=lateness' },
            incidents: { state: 'no_data', count: null, href: null },
            absences: { state: 'ok', count: 3, href: '/records?case_category=absences' },
            ...indicators,
        },
        partial: false,
        absence_days: 2,
        links: { panorama: '/records?tab=panorama&class=c1' },
        ...overrides,
    };
}

const CURRENT = '/classes/c1/evolucao/e1?period=p9&leitura=periodo';

function card(props: Partial<{ data: StudentRecordIndicators | null | undefined }> = {}) {
    return mount(StudentRecordIndicatorsCard, { props: { data: data(), currentUrl: CURRENT, ...props } });
}

beforeEach(() => routerGet.mockClear());

describe('StudentRecordIndicatorsCard', () => {
    it('mostra os cinco indicadores, singular e plural, na ordem do Panorama', () => {
        const wrapper = card();
        const keys = wrapper.findAll('[data-test^="record-indicator-"]').map((node) => node.attributes('data-test'));

        expect(keys).toEqual(['record-indicator-homework_not_done', 'record-indicator-missing_material', 'record-indicator-lateness', 'record-indicator-incidents', 'record-indicator-absences']);
        expect(wrapper.get('[data-test="record-indicator-homework_not_done"]').text()).toContain('1 ocorrência');
        expect(wrapper.get('[data-test="record-indicator-lateness"]').text()).toContain('2 ocorrências');
        expect(wrapper.get('[data-test="record-indicator-absences"]').text()).toContain('3 faltas · 2 dias');
    });

    it('diz «1 falta · 1 dia» no singular', () => {
        const wrapper = card({ data: data({ absence_days: 1 }, { absences: { state: 'ok', count: 1, href: '/x' } }) });

        expect(wrapper.get('[data-test="record-indicator-absences"]').text()).toContain('1 falta · 1 dia');
    });

    it('distingue zero, sem informação e não aplicável', () => {
        const wrapper = card({ data: data({}, { absences: { state: 'not_applicable', count: null, href: null }, lateness: { state: 'outside', count: null, href: null } }) });

        expect(wrapper.get('[data-test="record-indicator-missing_material"]').text()).toContain('nenhuma ocorrência registada');
        expect(wrapper.get('[data-test="record-indicator-incidents"]').text()).toContain('— sem informação');
        expect(wrapper.get('[data-test="record-indicator-lateness"]').text()).toContain('— sem informação');
        expect(wrapper.get('[data-test="record-indicator-absences"]').text()).toContain('não aplicável');
        expect(wrapper.get('[data-test="record-indicator-incidents"]').text()).not.toContain('0');
    });

    it('só liga às datas os indicadores com valor acima de zero', () => {
        const wrapper = card();

        expect(wrapper.get('[data-test="record-indicator-lateness"] a').attributes('href')).toBe('/records?case_category=lateness');
        expect(wrapper.find('[data-test="record-indicator-missing_material"] a').exists()).toBe(false);
        expect(wrapper.find('[data-test="record-indicator-incidents"] a').exists()).toBe(false);
    });

    it('tem a ligação discreta para o Panorama da turma', () => {
        expect(card().get('[data-test="record-indicators-panorama"]').attributes('href')).toBe('/records?tab=panorama&class=c1');
    });

    it('pede «Escolha um período» sem assumir nenhum', () => {
        const wrapper = card({
            data: data({ indicators: null, window: { ...data().window, period: null, label: null, is_current: false, needs_window: true } }),
        });

        expect(wrapper.get('[data-test="record-indicators-needs-window"]').text()).toContain('Escolha um período');
        expect(wrapper.find('[data-test="record-indicators-list"]').exists()).toBe(false);
    });

    it('mostra «A carregar…» enquanto a prop diferida não chega', () => {
        const wrapper = card({ data: undefined });

        expect(wrapper.find('[data-test="record-indicators-loading"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="record-indicators-list"]').exists()).toBe(false);
    });

    it('escolher o ano letivo recarrega só este cartão e preserva os outros parâmetros da página', async () => {
        const wrapper = card();

        await wrapper.get('[data-test="record-indicators-mode-year"]').trigger('click');

        const [url, , options] = routerGet.mock.calls[0];
        expect(url).toContain('reg_mode=year');
        expect(url).toContain('period=p9');
        expect(url).toContain('leitura=periodo');
        expect(options).toMatchObject({ only: ['recordIndicators'], preserveScroll: true });
    });

    it('escolher outro período usa reg_period e nunca o período da avaliação', async () => {
        const wrapper = card();

        await wrapper.get('[data-test="record-indicators-period"]').setValue('p2');

        const [url] = routerGet.mock.calls[0];
        expect(url).toContain('reg_period=p2');
        expect(url).toContain('period=p9');
        expect(url).not.toContain('reg_mode');
    });

    it('o intervalo só se aplica com «Aplicar»', async () => {
        const wrapper = card();

        await wrapper.get('[data-test="record-indicators-mode-range"]').trigger('click');
        expect(routerGet).not.toHaveBeenCalled();

        await wrapper.get('[data-test="record-indicators-from"]').setValue('2026-10-01');
        await wrapper.get('[data-test="record-indicators-to"]').setValue('2026-10-31');
        await wrapper.get('[data-test="record-indicators-apply"]').trigger('click');

        const [url] = routerGet.mock.calls[0];
        expect(url).toContain('reg_mode=range');
        expect(url).toContain('reg_from=2026-10-01');
        expect(url).toContain('reg_to=2026-10-31');
    });

    it('não oferece ordenação, nem classificação, nem cores de «pior»', () => {
        const wrapper = card();

        expect(wrapper.findAll('th, [aria-sort], [data-test^="sort"]')).toHaveLength(0);
        expect(wrapper.html()).not.toMatch(/ordenar|ranking|destructive|red-|amber-/i);
    });

    it('avisa quando o aluno entrou ou saiu durante a janela', () => {
        expect(card({ data: data({ partial: true }) }).find('[data-test="record-indicators-partial"]').exists()).toBe(true);
        expect(card().find('[data-test="record-indicators-partial"]').exists()).toBe(false);
    });
});
