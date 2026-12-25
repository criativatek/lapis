import { mount } from '@vue/test-utils';
import { beforeAll, describe, expect, it, vi } from 'vitest';
import StatChart from '@/components/charts/StatChart.vue';
import { chartGroups, dayNumber, goalChart } from '@/lib/goalTimeline';
import type { PreviousInTime, Segment } from '@/lib/goalTimeline';
import type { GoalIndicator, GoalObservation } from '@/lib/studentGoals';
import GoalTimeline from './GoalTimeline.vue';

/** «Ao longo do tempo» (EE11): só o que foi registado, nas datas em que foi registado. */
const percentage: GoalIndicator = { type: 'percentage', label: 'Percentagem', unit: null, target: '80', target_label: '80 %' };
const narrative: GoalIndicator = { type: 'narrative', label: 'Sem indicador (narrativa)', unit: null, target: null, target_label: null };

function observation(ulid: string, on: string, value: string | null = null, overrides: Partial<GoalObservation> = {}): GoalObservation {
    return {
        ulid, observed_on: on, value, value_label: value === null ? null : `${value} %`, scale_level: null, scale_label: null,
        autonomy_level: 'occasional_support', autonomy_label: 'Apoio pontual', performance: null, performance_label: null,
        note: 'NOTA', author: 'Docente Fictício', is_own: true, can_remove: true, session_on: null, ...overrides,
    };
}

const three = [observation('c', '2026-11-30', '62,5'), observation('b', '2026-10-02', '50'), observation('a', '2026-10-01', '40')];

type Dataset = { data: { x: number; y: number }[]; showLine: boolean; pointRadius: number };
const datasets = (config: unknown): Dataset[] => (config as { data: { datasets: Dataset[] } }).data.datasets;

function render(observations: GoalObservation[], indicator = percentage, previous: PreviousInTime | null = null) {
    return mount(GoalTimeline, { props: { goal: { starts_on: '2026-09-20', indicator, observations }, previous }, global: { stubs: { StatChart: true } } });
}

beforeAll(() => {
    vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(null);
});

describe('GoalTimeline', () => {
    it('only appears from three observations on', () => {
        expect(render(three.slice(0, 2)).find('[data-testid="goal-timeline"]').exists()).toBe(false);
        expect(render(three).find('[data-testid="goal-timeline"]').exists()).toBe(true);
    });

    it('reads one line per observation, oldest first, with the three readings apart and the absent ones said', () => {
        const rows = render(three).findAll('[data-testid="goal-timeline-current"] tr');

        expect(rows.map((row) => row.get('th').text())).toEqual(['01/10/2026', '02/10/2026', '30/11/2026']);
        expect(rows[2].findAll('td').map((cell) => cell.text())).toEqual(['62,5 %', 'Apoio pontual', '—sem registo']);
    });

    it('puts unconnected points on the real dates, with the target and no trend, average or progress', () => {
        const { config } = goalChart([{ key: 'current', indicator: percentage, observations: [...three].reverse() }], '2026-09-20');
        const [points, target, ...others] = datasets(config);

        expect(others).toEqual([]);
        expect(points.showLine).toBe(false);
        expect(points.data.map((point) => point.y)).toEqual([40, 50, 62.5]);
        expect(points.data[1].x - points.data[0].x).toBe(1);
        expect(points.data[2].x - points.data[1].x).toBe(59);
        expect(target.data.map((point) => point.y)).toEqual([80, 80]);
        expect(target.pointRadius).toBe(0);
        expect(render(three).text()).not.toMatch(/média|tendência|progresso|evolu/i);
    });

    it.each(['narrative', 'qualitative_scale', 'autonomy_level'])('never draws a chart for a %s indicator', (type) => {
        const wrapper = render(three.map((row) => ({ ...row, value: null, value_label: null })), { ...narrative, type });

        expect(wrapper.find('[data-testid="goal-timeline-chart"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="goal-timeline-table"]').exists()).toBe(true);
    });

    it('draws no point where an observation has no value, instead of a zero', () => {
        const { config } = goalChart([{ key: 'current', indicator: percentage, observations: [three[2], observation('x', '2026-10-15'), three[0]] }], null);

        expect(datasets(config)[0].data).toHaveLength(2);
    });

    it('shows the previous goal too, apart, with the date this one started, on one chart when they measure the same', () => {
        const wrapper = render([three[2]], percentage, { indicator: { ...percentage, target: '60', target_label: '60 %' }, observations: [observation('p1', '2026-03-01', '10'), observation('p2', '2026-04-01', '20')] });

        expect(wrapper.get('[data-testid="goal-timeline-previous"]').text()).toContain('Objetivo anterior');
        expect(wrapper.get('[data-testid="goal-timeline-current"]').text()).toContain('Este objetivo, desde 20/09/2026');
        expect(wrapper.findAll('[data-testid="goal-timeline-chart"]')).toHaveLength(1);

        const lines = datasets(wrapper.getComponent(StatChart).props('config')).filter((set) => set.showLine);
        const mark = lines.at(-1)!;
        expect(mark.data.map((point) => point.x)).toEqual([dayNumber('2026-09-20'), dayNumber('2026-09-20')]);
        // Cada alvo só vale no tempo do seu objetivo.
        expect(lines[0].data[1].x).toBe(dayNumber('2026-09-20'));
        expect(lines[1].data[0].x).toBe(dayNumber('2026-09-20'));
    });

    it('never shares an axis between indicators of different kinds or units', () => {
        const segment = (key: Segment['key'], indicator: GoalIndicator): Segment => ({ key, indicator, observations: three });
        const frequency = { ...percentage, type: 'frequency', unit: 'por sessão' };

        expect(chartGroups([segment('previous', frequency), segment('current', percentage)])).toHaveLength(2);
        expect(chartGroups([segment('previous', frequency), segment('current', { ...frequency, unit: 'por semana' })])).toHaveLength(2);
        expect(chartGroups([segment('previous', frequency), segment('current', frequency)])).toHaveLength(1);
        expect(chartGroups([segment('previous', narrative), segment('current', percentage)]).map((group) => group[0].key)).toEqual(['current']);
    });

    it('says the same in words to who cannot see the chart', () => {
        const chart = render(three).getComponent(StatChart);

        expect(chart.props('summary')).toBe('Percentagem: 3 valores nas datas das observações; alvo 80 %');
        expect(chart.props('rows')).toEqual([['01/10/2026', '40 %'], ['02/10/2026', '50 %'], ['30/11/2026', '62,5 %']]);
    });
});
