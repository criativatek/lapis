<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedForm } from '@/composables/useUnsavedForms';

export type Props = {
    student: { ulid: string; pseudonym: string; name: string };
    /** O painel «Alunos» a que se volta (já validado pelo servidor). */
    voltar: string;
};

const props = defineProps<Props>();

const form = useForm({
    name: props.student.name,
    voltar: props.voltar,
});

function submit(): void {
    form.put(`/students/${props.student.ulid}/identificacao`, { preserveScroll: true });
}

// ALTERAÇÕES POR GUARDAR: sair daqui com o formulário mexido pergunta primeiro.
useUnsavedForm(form, { label: 'Identificação do aluno', submit });
</script>

<template>
    <Head title="Editar identificação" />

    <div class="mx-auto w-full max-w-2xl space-y-6 p-4">
        <PageHeader
            title="Editar identificação"
            description="O nome do aluno muda em toda a aplicação — turmas, acompanhamento e relatórios. O pseudónimo e o histórico não mudam."
        />

        <form class="space-y-6" @submit.prevent="submit">
            <p class="text-sm text-muted-foreground">
                Pseudónimo: <span class="font-mono">{{ student.pseudonym }}</span> (não muda).
            </p>

            <div class="grid gap-2">
                <Label for="identification-name">Nome</Label>
                <Input id="identification-name" v-model="form.name" class="h-11" maxlength="255" required />
                <InputError :message="form.errors.name" />
            </div>

            <div class="flex flex-wrap gap-2">
                <Button type="submit" class="min-h-11" :disabled="form.processing || form.name.trim() === ''">Guardar</Button>
                <Button as-child variant="ghost" class="min-h-11"><Link :href="voltar">Cancelar</Link></Button>
            </div>
        </form>
    </div>
</template>
