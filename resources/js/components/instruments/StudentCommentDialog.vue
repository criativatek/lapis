<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { X } from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/textarea';
import { commentDraftOwner, sameComment, useCommentDraft } from '@/composables/useCommentDraft';
import DescriptorPicker from './DescriptorPicker.vue';

// Espelha InstrumentStudentComment::BODY_MAX_LENGTH (PHP).
const BODY_MAX_LENGTH = 10000;

/**
 * O editor do comentário pedagógico sobre UM aluno num elemento de avaliação,
 * partilhado pela grelha e pelo separador «Comentários». Grava com
 * `PUT …/students/{inscrição}/comment` `{ body, lock_version }`; corpo vazio
 * apaga. Com `only: []` a página não recarrega, por isso a versão nova (que o
 * servidor incrementa) é devolvida ao dono através de `saved`: sem ela, a
 * gravação seguinte seguia com a antiga e era recusada como conflito.
 *
 * P8.2: o seletor rápido de descritores (recolhido) acrescenta ao rascunho o texto de um descritor da
 * biblioteca pessoal, como se o professor o tivesse escrito — fica no rascunho guardado, e só se
 * grava com «Guardar».
 */
const props = withDefaults(defineProps<{
    url: string;
    studentName: string;
    body: string | null;
    lockVersion: number;
    /** Elemento a que devolver o foco ao fechar (a célula da grelha, quando aberto por Alt+A). */
    returnFocusTo?: HTMLElement | null;
    /** O texto gravado já é conhecido? Falso enquanto a grelha o lê a pedido; o editor fica desativado. */
    ready?: boolean;
    /** A leitura do texto gravado falhou: não se deixa gravar por cima sem a versão certa. */
    loadFailed?: boolean;
    /** Quando enviar o pedido: a grelha usa-o para não interromper a gravação das notas. */
    schedule?: (write: (done: () => void) => void) => void;
}>(), { ready: true, loadFailed: false });

const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{
    saved: [value: { body: string | null; lock_version: number }];
    'draft-change': [hasUnsaved: boolean];
}>();

const draft = ref(props.body ?? '');
const busy = ref(false);
const error = ref<string | null>(null);
const recovered = ref(false);
/** Rascunho escrito sobre uma versão mais antiga do comentário: não se aplica sem o professor escolher. */
const staleDraft = ref<string | null>(null);
const page = usePage();
const storedDraft = useCommentDraft(
    () => props.url,
    () => commentDraftOwner(page.props.auth as Parameters<typeof commentDraftOwner>[0]),
);

/** pt-PT agrupa os milhares com um espaço («10 000»). */
function formatCount(value: number): string {
    return value.toLocaleString('pt-PT');
}

const remaining = computed(() => draft.value.length);
const nearLimit = computed(() => remaining.value > BODY_MAX_LENGTH * 0.9);

function persist(text: string): void {
    storedDraft.write(text, props.body, props.lockVersion);
}

const textareaRef = ref<{ $el?: HTMLElement } | null>(null);

// O rascunho só se compara com o texto gravado depois de este chegar.
watch(() => open.value && props.ready, (value, previous) => {
    if (value) {
        error.value = null;

        const record = storedDraft.readRecord();

        staleDraft.value = null;
        recovered.value = false;
        draft.value = props.body ?? '';

        if (record !== null && !sameComment(record.text, props.body)) {
            if (record.baseLockVersion === props.lockVersion) {
                // Um rascunho diferente do texto gravado, sobre a mesma versão, ganha: foi o que o professor deixou a meio.
                draft.value = record.text;
                recovered.value = true;
            } else {
                // O comentário mudou depois do rascunho (outra janela, outro dispositivo): não se aplica em silêncio.
                staleDraft.value = record.text;
            }
        } else {
            storedDraft.clear();
        }

        emit('draft-change', recovered.value || staleDraft.value !== null);

        if (previous === false) {
            void nextTick(() => textareaRef.value?.$el?.focus());
        }
    }
}, { immediate: true });

function onDraftInput(value: string | number): void {
    const text = String(value);

    draft.value = text;
    // Escrever por cima do aviso é escolher o que se escreve agora: o rascunho antigo deixa de existir.
    staleDraft.value = null;
    persist(text);
    emit('draft-change', storedDraft.hasUnsaved(props.body));
}

