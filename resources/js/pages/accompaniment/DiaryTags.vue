<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { Archive, EyeOff, Eye, Pencil, RotateCcw, Star, Tags } from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import LibraryTabs from '@/components/accompaniment/LibraryTabs.vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { Textarea } from '@/components/ui/textarea';
import { useUnsavedSource } from '@/composables/useUnsavedForms';
import type { DiaryTagOption } from '@/lib/diaryTags';

/**
 * «Acompanhamento → Etiquetas» (E13, contributo 1, decisão 4): a biblioteca de atividades e
 * estratégias frequentes que se marcam nas sessões do Diário. As do sistema leem-se e marcam-se
 * (favorita, escondida); as pessoais — só suas, ninguém mais as vê — criam-se, editam-se e
 * arquivam-se. Arquivar nunca apaga: as sessões que a usaram continuam a mostrá-la.
 *
 * Organizadas por área (a mesma lista dos objetivos), nunca por diagnóstico. Sem anexos.
 *
 * É uma secção da «Biblioteca» (EE17), ao lado dos recursos e estratégias.
 */
export type Props = {
    tags: DiaryTagOption[];
    areas: { value: string; label: string }[];
    limits: { label: number; sentence: number };
    area: { organization: boolean };
    /** «Partilhados na escola» só existe numa instituição (a biblioteca, EE17). */
    institution?: boolean;
};

const props = defineProps<Props>();

const page = usePage();
const impersonating = computed(() => Boolean(page.props.impersonating));
const errors = computed(() => (page.props.errors ?? {}) as Record<string, string>);

const mine = computed(() => props.tags.filter((tag) => !tag.system && !tag.archived));
const system = computed(() => props.tags.filter((tag) => tag.system));
const archived = computed(() => props.tags.filter((tag) => !tag.system && tag.archived));

const draft = reactive({ label: '', area: '', default_sentence: '' });
const editing = ref<string | null>(null);
const edit = reactive({ label: '', area: '', default_sentence: '' });
const processing = ref(false);

const options = { preserveScroll: true, onFinish: () => (processing.value = false) };

function create(): void {
    processing.value = true;
    router.post(
        '/acompanhamento/etiquetas',
        { label: draft.label, area: draft.area || null, default_sentence: draft.default_sentence || null },
        {
            ...options,
            onSuccess: () => {
                draft.label = '';
                draft.area = '';
                draft.default_sentence = '';
            },
        },
    );
}

function startEdit(tag: DiaryTagOption): void {
    editing.value = tag.ulid;
    edit.label = tag.label;
    edit.area = tag.area ?? '';
    edit.default_sentence = tag.default_sentence ?? '';
}

/** A edição em curso difere da etiqueta como está guardada? */
function editIsDirty(): boolean {
    const tag = props.tags.find((candidate) => candidate.ulid === editing.value);

    return tag !== undefined && (edit.label !== tag.label || edit.area !== (tag.area ?? '') || edit.default_sentence !== (tag.default_sentence ?? ''));
}

// ALTERAÇÕES POR GUARDAR (a guarda única da aplicação, useUnsavedForms): a etiqueta nova que se
// começou a escrever e a edição em curso, cada uma com o seu próprio «Guardar». «Cancelar» a
// edição com texto mexido pergunta primeiro.
useUnsavedSource({
    label: 'Etiqueta nova',
    isDirty: () => draft.label.trim() !== '' || draft.default_sentence.trim() !== '',
    isSubmitting: () => processing.value,
    discard: () => {
        draft.label = '';
        draft.area = '';
        draft.default_sentence = '';
    },
});

const unsavedEdit = useUnsavedSource({
    label: 'Edição de uma etiqueta',
    isDirty: editIsDirty,
    isSubmitting: () => processing.value,
    discard: () => (editing.value = null),
});

function cancelEdit(): void {
    unsavedEdit.request(() => (editing.value = null));
}

function saveEdit(tag: DiaryTagOption): void {
    processing.value = true;
    router.put(
        `/acompanhamento/etiquetas/${tag.ulid}`,
        { label: edit.label, area: edit.area || null, default_sentence: edit.default_sentence || null },
        { ...options, onSuccess: () => (editing.value = null) },
    );
}

