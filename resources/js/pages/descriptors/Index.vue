<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { Archive, Pencil, RotateCcw, Share2 } from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useUnsavedSource } from '@/composables/useUnsavedForms';
import { lastDimension, rememberDimension } from '@/lib/descriptors';
import type { DescriptorDimensionOption, DescriptorDimensionValue } from '@/lib/descriptors';

/**
 * «Descritores» (P8.2, D2): a biblioteca pessoal das aprendizagens consolidadas, das dificuldades e
 * das orientações que o professor escolhe, com um toque, ao escrever a observação de um aluno num
 * elemento de avaliação. Transversal: serve qualquer turma. Sem dados de alunos.
 *
 * Alterar ou arquivar não muda nenhuma observação onde o descritor já foi usado: a escolha copia o
 * texto. Arquivar nunca apaga. Numa instituição, o dono pode partilhar com a escola (só leitura).
 */
type Descriptor = { ulid: string; dimension: DescriptorDimensionValue; text: string; shared: boolean; archived: boolean };
type SharedDescriptor = { ulid: string; dimension: DescriptorDimensionValue; text: string; author: string | null };

const props = defineProps<{
    descriptors: Descriptor[];
    sharedByColleagues: SharedDescriptor[];
    dimensions: DescriptorDimensionOption[];
    canShare: boolean;
    max: number;
    textMax: number;
}>();

const page = usePage();
const impersonating = computed(() => Boolean(page.props.impersonating));
const errors = computed(() => (page.props.errors ?? {}) as Record<string, string>);

const active = computed(() => props.descriptors.filter((descriptor) => !descriptor.archived));
const archived = computed(() => props.descriptors.filter((descriptor) => descriptor.archived));

function ofDimension<T extends { dimension: DescriptorDimensionValue }>(list: T[], dimension: DescriptorDimensionValue): T[] {
    return list.filter((descriptor) => descriptor.dimension === dimension);
}

function dimensionLabel(dimension: DescriptorDimensionValue): string {
    return props.dimensions.find((option) => option.value === dimension)?.label ?? '';
}

// O tipo usado da última vez vem pré-selecionado (neste aparelho).
const draft = reactive<{ dimension: DescriptorDimensionValue | ''; text: string }>({ dimension: lastDimension(), text: '' });
const editing = ref<string | null>(null);
const edit = reactive<{ dimension: DescriptorDimensionValue | ''; text: string }>({ dimension: '', text: '' });
const processing = ref(false);
/** De onde veio o último pedido: o erro aparece junto do que o originou. */
const lastSource = ref<string>('create');
/** O texto enviado no último pedido: o aviso de confirmação só vale para ele e some ao editar. */
const sentText = ref<string | null>(null);

const options = { preserveScroll: true, onFinish: () => (processing.value = false) };

/** `confirm`: o professor confirmou que a palavra em minúsculas não se refere a um aluno. */
function create(confirm = false): void {
    lastSource.value = 'create';
    sentText.value = draft.text;
    processing.value = true;
    router.post('/descritores', { dimension: draft.dimension, text: draft.text, ...(confirm ? { confirm: true } : {}) }, {
        ...options,
        onSuccess: () => {
            if (draft.dimension !== '') {
                rememberDimension(draft.dimension);
            }

            draft.text = '';
        },
    });
}

function startEdit(descriptor: Descriptor): void {
    // Outra alteração por guardar: pergunta antes de a deixar.
    if (editing.value !== null && editing.value !== descriptor.ulid && editIsDirty()) {
        unsavedEdit.request(() => beginEdit(descriptor));

        return;
    }

    beginEdit(descriptor);
}

function beginEdit(descriptor: Descriptor): void {
    lastSource.value = `edit:${descriptor.ulid}`;
    editing.value = descriptor.ulid;
    edit.dimension = descriptor.dimension;
    edit.text = descriptor.text;
}

function editIsDirty(): boolean {
    const descriptor = props.descriptors.find((candidate) => candidate.ulid === editing.value);

    return descriptor !== undefined && (edit.text !== descriptor.text || edit.dimension !== descriptor.dimension);
}

useUnsavedSource({
    label: 'Descritor novo',
    // Arquivar, partilhar ou reativar outro descritor não perde o que se está a escrever.
    pageWritesPass: true,
    isDirty: () => draft.text.trim() !== '',
    isSubmitting: () => processing.value,
    discard: () => {
        draft.text = '';
    },
});

const unsavedEdit = useUnsavedSource({
    label: 'Alteração de um descritor',
    pageWritesPass: true,
    isDirty: editIsDirty,
    isSubmitting: () => processing.value,
    discard: () => (editing.value = null),
});

function cancelEdit(): void {
    unsavedEdit.request(() => (editing.value = null));
}

