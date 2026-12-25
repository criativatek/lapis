import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { nextTick } from 'vue';
import type { StructureImpact } from './StructureImpactDialog.vue';
import StructureImpactDialog from './StructureImpactDialog.vue';

const impact: StructureImpact = {
    rows: [
        {
            name: 'Aluno Exemplo',
            class_number: 3,
            cells: [
                { reading: 'Neste elemento', domain: null, before: '70%', after: '75%', decision_kept: false },
                { reading: '1.º Semestre — período', domain: null, before: '3 — Suficiente (68,2%)', after: '3 — Suficiente (69%)', decision_kept: true },
                { reading: '1.º Semestre — período', domain: 'Leitura', before: '60%', after: '80%', decision_kept: true },
            ],
        },
    ],
    affected_enrollment_count: 1,
    changed_result_count: 2,
    moments: ['Intercalar'],
    fingerprint: 'f'.repeat(64),
};

afterEach(() => {
    document.body.innerHTML = '';
});

describe('StructureImpactDialog (R7)', () => {
    it('mostra, antes de guardar, quem muda, de quê para quê, e o que não muda', async () => {
        const wrapper = mount(StructureImpactDialog, { props: { open: true, impact }, attachTo: document.body });
        await nextTick();

        const text = document.body.textContent ?? '';
        expect(text).toContain('Ainda nada foi guardado');
        expect(text).toContain('Muda o resultado de 1 aluno.');
        expect(text).toContain('Aluno Exemplo');
        expect(text).toContain('70%');
        expect(text).toContain('75%');
        expect(text).toContain('a decisão já confirmada mantém-se');
        expect(document.body.querySelector('[data-testid="structure-impact-moments"]')?.textContent).toContain('«Intercalar»');
        wrapper.unmount();
    });

    it('mostra o que muda em cada domínio', async () => {
        const wrapper = mount(StructureImpactDialog, { props: { open: true, impact }, attachTo: document.body });
        await nextTick();

        expect(document.body.querySelector('[data-testid="structure-impact-domain"]')?.textContent).toContain('Domínio: Leitura');
        expect(document.body.querySelector('[data-testid="structure-impact-changed"]')).toBeNull();
        wrapper.unmount();
    });

    it('diz quando os resultados mudaram desde o impacto mostrado', async () => {
        const notice = 'Os resultados mudaram desde que o impacto foi mostrado. Reveja o novo impacto antes de guardar.';
        const wrapper = mount(StructureImpactDialog, { props: { open: true, impact: { ...impact, changed_since_shown: true, notice } }, attachTo: document.body });
        await nextTick();

        expect(document.body.querySelector('[data-testid="structure-impact-changed"]')?.textContent).toContain('mudaram desde');
        wrapper.unmount();
    });

    it('confirmar devolve a impressão digital do impacto mostrado', async () => {
        const wrapper = mount(StructureImpactDialog, { props: { open: true, impact }, attachTo: document.body });
        await nextTick();

        (document.body.querySelector('[data-testid="structure-impact-confirm"]') as HTMLButtonElement).click();

        expect(wrapper.emitted('confirm')).toEqual([['f'.repeat(64)]]);
        wrapper.unmount();
    });
});
