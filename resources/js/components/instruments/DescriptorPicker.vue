<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Check, ListChecks, Plus } from '@lucide/vue';
import { computed, nextTick, ref, useId, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useLazyJson } from '@/composables/useLazyJson';
import { containsDescriptor, createDescriptor, lastDimension, rememberDimension, withDescriptor, withoutDescriptor } from '@/lib/descriptors';
import type { DescriptorDimensionValue, DescriptorPickerPayload, PickerDescriptor } from '@/lib/descriptors';

/**
 * O SELETOR RÁPIDO DE DESCRITORES (P8.2, D2), dentro do editor da observação de um aluno (o mesmo na
 * grelha e no separador «Comentários»). Recolhido por omissão: quem não usa descritores não vê nada
 * além de um botão. Aberto, mostra os descritores da biblioteca pessoal (e os partilhados por colegas
 * da escola) por tipo; um toque acrescenta o texto, tal como está na biblioteca, numa linha própria;
 * outro toque no mesmo tira-o. Sem teclado obrigatório e sem texto inventado.
 *
 * A lista lê-se a pedido, de cada vez que se abre (`descriptors.picker`), para trazer o que se
 * acabou de criar noutro separador. O servidor manda no máximo `per_dimension` por tipo: com mais, a
 * pesquisa passa a perguntar ao servidor (`?q=`). Criar um descritor aqui é opcional e guarda-o na
 * biblioteca; o tipo usado da última vez vem pré-selecionado.
 */
const props = defineProps<{
    text: string;
    disabled?: boolean;
}>();

const emit = defineEmits<{ 'update:text': [value: string] }>();

const page = usePage();
const impersonating = computed(() => Boolean(page.props.impersonating));
const open = ref(false);
const panelId = useId();
const filter = ref('');
/** A pesquisa enviada ao servidor (só quando a lista vem cortada). */
const serverQuery = ref('');
const lazy = useLazyJson<DescriptorPickerPayload>(() => (serverQuery.value === '' ? '/descritores/seletor' : `/descritores/seletor?q=${encodeURIComponent(serverQuery.value)}`));
const loading = ref(false);
const added = ref<PickerDescriptor[]>([]);
const announcement = ref('');

const creating = ref(false);
const newDimension = ref<DescriptorDimensionValue | ''>(lastDimension());
const newText = ref('');
const createError = ref<string | null>(null);
/** O servidor pediu confirmação (uma palavra em minúsculas coincide com o nome de um aluno). */
const confirmMessage = ref<string | null>(null);
const saving = ref(false);
const newButton = ref<HTMLButtonElement | null>(null);
const newTextInput = ref<{ $el?: HTMLElement } | null>(null);

/** A partir de quantos descritores aparece o campo para filtrar (descoberta progressiva). */
const FILTER_FROM = 12;

/** A última lista lida com sucesso: uma releitura falhada não a esconde. */
const lastGood = ref<DescriptorPickerPayload | null>(null);
/** A lista completa (sem pesquisa): o que se mostra quando a pesquisa se apaga. */
const unfiltered = ref<DescriptorPickerPayload | null>(null);

const descriptors = computed<PickerDescriptor[]>(() => {
    const loaded = lastGood.value?.descriptors ?? [];
    const known = new Set(loaded.map((descriptor) => descriptor.ulid));

    return [...loaded, ...added.value.filter((descriptor) => !known.has(descriptor.ulid))];
});

const truncated = computed(() => unfiltered.value?.truncated === true);
const dimensions = computed(() => lastGood.value?.dimensions ?? []);
const manageUrl = computed(() => lastGood.value?.manage_url ?? '/descritores');
const showFilter = computed(() => truncated.value || descriptors.value.length >= FILTER_FROM || filter.value !== '');

function fold(value: string): string {
    return value.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
}

const filtered = computed(() => {
    const needle = fold(filter.value);

    return needle === '' ? descriptors.value : descriptors.value.filter((descriptor) => fold(descriptor.text).includes(needle));
});

function inDimension(dimension: DescriptorDimensionValue): PickerDescriptor[] {
    return filtered.value.filter((descriptor) => descriptor.dimension === dimension);
}

/** Cada leitura tem um número: uma resposta que chega depois de outra mais recente ignora-se. */
let requestSeq = 0;

async function load(): Promise<void> {
    const request = ++requestSeq;
    loading.value = true;

    try {
        await lazy.load();

        if (request !== requestSeq) {
            return;
        }

        if (!lazy.failed.value && lazy.data.value) {
            lastGood.value = lazy.data.value;

            if (serverQuery.value === '') {
                unfiltered.value = lazy.data.value;
            }
        }
    } finally {
        if (request === requestSeq) {
            loading.value = false;
        }
    }
}

