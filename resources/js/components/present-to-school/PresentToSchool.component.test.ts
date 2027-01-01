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
            'A utilização destes recursos é facultativa. Qualquer comunicação com a Direção é realizada diretamente pelo professor, sem intervenção do Lapispro.',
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

    it('copies the whole message in one action and warns, next to the button, when the name is missing', async () => {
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
        ).toBe('Mensagem copiada. Falta o nome na assinatura.');
        // O anúncio chega depois de um intervalo curto (para ser relido quando se repete).
        await vi.waitFor(() =>
            expect(
                wrapper
                    .get('[data-testid="present-to-school-announcement"]')
                    .text(),
            ).toBe('Mensagem copiada. Falta o nome na assinatura.'),
        );
        wrapper.unmount();
    });

    it('mentions the suggested subject on the card', () => {
        const wrapper = render();

        expect(wrapper.text()).toContain(
            'Um assunto e um texto que pode adaptar',
        );
        wrapper.unmount();
    });

    it('in the settings: the name comes in the box, with no separate field, and every change stays local', async () => {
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
        expect(subject.element.value).toBe(MESSAGE_SUBJECT);
        expect(
            wrapper.find('[data-testid="present-to-school-name"]').exists(),
        ).toBe(false);
        expect(
            body.element.value.endsWith(
                'Com os melhores cumprimentos,\nAna Exemplo',
            ),
        ).toBe(true);

        // O assunto confirma-se junto do seu botão.
        await wrapper
            .get('[data-testid="present-to-school-copy-subject"]')
            .trigger('click');
        await flushPromises();
        expect(writeText).toHaveBeenLastCalledWith(MESSAGE_SUBJECT);
        expect(
            wrapper
                .get('[data-testid="present-to-school-subject-status"]')
                .text(),
        ).toBe('Assunto copiado.');
        expect(
            wrapper
                .get('[data-testid="present-to-school-panel-status"]')
                .text(),
        ).toBe('');

        await body.setValue(
            `${body.element.value}\n\nP.S. Junto a apresentação.`,
        );
        await wrapper
            .get('[data-testid="present-to-school-copy-panel"]')
            .trigger('click');
        await flushPromises();

        // Copia-se exatamente o que está na caixa, e com nome não há aviso.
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

    it('on the public page, the name field replaces the placeholder on its line', async () => {
        const wrapper = render();
        await wrapper
            .get('[data-testid="present-to-school-view"]')
            .trigger('click');

        const body = wrapper.get<HTMLTextAreaElement>(
            '[data-testid="present-to-school-body"]',
        );
        await body.setValue(
            `${body.element.value}\n\nP.S. Junto a apresentação.`,
        );
        await wrapper
            .get<HTMLInputElement>('[data-testid="present-to-school-name"]')
            .setValue('Ana M. Exemplo');

        // O nome troca na linha da assinatura, não depois do P.S.
        expect(body.element.value).toContain(
            'Com os melhores cumprimentos,\nAna M. Exemplo\n\nP.S. Junto a apresentação.',
        );
        wrapper.unmount();
    });

    it('restores the original text, and offers it only after a change', async () => {
        const wrapper = render();
        await wrapper
            .get('[data-testid="present-to-school-view"]')
            .trigger('click');

        const reset = wrapper.get('[data-testid="present-to-school-reset"]');
        expect(reset.attributes('disabled')).toBeDefined();

        const body = wrapper.get<HTMLTextAreaElement>(
            '[data-testid="present-to-school-body"]',
        );
        const original = body.element.value;
        await wrapper
            .get<HTMLInputElement>('[data-testid="present-to-school-name"]')
            .setValue('Ana');
        await body.setValue('Outro texto');
        expect(reset.attributes('disabled')).toBeUndefined();

        await reset.trigger('click');
        await flushPromises();

        expect(body.element.value).toBe(original);
        expect(
            wrapper.get<HTMLInputElement>(
                '[data-testid="present-to-school-name"]',
            ).element.value,
        ).toBe('');
        // O botão fica desativado: o foco vai para a mensagem.
        expect(document.activeElement).toBe(body.element);
        expect(reset.attributes('disabled')).toBeDefined();
        wrapper.unmount();
    });

    it('refuses an empty subject, says so next to it, and keeps the warning on screen', async () => {
        vi.useFakeTimers();

        try {
            const wrapper = render();
            await wrapper
                .get('[data-testid="present-to-school-view"]')
                .trigger('click');
            await wrapper
                .get<HTMLInputElement>(
                    '[data-testid="present-to-school-subject"]',
                )
                .setValue('  ');
            await wrapper
                .get('[data-testid="present-to-school-copy-subject"]')
                .trigger('click');
            await vi.advanceTimersByTimeAsync(6000);

            expect(writeText).not.toHaveBeenCalled();
            // Uma falha não desaparece aos 5 s.
            expect(
                wrapper
                    .get('[data-testid="present-to-school-subject-status"]')
                    .text(),
            ).toBe('O assunto está vazio.');
            wrapper.unmount();
        } finally {
            vi.useRealTimers();
        }
    });

    it('lets a plain confirmation fade after 5 seconds', async () => {
        vi.useFakeTimers();

        try {
            const wrapper = render({ teacherName: 'Ana', variant: 'app' });
            await wrapper
                .get('[data-testid="present-to-school-copy"]')
                .trigger('click');
            await vi.advanceTimersByTimeAsync(100);
            expect(
                wrapper
                    .get('[data-testid="present-to-school-card-status"]')
                    .text(),
            ).toBe('Mensagem copiada.');

            await vi.advanceTimersByTimeAsync(5100);
            expect(
                wrapper
                    .get('[data-testid="present-to-school-card-status"]')
                    .text(),
            ).toBe('');
            wrapper.unmount();
        } finally {
            vi.useRealTimers();
        }
    });

    it('selects the whole text and says how to copy it when the browser cannot', async () => {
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
            wrapper.get('[data-testid="present-to-school-body-status"]').text(),
        ).toBe(
            'Não foi possível copiar automaticamente. O texto da mensagem ficou selecionado: use Ctrl+C, ou mantenha o dedo sobre o texto e escolha Copiar.',
        );
        // Fica selecionado o texto todo, assinatura incluída.
        const body = wrapper.get<HTMLTextAreaElement>(
            '[data-testid="present-to-school-body"]',
        ).element;
        expect(body.selectionStart).toBe(0);
        expect(body.selectionEnd).toBe(body.value.length);
        expect(body.value.endsWith(SIGNATURE_PLACEHOLDER)).toBe(true);
        // O aviso está entre o rótulo e a caixa (visível no telemóvel) e descreve a caixa.
        const notice = wrapper.get(
            '[data-testid="present-to-school-body-status"]',
        ).element;
        expect(
            notice.compareDocumentPosition(body) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        expect(body.getAttribute('aria-describedby')).toBe(notice.id);
        wrapper.unmount();
    });

    it('clears a lasting warning as soon as the text or the subject changes', async () => {
        const wrapper = render();

        await wrapper
            .get('[data-testid="present-to-school-copy"]')
            .trigger('click');
        await flushPromises();
        expect(
            wrapper.get('[data-testid="present-to-school-card-status"]').text(),
        ).toBe('Mensagem copiada. Falta o nome na assinatura.');

        await wrapper
            .get('[data-testid="present-to-school-view"]')
            .trigger('click');
        await wrapper
            .get<HTMLInputElement>('[data-testid="present-to-school-name"]')
            .setValue('Ana');
        await flushPromises();

        expect(
            wrapper.get('[data-testid="present-to-school-card-status"]').text(),
        ).toBe('');

        // O mesmo para o assunto vazio, ao voltar a escrever.
        const subject = wrapper.get<HTMLInputElement>(
            '[data-testid="present-to-school-subject"]',
        );
        await subject.setValue('');
        await wrapper
            .get('[data-testid="present-to-school-copy-subject"]')
            .trigger('click');
        await flushPromises();
        expect(
            wrapper
                .get('[data-testid="present-to-school-subject-status"]')
                .text(),
        ).toBe('O assunto está vazio.');
        await subject.setValue('Outro assunto');
        await flushPromises();
        expect(
            wrapper
                .get('[data-testid="present-to-school-subject-status"]')
                .text(),
        ).toBe('');
        wrapper.unmount();
    });

    it('uses h3 under a page heading when asked', () => {
        const wrapper = render({ headingLevel: 3 });

        expect(wrapper.findAll('h2')).toHaveLength(0);
        expect(wrapper.findAll('h3')).toHaveLength(2);
        wrapper.unmount();
    });
});
