<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';

/**
 * Admin > Encerramentos — os encerramentos de conta que ficaram PENDENTES porque um ficheiro
 * (a fotografia de um aluno ou o ficheiro de uma pauta exportada) não pôde ser eliminado.
 *
 * O QUE PEDE ATENÇÃO VEM PRIMEIRO: os pendentes, depois os resolvidos por confirmar. Cada linha
 * diz a causa técnica, as tentativas e as datas, e tem UMA ação, a do seu estado: «Tentar
 * novamente agora» num pendente, «Confirmar resolução» num resolvido.
 *
 * SEM DADOS PESSOAIS: a conta pelo número interno, os ficheiros pela referência técnica (tabela,
 * registo, disco) e pelo motivo — nunca o caminho, o nome do ficheiro, de um aluno ou do professor.
 */

type Reference = {
    kind: string;
    reference: string;
    reason: string;
    errorClass: string | null;
};

type Incident = {
    ulid: string;
    status: 'pending' | 'resolved' | 'confirmed';
    statusLabel: string;
    accountReference: string;
    accountUlid: string | null;
    anonymised: boolean;
    cause: string;
    filesSummary: string;
    references: Reference[];
    referencesTruncated: boolean;
    attempts: number;
    firstFailedAt: string | null;
    lastFailedAt: string | null;
    lastAttemptAt: string | null;
    resolvedAt: string | null;
    confirmedAt: string | null;
    confirmerName: string | null;
    canRetry: boolean;
    canConfirm: boolean;
};

type Paginator = {
    data: Incident[];
    links: { url: string | null; label: string; active: boolean }[];
    total: number;
};

const props = defineProps<{
    incidents: Paginator;
    filters: { status: 'open' | 'all' };
    counts: { pending: number; resolved: number };
}>();

const page = usePage();
const errors = computed(
    () => (page.props.errors ?? {}) as Record<string, string>,
);
const formError = computed(
    () => errors.value.expected_attempts ?? errors.value.incident ?? null,
);

const working = ref<string | null>(null);

function retry(incident: Incident): void {
    if (
        !window.confirm(
            'Tentar agora concluir o encerramento desta conta? Se os ficheiros saírem, o encerramento definitivo fica concluído: a identidade é removida e não se pode desfazer.',
        )
    ) {
        return;
    }

    router.post(
        `/admin/closures/${incident.ulid}/retry`,
        { expected_attempts: incident.attempts },
        {
            preserveScroll: true,
            onStart: () => (working.value = incident.ulid),
            onFinish: () => (working.value = null),
        },
    );
}

function confirmResolution(incident: Incident): void {
    router.post(
        `/admin/closures/${incident.ulid}/confirm`,
        {},
        {
            preserveScroll: true,
            onStart: () => (working.value = incident.ulid),
            onFinish: () => (working.value = null),
        },
    );
}

const statusClasses: Record<Incident['status'], string> = {
    pending:
        'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200',
    resolved: 'bg-blue-100 text-blue-800 dark:bg-blue-950 dark:text-blue-300',
    confirmed: 'bg-muted text-muted-foreground',
};

const showingAll = computed(() => props.filters.status === 'all');

function confirmedLine(incident: Incident): string {
    return incident.confirmerName
        ? `${incident.confirmedAt}, por ${incident.confirmerName}`
        : (incident.confirmedAt ?? '');
}

function decodeLabel(label: string): string {
    return label.replace(/&laquo;/g, '«').replace(/&raquo;/g, '»');
}
</script>

