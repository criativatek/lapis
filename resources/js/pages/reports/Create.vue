<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Info, Lock } from '@lucide/vue';
import { computed, onMounted, ref, watch } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type Option = { value: string; label: string; description?: string };

type ClassRow = {
    id: number;
    ulid: string;
    label: string;
    subject: string;
    academic_year: string;
    // E15-6: leciona a turma sem ser observador — pode preparar a passagem de testemunho.
    can_handover?: boolean;
};

type CatalogueRow = {
    key: string;
    heading: string;
    module: string | null;
    default_included: boolean;
    needs_teacher_input: boolean;
    may_name_students: boolean;
    available: boolean;
    /** Só existe num relatório sobre o momento «final do ano». */
    year_end_only?: boolean;
    /** Se vem selecionada num relatório do final do ano; null: como em qualquer outro. */
    year_end_included?: boolean | null;
    /** O título num relatório do final do ano; `{period}` é o último período. */
    year_end_heading?: string | null;
};

type ContextPayload = {
    /** `consolidated`: o final consolidado em vigor desse período, quando existe. */
    periods: { id: number; label: string; consolidated?: { reference_date: string; href: string; moment?: string | null } | null }[];
    enrollments: { id: number; class_number: number | null; name: string }[];
    interimAssessments: { id: number; name: string; reference_date: string }[];
    /** M5: os momentos consolidados em vigor, pela ordem do histórico. Um sem leitura guardada vem desativado. */
    moments?: MomentOption[];
};

type MomentOption = {
    ulid: string;
    label: string;
    kind?: string;
    kind_label: string;
    reference_date: string;
    version: number;
    /** Um momento intercalar abre o relatório intercalar que já existe. */
    interim_assessment_id: number | null;
    usable: boolean;
    unavailable: string | null;
};

type RecordKind = { value: string; label: string; group: string };

type AcademicYearRow = { id: number; label: string };

type TemplateRow = {
    ulid: string;
    name: string;
    description: string | null;
    kind: string;
    kind_label: string;
    is_default: boolean;
    included: string[];
};

/**
 * Richer prefill hints, resolved and checked server-side — the same
 * mechanism `type` already is. Arriving from Acompanhamento do Aluno's
 * «Gerar relatório», this is how turma/aluno/período reach the form without
 * being re-picked by hand.
 */
type Preselected = { class_id: number; enrollment_id: number | null; academic_period_id: number | null };

const props = defineProps<{
    type: string;
    availableTypes: Option[];
    classes: ClassRow[];
    catalogue: CatalogueRow[];
    tones: Option[];
    academicYears: AcademicYearRow[];
    recordKinds: RecordKind[];
    templates: TemplateRow[];
    preferredTemplate: string | null;
    preselected: Preselected | null;
    // Whether there is a logo at all to offer putting on the document (§50).
    hasSchoolLogo: boolean;
    // E15-6: o dia de hoje na organização — o limite da data final da passagem de testemunho.
    today?: string;
}>();

// E15-6: a passagem de testemunho só se prepara nas turmas que se leciona sem ser observador.
const handoverType = 'class_handover';
const selectableClasses = computed(() =>
    props.type === handoverType ? props.classes.filter((row) => row.can_handover !== false) : props.classes,
);

function initialClassId(): number | null {
    const preselected = props.preselected?.class_id ?? null;

    if (preselected !== null && selectableClasses.value.some((row) => row.id === preselected)) {
        return preselected;
    }

    return selectableClasses.value[0]?.id ?? null;
}

/** As secções que vêm selecionadas: as do relatório do final do ano, ou as de qualquer outro. */
function defaultSections(yearEnd: boolean): string[] {
    return props.catalogue
        .filter((row) => (yearEnd || !row.year_end_only) && (yearEnd ? (row.year_end_included ?? row.default_included) : row.default_included))
        .map((row) => row.key);
}

