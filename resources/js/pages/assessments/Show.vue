<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import StudentAvatar from '@/components/StudentAvatar.vue';
import TableShell from '@/components/TableShell.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { exactPercentFor, qualitativeLabelFor } from '@/lib/instrumentQualitativeRating';
import type { PointsFigure } from '@/lib/instrumentQualitativeRating';
import { notApplicableLabel } from '@/lib/notApplicable';
import { truncatePercent } from '@/lib/results';
import { formatDate } from '@/lib/usageFormat';

type InstrumentHeader = {
    ulid: string;
    title: string;
    class_label: string;
    period: string;
    applied_on: string;
    total_points?: number | null;
    purpose_label: string;
    counts_toward_classification: boolean;
    state_label: string;
    status: string;
    can_edit?: boolean;
};

type Summary = { applicable: number; completed: number; pending: number; absent: number; under_review: number };

type StudentRow = {
    enrollment_id: number;
    name: string;
    photo_url: string | null;
    class_number: number | null;
    state_key: string;
    state_label: string;
    state_detail: string | null;
    action_label: string;
    /** Os pontos que contam e o denominador efetivo, segundo o servidor; null sem registos. */
    points?: PointsFigure | null;
    /** Saiu da turma (linha fechada) com classificações lançadas: continuam a contar, e diz-se o que falta. */
    locked_note?: string;
};

/** `not_applicable_reason`: porque não se aplica (NotApplicableReason) — entrou depois, já tinha saído, não frequentava. */
type NonApplicableRow = {
    enrollment_id: number;
    name: string;
    photo_url: string | null;
    class_number: number | null;
    not_applicable_reason?: string | null;
    /** Saiu da turma e a linha não aceita classificações neste elemento (o mesmo selo da grelha). */
    locked_label?: string | null;
};

type ScaleBand = { label: string; band_min: string; band_max: string };

const props = defineProps<{
    instrument: InstrumentHeader;
    summary: Summary;
    students: StudentRow[];
    nonApplicableStudents: NonApplicableRow[];
    scaleBands: ScaleBand[];
}>();

// A percentage is only shown for a student whose derived state is "assessed" (Corrigida) — every
// other state (por corrigir, em revisão, dispensada, anulada, não aplicável, situação especial)
// reads "—" here, even when some items already carry a percentage-worthy mark, so a partial or
// non-standard correction never looks like a finished result.
//
// A full absence is its own thing: participation and result are both said — «Faltou · 0%» when the
// profile counts absences as zero, just «Faltou» when they do not count.
function resultLabelFor(student: StudentRow): string {
    const absent = student.points?.absent === true;

    if (!absent && student.state_key !== 'assessed') {
        return '—';
    }

    // A1/N4: a percentagem CORTADA a partir do valor exato — a regra da grelha, da Pauta e de Resultados —, e
    // a menção lida desse mesmo valor exato, como a grelha a lê (mentionFor), nunca do número já cortado.
    const exact = exactPercentFor(student.points);

    if (exact === null) {
        return absent ? 'Faltou' : '—';
    }

    const percent = `${truncatePercent(exact).replace('.', ',')}%`;
    const qualitative = qualitativeLabelFor(exact, props.scaleBands);
    const result = qualitative ? `${percent} · ${qualitative}` : percent;

    return absent ? `Faltou · ${result}` : result;
}

/** Os pontos obtidos, os avaliados e a cotação, quando a percentagem não foi calculada sobre a cotação toda. */
function resultNoteFor(student: StudentRow): string | null {
    const points = student.points;
    const total = props.instrument.total_points ?? null;
    const shown = resultLabelFor(student).includes('%');

    if (!shown || !points || points.counted === null || total === null || Math.abs(points.possible - total) < 1e-6) {
        return null;
    }

    return `${formatPoints(points.counted)} de ${formatPoints(points.possible)} pts avaliados (cotação ${formatPoints(total)})`;
}

