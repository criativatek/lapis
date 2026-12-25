import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick, reactive } from 'vue';
import InstrumentForm from './InstrumentForm.vue';

enableAutoUnmount(afterEach);

type SubmitOptions = { onError?: (errors: Record<string, string>) => void; onSuccess?: () => void; onFinish?: () => void };

const inertia = vi.hoisted(() => ({
    submit: vi.fn(),
    payloads: [] as Record<string, unknown>[],
    flash: {} as Record<string, unknown>,
    form: null as Record<string, unknown> | null,
}));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {} as Record<string, string>,
            processing: false,
            transform(callback: (value: Record<string, unknown>) => Record<string, unknown>) {
                inertia.payloads.push(callback(form));

                return form;
            },
            submit: inertia.submit,
            defaults: vi.fn(),
        });
        inertia.form = form;

        return form;
    },
    router: { on: () => () => undefined },
    usePage: () => ({
        props: { auth: { user: { id: 1 }, organization: { ulid: 'org' } } },
        get flash() {
            return inertia.flash;
        },
    }),
}));

const impact = {
    rows: [{ name: 'Aluno Exemplo', class_number: 4, cells: [{ reading: 'Neste elemento', domain: null, before: '60%', after: '70%', decision_kept: false }] }],
    affected_enrollment_count: 1,
    changed_result_count: 1,
    moments: [],
    fingerprint: 'a'.repeat(64),
};

function mountEdit() {
    return mount(InstrumentForm, {
        props: {
            schoolClass: { ulid: 'class-a', label: '7.º A' },
            periods: [{ id: 3, label: '1.º período' }],
            types: [{ id: 5, label: 'Teste', default_purpose: 'summative' }],
            domains: [{ id: 7, label: 'Conhecimento' }],
            method: 'put' as const,
            submitUrl: '/instruments/x',
            alreadyPrepared: true,
            initial: {
                title: 'Teste',
                custom_instrument_type_name: '',
                submission_intent: 'prepare' as const,
                academic_period_id: 3,
                instrument_type_id: 5,
                applied_on: '2026-10-01',
                purpose: 'summative',
                counts_toward_classification: true,
                total_points: 10,
                allow_bonus: false,
                groups: [{ ulid: 'g1', label: 'I' }],
                items: [
                    { ulid: 'i1', group_index: 0, code: '1', label: '', points_possible: 4, is_bonus: false, has_scores: true, domains: [{ domain_id: 7, allocation_percent: 100 }] },
                    { ulid: 'i2', group_index: 0, code: '2', label: '', points_possible: 6, is_bonus: false, has_scores: true, domains: [{ domain_id: 7, allocation_percent: 100 }] },
                ],
            },
        },
        attachTo: document.body,
    });
}

function saveButton(wrapper: ReturnType<typeof mountEdit>) {
    return wrapper.findAll('button').find((button) => button.text().includes('Guardar alterações'))!;
}

describe('InstrumentForm — impacto devolvido pelo servidor (R7)', () => {
    beforeEach(() => {
        inertia.submit.mockReset();
        inertia.payloads.length = 0;
        inertia.flash = {};
        document.body.innerHTML = '';
    });

    it('mostra o impacto que veio por flash no onError e reenvia com a sua impressão digital', async () => {
        inertia.submit.mockImplementation((_method: string, _url: string, options: SubmitOptions) => {
            inertia.flash = { structureImpact: impact };
            (inertia.form as { errors: Record<string, string> }).errors = { impact: 'Esta alteração muda resultados já lançados.' };
            options.onError?.({ impact: 'Esta alteração muda resultados já lançados.' });
            options.onFinish?.();
        });
        const wrapper = mountEdit();

        await saveButton(wrapper).trigger('click');
        await flushPromises();
        await nextTick();

        expect(inertia.payloads[0]?.impact_fingerprint).toBeNull();
        expect(document.body.querySelector('[data-testid="structure-impact-dialog"]')?.textContent).toContain('Aluno Exemplo');
        // O «impact» não é um erro por corrigir: não vai para o resumo vermelho.
        expect(wrapper.find('[data-testid="form-error-summary"]').exists()).toBe(false);

        (document.body.querySelector('[data-testid="structure-impact-confirm"]') as HTMLButtonElement).click();
        await flushPromises();

        expect(inertia.submit).toHaveBeenCalledTimes(2);
        expect(inertia.payloads[1]?.impact_fingerprint).toBe('a'.repeat(64));
    });

    it('quando os resultados mudaram desde o impacto mostrado, di-lo no diálogo', async () => {
        const notice = 'Os resultados mudaram desde que o impacto foi mostrado. Reveja o novo impacto antes de guardar.';
        inertia.submit.mockImplementation((_method: string, _url: string, options: SubmitOptions) => {
            inertia.flash = { structureImpact: { ...impact, changed_since_shown: true, notice } };
            options.onError?.({ impact: notice });
        });
        const wrapper = mountEdit();

        await saveButton(wrapper).trigger('click');
        await flushPromises();
        await nextTick();

        expect(document.body.querySelector('[data-testid="structure-impact-changed"]')?.textContent).toContain('mudaram desde');
    });
});
