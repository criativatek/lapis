<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';

type Member = {
    name: string;
    email: string;
    is_owner: boolean;
    active: boolean;
};

// Read-only (§19 of the lifecycle brief) — this backoffice has no button
// that acts on a closure request. The person recovers or exports it
// themselves; an operator only needs to see it.
type ClosureStatus = {
    requested_at: string;
    scheduled_deletion_at: string;
    days_remaining: number;
    recoverable: boolean;
    eligible_for_deletion: boolean;
};

type Account = {
    ulid: string;
    name: string;
    type: string;
    created_at: string | null;
    /** Exists to try the product out — nothing was ever promised to it. Grants nothing. */
    is_test_account: boolean;
    /** A conta de demonstração interna: só dados fictícios, fora dos indicadores, sem emails e isolada. */
    is_internal_demo: boolean;
    owner: {
        name: string | null;
        email: string | null;
        verified: boolean;
        is_platform_admin: boolean;
        active: boolean;
        deactivated_at: string | null;
        closure: ClosureStatus | null;
    };
    members_count: number;
    members: Member[];
    plan: string | null;
    plan_key: string | null;
    /** Which version of that plan was contracted (ADR-0008). Null when there is no subscription. */
    plan_version: number | null;
    status: string | null;
    modules: string[];
    deactivation_refusal: string | null;
    blocking: Record<string, number>;
    closure: ClosureStatus | null;
};

const props = defineProps<{
    account: Account;
    plans: { key: string; name: string }[];
    /** Só quem já tem a autorização das métricas de utilização a pode dar, e só a um administrador. */
    usage_insights: { can_manage: boolean; owner_is_admin: boolean; granted: boolean };
    /**
     * A autorização SEPARADA de ligar e desligar a recolha: só quem já a tem a pode
     * dar, a outro administrador (`is_self` esconde-a na própria conta).
     */
    usage_collection_control?: { can_manage: boolean; owner_is_admin: boolean; is_self: boolean; granted: boolean };
    /** Só vai a quem pode ver as métricas de utilização; para os outros é nulo. */
    usage_classification: {
        value: string;
        classified_at: string | null;
        options: { key: string; label: string; description: string }[];
    } | null;
    /** O registo das aceitações das condições de utilização do titular: só com a autorização própria. */
    legal_acceptances?: {
        required: boolean;
        current: boolean;
        declaration_version: string | null;
        registration: { terms_version: string; accepted_at: string | null } | null;
        acceptances: {
            ulid: string;
            context_label: string;
            accepted_at: string;
            terms_version: string;
            processing_version: string;
            privacy_version: string;
            declaration_version: string;
            text_hash: string;
            organization: string | null;
        }[];
    };
}>();

const base = computed(() => `/admin/accounts/${props.account.ulid}`);

// Every guard in the controller writes its refusal to the same `account` key,
// so there is one place to render them all — except adding a member, which
// writes to `member` so its error does not clobber this one mid-form.
const refusal = computed(() => (usePage().props.errors as Record<string, string>)?.account ?? null);

const usageAccessRefusal = computed(() => (usePage().props.errors as Record<string, string>)?.granted ?? null);

function setUsageAccess(granted: boolean): void {
    router.post(`${base.value}/usage-insights`, { granted }, { preserveScroll: true });
}

const collectionControl = computed(() => props.usage_collection_control ?? null);

function setCollectionControl(granted: boolean): void {
    router.post(`${base.value}/usage-collection-control`, { granted }, { preserveScroll: true });
}

const classificationForm = useForm({
    classification: props.usage_classification?.value ?? 'real',
    note: '',
});

// Distingue o valor de origem («por defeito, ninguém decidiu») de uma decisão
// tomada por uma pessoa, que o servidor data em `classified_at`.
const classificationOrigin = computed(() => {
    const classifiedAt = props.usage_classification?.classified_at;

    if (!classifiedAt) {
        return props.usage_classification?.value === 'real' ? 'por defeito, ninguém decidiu' : '';
    }

    const [year, month, day] = classifiedAt.slice(0, 10).split('-');

    return `decidido em ${day}/${month}/${year}`;
});

const classificationLabel = computed(
    () => props.usage_classification?.options.find((option) => option.key === props.usage_classification?.value)?.label ?? '',
);

function saveClassification(): void {
    classificationForm.post(`${base.value}/usage-classification`, {
        preserveScroll: true,
        onSuccess: () => classificationForm.reset('note'),
    });
}

