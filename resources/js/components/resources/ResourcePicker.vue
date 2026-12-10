<script setup lang="ts">
import { BookOpen, ExternalLink, Lock, Star, X } from '@lucide/vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { fetchResourceOptions, needsPrivateNotice, resourceHost, safeResourceUrl } from '@/lib/pedagogicalResources';
import type { ResourceOption, ResourceReference } from '@/lib/pedagogicalResources';

/**
 * REFERIR RECURSOS DA BIBLIOTECA num objetivo ou numa sessão do diário (E13, EE17; §10.24). A página
 * não traz a biblioteca: o painel pede-a só quando se abre (rápido no telemóvel). Os escolhidos
 * aparecem por cima, cada um com o botão para o retirar.
 *
 * PARTILHA CONTEXTUAL: quando `warnPrivate` está ligado (um objetivo, que outros profissionais
 * leem), escolher um recurso PRIVADO pede confirmação antes — quem lê o objetivo passa a ver o
 * título, o tipo e a ligação. Nada se escolhe sozinho. Alvos de 44 px.
 */
const props = withDefaults(
    defineProps<{
        modelValue: ResourceReference[];
        /** Pede confirmação antes de referir um recurso privado (há outros leitores). */
        warnPrivate?: boolean;
        /** Quem lê esta referência, dito ao profissional. */
        note: string;
        /** O aviso antes de referir um recurso privado. */
        privateNotice?: string;
        disabled?: boolean;
        error?: string;
    }>(),
    { warnPrivate: false, privateNotice: '', disabled: false, error: undefined },
);

const emit = defineEmits<{ 'update:modelValue': [value: ResourceReference[]] }>();

const open = ref(false);
const query = ref('');
const loading = ref(false);
const failure = ref<string | null>(null);
const options = ref<ResourceOption[]>([]);
const pending = ref<ResourceOption | null>(null);
let timer: ReturnType<typeof setTimeout> | null = null;
let request = 0;

const chosenUlids = computed(() => new Set(props.modelValue.map((resource) => resource.ulid)));

async function load(): Promise<void> {
    const ticket = ++request;
    loading.value = true;
    failure.value = null;
    const result = await fetchResourceOptions(query.value);

    // Uma resposta antiga (pesquisa já mudou) não substitui a mais recente.
    if (ticket !== request) {
        return;
    }

    loading.value = false;

    if (result.kind === 'ok') {
        options.value = result.resources;
    } else {
        failure.value = result.message;
    }
}

function toggleOpen(): void {
    open.value = !open.value;
    pending.value = null;

    if (open.value && options.value.length === 0) {
        void load();
    }
}

watch(query, () => {
    if (timer !== null) {
        clearTimeout(timer);
    }

    timer = setTimeout(() => void load(), 300);
});

onBeforeUnmount(() => {
    if (timer !== null) {
        clearTimeout(timer);
    }
});

function reference(option: ResourceOption): ResourceReference {
    return {
        ulid: option.ulid,
        title: option.title,
        kind: option.kind,
        kind_label: option.kind_label,
        url: option.url,
        archived: option.archived,
        private: option.private,
        own: option.own,
    };
}

function choose(option: ResourceOption): void {
    if (props.disabled) {
        return;
    }

    if (chosenUlids.value.has(option.ulid)) {
        remove(option.ulid);

        return;
    }

    if (props.warnPrivate && needsPrivateNotice(option, false)) {
        pending.value = option;

        return;
    }

    add(option);
}

function add(option: ResourceOption): void {
    emit('update:modelValue', [...props.modelValue, reference(option)]);
    pending.value = null;
}

function remove(ulid: string): void {
    emit(
        'update:modelValue',
        props.modelValue.filter((resource) => resource.ulid !== ulid),
    );
}
</script>

