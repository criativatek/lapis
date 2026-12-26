import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type * as VueModule from 'vue';
import { defineComponent, h } from 'vue';
import Show from './Show.vue';

type FormLike = Record<string, unknown> & {
    put: ReturnType<typeof vi.fn>;
    transformed: ((data: Record<string, unknown>) => Record<string, unknown>) | null;
};

const created = vi.hoisted(() => ({ forms: [] as FormLike[] }));

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await vi.importActual<typeof VueModule>('vue');

    return {
        Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
        Link: defineComponent({
            inheritAttrs: false,
            setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
        }),
        router: { post: vi.fn(), put: vi.fn(), delete: vi.fn(), get: vi.fn(), on: vi.fn(() => () => {}) },
        useForm: (data: Record<string, unknown>) => {
            const form = reactive({
                ...data,
                errors: {},
                processing: false,
                recentlySuccessful: false,
                transformed: null as FormLike['transformed'],
                transform(callback: NonNullable<FormLike['transformed']>) {
                    this.transformed = callback;

                    return this;
                },
                post: vi.fn(),
                put: vi.fn(),
                reset: vi.fn(),
                clearErrors: vi.fn(),
            }) as unknown as FormLike;

            created.forms.push(form);

            return form;
        },
    };
});

type Block = { kind: 'paragraph'; text: string } | { kind: 'list'; lead: string | null; items: string[] };

const wrappers: VueWrapper[] = [];

function section(overrides: Record<string, unknown> = {}) {
    return {
        ulid: 'section-1',
        key: 'handover_work',
        heading: 'Trabalho realizado',
        position: 30,
        included: true,
        body: 'Entre 01/09/2026 e 26/10/2026 estavam previstas 7 aulas.',
        blocks: [{ kind: 'paragraph', text: 'Entre 01/09/2026 e 26/10/2026 estavam previstas 7 aulas.' }] as Block[],
        edited: false,
        can_restore: false,
        has_content: true,
        sources: ['lessons', 'generated_text'],
        data: {
            tables: [
                { caption: 'Últimos sumários', headers: ['Data', 'Lição', 'Sumário'], rows: [['20/10/2026', '11', 'Leitura orientada.']] },
            ],
        },
        can_rewrite: false,
        may_name_students: false,
        ...overrides,
    };
}

function handoverProps(report: Record<string, unknown> = {}, extra: Record<string, unknown> = {}) {
    return {
        report: {
            ulid: 'report-1',
            title: 'Passagem de testemunho · 7.º A · de 01/09/2026 a 26/10/2026',
            type: 'class_handover',
            type_label: 'Passagem de testemunho',
            status: 'draft',
            status_label: 'Rascunho',
            tone: 'objective',
            scope_label: 'De 01/09/2026 a 26/10/2026',
            scope_kind: 'date_range',
            subject_label: '7.º A · Português',
            teacher_input: { handover_note: 'A turma responde bem a trabalho de pares.' },
            name_students: false,
            author: 'Ana Martins',
            updated_at: '2026-10-26T16:40:00+00:00',
            finalized_at: null,
            finalized_by: null,
            based_on: null,
            is_handover: true,
            handover_note_max: 5000,
            ...report,
        },
        sections: [section()],
        identity: { name: 'Escola de Exemplo', header_lines: [], footer_note: null, logo_url: null, is_configured: true },
        heading: { title: 'Passagem de testemunho', subtitle: '7.º A · Português · De 01/09/2026 a 26/10/2026' },
        signatureCaption: 'Docente responsável',
        logo: { shown: false, available: false },
        characterisation: { available: false, asks_planning: false, planning: [] },
        library: null,
        enrollments: [],
        comparison: null,
        can: { update: true, finalize: true, delete: true, export: true, derive: true },
        canSaveTemplate: { personal: false, institutional: false },
        ai: { available: false, reason: null, modes: [] },
        ...extra,
    };
}

function render(report: Record<string, unknown> = {}, extra: Record<string, unknown> = {}) {
    const wrapper = mount(Show, { props: handoverProps(report, extra) });
    wrappers.push(wrapper);

    return wrapper;
}

/** O formulário da nota: o único com `handover_note` nos contributos. */
function handoverForm(): FormLike {
    const form = created.forms.find(
        (candidate) => typeof candidate.teacher_input === 'object' && candidate.teacher_input !== null && 'handover_note' in candidate.teacher_input,
    );

    if (!form) {
        throw new Error('O formulário da nota não foi criado.');
    }

    return form;
}

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    created.forms.length = 0;
});

