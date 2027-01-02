<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { Archive, Pencil, RotateCcw } from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useUnsavedSource } from '@/composables/useUnsavedForms';
import { foldLearningText } from '@/lib/learnings';
import type {
    LearningKindOption,
    LearningKindValue,
    LearningSubject,
    PickerLearning,
} from '@/lib/learnings';

/**
 * «Aprendizagens»: a biblioteca pessoal de conteúdos, competências e aprendizagens essenciais, cada uma
 * com identidade própria, que se associam às questões das grelhas (linha «Aprendizagens»). Só do próprio;
 * sem dados de alunos. Duas com a mesma designação são duas: nada as junta pelo nome.
 *
 * Alterar a designação não muda o que as associações registaram no dia em que foram feitas; arquivar
 * tira-a do seletor e não desfaz associações. Nada aqui altera classificações.
 */
type Learning = PickerLearning & {
    body: string | null;
    aliases: string[];
    archived: boolean;
    links_count: number;
};

const props = defineProps<{
    learnings: Learning[];
    kinds: LearningKindOption[];
    subjects: LearningSubject[];
    max: number;
    labelMax: number;
    bodyMax: number;
    aliasesMax: number;
}>();

const page = usePage();
const impersonating = computed(() => Boolean(page.props.impersonating));
const errors = computed(
    () => (page.props.errors ?? {}) as Record<string, string>,
);

type Draft = {
    kind: LearningKindValue;
    label: string;
    subject: string;
    grade_level: string;
    body: string;
    aliases: string;
};

function emptyDraft(): Draft {
    return {
        kind: 'learning_content',
        label: '',
        subject: props.subjects.length === 1 ? props.subjects[0].ulid : '',
        grade_level: '',
        body: '',
        aliases: '',
    };
}

const draft = reactive<Draft>(emptyDraft());
const editing = ref<string | null>(null);
const edit = reactive<Draft>(emptyDraft());
const processing = ref(false);
const lastSource = ref<string>('create');
const filter = ref('');

const active = computed(() =>
    props.learnings.filter((learning) => !learning.archived),
);
const archived = computed(() =>
    props.learnings.filter((learning) => learning.archived),
);
const shown = computed(() => {
    const needle = foldLearningText(filter.value);

    return needle === ''
        ? active.value
        : active.value.filter((learning) =>
              foldLearningText(
                  [learning.label, ...learning.aliases].join(' '),
              ).includes(needle),
          );
});

type LearningPayload = {
    kind: LearningKindValue;
    label: string;
    subject: string | null;
    grade_level: string | null;
    body: string | null;
    aliases: string[];
};

function payload(source: Draft): LearningPayload {
    return {
        kind: source.kind,
        label: source.label,
        subject: source.subject === '' ? null : source.subject,
        grade_level:
            source.grade_level.trim() === '' ? null : source.grade_level,
        body: source.body.trim() === '' ? null : source.body,
        aliases: source.aliases
            .split('\n')
            .map((alias) => alias.trim())
            .filter((alias) => alias !== ''),
    };
}

const options = {
    preserveScroll: true,
    onFinish: () => (processing.value = false),
};

function create(): void {
    lastSource.value = 'create';
    processing.value = true;
    router.post('/aprendizagens', payload(draft), {
        ...options,
        onSuccess: () => {
            const subject = draft.subject;
            Object.assign(draft, emptyDraft(), { subject, kind: draft.kind });
        },
    });
}

function toDraft(learning: Learning): Draft {
    return {
        kind: learning.kind,
        label: learning.label,
        subject: learning.subject?.ulid ?? '',
        grade_level: learning.grade_level ?? '',
        body: learning.body ?? '',
        aliases: learning.aliases.join('\n'),
    };
}

function editIsDirty(): boolean {
    const learning = props.learnings.find(
        (candidate) => candidate.ulid === editing.value,
    );

    return (
        learning !== undefined &&
        JSON.stringify(toDraft(learning)) !== JSON.stringify({ ...edit })
    );
}

useUnsavedSource({
    label: 'Aprendizagem nova',
    pageWritesPass: true,
    isDirty: () => draft.label.trim() !== '',
    isSubmitting: () => processing.value,
    discard: () => Object.assign(draft, emptyDraft()),
});

