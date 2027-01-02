<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Copy, Pencil, RotateCcw, Sparkles, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AiDisclosure from '@/components/ai/AiDisclosure.vue';
import AiNotice from '@/components/ai/AiNotice.vue';
import IndividualEvidenceTable from '@/components/student-progress/IndividualEvidenceTable.vue';
import { Button } from '@/components/ui/button';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { Textarea } from '@/components/ui/textarea';
import type { IndividualAnalysisEvidence, IndividualAnalysisPanel } from '@/lib/individualAnalysis';
import { shortDate } from '@/lib/individualAnalysis';

/**
 * «Analisar evolução com IA» — one student's assessment results, read over time.
 *
 * SIX BLOCKS, TWO AUTHORS. Summary, progress, what to consolidate and
 * suggestions come from the engine and are labelled as interpretation or
 * suggestion; the evidence and the limitations are the application's own and are
 * readable before anything is asked. Nothing is saved, so nothing the teacher
 * has on screen is thrown away without being asked: a new request and a discard
 * both confirm when there are edits, and a failed request keeps the last reading.
 */
const props = defineProps<{ panel: IndividualAnalysisPanel; unavailableMessage: string }>();

type Reading = NonNullable<IndividualAnalysisPanel['result']>;

const own = (result: IndividualAnalysisPanel['result']): Reading | null =>
    result?.enrollment_ulid === props.panel.enrollment_ulid ? result : null;

const running = ref(false);
const period = ref(props.panel.choice.period);
const domains = ref<string[]>([...props.panel.choice.domains]);
const withClass = ref(props.panel.choice.with_class);
const learnings = ref<string[]>([...props.panel.choice.learnings]);
const withoutLearnings = ref(props.panel.choice.without_learnings);
const refused = ref<string | null>(null);
/** Changes the wording of what is asked, never what is read: not part of the preview. */
const purpose = ref('general');
const reading = ref<Reading | null>(own(props.panel.result));
const draft = ref<string | null>(null);
const editing = ref(false);
const copyState = ref<'idle' | 'copied' | 'failed'>('idle');

function reset(): void {
    draft.value = null;
    editing.value = false;
    copyState.value = 'idle';
}

watch(
    () => props.panel.enrollment_ulid,
    () => {
        reading.value = own(props.panel.result);
        asked.value = serverKey();
        period.value = props.panel.choice.period;
        domains.value = [...props.panel.choice.domains];
        withClass.value = props.panel.choice.with_class;
        learnings.value = [...props.panel.choice.learnings];
        withoutLearnings.value = props.panel.choice.without_learnings;
        refused.value = null;
        reset();
    },
);

watch(
    () => props.panel.result,
    (result) => {
        // A request that failed flashes no result: the reading on screen stays.
        const fresh = own(result);

        if (fresh !== null) {
            reading.value = fresh;
            reset();
        }
    },
);

/**
 * The evidence on screen is the server's reading of the choice, asked for again
 * whenever it changes. Compared with what was LAST ASKED, not with what the
 * server last answered (going back to a choice while another is still on its way
 * must ask again), and the request in flight is cancelled so that a late answer
 * can never describe a choice that is no longer on screen.
 */
const keyOf = (chosenPeriod: string, chosenDomains: string[], chosenClass: boolean, chosenLearnings: string[], none: boolean) =>
    `${chosenPeriod}|${chosenDomains.join(',')}|${chosenClass ? '1' : '0'}|${chosenLearnings.join(',')}|${none ? '1' : '0'}`;
const serverKey = () =>
    keyOf(
        props.panel.choice.period,
        props.panel.choice.domains,
        props.panel.choice.with_class,
        props.panel.choice.learnings,
        props.panel.choice.without_learnings,
    );
const asked = ref(serverKey());
const loading = ref(false);
let inFlight: { cancel: () => void } | null = null;

const currentKey = () => keyOf(period.value, domains.value, withClass.value, learnings.value, withoutLearnings.value);

