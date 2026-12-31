import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    composeMessage,
    copyPlainText,
    copyRichText,
    MESSAGE_SUBJECT,
    messageBody,
    messageHtml,
    replaceSignature,
    SIGNATURE_PLACEHOLDER,
} from './presentToSchool';

/*
 * O componente tem o seu próprio ficheiro (PresentToSchool.component.test.ts):
 * num disco que não distingue maiúsculas, «PresentToSchool.test.ts» e
 * «presentToSchool.test.ts» seriam o mesmo ficheiro.
 */

const SITE = 'https://lapispro.com';

describe('a minuta', () => {
    it('keeps the approved subject', () => {
        expect(MESSAGE_SUBJECT).toBe(
            'Utilização do Lapispro como ferramenta de apoio à atividade docente',
        );
    });

    it('has the approved paragraphs, in order, and the four links', () => {
        const paragraphs = messageBody(SITE).split('\n\n');

        expect(paragraphs[0]).toBe('Exmo.(a) Senhor(a) Diretor(a),');
        expect(paragraphs[1]).toMatch(
            /^No âmbito da minha atividade docente, pretendo utilizar o Lapispro/,
        );
        expect(paragraphs[2]).toMatch(
            /^Com esta ferramenta, procuro melhorar a qualidade da minha prática pedagógica/,
        );
        expect(paragraphs[3]).toContain(
            'Regulamento Geral sobre a Proteção de Dados (RGPD)',
        );
        expect(paragraphs[3]).toContain(
            'cifragem, pseudonimização, controlo de acessos e autenticação de dois fatores',
        );
        expect(paragraphs[3]).toContain(
            'não implica qualquer encargo financeiro para a escola ou agrupamento',
        );
        expect(paragraphs[4]).toContain('artigo 29.º do RGPD');
        expect(paragraphs[4]).toContain('solicito a anuência da Direção');
        expect(paragraphs[5].split('\n')).toEqual([
            'Para melhor conhecimento da plataforma, disponibilizo as seguintes ligações:',
            'Apresentação do Lapispro — https://lapispro.com',
            'Segurança e proteção de dados — https://lapispro.com/seguranca',
            'Política de Privacidade — https://lapispro.com/privacidade',
            'Acordo de Tratamento de Dados — https://lapispro.com/tratamento-de-dados',
        ]);
        expect(paragraphs.at(-1)).toBe('Com os melhores cumprimentos,');
    });

    it('roots the links at the site it is given, without a double slash', () => {
        expect(messageBody('http://lapis.test/')).toContain(
            'Segurança e proteção de dados — http://lapis.test/seguranca',
        );
    });

    it('promises nothing it should not: no certification, guarantee or price', () => {
        const body = messageBody(SITE).toLowerCase();

        for (const word of [
            'certific',
            'garant',
            'homolog',
            '€',
            'conformidade total',
        ]) {
            expect(body).not.toContain(word);
        }
    });
});

describe('composeMessage', () => {
    it('signs with the placeholder when the name is empty', () => {
        expect(composeMessage('Corpo,', '  ')).toBe(
            `Corpo,\n${SIGNATURE_PLACEHOLDER}`,
        );
    });

    it('signs with the name the teacher wrote, trimmed', () => {
        expect(
            composeMessage(
                'Com os melhores cumprimentos,\n\n',
                ' Ana Exemplo ',
            ),
        ).toBe('Com os melhores cumprimentos,\nAna Exemplo');
    });
});

describe('replaceSignature', () => {
    const text = composeMessage('Com os melhores cumprimentos,', '');

    it('swaps the placeholder line for the name and back', () => {
        const named = replaceSignature(text, '', 'Ana');

        expect(named).toBe('Com os melhores cumprimentos,\nAna');
        expect(replaceSignature(named, 'Ana', '')).toBe(text);
    });

    it('only replaces a whole line, the last one that matches', () => {
        const withPostscript =
            'A Ana disse\nCom os melhores cumprimentos,\nA\n\nP.S. Anexo.';

        expect(replaceSignature(withPostscript, 'A', 'Ana')).toBe(
            'A Ana disse\nCom os melhores cumprimentos,\nAna\n\nP.S. Anexo.',
        );
    });

    it('leaves the text alone when the teacher rewrote the signature', () => {
        expect(
            replaceSignature('Cumprimentos,\nProf. A. Exemplo', '', 'Ana'),
        ).toBe('Cumprimentos,\nProf. A. Exemplo');
    });
});