function saveEdit(descriptor: Descriptor, confirm = false): void {
    lastSource.value = `edit:${descriptor.ulid}`;
    sentText.value = edit.text;
    processing.value = true;
    router.put(`/descritores/${descriptor.ulid}`, { dimension: edit.dimension, text: edit.text, ...(confirm ? { confirm: true } : {}) }, {
        ...options,
        onSuccess: () => (editing.value = null),
    });
}

function archive(descriptor: Descriptor): void {
    router.post(`/descritores/${descriptor.ulid}/arquivar`, {}, { preserveScroll: true });
}

function restore(descriptor: Descriptor): void {
    lastSource.value = `restore:${descriptor.ulid}`;
    router.post(`/descritores/${descriptor.ulid}/reativar`, {}, { preserveScroll: true });
}

function toggleShare(descriptor: Descriptor): void {
    lastSource.value = `share:${descriptor.ulid}`;
    router.put(`/descritores/${descriptor.ulid}/partilha`, { shared: !descriptor.shared }, { preserveScroll: true });
}
</script>

<template>
    <Head title="Descritores" />

    <div class="mx-auto w-full max-w-4xl space-y-5 p-4">
        <PageHeader
            title="Descritores"
            description="Aprendizagens consolidadas, dificuldades e orientações, escritas uma vez e escolhidas com um toque ao escrever a observação de um aluno num elemento de avaliação."
        />

        <section class="space-y-3 rounded-xl border border-border p-4" aria-labelledby="descriptor-new" data-testid="descriptor-create">
            <h2 id="descriptor-new" class="text-sm font-semibold">Novo descritor</h2>
            <form class="grid gap-3 sm:grid-cols-[minmax(0,14rem)_minmax(0,1fr)]" @submit.prevent="create()">
                <div class="grid gap-1.5">
                    <Label for="descriptor-dimension">Tipo</Label>
                    <NativeSelect id="descriptor-dimension" v-model="draft.dimension" class="min-h-11" required data-testid="descriptor-dimension">
                        <option value="" disabled>Escolher…</option>
                        <option v-for="option in dimensions" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </NativeSelect>
                    <InputError :message="lastSource === 'create' ? errors.dimension : undefined" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="descriptor-text">Texto</Label>
                    <Input id="descriptor-text" v-model="draft.text" class="min-h-11" :maxlength="textMax" required data-testid="descriptor-text" placeholder="Ex.: Interpreta enunciados com várias etapas" />
                    <InputError :message="lastSource === 'create' ? errors.text : undefined" />
                </div>
                <div v-if="lastSource === 'create' && errors.confirm && draft.text === sentText" class="space-y-2 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm sm:col-span-2 dark:border-amber-700 dark:bg-amber-950" role="alert" data-testid="descriptor-confirm">
                    <p>{{ errors.confirm }}</p>
                    <Button type="button" variant="outline" class="min-h-11" :disabled="processing" data-testid="descriptor-confirm-save" @click="create(true)">Não se refere a um aluno: guardar</Button>
                </div>
                <p class="text-xs text-muted-foreground sm:col-span-2">
                    Serve para vários alunos e para qualquer turma: sem nomes nem dados de alunos. O texto entra na observação tal como está escrito aqui.
                </p>
                <Button type="submit" class="min-h-11 sm:justify-self-start" :disabled="processing || impersonating" data-testid="descriptor-save">Guardar descritor</Button>
            </form>
        </section>

        <p v-if="active.length === 0" class="text-sm text-muted-foreground" data-testid="descriptor-empty">
            Ainda não há descritores. Os que guardar ficam disponíveis no botão «Descritores» das observações de cada aluno, na grelha e em «Comentários».
        </p>

        <section
            v-for="option in dimensions"
            v-show="ofDimension(active, option.value).length > 0"
            :key="option.value"
            class="space-y-2"
            :aria-labelledby="`descriptor-group-${option.value}`"
            :data-testid="`descriptor-group-${option.value}`"
        >
            <h2 :id="`descriptor-group-${option.value}`" class="text-sm font-semibold">{{ option.label }}</h2>
            <ul class="space-y-2">
                <li v-for="descriptor in ofDimension(active, option.value)" :key="descriptor.ulid" class="rounded-lg border border-border p-3" data-testid="descriptor-row">
                    <form v-if="editing === descriptor.ulid" class="grid gap-2 sm:grid-cols-[minmax(0,14rem)_minmax(0,1fr)]" @submit.prevent="saveEdit(descriptor)">
                        <NativeSelect v-model="edit.dimension" class="min-h-11" aria-label="Tipo">
                            <option v-for="choice in dimensions" :key="choice.value" :value="choice.value">{{ choice.label }}</option>
                        </NativeSelect>
                        <Input v-model="edit.text" class="min-h-11" :maxlength="textMax" aria-label="Texto do descritor" />
                        <InputError class="sm:col-span-2" :message="lastSource === `edit:${descriptor.ulid}` ? (errors.text ?? errors.dimension) : undefined" />
                        <div v-if="lastSource === `edit:${descriptor.ulid}` && errors.confirm && edit.text === sentText" class="space-y-2 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm sm:col-span-2 dark:border-amber-700 dark:bg-amber-950" role="alert">
                            <p>{{ errors.confirm }}</p>
                            <Button type="button" variant="outline" class="min-h-11" :disabled="processing" @click="saveEdit(descriptor, true)">Não se refere a um aluno: guardar</Button>
                        </div>
                        <p class="text-xs text-muted-foreground sm:col-span-2">As observações onde já foi usado ficam como estavam.</p>
                        <div class="flex gap-2 sm:col-span-2">
                            <Button type="submit" class="min-h-11" :disabled="processing">Guardar</Button>
                            <Button type="button" variant="ghost" class="min-h-11" @click="cancelEdit">Cancelar</Button>
                        </div>
                    </form>
                    <div v-else class="flex flex-wrap items-start justify-between gap-2">
                        <p class="min-w-0 text-sm wrap-anywhere">
                            {{ descriptor.text }}
                            <Badge v-if="descriptor.shared" variant="secondary" class="ml-1">Partilhado com a escola</Badge>
                        </p>
                        <div class="flex flex-wrap gap-1">
                            <Button type="button" variant="ghost" class="min-h-11" :disabled="impersonating" :aria-label="`Alterar «${descriptor.text}»`" @click="startEdit(descriptor)">
                                <Pencil class="size-4" aria-hidden="true" /> Alterar
                            </Button>
                            <Button
                                v-if="canShare"
                                type="button"
                                variant="ghost"
                                class="min-h-11"
                                :disabled="impersonating"
                                :aria-label="descriptor.shared ? `Deixar de partilhar «${descriptor.text}»` : `Partilhar «${descriptor.text}» com a escola`"
                                data-testid="descriptor-share"
                                @click="toggleShare(descriptor)"
                            >
                                <Share2 class="size-4" aria-hidden="true" /> {{ descriptor.shared ? 'Deixar de partilhar' : 'Partilhar com a escola' }}
                            </Button>
                            <Button type="button" variant="ghost" class="min-h-11" :disabled="impersonating" :aria-label="`Arquivar «${descriptor.text}»`" data-testid="descriptor-archive" @click="archive(descriptor)">
                                <Archive class="size-4" aria-hidden="true" /> Arquivar
                            </Button>
                        </div>
                        <InputError class="w-full" :message="lastSource === `share:${descriptor.ulid}` ? errors.shared : undefined" />
                    </div>
                </li>
            </ul>
        </section>

        <section v-if="canShare && sharedByColleagues.length > 0" class="space-y-2" aria-labelledby="descriptor-shared" data-testid="descriptor-shared">
            <h2 id="descriptor-shared" class="text-sm font-semibold">Partilhados por colegas da escola</h2>
            <p class="text-xs text-muted-foreground">Aparecem também no seletor. Só quem os escreveu os altera.</p>
            <ul class="space-y-2">
                <li v-for="descriptor in sharedByColleagues" :key="descriptor.ulid" class="rounded-lg border border-border p-3">
                    <p class="text-sm wrap-anywhere">{{ descriptor.text }}</p>
                    <p class="text-xs text-muted-foreground">{{ dimensionLabel(descriptor.dimension) }}<template v-if="descriptor.author"> · {{ descriptor.author }}</template></p>
                </li>
            </ul>
        </section>

        <details v-if="archived.length > 0" data-testid="descriptor-archived">
            <summary class="flex min-h-11 cursor-pointer items-center text-sm font-semibold">Arquivados ({{ archived.length }})</summary>
            <ul class="mt-2 space-y-2">
                <li v-for="descriptor in archived" :key="descriptor.ulid" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-dashed p-3">
                    <p class="min-w-0 text-sm wrap-anywhere">
                        {{ descriptor.text }}
                        <span class="text-xs text-muted-foreground"> · {{ dimensionLabel(descriptor.dimension) }}</span>
                    </p>
                    <Button type="button" variant="ghost" class="min-h-11" :disabled="impersonating" :aria-label="`Reativar «${descriptor.text}»`" @click="restore(descriptor)">
                        <RotateCcw class="size-4" aria-hidden="true" /> Reativar
                    </Button>
                    <InputError class="w-full" :message="lastSource === `restore:${descriptor.ulid}` ? errors.restore : undefined" />
                </li>
            </ul>
        </details>

        <p class="text-xs text-muted-foreground">
            Escolher um descritor copia o texto para a observação. Alterar ou arquivar um descritor não muda as observações onde já foi usado. Máximo de {{ max }} descritores ativos.
        </p>
    </div>
</template>
