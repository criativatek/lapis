import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { TimetableActivity } from '@/components/timetable/types';
import type { FreeCell } from '@/lib/weekGrid';
import { placementUrl, useActivityPlacement } from './useActivityPlacement';

const posted = vi.hoisted(() => [] as Array<{ url: string; data: Record<string, unknown> }>);
const toasts = vi.hoisted(() => [] as string[]);

vi.mock('@inertiajs/vue3', () => ({
    router: { post: (url: string, data: Record<string, unknown>) => posted.push({ url, data }) },
}));
vi.mock('vue-sonner', () => ({ toast: { error: (message: string) => toasts.push(message) } }));

const ACTIVITY = { ulid: 'act-1', title: 'Apoio', day_of_week: 2, starts_at: '10:00', ends_at: '10:45' } as TimetableActivity;

const cell = (overrides: Partial<FreeCell> = {}): FreeCell => ({ key: '4-11:00', weekday: 4, date: '2026-10-22', top: 660, bottom: 720, startsAt: '11:00', endsAt: '11:50', ...overrides });

function setup(weekStart = '2026-10-12') {
    let api!: ReturnType<typeof useActivityPlacement>;
    const wrapper = mount(
        defineComponent({
            setup() {
                api = useActivityPlacement({
                    endpoint: '/timetable-activities',
                    today: () => '2026-10-15',
                    weekStart: () => weekStart,
                    find: (key) => (key === 'activity-act-1' ? ACTIVITY : undefined),
                });

                return () => h('div');
            },
        }),
    );

    return { api, wrapper };
}

afterEach(() => {
    posted.length = 0;
    toasts.length = 0;
});

describe('placementUrl', () => {
    it('usa move/copy no Horário e mover/copiar na área do Acompanhamento', () => {
        expect(placementUrl('/timetable-activities', 'x', 'move')).toBe('/timetable-activities/x/move');
        expect(placementUrl('/timetable-activities', 'x', 'copy')).toBe('/timetable-activities/x/copy');
        expect(placementUrl('/acompanhamento/horarios/atividades', 'x', 'move')).toBe('/acompanhamento/horarios/atividades/x/mover');
        expect(placementUrl('/acompanhamento/horarios/atividades', 'x', 'copy')).toBe('/acompanhamento/horarios/atividades/x/copiar');
    });
});

describe('useActivityPlacement', () => {
    it('copiar + colar: cola com a duração da origem, a partir de hoje, e a cópia fica à espera de outra colagem', () => {
        const { api } = setup();

        api.pasteAt(cell());
        expect(posted).toHaveLength(0);

        api.copy(ACTIVITY);
        api.pasteAt(cell());
        // 45 minutos, e não os 50 que a célula propunha.
        expect(posted[0]).toEqual({
            url: '/timetable-activities/act-1/copy',
            data: { day_of_week: 4, starts_at: '11:00', ends_at: '11:45', effective_from: '2026-10-15' },
        });
        expect(api.clipboard.value).toEqual(ACTIVITY);
    });

    it('Esc e cancelar limpam a cópia', async () => {
        const { api, wrapper } = setup();

        api.copy(ACTIVITY);
        window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
        expect(api.clipboard.value).toBeNull();

        api.copy(ACTIVITY);
        api.cancel();
        expect(api.clipboard.value).toBeNull();
        wrapper.unmount();
    });

    it('soltar numa hora livre move-o; uma atividade desconhecida não faz nada', () => {
        const { api } = setup();

        api.dropAt(cell(), 'activity-act-1');
        expect(posted[0].url).toBe('/timetable-activities/act-1/move');
        expect(posted[0].data).toMatchObject({ day_of_week: 4, starts_at: '11:00', ends_at: '11:45' });

        api.dropAt(cell(), 'activity-other');
        expect(posted).toHaveLength(1);
    });

    it('a data de aplicação é hoje, ou o início de uma semana futura — nunca o passado', () => {
        expect(setup('2026-10-05').api.effectiveFrom()).toBe('2026-10-15');
        expect(setup('2026-10-12').api.effectiveFrom()).toBe('2026-10-15');
        expect(setup('2026-10-26').api.effectiveFrom()).toBe('2026-10-26');
    });

    it('uma hora que já não cabe no dia não chega ao servidor', () => {
        const { api } = setup();

        api.dropAt(cell({ startsAt: '23:30' }), 'activity-act-1');
        expect(posted).toHaveLength(0);
        expect(toasts).toHaveLength(1);
    });
});
