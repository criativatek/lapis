<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';

/**
 * Admin > Áreas experimentais — os pedidos de acesso.
 *
 * Por omissão mostra os PENDENTES: é o que falta fazer. Aprovar concede a área até ao fim comum
 * da experimentação (pelo caminho único das concessões, sem tocar no plano nem no período
 * experimental do Pro); «Recusar» e «Encerrar sem decisão» só fecham o pedido, e o professor vê a
 * diferença (não aprovado / encerrado sem decisão). Não se chama «Anular»: esse é o rótulo do padrão
 * de desfazer (docs/usabilidade.md §8). «Aprovar todos os pendentes» é a passagem à ativação
 * autónoma (Fase 2), por isso é uma ação secundária. Os pedidos não têm texto livre.
 */

type Row = {
    ulid: string;
    organizationUlid: string | null;
    organizationName: string | null;
    ownerEmail: string | null;
    areaName: string;
    status: 'pending' | 'approved' | 'declined' | 'cancelled' | 'withdrawn';
    statusLabel: string;
    /** Pendente e com a área aberta: aprovar é possível (fechada, o servidor recusaria). */
    canApprove: boolean;
    /**
     * Pendente, com a área aberta, que o servidor recusaria aprovar: é a conta do próprio operador,
     * ou as condições mudaram desde o pedido. Os outros casos recusam-se com mensagem ao aprovar.
     */
    approvalBlock: 'own_account' | 'conditions_changed' | null;
    /** O modo da área do pedido: em `self_service` o professor ativa em vez de confirmar. */
    areaActivation: 'off' | 'request' | 'self_service';
    /** Aprovado pela ativação do próprio professor, sem decisão da plataforma. */
    closedBySelfActivation: boolean;
    createdAt: string;
    decidedAt: string | null;
    deciderName: string | null;
    /**
     * Recusado e por levantar: impede a ativação pelo próprio professor até ser levantado aqui. O
     * pedido continua recusado; ficam a data e quem levantou.
     */
    canLiftDecline: boolean;
    /** Quantas recusas desta conta e área impedem hoje a ativação: «Levantar» levanta-as todas. */
    declinesToLift: number;
    declineLiftedAt: string | null;
    declineLifterName: string | null;
    grantExpiresAt: string | null;
};

type Area = {
    key: string;
    name: string;
    activation: 'off' | 'request' | 'self_service';
    /** O estado real de abertura, calculado no servidor (ExperimentalArea::isOpen()). */
    isOpen: boolean;
    /** Com um modo ligado e a área fechada: porquê. */
    closedReason: 'ended' | 'no_end_date' | 'legal_text' | null;
    endsOn: string | null;
    pending: number;
    /** O último pedido pendente à vista: «Aprovar todos» só aprova até esse. */
    lastPendingUlid: string | null;
};

const props = defineProps<{
    requests: {
        data: Row[];
        links: { url: string | null; label: string; active: boolean }[];
        total: number;
    };
    filters: { status: string };
    statuses: { value: string; label: string }[];
    areas: Area[];
}>();

const page = usePage();
const errors = computed(
    () => page.props.errors as Record<string, string> | undefined,
);
const status = ref(props.filters.status);
const busy = ref(false);

const activationLabels: Record<Area['activation'], string> = {
    off: 'Desligada',
    request: 'Pedidos abertos',
    self_service: 'Ativação pelo próprio',
};

const statusClasses: Record<Row['status'], string> = {
    pending:
        'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300',
    approved:
        'bg-green-100 text-green-800 dark:bg-green-950 dark:text-green-300',
    declined: 'bg-muted text-muted-foreground',
    cancelled: 'bg-muted text-muted-foreground',
    withdrawn: 'bg-muted text-muted-foreground',
};

/** Porque não se aprova um pendente com a área aberta; em `self_service` o professor ativa. */
function approvalBlockNote(row: Row): string {
    if (row.approvalBlock === 'own_account') {
        return 'É o pedido da sua própria conta: tem de ser aprovado por outra pessoa da plataforma.';
    }

    return row.areaActivation === 'self_service'
        ? 'As condições mudaram desde o pedido: já não se aprova daqui, mas o professor pode ativar a área, aceitando as condições atuais.'
        : 'As condições mudaram desde o pedido: o professor tem de aceitar a versão atual antes da aprovação.';
}