/** A chosen learning that this selection no longer has is no longer chosen. */
watch(
    () => props.panel.preview,
    (preview) => {
        if (!preview) {
            return;
        }

        const existing = new Set(preview.table.learnings.map((learning) => learning.key));
        const kept = learnings.value.filter((key) => existing.has(key));

        if (kept.length !== learnings.value.length) {
            // The server already read it without them: nothing to ask again.
            learnings.value = kept;
            asked.value = currentKey();
        }
    },
);

watch([period, domains, withClass, learnings, withoutLearnings], () => {
    const key = currentKey();
    refused.value = null;

    if (key === asked.value) {
        return;
    }

    asked.value = key;
    inFlight?.cancel();
    loading.value = true;
    let own: { cancel: () => void } | null = null;

    router.reload({
        only: ['individualAnalysis'],
        data: { analise_periodo: period.value, analise_dominios: domains.value.join(','), analise_turma: withClass.value ? '1' : '0', analise_aprendizagens: learnings.value.join(','), analise_sem_aprendizagens: withoutLearnings.value ? '1' : '0' },
        replace: true,
        onCancelToken: (token) => {
            own = token;
            inFlight = token;
        },
        onFinish: () => {
            // Only the latest request ends the waiting.
            if (inFlight === own) {
                inFlight = null;
                loading.value = false;
            }
        },
    });
});

const tooBig = computed(() => props.panel.preview?.fits === false);
const canRun = computed(() => props.panel.available && !loading.value && !tooBig.value && (props.panel.preview?.has_evidence ?? false));

/** Open when a reading arrives; the other dimensions are there to be opened. */
const FIRST = ['sintese', 'consolidar'];

const WITHHELD = 'Algumas partes da resposta não tinham base nos factos ou não respeitavam as regras, e não são mostradas.';

const STRATEGY_FIELDS = [
    ['aim', 'Objetivo'],
    ['activity', 'Atividade'],
    ['differentiation', 'Diferenciação'],
    ['resources', 'Recursos'],
    ['check', 'Como verificar'],
    ['next', 'Quando voltar a observar'],
] as const;

const factOf = (evidence: IndividualAnalysisEvidence, id: string) =>
    evidence.groups.flatMap((group) => group.facts).find((fact) => fact.id === id);
const countFacts = (evidence: IndividualAnalysisEvidence): number => evidence.groups.reduce((total, group) => total + group.facts.length, 0);

/** The elements a fact was read from, as the application names them. */
const sourcesOf = (evidence: IndividualAnalysisEvidence, id: string) =>
    (factOf(evidence, id)?.sources ?? []).flatMap((ulid) => evidence.table.elements.filter((element) => element.ulid === ulid));
/** The elements a whole conclusion rests on, each one once. */
const elementsOf = (evidence: IndividualAnalysisEvidence, facts: string[]) => {
    const wanted = new Set(facts.flatMap((id) => sourcesOf(evidence, id).map((element) => element.ulid)));

    return evidence.table.elements.filter((element) => wanted.has(element.ulid));
};
const basis = (evidence: IndividualAnalysisEvidence, facts: string[]): string =>
    elementsOf(evidence, facts)
        .map((element) => `${element.title} (${shortDate(element.applied_on)})`)
        .join('; ');

/** The whole reading as plain text, with the same blocks and the same labels as on screen. */
const plainText = computed(() => {
    const value = reading.value;

    if (!value) {
        return '';
    }

    const { analysis, evidence } = value;
    const cited = (facts: string[]) => (basis(evidence, facts) ? [`  Com base em: ${basis(evidence, facts)}`] : []);

    return [
        `Leitura de: ${evidence.scope}`,
        `Finalidade: ${value.purpose}`,
        '',
        ...analysis.sections.flatMap((section) => [
            section.title,
            ...section.lines.flatMap((line) => [`- Interpretação possível: ${line.text}`, ...cited(line.facts)]),
            '',
        ]),
        ...(analysis.strategies.length
            ? [
                  `${value.strategies_title} (sugestões)`,
                  ...analysis.strategies.flatMap((strategy) => [
                      `- ${strategy.subject}`,
                      ...STRATEGY_FIELDS.flatMap(([key, label]) => (strategy[key] ? [`  ${label}: ${strategy[key]}`] : [])),
                      ...cited(strategy.facts),
                  ]),
                  '',
              ]
            : []),
        ...(analysis.checks.length ? ['Como verificar o efeito', ...analysis.checks.map((line) => `- ${line}`), ''] : []),
        'Evidências (factos calculados pelo Lapispro)',
        ...evidence.groups.flatMap((group) => [`${group.title}:`, ...group.facts.map((fact) => `- ${fact.text}`)]),
        '',
        'Limitações',
        ...evidence.limitations.map((line) => `- ${line}`),
        ...(analysis.withheld > 0 ? [WITHHELD] : []),
        '',
        'Texto produzido com apoio de inteligência artificial.',
    ].join('\n');
});

