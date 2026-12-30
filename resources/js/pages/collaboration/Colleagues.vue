<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import CollaborationAbuseReport from '@/components/collaboration/CollaborationAbuseReport.vue';
import CollaborationSections from '@/components/collaboration/CollaborationSections.vue';
import ColleagueDiscoverySettings from '@/components/collaboration/ColleagueDiscoverySettings.vue';
import ColleagueNameSearch from '@/components/collaboration/ColleagueNameSearch.vue';
import PersonalCollaborationDataNotice from '@/components/collaboration/PersonalCollaborationDataNotice.vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { shortDate } from '@/lib/collaborationRequests';

/**
 * «Colegas» — a colaboração direta entre contas pessoais (docs/colaboracao-entre-contas-pessoais.md).
 * Convites recebidos e enviados, as relações em vigor, os bloqueios e as preferências; e, quando
 * está disponível, procurar um colega pelo nome e autorizar (ou não) ser encontrado assim.
 *
 * SEM ENUMERAÇÃO: convidar responde sempre o mesmo, exista ou não uma conta com o endereço.
 * Uma recusa nunca se mostra a quem convidou (o convite fica «sem resposta» e expira).
 *
 * Quem pode convidar e iniciar pedidos diretos (Pro) decide-o o servidor (`canInvite`); uma
 * conta Base aceita convites, recebe, responde e propõe alternativas.
 */
type Relationship = {
    ulid: string;
    name: string;
    since: string;
    closed_account: boolean;
    shared_institutions: { ulid: string; name: string }[];
};

export type Props = {
    /** A frase de minimização (`PersonalCollaboration::DATA_NOTICE`). */
    dataNotice: string;
    canInvite: boolean;
    canAccept: boolean;
    verified: boolean;
    institution: { name: string } | null;
    received: {
        ulid: string;
        inviter: string;
        introduction: string | null;
        expires_on: string;
    }[];
    sent: {
        ulid: string;
        channel: 'email' | 'code';
        label: string;
        status_label: string;
        expires_on: string;
        can_revoke: boolean;
    }[];
    relationships: Relationship[];
    blocks: { ulid: string; name: string }[];
    settings: { email_notices: boolean; accepts_invitations: boolean };
    limits: {
        invitation_days: number;
        invitations_per_day: number;
        pending_invitations: number;
        repeat_after_days: number;
        introduction_max: number;
    };
    createdCode: string | null;
    /** Procurar pelo nome (secção 16): só vem com a pesquisa disponível nesta instalação. */
    nameSearch?: {
        name: string;
        findable: boolean;
        professional_info: string | null;
        professional_info_max: number;
        min_letters: number;
        hint_key: string;
    };
    // A partilha de materiais entre contas está ligada: o separador «Materiais», com a contagem.
    materialSharing?: { awaiting: number };
};

const props = defineProps<Props>();

const invite = useForm({ email: '', introduction: '' });
const code = useForm({ introduction: '' });
const redeem = useForm({ code: '' });
const settings = useForm({
    email_notices: props.settings.email_notices,
    accepts_invitations: props.settings.accepts_invitations,
});
const copied = ref(false);

// A sugestão para ligar «Ser encontrado pelo nome»: aparece até a pessoa a dispensar (neste
// dispositivo) ou ligar a preferência.
function readHintDismissed(): boolean {
    try {
        return (
            window.localStorage.getItem(props.nameSearch?.hint_key ?? '') !==
            null
        );
    } catch {
        return false;
    }
}

const hintDismissed = ref(readHintDismissed());
const showHint = computed(
    () =>
        props.nameSearch !== undefined &&
        !props.nameSearch.findable &&
        !hintDismissed.value,
);

function dismissHint(): void {
    hintDismissed.value = true;

    try {
        window.localStorage.setItem(props.nameSearch?.hint_key ?? '', '1');
    } catch {
        // Sem armazenamento local, dispensa-se só até sair da página.
    }
}

