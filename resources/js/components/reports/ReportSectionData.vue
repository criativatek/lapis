<script setup lang="ts">
import { computed } from 'vue';
import { formatLessonNumber } from '@/lib/lessons';

type Row = Record<string, unknown>;

/** «11» / «11–12» (ou «—»): o mesmo número que o servidor escreve nas exportações. */
function rowLessonNumber(row: Row): string {
    return (
        formatLessonNumber(
            (row.lesson_number as number | null | undefined) ?? null,
            (row.lesson_number_end as number | null | undefined) ?? null,
        ) ?? '—'
    );
}

const props = defineProps<{
    sectionKey: string;
    data: Record<string, unknown> | null;
}>();

/**
 * The table that belongs beside a section's prose.
 *
 * NOT EVERY SECTION HAS ONE, and that is deliberate: a paragraph of narrative
 * followed by a table restating the same three numbers is padding. Only the
 * sections whose content is genuinely tabular — a distribution, a set of domain
 * averages, a breakdown of logbook entries — get one.
 *
 * NOTHING IS COMPUTED HERE. The figures arrive already shaped by the composer,
 * which got them from the source, which got them from the read model. This
 * formats and nothing more.
 */

function decimal(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    return String(value).replace('.', ',');
}

function percentage(value: unknown): string {
    const text = decimal(value);

    return text === '—' ? text : `${text}%`;
}

const distributionRows = computed<Row[]>(() =>
    props.sectionKey === 'class_distribution' && Array.isArray(props.data?.rows) ? (props.data.rows as Row[]) : [],
);

/**
 * Which of the two values a classification row leads with (§6).
 *
 * The PHP twin is Narrative\Grade, and the rule is the same: on a scale coded
 * 1…5 the teacher assigned a 4, so the column reads 4 and «Bom» rides along
 * beside it. On a scale coded NA/A/S the words ARE the classification.
 */
function gradeCode(row: Row): string | null {
    const raw = row.value ?? row.code;

    if (raw === null || raw === undefined || raw === '') {
        return null;
    }

    return String(raw);
}

function gradeLead(row: Row): string {
    const code = gradeCode(row);

    if (code !== null && !Number.isNaN(Number(code))) {
        return code;
    }

    return String(row.label ?? code ?? '—');
}

function gradeMention(row: Row): string | null {
    const label = row.label === null || row.label === undefined ? null : String(row.label);

    return label === null || label === gradeLead(row) ? null : label;
}

const domainRows = computed<Row[]>(() =>
    props.sectionKey === 'domain_results' && Array.isArray(props.data?.domains) ? (props.data.domains as Row[]) : [],
);

const timelineRows = computed<Row[]>(() =>
    props.sectionKey === 'records_timeline' && Array.isArray(props.data?.rows) ? (props.data.rows as Row[]) : [],
);

// The student column exists only when the teacher authorised identification —
// and then the names are in the data. When they did not, the key is absent
// rather than blank, so there is nothing here to leak.
const timelineNames = computed(() => timelineRows.value.some((row) => row.student !== undefined));

const recordRows = computed<Row[]>(() =>
    (props.sectionKey === 'class_records' || props.sectionKey === 'student_records') && Array.isArray(props.data?.kinds)
        ? (props.data.kinds as Row[])
        : [],
);

const classAttendanceRows = computed<Row[]>(() =>
    props.sectionKey === 'class_attendance' && Array.isArray(props.data?.rows) ? (props.data.rows as Row[]) : [],
);

// Do mais recente para o mais antigo — a mesma ordem do cartão de Evolução do
// Aluno e do PHP twin em SectionTables::studentAttendance().
const studentAttendanceRows = computed<Row[]>(() =>
    props.sectionKey === 'student_attendance' && Array.isArray(props.data?.rows) ? [...(props.data.rows as Row[])].reverse() : [],
);

// «Aulas previstas e lecionadas» (0.146.0) — o twin de SectionTables::classLessons().
const classLessonTotals = computed<Row | null>(() =>
    props.sectionKey === 'class_lessons' && props.data?.totals && typeof props.data.totals === 'object'
        ? (props.data.totals as Row)
        : null,
);