<template>
    <fieldset class="space-y-2" data-testid="resource-picker">
        <legend class="flex items-center gap-2 text-sm font-semibold">
            <BookOpen class="size-4 text-muted-foreground" aria-hidden="true" /> Recursos da biblioteca
        </legend>
        <p class="text-xs text-muted-foreground">{{ note }}</p>

        <ul v-if="modelValue.length > 0" class="space-y-1.5" aria-label="Recursos referidos" data-testid="resource-chosen">
            <li
                v-for="resource in modelValue"
                :key="resource.ulid"
                class="flex items-center justify-between gap-2 rounded-lg border border-border py-1 pl-3"
                :data-resource="resource.ulid"
            >
                <span class="min-w-0 text-sm wrap-anywhere">
                    <span class="font-medium">{{ resource.title }}</span>
                    <span class="block text-xs text-muted-foreground">
                        {{ resource.kind_label }}
                        <template v-if="resource.archived"> · arquivado</template>
                        <template v-if="resourceHost(resource.url)"> · {{ resourceHost(resource.url) }}</template>
                    </span>
                </span>
                <span class="flex shrink-0 items-center">
                    <a
                        v-if="safeResourceUrl(resource.url)"
                        :href="safeResourceUrl(resource.url) ?? undefined"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-md hover:bg-muted"
                        :aria-label="`Abrir a ligação de «${resource.title}» (abre noutra janela)`"
                    >
                        <ExternalLink class="size-4" aria-hidden="true" />
                    </a>
                    <Button
                        type="button"
                        variant="ghost"
                        class="min-h-11 min-w-11"
                        :disabled="disabled"
                        :aria-label="`Retirar «${resource.title}»`"
                        data-testid="resource-remove"
                        @click="remove(resource.ulid)"
                    >
                        <X class="size-4" aria-hidden="true" />
                    </Button>
                </span>
            </li>
        </ul>

        <Button
            type="button"
            variant="outline"
            class="min-h-11"
            :aria-expanded="open"
            :disabled="disabled"
            data-testid="resource-picker-toggle"
            @click="toggleOpen"
        >
            {{ open ? 'Fechar a biblioteca' : 'Escolher da biblioteca' }}
        </Button>

        <div v-if="open" class="space-y-2 rounded-lg border border-dashed p-3" data-testid="resource-picker-panel">
            <Input
                v-model="query"
                type="search"
                class="min-h-11"
                placeholder="Procurar na biblioteca"
                aria-label="Procurar na biblioteca"
                data-testid="resource-search"
            />

            <div
                v-if="pending"
                class="space-y-2 rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100"
                role="alertdialog"
                aria-labelledby="resource-private-notice"
                data-testid="resource-private-notice"
            >
                <p id="resource-private-notice">
                    <Lock class="mr-1 inline size-4" aria-hidden="true" />
                    «{{ pending.title }}» é privado. {{ privateNotice }}
                </p>
                <div class="flex flex-wrap gap-2">
                    <Button type="button" class="min-h-11" data-testid="resource-private-confirm" @click="add(pending)">Referir mesmo assim</Button>
                    <Button type="button" variant="ghost" class="min-h-11" @click="pending = null">Cancelar</Button>
                </div>
            </div>

            <p v-if="loading" class="text-sm text-muted-foreground" aria-live="polite">A carregar…</p>
            <InputError :message="failure ?? undefined" />
            <p v-if="!loading && !failure && options.length === 0" class="text-sm text-muted-foreground">
                {{ query.trim() === '' ? 'A biblioteca ainda não tem recursos.' : 'Nenhum recurso encontrado.' }}
            </p>

            <ul v-if="options.length > 0" class="space-y-1.5" aria-label="Recursos da biblioteca">
                <li v-for="option in options" :key="option.ulid">
                    <button
                        type="button"
                        class="flex min-h-11 w-full items-start gap-2 rounded-md border px-3 py-2 text-left text-sm wrap-anywhere"
                        :class="chosenUlids.has(option.ulid) ? 'border-primary bg-primary/10' : 'border-input hover:bg-muted/50'"
                        :aria-pressed="chosenUlids.has(option.ulid)"
                        :disabled="disabled"
                        :data-option="option.ulid"
                        @click="choose(option)"
                    >
                        <Star v-if="option.favourite" class="mt-0.5 size-3.5 shrink-0 fill-current text-amber-500" aria-label="Favorito" />
                        <span class="min-w-0">
                            <span class="font-medium">{{ option.title }}</span>
                            <span class="block text-xs text-muted-foreground">
                                {{ option.kind_label }}
                                <template v-if="!option.own"> · partilhado por {{ option.author }}</template>
                                <template v-else-if="option.private && warnPrivate"> · privado</template>
                            </span>
                        </span>
                    </button>
                </li>
            </ul>

            <a
                href="/acompanhamento/biblioteca"
                target="_blank"
                rel="noopener noreferrer"
                class="inline-flex min-h-11 items-center text-sm text-primary underline-offset-4 hover:underline"
            >
                Gerir a biblioteca (abre noutra janela)
            </a>
        </div>

        <InputError :message="error" />
    </fieldset>
</template>
