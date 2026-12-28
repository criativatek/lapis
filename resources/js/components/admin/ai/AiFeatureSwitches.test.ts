import { router } from '@inertiajs/vue3';
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import AiFeatureSwitches from './AiFeatureSwitches.vue';

vi.mock('@inertiajs/vue3', () => ({ router: { put: vi.fn() } }));

const features = [
    {
        value: 'help_answer',
        label: 'Resposta do Assistente',
        capability: 'help_assistant',
        on: false,
        locked: false,
        lock_reason: null,
    },
    {
        value: 'followup_synthesis',
        label: 'Síntese',
        capability: 'ai_followup',
        on: true,
        locked: false,
        lock_reason: null,
    },
    {
        value: 'evidence_description_rewrite',
        label: 'Registos',
        capability: 'ai_reports',
        on: false,
        locked: true,
        lock_reason: 'Bloqueada nesta fase.',
    },
];

function panel(engineOff = false) {
    return mount(AiFeatureSwitches, {
        props: { features, engineOff, quotas: { ai_followup: { user_daily: 0 } } },
    });
}

describe('AiFeatureSwitches', () => {
    it('offers no button for a locked feature and says why', () => {
        const rows = panel().findAll('li');

        expect(rows[2].find('button').exists()).toBe(false);
        expect(rows[2].text()).toContain('Bloqueada nesta fase.');
    });

    it('switches one feature on only after confirming that it reaches every organization', async () => {
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true);

        await panel().findAll('li')[0].find('button').trigger('click');

        expect(confirm).toHaveBeenCalledWith(expect.stringContaining('todas as organizações'));
        expect(router.put).toHaveBeenCalledWith('/admin/ai/features/help_answer', { enabled: true }, expect.anything());
    });

    it('does not switch on without the confirmation, and switches off with one click', async () => {
        vi.mocked(router.put).mockClear();
        vi.spyOn(window, 'confirm').mockReturnValue(false);

        await panel().findAll('li')[0].find('button').trigger('click');
        expect(router.put).not.toHaveBeenCalled();

        await panel().findAll('li')[1].find('button').trigger('click');
        expect(router.put).toHaveBeenCalledWith(
            '/admin/ai/features/followup_synthesis',
            { enabled: false },
            expect.anything(),
        );
    });

    it('says that a switched on feature does nothing while the engine is off', () => {
        expect(panel(true).findAll('li')[1].text()).toContain('Ligada (sem efeito: IA desativada)');
    });

    it('warns when a zero limit keeps a feature closed', () => {
        expect(panel().findAll('li')[1].text()).toContain(
            'limite desta área está a 0',
        );
    });
});
