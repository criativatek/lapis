<script setup lang="ts">
import { computed, ref, watch } from 'vue';

/**
 * The «Modelo» field of Admin → Inteligência Artificial: the vendor's own list,
 * with «Outro» for a name typed by hand.
 *
 * IT ONLY FILLS IN THE FORM. Nothing here saves anything, and no button or
 * warning changes the model by itself — the screen says when the choice is
 * still unsaved.
 *
 * THE LIST IS LOADED ON ITS OWN ONLY FOR THE SAVED VENDOR. There is one stored
 * credential and listing sends it to the vendor asked, so picking another one in
 * the form waits for an explicit click.
 */

type Model = {
    id: string;
    name: string;
    family: string;
    latest: boolean;
    recommended: boolean;
};

type ModelList = {
    status: 'ok' | 'unsupported' | 'no_credential' | 'failed' | 'suspended';
    models: Model[];
    message: string | null;
    /** The global AI switch is off: the vendor is not asked, and what is listed is the saved list. */
    suspended?: boolean;
};

const OTHER = '__other__';

const props = defineProps<{
    /** The vendor the form points at, and the one that is saved. */
    provider: string | null;
    savedProvider: string | null;
    savedModel: string | null;
    /** Changes when the stored credential does, which changes the list. */
    credentialSetAt: string | null;
    error?: string;
}>();

const model = defineModel<string>({ required: true });

const list = ref<ModelList | null>(null);
const loading = ref(false);
const typing = ref(false);
let sequence = 0;

const listable = computed(() => props.provider === 'anthropic' || props.provider === 'gemini');
const available = computed(() => list.value?.status === 'ok');
const models = computed(() => (available.value ? (list.value as ModelList).models : []));
const suspended = computed(() => list.value?.suspended === true || list.value?.status === 'suspended');
const isSavedProvider = computed(() => props.provider === props.savedProvider);

async function load(refresh = false): Promise<void> {
    const current = ++sequence;
    loading.value = true;

    let answer: ModelList;

    try {
        const query = new URLSearchParams({ provider: props.provider ?? '', ...(refresh ? { refresh: '1' } : {}) });
        const reply = await fetch(`/admin/ai/models?${query}`, { headers: { Accept: 'application/json' } });

        if (!reply.ok) {
            throw new Error(String(reply.status));
        }

        answer = (await reply.json()) as ModelList;
    } catch (failure) {
        const cause =
            failure instanceof Error && failure.message === '429'
                ? 'Demasiados pedidos seguidos. Aguarde um minuto.'
                : 'Não foi possível carregar a lista de modelos.';
        answer = { status: 'failed', models: [], message: `${cause} Pode escrever o nome do modelo à mão.` };
    }

    // A slower answer about a vendor no longer selected is dropped.
    if (current === sequence) {
        list.value = answer;
        loading.value = false;
    }
}

watch(
    () => [props.provider, props.savedProvider, props.credentialSetAt],
    () => {
        sequence++;
        list.value = null;
        loading.value = false;
        typing.value = false;

        if (listable.value && isSavedProvider.value) {
            void load();
        }
    },
    { immediate: true },
);

/** The listed model a name stands for: the id itself, or the undated alias of a dated one. */
function find(name: string): Model | undefined {
    return (
        models.value.find((entry) => entry.id === name) ??
        models.value.find((entry) => entry.id.startsWith(`${name}-`) && /^\d{8}$/.test(entry.id.slice(name.length + 1)))
    );
}

const selection = computed({
    get: () => (typing.value || (model.value !== '' && !models.value.some((entry) => entry.id === model.value)) ? OTHER : model.value),
    set: (value: string) => {
        typing.value = value === OTHER;

        if (value !== OTHER) {
            model.value = value;
        }
    },
});

function choose(id: string): void {
    typing.value = false;
    model.value = id;
}

function familyTitle(family: string): string {
    return family
        .split('-')
        .map((word) => word.charAt(0).toUpperCase() + word.slice(1))
        .join(' ');
}

const families = computed(() => {
    const groups = new Map<string, Model[]>();

    for (const entry of models.value) {
        groups.set(entry.family, [...(groups.get(entry.family) ?? []), entry]);
    }

    return [...groups].map(([family, entries]) => ({ family, title: familyTitle(family), entries }));
});

const newestPerFamily = computed(() => models.value.filter((entry) => entry.latest));

