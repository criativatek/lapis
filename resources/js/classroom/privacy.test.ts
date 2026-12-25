import { afterEach, describe, expect, it } from 'vitest';
import {
    configNeedsProjectionCheck,
    confirmConfigForProjection,
    confirmForProjection,
    needsProjectionCheck,
    privacyHintMessage,
    privacyHints,
    resetProjectionConfirmations,
} from './privacy';

afterEach(() => resetProjectionConfirmations());

describe('privacyHints — o que o professor pode ter escrito sem reparar', () => {
    it.each([
        ['Enviar o trabalho para joana.silva@escola.pt', 'email'],
        ['Ligar para 912 345 678 antes de sexta', 'phone'],
        ['Contacto: +351 213456789', 'phone'],
        ['NIF 123456789 na ficha', 'long-number'],
        ['Processo 20261234567', 'long-number'],
        ['O aluno n.º 12 apresenta o trabalho', 'student-number'],
        ['A aluna Beatriz lê o primeiro parágrafo', 'student-name'],
        ['Avisar a colega Marta do teste', 'student-name'],
        ['Tem PEI e faz terapia da fala', 'health'],
        ['Lembrar a medicação às 11h', 'health'],
        ['Entregar a participação disciplinar', 'discipline'],
        ['O Rui teve negativa no teste', 'grade'],
        ['Marcar falta de material ao Tiago', 'attendance'],
        ['O Duarte faltou ontem', 'attendance'],
        ['Falar com o encarregado de educação', 'family'],
        ['Morada: Rua das Flores, 2400-123 Leiria', 'family'],
        ['Aluno João apresenta o trabalho', 'student-name'],
        ['Estudante Ana: ler o capítulo', 'student-name'],
        ['Dislexia: dar mais tempo', 'health'],
        ['Saúde — ver a ficha', 'health'],
        ['Ligar para 91 234 56 78', 'phone'],
        ['NIF 123 456 789', 'long-number'],
        ['O João tirou 12 no teste', 'grade'],
        ['Ficou com 9,5 valores', 'grade'],
    ])('«%s» → %s', (text, kind) => {
        expect(privacyHints(text)).toContain(kind);
    });

    it.each([
        'Lição n.º 12. Texto narrativo: o narrador e as personagens.',
        'Classificação de orações coordenadas e subordinadas.',
        'Frases afirmativas e frases negativas.',
        'Leitura de «Os Lusíadas», de Luís de Camões, canto I.',
        'Nota: trazer o caderno diário e o manual.',
        'Exercícios 4 a 6 da página 123.',
        'Faltam 5 minutos para o fim da leitura.',
        'Trabalho de pares: cada aluno lê ao colega o seu texto.',
        'Ficha formativa sobre o Modo Conjuntivo (20 minutos).',
        'Ano letivo 2026/2027 — 1.º período.',
        'Os pontos de suspensão e a exclamação.',
        'Leitura da nota 3 do poema.',
        'Ficha de avaliação: a pergunta 4 vale 20 valores.',
        'Reportagem da RTP sobre a leitura.',
        'Ciências: alergias e medicamentos no dia a dia.',
        'Manual ISBN 9789720123456, página 40.',
        'Leitura ao colega\nFazer a ficha 4.',
        'Cada aluno\nLeitura em voz alta.',
        '',
    ])('não incomoda num sumário normal de Português: «%s»', (text) => {
        expect(privacyHints(text)).toEqual([]);
    });

    it('não confunde o telefone com um número longo', () => {
        expect(privacyHints('912345678')).toEqual(['phone']);
    });
});

describe('privacyHintMessage — diz a categoria, nunca o trecho', () => {
    it('lista as categorias em pt-PT, sem repetir o texto', () => {
        const text = 'A aluna Beatriz: 912 345 678';
        const message = privacyHintMessage(privacyHints(text));

        expect(message).toBe(
            'Parece conter um número de telefone e o que parece o nome de um aluno. Confirmar que pode ser visto pela turma.',
        );
        expect(message).not.toContain('Beatriz');
        expect(message).not.toContain('912');
    });

    it('fica vazio quando não há nada', () => {
        expect(privacyHintMessage([])).toBe('');
    });
});

describe('configNeedsProjectionCheck — confirmar o sumário confirma também as partes', () => {
    it('o TPC já confirmado com o sumário não volta a perguntar sozinho', () => {
        const summary = {
            kind: 'text' as const,
            name: 'Aula',
            text: 'Leitura orientada.',
            sub: { heading: 'TPC', text: 'Ligar ao encarregado de educação.' },
        };
        const homework = {
            kind: 'text' as const,
            name: 'Aula',
            text: 'Ligar ao encarregado de educação.',
        };

        expect(configNeedsProjectionCheck(summary)).toBe(true);
        confirmConfigForProjection(summary);
        expect(configNeedsProjectionCheck(summary)).toBe(false);
        expect(configNeedsProjectionCheck(homework)).toBe(false);
    });
});

describe('needsProjectionCheck — pergunta uma vez, e só quando há motivo', () => {
    it('um texto sem avisos projeta-se sem pergunta', () => {
        expect(needsProjectionCheck('Leitura orientada.')).toBe(false);
        expect(needsProjectionCheck(null)).toBe(false);
    });

    it('um texto com avisos pergunta até ser confirmado, e depois já não', () => {
        const text = 'Ligar ao encarregado de educação';

        expect(needsProjectionCheck(text)).toBe(true);
        confirmForProjection(text);
        expect(needsProjectionCheck(text)).toBe(false);
        expect(needsProjectionCheck(`${text} hoje`)).toBe(true);
    });
});

describe('configNeedsProjectionCheck — um padrão que só existe no conjunto', () => {
    it('o número de aluno partido entre o sumário e o TPC também pergunta', () => {
        const cfg = {
            kind: 'text' as const,
            name: 'Aula',
            text: 'Apresenta o aluno n.º',
            sub: { heading: 'TPC', text: '12 a ficha da página 30.' },
        };

        expect(privacyHints(cfg.text)).toEqual([]);
        expect(privacyHints(cfg.sub.text)).toEqual([]);
        expect(configNeedsProjectionCheck(cfg)).toBe(true);
        confirmConfigForProjection(cfg);
        expect(configNeedsProjectionCheck(cfg)).toBe(false);
    });
});
