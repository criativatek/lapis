import { describe, expect, it } from 'vitest';
import type { PhraseLibraryState } from './phrases';
import { closingFor, phrasePool, pickPhrase, PHRASES } from './phrases';

const NOW = Date.UTC(2026, 11, 23, 9, 0, 0);
const emptyLibrary = (): PhraseLibraryState => ({
    fav: [],
    proprias: [],
    ocultas: [],
    recentes: [],
});
const session = { fraseModo: 'sessao' as const, fraseFixa: null };

describe('classroom phrases', () => {
    it('L007 only appears with a 10-minute duration', () => {
        const ten = phrasePool(
            { category: 'leitura', durationMinutes: 10 },
            emptyLibrary(),
        );
        const fifteen = phrasePool(
            { category: 'leitura', durationMinutes: 15 },
            emptyLibrary(),
        );

        expect(
            PHRASES.find((phrase) => phrase.id === 'L007')?.durationMinutes,
        ).toBe(10);
        expect(ten.some((phrase) => phrase.id === 'L007')).toBe(true);
        expect(fifteen.some((phrase) => phrase.id === 'L007')).toBe(false);
    });

    it('does not repeat recent phrases', () => {
        let library = emptyLibrary();
        const seen: string[] = [];

        for (let index = 0; index < 20; index++) {
            const pick = pickPhrase(
                { category: 'leitura', durationMinutes: 15 },
                session,
                library,
                NOW,
                () => 0,
            );

            seen.push(pick.phrase!.id);
            library = { ...library, recentes: pick.recentes };
        }

        expect(new Set(seen).size).toBe(seen.length);
    });

    it('excludes hidden phrases', () => {
        const pool = phrasePool({ category: 'debate' }, emptyLibrary());
        const hidden = pool.slice(0, -1).map((phrase) => phrase.id);
        const library = { ...emptyLibrary(), ocultas: hidden };

        for (let index = 0; index < 5; index++) {
            const pick = pickPhrase(
                { category: 'debate' },
                session,
                library,
                NOW,
                () => index / 5,
            );

            expect(pick.phrase?.id).toBe(pool.at(-1)!.id);
        }
    });

    it('includes the teacher’s own phrases', () => {
        const library: PhraseLibraryState = {
            ...emptyLibrary(),
            ocultas: phrasePool({ category: 'avaliacao' }, emptyLibrary()).map(
                (phrase) => phrase.id,
            ),
            proprias: [
                {
                    id: 'P1',
                    category: 'avaliacao',
                    text: 'Boa sorte a todos!',
                    origin: 'professor',
                },
            ],
        };
        const pick = pickPhrase(
            { category: 'avaliacao' },
            session,
            library,
            NOW,
            () => 0.5,
        );

        expect(pick.phrase?.text).toBe('Boa sorte a todos!');
    });

    it('returns no phrase for «nenhuma»', () => {
        expect(
            pickPhrase({ category: 'nenhuma' }, session, emptyLibrary(), NOW)
                .phrase,
        ).toBeNull();
        expect(
            pickPhrase(
                { category: 'leitura' },
                { fraseModo: 'nenhuma', fraseFixa: null },
                emptyLibrary(),
                NOW,
            ).phrase,
        ).toBeNull();
    });

    it('builds the reading closing according to the preference', () => {
        const base = {
            fraseModo: 'sessao' as const,
            fraseFixa: null,
            agradecimentoProprio: '',
            fraseFimFixa: 'E001',
        };

        expect(
            closingFor(
                { category: 'leitura' },
                { ...base, genero: 'a' },
                emptyLibrary(),
                NOW,
            ),
        ).toMatchObject({
            title: 'Obrigada por este momento de leitura.',
            phrase: 'Fechar um livro não significa terminar a viagem.',
        });
        expect(
            closingFor(
                { category: 'leitura' },
                { ...base, genero: 'neutro' },
                emptyLibrary(),
                NOW,
            ).title,
        ).toBe('Que bom partilharmos este momento de leitura!');
        expect(
            closingFor(
                { category: 'leitura' },
                { ...base, genero: 'nenhuma' },
                emptyLibrary(),
                NOW,
            ).title,
        ).toBe('');
        expect(
            closingFor(
                { category: 'nenhuma' },
                { ...base, genero: 'o' },
                emptyLibrary(),
                NOW,
            ),
        ).toMatchObject({ title: 'Tempo terminado.', phrase: '' });
    });
});
