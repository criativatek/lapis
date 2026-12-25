import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import EvaluationSheetDecisionDialog from './EvaluationSheetDecisionDialog.vue';

vi.mock('@/components/ui/dialog', () => {
    const passthrough = defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) });

    return {
        Dialog: defineComponent({
            props: { open: { type: Boolean, default: false } },
            setup: (props, { slots }) => () => (props.open ? h('div', { 'data-dialog': '' }, slots.default?.()) : null),
        }),
        DialogContent: passthrough,
        DialogDescription: passthrough,
        DialogFooter: passthrough,
        DialogHeader: passthrough,
        DialogTitle: passthrough,
    };
});

/**
 * «Proposta desatualizada» bloqueia a decisão no servidor: o aviso não pode
 * depender só da cor da caixa (azul-céu desde a #469). Tem o mesmo ícone de
 * alerta do selo «Desatualizada» das Classificações e dos Resultados.
 */
function student(stale: boolean) {
    return {
        enrollment_id: 1,
        name: 'Aluno Fictício',
        overall: { normalized_value: '40.000000' },
        domains: [],
        self_assessment: null,
        can_use_proposal: false,
        classification: {
            proposal_is_stale: stale,
            current_scale_level_id: 2,
            current_normalized_value: '40.000000',
            final_scale_level_id: null,
            final_value: null,
            final_value_scale: null,
        },
    } as never;
}

const decision = {
    label: 'Nível atribuído',
    classifies_by_level: true,
    levels: [{ id: 2, code: '2', label: 'Insuficiente' }],
    min_value: null,
    max_value: null,
};

describe('EvaluationSheetDecisionDialog — proposta desatualizada', () => {
    it('o aviso tem ícone de alerta, escondido dos leitores de ecrã, e diz o estado por extenso', () => {
        const wrapper = mount(EvaluationSheetDecisionDialog, {
            props: { student: student(true), decision, domains: [], saving: false, error: null },
        });

        const notice = wrapper.get('[data-testid="stale-proposal-notice"]');
        expect(notice.text()).toContain('Proposta desatualizada.');
        expect(notice.find('svg').classes()).toContain('lucide-circle-alert');
        expect(notice.find('svg').attributes('aria-hidden')).toBe('true');
    });

    it('sem proposta desatualizada não há aviso', () => {
        const wrapper = mount(EvaluationSheetDecisionDialog, {
            props: { student: student(false), decision, domains: [], saving: false, error: null },
        });

        expect(wrapper.find('[data-testid="stale-proposal-notice"]').exists()).toBe(false);
    });
});
