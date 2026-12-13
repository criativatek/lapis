<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import SensitiveTextHint from '@/components/accompaniment/SensitiveTextHint.vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useUnsavedForm } from '@/composables/useUnsavedForms';

export type Props = {
    accompaniment: { ulid: string; responsibility_label: string; purpose: string | null; shared_note: string | null };
    area: { organization: boolean };
};

const props = defineProps<Props>();

const form = useForm({
    purpose: props.accompaniment.purpose ?? '',
    shared_note: props.accompaniment.shared_note ?? '',
});

function submit(): void {
    form.put(`/acompanhamento/${props.accompaniment.ulid}`, { preserveScroll: true });
}

// ALTERAÇÕES POR GUARDAR: sair desta página com o formulário mexido pergunta primeiro
// (a guarda única da aplicação, useUnsavedForms).
useUnsavedForm(form, { label: 'Editar acompanhamento', submit });
</script>

<template>
    <Head title="Educação Especial e Inclusão" />

    <div class="mx-auto w-full max-w-2xl space-y-2 p-4">
        <PageHeader title="Finalidade e informação partilhada" :description="accompaniment.responsibility_label" />

        <AccompanimentTabs current="students" :area="area" />

        <form class="space-y-6" @submit.prevent="submit">
            <SensitiveTextHint />

            <div class="grid gap-2">
                <Label for="purpose">Finalidade da intervenção</Label>
                <textarea id="purpose" v-model="form.purpose" rows="4" maxlength="1000" class="w-full rounded-md border border-border bg-transparent px-3 py-2 text-sm" />
                <p class="text-xs text-muted-foreground">Só quem acompanha o aluno lê este texto.</p>
                <InputError :message="form.errors.purpose" />
            </div>

            <div class="grid gap-2">
                <Label for="shared-note">Informação partilhada com os professores das turmas do aluno</Label>
                <textarea id="shared-note" v-model="form.shared_note" rows="4" maxlength="2000" class="w-full rounded-md border border-border bg-transparent px-3 py-2 text-sm" />
                <p class="text-xs text-muted-foreground">Os professores das turmas do aluno leem isto na «Evolução do aluno». Escreva só o que ajuda o trabalho deles.</p>
                <InputError :message="form.errors.shared_note" />
            </div>

            <div class="flex flex-wrap gap-2">
                <Button type="submit" class="min-h-11" :disabled="form.processing">Guardar</Button>
                <Button as-child variant="ghost" class="min-h-11"><Link href="/acompanhamento/alunos">Cancelar</Link></Button>
            </div>
        </form>
    </div>
</template>
