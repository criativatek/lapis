<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { useSupportSession } from '@/composables/useSupportSession';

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
    readOnly?: boolean;
    conditions: {
        mode: 'synthetic' | 'real_data';
        version: string;
        items: { title: string; body: string }[];
        acceptance: string;
    };
    twoFactorRequired: boolean;
    acceptedOn: string | null;
    specificConditionsPublished?: boolean;
}>();

const { supportSession, readOnlySentence } = useSupportSession();
const form = useForm({
    version: props.conditions.version,
    accept: false,
});

// As condições podem mudar com o ecrã aberto: o que se aceita é o que está à vista, por ler de novo.
watch(
    () => props.conditions.version,
    (version) => {
        form.version = version;
        form.accept = false;
    },
);

function submit(): void {
    form.post('/superior/condicoes');
}
</script>

<template>
    <Head title="Condições do ensino superior" />

    <form class="space-y-4" @submit.prevent="submit">
        <p
            v-if="twoFactorRequired"
            role="note"
            class="rounded-lg border border-amber-500/50 bg-amber-500/10 px-3 py-2 text-sm"
            data-test="two-factor-required"
        >
            Para registar ou alterar dados é preciso ter a autenticação em dois
            passos ativa.
            <!-- Em acesso técnico a Segurança é recusada: não se aponta para lá. -->
            <template v-if="supportSession">{{ readOnlySentence }}</template>
            <template v-else>
                Ative-a em
                <Link href="/settings/security" class="font-medium underline"
                    >Configurações › Segurança</Link
                >
                e volte a esta área. Até lá, pode consultar e exportar.
            </template>
        </p>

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
            <template v-if="specificConditionsPublished">
                ·
                <a
                    href="/condicoes-ensino-superior"
                    target="_blank"
                    class="underline"
                    data-test="specific-conditions"
                    >Condições específicas do Ensino Superior</a
                >
            </template>
        </p>

        <p
            v-if="acceptedOn"
            class="text-sm text-muted-foreground"
            data-test="accepted-on"
        >
            Aceitou estas condições em {{ acceptedOn }}.
        </p>
        <template v-else-if="!twoFactorRequired && !readOnly">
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
                data-test="accept-higher-conditions"
                >Aceitar e continuar</Button
            >
        </template>
        <Button variant="ghost" class="min-h-11 w-full" as-child>
            <Link href="/superior" data-test="accept-later">{{
                acceptedOn || readOnly
                    ? 'Voltar ao ensino superior'
                    : 'Só consultar, por agora'
            }}</Link>
        </Button>
    </form>
</template>
