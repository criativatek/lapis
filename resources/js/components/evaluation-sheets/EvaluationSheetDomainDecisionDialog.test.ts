import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import EvaluationSheetDomainDecisionDialog from './EvaluationSheetDomainDecisionDialog.vue';

/** Ensaio transversal de 31/12/2026: um domínio sem elementos avaliados. */
const decision = {
    label: 'Nível atribuído',
    classifies_by_level: true,
    levels: [
        { id: 1, code: '1', label: 'Fraco' },
        { id: 2, code: '2', label: 'Insuficiente' },
        { id: 3, code: '3', label: 'Suficiente' },
    ],
    min_value: null,
    max_value: null,
};

function mountWith(cell: Record<string, unknown>) {
    return mount(EvaluationSheetDomainDecisionDialog, {
        attachTo: document.body,
        props: {
            student: { name: 'Aluno Fictício', domains: [{ domain_id: 7, ...cell }] } as never,
            domain: { domain_id: 7, name: 'Escrita' } as never,
            decision,
            saving: false,
            error: null,
        },
    });
}

afterEach(() => {
    document.body.innerHTML = '';
});

describe('EvaluationSheetDomainDecisionDialog — rodapé', () => {
    it('sem decisão nem proposta, o rodapé fica vazio em vez de «Está a ler-se — —»', async () => {
        const wrapper = mountWith({ normalized_value: null, scale_level_code: null, scale_level_label: null });
        await flushPromises();

        expect(document.body.textContent).not.toContain('Está a ler-se');
        wrapper.unmount();
    });

    it('com quantitativo mas sem menção (escala sem bandas), não inventa uma causa', async () => {
        const wrapper = mountWith({ normalized_value: '72.0', scale_level_code: null, scale_level_label: null });
        await flushPromises();

        expect(document.body.textContent).toContain('72');
        expect(document.body.textContent).not.toContain('Está a ler-se');
        expect(document.body.textContent).not.toContain('nenhum elemento avaliado');
        wrapper.unmount();
    });

    it('com proposta, continua a dizer o que se está a ler', async () => {
        const wrapper = mountWith({ normalized_value: '55.0', scale_level_code: '3', scale_level_label: 'Suficiente' });
        await flushPromises();

        expect(document.body.textContent).toContain('proposta do Lapispro.');
        expect(document.body.textContent).toContain('Está a ler-se 3');
        wrapper.unmount();
    });
});
