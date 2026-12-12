import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import TimetableActivityDialog from './TimetableActivityDialog.vue';
import type { TimetableActivity } from './types';

/**
 * O DIÁLOGO DAS «OUTRAS ATIVIDADES» EM DOIS SÍTIOS.
 *
 * No Horário geral é o de sempre: a primeira parte deste ficheiro CARACTERIZA-O (título,
 * descrição, campos pela ordem em que aparecem, botões e o pedido que sai) e foi escrita
 * contra o componente ANTES de existir a variante dos apoios — o retrato não mudou.
 *
 * Aberto a partir de «Educação Especial e Inclusão» (`variant="support"`) é o MESMO
 * componente e o MESMO pedido, com outra apresentação: os alunos acompanhados primeiro.
 */
const formSubmits = vi.hoisted(() => [] as Array<{ method: string; url: string; data: Record<string, unknown> }>);

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        router: { get: vi.fn(), delete: vi.fn() },
        usePage: () => ({ props: {}, flash: {} }),
        useForm: (initial: Record<string, unknown>) => {
            let transformer = (data: Record<string, unknown>) => data;
            const form: Record<string, unknown> = reactive({
                ...initial,
                errors: {},
                processing: false,
                clearErrors: () => {},
                transform(callback: typeof transformer) {
                    transformer = callback;

                    return form;
                },
                post: (url: string) => formSubmits.push({ method: 'post', url, data: transformer({ ...(form as object) }) }),
                put: (url: string) => formSubmits.push({ method: 'put', url, data: transformer({ ...(form as object) }) }),
            });

            return form;
        },
        Link: defineComponent({
            inheritAttrs: false,
            setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
        }),
    };
});

const KINDS = [
    { value: 'class_direction', label: 'Direção de turma' },
    { value: 'student_support', label: 'Apoio a alunos' },
    { value: 'other', label: 'Outra' },
];

const CLASSES = [{ ulid: 'cls-1', label: '6.º D', subject: 'Matemática' }];

const ACTIVITY: TimetableActivity = {
    ulid: 'act-1',
    kind: 'class_direction',
    kind_label: 'Direção de turma',
    title: 'DT 6.º D',
    day_of_week: 3,
    starts_at: '10:00',
    ends_at: '10:50',
    starts_on: null,
    ends_on: null,
    numbering_enabled: false,
    numbering_start: 1,
    records_count: 0,
    school_class: { ulid: 'cls-1', label: '6.º D' },
} as TimetableActivity;

function text(node: Element | null): string {
    return (node?.textContent ?? '').replace(/\s+/g, ' ').trim();
}

/** O retrato do diálogo: o que o professor lê e por que ordem, sem classes nem marcação. */
function portrait(): Record<string, unknown> {
    const dialog = document.body.querySelector('[role="dialog"]') as HTMLElement;
    const form = dialog.querySelector('form') as HTMLFormElement;

    return {
        title: text(dialog.querySelector('h2')),
        description: text(dialog.querySelector('p')),
        fields: [...form.querySelectorAll('input, select, textarea, button[role="checkbox"]')].map((control) => {
            const id = control.getAttribute('id');
            const label = id ? form.querySelector(`label[for="${id}"]`) : null;

            return [
                control.tagName.toLowerCase(),
                control.getAttribute('type') ?? '',
                id ?? '',
                text(label),
                control.hasAttribute('required') ? 'required' : '',
                control.getAttribute('placeholder') ?? '',
            ]
                .join('|')
                .replace(/\|+$/, '');
        }),
        options: [...form.querySelectorAll('select')].map((select) => [...select.querySelectorAll('option')].map((option) => text(option))),
        buttons: [...form.querySelectorAll('button:not([role="checkbox"])')].map((button) => text(button)),
    };
}

async function open(props: Record<string, unknown>) {
    const wrapper = mount(TimetableActivityDialog, {
        props: { open: true, activity: null, kinds: KINDS, classes: CLASSES, today: '2026-10-15', ...props },
        attachTo: document.body,
    });

    await nextTick();

    return wrapper;
}

afterEach(() => {
    formSubmits.length = 0;
    document.body.innerHTML = '';
});

