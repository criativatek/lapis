import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import type { AdaptationExceptionRecord, AdaptationExceptions } from '@/lib/assessmentAdaptations';
import AdaptationExceptionsPanel from './AdaptationExceptionsPanel.vue';

const put = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({ router: { put } }));

const record = (overrides: Partial<AdaptationExceptionRecord> = {}): AdaptationExceptionRecord => ({
    enrollment_ulid: 'enr-1',
    number: 4,
    name: 'Bruno',
    label: 'Tempo suplementar',
    measure: 'm-1',
    code: 'extra_time',
    in_force: true,
    exception: null,
    ...overrides,
});

const payload = (overrides: Partial<AdaptationExceptions> = {}): AdaptationExceptions => ({ element: 'el-1', can_write: true, can_add: true, records: [record()], ...overrides });

const exception = { outcome: 'not_applied', outcome_label: 'Não foi aplicada', note: 'Faltou a sala.', lock_version: 2 };

function inBody(testid: string): HTMLElement {
    return document.body.querySelector(`[data-testid="${testid}"]`) as HTMLElement;
}

describe('AdaptationExceptionsPanel', () => {
    beforeEach(() => put.mockReset());
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('says nothing about the application when there is no record', () => {
        const wrapper = mount(AdaptationExceptionsPanel, { props: { exceptions: payload() } });

        expect(wrapper.text()).toBe('Registar uma exceção à aplicação');
        expect(mount(AdaptationExceptionsPanel, { props: { exceptions: payload({ can_write: false, can_add: false, records: [] }) } }).text()).toBe('');
        // Antes do dia do elemento também não há nada a registar.
        expect(mount(AdaptationExceptionsPanel, { props: { exceptions: payload({ can_add: false }) } }).text()).toBe('');
    });

    it('registers one exception and only asks the server for the adaptations again', async () => {
        const wrapper = mount(AdaptationExceptionsPanel, { attachTo: document.body, props: { exceptions: payload() } });
        await wrapper.get('[data-testid="exception-add"]').trigger('click');
        await nextTick();

        expect((inBody('exception-save') as HTMLButtonElement).disabled).toBe(true);
        expect(document.body.textContent).toContain('Sem registo, nada se diz sobre a aplicação da adaptação.');
        inBody('exception-not_applied').click();
        await nextTick();
        inBody('exception-save').closest('form')!.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));

        expect(put).toHaveBeenCalledOnce();
        expect(put.mock.calls[0][0]).toBe('/instruments/el-1/students/enr-1/adaptation-exception');
        expect(put.mock.calls[0][1]).toEqual({ measure: 'm-1', code: 'extra_time', outcome: 'not_applied', note: '', lock_version: 0 });
        expect(put.mock.calls[0][2]).toMatchObject({ preserveState: true, preserveScroll: true, only: ['assessmentAdaptations'] });
        wrapper.unmount();
    });

    it('shows the registered one and lets it be withdrawn with the version it was read in', async () => {
        const wrapper = mount(AdaptationExceptionsPanel, { attachTo: document.body, props: { exceptions: payload({ can_add: false, records: [record({ exception, in_force: false })] }) } });

        expect(wrapper.get('[data-testid="adaptation-exception"]').text()).toContain('n.º 4 Bruno · Tempo suplementar — Não foi aplicada: Faltou a sala.');
        expect(wrapper.text()).toContain('A medida já não está em vigor à data deste elemento.');
        await wrapper.get('[data-testid="adaptation-exception"] button').trigger('click');
        await nextTick();
        inBody('exception-remove').click();
        expect(put.mock.calls[0][1]).toEqual({ measure: 'm-1', code: 'extra_time', outcome: null, note: null, lock_version: 2 });
        wrapper.unmount();
    });

    it('gives who only reads no action', () => {
        const wrapper = mount(AdaptationExceptionsPanel, { props: { exceptions: payload({ can_write: false, can_add: false, records: [record({ exception })] }) } });

        expect(wrapper.findAll('button')).toHaveLength(0);
        expect(wrapper.text()).toContain('Não foi aplicada');
    });
});
