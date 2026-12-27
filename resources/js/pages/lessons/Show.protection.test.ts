import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { installWriteOrdering, resetTeacherWritesForTests } from '@/composables/teacherWrites';
import { installPopstateGate } from '@/lib/popstateGate';
import type { InertiaFake } from '@/testing/inertiaFake';
import Show from './Show.vue';

/** O sumário não desaparece: sair a meio da gravação espera por ela, e o «voltar» pergunta. */
const inertia = vi.hoisted(() => ({ fake: null as unknown }));

vi.mock('@inertiajs/vue3', async () => {
    const { createInertiaFake } = await import('@/testing/inertiaFake');
    const fake = createInertiaFake();
    const stub = defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) });

    inertia.fake = fake;

    return { router: fake.router, useForm: fake.useForm, Head: stub, Link: stub };
});

vi.mock('@/components/ui/dialog', () => {
    const passthrough = defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) });

    return {
        Dialog: defineComponent({
            props: { open: { type: Boolean, default: false } },
            setup: (props, { slots }) => () => (props.open ? h('div', slots.default?.()) : null),
        }),
        DialogClose: passthrough,
        DialogContent: passthrough,
        DialogDescription: passthrough,
        DialogFooter: passthrough,
        DialogHeader: passthrough,
        DialogTitle: passthrough,
    };
});

const fake = (): InertiaFake => inertia.fake as InertiaFake;
const wrappers: VueWrapper[] = [];

function mountPage(): VueWrapper {
    const wrapper = mount(Show, {
        props: {
            lesson: {
                ulid: 'lesson-a',
                starts_at: '2026-09-09T09:00:00+01:00',
                ends_at: '2026-09-09T09:50:00+01:00',
                status: 'preparation',
                status_label: 'Por preparar',
                lesson_number: 3,
                lesson_number_end: null,
                lesson_number_manual: false,
                can_set_number: true,
                summary_version: 4,
                outcome: null,
                outcome_label: null,
                outcome_reason_label: null,
                outcome_note: null,
                can_record_outcome: true,
                absence_reasons: [],
                pending_plan: null,
                personal_reminder: null,
                can_delete: true,
                can_clear_summary: false,
                school_class: { ulid: 'class-a', label: '7.º A', subject: 'Matemática' },
                context_label: '7.º A',
                class_group_label: null,
                classroom_url: null,
                summary: null,
            },
            attendance: {
                recorded: false,
                recorded_at: null,
                can_edit: true,
                excluded_without_left_on: 0,
                students: [],
                counts: { present: 0, absent: 0 },
                roster_error: null,
            },
            day_events: [],
            calendar_conflict: null,
        } as never,
        global: { stubs: { teleport: true } },
    });
    wrappers.push(wrapper);

    return wrapper;
}

const paths = () => fake().visits.map((visit) => new URL(visit.url, window.location.origin).pathname);

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    fake().reset();
    resetTeacherWritesForTests();
});

