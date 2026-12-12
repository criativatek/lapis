<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import LibraryTabs from '@/components/accompaniment/LibraryTabs.vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import TagListInput from '@/components/resources/TagListInput.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { Textarea } from '@/components/ui/textarea';
import { useUnsavedForm } from '@/composables/useUnsavedForms';
import type { Option, ResourceKind } from '@/lib/pedagogicalResources';

/**
 * Criar ou editar um recurso da biblioteca (E13, EE17; §10.24). Só o tipo e o título são
 * obrigatórios. Organiza-se por áreas, necessidades pedagógicas, competências e objetivos — nunca
 * por diagnóstico — e por etiquetas livres.
 *
 * DIREITOS DE AUTOR: a aplicação nunca copia conteúdo externo nem guarda ficheiros; o profissional
 * regista a ligação, a fonte e a nota de licença. Um recurso não é sobre um aluno: o texto di-lo.
 */
export type Props = {
    mode: 'create' | 'edit';
    resource: {
        ulid: string;
        kind: ResourceKind;
        title: string;
        description: string | null;
        url: string | null;
        source: string | null;
        licence_note: string | null;
        areas: string[];
        needs: string[];
        competences: string[];
        objectives: string[];
        tags: string[];
        shared: boolean;
        archived: boolean;
    } | null;
    options: { kinds: Option[]; areas: Option[]; needSuggestions: string[] };
    limits: { title: number; description: number; url: number; source: number; licence: number; tag: number; perFacet: number };
    canShare: boolean;
    area: { organization: boolean };
};

const props = defineProps<Props>();

const resource = props.resource;

const form = useForm({
    kind: resource?.kind ?? 'strategy',
    title: resource?.title ?? '',
    description: resource?.description ?? '',
    url: resource?.url ?? '',
    source: resource?.source ?? '',
    licence_note: resource?.licence_note ?? '',
    areas: [...(resource?.areas ?? [])],
    needs: [...(resource?.needs ?? [])],
    competences: [...(resource?.competences ?? [])],
    objectives: [...(resource?.objectives ?? [])],
    tags: [...(resource?.tags ?? [])],
});

const errors = computed(() => form.errors as Record<string, string | undefined>);

function toggleArea(value: string): void {
    form.areas = form.areas.includes(value) ? form.areas.filter((area) => area !== value) : [...form.areas, value];
}

function firstError(prefix: string): string | undefined {
    return errors.value[prefix] ?? Object.entries(errors.value).find(([key]) => key.startsWith(`${prefix}.`))?.[1];
}

function submit(): void {
    if (props.mode === 'create') {
        form.post('/acompanhamento/biblioteca', { preserveScroll: true });
    } else if (resource) {
        form.put(`/acompanhamento/biblioteca/${resource.ulid}`, { preserveScroll: true });
    }
}

// ALTERAÇÕES POR GUARDAR: sair desta página com o formulário mexido pergunta primeiro
// (a guarda única da aplicação, useUnsavedForms).
useUnsavedForm(form, { label: () => (props.mode === 'create' ? 'Novo recurso' : 'Editar recurso'), submit });
</script>

