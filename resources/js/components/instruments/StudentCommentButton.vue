<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { MessageSquare, MessageSquareDashed } from '@lucide/vue';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';
import { commentDraftOwner, sweepCommentDrafts, useCommentDraft } from '@/composables/useCommentDraft';
import { useLazyJson } from '@/composables/useLazyJson';
import StudentCommentDialog from './StudentCommentDialog.vue';

/**
 * O indicador do comentário privado sobre um aluno, junto ao nome na grelha.
 *  - com comentário: sempre visível e destacado; o texto aparece ao passar o
 *    rato e ao receber foco (tooltip);
 *  - sem comentário e com edição: só aparece ao passar o rato na linha ou ao
 *    ter foco lá dentro (o `group` está na linha), para não atulhar a grelha;
 *    invisível, não recebe toques nem cliques (`pointer-events-none`);
 *  - com rascunho por guardar: outro ícone (tracejado), não só outra cor;
 *  - sem comentário e sem edição: nada.
 */
const props = defineProps<{
    url: string;
    studentName: string;
    /** Só a existência e a versão: o texto nunca vem no payload da grelha, lê-se a pedido. */
    comment: { exists: true; lock_version: number } | null;
    editable: boolean;
    /** Quando enviar o pedido: a grelha usa-o para não interromper a gravação das notas. */
    schedule?: (write: (done: () => void) => void) => void;
}>();

type KnownComment = { body: string | null; lock_version: number };

/** O texto lido do servidor (só em memória deste componente); null enquanto não foi pedido. */
const known = ref<KnownComment | null>(initialKnown());
const lockVersion = ref(props.comment?.lock_version ?? 0);
const open = ref(false);
const returnFocusTo = ref<HTMLElement | null>(null);
const hasDraft = ref(false);
const loading = ref(false);
const lazy = useLazyJson<KnownComment>(() => props.url);
const page = usePage();
const storedDraft = useCommentDraft(
    () => props.url,
    () => commentDraftOwner(page.props.auth as Parameters<typeof commentDraftOwner>[0]),
);

/** Sem comentário não há nada a ler: a versão 0 chega. */
function initialKnown(): KnownComment | null {
    return props.comment === null ? { body: null, lock_version: 0 } : null;
}

const exists = computed(() => (known.value ? known.value.body !== null : props.comment !== null));
const loadFailed = computed(() => lazy.failed.value && known.value === null);
const ready = computed(() => known.value !== null);

async function ensureLoaded(): Promise<void> {
    if (known.value !== null || loading.value) {
        return;
    }

    loading.value = true;

    try {
        await lazy.load();

        if (!lazy.failed.value && lazy.data.value) {
            known.value = lazy.data.value;
            lockVersion.value = lazy.data.value.lock_version;
        }
    } finally {
        loading.value = false;
    }
}

function refreshDraftFlag(): void {
    // Só decide depois de o texto gravado chegar: sem ele não há com que comparar.
    if (props.editable && known.value !== null) {
        hasDraft.value = storedDraft.hasUnsaved(known.value.body);
    }
}

onMounted(() => {
    // Uma vez por carregamento de página: fora os rascunhos de outro dono, caducados ou ilegíveis.
    sweepCommentDrafts(commentDraftOwner(page.props.auth as Parameters<typeof commentDraftOwner>[0]));

    if (!props.editable) {
        return;
    }

    if (known.value === null) {
        // Há rascunho local? Só então vale a pena ler o texto, para saber se difere.
        if (storedDraft.read() !== null) {
            void ensureLoaded().then(refreshDraftFlag);
        }

        return;
    }

    refreshDraftFlag();
});

/**
 * Abre o editor (Alt+A numa célula da grelha). O foco volta a `returnFocus`
 * ao fechar; sem ele, ao ícone — como quando se abre com o rato.
 */
