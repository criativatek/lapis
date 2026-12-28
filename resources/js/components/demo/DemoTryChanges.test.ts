import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { DemoSheet } from '@/lib/demo';
import type { DemoEditor, DemoRecalculationBody, DemoRecalculationResult, DemoSend } from '@/lib/demoRecalculation';
import snapshot from '../../../demo/portugues-7.v1.snapshot.json';
import DemoTryChanges from './DemoTryChanges.vue';

const editor: DemoEditor = {
    scenario: 'portugues-7',
    maxChanges: 3,
    instruments: [
        {
            key: 'opin',
            title: 'Texto de opinião',
            applied_on: '2026-12-03',
            items: [
                { code: 'E1', label: 'Texto de opinião', points: 20, bonus: false },
                { code: 'B1', label: 'Apresentação cuidada (bónus)', points: 2, bonus: true },
            ],
        },
    ],
    cells: { opin: { s1: { E1: 15, B1: 1 } } },
    weights: { ORALIDADE: '20', LEITURA: '25', EDUCACAOLITERARIA: '20', ESCRITA: '20', GRAMATICA: '15' },
};

const sheet = snapshot.sheet as unknown as DemoSheet;

function recalculated(): DemoRecalculationResult {
    const students = sheet.students.map((student, index) =>
        index === 0 ? { ...student, overall: { ...student.overall, normalized_value: '99.000000', scale_level_code: '5', scale_level_label: 'Muito bom' } } : student,
    );

    return { sheet: { ...sheet, students }, instruments: [], domains: snapshot.domains, analysis: { global: {} as never, domains: {} }, changes: 1 };
}

function mountWith(send: (body: DemoRecalculationBody, signal: AbortSignal) => Promise<DemoRecalculationResult>) {
    return mount(DemoTryChanges, {
        props: { editor, students: snapshot.students, domains: snapshot.domains, canonical: sheet, send, delayMs: 300 },
        attachTo: document.body,
    });
}

