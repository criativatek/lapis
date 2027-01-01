<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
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

const sizeError = computed(() =>
    tooBig.value
        ? `Esta cópia é maior do que o que este servidor aceita no restauro (até ${props.maxUploadLabel}). Se a exportou com fotografias, exporte-a de novo sem fotografias; a cópia continua a abrir fora do Lapispro.`
        : props.tooLarge,
);

function onFile(event: Event): void {
    const input = event.target as HTMLInputElement;
    form.file = input.files?.[0] ?? null;
    // Same reasoning as the correction-import wizard: re-selecting an
    // export saved over an identical path/name would otherwise not fire
    // a change event at all.
    input.value = '';
}

function submit(): void {
    form.post('/data-imports', {
        forceFormData: true,
        onFinish: () => form.reset('secret'),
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
