<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { FlaskConical } from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import type { ExperimentalAreaState } from '@/components/experimental-areas/types';
import {
    experimentalAreaJoinLabel,
    experimentalAreaStatusMessage,
} from '@/components/experimental-areas/types';
import WithdrawRequestButton from '@/components/experimental-areas/WithdrawRequestButton.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';

/**
 * O pedido de acesso a uma área experimental: o resumo das condições, UMA caixa de aceitação (nunca
 * pré-selecionada) e o envio do pedido — tudo num passo. O estado do pedido fica nesta página.
 *
 * O texto e a versão vêm do servidor (config/experimental_area_conditions.php): a auditoria guarda a
 * versão que a pessoa teve à vista, e uma versão nova com o ecrã aberto pede nova leitura.
 */
const props = defineProps<{
    area: ExperimentalAreaState;
    /** Só com os pedidos abertos: fechados não há formulário, e o servidor não o envia. */
    conditions: {
        version: string;
        items: { title: string; body: string }[];
        /** A declaração de responsabilidade: um bloco próprio, junto à caixa. */
        declaration?: { title: string; body: string } | null;
        acceptance: string;
    } | null;
    supportSession: boolean;
    /** Se a conta já tem a autenticação de dois fatores: sem ela, recomenda-se (nunca se exige). */
    twoFactorEnabled: boolean;
}>();

// `area` só chega como erro do servidor (pedido duplicado ou conta que já não pode aderir).
const form = useForm<{
    version: string;
    until: string | null;
    accept: boolean;
    area?: string;
}>({
    version: props.conditions?.version ?? '',
    until: props.area.until,
    accept: false,
});

watch(
    () => [props.conditions?.version ?? '', props.area.until] as const,
    ([version, until]) => {
        form.version = version;
        form.until = until;
        form.accept = false;
    },
);

const message = computed(() => experimentalAreaStatusMessage(props.area));
const showForm = computed(() => props.area.canRequest);

// O título diz o estado: depois de os pedidos fecharem, não continua a anunciar a experimentação.
const title = computed(() => {
    const { name, status, requestWindow } = props.area;

    if (status === 'active') {
        return `${name} — acesso experimental`;
    }

    if (requestWindow === 'ended') {
        return `${name} — a experimentação terminou`;
    }

    if (requestWindow === 'closed') {
        return `${name} — pedidos de acesso fechados`;
    }

    return `${name} — experimentação gratuita`;
});

const selfService = computed(() => props.area.activation === 'self_service');

// Depois de retirar, só se promete voltar a aderir com a adesão aberta e uma conta que pode aderir.
const canRejoin = computed(
    () =>
        props.area.requestWindow === 'open' &&
        props.area.status === 'available',
);

// Em ativação pelo próprio com um pendente, ativar é a ação principal e retirar fica discreto, depois.
const subtleWithdraw = computed(
    () => selfService.value && props.area.canRequest,
);

// O erro de retirar chega à página (`errors.request`): mostra-se aqui, fora do botão, que pode
// desaparecer entretanto (o pedido deixou de estar pendente).
const page = usePage();
const withdrawError = computed(
    () => (page.props.errors as Record<string, string> | undefined)?.request,
);

// Depois de retirar, o foco vai para a frase do estado novo («Retirou o pedido de …»).
const statusLine = ref<HTMLElement | null>(null);

async function focusStatus(): Promise<void> {
    await nextTick();
    statusLine.value?.focus();
}
const submitLabel = computed(() => experimentalAreaJoinLabel(props.area));

// A declaração lê-se melhor em parágrafos: parte-se entre frases, sem mudar uma letra do texto
// (que é o aceite e o do hash).
const declarationParagraphs = computed(() =>
    (props.conditions?.declaration?.body ?? '')
        .split(/(?<=\.)\s+(?=[A-ZÀ-Ý])/u)
        .filter((paragraph) => paragraph !== ''),
);

// Em ativação pelo próprio, aceitar e ativar num só passo; no pedido, enviar o pedido.
function submit(): void {
    form.post(
        `${props.area.requestUrl}/${selfService.value ? 'ativar' : 'pedido'}`,
        { preserveScroll: true },
    );
}
</script>