const form = useForm({
    type: props.type,
    class_id: initialClassId(),
    academic_year_id: props.academicYears[0]?.id ?? null,
    academic_period_id: props.preselected?.academic_period_id ?? null,
    enrollment_id: props.preselected?.enrollment_id ?? null,
    interim_assessment_id: null as number | null,
    // M5: a versão do momento consolidado em que o relatório se apoia (o ulid).
    moment: null as string | null,
    tone: props.tones[0]?.value ?? 'objective',
    title: '',
    sections: defaultSections(false),
    name_students: false,
    // §50: the logo is an explicit decision about this document, never a
    // consequence of the school having uploaded one.
    show_logo: false,
    // EE21: as notas das exceções à aplicação só entram por escolha expressa.
    exception_notes: false,
    // §17: pre-selected, so the common case needs no choice.
    template: props.preferredTemplate ?? '',
    // Registos only.
    kinds: [] as string[],
    starts_on: '',
    ends_on: '',
    detailed: false,
    // Passagem de testemunho só: a nota de quem passa a turma.
    handover_note: '',
});

const context = ref<ContextPayload>({ periods: [], enrollments: [], interimAssessments: [], moments: [] });
const loadingContext = ref(false);

async function loadContext(classId: number | null) {
    if (classId === null) {
        context.value = { periods: [], enrollments: [], interimAssessments: [], moments: [] };

        return;
    }

    const target = props.classes.find((row) => row.id === classId);

    if (!target) {
        return;
    }

    loadingContext.value = true;

    try {
        const response = await fetch(`/reports/contexto/${target.ulid}`, {
            headers: { Accept: 'application/json' },
        });
        context.value = (await response.json()) as ContextPayload;
    } finally {
        loadingContext.value = false;
    }
}

// The initial load runs from `onMounted`, not an immediate watcher: it fetches
// the class context over the network, and `onMounted` never fires during SSR
// (unlike `setup()`, which does) — a relative fetch URL there has no origin to
// resolve against and crashes the SSR process. The prefill from `preselected`
// survives this first load because it only reads `form.class_id`, never resets
// it. Any class change the teacher makes afterwards clears período/aluno, because
// a different turma invalidates both.
onMounted(() => {
    void loadContext(form.class_id).then(applyRequestedMoment);
});

watch(
    () => form.class_id,
    (classId) => {
        form.academic_period_id = null;
        form.enrollment_id = null;
        form.interim_assessment_id = null;
        form.moment = null;
        base.value = 'current';
        chosenMoment.value = '';

        void loadContext(classId);
    },
);

// Changing type reloads the page so the catalogue matches: which sections exist
// is a property of the type, and guessing it in the browser would let the form
// offer sections the server would then drop.
watch(
    () => form.type,
    (type) => {
        if (type !== props.type) {
            router.get('/reports/novo', { type }, { preserveScroll: true });
        }
    },
);

const isStudentReport = computed(() => form.type === 'student');
const isRecordsReport = computed(() => form.type === 'records');
// A school-wide report has no class: it aggregates across all of them (§24).
const isSchoolReport = computed(() => form.type === 'school');
// E15-6: a síntese de passagem de testemunho — um intervalo de datas, sem tom nem modelo.
const isHandover = computed(() => form.type === handoverType);

// The detailed chronology is the section that lists records one by one, so the
// checkbox and the section have to agree — ticking one without the other would
// produce a report that promises a listing and prints none.
watch(
    () => form.detailed,
    (detailed) => {
        const key = 'records_timeline';
        const index = form.sections.indexOf(key);

        if (detailed && index === -1) {
            form.sections.push(key);
        } else if (!detailed && index !== -1) {
            form.sections.splice(index, 1);
        }
    },
);

function toggleKind(value: string) {
    const index = form.kinds.indexOf(value);

    if (index === -1) {
        form.kinds.push(value);
    } else {
        form.kinds.splice(index, 1);
    }
}

// M5: a base do relatório. «Situação atual» lê os dados de hoje; «Momento consolidado» lê o que
// o momento guardou e nunca o reconstrói a partir dos números de hoje, por isso o período
// deixa de se escolher. Um momento intercalar abre a avaliação intercalar que o guarda.
const base = ref<'current' | 'moment'>('current');
const chosenMoment = ref('');

