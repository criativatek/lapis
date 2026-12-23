<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/textarea';
import { commentDraftOwner, useCommentDraft } from '@/composables/useCommentDraft';

// Espelha InstrumentStudentComment::BODY_MAX_LENGTH (PHP).
const BODY_MAX_LENGTH = 2000;

/**
 * O editor do comentário privado sobre UM aluno num elemento de avaliação,
 * partilhado pela grelha e pelo separador «Comentários». Grava com
 * `PUT …/students/{inscrição}/comment` `{ body, lock_version }`; corpo vazio
 * apaga. Com `only: []` a página não recarrega, por isso a versão nova (que o
 * servidor incrementa) é devolvida ao dono através de `saved`: sem ela, a
 * gravação seguinte seguia com a antiga e era recusada como conflito.
 */
const props = defineProps<{
    url: string;
    studentName: string;
    body: string | null;
    lockVersion: number;
    /** Elemento a que devolver o foco ao fechar (a célula da grelha, quando aberto por Alt+A). */
    returnFocusTo?: HTMLElement | null;
}>();

const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{
    saved: [value: { body: string | null; lock_version: number }];
    'draft-change': [hasUnsaved: boolean];
}>();

const draft = ref(props.body ?? '');
const busy = ref(false);
const error = ref<string | null>(null);
const recovered = ref(false);
const page = usePage();
const storedDraft = useCommentDraft(
    () => props.url,
    () => commentDraftOwner(page.props.auth as Parameters<typeof commentDraftOwner>[0]),
);

const remaining = computed(() => draft.value.length);
const nearLimit = computed(() => remaining.value > BODY_MAX_LENGTH * 0.9);

watch(open, (value) => {
    if (value) {
        error.value = null;

        // Um rascunho diferente do texto gravado ganha: foi o que o professor deixou a meio.
        if (storedDraft.hasUnsaved(props.body)) {
            draft.value = storedDraft.read() ?? '';
            recovered.value = true;
        } else {
            storedDraft.clear();
            draft.value = props.body ?? '';
            recovered.value = false;
        }

        emit('draft-change', recovered.value);
    }
});

function onDraftInput(value: string | number): void {
    const text = String(value);

    draft.value = text;
    storedDraft.write(text, props.body);
    emit('draft-change', storedDraft.hasUnsaved(props.body));
}

function discardDraft(): void {
    storedDraft.clear();
    draft.value = props.body ?? '';
    recovered.value = false;
    emit('draft-change', false);
}

function onCloseAutoFocus(event: Event): void {
    if (props.returnFocusTo) {
        event.preventDefault();
        props.returnFocusTo.focus();
    }
}

function onTextareaKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
        event.preventDefault();
        save(draft.value);
    }
}

function save(value: string): void {
    if (busy.value) {
        return;
    }

    const trimmed = value.trim();

    busy.value = true;
    error.value = null;

    router.put(props.url, { body: trimmed, lock_version: props.lockVersion }, {
        preserveScroll: true,
        preserveState: true,
        only: [],
        onSuccess: () => {
            storedDraft.clear();
            recovered.value = false;
            emit('draft-change', false);

            const existed = props.body !== null;
            const lockVersion = trimmed === '' ? 0 : props.lockVersion + 1;

            // Apagar o que já não existia não escreve nada: a versão não anda.
            emit('saved', {
                body: trimmed === '' ? null : trimmed,
                lock_version: trimmed === '' && !existed ? props.lockVersion : lockVersion,
            });
            open.value = false;
        },
        onError: (errors) => {
            error.value = Object.values(errors)[0] ?? 'Não foi possível guardar o comentário.';
        },
        onFinish: () => {
            busy.value = false;
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-md" @close-auto-focus="onCloseAutoFocus">
            <DialogHeader>
                <DialogTitle>Comentário sobre {{ studentName }}</DialogTitle>
                <DialogDescription>
                    Só o professor vê este comentário. Não acompanha a grelha quando a copia para outra turma.
                </DialogDescription>
            </DialogHeader>
            <Textarea
                :model-value="draft"
                rows="5"
                :maxlength="BODY_MAX_LENGTH"
                :aria-label="`Comentário sobre ${studentName}`"
                data-testid="student-comment-input"
                @update:model-value="onDraftInput"
                @keydown="onTextareaKeydown"
            />
            <div class="flex items-start justify-between gap-2 text-xs text-muted-foreground">
                <p v-if="recovered" data-testid="student-comment-recovered">
                    Rascunho por guardar recuperado.
                    <button type="button" class="underline underline-offset-2 hover:text-foreground" data-testid="student-comment-discard-draft" @click="discardDraft">
                        Descartar rascunho
                    </button>
                </p>
                <span v-else />
                <span
                    class="shrink-0 tabular-nums"
                    :class="nearLimit ? 'font-medium text-amber-700 dark:text-amber-400' : ''"
                    data-testid="student-comment-counter"
                >
                    {{ remaining }} / {{ BODY_MAX_LENGTH }}
                </span>
            </div>
            <InputError :message="error ?? undefined" />
            <DialogFooter class="gap-2 sm:justify-between">
                <Button
                    v-if="body"
                    type="button"
                    variant="outline"
                    :disabled="busy"
                    data-testid="student-comment-delete"
                    @click="save('')"
                >
                    Apagar comentário
                </Button>
                <Button type="button" :disabled="busy" data-testid="student-comment-save" @click="save(draft)">Guardar</Button>
            </DialogFooter>
            <p class="text-xs text-muted-foreground">Ctrl+Enter guarda · Esc fecha sem perder o texto</p>
        </DialogContent>
    </Dialog>
</template>
