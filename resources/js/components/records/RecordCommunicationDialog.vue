<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue';
import { Dialog, DialogDescription, DialogHeader, DialogScrollContent, DialogTitle } from '@/components/ui/dialog';
import { recordCommunicationUrl } from './recordCommunication';
import type { RecordCommunicationDraft, RecordCommunicationRecipientKey } from './recordCommunication';

/**
 * «PREPARAR COMUNICAÇÃO» — a deterministic draft (RecordCommunicationDraft)
 * the teacher edits and copies. Nothing here is stored or sent: copying puts
 * the text on the clipboard and that is all.
 */
const props = defineProps<{
    recordUlid: string;
    /** Only for the header — the guardian draft itself never carries the name. */
    studentName?: string | null;
    /** Where the focus goes back on close — the button that opened it. */
    returnFocus?: HTMLElement | null;
}>();

const emit = defineEmits<{ close: [] }>();

// Whoever opened the dialog gets the focus back when it closes.
const trigger = props.returnFocus ?? (typeof document !== 'undefined' && document.activeElement instanceof HTMLElement ? document.activeElement : null);

const draft = ref<RecordCommunicationDraft | null>(null);
const loading = ref(false);
const failed = ref(false);
const includeDescription = ref(false);
const selectedKey = ref<RecordCommunicationRecipientKey | null>(null);
const text = ref('');
/** The draft as the platform prepared it — what «edited» is measured against. */
const preparedText = ref('');
const copyFeedback = ref<string | null>(null);
const textarea = ref<HTMLTextAreaElement | null>(null);

const edited = computed(() => text.value !== preparedText.value);
const recipients = computed(() => draft.value?.recipients ?? []);

function draftFor(key: RecordCommunicationRecipientKey | null): string {
    return recipients.value.find((recipient) => recipient.key === key)?.text ?? '';
}

function apply(key: RecordCommunicationRecipientKey | null): void {
    selectedKey.value = key;
    preparedText.value = draftFor(key);
    text.value = preparedText.value;
    copyFeedback.value = null;
}

function confirmReplace(): boolean {
    return !edited.value || window.confirm('Alterou o texto. Substituí-lo pelo novo rascunho?');
}

