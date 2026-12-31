<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { CircleCheck, FileText, ShieldAlert } from '@lucide/vue';
import { nextTick, onMounted, ref, useId } from 'vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { login, register } from '@/routes';
import { privacy } from '@/routes/legal';

/**
 * O convite de partilha de um material a quem ainda não tem conta (MaterialShareInvitationController),
 * aberto a partir do email. Três estados:
 *  - `open`: quem convida e a validade; criar conta (no plano Base) ou entrar, e recusar — com o pedido
 *    para não voltar a receber convites. Nunca o título, a mensagem ou o conteúdo: lêem-se depois de
 *    entrar, na conta com o endereço do convite.
 *  - `declined`: a recusa ficou registada.
 *  - `invalid`: o convite já não serve (recusado, retirado, expirado ou desconhecido — a mesma frase).
 * A ligação «Recusar» do email abre esta página em `#recusar`: a secção recebe o foco.
 */
const props = defineProps<{
    state: 'open' | 'declined' | 'invalid';
    senderName?: string;
    expiresOn?: string;
    canJoin?: boolean;
    signedIn?: boolean;
    declineUrl?: string;
    optedOut?: boolean;
}>();

defineOptions({
    layout: {
        title: 'Convite de partilha',
        description: '',
    },
});

const form = useForm({ opt_out: false });
const optOutId = useId();
const declineHeading = ref<HTMLElement | null>(null);

function decline(): void {
    if (!props.declineUrl) {
        return;
    }

    form.post(props.declineUrl, { preserveScroll: false });
}

onMounted(() => {
    if (typeof window !== 'undefined' && window.location.hash === '#recusar') {
        void nextTick(() => {
            declineHeading.value?.scrollIntoView?.({ block: 'start' });
            declineHeading.value?.focus({ preventScroll: true });
        });
    }
});
</script>

<template>
    <Head title="Convite de partilha" />

    <div
        v-if="state === 'invalid'"
        class="flex flex-col items-center gap-4 text-center"
        data-testid="invitation-invalid"
    >
        <ShieldAlert class="size-8 text-muted-foreground" aria-hidden="true" />
        <p class="text-sm text-muted-foreground">
            Este convite já não está disponível: pode ter sido recusado,
            retirado por quem o enviou ou ter expirado.
        </p>
        <TextLink :href="login()" class="text-sm underline underline-offset-4"
            >Ir para a página de entrada</TextLink
        >
    </div>

    <div
        v-else-if="state === 'declined'"
        class="flex flex-col items-center gap-4 text-center"
        data-testid="invitation-declined"
    >
        <CircleCheck class="size-8 text-muted-foreground" aria-hidden="true" />
        <p class="text-sm text-foreground" role="status">
            Recusou o convite. Quem o enviou não é informado.
        </p>
        <p
            v-if="optedOut"
            class="text-sm text-muted-foreground"
            data-testid="invitation-opted-out"
        >
            Não voltamos a enviar convites de partilha de materiais para este
            endereço.
        </p>
        <TextLink :href="privacy()" class="text-sm underline underline-offset-4"
            >Política de Privacidade</TextLink
        >
    </div>

    <div v-else class="flex flex-col gap-6" data-testid="invitation-open">
        <div class="flex flex-col items-center gap-3 text-center">
            <FileText class="size-8 text-muted-foreground" aria-hidden="true" />
            <p class="text-sm text-foreground" data-testid="invitation-sender">
                <strong class="font-semibold">{{ senderName }}</strong>
                partilhou consigo um material pedagógico no Lapispro. O convite
                é válido até {{ expiresOn }}.
            </p>
        </div>

        <template v-if="canJoin && !signedIn">
            <p
                class="text-sm text-muted-foreground"
                data-testid="invitation-join"
            >
                Para o ver, crie uma conta com o endereço de e-mail para onde
                recebeu este convite e confirme-o. A conta é criada no plano
                Base, gratuito, sem período experimental. Não criamos conta a
                ninguém.
            </p>
            <div class="flex flex-col gap-3">
                <Button as-child class="min-h-11 w-full">
                    <Link :href="register()" data-testid="invitation-register"
                        >Criar conta</Link
                    >
                </Button>
                <p class="text-center text-sm text-muted-foreground">
                    Já tem conta com este endereço?
                    <TextLink :href="login()" data-testid="invitation-login"
                        >Entrar</TextLink
                    >
                </p>
            </div>
        </template>
        <p
            v-else-if="canJoin && signedIn"
            class="text-sm text-muted-foreground"
            data-testid="invitation-other-account"
        >
            Tem sessão iniciada numa conta que não é a do endereço para onde
            este convite foi enviado, ou que ainda não o confirmou. O material
            só aparece na conta com esse endereço, depois de confirmado.
        </p>

        <section
            id="recusar"
            class="flex flex-col gap-3 border-t border-border pt-6"
            aria-labelledby="invitation-decline-heading"
        >
            <h2
                id="invitation-decline-heading"
                ref="declineHeading"
                tabindex="-1"
                class="text-base font-semibold focus:outline-none"
            >
                Recusar o convite
            </h2>
            <p class="text-sm text-muted-foreground">
                Se não conhece esta pessoa ou não quer o material, recuse. Quem
                o enviou não é informado.
            </p>
            <form class="flex flex-col gap-4" @submit.prevent="decline">
                <label
                    :for="optOutId"
                    class="flex min-h-11 cursor-pointer items-start gap-3 text-sm"
                >
                    <input
                        :id="optOutId"
                        v-model="form.opt_out"
                        type="checkbox"
                        class="mt-0.5 size-5 shrink-0 accent-blue-600"
                        data-testid="invitation-opt-out"
                    />
                    <span
                        >Não quero receber mais convites de partilha de
                        materiais do Lapispro neste endereço.</span
                    >
                </label>
                <Button
                    type="submit"
                    variant="outline"
                    class="min-h-11 w-full"
                    :disabled="form.processing"
                    data-testid="invitation-decline"
                >
                    <Spinner v-if="form.processing" />
                    Recusar o convite
                </Button>
            </form>
        </section>

        <p class="text-xs text-muted-foreground">
            O seu endereço foi indicado por quem partilha e é usado só para lhe
            entregar esta partilha.
            <TextLink :href="privacy()" class="underline underline-offset-4"
                >Política de Privacidade</TextLink
            >
        </p>
    </div>
</template>