const edited = computed(() => draft.value !== null && draft.value !== plainText.value);

function mayLoseEdits(): boolean {
    return !edited.value || window.confirm('As alterações que fez ao texto vão perder-se. Continuar?');
}

function run(): void {
    if (!canRun.value || running.value || !mayLoseEdits()) {
        return;
    }

    // Edits stay on screen until a new reading actually arrives.
    router.post(
        props.panel.action,
        {
            period: period.value || null,
            domains: domains.value,
            with_class: withClass.value,
            learnings: withoutLearnings.value ? [] : learnings.value,
            without_learnings: withoutLearnings.value,
            purpose: purpose.value,
        },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                running.value = true;
                refused.value = null;
            },
            onError: (errors) => (refused.value = Object.values(errors)[0] ?? null),
            onFinish: () => (running.value = false),
        },
    );
}

function edit(): void {
    draft.value ??= plainText.value;
    editing.value = true;
}

function restore(): void {
    if (mayLoseEdits()) {
        reset();
    }
}

async function copy(): Promise<void> {
    try {
        if (!navigator.clipboard) {
            throw new Error('clipboard unavailable');
        }

        await navigator.clipboard.writeText(draft.value ?? plainText.value);
        copyState.value = 'copied';
    } catch {
        copyState.value = 'failed';
    }
}

function discard(): void {
    if (mayLoseEdits()) {
        reading.value = null;
        reset();
    }
}

const TOUCH = 'min-h-11 sm:min-h-0';
const SUMMARY = 'cursor-pointer py-3 text-xs font-medium sm:py-1';
const HEADING = 'text-xs font-medium tracking-wide text-muted-foreground uppercase';
</script>

