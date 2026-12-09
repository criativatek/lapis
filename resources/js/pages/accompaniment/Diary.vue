<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { Download, NotebookPen } from '@lucide/vue';
import { computed, reactive, ref } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import SupportSessionCard from '@/components/activity-sessions/SupportSessionCard.vue';
import SupportSessionDialog from '@/components/activity-sessions/SupportSessionDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import type { SupportOption, SupportSessionItem } from '@/lib/activitySessions';

/**
 * «Acompanhamento → Diário» (E13, incremento D; EE09). O diário NASCE DO
 * HORÁRIO: não há «criar uma entrada» — as sessões previstas dos apoios estão
 * aqui, as por registar primeiro, e registar uma custa um toque.
 *
 * Mobile primeiro: uma coluna, alvos de 44 px, nada de rolagem horizontal.
 */
export type Props = {
    today: SupportSessionItem[];
    pending: SupportSessionItem[];
    weekItems: SupportSessionItem[];
    history: SupportSessionItem[];
    pagination: {
        current_page: number;
        last_page: number;
        total: number;
        previous_url: string | null;
        next_url: string | null;
    };
    filters: {
        student: string | null;
        status: string | null;
        from: string | null;
        to: string | null;
    };
    studentOptions: { ulid: string; identification: string }[];
    statusOptions: SupportOption[];
    reasons: SupportOption[];
    week: { start: string; end: string; is_current: boolean };
    todayDate: string;
    exportUrl: string;
    area: { organization: boolean };
};

const props = defineProps<Props>();

const page = usePage();
const impersonating = computed(() => Boolean(page.props.impersonating));

const opened = ref<SupportSessionItem | null>(null);
const dialogOpen = ref(false);

function open(session: SupportSessionItem): void {
    opened.value = session;
    dialogOpen.value = true;
}

/**
 * «Realizada — todos presentes»: UM pedido, nenhum campo. A identificação da
 * sessão (a atividade e a data, ou a ulid) não é um campo escrito.
 */
function quickDone(session: SupportSessionItem): void {
    const options = { preserveScroll: true };

    if (session.session_ulid !== null) {
        router.put(`/acompanhamento/diario/sessoes/${session.session_ulid}`, { action: 'done' }, options);

        return;
    }

    router.post(
        '/acompanhamento/diario/sessoes',
        { activity_ulid: session.activity_ulid, occurs_on: session.occurs_on, action: 'done' },
        options,
    );
}

const weekOnly = computed(() =>
    props.weekItems.filter((item) => item.occurs_on !== props.todayDate),
);

const draft = reactive({
    student: props.filters.student ?? '',
    status: props.filters.status ?? '',
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
});

function applyFilters(): void {
    // `from=`/`to=` vazios são pedidos de propósito (todo o período): vão no
    // pedido, e o servidor não os substitui pelo ano letivo.
    router.get(
        '/acompanhamento/diario',
        {
            student: draft.student || undefined,
            status: draft.status || undefined,
            from: draft.from,
            to: draft.to,
        },
        { preserveState: true, replace: true },
    );
}

function weekHref(offset: number): string {
    const date = new Date(`${props.week.start}T12:00:00Z`);
    date.setUTCDate(date.getUTCDate() + offset * 7);

    return `/acompanhamento/diario?week=${date.toISOString().slice(0, 10)}`;
}

function date(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}

const nothingToRegister = computed(
    () => props.today.length === 0 && props.pending.length === 0 && weekOnly.value.length === 0,
);
</script>

