import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { h } from 'vue';
import type { GridDay } from '@/lib/weekGrid';
import WeekGrid from './WeekGrid.vue';

const NAMES = ['Segunda-feira', 'Terça-feira', 'Quarta-feira', 'Quinta-feira', 'Sexta-feira', 'Sábado', 'Domingo'];

function days(overrides: Record<number, Partial<GridDay>> = {}): GridDay[] {
    return NAMES.map((name, index) => ({ weekday: index + 1, date: `2026-10-${12 + index}`, name, label: `${name}, ${12 + index}/10`, items: [], ...overrides[index + 1] }));
}

function render(props: Record<string, unknown> = {}) {
    return mount(WeekGrid, {
        props: { days: days(), label: 'Horário semanal', canCreate: true, action: 'marcar apoio', ...props },
        slots: { item: ({ item }: { item: { key: string } }) => h('button', { 'data-item': item.key }, item.key) },
        attachTo: document.body,
    });
}

/** Um telemóvel: a consulta de largura responde «não». */
function narrowScreen(): void {
    vi.stubGlobal('matchMedia', (media: string) => ({ matches: false, media, addEventListener: () => {}, removeEventListener: () => {}, addListener: () => {}, removeListener: () => {} }));
}

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

describe('WeekGrid', () => {
    it('emits the day and the times of the chosen hour, with an accessible name', async () => {
        const wrapper = render({ duration: 45 });
        const cell = wrapper.get('[data-free-cell="2-10:00"]');

        expect(cell.attributes('aria-label')).toBe('Terça-feira, 10:00, livre — marcar apoio');
        await cell.trigger('click');
        expect(wrapper.emitted('free')?.[0]).toEqual([expect.objectContaining({ weekday: 2, date: '2026-10-13', startsAt: '10:00', endsAt: '10:45' })]);
    });

    it('is read-only without canCreate', () => {
        const wrapper = render({ canCreate: false, days: days({ 1: { items: [{ key: 'a', startsAt: '10:00', endsAt: '10:50' }] } }) });

        expect(wrapper.find('[data-free-cell]').exists()).toBe(false);
        expect(wrapper.find('[data-item="a"]').exists()).toBe(true);
    });

    it('draws overlapping blocks side by side', () => {
        const items = [{ key: 'a', startsAt: '10:00', endsAt: '10:50' }, { key: 'b', startsAt: '10:30', endsAt: '11:15' }];
        const blocks = render({ days: days({ 1: { items } }) }).findAll('[data-testid="grid-block"]');

        expect(blocks.map((block) => block.attributes('data-lanes'))).toEqual(['2', '2']);
        expect(blocks[0].attributes('style')).toContain('left: 0%');
        expect(blocks[1].attributes('style')).toContain('left: 50%');
    });

    it('has ONE tab stop for the free hours, and the arrows walk between them', async () => {
        const wrapper = render({ days: days({ 2: { closed: 'Dia não letivo.' }, 3: { isToday: true } }) });
        const stops = () => wrapper.findAll('[data-free-cell][tabindex="0"]').map((cell) => cell.attributes('data-free-cell'));

        // Começa no dia de hoje.
        expect(stops()).toEqual(['3-08:00']);

        const press = async (from: string, key: string) => {
            await wrapper.get(`[data-free-cell="${from}"]`).trigger('keydown', { key });
            await wrapper.vm.$nextTick();

            return (document.activeElement as HTMLElement).dataset.freeCell;
        };

        expect(await press('3-08:00', 'ArrowDown')).toBe('3-09:00');
        expect(stops()).toEqual(['3-09:00']);
        // O dia não letivo salta-se.
        expect(await press('3-09:00', 'ArrowLeft')).toBe('1-09:00');
        expect(await press('1-09:00', 'End')).toBe('1-17:00');
        expect(await press('1-17:00', 'ArrowRight')).toBe('3-17:00');
    });

    it('shows the weekend when it has something, or when asked', async () => {
        const wrapper = render();

        expect(wrapper.findAll('[data-testid="grid-day"]')).toHaveLength(5);
        await wrapper.get('[data-testid="toggle-weekend"]').trigger('click');
        expect(wrapper.findAll('[data-testid="grid-day"]')).toHaveLength(7);

        const saturday = render({ days: days({ 6: { items: [{ key: 's', startsAt: '10:00', endsAt: '10:50' }] } }) });
        expect(saturday.findAll('[data-testid="grid-day"]')).toHaveLength(6);
        expect(saturday.find('[data-testid="toggle-weekend"]').exists()).toBe(false);
    });

    it('shows one day at a time on a phone, starting today, with 44 px targets', async () => {
        narrowScreen();
        const wrapper = render({ days: days({ 4: { isToday: true } }) });

        expect(wrapper.findAll('[data-testid="grid-day"]')).toHaveLength(1);
        expect(wrapper.get('[data-testid="grid-day"]').attributes('aria-label')).toBe('Quinta-feira, 15/10');

        const picker = wrapper.get('[data-testid="day-picker"]');
        expect(picker.findAll('button[aria-pressed]').every((button) => button.classes().includes('min-h-11'))).toBe(true);
        await picker.findAll('button[aria-pressed]')[0].trigger('click');
        expect(wrapper.get('[data-testid="grid-day"]').attributes('aria-label')).toBe('Segunda-feira, 12/10');

        for (const cell of wrapper.findAll('[data-free-cell]')) {
            expect(parseFloat((cell.element as HTMLElement).style.height)).toBeGreaterThanOrEqual(44);
        }

        // A seta para o lado muda de dia.
        await wrapper.get('[data-free-cell="1-10:00"]').trigger('keydown', { key: 'ArrowRight' });
        await wrapper.vm.$nextTick();
        await wrapper.vm.$nextTick();
        expect((document.activeElement as HTMLElement).dataset.freeCell).toBe('2-10:00');
    });
});