let searchTimer: ReturnType<typeof setTimeout> | null = null;

// Lista cortada: a pesquisa pergunta ao servidor (com uma pequena pausa); sem corte, filtra aqui.
watch(filter, (value) => {
    if (!truncated.value) {
        return;
    }

    if (searchTimer !== null) {
        clearTimeout(searchTimer);
    }

    // Filtro vazio: a lista completa volta logo, e uma pesquisa ainda a caminho deixa de contar.
    if (value.trim() === '') {
        requestSeq++;
        serverQuery.value = '';
        loading.value = false;

        if (unfiltered.value !== null) {
            lastGood.value = unfiltered.value;
        }

        return;
    }

    searchTimer = setTimeout(() => {
        serverQuery.value = value.trim();
        void load();
    }, 300);
});

async function toggleOpen(): Promise<void> {
    open.value = !open.value;

    if (open.value) {
        await load();
    }
}

function isChosen(descriptor: PickerDescriptor): boolean {
    return containsDescriptor(props.text, descriptor.text);
}

function choose(descriptor: PickerDescriptor): void {
    if (props.disabled) {
        return;
    }

    if (isChosen(descriptor)) {
        emit('update:text', withoutDescriptor(props.text, descriptor.text));
        announcement.value = `Retirado: ${descriptor.text}`;
    } else {
        emit('update:text', withDescriptor(props.text, descriptor.text));
        announcement.value = `Acrescentado: ${descriptor.text}`;
    }
}

async function openForm(): Promise<void> {
    creating.value = true;
    createError.value = null;
    confirmMessage.value = null;
    await nextTick();
    newTextInput.value?.$el?.focus();
}

async function closeForm(): Promise<void> {
    creating.value = false;
    confirmMessage.value = null;
    createError.value = null;
    await nextTick();
    newButton.value?.focus();
}

function pickDimension(dimension: DescriptorDimensionValue): void {
    newDimension.value = dimension;
    rememberDimension(dimension);
}

async function saveNew(confirm = false): Promise<void> {
    if (saving.value) {
        return;
    }

    if (newDimension.value === '' || newText.value.trim() === '') {
        createError.value = newDimension.value === '' ? 'Escolha o tipo do descritor.' : 'Escreva o texto do descritor.';

        return;
    }

    saving.value = true;
    createError.value = null;

    const result = await createDescriptor(newDimension.value, newText.value, confirm);

    saving.value = false;

    if ('confirm' in result) {
        confirmMessage.value = result.confirm;

        return;
    }

    if ('error' in result) {
        confirmMessage.value = null;
        createError.value = result.error;

        return;
    }

    rememberDimension(result.descriptor.dimension);
    added.value = [...added.value, result.descriptor];
    newText.value = '';

    // Acrescenta, nunca tira: se a linha já estava escrita (ou o descritor foi reativado), fica como está.
    if (!isChosen(result.descriptor)) {
        choose(result.descriptor);
    } else {
        announcement.value = `Guardado na biblioteca: ${result.descriptor.text}`;
    }

    await closeForm();
}
</script>

