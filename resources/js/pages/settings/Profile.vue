<script setup lang="ts">
import { Form, Head, usePage } from '@inertiajs/vue3';
import { Link } from '@inertiajs/vue3';
import { usePasskeyVerify } from '@laravel/passkeys/vue';
import { computed, ref } from 'vue';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import {
    index as passkeyConfirmOptions,
    store as passkeyConfirmStore,
} from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyConfirmationController';
import AccountClosure from '@/components/AccountClosure.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import OrganizationMembership from '@/components/OrganizationMembership.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import UsageMetricsPreference from '@/components/UsageMetricsPreference.vue';
import { useSupportSession } from '@/composables/useSupportSession';
import { edit } from '@/routes/profile';
import { send } from '@/routes/verification';
import type { ClosureStatus } from '@/types/closure';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Definições de perfil',
                href: edit(),
            },
        ],
    },
});

const page = usePage();
const user = computed(() => page.props.auth.user);

// Em acesso técnico só se consulta: o nome, o email e o encerramento da conta não se alteram
// (o servidor recusa-o na mesma).
const { supportSession, readOnlySentence } = useSupportSession();
const closure = computed(() => page.props.closure as ClosureStatus | null);
const legalAcceptances = computed(
    () =>
        (page.props.legalAcceptances as
            | {
                  current: boolean;
                  last_accepted_at: string | null;
                  href: string;
              }
            | undefined) ?? null,
);

// Mudar o email pede a palavra-passe atual (salvo uma confirmação recente, também com a chave de
// acesso, aqui mesmo e sem perder o que foi escrito): o campo só aparece quando o endereço é outro.
const email = ref(String(user.value.email ?? ''));
const identityConfirmed = ref(false);
const emailChanged = computed(() => email.value !== user.value.email);
// Voltar ao email original deixa de pedir o campo; depois de confirmar a identidade, também não.
const asksForPassword = computed(
    () =>
        emailChanged.value &&
        !identityConfirmed.value &&
        (page.props.emailChangeNeedsPassword !== false ||
            Boolean(page.props.errors?.current_password)),
);

const {
    verify: confirmWithPasskey,
    isLoading: confirmingWithPasskey,
    error: passkeyError,
    isSupported: passkeySupported,
} = usePasskeyVerify({
    routes: {
        options: passkeyConfirmOptions().url,
        submit: passkeyConfirmStore().url,
    },
    onSuccess: () => {
        identityConfirmed.value = true;
    },
});

function formatDate(iso: string): string {
    return new Date(iso).toLocaleDateString('pt-PT');
}

// Exporting is every plan's (Matriz §7/§20: portability, not a paid feature).
// Restoring a backup is every plan's too, but the route still checks the key
// (a lapsed or suspended subscription, an explicit lock): this only stops
// offering a card that could only answer 403.
const canRestoreBackup = computed(() =>
    page.props.modules.includes('data_backup_restore'),
);
</script>

