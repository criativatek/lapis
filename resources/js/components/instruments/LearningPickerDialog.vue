<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Plus, X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useLazyJson } from '@/composables/useLazyJson';
import { createLearning, foldLearningText } from '@/lib/learnings';
import type {
    ItemLearningLink,
    LearningKindValue,
    LearningPickerPayload,
    LearningSubject,
    PickerLearning,
} from '@/lib/learnings';

/**
 * O SELETOR DE APRENDIZAGENS DE UMA QUESTÃO. Mostra o que a questão já tem e a biblioteca pessoal para
 * marcar ou desmarcar; se a aprendizagem ainda não existe, cria-se aqui mesmo (fica na biblioteca). Não
 * grava nada sozinho: «Guardar» devolve a escolha a quem o abriu, que faz um só pedido.
 *
 * Nada se associa pelo texto: escreve-se para procurar, escolhe-se uma entrada da biblioteca. Várias
 * aprendizagens na mesma questão são evidência partilhada: a cotação não se reparte. Associar nunca
 * altera a classificação.
 */
const props = defineProps<{
    open: boolean;
    questionCode: string;
    /** O «Conteúdo» já escrito na questão: só para oferecer criar uma aprendizagem com ele, nunca para associar. */
    contentHint: string;
    links: ItemLearningLink[];
    subject: LearningSubject | null;
    gradeLevel: string | null;
    manageUrl: string;
    busy?: boolean;
    error?: string | null;
}>();

const emit = defineEmits<{
    'update:open': [value: boolean];
    save: [
        payload: {
            entries: string[];
            seenLinks: string[];
            removeLinks: string[];
        },
    ];
}>();

const page = usePage();
const impersonating = computed(() => Boolean(page.props.impersonating));

const search = ref('');
const chosen = ref<string[]>([]);
/** Associações a aprendizagens que não estão na biblioteca de quem vê (de um colega, ou já sem entrada). */
const removedForeign = ref<string[]>([]);
const created = ref<PickerLearning[]>([]);

const serverQuery = ref('');
const lazy = useLazyJson<LearningPickerPayload>(() => {
    const params = new URLSearchParams();

    if (props.subject) {
        params.set('subject', props.subject.ulid);
    }

    if (serverQuery.value !== '') {
        params.set('q', serverQuery.value);
    }

    const query = params.toString();

    return query === ''
        ? '/aprendizagens/seletor'
        : `/aprendizagens/seletor?${query}`;
});
const loading = ref(false);
const lastGood = ref<LearningPickerPayload | null>(null);

const creating = ref(false);
const newKind = ref<LearningKindValue>('learning_content');
const newLabel = ref('');
const createError = ref<string | null>(null);
const saving = ref(false);

async function load(): Promise<void> {
    loading.value = true;

    try {
        await lazy.load();

        if (!lazy.failed.value && lazy.data.value) {
            lastGood.value = lazy.data.value;
        }
    } finally {
        loading.value = false;
    }
}

watch(
    () => props.open,
    (open) => {
        if (!open) {
            return;
        }

        chosen.value = props.links
            .filter((link) => link.mine && link.entry_ulid !== null)
            .map((link) => link.entry_ulid as string);
        removedForeign.value = [];
        created.value = [];
        creating.value = false;
        createError.value = null;
        search.value = '';
        serverQuery.value = '';
        void load();
    },
    { immediate: true },
);

const library = computed<PickerLearning[]>(() => {
    const loaded = lastGood.value?.learnings ?? [];
    const known = new Set(loaded.map((learning) => learning.ulid));

    return [
        ...created.value.filter((learning) => !known.has(learning.ulid)),
        ...loaded,
    ];
});

const kinds = computed(() => lastGood.value?.kinds ?? []);
const truncated = computed(
    () => lastGood.value?.truncated === true && serverQuery.value === '',
);

const filtered = computed<PickerLearning[]>(() => {
    const needle = foldLearningText(search.value);

    return needle === ''
        ? library.value
        : library.value.filter((learning) =>
              [learning.label, ...(learning.aliases ?? [])].some((text) =>
                  foldLearningText(text).includes(needle),
              ),
          );
});

