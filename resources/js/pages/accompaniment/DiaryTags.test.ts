import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { DiaryTagOption } from '@/lib/diaryTags';
import DiaryTags from './DiaryTags.vue';

const visits = vi.hoisted(() => [] as Array<{ method: string; url: string; data: Record<string, unknown> }>);

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<div />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: {
        post: (url: string, data: Record<string, unknown>) => visits.push({ method: 'post', url, data }),
        put: (url: string, data: Record<string, unknown>) => visits.push({ method: 'put', url, data }),
    },
    usePage: () => ({ props: { errors: {}, impersonating: false } }),
}));

function tag(ulid: string, label: string, extra: Partial<DiaryTagOption> = {}): DiaryTagOption {
    return { ulid, label, area: null, area_label: null, default_sentence: null, system: true, favourite: false, hidden: false, archived: false, last_used_on: null, ...extra };
}

function mountPage() {
    return mount(DiaryTags, {
        props: {
            tags: [
                tag('mine', 'Leitura a pares', { system: false, area_label: 'Leitura', default_sentence: 'Leu-se a pares.' }),
                tag('old', 'Arquivada', { system: false, archived: true }),
                tag('sys', 'Reeducação da leitura', { area_label: 'Leitura' }),
                tag('hid', 'Exercícios de autoconhecimento', { hidden: true }),
            ],
            areas: [{ value: 'reading', label: 'Leitura' }],
            limits: { label: 80, sentence: 300 },
            area: { organization: false },
        },
    });
}

describe('accompaniment/DiaryTags', () => {
    beforeEach(() => {
        visits.length = 0;
    });

    it('separates the own tags, the system ones (read-only) and the archived ones', () => {
        const wrapper = mountPage();

        expect(wrapper.findAll('[data-testid="diary-tag-row"]')).toHaveLength(1);
        expect(wrapper.findAll('[data-testid="diary-tag-system-row"]')).toHaveLength(2);
        expect(wrapper.find('[data-testid="diary-tags-archived"]').text()).toContain('Arquivadas (1)');
        // As do sistema não se editam nem se arquivam.
        expect(wrapper.find('[data-testid="diary-tags-system"]').text()).not.toContain('Editar');
        expect(wrapper.find('[data-testid="diary-tags-system"]').text()).not.toContain('Arquivar');
    });

    it('marks a favourite, hides a system tag and archives an own tag', async () => {
        const wrapper = mountPage();

        await wrapper.find('[data-testid="diary-tags-system"] [data-testid="diary-tag-favourite"]').trigger('click');
        await wrapper.findAll('[data-testid="diary-tag-hide"]')[0].trigger('click');
        await wrapper.find('[data-testid="diary-tag-archive"]').trigger('click');

        expect(visits).toEqual([
            { method: 'put', url: '/acompanhamento/etiquetas/sys/preferencia', data: { favourite: true } },
            { method: 'put', url: '/acompanhamento/etiquetas/sys/preferencia', data: { hidden: true } },
            { method: 'post', url: '/acompanhamento/etiquetas/mine/arquivar', data: {} },
        ]);
    });

    it('names the tag in the accessible name of each favourite button', () => {
        const wrapper = mountPage();
        const labels = wrapper.findAll('[data-testid="diary-tag-favourite"]').map((button) => button.attributes('aria-label'));

        expect(labels).toEqual(['Marcar «Leitura a pares» como favorita', 'Marcar «Reeducação da leitura» como favorita']);
    });

    it('names the tag when it is already a favourite', () => {
        const wrapper = mount(DiaryTags, {
            props: {
                tags: [tag('sys', 'Reeducação da leitura', { favourite: true })],
                areas: [],
                limits: { label: 80, sentence: 300 },
                area: { organization: false },
            },
        });

        expect(wrapper.get('[data-testid="diary-tag-favourite"]').attributes('aria-label')).toBe('Tirar «Reeducação da leitura» das favoritas');
    });
});