function openEditor(returnFocus?: HTMLElement): boolean {
    if (!props.editable) {
        return false;
    }

    returnFocusTo.value = returnFocus ?? null;
    open.value = true;
    void ensureLoaded();

    return true;
}

function openFromIcon(): void {
    if (props.editable) {
        returnFocusTo.value = null;
        open.value = true;
        void ensureLoaded();
    }
}

function onTooltipOpen(value: boolean): void {
    if (value && exists.value) {
        void ensureLoaded();
    }
}

watch(open, (value) => {
    if (!value) {
        void nextTick(refreshDraftFlag);
    }
});

watch(ready, refreshDraftFlag);

const label = computed(() => {
    if (hasDraft.value) {
        return exists.value
            ? `${props.studentName} — com observação e rascunho por guardar`
            : `${props.studentName} — rascunho de observação por guardar`;
    }

    return exists.value ? `${props.studentName} — com observação` : `${props.studentName} — adicionar observação`;
});

defineExpose({ openEditor });

watch(() => props.comment, (value) => {
    lockVersion.value = value?.lock_version ?? 0;

    // Um texto já lido continua válido enquanto a versão for a mesma; senão volta a ler-se.
    if (value === null) {
        known.value = { body: null, lock_version: 0 };
    } else if (known.value === null || known.value.lock_version !== value.lock_version) {
        known.value = null;
    }
});

function onSaved(value: { body: string | null; lock_version: number }): void {
    lockVersion.value = value.lock_version;
    known.value = { body: value.body, lock_version: value.lock_version };
}
</script>

<template>
    <TooltipProvider v-if="editable || exists" :delay-duration="150">
        <Tooltip @update:open="onTooltipOpen">
            <TooltipTrigger as-child>
                <button
                    type="button"
                    class="inline-flex shrink-0 items-center rounded-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                    :class="[
                        'relative z-0 pointer-coarse:after:absolute pointer-coarse:after:-inset-y-[15px] pointer-coarse:after:-left-1 pointer-coarse:after:-right-[15px]',
                        hasDraft
                            ? 'text-[#646C7E]'
                            : exists
                                ? 'text-primary'
                                : 'pointer-events-none text-muted-foreground opacity-0 group-focus-within/row:pointer-events-auto group-focus-within/row:opacity-100 group-hover/row:pointer-events-auto group-hover/row:opacity-100 focus-visible:opacity-100',
                    ]"
                    :aria-label="label"
                    data-testid="student-comment-trigger"
                    @click="openFromIcon"
                >
                    <MessageSquareDashed v-if="hasDraft" class="size-3.5" :class="exists ? 'fill-current' : ''" aria-hidden="true" />
                    <MessageSquare v-else class="size-3.5" :class="exists ? 'fill-current' : ''" aria-hidden="true" />
                </button>
            </TooltipTrigger>
            <TooltipContent v-if="!exists && !open && !hasDraft && editable" class="max-w-xs text-left" data-testid="student-comment-hint">
                Adicionar observação (Alt+A numa célula da linha)
            </TooltipContent>
            <TooltipContent
                v-else-if="exists && !open"
                class="max-w-xs text-left whitespace-pre-line"
                :aria-busy="!ready && !loadFailed"
                data-testid="student-comment-tooltip"
            >
                <template v-if="known">{{ known.body }}</template>
                <template v-else-if="loadFailed">Não foi possível ler a observação. Tente de novo.</template>
                <template v-else>A carregar…</template>
            </TooltipContent>
        </Tooltip>
    </TooltipProvider>

    <StudentCommentDialog
        v-if="editable"
        v-model:open="open"
        :url="url"
        :schedule="schedule"
        :student-name="studentName"
        :body="known?.body ?? null"
        :ready="ready"
        :load-failed="loadFailed"
        :lock-version="lockVersion"
        :return-focus-to="returnFocusTo"
        @saved="onSaved"
        @draft-change="hasDraft = $event"
    />
</template>
