<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { HandHeart, Plus } from '@lucide/vue';
import { ref } from 'vue';
import AccompanimentTabs from '@/components/accompaniment/AccompanimentTabs.vue';
import EndAccompanimentDialog from '@/components/accompaniment/EndAccompanimentDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import PageHeader from '@/components/PageHeader.vue';
import DuplicateStudentsLink from '@/components/students/DuplicateStudentsLink.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

export type AccompanimentRow = {
    ulid: string;
    student_ulid: string | null;
    identification: string;
    responsibility_label: string;
    starts_on: string;
    ends_on: string | null;
    state: 'current' | 'scheduled' | 'ended';
    classes: string[];
    /** O próximo apoio do aluno (incremento D), com discrição: dia, hora e modalidade. */
    next_support?: { weekday_label: string; start_time: string; end_time: string; modality_label: string | null } | null;
    /**
     * As sínteses de avaliação que o PRÓPRIO preparou neste acompanhamento, já terminado
     * (adenda C1): só quando ainda lê a história do aluno, e só para ler.
     */
    syntheses?: { ulid: string; title: string; status: 'draft' | 'finalized'; status_label: string; href: string }[];
    can_edit: boolean;
    can_edit_terms?: boolean;
    can_end: boolean;
    /** Os objetivos em curso deste acompanhamento: ficam «Por rever» se terminar (§10.19). */
    goals_in_progress?: number;
};

export type Props = {
    accompaniments: AccompanimentRow[];
    filter: 'vigentes' | 'terminados';
    truncated?: boolean;
    canCreate: boolean;
    area: { organization: boolean };
    /** Só quem pode unir alunos (§10.25); a contagem chega diferida. */
    canMergeStudents?: boolean;
    duplicateStudents?: { count: number; truncated: boolean } | null;
};

const props = defineProps<Props>();

const STATES: Record<AccompanimentRow['state'], string> = {
    current: 'Em curso',
    scheduled: 'Por começar',
    ended: 'Terminado',
};

function date(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}

function setFilter(filter: Props['filter']): void {
    router.get('/acompanhamento/alunos', { estado: filter === 'vigentes' ? undefined : filter }, { replace: true, preserveState: true });
}

/** O acompanhamento a terminar, à espera de confirmação (EndAccompanimentDialog). */
const ending = ref<AccompanimentRow | null>(null);

function end(row: AccompanimentRow): void {
    ending.value = row;
}
</script>

<template>
    <Head title="Educação Especial e Inclusão" />

    <div class="w-full space-y-2 p-4">
        <PageHeader title="Educação Especial e Inclusão" description="Os alunos que acompanha.">
            <template v-if="canCreate" #actions>
                <Button as-child class="min-h-11">
                    <Link href="/acompanhamento/novo"><Plus class="size-4" /> Novo acompanhamento</Link>
                </Button>
            </template>
        </PageHeader>

        <AccompanimentTabs current="students" :area="area" />

        <div class="flex gap-2" role="group" aria-label="Estado dos acompanhamentos">
            <Button
                :variant="props.filter === 'vigentes' ? 'default' : 'outline'"
                size="sm"
                class="min-h-11"
                :aria-pressed="props.filter === 'vigentes'"
                @click="setFilter('vigentes')"
            >
                Em curso
            </Button>
            <Button
                :variant="props.filter === 'terminados' ? 'default' : 'outline'"
                size="sm"
                class="min-h-11"
                :aria-pressed="props.filter === 'terminados'"
                @click="setFilter('terminados')"
            >
                Terminados
            </Button>
        </div>

        <EmptyState
            v-if="accompaniments.length === 0"
            :title="filter === 'vigentes' ? 'Ainda não acompanha nenhum aluno.' : 'Não há acompanhamentos terminados.'"
            :description="
                filter === 'vigentes'
                    ? canCreate
                        ? 'Comece por escolher um aluno.'
                        : 'Os acompanhamentos são atribuídos pelo responsável da organização.'
                    : undefined
            "
            :icon="HandHeart"
        >
            <template v-if="canCreate && filter === 'vigentes'" #action>
                <Button as-child class="min-h-11">
                    <Link href="/acompanhamento/novo"><Plus class="size-4" /> Novo acompanhamento</Link>
                </Button>
            </template>
        </EmptyState>

        <ul v-else class="space-y-3 pt-2" data-testid="accompaniment-list">
            <li v-for="row in accompaniments" :key="row.ulid" class="space-y-2 rounded-xl border border-border p-4">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="font-medium">
                            <Link
                                v-if="row.student_ulid"
                                :href="`/acompanhamento/alunos/${row.student_ulid}`"
                                class="inline-flex min-h-11 items-center underline-offset-4 hover:underline"
                            >
                                {{ row.identification }}
                            </Link>
                            <span v-else>{{ row.identification }}</span>
                        </p>
                        <p class="text-sm text-muted-foreground">
                            {{ row.responsibility_label }} · desde {{ date(row.starts_on) }}
                            <template v-if="row.ends_on"> até {{ date(row.ends_on) }}</template>
                        </p>
                    </div>
                    <Badge variant="secondary">{{ STATES[row.state] }}</Badge>
                </div>

                <p v-if="row.classes.length > 0" class="text-xs text-muted-foreground">
                    {{ row.classes.join(' · ') }}
                </p>
                <p v-if="row.next_support" class="text-xs text-muted-foreground" data-testid="next-support">
                    Próximo apoio: {{ row.next_support.weekday_label }}, {{ row.next_support.start_time }}<template v-if="row.next_support.modality_label"> · {{ row.next_support.modality_label }}</template>
                </p>

                <div v-if="row.syntheses && row.syntheses.length > 0" class="space-y-1 rounded-md bg-muted/40 p-3 text-sm" data-testid="ended-syntheses">
                    <p class="text-xs font-medium text-muted-foreground">As suas sínteses de avaliação (só de leitura)</p>
                    <ul class="space-y-1">
                        <li v-for="synthesis in row.syntheses" :key="synthesis.ulid">
                            <Link :href="synthesis.href" class="inline-flex min-h-11 items-center underline underline-offset-4">{{ synthesis.title }}</Link>
                            <span class="text-xs text-muted-foreground"> · {{ synthesis.status_label }}</span>
                        </li>
                    </ul>
                </div>

                <div v-if="row.can_edit || row.can_edit_terms || row.can_end" class="flex flex-wrap gap-2">
                    <Button v-if="row.can_edit" as-child variant="outline" size="sm" class="min-h-11">
                        <Link :href="`/acompanhamento/${row.ulid}/editar`">Finalidade e informação partilhada</Link>
                    </Button>
                    <Button v-if="row.can_edit_terms" as-child variant="outline" size="sm" class="min-h-11">
                        <Link :href="`/acompanhamento/${row.ulid}/condicoes`">Responsabilidades e datas</Link>
                    </Button>
                    <Button v-if="row.can_end" variant="outline" size="sm" class="min-h-11" @click="end(row)">
                        Terminar
                    </Button>
                </div>
            </li>
        </ul>

        <p v-if="truncated" class="text-xs text-muted-foreground" data-testid="truncated-note">Mostram-se os 200 mais recentes.</p>

        <DuplicateStudentsLink :can-merge="canMergeStudents === true" :duplicates="duplicateStudents" />

        <EndAccompanimentDialog :ulid="ending?.ulid ?? null" who="self" :goals-in-progress="ending?.goals_in_progress ?? 0" @close="ending = null" />
    </div>
</template>