/** Há um resultado com esta designação exata? Senão, oferece-se criar. */
const exactMatch = computed(() => {
    const needle = foldLearningText(search.value);

    return (
        needle !== '' &&
        library.value.some((learning) =>
            [learning.label, ...(learning.aliases ?? [])].some(
                (text) => foldLearningText(text) === needle,
            ),
        )
    );
});

let searchTimer: ReturnType<typeof setTimeout> | null = null;

// Com a lista cortada no servidor, a pesquisa pergunta-lhe (com uma pequena pausa); senão filtra aqui.
watch(search, (value) => {
    if (lastGood.value?.truncated !== true && serverQuery.value === '') {
        return;
    }

    if (searchTimer) {
        clearTimeout(searchTimer);
    }

    searchTimer = setTimeout(() => {
        serverQuery.value = value.trim();
        void load();
    }, 250);
});

/**
 * O «Conteúdo» já escrito na questão, quando ainda não há na biblioteca uma aprendizagem com essa
 * designação: oferece-se criá-la com um toque. Nunca se associa sozinho.
 */
const hintToCreate = computed(() => {
    const hint = props.contentHint.trim();

    if (
        hint === '' ||
        !lastGood.value ||
        search.value.trim() !== '' ||
        creating.value
    ) {
        return null;
    }

    const folded = foldLearningText(hint);

    return library.value.some((learning) =>
        [learning.label, ...(learning.aliases ?? [])].some(
            (text) => foldLearningText(text) === folded,
        ),
    )
        ? null
        : hint;
});

function createFromHint(): void {
    search.value = hintToCreate.value ?? '';
    startCreate();
}

const foreignLinks = computed(() => props.links.filter((link) => !link.mine));

function isChosen(learning: PickerLearning): boolean {
    return chosen.value.includes(learning.ulid);
}

function toggle(learning: PickerLearning): void {
    chosen.value = isChosen(learning)
        ? chosen.value.filter((ulid) => ulid !== learning.ulid)
        : [...chosen.value, learning.ulid];
}

function labelOf(ulid: string): string {
    return (
        library.value.find((learning) => learning.ulid === ulid)?.label ??
        props.links.find((link) => link.entry_ulid === ulid)?.label ??
        ''
    );
}

/** «7» → «7.º ano»; outro texto fica como foi escrito. */
function gradeText(grade: string | null): string | null {
    if (!grade) {
        return null;
    }

    const number = /^(\d{1,2})(\.º)?$/.exec(grade.trim());

    return number ? `${number[1]}.º ano` : grade;
}

function details(learning: PickerLearning): string {
    return [
        learning.kind_label,
        learning.subject?.name,
        gradeText(learning.grade_level),
        learning.system ? 'Fonte oficial' : null,
    ]
        .filter(Boolean)
        .join(' · ');
}

function startCreate(): void {
    creating.value = true;
    newLabel.value = search.value.trim();
    createError.value = null;
}

async function submitCreate(): Promise<void> {
    if (newLabel.value.trim() === '' || saving.value) {
        return;
    }

    saving.value = true;
    createError.value = null;
    const result = await createLearning({
        kind: newKind.value,
        label: newLabel.value.trim(),
        subject: props.subject?.ulid ?? null,
        grade_level: props.gradeLevel,
    });
    saving.value = false;

    if ('error' in result) {
        createError.value = result.error;

        return;
    }

    created.value = [result.learning, ...created.value];
    chosen.value = [...chosen.value, result.learning.ulid];
    creating.value = false;
    search.value = '';
}

const dirty = computed(() => {
    const before = props.links
        .filter((link) => link.mine && link.entry_ulid !== null)
        .map((link) => link.entry_ulid as string);

    return (
        removedForeign.value.length > 0 ||
        before.length !== chosen.value.length ||
        before.some((ulid) => !chosen.value.includes(ulid))
    );
});

function submit(): void {
    if (props.busy || impersonating.value) {
        return;
    }

    emit('save', {
        entries: [...chosen.value],
        seenLinks: props.links.map((link) => link.ulid),
        removeLinks: [...removedForeign.value],
    });
}
</script>