// Os momentos que se oferecem: num relatório individual, sem os intercalares (não têm esse caminho).
// Uma intercalar em vigor que nenhum momento aponta (nunca devia existir) continua a poder escolher-se.
const momentOptions = computed<MomentOption[]>(() => {
    const moments = (context.value.moments ?? []).filter((row) => !isStudentReport.value || row.interim_assessment_id === null);
    const covered = new Set(moments.map((row) => row.interim_assessment_id).filter((id): id is number => id !== null));
    const loose = isStudentReport.value
        ? []
        : context.value.interimAssessments
              .filter((row) => !covered.has(row.id))
              .map((row): MomentOption => ({
                  ulid: `interim:${row.id}`,
                  label: row.name,
                  kind_label: 'Intercalar',
                  reference_date: row.reference_date,
                  version: 1,
                  interim_assessment_id: row.id,
                  usable: true,
                  unavailable: null,
              }));

    return [...moments, ...loose];
});

// O relatório do fim do ano: o momento «final do ano» como base. Só nele existem as secções do
// fecho do ano, e nele as que dizem só a estatística do último período vêm desligadas.
const isYearEnd = computed(() => {
    const option = base.value === 'moment' ? momentOptions.value.find((row) => row.ulid === chosenMoment.value) : undefined;

    return option?.kind === 'year_final' && option.interim_assessment_id === null;
});

const visibleCatalogue = computed(() => props.catalogue.filter((row) => !row.year_end_only || isYearEnd.value));

// O último período identifica a estatística das secções que só a dizem a ela.
const lastPeriodLabel = computed(
    () => context.value.periods.find((row) => row.consolidated?.moment === chosenMoment.value)?.label
        ?? context.value.periods.at(-1)?.label
        ?? 'último período',
);

function rowHeading(row: CatalogueRow): string {
    return isYearEnd.value && typeof row.year_end_heading === 'string' ? row.year_end_heading.replace('{period}', lastPeriodLabel.value) : row.heading;
}

// A ligação «Relatório de fim de ano» (cartão do momento) traz `momento=<ulid>`: assim que o
// contexto da turma chega, o momento fica escolhido como base. É uma sugestão, nunca uma ordem.
function applyRequestedMoment() {
    const requested = new URLSearchParams(window.location.search).get('momento');
    const option = requested === null ? undefined : momentOptions.value.find((row) => row.ulid === requested);

    if (option !== undefined && option.usable) {
        base.value = 'moment';
        chosenMoment.value = option.ulid;
    }
}

const showBase = computed(() => !isHandover.value && !isSchoolReport.value && !isRecordsReport.value && momentOptions.value.length > 0);

function momentLabel(option: MomentOption): string {
    const date = option.reference_date.split('-').reverse().join('/');
    const text = `${option.label} · ${option.kind_label} · ${date} · versão ${option.version}`;

    return option.usable ? text : `${text} — ${option.unavailable ?? ''}`;
}

function chooseBase(value: 'current' | 'moment') {
    base.value = value;

    if (value === 'current') {
        chosenMoment.value = '';
    }
}

watch([base, chosenMoment, momentOptions], () => {
    const option = base.value === 'moment' ? momentOptions.value.find((row) => row.ulid === chosenMoment.value) : undefined;

    form.interim_assessment_id = option?.interim_assessment_id ?? null;
    form.moment = option !== undefined && option.interim_assessment_id === null ? option.ulid : null;

    if (option !== undefined) {
        form.academic_period_id = null;
    }
});

// A report built on a photograph reads the photograph and never reconstructs it
// from today's numbers, so the two choices are mutually exclusive.
watch(
    () => form.interim_assessment_id,
    (value) => {
        if (value !== null) {
            form.academic_period_id = null;
        }
    },
);

function toggleSection(key: string, available: boolean) {
    if (!available) {
        return;
    }

    const index = form.sections.indexOf(key);

    if (index === -1) {
        form.sections.push(key);
    } else {
        form.sections.splice(index, 1);
    }
}

// Um relatório lê a situação atual; a Pauta consolidada guarda a do dia em que o foi. Só informa.
const consolidated = computed(() =>
    isHandover.value || form.interim_assessment_id !== null || form.moment !== null
        ? null
        : (context.value.periods.find((row) => row.id === form.academic_period_id)?.consolidated ?? null),
);

