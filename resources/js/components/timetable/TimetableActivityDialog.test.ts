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

describe('TimetableActivityDialog aberto de «Educação Especial e Inclusão» (variante dos apoios)', () => {
    const SUPPORT = {
        variant: 'support',
        kinds: [{ value: 'student_support', label: 'Apoio a alunos' }],
        classes: [],
        endpoint: '/acompanhamento/horarios/atividades',
        modalities: [
            { value: 'individual_support', label: 'Apoio individual' },
            { value: 'co_teaching', label: 'Coadjuvação' },
        ],
        candidates: {
            accompanied: [
                { ulid: 'stu-9', identification: 'Aluno Sem Turma' },
                { ulid: 'stu-8', identification: 'Aluna Acompanhada' },
            ],
            classes: [],
        },
    };

    function fieldIds(): string[] {
        return [...document.body.querySelectorAll('form input, form select, form button[role="checkbox"]')].map((control) => control.getAttribute('id') ?? '');
    }

    it('fala de apoios: título e descrição próprios, e a modalidade é «do apoio»', async () => {
        const wrapper = await open(SUPPORT);
        const dialog = document.body.querySelector('[role="dialog"]') as HTMLElement;

        expect(text(dialog.querySelector('h2'))).toBe('Novo apoio');
        expect(text(dialog.querySelector('p'))).toBe('Marque no horário o apoio a um ou mais alunos que acompanha. Não é preciso que tenham turma consigo.');
        expect(text(dialog.querySelector('label[for="timetable-activity-modality"]'))).toBe('Modalidade do apoio');
        expect(dialog.textContent).not.toContain('Adicionar outra atividade');
        expect(dialog.textContent).not.toContain('Direção de turma');
        wrapper.unmount();
    });

    it('editar diz «Editar apoio»', async () => {
        const wrapper = await open({ ...SUPPORT, activity: { ...ACTIVITY, kind: 'student_support', title: 'Apoio Tutorial', school_class: null, modality: 'individual_support', location: null, participants: [] } });

        expect(text(document.body.querySelector('[role="dialog"] h2'))).toBe('Editar apoio');
        wrapper.unmount();
    });

    it('põe primeiro os alunos que acompanha; depois modalidade, dia e horas, local e vigência; o resto em «Mais opções»', async () => {
        const wrapper = await open(SUPPORT);

        expect(fieldIds()).toEqual([
            'support-student-stu-9',
            'support-student-stu-8',
            'timetable-activity-modality',
            'timetable-activity-day',
            'timetable-activity-start',
            'timetable-activity-end',
            'timetable-activity-location',
            'timetable-activity-starts-on',
            'timetable-activity-ends-on',
            'timetable-activity-title',
            'timetable-activity-numbering',
        ]);

        // O tipo de atividade não se escolhe: um apoio é sempre um apoio a alunos.
        expect(document.body.querySelector('#timetable-activity-kind')).toBeNull();
        // Sem turmas, o campo da turma nem aparece.
        expect(document.body.querySelector('#timetable-activity-class')).toBeNull();

        const more = document.body.querySelector('[data-testid="support-more-options"]') as HTMLDetailsElement;
        expect(more.contains(document.body.querySelector('#timetable-activity-title'))).toBe(true);
        expect(more.open).toBe(false);
        wrapper.unmount();
    });

    it('com turmas, a turma (opcional) vai para «Mais opções»', async () => {
        const wrapper = await open({ ...SUPPORT, classes: CLASSES });
        const more = document.body.querySelector('[data-testid="support-more-options"]') as HTMLDetailsElement;

        expect(more.contains(document.body.querySelector('#timetable-activity-class'))).toBe(true);
        wrapper.unmount();
    });

    it('o nome no horário vem preenchido e acompanha a modalidade até alguém escrever outro', async () => {
        const wrapper = await open(SUPPORT);
        const title = document.body.querySelector('#timetable-activity-title') as HTMLInputElement;
        const modality = document.body.querySelector('#timetable-activity-modality') as HTMLSelectElement;

        expect(title.value).toBe('Apoio');

        modality.value = 'co_teaching';
        modality.dispatchEvent(new Event('change'));
        await nextTick();
        expect(title.value).toBe('Coadjuvação');

        title.value = 'Apoio de 3.ª feira';
        title.dispatchEvent(new Event('input'));
        await nextTick();
        modality.value = 'individual_support';
        modality.dispatchEvent(new Event('change'));
        await nextTick();
        expect(title.value).toBe('Apoio de 3.ª feira');
        wrapper.unmount();
    });

    it('cria um apoio para um aluno acompanhado sem turma com um toque — o MESMO pedido de sempre', async () => {
        const wrapper = await open(SUPPORT);
        const body = document.body;

        (body.querySelector('#support-student-stu-9') as HTMLButtonElement).click();
        await nextTick();

        expect(body.querySelectorAll('[data-testid="support-participant-row"]')).toHaveLength(1);
        expect(text(body.querySelector('[data-testid="support-participant-row"]'))).toContain('Aluno Sem Turma');

        const modality = body.querySelector('#timetable-activity-modality') as HTMLSelectElement;
        modality.value = 'individual_support';
        modality.dispatchEvent(new Event('change'));
        (body.querySelector('#timetable-activity-start') as HTMLInputElement).value = '10:00';
        (body.querySelector('#timetable-activity-start') as HTMLInputElement).dispatchEvent(new Event('input'));
        (body.querySelector('#timetable-activity-end') as HTMLInputElement).value = '10:45';
        (body.querySelector('#timetable-activity-end') as HTMLInputElement).dispatchEvent(new Event('input'));
        await nextTick();
        (body.querySelector('form') as HTMLFormElement).dispatchEvent(new Event('submit'));

        expect(formSubmits).toHaveLength(1);
        expect(formSubmits[0].method).toBe('post');
        expect(formSubmits[0].url).toBe('/acompanhamento/horarios/atividades');
        expect(formSubmits[0].data).toMatchObject({
            kind: 'student_support',
            title: 'Apoio individual',
            class_ulid: null,
            day_of_week: 1,
            starts_at: '10:00',
            ends_at: '10:45',
            modality: 'individual_support',
            location: null,
            participants: [{ ulid: null, student: 'stu-9', starts_on: '2026-10-15', ends_on: null }],
        });
        // As mesmas chaves do pedido do Horário geral, mais as três que um apoio sempre levou.
        expect(Object.keys(formSubmits[0].data).filter((key) => !['errors', 'processing', 'clearErrors', 'transform', 'post', 'put'].includes(key)).sort()).toEqual(
            ['class_ulid', 'day_of_week', 'ends_at', 'ends_on', 'kind', 'location', 'modality', 'numbering_enabled', 'numbering_start', 'participants', 'starts_at', 'starts_on', 'title'],
        );
        wrapper.unmount();
    });

    it('desmarcar o aluno tira-o do apoio', async () => {
        const wrapper = await open(SUPPORT);
        const check = document.body.querySelector('#support-student-stu-8') as HTMLButtonElement;

        check.click();
        await nextTick();
        expect(document.body.querySelectorAll('[data-testid="support-participant-row"]')).toHaveLength(1);

        check.click();
        await nextTick();
        expect(document.body.querySelectorAll('[data-testid="support-participant-row"]')).toHaveLength(0);
        wrapper.unmount();
    });

    it('sem alunos acompanhados, diz o passo seguinte e leva a «Alunos acompanhados»', async () => {
        const wrapper = await open({ ...SUPPORT, candidates: { accompanied: [], classes: [] } });
        const empty = document.body.querySelector('[data-testid="support-no-accompanied"]') as HTMLElement;

        expect(text(empty)).toContain('Ainda não acompanha nenhum aluno.');
        expect(empty.querySelector('[data-testid="support-go-to-students"]')?.getAttribute('href')).toBe('/acompanhamento/alunos');
        expect(empty.querySelector('[data-testid="support-go-to-students"]')?.classList.contains('min-h-11')).toBe(true);
        wrapper.unmount();
    });

    it('os alunos das turmas continuam a poder ser acrescentados, depois dos acompanhados', async () => {
        const wrapper = await open({
            ...SUPPORT,
            candidates: { accompanied: SUPPORT.candidates.accompanied, classes: [{ label: '5.º A', students: [{ ulid: 'stu-1', identification: 'Aluno Um' }] }] },
        });
        const select = document.body.querySelector('[data-testid="support-add-select"]') as HTMLSelectElement;

        // Os acompanhados escolhem-se à vista: na lista de acrescentar só ficam os das turmas.
        expect([...select.querySelectorAll('optgroup')].map((group) => group.getAttribute('label'))).toEqual(['5.º A']);
        wrapper.unmount();
    });

    it('todos os alvos têm pelo menos 44 px: a linha de cada aluno é uma etiqueta alta', async () => {
        const wrapper = await open(SUPPORT);

        for (const label of document.body.querySelectorAll('[data-testid="support-accompanied"] label')) {
            expect(label.classList.contains('min-h-11')).toBe(true);
        }

        expect(document.body.querySelector('[data-testid="support-more-options"] summary')?.classList.contains('min-h-11')).toBe(true);
        wrapper.unmount();
    });
});

