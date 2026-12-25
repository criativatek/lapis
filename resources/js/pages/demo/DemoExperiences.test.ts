import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { DemoAnalysis, DemoPageProps, DemoPlans, DemoProgress, DemoVariation } from '@/lib/demo';
import { chronological, evolutionText, planTag, withoutLevelTone } from '@/lib/demo';
import snapshot from '../../../demo/portugues-7.v1.snapshot.json';
import Assessment from './Assessment.vue';
import Meeting from './Meeting.vue';
import StudentProgress from './StudentProgress.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        props: { href: { type: String, default: '' }, preserveScroll: { type: Boolean, default: false } },
        setup: (props, { attrs, slots }) => () => h('a', { ...attrs, href: props.href }, slots.default?.()),
    }),
    router: { visit: vi.fn(), get: vi.fn(), post: vi.fn() },
    usePage: () => ({ url: '/demonstracao/avaliacao', props: { modules: ['classes'] } }),
}));

type Experiences = {
    analyses: DemoAnalysis[];
    progress: DemoProgress[];
    meeting: Record<string, unknown>;
    plans: DemoPlans;
};

const data = snapshot as unknown as {
    notice: string;
    class: DemoPageProps['demoClass'];
    scale: DemoPageProps['scale'];
    variations: (DemoVariation & { analyses: DemoAnalysis[] })[];
    experiences: Experiences;
} & Record<string, unknown>;

/** As props exatamente como o DemoClassController as monta a partir do snapshot. */
function assessmentProps(variationKey: string | null) {
    const variation = data.variations.find((candidate) => candidate.key === variationKey) ?? null;

    return {
        notice: data.notice,
        demoClass: data.class,
        rules: data.rules,
        scale: data.scale,
        domains: data.domains,
        students: data.students,
        studentKeys: data.student_keys,
        instruments: data.instruments,
        sheet: data.sheet,
        teacherDecisionExample: data.teacher_decision_example,
        variations: data.variations.map(({ key, title, summary }) => ({ key, title, summary })),
        variation,
        analyses: data.experiences.analyses,
        variationAnalyses: variation?.analyses ?? null,
        plans: data.experiences.plans,
    } as never;
}

function progressProps(studentKey: string | null) {
    const students = data.experiences.progress;

    return {
        notice: data.notice,
        demoClass: data.class,
        progressStudents: students.map((student) => ({
            key: student.key,
            name: student.student.name,
            class_number: student.student.class_number,
            note: student.note,
        })),
        progress: students.find((student) => student.key === studentKey) ?? students[0],
        plans: data.experiences.plans,
    } as never;
}

function meetingProps() {
    return {
        notice: data.notice,
        demoClass: data.class,
        scale: data.scale,
        meeting: data.experiences.meeting,
        plans: data.experiences.plans,
    } as never;
}

function expectAccessibleStructure(page: ReturnType<typeof mount>, current: string): void {
    expect(page.findAll('h1')).toHaveLength(1);

    for (const section of page.findAll('section[aria-labelledby]')) {
        expect(page.find(`#${section.attributes('aria-labelledby')}`).exists()).toBe(true);
    }

    expect(page.find('nav[aria-label="Páginas da demonstração"] [aria-current="page"]').text()).toBe(current);

    for (const region of page.findAll('[role="region"]')) {
        expect(region.attributes('aria-label')).toBeTruthy();
        expect(region.attributes('tabindex')).toBe('0');
    }

    for (const table of page.findAll('table')) {
        expect(table.findAll('th').length).toBeGreaterThan(0);
    }

    for (const link of page.findAll('a')) {
        expect(link.text().trim().length).toBeGreaterThan(0);
    }

    // Só leitura: nenhum formulário, nenhum botão que envie.
    expect(page.findAll('form')).toHaveLength(0);
    expect(page.findAll('button[type="submit"]')).toHaveLength(0);
}

