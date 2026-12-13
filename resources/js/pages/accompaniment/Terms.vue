<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import ResponsibilityChecklist from '@/components/accompaniment/ResponsibilityChecklist.vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedForm } from '@/composables/useUnsavedForms';

export type Props = {
    accompaniment: { ulid: string; responsibilities: string[]; starts_on: string; ends_on: string | null };
    responsibilities: { value: string; label: string }[];
    area: { organization: boolean };
};

const props = defineProps<Props>();

const form = useForm({
    responsibilities: [...props.accompaniment.responsibilities],
    starts_on: props.accompaniment.starts_on,
    ends_on: props.accompaniment.ends_on ?? '',
});

function submit(): void {
    form.put(`/acompanhamento/${props.accompaniment.ulid}/condicoes`, { preserveScroll: true });
}

// ALTERAÇÕES POR GUARDAR: sair desta página com o formulário mexido pergunta primeiro
// (a guarda única da aplicação, useUnsavedForms).
useUnsavedForm(form, { label: 'Condições do acompanhamento', submit });
</script>

<template>
    <Head title="Condições do acompanhamento" />

    <div class="mx-auto w-full max-w-2xl space-y-2 p-4">
        <PageHeader title="Condições do acompanhamento" description="Responsabilidades, início e fim previsto." />

        <AccompanimentTabs current="students" :area="area" />

        <form class="space-y-6" @submit.prevent="submit">
            <ResponsibilityChecklist v-model="form.responsibilities" :options="responsibilities" :error="form.errors.responsibilities" />

            <div class="grid gap-4 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="starts-on">Início</Label>
                    <Input id="starts-on" v-model="form.starts_on" type="date" class="h-11" />
                    <InputError :message="form.errors.starts_on" />
                </div>
                <div class="grid gap-2">
                    <Label for="ends-on">Fim previsto (opcional)</Label>
                    <Input id="ends-on" v-model="form.ends_on" type="date" class="h-11" />
                    <InputError :message="form.errors.ends_on" />
                </div>
            </div>

            <p class="text-xs text-muted-foreground">
                Retirar uma responsabilidade não termina o acompanhamento: o profissional deixa só de receber os pedidos de colaboração dirigidos a essa responsabilidade.
                Um fim anterior a hoje termina o acompanhamento. Encurtar a vigência retira o acesso no pedido seguinte; o histórico fica guardado.
            </p>

            <div class="flex flex-wrap gap-2">
                <Button type="submit" class="min-h-11" :disabled="form.processing || form.responsibilities.length === 0">Guardar</Button>
                <Button as-child variant="ghost" class="min-h-11"><Link href="/acompanhamento">Voltar</Link></Button>
            </div>
        </form>
    </div>
</template>