<template>
    <Head title="Encerramentos — Backoffice" />

    <div class="space-y-6 p-6">
        <div>
            <h1 class="text-xl font-semibold tracking-tight">
                Encerramentos de conta
            </h1>
            <p class="mt-1 max-w-3xl text-sm text-muted-foreground">
                Encerramentos que ficaram por concluir porque um ficheiro não
                pôde ser eliminado. Enquanto um encerramento está pendente, a
                conta continua bloqueada e a passagem diária volta a tentar.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2 text-sm">
            <span
                class="rounded-full px-3 py-1"
                :class="statusClasses.pending"
                data-test="count-pending"
                >{{ counts.pending }} pendente(s)</span
            >
            <span
                class="rounded-full px-3 py-1"
                :class="statusClasses.resolved"
                data-test="count-resolved"
                >{{ counts.resolved }} por confirmar</span
            >
            <span class="ml-auto flex gap-1">
                <Link
                    href="/admin/closures"
                    class="rounded-md px-3 py-1.5"
                    :class="
                        showingAll
                            ? 'text-muted-foreground hover:bg-muted/40'
                            : 'bg-accent font-medium text-accent-foreground'
                    "
                    >O que pede atenção</Link
                >
                <Link
                    href="/admin/closures?status=all"
                    class="rounded-md px-3 py-1.5"
                    :class="
                        showingAll
                            ? 'bg-accent font-medium text-accent-foreground'
                            : 'text-muted-foreground hover:bg-muted/40'
                    "
                    >Todos</Link
                >
            </span>
        </div>

        <p
            v-if="formError"
            class="rounded-md border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm text-destructive"
            role="alert"
        >
            {{ formError }}
        </p>

        <section
            v-if="incidents.data.length === 0"
            class="rounded-lg border border-dashed border-border p-6 text-sm text-muted-foreground"
            data-test="empty"
        >
            <template v-if="showingAll">
                Nenhum encerramento ficou pendente até hoje.
            </template>
            <template v-else>
                Nada pede atenção. Quando um ficheiro não puder ser eliminado no
                encerramento de uma conta, o encerramento aparece aqui.
            </template>
        </section>

        <ul v-else class="space-y-4">
            <li
                v-for="incident in incidents.data"
                :key="incident.ulid"
                class="space-y-3 rounded-lg border border-border p-4"
                :data-test="`incident-${incident.status}`"
            >
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <span
                        class="rounded-full px-2 py-0.5 text-xs font-medium"
                        :class="statusClasses[incident.status]"
                        >{{ incident.statusLabel }}</span
                    >
                    <Link
                        v-if="incident.accountUlid"
                        :href="`/admin/accounts/${incident.accountUlid}`"
                        class="text-sm underline"
                        >{{ incident.accountReference }}</Link
                    >
                    <span v-else class="text-sm">{{
                        incident.accountReference
                    }}</span>
                    <span
                        v-if="incident.anonymised"
                        class="text-xs text-muted-foreground"
                        >encerramento concluído</span
                    >
                </div>

                <div>
                    <p class="text-sm font-medium" data-test="cause">
                        {{ incident.cause }}
                    </p>
                    <p
                        v-if="incident.filesSummary"
                        class="text-sm text-muted-foreground"
                    >
                        <template v-if="incident.status === 'pending'"
                            >Por eliminar:</template
                        >
                        <template v-else>Na última falha:</template>
                        {{ incident.filesSummary }}
                    </p>
                </div>

                <dl
                    class="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2 lg:grid-cols-3"
                >
                    <div>
                        <dt class="inline text-muted-foreground">
                            Tentativas:
                        </dt>
                        {{ ' ' }}
                        <dd class="inline" data-test="attempts">
                            {{ incident.attempts }}
                        </dd>
                    </div>
                    <!-- Só as datas que dizem alguma coisa: no caso comum (uma tentativa) as
                         três seriam iguais. -->
                    <div
                        v-if="incident.firstFailedAt !== incident.lastFailedAt"
                    >
                        <dt class="inline text-muted-foreground">
                            Primeira falha:
                        </dt>
                        {{ ' ' }}
                        <dd class="inline">{{ incident.firstFailedAt }}</dd>
                    </div>
                    <div>
                        <dt class="inline text-muted-foreground">
                            Última falha:
                        </dt>
                        {{ ' ' }}
                        <dd class="inline">{{ incident.lastFailedAt }}</dd>
                    </div>
                    <div
                        v-if="incident.lastAttemptAt !== incident.lastFailedAt"
                    >
                        <dt class="inline text-muted-foreground">
                            Última tentativa:
                        </dt>
                        {{ ' ' }}
                        <dd class="inline">{{ incident.lastAttemptAt }}</dd>
                    </div>
                    <div v-if="incident.resolvedAt">
                        <dt class="inline text-muted-foreground">
                            Resolvido em:
                        </dt>
                        {{ ' ' }}
                        <dd class="inline">{{ incident.resolvedAt }}</dd>
                    </div>
                    <div v-if="incident.confirmedAt">
                        <dt class="inline text-muted-foreground">
                            Confirmado em:
                        </dt>
                        {{ ' ' }}
                        <dd class="inline" data-test="confirmed">
                            {{ confirmedLine(incident) }}
                        </dd>
                    </div>
                </dl>

                <details
                    v-if="incident.references.length"
                    class="rounded-md bg-muted/30 px-3 py-2 text-sm"
                >
                    <summary class="cursor-pointer text-muted-foreground">
                        Referências técnicas ({{ incident.references.length }})
                    </summary>
                    <ul class="mt-2 space-y-1">
                        <li
                            v-for="(reference, index) in incident.references"
                            :key="index"
                            class="flex flex-wrap gap-x-3"
                        >
                            <span>{{ reference.kind }}</span>
                            <span class="font-mono text-xs">{{
                                reference.reference
                            }}</span>
                            <span class="text-destructive">{{
                                reference.reason
                            }}</span>
                            <span
                                v-if="reference.errorClass"
                                class="font-mono text-xs text-muted-foreground"
                                >{{ reference.errorClass }}</span
                            >
                        </li>
                    </ul>
                    <p
                        v-if="incident.referencesTruncated"
                        class="mt-2 text-xs text-muted-foreground"
                    >
                        Só se mostram as primeiras referências; as contagens
                        acima dizem o total.
                    </p>
                </details>

                <p
                    v-if="incident.status === 'pending'"
                    class="text-sm text-muted-foreground"
                >
                    O que fazer: verificar no disco privado as permissões da
                    pasta e o dono dos ficheiros indicados; depois, tentar de
                    novo. Se a tentativa eliminar tudo, o encerramento fica
                    concluído e falta só confirmar a resolução.
                </p>

                <div v-if="incident.canRetry || incident.canConfirm">
                    <Button
                        v-if="incident.canRetry"
                        size="sm"
                        :disabled="working !== null"
                        data-test="retry"
                        @click="retry(incident)"
                    >
                        {{
                            working === incident.ulid
                                ? 'A tentar…'
                                : 'Tentar novamente agora'
                        }}
                    </Button>
                    <Button
                        v-if="incident.canConfirm"
                        size="sm"
                        :disabled="working !== null"
                        data-test="confirm"
                        @click="confirmResolution(incident)"
                    >
                        {{
                            working === incident.ulid
                                ? 'A confirmar…'
                                : 'Confirmar resolução'
                        }}
                    </Button>
                </div>
            </li>
        </ul>

        <nav
            v-if="incidents.links.length > 3"
            class="flex flex-wrap gap-1 text-sm"
        >
            <template v-for="link in incidents.links" :key="link.label">
                <Link
                    v-if="link.url"
                    :href="link.url"
                    class="rounded-md px-3 py-1.5"
                    :class="
                        link.active
                            ? 'bg-accent font-medium'
                            : 'hover:bg-muted/40'
                    "
                    preserve-scroll
                    >{{ decodeLabel(link.label) }}</Link
                >
            </template>
        </nav>
    </div>
</template>
