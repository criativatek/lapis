<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, Minus } from '@lucide/vue';
import { computed } from 'vue';
import DemoBanner from '@/components/demo/DemoBanner.vue';
import DemoPlanTag from '@/components/demo/DemoPlanTag.vue';
import { chronological, demoStudentHref, evolutionText } from '@/lib/demo';
import type { DemoClass, DemoHighlight, DemoPlans, DemoProgress, DemoProgressStudent } from '@/lib/demo';
import { pct } from '@/lib/results';

/**
 * Experiência B — «Conhecer a evolução de um aluno». SÓ LEITURA.
 *
 * Para cada aluno que o cenário escolhe, o que o BuildStudentProgress real deu
 * no gerador: o resultado do período, os domínios (o mais alto e o mais baixo,
 * como factos), a comparação com a turma e a sequência dos elementos, com o que
 * subiu e o que desceu de um para o seguinte. Nada é calculado aqui.
 *
 * SEM REGISTOS. Na aplicação, os registos (participação, trabalhos de casa,
 * ocorrências) também entram nesta página; o cenário não os gera, porque não há
 * um serviço de escrita real que o gerador possa chamar, e a demonstração não
 * finge que existem.
 */
const props = defineProps<{
    notice: string | null;
    demoClass: DemoClass;
    progressStudents: DemoProgressStudent[];
    progress: DemoProgress;
    plans: DemoPlans;
}>();

const timeline = computed(() => chronological(props.progress.recentInstruments));
const highlights = computed(() => props.progress.domains.highlights);

const coverageText: Record<string, string> = {
    complete: 'Cobertura completa',
    partial: 'Cobertura parcial: faltam elementos neste domínio ou período',
    none: 'Sem elementos avaliados',
};

function formatDate(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}

/** O serviço não escolhe entre domínios empatados: diz-se isso, em vez de um travessão mudo. */
function highlightText(highlight: DemoHighlight): string {
    return highlight === null ? 'Sem um domínio único (empate ou sem valores)' : `${highlight.name} · ${pct(highlight.value)}`;
}

function differenceText(difference: string): string {
    const value = Number(difference);
    const points = Math.abs(value).toLocaleString('pt-PT', { minimumFractionDigits: 1, maximumFractionDigits: 1 });

    if (value === 0) {
        return 'igual à média da turma';
    }

    return value > 0 ? `${points} p.p. acima da média da turma` : `${points} p.p. abaixo da média da turma`;
}
</script>

