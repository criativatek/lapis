import { router } from '@inertiajs/vue3';
import type * as Inertia from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { remainingStorageKeys, seedTeacherStorage } from '@/testing/teacherStorage';
import UserMenuContent from './UserMenuContent.vue';

// Com o `Link` VERDADEIRO do Inertia: o `onClick` dele corre antes de um `@click` passado por
// fora e a visita já arrancou quando este se regista — a limpeza nunca corria num browser.
vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof Inertia>()),
    usePage: () => ({
        props: {
            auth: { organizations: [], organization: null, is_platform_admin: false },
        },
    }),
}));

afterEach(() => {
    vi.restoreAllMocks();
    window.sessionStorage.clear();
});

const passThrough = { template: '<div><slot /></div>' };

describe('terminar sessão pelo menu, com o Link verdadeiro', () => {
    it('apaga o que o professor deixou no separador', async () => {
        // Como o Inertia: o `start` sai dentro da própria visita.
        const visit = vi.spyOn(router, 'visit').mockImplementation((href) => {
            const target = typeof href === 'object' && 'method' in href ? href.url : href;
            const url = new URL(String(target), window.location.origin);
            document.dispatchEvent(new CustomEvent('inertia:start', { detail: { visit: { url } } }));
        });
        seedTeacherStorage();
        const wrapper = mount(UserMenuContent, {
            props: { user: { name: 'Docente Fictícia', email: 'd@exemplo.test' } as never },
            global: {
                stubs: {
                    DropdownMenuGroup: passThrough,
                    DropdownMenuItem: passThrough,
                    DropdownMenuLabel: passThrough,
                    DropdownMenuSeparator: true,
                    UserInfo: true,
                },
            },
        });

        await wrapper.get('[data-test="logout-button"]').trigger('click', { button: 0 });

        expect(visit).toHaveBeenCalledOnce();
        expect(remainingStorageKeys()).toEqual(['outra-coisa']);
    });
});
