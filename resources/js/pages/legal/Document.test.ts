// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';
import Document from './Document.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    usePage: () => ({ props: { auth: { user: null } }, url: '/condicoes' }),
}));
vi.mock('@/composables/useLightThemeLock', () => ({
    useLightThemeLock: () => undefined,
}));

// Dados fictícios.
function mountDocument(
    acceptedCopy: boolean,
    experimentalArea = false,
    requestAccess: {
        area: string;
        label: string;
        activation?: 'request' | 'self_service';
    } | null = null,
) {
    return mount(Document, {
        props: {
            document: {
                title: 'Condições de ensaio',
                effective_from: '2027-01-05',
                intro: 'Introdução de ensaio.',
                sections: [],
                related: [],
                accepted_copy: acceptedCopy,
                experimental_area: experimentalArea,
            },
            controller: {
                name: null,
                vat: null,
                address: null,
                privacy_email: null,
                complete: false,
            },
            requestAccess,
        },
        global: {
            stubs: {
                LandingHeader: true,
                LandingFooter: true,
                RequestAccessButton: true,
            },
        },
    });
}

describe('legal/Document', () => {
    it('a cópia aceite diz quando foi aceite, não «em vigor desde»', () => {
        const text = mountDocument(true).text();

        expect(text).toContain('Aceite em 5 de janeiro de 2027');
        expect(text).not.toContain('Em vigor desde');
    });

    it('o documento em vigor continua a dizer «em vigor desde»', () => {
        expect(mountDocument(false).text()).toContain(
            'Em vigor desde 5 de janeiro de 2027',
        );
    });

    it('as condições de uma área experimental escrevem as datas em DD/MM/AAAA', () => {
        const inForce = mountDocument(false, true).text();
        const accepted = mountDocument(true, true).text();

        expect(inForce).toContain('Em vigor desde 05/01/2027');
        expect(inForce).not.toContain('de janeiro de');
        expect(accepted).toContain('Aceite em 05/01/2027');
    });

    it('o convite a aderir diz pedir ou ativar, conforme o modo', () => {
        const request = mountDocument(false, true, {
            area: 'accompaniment',
            label: 'Pedir acesso experimental',
            activation: 'request',
        }).get('[data-test="legal-request-access"]');
        const selfService = mountDocument(false, true, {
            area: 'accompaniment',
            label: 'Ativar o acesso experimental',
            activation: 'self_service',
        }).get('[data-test="legal-request-access"]');

        expect(request.text()).toContain('Para aderir, peça o acesso');
        expect(selfService.text()).toContain(
            'Para aderir, ative o acesso: no passo seguinte aceita estas condições e a área fica disponível de imediato.',
        );
        expect(selfService.text()).not.toContain('envia o pedido');
    });
});