describe('DemoTryChanges — «Experimente alterar»', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => {
        vi.useRealTimers();
        document.body.innerHTML = '';
    });

    it('depois de recalcular mostra o atalho para a pauta, só onde há sheetHref', async () => {
        const send = vi.fn<DemoSend>(async () => recalculated());
        const wrapper = mountWith(send);
        await wrapper.setProps({ sheetHref: '#demo-sheet-title' });
        expect(wrapper.find('[data-testid="demo-jump-sheet"]').exists()).toBe(false);

        await wrapper.find('[data-testid="demo-try-apply"]').trigger('click');
        await flushPromises();
        expect(wrapper.get('[data-testid="demo-jump-sheet"]').attributes('href')).toBe('#demo-sheet-title');

        await wrapper.setProps({ sheetHref: undefined });
        expect(wrapper.find('[data-testid="demo-jump-sheet"]').exists()).toBe(false);
    });

    it('escrever não recalcula; sair do campo (blur) recalcula depois da pausa', async () => {
        const send = vi.fn<DemoSend>(async () => recalculated());
        const wrapper = mountWith(send);
        const points = wrapper.find('[data-testid="demo-try-points-E1"]');

        await points.setValue('1');
        await points.setValue('18');
        await points.setValue('18,5');
        await vi.advanceTimersByTimeAsync(1000);
        expect(send).not.toHaveBeenCalled();

        await points.trigger('blur');
        await vi.advanceTimersByTimeAsync(299);
        expect(send).not.toHaveBeenCalled();
        await vi.advanceTimersByTimeAsync(1);
        await flushPromises();

        expect(send).toHaveBeenCalledTimes(1);
        expect(send.mock.calls[0]?.[0]).toEqual({
            scenario: 'portugues-7',
            cells: [{ instrument: 'opin', student: 's1', item: 'E1', state: 'assessed', points: 18.5 }],
        });
        expect(wrapper.emitted('result')?.at(-1)?.[0]).toMatchObject({ changes: 1 });
        expect(wrapper.find('[data-testid="demo-try-status"]').text()).toBe('Recalculado com as alterações.');
        expect(wrapper.find('[data-testid="demo-try-comparison"]').text()).toContain('nível 5');
    });

    it('Enter conclui a alteração; um valor acima da cotação fica no campo, assinalado, sem pedido', async () => {
        const send = vi.fn<DemoSend>(async () => recalculated());
        const wrapper = mountWith(send);
        const points = wrapper.find('[data-testid="demo-try-points-E1"]');

        await points.setValue('25');
        await points.trigger('keydown', { key: 'Enter' });
        await vi.advanceTimersByTimeAsync(1000);
        expect(send).not.toHaveBeenCalled();
        expect(points.attributes('aria-invalid')).toBe('true');
        expect(wrapper.text()).toContain('Indique um valor entre 0 e 20');

        await points.setValue('20');
        await points.trigger('keydown', { key: 'Enter' });
        await vi.advanceTimersByTimeAsync(300);
        expect(send).toHaveBeenCalledTimes(1);
    });

    it('escolher um estado conclui a alteração e não leva pontos', async () => {
        const send = vi.fn<DemoSend>(async () => recalculated());
        const wrapper = mountWith(send);

        await wrapper.find('[data-testid="demo-try-state-B1"]').setValue('not_applicable');
        await vi.advanceTimersByTimeAsync(300);

        expect(send.mock.calls[0]?.[0]?.cells).toEqual([{ instrument: 'opin', student: 's1', item: 'B1', state: 'not_applicable' }]);
        expect(wrapper.find('[data-testid="demo-try-points-B1"]').attributes('disabled')).toBeDefined();
    });

    it('voltar ao valor do exemplo retira a alteração da contagem', async () => {
        const wrapper = mountWith(vi.fn<DemoSend>(async () => recalculated()));
        const points = wrapper.find('[data-testid="demo-try-points-E1"]');

        await points.setValue('10');
        await points.trigger('blur');
        expect(wrapper.find('[data-testid="demo-try-count"]').text()).toContain('1 alteração');

        await points.setValue('15');
        await points.trigger('blur');
        expect(wrapper.find('[data-testid="demo-try-count"]').text()).toContain('0 alterações');
    });

    it('ponderações que não somam 100 não chegam ao servidor', async () => {
        const send = vi.fn<DemoSend>(async () => recalculated());
        const wrapper = mountWith(send);
        const weight = wrapper.find('[data-testid="demo-try-weight-GRAMATICA"]');

        await weight.setValue('20');
        await weight.trigger('blur');
        await vi.advanceTimersByTimeAsync(1000);

        expect(send).not.toHaveBeenCalled();
        expect(wrapper.find('[data-testid="demo-try-weights-total"]').text()).toContain('Soma: 105 %');

        await wrapper.find('[data-testid="demo-try-weight-LEITURA"]').setValue('20');
        await wrapper.find('[data-testid="demo-try-weight-LEITURA"]').trigger('blur');
        await vi.advanceTimersByTimeAsync(300);

        expect(send).toHaveBeenCalledTimes(1);
        expect(send.mock.calls[0]?.[0]?.weights).toEqual({ ORALIDADE: 20, LEITURA: 20, EDUCACAOLITERARIA: 20, ESCRITA: 20, GRAMATICA: 20 });
    });

    it('descarta uma resposta antiga: alterações sucessivas nunca mostram um resultado desatualizado', async () => {
        const resolvers: ((value: DemoRecalculationResult) => void)[] = [];
        const send = vi.fn(() => new Promise<DemoRecalculationResult>((resolve) => resolvers.push(resolve)));
        const wrapper = mountWith(send);

        await wrapper.find('[data-testid="demo-try-points-E1"]').setValue('10');
        await wrapper.find('[data-testid="demo-try-apply"]').trigger('click');
        await wrapper.find('[data-testid="demo-try-points-E1"]').setValue('12');
        await wrapper.find('[data-testid="demo-try-points-E1"]').trigger('blur');
        await wrapper.find('[data-testid="demo-try-apply"]').trigger('click');
        expect(send).toHaveBeenCalledTimes(2);

        const newer = recalculated();
        resolvers[1](newer);
        await flushPromises();
        resolvers[0]({ ...recalculated(), changes: 99 });
        await flushPromises();

        const results = wrapper.emitted('result') ?? [];
        expect(results).toHaveLength(1);
        expect(results[0][0]).toBe(newer);
    });

    it('«Repor o exemplo» limpa as alterações, cancela o que estava pendente e devolve a pauta original', async () => {
        let resolveLate: (value: DemoRecalculationResult) => void = () => {};
        const send = vi.fn()
            .mockImplementationOnce(async () => recalculated())
            .mockImplementationOnce(() => new Promise<DemoRecalculationResult>((resolve) => (resolveLate = resolve)));
        const wrapper = mountWith(send);
        const points = wrapper.find('[data-testid="demo-try-points-E1"]');

        await points.setValue('10');
        await points.trigger('blur');
        await vi.advanceTimersByTimeAsync(300);
        await flushPromises();
        expect(wrapper.find('[data-testid="demo-try-result"]').exists()).toBe(true);

        await points.setValue('11');
        await points.trigger('blur');
        await vi.advanceTimersByTimeAsync(300);
        await wrapper.find('[data-testid="demo-try-reset"]').trigger('click');
        resolveLate(recalculated());
        await flushPromises();
        await vi.advanceTimersByTimeAsync(1000);

        expect(wrapper.emitted('result')?.at(-1)?.[0]).toBeNull();
        expect(wrapper.find('[data-testid="demo-try-result"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="demo-try-count"]').text()).toContain('0 alterações');
        expect((wrapper.find('[data-testid="demo-try-points-E1"]').element as HTMLInputElement).value).toBe('15');
        expect(wrapper.find('[data-testid="demo-try-status"]').text()).toBe('O exemplo foi reposto.');
    });

    it('não passa do número máximo de alterações', async () => {
        const send = vi.fn<DemoSend>(async () => recalculated());
        const wrapper = mountWith(send);

        // No editor de teste, os n.os 2 a 5 têm o texto por registar: passam a «Avaliado».
        for (const student of ['s2', 's3', 's4', 's5']) {
            await wrapper.find('[data-testid="demo-try-student"]').setValue(student);
            await wrapper.find('[data-testid="demo-try-state-E1"]').setValue('assessed');
        }

        expect(wrapper.find('[data-testid="demo-try-status"]').text()).toContain('No máximo 3 alterações');
        expect(wrapper.find('[data-testid="demo-try-count"]').text()).toContain('3 alterações');
        // A escolha recusada volta ao estado do exemplo.
        expect((wrapper.find('[data-testid="demo-try-state-E1"]').element as HTMLSelectElement).value).toBe('pending');

        await vi.advanceTimersByTimeAsync(1000);
        expect(send).toHaveBeenCalledTimes(1);
        expect(send.mock.calls[0]?.[0]?.cells).toHaveLength(3);
    });

    it('acessibilidade: cada campo tem rótulo, o estado é anunciado e os botões têm alvo de toque', () => {
        const wrapper = mountWith(vi.fn<DemoSend>(async () => recalculated()));

        for (const field of wrapper.findAll('input, select')) {
            const id = field.attributes('id');
            expect(id).toBeTruthy();
            expect(wrapper.find(`label[for="${id}"]`).exists()).toBe(true);
        }

        expect(wrapper.find('[data-testid="demo-try-status"]').attributes('role')).toBe('status');
        expect(wrapper.find('[data-testid="demo-try-status"]').attributes('aria-live')).toBe('polite');

        for (const button of wrapper.findAll('button')) {
            expect(button.classes()).toContain('min-h-11');
        }

        expect(wrapper.findAll('fieldset legend').map((legend) => legend.text())).toEqual(['Classificações de um elemento', 'Ponderações dos domínios']);
    });
});