// A ação do aviso: só quando o momento guardou a leitura (e, num relatório individual, quando serve).
function useConsolidated() {
    const ulid = consolidated.value?.moment ?? null;

    if (ulid === null) {
        return;
    }

    base.value = 'moment';
    chosenMoment.value = ulid;
}

const chosenTemplate = computed(() => props.templates.find((row) => row.ulid === form.template) ?? null);

// Quando o momento escolhido passa (ou deixa) de ser o do fim do ano, a lista volta ao que vem
// selecionado em cada caso. NO FIM DO ANO o modelo só arruma: os modelos foram feitos para
// relatórios de período e não conhecem as secções anuais, por isso valem as do fim do ano (como
// no servidor). Fora dele, com um modelo escolhido, só se tiram as secções do fecho do ano.
watch(isYearEnd, (yearEnd) => {
    if (yearEnd || chosenTemplate.value === null) {
        form.sections = defaultSections(yearEnd);

        return;
    }

    const yearEndOnly = new Set(props.catalogue.filter((row) => row.year_end_only).map((row) => row.key));
    form.sections = form.sections.filter((key) => !yearEndOnly.has(key));
});

// Picking a template moves the checklist to what it turns on, so the screen
// shows what the report will actually contain. Only sections this plan allows
// survive — the server filters again regardless (§23).
watch(
    () => form.template,
    () => {
        const template = chosenTemplate.value;

        form.sections = template === null || isYearEnd.value
            ? defaultSections(isYearEnd.value)
            : props.catalogue
                .filter((row) => row.available && template.included.includes(row.key) && (isYearEnd.value || !row.year_end_only))
                .map((row) => row.key);
    },
    { immediate: true },
);

const namesStudentsSections = computed(() =>
    props.catalogue.filter((row) => row.may_name_students && form.sections.includes(row.key)),
);

function submit() {
    form.post('/reports');
}
</script>