describe('messageHtml', () => {
    it('keeps paragraphs, line breaks, accents and links', () => {
        const html = messageHtml(composeMessage(messageBody(SITE), 'Ana'));

        expect(html.match(/<p /g)).toHaveLength(7);
        expect(html).toContain(
            '<a href="https://lapispro.com/seguranca">https://lapispro.com/seguranca</a>',
        );
        expect(html).toContain(
            '<a href="https://lapispro.com">https://lapispro.com</a><br>',
        );
        expect(html).toContain('Com os melhores cumprimentos,<br>Ana</p>');
        expect(html).toContain('pseudonimização');
    });

    it('escapes whatever the teacher typed before adding any markup', () => {
        const html = messageHtml('<script>alert(1)</script> & "x"');

        expect(html).not.toContain('<script>');
        expect(html).toContain(
            '&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;x&quot;',
        );
    });

    it('links an address in angle brackets or quotes without dragging the entity along', () => {
        expect(messageHtml('Ver <https://lapispro.com/seguranca>')).toBe(
            '<p style="margin:0 0 1em 0">Ver &lt;<a href="https://lapispro.com/seguranca">https://lapispro.com/seguranca</a>&gt;</p>',
        );
        expect(messageHtml('“https://lapispro.com”')).toContain(
            '“<a href="https://lapispro.com">https://lapispro.com</a>”',
        );
        expect(messageHtml('"https://lapispro.com"')).toContain(
            '&quot;<a href="https://lapispro.com">https://lapispro.com</a>&quot;',
        );
    });

    it('does not swallow the punctuation that follows a link', () => {
        expect(messageHtml('Ver https://lapispro.com/seguranca.')).toContain(
            '<a href="https://lapispro.com/seguranca">https://lapispro.com/seguranca</a>.',
        );
    });
});

describe('copyRichText and copyPlainText', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('puts plain text and HTML on the clipboard when the browser allows it', async () => {
        const write = vi.fn().mockResolvedValue(undefined);
        const items: Record<string, Blob>[] = [];

        vi.stubGlobal(
            'ClipboardItem',
            class {
                constructor(data: Record<string, Blob>) {
                    items.push(data);
                }
            },
        );
        vi.stubGlobal('navigator', {
            clipboard: { write, writeText: vi.fn() },
        });

        const text = composeMessage(messageBody(SITE), 'Ana');

        await expect(copyRichText(text)).resolves.toBe(true);
        expect(write).toHaveBeenCalledOnce();
        expect(Object.keys(items[0])).toEqual(['text/plain', 'text/html']);
        expect(await items[0]['text/plain'].text()).toBe(text);
        expect(await items[0]['text/html'].text()).toContain('<p ');
    });

    it('falls back to plain text when HTML is refused', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);

        vi.stubGlobal('ClipboardItem', class {});
        vi.stubGlobal('navigator', {
            clipboard: {
                write: vi.fn().mockRejectedValue(new Error('no')),
                writeText,
            },
        });

        await expect(copyRichText('Olá')).resolves.toBe(true);
        expect(writeText).toHaveBeenCalledWith('Olá');
    });

    it('falls back to the old copy command without a clipboard API (no HTTPS)', async () => {
        vi.stubGlobal('navigator', {});
        const execCommand = vi.fn().mockReturnValue(true);
        Object.defineProperty(document, 'execCommand', {
            value: execCommand,
            configurable: true,
        });

        await expect(copyRichText('Olá')).resolves.toBe(true);
        expect(execCommand).toHaveBeenCalledWith('copy');
        // A caixa temporária não fica na página.
        expect(document.querySelectorAll('textarea')).toHaveLength(0);
    });

    it('copies the subject as plain text only', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        const write = vi.fn();
        vi.stubGlobal('ClipboardItem', class {});
        vi.stubGlobal('navigator', { clipboard: { write, writeText } });

        await expect(copyPlainText(MESSAGE_SUBJECT)).resolves.toBe(true);
        expect(writeText).toHaveBeenCalledWith(MESSAGE_SUBJECT);
        expect(write).not.toHaveBeenCalled();
    });

    it('never calls the network', async () => {
        const fetchSpy = vi.fn();
        vi.stubGlobal('fetch', fetchSpy);
        vi.stubGlobal('navigator', {
            clipboard: { writeText: vi.fn().mockResolvedValue(undefined) },
        });

        await copyRichText('Olá');

        expect(fetchSpy).not.toHaveBeenCalled();
    });
});
