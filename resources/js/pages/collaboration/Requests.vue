<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Send } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import CollaborationRequestNotice from '@/components/accompaniment/CollaborationRequestNotice.vue';
import CollaborationSections from '@/components/collaboration/CollaborationSections.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { DEADLINE_TONES, PHASES, shortDate } from '@/lib/collaborationRequests';
import type { RequestRow } from '@/lib/collaborationRequests';

/**
 * «Colaboração» (E14; entrada própria desde a 0.242.0, também no separador «Pedidos» da área
 * «Educação Especial e Inclusão»): os pedidos de colaboração RECEBIDOS e ENVIADOS. Cada
 * linha diz, com uma etiqueta, em que FASE está — pedido pendente, compromisso assumido,
 * intervenção concretizada ou encerrado — para nunca confundir as quatro coisas. A
 * contagem no topo é a mesma da navegação: só um número.
 *
 * Numa conta pessoal não há «Recebidos»: os pedidos preparam-se para alguém de fora e a
 * aplicação não envia nada.
 *
 * O PRAZO É UMA PENDÊNCIA DERIVADA: um pedido aberto com o prazo a chegar (7 dias) ou
 * ultrapassado leva uma etiqueta calculada no servidor e sobe ao topo da lista, o prazo mais
 * antigo primeiro; os outros ficam pelos de movimento mais recente. Não há lembretes.
 *
 * A lista não leva texto livre (só o tipo, o estado, o aluno, o contexto e a outra parte).
 * O título da página é genérico.
 */
export type Props = {
    tab: 'received' | 'sent';
    personal: boolean;
    requests: RequestRow[];
    awaiting: number;
    /** Pode criar pedidos nesta organização (decide o servidor; numa instituição exige poder iniciar pedidos diretos). */
    canCreate: boolean;
    /** `accompaniment`: a organização tem a área «Educação Especial e Inclusão» — só então se mostram os seus separadores. */
    area: { organization: boolean; accompaniment?: boolean };
    /**
     * A colaboração direta entre contas pessoais (desligada por chave; só numa conta pessoal):
     * há «Recebidos» e «Enviados», e quem a pode iniciar (Pro) faz pedidos a um colega.
     */
    direct?: { canInitiate: boolean };
    // A partilha de materiais entre contas está ligada: o separador «Materiais», com a contagem.
    materialSharing?: { awaiting: number };
};

const props = defineProps<Props>();
const pendingOnly = ref(false);
const pending = computed(() => props.requests.filter((row) => row.awaiting_me));
const canFilter = computed(() => pending.value.length > 0 && pending.value.length < props.requests.length);
watch([() => props.tab, canFilter], () => {
    pendingOnly.value = false;
});

const tabs = [
    { key: 'received', label: 'Recebidos', href: '/colaboracao/pedidos' },
    { key: 'sent', label: 'Enviados', href: '/colaboracao/pedidos?separador=enviados' },
] as const;

function emptyDescription(): string {
    if (props.direct && props.tab === 'received') {
        return 'Quando um colega com quem colabora lhe fizer um pedido, aparece aqui. Os colegas e os convites estão em «Colegas».';
    }

    if (props.personal) {
        return 'Prepare um pedido sobre um aluno de uma turma sua, a partir da «Evolução do aluno», de um elemento de avaliação ou com «Novo pedido». A aplicação não o envia: o texto copia-se ou imprime-se, e o seguimento regista-se aqui.';
    }

    return props.tab === 'received'
        ? 'Quando um colega lhe pedir colaboração sobre um aluno, o pedido aparece aqui.'
        : !props.canCreate
          ? 'O plano desta organização permite receber e responder a pedidos, mas não iniciar pedidos a outros profissionais.'
          : 'Peça colaboração a partir da «Evolução do aluno» de uma turma sua, de um elemento de avaliação, da ficha de um aluno que acompanha, ou com «Novo pedido».';
}
</script>

