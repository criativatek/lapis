<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AiAdminCredential from '@/components/admin/ai/AiAdminCredential.vue';
import type { AiAdministration } from '@/components/admin/ai/AiAdminCredential.vue';
import AiFeatureSwitches from '@/components/admin/ai/AiFeatureSwitches.vue';
import type { AiFeature } from '@/components/admin/ai/AiFeatureSwitches.vue';
import AiModelPicker from '@/components/admin/ai/AiModelPicker.vue';
import AiBudgetPanel from '@/components/admin/AiBudgetPanel.vue';
import type { AiBudget } from '@/components/admin/AiBudgetPanel.vue';
import { Button } from '@/components/ui/button';

/**
 * Admin → Inteligência Artificial.
 *
 * THERE IS NO FIELD ON THIS PAGE THAT DISPLAYS THE CREDENTIAL, and there is no
 * endpoint it could ask for one. What it knows is `credential_set`, when it was
 * stored, and its last four characters — everything the server is willing to
 * say. The button says «Substituir credencial», because that is the only thing
 * anybody can do to a secret they cannot read.
 *
 * THE STATE BANNER IS THE SERVER'S ANSWER, NOT THE FORM'S. «IA ativa» is
 * `status.available`, computed by AiTextProviders — the same answer every
 * teacher's screen gets — so ticking «Ativar» without a credential shows the
 * engine still unavailable and says why, instead of a green light nothing else
 * agrees with.
 *
 * WHILE NOTHING IS CONFIGURED HERE, THE SERVER'S CONFIGURATION PREVAILS and
 * every value stored on this page is ignored (`settings.server_prevails`). The
 * screen says so next to each group of limits and next to the switch.
 */

/**
 * Every configurable ceiling, keyed by capability — plus the reserved
 * `ai_pool` entry, which is not a capability but a ceiling across all of them.
 * `user_monthly` is only meaningful under that key. The second reserved entry,
 * `ai_user_tokens`, carries `monthly` alone.
 */
type Quotas = Record<
    string,
    {
        user_daily?: number | null;
        organization_monthly?: number | null;
        user_monthly?: number | null;
        monthly?: number | null;
    }
>;

/** The reserved key `AiQuota::POOL_LIMIT_KEY` uses inside the same map. */
const POOL_KEY = 'ai_pool';
/** `AiQuota::USER_TOKENS_LIMIT_KEY`, likewise. */
const USER_TOKENS_KEY = 'ai_user_tokens';

type Capability = {
    value: string;
    label: string;
    where: string;
    metered: boolean;
    /** The plans that include it, in commercial order. Read from the database, never transcribed. */
    plans: string[];
};

type Totals = {
    calls: number;
    succeeded: number;
    failed: number;
    blocked: number;
    billable: number;
    total_tokens: number;
};

type Usage = {
    since: string;
    totals: Totals;
    by_capability: (Totals & { capability: string; label: string })[];
    by_use_case: (Totals & { use_case: string; label: string })[];
    blocked_reasons: { reason: string; label: string; count: number }[];
};

type Settings = {
    server_prevails: boolean;
    ai_enabled: boolean;
    ai_provider: string | null;
    ai_model: string | null;
    ai_model_mode?: 'manual' | 'automatic';
    model_selection?: {
        changed_at: string | null;
        checked_at: string | null;
        failed_at: string | null;
        failure: string | null;
        pending: string | null;
        pending_reason: string | null;
    };
    ai_timeout_seconds: number | null;
    ai_max_output_tokens: number | null;
    ai_per_minute: number | null;
    ai_organization_per_minute: number | null;
    ai_quotas: Quotas;
    credential_set: boolean;
    credential_hint: string | null;
    credential_set_at: string | null;
};

type Status = {
    available: boolean;
    unavailable_reason: string | null;
    effective: {
        driver: string | null;
        model: string | null;
        timeout: number;
        max_output_tokens: number;
        max_output_tokens_ceiling: number;
        per_minute: number;
        organization_per_minute: number;
    };
};

const props = defineProps<{
    settings: Settings;
    status: Status;
    features?: AiFeature[];
    providers: { value: string; label: string }[];
    capabilities: Capability[];
    usage: Usage;
    budget: AiBudget;
    administration?: AiAdministration;
}>();

// The per-person reading needs its own authorization. Hiding the link is
// presentation: the server refuses the route to anybody without it.
const page = usePage();
const canViewUsage = computed(
    () => (page.props.auth as { can_view_usage_insights?: boolean } | undefined)?.can_view_usage_insights === true,
);