<template>
    <Head title="Biblioteca" />

    <div class="mx-auto w-full max-w-2xl space-y-2 p-4">
        <PageHeader :title="mode === 'create' ? 'Novo recurso' : 'Editar recurso'" description="Uma estratégia, atividade, material, ligação ou modelo para reutilizar." />

        <AccompanimentTabs current="library" :area="area" />

        <LibraryTabs current="resources" :institution="canShare" />

        <form class="space-y-6" data-testid="resource-form" @submit.prevent="submit">
            <p class="rounded-md border border-border bg-muted/40 p-3 text-sm text-muted-foreground" data-testid="resource-hint">
                Um recurso serve qualquer aluno: não escreva nomes nem dados de alunos. A aplicação não guarda ficheiros nem copia
                conteúdos — registe a ligação e indique a fonte.
                <template v-if="canShare"> Fica só seu até o partilhar com a escola.</template>
            </p>

            <div class="grid gap-4 sm:grid-cols-3">
                <div class="grid gap-1.5">
                    <Label for="resource-kind">Tipo</Label>
                    <NativeSelect id="resource-kind" v-model="form.kind" class="min-h-11" required>
                        <option v-for="option in options.kinds" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </NativeSelect>
                    <InputError :message="form.errors.kind" />
                </div>
                <div class="grid gap-1.5 sm:col-span-2">
                    <Label for="resource-title">Título</Label>
                    <Input id="resource-title" v-model="form.title" class="min-h-11" :maxlength="limits.title" required data-testid="resource-title" />
                    <InputError :message="form.errors.title" />
                </div>
            </div>

            <div class="grid gap-1.5">
                <Label for="resource-description">Descrição (opcional)</Label>
                <Textarea id="resource-description" v-model="form.description" class="min-h-24" :maxlength="limits.description" />
                <p class="text-xs text-muted-foreground">Como se usa, para que serve, adaptações possíveis.</p>
                <InputError :message="form.errors.description" />
            </div>

            <div class="grid gap-1.5">
                <Label for="resource-url">Ligação (opcional)</Label>
                <Input
                    id="resource-url"
                    v-model="form.url"
                    type="url"
                    inputmode="url"
                    class="min-h-11"
                    :maxlength="limits.url"
                    placeholder="https://"
                    data-testid="resource-url"
                />
                <p class="text-xs text-muted-foreground">Só endereços que comecem por http:// ou https://.</p>
                <InputError :message="form.errors.url" />
            </div>

            <fieldset class="space-y-2">
                <legend class="text-sm font-medium">Áreas</legend>
                <ul class="flex flex-wrap gap-1.5">
                    <li v-for="option in options.areas" :key="option.value">
                        <button
                            type="button"
                            class="inline-flex min-h-11 items-center rounded-full border px-3 text-sm"
                            :class="form.areas.includes(option.value) ? 'border-primary bg-primary/10 font-semibold' : 'border-input'"
                            :aria-pressed="form.areas.includes(option.value)"
                            :data-area="option.value"
                            @click="toggleArea(option.value)"
                        >
                            {{ option.label }}
                        </button>
                    </li>
                </ul>
                <InputError :message="firstError('areas')" />
            </fieldset>

            <TagListInput
                id="resource-needs"
                v-model="form.needs"
                label="Necessidades pedagógicas"
                help="A que necessidade responde (por exemplo, interpretação de enunciados). Nunca um diagnóstico."
                :max="limits.perFacet"
                :max-length="limits.tag"
                :suggestions="options.needSuggestions"
            />
            <InputError :message="firstError('needs')" />

            <TagListInput
                id="resource-competences"
                v-model="form.competences"
                label="Competências"
                help="As competências que trabalha."
                :max="limits.perFacet"
                :max-length="limits.tag"
            />
            <InputError :message="firstError('competences')" />

            <TagListInput
                id="resource-objectives"
                v-model="form.objectives"
                label="Objetivos"
                help="Os objetivos pedagógicos que serve (não os de um aluno)."
                :max="limits.perFacet"
                :max-length="limits.tag"
            />
            <InputError :message="firstError('objectives')" />

            <TagListInput
                id="resource-tags"
                v-model="form.tags"
                label="Etiquetas livres"
                help="Por exemplo: DUA, pictogramas, rotinas, textos graduados."
                :max="limits.perFacet"
                :max-length="limits.tag"
            />
            <InputError :message="firstError('tags')" />

            <fieldset class="space-y-3 rounded-lg border border-border p-3">
                <legend class="px-1 text-sm font-medium">Fonte e direitos de autor</legend>
                <div class="grid gap-1.5">
                    <Label for="resource-source">Fonte ou autoria (opcional)</Label>
                    <Input id="resource-source" v-model="form.source" class="min-h-11" :maxlength="limits.source" placeholder="Quem criou, onde foi publicado" />
                    <InputError :message="form.errors.source" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="resource-licence">Nota de licença (opcional)</Label>
                    <Input id="resource-licence" v-model="form.licence_note" class="min-h-11" :maxlength="limits.licence" placeholder="Por exemplo: CC BY-SA 4.0, uso interno" />
                    <InputError :message="form.errors.licence_note" />
                </div>
                <p class="text-xs text-muted-foreground">Respeite os direitos de autor: refira e ligue ao original, em vez de o copiar.</p>
            </fieldset>

            <div class="flex flex-wrap gap-2">
                <Button type="submit" class="min-h-11" :disabled="form.processing" data-testid="resource-save">Guardar</Button>
                <Button as-child variant="ghost" class="min-h-11"><Link href="/acompanhamento/biblioteca">Cancelar</Link></Button>
            </div>
        </form>
    </div>
</template>