const classLessonRows = computed<Row[]>(() =>
    props.sectionKey === 'class_lessons' && Array.isArray(props.data?.rows) ? (props.data.rows as Row[]) : [],
);

const classLessonCauses = computed<Row[]>(() =>
    props.sectionKey === 'class_lessons' && Array.isArray(props.data?.causes) ? (props.data.causes as Row[]) : [],
);

const classLessonTotalLines = computed(() => {
    const totals = classLessonTotals.value;

    return totals === null
        ? []
        : [
              ['Aulas previstas', totals.planned],
              ['Contabilizadas como lecionadas', totals.counted_as_taught],
              ['Com desenvolvimento efetivo da disciplina', totals.subject_development],
              ['Professor ausente', totals.teacher_absent],
              ['Turma em outras atividades letivas', totals.class_external_activity],
              ...(Number(totals.not_held ?? 0) > 0 ? [['Aula não realizada', totals.not_held]] : []),
              // A causa agregada («Greve»): nunca quem a registou nem a especificação.
              ...classLessonCauses.value.map((cause) => [`— ${String(cause.label ?? '')}`, cause.count]),
              ['Por registar', totals.not_recorded],
          ];
});

function lessonOutcomeLabel(outcome: unknown): string {
    return outcome === 'taught'
        ? 'Lecionada'
        : outcome === 'teacher_absent'
          ? 'Professor ausente'
          : outcome === 'class_external_activity'
            ? 'Turma em outras atividades letivas'
            : outcome === 'not_held'
              ? 'Aula não realizada'
              : 'Por registar';
}

function attendanceStatusLabel(status: unknown): string {
    return status === 'present' ? 'Presente' : status === 'absent' ? 'Falta' : 'Assiduidade não registada';
}

type ComposedTable = { caption: string | null; headers: string[]; rows: string[][] };

// A passagem de testemunho (E15-6) traz as tabelas JÁ COMPOSTAS pelo servidor
// (`data.tables`, o formato neutro de SectionTables::composed): o ecrã, o PDF e o
// Word desenham as mesmas linhas, e aqui nada se calcula nem se reordena.
const composedTables = computed<ComposedTable[]>(() => {
    if (!props.sectionKey.startsWith('handover_') || !Array.isArray(props.data?.tables)) {
        return [];
    }

    return (props.data.tables as Record<string, unknown>[])
        .map((table) => ({
            caption: typeof table.caption === 'string' ? table.caption : null,
            headers: Array.isArray(table.headers) ? table.headers.map((header) => String(header)) : [],
            rows: Array.isArray(table.rows)
                ? table.rows
                      .filter((row): row is unknown[] => Array.isArray(row))
                      .map((row) => row.map((cell) => (cell === null || cell === undefined ? '' : String(cell))))
                : [],
        }))
        .filter((table) => table.headers.length > 0 && table.rows.length > 0);
});
</script>

