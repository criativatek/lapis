import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import type { DescriptorDimensionOption } from '@/lib/descriptors';
import Index from './Index.vue';

const visits = vi.hoisted(() => [] as Array<{ method: string; url: string; data: Record<string, unknown> }>);
const page = vi.hoisted(() => ({ props: { errors: {} as Record<string, string>, impersonating: false } }));

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<div />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: {
        post: (url: string, data: Record<string, unknown>, options?: { onFinish?: () => void }) => {
            visits.push({ method: 'post', url, data });
            options?.onFinish?.();
        },
        put: (url: string, data: Record<string, unknown>, options?: { onFinish?: () => void }) => {
            visits.push({ method: 'put', url, data });
            options?.onFinish?.();
        },
    },
    usePage: () => page,
}));

const dimensions: DescriptorDimensionOption[] = [
    { value: 'descriptor_consolidated', label: 'Aprendizagens consolidadas' },
    { value: 'descriptor_difficulty', label: 'Dificuldades' },
    { value: 'descriptor_guidance', label: 'Orientações' },
];

function mountPage() {
    return mount(Index, {
        props: { descriptors: [], sharedByColleagues: [], dimensions, canShare: false, max: 500, textMax: 200 },
    });
}

describe('descriptors/Index', () => {
    beforeEach(() => {
        visits.length = 0;
        window.localStorage.clear();
        page.props = reactive({ errors: {}, impersonating: false });
    });

    it('guardar envia só o tipo e o texto: a confirmação nunca vai sem o professor a pedir', async () => {
        const wrapper = mountPage();
        await wrapper.get('[data-testid="descriptor-dimension"]').setValue('descriptor_guidance');
        await wrapper.get('[data-testid="descriptor-text"]').setValue('Rever as frações');
        await wrapper.get('[data-testid="descriptor-create"] form').trigger('submit');

        expect(visits).toEqual([{ method: 'post', url: '/descritores', data: { dimension: 'descriptor_guidance', text: 'Rever as frações' } }]);
    });

    it('o aviso de uma palavra comum mostra-se junto do formulário e confirmar volta a enviar com confirm', async () => {
        const wrapper = mountPage();
        await wrapper.get('[data-testid="descriptor-dimension"]').setValue('descriptor_guidance');
        await wrapper.get('[data-testid="descriptor-text"]').setValue('Explica de forma clara');
        await wrapper.get('[data-testid="descriptor-create"] form').trigger('submit');
        page.props.errors = { confirm: 'A palavra «clara» coincide com o nome de um aluno. Se não se refere a um aluno, confirme.' };
        await flushPromises();

        expect(wrapper.get('[data-testid="descriptor-confirm"]').text()).toContain('coincide com o nome de um aluno');
        await wrapper.get('[data-testid="descriptor-confirm-save"]').trigger('click');

        expect(visits[1].data).toEqual({ dimension: 'descriptor_guidance', text: 'Explica de forma clara', confirm: true });
    });

    it('o tipo usado da última vez vem pré-selecionado', () => {
        window.localStorage.setItem('lapis:descriptors:last-dimension', 'descriptor_difficulty');

        expect((mountPage().get('[data-testid="descriptor-dimension"]').element as HTMLSelectElement).value).toBe('descriptor_difficulty');
    });

    it('o aviso de confirmação some quando o texto muda', async () => {
        const wrapper = mountPage();
        await wrapper.get('[data-testid="descriptor-dimension"]').setValue('descriptor_guidance');
        await wrapper.get('[data-testid="descriptor-text"]').setValue('Explica de forma clara');
        await wrapper.get('[data-testid="descriptor-create"] form').trigger('submit');
        page.props.errors = { confirm: 'A palavra «clara» coincide com o nome de um aluno. Se não se refere a um aluno, confirme.' };
        await flushPromises();
        expect(wrapper.find('[data-testid="descriptor-confirm"]').exists()).toBe(true);

        await wrapper.get('[data-testid="descriptor-text"]').setValue('Explica de forma organizada');
        expect(wrapper.find('[data-testid="descriptor-confirm"]').exists()).toBe(false);
    });
});
