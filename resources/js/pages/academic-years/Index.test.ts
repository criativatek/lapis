import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { delete: vi.fn() },
    usePage: () => ({ url: '/academic-years', props: {} }),
}));

function mountIndex(canManage: boolean) {
    return mount(Index, {
        props: {
            academicYears: [
                { ulid: 'year-1', label: '2026/2027', starts_on: '2026-09-01', ends_on: '2027-08-31', status: 'active', status_label: 'Ativo', periods_count: 3 },
            ],
            canManage,
        } as never,
    });
}

describe('academic-years/Index — Editar ou Ver (E11)', () => {
    it('diz «Editar» a quem gere o calendário', () => {
        const link = mountIndex(true).find('a[href="/academic-years/year-1/edit"]');

        expect(link.exists()).toBe(true);
        expect(link.attributes('aria-label')).toBe('Editar');
    });

    it('diz «Ver» a quem só o consulta', () => {
        const link = mountIndex(false).find('a[href="/academic-years/year-1/edit"]');

        expect(link.attributes('aria-label')).toBe('Ver');
    });
});

describe('academic-years/Index — datas em formato português', () => {
    it('mostra o intervalo do ano como DD/MM/AAAA, não em ISO', () => {
        const text = mountIndex(true).text();

        expect(text).toContain('01/09/2026 — 31/08/2027 · 3 períodos');
        expect(text).not.toContain('2026-09-01');
    });
});
