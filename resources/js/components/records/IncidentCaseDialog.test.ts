import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { IncidentDetail } from '@/lib/recordFollowup';
import IncidentCaseDialog from './IncidentCaseDialog.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

vi.mock('@/components/ui/dialog', () => {
    const passThrough = defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) });

    return { Dialog: passThrough, DialogScrollContent: passThrough, DialogHeader: passThrough, DialogTitle: passThrough, DialogDescription: passThrough };
});

const wrappers: VueWrapper[] = [];

function detail(overrides: Partial<IncidentDetail> = {}): IncidentDetail {
    return {
        kind: 'incidents',
        class: { ulid: 'C1', label: '7.º A', subject: 'Matemática' },
        student: { ulid: 'E1', number: 1, name: 'Ana Costa' },
        category_label: 'Ocorrência disciplinar',
        window: { is_period: true, label: '1.º Período (14/09/2026 a 16/12/2026)', period_ulid: 'P1' },
        incidents: [
            { ulid: 'R1', date: '2026-10-01', description: '' },
            { ulid: 'R2', date: '2026-10-05', description: 'Interrompeu a aula' },
        ],
        count: 2,
        ...overrides,
    };
}

function mountDialog(overrides: Partial<IncidentDetail> = {}) {
    const wrapper = mount(IncidentCaseDialog, { props: { detail: detail(overrides), currentUrl: '/records?tab=panorama&class=C1' } });
    wrappers.push(wrapper);

    return wrapper;
}

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

describe('IncidentCaseDialog — as ocorrências disciplinares de um aluno', () => {
    it('lists each incident with its date and description, and opens the record with the way back', () => {
        const wrapper = mountDialog();

        expect(wrapper.find('[data-test="incident-figures"]').text()).toBe('2 ocorrências');
        expect(wrapper.text()).toContain('01/10/2026');
        expect(wrapper.text()).toContain('Interrompeu a aula');

        const href = wrapper.findAll('a')[1].attributes('href') ?? '';
        expect(href).toContain('/classes/C1/records?registo=R2');
        expect(decodeURIComponent(href)).toContain('voltar=/records?tab=panorama&class=C1');
    });

    it('is a consultation: nothing to confirm, no message, no severity', () => {
        const text = mountDialog().text();

        expect(text).not.toContain('Marcar como registado');
        expect(text).toContain('não distingue a gravidade');
        expect(mountDialog().find('button').exists()).toBe(false);
    });

    it('says plainly when the incidents no longer exist', () => {
        const wrapper = mountDialog({ incidents: [], count: 0 });

        expect(wrapper.text()).toContain('Já não há ocorrências disciplinares registadas');
    });
});