async function load(withDescription: boolean): Promise<boolean> {
    loading.value = true;
    failed.value = false;

    try {
        const response = await fetch(recordCommunicationUrl(props.recordUlid, withDescription), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        draft.value = (await response.json()) as RecordCommunicationDraft;

        return true;
    } catch {
        failed.value = true;

        return false;
    } finally {
        loading.value = false;
    }
}

async function start(): Promise<void> {
    if (await load(includeDescription.value)) {
        const keys = recipients.value.map((recipient) => recipient.key);
        apply(selectedKey.value !== null && keys.includes(selectedKey.value) ? selectedKey.value : (keys[0] ?? null));
    }
}

onMounted(start);

function onRecipientChange(event: Event): void {
    const target = event.target as HTMLSelectElement;
    const key = target.value as RecordCommunicationRecipientKey;

    if (!confirmReplace()) {
        target.value = selectedKey.value ?? '';

        return;
    }

    apply(key);
}

async function onDescriptionToggle(event: Event): Promise<void> {
    const target = event.target as HTMLInputElement;
    const wanted = target.checked;

    if (!confirmReplace()) {
        target.checked = !wanted;

        return;
    }

    includeDescription.value = wanted;

    if (await load(wanted)) {
        apply(selectedKey.value);
    }
}

async function copy(): Promise<void> {
    try {
        if (!navigator.clipboard?.writeText) {
            throw new Error('clipboard unavailable');
        }

        await navigator.clipboard.writeText(text.value);
        copyFeedback.value = 'Copiado.';

        return;
    } catch {
        // Sem acesso à área de transferência: o texto fica selecionado.
    }

    textarea.value?.focus();
    textarea.value?.select();

    let copied = false;

    try {
        copied = typeof document.execCommand === 'function' && document.execCommand('copy');
    } catch {
        copied = false;
    }

    copyFeedback.value = copied ? 'Copiado.' : 'Texto selecionado: copie-o com Ctrl+C (ou Cmd+C).';
}

function close(): void {
    emit('close');
    void nextTick(() => trigger?.focus());
}

function onOpenChange(open: boolean): void {
    if (!open) {
        close();
    }
}

function onCloseAutoFocus(event: Event): void {
    // The trigger may have been re-rendered: focus goes back by hand (close()).
    event.preventDefault();
}
</script>

<template>
    <Dialog :open="true" @update:open="onOpenChange">
        <DialogScrollContent class="max-w-2xl gap-4 p-4 sm:p-6" data-test="record-communication" @close-auto-focus="onCloseAutoFocus">
            <DialogHeader class="pr-8 text-left">
                <DialogTitle class="text-lg">Preparar comunicação</DialogTitle>
                <DialogDescription>
                    Um rascunho para rever e copiar{{ studentName ? ` — ${studentName}` : '' }}. Nada é guardado nem enviado.
                </DialogDescription>
            </DialogHeader>

            <p v-if="loading && draft === null" class="text-sm text-muted-foreground" role="status" data-test="communication-loading">A preparar o rascunho…</p>

            <div v-else-if="failed && draft === null" class="space-y-2" role="alert">
                <p class="text-sm text-red-600">Não foi possível preparar o rascunho.</p>
                <button type="button" class="min-h-11 rounded-md border border-border px-3 text-sm hover:bg-muted/40" @click="start">Tentar novamente</button>
            </div>

            <template v-else-if="draft !== null">
                <label class="block text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Destinatário</span>
                    <select
                        :value="selectedKey ?? ''"
                        class="min-h-11 w-full rounded-md border border-border bg-background px-2"
                        data-test="communication-recipient"
                        @change="onRecipientChange"
                    >
                        <option v-for="recipient in recipients" :key="recipient.key" :value="recipient.key">{{ recipient.label }}</option>
                    </select>
                </label>

                <p v-if="!draft.individual" class="text-xs text-muted-foreground">
                    Registo da turma inteira: não há rascunho para os encarregados de educação.
                </p>

                <div v-if="draft.has_description" class="space-y-2">
                    <label class="flex min-h-11 items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            class="size-4 rounded border-border"
                            :checked="includeDescription"
                            :disabled="loading"
                            data-test="communication-include-description"
                            @change="onDescriptionToggle"
                        />
                        Incluir a descrição escrita
                    </label>
                    <div>
                        <p id="communication-original-description" class="mb-1 text-xs text-muted-foreground">Descrição original (só para consulta)</p>
                        <p
                            class="rounded-md border border-dashed border-border bg-muted/30 px-3 py-2 text-sm whitespace-pre-wrap"
                            aria-labelledby="communication-original-description"
                            data-test="communication-original-description"
                        >{{ draft.description }}</p>
                    </div>
                </div>

                <p v-if="draft.needs_description" class="text-xs text-amber-700 dark:text-amber-400" data-test="communication-needs-description">
                    Este tipo de registo diz-se pela descrição. Inclua-a ou complete o texto antes de copiar.
                </p>

                <p v-if="failed" class="text-xs text-red-600" role="alert">Não foi possível atualizar o rascunho. Tente novamente.</p>

                <label class="block text-sm">
                    <span class="mb-1 block text-xs text-muted-foreground">Texto (pode editar)</span>
                    <textarea
                        ref="textarea"
                        v-model="text"
                        rows="12"
                        class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm"
                        data-test="communication-text"
                    />
                </label>

                <div class="flex flex-wrap items-center justify-end gap-3">
                    <p class="mr-auto text-xs text-muted-foreground">Copiar não envia nada. A comunicação é feita por si, na plataforma que usar.</p>
                    <span v-if="copyFeedback" class="text-xs text-muted-foreground" role="status" data-test="communication-copy-feedback">{{ copyFeedback }}</span>
                    <button
                        type="button"
                        class="min-h-11 rounded-md border border-border px-3 text-sm hover:bg-muted/40"
                        @click="close"
                    >
                        Fechar
                    </button>
                    <button
                        type="button"
                        class="min-h-11 rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground hover:opacity-90 disabled:opacity-50"
                        :disabled="text.trim() === ''"
                        data-test="communication-copy"
                        @click="copy"
                    >
                        Copiar texto
                    </button>
                </div>
            </template>
        </DialogScrollContent>
    </Dialog>
</template>
