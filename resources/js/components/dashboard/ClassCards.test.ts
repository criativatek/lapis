import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import type { ClassCard, DashboardContext } from '@/lib/dashboard';
import ClassCards from './ClassCards.vue';

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Link: defineComponent({
            props: { href: { type: String, default: '' } },
            setup:
                (props, { slots, attrs }) =>
                () =>
                    h('a', { href: props.href, class: attrs.class, 'data-testid': attrs['data-testid'] }, slots.default?.()),
        }),
    };
});

const modules: DashboardContext['modules'] = { lessons: true, calendar: true, assessments: true, records: true, interventions: true, self_assessments: true };

const noPending = { summaries_missing: 0, classifications_proposed: 0, classifications_confirmed: 0, corrections: 0, alerts: 0, reviews: 0 };

function card(overrides: Partial<ClassCard> = {}): ClassCard {
    return {
        class: { ulid: 'c7a', label: '7.º A', subject: 'Português', tone: 'blue' },
        label: '7.º A',
        subject: 'Português',
        students: 26,
        role: 'owner',
        is_support_class: false,
        has_profile: true,
        can_choose_profile: false,
       
        next_lesson: null,
        instruments: { period_label: '1.º Período', total: 5, corrected: 3, in_correction: 1, applied: 0, to_apply: 1, drafts: 0 },
        records_in_period: 4,
        last_record_at: null,
        self_assessments: null,
        hrefs: { class: '/classes/c7a', assessments: '/assessments?turma=c7a', corrections: '/assessments?turma=c7a&status=in_correction', classifications: '/classes/c7a/classifications', records: '/records', reviews: '/classes/c7a/interventions?needs_review=1', summaries: '/lessons?view=turma&class=c7a' },
        pending: { ...noPending },
        ...overrides,
    };
}

function mountCards(cards: ClassCard[], extra: { modules?: DashboardContext['modules'] } = {}) {
    return mount(ClassCards, { props: { classes: cards, today: '2026-10-26', hasLessonsModule: true, modules, ...extra } });
}

describe('ClassCards — o cartão deixou de ser uma só ligação', () => {
    it('o título é a ligação para a turma e há ligações no rodapé, todas com alvo de toque de 44px', () => {
        const wrapper = mountCards([card()]);
        const article = wrapper.find('article');

        expect(article.element.closest('a')).toBeNull();
        expect(article.find('[data-testid="class-title-link"]').attributes('href')).toBe('/classes/c7a');
        const footer = article.find('nav').findAll('a');
        expect(footer.map((link) => link.text())).toEqual(['Grelhas', 'Registos', 'Turma']);
        expect(footer.map((link) => link.attributes('href'))).toEqual(['/assessments?turma=c7a', '/records', '/classes/c7a']);
        footer.forEach((link) => expect(link.classes()).toContain('min-h-11'));
        // Nenhuma ligação dentro de outra.
        expect(wrapper.findAll('a a')).toHaveLength(0);
    });

    it('já não mostra faltas nem medidas abertas, nem as três células', () => {
        const text = mountCards([card()]).text();

        expect(text).not.toContain('faltas');
        expect(text).not.toContain('medidas abertas');
        expect(mountCards([card()]).find('.grid-cols-3').exists()).toBe(false);
        expect(text).not.toContain('a corrigir');
    });

    it('o rodapé só tem «Grelhas» com o módulo de avaliação e fora dos grupos de apoio, e «Registos» com o módulo de registos', () => {
        const noAssess = mountCards([card()], { modules: { ...modules, assessments: false, records: false } });
        expect(noAssess.find('nav').findAll('a').map((link) => link.text())).toEqual(['Turma']);

        const support = mountCards([card({ is_support_class: true, instruments: null })]);
        expect(support.find('nav').findAll('a').map((link) => link.text())).toEqual(['Registos', 'Turma']);
    });
});

describe('ClassCards — etiqueta do tipo de turma', () => {
    it.each([
        ['owner', false, ['Titular']],
        ['co_teacher', false, ['Cotitular']],
        ['observer', false, ['Observador']],
        ['owner', true, ['Grupo de apoio']],
        ['observer', true, ['Grupo de apoio', 'Observador']],
    ] as const)('papel %s, grupo de apoio %s', (role, support, expected) => {
        const wrapper = mountCards([card({ role, is_support_class: support, instruments: null })]);

        expect(wrapper.findAll('[data-testid="class-tag"]').map((tag) => tag.text())).toEqual(expected);
    });
});

