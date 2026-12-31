<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import ConditionsAcceptance from '@/components/legal/ConditionsAcceptance.vue';
import type { ConditionsAcceptanceProps } from '@/components/legal/ConditionsAcceptance.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { forgetTeacherWorkOnExit } from '@/lib/forgetTeacherWorkOnExit';

/**
 * «Atualizámos as condições de utilização do LÁPISPRO»: para quem já tinha conta, uma vez, na primeira
 * utilização depois da entrada em vigor. A mesma caixa única do registo e «Aceitar e continuar».
 *
 * Quem não quer aceitar agora não fica preso: continua a consultar e exportar os seus dados, ou pede o
 * encerramento da conta; só criar e alterar informação fica suspenso até aceitar. Numa sessão de suporte
 * não há caixa: quem aceita é o titular.
 */
defineOptions({
    layout: {
        title: 'Atualizámos as condições de utilização do LÁPISPRO',
        description:
            'Clarificámos as responsabilidades associadas à utilização da plataforma e à proteção dos dados pessoais. Pode consultar os documentos atualizados através das ligações abaixo.',
    },
});

defineProps<{
    acceptance: ConditionsAcceptanceProps;
    supportSession: boolean;
    closureRequested: boolean;
}>();
</script>

<template>
    <Head title="Condições de utilização atualizadas" />

    <div
        v-if="supportSession"
        class="space-y-4"
        data-test="conditions-support-session"
    >
        <p
            role="note"
            class="rounded-lg border border-amber-500/50 bg-amber-500/10 px-3 py-2 text-sm"
        >
            Em acesso técnico, as condições só podem ser aceites pelo titular da
            conta. Até lá, a conta pode ser consultada, mas não aceita
            alterações.
        </p>
        <Button variant="outline" class="min-h-11 w-full" as-child>
            <Link href="/dashboard">Continuar a consultar</Link>
        </Button>
    </div>

    <template v-else>
        <Form
            action="/condicoes-de-utilizacao/atualizacao"
            method="post"
            v-slot="{ errors, processing }"
            class="flex flex-col gap-6"
        >
            <ConditionsAcceptance
                :acceptance="acceptance"
                :errors="errors"
                :preserves-form="false"
            />

            <Button
                type="submit"
                class="min-h-11 w-full"
                :disabled="processing"
                data-test="accept-and-continue"
            >
                <Spinner v-if="processing" />
                Aceitar e continuar
            </Button>
        </Form>

        <section
            class="space-y-3 border-t border-border pt-4 text-sm text-muted-foreground"
            aria-labelledby="not-now-heading"
            data-test="conditions-not-now"
        >
            <h2 id="not-now-heading" class="font-medium text-foreground">
                Se preferir não aceitar agora
            </h2>
            <p>
                Pode continuar a consultar e exportar os seus dados<template
                    v-if="!closureRequested"
                    >, ou pedir o encerramento da conta</template
                >. Nada é apagado por isso. Para criar ou alterar informação, é
                preciso aceitar.
            </p>
            <Form
                action="/condicoes-de-utilizacao/atualizacao/consultar"
                method="post"
                v-slot="{ processing }"
            >
                <Button
                    type="submit"
                    variant="outline"
                    class="min-h-11 w-full"
                    :disabled="processing"
                    data-test="continue-read-only"
                    >Continuar só para consultar</Button
                >
            </Form>
            <p class="flex flex-wrap gap-x-4 gap-y-1">
                <Link
                    href="/data-exports"
                    class="inline-flex min-h-11 items-center font-medium text-foreground underline underline-offset-4"
                    >Exportar os meus dados</Link
                >
                <Link
                    href="/settings/profile"
                    class="inline-flex min-h-11 items-center font-medium text-foreground underline underline-offset-4"
                    >Perfil e encerramento da conta</Link
                >
                <Link
                    href="/logout"
                    method="post"
                    as="button"
                    class="inline-flex min-h-11 items-center font-medium text-foreground underline underline-offset-4"
                    data-test="conditions-logout"
                    @click="forgetTeacherWorkOnExit()"
                    >Terminar sessão</Link
                >
            </p>
        </section>
    </template>
</template>