/** P8.2: o texto com o descritor escolhido; nunca acima do limite da observação. */
function onPickDescriptor(text: string): void {
    if (text.length > BODY_MAX_LENGTH) {
        error.value = `A observação tem no máximo ${formatCount(BODY_MAX_LENGTH)} caracteres: o descritor não cabe.`;

        return;
    }

    error.value = null;
    onDraftInput(text);
}

function discardDraft(): void {
    storedDraft.clear();
    draft.value = props.body ?? '';
    recovered.value = false;
    staleDraft.value = null;
    emit('draft-change', false);
}

/** Escolha explícita: o rascunho substitui o texto e passa a basear-se na versão atual. */
function useMyDraft(): void {
    draft.value = staleDraft.value ?? draft.value;
    staleDraft.value = null;
    recovered.value = true;
    persist(draft.value);
    emit('draft-change', storedDraft.hasUnsaved(props.body));
}

/** Enquanto grava, o diálogo não fecha (Esc, ×, clicar fora). */
function blockWhileBusy(event: Event): void {
    if (busy.value) {
        event.preventDefault();
    }
}

/** O topo do diálogo: a partir dele encontra-se o próprio diálogo, onde o foco espera enquanto o texto não chega. */
const headerRef = ref<HTMLElement | null>(null);

/**
 * Ao abrir (também quando o diálogo já nasce aberto), o foco vai para a caixa de texto e nunca para
 * o «×»: escrever um espaço ou carregar em Enter no «×» fechava o diálogo.
 *
 * O FOCO NUNCA FICA FORA DO DIÁLOGO. Enquanto o texto gravado se lê (ou se a leitura falhou) a caixa
 * está desativada e não aceita o foco: sem mais nada, ele ficava na célula da grelha por trás, e o
 * que se escrevesse mudava uma nota sem se ver. Nesse caso o foco vai para o próprio diálogo
 * (`role="dialog"`, com o título como nome), e o `watch` acima passa-o à caixa quando o texto chega.
 */
function onOpenAutoFocus(event: Event): void {
    event.preventDefault();
    void nextTick(() => {
        const textarea = textareaRef.value?.$el;

        if (props.ready && textarea instanceof HTMLTextAreaElement && !textarea.disabled) {
            textarea.focus();

            if (document.activeElement === textarea) {
                return;
            }
        }

        const dialog = headerRef.value?.closest<HTMLElement>('[role="dialog"]');

        if (dialog) {
            if (!dialog.hasAttribute('tabindex')) {
                dialog.setAttribute('tabindex', '-1');
            }

            dialog.focus();
        }
    });
}

function onCloseAutoFocus(event: Event): void {
    if (props.returnFocusTo) {
        event.preventDefault();
        props.returnFocusTo.focus();

        // Como ao entrar numa célula da grelha: escrever substitui, não acrescenta.
        if (props.returnFocusTo instanceof HTMLInputElement) {
            props.returnFocusTo.select();
        }
    }
}

function onTextareaKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
        event.preventDefault();
        save(draft.value);
    }
}