<template>
    <Dialog
        :open="open"
        @update:open="(value: boolean) => emit('update:open', value)"
    >
        <DialogContent
            class="max-h-[90vh] overflow-y-auto sm:max-w-lg"
            data-testid="learning-picker"
        >
            <DialogHeader>
                <DialogTitle
                    >Aprendizagens da questão {{ questionCode }}</DialogTitle
                >
                <DialogDescription>
                    Escolha da sua biblioteca o que esta questão avalia. Não
                    altera a classificação.
                </DialogDescription>
            </DialogHeader>

            <div class="space-y-3">
                <div
                    v-if="chosen.length > 0 || foreignLinks.length > 0"
                    class="flex flex-wrap gap-1.5"
                    aria-label="Escolhidas"
                    data-testid="learning-chosen"
                >
                    <span
                        v-for="ulid in chosen"
                        :key="ulid"
                        class="inline-flex min-h-8 items-center gap-1 rounded-full border border-blue-200 bg-blue-50 py-0.5 pr-1 pl-2.5 text-xs dark:border-blue-800 dark:bg-blue-950"
                    >
                        {{ labelOf(ulid) }}
                        <button
                            type="button"
                            class="inline-flex size-11 items-center justify-center rounded-full hover:bg-blue-100 sm:size-7 dark:hover:bg-blue-900"
                            :aria-label="`Tirar «${labelOf(ulid)}»`"
                            @click="
                                chosen = chosen.filter(
                                    (candidate) => candidate !== ulid,
                                )
                            "
                        >
                            <X class="size-3.5" aria-hidden="true" />
                        </button>
                    </span>
                    <span
                        v-for="link in foreignLinks"
                        v-show="!removedForeign.includes(link.ulid)"
                        :key="link.ulid"
                        class="inline-flex min-h-8 items-center gap-1 rounded-full border border-dashed border-border py-0.5 pr-1 pl-2.5 text-xs text-muted-foreground"
                        :title="'Associada por outra pessoa, ou a uma aprendizagem que já não está na sua biblioteca.'"
                    >
                        {{ link.label }}
                        <button
                            type="button"
                            class="inline-flex size-11 items-center justify-center rounded-full hover:bg-muted sm:size-7"
                            :aria-label="`Tirar «${link.label}»`"
                            @click="
                                removedForeign = [...removedForeign, link.ulid]
                            "
                        >
                            <X class="size-3.5" aria-hidden="true" />
                        </button>
                    </span>
                </div>
                <p
                    v-if="
                        chosen.length +
                            foreignLinks.length -
                            removedForeign.length >
                        1
                    "
                    class="text-xs text-muted-foreground"
                    data-testid="learning-shared-note"
                >
                    Com várias aprendizagens, a questão conta como evidência de
                    todas; a cotação não se reparte entre elas.
                </p>

                <div
                    v-if="hintToCreate && !impersonating"
                    class="flex flex-wrap items-center gap-2 rounded-md bg-muted p-2 text-xs"
                    data-testid="learning-hint"
                >
                    <span
                        >O conteúdo desta questão é «{{ hintToCreate }}».</span
                    >
                    <Button
                        type="button"
                        variant="outline"
                        class="min-h-11"
                        data-testid="learning-hint-create"
                        @click="createFromHint"
                    >
                        <Plus class="size-4" aria-hidden="true" /> Criar como
                        aprendizagem
                    </Button>
                </div>

                <div class="grid gap-1.5">
                    <label for="learning-search" class="text-sm font-medium"
                        >Procurar na biblioteca</label
                    >
                    <Input
                        id="learning-search"
                        v-model="search"
                        class="min-h-11"
                        autocomplete="off"
                        placeholder="Ex.: Frações equivalentes"
                        data-testid="learning-search"
                    />
                </div>

                <p
                    v-if="loading && !lastGood"
                    class="text-sm text-muted-foreground"
                >
                    A carregar…
                </p>
                <p
                    v-else-if="lazy.failed.value && !lastGood"
                    class="text-sm text-destructive"
                    role="alert"
                >
                    Não foi possível ler a biblioteca. Feche e volte a abrir.
                </p>

                <ul
                    v-if="filtered.length > 0"
                    class="max-h-64 space-y-1 overflow-y-auto"
                    data-testid="learning-options"
                >
                    <li v-for="learning in filtered" :key="learning.ulid">
                        <label
                            class="flex min-h-11 cursor-pointer items-start gap-2 rounded-md px-2 py-1.5 hover:bg-muted"
                        >
                            <input
                                type="checkbox"
                                class="mt-1 size-4"
                                :checked="isChosen(learning)"
                                data-testid="learning-option"
                                @change="toggle(learning)"
                            />
                            <span class="min-w-0">
                                <span class="block text-sm wrap-anywhere">{{
                                    learning.label
                                }}</span>
                                <span
                                    class="block text-xs text-muted-foreground"
                                    >{{ details(learning) }}</span
                                >
                            </span>
                        </label>
                    </li>
                </ul>
                <p
                    v-else-if="
                        lastGood && library.length === 0 && search.trim() === ''
                    "
                    class="text-sm text-muted-foreground"
                    data-testid="learning-empty"
                >
                    A biblioteca ainda não tem aprendizagens. Escreva uma acima
                    para a criar.
                </p>
                <p v-if="truncated" class="text-xs text-muted-foreground">
                    Há mais aprendizagens: escreva para procurar.
                </p>

                <div
                    v-if="
                        !creating &&
                        search.trim() !== '' &&
                        !exactMatch &&
                        !impersonating
                    "
                >
                    <Button
                        type="button"
                        variant="outline"
                        class="min-h-11"
                        data-testid="learning-create-open"
                        @click="startCreate"
                    >
                        <Plus class="size-4" aria-hidden="true" /> Criar «{{
                            search.trim()
                        }}»
                    </Button>
                </div>

                <form
                    v-if="creating"
                    class="space-y-2 rounded-lg border border-border p-3"
                    data-testid="learning-create"
                    @submit.prevent="submitCreate"
                >
                    <div
                        class="grid gap-2 sm:grid-cols-[minmax(0,10rem)_minmax(0,1fr)]"
                    >
                        <NativeSelect
                            v-model="newKind"
                            class="min-h-11"
                            aria-label="Tipo"
                        >
                            <option
                                v-for="option in kinds"
                                :key="option.value"
                                :value="option.value"
                            >
                                {{ option.label }}
                            </option>
                        </NativeSelect>
                        <Input
                            v-model="newLabel"
                            class="min-h-11"
                            maxlength="200"
                            aria-label="Designação da aprendizagem"
                            data-testid="learning-create-label"
                        />
                    </div>
                    <p class="text-xs text-muted-foreground">
                        Fica na sua biblioteca<template v-if="subject"
                            >, em {{ subject.name
                            }}<template v-if="gradeLevel"
                                >, {{ gradeText(gradeLevel) }}</template
                            ></template
                        >. Pode alterá-la depois em «Aprendizagens».
                    </p>
                    <InputError :message="createError ?? undefined" />
                    <div class="flex gap-2">
                        <Button
                            type="submit"
                            class="min-h-11"
                            :disabled="saving || newLabel.trim() === ''"
                            data-testid="learning-create-save"
                            >Criar e escolher</Button
                        >
                        <Button
                            type="button"
                            variant="ghost"
                            class="min-h-11"
                            @click="creating = false"
                            >Cancelar</Button
                        >
                    </div>
                </form>

                <InputError :message="error ?? undefined" />
            </div>

            <DialogFooter
                class="flex-col gap-2 sm:flex-row sm:items-center sm:justify-between"
            >
                <a
                    :href="manageUrl"
                    target="_blank"
                    rel="noopener"
                    class="inline-flex min-h-11 items-center text-sm text-primary underline-offset-2 hover:underline"
                >
                    Gerir a biblioteca de aprendizagens<span class="sr-only">
                        (abre noutro separador)</span
                    >
                </a>
                <div class="flex gap-2">
                    <Button
                        type="button"
                        variant="ghost"
                        class="min-h-11"
                        @click="emit('update:open', false)"
                        >Cancelar</Button
                    >
                    <Button
                        type="button"
                        class="min-h-11"
                        :disabled="busy || impersonating || !dirty"
                        data-testid="learning-save"
                        @click="submit"
                        >Guardar</Button
                    >
                </div>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
