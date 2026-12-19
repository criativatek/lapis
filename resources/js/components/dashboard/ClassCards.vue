<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import SectionHeading from '@/components/dashboard/SectionHeading.vue';
import type { ClassCard, DashboardContext } from '@/lib/dashboard';
import { whenLabel } from '@/lib/dashboard';
import { TURMA_BAND, isTurmaTone } from '@/lib/turmaTones';

const props = defineProps<{
    classes: ClassCard[];
    today: string;
    hasLessonsModule: boolean;
    /** Os módulos da conta: dizem o que se pode verificar e que ligações existem. */
    modules?: DashboardContext['modules'];
}>();

type Row = { key: string; text: string; action: { label: string; href: string } | null; info?: boolean };

function stripe(card: ClassCard): string {
    return TURMA_BAND[isTurmaTone(card.class.tone) ? card.class.tone : 'stone'];
}

const ROLE_LABEL = { owner: 'Titular', co_teacher: 'Cotitular', observer: 'Observador' } as const;

/** A etiqueta do tipo de turma: o papel do professor e, num grupo de apoio, o tipo da turma. */
function tags(card: ClassCard): string[] {
    if (card.is_support_class) {
        return card.role === 'observer' ? ['Grupo de apoio', 'Observador'] : ['Grupo de apoio'];
    }

    return [ROLE_LABEL[card.role]];
}

function plural(count: number, one: string, many: string): string {
    return count === 1 ? `1 ${one}` : `${count} ${many}`;
}

/** O que há por tratar, com a ação ao lado. As ações usam os destinos que a fila «Por fazer» já usa. */
function rows(card: ClassCard): Row[] {
    const pending = card.pending;
    const result: Row[] = [];

    if (!pending) {
        return result;
    }

    const action = (label: string, href: string | null) => (href ? { label, href } : null);

    if (pending.corrections > 0) {
        result.push({ key: 'corrections', text: plural(pending.corrections, 'elemento por corrigir', 'elementos por corrigir'), action: action('Corrigir', card.hrefs.corrections) });
    }

    if (pending.reviews > 0) {
        result.push({ key: 'reviews', text: plural(pending.reviews, 'medida a rever', 'medidas a rever'), action: action('Rever', card.hrefs.reviews) });
    }

    if (pending.alerts > 0) {
        result.push({ key: 'alerts', text: plural(pending.alerts, 'alerta de registos', 'alertas de registos'), action: action('Ver alertas', card.hrefs.records) });
    }

    if (pending.summaries_missing > 0) {
        result.push({ key: 'summaries', text: plural(pending.summaries_missing, 'sumário por registar', 'sumários por registar'), action: action('Registar', card.hrefs.summaries) });
    }

    if (pending.classifications_proposed > 0) {
        result.push({ key: 'proposed', text: plural(pending.classifications_proposed, 'classificação por confirmar', 'classificações por confirmar'), action: action('Confirmar', card.hrefs.classifications) });
    }

    if (pending.classifications_confirmed > 0) {
        // Só informação: publicar não é uma pendência de hoje.
        result.push({ key: 'confirmed', text: plural(pending.classifications_confirmed, 'classificação por publicar', 'classificações por publicar'), action: null, info: true });
    }

    return result;
}

/**
 * «Nada por tratar» só diz verificados os assuntos que se aplicam aos módulos da conta e ao tipo de
 * turma: um grupo de apoio não tem avaliação formal, por isso não fala de correções nem de
 * classificações. Todos os assuntos são plurais; o particípio concorda com eles (só femininos →
 * «verificadas»).
 */
const FEMININE = new Set(['correções', 'medidas', 'classificações']);

function checkedText(card: ClassCard): string | null {
    const modules = props.modules;

    if (!modules) {
        return null;
    }

    const formal = modules.assessments && !card.is_support_class;
    const items: string[] = [];

    if (formal) {
        items.push('correções');
    }

    if (modules.interventions) {
        items.push('medidas');
    }

    if (modules.records) {
        items.push('alertas de registos');
    }

    if (modules.lessons) {
        items.push('sumários');
    }

    if (formal) {
        items.push('classificações');
    }

    if (items.length === 0) {
        return null;
    }

    const list = items.length === 1 ? items[0] : `${items.slice(0, -1).join(', ')} e ${items[items.length - 1]}`;

    return `${list} ${items.every((item) => FEMININE.has(item)) ? 'verificadas' : 'verificados'}`;
}

