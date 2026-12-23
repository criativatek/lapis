<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { MessageSquare } from '@lucide/vue';
import { nextTick, onMounted, ref, watch } from 'vue';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';
import { commentDraftOwner, useCommentDraft } from '@/composables/useCommentDraft';
import StudentCommentDialog from './StudentCommentDialog.vue';

/**
 * O indicador do comentário privado sobre um aluno, junto ao nome na grelha.
 *  - com comentário: sempre visível e destacado; o texto aparece ao passar o
 *    rato e ao receber foco (tooltip);
 *  - sem comentário e com edição: só aparece ao passar o rato na linha ou ao
 *    ter foco lá dentro (o `group` está na linha), para não atulhar a grelha;
 *  - sem comentário e sem edição: nada.
 */
const props = defineProps<{
    url: string;
    studentName: string;
    comment: { body: string; lock_version: number } | null;
    editable: boolean;
}>();

const current = ref<{ body: string; lock_version: number } | null>(props.comment);
const lockVersion = ref(props.comment?.lock_version ?? 0);
const open = ref(false);
const returnFocusTo = ref<HTMLElement | null>(null);
const hasDraft = ref(false);
const page = usePage();
const storedDraft = useCommentDraft(
    () => props.url,
    () => commentDraftOwner(page.props.auth as Parameters<typeof commentDraftOwner>[0]),
);

onMounted(() => {
    hasDraft.value = props.editable && storedDraft.hasUnsaved(props.comment?.body ?? null);
});

/**
 * Abre o editor (Alt+A numa célula da grelha). O foco volta a `returnFocus`
 * ao fechar; sem ele, ao ícone — como quando se abre com o rato.
 */
function openEditor(returnFocus?: HTMLElement): void {
    if (!props.editable) {
        return;
    }

    returnFocusTo.value = returnFocus ?? null;
    open.value = true;
}

function openFromIcon(): void {
    if (props.editable) {
        returnFocusTo.value = null;
        open.value = true;
    }
}

watch(open, (value) => {
    if (!value) {
        void nextTick(() => {
            hasDraft.value = storedDraft.hasUnsaved(current.value?.body ?? null);
        });
    }
});

defineExpose({ openEditor });

watch(() => props.comment, (value) => {
    current.value = value;
    lockVersion.value = value?.lock_version ?? 0;
});

function onSaved(value: { body: string | null; lock_version: number }): void {
    lockVersion.value = value.lock_version;
    current.value = value.body === null ? null : { body: value.body, lock_version: value.lock_version };
}
</script>

<template>
    <TooltipProvider v-if="editable || current" :delay-duration="150">
        <Tooltip>
            <TooltipTrigger as-child>
                <button
                    type="button"
                    class="inline-flex shrink-0 items-center rounded-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                    :class="[
                        'relative pointer-coarse:after:absolute pointer-coarse:after:-inset-[15px]',
                        hasDraft
                            ? 'text-[#646C7E]'
                            : current
                                ? 'text-primary'
                                : 'text-muted-foreground opacity-0 group-focus-within/row:opacity-100 group-hover/row:opacity-100 focus-visible:opacity-100',
                    ]"
                    :aria-label="hasDraft
                        ? `${studentName} — rascunho de comentário por guardar`
                        : current ? `${studentName} — com comentário` : `${studentName} — adicionar comentário`"
                    :aria-keyshortcuts="editable ? 'Alt+A' : undefined"
                    :title="editable ? 'Comentário sobre o aluno (Alt+A)' : undefined"
                    data-testid="student-comment-trigger"
                    @click="openFromIcon"
                >
                    <MessageSquare class="size-3.5" :class="current ? 'fill-current' : ''" aria-hidden="true" />
                </button>
            </TooltipTrigger>
            <TooltipContent v-if="current && !open" class="max-w-xs text-left whitespace-pre-line" data-testid="student-comment-tooltip">
                {{ current.body }}
            </TooltipContent>
        </Tooltip>
    </TooltipProvider>

    <StudentCommentDialog
        v-if="editable"
        v-model:open="open"
        :url="url"
        :student-name="studentName"
        :body="current?.body ?? null"
        :lock-version="lockVersion"
        :return-focus-to="returnFocusTo"
        @saved="onSaved"
        @draft-change="hasDraft = $event"
    />
</template>