describe('TimetableActivityDialog: vigência por omissão e duplicar (0.276.0)', () => {
    const YEAR = { starts_on: '2026-10-15', ends_on: '2027-06-30', label: '2026/2027' };

    // O diálogo está num portal: lê-se do documento.
    function value(id: string): string {
        return (document.body.querySelector(`#${id}`) as HTMLInputElement).value;
    }

    async function submit(): Promise<void> {
        (document.body.querySelector('[data-testid="timetable-activity-form"]') as HTMLFormElement).dispatchEvent(new Event('submit'));
        await nextTick();
    }

    it('uma atividade nova propõe o ano letivo do contexto, e as duas datas continuam editáveis', async () => {
        await open({ defaultValidity: YEAR });

        expect(value('timetable-activity-starts-on')).toBe('2026-10-15');
        expect(value('timetable-activity-ends-on')).toBe('2027-06-30');

        const ends = document.body.querySelector('#timetable-activity-ends-on') as HTMLInputElement;
        ends.value = '';
        ends.dispatchEvent(new Event('input'));
        await nextTick();
        expect(value('timetable-activity-ends-on')).toBe('');
    });

    it('sem ano letivo, as datas ficam vazias como sempre', async () => {
        await open({ defaultValidity: null });

        expect(value('timetable-activity-starts-on')).toBe('');
        expect(value('timetable-activity-ends-on')).toBe('');
    });

    it('uma atividade que já existe mostra a sua vigência, vazia incluída (nunca a do ano)', async () => {
        await open({ activity: ACTIVITY, defaultValidity: YEAR });

        expect(value('timetable-activity-starts-on')).toBe('');
        expect(value('timetable-activity-ends-on')).toBe('');
    });

    it('duplicar abre o formulário de criação já preenchido, com a vigência por omissão, e grava como atividade nova', async () => {
        await open({
            defaultValidity: YEAR,
            template: { ...ACTIVITY, starts_on: '2026-09-14', ends_on: '2026-12-18', numbering_enabled: true, numbering_start: 4, records_count: 7 },
        });

        expect(text(document.body.querySelector('[role="dialog"] h2'))).toBe('Duplicar atividade');
        expect(value('timetable-activity-title')).toBe('DT 6.º D');
        expect(value('timetable-activity-class')).toBe('cls-1');
        expect(value('timetable-activity-day')).toBe('3');
        expect(value('timetable-activity-start')).toBe('10:00');
        expect(value('timetable-activity-end')).toBe('10:50');
        // A vigência é a por omissão, e não a da origem (nunca antes de hoje).
        expect(value('timetable-activity-starts-on')).toBe('2026-10-15');
        expect(value('timetable-activity-ends-on')).toBe('2027-06-30');

        await submit();
        expect(formSubmits).toHaveLength(1);
        expect(formSubmits[0].method).toBe('post');
        expect(formSubmits[0].url).toBe('/timetable-activities');
        expect(formSubmits[0].data).toMatchObject({ title: 'DT 6.º D', numbering_enabled: true, numbering_start: 4, starts_on: '2026-10-15' });
    });

    it('duplicar um apoio leva só os participantes que ainda contam, como linhas novas', async () => {
        await open({
            modalities: [{ value: 'group_support', label: 'Apoio em grupo' }],
            candidates: { accompanied: [], classes: [] },
            defaultValidity: YEAR,
            template: {
                ...ACTIVITY,
                kind: 'student_support',
                modality: 'group_support',
                location: 'Sala 12',
                participants: [
                    { ulid: 'p-1', student: 'stu-1', identification: 'Aluno 1', starts_on: '2026-09-14', ends_on: null },
                    { ulid: 'p-2', student: 'stu-2', identification: 'Aluno 2', starts_on: '2026-09-14', ends_on: '2026-10-01' },
                ],
            },
        });

        await submit();
        expect(formSubmits[0].data.location).toBe('Sala 12');
        expect(formSubmits[0].data.participants).toEqual([{ ulid: null, student: 'stu-1', starts_on: '2026-10-15', ends_on: null }]);
    });
});
