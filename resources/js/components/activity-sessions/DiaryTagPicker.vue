<script setup lang="ts">
import { Plus, Star } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { createDiaryTag, visibleTags } from '@/lib/diaryTags';
import type { DiaryTagOption } from '@/lib/diaryTags';

/**
 * AS ETIQUETAS DE UMA SESSÃO (E13, contributo 1, decisão 4): uma escolha múltipla compacta,
 * a pensar no telemóvel. À vista ficam as favoritas e as usadas recentemente (a ordem vem do
 * servidor); a pesquisa encontra as outras; «+ nova etiqueta» cria uma pessoal sem sair do
 * registo. Cada etiqueta é um botão de 44 px que se liga e desliga com um toque.
 *
 * Nada aqui é obrigatório, e nada se escolhe sozinho.
 */
const props = withDefaults(
    defineProps<{
        /** A biblioteca de quem regista (sem as escondidas nem as arquivadas). */
        library: DiaryTagOption[];
        areas: { value: string; label: string }[];
        /** As escolhidas, pela ordem em que foram escolhidas. */
        modelValue: string[];
        /** Etiquetas da sessão que já não estão na biblioteca (arquivadas, escondidas). */
        extra?: { ulid: string; label: string }[];
        disabled?: boolean;
    }>(),
    { extra: () => [], disabled: false },
);

const emit = defineEmits<{
    'update:modelValue': [value: string[]];
    created: [tag: DiaryTagOption];
}>();

const search = ref('');
const creating = ref(false);
const newLabel = ref('');
const newArea = ref('');
const createError = ref<string | null>(null);
const saving = ref(false);

const shown = computed(() => visibleTags(props.library, props.modelValue, search.value));
const extraShown = computed(() =>
    props.extra.filter((tag) => !props.library.some((option) => option.ulid === tag.ulid) && props.modelValue.includes(tag.ulid)),
);

function toggle(ulid: string): void {
    if (props.disabled) {
        return;
    }

    emit(
        'update:modelValue',
        props.modelValue.includes(ulid) ? props.modelValue.filter((value) => value !== ulid) : [...props.modelValue, ulid],
    );
}

function openCreate(): void {
    creating.value = true;
    newLabel.value = search.value.trim();
    createError.value = null;
}

async function create(): Promise<void> {
    const label = newLabel.value.trim();

    if (label === '' || saving.value) {
        createError.value = label === '' ? 'Escreva o nome da etiqueta.' : null;

        return;
    }

    saving.value = true;
    const result = await createDiaryTag(label, newArea.value === '' ? null : newArea.value);
    saving.value = false;

    if (result.kind !== 'ok') {
        createError.value = result.message;

        return;
    }

    emit('created', result.tag);

    if (!props.modelValue.includes(result.tag.ulid)) {
        emit('update:modelValue', [...props.modelValue, result.tag.ulid]);
    }

    creating.value = false;
    newLabel.value = '';
    newArea.value = '';
    search.value = '';
}
</script>

<template>
    <fieldset class="space-y-2" data-testid="diary-tag-picker">
        <legend class="text-sm font-semibold">Atividades e estratégias</legend>

        <ul class="flex flex-wrap gap-1.5" aria-label="Etiquetas">
            <li v-for="tag in shown" :key="tag.ulid">
                <button
                    type="button"
                    class="inline-flex min-h-11 items-center gap-1 rounded-full border px-3 text-sm wrap-anywhere"
                    :class="modelValue.includes(tag.ulid) ? 'border-primary bg-primary/10 font-semibold' : 'border-input'"
                    :aria-pressed="modelValue.includes(tag.ulid)"
                    :disabled="disabled"
                    :data-tag="tag.ulid"
                    @click="toggle(tag.ulid)"
                >
                    <Star v-if="tag.favourite" class="size-3.5 fill-current text-amber-500" aria-label="Favorita" />
                    {{ tag.label }}
                </button>
            </li>
            <li v-for="tag in extraShown" :key="tag.ulid">
                <button
                    type="button"
                    class="inline-flex min-h-11 items-center rounded-full border border-primary bg-primary/10 px-3 text-sm font-semibold wrap-anywhere"
                    aria-pressed="true"
                    :disabled="disabled"
                    :data-tag="tag.ulid"
                    @click="toggle(tag.ulid)"
                >
                    {{ tag.label }}
                </button>
            </li>
        </ul>

        <div class="flex flex-wrap items-center gap-2">
            <Input
                v-model="search"
                type="search"
                class="min-h-11 flex-1 basis-48"
                placeholder="Procurar etiqueta"
                aria-label="Procurar etiqueta"
                :disabled="disabled"
                data-testid="diary-tag-search"
            />
            <Button
                v-if="!creating"
                type="button"
                variant="ghost"
                class="min-h-11"
                :disabled="disabled"
                data-testid="diary-tag-new"
                @click="openCreate"
            >
                <Plus class="size-4" aria-hidden="true" /> nova etiqueta
            </Button>
        </div>
        <p v-if="search !== '' && shown.length === 0" class="text-xs text-muted-foreground">Nenhuma etiqueta com esse nome.</p>

        <div v-if="creating" class="space-y-2 rounded-lg border border-dashed p-3" data-testid="diary-tag-create">
            <div class="grid gap-2 sm:grid-cols-2">
                <Input
                    v-model="newLabel"
                    class="min-h-11"
                    maxlength="80"
                    aria-label="Nome da nova etiqueta"
                    placeholder="Ex.: Leitura a pares"
                    data-testid="diary-tag-new-label"
                />
                <NativeSelect v-model="newArea" class="min-h-11" aria-label="Área (opcional)">
                    <option value="">Sem área</option>
                    <option v-for="area in areas" :key="area.value" :value="area.value">{{ area.label }}</option>
                </NativeSelect>
            </div>
            <p class="text-xs text-muted-foreground">Uma atividade ou estratégia, nunca o nome de um aluno. Só fica visível para si.</p>
            <InputError :message="createError ?? undefined" />
            <div class="flex gap-2">
                <Button type="button" class="min-h-11" :disabled="saving" data-testid="diary-tag-create-confirm" @click="create">
                    {{ saving ? 'A criar…' : 'Criar e escolher' }}
                </Button>
                <Button type="button" variant="ghost" class="min-h-11" @click="creating = false">Cancelar</Button>
            </div>
        </div>
    </fieldset>
</template>