<template>
    <section
        id="analise-evolucao"
        aria-labelledby="analise-evolucao-titulo"
        class="scroll-mt-20 rounded-lg border border-border p-4"
        data-test="individual-analysis"
    >
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
                <h2 id="analise-evolucao-titulo" class="flex items-center gap-2 text-sm font-semibold">
                    <Sparkles aria-hidden="true" class="size-4" />
                    Analisar evolução com IA
                </h2>
                <p class="mt-0.5 text-xs text-muted-foreground">
                    Uma leitura dos resultados de avaliação deste aluno ao longo do tempo. O pedido não leva o nome do
                    aluno, registos, medidas nem texto escrito por si. Nada é guardado.
                </p>
                <AiNotice v-if="panel.available" class="mt-0.5" />
            </div>
            <Button v-if="canRun" type="button" variant="outline" class="shrink-0" :class="TOUCH" :disabled="running" data-test="individual-analysis-run" @click="run">
                <Sparkles aria-hidden="true" class="size-3.5" />
                {{ running ? 'A analisar…' : reading ? 'Pedir de novo' : 'Analisar' }}
            </Button>
        </div>

        <p v-if="!panel.available" class="mt-3 rounded-lg bg-muted/40 p-3 text-xs text-muted-foreground">
            {{ unavailableMessage }}
        </p>

        <template v-if="panel.preview">
            <label v-if="panel.periods.length > 1" class="mt-3 block max-w-xs space-y-1 text-xs">
                <span class="font-medium">O que analisar</span>
                <NativeSelect v-model="period" class="h-11 sm:h-9" data-test="individual-analysis-period">
                    <option value="">Todo o ano</option>
                    <option v-for="choice in panel.periods" :key="choice.ulid" :value="choice.ulid">{{ choice.label }}</option>
                </NativeSelect>
            </label>

            <p class="mt-3 rounded-lg bg-muted/40 p-3 text-xs text-muted-foreground" data-test="individual-analysis-reach">
                <template v-if="loading">A atualizar a seleção…</template>
                <template v-else>{{ panel.preview.reach }} Vai ler: {{ panel.preview.scope }}.</template>
            </p>

            <label v-if="panel.available" class="mt-2 block max-w-xs space-y-1 text-xs">
                <span class="font-medium">Finalidade (facultativa)</span>
                <NativeSelect v-model="purpose" class="h-11 sm:h-9" data-test="individual-analysis-purpose">
                    <option v-for="choice in panel.purposes" :key="choice.value" :value="choice.value">{{ choice.label }}</option>
                </NativeSelect>
            </label>

            <details v-if="panel.available" class="mt-2 text-sm">
                <summary :class="SUMMARY">Opções: domínios, aprendizagens e turma</summary>
                <div class="mt-2 space-y-3">
                    <fieldset v-if="panel.domains.length > 1">
                        <legend class="text-xs">Domínios (nenhum assinalado: todos)</legend>
                        <div class="mt-1 flex flex-wrap gap-x-4">
                            <label v-for="domain in panel.domains" :key="domain.ulid" class="flex items-center gap-2 text-xs" :class="TOUCH">
                                <input v-model="domains" type="checkbox" :value="domain.ulid" class="size-4 accent-primary" />
                                {{ domain.name }}
                            </label>
                        </div>
                    </fieldset>
                    <fieldset v-if="panel.preview.table.learnings.length > 0">
                        <legend class="text-xs">Aprendizagens (nenhuma assinalada: todas as que cabem)</legend>
                        <label class="flex items-center gap-2 text-xs" :class="TOUCH">
                            <input v-model="withoutLearnings" type="checkbox" class="size-4 shrink-0 accent-primary" data-test="individual-analysis-no-learnings" />
                            <span>Não incluir aprendizagens</span>
                        </label>
                        <template v-if="!withoutLearnings">
                            <p class="flex flex-wrap items-center gap-x-3 text-xs text-muted-foreground" data-test="individual-analysis-learning-count">
                                <span>Escolhidas: {{ learnings.length }}. Máximo: {{ panel.max_learnings }}.</span>
                                <button v-if="learnings.length > 0" type="button" class="underline underline-offset-2" :class="TOUCH" @click="learnings = []">
                                    Limpar seleção
                                </button>
                            </p>
                            <div class="mt-1 max-h-48 overflow-y-auto">
                                <label v-for="learning in panel.preview.table.learnings" :key="learning.key" class="flex items-center gap-2 text-xs" :class="TOUCH">
                                    <input
                                        v-model="learnings"
                                        type="checkbox"
                                        :value="learning.key"
                                        :disabled="learnings.length >= panel.max_learnings && !learnings.includes(learning.key)"
                                        class="size-4 shrink-0 accent-primary"
                                    />
                                    <span>{{ learning.name }} · {{ learning.element_title }}</span>
                                </label>
                            </div>
                        </template>
                    </fieldset>
                    <label class="flex items-center gap-2 text-xs" :class="TOUCH">
                        <input v-model="withClass" type="checkbox" class="size-4 shrink-0 accent-primary" data-test="individual-analysis-class" />
                        <span>
                            Mostrar a média da turma nas evidências. Não é enviada à IA.
                        </span>
                    </label>
                </div>
            </details>
        </template>

        <p v-if="panel.available && tooBig" class="mt-2 text-xs text-amber-800 dark:text-amber-400" data-test="individual-analysis-too-big">
            Esta seleção tem demasiados dados para um só pedido. Escolha um período, menos domínios ou menos aprendizagens (ou nenhuma).
        </p>
        <p v-if="refused" class="mt-2 text-xs text-amber-800 dark:text-amber-400" role="alert">{{ refused }}</p>

        <div aria-live="polite" :aria-busy="running">
            <div v-if="running" class="mt-4 space-y-3">
                <div class="h-3 w-2/3 animate-pulse rounded bg-muted"></div>
                <div class="h-3 w-full animate-pulse rounded bg-muted"></div>
                <p class="pt-1 text-xs text-muted-foreground">A ler os resultados deste aluno…</p>
            </div>

            <div v-else-if="panel.error" class="mt-4 rounded-lg bg-amber-500/10 p-3 text-xs text-amber-800 dark:text-amber-400">
                <p>{{ panel.error.message }}</p>
                <p v-if="reading">A leitura anterior continua em baixo.</p>
                <button v-if="canRun && panel.error.retryable !== false" type="button" class="mt-1 min-h-11 font-medium underline underline-offset-2 sm:min-h-0" @click="run">
                    Tentar novamente
                </button>
            </div>

            <div v-if="reading" class="mt-4 space-y-5 border-t border-border/60 pt-4" data-ai-generated="true" data-test="individual-analysis-result">
                <p class="text-xs text-muted-foreground" data-test="individual-analysis-scope">Leitura de: {{ reading.evidence.scope }}</p>

                <!-- Once edited, the edited text IS the reading: the blocks would show something a copy no longer carries. -->
                <div v-if="editing || edited" class="space-y-2">
                    <label class="text-xs font-medium" for="analise-evolucao-texto">Texto da análise (é este que é copiado)</label>
                    <Textarea id="analise-evolucao-texto" v-model="draft as string" rows="18" />
                </div>

                <template v-else>
                    <component
                        :is="FIRST.includes(section.key) ? 'div' : 'details'"
                        v-for="section in reading.analysis.sections"
                        :key="section.key"
                        :data-test="`individual-analysis-section-${section.key}`"
                    >
                        <component
                            :is="FIRST.includes(section.key) ? 'h3' : 'summary'"
                            :class="[HEADING, FIRST.includes(section.key) ? '' : 'cursor-pointer py-3 sm:py-1']"
                        >
                            {{ section.title }}
                        </component>
                        <ul class="mt-1 space-y-2">
                            <li v-for="(line, index) in section.lines" :key="index" class="text-sm">
                                <p><span class="text-xs text-muted-foreground">Interpretação possível · </span>{{ line.text }}</p>
                                <p v-if="elementsOf(reading.evidence, line.facts).length > 0" class="text-xs text-muted-foreground" data-test="individual-analysis-basis">
                                    Com base em:
                                    <template v-for="(element, position) in elementsOf(reading.evidence, line.facts)" :key="element.ulid">
                                        <a
                                            :href="element.url"
                                            target="_blank"
                                            rel="noopener"
                                            class="inline-block py-2 underline underline-offset-2 sm:py-0"
                                            :title="`${element.title} · ${shortDate(element.applied_on)}`"
                                        >
                                            {{ element.title }}</a><template v-if="position < elementsOf(reading.evidence, line.facts).length - 1">, </template>
                                    </template>
                                </p>
                            </li>
                        </ul>
                    </component>

                    <div v-if="reading.analysis.strategies.length > 0">
                        <h3 :class="HEADING">{{ reading.strategies_title }}</h3>
                        <p class="mt-1 text-xs text-muted-foreground">Sugestão, para o professor considerar</p>
                        <div v-for="(strategy, index) in reading.analysis.strategies" :key="index" class="mt-2">
                            <p class="text-sm font-medium">{{ strategy.subject }}</p>
                            <dl class="text-sm">
                                <template v-for="[key, label] in STRATEGY_FIELDS" :key="key">
                                    <div v-if="strategy[key]">
                                        <dt class="inline text-xs text-muted-foreground">{{ label }}: </dt>
                                        <dd class="inline">{{ strategy[key] }}</dd>
                                    </div>
                                </template>
                            </dl>
                            <p v-if="basis(reading.evidence, strategy.facts)" class="text-xs text-muted-foreground">
                                Com base em: {{ basis(reading.evidence, strategy.facts) }}
                            </p>
                        </div>
                    </div>

                    <details v-if="reading.analysis.checks.length > 0">
                        <summary class="cursor-pointer py-3 sm:py-1" :class="HEADING">Como verificar o efeito</summary>
                        <ul class="mt-1 space-y-1">
                            <li v-for="(check, index) in reading.analysis.checks" :key="index" class="text-sm">— {{ check }}</li>
                        </ul>
                    </details>

                    <details data-test="individual-analysis-facts">
                        <summary class="cursor-pointer py-3 sm:py-1" :class="HEADING">
                            Evidências que fundamentam ({{ countFacts(reading.evidence) === 1 ? '1 facto' : `${countFacts(reading.evidence)} factos` }})
                        </summary>
                        <div v-for="group in reading.evidence.groups" :key="group.title" class="mt-2">
                            <h4 class="text-xs font-medium">{{ group.title }}</h4>
                            <ul class="space-y-1">
                                <li v-for="fact in group.facts" :key="fact.id" class="text-xs">{{ fact.text }}</li>
                            </ul>
                        </div>
                    </details>

                    <div>
                        <h3 :class="HEADING">Limitações</h3>
                        <ul class="mt-1 space-y-1">
                            <li v-for="(limitation, index) in reading.evidence.limitations" :key="index" class="text-sm">— {{ limitation }}</li>
                        </ul>
                        <p v-if="reading.analysis.withheld > 0" class="mt-1 text-xs text-muted-foreground">
                            {{ WITHHELD }}
                        </p>
                    </div>
                </template>

                <div class="flex flex-wrap items-center gap-2">
                    <Button v-if="!editing && !edited" type="button" size="sm" variant="outline" :class="TOUCH" data-test="individual-analysis-edit" @click="edit">
                        <Pencil aria-hidden="true" class="size-3.5" />
                        Editar
                    </Button>
                    <Button v-else type="button" size="sm" variant="outline" :class="TOUCH" data-test="individual-analysis-restore" @click="restore">
                        <RotateCcw aria-hidden="true" class="size-3.5" />
                        {{ edited ? 'Repor o texto original' : 'Ver por blocos' }}
                    </Button>
                    <Button type="button" size="sm" variant="outline" :class="TOUCH" data-test="individual-analysis-copy" @click="copy">
                        <Copy aria-hidden="true" class="size-3.5" />
                        {{ copyState === 'copied' ? 'Copiado' : 'Copiar' }}
                    </Button>
                    <Button type="button" size="sm" variant="ghost" :class="TOUCH" data-test="individual-analysis-discard" @click="discard">
                        <Trash2 aria-hidden="true" class="size-3.5" />
                        Descartar
                    </Button>
                </div>
                <p v-if="copyState === 'failed'" class="text-xs text-amber-800 dark:text-amber-400">
                    Não foi possível copiar. Use «Editar» e copie o texto à mão.
                </p>

                <IndividualEvidenceTable :table="reading.evidence.table" />

                <AiDisclosure />
            </div>
        </div>

        <!-- Beside a reading only when the choice now on screen is not the one that was read. -->
        <details v-if="panel.preview && reading?.evidence.selection !== panel.preview.selection" class="mt-2" data-test="individual-analysis-preview">
            <summary :class="SUMMARY">Ver as evidências e as limitações desta seleção (sem IA)</summary>
            <div v-for="group in panel.preview.groups" :key="group.title" class="mt-2">
                <h4 class="text-xs font-medium">{{ group.title }}</h4>
                <ul class="space-y-1">
                    <li v-for="fact in group.facts" :key="fact.id" class="text-xs">{{ fact.text }}</li>
                </ul>
            </div>
            <ul class="mt-2 space-y-1 border-t border-border/60 pt-2">
                <li v-for="(limitation, index) in panel.preview.limitations" :key="index" class="text-xs text-muted-foreground">{{ limitation }}</li>
            </ul>
        </details>

        <IndividualEvidenceTable
            v-if="panel.preview && reading?.evidence.selection !== panel.preview.selection"
            :table="panel.preview.table"
            :of-selection="reading !== null"
            class="mt-2"
        />
    </section>
</template>