function save(value: string): void {
    if (busy.value || !props.ready) {
        return;
    }

    const trimmed = value.trim();
    const textAtSend = draft.value;

    busy.value = true;
    error.value = null;

    // Na grelha, o pedido espera pela gravação das notas em vez de a interromper.
    const schedule = props.schedule ?? ((write: (done: () => void) => void) => write(() => {}));

    schedule((done) => router.put(props.url, { body: trimmed, lock_version: props.lockVersion }, {
        preserveScroll: true,
        preserveState: true,
        only: [],
        onSuccess: () => {
            const existed = props.body !== null;
            const lockVersion = trimmed === '' ? 0 : props.lockVersion + 1;
            const newLockVersion = trimmed === '' && !existed ? props.lockVersion : lockVersion;

            // Só se apaga o rascunho se o que está escrito é o que foi enviado; senão fica o que se escreveu entretanto.
            if (sameComment(draft.value, trimmed) || draft.value === textAtSend) {
                storedDraft.clear();
                recovered.value = false;
                emit('draft-change', false);
            } else {
                storedDraft.write(draft.value, trimmed === '' ? null : trimmed, newLockVersion);
                emit('draft-change', true);
            }

            // Apagar o que já não existia não escreve nada: a versão não anda.
            emit('saved', {
                body: trimmed === '' ? null : trimmed,
                lock_version: newLockVersion,
            });
            open.value = false;
        },
        onError: (errors) => {
            error.value = Object.values(errors)[0] ?? 'Não foi possível guardar a observação.';
        },
        onFinish: () => {
            busy.value = false;
            done();
        },
    }));
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-md" :show-close-button="false" @open-auto-focus="onOpenAutoFocus" @close-auto-focus="onCloseAutoFocus"
            @escape-key-down="blockWhileBusy"
            @pointer-down-outside="blockWhileBusy"
            @interact-outside="blockWhileBusy"
        >
            <!-- Título e «×» fixos no topo: o diálogo pode ter scroll (P8.2, com o seletor aberto). -->
            <div ref="headerRef" class="sticky -top-6 z-10 -mx-6 -mt-6 flex items-start justify-between gap-2 bg-background px-6 pt-6 pb-2" data-testid="student-comment-header">
                <DialogTitle>Observações sobre {{ studentName }}</DialogTitle>
                <DialogClose
                    class="relative -mt-1 -mr-2 inline-flex size-11 shrink-0 items-center justify-center rounded-xs opacity-70 transition-opacity hover:opacity-100 focus:ring-2 focus:ring-ring focus:outline-hidden sm:size-8"
                    :disabled="busy"
                    data-testid="student-comment-close"
                >
                    <X class="size-4" aria-hidden="true" />
                    <span class="sr-only">Fechar</span>
                </DialogClose>
            </div>
            <DialogHeader class="-mt-2">
                <DialogDescription>
                    Esta observação pode ser consultada pelos utilizadores autorizados a visualizar a grelha da turma. Não acompanha a grelha quando a copia para outra turma.
                </DialogDescription>
            </DialogHeader>
            <p v-if="!ready && !loadFailed" class="text-sm text-muted-foreground" role="status" data-testid="student-comment-loading">
                A carregar a observação…
            </p>
            <p v-else-if="loadFailed" class="text-sm text-destructive" role="alert" data-testid="student-comment-load-error">
                Não foi possível ler a observação. Tente de novo.
            </p>
            <Textarea
                ref="textareaRef"
                :model-value="draft"
                :disabled="!ready"
                rows="5"
                :maxlength="BODY_MAX_LENGTH"
                :readonly="busy"
                :aria-busy="busy || (!ready && !loadFailed) ? 'true' : undefined"
                :aria-label="`Observações sobre ${studentName}`"
                data-testid="student-comment-input"
                @update:model-value="onDraftInput"
                @keydown="onTextareaKeydown"
            />
            <DescriptorPicker :text="draft" :disabled="!ready || busy || staleDraft !== null" @update:text="onPickDescriptor" />
            <div class="flex items-start justify-between gap-2 text-xs text-muted-foreground">
                <p v-if="staleDraft !== null" role="status" data-testid="student-comment-stale">
                    A observação foi alterada depois deste rascunho.
                    <button type="button" class="underline underline-offset-2 hover:text-foreground" data-testid="student-comment-use-draft" @click="useMyDraft">
                        Usar o rascunho
                    </button>
                    ·
                    <button type="button" class="underline underline-offset-2 hover:text-foreground" data-testid="student-comment-discard-draft" @click="discardDraft">
                        Descartar rascunho
                    </button>
                </p>
                <p v-else-if="recovered" role="status" data-testid="student-comment-recovered">
                    Rascunho por guardar recuperado.
                    <button type="button" class="underline underline-offset-2 hover:text-foreground" data-testid="student-comment-discard-draft" @click="discardDraft">
                        Descartar rascunho
                    </button>
                </p>
                <span v-else />
                <span
                    class="shrink-0 tabular-nums"
                    :class="nearLimit ? 'font-medium text-amber-700 dark:text-amber-400' : ''"
                    :aria-live="nearLimit ? 'polite' : undefined"
                    data-testid="student-comment-counter"
                >
                    {{ formatCount(remaining) }} / {{ formatCount(BODY_MAX_LENGTH) }}
                </span>
            </div>
            <InputError :message="error ?? undefined" />
            <DialogFooter class="gap-2 sm:justify-between">
                <Button
                    v-if="body"
                    type="button"
                    variant="outline"
                    :disabled="busy || !ready"
                    data-testid="student-comment-delete"
                    @click="save('')"
                >
                    Apagar observação
                </Button>
                <Button type="button" :disabled="busy || !ready" data-testid="student-comment-save" @click="save(draft)">Guardar</Button>
            </DialogFooter>
            <p class="text-xs text-muted-foreground">Ctrl+Enter guarda · Esc fecha sem perder o texto</p>
        </DialogContent>
    </Dialog>
</template>