function sendInvite(): void {
    invite.post('/colaboracao/colegas/convites', {
        preserveScroll: true,
        onSuccess: () => invite.reset(),
    });
}

function createCode(): void {
    code.post('/colaboracao/colegas/convites/codigo', {
        preserveScroll: true,
        onSuccess: () => code.reset(),
    });
}

function redeemCode(): void {
    redeem.post('/colaboracao/colegas/convites/resgatar', {
        preserveScroll: true,
        onSuccess: () => redeem.reset(),
    });
}

function respond(ulid: string, response: 'accept' | 'decline' | 'block'): void {
    if (
        response === 'block' &&
        !window.confirm(
            'Recusar o convite e bloquear esta pessoa? Os convites dela deixam de lhe aparecer, sem aviso.',
        )
    ) {
        return;
    }

    router.post(
        `/colaboracao/colegas/convites/${ulid}/resposta`,
        { response },
        { preserveScroll: true },
    );
}

function revoke(ulid: string): void {
    router.post(
        `/colaboracao/colegas/convites/${ulid}/revogar`,
        {},
        { preserveScroll: true },
    );
}

function end(relationship: Relationship): void {
    if (
        !window.confirm(
            `Terminar a colaboração com ${relationship.name}? Deixam de poder trocar pedidos novos; os pedidos que já existem ficam como história.`,
        )
    ) {
        return;
    }

    router.post(
        `/colaboracao/colegas/${relationship.ulid}/terminar`,
        {},
        { preserveScroll: true },
    );
}

function block(relationship: Relationship): void {
    if (
        !window.confirm(
            `Bloquear ${relationship.name}? A colaboração termina e os convites desta pessoa deixam de lhe aparecer, sem aviso.`,
        )
    ) {
        return;
    }

    router.post(
        `/colaboracao/colegas/${relationship.ulid}/bloquear`,
        {},
        { preserveScroll: true },
    );
}

function unblock(ulid: string): void {
    router.post(
        `/colaboracao/colegas/bloqueios/${ulid}/retirar`,
        {},
        { preserveScroll: true },
    );
}

function saveSettings(): void {
    settings.post('/colaboracao/colegas/preferencias', {
        preserveScroll: true,
    });
}

async function copyCode(): Promise<void> {
    try {
        await navigator.clipboard.writeText(props.createdCode ?? '');
        copied.value = true;
    } catch {
        copied.value = false;
    }
}
</script>