/** Só se tratam pendências de quem leciona: o observador consulta. */
function isObserver(card: ClassCard): boolean {
    return card.role === 'observer';
}

/** Só as pendências reais (a informação «por publicar» não tira o «Nada por tratar»). */
function hasWork(card: ClassCard): boolean {
    return rows(card).some((row) => row.info !== true);
}

function showsProfile(card: ClassCard): boolean {
    return !card.is_support_class && !card.has_profile && (props.modules?.assessments ?? card.hrefs.assessments !== null);
}

/** Um grupo de apoio não tem progresso da correção; sem elementos no período também não há o que mostrar. */
function showsProgress(card: ClassCard): boolean {
    return !card.is_support_class && card.instruments !== null && card.instruments.total > 0;
}

const anyBars = computed(() => props.classes.some(showsProgress));

/** As barras: uma por elemento do período, na ordem corrigido · em correção · aplicado · por aplicar. */
function bars(card: ClassCard): ('on' | 'pend' | 'applied' | 'off')[] {
    const instruments = card.instruments;

    if (!instruments) {
        return [];
    }

    return [
        ...Array.from({ length: instruments.corrected }, () => 'on' as const),
        ...Array.from({ length: instruments.in_correction }, () => 'pend' as const),
        ...Array.from({ length: instruments.applied }, () => 'applied' as const),
        ...Array.from({ length: instruments.to_apply }, () => 'off' as const),
    ];
}

const BAR_CLASS = { on: '', pend: 'bg-(--brand-amber)', applied: 'bg-(--pencil)', off: 'bg-muted' } as const;

const columns = computed(() => Math.min(4, Math.max(1, props.classes.length)));

function showsGrids(card: ClassCard): boolean {
    return (props.modules ? props.modules.assessments : card.hrefs.assessments !== null) && !card.is_support_class && card.hrefs.assessments !== null;
}

function showsRecords(card: ClassCard): boolean {
    return (props.modules ? props.modules.records : card.hrefs.records !== null) && card.hrefs.records !== null;
}
</script>