describe('WeekGrid: arrastar (0.276.0)', () => {
    const items = [{ key: 'activity-a', startsAt: '10:00', endsAt: '10:50' }, { key: 'slot-b', startsAt: '12:00', endsAt: '12:50' }];

    function dragEvent(type: string): Event {
        const store: Record<string, string> = {};
        const event = new Event(type, { bubbles: true, cancelable: true });
        Object.assign(event, { dataTransfer: { setData: (key: string, value: string) => (store[key] = value), getData: (key: string) => store[key] ?? '', effectAllowed: '', dropEffect: '' } });

        return event;
    }

    it('só os blocos que a página autoriza se podem arrastar', () => {
        const wrapper = render({ days: days({ 1: { items } }), canDrag: (item: { key: string }) => item.key.startsWith('activity-') });
        const blocks = wrapper.findAll('[data-testid="grid-block"]');

        expect(blocks[0].attributes('draggable')).toBe('true');
        expect(blocks[1].attributes('draggable')).toBeUndefined();
        expect(render({ days: days({ 1: { items } }) }).findAll('[data-testid="grid-block"]')[0].attributes('draggable')).toBeUndefined();
    });

    it('soltar numa hora livre emite o bloco e a célula; sem arrastar, soltar não faz nada', async () => {
        const wrapper = render({ days: days({ 1: { items } }), canDrag: () => true });
        const cell = wrapper.get('[data-free-cell="3-09:00"]');

        await cell.element.dispatchEvent(dragEvent('drop'));
        expect(wrapper.emitted('drop')).toBeUndefined();

        wrapper.get('[data-testid="grid-block"]').element.dispatchEvent(dragEvent('dragstart'));
        await wrapper.vm.$nextTick();
        const over = dragEvent('dragover');
        cell.element.dispatchEvent(over);
        expect(over.defaultPrevented).toBe(true);

        cell.element.dispatchEvent(dragEvent('drop'));
        expect(wrapper.emitted('drop')?.[0]).toEqual([expect.objectContaining({ weekday: 3, startsAt: '09:00' }), 'activity-a']);
    });

    it('a hora livre continua a ser um botão que se escolhe com o teclado (a alternativa ao arrastar)', async () => {
        const wrapper = render({ days: days({ 1: { items } }), canDrag: () => true, action: 'colar aqui' });
        const cell = wrapper.get('[data-free-cell="3-09:00"]');

        expect(cell.element.tagName).toBe('BUTTON');
        expect(cell.attributes('aria-label')).toBe('Quarta-feira, 09:00, livre — colar aqui');
        await cell.trigger('click');
        expect(wrapper.emitted('free')).toHaveLength(1);
    });
});
