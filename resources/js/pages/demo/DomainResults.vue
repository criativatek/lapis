<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import DemoBanner from '@/components/demo/DemoBanner.vue';
import DemoExperience from '@/components/demo/DemoExperience.vue';
import DemoProfileStarter from '@/components/demo/DemoProfileStarter.vue';
import DemoTryChanges from '@/components/demo/DemoTryChanges.vue';
import DemoVariationLeft from '@/components/demo/DemoVariationLeft.vue';
import type { DemoPageProps, DemoSheet } from '@/lib/demo';
import type { DemoAnalysis, DemoAnalysisDimension, DemoRecalculationResult } from '@/lib/demoRecalculation';
import { pct } from '@/lib/results';
import type { EvaluationSheetStudent, EvaluationSheetStudentDomain } from '@/types';

/**
 * Os resultados por domínio da turma de demonstração — SÓ LEITURA.
 *
 * Cada valor é o que o motor deu ao domínio de cada aluno (o mesmo payload da
 * pauta), arrumado por domínio. Nada é somado, ponderado nem arredondado aqui.
 * Com uma variação escolhida, a coluna «Com o exemplo» põe ao lado o que o
 * motor deu nessa variação; com «Experimente alterar», a coluna «Com as
 * alterações» põe o que o motor deu no recálculo livre (em memória, não
 * guardado). O resumo da turma por domínio é o do `ResultsAnalyzer`, calculado
 * no servidor sobre os mesmos valores.
 */
const props = defineProps<DemoPageProps & { analysis: DemoAnalysis; variationAnalysis: DemoAnalysis | null }>();

const recalculated = ref<DemoRecalculationResult | null>(null);

/** A pauta posta ao lado do exemplo original: a do recálculo, ou a da variação. */
const after = computed<DemoSheet | null>(() => recalculated.value?.sheet ?? props.variation?.sheet ?? null);
const afterLabel = computed(() => (recalculated.value ? 'Com as alterações' : 'Com o exemplo'));
const domainsShown = computed(() => recalculated.value?.domains ?? props.variation?.domains ?? props.domains);
const analysisShown = computed(() => recalculated.value?.analysis ?? props.variationAnalysis ?? props.analysis);

function summary(dimension: DemoAnalysisDimension | undefined): string {
    if (dimension === undefined || dimension.classified === 0) {
        return 'Na turma: ainda sem resultados neste domínio.';
    }

    const levels = dimension.qualitative.available
        ? ` · por nível: ${dimension.qualitative.categories.map((category) => `${category.code}: ${category.count}`).join(', ')}`
        : '';

    return `Na turma: média ${pct(dimension.mean)}, mediana ${pct(dimension.median)} · ${dimension.classified} de ${dimension.universe} com resultado${levels}`;
}

/** Se a variação escolhida mexe nas ponderações (e só aí se explica o efeito). */
const weightsChanged = computed(
    () =>
        domainsShown.value.some((domain) => props.domains.find((original) => original.key === domain.key)?.weight_percent !== domain.weight_percent),
);

function domainOf(student: EvaluationSheetStudent, domainId: number): EvaluationSheetStudentDomain | undefined {
    return student.domains.find((domain) => domain.domain_id === domainId);
}

function domainText(sheet: DemoSheet, enrollmentId: number, domainId: number): string {
    const student = sheet.students.find((row) => row.enrollment_id === enrollmentId);
    const domain = student === undefined ? undefined : domainOf(student, domainId);

    if (domain === undefined || domain.normalized_value === null) {
        return '—';
    }

    return `${pct(domain.normalized_value)} · ${domain.scale_level_code ?? '—'}`;
}

function hasWarning(enrollmentId: number, domainId: number): boolean {
    const student = (after.value ?? props.sheet).students.find((row) => row.enrollment_id === enrollmentId);

    return student === undefined ? false : (domainOf(student, domainId)?.has_coverage_warning ?? false);
}
</script>

