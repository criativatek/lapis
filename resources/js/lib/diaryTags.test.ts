import { describe, expect, it } from 'vitest';
import type { DiaryTagOption } from './diaryTags';
import { appendGenerated, composeSessionSummary, normaliseForSearch, suggestedGoalUlids, summaryMergeDecision, visibleTags } from './diaryTags';

function tag(ulid: string, label: string, extra: Partial<DiaryTagOption> = {}): DiaryTagOption {
    return {
        ulid,
        label,
        area: null,
        area_label: null,
        default_sentence: null,
        system: true,
        favourite: false,
        hidden: false,
        archived: false,
        last_used_on: null,
        ...extra,
    };
}

describe('composeSessionSummary — sem IA, determinístico', () => {
    it('joins the label-only tags in one sentence, in the order they were chosen', () => {
        expect(composeSessionSummary([tag('a', 'Reeducação da leitura'), tag('b', 'Exercícios de cálculo')])).toBe(
            'Atividades e estratégias: Reeducação da leitura; Exercícios de cálculo.',
        );
    });

    it('uses each default sentence as written, capitalised and closed, before the label-only ones', () => {
        const summary = composeSessionSummary([
            tag('a', 'Treino de leitura'),
            tag('b', 'Leitura a pares', { default_sentence: '  leu-se a pares em voz alta ' }),
            tag('c', 'Contas', { default_sentence: 'Fizeram-se contas com moedas!' }),
        ]);

        expect(summary).toBe('Leu-se a pares em voz alta. Fizeram-se contas com moedas! Atividades e estratégias: Treino de leitura.');
    });

    it('adds the worked goals on their own line, without repeating one', () => {
        const summary = composeSessionSummary(
            [tag('a', 'Exercícios com dinheiro')],
            [{ description: 'Contar dinheiro até 10 €.' }, { description: 'Ler instruções curtas' }, { description: 'Contar dinheiro até 10 €' }],
        );

        expect(summary).toBe('Atividades e estratégias: Exercícios com dinheiro.\nObjetivos trabalhados: Contar dinheiro até 10 €; Ler instruções curtas.');
    });

    it('is the same text for the same choices, every time, and nothing for nothing', () => {
        const tags = [tag('a', 'Regulação de emoções'), tag('b', 'X', { default_sentence: 'Frase.' })];

        expect(composeSessionSummary(tags)).toBe(composeSessionSummary([...tags]));
        expect(composeSessionSummary([])).toBe('');
    });
});

describe('summaryMergeDecision — nunca apaga o que foi escrito sem perguntar', () => {
    it('inserts into an empty field and replaces only its own untouched text', () => {
        expect(summaryMergeDecision('', null, 'Gerado.')).toBe('insert');
        expect(summaryMergeDecision('   ', null, 'Gerado.')).toBe('insert');
        expect(summaryMergeDecision('Antigo gerado.', 'Antigo gerado.', 'Novo gerado.')).toBe('replace');
        expect(summaryMergeDecision('Gerado.', 'Gerado.', 'Gerado.')).toBe('same');
    });

    it('asks when the teacher typed something, even after a generation', () => {
        expect(summaryMergeDecision('Escrito por mim.', null, 'Gerado.')).toBe('ask');
        expect(summaryMergeDecision('Gerado. E mais isto.', 'Gerado.', 'Outro.')).toBe('ask');
        expect(appendGenerated('Escrito por mim.  ', 'Gerado.')).toBe('Escrito por mim.\nGerado.');
    });
});

describe('visibleTags and suggestedGoalUlids', () => {
    const library = Array.from({ length: 12 }, (_, index) => tag(`t${index}`, `Etiqueta ${index}`));

    it('shows the first ones and the chosen ones; a search finds any, without accents', () => {
        expect(visibleTags(library, [], '').map((option) => option.ulid)).toHaveLength(8);
        expect(visibleTags(library, ['t11'], '').map((option) => option.ulid)).toContain('t11');
        expect(visibleTags([tag('r', 'Reeducação da Leitura')], [], 'reeducacao').map((option) => option.ulid)).toEqual(['r']);
        expect(normaliseForSearch('  ÁÉÍ ')).toBe('aei');
    });

    it('suggests the goals of the areas of the chosen tags — a suggestion, never a choice', () => {
        const goals = [
            { ulid: 'g1', description: 'Ler', area: 'reading', area_label: 'Leitura', observed: false },
            { ulid: 'g2', description: 'Contar', area: 'mathematics', area_label: 'Matemática', observed: false },
            { ulid: 'g3', description: 'Sem área', area: null, area_label: null, observed: false },
        ];

        expect(suggestedGoalUlids(goals, [{ area: 'reading' }, { area: null }])).toEqual(['g1']);
        expect(suggestedGoalUlids(goals, [])).toEqual([]);
    });
});