<template>
    <Head :title="`${area.name} — acesso experimental`" />

    <div class="mx-auto w-full max-w-2xl space-y-6 p-4">
        <Heading
            :title="title"
            :description="
                area.canRequest
                    ? selfService
                        ? 'Leia as condições e ative o acesso. A área fica disponível de imediato.'
                        : 'Leia as condições e peça o acesso. A resposta aparece nesta página e em Configurações › Plano.'
                    : 'O estado do seu acesso a esta área.'
            "
        />

        <p
            v-if="message"
            ref="statusLine"
            tabindex="-1"
            class="flex items-start gap-3 rounded-xl border border-border bg-muted/40 p-4 text-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
            role="status"
            data-test="experimental-area-status"
        >
            <FlaskConical
                class="mt-0.5 size-4 shrink-0 text-primary"
                aria-hidden="true"
            />
            <span>{{ message }}</span>
        </p>

        <!-- O próprio pedido pendente pode retirar-se, com uma confirmação simples. -->
        <WithdrawRequestButton
            v-if="area.canWithdraw && !subtleWithdraw"
            :request-url="area.requestUrl"
            :activation="area.activation"
            :can-rejoin="canRejoin"
            :on-withdrawn="focusStatus"
        />
        <InputError :message="withdrawError" />

        <!-- Últimos dias da campanha: um pedido feito agora pode não chegar a ser
             decidido. Diz-se a data do fim, sem prometer prazos de resposta. -->
        <p
            v-if="
                area.endsSoon &&
                area.untilLabel &&
                (area.canRequest || area.request?.status === 'pending')
            "
            class="text-sm text-muted-foreground"
            data-test="experimental-area-ends-soon"
        >
            Os pedidos feitos agora podem não ser decididos antes do fim, a
            {{ area.untilLabel }}.
        </p>

        <!-- Fora do formulário: com os pedidos fechados entretanto não há formulário,
             e o motivo tem de se ver na mesma. -->
        <InputError :message="form.errors.area" />

        <div v-if="area.status === 'active'">
            <Button as-child class="min-h-11">
                <Link :href="area.areaUrl">Abrir a área</Link>
            </Button>
        </div>

        <!-- As condições ficam sempre à mão, mesmo sem formulário: quem aceitou
             continua a poder lê-las depois do fim. -->
        <p v-if="area.conditionsAvailable" class="text-sm">
            <a
                :href="area.conditionsUrl"
                target="_blank"
                rel="noopener"
                class="underline underline-offset-4"
                data-test="experimental-area-conditions-link"
                >Ler as condições completas</a
            >
        </p>

        <form
            v-if="showForm && conditions"
            class="space-y-4"
            data-test="experimental-area-request-form"
            @submit.prevent="submit"
        >
            <ul
                class="list-disc space-y-2 pl-5 text-sm"
                data-test="experimental-area-conditions"
            >
                <li v-for="item in conditions.items" :key="item.title">
                    <strong>{{ item.title }}</strong> {{ item.body }}
                </li>
            </ul>

            <p class="text-sm">
                <a
                    href="/privacidade"
                    target="_blank"
                    rel="noopener"
                    class="underline underline-offset-4"
                    >Política de Privacidade</a
                >
                ·
                <a
                    href="/tratamento-de-dados"
                    target="_blank"
                    rel="noopener"
                    class="underline underline-offset-4"
                    >Acordo de Tratamento de Dados</a
                >
            </p>

            <!-- Recomenda-se, não se exige: a área guarda dados de alunos. -->
            <!-- Em acesso técnico a Segurança é recusada: não se aponta para lá. -->
            <p
                v-if="!twoFactorEnabled && !supportSession"
                class="text-sm text-muted-foreground"
                data-test="experimental-area-two-factor"
            >
                Recomendamos que ative a autenticação de dois fatores, em
                <Link
                    href="/settings/security"
                    class="underline underline-offset-4"
                    >Configurações › Segurança</Link
                >: protege a sua conta e os dados dos alunos que vai registar.
            </p>

            <p
                v-if="supportSession"
                class="text-sm text-muted-foreground"
                role="note"
            >
                Numa sessão de suporte não é possível
                {{ selfService ? 'ativar' : 'pedir' }} o acesso em nome do
                professor.
            </p>

            <section
                v-if="conditions.declaration"
                class="space-y-2 rounded-xl border border-border p-4 text-sm"
                aria-labelledby="experimental-area-declaration-title"
                data-test="experimental-area-declaration"
            >
                <h2
                    id="experimental-area-declaration-title"
                    class="font-semibold"
                >
                    {{ conditions.declaration.title }}
                </h2>
                <p
                    v-for="(paragraph, index) in declarationParagraphs"
                    :key="index"
                >
                    {{ paragraph }}
                </p>
            </section>

            <label class="flex min-h-11 items-start gap-3 text-sm">
                <input
                    v-model="form.accept"
                    type="checkbox"
                    class="mt-1 size-4 shrink-0 accent-primary"
                    :disabled="supportSession"
                    data-test="accept-experimental-conditions"
                />
                <span>{{ conditions.acceptance }}</span>
            </label>
            <InputError :message="form.errors.accept" />

            <Button
                type="submit"
                class="min-h-11 w-full sm:w-auto"
                :disabled="!form.accept || form.processing || supportSession"
                data-test="submit-experimental-request"
            >
                {{ submitLabel }}
            </Button>
        </form>

        <!-- Ativar é a ação principal: o pendente retira-se aqui, discretamente. -->
        <WithdrawRequestButton
            v-if="area.canWithdraw && subtleWithdraw"
            :request-url="area.requestUrl"
            :activation="area.activation"
            :can-rejoin="canRejoin"
            subtle
            :on-withdrawn="focusStatus"
        />

        <p
            v-if="
                !area.canRequest &&
                (area.status === 'unavailable' ||
                    area.status === 'institution' ||
                    area.request?.status === 'declined')
            "
            class="text-sm"
        >
            <!-- Com uma restrição, contactar o suporte é a ação desta página: o mesmo botão do
                 ecrã de área indisponível. -->
            <Button v-if="area.restricted" as-child class="min-h-11">
                <Link
                    href="/support/novo"
                    data-test="experimental-area-support-link"
                    >Contactar o suporte</Link
                >
            </Button>
            <Link
                v-else
                href="/support/novo"
                class="underline underline-offset-4"
                data-test="experimental-area-support-link"
                >Falar connosco</Link
            >
        </p>
    </div>
</template>
