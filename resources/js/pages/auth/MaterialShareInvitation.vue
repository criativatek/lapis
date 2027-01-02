<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { CircleCheck, FileText, ShieldAlert } from '@lucide/vue';
import { nextTick, onMounted, ref, useId } from 'vue';
import ConsequenceConfirmDialog from '@/components/collaboration/ConsequenceConfirmDialog.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { forgetTeacherWorkOnExit } from '@/lib/forgetTeacherWorkOnExit';
import { login, logout, register } from '@/routes';
import { privacy } from '@/routes/legal';
import { send } from '@/routes/verification';

/**
 * O convite de partilha de um material a quem ainda não tem conta (MaterialShareInvitationController),
 * aberto a partir do email. O endereço desta página não tem o token: a sessão guarda só o hash.
 *  - `open`: quem convida e a validade; criar conta (no plano Base) ou entrar — ou, com sessão noutra
 *    conta ou por confirmar, porque não aparece e o que fazer —, e recusar, com o pedido para não voltar a
 *    receber convites. Nunca o título, a mensagem ou o conteúdo.
 *  - `declined`: recusado; até ao fim da validade ainda se pode pedir para não receber mais convites.
 *  - `reopen`: esta sessão já não tem o convite (expirou): abre-se de novo pela ligação do email.
 *  - `invalid`: o convite já não serve (recusado, retirado, expirado, aceite ou desconhecido — a mesma frase).
 * A ligação «recuse o convite» do email abre em `#recusar` e «não quero receber mais convites» em
 * `#nao-receber`, que já deixa a caixa marcada. A secção recebe o foco.
 */
const props = defineProps<{
    state: 'open' | 'declined' | 'invalid' | 'reopen';
    // A partilha que esta página mostra: a recusa leva-a, e o servidor só responde a essa.
    share?: string;
    senderName?: string;
    expiresOn?: string;
    canJoin?: boolean;
    viewer?: 'guest' | 'other' | 'unverified' | 'blocked' | 'not-accepting';
    optedOut?: boolean;
    canOptOut?: boolean;
    verificationSent?: boolean;
    // `reopen` depois de carregar em «Recusar»: diz que nada foi recusado.
    nothingDeclined?: boolean;
    // `invalid` e `reopen`: para onde escrever quando a página já não permite opor-se.
    privacyEmail?: string | null;
    // `invalid` depois de pedir para não receber mais: o pedido não ficou registado.
    notRecorded?: boolean;
}>();

defineOptions({
    layout: {
        title: 'Convite de partilha',
        description: '',
    },
});

const DECLINE_URL = '/partilhas/convite/recusar';

const form = useForm({ opt_out: false, share: props.share ?? '' });
const optOutId = useId();
const declineHeading = ref<HTMLElement | null>(null);

// Recusar não se anula: a confirmação diz a consequência antes, como dentro da aplicação.
const confirming = ref(false);

const declineConsequences = (): string[] => [
    'Deixa de poder ver este material, mesmo que crie conta depois.',
    'Quem o enviou não é informado.',
    ...(form.opt_out
        ? [
              'Não voltamos a enviar convites de partilha de materiais para este endereço.',
          ]
        : []),
];

function decline(): void {
    confirming.value = false;
    form.post(DECLINE_URL, { preserveScroll: false });
}

function optOutOnly(): void {
    form.opt_out = true;
    form.post(DECLINE_URL, { preserveScroll: false });
}

function handleLogout(): void {
    router.flushAll();
    forgetTeacherWorkOnExit();
}

