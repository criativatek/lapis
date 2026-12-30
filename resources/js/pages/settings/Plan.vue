<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick } from 'vue';
import type { ExperimentalAreaState } from '@/components/experimental-areas/types';
import {
    experimentalAreaAction,
    experimentalAreaStatusLabel,
} from '@/components/experimental-areas/types';
import WithdrawRequestButton from '@/components/experimental-areas/WithdrawRequestButton.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import type { Offer } from '@/components/landing/offer';
import { Button } from '@/components/ui/button';

/**
 * The organization's own plan, and the one self-service upgrade Lapispro offers
 * without any operator involved: a voluntary, time-boxed Pro trial (§Trial).
 *
 * `state` arrives already computed server-side (App\Http\Controllers\Settings\PlanController::edit)
 * — this page never re-derives it from `currentPlanName`/`trial`/`usedTrialBefore`,
 * it only decides what to SHOW for each of the six states. `proDays` always
 * comes from the prop, never a literal, so the trial length stays whatever
 * TRIAL_PRO_DAYS/config('trial.pro_days') says.
 */

type PlanState =
    | 'eligible'
    | 'trial_active'
    | 'trial_expired'
    | 'pro_active'
    | 'institutional'
    | 'unavailable';

type Trial = {
    starts_at: string;
    ends_at: string;
    days_remaining: number;
};

type SubscribeOffer = {
    price: string;
    standardPrice: string;
    isFounder: boolean;
    isRenewal: boolean;
    seatsRemaining: number;
    pendingUlid: string | null;
    pendingReference: string | null;
};

type FounderMembership = {
    discountActive: boolean;
    /** Aderiu antes das condições atuais e mantém o valor anunciado então. */
    keepsPrice: boolean;
    coveredUntil: string | null;
    renewalPrice: string;
    discountPercent: number;
    /** O dia que separa os dois regimes, por extenso. */
    legacyUntil: string | null;
    noticeDays: number;
    pendingRenewal: boolean;
};

type ActiveCapabilityBenefit = {
    moduleKey: string;
    label: string;
    expiresAt: string;
    origin: string | null;
};

defineProps<{
    state: PlanState;
    subscribe: SubscribeOffer | null;
    proDays: number;
    currentPlanName: string | null;
    trial: Trial | null;
    usedTrialBefore: boolean | null;
    canRedeemCode: boolean;
    activeCapabilityBenefits: ActiveCapabilityBenefit[];
    founderMembership: FounderMembership | null;
    offer: Offer;
    /** Null quando não há quota ou não há IA disponível. */
    aiUsagePercent?: number | null;
    /** Só com uma área experimental ligada ou com história nela (pedido, aceitação, concessão). */
    experimentalAreas?: ExperimentalAreaState[];
}>();

// O erro de retirar um pedido (`errors.request`) mostra-se na entrada das áreas, fora do botão.
const page = usePage();
const experimentalAreaError = computed(
    () => (page.props.errors as Record<string, string> | undefined)?.request,
);

/** Depois de retirar um pedido, o foco vai para o estado novo da área. */
async function focusExperimentalStatus(key: string): Promise<void> {
    await nextTick();
    document.getElementById(`experimental-area-status-${key}`)?.focus();
}

const form = useForm({});

// `trial` (App\Support\Trial\TrialException) is never a field of this empty
// form — read through a string index the same way classes/Create.vue's
// `limitError` does for its own dynamic, backend-only error key.
const trialError = computed(
    () => (form.errors as Record<string, string>).trial,
);

function activateTrial(): void {
    form.post('/settings/plan/trial', { preserveScroll: true });
}

// O único campo "Tem um código?". O servidor resolve por existência para que
// universo (comercial ou de capacidades) o código pertence — esta página não
// sabe, nem precisa de saber, qual dos dois vai servir o pedido.
const codeForm = useForm({ code: '' });

function redeemCode(): void {
    codeForm.post('/settings/plan/code', {
        preserveScroll: true,
        onSuccess: () => codeForm.reset(),
    });
}

/** Consistent with how the rest of the app shows a date to a teacher (§AccountClosure.vue). */
function formatDate(iso: string): string {
    return new Date(iso).toLocaleDateString('pt-PT');
}
</script>

