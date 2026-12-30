<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { MessageSquareText } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/textarea';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';
import { useLazyJson } from '@/composables/useLazyJson';

/**
 * O código de uma pergunta/critério (Q3) com o comentário da questão (instrument_items.criterion_note).
 *
 *  - Sem comentário, é só o código: nenhum `+` em todos os cabeçalhos (F1-F). Escreve-se um comentário
 *    novo no separador «Comentários» ou na edição do elemento.
 *  - Com comentário, um indicador destacado; o texto NÃO vem na grelha (só `hasNote`) e lê-se ao abrir,
 *    em `GET …/items/{ulid}/note`, como o comentário do aluno (F1-B).
 *  - Quem pode editar altera-o ou apaga-o ali; quem só vê, lê-o. Gravar só depois de o texto chegar:
 *    nunca se grava por cima de um texto que não se viu.
 */
const props = defineProps<{
    itemId: number;
    code: string;
    hasNote: boolean;
    /** `GET` do texto do comentário desta questão. */
    noteUrl: string;
    /** `PUT …/items/notes`, que grava o comentário. */
    url: string;
    editable: boolean;
    /** Quando enviar o pedido: a grelha usa-o para não interromper a gravação das notas. */
    schedule?: (write: (done: () => void) => void) => void;
}>();

const emit = defineEmits<{ saved: [value: string | null] }>();

const exists = ref(props.hasNote);
const open = ref(false);
const draft = ref('');
const busy = ref(false);
const error = ref<string | null>(null);
// O texto guardado aqui depois de gravar, para reabrir sem voltar a pedir.
const saved = ref<string | null | undefined>(undefined);

const lazy = useLazyJson<{ note: string | null }>(() => props.noteUrl);

const text = computed<string | null | undefined>(() => (saved.value !== undefined ? saved.value : lazy.data.value?.note));
const ready = computed(() => text.value !== undefined);

watch(() => props.hasNote, (value) => {
    exists.value = value;
});

watch(text, (value) => {
    if (open.value && value !== undefined && !busy.value) {
        draft.value = value ?? '';
    }
});

function openNote(): void {
    error.value = null;
    draft.value = text.value ?? '';
    open.value = true;

    if (!ready.value) {
        void lazy.load();
    }
}

function save(value: string): void {
    if (busy.value || !ready.value) {
        return;
    }

    const trimmed = value.trim();

    busy.value = true;
    error.value = null;

    // Na grelha, o pedido espera pela gravação das notas em vez de a interromper.
    const schedule = props.schedule ?? ((write: (done: () => void) => void) => write(() => {}));

    schedule((done) => router.put(props.url, { notes: { [props.itemId]: trimmed } }, {
        preserveScroll: true,
        preserveState: true,
        only: [],
        onSuccess: () => {
            const stored = trimmed === '' ? null : trimmed;
            saved.value = stored;
            exists.value = stored !== null;
            open.value = false;
            emit('saved', stored);
        },
        onError: (errors) => {
            error.value = Object.values(errors)[0] ?? 'Não foi possível guardar os critérios de correção.';
        },
        onFinish: () => {
            busy.value = false;
            done();
        },
    }));
}
</script>

<template>
    <TooltipProvider v-if="exists" :delay-duration="150">
        <Tooltip>
            <TooltipTrigger as-child>
                <button
                    type="button"
                    class="inline-flex items-center gap-1 rounded-sm underline decoration-dotted decoration-2 underline-offset-4 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
                    :aria-label="`${code} — com critérios de correção`"
                    data-testid="criterion-note-trigger"
                    @click="openNote"
                >
                    <span>{{ code }}</span>
                    <MessageSquareText class="size-3.5 text-primary" aria-hidden="true" data-testid="criterion-note-icon-filled" />
                </button>
            </TooltipTrigger>
            <TooltipContent v-if="!open" data-testid="criterion-note-tooltip">
                {{ editable ? 'Ver ou alterar os critérios de correção' : 'Ver os critérios de correção' }}
            </TooltipContent>
        </Tooltip>
    </TooltipProvider>
    <span v-else>{{ code }}</span>

    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>Critérios de correção de {{ code }}</DialogTitle>
                <DialogDescription>
                    Esta observação pode ser consultada pelos utilizadores autorizados a visualizar a grelha da turma e pelos colegas com quem o elemento for partilhado. Fica na grelha e acompanha-a quando a copia para outra.
                </DialogDescription>
            </DialogHeader>

            <p v-if="lazy.failed.value && !ready" class="text-sm" role="alert" data-testid="criterion-note-load-failed">
                Não foi possível ler os critérios de correção.
                <Button type="button" variant="link" class="h-auto p-0" data-testid="criterion-note-retry" @click="lazy.load()">Tentar de novo</Button>
            </p>
            <p v-else-if="!ready" class="text-sm text-muted-foreground" role="status" data-testid="criterion-note-loading">A carregar os critérios de correção…</p>
            <template v-else-if="editable">
                <Textarea v-model="draft" rows="5" maxlength="10000" :aria-label="`Critérios de correção de ${code}`" placeholder="Indique os critérios de atribuição da pontuação, respostas aceitáveis, níveis de desempenho ou outras orientações de correção." data-testid="criterion-note-input" />
                <InputError :message="error ?? undefined" />
            </template>
            <p v-else class="text-sm whitespace-pre-line" data-testid="criterion-note-text">{{ text }}</p>

            <DialogFooter v-if="editable && ready" class="gap-2 sm:justify-between">
                <Button
                    v-if="text"
                    type="button"
                    variant="outline"
                    :disabled="busy"
                    data-testid="criterion-note-delete"
                    @click="save('')"
                >
                    Apagar critérios
                </Button>
                <Button type="button" :disabled="busy" data-testid="criterion-note-save" @click="save(draft)">Guardar</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