onMounted(() => {
    if (typeof window === 'undefined') {
        return;
    }

    const hash = window.location.hash;

    if (hash === '#nao-receber' && props.state === 'open') {
        form.opt_out = true;
    }

    if (hash === '#recusar' || hash === '#nao-receber') {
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
            retirado por quem o enviou ou ter expirado — ou já foi aceite: nesse
            caso, entre para o ver em «Partilhados comigo».
        </p>
        <p
            v-if="notRecorded"
            class="text-sm font-medium text-foreground"
            role="status"
            data-testid="invitation-not-recorded"
        >
            O seu pedido para não receber mais convites não ficou registado.
        </p>
        <Button
            v-if="canOptOut"
            type="button"
            variant="outline"
            class="min-h-11 w-full"
            :disabled="form.processing"
            data-testid="invitation-opt-out-only"
            @click="optOutOnly"
        >
            <Spinner v-if="form.processing" />
            Não quero receber mais convites
        </Button>
        <p
            v-else-if="privacyEmail"
            class="text-sm text-muted-foreground"
            data-testid="invitation-contact"
        >
            Para não receber mais convites de partilha neste endereço, escreva
            para {{ privacyEmail }}.
        </p>
        <TextLink :href="login()" class="text-sm underline underline-offset-4"
            >Entrar</TextLink
        >
        <TextLink :href="privacy()" class="text-sm underline underline-offset-4"
            >Política de Privacidade</TextLink
        >
    </div>

    <div
        v-else-if="state === 'reopen'"
        class="flex flex-col items-center gap-4 text-center"
        data-testid="invitation-reopen"
    >
        <ShieldAlert class="size-8 text-muted-foreground" aria-hidden="true" />
        <p class="text-sm text-muted-foreground">
            Esta página já não tem o convite aberto. Abra de novo a ligação do
            convite que recebeu por e-mail.
        </p>
        <p
            v-if="nothingDeclined"
            class="text-sm font-medium text-foreground"
            role="status"
            data-testid="invitation-nothing-declined"
        >
            Nada foi recusado.
        </p>
        <p
            v-if="privacyEmail"
            class="text-sm text-muted-foreground"
            data-testid="invitation-contact"
        >
            Para não receber mais convites de partilha, também pode escrever
            para
            {{ privacyEmail }}.
        </p>
        <TextLink :href="privacy()" class="text-sm underline underline-offset-4"
            >Política de Privacidade</TextLink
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
        <section
            v-else-if="canOptOut"
            id="nao-receber"
            class="flex w-full flex-col gap-3 border-t border-border pt-6 text-left"
            aria-labelledby="invitation-decline-heading"
        >
            <h2
                id="invitation-decline-heading"
                ref="declineHeading"
                tabindex="-1"
                class="text-base font-semibold focus:outline-none"
            >
                Não receber mais convites
            </h2>
            <p class="text-sm text-muted-foreground">
                Até {{ expiresOn ?? 'ao fim da validade deste convite' }}, pode
                ainda pedir para não voltar a receber convites de partilha de
                materiais do Lapispro neste endereço.
            </p>
            <Button
                type="button"
                variant="outline"
                class="min-h-11 w-full"
                :disabled="form.processing"
                data-testid="invitation-opt-out-only"
                @click="optOutOnly"
            >
                <Spinner v-if="form.processing" />
                Não quero receber mais convites
            </Button>
        </section>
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

        <template v-if="canJoin && viewer === 'guest'">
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
        <div
            v-else-if="canJoin && viewer === 'other'"
            class="flex flex-col gap-3"
            data-testid="invitation-other-account"
        >
            <p class="text-sm text-muted-foreground">
                Tem sessão iniciada numa conta que não é a do endereço para onde
                este convite foi enviado. Para o ver, termine esta sessão e abra
                de novo a ligação do convite, para entrar ou criar a conta com
                esse endereço.
            </p>
            <Button as-child variant="outline" class="min-h-11 w-full">
                <Link
                    :href="logout()"
                    as="button"
                    data-testid="invitation-logout"
                    @click="handleLogout"
                    >Terminar sessão</Link
                >
            </Button>
        </div>
        <div
            v-else-if="canJoin && viewer === 'unverified'"
            class="flex flex-col gap-3"
            data-testid="invitation-unverified"
        >
            <p class="text-sm text-muted-foreground">
                Para ver o material, confirme primeiro o endereço desta conta,
                pela ligação que lhe enviámos por e-mail.
            </p>
            <Button as-child variant="outline" class="min-h-11 w-full">
                <Link :href="send()" as="button" data-testid="invitation-resend"
                    >Reenviar a ligação de confirmação</Link
                >
            </Button>
            <p
                v-if="verificationSent"
                class="text-sm font-medium text-green-700 dark:text-green-400"
                role="status"
                data-testid="invitation-resent"
            >
                Enviámos uma nova ligação de confirmação para o endereço desta
                conta.
            </p>
        </div>
        <p
            v-else-if="canJoin && viewer === 'blocked'"
            class="text-sm text-muted-foreground"
            data-testid="invitation-blocked"
        >
            Bloqueou quem lhe enviou este convite, por isso a partilha não
            aparece na sua conta. Pode desbloquear essa pessoa em «Colaboração ›
            Colegas › Pessoas bloqueadas».
        </p>
        <p
            v-else-if="canJoin && viewer === 'not-accepting'"
            class="text-sm text-muted-foreground"
            data-testid="invitation-not-accepting"
        >
            Desligou a receção de convites, por isso a partilha não aparece na
            sua conta. Pode voltar a ligá-la em «Colaboração › Colegas»
            («Receber convites de colaboração e partilhas de materiais»), dentro
            da validade.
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
            <form
                id="nao-receber"
                class="flex flex-col gap-4"
                @submit.prevent="confirming = true"
            >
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
                    {{
                        form.opt_out
                            ? 'Recusar e não receber mais convites'
                            : 'Recusar o convite'
                    }}
                </Button>
            </form>
            <ConsequenceConfirmDialog
                :open="confirming"
                title="Recusar este convite?"
                :consequences="declineConsequences()"
                confirm-label="Recusar"
                :processing="form.processing"
                testid="invitation-decline-confirm"
                @cancel="confirming = false"
                @confirm="decline"
            />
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