function optionLabel(entry: Model): string {
    const marks = [entry.latest ? 'mais recente' : null, entry.recommended ? 'recomendado' : null].filter(Boolean);

    return `${entry.name} — ${entry.id}${marks.length > 0 ? ` (${marks.join(', ')})` : ''}`;
}

const savedIsMissing = computed(
    () => available.value && isSavedProvider.value && !!props.savedModel && find(props.savedModel) === undefined,
);

/** The newest of the saved model's family, when the list puts it ahead of the saved one. */
const newer = computed(() => {
    const saved = isSavedProvider.value && props.savedModel ? find(props.savedModel) : undefined;

    if (saved === undefined) {
        return null;
    }

    const latest = newestPerFamily.value.find((entry) => entry.family === saved.family);

    return latest && models.value.indexOf(latest) < models.value.indexOf(saved) ? latest : null;
});

/** A name in the form, other than the saved one, that this vendor does not list. */
const typedIsMissing = computed(
    () =>
        available.value &&
        model.value !== '' &&
        find(model.value) === undefined &&
        !(isSavedProvider.value && model.value === props.savedModel),
);

const inputClass = 'w-full rounded-md border border-border bg-background px-3 py-2';
const warningClass = 'rounded-md border border-amber-600/40 bg-amber-500/5 p-2 text-xs';
const buttonClass = 'rounded-md border border-border px-3 py-1.5 text-xs hover:bg-muted/40 disabled:opacity-50';
</script>

<template>
    <div class="space-y-2 text-sm">
        <label class="block">
            <span class="mb-1 block font-medium">Modelo</span>
            <select v-if="available" v-model="selection" :class="inputClass" data-test="model-select">
                <option value="">Não definido (usa o .env)</option>
                <optgroup v-for="group in families" :key="group.family" :label="group.title">
                    <option v-for="entry in group.entries" :key="entry.id" :value="entry.id">{{ optionLabel(entry) }}</option>
                </optgroup>
                <option :value="OTHER">Outro (escrever o nome)</option>
            </select>
        </label>

        <input
            v-if="!available || selection === OTHER"
            v-model.trim="model"
            type="text"
            aria-label="Nome do modelo"
            :placeholder="provider === 'anthropic' ? 'Ex.: claude-sonnet-5-5' : 'Ex.: gemini-3.5-flash'"
            :class="inputClass"
            data-test="model-input"
        />

        <span v-if="error" class="block text-xs text-red-600">{{ error }}</span>

        <p v-if="loading" class="text-xs text-muted-foreground" role="status">A carregar a lista de modelos…</p>
        <p v-if="list?.message" :class="warningClass" data-test="model-list-message">{{ list.message }}</p>

        <p v-if="savedIsMissing" :class="warningClass" role="alert" data-test="model-missing">
            O modelo guardado não existe neste fornecedor: <strong>{{ savedModel }}</strong>. Escolha outro e guarde.
        </p>
        <p v-if="typedIsMissing" :class="warningClass" data-test="model-unlisted">
            <strong>{{ model }}</strong> não consta da lista deste fornecedor.
        </p>
        <div v-if="newer && model !== newer.id" :class="warningClass" data-test="model-newer">
            Há um modelo mais recente da família {{ familyTitle(newer.family) }}: {{ newer.name }} ({{ newer.id }}).
            <button type="button" :class="[buttonClass, 'ml-2']" @click="choose(newer.id)">Selecionar</button>
        </div>

        <div v-if="listable" class="flex flex-wrap gap-2">
            <button
                v-for="entry in newestPerFamily"
                :key="entry.id"
                type="button"
                :class="buttonClass"
                :data-test="`use-latest-${entry.family}`"
                @click="choose(entry.id)"
            >
                Usar o {{ familyTitle(entry.family) }} mais recente
            </button>
            <button
                type="button"
                :class="buttonClass"
                :disabled="loading || suspended"
                :title="suspended ? (list?.message ?? undefined) : undefined"
                data-test="model-refresh"
                @click="load(list !== null)"
            >
                {{ list === null ? 'Carregar lista de modelos' : 'Atualizar lista' }}
            </button>
        </div>
        <p v-if="listable && !isSavedProvider && list === null && !loading" class="text-xs text-muted-foreground">
            Carregar a lista envia a credencial guardada ao fornecedor selecionado.
        </p>
    </div>
</template>