<template>
    <Head title="Novo relatório" />

    <div class="mx-auto w-full max-w-3xl space-y-8 p-4">
        <Link href="/reports" class="text-sm text-muted-foreground hover:underline">← Relatórios</Link>

        <Heading
            title="Novo relatório"
            description="Escolha o tipo, o contexto e as secções. O texto é gerado a seguir e fica editável."
        />

        <form class="space-y-8" @submit.prevent="submit">
            <!-- 1 ------------------------------------------------------ tipo -->
            <section class="space-y-3">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-muted-foreground">1. Tipo</h2>

                <div class="grid gap-2 sm:grid-cols-2">
                    <label
                        v-for="option in availableTypes"
                        :key="option.value"
                        class="flex cursor-pointer items-center gap-3 rounded-lg border p-3 text-sm"
                        :class="form.type === option.value ? 'border-primary bg-primary/5' : 'border-border'"
                    >
                        <input v-model="form.type" type="radio" :value="option.value" class="size-4" />
                        <span class="font-medium">{{ option.label }}</span>
                    </label>
                </div>
            </section>

            <!-- 2 --------------------------------------------------- contexto -->
            <section class="space-y-4">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-muted-foreground">2. Contexto</h2>

                <div v-if="isSchoolReport" class="grid gap-2">
                    <Label for="year">Ano letivo</Label>
                    <select
                        id="year"
                        v-model.number="form.academic_year_id"
                        class="h-9 rounded-md border border-border bg-background px-2 text-sm"
                    >
                        <option v-for="year in academicYears" :key="year.id" :value="year.id">{{ year.label }}</option>
                    </select>
                    <p class="text-xs text-muted-foreground">
                        Um relatório de escola é sempre agregado: não identifica alunos nem ordena turmas,
                        disciplinas ou docentes por desempenho.
                    </p>
                </div>

                <div v-else class="grid gap-2">
                    <Label for="class">Turma</Label>
                    <select
                        id="class"
                        v-model.number="form.class_id"
                        class="h-9 rounded-md border border-border bg-background px-2 text-sm"
                    >
                        <option v-if="isRecordsReport" :value="null">Todas as minhas turmas</option>
                        <option v-for="schoolClass in selectableClasses" :key="schoolClass.id" :value="schoolClass.id">
                            {{ schoolClass.label }} · {{ schoolClass.subject }} · {{ schoolClass.academic_year }}
                        </option>
                    </select>
                    <p v-if="isHandover && selectableClasses.length === 0" class="text-xs text-muted-foreground" data-testid="handover-no-classes">
                        A passagem de testemunho prepara-se nas turmas que leciona como titular ou coprofessor. Numa
                        turma que só observa, pode ler a que o professor da turma preparar.
                    </p>
                    <p v-else-if="isHandover" class="text-xs text-muted-foreground" data-testid="handover-intro">
                        Para quem vai assumir a turma: a situação da turma, a matéria lecionada, a avaliação feita e
                        por fazer, as medidas em curso, os alunos a acompanhar e as pendências — só o que está
                        registado, sem inteligência artificial. Nunca entram lembretes pessoais, o caderno da turma,
                        comentários dos elementos de avaliação, sequências de aulas, motivos de ausência nem o acompanhamento individual
                        dos alunos.
                    </p>
                </div>

                <div v-if="isStudentReport" class="grid gap-2">
                    <Label for="enrollment">Aluno</Label>
                    <select
                        id="enrollment"
                        v-model.number="form.enrollment_id"
                        class="h-9 rounded-md border border-border bg-background px-2 text-sm"
                        :disabled="loadingContext"
                    >
                        <option :value="null">Selecione um aluno</option>
                        <option
                            v-for="enrollment in context.enrollments"
                            :key="enrollment.id"
                            :value="enrollment.id"
                        >
                            {{ enrollment.class_number ? `${enrollment.class_number}. ` : '' }}{{ enrollment.name }}
                        </option>
                    </select>
                </div>

                <div v-if="!isSchoolReport" class="grid gap-2">
                    <Label for="period">{{ isHandover ? 'Período de referência' : 'Período' }}</Label>
                    <select
                        id="period"
                        v-model.number="form.academic_period_id"
                        class="h-9 rounded-md border border-border bg-background px-2 text-sm"
                        :disabled="loadingContext || form.interim_assessment_id !== null || form.moment !== null"
                    >
                        <option :value="null">
                            {{ isHandover ? 'Do início do ano letivo até hoje' : 'Ano letivo até ao momento' }}
                        </option>
                        <option v-for="period in context.periods" :key="period.id" :value="period.id">
                            {{ period.label }}
                        </option>
                    </select>
                    <p v-if="consolidated" class="rounded-md border border-border bg-muted/30 px-3 py-2 text-xs" role="status" data-testid="report-consolidated">
                        Este período tem um momento consolidado a {{ consolidated.reference_date.split('-').reverse().join('/') }}. Um relatório com a situação atual pode
                        apresentar números diferentes.
                        <a :href="consolidated.href" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center text-primary underline underline-offset-4 sm:min-h-0">Ver o momento (abre noutro separador)</a>
                        <Button
                            v-if="consolidated.moment && showBase"
                            type="button"
                            variant="outline"
                            size="sm"
                            class="ml-2"
                            data-testid="report-use-consolidated"
                            @click="useConsolidated"
                        >
                            Usar o momento consolidado
                        </Button>
                    </p>
                    <p v-if="isHandover" class="text-xs text-muted-foreground">
                        Um período que ainda decorre lê-se até hoje. Em alternativa, indique as duas datas abaixo.
                    </p>
                    <p v-else class="text-xs text-muted-foreground">
                        O relatório indica sempre o âmbito temporal. Se o resultado que responde por este momento
                        for o acumulado, a frase di-lo pelo nome — «Média Ponderada Acumulada».
                    </p>
                </div>

                <!-- E15-6: o intervalo da passagem de testemunho. As datas, se vierem,
                     prevalecem sobre o período; a final nunca passa de hoje. -->
                <div v-if="isHandover" class="grid gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="handover-starts-on">De (opcional)</Label>
                        <Input
                            id="handover-starts-on"
                            v-model="form.starts_on"
                            type="date"
                            :max="form.ends_on || today"
                            :aria-invalid="form.errors.starts_on ? 'true' : undefined"
                        />
                        <p v-if="form.errors.starts_on" class="text-xs text-destructive" role="alert">
                            {{ form.errors.starts_on }}
                        </p>
                    </div>
                    <div class="grid gap-2">
                        <Label for="handover-ends-on">Até (opcional)</Label>
                        <Input
                            id="handover-ends-on"
                            v-model="form.ends_on"
                            type="date"
                            :max="today"
                            :aria-invalid="form.errors.ends_on ? 'true' : undefined"
                        />
                        <p v-if="form.errors.ends_on" class="text-xs text-destructive" role="alert">
                            {{ form.errors.ends_on }}
                        </p>
                    </div>
                </div>

                <!-- M5: a base do relatório. A sugestão do momento consolidado nunca é obrigatória. -->
                <fieldset v-if="showBase" class="grid gap-2" data-testid="report-base">
                    <legend class="text-sm font-medium">Base do relatório</legend>
                    <div class="flex flex-wrap gap-4">
                        <label class="flex min-h-11 items-center gap-2 text-sm sm:min-h-0">
                            <input type="radio" name="report-base" :checked="base === 'current'" @change="chooseBase('current')" />
                            Situação atual
                        </label>
                        <label class="flex min-h-11 items-center gap-2 text-sm sm:min-h-0">
                            <input type="radio" name="report-base" :checked="base === 'moment'" @change="chooseBase('moment')" />
                            Momento consolidado
                        </label>
                    </div>
                    <template v-if="base === 'moment'">
                        <Label for="moment">Momento</Label>
                        <select
                            id="moment"
                            v-model="chosenMoment"
                            class="h-9 rounded-md border border-border bg-background px-2 text-sm"
                            :aria-invalid="form.errors.moment ? 'true' : undefined"
                        >
                            <option value="">Selecione um momento</option>
                            <option v-for="option in momentOptions" :key="option.ulid" :value="option.ulid" :disabled="!option.usable">
                                {{ momentLabel(option) }}
                            </option>
                        </select>
                        <p v-if="form.errors.moment" class="text-xs text-destructive" role="alert">{{ form.errors.moment }}</p>
                        <p class="text-xs text-muted-foreground">
                            Os resultados são os que o momento guardou e não mudam. Os registos, as medidas, a assiduidade e as aulas
                            leem-se no dia, limitados ao intervalo do momento.
                        </p>
                    </template>
                    <p v-else class="text-xs text-muted-foreground">
                        Os números calculam-se com os dados de hoje e podem mudar até finalizar o relatório.
                    </p>
                </fieldset>

                <!-- §21: an interval is what a logbook question is really
                     about. Offered instead of a period, not beside it. -->
                <template v-if="isRecordsReport">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="grid gap-2">
                            <Label for="starts-on">De (opcional)</Label>
                            <Input id="starts-on" v-model="form.starts_on" type="date" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="ends-on">Até (opcional)</Label>
                            <Input id="ends-on" v-model="form.ends_on" type="date" />
                        </div>
                    </div>

                    <div class="grid gap-2">
                        <Label>Tipos de registo</Label>
                        <p class="text-xs text-muted-foreground">
                            Sem seleção, o relatório inclui todos os tipos.
                        </p>
                        <div class="grid gap-1.5 sm:grid-cols-2">
                            <label
                                v-for="kind in recordKinds"
                                :key="kind.value"
                                class="flex items-center gap-2 text-sm"
                            >
                                <input
                                    type="checkbox"
                                    class="size-4"
                                    :checked="form.kinds.includes(kind.value)"
                                    @change="toggleKind(kind.value)"
                                />
                                <span>{{ kind.label }}</span>
                            </label>
                        </div>
                    </div>

                    <label class="flex items-start gap-2 text-sm">
                        <input v-model="form.detailed" type="checkbox" class="mt-0.5 size-4" />
                        <span>
                            <span class="block font-medium">Incluir cronologia detalhada</span>
                            <span class="block text-xs text-muted-foreground">
                                Lista cada registo com data e descrição. Sem isto, o relatório apresenta apenas a
                                síntese.
                            </span>
                        </span>
                    </label>
                </template>

                <div class="grid gap-2">
                    <Label for="title">Título (opcional)</Label>
                    <Input id="title" v-model="form.title" placeholder="Gerado automaticamente se deixar em branco" />
                </div>
            </section>

            <!-- 3 ---------------------------------------------------- modelo -->
            <section v-if="templates.length > 0" class="space-y-3">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-muted-foreground">3. Modelo</h2>

                <div class="grid gap-2">
                    <select
                        v-model="form.template"
                        class="h-9 rounded-md border border-border bg-background px-2 text-sm"
                        aria-label="Modelo de relatório"
                    >
                        <option value="">Sem modelo — estrutura padrão</option>
                        <option v-for="template in templates" :key="template.ulid" :value="template.ulid">
                            {{ template.name }} ({{ template.kind_label }})
                        </option>
                    </select>
                    <p v-if="chosenTemplate?.description" class="text-xs text-muted-foreground">
                        {{ chosenTemplate.description }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        O modelo define a estrutura inicial. Depois de criado, pode reorganizar este relatório sem
                        alterar o modelo.
                    </p>
                </div>
            </section>

            <!-- 4 --------------------------------------------------- secções -->
            <section class="space-y-3">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                    {{ templates.length > 0 ? '4.' : '3.' }} Secções
                </h2>

                <ul class="divide-y divide-border overflow-hidden rounded-lg border border-border">
                    <li
                        v-for="row in visibleCatalogue"
                        :key="row.key"
                        class="flex items-start gap-3 px-4 py-3"
                        :class="row.available ? '' : 'bg-muted/30'"
                    >
                        <input
                            :id="`section-${row.key}`"
                            type="checkbox"
                            class="mt-0.5 size-4 shrink-0"
                            :checked="form.sections.includes(row.key)"
                            :disabled="!row.available"
                            @change="toggleSection(row.key, row.available)"
                        />
                        <label :for="`section-${row.key}`" class="min-w-0 flex-1 text-sm">
                            <span class="flex flex-wrap items-center gap-2">
                                <span :class="row.available ? 'font-medium' : 'font-medium text-muted-foreground'">
                                    {{ rowHeading(row) }}
                                </span>
                                <span
                                    v-if="!row.available"
                                    class="inline-flex items-center gap-1 rounded-full bg-muted px-2 py-0.5 text-[11px] text-muted-foreground"
                                >
                                    <Lock class="size-3" />
                                    Plano Pro
                                </span>
                                <span
                                    v-if="row.may_name_students"
                                    class="rounded-full bg-amber-500/10 px-2 py-0.5 text-[11px] text-amber-700 dark:text-amber-400"
                                >
                                    Pode identificar alunos
                                </span>
                            </span>
                            <span v-if="row.needs_teacher_input && isHandover" class="mt-0.5 block text-xs text-muted-foreground">
                                É o texto que escrever abaixo ou, depois, no rascunho. Sem nota, a secção não aparece.
                            </span>
                            <span v-else-if="row.needs_teacher_input" class="mt-0.5 block text-xs text-muted-foreground">
                                Depende do que indicar na caracterização — não é inferida dos dados.
                            </span>
                        </label>
                    </li>
                </ul>

                <!-- Numa passagem de testemunho a pergunta faz-se sempre: as secções das
                     medidas e dos alunos a acompanhar vêm ligadas e só contam; é esta
                     escolha, e só ela, que as faz listar alunos (E15-6). -->
                <div
                    v-if="isHandover || namesStudentsSections.length > 0"
                    class="flex items-start gap-3 rounded-lg border border-amber-500/30 bg-amber-500/5 p-3 text-sm"
                >
                    <Info class="mt-0.5 size-4 shrink-0 text-amber-600" />
                    <label class="flex-1">
                        <span class="flex items-center gap-2 font-medium">
                            <input v-model="form.name_students" type="checkbox" class="size-4" />
                            Permitir identificar alunos pelo nome
                        </span>
                        <span v-if="isHandover" class="mt-1 block text-xs text-muted-foreground">
                            Sem isto, as medidas e os alertas saem contados, sem identificar alunos. Com isto, o
                            documento lista os alunos com medidas, com adaptações à avaliação e com alertas por tratar.
                        </span>
                        <span v-else class="mt-1 block text-xs text-muted-foreground">
                            Sem isto, as secções selecionadas descrevem situações sem identificar quem. Um relatório
                            de turma é agregado por omissão.
                        </span>
                    </label>
                </div>

                <label v-if="form.sections.includes('student_measures')" class="block rounded-lg border border-border p-3 text-sm" data-testid="report-exception-notes">
                    <span class="flex items-center gap-2 font-medium">
                        <input v-model="form.exception_notes" type="checkbox" class="size-4" />
                        Incluir as notas das exceções à aplicação de adaptações
                    </span>
                    <span class="mt-1 block text-xs text-muted-foreground">
                        Sem isto, entra só o facto: o elemento de avaliação, a data e o que aconteceu.
                    </span>
                </label>

                <!-- §50: offered only where there is a logo to put on it, so a
                     school that never uploaded one is not asked about it. -->
                <div v-if="hasSchoolLogo" class="rounded-lg border border-border p-3 text-sm">
                    <label class="block">
                        <span class="flex items-center gap-2 font-medium">
                            <input v-model="form.show_logo" type="checkbox" class="size-4" />
                            Incluir o logótipo da escola
                        </span>
                        <span class="mt-1 block text-xs text-muted-foreground">
                            Por omissão o cabeçalho leva apenas o nome e os contactos da escola. O logótipo entra
                            quando este documento é institucional.
                        </span>
                    </label>
                </div>
            </section>

            <!-- E15-6: a nota de quem passa a turma, já aqui (pode escrevê-la depois). -->
            <section v-if="isHandover" class="space-y-3">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                    {{ templates.length > 0 ? '5.' : '4.' }} Nota de quem passa a turma
                </h2>

                <div class="grid gap-2">
                    <Label for="handover-note">Nota (opcional)</Label>
                    <textarea
                        id="handover-note"
                        v-model="form.handover_note"
                        rows="5"
                        maxlength="5000"
                        class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm"
                        placeholder="O que quem assume a turma precisa de saber e os registos não dizem."
                        :aria-invalid="form.errors.handover_note ? 'true' : undefined"
                    />
                    <p v-if="form.errors.handover_note" class="text-xs text-destructive" role="alert">
                        {{ form.errors.handover_note }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        Texto seu, tal como o escrever. Fica guardado cifrado e lê-o quem leciona a turma; nunca é
                        enviado a um motor de inteligência artificial.
                    </p>
                </div>
            </section>

            <!-- 5 ---------------------------------------------------- registo -->
            <section v-if="tones.length > 1 && !isHandover" class="space-y-3">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                    {{ templates.length > 0 ? '5.' : '4.' }} Registo
                </h2>

                <div class="grid gap-2">
                    <label
                        v-for="tone in tones"
                        :key="tone.value"
                        class="flex cursor-pointer items-start gap-3 rounded-lg border p-3 text-sm"
                        :class="form.tone === tone.value ? 'border-primary bg-primary/5' : 'border-border'"
                    >
                        <input v-model="form.tone" type="radio" :value="tone.value" class="mt-0.5 size-4" />
                        <span>
                            <span class="block font-medium">{{ tone.label }}</span>
                            <span class="block text-xs text-muted-foreground">{{ tone.description }}</span>
                        </span>
                    </label>
                </div>
            </section>

            <div class="flex items-center gap-3 border-t border-border pt-6">
                <Button
                    type="submit"
                    :disabled="
                        form.processing ||
                        (isSchoolReport ? form.academic_year_id === null : !isRecordsReport && form.class_id === null)
                    "
                >
                    Gerar rascunho
                </Button>
                <Button variant="ghost" as-child>
                    <Link href="/reports">Cancelar</Link>
                </Button>
            </div>
        </form>
    </div>
</template>
