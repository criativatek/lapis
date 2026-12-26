// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import UnsavedFormsGuard from '@/components/UnsavedFormsGuard.vue';
import {
    resetUnsavedFormsForTests,
    useUnsavedSource,
} from '@/composables/useUnsavedForms';
import type { InertiaFake } from '@/testing/inertiaFake';
import ContextSwitcher from './ContextSwitcher.vue';

/**
 * Mudar de nível com trabalho por guardar PERGUNTA PRIMEIRO, nos dois sentidos: a ida ao
 * superior é um GET e a ida à escola é um POST, e a guarda de sempre tem de apanhar os dois.
 */
const fake = vi.hoisted(() => ({ current: null as InertiaFake | null }));

vi.mock('@inertiajs/vue3', async () => {
    const { createInertiaFake } = await import('@/testing/inertiaFake');
    fake.current = createInertiaFake();

    return fake.current;
});

const Unsaved = defineComponent({
    setup() {
        useUnsavedSource({
            label: 'Classificações',
            isDirty: () => true,
            isSubmitting: () => false,
            discard: () => {},
        });

        return () => null;
    },
});

function page(active: 'school' | 'higher') {
    return mount(
        defineComponent({
            setup: () => () =>
                h('div', [
                    h(Unsaved),
                    h(ContextSwitcher, { active }),
                    h(UnsavedFormsGuard),
                ]),
        }),
        { attachTo: document.body },
    );
}

describe('ContextSwitcher com trabalho por guardar', () => {
    beforeEach(() => {
        resetUnsavedFormsForTests();
        fake.current!.visits.length = 0;
        document.body.innerHTML = '';
    });

    it.each([
        ['higher', 'context-school', 'post'],
        ['school', 'context-higher', 'get'],
    ] as const)(
        'de %s, não sai sem perguntar (%s)',
        async (active, button, method) => {
            const wrapper = page(active);
            await flushPromises();

            await wrapper.find(`[data-test="${button}"]`).trigger('click');
            await flushPromises();

            expect(fake.current!.visits).toHaveLength(0);
            expect(document.body.textContent).toContain('por guardar');

            const leave = [...document.body.querySelectorAll('button')].find(
                (element) => /sem guardar/i.test(element.textContent ?? ''),
            );
            expect(leave).toBeDefined();
            leave!.click();
            await flushPromises();

            expect(fake.current!.visits.map((visit) => visit.method)).toEqual([
                method,
            ]);
            wrapper.unmount();
        },
    );
});