<template>
    <Head title="Turma de demonstração — Evolução de um aluno" />

    <div class="space-y-6 p-4">
        <DemoBanner :notice="notice" current="evolucao" :variation-key="null" />

        <header class="space-y-1">
            <h1 class="text-[22px] leading-7 font-semibold">
                Conhecer a evolução de um aluno
                <DemoPlanTag :plans="plans" feature="student_progress" />
            </h1>
            <p class="text-sm text-muted-foreground">
                {{ demoClass.label }} · {{ demoClass.subject }} · {{ demoClass.period }}. Progressos, dificuldades e o percurso
                elemento a elemento, tal como a aplicação os apresenta.
            </p>
        </header>

        <nav aria-label="Alunos de exemplo" class="space-y-2">
            <p class="text-sm font-medium">Escolha um aluno de exemplo:</p>
            <ul class="flex flex-wrap gap-2">
                <li v-for="option in progressStudents" :key="option.key">
                    <Link
                        :href="demoStudentHref(option.key)"
                        :aria-current="option.key === progress.key ? 'page' : undefined"
                        preserve-scroll
                        class="inline-flex min-h-11 items-center rounded-md border px-3 text-sm font-medium focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                        :class="option.key === progress.key ? 'border-primary bg-primary text-primary-foreground' : 'border-border bg-background hover:bg-muted/40'"
                        :data-testid="`demo-student-${option.key}`"
                    >
                        {{ option.class_number }}. {{ option.name }}
                    </Link>
                </li>
            </ul>
        </nav>

        <section aria-labelledby="demo-progress-student" class="space-y-4 rounded-[14px] border border-border bg-card p-4 sm:p-6" data-testid="demo-progress">
            <div class="space-y-1">
                <h2 id="demo-progress-student" class="text-[17px] leading-6 font-semibold">
                    {{ progress.student.class_number }}. {{ progress.student.name }}
                </h2>
                <p v-if="progress.note" class="text-sm">{{ progress.note }}</p>
                <p v-if="progress.student.is_late_entry" class="text-sm text-muted-foreground">
                    Entrou na turma a {{ formatDate(progress.student.enrolled_on) }}: os elementos anteriores não contam como zero.
                </p>
            </div>

            <dl class="grid gap-3 text-sm sm:grid-cols-3">
                <div class="rounded-[10px] border border-border px-3 py-2">
                    <dt class="text-xs text-muted-foreground">{{ progress.reading.label }}</dt>
                    <dd class="text-base font-semibold tabular-nums" data-testid="demo-progress-headline">
                        {{ pct(progress.headline.value) }}
                        <span v-if="progress.headline.band?.label" class="text-sm font-normal">· {{ progress.headline.band.label }}</span>
                    </dd>
                    <dd class="text-xs text-muted-foreground">{{ coverageText[progress.headline.coverage] }}</dd>
                </div>
                <div class="rounded-[10px] border border-border px-3 py-2">
                    <dt class="text-xs text-muted-foreground">Domínio com resultado mais alto</dt>
                    <dd class="font-semibold">{{ highlightText(highlights.highest) }}</dd>
                </div>
                <div class="rounded-[10px] border border-border px-3 py-2">
                    <dt class="text-xs text-muted-foreground">Domínio com resultado mais baixo</dt>
                    <dd class="font-semibold">{{ highlightText(highlights.lowest) }}</dd>
                </div>
            </dl>
            <p v-if="progress.classComparison" class="text-sm">
                No período: {{ pct(progress.classComparison.student) }}, {{ differenceText(progress.classComparison.difference) }}
                ({{ pct(progress.classComparison.class) }}, {{ progress.classComparison.students_with_result }} alunos com resultado).
            </p>

            <div class="space-y-2">
                <h3 class="text-sm font-semibold">Elemento a elemento</h3>
                <p class="text-xs text-muted-foreground">
                    Cada linha compara o resultado com o do elemento anterior que teve resultado. É um facto sobre dois
                    números, não um juízo sobre o aluno.
                </p>
                <div class="overflow-x-auto rounded-[10px] border border-border" tabindex="0" role="region" aria-label="Resultados elemento a elemento">
                    <table class="w-full min-w-[34rem] text-sm tabular-nums" data-testid="demo-progress-timeline">
                        <caption class="sr-only">Resultados de {{ progress.student.name }} em cada elemento, por ordem de aplicação</caption>
                        <thead>
                            <tr class="border-b border-border text-left text-xs text-muted-foreground">
                                <th scope="col" class="px-3 py-2 font-semibold">Data</th>
                                <th scope="col" class="px-3 py-2 font-semibold">Elemento</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Resultado</th>
                                <th scope="col" class="px-3 py-2 font-semibold">Em relação ao anterior</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="instrument in timeline" :key="`${instrument.applied_on}-${instrument.title}`" class="border-b border-border last:border-0">
                                <td class="px-3 py-1.5 whitespace-nowrap">{{ formatDate(instrument.applied_on) }}</td>
                                <th scope="row" class="px-3 py-1.5 text-left font-medium">
                                    {{ instrument.title }}
                                    <span class="block text-xs font-normal text-muted-foreground">
                                        {{ instrument.status }}<template v-if="!instrument.counts_toward_classification"> · não conta para a classificação</template>
                                    </span>
                                </th>
                                <td class="px-3 py-1.5 text-right">
                                    {{ pct(instrument.result) }}
                                    <span v-if="instrument.scale_label" class="block text-xs text-muted-foreground">{{ instrument.scale_label }}</span>
                                </td>
                                <td class="px-3 py-1.5">
                                    <span class="inline-flex items-center gap-1" :data-direction="instrument.evolution?.direction ?? 'none'">
                                        <ArrowUp v-if="instrument.evolution?.direction === 'up'" class="size-4" aria-hidden="true" />
                                        <ArrowDown v-else-if="instrument.evolution?.direction === 'down'" class="size-4" aria-hidden="true" />
                                        <Minus v-else class="size-4 text-muted-foreground" aria-hidden="true" />
                                        {{ evolutionText(instrument.evolution) }}
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-muted-foreground">«—» significa sem resultado (falta, não aplicável ou por registar), nunca zero.</p>
            </div>

            <div class="space-y-2">
                <h3 class="text-sm font-semibold">Por domínio</h3>
                <div class="overflow-x-auto rounded-[10px] border border-border" tabindex="0" role="region" aria-label="Resultados por domínio do aluno">
                    <table class="w-full min-w-[28rem] text-sm tabular-nums" data-testid="demo-progress-domains">
                        <caption class="sr-only">Resultado de {{ progress.student.name }} em cada domínio</caption>
                        <thead>
                            <tr class="border-b border-border text-left text-xs text-muted-foreground">
                                <th scope="col" class="px-3 py-2 font-semibold">Domínio</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Resultado</th>
                                <th scope="col" class="px-3 py-2 font-semibold">Cobertura</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="domain in progress.domains.rows" :key="domain.domain_id" class="border-b border-border last:border-0">
                                <th scope="row" class="px-3 py-1.5 text-left font-medium">{{ domain.name }}</th>
                                <td class="px-3 py-1.5 text-right">{{ pct(domain.weighted_average) }}</td>
                                <td class="px-3 py-1.5 text-xs">{{ coverageText[domain.coverage] }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="rounded-[10px] border border-border bg-muted/20 px-4 py-3 text-sm" data-testid="demo-progress-records">
                <p class="font-medium">
                    Evidências e registos
                    <DemoPlanTag :plans="plans" feature="records" />
                </p>
                <p class="mt-1 text-muted-foreground">
                    Na aplicação, esta página junta também os registos do professor (participação, trabalhos de casa,
                    ocorrências) e as medidas aplicadas. A turma de demonstração não tem registos: só mostra o que a
                    aplicação calculou a partir das classificações fictícias.
                </p>
            </div>
        </section>
    </div>
</template>
