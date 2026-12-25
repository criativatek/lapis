import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { RecordCommunicationDraft } from './recordCommunication';
import RecordCommunicationDialog from './RecordCommunicationDialog.vue';

vi.mock('@/components/ui/dialog', () => {
    const passThrough = defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) });

    return { Dialog: passThrough, DialogScrollContent: passThrough, DialogHeader: passThrough, DialogTitle: passThrough, DialogDescription: passThrough };
});

const wrappers: VueWrapper[] = [];

function draft(withDescription: boolean): RecordCommunicationDraft {
    const extra = withDescription ? '\n\nChegou depois do toque.' : '';

    return {
        recipients: [
            { key: 'guardian', label: 'Encarregado de educação', text: `Exmo.(a) Sr.(a) Encarregado(a) de Educação,\n\nInformo que registei um atraso do seu educando.${extra}` },
            { key: 'class_director', label: 'Diretor de turma', text: `Olá, colega!\n\nRegistei um atraso do(a) aluno(a) Ana Costa.${extra}` },
            { key: 'other', label: 'Outro destinatário', text: `Bom dia,\n\nRegistei um atraso.${extra}` },
        ],
        has_description: true,
        description: 'Chegou depois do toque.',
        needs_description: false,
        individual: true,
    };
}

const fetchMock = vi.fn();

beforeEach(() => {
    fetchMock.mockImplementation(async (url: string) => ({
        ok: true,
        json: async () => draft(url.includes('include_description=1')),
    }));
    vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    fetchMock.mockReset();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

async function mountDialog() {
    const wrapper = mount(RecordCommunicationDialog, { props: { recordUlid: 'REC1', studentName: 'Ana Costa' } });
    wrappers.push(wrapper);
    await flushPromises();

    return wrapper;
}

function textarea(wrapper: VueWrapper) {
    return wrapper.find<HTMLTextAreaElement>('[data-test="communication-text"]');
}

describe('RecordCommunicationDialog', () => {
    it('opens on the guardian draft, without the description, and shows the original for consultation', async () => {
        const wrapper = await mountDialog();

        expect(fetchMock).toHaveBeenCalledWith('/records/REC1/comunicacao', expect.anything());
        expect(textarea(wrapper).element.value).toContain('o seu educando');
        expect(textarea(wrapper).element.value).not.toContain('Chegou depois do toque.');
        expect(wrapper.find('[data-test="communication-original-description"]').text()).toBe('Chegou depois do toque.');
        expect(wrapper.text()).toContain('Descrição original (só para consulta)');
        expect(wrapper.text()).toContain('Copiar não envia nada. A comunicação é feita por si, na plataforma que usar.');
    });

    it('copies the edited text, accents and paragraphs intact', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        vi.stubGlobal('navigator', { clipboard: { writeText } });
        const wrapper = await mountDialog();

        await textarea(wrapper).setValue('Olá.\n\nAté amanhã — ação.');
        await wrapper.find('[data-test="communication-copy"]').trigger('click');
        await flushPromises();

        expect(writeText).toHaveBeenCalledWith('Olá.\n\nAté amanhã — ação.');
        expect(wrapper.find('[data-test="communication-copy-feedback"]').text()).toBe('Copiado.');
    });

    it('falls back to selecting the text when the clipboard is not available', async () => {
        vi.stubGlobal('navigator', {});
        const wrapper = await mountDialog();
        const select = vi.spyOn(textarea(wrapper).element, 'select');

        await wrapper.find('[data-test="communication-copy"]').trigger('click');
        await flushPromises();

        expect(select).toHaveBeenCalled();
        expect(wrapper.find('[data-test="communication-copy-feedback"]').exists()).toBe(true);
    });

    it('switches recipient freely while untouched, and asks before discarding edits', async () => {
        const wrapper = await mountDialog();
        const recipient = wrapper.find<HTMLSelectElement>('[data-test="communication-recipient"]');

        await recipient.setValue('class_director');
        expect(textarea(wrapper).element.value).toContain('Ana Costa');

        await textarea(wrapper).setValue('O meu texto.');
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        await recipient.setValue('other');

        expect(confirm).toHaveBeenCalledOnce();
        expect(textarea(wrapper).element.value).toBe('O meu texto.');
        expect(recipient.element.value).toBe('class_director');

        confirm.mockReturnValue(true);
        await recipient.setValue('other');
        expect(textarea(wrapper).element.value).toBe('Bom dia,\n\nRegistei um atraso.');
    });

    it('refetches with the description when the teacher asks for it', async () => {
        const wrapper = await mountDialog();

        await wrapper.find('[data-test="communication-include-description"]').setValue(true);
        await flushPromises();

        expect(fetchMock).toHaveBeenLastCalledWith('/records/REC1/comunicacao?include_description=1', expect.anything());
        expect(textarea(wrapper).element.value).toContain('Chegou depois do toque.');
    });
});
