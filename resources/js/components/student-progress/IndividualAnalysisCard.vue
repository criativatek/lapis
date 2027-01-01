<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Copy, Pencil, Sparkles, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AiDisclosure from '@/components/ai/AiDisclosure.vue';
import AiNotice from '@/components/ai/AiNotice.vue';
import { Button } from '@/components/ui/button';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { Textarea } from '@/components/ui/textarea';
import type {
    IndividualAnalysisPanel,
    IndividualAnalysisEvidence,
} from '@/lib/individualAnalysis';

/**
 * «Analisar evolução com IA» — one student's assessment results, read over time.
 *
 * SIX BLOCKS, TWO AUTHORS. Summary, progress, what to consolidate and
 * suggestions come from the engine and are labelled as interpretation or
 * suggestion; the evidence and the limitations are the application's own and are
 * readable before anything is asked. Nothing is saved: the teacher edits, copies
 * or discards.
 */
const props = defineProps<{
    panel: IndividualAnalysisPanel;
    unavailableMessage: string;
}>();

const running = ref(false);
const from = ref('');
const to = ref('');
const domains = ref<string[]>([]);
const withClass = ref(false);
const discarded = ref(false);
const editing = ref(false);
const draft = ref<string | null>(null);
const copied = ref(false);

const result = computed(() =>
    !discarded.value &&
    props.panel.result?.enrollment_ulid === props.panel.enrollment_ulid
        ? props.panel.result
        : null,
);

watch(
    () => [props.panel.result, props.panel.enrollment_ulid],
    () => {
        discarded.value = false;
        editing.value = false;
        draft.value = null;
        copied.value = false;
    },
);

/** What the reading rests on: the selection that was analysed, or everything before any request. */
const evidence = computed<IndividualAnalysisEvidence | null>(
    () => result.value?.evidence ?? props.panel.evidence,
);

const hasEvidence = computed(() =>
    (props.panel.evidence?.elements ?? []).some(
        (element) => element.result !== null,
    ),
);

const canRun = computed(() => props.panel.available && hasEvidence.value);

const factText = (id: string): string =>
    evidence.value?.facts.find((fact) => fact.id === id)?.text ?? '';

function run(): void {
    if (!canRun.value || running.value) {
        return;
    }

    router.post(
        props.panel.action,
        {
            from: from.value || null,
            to: to.value || null,
            domains: domains.value,
            with_class: withClass.value,
        },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                running.value = true;
                discarded.value = true;
            },
            onFinish: () => {
                running.value = false;
                discarded.value = false;
            },
        },
    );
}

/** The whole reading as plain text, for editing and copying. */
const plainText = computed(() => {
    const reading = result.value;

    if (!reading) {
        return '';
    }

    const list = (title: string, lines: string[]) =>
        lines.length
            ? [`${title}`, ...lines.map((line) => `- ${line}`), '']
            : [];

    return [
        'Síntese do desempenho',
        reading.analysis.summary,
        '',
        ...list(
            'Progressos',
            reading.analysis.progress.map((line) => line.text),
        ),
        ...list(
            'Aspetos a consolidar',
            reading.analysis.to_consolidate.map((line) => line.text),
        ),
        ...list('Estratégias sugeridas', reading.analysis.strategies),
        ...list('Limitações', reading.evidence.limitations),
        'Texto produzido com apoio de inteligência artificial.',
    ].join('\n');
});

function edit(): void {
    draft.value ??= plainText.value;
    editing.value = true;
}

async function copy(): Promise<void> {
    await navigator.clipboard?.writeText(draft.value ?? plainText.value);
    copied.value = true;
}

