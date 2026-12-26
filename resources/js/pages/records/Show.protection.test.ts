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

function mountPage(): VueWrapper {
    const props = {
        schoolClass: { ulid: 'class-1', label: '7.º A', subject: 'Português' },
        enrollments: [{ id: 1, name: 'Maria Silva' }],
        activeEnrollmentIds: [1],
        domains: [],
        kinds: [{ value: 'note', label: 'Nota', group: 'other', group_label: 'Outros' }],
        severities: [],
        records: [],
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
});