/**
 * Quem fechou um pedido: a plataforma decide; um retirado foi o próprio professor, e um aprovado sem
 * decisão da plataforma fechou-o a ativação do professor.
 */
function deciderLabel(row: Row): string {
    if (row.status === 'withdrawn') {
        return 'pelo professor';
    }

    if (row.closedBySelfActivation) {
        return 'fechado pela ativação do professor';
    }

    return row.deciderName ?? '—';
}

const closedLabels: Record<NonNullable<Area['closedReason']>, string> = {
    ended: 'Fechada: a experimentação terminou',
    no_end_date: 'Fechada: falta a data de fim',
    legal_text: 'Fechada: falta a versão legal em vigor',
};

/** O estado da área no resumo: segue a abertura real, não só o modo configurado. */
function activationLabel(area: Area): string {
    // O fim vem primeiro, como no servidor: desligada depois da data, a experimentação terminou.
    if (area.closedReason === 'ended') {
        return closedLabels.ended;
    }

    if (area.activation === 'off') {
        return activationLabels.off;
    }

    if (!area.isOpen) {
        return area.closedReason ? closedLabels[area.closedReason] : 'Fechada';
    }

    return activationLabels[area.activation];
}

function filter(): void {
    router.get(
        '/admin/experimental-access',
        { status: status.value },
        { preserveState: true, replace: true },
    );
}

function decide(
    row: Row,
    action: 'approve' | 'decline' | 'cancel' | 'lift-decline',
): void {
    const questions = {
        approve: `Aprovar o pedido de ${row.organizationName ?? 'esta conta'}? A área fica disponível até ao fim da experimentação.`,
        decline: `Recusar o pedido de ${row.organizationName ?? 'esta conta'}? O professor vê que o pedido não foi aprovado e pode perguntar porquê. Com a ativação autónoma, a recusa impede-o de ativar a área até ser levantada aqui.`,
        'lift-decline':
            row.declinesToLift > 1
                ? `Levantar as ${row.declinesToLift} recusas por levantar de ${row.organizationName ?? 'esta conta'}? Os pedidos continuam recusados, mas o professor volta a poder aderir à área, aceitando as condições em vigor.`
                : `Levantar a recusa do pedido de ${row.organizationName ?? 'esta conta'}? O pedido continua recusado, mas o professor volta a poder aderir à área, aceitando as condições em vigor.`,
        cancel: `Encerrar sem decisão o pedido de ${row.organizationName ?? 'esta conta'}? Serve para um engano, um pedido repetido ou um que deixou de fazer sentido. O professor vê «encerrado sem decisão» e só pode voltar a pedir enquanto os pedidos estiverem abertos.`,
    };

    if (!confirm(questions[action])) {
        return;
    }

    router.post(
        `/admin/experimental-access/${row.ulid}/${action}`,
        // Levantar: quantas o ecrã mostrou, a própria incluída (o servidor confirma).
        action === 'lift-decline' ? { expected: row.declinesToLift } : {},
        {
            preserveScroll: true,
            onStart: () => (busy.value = true),
            onFinish: () => (busy.value = false),
        },
    );
}

function approvePending(area: Area): void {
    if (
        !confirm(
            `Aprovar os ${area.pending} pedidos pendentes de ${area.name}? Cada conta que ainda possa aderir recebe a área até ao fim da experimentação.`,
        )
    ) {
        return;
    }

    router.post(
        '/admin/experimental-access/approve-pending',
        { area: area.key, up_to: area.lastPendingUlid },
        {
            preserveScroll: true,
            onStart: () => (busy.value = true),
            onFinish: () => (busy.value = false),
        },
    );
}

function decodeLabel(label: string): string {
    return label.replace(/&laquo;/g, '«').replace(/&raquo;/g, '»');
}
</script>