<template>
    <div
        v-for="(table, tableIndex) in composedTables"
        :key="`composed-${tableIndex}`"
        class="mt-3 overflow-x-auto"
        data-testid="composed-table"
    >
        <table class="w-full min-w-[20rem] text-sm">
            <caption v-if="table.caption" class="pb-1 text-left text-xs font-medium text-muted-foreground">
                {{ table.caption }}
            </caption>
            <thead>
                <tr class="border-b border-border text-left text-xs text-muted-foreground">
                    <th v-for="(header, headerIndex) in table.headers" :key="headerIndex" scope="col" class="py-1.5 pr-3 font-medium">
                        {{ header }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(row, rowIndex) in table.rows" :key="rowIndex" class="border-b border-border/50 align-top last:border-0">
                    <td v-for="(cell, cellIndex) in row" :key="cellIndex" class="py-1.5 pr-3">{{ cell }}</td>
                </tr>
            </tbody>
        </table>
    </div>


    <!-- Wide content scrolls inside its own box; the page never scrolls sideways. -->
    <div v-if="distributionRows.length > 0" class="mt-3 overflow-x-auto">
        <table class="w-full min-w-[20rem] text-sm">
            <thead>
                <tr class="border-b border-border text-left text-xs text-muted-foreground">
                    <th class="py-1.5 pr-3 font-medium">Classificação</th>
                    <th class="py-1.5 pr-3 text-right font-medium">Alunos</th>
                    <th class="py-1.5 text-right font-medium">%</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(row, index) in distributionRows" :key="index" class="border-b border-border/50 last:border-0">
                    <td class="py-1.5 pr-3">
                        <span class="font-medium tabular-nums">{{ gradeLead(row) }}</span>
                        <span v-if="gradeMention(row)" class="ml-1.5 text-xs text-muted-foreground">
                            {{ gradeMention(row) }}
                        </span>
                        <span v-if="row.outside_scale" class="ml-1 text-xs text-muted-foreground">(fora da escala atual)</span>
                    </td>
                    <td class="py-1.5 pr-3 text-right tabular-nums">{{ row.count }}</td>
                    <td class="py-1.5 text-right tabular-nums text-muted-foreground">{{ percentage(row.percentage) }}</td>
                </tr>
            </tbody>
        </table>
    </div>

    <div v-if="domainRows.length > 0" class="mt-3 overflow-x-auto">
        <table class="w-full min-w-[26rem] text-sm">
            <thead>
                <tr class="border-b border-border text-left text-xs text-muted-foreground">
                    <th class="py-1.5 pr-3 font-medium">Domínio</th>
                    <th class="py-1.5 pr-3 text-right font-medium">Média</th>
                    <th class="py-1.5 pr-3 text-right font-medium">Positivas</th>
                    <th class="py-1.5 text-right font-medium">Sem resultado</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(row, index) in domainRows" :key="index" class="border-b border-border/50 last:border-0">
                    <td class="py-1.5 pr-3">{{ row.label }}</td>
                    <td class="py-1.5 pr-3 text-right tabular-nums">{{ percentage(row.value) }}</td>
                    <td class="py-1.5 pr-3 text-right tabular-nums">
                        <template v-if="Number(row.placed) > 0">{{ row.succeeded }} / {{ row.placed }}</template>
                        <template v-else>—</template>
                    </td>
                    <td class="py-1.5 text-right tabular-nums text-muted-foreground">
                        {{ Number(row.students_without_result) > 0 ? row.students_without_result : '—' }}
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <div v-if="timelineRows.length > 0" class="mt-3 overflow-x-auto">
        <table class="w-full min-w-[30rem] text-sm">
            <thead>
                <tr class="border-b border-border text-left text-xs text-muted-foreground">
                    <th class="py-1.5 pr-3 font-medium">Data</th>
                    <th v-if="timelineNames" class="py-1.5 pr-3 font-medium">Aluno</th>
                    <th class="py-1.5 pr-3 font-medium">Tipo</th>
                    <th class="py-1.5 font-medium">Descrição</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(row, index) in timelineRows" :key="index" class="border-b border-border/50 last:border-0 align-top">
                    <td class="py-1.5 pr-3 whitespace-nowrap tabular-nums">{{ row.occurred_on }}</td>
                    <td v-if="timelineNames" class="py-1.5 pr-3">{{ row.student ?? '—' }}</td>
                    <td class="py-1.5 pr-3">{{ row.kind_label }}</td>
                    <td class="py-1.5">{{ row.description }}</td>
                </tr>
            </tbody>
        </table>
    </div>

    <div v-if="recordRows.length > 0" class="mt-3 overflow-x-auto">
        <table class="w-full min-w-[22rem] text-sm">
            <thead>
                <tr class="border-b border-border text-left text-xs text-muted-foreground">
                    <th class="py-1.5 pr-3 font-medium">Tipo de registo</th>
                    <th class="py-1.5 pr-3 text-right font-medium">Registos</th>
                    <!-- The second unit, named. A record is not a student (§71). -->
                    <th class="py-1.5 text-right font-medium">Alunos envolvidos</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(row, index) in recordRows" :key="index" class="border-b border-border/50 last:border-0">
                    <td class="py-1.5 pr-3">{{ row.label }}</td>
                    <td class="py-1.5 pr-3 text-right tabular-nums">{{ row.records }}</td>
                    <td class="py-1.5 text-right tabular-nums text-muted-foreground">
                        {{ Number(row.students_involved) > 0 ? row.students_involved : '—' }}
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <div v-if="classLessonTotalLines.length > 0" class="mt-3 space-y-3 overflow-x-auto" data-testid="class-lessons">
        <table class="w-full min-w-[20rem] text-sm">
            <tbody>
                <tr v-for="[label, value] in classLessonTotalLines" :key="String(label)" class="border-b border-border/50 last:border-0">
                    <td class="py-1.5 pr-3">{{ label }}</td>
                    <td class="py-1.5 text-right tabular-nums">{{ value ?? 0 }}</td>
                </tr>
            </tbody>
        </table>
        <table v-if="classLessonRows.length > 0" class="w-full min-w-[30rem] text-sm">
            <thead>
                <tr class="border-b border-border text-left text-xs text-muted-foreground">
                    <th class="py-1.5 pr-3 font-medium">Data</th>
                    <th class="py-1.5 pr-3 font-medium">Turma/contexto</th>
                    <th class="py-1.5 pr-3 text-right font-medium">Aula n.º</th>
                    <th class="py-1.5 font-medium">Resultado</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(row, index) in classLessonRows" :key="index" class="border-b border-border/50 last:border-0">
                    <td class="py-1.5 pr-3 whitespace-nowrap tabular-nums">{{ row.date }}</td>
                    <td class="py-1.5 pr-3">{{ row.context_label }}</td>
                    <td class="py-1.5 pr-3 text-right tabular-nums text-muted-foreground">{{ rowLessonNumber(row) }}</td>
                    <td class="py-1.5">
                        {{ lessonOutcomeLabel(row.outcome) }}<template v-if="row.note"> — {{ row.note }}</template>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <div v-if="classAttendanceRows.length > 0" class="mt-3 overflow-x-auto">
        <table class="w-full min-w-[26rem] text-sm">
            <thead>
                <tr class="border-b border-border text-left text-xs text-muted-foreground">
                    <th class="py-1.5 pr-3 text-right font-medium">N.º</th>
                    <th class="py-1.5 pr-3 font-medium">Nome</th>
                    <th class="py-1.5 pr-3 text-right font-medium">Presenças</th>
                    <th class="py-1.5 pr-3 text-right font-medium">Faltas</th>
                    <th class="py-1.5 text-right font-medium">Sem registo</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(row, index) in classAttendanceRows" :key="index" class="border-b border-border/50 last:border-0">
                    <td class="py-1.5 pr-3 text-right tabular-nums text-muted-foreground">{{ row.class_number ?? '—' }}</td>
                    <td class="py-1.5 pr-3">{{ row.name }}</td>
                    <td class="py-1.5 pr-3 text-right tabular-nums">{{ row.present }}</td>
                    <td class="py-1.5 pr-3 text-right tabular-nums">{{ row.absent }}</td>
                    <td class="py-1.5 text-right tabular-nums text-muted-foreground">{{ row.not_recorded }}</td>
                </tr>
            </tbody>
        </table>
    </div>

    <div v-if="studentAttendanceRows.length > 0" class="mt-3 overflow-x-auto">
        <table class="w-full min-w-[30rem] text-sm">
            <thead>
                <tr class="border-b border-border text-left text-xs text-muted-foreground">
                    <th class="py-1.5 pr-3 font-medium">Data</th>
                    <th class="py-1.5 pr-3 font-medium">Disciplina</th>
                    <th class="py-1.5 pr-3 font-medium">Turma/contexto</th>
                    <th class="py-1.5 pr-3 text-right font-medium">Aula n.º</th>
                    <th class="py-1.5 font-medium">Estado</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(row, index) in studentAttendanceRows" :key="index" class="border-b border-border/50 last:border-0">
                    <td class="py-1.5 pr-3 whitespace-nowrap tabular-nums">{{ row.date }}</td>
                    <td class="py-1.5 pr-3">{{ row.subject }}</td>
                    <td class="py-1.5 pr-3">{{ row.context_label }}</td>
                    <td class="py-1.5 pr-3 text-right tabular-nums text-muted-foreground">{{ rowLessonNumber(row) }}</td>
                    <td class="py-1.5">{{ attendanceStatusLabel(row.status) }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
