import { describe, expect, it } from 'vitest';
import { ACTIONS, DEADLINE_TONES, PHASES, composeRequestText, shortDate } from './collaborationRequests';

describe('collaborationRequests', () => {
    it('keeps the four things apart: a pending request, a commitment, a completed intervention and a closed request', () => {
        expect(Object.keys(PHASES)).toEqual(['request', 'commitment', 'completed', 'closed']);
        expect(PHASES.request.label).toBe('Pedido pendente');
        expect(PHASES.commitment.label).toBe('Compromisso assumido');
        expect(PHASES.completed.label).toBe('Intervenção concretizada');
    });

    it('asks for a text where the server requires one', () => {
        const required = Object.entries(ACTIONS)
            .filter(([, action]) => action.note === 'required')
            .map(([key]) => key)
            .sort();

        expect(required).toEqual(['answer', 'cancel_commitment', 'follow_up', 'propose_alternative', 'unavailable']);
    });

    it('asks for a date, and no free text, to change the due date', () => {
        expect(ACTIONS.change_due.note).toBe('date');
        expect(Object.keys(DEADLINE_TONES)).toEqual(['overdue', 'today', 'soon']);
    });

    it('composes the prepared text deterministically, only from what was written, in the order of the form', () => {
        const text = composeRequestText({
            kind_label: 'Observação',
            recipient_label: 'A professora de Educação Especial da escola',
            student: { identification: 'R. F.', href: null },
            context_label: '6.º D · Português',
            purpose: '  Observar a leitura em aula.  ',
            observations: 'Hesita nas palavras longas.',
            strategies_tried: null,
            due_on: '2026-11-02',
        });

        expect(text).toBe(
            [
                'Pedido de colaboração — Observação',
                'Para: A professora de Educação Especial da escola',
                'Aluno: R. F.',
                'Contexto: 6.º D · Português',
                'Prazo pretendido: 02/11/2026',
                '',
                'Finalidade',
                'Observar a leitura em aula.',
                '',
                'Observações relevantes',
                'Hesita nas palavras longas.',
            ].join('\n'),
        );
        expect(text).not.toContain('Estratégias já tentadas');
    });

    it('formats a date as dd/mm/aaaa', () => {
        expect(shortDate('2026-12-24')).toBe('24/12/2026');
        expect(shortDate('2026-12-24T10:00:00+00:00')).toBe('24/12/2026');
    });
});
