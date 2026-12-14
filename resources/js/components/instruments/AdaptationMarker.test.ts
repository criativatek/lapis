import { mount } from '@vue/test-utils';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import { adaptationsIndicator, markersKey, readMarkersHidden, writeMarkersHidden } from '@/lib/assessmentAdaptations';
import AdaptationMarker from './AdaptationMarker.vue';

describe('AdaptationMarker', () => {
    beforeAll(() => {
        vi.stubGlobal('ResizeObserver', class {
            observe() {}
            unobserve() {}
            disconnect() {}
        });
    });

    beforeEach(() => window.localStorage.clear());
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('has an accessible name, shows the adaptations when opened and never prints', async () => {
        const wrapper = mount(AdaptationMarker, {
            attachTo: document.body,
            props: { studentName: 'Bruno', adaptations: [{ label: 'Tempo suplementar', reference: 'al. e)', how: ['Metade das perguntas.'] }] },
        });
        const trigger = wrapper.get('[data-testid="adaptation-marker"]');

        expect(trigger.attributes('aria-label')).toBe('Adaptações à avaliação de Bruno');
        expect(trigger.element.tagName).toBe('BUTTON');
        expect(trigger.classes()).toContain('print:hidden');
        expect(document.body.textContent).not.toContain('Metade');

        await trigger.trigger('click');
        await nextTick();
        expect(document.body.textContent).toContain('Tempo suplementar');
        expect(document.body.textContent).toContain('Como se avalia: Metade das perguntas.');
        wrapper.unmount();
    });

    it('keeps the choice of hiding it in this browser, per person', () => {
        expect(readMarkersHidden(markersKey(1))).toBe(false);
        writeMarkersHidden(markersKey(1), true);
        expect(readMarkersHidden(markersKey(1))).toBe(true);
        expect(readMarkersHidden(markersKey(2))).toBe(false);
        writeMarkersHidden(markersKey(1), false);
        expect(readMarkersHidden(markersKey(1))).toBe(false);
    });

    it('words the indicator of the dashboard', () => {
        expect(adaptationsIndicator({ students: 1, class_wide: true })).toBe('1 aluno com adaptações');
        expect(adaptationsIndicator({ students: 3, class_wide: false })).toBe('3 alunos com adaptações');
        expect(adaptationsIndicator({ students: 0, class_wide: true })).toBe('Adaptações para toda a turma');
    });
});
