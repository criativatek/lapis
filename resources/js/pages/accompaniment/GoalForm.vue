<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ChevronDown } from '@lucide/vue';
import { computed, ref } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import SensitiveTextHint from '@/components/accompaniment/SensitiveTextHint.vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import ResourcePicker from '@/components/resources/ResourcePicker.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useUnsavedForm } from '@/composables/useUnsavedForms';
import type { ResourceReference } from '@/lib/pedagogicalResources';
import { isNumericIndicator } from '@/lib/studentGoals';
import type { Option, StudentGoal } from '@/lib/studentGoals';

/**
 * Criar ou editar um objetivo individual (E13, EE10). PROGRESSIVO: primeiro só a descrição
 * — a única coisa obrigatória —, com sugestões da biblioteca pedagógica que já existe
 * (escolher COPIA o texto, nunca liga); «Mais detalhes» abre o resto (área, situação
 * inicial, resultado pretendido, prazo, estratégias, critérios, indicador, responsáveis e
 * a partilha com os professores da turma).
 *
 * Sem quantificação artificial: o indicador por omissão é «sem indicador (narrativa)»; a
 * unidade só existe na frequência e o valor-alvo só nos indicadores numéricos. O servidor
 * valida tudo (StudentGoalRules).
 *
 * RECURSOS DA BIBLIOTECA (EE17): nas estratégias, referem-se recursos do banco de recursos e
 * estratégias. Quem lê o objetivo vê o título, o tipo e a ligação de cada um; referir um recurso
 * PRIVADO pede confirmação antes.
 */
export type Suggestion = { text: string; source: string };

export type Props = {
    mode: 'create' | 'edit';
    student: { ulid: string; identification: string };
    goal: StudentGoal | null;
    suggestions: Suggestion[];
    suggestionFilters: { area: string | null; q: string };
    responsibles: { id: number; name: string }[];
    defaults: { responsibles: number[]; starts_on: string };
    options: { areas: Option[]; indicators: Option[] };
    area: { organization: boolean };
};

const props = defineProps<Props>();

const goal = props.goal;

const form = useForm({
    description: goal?.description ?? '',
    area: goal?.area ?? '',
    initial_situation: goal?.initial_situation ?? '',
    expected_outcome: goal?.expected_outcome ?? '',
    starts_on: goal?.starts_on ?? props.defaults.starts_on,
    due_on: goal?.due_on ?? '',
    strategies: goal?.strategies ?? '',
    monitoring_criteria: goal?.monitoring_criteria ?? '',
    indicator_type: goal?.indicator.type ?? 'narrative',
    indicator_unit: goal?.indicator.unit ?? '',
    indicator_target: goal?.indicator.target?.replace(',', '.') ?? '',
    share_with_class_teachers: goal?.shared ?? false,
    responsibles: [...props.defaults.responsibles],
});

// Os recursos referidos: guardam-se os objetos para os mostrar; vão para o servidor só os ulids.
const resources = ref<ResourceReference[]>([...(goal?.resources ?? [])]);

// Em edição, os detalhes abrem se já houver algum preenchido; na criação começa-se pela descrição.
const details = ref(
    props.mode === 'edit' &&
        Boolean(goal?.area || goal?.initial_situation || goal?.expected_outcome || goal?.due_on || goal?.strategies || goal?.monitoring_criteria || goal?.shared || goal?.indicator.type !== 'narrative' || (goal?.resources ?? []).length > 0),
);

const suggestionArea = ref<string>(props.suggestionFilters.area ?? '');
const suggestionQuery = ref<string>(props.suggestionFilters.q);
const numeric = computed(() => isNumericIndicator(form.indicator_type));

function searchSuggestions(): void {
    router.get(
        `/acompanhamento/alunos/${props.student.ulid}/objetivos/novo`,
        { ...(suggestionArea.value !== '' ? { area: suggestionArea.value } : {}), ...(suggestionQuery.value.trim() !== '' ? { q: suggestionQuery.value.trim() } : {}) },
        { only: ['suggestions', 'suggestionFilters'], preserveState: true, preserveScroll: true, replace: true },
    );
}

function choose(suggestion: Suggestion): void {
    // Copiar, nunca ligar: o texto passa a ser do objetivo e pode ser editado.
    form.description = suggestion.text;

    if (form.area === '' && suggestionArea.value !== '') {
        form.area = suggestionArea.value;
    }
}

const textFields = [
    { key: 'initial_situation', label: 'Situação inicial', help: 'O ponto de partida, descrito pelo que o aluno faz.' },
    { key: 'expected_outcome', label: 'Resultado pretendido', help: 'O que se espera observar no fim do prazo.' },
    { key: 'strategies', label: 'Estratégias', help: 'Partilhadas com a turma quando marcar a partilha abaixo.' },
    { key: 'monitoring_criteria', label: 'Critérios de acompanhamento', help: 'Como se vai saber que o objetivo está a ser alcançado.' },
] as const;