<template>
    <section class="flex flex-col gap-2.5" aria-labelledby="dash-classes" data-testid="class-cards">
        <SectionHeading id="dash-classes" title="As minhas turmas" accent>
            <template #aside>
                <Link href="/classes" class="inline-flex min-h-11 items-center text-sm font-semibold text-primary hover:underline sm:min-h-0">Ver todas</Link>
            </template>
        </SectionHeading>

        <ul class="grid gap-3" :style="{ gridTemplateColumns: `repeat(auto-fit, minmax(min(100%, 240px), 1fr))` }" :data-columns="columns">
            <li v-for="card in classes" :key="card.class.ulid">
                <article class="relative flex h-full flex-col gap-2.5 overflow-hidden rounded-xl border border-border bg-card px-4 py-3 pl-5" :data-testid="`class-card-${card.class.ulid}`">
                    <span class="absolute inset-y-0 left-0 w-1" :class="stripe(card)" aria-hidden="true"></span>

                    <header class="flex flex-col gap-0.5">
                        <div class="flex items-start justify-between gap-2">
                            <h3 class="text-[19px] leading-[22px] font-semibold tracking-tight">
                                <Link :href="card.hrefs.class" class="inline-flex min-h-11 items-center rounded-sm hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:min-h-0" data-testid="class-title-link">{{ card.label }}</Link>
                            </h3>
                            <span class="flex flex-wrap justify-end gap-1">
                                <span v-for="tag in tags(card)" :key="tag" class="rounded-full border border-border px-2 py-0.5 text-[11px] font-semibold whitespace-nowrap text-muted-foreground" data-testid="class-tag">{{ tag }}</span>
                            </span>
                        </div>
                        <span class="text-[12.5px] text-muted-foreground">{{ card.subject }}{{ card.subject ? ' · ' : '' }}{{ card.students }} {{ card.students === 1 ? 'aluno' : 'alunos' }}</span>
                    </header>

                    <p class="flex justify-between gap-2 text-[13px] text-muted-foreground">
                        <span>{{ hasLessonsModule ? 'Próxima aula' : 'Último registo' }}</span>
                        <span class="font-semibold text-foreground tabular-nums">
                            {{ hasLessonsModule ? (card.next_lesson ? whenLabel(card.next_lesson.starts_at, today) : '—') : (card.last_record_at ? whenLabel(card.last_record_at, today) : '—') }}
                        </span>
                    </p>

                    <div v-if="showsProgress(card) && card.instruments" class="flex flex-col gap-1.5" data-testid="class-progress">
                        <p class="flex justify-between text-xs text-muted-foreground">
                            <span>{{ card.instruments.period_label }} · corrigidos</span>
                            <span class="font-semibold text-foreground tabular-nums">{{ card.instruments.corrected }}/{{ card.instruments.total }}</span>
                        </p>
                        <span class="flex h-2 gap-[3px]" aria-hidden="true">
                            <span v-for="(bar, index) in bars(card)" :key="index" class="flex-1 rounded-[4px]" :class="bar === 'on' ? stripe(card) : BAR_CLASS[bar]"></span>
                        </span>
                    </div>

                    <p v-if="card.self_assessments" class="flex justify-between gap-2 text-xs text-muted-foreground" data-testid="class-self-assessments">
                        <span>Autoavaliações</span>
                        <span class="font-semibold text-foreground tabular-nums">{{ card.self_assessments.submitted }}/{{ card.self_assessments.total }}</span>
                    </p>

                    <!-- Por tratar: a contagem e a ação ao lado. O observador só consulta. -->
                    <div class="border-t border-border pt-2 text-[13px]" data-testid="class-pending">
                        <p v-if="isObserver(card)" class="text-muted-foreground" data-testid="class-observer-note">Só consulta: as pendências desta turma são de quem a leciona.</p>
                        <template v-else>
                            <ul v-if="rows(card).length > 0" class="flex flex-col">
                                <li v-for="row in rows(card)" :key="row.key" class="flex min-h-11 items-center justify-between gap-2 sm:min-h-8" :data-testid="`pending-${row.key}`">
                                    <span :class="row.info ? 'text-muted-foreground' : 'text-foreground'">{{ row.text }}</span>
                                    <Link v-if="row.action" :href="row.action.href" class="inline-flex min-h-11 items-center font-semibold whitespace-nowrap text-primary hover:underline sm:min-h-8">{{ row.action.label }}</Link>
                                </li>
                            </ul>
                            <p v-if="!hasWork(card)" class="text-muted-foreground" data-testid="class-nothing">
                                <span class="font-semibold text-foreground">Nada por tratar</span><template v-if="checkedText(card)">: {{ checkedText(card) }}</template>
                            </p>
                        </template>

                        <!-- O perfil por escolher já não é um aviso: o titular tem a ação, os outros uma linha discreta. -->
                        <template v-if="showsProfile(card)">
                            <p v-if="card.can_choose_profile" class="flex min-h-11 items-center justify-between gap-2 sm:min-h-8" data-testid="class-profile-action">
                                <span class="text-foreground">Perfil de avaliação por escolher</span>
                                <Link :href="card.hrefs.class" class="inline-flex min-h-11 items-center font-semibold whitespace-nowrap text-primary hover:underline sm:min-h-8">Escolher perfil</Link>
                            </p>
                            <p v-else class="text-xs text-muted-foreground" data-testid="class-profile-note">Perfil de avaliação por escolher</p>
                        </template>
                    </div>

                    <nav class="mt-auto flex flex-wrap items-center gap-x-4 border-t border-border pt-1 text-[12.5px]" :aria-label="`Ligações da turma ${card.label}`">
                        <Link v-if="showsGrids(card)" :href="card.hrefs.assessments as string" class="inline-flex min-h-11 items-center font-semibold text-primary hover:underline sm:min-h-8">Grelhas</Link>
                        <Link v-if="showsRecords(card)" :href="card.hrefs.records as string" class="inline-flex min-h-11 items-center font-semibold text-primary hover:underline sm:min-h-8">Registos</Link>
                        <Link :href="card.hrefs.class" class="inline-flex min-h-11 items-center font-semibold text-primary hover:underline sm:min-h-8">Turma</Link>
                    </nav>
                </article>
            </li>
        </ul>

        <p v-if="anyBars" class="text-xs text-muted-foreground">Barras: elementos do período corrigidos (cor da turma), em correção (âmbar), aplicados sem correção (lápis) e por aplicar (cinza). Sem médias: o acompanhamento vive em «Turma» e «Aluno».</p>
    </section>
</template>
