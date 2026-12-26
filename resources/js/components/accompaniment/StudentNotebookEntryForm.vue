<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useUnsavedForm } from '@/composables/useUnsavedForms';
import { narrowerOrEqualScopes } from '@/lib/studentNotebook';
import type { NotebookEntry, NotebookFormOptions, NotebookOption, NotebookScope } from '@/lib/studentNotebook';

/**
 * O FORMULÁRIO de um registo da caderneta pedagógica (§10.22): um campo de texto, o tipo em
 * botões (um toque), com quem partilhar (um toque) e, por baixo, a data e o contexto — já
 * preenchidos (hoje, e o primeiro contexto de quem escreve). Feito para registar em menos de
 * 30 segundos no telemóvel.
 *
 * `mode: 'narrow'` — o autor que já não trabalha hoje com o aluno só RESTRINGE a partilha: o
 * formulário mostra apenas o âmbito atual e os mais estreitos, e reenvia o resto como está.
 *
 * Guardar é um gesto explícito; se falhar, o texto fica como foi escrito.
 */
const props = withDefaults(
    defineProps<{
        options: NotebookFormOptions;
        action: string;
        method: 'post' | 'put';
        entry?: NotebookEntry | null;
        mode?: 'full' | 'narrow';
        idPrefix?: string;
        submitLabel?: string;
    }>(),
    { entry: null, mode: 'full', idPrefix: 'notebook', submitLabel: 'Guardar' },
);

const emit = defineEmits<{ saved: []; cancel: [] }>();

/** Os contextos possíveis; na edição, o atual fica sempre disponível mesmo que já não seja um dos de hoje. */
const contexts = computed<NotebookOption[]>(() => {
    const list = [...props.options.contexts];
    const token = props.entry?.context_token;

    if (token && !list.some((option) => option.value === token)) {
        list.unshift({ value: token, label: `${props.entry?.context_label ?? 'Contexto'} (atual)` });
    }

    return list;
});

const scopes = computed(() =>
    props.mode === 'narrow' && props.entry ? narrowerOrEqualScopes(props.options.scopes, props.entry.scope) : props.options.scopes,
);

const form = useForm({
    kind: props.entry?.kind ?? '',
    body: props.entry?.body ?? '',
    occurred_on: props.entry?.occurred_on ?? props.options.today,
    context: props.entry?.context_token ?? contexts.value[0]?.value ?? 'general',
    scope: (props.entry?.scope ?? props.options.default_scope) as NotebookScope,
    ...(props.entry ? { lock_version: props.entry.lock_version ?? 0 } : {}),
});

const selectedScope = computed(() => props.options.scopes.find((option) => option.value === form.scope) ?? null);
const scopeDescription = computed(() => {
    if (form.scope === 'accompaniment' && props.options.accompanied === false) {
        return 'Ninguém acompanha hoje este aluno: por agora este registo só fica visível para si; quem vier a acompanhar o aluno passa a poder lê-lo.';
    }

    return selectedScope.value?.description ?? null;
});
const remaining = computed(() => props.options.max_length - form.body.length);
/** O conflito de versão (outra gravação entretanto): o texto fica no formulário. */
const lockError = computed(() => (form.errors as Record<string, string | undefined>).lock_version);

function submit(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            if (props.method === 'post') {
                // A escolha de partilha e o contexto ficam: só o texto e o tipo recomeçam.
                form.reset('body', 'kind', 'occurred_on');
                form.occurred_on = props.options.today;
            }

            emit('saved');
        },
    };

    if (props.method === 'post') {
        form.post(props.action, options);
    } else {
        form.put(props.action, options);
    }
}

// ALTERAÇÕES POR GUARDAR (a guarda única da aplicação, useUnsavedForms). Num registo novo só o
// texto é trabalho que se perde — a partilha e o contexto ficam escolhidos de uma vez para a
// outra; numa edição conta qualquer campo. «Cancelar» a edição com texto mexido pergunta primeiro.
const unsaved = useUnsavedForm(form, {
    label: () => (props.method === 'post' ? 'Registo da caderneta' : 'Edição de um registo da caderneta'),
    submit,
    isDirty: () => (props.method === 'post' ? form.body.trim() !== '' : form.isDirty === true),
});

function cancel(): void {
    unsaved.request(() => emit('cancel'));
}
</script>

