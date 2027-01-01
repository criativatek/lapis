<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import ConditionsAcceptance from '@/components/legal/ConditionsAcceptance.vue';
import type { ConditionsAcceptanceProps } from '@/components/legal/ConditionsAcceptance.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { login } from '@/routes';
import {
    privacy,
    processing as processingAgreement,
    terms,
} from '@/routes/legal';
import { store } from '@/routes/register';

defineProps<{
    passwordRules: string;
    status?: string;
    prefillEmail?: string | null;
    /** A caixa única de aceitação: só com a Declaração de Responsabilidade do Utilizador em vigor. */
    acceptance?: ConditionsAcceptanceProps;
}>();

defineOptions({
    layout: {
        title: 'Criar conta',
        description: 'Escreva os seus dados para criar a conta',
    },
});

// Consultar os documentos não custa o que já se escreveu: as ligações da caixa abrem num separador novo.
</script>

<template>
    <Head title="Criar conta" />

    <div
        v-if="status"
        class="mb-4 text-center text-sm font-medium text-green-600"
    >
        {{ status }}
    </div>

    <Form
        v-bind="store.form()"
        :reset-on-success="['password', 'password_confirmation']"
        v-slot="{ errors, processing }"
        class="flex flex-col gap-6"
    >
        <div class="grid gap-6">
            <div class="grid gap-2">
                <Label for="name">Nome</Label>
                <Input
                    id="name"
                    type="text"
                    required
                    autofocus
                    :tabindex="1"
                    autocomplete="name"
                    name="name"
                    placeholder="Nome completo"
                />
                <InputError :message="errors.name" />
            </div>

            <div class="grid gap-2">
                <Label for="email">Endereço de e-mail</Label>
                <Input
                    id="email"
                    type="email"
                    required
                    :tabindex="2"
                    autocomplete="email"
                    name="email"
                    placeholder="Ex.: email@example.com"
                    :default-value="prefillEmail ?? undefined"
                />
                <InputError :message="errors.email" />
            </div>

            <div class="grid gap-2">
                <Label for="password">Palavra-passe</Label>
                <PasswordInput
                    id="password"
                    required
                    :tabindex="3"
                    autocomplete="new-password"
                    name="password"
                    placeholder="Palavra-passe"
                    :passwordrules="passwordRules"
                />
                <InputError :message="errors.password" />
            </div>

            <div class="grid gap-2">
                <Label for="password_confirmation">Confirmar palavra-passe</Label>
                <PasswordInput
                    id="password_confirmation"
                    required
                    :tabindex="4"
                    autocomplete="new-password"
                    name="password_confirmation"
                    placeholder="Repita a palavra-passe"
                    :passwordrules="passwordRules"
                />
                <InputError :message="errors.password_confirmation" />
            </div>

            <!-- A caixa única, imediatamente antes de «Criar conta». -->
            <ConditionsAcceptance
                v-if="acceptance"
                :acceptance="acceptance"
                :errors="errors"
                :tabindex="5"
            />

            <Button
                type="submit"
                class="mt-2 w-full"
                :tabindex="acceptance ? 6 : 5"
                :disabled="processing"
                data-test="register-user-button"
            >
                <Spinner v-if="processing" />
                Criar conta
            </Button>
        </div>

        <p
            v-if="!acceptance"
            class="-mt-2 text-center text-xs leading-relaxed text-muted-foreground"
        >
            Ao criar conta aceita os
            <TextLink :href="terms()" class="underline underline-offset-4"
                >Termos de Utilização</TextLink
            >, incluindo o
            <TextLink :href="processingAgreement()" class="underline underline-offset-4"
                >Acordo de Tratamento de Dados</TextLink
            >, e confirma ter lido a
            <TextLink :href="privacy()" class="underline underline-offset-4"
                >Política de Privacidade</TextLink
            >.
        </p>

        <!-- O caminho de quem já tem conta: separado do texto legal e com área
             de toque de 44px, sem competir com «Criar conta». -->
        <div
            class="flex items-center justify-center gap-1 border-t border-border pt-4 text-sm text-muted-foreground"
        >
            Já tem conta?
            <TextLink
                :href="login()"
                class="inline-flex min-h-11 items-center px-1 font-medium text-foreground underline underline-offset-4"
                :tabindex="acceptance ? 7 : 6"
                data-test="register-login-link"
                >Entrar</TextLink
            >
        </div>
    </Form>
</template>
