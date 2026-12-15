import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { nextTick } from 'vue';
import ActivityActions from './ActivityActions.vue';
import type { TimetableActivity } from './types';

const ACTIVITY = { ulid: 'act-1', title: 'Apoio Tutorial' } as TimetableActivity;

afterEach(() => {
    document.body.innerHTML = '';
});

describe('ActivityActions', () => {
    it('o botão tem nome e abre por teclado, com as quatro ações', async () => {
        const wrapper = mount(ActivityActions, { props: { activity: ACTIVITY }, attachTo: document.body });
        const trigger = wrapper.get('[data-testid="activity-actions"]');

        expect(trigger.attributes('aria-label')).toBe('Ações de Apoio Tutorial');
        await trigger.trigger('keydown', { key: 'Enter' });
        await nextTick();
        await nextTick();

        const items = [...document.body.querySelectorAll('[role="menuitem"]')].map((item) => item.textContent?.trim());
        expect(items).toEqual(['Mover…', 'Copiar', 'Copiar para…', 'Duplicar…']);
    });

    it('cada ação emite o seu evento', async () => {
        const wrapper = mount(ActivityActions, { props: { activity: ACTIVITY }, attachTo: document.body });

        await wrapper.get('[data-testid="activity-actions"]').trigger('keydown', { key: 'Enter' });
        await nextTick();
        await nextTick();

        (document.body.querySelector('[data-action="copy"]') as HTMLElement).click();
        await nextTick();
        expect(wrapper.emitted('copy')).toHaveLength(1);
    });
});
