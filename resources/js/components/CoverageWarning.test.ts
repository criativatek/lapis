import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import CoverageWarning from './CoverageWarning.vue';

// A8 (13.6): sem valor, o ⚠ diz porquê quando o servidor o sabe — «não aplicável» e «por avaliar» não
// partilham as mesmas palavras.
function label(unassessed?: 'pending' | 'not_applicable', hasValue = false): string | undefined {
    const wrapper = mount(CoverageWarning, {
        props: {
            coverage: { absences: [], no_elements: true, excluded_domain_ids: [], ...(unassessed ? { unassessed } : {}) },
            hasValue,
            domains: [],
            scope: 'overall',
        },
    });

    return wrapper.find('button').attributes('aria-label');
}

describe('CoverageWarning', () => {
    it('diz «Não aplicável» quando os elementos não se aplicam ao aluno', () => {
        expect(label('not_applicable')).toBe('Não aplicável — ver detalhe');
    });

    it('diz «Por avaliar» quando há questões por avaliar', () => {
        expect(label('pending')).toBe('Por avaliar — ver detalhe');
    });

    it('sem motivo conhecido, continua «Sem elementos avaliados»', () => {
        expect(label()).toBe('Sem elementos avaliados — ver detalhe');
    });

    it('com valor, continua «Cobertura parcial»', () => {
        expect(label('pending', true)).toBe('Cobertura parcial — ver detalhe');
    });
});
