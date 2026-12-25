import { router } from '@inertiajs/vue3';
import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { WarningFactsResponse } from './warningFacts';
import WarningFactsDialog from './WarningFactsDialog.vue';

vi.mock('@inertiajs/vue3', () => ({
    router: { post: vi.fn(), reload: vi.fn() },
}));

vi.mock('@/components/ui/dialog', () => {
    const passThrough = defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) });

    return { Dialog: passThrough, DialogScrollContent: passThrough, DialogHeader: passThrough, DialogTitle: passThrough, DialogDescription: passThrough };
});

const wrappers: VueWrapper[] = [];

function payload(): WarningFactsResponse {
    return {
        warning: { ulid: 'W1', occurred_at: '2026-12-18T10:00:00+00:00' },
        facts: [
            { ulid: 'F1', kind: 'missing_material', kind_label: 'Falta de material', detail_label: null, occurred_at: '2026-12-09T10:00:00+00:00', linked: true, linked_elsewhere: false, preselected: false },
            { ulid: 'F2', kind: 'lateness', kind_label: 'Atraso', detail_label: null, occurred_at: '2026-12-10T10:00:00+00:00', linked: false, linked_elsewhere: true, preselected: false },
            { ulid: 'F3', kind: 'homework', kind_label: 'TPC', detail_label: 'Não realizado', occurred_at: '2026-12-11T10:00:00+00:00', linked: false, linked_elsewhere: false, preselected: false },
            // Mesmo que o servidor um dia diga o contrário, nada vem marcado.
            { ulid: 'F4', kind: 'lateness', kind_label: 'Atraso', detail_label: null, occurred_at: '2026-12-14T10:00:00+00:00', linked: false, linked_elsewhere: false, preselected: true },
        ],
    };
}

const fetchMock = vi.fn();

beforeEach(() => {
    fetchMock.mockImplementation(async () => ({ ok: true, json: async () => payload() }));
    vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    fetchMock.mockReset();
    vi.mocked(router.post).mockReset();
    vi.mocked(router.reload).mockReset();
    vi.unstubAllGlobals();
});

async function mountDialog(returnFocus: HTMLElement | null = null) {
    const wrapper = mount(WarningFactsDialog, { props: { warningUlid: 'W1', studentName: 'Maria Silva', returnFocus }, attachTo: document.body });
    wrappers.push(wrapper);
    await flushPromises();

    return wrapper;
}

function checkbox(wrapper: VueWrapper, ulid: string) {
    return wrapper.find<HTMLInputElement>(`[data-fact="${ulid}"]`);
}

describe('WarningFactsDialog', () => {
    it('loads the eligible facts of the warning, with nothing preselected', async () => {
        const wrapper = await mountDialog();

        expect(fetchMock).toHaveBeenCalledWith('/records/W1/advertencia/factos', expect.objectContaining({ headers: { Accept: 'application/json' } }));
        expect(checkbox(wrapper, 'F3').element.checked).toBe(false);
        expect(checkbox(wrapper, 'F4').element.checked).toBe(false);
        expect(wrapper.find<HTMLButtonElement>('[data-test="warning-facts-submit"]').element.disabled).toBe(true);
        expect(wrapper.text()).toContain('TPC — Não realizado');
    });

    it('shows the facts already linked as checked and disabled, «Já associado»', async () => {
        const wrapper = await mountDialog();

        expect(checkbox(wrapper, 'F1').element.checked).toBe(true);
        expect(checkbox(wrapper, 'F1').element.disabled).toBe(true);
        expect(wrapper.find('#warning-fact-why-F1').text()).toBe('Já associado');
    });

    it('disables the facts of another warning, «Associado a outra advertência»', async () => {
        const wrapper = await mountDialog();

        expect(checkbox(wrapper, 'F2').element.checked).toBe(false);
        expect(checkbox(wrapper, 'F2').element.disabled).toBe(true);
        expect(checkbox(wrapper, 'F2').attributes('aria-describedby')).toBe('warning-fact-why-F2');
        expect(wrapper.find('#warning-fact-why-F2').text()).toBe('Associado a outra advertência');
    });

    it('posts only the newly chosen facts, then closes, reloads the records and returns the focus', async () => {
        const trigger = document.createElement('button');
        document.body.appendChild(trigger);
        const wrapper = await mountDialog(trigger);

        await checkbox(wrapper, 'F4').setValue(true);
        await checkbox(wrapper, 'F3').setValue(true);
        await wrapper.find('[data-test="warning-facts-submit"]').trigger('click');

        expect(router.post).toHaveBeenCalledTimes(1);
        const [url, data, options] = vi.mocked(router.post).mock.calls[0] as unknown as [string, { facts: string[] }, { onSuccess: () => void }];
        expect(url).toBe('/records/W1/advertencia/factos');
        expect([...data.facts].sort()).toEqual(['F3', 'F4']);

        options.onSuccess();
        await flushPromises();

        expect(wrapper.emitted('close')).toHaveLength(1);
        expect(router.reload).toHaveBeenCalledWith({ only: ['records'] });
        expect(document.activeElement).toBe(trigger);
        trigger.remove();
    });

    it('shows the server refusal and stays open', async () => {
        const wrapper = await mountDialog();
        await checkbox(wrapper, 'F3').setValue(true);
        await wrapper.find('[data-test="warning-facts-submit"]').trigger('click');

        const options = vi.mocked(router.post).mock.calls[0][2] as { onError: (errors: Record<string, string>) => void };
        options.onError({ facts: 'Este registo já motivou outra advertência.' });
        await flushPromises();

        expect(wrapper.find('[data-test="warning-facts-error"]').text()).toBe('Este registo já motivou outra advertência.');
        expect(wrapper.emitted('close')).toBeUndefined();
    });

    it('says so when there is nothing to link', async () => {
        fetchMock.mockImplementation(async () => ({ ok: true, json: async () => ({ warning: { ulid: 'W1', occurred_at: '2026-12-18T10:00:00+00:00' }, facts: [] }) }));
        const wrapper = await mountDialog();

        expect(wrapper.find('[data-test="warning-facts-empty"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="warning-facts-submit"]').exists()).toBe(false);
    });

    it('offers to try again when loading fails', async () => {
        fetchMock.mockImplementationOnce(async () => ({ ok: false, json: async () => ({}) }));
        const wrapper = await mountDialog();

        expect(wrapper.text()).toContain('Não foi possível carregar os registos.');

        await wrapper.findAll('button').find((button) => button.text() === 'Tentar novamente')!.trigger('click');
        await flushPromises();

        expect(checkbox(wrapper, 'F3').exists()).toBe(true);
    });
});