<template>
    <!-- Título genérico: nenhum nome de aluno vai para o título da página. -->
    <Head title="Diário de acompanhamento" />

    <div class="mx-auto w-full max-w-4xl space-y-2 p-4">
        <PageHeader title="Acompanhamento" description="O diário das sessões de apoio.">
            <template #actions>
                <Button as-child variant="outline" size="sm" class="min-h-11">
                    <a :href="exportUrl" data-testid="diary-export"><Download class="size-4" aria-hidden="true" /> Exportar (Excel)</a>
                </Button>
            </template>
        </PageHeader>

        <AccompanimentTabs current="diary" :area="area" />

        <EmptyState
            v-if="nothingToRegister && history.length === 0"
            title="Ainda não há sessões de apoio para registar."
            description="As sessões nascem dos apoios do horário. Cria um em «Horários e apoios»."
            :icon="NotebookPen"
        >
            <template #action>
                <Button as-child class="min-h-11"><Link href="/acompanhamento/horarios">Horários e apoios</Link></Button>
            </template>
        </EmptyState>

        <section v-if="pending.length > 0" class="space-y-2" aria-labelledby="diary-pending" data-testid="diary-pending">
            <h2 id="diary-pending" class="text-sm font-semibold">Por registar</h2>
            <SupportSessionCard
                v-for="session in pending"
                :key="session.key"
                :session="session"
                show-date
                :read-only="impersonating"
                @open="open(session)"
                @quick="quickDone(session)"
            />
        </section>

        <section v-if="today.length > 0" class="space-y-2" aria-labelledby="diary-today" data-testid="diary-today">
            <h2 id="diary-today" class="text-sm font-semibold">Hoje</h2>
            <SupportSessionCard
                v-for="session in today"
                :key="session.key"
                :session="session"
                :read-only="impersonating"
                @open="open(session)"
                @quick="quickDone(session)"
            />
        </section>

        <section class="space-y-2" aria-labelledby="diary-week" data-testid="diary-week">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="diary-week" class="text-sm font-semibold">
                    {{ week.is_current ? 'Esta semana' : `Semana de ${date(week.start)}` }}
                </h2>
                <div class="flex gap-1">
                    <Button as-child variant="outline" size="sm" class="min-h-11"><Link :href="weekHref(-1)" preserve-scroll>Anterior</Link></Button>
                    <Button as-child variant="outline" size="sm" class="min-h-11"><Link :href="weekHref(1)" preserve-scroll>Seguinte</Link></Button>
                </div>
            </div>
            <p v-if="weekOnly.length === 0" class="text-sm text-muted-foreground">Sem outras sessões previstas nesta semana.</p>
            <SupportSessionCard
                v-for="session in weekOnly"
                :key="session.key"
                :session="session"
                show-date
                :read-only="impersonating"
                @open="open(session)"
                @quick="quickDone(session)"
            />
        </section>

        <section class="space-y-3 pt-4" aria-labelledby="diary-history" data-testid="diary-history">
            <h2 id="diary-history" class="text-sm font-semibold">Histórico</h2>

            <form class="grid gap-3 sm:grid-cols-4" @submit.prevent="applyFilters">
                <div class="grid gap-1.5">
                    <Label for="diary-student">Aluno</Label>
                    <NativeSelect id="diary-student" v-model="draft.student" class="min-h-11">
                        <option value="">Todos</option>
                        <option v-for="student in studentOptions" :key="student.ulid" :value="student.ulid">{{ student.identification }}</option>
                    </NativeSelect>
                </div>
                <div class="grid gap-1.5">
                    <Label for="diary-status">Estado</Label>
                    <NativeSelect id="diary-status" v-model="draft.status" class="min-h-11">
                        <option value="">Todos</option>
                        <option v-for="status in statusOptions" :key="status.value" :value="status.value">{{ status.label }}</option>
                    </NativeSelect>
                </div>
                <div class="grid gap-1.5">
                    <Label for="diary-from">De</Label>
                    <Input id="diary-from" v-model="draft.from" type="date" class="min-h-11" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="diary-to">Até</Label>
                    <Input id="diary-to" v-model="draft.to" type="date" class="min-h-11" />
                </div>
                <Button type="submit" class="min-h-11 sm:col-span-4 sm:justify-self-start">Filtrar</Button>
            </form>

            <p v-if="history.length === 0" class="text-sm text-muted-foreground" data-testid="diary-history-empty">
                Não há sessões registadas com estes filtros.
            </p>
            <SupportSessionCard
                v-for="session in history"
                :key="session.key"
                :session="session"
                show-date
                :read-only="true"
                @open="open(session)"
            />

            <nav v-if="pagination.last_page > 1" class="flex justify-between gap-2" aria-label="Páginas do histórico">
                <Button v-if="pagination.previous_url" as-child variant="outline" class="min-h-11"><Link :href="pagination.previous_url">Anterior</Link></Button>
                <span v-else />
                <Button v-if="pagination.next_url" as-child variant="outline" class="min-h-11"><Link :href="pagination.next_url">Seguinte</Link></Button>
            </nav>
        </section>

        <SupportSessionDialog v-model:open="dialogOpen" :session="opened" :reasons="reasons" />
    </div>
</template>
