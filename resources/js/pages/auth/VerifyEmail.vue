<script setup lang="ts">
import { Form, Head, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useSupportSession } from '@/composables/useSupportSession';
import { forgetTeacherWorkOnExit } from '@/lib/forgetTeacherWorkOnExit';
import { logout } from '@/routes';
import { edit as editProfile } from '@/routes/profile';
import { send } from '@/routes/verification';

defineOptions({
    layout: {
        title: 'Verificação de e-mail',
        description:
            'Confirme o seu endereço de e-mail clicando na ligação que lhe enviámos.',
    },
});

defineProps<{
    status?: string;
    sendFailed?: boolean;
}>();

// O endereço para onde a ligação foi: quem se enganou a escrevê-lo percebe que o deve corrigir.
const page = usePage();
const email = computed(() => String(page.props.auth?.user?.email ?? ''));

// Em acesso técnico não se reenvia nada (o servidor recusa).
const { supportSession, readOnlySentence } = useSupportSession();
</script>

<template>
    <Head title="Verificação de e-mail" />

    <div
        v-if="sendFailed"
        class="mb-4 text-center text-sm font-medium text-amber-600"
    >
        Não foi possível enviar o email de verificação neste momento. Pode
        tentar reenviá-lo dentro de instantes.
    </div>
    <div
        v-else-if="status === 'verification-link-sent'"
        class="mb-4 text-center text-sm font-medium text-green-600"
    >
        Foi enviada uma nova ligação de verificação para o endereço de e-mail da
        sua conta.
    </div>
    <p
        v-if="!sendFailed && email"
        class="mb-4 text-center text-sm text-muted-foreground"
        data-test="verify-email-address"
    >
        Enviámos a ligação para
        <strong class="text-foreground">{{ email }}</strong
        >.
    </p>

    <Form
        v-bind="send.form()"
        class="space-y-6 text-center"
        v-slot="{ processing }"
    >
        <p
            v-if="supportSession"
            class="text-sm text-muted-foreground"
            data-test="verify-email-support-session"
        >
            {{ readOnlySentence }}
        </p>
        <Button v-else :disabled="processing" variant="secondary">
            <Spinner v-if="processing" />
            Enviar novamente
        </Button>

        <TextLink
            :href="editProfile()"
            class="mx-auto flex min-h-11 w-fit items-center px-1 text-sm"
            data-test="verify-email-fix-address"
        >
            Corrigir o endereço
        </TextLink>

        <TextLink
            :href="logout()"
            as="button"
            class="mx-auto flex min-h-11 items-center px-1 text-sm"
            data-test="verify-email-logout"
            @click="forgetTeacherWorkOnExit()"
        >
            Terminar sessão
        </TextLink>
    </Form>
</template>