function discard(): void {
    discarded.value = true;
    draft.value = null;
    editing.value = false;
}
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
                <h2
                    id="analise-evolucao-titulo"
                    class="flex items-center gap-2 text-sm font-semibold"
                >
                    <Sparkles aria-hidden="true" class="size-4" />
                    Analisar evolução com IA
                </h2>
                <p class="mt-0.5 text-xs text-muted-foreground">
                    Uma leitura dos resultados de avaliação deste aluno ao longo
                    do tempo. O pedido não leva o nome do aluno, registos,
                    medidas nem texto escrito por si. Nada é guardado.
                </p>
                <AiNotice v-if="panel.available" class="mt-0.5" />
            </div>
            <Button
                v-if="canRun"
                type="button"
                variant="outline"
                class="shrink-0"
                :disabled="running"
                data-test="individual-analysis-run"
                @click="run"
            >
                <Sparkles aria-hidden="true" class="size-3.5" />
                {{
                    running
                        ? 'A analisar…'
                        : result
                          ? 'Pedir de novo'
                          : 'Analisar'
                }}
            </Button>
        </div>

        <p
            v-if="!panel.available"
            class="mt-3 rounded-lg bg-muted/40 p-3 text-xs text-muted-foreground"
        >
            {{ unavailableMessage }}
        </p>

        <p
            v-if="panel.evidence"
            class="mt-3 rounded-lg bg-muted/40 p-3 text-xs text-muted-foreground"
            data-test="individual-analysis-reach"
        >
            {{ panel.evidence.reach }}
        </p>

        <details v-if="canRun" class="mt-3 text-sm">
            <summary class="cursor-pointer text-xs font-medium">
                Escolher momentos, domínios e turma
            </summary>
            <div class="mt-3 space-y-3">
                <div
                    v-if="panel.options.moments.length > 1"
                    class="grid gap-3 sm:grid-cols-2"
                >
                    <label class="space-y-1 text-xs">
                        <span>Desde</span>
                        <NativeSelect v-model="from">
                            <option value="">O primeiro momento</option>
                            <option
                                v-for="moment in panel.options.moments"
                                :key="moment.key"
                                :value="moment.key"
                            >
                                {{ moment.label }}
                            </option>
                        </NativeSelect>
                    </label>
                    <label class="space-y-1 text-xs">
                        <span>Até</span>
                        <NativeSelect v-model="to">
                            <option value="">O mais recente</option>
                            <option
                                v-for="moment in panel.options.moments"
                                :key="moment.key"
                                :value="moment.key"
                            >
                                {{ moment.label }}
                            </option>
                        </NativeSelect>
                    </label>
                </div>
                <fieldset v-if="panel.options.domains.length > 1">
                    <legend class="text-xs">
                        Domínios (nenhum assinalado: todos)
                    </legend>
                    <div class="mt-1 flex flex-wrap gap-x-4 gap-y-2">
                        <label
                            v-for="domain in panel.options.domains"
                            :key="domain.ulid"
                            class="flex items-center gap-2 text-xs"
                        >
                            <input
                                v-model="domains"
                                type="checkbox"
                                :value="domain.ulid"
                                class="size-4 accent-primary"
                            />
                            {{ domain.name }}
                        </label>
                    </div>
                </fieldset>
                <label class="flex items-start gap-2 text-xs">
                    <input
                        v-model="withClass"
                        type="checkbox"
                        class="mt-0.5 size-4 accent-primary"
                        data-test="individual-analysis-class"
                    />
                    <span>
                        Incluir a média da turma. Só segue quando há pelo menos
                        5 alunos com resultado, arredondada e sem contagens.
                    </span>
                </label>
            </div>
        </details>

        <div aria-live="polite" :aria-busy="running">
            <div v-if="running" class="mt-4 space-y-3">
                <div class="h-3 w-2/3 animate-pulse rounded bg-muted"></div>
                <div class="h-3 w-full animate-pulse rounded bg-muted"></div>
                <p class="pt-1 text-xs text-muted-foreground">
                    A ler os resultados deste aluno…
                </p>
            </div>

            <div
                v-else-if="panel.error && !result"
                class="mt-4 rounded-lg bg-amber-500/10 p-3 text-xs text-amber-800 dark:text-amber-400"
            >
                <p>{{ panel.error.message }}</p>
                <button
                    v-if="canRun && panel.error.retryable !== false"
                    type="button"
                    class="mt-2 font-medium underline underline-offset-2"
                    @click="run"
                >
                    Tentar novamente
                </button>
            </div>

            <div
                v-else-if="result"
                class="mt-4 space-y-5 border-t border-border/60 pt-4"
                data-ai-generated="true"
                data-test="individual-analysis-result"
            >
                <div v-if="editing" class="space-y-2">
                    <label
                        class="text-xs font-medium"
                        for="analise-evolucao-texto"
                        >Texto da análise (pode alterar antes de copiar)</label
                    >
                    <Textarea
                        id="analise-evolucao-texto"
                        v-model="draft as string"
                        rows="16"
                    />
                </div>

                <template v-else>
                    <div>
                        <h3
                            class="text-xs font-medium tracking-wide text-muted-foreground uppercase"
                        >
                            1. Síntese do desempenho
                        </h3>
                        <p class="mt-1 text-xs text-muted-foreground">
                            Interpretação possível
                        </p>
                        <p class="text-sm">{{ result.analysis.summary }}</p>
                    </div>

                    <div
                        v-for="block in [
                            {
                                title: '2. Progressos',
                                lines: result.analysis.progress,
                                empty: 'Sem progressos a assinalar com os dados desta seleção.',
                            },
                            {
                                title: '3. Aspetos a consolidar',
                                lines: result.analysis.to_consolidate,
                                empty: 'Nada a assinalar nos dados desta seleção.',
                            },
                        ]"
                        :key="block.title"
                    >
                        <h3
                            class="text-xs font-medium tracking-wide text-muted-foreground uppercase"
                        >
                            {{ block.title }}
                        </h3>
                        <p
                            v-if="block.lines.length === 0"
                            class="mt-1 text-sm text-muted-foreground"
                        >
                            {{ block.empty }}
                        </p>
                        <ul v-else class="mt-1 space-y-2">
                            <li
                                v-for="(line, index) in block.lines"
                                :key="index"
                                class="text-sm"
                            >
                                <p>
                                    <span class="text-xs text-muted-foreground"
                                        >Interpretação possível · </span
                                    >{{ line.text }}
                                </p>
                                <p
                                    v-for="id in line.facts"
                                    :key="id"
                                    class="text-xs text-muted-foreground"
                                >
                                    Facto {{ id }}: {{ factText(id) }}
                                </p>
                            </li>
                        </ul>
                    </div>

                    <details>
                        <summary
                            class="cursor-pointer text-xs font-medium tracking-wide text-muted-foreground uppercase"
                        >
                            4. Evidências que fundamentam
                        </summary>
                        <ul class="mt-2 space-y-1">
                            <li
                                v-for="fact in result.evidence.facts"
                                :key="fact.id"
                                class="text-xs"
                            >
                                {{ fact.id }} · {{ fact.text }}
                            </li>
                        </ul>
                        <ul
                            class="mt-2 space-y-1 border-t border-border/60 pt-2"
                        >
                            <li
                                v-for="element in result.evidence.elements"
                                :key="element.reference"
                                class="text-xs text-muted-foreground"
                            >
                                {{ element.reference }}: {{ element.title }} ({{
                                    element.type
                                }}) ·
                                {{ element.result ?? 'sem resultado' }}
                            </li>
                        </ul>
                    </details>

                    <div>
                        <h3
                            class="text-xs font-medium tracking-wide text-muted-foreground uppercase"
                        >
                            5. Estratégias sugeridas
                        </h3>
                        <p class="mt-1 text-xs text-muted-foreground">
                            Sugestão, para o professor considerar
                        </p>
                        <ul class="mt-1 space-y-1">
                            <li
                                v-for="(strategy, index) in result.analysis
                                    .strategies"
                                :key="index"
                                class="text-sm"
                            >
                                — {{ strategy }}
                            </li>
                        </ul>
                    </div>

                    <div>
                        <h3
                            class="text-xs font-medium tracking-wide text-muted-foreground uppercase"
                        >
                            6. Limitações
                        </h3>
                        <ul class="mt-1 space-y-1">
                            <li
                                v-for="(limitation, index) in result.evidence
                                    .limitations"
                                :key="index"
                                class="text-sm"
                            >
                                — {{ limitation }}
                            </li>
                        </ul>
                        <p
                            v-if="result.analysis.withheld > 0"
                            class="mt-1 text-xs text-muted-foreground"
                        >
                            Algumas frases da resposta foram retiradas por não
                            respeitarem as regras desta análise.
                        </p>
                    </div>
                </template>

                <div class="flex flex-wrap items-center gap-2">
                    <Button
                        v-if="!editing"
                        type="button"
                        size="sm"
                        variant="outline"
                        @click="edit"
                    >
                        <Pencil aria-hidden="true" class="size-3.5" />
                        Editar
                    </Button>
                    <Button
                        v-else
                        type="button"
                        size="sm"
                        variant="outline"
                        @click="editing = false"
                        >Ver por blocos</Button
                    >
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        data-test="individual-analysis-copy"
                        @click="copy"
                    >
                        <Copy aria-hidden="true" class="size-3.5" />
                        {{ copied ? 'Copiado' : 'Copiar' }}
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        data-test="individual-analysis-discard"
                        @click="discard"
                    >
                        <Trash2 aria-hidden="true" class="size-3.5" />
                        Descartar
                    </Button>
                </div>

                <AiDisclosure />
            </div>
        </div>

        <details v-if="panel.evidence && !result" class="mt-3">
            <summary class="cursor-pointer text-xs font-medium">
                Ver as evidências e as limitações (sem IA)
            </summary>
            <ul class="mt-2 space-y-1">
                <li
                    v-for="fact in panel.evidence.facts"
                    :key="fact.id"
                    class="text-xs"
                >
                    {{ fact.text }}
                </li>
            </ul>
            <ul class="mt-2 space-y-1 border-t border-border/60 pt-2">
                <li
                    v-for="(limitation, index) in panel.evidence.limitations"
                    :key="index"
                    class="text-xs text-muted-foreground"
                >
                    {{ limitation }}
                </li>
            </ul>
        </details>
    </section>
</template>
