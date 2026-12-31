import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { MESSAGE_SUBJECT, SIGNATURE_PLACEHOLDER } from './presentToSchool';
import PresentToSchool from './PresentToSchool.vue';

const PDF = '/documentos/apresentacao-institucional-lapispro.pdf?v=2026-12-31';

function render(props: Record<string, unknown> = {}) {
    return mount(PresentToSchool, {
        props: {
            siteUrl: 'https://lapispro.com',
            pdfUrl: PDF,
            pdfSize: '39 KB',
            ...props,
        },
        attachTo: document.body,
    });
}

let writeText: ReturnType<typeof vi.fn>;

beforeEach(() => {
    writeText = vi.fn().mockResolvedValue(undefined);
    // Só texto simples, para o teste ler o que foi copiado.
    vi.stubGlobal('navigator', { clipboard: { writeText } });
});

afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    document.body.innerHTML = '';
});

describe('PresentToSchool', () => {
    it('offers the two options with the same weight', () => {
        const wrapper = render();
        const headings = wrapper.findAll('h2').map((heading) => heading.text());

        expect(headings).toEqual([
            'Sugestão de mensagem para a Direção',
            'Apresentação institucional',
        ]);
        expect(
            wrapper.get('[data-testid="present-to-school-view"]').text(),
        ).toContain('Ver mensagem');
        expect(
            wrapper.get('[data-testid="present-to-school-copy"]').text(),
        ).toContain('Copiar mensagem');
        expect(
            wrapper.get('[data-testid="present-to-school-preview"]').text(),
        ).toContain('Pré-visualizar');
        expect(
            wrapper.get('[data-testid="present-to-school-download"]').text(),
        ).toContain('Descarregar PDF');
        wrapper.unmount();
    });

    it('opens the PDF in a new tab to preview and downloads the same file', () => {
        const wrapper = render();
        const preview = wrapper.get(
            '[data-testid="present-to-school-preview"]',
        );
        const download = wrapper.get(
            '[data-testid="present-to-school-download"]',
        );

        expect(preview.attributes('href')).toBe(PDF);
        expect(preview.attributes('target')).toBe('_blank');
        expect(preview.attributes('rel')).toContain('noopener');
        expect(preview.text()).toContain('(abre num novo separador)');
        expect(download.attributes('href')).toBe(PDF);
        expect(download.attributes('download')).toBeDefined();
        expect(wrapper.text()).toContain('PDF · 1 página · 39 KB');
        wrapper.unmount();
    });

    it('shows the optional-use note and the legal links', () => {
        const wrapper = render();

        expect(
            wrapper.get('[data-testid="present-to-school-note"]').text(),
        ).toBe(
            'A utilização destes recursos é facultativa. Qualquer comunicação com a Direção é realizada diretamente pelo professor, sem intervenção do LÁPISPRO.',
        );
        const links = wrapper.findAll('nav a');
        expect(links.map((link) => link.attributes('href'))).toEqual([
            '/seguranca',
            '/privacidade',
            '/tratamento-de-dados',
        ]);

        // Num novo separador, para não se perder o texto adaptado.
        for (const link of links) {
            expect(link.attributes('target')).toBe('_blank');
            expect(link.text()).toContain('(abre num novo separador)');
        }

        wrapper.unmount();
    });

    it('copies the whole message in one action, signed with the placeholder on the public page', async () => {
        const wrapper = render();

        await wrapper
            .get('[data-testid="present-to-school-copy"]')
            .trigger('click');
        await flushPromises();

        const copied = writeText.mock.calls[0][0] as string;
        expect(
            copied.startsWith('Exmo.(a) Senhor(a) Diretor(a),\n\nNo âmbito'),
        ).toBe(true);
        expect(copied).toContain('https://lapispro.com/tratamento-de-dados');
        expect(
            copied.endsWith(
                `Com os melhores cumprimentos,\n${SIGNATURE_PLACEHOLDER}`,
            ),
        ).toBe(true);
        expect(
            wrapper.get('[data-testid="present-to-school-card-status"]').text(),
        ).toBe('Mensagem copiada.');
        // O anúncio chega depois de um intervalo curto (para ser relido quando se repete).
        await vi.waitFor(() =>
            expect(
                wrapper
                    .get('[data-testid="present-to-school-announcement"]')
                    .text(),
            ).toBe('Mensagem copiada.'),
        );
        wrapper.unmount();
    });

    it('reveals the message, copies the subject apart and keeps every change local', async () => {
        const setItem = vi.spyOn(Storage.prototype, 'setItem');
        const fetchSpy = vi.fn();
        vi.stubGlobal('fetch', fetchSpy);
        const xhrOpen = vi.spyOn(XMLHttpRequest.prototype, 'open');
        const wrapper = render({ teacherName: 'Ana Exemplo', variant: 'app' });

        const view = wrapper.get('[data-testid="present-to-school-view"]');
        expect(view.attributes('aria-expanded')).toBe('false');
        expect(
            wrapper.find('[data-testid="present-to-school-message"]').exists(),
        ).toBe(false);

        await view.trigger('click');
        expect(view.attributes('aria-expanded')).toBe('true');
        expect(view.text()).toContain('Ocultar mensagem');

        const subject = wrapper.get<HTMLInputElement>(
            '[data-testid="present-to-school-subject"]',
        );
        const body = wrapper.get<HTMLTextAreaElement>(
            '[data-testid="present-to-school-body"]',
        );
        const name = wrapper.get<HTMLInputElement>(
            '[data-testid="present-to-school-name"]',
        );
        expect(subject.element.value).toBe(MESSAGE_SUBJECT);
        expect(name.element.value).toBe('Ana Exemplo');
        // A caixa mostra a mensagem inteira, assinatura incluída.
        expect(
            body.element.value.endsWith(
                'Com os melhores cumprimentos,\nAna Exemplo',
            ),
        ).toBe(true);

        await wrapper
            .get('[data-testid="present-to-school-copy-subject"]')
            .trigger('click');
        await flushPromises();
        expect(writeText).toHaveBeenLastCalledWith(MESSAGE_SUBJECT);
        expect(
            wrapper
                .get('[data-testid="present-to-school-panel-status"]')
                .text(),
        ).toBe('Assunto copiado.');

        await body.setValue(
            `${body.element.value}\n\nP.S. Junto a apresentação.`,
        );
        await name.setValue('Ana M. Exemplo');
        // O nome troca na linha da assinatura, não depois do P.S.
        expect(body.element.value).toContain(
            'Com os melhores cumprimentos,\nAna M. Exemplo\n\nP.S. Junto a apresentação.',
        );
        await wrapper
            .get('[data-testid="present-to-school-copy-panel"]')
            .trigger('click');
        await flushPromises();

        // Copia-se exatamente o que está na caixa.
        expect(writeText.mock.lastCall?.[0]).toBe(body.element.value);
        expect(
            wrapper
                .get('[data-testid="present-to-school-panel-status"]')
                .text(),
        ).toBe('Mensagem copiada.');

        // Nada sai do navegador nem fica guardado nele.
        expect(fetchSpy).not.toHaveBeenCalled();
        expect(xhrOpen).not.toHaveBeenCalled();
        expect(setItem).not.toHaveBeenCalled();
        wrapper.unmount();
    });

    it('restores the original text, and offers it only after a change', async () => {
        const wrapper = render({ teacherName: 'Ana Exemplo', variant: 'app' });
        await wrapper
            .get('[data-testid="present-to-school-view"]')
            .trigger('click');

        const reset = wrapper.get('[data-testid="present-to-school-reset"]');
        expect(reset.attributes('disabled')).toBeDefined();

        const body = wrapper.get<HTMLTextAreaElement>(
            '[data-testid="present-to-school-body"]',
        );
        const original = body.element.value;
        await body.setValue('Outro texto');
        await wrapper
            .get<HTMLInputElement>('[data-testid="present-to-school-name"]')
            .setValue('');
        expect(reset.attributes('disabled')).toBeUndefined();

        await reset.trigger('click');
        await flushPromises();

        expect(body.element.value).toBe(original);
        // O botão fica desativado: o foco vai para a mensagem.
        expect(document.activeElement).toBe(body.element);
        expect(
            wrapper.get<HTMLInputElement>(
                '[data-testid="present-to-school-name"]',
            ).element.value,
        ).toBe('Ana Exemplo');
        expect(reset.attributes('disabled')).toBeDefined();
        wrapper.unmount();
    });

    it('refuses an empty subject instead of emptying the clipboard', async () => {
        const wrapper = render();
        await wrapper
            .get('[data-testid="present-to-school-view"]')
            .trigger('click');
        await wrapper
            .get<HTMLInputElement>('[data-testid="present-to-school-subject"]')
            .setValue('  ');
        await wrapper
            .get('[data-testid="present-to-school-copy-subject"]')
            .trigger('click');
        await flushPromises();

        expect(writeText).not.toHaveBeenCalled();
        expect(
            wrapper
                .get('[data-testid="present-to-school-panel-status"]')
                .text(),
        ).toBe('O assunto está vazio.');
        wrapper.unmount();
    });

    it('selects the text for a manual copy when the browser cannot copy', async () => {
        vi.stubGlobal('navigator', {});
        Object.defineProperty(document, 'execCommand', {
            value: () => false,
            configurable: true,
        });
        const wrapper = render();

        await wrapper
            .get('[data-testid="present-to-school-copy"]')
            .trigger('click');
        await flushPromises();

        expect(
            wrapper.find('[data-testid="present-to-school-message"]').exists(),
        ).toBe(true);
        expect(
            wrapper
                .get('[data-testid="present-to-school-panel-status"]')
                .text(),
        ).toContain('Não foi possível copiar automaticamente');
        // Fica selecionado o texto todo, assinatura incluída.
        const body = wrapper.get<HTMLTextAreaElement>(
            '[data-testid="present-to-school-body"]',
        ).element;
        expect(body.selectionStart).toBe(0);
        expect(body.selectionEnd).toBe(body.value.length);
        expect(body.value.endsWith(SIGNATURE_PLACEHOLDER)).toBe(true);
        wrapper.unmount();
    });

    it('uses h3 under a page heading when asked', () => {
        const wrapper = render({ headingLevel: 3 });

        expect(wrapper.findAll('h2')).toHaveLength(0);
        expect(wrapper.findAll('h3')).toHaveLength(2);
        wrapper.unmount();
    });
});
