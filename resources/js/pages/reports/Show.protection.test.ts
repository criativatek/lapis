import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import UnsavedFormsGuard from '@/components/UnsavedFormsGuard.vue';
import { resetUnsavedFormsForTests } from '@/composables/useUnsavedForms';
import type { InertiaFake } from '@/testing/inertiaFake';
import Show from './Show.vue';

/** O texto de um relatório não desaparece: nem ao gravar, nem ao abrir outra secção. */
const inertia = vi.hoisted(() => ({ fake: null as unknown }));

vi.mock('@inertiajs/vue3', async () => {
    const { createInertiaFake } = await import('@/testing/inertiaFake');
    const fake = createInertiaFake();
    const stub = defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) });

    inertia.fake = fake;

    return { router: fake.router, useForm: fake.useForm, Head: stub, Link: stub };
});

const fake = (): InertiaFake => inertia.fake as InertiaFake;
let wrapper: VueWrapper | null = null;

const section = (ulid: string, heading: string, body: string) => ({
    ulid,
    key: ulid,
    heading,
    position: 1,
    included: true,
    body,
    blocks: [{ kind: 'paragraph', text: body }],
    edited: false,
    can_restore: false,
    has_content: true,
    sources: [],
    data: null,
});

function mountPage(extra: Record<string, unknown> = {}): VueWrapper {
    const props = {
        report: {
            ulid: 'report-1',
            title: 'Relatório de turma',
            type: 'class',
            type_label: 'Turma',
            status: 'draft',
            status_label: 'Rascunho',
            tone: 'neutral',
            scope_label: '1.º Período',
            scope_kind: 'term',
            subject_label: 'Matemática',
            teacher_input: {},
            name_students: false,
            author: 'Docente',
            updated_at: '2026-08-31T10:00:00+01:00',
            finalized_at: null,
            finalized_by: null,
            based_on: null,
        },
        sections: [section('s1', 'Primeira', 'Texto um.'), section('s2', 'Segunda', 'Texto dois.')],
        identity: { name: 'Escola', header_lines: [], footer_note: null, logo_url: null, is_configured: true },
        heading: { title: 'Relatório de turma', subtitle: '7.º A' },
        signatureCaption: 'Docente responsável',
        logo: { shown: false, available: false },
        characterisation: { available: false, asks_planning: false, planning: [] },
        library: null,
        enrollments: [],
        comparison: null,
        can: { update: true, finalize: false, delete: false, export: false, derive: false },
        canSaveTemplate: { personal: false, institutional: false },
        ai: { available: false, reason: null, modes: [] },
        ...extra,
    };

    wrapper = mount(defineComponent({ render: () => h('div', [h(Show, props as never), h(UnsavedFormsGuard)]) }), {
        attachTo: document.body,
    });

    return wrapper;
}

const dialog = () => document.body.querySelector('[data-testid="unsaved-changes-dialog"]');
const sectionTextarea = (page: VueWrapper) => page.findAll('article textarea')[0];

async function edit(page: VueWrapper, index: number): Promise<void> {
    const pencil = page.findAll('article')[index].findAll('button').find((button) => button.find('.lucide-pencil').exists());
    await pencil!.trigger('click');
}

const save = (page: VueWrapper) => page.findAll('article button').find((button) => button.text() === 'Guardar')!.trigger('click');

/** O servidor responde ao primeiro pedido do `router`. */
async function accept(): Promise<void> {
    const options = fake().visits[0].options as { onSuccess?: () => void; onFinish?: () => void };
    options.onSuccess?.();
    options.onFinish?.();
    await flushPromises();
}

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    fake().reset();
    resetUnsavedFormsForTests();
    document.body.innerHTML = '';
});