/** Only the capabilities that can actually reach an engine get quota fields. */
const meteredCapabilities = computed(() => props.capabilities.filter((capability) => capability.metered));

const monthLabel = computed(() =>
    new Date(props.usage.since).toLocaleDateString('pt-PT', { month: 'long', year: 'numeric' }),
);

/**
 * «Base · Pro · Institucional», or an honest sentence when nothing grants it.
 *
 * A CAPABILITY IN NO PLAN IS A REAL SITUATION AND IS SAID PLAINLY. It happens
 * when a key has been catalogued but not yet composed into the offer, and the
 * consequence — no organization can reach it, so no request ever leaves — is
 * worth one sentence on the screen rather than a debugging session.
 */
function planLabel(capability: Capability): string {
    return capability.plans.length === 0 ? 'Nenhum plano inclui esta funcionalidade' : capability.plans.join(' · ');
}

function limitValues(settings: Settings) {
    return {
        ai_timeout_seconds: settings.ai_timeout_seconds,
        ai_max_output_tokens: settings.ai_max_output_tokens,
        ai_per_minute: settings.ai_per_minute,
        ai_organization_per_minute: settings.ai_organization_per_minute,
        ai_quotas: JSON.parse(JSON.stringify(settings.ai_quotas)) as Quotas,
    };
}

const form = useForm({
    ai_enabled: props.settings.ai_enabled,
    ai_provider: props.settings.ai_provider ?? '',
    ai_model: props.settings.ai_model ?? '',
    ai_model_mode: props.settings.ai_model_mode ?? 'manual',
    ...limitValues(props.settings),
});

// The limit fields must show what the server says is in force, not what was last
// typed: after a save that the server ignores, or when the prevailing
// configuration changes (storing a credential does that).
function refreshLimits(settings: Settings): void {
    const values = limitValues(settings);

    form.defaults(values);
    form.reset(...(Object.keys(values) as (keyof typeof values)[]));
}

watch(
    () => props.settings.server_prevails,
    () => refreshLimits(props.settings),
);

const serverNoteClass = 'mt-2 rounded-md border border-amber-600/40 bg-amber-500/5 p-2 text-xs';
const serverLimitsNote =
    'Em vigor a configuração do servidor: os limites mostrados são os dele. As alterações aos limites guardadas aqui não se aplicam enquanto a IA não for configurada e ativada no backoffice.';

/** In the server state, a blank limit is the server's value, and says which. */
function inherited(value: number): string {
    return props.settings.server_prevails ? `Servidor: ${value}` : 'Herdado do .env';
}

// An unset vendor means the server's, which is what the model list is about.
const formProvider = computed(() => form.ai_provider || (props.settings.ai_provider === null ? props.status.effective.driver : null));
const savedProvider = computed(() => props.settings.ai_provider ?? props.status.effective.driver);

// Said out loud because choosing is not saving.
const engineUnsaved = computed(
    () =>
        form.ai_provider !== (props.settings.ai_provider ?? '') ||
        form.ai_model !== (props.settings.ai_model ?? '') ||
        form.ai_model_mode !== (props.settings.ai_model_mode ?? 'manual'),
);

// The automatic mode exists for Claude only.
watch(formProvider, (provider) => {
    if (provider !== 'anthropic') {
        form.ai_model_mode = 'manual';
    }
});

// The server changes the model too (the automatic mode): the form follows it.
watch(
    () => props.settings.ai_model,
    (model) => {
        form.defaults('ai_model', model ?? '');
        form.ai_model = model ?? '';
    },
);

const selection = computed(() => props.settings.model_selection);

const pendingReasons: Record<string, string> = {
    price_unknown: 'O preço deste modelo não está na tabela da aplicação.',
    current_price_unknown: 'O preço do modelo atual não está na tabela, por isso não é possível compará-los.',
    more_expensive: 'É mais caro do que o modelo atual.',
    unknown_to_application: 'A aplicação ainda não conhece este modelo.',
};

function dateTime(value: string | null | undefined): string {
    return value ? new Date(value).toLocaleString('pt-PT', { dateStyle: 'long', timeStyle: 'short' }) : '—';
}

function acceptModel(model: string): void {
    router.post('/admin/ai/model/accept', { model }, { preserveScroll: true });
}

// Its own form, so the credential never shares a submit — or a set of flashed
// old-input values — with an ordinary settings change.
const credentialForm = useForm({ ai_credential: '' });