describe('demo/Assessment — corrigir uma avaliação e descobrir dificuldades', () => {
    it('mostra a análise por domínio e as diferenças que o relatório do motor escreveu', () => {
        const page = mount(Assessment, { props: assessmentProps(null) });
        const final = page.find('[data-testid="demo-analysis-final"]');
        const analysis = data.experiences.analyses.find((candidate) => candidate.key === 'final')!;

        for (const dimension of analysis.dimensions.filter((candidate) => candidate.key !== 'global')) {
            expect(final.find('[data-testid="demo-analysis-domains"]').text()).toContain(dimension.label);
        }

        const differences = analysis.report!.sections.find((section) => section.key === 'differences')!.paragraphs;
        expect(final.find('[data-testid="demo-analysis-differences"]').text()).toContain(differences[0]);
        expect(final.text()).toContain('Faltar não é ter zero.');
    });

    it('não mostra estatística de um elemento em correção, e mostra-a com a correção concluída', () => {
        const before = mount(Assessment, { props: assessmentProps(null) }).find('[data-testid="demo-analysis-opin"]');

        expect(before.find('[data-testid="demo-analysis-unavailable"]').exists()).toBe(true);
        expect(before.find('[data-testid="demo-analysis-domains"]').exists()).toBe(false);

        const after = mount(Assessment, { props: assessmentProps('concluir-correcao') }).find('[data-testid="demo-analysis-opin"]');

        expect(after.find('[data-testid="demo-analysis-unavailable"]').exists()).toBe(false);
        expect(after.find('[data-testid="demo-analysis-domains"]').exists()).toBe(true);
    });

    it('diz que as variações são exemplos predefinidos', () => {
        const text = mount(Assessment, { props: assessmentProps(null) }).find('[data-testid="demo-experience"]').text();

        expect(text).toContain('São exemplos predefinidos');
        // O «Experimente alterar» (recálculo livre) está na pauta, não nesta página.
        expect(text).toContain('use «Experimente alterar», na pauta.');
    });

    it('acessibilidade e só leitura', () => {
        expectAccessibleStructure(mount(Assessment, { props: assessmentProps('concluir-correcao') }), 'Corrigir e descobrir dificuldades');
    });
});

describe('demo/StudentProgress — conhecer a evolução de um aluno', () => {
    it('mostra o percurso por ordem de aplicação, com subidas e descidas ditas por palavras', () => {
        const page = mount(StudentProgress, { props: progressProps('s9') });
        const rows = page.findAll('[data-testid="demo-progress-timeline"] tbody tr');
        const progress = data.experiences.progress.find((student) => student.key === 's9')!;

        expect(rows).toHaveLength(progress.recentInstruments.length);
        expect(rows[0].text()).toContain(chronological(progress.recentInstruments)[0].title);
        expect(page.find('[data-testid="demo-progress-timeline"]').text()).toMatch(/Subiu \d/);
        expect(page.find('[data-testid="demo-progress-timeline"]').text()).toMatch(/Desceu \d/);
    });

    it('o ingresso tardio e a falta aparecem como «—», nunca como zero', () => {
        for (const key of ['s24', 's7']) {
            const page = mount(StudentProgress, { props: progressProps(key) });
            const results = page.findAll('[data-testid="demo-progress-timeline"] tbody td:nth-child(3)').map((cell) => cell.text().trim());

            expect(results.some((text) => text.startsWith('—'))).toBe(true);
            expect(results.filter((text) => /^0([,.]0+)?\s*%/.test(text))).toEqual([]);
        }

        expect(mount(StudentProgress, { props: progressProps('s24') }).text()).toContain('os elementos anteriores não contam como zero');
    });

    it('diz que a demonstração não tem registos, em vez de os inventar', () => {
        const page = mount(StudentProgress, { props: progressProps(null) });

        expect(page.find('[data-testid="demo-progress-records"]').text()).toContain('A turma de demonstração não tem registos');
    });

    it('escolhe o aluno por ligação, com o atual assinalado', () => {
        const page = mount(StudentProgress, { props: progressProps('s7') });

        expect(page.find('[data-testid="demo-student-s7"]').attributes('aria-current')).toBe('page');
        expect(page.find('[data-testid="demo-student-s24"]').attributes('href')).toBe('/demonstracao/evolucao?aluno=s24');
    });

    it('acessibilidade e só leitura', () => {
        expectAccessibleStructure(mount(StudentProgress, { props: progressProps('s9') }), 'Evolução de um aluno');
    });
});

