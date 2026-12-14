import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import AccountClosure from './AccountClosure.vue';

const reason = 'Antes de encerrar a sua conta, transfira a responsabilidade das organizações institucionais que gere.';

vi.mock('@inertiajs/vue3', () => ({
    router: { post: vi.fn(), delete: vi.fn() },
    usePage: () => ({ props: { closure: null, closureRetentionDays: 60, errors: { account: reason } } }),
}));

it('mostra a razão quando o servidor recusa o encerramento', () => {
    expect(mount(AccountClosure).text()).toContain(reason);
});