const unsavedEdit = useUnsavedSource({
    label: 'Alteração de uma aprendizagem',
    pageWritesPass: true,
    isDirty: editIsDirty,
    isSubmitting: () => processing.value,
    discard: () => (editing.value = null),
});

function startEdit(learning: Learning): void {
    const begin = (): void => {
        lastSource.value = `edit:${learning.ulid}`;
        editing.value = learning.ulid;
        Object.assign(edit, toDraft(learning));
    };

    if (
        editing.value !== null &&
        editing.value !== learning.ulid &&
        editIsDirty()
    ) {
        unsavedEdit.request(begin);

        return;
    }

    begin();
}

function saveEdit(learning: Learning): void {
    lastSource.value = `edit:${learning.ulid}`;
    processing.value = true;
    router.put(`/aprendizagens/${learning.ulid}`, payload(edit), {
        ...options,
        onSuccess: () => (editing.value = null),
    });
}

function archive(learning: Learning): void {
    router.post(
        `/aprendizagens/${learning.ulid}/arquivar`,
        {},
        { preserveScroll: true },
    );
}

function restore(learning: Learning): void {
    lastSource.value = `restore:${learning.ulid}`;
    router.post(
        `/aprendizagens/${learning.ulid}/reativar`,
        {},
        { preserveScroll: true },
    );
}

function gradeText(grade: string | null): string | null {
    if (!grade) {
        return null;
    }

    const number = /^(\d{1,2})(\.º)?$/.exec(grade.trim());

    return number ? `${number[1]}.º ano` : grade;
}

function details(learning: Learning): string {
    const uses =
        learning.links_count === 0
            ? null
            : learning.links_count === 1
              ? '1 questão associada'
              : `${learning.links_count} questões associadas`;

    return [
        learning.kind_label,
        learning.subject?.name,
        gradeText(learning.grade_level),
        uses,
    ]
        .filter(Boolean)
        .join(' · ');
}

function errorFor(source: string, ...fields: string[]): string | undefined {
    if (lastSource.value !== source) {
        return undefined;
    }

    return (
        fields.map((field) => errors.value[field]).find(Boolean) ??
        Object.entries(errors.value).find(([key]) =>
            fields.some((field) => key.startsWith(`${field}.`)),
        )?.[1]
    );
}
</script>