function submit(): void {
    // A unidade só existe na frequência e o valor-alvo só nos indicadores numéricos.
    form.transform((data) => ({
        ...data,
        indicator_unit: data.indicator_type === 'frequency' ? data.indicator_unit : '',
        indicator_target: isNumericIndicator(data.indicator_type) ? data.indicator_target : '',
        resources: resources.value.map((resource) => resource.ulid),
    }));

    if (props.mode === 'create') {
        form.post(`/acompanhamento/alunos/${props.student.ulid}/objetivos`, { preserveScroll: true });
    } else if (goal) {
        form.put(`/acompanhamento/objetivos/${goal.ulid}`, { preserveScroll: true });
    }
}

const cancelHref = computed(() => (props.mode === 'edit' && goal ? `/acompanhamento/objetivos/${goal.ulid}` : `/acompanhamento/alunos/${props.student.ulid}`));

// ALTERAÇÕES POR GUARDAR: sair com o formulário mexido pergunta primeiro (a guarda única
// da aplicação, useUnsavedForms).
const initialResources = resources.value.map((resource) => resource.ulid).join(',');

useUnsavedForm(form, {
    label: () => (props.mode === 'create' ? 'Novo objetivo' : 'Editar objetivo'),
    submit,
    // Os recursos referidos vivem fora do `useForm`: também contam.
    isDirty: () => form.isDirty || resources.value.map((resource) => resource.ulid).join(',') !== initialResources,
});
</script>