<template>
    <Head title="Plano" />

    <h1 class="sr-only">Plano</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            title="Plano"
            description="Consulte e faça a gestão do plano da sua organização."
        />

        <!-- Identificação discreta: quem aderiu como fundador e o que mantém. -->
        <div
            v-if="founderMembership"
            class="space-y-1 rounded-lg border border-border p-4"
            data-test="founder-membership"
        >
            <h3 class="text-sm font-medium">Membro Fundador</h3>
            <p
                v-if="founderMembership.pendingRenewal"
                class="text-sm text-muted-foreground"
            >
                Tem um pedido de renovação em curso. A condição de Membro
                Fundador fica assegurada com o pagamento desse pedido dentro do
                prazo indicado.
            </p>
            <template
                v-else-if="
                    founderMembership.discountActive &&
                    founderMembership.coveredUntil
                "
            >
                <p
                    v-if="founderMembership.keepsPrice"
                    class="text-sm text-muted-foreground"
                >
                    O seu lugar foi adquirido
                    {{
                        founderMembership.legacyUntil
                            ? `antes de ${founderMembership.legacyUntil}`
                            : 'antes da alteração das condições'
                    }}, por isso mantém uma condição mais favorável: se renovar
                    até {{ formatDate(founderMembership.coveredUntil) }}, paga
                    {{ founderMembership.renewalPrice }} por mais 12 meses. A
                    renovação não é automática.
                </p>
                <p v-else class="text-sm text-muted-foreground">
                    Se renovar até
                    {{ formatDate(founderMembership.coveredUntil) }}, tem
                    {{ founderMembership.discountPercent }} % de desconto sobre
                    o preço regular em vigor (hoje
                    {{ founderMembership.renewalPrice }}). A renovação não é
                    automática.
                </p>
                <p class="text-sm text-muted-foreground">
                    O botão para pedir a renovação aparece
                    {{ founderMembership.noticeDays }} dias antes dessa data.
                </p>
            </template>
            <p
                v-else-if="founderMembership.coveredUntil"
                class="text-sm text-muted-foreground"
            >
                A condição de renovação aplica-se a renovações anuais
                consecutivas e não está ativa: o período pago terminou ou houve
                uma interrupção.
            </p>
        </div>

        <!-- eligible: the offer. -->
        <div
            v-if="state === 'eligible'"
            class="space-y-4 rounded-lg border border-border p-4"
        >
            <div class="space-y-1">
                <h3 class="text-sm font-medium">Experimente o plano Pro</h3>
                <p class="text-sm text-muted-foreground">
                    Experimente gratuitamente todas as funcionalidades do plano
                    Pro durante {{ proDays }} dias. Não é necessário cartão e o
                    período não é renovado automaticamente. No final, regressa
                    ao plano Base sem perder os seus dados.
                </p>
            </div>
            <div class="space-y-2">
                <Button :disabled="form.processing" @click="activateTrial">
                    Experimentar Pro por {{ proDays }} dias
                </Button>
                <InputError :message="trialError" />
            </div>
        </div>

        <!-- trial_active: no activation control — there is nothing left to offer. -->
        <div
            v-else-if="state === 'trial_active' && trial"
            class="space-y-2 rounded-lg border border-border p-4"
        >
            <h3 class="text-sm font-medium">Período experimental Pro ativo</h3>
            <p class="text-sm text-muted-foreground">
                Iniciado em {{ formatDate(trial.starts_at) }}. Termina em
                {{ formatDate(trial.ends_at) }} —
                {{ trial.days_remaining }} dia(s) restante(s).
            </p>
            <p class="text-sm text-muted-foreground">
                O período experimental não é renovado automaticamente. No final,
                a sua organização regressa ao plano Base sem perder os dados
                criados entretanto.
            </p>
        </div>

        <!-- trial_expired: already used, no activation control. -->
        <div
            v-else-if="state === 'trial_expired'"
            class="space-y-2 rounded-lg border border-border p-4"
        >
            <h3 class="text-sm font-medium">
                Plano atual: {{ currentPlanName }}
            </h3>
            <p class="text-sm text-muted-foreground">
                O período experimental Pro já foi utilizado.
            </p>
            <p class="text-sm text-muted-foreground">
                Os dados criados durante o período experimental foram mantidos.
            </p>
        </div>

        <!-- pro_active: no activation control, ever — regardless of usedTrialBefore. -->
        <div
            v-else-if="state === 'pro_active'"
            class="space-y-2 rounded-lg border border-border p-4"
        >
            <h3 class="text-sm font-medium">
                Plano atual: {{ currentPlanName }}
            </h3>
            <p v-if="usedTrialBefore" class="text-xs text-muted-foreground">
                Já utilizou o período experimental Pro anteriormente.
            </p>
        </div>

        <!-- institutional: plan name only — no trial copy of any kind. -->
        <div
            v-else-if="state === 'institutional'"
            class="space-y-2 rounded-lg border border-border p-4"
        >
            <h3 class="text-sm font-medium">
                Plano atual: {{ currentPlanName }}
            </h3>
        </div>

        <!-- unavailable: nothing in force to offer a trial against (e.g. a
             suspended organization, or one with no subscription at all) —
             no trial copy, no button, current plan name only if there is one. -->
        <div
            v-else-if="state === 'unavailable'"
            class="space-y-2 rounded-lg border border-border p-4"
        >
            <h3 v-if="currentPlanName" class="text-sm font-medium">
                Plano atual: {{ currentPlanName }}
            </h3>
            <p class="text-sm text-muted-foreground">
                De momento não há nenhuma ação disponível sobre o plano desta
                organização.
            </p>
        </div>

        <!-- A quota mensal de IA da pessoa, só em percentagem. -->
        <div
            v-if="aiUsagePercent !== undefined && aiUsagePercent !== null"
            class="space-y-2 rounded-lg border border-border p-4"
            data-test="ai-allowance"
        >
            <div class="flex items-baseline justify-between gap-3">
                <h3 id="ai-allowance-title" class="text-sm font-medium">
                    Quota mensal de inteligência artificial
                </h3>
                <span class="text-sm font-medium tabular-nums">
                    {{ aiUsagePercent }}%
                </span>
            </div>
            <div
                class="h-2 overflow-hidden rounded-full bg-muted"
                role="progressbar"
                aria-labelledby="ai-allowance-title"
                aria-valuemin="0"
                aria-valuemax="100"
                :aria-valuenow="aiUsagePercent"
            >
                <div
                    class="h-full rounded-full"
                    :class="
                        aiUsagePercent >= 80 ? 'bg-amber-500' : 'bg-primary'
                    "
                    :style="{ width: `${aiUsagePercent}%` }"
                />
            </div>
            <p class="text-sm text-muted-foreground">
                Utilizou {{ aiUsagePercent }}% da sua quota deste mês. A quota
                renova-se no dia 1.
            </p>
        </div>

        <!-- Subscrever, em bloco próprio e não dentro de um dos estados acima:
             a oferta é a mesma quer se venha de um período experimental a
             terminar, de um já usado, ou de nada. Quando não há oferta, o
             servidor manda `null` e isto não existe. -->
        <div
            v-if="subscribe"
            class="space-y-3 rounded-lg border border-border p-4"
        >
            <div class="space-y-1">
                <h3 class="text-sm font-medium">
                    {{
                        subscribe.isRenewal || state === 'pro_active'
                            ? 'Renovar o plano Pro'
                            : 'Subscrever o plano Pro'
                    }}
                </h3>
                <p class="text-sm text-muted-foreground">
                    <strong>{{ subscribe.price }}</strong> por 12 meses, preço
                    final, por transferência bancária.
                    <template v-if="subscribe.isFounder">
                        Condição Membro Fundador nos primeiros 12 meses, em vez
                        de
                        <span class="line-through">{{
                            subscribe.standardPrice
                        }}</span>
                        — restam {{ subscribe.seatsRemaining }} lugares.
                    </template>
                    <template v-else-if="subscribe.isRenewal">
                        Renovação Membro Fundador, em vez de
                        <span class="line-through">{{
                            subscribe.standardPrice
                        }}</span
                        >.
                    </template>
                </p>
                <p class="text-sm text-muted-foreground">
                    Depois de preenchidos os dados de faturação, recebe o IBAN e
                    uma referência. O plano é ativado depois de confirmarmos a
                    entrada do pagamento.
                </p>
                <p class="text-sm font-medium" data-test="ai-unavailable">
                    {{ offer.aiNotice }}
                </p>
            </div>

            <p
                v-if="subscribe.pendingReference"
                class="text-sm text-muted-foreground"
            >
                Já tem um pedido em curso com a referência
                <strong>{{ subscribe.pendingReference }}</strong
                >.
            </p>

            <Button as-child>
                <a
                    :href="
                        subscribe.pendingUlid
                            ? `/settings/plan/checkout/${subscribe.pendingUlid}`
                            : '/settings/plan/checkout'
                    "
                >
                    {{
                        subscribe.pendingReference
                            ? 'Ver os dados para pagamento'
                            : state === 'pro_active'
                              ? 'Pedir a renovação'
                              : 'Subscrever o Pro'
                    }}
                </a>
            </Button>
        </div>

        <!-- O único campo "Tem um código?". O servidor resolve por
             existência para que universo (voucher comercial ou código de
             capacidades) o código pertence e diz o caso concreto; esta
             página não adivinha nada nem mostra dois formulários. -->
        <div
            v-if="canRedeemCode"
            class="space-y-3 rounded-lg border border-border p-4"
        >
            <div class="space-y-1">
                <h3 class="text-sm font-medium">Tem um código?</h3>
                <p class="text-sm text-muted-foreground">
                    Introduza um código promocional ou de acesso fornecido pela
                    equipa Lapispro.
                </p>
            </div>

            <form
                class="flex flex-col gap-2 sm:flex-row sm:items-start"
                @submit.prevent="redeemCode"
            >
                <div class="min-w-0 flex-1">
                    <input
                        v-model="codeForm.code"
                        type="text"
                        autocomplete="off"
                        autocapitalize="characters"
                        spellcheck="false"
                        maxlength="64"
                        placeholder="XXXX-XXXX-XXXX-XXXX"
                        class="w-full rounded-md border border-border bg-background px-3 py-2 font-mono text-sm"
                        aria-label="Código"
                    />
                    <InputError :message="codeForm.errors.code" class="mt-1" />
                </div>
                <Button
                    type="submit"
                    variant="outline"
                    :disabled="codeForm.processing"
                >
                    Resgatar código
                </Button>
            </form>
        </div>

        <!-- Benefícios ativos: capacidades concedidas por um código de
             capacidades ou diretamente por um administrador. Nunca sugere
             que o plano mudou — o plano mostrado no resto da página não é
             tocado por isto. Sempre presente, mesmo para quem não pode
             resgatar um código (um benefício pode ter sido atribuído
             diretamente). -->
        <div class="space-y-3 rounded-lg border border-border p-4">
            <h3 class="text-sm font-medium">Benefícios ativos</h3>
            <p
                v-if="activeCapabilityBenefits.length === 0"
                class="text-sm text-muted-foreground"
            >
                Não há benefícios temporários ativos nesta organização.
            </p>
            <ul v-else class="space-y-2">
                <li
                    v-for="benefit in activeCapabilityBenefits"
                    :key="benefit.moduleKey"
                    class="text-sm text-muted-foreground"
                >
                    <span class="font-medium text-foreground">{{
                        benefit.label
                    }}</span>
                    até {{ formatDate(benefit.expiresAt) }}
                    <template v-if="benefit.origin">
                        — {{ benefit.origin }}</template
                    >
                </li>
            </ul>
        </div>

        <!-- Áreas experimentais: uma entrada fixa por área, para voltar ao
             pedido (estado, recusa, confirmação das condições). Só existe com
             os pedidos abertos ou com história na área. É também aqui que a
             resposta a um pedido aparece: não se enviam e-mails. -->
        <div
            v-if="experimentalAreas?.length"
            class="space-y-3 rounded-lg border border-border p-4"
            data-test="experimental-areas-entry"
        >
            <h3 class="text-sm font-medium">Áreas experimentais</h3>
            <!-- Fora do botão de retirar, que pode desaparecer entretanto. -->
            <p
                v-if="experimentalAreaError"
                role="alert"
                class="text-sm text-red-700 dark:text-red-500"
                data-test="experimental-area-error"
            >
                {{ experimentalAreaError }}
            </p>
            <ul class="space-y-3">
                <li
                    v-for="area in experimentalAreas"
                    :key="area.key"
                    class="flex flex-wrap items-center justify-between gap-3"
                >
                    <p class="text-sm text-muted-foreground">
                        <span class="block font-medium text-foreground">{{
                            area.name
                        }}</span>
                        <span
                            :id="`experimental-area-status-${area.key}`"
                            tabindex="-1"
                            data-test="experimental-area-status-label"
                            >{{ experimentalAreaStatusLabel(area) }}</span
                        >
                    </p>
                    <Button as-child variant="outline" class="min-h-11">
                        <Link
                            :href="experimentalAreaAction(area).href"
                            data-test="experimental-area-action"
                            >{{ experimentalAreaAction(area).label }}</Link
                        >
                    </Button>
                    <!-- O pedido pendente retira-se também daqui (discreto quando
                         a ação principal é ativar). -->
                    <WithdrawRequestButton
                        v-if="area.canWithdraw"
                        class="w-full"
                        :request-url="area.requestUrl"
                        :activation="area.activation"
                        :can-rejoin="
                            area.requestWindow === 'open' &&
                            area.status === 'available'
                        "
                        :subtle="
                            area.activation === 'self_service' &&
                            area.canRequest
                        "
                        :on-withdrawn="() => focusExperimentalStatus(area.key)"
                    />
                </li>
            </ul>
        </div>
    </div>
</template>