describe('reports/Show — proteção do texto das secções', () => {
    it('o que se escreve depois de enviar não é apagado pela resposta', async () => {
        const page = mountPage();
        await edit(page, 0);
        await sectionTextarea(page).setValue('Texto enviado.');
        await save(page);
        await sectionTextarea(page).setValue('Texto enviado e acrescentado.');
        await accept();

        expect((sectionTextarea(page).element as HTMLTextAreaElement).value).toBe('Texto enviado e acrescentado.');
        expect(page.get('[data-testid="save-state"]').text()).toBe('Por guardar');
    });

    it('sem alterações depois do envio, o editor fecha como antes', async () => {
        const page = mountPage();
        await edit(page, 0);
        await sectionTextarea(page).setValue('Texto enviado.');
        await save(page);
        await accept();

        expect(page.findAll('article textarea')).toHaveLength(0);
    });

    it('abrir outra secção com texto por guardar pergunta antes de o substituir', async () => {
        const page = mountPage();
        await edit(page, 0);
        await sectionTextarea(page).setValue('Texto por guardar.');
        await edit(page, 1);
        await flushPromises();

        expect(dialog()).not.toBeNull();
        expect((sectionTextarea(page).element as HTMLTextAreaElement).value).toBe('Texto por guardar.');
    });

    it('sair durante a gravação da secção espera por ela', async () => {
        const page = mountPage();
        await edit(page, 0);
        await sectionTextarea(page).setValue('Texto enviado.');
        await save(page);

        fake().router.visit('/outra');
        await flushPromises();
        expect(fake().visits).toHaveLength(1);

        await accept();
        expect(fake().visits).toHaveLength(2);
    });

    async function finalize(page: VueWrapper): Promise<void> {
        const button = (text: string) => page.findAll('button').find((candidate) => candidate.text() === text)!;
        await button('Finalizar relatório').trigger('click');
        await button('Sim, finalizar').trigger('click');
        await flushPromises();
    }

    const canFinalize = { can: { update: true, finalize: true, delete: false, export: false, derive: false } };

    it('finalizar com o título por guardar pergunta antes', async () => {
        const page = mountPage(canFinalize);
        await page.get('#title').setValue('Outro título');
        await finalize(page);

        expect(dialog()).not.toBeNull();
        expect(fake().visits).toHaveLength(0);
    });

    it('finalizar com a nota de passagem por guardar pergunta antes', async () => {
        const report = { ...(mountPage().findComponent(Show).props('report') as object), is_handover: true };
        wrapper!.unmount();
        fake().reset();
        const page = mountPage({ ...canFinalize, report });
        await page.get('#handover-note').setValue('Nota a passar.');
        await finalize(page);

        expect(dialog()).not.toBeNull();
        expect(fake().visits).toHaveLength(0);
    });

    it('finalizar com a caracterização por guardar pergunta antes', async () => {
        const page = mountPage({ ...canFinalize, characterisation: { available: false, asks_planning: false, planning: [] } });
        await page.get('#final-note').setValue('Síntese.');
        await finalize(page);

        expect(dialog()).not.toBeNull();
        expect(fake().visits).toHaveLength(0);
    });

    it('enquanto uma secção grava, as outras ações que gravam ficam desativadas', async () => {
        const page = mountPage();
        await edit(page, 0);
        await sectionTextarea(page).setValue('Texto.');
        await save(page);

        const exclude = () => page.findAll('button').find((button) => button.text() === 'Excluir')!;
        expect(exclude().attributes('disabled')).toBeDefined();

        await accept();
        expect(exclude().attributes('disabled')).toBeUndefined();
    });
});

/** Ensaio transversal de 31/12/2026: o que o professor via num relatório real. */
describe('reports/Show — ensaio transversal', () => {
    const finalized = (body: string) => ({ ...section('x', 'Fixada', body), ulid: null });

    it('um relatório finalizado não pede para guardar nada ao sair nem ao descarregar', async () => {
        const report = { ...(mountPage().findComponent(Show).props('report') as object), status: 'finalized', status_label: 'Finalizado' };
        wrapper!.unmount();
        fake().reset();
        mountPage({
            report,
            sections: [finalized('Texto fixado um.'), finalized('Texto fixado dois.')],
            can: { update: false, finalize: false, delete: false, export: true, derive: true },
        });

        const unload = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(unload);
        expect(unload.defaultPrevented).toBe(false);

        fake().router.visit('/reports');
        await flushPromises();
        expect(dialog()).toBeNull();
        expect(fake().visits).toHaveLength(1);
    });

    it('sem apoio à redação, a razão aparece uma vez e não em cada secção', () => {
        const page = mountPage({
            sections: [
                { ...section('s1', 'Primeira', 'Texto um.'), can_rewrite: true },
                { ...section('s2', 'Segunda', 'Texto dois.'), can_rewrite: true },
            ],
            ai: { available: false, reason: 'off', modes: [] },
        });

        const sentence = 'O apoio à redação não está ativado nesta instalação.';
        expect(page.get('[data-testid="rewrite-unavailable"]').text()).toBe(sentence);
        expect(page.text().split(sentence)).toHaveLength(2);
    });

    it('sem identidade da escola, o rascunho diz que o cabeçalho leva o nome da conta', () => {
        const page = mountPage({ identity: { name: 'Docente', header_lines: [], footer_note: null, logo_url: null, is_configured: false } });

        expect(page.get('[data-testid="identity-missing-draft"]').text()).toContain('leva o nome da conta');
        expect(page.text()).not.toContain('leva apenas o nome e os contactos da escola');
    });
});