<template>
    <Head title="Turma de demonstração — Resultados por domínio" />

    <div class="space-y-6 p-4">
        <DemoBanner :notice="notice" current="dominios" :variation-key="variation?.key ?? null" />

        <header class="flex flex-wrap items-start justify-between gap-3">
            <div class="space-y-1">
                <h1 class="text-[22px] leading-7 font-semibold">Resultados por domínio · {{ demoClass.label }}</h1>
                <p class="text-sm text-muted-foreground">
                    {{ demoClass.subject }} · {{ demoClass.grade_level }} ano · {{ demoClass.period }} · {{ demoClass.academic_year }}
                </p>
            </div>
            <!-- D13: a única ponte para os dados reais; só a estrutura do perfil, com confirmação. -->
            <DemoProfileStarter :starter="profileStarter" />
        </header>

        <DemoExperience page="dominios" :variations="variations" :variation="variation" :canonical="sheet" />

        <DemoTryChanges :editor="editor" :students="students" :domains="domains" :canonical="sheet" @result="recalculated = $event" />

        <DemoVariationLeft v-if="recalculated && variation" :title="variation.title" />

        <p v-if="weightsChanged" class="rounded-[10px] border border-border bg-card px-4 py-3 text-sm" data-testid="demo-weights-note">
            As ponderações não mudam o resultado de cada domínio: mudam o peso de cada domínio no resultado global. O
            efeito no nível de cada aluno vê-se na pauta.
        </p>

        <section
            v-for="domain in domainsShown"
            :key="domain.key"
            :aria-labelledby="`demo-domain-${domain.key}`"
            class="space-y-2"
            :data-testid="`demo-domain-${domain.key}`"
        >
            <h2 :id="`demo-domain-${domain.key}`" class="text-[17px] leading-6 font-semibold">
                {{ domain.name }}
                <span class="text-sm font-normal text-muted-foreground">· ponderação de exemplo {{ pct(domain.weight_percent) }}</span>
            </h2>
            <p class="text-sm text-muted-foreground" :data-testid="`demo-domain-summary-${domain.key}`">
                {{ summary(analysisShown.domains[String(domain.domain_id)]) }}
            </p>
            <div class="overflow-x-auto rounded-[10px] border border-border bg-card" tabindex="0" role="region" :aria-label="`Resultados em ${domain.name}`">
                <table class="w-full min-w-[30rem] text-sm tabular-nums">
                    <caption class="sr-only">Percentagem e nível proposto em {{ domain.name }}, por aluno</caption>
                    <thead>
                        <tr class="border-b border-border text-left text-xs text-muted-foreground">
                            <th scope="col" class="px-3 py-2 font-semibold">N.º</th>
                            <th scope="col" class="px-3 py-2 font-semibold">Aluno</th>
                            <th scope="col" class="px-3 py-2 text-right font-semibold">{{ after ? 'Exemplo original' : 'Percentagem · nível' }}</th>
                            <th v-if="after" scope="col" class="px-3 py-2 text-right font-semibold">{{ afterLabel }}</th>
                            <th scope="col" class="px-3 py-2 font-semibold">Cobertura</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="student in sheet.students" :key="student.enrollment_id" class="border-b border-border last:border-0">
                            <td class="px-3 py-1.5">{{ student.class_number ?? '—' }}</td>
                            <th scope="row" class="px-3 py-1.5 text-left font-medium">{{ student.name }}</th>
                            <td class="px-3 py-1.5 text-right">{{ domainText(sheet, student.enrollment_id, domain.domain_id) }}</td>
                            <td v-if="after" class="px-3 py-1.5 text-right font-medium">
                                {{ domainText(after, student.enrollment_id, domain.domain_id) }}
                            </td>
                            <td class="px-3 py-1.5 text-xs">{{ hasWarning(student.enrollment_id, domain.domain_id) ? 'Parcial' : '' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <p class="text-xs text-muted-foreground">«—» significa sem elementos ou por registar, nunca zero.</p>
    </div>
</template>