<template>
    <Head title="Colaboração" />

    <div class="mx-auto w-full max-w-3xl space-y-4 p-4">
        <PageHeader
            title="Colaboração"
            description="Colegas com quem colabora diretamente, cada um a partir da sua conta pessoal."
        />

        <CollaborationSections current="colleagues" :materials="materialSharing?.awaiting ?? null" />

        <PersonalCollaborationDataNotice :text="dataNotice" />

        <p
            v-if="institution"
            class="rounded-md border border-blue-300 bg-blue-50 px-3 py-2 text-sm text-blue-950 dark:border-blue-800 dark:bg-blue-950 dark:text-blue-100"
            role="note"
            data-testid="institution-preference"
        >
            Está a trabalhar em «{{ institution.name }}». Para o trabalho dessa
            escola, prefira os pedidos da instituição, em «Pedidos»: têm
            equipas, responsabilidades e o enquadramento da escola. A
            colaboração entre contas pessoais é a partir da sua conta pessoal,
            sobre o trabalho que tem nela.
        </p>

        <p
            v-if="!verified"
            class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-950 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100"
            data-testid="unverified"
        >
            Confirme o seu endereço de email para convidar ou aceitar convites.
        </p>

        <section
            v-if="createdCode"
            class="space-y-2 rounded-lg border border-emerald-300 bg-emerald-50 p-3 text-emerald-950 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-100"
            data-testid="created-code"
        >
            <h2 class="text-sm font-medium">Código do convite</h2>
            <p class="font-mono text-xl font-semibold tracking-wider">
                {{ createdCode }}
            </p>
            <p class="text-xs">
                Entregue-o à pessoa que quer convidar, por uma via sua. Só o vê
                agora. É válido {{ limits.invitation_days }} dias.
            </p>
            <Button
                type="button"
                variant="outline"
                class="min-h-11"
                @click="copyCode"
                >{{ copied ? 'Copiado' : 'Copiar o código' }}</Button
            >
        </section>

        <section
            v-if="received.length > 0"
            class="space-y-2"
            data-testid="received-invitations"
        >
            <h2 class="text-sm font-medium">Convites recebidos</h2>
            <ul class="space-y-2">
                <li
                    v-for="invitation in received"
                    :key="invitation.ulid"
                    class="space-y-2 rounded-lg border border-amber-400 p-3 dark:border-amber-700"
                    data-testid="received-invitation"
                >
                    <p class="text-sm">
                        <span class="font-medium">{{
                            invitation.inviter
                        }}</span>
                        convida-o a colaborar.
                    </p>
                    <p
                        v-if="invitation.introduction"
                        class="text-sm text-muted-foreground"
                    >
                        «{{ invitation.introduction }}»
                    </p>
                    <p class="text-xs text-muted-foreground">
                        Válido até {{ shortDate(invitation.expires_on) }}.
                        Aceitar não dá acesso às turmas, aos alunos nem aos
                        registos de nenhum dos dois.
                    </p>
                    <div v-if="canAccept" class="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            class="min-h-11"
                            data-testid="invitation-accept"
                            @click="respond(invitation.ulid, 'accept')"
                            >Aceitar</Button
                        >
                        <Button
                            type="button"
                            variant="outline"
                            class="min-h-11"
                            data-testid="invitation-decline"
                            @click="respond(invitation.ulid, 'decline')"
                            >Recusar</Button
                        >
                        <Button
                            type="button"
                            variant="ghost"
                            class="min-h-11"
                            data-testid="invitation-block"
                            @click="respond(invitation.ulid, 'block')"
                            >Recusar e bloquear</Button
                        >
                    </div>
                    <CollaborationAbuseReport
                        :endpoint="`/colaboracao/colegas/convites/${invitation.ulid}/denunciar`"
                        subject="invitation"
                    />
                </li>
            </ul>
        </section>

        <section class="space-y-2" data-testid="relationships">
            <h2 class="text-sm font-medium">Colegas com quem colabora</h2>
            <p
                v-if="relationships.length === 0"
                class="text-sm text-muted-foreground"
            >
                Ainda não colabora diretamente com ninguém. Uma relação começa
                com um convite aceite.
            </p>
            <ul v-else class="space-y-2">
                <li
                    v-for="relationship in relationships"
                    :key="relationship.ulid"
                    class="space-y-2 rounded-lg border border-border p-3"
                    data-testid="relationship"
                >
                    <p class="text-sm">
                        <span class="font-medium">{{ relationship.name }}</span>
                        <span class="text-muted-foreground">
                            · desde {{ shortDate(relationship.since) }}</span
                        >
                    </p>
                    <p
                        v-if="relationship.shared_institutions.length > 0"
                        class="text-xs text-blue-900 dark:text-blue-200"
                        data-testid="relationship-shared-institution"
                    >
                        Também são colegas em
                        {{
                            relationship.shared_institutions
                                .map((organization) => `«${organization.name}»`)
                                .join(', ')
                        }}: para o trabalho dessa escola, prefira os pedidos da
                        instituição.
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-if="canInvite && !relationship.closed_account"
                            as-child
                            class="min-h-11"
                        >
                            <Link
                                :href="`/colaboracao/diretos/novo?colega=${relationship.ulid}`"
                                data-testid="relationship-new-request"
                                >Novo pedido</Link
                            >
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            class="min-h-11"
                            data-testid="relationship-end"
                            @click="end(relationship)"
                            >Terminar</Button
                        >
                        <Button
                            type="button"
                            variant="ghost"
                            class="min-h-11"
                            data-testid="relationship-block"
                            @click="block(relationship)"
                            >Bloquear</Button
                        >
                    </div>
                </li>
            </ul>
        </section>

        <section
            v-if="canAccept"
            class="space-y-2 rounded-lg border border-border p-3"
            data-testid="redeem-code"
        >
            <h2 class="text-sm font-medium">Recebeu um código de convite?</h2>
            <form
                class="flex flex-wrap items-end gap-2"
                @submit.prevent="redeemCode"
            >
                <div class="grid gap-1">
                    <Label for="redeem-code">Código</Label>
                    <input
                        id="redeem-code"
                        v-model="redeem.code"
                        type="text"
                        maxlength="40"
                        autocomplete="off"
                        required
                        class="h-11 w-56 rounded-md border border-border bg-transparent px-3 font-mono text-sm uppercase"
                        data-testid="redeem-input"
                    />
                </div>
                <Button
                    type="submit"
                    class="min-h-11"
                    :disabled="redeem.processing"
                    data-testid="redeem-submit"
                    >Aceitar o convite</Button
                >
            </form>
            <InputError :message="redeem.errors.code" />
        </section>

        <div
            v-if="showHint"
            class="flex flex-wrap items-center justify-between gap-2 text-sm text-muted-foreground"
            data-testid="discovery-hint"
        >
            <p>
                Quer que os colegas o encontrem pelo nome? Pode permiti-lo em
                <a
                    href="#encontrar-me"
                    class="font-medium text-foreground underline"
                    >Ser encontrado pelo nome</a
                >.
            </p>
            <Button
                type="button"
                variant="ghost"
                class="min-h-11"
                data-testid="discovery-hint-dismiss"
                @click="dismissHint"
                >Dispensar</Button
            >
        </div>

        <ColleagueNameSearch
            v-if="nameSearch && canInvite"
            :min-letters="nameSearch.min_letters"
            :introduction-max="limits.introduction_max"
            :data-notice="dataNotice"
        />

        <section
            v-if="canInvite"
            class="space-y-3 rounded-lg border border-border p-3"
            data-testid="invite"
        >
            <h2 class="text-sm font-medium">
                {{
                    nameSearch
                        ? 'Convidar por email ou com um código'
                        : 'Convidar um colega'
                }}
            </h2>
            <form class="space-y-3" @submit.prevent="sendInvite">
                <div class="grid gap-1">
                    <Label for="invite-email">Endereço de email</Label>
                    <input
                        id="invite-email"
                        v-model="invite.email"
                        type="email"
                        maxlength="255"
                        required
                        autocomplete="off"
                        class="h-11 rounded-md border border-border bg-transparent px-3 text-sm"
                        data-testid="invite-email"
                    />
                    <InputError :message="invite.errors.email" />
                </div>
                <div class="grid gap-1">
                    <Label for="invite-introduction"
                        >Apresentação (opcional, sem ligações)</Label
                    >
                    <input
                        id="invite-introduction"
                        v-model="invite.introduction"
                        type="text"
                        :maxlength="limits.introduction_max"
                        placeholder="Por exemplo: Sou a professora de Português do 7.º B."
                        class="h-11 rounded-md border border-border bg-transparent px-3 text-sm"
                        data-testid="invite-introduction"
                    />
                    <InputError :message="invite.errors.introduction" />
                </div>
                <p
                    class="text-xs text-muted-foreground"
                    data-testid="invite-data-notice"
                >
                    {{ dataNotice }}
                </p>
                <div class="flex flex-wrap gap-2">
                    <Button
                        type="submit"
                        class="min-h-11"
                        :disabled="invite.processing"
                        data-testid="invite-submit"
                        >Enviar convite</Button
                    >
                    <Button
                        type="button"
                        variant="outline"
                        class="min-h-11"
                        :disabled="code.processing"
                        data-testid="invite-code"
                        @click="createCode"
                        >Criar um código de convite</Button
                    >
                </div>
            </form>
            <p class="text-xs text-muted-foreground">
                O convite aparece na entrada «Colaboração» da pessoa, se tiver
                conta com esse endereço e aceitar convites; a aplicação não lhe
                diz se tem. Pode também criar um código e entregá-lo por outra
                via. Cada convite é válido
                {{ limits.invitation_days }} dias; pode enviar até
                {{ limits.invitations_per_day }} por dia e ter
                {{ limits.pending_invitations }} à espera de resposta, e só
                repetir um convite ao mesmo endereço
                {{ limits.repeat_after_days }} dias depois de o anterior
                expirar.
            </p>
        </section>
        <p
            v-else
            class="text-xs text-muted-foreground"
            data-testid="invite-unavailable"
        >
            O plano da sua conta pessoal permite aceitar convites, receber e
            responder a pedidos — e propor alternativas. Convidar e iniciar
            pedidos diretos faz parte do plano Pro.
        </p>

        <section
            v-if="sent.length > 0"
            class="space-y-2"
            data-testid="sent-invitations"
        >
            <h2 class="text-sm font-medium">Convites enviados</h2>
            <ul class="divide-y divide-border rounded-lg border border-border">
                <li
                    v-for="invitation in sent"
                    :key="invitation.ulid"
                    class="flex flex-wrap items-center justify-between gap-2 p-3 text-sm"
                    data-testid="sent-invitation"
                >
                    <span>
                        {{ invitation.label }}
                        <span class="text-muted-foreground">
                            · {{ invitation.status_label }} · válido até
                            {{ shortDate(invitation.expires_on) }}</span
                        >
                    </span>
                    <Button
                        v-if="invitation.can_revoke"
                        type="button"
                        variant="ghost"
                        class="min-h-11"
                        data-testid="invitation-revoke"
                        @click="revoke(invitation.ulid)"
                        >Revogar</Button
                    >
                </li>
            </ul>
        </section>

        <section
            v-if="blocks.length > 0"
            class="space-y-2"
            data-testid="blocks"
        >
            <h2 class="text-sm font-medium">Pessoas bloqueadas</h2>
            <ul class="divide-y divide-border rounded-lg border border-border">
                <li
                    v-for="entry in blocks"
                    :key="entry.ulid"
                    class="flex flex-wrap items-center justify-between gap-2 p-3 text-sm"
                >
                    {{ entry.name }}
                    <Button
                        type="button"
                        variant="ghost"
                        class="min-h-11"
                        @click="unblock(entry.ulid)"
                        >Retirar o bloqueio</Button
                    >
                </li>
            </ul>
        </section>

        <section
            class="space-y-2 rounded-lg border border-border p-3"
            data-testid="settings"
        >
            <h2 class="text-sm font-medium">Preferências</h2>
            <form class="space-y-2" @submit.prevent="saveSettings">
                <label class="flex min-h-11 items-center gap-3 text-sm">
                    <input
                        v-model="settings.email_notices"
                        type="checkbox"
                        class="size-5"
                        data-testid="setting-email"
                    />
                    Avisar-me por email quando tiver um convite, um pedido ou
                    uma resposta (o email nunca leva o conteúdo).
                </label>
                <label class="flex min-h-11 items-center gap-3 text-sm">
                    <input
                        v-model="settings.accepts_invitations"
                        type="checkbox"
                        class="size-5"
                        data-testid="setting-invitations"
                    />
                    <span
                        >Receber convites de colaboração<template
                            v-if="materialSharing"
                        >
                            e partilhas de materiais</template
                        >.</span
                    >
                </label>
                <Button
                    type="submit"
                    variant="outline"
                    class="min-h-11"
                    :disabled="settings.processing"
                    data-testid="settings-submit"
                    >Guardar preferências</Button
                >
            </form>
        </section>

        <ColleagueDiscoverySettings
            v-if="nameSearch"
            :name="nameSearch.name"
            :findable="nameSearch.findable"
            :professional-info="nameSearch.professional_info"
            :professional-info-max="nameSearch.professional_info_max"
            :accepts-invitations="props.settings.accepts_invitations"
        />
    </div>
</template>
