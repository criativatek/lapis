import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import DomainAssignmentCallout from './DomainAssignmentCallout.vue';

const inertia = vi.hoisted(() => ({ post: vi.fn(), flash: {} as Record<string, unknown>, form: null as Record<string, unknown> | null }));

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        useForm: (data: Record<string, unknown>) => {
            inertia.form = reactive({ ...data, errors: {}, processing: false, post: inertia.post });

            return inertia.form;
        },
        usePage: () => ({ get flash() {
 return inertia.flash; 
} }),
    };
});

const assignment = {
    needed: true,
    can_assign: true,
    items_without_domain: 1,
    groups: [],
    domains: [{ id: 1, name: 'Leitura' }],
};

describe('DomainAssignmentCallout', () => {
    it('R7: numa correção fechada explica porquê e não oferece «Associar domínios»', () => {
        const wrapper = mount(DomainAssignmentCallout, {
            props: { postUrl: '/x', canEdit: true, assignment: { ...assignment, locked_reason: 'A correção está concluída: use «Reabrir correção».' } },
        });

        expect(wrapper.text()).toContain('Reabrir correção');
        expect(wrapper.find('[data-testid="domain-assignment-open"]').exists()).toBe(false);
    });

    it('ADR-0022: diz que a questão sem domínio conta para a classificação do elemento e não para a pauta nem para o período', () => {
        const text = mount(DomainAssignmentCallout, { props: { postUrl: '/x', canEdit: false, assignment: { ...assignment, locked_reason: null } } }).text();

        expect(text).toContain('contam para a classificação do elemento');
        expect(text).toContain('na pauta nem na avaliação do período');
        // Já não é verdade que «não há classificação»: o elemento tem a sua.
        expect(text).not.toContain('não entram no cálculo');
        expect(text).not.toContain('não há classificação');
    });

    it('sem fecho, continua a oferecer o passo', () => {
        const wrapper = mount(DomainAssignmentCallout, { props: { postUrl: '/x', canEdit: true, assignment: { ...assignment, locked_reason: null } } });

        expect(wrapper.find('[data-testid="domain-assignment-open"]').exists()).toBe(true);
    });

    it('R7: numa grelha que já conta, mostra o impacto antes de associar e reenvia com a impressão digital', async () => {
        const impact = {
            rows: [{ name: 'Aluno Exemplo', class_number: 2, cells: [{ reading: '1.º Semestre — período', domain: null, before: '—', after: '64%', decision_kept: false }] }],
            affected_enrollment_count: 1,
            changed_result_count: 1,
            moments: [],
            fingerprint: 'e'.repeat(64),
        };
        inertia.post.mockImplementation((_url: string, options: { onError?: () => void }) => {
            inertia.flash = { structureImpact: impact };
            options.onError?.();
        });
        const wrapper = mount(DomainAssignmentCallout, {
            props: {
                postUrl: '/instruments/x/domains',
                canEdit: true,
                assignment: { ...assignment, locked_reason: null, groups: [{ ulid: 'g1', label: 'I', items: 1, items_without_domain: 1, suggested_domain_id: 1 }] },
            },
            attachTo: document.body,
        });

        await wrapper.get('[data-testid="domain-assignment-open"]').trigger('click');
        await nextTick();
        (document.body.querySelector('[data-testid="domain-assignment-submit"]') as HTMLButtonElement).click();
        await nextTick();
        await nextTick();

        expect(document.body.querySelector('[data-testid="structure-impact-dialog"]')?.textContent).toContain('Aluno Exemplo');
        inertia.post.mockReset();
        (document.body.querySelector('[data-testid="structure-impact-confirm"]') as HTMLButtonElement).click();

        expect(inertia.post).toHaveBeenCalledTimes(1);
        expect(inertia.form?.impact_fingerprint).toBe('e'.repeat(64));
        wrapper.unmount();
        document.body.innerHTML = '';
    });

    it('R7: se a confirmação for recusada (concluída ou anulada entretanto), fecha o impacto e mostra o motivo no passo de associar', async () => {
        const impact = {
            rows: [{ name: 'Aluno Exemplo', class_number: 2, cells: [{ reading: '1.º Semestre — período', domain: null, before: '—', after: '64%', decision_kept: false }] }],
            affected_enrollment_count: 1,
            changed_result_count: 1,
            moments: [],
            fingerprint: 'e'.repeat(64),
        };
        const refusal = 'A correção está concluída: use primeiro «Reabrir correção».';
        inertia.post.mockImplementation((_url: string, options: { onError?: () => void }) => {
            if (inertia.form?.impact_fingerprint) {
                inertia.flash = {};
                (inertia.form as { errors: Record<string, string> }).errors = { assignments: refusal };
            } else {
                inertia.flash = { structureImpact: impact };
            }

            options.onError?.();
        });
        const wrapper = mount(DomainAssignmentCallout, {
            props: {
                postUrl: '/instruments/x/domains',
                canEdit: true,
                assignment: { ...assignment, locked_reason: null, groups: [{ ulid: 'g1', label: 'I', items: 1, items_without_domain: 1, suggested_domain_id: 1 }] },
            },
            attachTo: document.body,
        });

        await wrapper.get('[data-testid="domain-assignment-open"]').trigger('click');
        await nextTick();
        (document.body.querySelector('[data-testid="domain-assignment-submit"]') as HTMLButtonElement).click();
        await nextTick();
        await nextTick();
        (document.body.querySelector('[data-testid="structure-impact-confirm"]') as HTMLButtonElement).click();
        await nextTick();
        await nextTick();

        expect(document.body.querySelector('[data-testid="structure-impact-dialog"]')).toBeNull();
        expect(document.body.querySelector('[data-testid="domain-assignment-submit"]')).not.toBeNull();
        expect(document.body.textContent).toContain(refusal);
        wrapper.unmount();
        document.body.innerHTML = '';
    });
});
