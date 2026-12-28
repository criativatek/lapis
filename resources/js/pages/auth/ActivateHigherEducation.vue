<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';

// O texto vem do servidor (config/higher_education_conditions.php), onde vive também a versão
// que a auditoria guarda.
defineOptions({
    layout: {
        title: 'Ensino superior — fase experimental',
        description: 'Leia as condições antes de ativar.',
    },
});

const props = defineProps<{
    conditions: {
        version: string;
        items: { title: string; body: string }[];
        acceptance: string;
    };
}>();

const form = useForm({ version: props.conditions.version, accept: false });

// Uma versão nova com o ecrã aberto pede nova leitura.
watch(
    () => props.conditions.version,
    (version) => {
        form.version = version;
        form.accept = false;
    },
);

function submit(): void {
    form.post('/ensino-superior/ativar');
}
</script>

<template>
    <Head title="Ativar o ensino superior" />

    <form class="space-y-4" @submit.prevent="submit">
        <ul
            class="list-disc space-y-2 pl-5 text-sm"
            data-test="experimental-conditions"
        >
            <li v-for="item in conditions.items" :key="item.title">
                <strong>{{ item.title }}</strong
                >{{ item.body.startsWith(',') ? '' : ' ' }}{{ item.body }}
            </li>
        </ul>

        <p class="text-sm">
            <a href="/termos" target="_blank" class="underline">Termos</a> ·
            <a href="/privacidade" target="_blank" class="underline"
                >Política de Privacidade</a
            >
            ·
            <a href="/tratamento-de-dados" target="_blank" class="underline"
                >Acordo de Tratamento de Dados</a
            >
        </p>

        <label class="flex min-h-11 items-start gap-3 text-sm">
            <input
                v-model="form.accept"
                type="checkbox"
                class="mt-1 size-4 shrink-0 accent-primary"
                data-test="accept-conditions"
            />
            <span>{{ conditions.acceptance }}</span>
        </label>
        <InputError :message="form.errors.accept" />

        <Button
            type="submit"
            class="min-h-11 w-full"
            :disabled="!form.accept || form.processing"
            data-test="activate-higher"
            >Ativar o ensino superior</Button
        >
        <Button variant="ghost" class="min-h-11 w-full" as-child>
            <Link href="/dashboard" data-test="activate-later">Agora não</Link>
        </Button>
    </form>
</template>