describe('demo/Meeting — preparar uma reunião de avaliação', () => {
    it('mostra a preparação do fecho sem ligações para rotas reais', () => {
        const panel = mount(Meeting, { props: meetingProps() }).find('[data-testid="demo-meeting-readiness"]');

        expect(panel.text()).toContain('0 de 24 níveis atribuídos');
        expect(panel.findAll('a')).toHaveLength(0);
    });

    it('não repete aluno a aluno a pendência que é de todos', () => {
        const text = mount(Meeting, { props: meetingProps() }).find('[data-testid="demo-meeting-readiness"]').text();

        expect(text).not.toContain('Nível ainda não atribuído');
        expect(text).toContain('Glória Régua (fictício)');
    });

    it('mostra o Quadro Síntese da turma inteira, sem ligar à evolução real', () => {
        const synopsis = mount(Meeting, { props: meetingProps() }).find('[data-testid="demo-meeting-synopsis"]');

        for (const student of data.students as { name: string }[]) {
            expect(synopsis.text()).toContain(student.name);
        }

        expect(synopsis.findAll('a[href^="/classes/"]')).toHaveLength(0);
    });

    it('mostra o relatório de turma com as secções do documento real e o carimbo de rascunho', () => {
        const report = mount(Meeting, { props: meetingProps() }).find('[data-testid="demo-report"]');
        const documentData = data.experiences.meeting.report as { title: string; draft_note: string; sections: { heading: string }[] };

        expect(report.text()).toContain(documentData.title);
        expect(report.text()).toContain(documentData.draft_note);

        for (const section of documentData.sections) {
            expect(report.text()).toContain(section.heading);
        }
    });

    it('identifica discretamente o plano das secções que pedem o texto do professor, sem as preencher', () => {
        const page = mount(Meeting, { props: meetingProps() });
        const note = page.find('[data-testid="demo-meeting-teacher-input"]');

        expect(note.text()).toContain('a demonstração não as preenche');
        expect(note.find('[data-testid="demo-plan-report_pedagogical_analysis"]').text()).toContain(
            data.experiences.plans.report_pedagogical_analysis.plan_name!,
        );
        // As funcionalidades do primeiro plano não levam etiqueta.
        expect(page.find('[data-testid="demo-plan-class_report"]').exists()).toBe(false);
    });

    it('acessibilidade e só leitura', () => {
        expectAccessibleStructure(mount(Meeting, { props: meetingProps() }), 'Preparar a reunião');
    });
});

describe('lib/demo — apoio às experiências', () => {
    it('a etiqueta de plano só existe fora do primeiro plano', () => {
        expect(planTag(data.experiences.plans, 'class_report')).toBeNull();
        expect(planTag(data.experiences.plans, 'report_pedagogical_analysis')).toBe(data.experiences.plans.report_pedagogical_analysis.plan_name);
        expect(planTag(data.experiences.plans, 'inexistente')).toBeNull();
    });

    it('a evolução diz-se por palavras', () => {
        expect(evolutionText({ direction: 'up', points: '4.2' })).toBe('Subiu 4,2 p.p.');
        expect(evolutionText({ direction: 'down', points: '-13.4' })).toBe('Desceu 13,4 p.p.');
        expect(evolutionText({ direction: 'flat', points: '0.0' })).toBe('Igual');
        expect(evolutionText(null)).toBe('Sem comparação');
    });

    it('sem tom de nível, sem mexer em nenhum número', () => {
        const toned = { overall: { normalized_value: '46.558730', current: { code: '2', is_negative: true } } };

        expect(withoutLevelTone(toned)).toEqual({ overall: { normalized_value: '46.558730', current: { code: '2', is_negative: null } } });
    });
});