describe('reports/Show — passagem de testemunho, em rascunho', () => {
    it('mostra a nota de quem passa a turma em vez da caracterização', () => {
        const wrapper = render();
        const panel = wrapper.get('[data-testid="handover-panel"]');

        expect(panel.text()).toContain('Nota de quem passa a turma');
        expect((panel.get('#handover-note').element as HTMLTextAreaElement).value).toBe('A turma responde bem a trabalho de pares.');
        expect(panel.get('#handover-note').attributes('maxlength')).toBe('5000');
        expect(panel.text()).toContain('nunca é enviada a um motor de inteligência artificial');
        expect(wrapper.text()).not.toContain('Caracterização');
        expect(wrapper.find('#final-note').exists()).toBe(false);
    });

    it('guarda a nota e a decisão sobre os nomes num só pedido', async () => {
        const wrapper = render();
        const panel = wrapper.get('[data-testid="handover-panel"]');

        await panel.get('#handover-note').setValue('Nota revista.');
        await panel.get('input[type="checkbox"]').setValue(true);
        await panel.get('button').trigger('click');

        const form = handoverForm();

        expect(form.put).toHaveBeenCalledWith('/reports/report-1', { preserveScroll: true });
        expect(form.transformed?.({ name_students: true, teacher_input: { handover_note: 'Nota revista.' } })).toEqual({
            name_students: true,
            teacher_input: { handover_note: 'Nota revista.' },
        });
    });

    it('uma nota em branco chega ao servidor como ausente, nunca como texto vazio', async () => {
        const wrapper = render();

        await wrapper.get('[data-testid="handover-panel"] button').trigger('click');

        expect(handoverForm().transformed?.({ name_students: false, teacher_input: { handover_note: '   ' } })).toEqual({
            name_students: false,
            teacher_input: { handover_note: null },
        });
    });

    it('nunca oferece o assistente de redação, nem guardar como modelo', () => {
        const wrapper = render({}, {
            // Mesmo que o servidor dissesse que há um motor: neste tipo o ecrã não o desenha.
            ai: { available: true, reason: null, modes: [{ value: 'clearer', label: 'Mais claro' }] },
            sections: [section({ can_rewrite: true })],
        });

        expect(wrapper.text()).not.toContain('Aperfeiçoar');
        expect(wrapper.text()).not.toContain('Guardar como modelo');
    });

    it('desenha os factos de cada secção como tabelas', () => {
        const wrapper = render();
        const table = wrapper.get('[data-testid="composed-table"]');

        expect(table.text()).toContain('Últimos sumários');
        expect(table.text()).toContain('Leitura orientada.');
    });

    it('quem só lê não vê o painel da nota', () => {
        const wrapper = render({}, { can: { update: false, finalize: false, delete: false, export: true, derive: false } });

        expect(wrapper.find('[data-testid="handover-panel"]').exists()).toBe(false);
    });

    it('um relatório de turma continua com a caracterização e sem o painel da nota', () => {
        const wrapper = render({ type: 'class', type_label: 'Relatório de turma', is_handover: false, teacher_input: {} });

        expect(wrapper.find('[data-testid="handover-panel"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Caracterização');
    });
});

describe('reports/Show — passagem de testemunho, finalizada', () => {
    const finalized = { status: 'finalized', status_label: 'Finalizado', finalized_at: '2026-10-26T16:40:00+00:00', finalized_by: 'Ana Martins' };

    it('abre no documento, com as tabelas e o fecho próprio, dentro da folha de impressão', () => {
        const wrapper = render(finalized, { can: { update: false, finalize: false, delete: false, export: true, derive: true } });
        const sheet = wrapper.get('.report-print');

        expect(sheet.classes()).toContain('document-print');
        expect(sheet.text()).toContain('Trabalho realizado');
        expect(sheet.find('[data-testid="composed-table"]').exists()).toBe(true);
        expect(sheet.text()).toContain('Síntese de passagem de testemunho finalizada por Ana Martins');
        expect(sheet.text()).not.toContain('Relatório finalizado por');
        expect(wrapper.find('[data-testid="handover-panel"]').exists()).toBe(false);
    });
});