/** O nome acessível do botão da estrela leva o nome da etiqueta: há um por linha. */
function favouriteLabel(tag: DiaryTagOption): string {
    return tag.favourite ? `Tirar «${tag.label}» das favoritas` : `Marcar «${tag.label}» como favorita`;
}

function setPreference(tag: DiaryTagOption, change: { favourite?: boolean; hidden?: boolean }): void {
    router.put(`/acompanhamento/etiquetas/${tag.ulid}/preferencia`, change, { preserveScroll: true });
}

function archive(tag: DiaryTagOption): void {
    router.post(`/acompanhamento/etiquetas/${tag.ulid}/arquivar`, {}, { preserveScroll: true });
}

function restore(tag: DiaryTagOption): void {
    router.post(`/acompanhamento/etiquetas/${tag.ulid}/reativar`, {}, { preserveScroll: true });
}
</script>

<template>
    <!-- Título genérico. -->
    <Head title="Etiquetas do diário" />

    <div class="mx-auto w-full max-w-4xl space-y-4 p-4">
        <PageHeader title="Educação Especial e Inclusão" description="As atividades e estratégias que marca nas sessões do Diário." />

        <AccompanimentTabs current="library" :area="area" />

        <LibraryTabs current="tags" :institution="institution ?? false" />

        <section class="space-y-3 rounded-xl border border-border p-4" aria-labelledby="tags-new" data-testid="diary-tags-create">
            <h2 id="tags-new" class="flex items-center gap-2 text-sm font-semibold">
                <Tags class="size-4 text-muted-foreground" aria-hidden="true" /> Nova etiqueta
            </h2>
            <form class="grid gap-3 sm:grid-cols-2" @submit.prevent="create">
                <div class="grid gap-1.5">
                    <Label for="tag-label">Nome</Label>
                    <Input id="tag-label" v-model="draft.label" class="min-h-11" :maxlength="limits.label" required />
                    <InputError :message="errors.label" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="tag-area">Área (opcional)</Label>
                    <NativeSelect id="tag-area" v-model="draft.area" class="min-h-11">
                        <option value="">Sem área</option>
                        <option v-for="option in areas" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </NativeSelect>
                </div>
                <div class="grid gap-1.5 sm:col-span-2">
                    <Label for="tag-sentence">Frase para o sumário (opcional)</Label>
                    <Textarea id="tag-sentence" v-model="draft.default_sentence" class="min-h-16" :maxlength="limits.sentence" />
                    <p class="text-xs text-muted-foreground">
                        Usada em «Gerar sumário a partir das etiquetas». Sem frase, entra o nome. Nunca nomes de alunos.
                    </p>
                </div>
                <Button type="submit" class="min-h-11 sm:justify-self-start" :disabled="processing || impersonating">Criar etiqueta</Button>
            </form>
        </section>

        <section class="space-y-2" aria-labelledby="tags-mine" data-testid="diary-tags-mine">
            <h2 id="tags-mine" class="text-sm font-semibold">As minhas etiquetas</h2>
            <p v-if="mine.length === 0" class="text-sm text-muted-foreground">Ainda não criou nenhuma. Só ficam visíveis para si.</p>
            <ul class="space-y-2">
                <li v-for="tag in mine" :key="tag.ulid" class="space-y-2 rounded-lg border border-border p-3" data-testid="diary-tag-row">
                    <template v-if="editing === tag.ulid">
                        <div class="grid gap-2 sm:grid-cols-2">
                            <Input v-model="edit.label" class="min-h-11" :maxlength="limits.label" aria-label="Nome" />
                            <NativeSelect v-model="edit.area" class="min-h-11" aria-label="Área">
                                <option value="">Sem área</option>
                                <option v-for="option in areas" :key="option.value" :value="option.value">{{ option.label }}</option>
                            </NativeSelect>
                            <Textarea v-model="edit.default_sentence" class="min-h-16 sm:col-span-2" :maxlength="limits.sentence" aria-label="Frase para o sumário" />
                        </div>
                        <div class="flex gap-2">
                            <Button type="button" class="min-h-11" :disabled="processing" @click="saveEdit(tag)">Guardar</Button>
                            <Button type="button" variant="ghost" class="min-h-11" data-testid="tag-edit-cancel" @click="cancelEdit">Cancelar</Button>
                        </div>
                    </template>
                    <template v-else>
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0 space-y-1">
                                <p class="text-sm font-medium wrap-anywhere">{{ tag.label }}</p>
                                <p class="text-xs text-muted-foreground">{{ tag.area_label ?? 'Sem área' }}</p>
                                <p v-if="tag.default_sentence" class="text-sm text-muted-foreground wrap-anywhere">{{ tag.default_sentence }}</p>
                            </div>
                            <div class="flex flex-wrap gap-1">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    class="min-h-11 min-w-11"
                                    :aria-pressed="tag.favourite"
                                    :aria-label="favouriteLabel(tag)"
                                    :disabled="impersonating"
                                    data-testid="diary-tag-favourite"
                                    @click="setPreference(tag, { favourite: !tag.favourite })"
                                >
                                    <Star class="size-4" :class="tag.favourite ? 'fill-current text-amber-500' : ''" aria-hidden="true" />
                                </Button>
                                <Button type="button" variant="ghost" class="min-h-11" :disabled="impersonating" @click="startEdit(tag)">
                                    <Pencil class="size-4" aria-hidden="true" /> Editar
                                </Button>
                                <Button type="button" variant="ghost" class="min-h-11" :disabled="impersonating" data-testid="diary-tag-archive" @click="archive(tag)">
                                    <Archive class="size-4" aria-hidden="true" /> Arquivar
                                </Button>
                            </div>
                        </div>
                    </template>
                </li>
            </ul>
        </section>

        <section class="space-y-2" aria-labelledby="tags-system" data-testid="diary-tags-system">
            <h2 id="tags-system" class="text-sm font-semibold">Do Lapispro</h2>
            <p class="text-xs text-muted-foreground">Não se alteram. Pode marcá-las como favoritas ou escondê-las do registo.</p>
            <ul class="space-y-2">
                <li
                    v-for="tag in system"
                    :key="tag.ulid"
                    class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border p-3"
                    :class="tag.hidden ? 'opacity-70' : ''"
                    data-testid="diary-tag-system-row"
                >
                    <div class="min-w-0 space-y-1">
                        <p class="text-sm font-medium wrap-anywhere">
                            {{ tag.label }}
                            <Badge v-if="tag.hidden" variant="secondary" class="ml-1">Escondida</Badge>
                        </p>
                        <p class="text-xs text-muted-foreground">{{ tag.area_label ?? 'Sem área' }}</p>
                    </div>
                    <div class="flex gap-1">
                        <Button
                            v-if="!tag.hidden"
                            type="button"
                            variant="ghost"
                            class="min-h-11 min-w-11"
                            :aria-pressed="tag.favourite"
                            :aria-label="favouriteLabel(tag)"
                            :disabled="impersonating"
                            data-testid="diary-tag-favourite"
                            @click="setPreference(tag, { favourite: !tag.favourite })"
                        >
                            <Star class="size-4" :class="tag.favourite ? 'fill-current text-amber-500' : ''" aria-hidden="true" />
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            class="min-h-11"
                            :disabled="impersonating"
                            data-testid="diary-tag-hide"
                            @click="setPreference(tag, { hidden: !tag.hidden })"
                        >
                            <component :is="tag.hidden ? Eye : EyeOff" class="size-4" aria-hidden="true" />
                            {{ tag.hidden ? 'Mostrar' : 'Esconder' }}
                        </Button>
                    </div>
                </li>
            </ul>
        </section>

        <details v-if="archived.length > 0" class="group" data-testid="diary-tags-archived">
            <summary class="flex min-h-11 cursor-pointer items-center text-sm font-semibold">Arquivadas ({{ archived.length }})</summary>
            <ul class="mt-2 space-y-2">
                <li v-for="tag in archived" :key="tag.ulid" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-dashed p-3">
                    <p class="text-sm wrap-anywhere">{{ tag.label }}</p>
                    <Button type="button" variant="ghost" class="min-h-11" :disabled="impersonating" @click="restore(tag)">
                        <RotateCcw class="size-4" aria-hidden="true" /> Reativar
                    </Button>
                </li>
            </ul>
        </details>
    </div>
</template>