const blockingEntries = computed(() => Object.entries(props.account.blocking));
const canDelete = computed(
    () => blockingEntries.value.length === 0 && !props.account.owner.is_platform_admin && props.account.type === 'personal',
);

const userForm = useForm({
    name: props.account.owner.name ?? '',
    email: props.account.owner.email ?? '',
});

const memberForm = useForm({ email: '' });
const resetPasswordForm = useForm({});
const demoSessionForm = useForm({});

function startDemoSession(): void {
    demoSessionForm.post(`${base.value}/demo-session`);
}
const temporaryPasswordForm = useForm({});
const supportAccessForm = useForm({
    category: '',
    ticket_reference: '',
    note: '',
});
const resetPasswordDialogOpen = ref(false);
const temporaryPasswordDialogOpen = ref(false);
const supportAccessDialogOpen = ref(false);
const temporaryPassword = ref<{ value: string; email: string } | null>(null);
const page = usePage();

watch(
    () => page.flash?.temporary_password as { value?: string; email?: string } | undefined,
    (generated) => {
        if (generated?.value && generated.email) {
            temporaryPassword.value = { value: generated.value, email: generated.email };
        }
    },
    { immediate: true },
);

function post(path: string, data: Record<string, string> = {}): void {
    router.post(`${base.value}${path}`, data, { preserveScroll: true });
}

function copyTemporaryPassword(): void {
    if (temporaryPassword.value !== null) {
        void navigator.clipboard.writeText(temporaryPassword.value.value);
    }
}

function requestPasswordReset(): void {
    resetPasswordForm.post(`${base.value}/reset-password`, {
        preserveScroll: true,
        onSuccess: () => (resetPasswordDialogOpen.value = false),
    });
}

function generateTemporaryPassword(): void {
    temporaryPasswordForm.post(`${base.value}/temporary-password`, {
        preserveScroll: true,
        onSuccess: () => (temporaryPasswordDialogOpen.value = false),
    });
}

function startSupportAccess(): void {
    supportAccessForm.post(`${base.value}/impersonate`, {
        preserveScroll: true,
        onSuccess: () => (supportAccessDialogOpen.value = false),
    });
}

function saveUser(): void {
    userForm.put(`${base.value}/user`, { preserveScroll: true });
}

function addMember(): void {
    memberForm.post(`${base.value}/members`, {
        preserveScroll: true,
        onSuccess: () => memberForm.reset(),
    });
}

const memberRefusal = computed(() => (usePage().props.errors as Record<string, string>)?.member ?? null);

/**
 * «Conta de teste», marcada ou desmarcada — e sempre com o estado que se quer,
 * nunca «inverte o que lá estiver». O pedido leva `is_test_account` explícito,
 * de modo que dois separadores abertos na mesma conta não deixam a marca onde
 * calhar. Confirmar é obrigatório: isto é o que o pré-voo comercial lê para
 * decidir de quem não tem de perguntar.
 */
function setTestAccount(next: boolean): void {
    const question = next
        ? `Marcar «${props.account.name}» como conta de teste? Fica excluída do pré-voo comercial — não muda plano, módulos nem acesso.`
        : `Deixar de tratar «${props.account.name}» como conta de teste? Passa a ser exigida condição comercial no pré-voo.`;

    if (!confirm(question)) {
        return;
    }

    router.post(`${base.value}/test-account`, { is_test_account: next }, { preserveScroll: true });
}

function destroy(): void {
    if (!confirm(`Apagar definitivamente a conta de ${props.account.owner.email}? Esta ação não pode ser anulada.`)) {
        return;
    }

    router.delete(base.value);
}
</script>