<template>
    <Head title="Colaboração" />

    <div class="mx-auto w-full max-w-3xl space-y-2 p-4">
        <PageHeader title="Colaboração" :description="personal && !direct ? 'Pedidos de colaboração preparados para enviar por fora.' : 'Pedidos de colaboração entre profissionais.'">
            <template v-if="canCreate || direct?.canInitiate" #actions>
                <Button v-if="direct?.canInitiate" as-child class="min-h-11">
                    <Link href="/colaboracao/diretos/novo" data-testid="new-direct-request">Pedido a um colega</Link>
                </Button>
                <Button v-if="canCreate" as-child :variant="direct?.canInitiate ? 'outline' : 'default'" class="min-h-11">
                    <Link href="/colaboracao/pedidos/novo" data-testid="new-request">{{ direct?.canInitiate ? 'Pedido sobre um aluno' : direct ? 'Preparar pedido externo' : 'Novo pedido' }}</Link>
                </Button>
            </template>
        </PageHeader>

        <CollaborationSections
            v-if="direct || materialSharing"
            current="requests"
            :colleagues="!!direct"
            :materials="materialSharing?.awaiting ?? null"
        />

        <AccompanimentTabs v-if="area.accompaniment" current="requests" :area="area" />

        <CollaborationRequestNotice />

        <p v-if="awaiting > 0" class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100" data-testid="awaiting-count">
            {{ awaiting === 1 ? '1 pedido espera uma ação sua.' : `${awaiting} pedidos esperam uma ação sua.` }}
        </p>

        <nav v-if="!personal || direct" aria-label="Pedidos" class="flex gap-1 border-b border-border" data-testid="request-tabs">
            <Link
                v-for="entry in tabs"
                :key="entry.key"
                :href="entry.href"
                :aria-current="entry.key === tab ? 'page' : undefined"
                class="inline-flex min-h-11 items-center border-b-2 px-3 text-sm font-medium"
                :class="entry.key === tab ? 'border-primary text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground'"
            >
                {{ entry.label }}
            </Link>
        </nav>

        <Button v-if="canFilter" type="button" :variant="pendingOnly ? 'default' : 'outline'" class="h-auto min-h-11 max-w-full whitespace-normal" :aria-pressed="pendingOnly" data-testid="pending-only" @click="pendingOnly = !pendingOnly">
            Só os que esperam uma ação sua ({{ pending.length }})
        </Button>

        <EmptyState v-if="requests.length === 0" :icon="Send" :title="tab === 'received' ? 'Sem pedidos recebidos' : 'Sem pedidos'" :description="emptyDescription()" />

        <ul v-else class="space-y-3 pt-2" data-testid="request-list">
            <li v-for="row in pendingOnly && canFilter ? pending : requests" :key="row.ulid" class="rounded-lg border border-border" :class="row.awaiting_me ? 'border-amber-400 dark:border-amber-700' : ''">
                <Link :href="row.href" class="block min-h-11 space-y-1 p-3 hover:bg-muted/40" data-testid="request-row">
                    <span class="flex flex-wrap items-center gap-2 text-xs">
                        <span class="rounded-full border px-2 py-0.5 font-medium" :class="PHASES[row.phase].tone" data-testid="request-phase">{{ PHASES[row.phase].label }}</span>
                        <span class="text-muted-foreground">{{ row.status_label }}</span>
                        <span v-if="row.awaiting_me" class="font-medium text-amber-800 dark:text-amber-300">· Espera uma ação sua</span>
                        <span v-if="row.declined_by_me" class="text-muted-foreground" data-testid="request-declined">· Indicou indisponibilidade</span>
                        <span v-if="row.deadline" class="rounded-full border px-2 py-0.5 font-medium" :class="DEADLINE_TONES[row.deadline.state]" data-testid="request-deadline">{{
                            row.deadline.label
                        }}</span>
                    </span>
                    <p class="font-medium">{{ row.kind_label }} — {{ row.student }}</p>
                    <p class="text-xs text-muted-foreground">
                        {{ row.context_label }} · {{ tab === 'received' ? `De ${row.counterpart}` : `Para ${row.counterpart}` }}
                        <template v-if="row.due_on"> · Prazo {{ shortDate(row.due_on) }}</template>
                        · {{ shortDate(row.created_on) }}
                    </p>
                </Link>
            </li>
        </ul>
    </div>
</template>
