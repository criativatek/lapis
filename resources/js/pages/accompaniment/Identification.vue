<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedForm } from '@/composables/useUnsavedForms';

export type Props = {
    student: { ulid: string; pseudonym: string; kind: 'pseudonym' | 'initials' | 'name'; text: string };
    area: { organization: boolean };
};

const props = defineProps<Props>();

const form = useForm({
    kind: props.student.kind,
    text: props.student.text,
});

function submit(): void {
    form.put(`/acompanhamento/alunos/${props.student.ulid}/identificacao`, { preserveScroll: true });
}

// ALTERAÇÕES POR GUARDAR: sair desta página com o formulário mexido pergunta primeiro
// (a guarda única da aplicação, useUnsavedForms).
useUnsavedForm(form, { label: 'Identificação do aluno', submit });
</script>

<template>
    <Head title="Identificação do aluno" />

    <div class="mx-auto w-full max-w-2xl space-y-2 p-4">
        <PageHeader title="Identificação do aluno" description="Só o pseudónimo basta; o nome nunca é obrigatório." />

        <AccompanimentTabs current="students" :area="area" />

        <form class="space-y-6" @submit.prevent="submit">
            <p class="text-sm text-muted-foreground">Pseudónimo: <span class="font-mono">{{ student.pseudonym }}</span> (não muda).</p>

            <div class="grid gap-2" role="radiogroup" aria-label="Como identificar o aluno">
                <label class="inline-flex min-h-11 items-center gap-2 text-sm">
                    <input v-model="form.kind" type="radio" value="pseudonym" class="size-4" />
                    Só o pseudónimo (remove o nome ou as iniciais guardados)
                </label>
                <label class="inline-flex min-h-11 items-center gap-2 text-sm">
                    <input v-model="form.kind" type="radio" value="initials" class="size-4" />
                    Iniciais
                </label>
                <label class="inline-flex min-h-11 items-center gap-2 text-sm">
                    <input v-model="form.kind" type="radio" value="name" class="size-4" />
                    Nome
                </label>
            </div>

            <div v-if="form.kind !== 'pseudonym'" class="grid gap-2">
                <Label for="identification-text">{{ form.kind === 'initials' ? 'Iniciais' : 'Nome' }}</Label>
                <Input id="identification-text" v-model="form.text" class="h-11" maxlength="120" />
                <InputError :message="form.errors.text" />
            </div>

            <div class="flex flex-wrap gap-2">
                <Button type="submit" class="min-h-11" :disabled="form.processing || (form.kind !== 'pseudonym' && form.text.trim() === '')">Guardar</Button>
                <Button as-child variant="ghost" class="min-h-11"><Link :href="`/acompanhamento/alunos/${student.ulid}`">Cancelar</Link></Button>
            </div>
        </form>
    </div>
</template>
