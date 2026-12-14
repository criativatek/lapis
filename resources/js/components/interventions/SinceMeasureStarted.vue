<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { onBeforeUnmount, ref, useId } from 'vue';
import { dayLabel } from '@/lib/assessmentAdaptations';

/**
 * «Desde o início desta medida»: os elementos de avaliação em que esteve em vigor e, no
 * acompanhamento, as sessões do Diário que lhe foram ligadas. Para apoiar a revisão que já
 * existe — não compara, não conclui e não pede nada. Lê-se quando se abre.
 *
 * Os resultados são da turma: o servidor só os manda a quem a leciona.
 */
type Result = { name: string | null; value: string | null; band: string | null; status_label: string | null; exceptions?: { outcome_label: string; note: string | null }[] };

type Element = { title: string; applied_on: string; href: string; class_label: string | null; provisional: boolean; results: Result[] };

type Session = {
    occurs_on: string;
    start_time: string;
    modality_label: string | null;
    status_label: string;
    professional: string;
    presence_label: string;
    appraisal_label: string | null;
};

type Reading = { started_on: string; reads_results: boolean; total_elements: number; elements: Element[]; sessions: Session[] | null };

const props = defineProps<{ url: string }>();

const open = ref(false);
const reading = ref<Reading | null>(null);
const failed = ref(false);
const panelId = useId();
let controller: AbortController | null = null;

async function load(): Promise<void> {
    controller?.abort();
    const request = new AbortController();
    controller = request;
    failed.value = false;

    try {
        const reply = await fetch(props.url, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            signal: request.signal,
        });

        if (!reply.ok) {
            throw new Error(String(reply.status));
        }

        reading.value = (await reply.json()) as Reading;
    } catch {
        failed.value = controller === request && !request.signal.aborted;
    }
}

function toggle(): void {
    open.value = !open.value;

    // Sempre de novo: entre duas aberturas pode ter-se corrigido uma prova.
    if (open.value) {
        void load();
    }
}

function resultLabel(result: Result): string {
    if (result.value === null) {
        return result.status_label ?? 'Sem resultado';
    }

    const value = `${Number(result.value).toLocaleString('pt-PT', { minimumFractionDigits: 1, maximumFractionDigits: 1 })}%`;

    return result.band ? `${value} · ${result.band}` : value;
}

onBeforeUnmount(() => controller?.abort());
</script>

<template>
    <div class="border-t border-border pt-2 text-sm" data-testid="since-measure-started">
        <button
            type="button"
            class="flex min-h-11 w-full items-center justify-between gap-3 text-left focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            :aria-expanded="open"
            :aria-controls="panelId"
            @click="toggle"
        >
            <span>Desde o início desta medida</span>
            <span class="text-xs text-muted-foreground" aria-hidden="true">{{ open ? 'Ocultar' : 'Ver' }}</span>
        </button>

        <div v-if="open" :id="panelId" class="space-y-4 pb-2" aria-live="polite">
            <p v-if="failed" class="text-muted-foreground">
                Não foi possível ler.
                <button type="button" class="min-h-11 text-primary underline underline-offset-4" @click="load">Tentar novamente</button>
            </p>
            <p v-else-if="reading === null" class="text-muted-foreground">A ler…</p>
            <template v-else>
                <section v-if="reading.reads_results" class="space-y-1">
                    <h3 class="text-xs font-medium text-muted-foreground">Elementos de avaliação em que esteve em vigor</h3>
                    <p v-if="reading.elements.length === 0" class="text-muted-foreground">Nenhum elemento de avaliação até hoje.</p>
                    <ul v-else class="divide-y divide-border">
                        <li v-for="element in reading.elements" :key="element.href" class="flex flex-wrap items-start gap-x-4 gap-y-0.5 py-1.5" data-testid="since-element">
                            <span class="w-20 shrink-0 text-xs leading-5 text-muted-foreground tabular-nums">{{ dayLabel(element.applied_on) }}</span>
                            <span class="min-w-0 flex-1 basis-40">
                                <Link :href="element.href" class="break-words text-primary hover:underline">{{ element.title }}</Link>
                                <span v-if="element.class_label" class="block text-xs text-muted-foreground">{{ element.class_label }}</span>
                            </span>
                            <span class="min-w-0 tabular-nums">
                                <span v-for="(result, index) in element.results" :key="index" class="block">
                                    <template v-if="result.name">{{ result.name }}: </template>{{ resultLabel(result) }}
                                    <span v-for="(exception, position) in result.exceptions ?? []" :key="position" class="block text-xs break-words text-muted-foreground" data-testid="since-exception">
                                        Adaptação: {{ exception.outcome_label.toLowerCase() }}<template v-if="exception.note"> — {{ exception.note }}</template>
                                    </span>
                                </span>
                                <span v-if="element.provisional" class="block text-xs text-muted-foreground">provisório</span>
                            </span>
                        </li>
                    </ul>
                    <p v-if="reading.total_elements > reading.elements.length" class="text-xs text-muted-foreground">
                        Os {{ reading.elements.length }} mais recentes de {{ reading.total_elements }}.
                    </p>
                </section>

                <section v-if="reading.sessions !== null" class="space-y-1">
                    <h3 class="text-xs font-medium text-muted-foreground">Sessões do Diário ligadas a esta medida</h3>
                    <p v-if="reading.sessions.length === 0" class="text-muted-foreground">Nenhuma sessão ligada a esta medida.</p>
                    <ul v-else class="divide-y divide-border">
                        <li v-for="(session, index) in reading.sessions" :key="index" class="flex flex-wrap gap-x-4 py-1.5" data-testid="since-session">
                            <span class="w-20 shrink-0 text-xs leading-5 text-muted-foreground tabular-nums">{{ dayLabel(session.occurs_on) }}</span>
                            <span class="min-w-0 flex-1">
                                {{ [session.modality_label, session.status_label, session.presence_label].filter(Boolean).join(' · ') }}
                                <span class="block text-xs text-muted-foreground">{{ session.professional }}<template v-if="session.appraisal_label"> · Apreciação: {{ session.appraisal_label }}</template></span>
                            </span>
                        </li>
                    </ul>
                </section>

                <p class="text-xs text-muted-foreground">
                    Só reúne o que já está registado, para apoiar a revisão. Não mede o efeito da medida.
                </p>
            </template>
        </div>
    </div>
</template>
