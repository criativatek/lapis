<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const props = withDefaults(
    defineProps<{
        /** The largest copy this server lets through on a restore (UploadLimit). */
        maxUploadBytes?: number;
        maxUploadLabel?: string;
        /** Set when the server refused a request too big to read. */
        tooLarge?: string | null;
    }>(),
    { maxUploadBytes: 0, maxUploadLabel: '', tooLarge: null },
);

const form = useForm<{ file: File | null; secret: string }>({
    file: null,
    secret: '',
});

// A protected copy is recognised by the server; the field shows up with the
// file, and stays open once the server asked for it.
const askSecret = computed(
    () =>
        (form.file !== null && form.file.name.toLowerCase().endsWith('.zip')) ||
        Boolean(form.errors.secret),
);

const fileName = computed(() => form.file?.name ?? null);

const fileDetail = computed(() => {
    if (form.file === null) {
        return null;
    }

    const kilobytes = Math.max(1, Math.round(form.file.size / 1024));

    return `${kilobytes} KB`;
});

// Checked here, before sending: a file bigger than the server takes never reaches the
// application, and the teacher would only see the request fail.
const tooBig = computed(
    () =>
        form.file !== null &&
        props.maxUploadBytes > 0 &&
        form.file.size > props.maxUploadBytes,
);

const tooLargeText = computed(
    () =>
        `Esta cópia é maior do que o que este servidor aceita no restauro${props.maxUploadLabel ? ` (até ${props.maxUploadLabel})` : ''}. Se a exportou com fotografias, exporte-a de novo sem fotografias; a cópia continua a abrir fora do Lapispro.`,
);

// What the server said about the last send: refused before the application by the PHP limit
// (the page was reloaded with the explanation) or by the web server in front of it (a 413 that
// never reaches the application). Both are forgotten once another file is chosen.
const serverTooLarge = ref<string | null>(props.tooLarge);
const refusedBySize = ref(false);

const sizeError = computed(() => {
    if (tooBig.value) {
        return tooLargeText.value;
    }

    // The answer to the last send wins over an older explanation.
    if (form.errors.file) {
        return null;
    }

    return refusedBySize.value ? tooLargeText.value : serverTooLarge.value;
});

function onFile(event: Event): void {
    const input = event.target as HTMLInputElement;
    form.file = input.files?.[0] ?? null;
    serverTooLarge.value = null;
    refusedBySize.value = false;
    // Same reasoning as the correction-import wizard: re-selecting an
    // export saved over an identical path/name would otherwise not fire
    // a change event at all.
    input.value = '';
}

function submit(): void {
    refusedBySize.value = false;
    form.post('/data-imports', {
        forceFormData: true,
        onHttpException: (response?: { status?: number }) => {
            // The web server refused a file bigger than it takes: said here, in pt-PT, with the
            // way out, instead of its own error page.
            if (response?.status === 413) {
                serverTooLarge.value = null;
                refusedBySize.value = true;

                return false;
            }

            return true;
        },
        // The page is kept across the redirect (preserveState), so setup does not run again:
        // the explanation of a request the server refused arrives in the new props.
        onSuccess: (page) => {
            serverTooLarge.value =
                (page.props.tooLarge as string | null | undefined) ?? null;
        },
        // Emptied by hand, never `form.reset()`: after a success (also the redirect of a request
        // the server refused) `useForm` makes the values just sent the new defaults.
        onFinish: () => {
            form.secret = '';
        },
    });
}
</script>

<template>
    <Head title="Importar dados" />

    <div class="mx-auto w-full max-w-2xl space-y-6 p-4">
        <div>
            <Heading
                title="Importar dados"
                description="Restaure dados a partir de uma exportação criada pelo Lapispro."
            />
            <Link
                href="/settings/profile"
                class="text-sm text-muted-foreground hover:underline"
                >← Configuração</Link
            >
        </div>

        <form class="space-y-5" @submit.prevent="submit">
            <div class="space-y-1.5">
                <span id="import-file-label" class="block text-sm font-medium"
                    >Ficheiro</span
                >

                <div class="flex flex-wrap items-center gap-3">
                    <input
                        id="import-file"
                        type="file"
                        accept=".zip,.json,application/zip,application/json"
                        class="peer sr-only"
                        aria-labelledby="import-file-label"
                        :aria-describedby="
                            form.errors.file
                                ? 'import-file-error'
                                : 'import-file-hint'
                        "
                        @change="onFile"
                    />
                    <label
                        for="import-file"
                        class="inline-flex cursor-pointer items-center rounded-md border border-input bg-background px-4 py-2 text-sm font-medium peer-focus-visible:ring-2 peer-focus-visible:ring-offset-2 hover:bg-muted/60 focus-visible:ring-ring"
                    >
                        {{
                            fileName === null
                                ? 'Selecionar ficheiro'
                                : 'Alterar ficheiro'
                        }}
                    </label>
                    <span
                        class="text-sm"
                        :class="
                            fileName === null
                                ? 'text-muted-foreground'
                                : 'font-medium'
                        "
                    >
                        {{ fileName ?? 'nenhum ficheiro selecionado' }}
                    </span>
                </div>

                <p v-if="fileDetail" class="text-xs text-muted-foreground">
                    {{ fileDetail }}
                </p>

                <p id="import-file-hint" class="text-xs text-muted-foreground">
                    Aceita o ZIP completo de uma exportação do Lapispro, ou
                    apenas o ficheiro backup-lapis.json. O ficheiro é guardado
                    temporariamente em privado e eliminado após a importação ou
                    cancelamento.<template v-if="props.maxUploadLabel">
                        Neste servidor, até
                        {{ props.maxUploadLabel }}.</template
                    >
                </p>
                <p
                    v-if="sizeError"
                    id="import-file-size"
                    role="alert"
                    class="text-sm text-destructive"
                    data-test="import-too-large"
                >
                    {{ sizeError }}
                </p>
                <p
                    v-else-if="form.errors.file"
                    id="import-file-error"
                    class="text-sm text-destructive"
                >
                    {{ form.errors.file }}
                </p>
            </div>

            <div v-if="askSecret" class="space-y-1.5">
                <Label for="import-secret"
                    >Palavra-passe ou chave de recuperação</Label
                >
                <Input
                    id="import-secret"
                    v-model="form.secret"
                    type="password"
                    autocomplete="one-time-code"
                    spellcheck="false"
                    :aria-describedby="
                        form.errors.secret
                            ? 'import-secret-error'
                            : 'import-secret-hint'
                    "
                />
                <p
                    id="import-secret-hint"
                    class="text-xs text-muted-foreground"
                >
                    Só para cópias protegidas com palavra-passe. Escreva a
                    palavra-passe que escolheu ao exportar, ou a chave de
                    recuperação (oito grupos de cinco letras e números).
                </p>
                <p
                    v-if="form.errors.secret"
                    id="import-secret-error"
                    class="text-sm text-destructive"
                >
                    {{ form.errors.secret }}
                </p>
            </div>

            <div class="flex items-center gap-3 border-t border-border pt-5">
                <Button
                    type="submit"
                    :disabled="form.processing || form.file === null || tooBig"
                >
                    {{ form.processing ? 'A analisar…' : 'Analisar ficheiro' }}
                </Button>
                <span
                    v-if="form.file === null"
                    class="text-xs text-muted-foreground"
                >
                    Selecione um ficheiro para poder analisar.
                </span>
            </div>

            <p class="text-xs text-muted-foreground">
                A análise apenas lê o ficheiro. Nenhum dado é criado até
                confirmar a importação no passo seguinte.
            </p>
        </form>
    </div>
</template>
