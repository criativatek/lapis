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
function mountDocument(acceptedCopy: boolean) {
    return mount(Document, {
        props: {
            document: {
                title: 'Condições de ensaio',
                effective_from: '2027-01-05',
                intro: 'Introdução de ensaio.',
                sections: [],
                related: [],
                accepted_copy: acceptedCopy,
            },
            controller: {
                name: null,
                vat: null,
                address: null,
                privacy_email: null,
                complete: false,
            },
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
});
