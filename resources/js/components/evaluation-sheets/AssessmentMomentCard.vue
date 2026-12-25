<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { TriangleAlert } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AnnulMomentDialog from '@/components/evaluation-sheets/AnnulMomentDialog.vue';
import EvaluationSheetEntryLinks from '@/components/evaluation-sheets/EvaluationSheetEntryLinks.vue';
import InputError from '@/components/InputError.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import type { AssessmentMomentChain, AssessmentMomentVersion, EvaluationSheetHistoryEntry } from '@/types';

/**
 * UM MOMENTO DA AVALIAÇÃO e as suas versões.
 *
 * A versão em vigor (ou a anulada, se a cadeia foi anulada) vem primeiro e as
 * substituídas ficam por baixo, visíveis e marcadas como tal: uma retificação
 * não apaga o que antes estava válido, e quem o consultar tem de o poder fazer
 * (product-direction §3.4). Tudo o que se lê aqui vem do que ficou guardado —
 * nenhuma leitura é recalculada.
 *
 * DUAS AUTORIAS, SEMPRE DISTINTAS: «Consolidado por» é quem confirmou a versão
 * 1 e nunca muda; «Retificado por» é quem criou cada versão seguinte.
 *
 * «RETIFICAR» CRIA A VERSÃO SEGUINTE e pede o motivo. Não fecha nada nem
 * altera a pauta viva: só guarda de novo o estado de hoje como versão válida.
 * «ANULAR» não apaga nada: o momento deixa de contar como consolidado, com
 * motivo, e continua consultável.
 */
const props = withDefaults(defineProps<{
    classUlid: string;
    chain: AssessmentMomentChain;
    /** Presentation only: o servidor recusa na mesma quem não pode escrever. */
    canRectify?: boolean;
}>(), { canRectify: true });

/**
 * Sem confirmador quando o momento foi restaurado de um backup cuja autoria original não
 * foi possível associar: nunca se atribui a quem importou (docs/backup-schema.md, «Autoria»).
 */
const UNIDENTIFIED_AUTHOR = 'Autor original não identificado';

const valid = computed(() => props.chain.versions.find((version) => version.is_valid) ?? props.chain.versions[0]);
const annulled = computed(() => valid.value.is_annulled);
/** O motivo já pode acabar em ponto: sem ele a frase não fica com «..». */
const annulmentReason = computed(() => (valid.value.annulment_reason ?? '').trim().replace(/[.\s]+$/u, ''));
const superseded = computed(() => props.chain.versions.filter((version) => version.ulid !== valid.value.ulid));

const dateFormatter = new Intl.DateTimeFormat('pt-PT', { day: '2-digit', month: '2-digit', year: 'numeric' });
const dateTimeFormatter = new Intl.DateTimeFormat('pt-PT', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
});

function formatDate(value: string): string {
    return dateFormatter.format(new Date(value));
}

function formatDateTime(value: string): string {
    return dateTimeFormatter.format(new Date(value));
}

/** Num momento de intervalo próprio a leitura diz-se como o servidor a escreveu. */
function readingName(reading: EvaluationSheetHistoryEntry): string {
    return reading.has_custom_interval && reading.reading_label ? reading.reading_label : reading.scope_label;
}

function versionLabel(version: AssessmentMomentVersion): string {
    return `Versão ${version.version} — ${version.status_label}`;
}

function criteriaText(version: AssessmentMomentVersion): string | null {
    if (version.criteria_comparable !== false) {
        return null;
    }

    return `Critérios diferentes dos da versão anterior: ${version.criteria_changes.map((change) => change.label).join(', ')}. Os resultados das duas versões não são diretamente comparáveis.`;
}

// ------------------------------------------------------------------ anulação
const annulOpen = ref(false);

// ------------------------------------------------------------- retificação
const open = ref(false);
const reason = ref('');
const submitting = ref(false);
const errors = ref<Record<string, string>>({});
const idPrefix = computed(() => `rectify-moment-${valid.value.ulid}`);
const canSubmit = computed(() => !submitting.value && reason.value.trim().length >= 10);

watch(open, (isOpen) => {
    if (isOpen) {
        reason.value = '';
        errors.value = {};
    }
});

