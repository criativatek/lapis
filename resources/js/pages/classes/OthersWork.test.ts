import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import OthersWork from './OthersWork.vue';

const get = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<div><slot /></div>' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { get: (...args: unknown[]) => get(...args) },
}));

function emptyWork() {
    return {
        interval: { from: '2027-01-11', to: '2027-01-20' },
        authors: {} as Record<string, string | null>,
        lessons: [],
        instruments: [],
        classifications: [],
        moments: [],
        records: [],
        measures: [],
        reports: [],
        characterisation: { class: [], students: [] },
    };
}

function mountPage(overrides: Record<string, unknown> = {}, work: Record<string, unknown> = {}) {
    return mount(OthersWork, {
        props: {
            schoolClass: { ulid: '01JCLASS', label: '8.º B', subject: 'Matemática', academic_year: '2026/2027' },
            isTitular: true,
            today: '2027-01-25',
            substitutions: [{ ulid: '01JSUB', name: 'Sílvio Substituto', from: '2027-01-11', to: '2027-01-20', current: false }],
            selected: { substitution: '01JSUB', from: '2027-01-11', to: '2027-01-20' },
            work: { ...emptyWork(), ...work },
            ...overrides,
        },
    });
}

afterEach(() => {
    get.mockReset();
});

describe('OthersWork', () => {
    it('diz «Enquanto esteve ausente» ao titular e «Trabalho de outros professores» aos outros', () => {
        expect(mountPage().text()).toContain('Enquanto esteve ausente');
        expect(mountPage({ isTitular: false }).text()).toContain('Trabalho de outros professores');
    });

    it('sem nada registado por outros, diz que está vazio', () => {
        const wrapper = mountPage();

        expect(wrapper.text()).toContain('Nada registado por outros professores neste intervalo');
        expect(wrapper.find('[data-test="others-work-lessons"]').exists()).toBe(false);
    });

    it('mostra cada aula com a data, o número, o estado e quem fez o quê', () => {
        const wrapper = mountPage(
            {},
            {
                authors: { '3': 'Sílvio Substituto', '4': null },
                lessons: [
                    {
                        ulid: '01JLESSON',
                        date: '2027-01-13',
                        number: '41',
                        context: null,
                        state: 'Lecionada',
                        acts: [
                            { label: 'Sumário', author_id: 3 },
                            { label: 'Assiduidade', author_id: 4 },
                        ],
                    },
                ],
            },
        );

        const block = wrapper.get('[data-test="others-work-lessons"]');
        expect(block.text()).toContain('13/01/2027 · Lição n.º 41');
        expect(block.text()).toContain('Lecionada');
        expect(block.text()).toContain('Sumário: Sílvio Substituto');
        // Uma conta encerrada não tem nome.
        expect(block.text()).toContain('Assiduidade: um professor que já não está na organização');
        expect(block.get('a').attributes('href')).toBe('/lessons/01JLESSON');
    });

    it('mostra os restantes blocos só quando têm alguma coisa', () => {
        const wrapper = mountPage(
            {},
            {
                authors: { '3': 'Sílvio Substituto' },
                instruments: [
                    { ulid: '01JINS', title: 'Ficha 3', type: 'Ficha', date: '2027-01-14', state: 'Concluído', cancelled: false, acts: [{ label: 'Criado', author_id: 3 }] },
                ],
                classifications: [{ period: '2.º Período', scope: 'Período', label: 'Confirmadas', count: 24, author_id: 3 }],
                records: [{ kind: 'Atraso', count: 1, author_id: 3 }],
                reports: [{ ulid: '01JREP', title: 'Relatório de janeiro', type: 'Relatório de turma', date: '2027-01-15', author_id: 3 }],
                characterisation: { class: [], students: [{ count: 2, author_id: 3 }] },
            },
        );

        expect(wrapper.get('[data-test="others-work-instruments"]').text()).toContain('Criado: Sílvio Substituto');
        expect(wrapper.get('[data-test="others-work-classifications"]').text()).toContain('confirmadas 24 classificações');
        expect(wrapper.get('[data-test="others-work-records"]').text()).toContain('Atraso: 1 registo');
        expect(wrapper.get('[data-test="others-work-reports"]').text()).toContain('finalizado a 15/01/2027');
        expect(wrapper.get('[data-test="others-work-characterisation"]').text()).toContain('Caracterização de 2 alunos alterada');
        expect(wrapper.find('[data-test="others-work-moments"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="others-work-measures"]').exists()).toBe(false);
    });

    it('um bloco que o plano não inclui (null) não aparece', () => {
        const wrapper = mountPage({}, { lessons: null, instruments: null });

        expect(wrapper.find('[data-test="others-work-lessons"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Nada registado');
    });

    it('escolher outra substituição pede essa substituição', async () => {
        const wrapper = mountPage({
            substitutions: [
                { ulid: '01JSUB', name: 'Sílvio Substituto', from: '2027-01-11', to: '2027-01-20', current: false },
                { ulid: '01JOLD', name: null, from: '2026-11-02', to: '2026-11-13', current: false },
            ],
        });

        const select = wrapper.get('[data-test="others-work-substitution"]');
        expect(select.text()).toContain('Substituição de Sílvio Substituto, de 11/01/2027 a 20/01/2027');
        expect(select.text()).toContain('Substituição de um professor que já não está na organização, de 02/11/2026 a 13/11/2026');

        await select.setValue('01JOLD');

        expect(get).toHaveBeenCalledWith('/classes/01JCLASS/trabalho-de-outros', { substituicao: '01JOLD' }, { preserveScroll: true });
    });

    it('um intervalo livre pede as duas datas', async () => {
        const wrapper = mountPage();

        await wrapper.get('[data-test="others-work-substitution"]').setValue('livre');
        expect(get).not.toHaveBeenCalled();

        const form = wrapper.get('[data-test="others-work-free"]');
        await form.get('#others-work-from').setValue('2027-01-01');
        await form.get('#others-work-to').setValue('2027-01-10');
        await form.trigger('submit');

        expect(get).toHaveBeenCalledWith('/classes/01JCLASS/trabalho-de-outros', { de: '2027-01-01', ate: '2027-01-10' }, { preserveScroll: true });
    });

    it('sem substituições, mostra logo o intervalo livre', () => {
        const wrapper = mountPage({ substitutions: [], selected: { substitution: null, from: '2026-12-26', to: '2027-01-25' } });

        expect(wrapper.find('[data-test="others-work-substitution"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="others-work-free"]').exists()).toBe(true);
    });
});