const replacing = ref(!props.settings.credential_set);

const reasons: Record<string, string> = {
    off: 'A IA está desativada nesta instalação.',
    credential_missing: 'Falta a credencial do fornecedor.',
    credential_shared:
        'A credencial de produção é igual à de administração: nenhum pedido é enviado com ela.',
    model_missing: 'Falta indicar o modelo.',
    endpoint_missing: 'Falta indicar o endpoint.',
    unknown_driver: 'O fornecedor configurado não existe nesta instalação.',
    fake_in_production: 'O fornecedor simulado não pode ser usado em produção.',
    provider_not_approved: 'O fornecedor configurado não está aprovado: nenhum pedido é enviado.',
    provider_not_listed:
        'O fornecedor configurado ainda não consta da lista de subcontratantes em vigor: nenhum pedido é enviado.',
};

const stateMessage = computed(() =>
    props.status.available
        ? 'IA ativa. Os pedidos são atendidos por este motor.'
        : (reasons[props.status.unavailable_reason ?? 'off'] ?? 'A IA não está disponível.'),
);

const credentialLabel = computed(() => {
    if (!props.settings.credential_set) {
        return props.settings.server_prevails ? 'Não configurada no backoffice' : 'Não configurada';
    }

    return props.settings.credential_hint
        ? `Configurada (••••${props.settings.credential_hint})`
        : 'Configurada';
});

const credentialDate = computed(() =>
    props.settings.credential_set_at
        ? new Date(props.settings.credential_set_at).toLocaleDateString('pt-PT', { dateStyle: 'long' })
        : null,
);

function save(): void {
    form.put('/admin/ai', {
        preserveScroll: true,
        onSuccess: (response) => refreshLimits(response.props.settings as Settings),
    });
}

function saveCredential(): void {
    credentialForm.post('/admin/ai/credential', {
        preserveScroll: true,
        onSuccess: () => {
            credentialForm.reset('ai_credential');
            replacing.value = false;
        },
    });
}

function removeCredential(): void {
    router.delete('/admin/ai/credential', { preserveScroll: true });
}

function testConnection(): void {
    router.post('/admin/ai/test', {}, { preserveScroll: true });
}

/**
 * The second, dearer test — see `AiCapabilityProbe` on the server.
 *
 * «Testar ligação» asks for the word «OK» and proves a credential. This asks the
 * configured model to do the actual work — the real síntese instruction over a
 * synthetic record, and a six-section answer the real parser accepts — because a
 * model can pass the first and fail every request the product makes.
 */
function probeCapability(): void {
    router.post('/admin/ai/probe', {}, { preserveScroll: true });
}
</script>