<template>
    <Head title="Educação Especial e Inclusão" />

    <div class="mx-auto w-full max-w-2xl space-y-2 p-4">
        <PageHeader :title="mode === 'create' ? 'Novo objetivo' : 'Editar objetivo'" :description="student.identification" />

        <AccompanimentTabs current="goals" :area="area" />

        <form class="space-y-6" data-testid="goal-form" @submit.prevent="submit">
            <SensitiveTextHint />

            <div class="grid gap-2">
                <Label for="description">Objetivo</Label>
                <textarea
                    id="description"
                    v-model="form.description"
                    rows="3"
                    maxlength="2000"
                    required
                    class="w-full rounded-md border border-border bg-transparent px-3 py-2 text-sm"
                    placeholder="Por exemplo: ler e compreender instruções curtas de uma tarefa."
                />
                <InputError :message="form.errors.description" />
            </div>

            <details v-if="mode === 'create'" class="group rounded-lg border border-border" data-testid="goal-suggestions">
                <summary class="flex min-h-11 cursor-pointer items-center justify-between px-3 text-sm font-medium">
                    Sugestões da biblioteca pedagógica
                    <ChevronDown class="size-4 transition-transform group-open:rotate-180" aria-hidden="true" />
                </summary>
                <div class="space-y-3 px-3 pb-3">
                    <div class="grid gap-2 sm:grid-cols-2">
                        <div class="grid gap-1">
                            <label for="suggestion-area" class="text-xs text-muted-foreground">Área</label>
                            <NativeSelect id="suggestion-area" v-model="suggestionArea" aria-label="Área das sugestões" class="h-11" @change="searchSuggestions">
                                <option value="">Todas</option>
                                <option v-for="option in options.areas" :key="option.value" :value="option.value">{{ option.label }}</option>
                            </NativeSelect>
                        </div>
                        <div class="grid gap-1">
                            <label for="suggestion-q" class="text-xs text-muted-foreground">Procurar</label>
                            <input id="suggestion-q" v-model="suggestionQuery" type="search" aria-label="Procurar nas sugestões" class="h-11 rounded-md border border-border bg-transparent px-3 text-sm" @keydown.enter.prevent="searchSuggestions" />
                        </div>
                    </div>
                    <p v-if="suggestions.length === 0" class="text-sm text-muted-foreground">Sem sugestões para esta procura.</p>
                    <ul v-else class="space-y-2">
                        <li v-for="(suggestion, index) in suggestions" :key="index">
                            <button
                                type="button"
                                class="min-h-11 w-full rounded-md border border-border px-3 py-2 text-left text-sm hover:bg-muted/50"
                                data-testid="suggestion"
                                @click="choose(suggestion)"
                            >
                                {{ suggestion.text }}
                                <span class="block text-xs text-muted-foreground">{{ suggestion.source }}</span>
                            </button>
                        </li>
                    </ul>
                    <p class="text-xs text-muted-foreground">Escolher uma sugestão copia o texto para o objetivo; pode depois alterá-lo.</p>
                </div>
            </details>

            <Button v-if="!details" type="button" variant="outline" class="min-h-11" data-testid="more-details" @click="details = true">Mais detalhes</Button>

            <div v-if="details" class="space-y-5" data-testid="goal-details">
                <div class="grid gap-2 sm:grid-cols-2">
                    <div class="grid gap-1">
                        <Label for="area">Área</Label>
                        <NativeSelect id="area" v-model="form.area" class="h-11">
                            <option value="">Sem área</option>
                            <option v-for="option in options.areas" :key="option.value" :value="option.value">{{ option.label }}</option>
                        </NativeSelect>
                        <InputError :message="form.errors.area" />
                    </div>
                    <div class="grid gap-1">
                        <Label for="due-on">Prazo</Label>
                        <input id="due-on" v-model="form.due_on" type="date" class="h-11 rounded-md border border-border bg-transparent px-3 text-sm" />
                        <InputError :message="form.errors.due_on" />
                    </div>
                </div>

                <div class="grid gap-1">
                    <Label for="starts-on">Início</Label>
                    <input id="starts-on" v-model="form.starts_on" type="date" class="h-11 rounded-md border border-border bg-transparent px-3 text-sm sm:w-1/2" />
                    <InputError :message="form.errors.starts_on" />
                </div>

                <div v-for="field in textFields" :key="field.key" class="grid gap-1">
                    <Label :for="field.key">{{ field.label }}</Label>
                    <textarea :id="field.key" v-model="form[field.key]" rows="3" maxlength="2000" class="w-full rounded-md border border-border bg-transparent px-3 py-2 text-sm" />
                    <p class="text-xs text-muted-foreground">{{ field.help }}</p>
                    <InputError :message="form.errors[field.key]" />
                </div>

                <ResourcePicker
                    v-model="resources"
                    warn-private
                    note="Quem lê este objetivo — os profissionais que acompanham hoje o aluno — vê o título, o tipo e a ligação dos recursos referidos. Os professores da turma não os veem."
                    private-notice="Ao referi-lo neste objetivo, quem lê o objetivo passa a ver o título, o tipo e a ligação. A descrição, a fonte e as etiquetas continuam só suas."
                    :error="(form.errors as Record<string, string | undefined>).resources"
                />

                <fieldset class="space-y-3 rounded-lg border border-border p-3">
                    <legend class="px-1 text-sm font-medium">Indicador</legend>
                    <div class="grid gap-1">
                        <Label for="indicator-type">Como se acompanha</Label>
                        <NativeSelect id="indicator-type" v-model="form.indicator_type" class="h-11">
                            <option v-for="option in options.indicators" :key="option.value" :value="option.value">{{ option.label }}</option>
                        </NativeSelect>
                        <p class="text-xs text-muted-foreground">Sem pontuação global: cada observação regista só o que este indicador permite, a autonomia e o desempenho em separado.</p>
                        <InputError :message="form.errors.indicator_type" />
                    </div>
                    <div v-if="form.indicator_type === 'frequency'" class="grid gap-1">
                        <Label for="indicator-unit">Unidade (opcional)</Label>
                        <input id="indicator-unit" v-model="form.indicator_unit" type="text" maxlength="40" placeholder="por exemplo: vezes por sessão" class="h-11 rounded-md border border-border bg-transparent px-3 text-sm" />
                        <InputError :message="form.errors.indicator_unit" />
                    </div>
                    <div v-if="numeric" class="grid gap-1">
                        <Label for="indicator-target">Valor-alvo (opcional)</Label>
                        <input id="indicator-target" v-model="form.indicator_target" type="number" inputmode="decimal" min="0" class="h-11 w-36 rounded-md border border-border bg-transparent px-3 text-sm" />
                        <InputError :message="form.errors.indicator_target" />
                    </div>
                </fieldset>

                <fieldset v-if="responsibles.length > 0" class="space-y-2">
                    <legend class="text-sm font-medium">Responsáveis</legend>
                    <label v-for="person in responsibles" :key="person.id" class="flex min-h-11 items-center gap-3 text-sm">
                        <input v-model="form.responsibles" type="checkbox" :value="person.id" class="size-5" />
                        {{ person.name }}
                    </label>
                    <p class="text-xs text-muted-foreground">Só profissionais que acompanham hoje este aluno.</p>
                    <InputError :message="form.errors.responsibles" />
                </fieldset>

                <label class="flex min-h-11 items-start gap-3 text-sm">
                    <input v-model="form.share_with_class_teachers" type="checkbox" class="mt-0.5 size-5" data-testid="share-toggle" />
                    <span>
                        Partilhar com os professores da turma
                        <span class="block text-xs text-muted-foreground">
                            Veem a descrição, a área, o prazo, o estado e as estratégias na «Evolução do aluno». Nunca a situação inicial, os critérios, as observações nem as revisões.
                        </span>
                    </span>
                </label>
            </div>

            <div class="flex flex-wrap gap-2">
                <Button type="submit" class="min-h-11" :disabled="form.processing">Guardar</Button>
                <Button as-child variant="ghost" class="min-h-11"><Link :href="cancelHref">Cancelar</Link></Button>
            </div>
        </form>
    </div>
</template>
