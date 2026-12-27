import { enableAutoUnmount, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick, reactive } from 'vue';
import InstrumentForm from './InstrumentForm.vue';

enableAutoUnmount(afterEach);
afterEach(() => vi.restoreAllMocks());

const inertia = vi.hoisted(() => ({ payload: null as { items: { ulid?: string; code: string; points_possible: number; label: string }[] } | null }));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            transform(callback: (value: Record<string, unknown>) => Record<string, unknown>) {
                inertia.payload = callback(form) as never;

                return form;
            },
            submit: vi.fn(),
            defaults: vi.fn(),
        });

        return form;
    },
    router: { on: () => vi.fn() },
    usePage: () => ({ props: { auth: { user: { id: 1 }, organization: { ulid: 'org' } } } }),
}));

const removedLabel = 'Beta — versão 1 do perfil; fora do cálculo do período';
const otherRemovedLabel = 'Delta — versão 1 do perfil; fora do cálculo do período';

function item(ulid: string, code: string, points: number, domainId: number) {
    return { ulid, group_index: 0, code, label: '', criterion_note: '', points_possible: points, is_bonus: false, has_scores: true, domains: [{ domain_id: domainId, allocation_percent: 100 }] };
}

function mountEdit(items = [item('a', 'Q1', 70, 7), item('b', 'Q2', 30, 9)]) {
    return mount(InstrumentForm, {
        // Ligado ao documento: só assim o clique numa caixa dispara o «change».
        attachTo: document.body,
        props: {
            schoolClass: { ulid: 'class-a', label: '7.º A' },
            periods: [{ id: 3, label: '1.º período' }],
            types: [{ id: 5, label: 'Teste', default_purpose: 'summative' }],
            domains: [
                { id: 7, label: 'Alfa' },
                { id: 9, label: removedLabel, name: 'Beta', removed: true },
                { id: 11, label: otherRemovedLabel, name: 'Delta', removed: true },
            ],
            submitUrl: '/instruments/x',
            method: 'put' as const,
            initial: {
                title: 'P1',
                custom_instrument_type_name: '',
                submission_intent: 'save' as const,
                academic_period_id: 3,
                instrument_type_id: 5,
                applied_on: '2026-10-01',
                purpose: 'summative',
                counts_toward_classification: true,
                total_points: 100,
                allow_bonus: false,
                groups: [{ ulid: 'g', label: null }],
                items,
            },
        },
    });
}

function domainBox(wrapper: ReturnType<typeof mountEdit>, label: string) {
    return wrapper.findAll('label').find((candidate) => candidate.text() === label)!.get('input[type="checkbox"]');
}

const sectionOf = (wrapper: ReturnType<typeof mountEdit>, label: string) =>
    wrapper.findAll('section').find((section) => section.find('h3').exists() && section.get('h3').text() === label);

describe('InstrumentForm com um domínio retirado do perfil', () => {
    it('não oferece «+ Questão» no domínio retirado', () => {
        const wrapper = mountEdit();
        const addsQuestion = (label: string) => sectionOf(wrapper, label)!.findAll('button').some((button) => button.text() === 'Questão');

        expect(addsQuestion('Alfa')).toBe(true);
        expect(addsQuestion(removedLabel)).toBe(false);
    });

    it('recusada a confirmação, o domínio fica marcado com as suas questões', async () => {
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const wrapper = mountEdit();

        await domainBox(wrapper, removedLabel).trigger('click');
        await sectionOf(wrapper, removedLabel)!.findAll('button').find((button) => button.text() === 'Remover domínio')!.trigger('click');
        await nextTick();

        expect(confirm).toHaveBeenCalledTimes(2);
        expect(confirm.mock.calls[0][0]).toContain('"Beta" saiu do perfil.');
        expect((domainBox(wrapper, removedLabel).element as HTMLInputElement).checked).toBe(true);
        expect(sectionOf(wrapper, removedLabel)).toBeDefined();
    });

    it('com dois domínios retirados, tirar ambos não duplica questões e nenhum volta a marcar-se', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        const wrapper = mountEdit([item('a', 'Q1', 50, 7), item('b', 'Q2', 30, 9), item('c', 'Q3', 20, 11)]);

        await domainBox(wrapper, removedLabel).trigger('click');
        await nextTick();
        await domainBox(wrapper, otherRemovedLabel).trigger('click');
        await nextTick();

        expect(domainBox(wrapper, removedLabel).attributes('disabled')).toBeDefined();
        expect(domainBox(wrapper, otherRemovedLabel).attributes('disabled')).toBeDefined();

        await wrapper.get('form').trigger('submit');

        expect(inertia.payload!.items.map(({ ulid, code, points_possible }) => ({ ulid, code, points_possible }))).toEqual([
            { ulid: 'a', code: 'Q1', points_possible: 100 },
        ]);
    });



    it('no modo avançado não se desmarca enquanto houver questões nele', async () => {
        const wrapper = mountEdit();

        await wrapper.findAll('button').find((button) => button.text().includes('Usar criação avançada'))!.trigger('click');

        expect(domainBox(wrapper, removedLabel).attributes('disabled')).toBeDefined();
        expect(domainBox(wrapper, 'Alfa').attributes('disabled')).toBeUndefined();
    });
});
