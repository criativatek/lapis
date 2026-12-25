<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';
import DemoBanner from '@/components/demo/DemoBanner.vue';
import DemoPlanTag from '@/components/demo/DemoPlanTag.vue';
import DemoReportDocument from '@/components/demo/DemoReportDocument.vue';
import EvaluationSheetReadinessPanel from '@/components/evaluation-sheets/EvaluationSheetReadinessPanel.vue';
import ClassSynopsisTable from '@/components/results/ClassSynopsisTable.vue';
import { withoutLevelTone } from '@/lib/demo';
import type { DemoClass, DemoPlans, DemoReportDocument as ReportDocument, DemoScale } from '@/lib/demo';
import type { Synopsis } from '@/lib/synopsis';
import type { EvaluationSheetReadiness } from '@/types';

/**
 * Experiência C — «Preparar uma reunião de avaliação». SÓ LEITURA.
 *
 * Três leituras dos SERVIÇOS REAIS, calculadas no gerador sobre os dados
 * fictícios: a preparação do fecho (EvaluationSheetReadiness), o Quadro Síntese
 * (BuildClassSynopsis) e o relatório de turma (CreateReport →
 * ReportDocumentBuilder, o mesmo documento que o PDF imprime).
 *
 * Os componentes são os da aplicação. O painel de preparação não mostra «Ver»
 * nem «Resolver» (a ação de cada ponto chega nula: não há para onde ir) e o
 * Quadro Síntese não liga à evolução nem pinta níveis.
 */
const props = defineProps<{
    notice: string | null;
    demoClass: DemoClass;
    scale: DemoScale;
    meeting: {
        readiness: EvaluationSheetReadiness;
        synopsis: Synopsis;
        report: ReportDocument;
        teacher_input_sections: { heading: string; module: string | null }[];
    };
    plans: DemoPlans;
}>();

const synopsis = computed(() => withoutLevelTone(props.meeting.synopsis));

/**
 * O que é comum a TODOS os alunos já está dito uma vez na lista da turma («0 de
 * 24 níveis atribuídos»): repeti-lo aluno a aluno seria uma lista interminável
 * de pendências. Fica, por aluno, só o que é dele.
 */
const readiness = computed<EvaluationSheetReadiness>(() => {
    const students = props.meeting.readiness.students;

    if (students.length < 2) {
        return props.meeting.readiness;
    }

    const signature = (entry: { state: string; label: string }) => `${entry.state}|${entry.label}`;
    const common = new Set(students[0].pending.map(signature));

    for (const student of students.slice(1)) {
        const own = new Set(student.pending.map(signature));

        for (const entry of [...common]) {
            if (!own.has(entry)) {
                common.delete(entry);
            }
        }
    }

    return {
        ...props.meeting.readiness,
        students: students
            .map((student) => ({ ...student, pending: student.pending.filter((entry) => !common.has(signature(entry))) }))
            .filter((student) => student.pending.length > 0),
    };
});

/** As secções que partem do texto do professor: existem na aplicação, e o cenário não as inventa. */
const teacherInputSections = computed(() => props.meeting.teacher_input_sections);

function featureOf(module: string | null): string | null {
    const entry = Object.entries(props.plans).find(([, plan]) => plan.module === module);

    return entry === undefined ? null : entry[0];
}
</script>

<template>
    <Head title="Turma de demonstração — Preparar a reunião" />

    <div class="space-y-6 p-4">
        <DemoBanner :notice="notice" current="reuniao" :variation-key="null" />

        <header class="space-y-1">
            <h1 class="text-[22px] leading-7 font-semibold">Preparar uma reunião de avaliação</h1>
            <p class="text-sm text-muted-foreground">
                {{ demoClass.label }} · {{ demoClass.subject }} · {{ demoClass.period }}. O que falta decidir, o Quadro Síntese
                da turma e o relatório de turma, como a aplicação os produz.
            </p>
        </header>

        <section aria-labelledby="demo-meeting-readiness" class="space-y-2" data-testid="demo-meeting-readiness">
            <h2 id="demo-meeting-readiness" class="text-[17px] leading-6 font-semibold">
                1. O que falta antes da reunião
                <DemoPlanTag :plans="plans" feature="readiness" />
            </h2>
            <EvaluationSheetReadinessPanel :readiness="readiness" class-ulid="" period-ulid="" />
        </section>

        <section aria-labelledby="demo-meeting-synopsis" class="space-y-2" data-testid="demo-meeting-synopsis">
            <h2 id="demo-meeting-synopsis" class="text-[17px] leading-6 font-semibold">
                2. Quadro Síntese
                <DemoPlanTag :plans="plans" feature="synopsis" />
            </h2>
            <p class="text-sm text-muted-foreground">
                A turma inteira numa só tabela: o resultado global e por domínio de cada aluno no momento. Os níveis são
                propostas; nenhuma classificação foi decidida na demonstração.
            </p>
            <ClassSynopsisTable class-ulid="" :scale-bands="[]" :can-view-student-progress="false" :show-quantitative="true" :synopsis="synopsis" />
        </section>

        <section aria-labelledby="demo-meeting-report" class="space-y-3" data-testid="demo-meeting-report">
            <h2 id="demo-meeting-report" class="text-[17px] leading-6 font-semibold">
                3. Relatório de turma
                <DemoPlanTag :plans="plans" feature="class_report" />
            </h2>
            <p class="text-sm text-muted-foreground">
                O documento que a aplicação gerou a partir dos mesmos dados da pauta, sem IA. É a pré-visualização do
                mesmo conteúdo que o PDF e o Word levam.
            </p>
            <DemoReportDocument :document="meeting.report" />
            <div v-if="teacherInputSections.length" class="rounded-[10px] border border-border bg-muted/20 px-4 py-3 text-sm" data-testid="demo-meeting-teacher-input">
                <p class="font-medium">Secções que partem do que o professor escreve</p>
                <p class="mt-1 text-muted-foreground">
                    Na aplicação, o relatório pode incluir também estas secções. Dependem do texto do professor; por isso, a
                    demonstração não as preenche.
                </p>
                <ul class="mt-2 list-disc space-y-0.5 pl-5">
                    <li v-for="section in teacherInputSections" :key="section.heading">
                        {{ section.heading }}
                        <DemoPlanTag v-if="featureOf(section.module)" :plans="plans" :feature="featureOf(section.module)!" />
                    </li>
                </ul>
            </div>
        </section>
    </div>
</template>