<template>
    <form :data-testid="`${idPrefix}-form`" @submit.prevent="submit">
        <!-- Enquanto grava, nada se mexe: o que se escrevesse agora perdia-se ao repor o formulário. -->
        <fieldset :disabled="form.processing" class="min-w-0 space-y-4">
        <p v-if="lockError" class="rounded-lg border border-destructive/40 bg-destructive/5 p-3 text-sm text-destructive" role="alert">
            {{ lockError }}
        </p>

        <template v-if="mode === 'full'">
            <fieldset class="space-y-2">
                <legend class="text-sm font-medium">Tipo</legend>
                <div class="flex flex-wrap gap-2" role="radiogroup" aria-label="Tipo de registo">
                    <label v-for="kind in options.kinds" :key="kind.value" class="cursor-pointer" :data-testid="`${idPrefix}-kind-${kind.value}`">
                        <input v-model="form.kind" type="radio" class="peer sr-only" :name="`${idPrefix}-kind`" :value="kind.value" />
                        <span
                            class="inline-flex min-h-11 items-center rounded-full border border-border px-3 text-sm peer-checked:border-primary peer-checked:bg-primary peer-checked:text-primary-foreground peer-focus-visible:ring-2 peer-focus-visible:ring-ring hover:bg-muted/60"
                        >
                            {{ kind.label }}
                        </span>
                    </label>
                </div>
                <InputError :message="form.errors.kind" />
            </fieldset>

            <div class="grid gap-1">
                <Label :for="`${idPrefix}-body`">O que foi observado</Label>
                <textarea
                    :id="`${idPrefix}-body`"
                    v-model="form.body"
                    rows="3"
                    :maxlength="options.max_length"
                    class="min-h-11 w-full rounded-md border border-border bg-transparent px-3 py-2 text-base md:text-sm"
                    placeholder="Ex.: leu o texto em voz alta sem ajuda pela primeira vez."
                    :data-testid="`${idPrefix}-body`"
                />
                <p class="text-xs text-muted-foreground">Uma anotação curta, sem informação de saúde nem clínica. Restam {{ remaining }} carateres.</p>
                <InputError :message="form.errors.body" />
            </div>
        </template>

        <fieldset class="space-y-2">
            <legend class="text-sm font-medium">Partilhar com</legend>
            <div class="flex flex-wrap gap-2" role="radiogroup" aria-label="Com quem partilhar">
                <label v-for="scope in scopes" :key="scope.value" class="cursor-pointer" :data-testid="`${idPrefix}-scope-${scope.value}`">
                    <input v-model="form.scope" type="radio" class="peer sr-only" :name="`${idPrefix}-scope`" :value="scope.value" />
                    <span
                        class="inline-flex min-h-11 items-center rounded-md border border-border px-3 text-sm peer-checked:border-primary peer-checked:bg-primary/10 peer-checked:font-medium peer-checked:text-primary peer-focus-visible:ring-2 peer-focus-visible:ring-ring hover:bg-muted/60"
                    >
                        {{ scope.label }}
                    </span>
                </label>
            </div>
            <p v-if="scopeDescription" class="text-xs text-muted-foreground" :data-testid="`${idPrefix}-scope-description`">{{ scopeDescription }}</p>
            <InputError :message="form.errors.scope" />
        </fieldset>

        <div v-if="mode === 'full'" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <div class="grid gap-1">
                <Label :for="`${idPrefix}-date`">Data</Label>
                <Input :id="`${idPrefix}-date`" v-model="form.occurred_on" type="date" :max="options.today" class="h-11" :data-testid="`${idPrefix}-date`" />
                <InputError :message="form.errors.occurred_on" />
            </div>
            <div class="grid gap-1">
                <Label :for="`${idPrefix}-context`">Contexto</Label>
                <NativeSelect :id="`${idPrefix}-context`" v-model="form.context" class="h-11" :data-testid="`${idPrefix}-context`">
                    <option v-for="context in contexts" :key="context.value" :value="context.value">{{ context.label }}</option>
                </NativeSelect>
                <InputError :message="form.errors.context" />
            </div>
        </div>

        <div class="flex flex-wrap gap-2">
            <Button type="submit" class="min-h-11" :disabled="form.processing" :data-testid="`${idPrefix}-submit`">{{ submitLabel }}</Button>
            <Button v-if="method === 'put'" type="button" variant="ghost" class="min-h-11" data-testid="notebook-cancel" @click="cancel">Cancelar</Button>
        </div>
        </fieldset>
    </form>
</template>
