import { describe, expect, it } from 'vitest';
import { auditEventLabel } from './auditEventLabels';

describe('auditEventLabel', () => {
    it('nomeia cada evento dos registos auditado pelo EvidenceController', () => {
        expect(auditEventLabel('record.created')).toBe('Registo criado');
        expect(auditEventLabel('record.updated')).toBe('Registo atualizado');
        expect(auditEventLabel('record.deleted')).toBe('Registo eliminado');
        expect(auditEventLabel('record.undone')).toBe('Registo desfeito');
        expect(auditEventLabel('record.homework_batch_updated')).toBe('Trabalho de casa guardado');
        expect(auditEventLabel('record.homework_batch_deleted')).toBe('Trabalho de casa eliminado');
    });

    it('nomeia a adesão a uma área experimental', () => {
        expect(auditEventLabel('experimental_area.activated')).toBe('Área experimental ativada');
        expect(auditEventLabel('experimental_area.granted')).toBe('Área experimental concedida pela plataforma');
        expect(auditEventLabel('experimental_area.requested')).toBe('Acesso experimental pedido');
        expect(auditEventLabel('experimental_area.conditions_accepted')).toBe('Condições da área experimental aceites');
        expect(auditEventLabel('experimental_area.request_approved')).toBe('Pedido de acesso experimental aprovado');
    });

    it('nomeia o pedido da análise da evolução com IA', () => {
        expect(auditEventLabel('student-progress.ai_results_requested')).toBe('Análise da evolução pedida à IA');
    });

    it('mostra «Ação registada», nunca a chave técnica, para um evento por nomear', () => {
        expect(auditEventLabel('something.unknown')).toBe('Ação registada');
    });
});
