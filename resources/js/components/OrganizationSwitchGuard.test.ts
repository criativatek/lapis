import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import {
    guardOrganizationSwitch,
    organizationSwitchPrompt,
} from '@/lib/organizationSwitchGuard';
import {
    instrumentDraft,
    rememberPendingTask,
    saveInstrumentDraft,
    storageOwner,
} from '@/lib/profileRequirement';
import OrganizationSwitchGuard from './OrganizationSwitchGuard.vue';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: { auth: { user: { id: 7 }, organization: { ulid: 'org-a' } } },
    }),
}));

const OWNER = storageOwner({
    user: { id: 7 },
    organization: { ulid: 'org-a' },
});

const passthrough = { template: '<div><slot /></div>' };
const stubs = {
    Dialog: { props: ['open'], template: '<div v-if="open"><slot /></div>' },
    DialogContent: passthrough,
    DialogHeader: passthrough,
    DialogTitle: passthrough,
    DialogDescription: passthrough,
    DialogFooter: passthrough,
};

function mountHost() {
    return mount(OrganizationSwitchGuard, { global: { stubs } });
}

beforeEach(() => window.sessionStorage.clear());

afterEach(() => {
    vi.restoreAllMocks();
    window.sessionStorage.clear();
});

describe('OrganizationSwitchGuard (G)', () => {
    it('sem trabalho por guardar, muda logo e não mostra nada', async () => {
        const wrapper = mountHost();
        const proceed = vi.fn();

        guardOrganizationSwitch(proceed);
        await nextTick();

        expect(proceed).toHaveBeenCalledOnce();
        expect(
            wrapper.find('[data-test="organization-switch-message"]').exists(),
        ).toBe(false);
        wrapper.unmount();
    });

    it('com a tarefa do perfil em espera, pergunta; «Ficar» não muda e o rascunho continua', async () => {
        rememberPendingTask(
            {
                class_ulid: 'class-b',
                class_label: '7.º B',
                return_label: 'Voltar a criar o elemento de avaliação de 7.º B',
                return_url: '/classes/class-b/instruments/create',
                has_draft: true,
            },
            OWNER,
        );
        saveInstrumentDraft('class-b', { class_label: '7.º B' }, OWNER);
        const wrapper = mountHost();
        const proceed = vi.fn();

        guardOrganizationSwitch(proceed);
        await nextTick();

        expect(proceed).not.toHaveBeenCalled();
        expect(
            wrapper.get('[data-test="organization-switch-message"]').text(),
        ).toBe(
            'Tem trabalho por guardar no elemento de avaliação de 7.º B. Ao mudar de organização, esse texto deixa de estar disponível aqui.',
        );

        await wrapper
            .get('[data-test="organization-switch-stay"]')
            .trigger('click');

        expect(proceed).not.toHaveBeenCalled();
        expect(
            wrapper.find('[data-test="organization-switch-message"]').exists(),
        ).toBe(false);
        expect(instrumentDraft('class-b', OWNER)).not.toBeNull();
        wrapper.unmount();
    });

    it('com um rascunho por guardar, «Mudar na mesma» muda uma só vez', async () => {
        saveInstrumentDraft('class-c', { class_label: '9.º C' }, OWNER);
        const wrapper = mountHost();
        const proceed = vi.fn();

        guardOrganizationSwitch(proceed);
        await nextTick();

        expect(
            wrapper.get('[data-test="organization-switch-message"]').text(),
        ).toContain('no elemento de avaliação de 9.º C');

        await wrapper
            .get('[data-test="organization-switch-confirm"]')
            .trigger('click');

        expect(proceed).toHaveBeenCalledOnce();
        expect(organizationSwitchPrompt.open).toBe(false);
        expect(organizationSwitchPrompt.proceed).toBeNull();
        wrapper.unmount();
    });

    it('o rascunho de outra organização não conta, e não é apagado por perguntar', () => {
        const otherOrganization = storageOwner({
            user: { id: 7 },
            organization: { ulid: 'org-b' },
        });
        saveInstrumentDraft(
            'class-b',
            { class_label: '7.º B' },
            otherOrganization,
        );
        const wrapper = mountHost();
        const proceed = vi.fn();

        guardOrganizationSwitch(proceed);

        expect(proceed).toHaveBeenCalledOnce();
        expect(instrumentDraft('class-b', otherOrganization)).not.toBeNull();
        wrapper.unmount();
    });

    it('sem o diálogo montado, pergunta com o diálogo do browser em vez de mudar às cegas', () => {
        saveInstrumentDraft('class-b', { class_label: '7.º B' }, OWNER);
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const proceed = vi.fn();

        guardOrganizationSwitch(proceed);

        expect(confirm).toHaveBeenCalledOnce();
        expect(proceed).not.toHaveBeenCalled();

        confirm.mockReturnValue(true);
        guardOrganizationSwitch(proceed);
        expect(proceed).toHaveBeenCalledOnce();
    });
});