<template>
    <Head title="Áreas experimentais — Backoffice" />

    <div class="space-y-6 p-6">
        <div>
            <h1 class="text-xl font-semibold tracking-tight">
                Áreas experimentais
            </h1>
            <p class="text-sm text-muted-foreground">
                Pedidos de acesso. Aprovar concede a área até ao fim da
                experimentação, sem mexer no plano.
            </p>
        </div>

        <section
            v-for="area in areas"
            :key="area.key"
            class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border p-4"
            data-test="experimental-area-summary"
        >
            <div class="text-sm">
                <p class="font-medium">{{ area.name }}</p>
                <p class="text-muted-foreground">
                    <span data-test="experimental-area-activation">{{
                        activationLabel(area)
                    }}</span>
                    <template v-if="area.endsOn">
                        · até {{ area.endsOn }}</template
                    >
                    · {{ area.pending }} pendente(s)
                </p>
                <!-- Fechada, «Aprovar» não aparece: diz-se o que acontece aos pendentes. -->
                <p
                    v-if="!area.isOpen && area.pending > 0"
                    class="text-xs text-muted-foreground"
                    data-test="experimental-area-closed-note"
                >
                    {{
                        area.closedReason === 'ended'
                            ? 'Os pendentes já não podem ser aprovados: podem encerrar-se sem decisão.'
                            : area.activation === 'self_service'
                              ? 'Os pendentes ficam à espera: quando a área reabrir, o professor pode ativá-la, aceitando as condições em vigor, ou a plataforma aprová-los, se as condições não mudarem.'
                              : 'Os pendentes ficam à espera e podem ser aprovados quando a área reabrir, se as condições não mudarem; se mudarem, o professor é convidado a aceitá-las de novo.'
                    }}
                </p>
            </div>
            <!-- Secundária: é para a passagem à ativação autónoma (Fase 2), não
                 para o dia a dia da Fase 1, que decide pedido a pedido. -->
            <div
                v-if="area.pending > 0 && area.isOpen"
                class="space-y-1 text-right"
            >
                <Button
                    variant="outline"
                    :disabled="busy"
                    data-test="approve-all-pending"
                    @click="approvePending(area)"
                >
                    Aprovar todos os pendentes
                </Button>
                <p class="text-xs text-muted-foreground">
                    Só na passagem à ativação pelo próprio professor.
                </p>
            </div>
        </section>

        <p
            v-if="errors?.area || errors?.request || errors?.up_to"
            class="rounded-md border border-destructive/40 bg-destructive/5 px-4 py-3 text-sm text-destructive"
            role="alert"
        >
            {{ errors?.area ?? errors?.request ?? errors?.up_to }}
        </p>

        <section class="flex flex-wrap items-end gap-3">
            <label class="space-y-1 text-sm">
                <span class="text-xs text-muted-foreground">Estado</span>
                <select
                    v-model="status"
                    class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm"
                    @change="filter"
                >
                    <option
                        v-for="option in statuses"
                        :key="option.value"
                        :value="option.value"
                    >
                        {{ option.label }}
                    </option>
                    <option value="all">Todos</option>
                </select>
            </label>
            <span class="pb-2 text-sm text-muted-foreground"
                >{{ requests.total }} pedido(s)</span
            >
        </section>

        <!-- A diferença entre as duas formas de fechar um pedido, dita uma vez. -->
        <dl
            v-if="requests.data.some((row) => row.status === 'pending')"
            class="grid gap-2 rounded-lg border border-border bg-muted/30 p-4 text-sm sm:grid-cols-2"
            data-test="experimental-access-legend"
        >
            <div>
                <dt class="font-medium">Recusar</dt>
                <dd class="text-muted-foreground">
                    Uma decisão: o professor vê «não foi aprovado» e pode
                    perguntar porquê. Volta a poder pedir só enquanto os pedidos
                    estiverem abertos.
                </dd>
            </div>
            <div>
                <dt class="font-medium">Encerrar sem decisão</dt>
                <dd class="text-muted-foreground">
                    Para um engano, um pedido repetido ou um que deixou de fazer
                    sentido (por exemplo, depois do fim). O professor vê
                    «encerrado sem decisão». Volta a poder pedir só enquanto os
                    pedidos estiverem abertos.
                </dd>
            </div>
        </dl>

        <p
            v-if="requests.data.length === 0"
            class="rounded-lg border border-dashed border-border p-8 text-center text-sm text-muted-foreground"
        >
            Não há pedidos neste estado.
        </p>

        <!-- No telemóvel, um cartão por pedido: o estado e as ações sempre à vista. -->
        <ul v-if="requests.data.length > 0" class="space-y-3 sm:hidden">
            <li
                v-for="row in requests.data"
                :key="row.ulid"
                class="space-y-2 rounded-lg border border-border p-3 text-sm"
                data-test="experimental-access-card"
            >
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <Link
                            v-if="row.organizationUlid"
                            :href="`/admin/commercial/${row.organizationUlid}`"
                            class="font-medium break-words underline underline-offset-4"
                            >{{ row.organizationName }}</Link
                        >
                        <p class="text-xs break-all text-muted-foreground">
                            {{ row.ownerEmail }}
                        </p>
                    </div>
                    <span
                        class="shrink-0 rounded-full px-2 py-0.5 text-xs font-medium"
                        :class="statusClasses[row.status]"
                        >{{ row.statusLabel }}</span
                    >
                </div>
                <p class="text-xs text-muted-foreground">
                    {{ row.areaName }} · pedido em {{ row.createdAt }}
                    <template v-if="row.decidedAt">
                        <br />{{
                            row.status === 'withdrawn' ? 'Retirado' : 'Decisão'
                        }}: {{ row.decidedAt }} · {{ deciderLabel(row) }}
                    </template>
                    <template v-if="row.grantExpiresAt">
                        <br />Concessão até {{ row.grantExpiresAt }}
                    </template>
                    <template v-if="row.declineLiftedAt">
                        <br />Recusa levantada: {{ row.declineLiftedAt }} ·
                        {{ row.declineLifterName ?? '—' }}
                    </template>
                </p>
                <p
                    v-if="row.canLiftDecline && row.declinesToLift > 1"
                    class="text-xs text-muted-foreground"
                    data-test="declines-to-lift-note"
                >
                    Esta conta tem {{ row.declinesToLift }} recusas por levantar
                    nesta área: «Levantar a recusa» levanta-as todas.
                </p>
                <Button
                    v-if="row.canLiftDecline"
                    class="min-h-11 w-full"
                    variant="outline"
                    :disabled="busy"
                    @click="decide(row, 'lift-decline')"
                    >Levantar a recusa</Button
                >
                <p
                    v-if="row.approvalBlock"
                    class="text-xs text-muted-foreground"
                    data-test="approval-block-note"
                >
                    {{ approvalBlockNote(row) }}
                </p>
                <div
                    v-if="row.status === 'pending'"
                    class="grid grid-cols-2 gap-2"
                >
                    <Button
                        v-if="row.canApprove"
                        class="min-h-11"
                        :disabled="busy"
                        @click="decide(row, 'approve')"
                        >Aprovar</Button
                    >
                    <Button
                        class="min-h-11"
                        variant="outline"
                        :disabled="busy"
                        @click="decide(row, 'decline')"
                        >Recusar</Button
                    >
                    <Button
                        class="col-span-2 min-h-11"
                        variant="ghost"
                        :disabled="busy"
                        @click="decide(row, 'cancel')"
                        >Encerrar sem decisão</Button
                    >
                </div>
            </li>
        </ul>

        <div
            v-if="requests.data.length > 0"
            class="hidden overflow-x-auto rounded-lg border border-border sm:block"
        >
            <table class="w-full text-sm">
                <thead
                    class="bg-muted/40 text-left text-xs text-muted-foreground"
                >
                    <tr>
                        <th class="px-3 py-2 font-medium">Conta</th>
                        <th class="px-3 py-2 font-medium">Área</th>
                        <th class="px-3 py-2 font-medium">Pedido em</th>
                        <th class="px-3 py-2 font-medium">Estado</th>
                        <th class="px-3 py-2 font-medium">Decisão</th>
                        <th class="px-3 py-2 font-medium">
                            <span class="sr-only">Ações</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="row in requests.data"
                        :key="row.ulid"
                        class="border-t border-border"
                        data-test="experimental-access-row"
                    >
                        <td class="px-3 py-2">
                            <Link
                                v-if="row.organizationUlid"
                                :href="`/admin/commercial/${row.organizationUlid}`"
                                class="underline underline-offset-4"
                                >{{ row.organizationName }}</Link
                            >
                            <p class="text-xs text-muted-foreground">
                                {{ row.ownerEmail }}
                            </p>
                        </td>
                        <td class="px-3 py-2">{{ row.areaName }}</td>
                        <td class="px-3 py-2">{{ row.createdAt }}</td>
                        <td class="px-3 py-2">
                            <span
                                class="rounded-full px-2 py-0.5 text-xs font-medium"
                                :class="statusClasses[row.status]"
                                >{{ row.statusLabel }}</span
                            >
                        </td>
                        <td class="px-3 py-2 text-xs text-muted-foreground">
                            <template v-if="row.decidedAt">
                                {{ row.decidedAt }} ·
                                {{ deciderLabel(row) }}
                                <template v-if="row.grantExpiresAt">
                                    <br />Concessão até {{ row.grantExpiresAt }}
                                </template>
                                <template v-if="row.declineLiftedAt">
                                    <br />Recusa levantada:
                                    {{ row.declineLiftedAt }} ·
                                    {{ row.declineLifterName ?? '—' }}
                                </template>
                            </template>
                            <template v-else>—</template>
                        </td>
                        <td class="px-3 py-2">
                            <p
                                v-if="row.approvalBlock"
                                class="mb-1 max-w-xs text-right text-xs text-muted-foreground"
                                data-test="approval-block-note"
                            >
                                {{ approvalBlockNote(row) }}
                            </p>
                            <div
                                v-if="row.status === 'pending'"
                                class="flex flex-wrap justify-end gap-2"
                            >
                                <Button
                                    v-if="row.canApprove"
                                    size="sm"
                                    :disabled="busy"
                                    data-test="approve-request"
                                    @click="decide(row, 'approve')"
                                    >Aprovar</Button
                                >
                                <Button
                                    size="sm"
                                    variant="outline"
                                    :disabled="busy"
                                    data-test="decline-request"
                                    @click="decide(row, 'decline')"
                                    >Recusar</Button
                                >
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    :disabled="busy"
                                    data-test="cancel-request"
                                    @click="decide(row, 'cancel')"
                                    >Encerrar sem decisão</Button
                                >
                            </div>
                            <p
                                v-if="
                                    row.canLiftDecline && row.declinesToLift > 1
                                "
                                class="mb-1 max-w-xs text-right text-xs text-muted-foreground"
                                data-test="declines-to-lift-note"
                            >
                                Esta conta tem {{ row.declinesToLift }} recusas
                                por levantar nesta área: «Levantar a recusa»
                                levanta-as todas.
                            </p>
                            <div
                                v-if="row.canLiftDecline"
                                class="flex justify-end"
                            >
                                <Button
                                    size="sm"
                                    variant="outline"
                                    :disabled="busy"
                                    data-test="lift-decline"
                                    @click="decide(row, 'lift-decline')"
                                    >Levantar a recusa</Button
                                >
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <nav
            v-if="requests.links.length > 3"
            class="flex flex-wrap gap-1"
            aria-label="Páginas"
        >
            <template v-for="link in requests.links" :key="link.label">
                <Link
                    v-if="link.url"
                    :href="link.url"
                    class="rounded-md border border-border px-3 py-1 text-sm"
                    :class="link.active ? 'bg-muted font-medium' : ''"
                    preserve-scroll
                    >{{ decodeLabel(link.label) }}</Link
                >
            </template>
        </nav>
    </div>
</template>