<template>
    <div class="space-y-2" data-testid="descriptor-picker">
        <Button
            type="button"
            variant="outline"
            size="sm"
            class="min-h-11 sm:min-h-9"
            :aria-expanded="open"
            :aria-controls="panelId"
            :disabled="disabled"
            data-testid="descriptor-picker-toggle"
            @click="toggleOpen"
        >
            <ListChecks class="size-4" aria-hidden="true" />
            Descritores
        </Button>

        <div v-show="open" :id="panelId" class="space-y-3 rounded-lg border border-border p-3" data-testid="descriptor-picker-panel">
            <p v-if="loading && lastGood === null" class="text-sm text-muted-foreground" role="status">A carregar os descritores…</p>
            <p v-else-if="lazy.failed.value && lastGood === null" class="text-sm text-destructive" role="alert" data-testid="descriptor-picker-error">
                Não foi possível ler os descritores.
                <button type="button" class="min-h-11 underline underline-offset-2 sm:min-h-0" @click="load()">Tentar de novo</button>
            </p>
            <template v-else>
                <p v-if="descriptors.length === 0 && filter === ''" class="text-sm text-muted-foreground" data-testid="descriptor-picker-empty">
                    Ainda não há descritores. Um descritor é um texto que serve para vários alunos, como «Interpreta enunciados com várias etapas».
                </p>
                <template v-else>
                    <p class="text-xs text-muted-foreground">Um toque acrescenta o texto, tal como está na biblioteca; outro toque tira-o.</p>
                    <Input
                        v-if="showFilter"
                        v-model="filter"
                        type="search"
                        class="h-11 sm:h-9"
                        placeholder="Procurar descritores…"
                        aria-label="Procurar descritores"
                        data-testid="descriptor-picker-filter"
                    />
                    <p v-if="truncated && filter === ''" class="text-xs text-muted-foreground" data-testid="descriptor-picker-truncated">
                        Mostram-se os primeiros {{ unfiltered?.per_dimension }} de cada tipo. Procure para encontrar os outros.
                    </p>
                    <p v-if="filtered.length === 0 && filter !== ''" class="text-sm text-muted-foreground" role="status">Nenhum descritor com este texto.</p>
                    <div class="space-y-3">
                        <div v-for="dimension in dimensions" v-show="inDimension(dimension.value).length > 0" :key="dimension.value" role="group" :aria-label="dimension.label">
                            <p class="mb-1 text-xs font-medium text-muted-foreground">{{ dimension.label }}</p>
                            <div class="flex flex-wrap gap-1.5">
                                <button
                                    v-for="descriptor in inDimension(dimension.value)"
                                    :key="descriptor.ulid"
                                    type="button"
                                    class="inline-flex min-h-11 max-w-full items-center gap-1 rounded-2xl border px-3 py-1 text-left text-sm wrap-anywhere transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:opacity-50 sm:min-h-9"
                                    :class="isChosen(descriptor) ? 'border-primary bg-primary/10 text-foreground' : 'border-border bg-background hover:bg-muted'"
                                    :aria-pressed="isChosen(descriptor)"
                                    :disabled="disabled"
                                    data-testid="descriptor-option"
                                    @click="choose(descriptor)"
                                >
                                    <Check v-if="isChosen(descriptor)" class="size-3.5 shrink-0" aria-hidden="true" />
                                    {{ descriptor.text }}
                                    <span v-if="!descriptor.mine" class="text-xs text-muted-foreground">· de um colega</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </template>

                <div v-if="!impersonating">
                    <button
                        v-if="!creating"
                        ref="newButton"
                        type="button"
                        class="inline-flex min-h-11 items-center gap-1 text-sm text-primary underline-offset-2 hover:underline sm:min-h-9"
                        data-testid="descriptor-picker-new"
                        @click="openForm"
                    >
                        <Plus class="size-4" aria-hidden="true" /> Novo descritor
                    </button>
                    <form
                        v-else
                        class="space-y-2"
                        data-testid="descriptor-picker-form"
                        @submit.prevent="saveNew(false)"
                        @keydown.esc.stop.prevent="closeForm"
                    >
                        <div class="flex flex-wrap gap-1.5" role="group" aria-label="Tipo do descritor">
                            <button
                                v-for="dimension in dimensions"
                                :key="dimension.value"
                                type="button"
                                class="min-h-11 rounded-full border px-3 text-sm sm:min-h-9"
                                :class="newDimension === dimension.value ? 'border-primary bg-primary/10' : 'border-border hover:bg-muted'"
                                :aria-pressed="newDimension === dimension.value"
                                data-testid="descriptor-picker-dimension"
                                @click="pickDimension(dimension.value)"
                            >
                                {{ dimension.label }}
                            </button>
                        </div>
                        <Input
                            ref="newTextInput"
                            v-model="newText"
                            maxlength="200"
                            class="h-11 sm:h-9"
                            aria-label="Texto do novo descritor"
                            placeholder="Sem nomes nem dados de alunos"
                            data-testid="descriptor-picker-text"
                            @update:model-value="confirmMessage = null"
                        />
                        <InputError :message="createError ?? undefined" />
                        <div v-if="confirmMessage" class="space-y-2 rounded-md border border-amber-300 bg-amber-50 p-2 text-sm dark:border-amber-700 dark:bg-amber-950" role="alert" data-testid="descriptor-picker-confirm">
                            <p>{{ confirmMessage }}</p>
                            <Button type="button" size="sm" variant="outline" class="min-h-11 sm:min-h-9" :disabled="saving" data-testid="descriptor-picker-confirm-save" @click="saveNew(true)">
                                Não se refere a um aluno: guardar
                            </Button>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <Button type="submit" size="sm" class="min-h-11 sm:min-h-9" :disabled="saving" data-testid="descriptor-picker-save">Guardar e acrescentar</Button>
                            <Button type="button" size="sm" variant="ghost" class="min-h-11 sm:min-h-9" data-testid="descriptor-picker-cancel" @click="closeForm">Cancelar</Button>
                        </div>
                    </form>
                </div>
            </template>
            <a :href="manageUrl" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center text-xs text-muted-foreground underline underline-offset-2 hover:text-foreground sm:min-h-0" data-testid="descriptor-picker-manage">
                Gerir descritores (abre noutro separador)
            </a>
            <p class="sr-only" aria-live="polite">{{ announcement }}</p>
        </div>
    </div>
</template>
