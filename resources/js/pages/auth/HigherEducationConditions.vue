<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';

// O texto e a versão vêm do servidor (config/higher_education_conditions.php): aceita-se a versão
// que se leu, e o servidor recusa outra.
defineOptions({
    layout: {
        title: 'Ensino superior — condições',
        description:
            'Para registar ou alterar dados, leia e aceite. Consultar e exportar não depende disto.',
    },
});

const props = defineProps<{
    conditions: {
        mode: 'synthetic' | 'real_data';
        version: string;
        items: { title: string; body: string }[];
        acceptance: string;
        declaration: string | null;
    };
}>();

const form = useForm({
    version: props.conditions.version,
    accept: false,
    declare: false,
});

const incomplete = computed(
    () =>
        !form.accept ||
        (props.conditions.declaration !== null && !form.declare),
);

function submit(): void {
    form.post('/superior/condicoes');
}
</script>

<template>
    <Head title="Condições do ensino superior" />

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

        <template v-if="conditions.declaration">
            <label class="flex min-h-11 items-start gap-3 text-sm">
                <input
                    v-model="form.declare"
                    type="checkbox"
                    class="mt-1 size-4 shrink-0 accent-primary"
                    data-test="declare-legitimacy"
                />
                <span>{{ conditions.declaration }}</span>
            </label>
            <InputError :message="form.errors.declare" />
        </template>

        <Button
            type="submit"
            class="min-h-11 w-full"
            :disabled="incomplete || form.processing"
            data-test="accept-higher-conditions"
            >Aceitar e continuar</Button
        >
        <Button variant="ghost" class="min-h-11 w-full" as-child>
            <Link href="/superior" data-test="accept-later"
                >Só consultar, por agora</Link
            >
        </Button>
    </form>
</template>
