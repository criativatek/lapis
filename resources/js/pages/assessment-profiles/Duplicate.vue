<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Info } from '@lucide/vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const props = defineProps<{
    profile: {
        ulid: string;
        name: string;
        academic_year: string;
        subject: string;
    };
    suggestedName: string;
}>();

const form = useForm({ name: props.suggestedName });

function submit(): void {
    form.post(`/assessment-profiles/${props.profile.ulid}/duplicate`);
}
</script>

<template>
    <Head title="Duplicar perfil de avaliação" />

    <div
        class="mx-auto w-full max-w-2xl space-y-6 p-4"
        data-test="duplicate-profile"
    >
        <div>
            <Heading
                title="Duplicar perfil de avaliação"
                description="Crie um perfil novo, no mesmo ano letivo, a partir deste."
            />
            <p class="mt-1 text-sm text-muted-foreground">
                {{ profile.name }} · {{ profile.subject }} ·
                {{ profile.academic_year }}
            </p>
            <Link
                :href="`/assessment-profiles/${profile.ulid}/versions`"
                class="text-sm text-primary hover:underline"
                >← Voltar às versões</Link
            >
        </div>

        <div
            class="flex items-start gap-3 rounded-lg border border-primary/25 bg-primary/5 p-4 text-sm"
        >
            <Info class="mt-0.5 size-4 shrink-0 text-primary" />
            <p>
                A cópia leva a versão disponível: domínios, ponderações, escala
                e regras. Nasce como versão 1, em preparação, sem turmas,
                alunos, classificações nem decisões. Pode ajustá-la antes de a
                tornar disponível.
            </p>
        </div>

        <form class="space-y-5" @submit.prevent="submit">
            <div class="grid gap-2">
                <Label for="duplicate-name">Nome do novo perfil</Label>
                <Input
                    id="duplicate-name"
                    v-model="form.name"
                    maxlength="160"
                    required
                />
                <InputError :message="form.errors.name" />
            </div>
            <Button
                type="submit"
                :disabled="form.processing || form.name.trim() === ''"
                >Criar cópia</Button
            >
        </form>
    </div>
</template>