<template>
    <Head title="Definições de perfil" />

    <h1 class="sr-only">Definições de perfil</h1>

    <div class="flex flex-col space-y-6">
        <Heading
            variant="small"
            title="Perfil"
            :description="
                supportSession
                    ? 'Nome e endereço de email'
                    : 'Alterar o seu nome e endereço de email'
            "
        />

        <div
            v-if="supportSession"
            class="space-y-3 text-sm"
            data-test="profile-support-session"
        >
            <p
                class="rounded-md border border-dashed p-3 text-muted-foreground"
            >
                {{ readOnlySentence }} O nome, o email e a segurança da conta
                não se alteram.
            </p>
            <dl class="grid gap-2">
                <div>
                    <dt class="font-medium">Nome</dt>
                    <dd class="text-muted-foreground">{{ user.name }}</dd>
                </div>
                <div>
                    <dt class="font-medium">Endereço de email</dt>
                    <dd class="text-muted-foreground">{{ user.email }}</dd>
                </div>
                <div>
                    <dt class="font-medium">Verificação do email</dt>
                    <dd
                        class="text-muted-foreground"
                        data-test="profile-support-verification"
                    >
                        {{
                            user.email_verified_at
                                ? 'Endereço verificado'
                                : 'Endereço por verificar'
                        }}
                    </dd>
                </div>
                <div v-if="closure">
                    <dt class="font-medium">Encerramento da conta</dt>
                    <dd
                        class="text-muted-foreground"
                        data-test="profile-support-closure"
                    >
                        Pedido em {{ formatDate(closure.requested_at) }}; prazo
                        até {{ formatDate(closure.scheduled_deletion_at) }}.
                    </dd>
                </div>
            </dl>
        </div>

        <Form
            v-else
            v-bind="ProfileController.update.form()"
            class="space-y-6"
            @success="identityConfirmed = false"
            @error="identityConfirmed = false"
            v-slot="{ errors, processing }"
        >
            <div class="grid gap-2">
                <Label for="name">Nome</Label>
                <Input
                    id="name"
                    class="mt-1 block w-full"
                    name="name"
                    :default-value="user.name"
                    required
                    autocomplete="name"
                    placeholder="Nome completo"
                />
                <InputError class="mt-2" :message="errors.name" />
            </div>

            <div class="grid gap-2">
                <Label for="email">Endereço de email</Label>
                <Input
                    id="email"
                    type="email"
                    class="mt-1 block w-full"
                    name="email"
                    v-model="email"
                    required
                    autocomplete="username"
                    placeholder="Endereço de email"
                />
                <InputError class="mt-2" :message="errors.email" />
                <p
                    v-if="emailChanged"
                    class="text-sm text-muted-foreground"
                    data-test="email-change-verification-hint"
                >
                    Vamos enviar uma ligação para o novo endereço. Até a
                    confirmar, só o perfil fica disponível no Lapispro.
                </p>
            </div>

            <div
                v-if="asksForPassword"
                class="grid gap-2"
                data-test="email-change-password"
            >
                <Label for="current_password">Palavra-passe atual</Label>
                <PasswordInput
                    id="current_password"
                    name="current_password"
                    class="mt-1 block w-full"
                    required
                    autocomplete="current-password"
                />
                <p class="text-sm text-muted-foreground">
                    Para mudar o email, confirme a sua identidade.
                    <template v-if="user.email_verified_at"
                        >Enviamos um aviso para o endereço atual.</template
                    >
                </p>
                <div
                    v-if="page.props.hasPasskeys && passkeySupported"
                    class="grid gap-1"
                >
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="confirmingWithPasskey"
                        data-test="email-change-passkey"
                        @click="confirmWithPasskey"
                        >Confirmar com a chave de acesso</Button
                    >
                    <InputError :message="passkeyError ?? undefined" />
                </div>
                <InputError
                    class="mt-2"
                    :message="
                        emailChanged && !identityConfirmed
                            ? errors.current_password
                            : undefined
                    "
                />
            </div>

            <p
                v-if="identityConfirmed && emailChanged"
                class="text-sm font-medium text-green-600"
                data-test="email-change-confirmed"
            >
                Identidade confirmada. Pode guardar o novo email.
            </p>

            <div v-if="page.props.mustVerifyEmail && !user.email_verified_at">
                <p class="-mt-4 text-sm text-muted-foreground">
                    O seu endereço de email não está verificado.
                    <Link
                        :href="send()"
                        as="button"
                        class="text-foreground underline decoration-neutral-300 underline-offset-4 transition-colors duration-300 ease-out hover:decoration-current! dark:decoration-neutral-500"
                    >
                        Clique aqui para reenviar o email de verificação.
                    </Link>
                </p>

                <div
                    v-if="page.props.status === 'verification-link-sent'"
                    class="mt-2 text-sm font-medium text-green-600"
                >
                    Foi enviada uma nova ligação de verificação para o seu
                    endereço de email.
                </div>
            </div>

            <div class="flex items-center gap-4">
                <Button :disabled="processing" data-test="update-profile-button"
                    >Guardar</Button
                >
            </div>
        </Form>

        <div class="grid gap-3 sm:grid-cols-2">
            <div class="rounded-lg border border-border p-4 text-sm">
                <span
                    v-if="supportSession"
                    class="font-medium text-muted-foreground"
                    aria-disabled="true"
                    data-test="data-export-disabled"
                    >Exportar os meus dados</span
                >
                <Link
                    v-else
                    href="/data-exports"
                    class="font-medium text-primary hover:underline"
                    >Exportar os meus dados</Link
                >
                <p class="mt-1 text-muted-foreground">
                    {{
                        supportSession
                            ? readOnlySentence
                            : 'Uma cópia dos dados a que a sua conta tem acesso.'
                    }}
                </p>
            </div>
            <!-- «Condições aceites»: só com a Declaração de Responsabilidade do Utilizador em vigor ou com aceitações. -->
            <div
                v-if="legalAcceptances"
                class="rounded-lg border border-border p-4 text-sm"
                data-test="legal-acceptances-card"
            >
                <span
                    v-if="supportSession"
                    class="font-medium text-muted-foreground"
                    aria-disabled="true"
                    >Condições aceites</span
                >
                <Link
                    v-else
                    :href="legalAcceptances.href"
                    class="font-medium text-primary hover:underline"
                    >Condições aceites</Link
                >
                <p class="mt-1 text-muted-foreground">
                    <template v-if="supportSession">{{
                        readOnlySentence
                    }}</template>
                    <template v-else-if="!legalAcceptances.current"
                        >Tem as condições de utilização atualizadas por
                        aceitar.</template
                    >
                    <template v-else-if="legalAcceptances.last_accepted_at"
                        >Aceites em {{ legalAcceptances.last_accepted_at }}. As
                        versões e o texto exato de cada documento.</template
                    >
                    <template v-else
                        >As versões e o texto exato de cada documento.</template
                    >
                </p>
            </div>
            <div
                v-if="canRestoreBackup"
                class="rounded-lg border border-border p-4 text-sm"
            >
                <span
                    v-if="supportSession"
                    class="font-medium text-muted-foreground"
                    aria-disabled="true"
                    data-test="data-import-disabled"
                    >Importar dados</span
                >
                <Link
                    v-else
                    href="/data-imports/create"
                    class="font-medium text-primary hover:underline"
                    >Importar dados</Link
                >
                <p class="mt-1 text-muted-foreground">
                    {{
                        supportSession
                            ? readOnlySentence
                            : 'Restaure dados a partir de uma exportação criada pelo Lapispro.'
                    }}
                </p>
            </div>
        </div>
    </div>

    <OrganizationMembership />

    <UsageMetricsPreference />

    <AccountClosure v-if="!supportSession" />
</template>