describe('TimetableActivityDialog no Horário geral (caracterização)', () => {
    it('uma atividade nova: o título, a descrição, os campos pela ordem de sempre e os botões', async () => {
        const wrapper = await open({});

        expect(portrait()).toMatchInlineSnapshot(`
          {
            "buttons": [
              "Cancelar",
              "Guardar",
            ],
            "description": "Direção de turma, apoio, clube, reuniões, coordenação… Aparecem no teu horário, não geram aulas e cada sessão tem o seu sumário.",
            "fields": [
              "select||timetable-activity-kind|Tipo",
              "input||timetable-activity-title|Designação|required|Ex.: DT 6.º D",
              "select||timetable-activity-class|Turma (opcional)",
              "select||timetable-activity-day|Dia",
              "input|time|timetable-activity-start|Início|required",
              "input|time|timetable-activity-end|Fim|required",
              "input|date|timetable-activity-starts-on|Válido desde (opcional)",
              "input|date|timetable-activity-ends-on|Válido até (opcional)",
              "button|button|timetable-activity-numbering|Numerar as sessões",
            ],
            "options": [
              [
                "Direção de turma",
                "Apoio a alunos",
                "Outra",
              ],
              [
                "Sem turma",
                "6.º D · Matemática",
              ],
              [
                "Segunda-feira",
                "Terça-feira",
                "Quarta-feira",
                "Quinta-feira",
                "Sexta-feira",
                "Sábado",
                "Domingo",
              ],
            ],
            "title": "Adicionar outra atividade",
          }
        `);
        wrapper.unmount();
    });

    it('editar uma atividade: os mesmos campos, com «Eliminar»', async () => {
        const wrapper = await open({ activity: ACTIVITY });

        expect(portrait()).toMatchInlineSnapshot(`
          {
            "buttons": [
              "Eliminar",
              "Cancelar",
              "Guardar",
            ],
            "description": "Direção de turma, apoio, clube, reuniões, coordenação… Aparecem no teu horário, não geram aulas e cada sessão tem o seu sumário.",
            "fields": [
              "select||timetable-activity-kind|Tipo",
              "input||timetable-activity-title|Designação|required|Ex.: DT 6.º D",
              "select||timetable-activity-class|Turma (opcional)",
              "select||timetable-activity-day|Dia",
              "input|time|timetable-activity-start|Início|required",
              "input|time|timetable-activity-end|Fim|required",
              "input|date|timetable-activity-starts-on|Válido desde (opcional)",
              "input|date|timetable-activity-ends-on|Válido até (opcional)",
              "button|button|timetable-activity-numbering|Numerar as sessões",
            ],
            "options": [
              [
                "Direção de turma",
                "Apoio a alunos",
                "Outra",
              ],
              [
                "Sem turma",
                "6.º D · Matemática",
              ],
              [
                "Segunda-feira",
                "Terça-feira",
                "Quarta-feira",
                "Quinta-feira",
                "Sexta-feira",
                "Sábado",
                "Domingo",
              ],
            ],
            "title": "Editar outra atividade",
          }
        `);
        wrapper.unmount();
    });

    it('o pedido de uma atividade nova vai para o Horário, sem modalidade, local nem participantes', async () => {
        const wrapper = await open({});
        const body = document.body;

        (body.querySelector('#timetable-activity-title') as HTMLInputElement).value = 'Clube de leitura';
        (body.querySelector('#timetable-activity-title') as HTMLInputElement).dispatchEvent(new Event('input'));
        (body.querySelector('#timetable-activity-start') as HTMLInputElement).value = '14:00';
        (body.querySelector('#timetable-activity-start') as HTMLInputElement).dispatchEvent(new Event('input'));
        (body.querySelector('#timetable-activity-end') as HTMLInputElement).value = '14:50';
        (body.querySelector('#timetable-activity-end') as HTMLInputElement).dispatchEvent(new Event('input'));
        await nextTick();
        (body.querySelector('form') as HTMLFormElement).dispatchEvent(new Event('submit'));

        expect(formSubmits).toHaveLength(1);
        expect(formSubmits[0].method).toBe('post');
        expect(formSubmits[0].url).toBe('/timetable-activities');

        const { errors, processing, clearErrors, transform, post, put, ...data } = formSubmits[0].data;
        void errors;
        void processing;
        void clearErrors;
        void transform;
        void post;
        void put;

        expect(data).toMatchInlineSnapshot(`
          {
            "class_ulid": null,
            "day_of_week": 1,
            "ends_at": "14:50",
            "ends_on": "",
            "kind": "class_direction",
            "location": undefined,
            "modality": undefined,
            "numbering_enabled": false,
            "numbering_start": 1,
            "starts_at": "14:00",
            "starts_on": "",
            "title": "Clube de leitura",
          }
        `);
        wrapper.unmount();
    });

    it('fechar com campos preenchidos fecha logo, como sempre: a guarda de alterações é só dos apoios', async () => {
        const wrapper = await open({});

        (document.body.querySelector('#timetable-activity-title') as HTMLInputElement).value = 'Clube';
        (document.body.querySelector('#timetable-activity-title') as HTMLInputElement).dispatchEvent(new Event('input'));
        await nextTick();

        const cancel = [...document.body.querySelectorAll('form button')].find((button) => text(button) === 'Cancelar') as HTMLButtonElement;
        cancel.click();
        await nextTick();

        expect(wrapper.emitted('update:open')).toEqual([[false]]);
        wrapper.unmount();
    });
});