<template>
    <Head title="Inteligência Artificial — Backoffice" />

    <div class="mx-auto w-full max-w-2xl space-y-5 p-6">
        <div>
            <h1 class="text-xl font-semibold tracking-tight">Inteligência Artificial</h1>
            <!-- Plain language, not implementation language. The old sentence
                 read «Estas definições sobrepõem-se ao .env», which is true and
                 means nothing to somebody who has never opened one. -->
            <p class="text-sm text-muted-foreground">
                O motor que atende as funcionalidades assistidas por IA.
                <template v-if="settings.server_prevails">
                    A IA ainda não foi configurada no backoffice: vale a configuração técnica do servidor.
                </template>
                <template v-else>Estas definições têm prioridade sobre a configuração técnica do servidor.</template>
            </p>
        </div>

        <!-- The truth, from the server, before any of the fields below. -->
        <div
            class="rounded-lg border p-4 text-sm"
            :class="status.available ? 'border-emerald-600/40 bg-emerald-500/5' : 'border-amber-600/40 bg-amber-500/5'"
            data-test="ai-state"
        >
            <div class="font-medium">{{ stateMessage }}</div>
            <div class="mt-1 text-xs text-muted-foreground">
                Em vigor: fornecedor <strong>{{ status.effective.driver ?? '—' }}</strong>,
                modelo <strong>{{ status.effective.model ?? '—' }}</strong>,
                timeout <strong>{{ status.effective.timeout }}s</strong>,
                predefinição de <strong>{{ status.effective.max_output_tokens }}</strong> tokens de resposta,
                limite máximo <strong>{{ status.effective.max_output_tokens_ceiling }}</strong>.
            </div>
        </div>

        <form class="space-y-4 rounded-lg border border-border p-4" @submit.prevent="save">
            <label class="flex items-center gap-2 text-sm">
                <input v-model="form.ai_enabled" type="checkbox" class="size-4 rounded border-border" />
                <span class="font-medium">IA ativa</span>
            </label>
            <p class="-mt-2 text-xs text-muted-foreground">
                Desligar corta todos os pedidos imediatamente, sem apagar nada. A credencial mantém-se guardada.
            </p>
            <p class="-mt-2 text-xs text-muted-foreground" data-test="enable-confirms-model">
                Ao ligar, o modelo é confirmado no catálogo do fornecedor no momento em que guarda — é a única consulta
                feita com a IA desligada. Enquanto estiver desligada, a lista de modelos não é atualizada.
            </p>
            <p v-if="settings.server_prevails" :class="serverNoteClass" data-test="server-switch-note">
                <template v-if="status.available">
                    A IA está ativa pela configuração do servidor, apesar de esta caixa estar desmarcada.
                </template>
                Se guardar um fornecedor, um modelo ou uma credencial aqui com a caixa desmarcada, a IA fica desligada.
            </p>

            <div class="grid gap-4 border-t border-border pt-4 sm:grid-cols-2">
                <label class="text-sm">
                    <span class="mb-1 block font-medium">Fornecedor</span>
                    <select v-model="form.ai_provider" class="w-full rounded-md border border-border bg-background px-3 py-2">
                        <option value="">Não definido (usa o .env)</option>
                        <option v-for="provider in providers" :key="provider.value" :value="provider.value">{{ provider.label }}</option>
                    </select>
                    <span v-if="form.errors.ai_provider" class="mt-1 block text-xs text-red-600">{{ form.errors.ai_provider }}</span>
                </label>

                <fieldset v-if="formProvider === 'anthropic'" class="space-y-1 text-sm sm:col-span-2" data-test="model-mode">
                    <legend class="mb-1 font-medium">Escolha do modelo</legend>
                    <label class="flex items-center gap-2">
                        <input v-model="form.ai_model_mode" type="radio" value="manual" data-test="mode-manual" />
                        Manual
                    </label>
                    <label class="flex items-center gap-2">
                        <input v-model="form.ai_model_mode" type="radio" value="automatic" data-test="mode-automatic" />
                        Automática
                    </label>
                    <p class="text-xs text-muted-foreground">
                        No modo automático, a aplicação consulta uma vez por dia a lista do fornecedor e passa para o modelo
                        estável mais recente da mesma família (Claude Sonnet por omissão), depois de o testar com um texto
                        fictício. Um modelo mais caro, ou sem preço conhecido, fica a aguardar a sua validação.
                    </p>
                    <p class="text-xs text-amber-600" data-test="mode-note">
                        Ao ligar o modo automático e guardar, com a IA ativa, o modelo que passar a verificação fica
                        operacional de imediato.
                    </p>
                    <span v-if="form.errors.ai_model_mode" class="block text-xs text-red-600">{{ form.errors.ai_model_mode }}</span>
                </fieldset>

                <div
                    v-if="form.ai_model_mode === 'automatic'"
                    class="space-y-1 rounded-md bg-muted/40 p-3 text-sm sm:col-span-2"
                    data-test="model-automatic"
                >
                    <p>Modelo em uso: <strong>{{ settings.ai_model ?? status.effective.model ?? '—' }}</strong></p>
                    <p class="text-xs text-muted-foreground">Última atualização do modelo: {{ dateTime(selection?.changed_at) }}</p>
                    <p class="text-xs text-muted-foreground">Última verificação: {{ dateTime(selection?.checked_at) }}</p>
                    <p v-if="selection?.failure" class="text-xs text-red-600" data-test="model-failure">
                        Última falha, em {{ dateTime(selection.failed_at) }}: {{ selection.failure }}
                    </p>
                    <div v-if="selection?.pending" class="rounded-md border border-amber-600/40 bg-amber-500/5 p-2 text-xs" data-test="model-pending">
                        <strong>{{ selection.pending }}</strong> — a aguardar validação.
                        {{ pendingReasons[selection.pending_reason ?? ''] ?? '' }}
                        <Button variant="outline" size="sm" type="button" class="ml-2" data-test="model-accept" @click="acceptModel(selection.pending)">
                            Testar e aceitar
                        </Button>
                    </div>
                </div>

                <AiModelPicker
                    v-else
                    v-model="form.ai_model"
                    class="sm:col-span-2"
                    :provider="formProvider"
                    :saved-provider="savedProvider"
                    :saved-model="settings.ai_model"
                    :credential-set-at="settings.credential_set_at"
                    :error="form.errors.ai_model"
                />

                <p v-if="engineUnsaved" class="rounded-md border border-amber-600/40 bg-amber-500/5 p-2 text-xs sm:col-span-2" role="status" data-test="engine-unsaved">
                    Alteração por guardar: o fornecedor e o modelo só mudam depois de carregar em «Guardar».
                </p>

                <div v-if="settings.server_prevails" class="sm:col-span-2">
                    <p v-if="settings.server_prevails" :class="serverNoteClass" data-test="server-limits-note">{{ serverLimitsNote }}</p>
                </div>

                <label class="text-sm">
                    <span class="mb-1 block font-medium">Timeout (segundos)</span>
                    <input v-model.number="form.ai_timeout_seconds" type="number" min="1" max="120" :placeholder="inherited(status.effective.timeout)" class="w-full rounded-md border border-border bg-background px-3 py-2" />
                    <span v-if="form.errors.ai_timeout_seconds" class="mt-1 block text-xs text-red-600">{{ form.errors.ai_timeout_seconds }}</span>
                </label>

                <label class="text-sm">
                    <span class="mb-1 block font-medium">Tokens de resposta por predefinição</span>
                    <input v-model.number="form.ai_max_output_tokens" type="number" min="64" max="32768" :placeholder="inherited(status.effective.max_output_tokens)" class="w-full rounded-md border border-border bg-background px-3 py-2" />
                    <!--
                     THIS FIELD WAS CALLED «Máximo» AND NÃO ERA. A funcionalidade
                     que declara precisar de mais — a síntese de acompanhamento
                     pede 3072 — recebe mais, e o operador não tinha como saber.
                     O teto real é o `max_output_tokens_ceiling` do .env, mostrado
                     acima em «Em vigor» e nunca ultrapassado por nada.
                    -->
                    <span class="mt-1 block text-xs text-muted-foreground">
                        O que uma resposta recebe por omissão. Uma funcionalidade que declare precisar de mais pode
                        subir acima deste valor — nunca acima do limite máximo
                        (<strong>{{ status.effective.max_output_tokens_ceiling }}</strong>), que se define no
                        <code>.env</code> em <code>LAPIS_AI_MAX_OUTPUT_TOKENS_CEILING</code>.
                    </span>
                    <span v-if="form.errors.ai_max_output_tokens" class="mt-1 block text-xs text-red-600">{{ form.errors.ai_max_output_tokens }}</span>
                </label>
            </div>

            <div class="grid gap-4 border-t border-border pt-4 sm:grid-cols-2">
                <label class="text-sm">
                    <span class="mb-1 block font-medium">Pedidos por minuto (utilizador)</span>
                    <input v-model.number="form.ai_per_minute" type="number" min="1" max="600" :placeholder="inherited(status.effective.per_minute)" class="w-full rounded-md border border-border bg-background px-3 py-2" />
                </label>
                <label class="text-sm">
                    <span class="mb-1 block font-medium">Pedidos por minuto (organização)</span>
                    <input v-model.number="form.ai_organization_per_minute" type="number" min="1" max="6000" :placeholder="inherited(status.effective.organization_per_minute)" class="w-full rounded-md border border-border bg-background px-3 py-2" />
                </label>
            </div>

            <div class="border-t border-border pt-4">
                <h2 class="text-sm font-medium">Quota mensal por utilizador</h2>
                <p class="mt-1 text-xs text-muted-foreground">
                    Tokens de entrada e de saída que cada pessoa pode usar num mês de calendário, somando todas as
                    funcionalidades e todas as suas contas. Em branco significa sem teto; 0 fecha a IA. Um plano que
                    defina o seu próprio limite tem prioridade sobre este valor.
                </p>
                <p v-if="settings.server_prevails" :class="serverNoteClass" data-test="server-limits-note">{{ serverLimitsNote }}</p>
                <label class="mt-2 block text-sm sm:w-1/2">
                    <span class="mb-1 block text-xs text-muted-foreground">Tokens por utilizador / mês</span>
                    <input v-model.number="form.ai_quotas[USER_TOKENS_KEY].monthly" type="number" min="0" class="w-full rounded-md border border-border bg-background px-3 py-2" data-test="user-monthly-tokens" />
                    <span v-if="form.errors[`ai_quotas.${USER_TOKENS_KEY}.monthly`]" class="mt-1 block text-xs text-red-600">{{ form.errors[`ai_quotas.${USER_TOKENS_KEY}.monthly`] }}</span>
                </label>
            </div>

            <div class="border-t border-border pt-4">
                <h2 class="text-sm font-medium">Limites por funcionalidade</h2>
                <p class="mt-1 text-xs text-muted-foreground">
                    Tetos técnicos de custo, não o que um plano inclui. Deixar em branco significa sem teto. Um plano
                    que defina o seu próprio limite tem prioridade sobre estes valores. O plano Base tem um teto próprio
                    para o assistente do Centro de Ajuda: subir aqui o valor não o sobe, baixá-lo abaixo dele aplica-se.
                </p>
                <p v-if="settings.server_prevails" :class="serverNoteClass" data-test="server-limits-note">{{ serverLimitsNote }}</p>

                <div v-for="capability in meteredCapabilities" :key="capability.value" class="mt-4">
                    <div class="text-sm font-medium">{{ capability.label }}</div>
                    <!-- WHERE IT LIVES AND WHO HAS IT, on the same two lines as
                         the fields that cap it. An operator setting a ceiling
                         should not have to look up which screen they just
                         capped, or which customers it reaches. -->
                    <p class="mt-0.5 text-xs text-muted-foreground">{{ capability.where }}</p>
                    <p
                        class="mt-0.5 text-xs"
                        :class="capability.plans.length === 0 ? 'text-amber-600' : 'text-muted-foreground'"
                    >
                        Planos: {{ planLabel(capability) }}
                    </p>
                    <div class="mt-1.5 grid gap-3 sm:grid-cols-2">
                        <label class="text-sm">
                            <span class="mb-1 block text-xs text-muted-foreground">Por utilizador / dia</span>
                            <input v-model.number="form.ai_quotas[capability.value].user_daily" type="number" min="0" class="w-full rounded-md border border-border bg-background px-3 py-2" />
                        </label>
                        <label class="text-sm">
                            <span class="mb-1 block text-xs text-muted-foreground">Por organização / mês</span>
                            <input v-model.number="form.ai_quotas[capability.value].organization_monthly" type="number" min="0" class="w-full rounded-md border border-border bg-background px-3 py-2" />
                        </label>
                    </div>
                </div>
            </div>

            <!-- THE POOL IS NOT A CAPABILITY AND SITS IN ITS OWN BLOCK. It is a
                 ceiling ACROSS every capability, it only applies to an
                 organization holding «Pool de IA da organização», and both its
                 fields are empty by default on purpose — a plafond is a
                 contract figure, and a default here would invent one for every
                 institutional customer at once. -->
            <div class="border-t border-border pt-4">
                <h2 class="text-sm font-medium">Plafond da organização (Institucional)</h2>
                <p class="mt-1 text-xs text-muted-foreground">
                    Um teto mensal para o conjunto de todas as funcionalidades de IA, aplicado apenas a organizações
                    cujo plano inclui «Pool de IA da organização». Em branco significa sem plafond — os limites por
                    funcionalidade, acima, continuam a aplicar-se. Um contrato que defina o seu próprio plafond tem
                    prioridade sobre estes valores.
                </p>
                <p v-if="settings.server_prevails" :class="serverNoteClass" data-test="server-limits-note">{{ serverLimitsNote }}</p>
                <div class="mt-2 grid gap-3 sm:grid-cols-2">
                    <label class="text-sm">
                        <span class="mb-1 block text-xs text-muted-foreground">Pedidos da organização / mês</span>
                        <input v-model.number="form.ai_quotas[POOL_KEY].organization_monthly" type="number" min="0" class="w-full rounded-md border border-border bg-background px-3 py-2" />
                    </label>
                    <label class="text-sm">
                        <span class="mb-1 block text-xs text-muted-foreground">Teto individual dentro do plafond / mês</span>
                        <input v-model.number="form.ai_quotas[POOL_KEY].user_monthly" type="number" min="0" class="w-full rounded-md border border-border bg-background px-3 py-2" />
                    </label>
                </div>
            </div>

            <div class="flex items-center justify-end gap-3 border-t border-border pt-4">
                <span v-if="engineUnsaved" class="text-xs text-amber-600">Modelo ou fornecedor ainda não guardado.</span>
                <Button type="submit" :disabled="form.processing">
                    Guardar
                </Button>
            </div>
        </form>

        <AiFeatureSwitches
            :features="features ?? []"
            :quotas="settings.ai_quotas"
            :engine-off="!status.available"
        />

        <div class="space-y-3 rounded-lg border border-border p-4">
            <div>
                <h2 class="text-sm font-medium">Credencial do fornecedor</h2>
                <p class="mt-1 text-xs text-muted-foreground">
                    Guardada cifrada no servidor. Nunca é devolvida a este ecrã, nem a nenhum outro — só pode ser substituída.
                </p>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 rounded-md bg-muted/40 px-3 py-2 text-sm">
                <span data-test="credential-state">{{ credentialLabel }}</span>
                <span v-if="credentialDate" class="text-xs text-muted-foreground">Desde {{ credentialDate }}</span>
            </div>
            <p v-if="settings.server_prevails" :class="serverNoteClass" data-test="server-credential-note">
                Guardar uma credencial aqui faz as definições deste ecrã passarem a ter prioridade sobre o servidor: com
                «IA ativa» desmarcada, a IA fica desligada.
            </p>

            <div v-if="!replacing" class="flex flex-wrap gap-2">
                <Button variant="outline" type="button" @click="replacing = true">
                    Substituir credencial
                </Button>
                <Button variant="destructive-soft" type="button" @click="removeCredential">
                    Remover credencial
                </Button>
            </div>

            <form v-else class="space-y-2" @submit.prevent="saveCredential">
                <label class="text-sm">
                    <span class="mb-1 block font-medium">Nova credencial</span>
                    <input
                        v-model="credentialForm.ai_credential"
                        type="password"
                        autocomplete="off"
                        spellcheck="false"
                        placeholder="Cole aqui a chave do fornecedor"
                        class="w-full rounded-md border border-border bg-background px-3 py-2 font-mono"
                    />
                    <span v-if="credentialForm.errors.ai_credential" class="mt-1 block text-xs text-red-600">{{ credentialForm.errors.ai_credential }}</span>
                </label>
                <div class="flex gap-2">
                    <Button type="submit" :disabled="credentialForm.processing">
                        Guardar credencial
                    </Button>
                    <Button variant="outline" v-if="settings.credential_set" type="button" @click="replacing = false">
                        Cancelar
                    </Button>
                </div>
            </form>

            <div class="border-t border-border pt-3">
                <Button variant="outline" type="button" @click="testConnection">
                    Testar ligação
                </Button>
                <p class="mt-1.5 text-xs text-muted-foreground">
                    Pede a palavra «OK» ao fornecedor com as definições em vigor. Confirma a credencial, o endereço e a rede —
                    e mais nada. Consome tokens e fica registado na auditoria.
                </p>
            </div>

            <!-- Two tests, and the distinction is deliberate. Uma ligação que
                 funciona não é um modelo que serve: o teste acima passa com uma
                 resposta de três tokens, e a aplicação pede seis secções sob uma
                 instrução de duas páginas. -->
            <div class="border-t border-border pt-3">
                <Button variant="outline" type="button" @click="probeCapability">
                    Testar capacidade
                </Button>
                <p class="mt-1.5 text-xs text-muted-foreground">
                    Pede ao modelo configurado uma síntese completa de seis secções, sobre um registo fictício escrito na
                    aplicação — nenhum dado de aluno ou de professor é enviado. Confirma que o modelo consegue produzir uma
                    resposta que a aplicação sabe ler, e não apenas que a ligação existe. Consome mais tokens do que o teste
                    de ligação e fica registado na auditoria.
                </p>
            </div>
        </div>

        <AiAdminCredential v-if="administration" :administration="administration" />

        <!-- ------------------------------------------- funcionalidades e planos -->
        <section aria-labelledby="funcionalidades-ia" class="rounded-lg border border-border p-4">
            <h2 id="funcionalidades-ia" class="text-sm font-medium">Funcionalidades de IA e planos</h2>
            <p class="mt-1 text-xs text-muted-foreground">
                O que cada funcionalidade é, onde vive na aplicação, e que planos a incluem. Lido da base de dados —
                alterar a composição comercial é uma alteração ao seeder de módulos, não a este ecrã.
            </p>

            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-border text-left text-xs text-muted-foreground">
                            <th scope="col" class="py-1.5 pr-3 font-medium">Funcionalidade</th>
                            <th scope="col" class="py-1.5 pr-3 font-medium">Onde</th>
                            <th scope="col" class="py-1.5 font-medium">Planos</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="capability in capabilities" :key="capability.value" class="border-b border-border/50">
                            <th scope="row" class="py-1.5 pr-3 text-left font-normal">{{ capability.label }}</th>
                            <td class="py-1.5 pr-3 text-muted-foreground">{{ capability.where }}</td>
                            <td class="py-1.5" :class="capability.plans.length === 0 ? 'text-amber-600' : ''">
                                {{ planLabel(capability) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <AiBudgetPanel :budget="budget" :capabilities="capabilities" />

        <!-- ------------------------------------------------------------ uso -->
        <section aria-labelledby="uso-ia" class="rounded-lg border border-border p-4">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="uso-ia" class="text-sm font-medium">Utilização em {{ monthLabel }}</h2>
                <Link v-if="canViewUsage" href="/admin/ai/users" class="text-sm font-medium text-primary hover:underline">
                    Consumo por utilizador
                </Link>
            </div>
            <p class="mt-1 text-xs text-muted-foreground">
                Todas as organizações desta instalação, mais os testes de ligação feitos daqui. Contagens e tokens —
                nunca perguntas, respostas, nomes ou conteúdo pedagógico: não existe coluna que os pudesse guardar.
            </p>

            <dl class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-5">
                <div class="rounded-lg bg-muted/40 p-3">
                    <dt class="text-xs text-muted-foreground">Pedidos</dt>
                    <dd class="text-lg font-semibold" data-test="usage-calls">{{ usage.totals.calls }}</dd>
                </div>
                <div class="rounded-lg bg-muted/40 p-3">
                    <dt class="text-xs text-muted-foreground">Concluídos</dt>
                    <dd class="text-lg font-semibold">{{ usage.totals.succeeded }}</dd>
                </div>
                <div class="rounded-lg bg-muted/40 p-3">
                    <dt class="text-xs text-muted-foreground">Com erro</dt>
                    <dd class="text-lg font-semibold">{{ usage.totals.failed }}</dd>
                </div>
                <div class="rounded-lg bg-muted/40 p-3">
                    <dt class="text-xs text-muted-foreground">Recusados</dt>
                    <dd class="text-lg font-semibold">{{ usage.totals.blocked }}</dd>
                </div>
                <div class="rounded-lg bg-muted/40 p-3">
                    <dt class="text-xs text-muted-foreground">Tokens</dt>
                    <dd class="text-lg font-semibold">{{ usage.totals.total_tokens }}</dd>
                </div>
            </dl>

            <div v-if="usage.by_use_case.length > 0" class="mt-4 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-border text-left text-xs text-muted-foreground">
                            <th scope="col" class="py-1.5 pr-3 font-medium">Tipo de pedido</th>
                            <th scope="col" class="py-1.5 pr-3 text-right font-medium">Pedidos</th>
                            <th scope="col" class="py-1.5 pr-3 text-right font-medium">Erros</th>
                            <th scope="col" class="py-1.5 pr-3 text-right font-medium">Recusados</th>
                            <th scope="col" class="py-1.5 text-right font-medium">Tokens</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in usage.by_use_case" :key="row.use_case" class="border-b border-border/50">
                            <th scope="row" class="py-1.5 pr-3 text-left font-normal">{{ row.label }}</th>
                            <td class="py-1.5 pr-3 text-right tabular-nums">{{ row.calls }}</td>
                            <td class="py-1.5 pr-3 text-right tabular-nums">{{ row.failed }}</td>
                            <td class="py-1.5 pr-3 text-right tabular-nums">{{ row.blocked }}</td>
                            <td class="py-1.5 text-right tabular-nums">{{ row.total_tokens }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <p v-else class="mt-3 text-sm text-muted-foreground">Ainda não houve nenhum pedido de IA neste mês.</p>

            <!-- «Recusámos quatrocentos pedidos este mês» is the number that
                 says a ceiling is set wrong, and it is invisible unless the
                 refusals are written down and read back. -->
            <div v-if="usage.blocked_reasons.length > 0" class="mt-4 border-t border-border/60 pt-3">
                <h3 class="text-xs font-medium tracking-wide text-muted-foreground uppercase">Motivos das recusas</h3>
                <ul class="mt-2 space-y-1">
                    <li v-for="row in usage.blocked_reasons" :key="row.reason" class="text-sm">
                        — {{ row.label }}: {{ row.count }}
                    </li>
                </ul>
            </div>
        </section>

        <p class="text-xs text-muted-foreground">
            Em produção, prefira um gestor de segredos externo com a chave injetada em <code>LAPIS_AI_KEY</code> e este campo vazio —
            uma coluna cifrada só é tão forte quanto a <code>APP_KEY</code> que a decifra. Ver <code>docs/ai-core-contract.md</code>.
        </p>
    </div>
</template>
