import { describe, expect, it } from 'vitest';
import { containsDescriptor, withDescriptor, withoutDescriptor } from './descriptors';

describe('descriptors — o texto escolhido entra tal como está na biblioteca', () => {
    it('acrescenta numa linha própria, sem prefixos nem frases à volta', () => {
        expect(withDescriptor('', 'Interpreta enunciados com várias etapas')).toBe('Interpreta enunciados com várias etapas');
        expect(withDescriptor('Faltou à Q3.', 'Rever frações')).toBe('Faltou à Q3.\nRever frações');
        expect(withDescriptor('Faltou à Q3.\n\n', 'Rever frações')).toBe('Faltou à Q3.\nRever frações');
    });

    it('não repete um descritor que já está escrito', () => {
        const text = 'Faltou à Q3.\nRever frações';

        expect(withDescriptor(text, 'Rever frações')).toBe(text);
        expect(containsDescriptor(text, 'Rever frações')).toBe(true);
        expect(containsDescriptor(text, 'Rever')).toBe(false);
    });

    it('tirar só retira a linha que é exatamente o descritor', () => {
        const text = 'Rever frações\nO resto que o professor escreveu, que também fala em Rever frações.\nRever frações';

        expect(withoutDescriptor(text, 'Rever frações')).toBe('O resto que o professor escreveu, que também fala em Rever frações.');
        expect(withoutDescriptor('Rever frações', 'Rever frações')).toBe('');
    });

    it('um descritor vazio não muda nada', () => {
        expect(withDescriptor('Texto', '   ')).toBe('Texto');
        expect(containsDescriptor('Texto', ' ')).toBe(false);
    });

    it('compara sem maiúsculas nem forma Unicode, como o servidor', () => {
        expect(containsDescriptor('rever FRAÇÕES', 'Rever frações')).toBe(true);
        expect(containsDescriptor('Rever fraco\u0303es', 'Rever fracões')).toBe(true);
        expect(withDescriptor('rever frações', 'Rever frações')).toBe('rever frações');
        expect(withoutDescriptor('Faltou.\nREVER FRAÇÕES', 'Rever frações')).toBe('Faltou.');
    });
});