function formatPoints(value: number): string {
    return String(Number(value.toFixed(4))).replace('.', ',');
}

const NO_DENOMINATOR_TITLE = 'Sem cotação avaliável — não há percentagem.';

// A mesma condição do botão do cabeçalho e do vazio.
const canEditElement = computed(() => props.instrument.status !== 'cancelled' && props.instrument.can_edit !== false);

const stateBadgeClass: Record<string, string> = {
    assessed: 'bg-emerald-100 text-emerald-800',
    pending: 'bg-muted text-muted-foreground',
    under_review: 'bg-amber-100 text-amber-900',
    absent: 'bg-rose-100 text-rose-800',
    special: 'bg-violet-100 text-violet-900',
};
</script>

<template>
    <Head :title="`Avaliação — ${instrument.title}`" />

    <div class="mx-auto w-full max-w-4xl space-y-6 p-4">
        <div>
            <p class="text-sm text-muted-foreground">Avaliação</p>
            <Heading :title="instrument.title" />
            <Link href="/assessments" class="inline-flex min-h-11 items-center text-sm text-muted-foreground hover:underline md:min-h-0">← Todas as grelhas</Link>
        </div>

        <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-muted-foreground">
            <span>{{ instrument.class_label }}</span>
            <span>·</span>
            <span>{{ instrument.period }}</span>
            <span>·</span>
            <span>{{ formatDate(instrument.applied_on) }}</span>
            <span>·</span>
            <span>{{ instrument.purpose_label }}</span>
            <span>·</span>
            <span>Contabiliza para classificação: {{ instrument.counts_toward_classification ? 'Sim' : 'Não' }}</span>
            <Badge variant="secondary">{{ instrument.state_label }}</Badge>
        </div>

        <!--
            As ações do elemento vivem no cabeçalho, e não só nas linhas dos
            alunos: com zero alunos aplicáveis a tabela nem existe, e a única
            saída para a grelha (e para a edição do nome) desaparecia com ela.
        -->
        <div class="flex flex-wrap items-center gap-2">
            <Button as-child size="sm">
                <Link :href="`/instruments/${instrument.ulid}?from=assessments`">Abrir grelha de correção</Link>
            </Button>
            <Button v-if="canEditElement" as-child variant="outline" size="sm">
                <Link :href="`/instruments/${instrument.ulid}/edit`">Editar elemento de avaliação</Link>
            </Button>
        </div>

        <div class="grid grid-cols-2 gap-3 sm:grid-cols-5">
            <div class="rounded-lg border border-border p-3">
                <p class="text-xs text-muted-foreground">Alunos aplicáveis</p>
                <p class="text-xl font-semibold tabular-nums">{{ summary.applicable }}</p>
            </div>
            <div class="rounded-lg border border-border p-3">
                <p class="text-xs text-muted-foreground">Concluídos</p>
                <p class="text-xl font-semibold tabular-nums">{{ summary.completed }}</p>
            </div>
            <div class="rounded-lg border border-border p-3">
                <p class="text-xs text-muted-foreground">Por avaliar</p>
                <p class="text-xl font-semibold tabular-nums">{{ summary.pending }}</p>
            </div>
            <div class="rounded-lg border border-border p-3">
                <p class="text-xs text-muted-foreground">Faltas</p>
                <p class="text-xl font-semibold tabular-nums">{{ summary.absent }}</p>
            </div>
            <div class="rounded-lg border border-border p-3">
                <p class="text-xs text-muted-foreground">Em revisão</p>
                <p class="text-xl font-semibold tabular-nums">{{ summary.under_review }}</p>
            </div>
        </div>

        <!-- Com alunos na turma mas nenhum aplicável, a causa é a data do
             elemento face às inscrições (§11.4), como diz a grelha: corrige-se
             na edição do elemento, não na grelha. -->
        <EmptyState
            v-if="students.length === 0"
            title="Nenhum aluno aplicável a esta avaliação."
            :description="
                nonApplicableStudents.length
                    ? canEditElement
                        ? 'Nenhum aluno da turma estava abrangido na data da avaliação. Pode corrigir a data em «Editar elemento de avaliação».'
                        : 'Nenhum aluno da turma estava abrangido na data da avaliação.'
                    : 'A turma ainda não tem alunos inscritos. Quando houver, aparecem aqui para corrigir.'
            "
            data-test="students-empty"
        >
            <template v-if="nonApplicableStudents.length && canEditElement" #action>
                <Button as-child variant="outline" class="min-h-11 md:min-h-9">
                    <Link :href="`/instruments/${instrument.ulid}/edit`" data-test="empty-edit-element">Editar elemento de avaliação</Link>
                </Button>
            </template>
        </EmptyState>

        <TableShell v-else>
            <template #head>
                <tr>
                    <th class="px-4 py-2.5 font-medium">Aluno</th>
                    <th class="px-4 py-2.5 font-medium">Estado</th>
                    <th class="px-4 py-2.5 font-medium">Resultado</th>
                    <th class="px-4 py-2.5 font-medium"><span class="sr-only">Ação</span></th>
                </tr>
            </template>
            <template #body>
                <tr v-for="student in students" :key="student.enrollment_id" class="hover:bg-muted/30">
                        <td class="px-4 py-3">
                            <div class="flex items-center gap-1.5">
                                <span class="text-muted-foreground">{{ student.class_number ?? '—' }}</span>
                                <StudentAvatar :photo-url="student.photo_url" :student-name="student.name" zoomable size="xs" />
                                <span class="font-medium">{{ student.name }}</span>
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            <Badge :class="stateBadgeClass[student.state_key] ?? 'bg-muted text-muted-foreground'">
                                {{ student.state_label }}<span v-if="student.state_detail"> ({{ student.state_detail }})</span>
                            </Badge>
                            <!-- M2: saiu sem data de saída mas tem classificações — continuam a contar, e diz-se o que falta. -->
                            <p v-if="student.locked_note" class="mt-1 max-w-xs text-xs text-muted-foreground" data-testid="locked-note">{{ student.locked_note }}</p>
                        </td>
                        <td
                            class="px-4 py-3 text-muted-foreground tabular-nums"
                            :title="student.state_key === 'assessed' && resultLabelFor(student) === '—' ? NO_DENOMINATOR_TITLE : undefined"
                        >
                            {{ resultLabelFor(student) }}
                            <span v-if="resultNoteFor(student)" class="block text-xs" data-testid="result-note">{{ resultNoteFor(student) }}</span>
                        </td>
                        <td class="px-4 py-3 text-right">
                            <Link :href="`/instruments/${instrument.ulid}?from=assessments`" class="inline-flex min-h-11 items-center text-sm text-primary hover:underline md:min-h-0">{{ student.action_label }}</Link>
                        </td>
                    </tr>
            </template>
        </TableShell>

        <div v-if="nonApplicableStudents.length" class="space-y-2">
            <p class="text-xs text-muted-foreground">Fora desta correção — não entram no progresso nem contam como falta</p>
            <ul class="divide-y divide-dashed divide-border rounded-lg border border-dashed border-border text-sm text-muted-foreground">
                <li v-for="student in nonApplicableStudents" :key="student.enrollment_id" class="flex items-center gap-2 px-4 py-2">
                    <span>{{ student.class_number ?? '—' }}</span>
                    <StudentAvatar :photo-url="student.photo_url" :student-name="student.name" zoomable size="xs" />
                    <span>{{ student.name }}</span>
                    <span class="ml-auto text-xs" data-testid="not-applicable-reason">{{ student.locked_label ?? notApplicableLabel(student.not_applicable_reason) }}</span>
                </li>
            </ul>
        </div>
    </div>
</template>