function submit(): void {
    if (!canSubmit.value) {
        return;
    }

    router.post(
        `/classes/${props.classUlid}/momentos/${valid.value.ulid}/retificar`,
        { reason: reason.value.trim() },
        {
            preserveScroll: true,
            onStart: () => (submitting.value = true),
            onFinish: () => (submitting.value = false),
            onSuccess: () => {
                open.value = false;
            },
            onError: (received: Record<string, string>) => {
                errors.value = received;
            },
        },
    );
}
</script>

<template>
    <li
        class="rounded-lg border p-4"
        :class="annulled ? 'border-red-300 bg-red-50/40' : 'border-border bg-background'"
        data-testid="moment-card"
    >
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="font-medium">{{ valid.title }}</h2>
                    <span class="rounded-full border border-border bg-muted/40 px-2 py-0.5 text-xs font-medium">
                        {{ valid.kind_label }}
                    </span>
                    <span
                        v-if="valid.is_legacy"
                        class="rounded-full border border-sky-300 bg-sky-50 px-2 py-0.5 text-xs font-medium text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200"
                        data-testid="moment-legacy-badge"
                    >
                        Histórico anterior à consolidação
                    </span>
                    <span
                        class="rounded-full border px-2 py-0.5 text-xs font-medium"
                        :class="
                            valid.is_valid
                                ? 'border-emerald-300 bg-emerald-50 text-emerald-900'
                                : annulled
                                  ? 'border-red-300 bg-red-50 text-red-900'
                                  : 'border-border bg-muted/40 text-muted-foreground'
                        "
                        data-testid="moment-version"
                    >
                        {{ versionLabel(valid) }}
                    </span>
                </div>
                <dl class="flex flex-wrap gap-x-5 gap-y-1 text-xs text-muted-foreground">
                    <div class="flex gap-1">
                        <dt>Data de referência:</dt>
                        <dd class="font-medium text-foreground">{{ formatDate(valid.reference_date) }}</dd>
                    </div>
                    <div class="flex gap-1">
                        <dt>Consolidado por:</dt>
                        <dd class="font-medium text-foreground" data-testid="moment-original-author">
                            {{ valid.original_author ?? UNIDENTIFIED_AUTHOR }}
                        </dd>
                    </div>
                    <div class="flex gap-1">
                        <dt>Origem:</dt>
                        <dd class="font-medium text-foreground">{{ valid.origin_label }}</dd>
                    </div>
                </dl>
                <p v-if="valid.is_legacy && valid.legacy_note" class="text-xs text-muted-foreground" data-testid="moment-legacy-note">
                    {{ valid.legacy_note }}
                </p>
                <p v-if="valid.has_custom_interval" class="text-xs text-muted-foreground" data-testid="moment-interval">
                    Intervalo personalizado:
                    <span class="font-medium text-foreground">{{ valid.interval_label }}</span>
                </p>
                <p v-if="valid.rectified_at || valid.rectification_reason" class="text-xs text-muted-foreground" data-testid="moment-rectified">
                    Retificado por
                    <span class="font-medium text-foreground">{{ valid.rectified_by ?? UNIDENTIFIED_AUTHOR }}</span>
                    <template v-if="valid.rectified_at"> em {{ formatDateTime(valid.rectified_at) }}</template>
                    <template v-if="valid.rectification_reason">
                        — <span data-testid="moment-reason" class="text-foreground">{{ valid.rectification_reason }}</span>
                    </template>
                </p>
                <p v-else class="text-xs text-muted-foreground">
                    Confirmado em {{ formatDateTime(valid.confirmed_at) }}
                </p>
                <p
                    v-if="criteriaText(valid)"
                    class="rounded-md border border-sky-300 bg-sky-50 px-2 py-1 text-xs text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200"
                    data-testid="moment-criteria"
                >
                    <TriangleAlert class="mr-1 inline size-3.5 align-[-3px]" aria-hidden="true" />{{ criteriaText(valid) }}
                </p>
                <p
                    v-if="annulled"
                    class="rounded-md border border-red-300 bg-red-50 px-2 py-1 text-xs text-red-900"
                    data-testid="moment-annulled"
                >
                    Anulado por {{ valid.annulled_by ?? UNIDENTIFIED_AUTHOR }}
                    <template v-if="valid.annulled_at">em {{ formatDateTime(valid.annulled_at) }}</template>
                    — {{ annulmentReason }}. Nada foi apagado e o conteúdo continua consultável, mas já não conta
                    como momento consolidado.
                </p>
            </div>

            <div v-if="canRectify && valid.is_valid" class="flex flex-wrap gap-2">
                <button
                    type="button"
                    class="min-h-11 rounded-md border border-border px-3 py-1.5 text-sm hover:bg-muted/40 md:min-h-9"
                    data-testid="moment-rectify-button"
                    :aria-label="`Retificar ${valid.title}`"
                    @click="open = true"
                >
                    Retificar
                </button>
                <button
                    type="button"
                    class="min-h-11 rounded-md border border-red-300 px-3 py-1.5 text-sm text-red-900 hover:bg-red-50 md:min-h-9"
                    data-testid="moment-annul-button"
                    :aria-label="`Anular ${valid.title}`"
                    @click="annulOpen = true"
                >
                    Anular
                </button>
            </div>
        </div>

        <!-- AS DUAS LEITURAS do mesmo momento — nunca entradas soltas. -->
        <ul v-if="valid.readings" class="mt-3 space-y-2">
            <li
                v-for="reading in valid.readings"
                :key="reading.ulid"
                class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-border/60 px-3 py-2"
            >
                <div class="text-sm">
                    <Link
                        :href="`/classes/${classUlid}/pauta-avaliacao/historico/${reading.ulid}`"
                        class="inline-flex min-h-11 items-center font-medium hover:underline md:min-h-0"
                        :aria-label="`Abrir ${valid.title} — ${readingName(reading)}`"
                    >
                        {{ readingName(reading) }}
                    </Link>
                    <span v-if="!reading.has_custom_interval" class="ml-2 text-xs text-muted-foreground">
                        {{ reading.scope === 'period' ? 'Só o período' : 'O ano até esta data' }}
                    </span>
                    <span v-if="reading.warning_count > 0" class="ml-2 text-xs text-sky-800 dark:text-sky-300">
                        {{ reading.warning_count }} {{ reading.warning_count === 1 ? 'aviso' : 'avisos' }}
                    </span>
                </div>
                <EvaluationSheetEntryLinks :class-ulid="classUlid" :entry="reading" />
            </li>
        </ul>

        <p v-if="valid.has_synthesis" class="mt-2 text-sm">
            <Link
                :href="`/classes/${classUlid}/momentos/${valid.ulid}/avaliacao-continua`"
                class="inline-flex min-h-11 items-center font-medium hover:underline md:min-h-0"
                data-testid="moment-synthesis-link"
            >
                Avaliação contínua (Quadro Síntese)
            </Link>
        </p>
        <!-- O relatório do fim do ano abre na página de criação que já existe, já com este momento
             como base e com as secções do ano preselecionadas: não há um segundo fluxo. -->
        <p v-if="valid.has_synthesis && valid.kind === 'year_final'" class="mt-1 text-sm">
            <Link
                :href="`/reports/novo?type=class&class=${classUlid}&momento=${valid.ulid}`"
                class="inline-flex min-h-11 items-center font-medium hover:underline md:min-h-0"
                data-testid="moment-year-end-report-link"
            >
                Relatório de fim de ano
            </Link>
        </p>
        <p v-else-if="valid.kind === 'year_final'" class="mt-2 text-xs text-muted-foreground" data-testid="moment-no-synthesis">
            A avaliação contínua não ficou registada neste momento.
        </p>

        <p v-if="!valid.readings && valid.interim" class="mt-3 text-sm">
            <Link
                :href="`/classes/${classUlid}/avaliacoes-intercalares/${valid.interim.ulid}`"
                class="inline-flex min-h-11 items-center font-medium hover:underline md:min-h-0"
            >
                Abrir a avaliação intercalar
            </Link>
        </p>

        <!-- AS VERSÕES SUBSTITUÍDAS: preservadas, consultáveis, marcadas. -->
        <div v-if="superseded.length > 0" class="mt-4 space-y-2 border-t border-border pt-3" data-testid="moment-superseded">
            <p class="text-xs font-medium text-muted-foreground">Versões anteriores</p>
            <ul class="space-y-2">
                <li
                    v-for="version in superseded"
                    :key="version.ulid"
                    class="rounded-md border border-dashed border-border bg-muted/20 px-3 py-2 text-sm"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded-full border border-border px-2 py-0.5 text-xs font-medium text-muted-foreground">
                            {{ versionLabel(version) }}
                        </span>
                        <span
                            v-if="version.is_legacy"
                            class="rounded-full border border-sky-300 bg-sky-50 px-2 py-0.5 text-xs font-medium text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200"
                            data-testid="version-legacy-badge"
                        >
                            Histórico anterior à consolidação
                        </span>
                        <span class="text-xs text-muted-foreground">
                            <template v-if="version.rectified_at">
                                retificada por {{ version.rectified_by ?? UNIDENTIFIED_AUTHOR }} em {{ formatDateTime(version.rectified_at) }}
                            </template>
                            <template v-else>
                                consolidada por {{ version.original_author ?? UNIDENTIFIED_AUTHOR }} em {{ formatDateTime(version.confirmed_at) }}
                            </template>
                        </span>
                        <template v-if="version.readings">
                            <Link
                                v-for="reading in version.readings"
                                :key="reading.ulid"
                                :href="`/classes/${classUlid}/pauta-avaliacao/historico/${reading.ulid}`"
                                class="text-xs font-medium hover:underline"
                                :aria-label="`Abrir a versão ${version.version} — ${readingName(reading)}`"
                            >
                                {{ readingName(reading) }}
                            </Link>
                        </template>
                        <Link
                            v-if="version.has_synthesis"
                            :href="`/classes/${classUlid}/momentos/${version.ulid}/avaliacao-continua`"
                            class="text-xs font-medium hover:underline"
                            :aria-label="`Abrir a avaliação contínua da versão ${version.version}`"
                        >
                            Avaliação contínua
                        </Link>
                        <Link
                            v-if="!version.readings && version.interim"
                            :href="`/classes/${classUlid}/avaliacoes-intercalares/${version.interim.ulid}`"
                            class="text-xs font-medium hover:underline"
                        >
                            Abrir a avaliação intercalar
                        </Link>
                    </div>
                    <p v-if="version.rectification_reason" class="mt-1 text-xs text-muted-foreground">
                        Motivo da retificação: <span class="text-foreground">{{ version.rectification_reason }}</span>
                    </p>
                    <p v-if="criteriaText(version)" class="mt-1 text-xs text-sky-900 dark:text-sky-200" data-testid="version-criteria">
                        <TriangleAlert class="mr-1 inline size-3.5 align-[-3px]" aria-hidden="true" />{{ criteriaText(version) }}
                    </p>
                </li>
            </ul>
        </div>

        <AnnulMomentDialog
            v-if="valid.is_valid"
            v-model:open="annulOpen"
            :class-ulid="classUlid"
            :moment-ulid="valid.ulid"
            :description="`${valid.title} · ${versionLabel(valid)}`"
        />

        <Dialog v-model:open="open">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Retificar momento</DialogTitle>
                    <DialogDescription>
                        {{ valid.title }} · {{ versionLabel(valid) }}
                    </DialogDescription>
                </DialogHeader>

                <form class="space-y-4" @submit.prevent="submit">
                    <p class="text-sm text-muted-foreground">
                        Retificar guarda de novo o estado de hoje como uma nova versão deste momento, com a mesma data de
                        referência. A versão atual não se perde: fica preservada como substituída. Não altera a pauta nem
                        as classificações em curso.
                    </p>
                    <p v-if="valid.is_legacy" class="text-sm text-muted-foreground" data-testid="moment-rectify-legacy-note">
                        Este momento foi guardado antes da consolidação histórica. A versão nova guarda as duas leituras do
                        estado de hoje, com os critérios de hoje.
                    </p>

                    <div class="space-y-1">
                        <label :for="`${idPrefix}-reason`" class="block text-sm font-medium">Motivo da retificação</label>
                        <textarea
                            :id="`${idPrefix}-reason`"
                            v-model="reason"
                            rows="4"
                            maxlength="1000"
                            required
                            class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm"
                            data-testid="moment-rectify-reason"
                            :aria-describedby="`${idPrefix}-hint`"
                        />
                        <p :id="`${idPrefix}-hint`" class="text-xs text-muted-foreground">Mínimo de 10 caracteres.</p>
                        <InputError :message="errors.reason" />
                    </div>

                    <DialogFooter>
                        <button
                            type="button"
                            class="min-h-11 rounded-md border border-border px-3 py-1.5 text-sm hover:bg-muted/40 md:min-h-9"
                            @click="open = false"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            class="min-h-11 rounded-md bg-primary px-3 py-1.5 text-sm font-medium text-primary-foreground hover:opacity-90 disabled:opacity-50 md:min-h-9"
                            :disabled="!canSubmit"
                            data-testid="moment-rectify-submit"
                        >
                            {{ submitting ? 'A retificar…' : 'Retificar' }}
                        </button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </li>
</template>