<template>
    <Head :title="`${account.name} — Backoffice`" />

    <div class="mx-auto w-full max-w-3xl space-y-5 p-6">
        <div>
            <Link href="/admin" class="text-sm text-muted-foreground hover:underline">← Contas</Link>
            <h1 class="mt-1 text-xl font-semibold tracking-tight">{{ account.name }}</h1>
            <p class="text-sm text-muted-foreground">
                {{ account.type === 'institutional' ? 'Institucional' : 'Pessoal' }} · criada {{ account.created_at }} ·
                {{ account.members_count }} {{ account.members_count === 1 ? 'membro' : 'membros' }}
            </p>
            <p v-if="account.closure" class="mt-1 text-sm">
                <span
                    class="rounded-full px-2 py-0.5 text-xs"
                    :class="
                        account.closure.eligible_for_deletion
                            ? 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300'
                            : 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300'
                    "
                >
                    organização em encerramento —
                    {{ account.closure.eligible_for_deletion ? 'elegível para eliminação' : `${account.closure.days_remaining} dia(s) restantes` }}
                </span>
            </p>
            <p v-if="account.is_test_account || account.is_internal_demo" class="mt-1 flex flex-wrap gap-2 text-sm">
                <span v-if="account.is_test_account" class="rounded-full bg-sky-100 px-2 py-0.5 text-xs text-sky-800 dark:bg-sky-950 dark:text-sky-300">
                    conta de teste
                </span>
                <span
                    v-if="account.is_internal_demo"
                    class="rounded-full bg-violet-100 px-2 py-0.5 text-xs text-violet-800 dark:bg-violet-950 dark:text-violet-300"
                    data-test="internal-demo-badge"
                >
                    demonstração interna
                </span>
            </p>
            <div v-if="account.is_internal_demo" class="mt-2 max-w-3xl space-y-2" data-test="internal-demo-note">
                <p class="text-sm text-muted-foreground">
                    Conta de demonstração interna, só com dados fictícios. Para a usar como um professor, IA incluída, entre na sessão de
                    demonstração: fica registada e termina sozinha.
                </p>
                <Button type="button" size="sm" :disabled="demoSessionForm.processing" data-test="demo-session-start" @click="startDemoSession">
                    Entrar na conta de demonstração
                </Button>
            </div>
        </div>

        <p
            v-if="refusal"
            class="rounded-md border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-300"
        >
            {{ refusal }}
        </p>

        <div
            v-if="temporaryPassword"
            class="space-y-3 rounded-lg border border-amber-300 bg-amber-50 p-4 text-amber-950 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100"
        >
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 class="text-sm font-medium">Palavra-passe temporária</h2>
                    <p class="text-sm">Guarde-a agora. Esta palavra-passe só é mostrada uma vez para {{ temporaryPassword.email }}.</p>
                </div>
                <button type="button" class="text-sm underline" @click="temporaryPassword = null">Fechar</button>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <code class="rounded-md bg-background px-3 py-2 font-mono text-sm">{{ temporaryPassword.value }}</code>
                <Button type="button" variant="outline" size="sm" @click="copyTemporaryPassword">Copiar</Button>
            </div>
        </div>

        <!-- Dono -->
        <section class="space-y-3 rounded-lg border border-border p-4">
            <h2 class="text-sm font-medium">Dono</h2>

            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="rounded-full px-2 py-0.5 text-xs"
                    :class="
                        account.owner.verified
                            ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300'
                            : 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300'
                    "
                >
                    {{ account.owner.verified ? 'email verificado' : 'email por verificar' }}
                </span>
                <span v-if="account.owner.is_platform_admin" class="rounded-full bg-primary/10 px-2 py-0.5 text-xs text-primary">
                    admin da plataforma
                </span>
                <span
                    v-if="!account.owner.active"
                    class="rounded-full bg-red-100 px-2 py-0.5 text-xs text-red-800 dark:bg-red-950 dark:text-red-300"
                >
                    desativada em {{ account.owner.deactivated_at }}
                </span>
                <span
                    v-if="account.owner.closure"
                    class="rounded-full px-2 py-0.5 text-xs"
                    :class="
                        account.owner.closure.eligible_for_deletion
                            ? 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300'
                            : 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300'
                    "
                >
                    conta em encerramento —
                    {{ account.owner.closure.eligible_for_deletion ? 'elegível para eliminação' : `${account.owner.closure.days_remaining} dia(s) restantes` }}
                </span>
            </div>

            <div v-if="!account.is_internal_demo" class="space-y-3">
                <h3 class="text-xs font-semibold uppercase tracking-wider text-muted-foreground">Dados do utilizador</h3>
                <form class="space-y-3" @submit.prevent="saveUser">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block text-sm">
                            <span class="mb-1 block font-medium">Nome</span>
                            <input v-model="userForm.name" type="text" class="w-full rounded-md border border-border bg-background px-3 py-2" />
                            <span v-if="userForm.errors.name" class="mt-1 block text-xs text-red-600">{{ userForm.errors.name }}</span>
                        </label>
                        <label class="block text-sm">
                            <span class="mb-1 block font-medium">Email</span>
                            <input v-model="userForm.email" type="email" class="w-full rounded-md border border-border bg-background px-3 py-2" />
                            <span v-if="userForm.errors.email" class="mt-1 block text-xs text-red-600">{{ userForm.errors.email }}</span>
                            <span class="mt-1 block text-xs text-muted-foreground">Mudar o email obriga a nova verificação.</span>
                        </label>
                    </div>
                    <Button
                        type="submit"
                        :disabled="userForm.processing || !userForm.isDirty"
                    >
                        Guardar alterações
                    </Button>
                </form>
            </div>

            <div class="space-y-3 border-t border-border pt-3">
                <h3 class="text-xs font-semibold uppercase tracking-wider text-muted-foreground">Ações administrativas</h3>

                <div class="flex flex-wrap gap-2">
                    <Button variant="outline" size="sm"
                        v-if="!account.owner.verified"
                        type="button"
                        @click="post('/verify-email')"
                    >
                        Verificar email
                    </Button>
                    <Dialog v-if="!account.is_internal_demo" v-model:open="resetPasswordDialogOpen">
                        <DialogTrigger as-child>
                            <Button variant="outline" size="sm" type="button">
                                Repor palavra-passe
                            </Button>
                        </DialogTrigger>
                        <DialogContent>
                            <DialogHeader class="space-y-3">
                                <DialogTitle>Repor palavra-passe</DialogTitle>
                                <DialogDescription>
                                    Será enviado um link de redefinição de palavra-passe para {{ account.owner.email }}.
                                </DialogDescription>
                                <DialogDescription v-if="!account.owner.active">
                                    Este utilizador está desativado — repor a palavra-passe não reativa o acesso.
                                </DialogDescription>
                            </DialogHeader>
                            <DialogFooter class="gap-2">
                                <DialogClose as-child>
                                    <Button variant="secondary">Cancelar</Button>
                                </DialogClose>
                                <Button :disabled="resetPasswordForm.processing" @click="requestPasswordReset">Enviar link</Button>
                            </DialogFooter>
                        </DialogContent>
                    </Dialog>
                    <Dialog v-if="!account.is_internal_demo" v-model:open="temporaryPasswordDialogOpen">
                        <DialogTrigger as-child>
                            <Button variant="outline" size="sm" type="button">
                                Gerar palavra-passe temporária
                            </Button>
                        </DialogTrigger>
                        <DialogContent>
                            <DialogHeader class="space-y-3">
                                <DialogTitle>Gerar palavra-passe temporária</DialogTitle>
                                <DialogDescription>
                                    Será gerada uma nova palavra-passe para {{ account.owner.email }} e mostrada uma única vez. A palavra-passe atual deixará de funcionar.
                                </DialogDescription>
                            </DialogHeader>
                            <DialogFooter class="gap-2">
                                <DialogClose as-child>
                                    <Button variant="secondary">Cancelar</Button>
                                </DialogClose>
                                <Button :disabled="temporaryPasswordForm.processing" @click="generateTemporaryPassword">Gerar</Button>
                            </DialogFooter>
                        </DialogContent>
                    </Dialog>
                    <Button v-if="!account.is_internal_demo" variant="outline" size="sm" type="button" @click="post('/toggle-admin')">
                        {{ account.owner.is_platform_admin ? 'Revogar admin da plataforma' : 'Tornar admin da plataforma' }}
                    </Button>
                    <Dialog
                        v-if="!account.owner.is_platform_admin && account.owner.active && page.props.auth.is_support_technician"
                        v-model:open="supportAccessDialogOpen"
                    >
                        <DialogTrigger as-child>
                            <Button variant="outline" size="sm"
                                type="button"
                                title="Acesso técnico autorizado com o contexto deste utilizador."
                            >
                                Iniciar acesso técnico
                            </Button>
                        </DialogTrigger>
                        <DialogContent>
                            <DialogHeader class="space-y-3">
                                <DialogTitle>Iniciar acesso técnico</DialogTitle>
                                <DialogDescription>
                                    Vai aceder à aplicação com o contexto de {{ account.owner.email }}. Indique a categoria obrigatória; a referência e a nota são opcionais.
                                </DialogDescription>
                            </DialogHeader>
                            <div class="space-y-3">
                                <label class="block text-sm">
                                    <span class="mb-1 block font-medium">Categoria</span>
                                    <select
                                        v-model="supportAccessForm.category"
                                        required
                                        class="w-full rounded-md border border-border bg-background px-3 py-2"
                                    >
                                        <option value="" disabled>Selecionar categoria</option>
                                        <option value="technical_assistance">Assistência técnica</option>
                                        <option value="diagnosis">Diagnóstico</option>
                                        <option value="maintenance">Manutenção</option>
                                        <option value="security">Segurança</option>
                                        <option value="incident">Incidente</option>
                                        <option value="technical_verification">Verificação técnica</option>
                                        <option value="other">Outro</option>
                                    </select>
                                    <span v-if="supportAccessForm.errors.category" class="mt-1 block text-xs text-red-600">
                                        {{ supportAccessForm.errors.category }}
                                    </span>
                                </label>
                                <label class="block text-sm">
                                    <span class="mb-1 block font-medium">Referência do pedido (opcional)</span>
                                    <input
                                        v-model="supportAccessForm.ticket_reference"
                                        type="text"
                                        maxlength="100"
                                        class="w-full rounded-md border border-border bg-background px-3 py-2"
                                    />
                                    <span v-if="supportAccessForm.errors.ticket_reference" class="mt-1 block text-xs text-red-600">
                                        {{ supportAccessForm.errors.ticket_reference }}
                                    </span>
                                </label>
                                <label class="block text-sm">
                                    <span class="mb-1 block font-medium">Nota (opcional)</span>
                                    <textarea
                                        v-model="supportAccessForm.note"
                                        maxlength="500"
                                        rows="3"
                                        class="w-full rounded-md border border-border bg-background px-3 py-2"
                                    />
                                    <span v-if="supportAccessForm.errors.note" class="mt-1 block text-xs text-red-600">
                                        {{ supportAccessForm.errors.note }}
                                    </span>
                                </label>
                            </div>
                            <DialogFooter class="gap-2">
                                <DialogClose as-child>
                                    <Button variant="secondary">Cancelar</Button>
                                </DialogClose>
                                <Button :disabled="supportAccessForm.processing || supportAccessForm.category === ''" @click="startSupportAccess">
                                    Iniciar acesso
                                </Button>
                            </DialogFooter>
                        </DialogContent>
                    </Dialog>

                    <Button variant="destructive-soft" size="sm"
                        v-if="account.owner.active"
                        type="button"
                        :disabled="account.deactivation_refusal !== null"
                        :title="account.deactivation_refusal ?? 'Impede o acesso desta pessoa, sem tocar na subscrição da organização.'"
                        @click="post('/deactivate')"
                    >
                        Desativar utilizador
                    </Button>
                    <Button variant="outline" size="sm"
                        v-else
                        type="button"
                        @click="post('/activate')"
                    >
                        Reativar utilizador
                    </Button>
                </div>

                <p v-if="account.deactivation_refusal" class="text-xs text-muted-foreground">{{ account.deactivation_refusal }}</p>
            </div>
        </section>

        <!-- Membros (só institucional — uma organização pessoal tem sempre um único membro) -->
        <section v-if="account.type === 'institutional'" class="space-y-3 rounded-lg border border-border p-4">
            <h2 class="text-sm font-medium">Membros ({{ account.members.length }})</h2>

            <ul class="divide-y divide-border overflow-hidden rounded-lg border border-border">
                <li v-for="member in account.members" :key="member.email" class="flex items-center justify-between gap-3 px-3 py-2 text-sm">
                    <div class="min-w-0">
                        <div class="truncate font-medium">{{ member.name }}</div>
                        <div class="truncate text-xs text-muted-foreground">{{ member.email }}</div>
                    </div>
                    <div class="flex shrink-0 items-center gap-1.5">
                        <span
                            v-if="!member.active"
                            class="rounded-full bg-red-100 px-2 py-0.5 text-xs text-red-800 dark:bg-red-950 dark:text-red-300"
                        >
                            desativado
                        </span>
                        <span
                            class="rounded-full px-2 py-0.5 text-xs"
                            :class="member.is_owner ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground'"
                        >
                            {{ member.is_owner ? 'Responsável' : 'Membro' }}
                        </span>
                    </div>
                </li>
            </ul>

            <p v-if="memberRefusal" class="text-xs text-red-600">{{ memberRefusal }}</p>

            <form class="flex items-end gap-2" @submit.prevent="addMember">
                <label class="block flex-1 text-sm">
                    <span class="mb-1 block font-medium">Adicionar membro existente</span>
                    <input
                        v-model="memberForm.email"
                        type="email"
                        placeholder="Ex.: email@escola.pt"
                        class="w-full rounded-md border border-border bg-background px-3 py-2"
                    />
                    <span v-if="memberForm.errors.email" class="mt-1 block text-xs text-red-600">{{ memberForm.errors.email }}</span>
                </label>
                <Button variant="outline"
                    type="submit"
                    :disabled="memberForm.processing || memberForm.email === ''"
                >
                    Adicionar
                </Button>
            </form>
            <p class="text-xs text-muted-foreground">
                Tem de já ter conta no Lapispro. Continua também na sua própria organização pessoal, se tiver uma.
            </p>
        </section>

        <!-- Subscrição -->
        <section class="space-y-3 rounded-lg border border-border p-4">
            <div class="flex items-center justify-between">
                <h2 class="text-sm font-medium">Subscrição</h2>
                <span
                    v-if="account.status"
                    class="rounded-full px-2 py-0.5 text-xs"
                    :class="
                        account.status === 'active'
                            ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300'
                            : account.status === 'suspended'
                              ? 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300'
                              : 'bg-muted text-muted-foreground'
                    "
                >
                    {{ account.status }}
                </span>
            </div>
            <div class="text-sm">
                Plano atual: <span class="font-medium">{{ account.plan ?? 'sem subscrição' }}</span>
                <!--
                    A versão contratada, quando existe. Não é decoração: desde
                    a ADR-0008 duas contas no «Pro» podem estar em ofertas
                    diferentes, e é isto que permite responder «v1 ou v2?» sem
                    abrir a base de dados. Leitura apenas — mudar de versão é um
                    ato deliberado e não se faz a partir de uma etiqueta.
                -->
                <span v-if="account.plan_version !== null" class="ml-1 rounded bg-muted px-1.5 py-0.5 font-mono text-xs text-muted-foreground">
                    v{{ account.plan_version }}
                </span>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs text-muted-foreground">Mudar plano:</span>
                <button
                    v-for="plan in plans"
                    :key="plan.key"
                    type="button"
                    class="rounded-md border px-3 py-1.5 text-sm"
                    :class="plan.key === account.plan_key ? 'border-primary bg-primary/10 text-primary' : 'border-border hover:bg-muted/40'"
                    @click="post('/plan', { plan_key: plan.key })"
                >
                    {{ plan.name }}
                </button>
            </div>
            <div class="flex gap-2">
                <Button variant="destructive-soft" size="sm"
                    v-if="account.status !== 'suspended'"
                    type="button"
                    @click="post('/suspend')"
                >
                    Suspender subscrição
                </Button>
                <Button variant="outline" size="sm"
                    v-else
                    type="button"
                    @click="post('/reactivate')"
                >
                    Reativar subscrição
                </Button>
            </div>
            <p class="text-xs text-muted-foreground">
                Desativar o utilizador (acima) retira o acesso apenas a esta pessoa. Suspender a subscrição retira o acesso ao produto a toda a
                organização.
            </p>
        </section>

        <!-- Módulos -->
        <section class="space-y-2 rounded-lg border border-border p-4">
            <h2 class="text-sm font-medium">Módulos ativos ({{ account.modules.length }})</h2>
            <div class="flex flex-wrap gap-1.5">
                <span v-for="mod in account.modules" :key="mod" class="rounded-full bg-muted px-2 py-0.5 text-xs text-muted-foreground">{{ mod }}</span>
                <span v-if="account.modules.length === 0" class="text-xs text-muted-foreground">Sem módulos.</span>
            </div>
        </section>

        <!-- Conta de teste (fixa na conta de demonstração interna) -->
        <section v-if="!account.is_internal_demo" class="space-y-3 rounded-lg border border-border p-4">
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="text-sm font-medium">Natureza da conta</h2>
                <span
                    class="rounded-full px-2 py-0.5 text-xs"
                    :class="
                        account.is_test_account
                            ? 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300'
                            : 'bg-muted text-muted-foreground'
                    "
                >
                    {{ account.is_test_account ? 'conta de teste' : 'conta real' }}
                </span>
            </div>
            <p class="text-sm text-muted-foreground">
                Uma conta de teste existe para experimentar o produto e não teve nada prometido. A marca <strong>não</strong> altera plano,
                módulos, limites, versão do plano, acesso, retenção nem IA, e <strong>não</strong> é uma condição comercial — serve apenas
                para o pré-voo comercial saber de quem não tem de perguntar.
            </p>
            <Button type="button" variant="outline" size="sm" @click="setTestAccount(!account.is_test_account)">
                {{ account.is_test_account ? 'Deixar de ser conta de teste' : 'Marcar como conta de teste' }}
            </Button>
        </section>

        <!-- Classificação para métricas de utilização -->
        <section v-if="usage_classification && !account.is_internal_demo" class="space-y-3 rounded-lg border border-border p-4">
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="text-sm font-medium">Classificação para métricas de utilização</h2>
                <span class="rounded-full bg-muted px-2 py-0.5 text-xs text-muted-foreground">{{ classificationLabel }}</span>
                <span v-if="classificationOrigin" class="text-xs text-muted-foreground">{{ classificationOrigin }}</span>
            </div>
            <p class="text-sm text-muted-foreground">
                Serve só para o painel de utilização, é independente da «conta de teste» comercial e <strong>não</strong> altera nada na
                conta. Nada é inferido: quem decide é uma pessoa, toda a conta nova começa como utilização real, e uma conta posta por classificar não entra nela.
            </p>
            <form class="space-y-3" @submit.prevent="saveClassification">
                <fieldset class="space-y-2">
                    <legend class="sr-only">Classificação</legend>
                    <label v-for="option in usage_classification.options" :key="option.key" class="flex items-start gap-2 text-sm">
                        <input v-model="classificationForm.classification" type="radio" name="classification" :value="option.key" class="mt-1" />
                        <span>
                            <span class="font-medium">{{ option.label }}</span>
                            <span class="block text-muted-foreground">{{ option.description }}</span>
                        </span>
                    </label>
                </fieldset>
                <label class="block space-y-1 text-sm">
                    <span class="font-medium">Nota (opcional)</span>
                    <input
                        v-model="classificationForm.note"
                        type="text"
                        maxlength="500"
                        class="h-9 w-full rounded-md border border-input bg-background px-3 text-sm max-md:h-11"
                    />
                </label>
                <p v-if="classificationForm.errors.classification || classificationForm.errors.note" role="alert" class="text-sm text-red-700 dark:text-red-400">
                    {{ classificationForm.errors.classification ?? classificationForm.errors.note }}
                </p>
                <Button type="submit" variant="outline" class="max-md:min-h-11" :disabled="classificationForm.processing">Guardar classificação</Button>
            </form>
        </section>

        <!-- Condições de utilização aceites (autorização própria; nunca numa sessão de suporte) -->
        <section v-if="props.legal_acceptances" class="space-y-3 rounded-lg border border-border p-4" data-test="admin-legal-acceptances">
            <div class="flex flex-wrap items-center gap-3">
                <h2 class="text-sm font-medium">Condições de utilização aceites</h2>
                <span
                    v-if="props.legal_acceptances.required"
                    class="rounded-full px-2 py-0.5 text-xs"
                    :class="props.legal_acceptances.current ? 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300' : 'bg-muted text-muted-foreground'"
                >
                    {{ props.legal_acceptances.current ? 'versão em vigor aceite' : 'aceitação pendente' }}
                </span>
            </div>
            <ul v-if="props.legal_acceptances.acceptances.length" class="space-y-2 text-sm">
                <li v-for="acceptance in props.legal_acceptances.acceptances" :key="acceptance.ulid" class="rounded-md border border-border/70 p-3">
                    <p class="font-medium">{{ acceptance.context_label }} — {{ acceptance.accepted_at }}</p>
                    <p class="text-muted-foreground">
                        Termos {{ acceptance.terms_version }} · Declaração {{ acceptance.declaration_version }} · Acordo
                        {{ acceptance.processing_version }} · Política {{ acceptance.privacy_version }}<template v-if="acceptance.organization">
                            · {{ acceptance.organization }}</template
                        >
                    </p>
                    <p class="font-mono text-xs break-all text-muted-foreground">{{ acceptance.text_hash }}</p>
                    <p class="flex flex-wrap gap-x-3">
                        <a :href="`/admin/condicoes-aceites/${acceptance.text_hash}/terms`" target="_blank" rel="noopener" class="underline">Termos e declaração</a>
                        <a :href="`/admin/condicoes-aceites/${acceptance.text_hash}/processing`" target="_blank" rel="noopener" class="underline">Acordo</a>
                        <a :href="`/admin/condicoes-aceites/${acceptance.text_hash}/privacy`" target="_blank" rel="noopener" class="underline">Política</a>
                        <a :href="`/admin/condicoes-aceites/${acceptance.text_hash}/subprocessors`" target="_blank" rel="noopener" class="underline">Subcontratantes</a>
                    </p>
                </li>
            </ul>
            <p v-if="props.legal_acceptances.registration" class="text-sm text-muted-foreground">
                No registo: Termos {{ props.legal_acceptances.registration.terms_version }}<template v-if="props.legal_acceptances.registration.accepted_at">
                    ({{ props.legal_acceptances.registration.accepted_at }})</template
                >.
            </p>
            <p v-if="!props.legal_acceptances.acceptances.length && !props.legal_acceptances.registration" class="text-sm text-muted-foreground">
                Sem aceitações registadas.
            </p>
        </section>

        <!-- Métricas de utilização -->
        <section v-if="usage_insights.can_manage && usage_insights.owner_is_admin" class="space-y-3 rounded-lg border border-border p-4">
            <div class="flex flex-wrap items-center gap-3">
                <h2 class="text-sm font-medium">Métricas de utilização</h2>
                <span
                    class="rounded-full px-2 py-0.5 text-xs"
                    :class="usage_insights.granted ? 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300' : 'bg-muted text-muted-foreground'"
                >
                    {{ usage_insights.granted ? 'acesso concedido' : 'sem acesso' }}
                </span>
            </div>
            <p class="text-sm text-muted-foreground">
                É uma autorização própria, <strong>não</strong> incluída em ser administrador da plataforma. Dá acesso ao painel interno de
                utilização e acompanhamento; a concessão e a revogação ficam na auditoria.
            </p>
            <p v-if="usageAccessRefusal" role="alert" class="text-sm text-red-700 dark:text-red-400">{{ usageAccessRefusal }}</p>
            <Button type="button" variant="outline" class="max-md:min-h-11" @click="setUsageAccess(!usage_insights.granted)">
                {{ usage_insights.granted ? 'Revogar acesso às métricas de utilização' : 'Conceder acesso às métricas de utilização' }}
            </Button>
        </section>

        <!-- Controlo da recolha de métricas (autorização separada) -->
        <section
            v-if="collectionControl?.can_manage && collectionControl.owner_is_admin && !collectionControl.is_self"
            class="space-y-3 rounded-lg border border-border p-4"
            data-test="usage-collection-control"
        >
            <div class="flex flex-wrap items-center gap-3">
                <h2 class="text-sm font-medium">Controlo da recolha de métricas</h2>
                <span
                    class="rounded-full px-2 py-0.5 text-xs"
                    :class="collectionControl.granted ? 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-300' : 'bg-muted text-muted-foreground'"
                >
                    {{ collectionControl.granted ? 'pode ligar e desligar' : 'sem controlo' }}
                </span>
            </div>
            <p class="text-sm text-muted-foreground">
                Autorização própria, <strong>separada</strong> de ver o painel: permite ligar e desligar a recolha de métricas de
                utilização (<code>lapis:usage-collection</code>). A concessão, a revogação e cada ativação ficam na auditoria.
            </p>
            <Button type="button" variant="outline" class="max-md:min-h-11" @click="setCollectionControl(!collectionControl.granted)">
                {{ collectionControl.granted ? 'Retirar o controlo da recolha' : 'Conceder o controlo da recolha' }}
            </Button>
        </section>

        <!-- Remoção definitiva -->
        <section class="space-y-3 rounded-lg border border-red-200 p-4 dark:border-red-900">
            <h2 class="text-sm font-medium text-red-700 dark:text-red-400">Apagar definitivamente</h2>
            <p class="text-sm text-muted-foreground">
                A forma normal de impedir o acesso de um utilizador é <strong>desativá-lo</strong>: o acesso termina, mas os dados
                são preservados. A eliminação definitiva é excecional e só é possível quando não existem dados associados.
            </p>

            <div v-if="blockingEntries.length > 0" class="space-y-1">
                <p class="text-sm">Esta conta tem dados associados:</p>
                <ul class="list-inside list-disc text-sm text-muted-foreground">
                    <li v-for="[label, total] in blockingEntries" :key="label">{{ label }}: {{ total }}</li>
                </ul>
            </div>

            <Button variant="destructive-soft" size="sm"
                type="button"
                :disabled="!canDelete"
                @click="destroy"
            >
                Apagar conta
            </Button>
        </section>
    </div>
</template>