describe('ClassCards — por tratar', () => {
    it('cada pendência tem a contagem e uma ação ao lado, com os destinos da fila', () => {
        const wrapper = mountCards([card({ pending: { summaries_missing: 2, classifications_proposed: 1, classifications_confirmed: 3, corrections: 1, alerts: 2, reviews: 1 } })]);

        const rows = Object.fromEntries(wrapper.findAll('[data-testid^="pending-"]').map((row) => [row.attributes('data-testid'), { text: row.find('span').text(), link: row.find('a').exists() ? [row.find('a').text(), row.find('a').attributes('href')] : null }]));

        expect(rows['pending-corrections']).toEqual({ text: '1 elemento por corrigir', link: ['Corrigir', '/assessments?turma=c7a&status=in_correction'] });
        expect(rows['pending-reviews']).toEqual({ text: '1 medida a rever', link: ['Rever', '/classes/c7a/interventions?needs_review=1'] });
        expect(rows['pending-alerts']).toEqual({ text: '2 alertas de registos', link: ['Ver alertas', '/records'] });
        expect(rows['pending-summaries']).toEqual({ text: '2 sumários por registar', link: ['Registar', '/lessons?view=turma&class=c7a'] });
        expect(rows['pending-proposed']).toEqual({ text: '1 classificação por confirmar', link: ['Confirmar', '/classes/c7a/classifications'] });
        // «Por publicar» é só informação.
        expect(rows['pending-confirmed']).toEqual({ text: '3 classificações por publicar', link: null });
        expect(wrapper.find('[data-testid="class-nothing"]').exists()).toBe(false);
    });

    it('as correções por corrigir aparecem também com o módulo das aulas', () => {
        const wrapper = mountCards([card({ pending: { ...noPending, corrections: 2 } })]);

        expect(wrapper.find('[data-testid="pending-corrections"]').text()).toContain('2 elementos por corrigir');
    });

    it('sem pendências diz «Nada por tratar» e só o que se verificou nos módulos da conta', () => {
        const all = mountCards([card()]).find('[data-testid="class-nothing"]').text();
        expect(all).toBe('Nada por tratar: correções, medidas, alertas de registos, sumários e classificações verificados');

        const partial = mountCards([card()], { modules: { ...modules, assessments: false, lessons: false } }).find('[data-testid="class-nothing"]').text();
        expect(partial).toBe('Nada por tratar: medidas e alertas de registos verificados');

        const none = mountCards([card()], { modules: { ...modules, assessments: false, lessons: false, interventions: false, records: false } }).find('[data-testid="class-nothing"]').text();
        expect(none).toBe('Nada por tratar');

        // O particípio concorda: só femininos → «verificadas».
        const feminine = mountCards([card()], { modules: { ...modules, lessons: false, records: false } }).find('[data-testid="class-nothing"]').text();
        expect(feminine).toBe('Nada por tratar: correções, medidas e classificações verificadas');
    });

    it('um grupo de apoio não fala de correções nem de classificações', () => {
        const text = mountCards([card({ is_support_class: true })]).find('[data-testid="class-nothing"]').text();

        expect(text).toBe('Nada por tratar: medidas, alertas de registos e sumários verificados');
    });

    it('«por publicar» sozinho não tira o «Nada por tratar»', () => {
        const wrapper = mountCards([card({ pending: { ...noPending, classifications_confirmed: 1 } })]);

        expect(wrapper.find('[data-testid="class-nothing"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="pending-confirmed"]').text()).toContain('1 classificação por publicar');
    });

    it('o observador só consulta: sem pendências nem «Nada por tratar»', () => {
        const wrapper = mountCards([card({ role: 'observer', pending: null })]);

        expect(wrapper.find('[data-testid="class-observer-note"]').text()).toBe('Só consulta: as pendências desta turma são de quem a leciona.');
        expect(wrapper.find('[data-testid="class-nothing"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="class-pending"] ul').exists()).toBe(false);
    });
});

describe('ClassCards — perfil, progresso e autoavaliações', () => {
    it('sem perfil já não é um aviso âmbar: o titular tem a ação «Escolher perfil»', () => {
        const wrapper = mountCards([card({ has_profile: false, can_choose_profile: true })]);

        expect(wrapper.find('[data-testid="class-profile-action"]').text()).toContain('Perfil de avaliação por escolher');
        expect(wrapper.find('[data-testid="class-profile-action"] a').text()).toBe('Escolher perfil');
        expect(wrapper.find('[data-testid="class-profile-action"] a').attributes('href')).toBe('/classes/c7a');
        expect(wrapper.find('[data-testid="class-profile-action"]').html()).not.toContain('amber');
        expect(wrapper.text()).not.toContain('sem perfil de avaliação');
    });

    it('quem não pode escolher o perfil lê só uma linha discreta', () => {
        const wrapper = mountCards([card({ role: 'co_teacher', has_profile: false, can_choose_profile: false })]);

        expect(wrapper.find('[data-testid="class-profile-note"]').text()).toBe('Perfil de avaliação por escolher');
        expect(wrapper.find('[data-testid="class-profile-action"]').exists()).toBe(false);
    });

    it('um grupo de apoio não mostra perfil nem progresso da correção', () => {
        const wrapper = mountCards([card({ is_support_class: true, has_profile: false, instruments: null })]);

        expect(wrapper.find('[data-testid="class-profile-note"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="class-profile-action"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="class-progress"]').exists()).toBe(false);
    });

    it('o progresso (x/y e barras) só aparece com elementos no período, e a legenda só se houver barras', () => {
        const withBars = mountCards([card()]);
        expect(withBars.find('[data-testid="class-progress"]').text()).toContain('3/5');
        expect(withBars.text()).toContain('Barras:');

        const empty = mountCards([card({ instruments: { period_label: '1.º Período', total: 0, corrected: 0, in_correction: 0, applied: 0, to_apply: 0, drafts: 1 } })]);
        expect(empty.find('[data-testid="class-progress"]').exists()).toBe(false);
        expect(empty.text()).not.toContain('Barras:');
    });

    it('mantém a próxima aula (ou o último registo sem o módulo de aulas) e as autoavaliações quando existem', () => {
        const withLesson = mountCards([card({ next_lesson: { starts_at: '2026-10-27T10:20:00+00:00', date: '2026-10-27', start_time: '10:20', is_today: false }, self_assessments: { submitted: 3, total: 10 } })]);
        expect(withLesson.text()).toContain('Próxima aula');
        expect(withLesson.find('[data-testid="class-self-assessments"]').text()).toContain('3/10');

        const noLessons = mount(ClassCards, { props: { classes: [card()], today: '2026-10-26', hasLessonsModule: false, modules } });
        expect(noLessons.text()).toContain('Último registo');
        expect(noLessons.find('[data-testid="class-self-assessments"]').exists()).toBe(false);
    });
});
