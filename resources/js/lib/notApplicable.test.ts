import { describe, expect, it } from 'vitest';
import { notApplicableDetail, notApplicableLabel, notApplicableTitle } from './notApplicable';

// O par de App\Domain\Assessment\NotApplicableReason: as mesmas palavras dos dois lados (13.6).
describe('notApplicable', () => {
    it('diz «Não aplicável» com o motivo', () => {
        expect(notApplicableLabel('late_entry')).toBe('Não aplicável — entrou depois');
        expect(notApplicableLabel('left')).toBe('Não aplicável — já tinha saído');
        expect(notApplicableLabel('not_attending')).toBe('Não aplicável — não frequentava a disciplina');
        expect(notApplicableLabel('teacher')).toBe('Não aplicável — marcado pelo professor');
    });

    it('sem motivo conhecido, só «Não aplicável» — nunca um motivo inventado', () => {
        expect(notApplicableLabel(null)).toBe('Não aplicável');
        expect(notApplicableLabel(undefined)).toBe('Não aplicável');
        expect(notApplicableLabel('outro')).toBe('Não aplicável');
        expect(notApplicableDetail('outro')).toBeNull();
    });

    it('o title diz que o elemento não conta', () => {
        expect(notApplicableTitle('left')).toBe('Não aplicável — já tinha saído: este elemento não conta para este aluno.');
    });
});
