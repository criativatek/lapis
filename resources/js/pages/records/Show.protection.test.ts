import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import UnsavedFormsGuard from '@/components/UnsavedFormsGuard.vue';
import { resetUnsavedFormsForTests } from '@/composables/useUnsavedForms';
import type { InertiaFake } from '@/testing/inertiaFake';
import Show from './Show.vue';

/** A descrição de um registo não desaparece em silêncio ao sair. */
const inertia = vi.hoisted(() => ({ fake: null as unknown }));

vi.mock('@inertiajs/vue3', async () => {
    const { createInertiaFake } = await import('@/testing/inertiaFake');
    const fake = createInertiaFake();
    const stub = defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) });

    inertia.fake = fake;

    return { router: fake.router, useForm: fake.useForm, usePage: () => ({ props: {} }), Head: stub, Link: stub };
});

const fake = (): InertiaFake => inertia.fake as InertiaFake;
let wrapper: VueWrapper | null = null;

function mountPage(records: unknown[] = []): VueWrapper {
    const props = {
        schoolClass: { ulid: 'class-1', label: '7.º A', subject: 'Português' },
        enrollments: [{ id: 1, name: 'Maria Silva' }],
        activeEnrollmentIds: [1],
        domains: [],
        kinds: [{ value: 'note', label: 'Nota', group: 'other', group_label: 'Outros' }],
        severities: [],
        records,
        consultation: { year: 'year-1', class: 'class-1' },
        ai: { available: false, reason: 'plan' },
        incidentRewrite: null,
        incidentRewriteError: null,
    };

    wrapper = mount(defineComponent({ render: () => h('div', [h(Show, props as never), h(UnsavedFormsGuard)]) }), {
        attachTo: document.body,
    });

    return wrapper;
}

const dialog = () => document.body.querySelector('[data-testid="unsaved-changes-dialog"]');

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    fake().reset();
    resetUnsavedFormsForTests();
    document.body.innerHTML = '';
});

describe('records/Show — proteção do registo', () => {
    it('sem nada escrito, sai sem perguntar', async () => {
        mountPage();
        await flushPromises();

        fake().router.visit('/outra');
        await flushPromises();

        expect(fake().visits).toHaveLength(1);
    });

    it('com a descrição escrita, outra ação da página segue sem perguntar', async () => {
        const page = mountPage();
        await page.get('textarea').setValue('Por guardar.');

        fake().router.put('/classes/class-1/records/tpc', {});
        await flushPromises();

        expect(fake().visits).toHaveLength(1);
        expect(dialog()).toBeNull();
    });

    it('com a descrição escrita, sair pergunta', async () => {
        const page = mountPage();
        await page.get('textarea').setValue('Trouxe o trabalho por acabar.');

        fake().router.visit('/outra');
        await flushPromises();

        expect(fake().visits).toHaveLength(0);
        expect(dialog()).not.toBeNull();
    });

    const record = (ulid: string, description: string) => ({
        ulid,
        kind: 'note',
        kind_label: 'Nota',
        description,
        occurred_at: '2026-10-01T10:00:00+01:00',
        enrollment_id: 1,
        student: 'Maria Silva',
        domain_id: null,
        disciplinary_severity: null,
        homework_status: null,
        participation_level: null,
        activity_evaluation: null,
        activity_include_in_report: null,
        lesson_id: null,
        can_update: true,
        can_delete: true,
    });

    it('guardar um registo, tentar abrir outro antes da resposta e cancelar: o registo novo fica em branco', async () => {
        const page = mountPage([record('a', 'Texto do aluno A.'), record('b', 'Texto do aluno B.')]);
        const form = fake().forms[0];
        const text = () => (page.get('textarea').element as HTMLTextAreaElement).value;
        const edit = (index: number) => page.findAll('button[aria-label^="Editar registo"]')[index];

        await edit(0).trigger('click');
        await page.get('textarea').setValue('Texto do aluno A, corrigido.');
        await page.get('form').trigger('submit');
        await edit(1).trigger('click');
        await form.succeed();
        await flushPromises();
        await page.findAll('button').find((button) => button.text() === 'Cancelar')?.trigger('click');

        expect(text()).toBe('');
        expect(form.enrollment_id).toBeNull();

        // Mesmo abrindo B a seguir e cancelando, o texto de A nunca volta.
        await edit(1).trigger('click');
        await page.findAll('button').find((button) => button.text() === 'Cancelar')!.trigger('click');
        expect(text()).toBe('');
    });

    it('limpar o registo nunca traz de volta o texto de uma gravação anterior', async () => {
        const page = mountPage();
        const form = fake().forms[0];
        // É o que o `useForm` faz depois de gravar: o que lá estava passa a ser o «por omissão».
        (form as unknown as { defaults: (values: Record<string, unknown>) => void }).defaults({ description: 'Texto do aluno A.' });
        await page.get('textarea').setValue('Outro.');

        await page.findAll('button').find((button) => button.text() === 'Limpar')!.trigger('click');

        expect((page.get('textarea').element as HTMLTextAreaElement).value).toBe('');
    });

    it('depois de um registo individual, marcar a caixa de um aluno não redesenha a página antes do `change`', async () => {
        const on = vi.spyOn(fake().router, 'on');
        const page = mountPage();
        const flash = on.mock.calls.find(([name]) => name === 'flash')![1];
        flash(new CustomEvent('flash', { detail: { flash: { record_created: { ulid: 'novo', individual: true } } } }));
        await page.findAll('button').find((button) => button.text() === 'Alunos')!.trigger('click');
        const box = page.get('input[type="checkbox"]');

        await box.trigger('input');
        expect(page.find('[data-test="saved-communication"]').exists()).toBe(true);

        await box.trigger('change');
        expect(page.find('[data-test="saved-communication"]').exists()).toBe(false);
        on.mockRestore();
    });

    it('escolher numa lista também não redesenha a página antes do `change`', async () => {
        const on = vi.spyOn(fake().router, 'on');
        const page = mountPage();
        const flash = on.mock.calls.find(([name]) => name === 'flash')![1];
        flash(new CustomEvent('flash', { detail: { flash: { record_created: { ulid: 'novo', individual: true } } } }));
        await flushPromises();

        await page.get('form select').trigger('input');

        expect(page.find('[data-test="saved-communication"]').exists()).toBe(true);
        on.mockRestore();
    });
});