<template>
    <Head title="Aprendizagens" />

    <div class="mx-auto w-full max-w-4xl space-y-5 p-4">
        <PageHeader
            title="Aprendizagens"
            description="Conteúdos, competências e aprendizagens essenciais, escritos uma vez e escolhidos na linha «Aprendizagens» das grelhas, para cada questão. Não alteram classificações."
        />

        <section
            class="space-y-3 rounded-xl border border-border p-4"
            aria-labelledby="learning-new"
            data-testid="learning-library-create"
        >
            <h2 id="learning-new" class="text-sm font-semibold">
                Nova aprendizagem
            </h2>
            <form
                class="grid gap-3 sm:grid-cols-[minmax(0,12rem)_minmax(0,1fr)]"
                @submit.prevent="create"
            >
                <div class="grid gap-1.5">
                    <Label for="learning-kind">Tipo</Label>
                    <NativeSelect
                        id="learning-kind"
                        v-model="draft.kind"
                        class="min-h-11"
                        data-testid="learning-library-kind"
                    >
                        <option
                            v-for="option in kinds"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </NativeSelect>
                </div>
                <div class="grid gap-1.5">
                    <Label for="learning-label">Designação</Label>
                    <Input
                        id="learning-label"
                        v-model="draft.label"
                        class="min-h-11"
                        :maxlength="labelMax"
                        required
                        placeholder="Ex.: Frações equivalentes"
                        data-testid="learning-library-label"
                    />
                    <InputError
                        :message="errorFor('create', 'label', 'kind')"
                    />
                </div>
                <div class="grid gap-1.5">
                    <Label for="learning-subject"
                        >Disciplina (facultativo)</Label
                    >
                    <NativeSelect
                        id="learning-subject"
                        v-model="draft.subject"
                        class="min-h-11"
                    >
                        <option value="">Qualquer disciplina</option>
                        <option
                            v-for="subject in subjects"
                            :key="subject.ulid"
                            :value="subject.ulid"
                        >
                            {{ subject.name }}
                        </option>
                    </NativeSelect>
                    <InputError :message="errorFor('create', 'subject')" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="learning-grade">Ano (facultativo)</Label>
                    <Input
                        id="learning-grade"
                        v-model="draft.grade_level"
                        class="min-h-11 sm:max-w-32"
                        maxlength="16"
                        placeholder="Ex.: 7"
                    />
                    <InputError :message="errorFor('create', 'grade_level')" />
                </div>
                <details class="sm:col-span-2">
                    <summary
                        class="flex min-h-11 cursor-pointer items-center text-sm"
                    >
                        Descrição e outras designações
                    </summary>
                    <div class="mt-2 grid gap-3">
                        <div class="grid gap-1.5">
                            <Label for="learning-body"
                                >Descrição completa</Label
                            >
                            <textarea
                                id="learning-body"
                                v-model="draft.body"
                                rows="3"
                                :maxlength="bodyMax"
                                class="rounded-md border border-input bg-transparent px-3 py-2 text-sm"
                            />
                            <InputError :message="errorFor('create', 'body')" />
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="learning-aliases"
                                >Outras designações, uma por linha (só para
                                encontrar)</Label
                            >
                            <textarea
                                id="learning-aliases"
                                v-model="draft.aliases"
                                rows="2"
                                class="rounded-md border border-input bg-transparent px-3 py-2 text-sm"
                            />
                            <InputError
                                :message="errorFor('create', 'aliases')"
                            />
                        </div>
                    </div>
                </details>
                <p class="text-xs text-muted-foreground sm:col-span-2">
                    Fica na sua biblioteca, escrita por si: sem nomes nem dados
                    de alunos. Uma aprendizagem essencial escrita aqui é uma
                    transcrição sua, sem referência oficial.
                </p>
                <Button
                    type="submit"
                    class="min-h-11 sm:justify-self-start"
                    :disabled="processing || impersonating"
                    data-testid="learning-library-save"
                    >Guardar aprendizagem</Button
                >
            </form>
        </section>

        <div v-if="active.length > 8" class="grid gap-1.5">
            <Label for="learning-filter">Procurar</Label>
            <Input
                id="learning-filter"
                v-model="filter"
                class="min-h-11"
                autocomplete="off"
            />
        </div>

        <p
            v-if="active.length === 0"
            class="text-sm text-muted-foreground"
            data-testid="learning-library-empty"
        >
            Ainda não há aprendizagens. As que guardar aparecem no botão
            «Escolher…» da linha «Aprendizagens» de cada grelha.
        </p>

        <ul class="space-y-2" data-testid="learning-library-list">
            <li
                v-for="learning in shown"
                :key="learning.ulid"
                class="rounded-lg border border-border p-3"
                data-testid="learning-library-row"
            >
                <form
                    v-if="editing === learning.ulid"
                    class="grid gap-3 sm:grid-cols-[minmax(0,12rem)_minmax(0,1fr)]"
                    @submit.prevent="saveEdit(learning)"
                >
                    <div class="grid gap-1.5">
                        <Label :for="`edit-kind-${learning.ulid}`">Tipo</Label>
                        <NativeSelect
                            :id="`edit-kind-${learning.ulid}`"
                            v-model="edit.kind"
                            class="min-h-11"
                        >
                            <option
                                v-for="option in kinds"
                                :key="option.value"
                                :value="option.value"
                            >
                                {{ option.label }}
                            </option>
                        </NativeSelect>
                    </div>
                    <div class="grid gap-1.5">
                        <Label :for="`edit-label-${learning.ulid}`"
                            >Designação</Label
                        >
                        <Input
                            :id="`edit-label-${learning.ulid}`"
                            v-model="edit.label"
                            class="min-h-11"
                            :maxlength="labelMax"
                        />
                    </div>
                    <div class="grid gap-1.5">
                        <Label :for="`edit-subject-${learning.ulid}`"
                            >Disciplina (facultativo)</Label
                        >
                        <NativeSelect
                            :id="`edit-subject-${learning.ulid}`"
                            v-model="edit.subject"
                            class="min-h-11"
                        >
                            <option value="">Qualquer disciplina</option>
                            <option
                                v-for="subject in subjects"
                                :key="subject.ulid"
                                :value="subject.ulid"
                            >
                                {{ subject.name }}
                            </option>
                        </NativeSelect>
                    </div>
                    <div class="grid gap-1.5">
                        <Label :for="`edit-grade-${learning.ulid}`"
                            >Ano (facultativo)</Label
                        >
                        <Input
                            :id="`edit-grade-${learning.ulid}`"
                            v-model="edit.grade_level"
                            class="min-h-11 sm:max-w-32"
                            maxlength="16"
                        />
                    </div>
                    <div class="grid gap-1.5 sm:col-span-2">
                        <Label :for="`edit-body-${learning.ulid}`"
                            >Descrição completa</Label
                        >
                        <textarea
                            :id="`edit-body-${learning.ulid}`"
                            v-model="edit.body"
                            rows="3"
                            :maxlength="bodyMax"
                            class="rounded-md border border-input bg-transparent px-3 py-2 text-sm"
                        />
                    </div>
                    <div class="grid gap-1.5 sm:col-span-2">
                        <Label :for="`edit-aliases-${learning.ulid}`"
                            >Outras designações, uma por linha (só para
                            encontrar)</Label
                        >
                        <textarea
                            :id="`edit-aliases-${learning.ulid}`"
                            v-model="edit.aliases"
                            rows="2"
                            class="rounded-md border border-input bg-transparent px-3 py-2 text-sm"
                        />
                    </div>
                    <InputError
                        class="sm:col-span-2"
                        :message="
                            errorFor(
                                `edit:${learning.ulid}`,
                                'label',
                                'kind',
                                'subject',
                                'grade_level',
                                'body',
                                'aliases',
                            )
                        "
                    />
                    <p class="text-xs text-muted-foreground sm:col-span-2">
                        As questões já associadas continuam associadas e guardam
                        a designação do dia em que o foram.
                    </p>
                    <div class="flex gap-2 sm:col-span-2">
                        <Button
                            type="submit"
                            class="min-h-11"
                            :disabled="processing"
                            >Guardar</Button
                        >
                        <Button
                            type="button"
                            variant="ghost"
                            class="min-h-11"
                            @click="unsavedEdit.request(() => (editing = null))"
                            >Cancelar</Button
                        >
                    </div>
                </form>
                <div
                    v-else
                    class="flex flex-wrap items-start justify-between gap-2"
                >
                    <div class="min-w-0">
                        <p class="text-sm wrap-anywhere">
                            {{ learning.label }}
                        </p>
                        <p class="text-xs text-muted-foreground">
                            {{ details(learning) }}
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-1">
                        <Button
                            type="button"
                            variant="ghost"
                            class="min-h-11"
                            :disabled="impersonating"
                            :aria-label="`Alterar «${learning.label}»`"
                            @click="startEdit(learning)"
                        >
                            <Pencil class="size-4" aria-hidden="true" /> Alterar
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            class="min-h-11"
                            :disabled="impersonating"
                            :aria-label="`Arquivar «${learning.label}»`"
                            data-testid="learning-library-archive"
                            @click="archive(learning)"
                        >
                            <Archive class="size-4" aria-hidden="true" />
                            Arquivar
                        </Button>
                    </div>
                </div>
            </li>
        </ul>

        <details
            v-if="archived.length > 0"
            data-testid="learning-library-archived"
        >
            <summary
                class="flex min-h-11 cursor-pointer items-center text-sm font-semibold"
            >
                Arquivadas ({{ archived.length }})
            </summary>
            <ul class="mt-2 space-y-2">
                <li
                    v-for="learning in archived"
                    :key="learning.ulid"
                    class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-dashed p-3"
                >
                    <p class="min-w-0 text-sm wrap-anywhere">
                        {{ learning.label }}
                        <span class="text-xs text-muted-foreground">
                            · {{ details(learning) }}</span
                        >
                    </p>
                    <Button
                        type="button"
                        variant="ghost"
                        class="min-h-11"
                        :disabled="impersonating"
                        :aria-label="`Reativar «${learning.label}»`"
                        @click="restore(learning)"
                    >
                        <RotateCcw class="size-4" aria-hidden="true" /> Reativar
                    </Button>
                    <InputError
                        class="w-full"
                        :message="
                            lastSource === `restore:${learning.ulid}`
                                ? errors.restore
                                : undefined
                        "
                    />
                </li>
            </ul>
        </details>

        <p class="text-xs text-muted-foreground">
            Arquivar nunca apaga nem desfaz associações. Máximo de
            {{ max }} aprendizagens ativas.
        </p>
    </div>
</template>