describe('lessons/Show — proteção do sumário', () => {
    it('sair enquanto o sumário grava espera pela resposta e não o cancela', async () => {
        const wrapper = mountPage();
        const summary = fake().forms[0];
        summary.content = 'Sumário de hoje';
        await wrapper.find('form').trigger('submit');
        await flushPromises();
        expect(summary.requests).toHaveLength(1);

        fake().router.visit('/classes');
        await flushPromises();
        expect(paths()).not.toContain('/classes');

        await summary.succeed();
        await flushPromises();
        await flushPromises();
        expect(paths()).toContain('/classes');
    });

    it('o «voltar» do browser com o sumário por guardar pergunta', async () => {
        installPopstateGate();
        const go = vi.spyOn(window.history, 'go').mockImplementation(() => {});
        const wrapper = mountPage();
        fake().forms[0].content = 'Por guardar';

        window.dispatchEvent(new PopStateEvent('popstate'));
        window.dispatchEvent(new PopStateEvent('popstate'));
        await flushPromises();

        expect(go).toHaveBeenNthCalledWith(1, 1);
        expect(wrapper.get('[data-testid="save-state"]').text()).toBe('Por guardar');
        expect(wrapper.find('[data-testid="unsaved-changes-dialog"]').exists()).toBe(true);
        go.mockRestore();
    });

    it('corrigir a assiduidade não pergunta nem descarta o sumário por guardar', async () => {
        const wrapper = mountPage();
        const summary = fake().forms[0];
        summary.content = 'Sumário por guardar';

        fake().router.patch('/lessons/lesson-a/attendance/aluno-1', { status: 'absent' });
        await flushPromises();

        expect(paths()).toEqual(['/lessons/lesson-a/attendance/aluno-1']);
        expect(summary.content).toBe('Sumário por guardar');
        expect(wrapper.find('[data-testid="unsaved-changes-dialog"]').exists()).toBe(false);
    });

    it('duas correções de assiduidade enquanto o sumário grava chegam as duas ao servidor, por ordem', async () => {
        installWriteOrdering(fake().router);
        const wrapper = mountPage();
        const summary = fake().forms[0];
        summary.content = 'Sumário';
        await wrapper.find('form').trigger('submit');
        await flushPromises();

        fake().router.patch('/lessons/lesson-a/attendance/aluno-1', { status: 'absent' });
        fake().router.patch('/lessons/lesson-a/attendance/aluno-2', { status: 'absent' });
        expect(paths()).toEqual([]);

        await summary.succeed();
        expect(paths()).toEqual(['/lessons/lesson-a/attendance/aluno-1']);

        (fake().visits[0].options as { onFinish?: () => void }).onFinish?.();
        expect(paths()).toEqual(['/lessons/lesson-a/attendance/aluno-1', '/lessons/lesson-a/attendance/aluno-2']);
    });

    const lessonProps = (wrapper: VueWrapper) => (wrapper.props() as unknown as { lesson: Record<string, unknown> }).lesson;
    const taught = { status: 'taught', outcome: 'taught', outcome_label: 'Lecionada' };

    it('«Marcar como lecionada» não apaga o sumário por guardar', async () => {
        const wrapper = mountPage();
        const summary = fake().forms[0];
        summary.content = 'Sumário por guardar';

        await wrapper.setProps({ lesson: { ...lessonProps(wrapper), ...taught, summary_version: 5 } } as never);
        await flushPromises();

        expect(summary.content).toBe('Sumário por guardar');
        expect(summary.summary_version).toBe(5);
        expect(summary.isDirty).toBe(true);
    });

    it('em quem só observa a aula, o lembrete pessoal por guardar também pergunta', async () => {
        const wrapper = mountPage();
        await wrapper.setProps({ lesson: { ...lessonProps(wrapper), can_update: false } } as never);
        await flushPromises();
        await wrapper.get('#lesson-reminder-only').setValue('Lembrete por guardar');

        fake().router.visit('/classes');
        await flushPromises();

        expect(paths()).toEqual([]);
        expect(wrapper.find('[data-testid="unsaved-changes-dialog"]').exists()).toBe(true);
    });

    const summaryOf = (content: string) => ({ content, resources: null, homework: null, reviewed_at: null });

    it('se outro aparelho gravou entretanto, «lecionada» não adota a versão nova: o conflito aparece', async () => {
        const wrapper = mountPage();
        const summary = fake().forms[0];
        summary.content = 'Escrito na v4';

        await wrapper.setProps({ lesson: { ...lessonProps(wrapper), ...taught, summary_version: 5, summary: summaryOf('Gravado noutro aparelho') } } as never);
        await flushPromises();

        expect(summary.content).toBe('Escrito na v4');
        expect(summary.summary_version).toBe(4);
    });

    it('sem nada escrito, «lecionada» repõe o que o servidor tem, com a versão nova', async () => {
        const wrapper = mountPage();
        const summary = fake().forms[0];

        await wrapper.setProps({ lesson: { ...lessonProps(wrapper), ...taught, summary_version: 5, summary: summaryOf('Gravado noutro aparelho') } } as never);
        await flushPromises();

        expect(summary.content).toBe('Gravado noutro aparelho');
        expect(summary.summary_version).toBe(5);
    });

    it('um número de lição por guardar não se repõe ao marcar como lecionada', async () => {
        const wrapper = mountPage();
        const number = () => wrapper.get('input[inputmode="numeric"], input[type="number"]');
        await number().setValue('12');

        await wrapper.setProps({ lesson: { ...lessonProps(wrapper), ...taught, summary_version: 5 } } as never);
        await flushPromises();

        expect((number().element as HTMLInputElement).value).toBe('12');
    });

    it('com só o lembrete por guardar, o diálogo fala do lembrete', async () => {
        const wrapper = mountPage();
        await wrapper.setProps({ lesson: { ...lessonProps(wrapper), can_update: false } } as never);
        await flushPromises();
        await wrapper.get('#lesson-reminder-only').setValue('Lembrete');

        fake().router.visit('/classes');
        await flushPromises();

        expect(wrapper.get('[data-testid="unsaved-changes-dialog"]').element.parentElement!.textContent).toContain('No lembrete de');
    });
});
