<script setup lang="ts">
import { Link, router, useForm } from '@inertiajs/vue3';
import { createReusableTemplate } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useUnsavedForm } from '@/composables/useUnsavedForms';
import { capitalizeFirst } from '@/lib/text';
import type {
    BusyTime,
    DefaultValidity,
    SupportCandidates,
    SupportParticipantRow,
    TimePrefill,
    TimetableActivity,
    TimetableActivityKindOption,
    TimetableClassOption,
} from './types';
import { WEEKDAYS } from './types';

/**
 * «OUTRAS ATIVIDADES» (0.168.0; 0.170.0): direção de turma, apoio a alunos,
 * clubes, reuniões, coordenação. Não são aulas — não geram aulas nem
 * assiduidade e não entram na numeração das lições. Ficam no horário do
 * professor, numa tabela própria, e cada sessão tem o seu sumário.
 *
 * Eliminar uma atividade que já tem sessões com registos NÃO a apaga: fecha-a
 * a partir de uma data e o histórico fica. O diálogo di-lo antes de confirmar.
 *
 * A VARIANTE DOS APOIOS (`variant="support"`, contributo 2 de uma professora de Educação
 * Especial): aberto a partir de «Educação Especial e Inclusão», é o MESMO componente, com o
 * MESMO pedido ao servidor e as MESMAS regras — muda só a apresentação. O título e a descrição
 * falam de apoios; os ALUNOS QUE ACOMPANHA vêm primeiro, à vista e com um toque cada (tenham
 * ou não turma com quem marca); seguem-se a modalidade do apoio, o dia e as horas, o local e
 * a vigência; o que é do Horário geral (o nome com que aparece no horário, a turma, a
 * numeração) fica recolhido em «Mais opções», com o nome já preenchido. No Horário geral
 * (sem `variant`) o diálogo é exatamente o de sempre — TimetableActivityDialog.test.ts
 * guarda o retrato.
 */
const props = defineProps<{
    open: boolean;
    /** `null` = atividade nova. */
    activity: TimetableActivity | null;
    kinds: TimetableActivityKindOption[];
    classes: TimetableClassOption[];
    defaultDay?: number;
    /** Hoje (`Y-m-d`, do servidor): a data por omissão de «deixa de vigorar a partir de». */
    today?: string;
    /**
     * Onde se guarda. Por omissão o Horário; a área do Acompanhamento aponta para
     * as suas rotas (as mesmas ações, atrás do outro módulo).
     */
    endpoint?: string;
    /**
     * Os apoios (E13, EE08): com as modalidades presentes, um apoio a alunos ganha
     * modalidade, local e participantes. Ausentes, o diálogo é o de sempre.
     */
    modalities?: { value: string; label: string }[];
    candidates?: SupportCandidates;
    /**
     * «AGENDAR» UM APOIO POR AGENDAR (continuidade, §10.19): numa atividade nova, o apoio já
     * vem com o aluno, a modalidade e a data de entrada. Nunca o dia, a hora nem o local de
     * quem acompanhava antes — esses escolhe-os quem agenda.
     */
    prefill?: { student: { ulid: string; identification: string }; modality: string | null; starts_on: string } | null;
    /** A CÉLULA LIVRE da grelha (0.267.0): numa atividade nova, o dia e as horas já postos — e editáveis. */
    time?: TimePrefill | null;
    /** O que já está marcado nessa semana, para avisar ANTES de guardar. Nunca impede: quem recusa é o servidor. */
    busy?: BusyTime[];
    /**
     * A vigência que uma atividade NOVA propõe (0.276.0): o ano letivo do contexto, nunca com o início antes de
     * hoje. As duas datas são editáveis e vazias significam «sem limite».
     */
    defaultValidity?: DefaultValidity | null;
    /**
     * «DUPLICAR» (0.276.0): numa atividade nova, o formulário abre já preenchido com a configuração desta — tipo,
     * designação, turma, dia, horas, numeração, modalidade, local e participantes que ainda contam — para editar
     * antes de gravar. Nunca leva sessões nem registos; a vigência é a por omissão, e não a da origem.
     */
    template?: TimetableActivity | null;
    /** `support`: a apresentação dos apoios de «Educação Especial e Inclusão». Por omissão, a do Horário. */
    variant?: 'timetable' | 'support';
}>();

const emit = defineEmits<{ 'update:open': [value: boolean] }>();

const form = useForm<{
    kind: string;
    title: string;
    class_ulid: string;
    day_of_week: number;
    starts_at: string;
    ends_at: string;
    starts_on: string;
    ends_on: string;
    numbering_enabled: boolean;
    numbering_start: number | string;
    modality: string;
    location: string;
}>({
    modality: '',
    location: '',
    kind: 'other',
    title: '',
    class_ulid: '',
    day_of_week: 1,
    starts_at: '',
    ends_at: '',
    starts_on: '',
    ends_on: '',
    numbering_enabled: false,
    numbering_start: 1,
});

const ACCOMPANIED_GROUP = 'Alunos que acompanho';

const participants = ref<SupportParticipantRow[]>([]);
const addStudent = ref('');
const isSupport = computed(
    () => props.modalities !== undefined && form.kind === 'student_support',
);
const base = computed(() => props.endpoint ?? '/timetable-activities');
/**
 * Alvos de toque: 44 px em ecrãs estreitos sempre; na área do Acompanhamento (com as
 * modalidades) também em ecrãs largos. O Horário mantém o tamanho de sempre a partir de `sm:`.
 */
const compactFromSm = computed(() => props.modalities === undefined);

/** A apresentação dos apoios: só muda o que se vê e por que ordem. */
const support = computed(() => props.variant === 'support');
/** O nome que o diálogo propôs para o apoio; enquanto ninguém o mudar, acompanha a modalidade. */
const SUPPORT_TITLE = 'Apoio';
const proposedTitle = ref('');
const moreOpen = ref(false);
/** O que o diálogo tinha quando abriu (variante dos apoios): ver «Alterações por guardar», abaixo. */
const baseline = ref('');

// Os blocos que as duas apresentações partilham, escritos uma vez e postos na ordem de cada uma.
const [DefineClass, ReuseClass] = createReusableTemplate();
const [DefineSchedule, ReuseSchedule] = createReusableTemplate();
const [DefineValidity, ReuseValidity] = createReusableTemplate();
const [DefineNumbering, ReuseNumbering] = createReusableTemplate();

const confirmingDelete = ref(false);
const effectiveFrom = ref('');
const removeError = ref<string | null>(null);
const recordsCount = computed(() => props.activity?.records_count ?? 0);

watch(
    () => [props.open, props.activity?.ulid] as const,
    ([isOpen]) => {
        if (!isOpen) {
            return;
        }

        confirmingDelete.value = false;
        removeError.value = null;
        effectiveFrom.value = props.today ?? '';
        form.clearErrors();
        form.kind = props.activity?.kind ?? props.kinds[0]?.value ?? 'other';
        form.title = props.activity?.title ?? '';
        form.class_ulid = props.activity?.school_class?.ulid ?? '';
        form.day_of_week = props.activity?.day_of_week ?? props.time?.day_of_week ?? props.defaultDay ?? 1;
        form.starts_at = props.activity?.starts_at ?? props.time?.starts_at ?? '';
        form.ends_at = props.activity?.ends_at ?? props.time?.ends_at ?? '';
        // Só uma atividade NOVA propõe a vigência do ano; uma que existe mostra a sua (vazia = sem limite).
        form.starts_on = props.activity ? (props.activity.starts_on ?? '') : (props.defaultValidity?.starts_on ?? '');
        form.ends_on = props.activity ? (props.activity.ends_on ?? '') : (props.defaultValidity?.ends_on ?? '');
        form.numbering_enabled = props.activity?.numbering_enabled ?? false;
        form.numbering_start = props.activity?.numbering_start ?? 1;
        form.modality = props.activity?.modality ?? '';
        form.location = props.activity?.location ?? '';
        participants.value = (props.activity?.participants ?? []).map((row) => ({ ...row }));
        addStudent.value = '';

        if (props.activity === null && props.template) {
            applyTemplate(props.template);
        }

        if (props.activity === null && props.prefill) {
            form.kind = 'student_support';
            form.modality = props.prefill.modality ?? '';
            form.starts_on = props.prefill.starts_on;
            participants.value = [
                {
                    ulid: null,
                    student: props.prefill.student.ulid,
                    identification: props.prefill.student.identification,
                    starts_on: props.prefill.starts_on,
                    ends_on: null,
                },
            ];
        }

        if (support.value) {
            // Um apoio é sempre um apoio a alunos, e nasce já com um nome para o horário.
            proposedTitle.value = '';
            moreOpen.value = false;

            if (props.activity === null) {
                form.kind = 'student_support';

                // Duplicar mantém a designação da origem; só um apoio novo propõe o nome da modalidade.
                if (!props.template) {
                    proposedTitle.value = modalityLabel(form.modality) ?? SUPPORT_TITLE;
                    form.title = proposedTitle.value;
                }
            }

            baseline.value = snapshot();
        }
    },
    { immediate: true },
);

/** O formulário de uma atividade nova, com a configuração da que se duplica (sem datas de vigência nem registos). */
function applyTemplate(template: TimetableActivity): void {
    form.kind = template.kind;
    form.title = template.title;
    form.class_ulid = template.school_class?.ulid ?? '';
    form.day_of_week = props.time?.day_of_week ?? template.day_of_week;
    form.starts_at = props.time?.starts_at ?? template.starts_at;
    form.ends_at = props.time?.ends_at ?? template.ends_at;
    form.numbering_enabled = template.numbering_enabled ?? false;
    form.numbering_start = template.numbering_start ?? 1;
    form.modality = template.modality ?? '';
    form.location = template.location ?? '';
    // Só quem ainda conta a partir do início da vigência proposta, e com a entrada nunca antes dele.
    const from = form.starts_on !== '' ? form.starts_on : (props.today ?? '');
    participants.value = (template.participants ?? [])
        .filter((row) => row.ends_on === null || row.ends_on === '' || row.ends_on >= from)
        .map((row) => ({ ...row, ulid: null, starts_on: row.starts_on > from ? row.starts_on : from }));
}

/** As marcações da semana que se cruzam com o dia e as horas escritos. */
const clashes = computed(() =>
    form.starts_at === '' || form.ends_at === '' || form.ends_at <= form.starts_at
        ? []
        : (props.busy ?? []).filter(
              (entry) =>
                  entry.key !== `activity-${props.activity?.ulid}` &&
                  entry.day_of_week === Number(form.day_of_week) &&
                  entry.starts_at < form.ends_at &&
                  form.starts_at < entry.ends_at,
          ),
);

function modalityLabel(value: string): string | null {
    return props.modalities?.find((modality) => modality.value === value)?.label ?? null;
}

// O nome proposto acompanha a modalidade escolhida — até alguém escrever outro.
watch(
    () => form.modality,
    (modality) => {
        if (!support.value || props.activity !== null || form.title !== proposedTitle.value) {
            return;
        }

        proposedTitle.value = modalityLabel(modality) ?? SUPPORT_TITLE;
        form.title = proposedTitle.value;
    },
);

// --- Alterações por guardar (só na variante dos apoios) --------------------------------
//
// O que o diálogo tinha quando abriu, para saber se alguém lhe mexeu. Fechar com campos
// mexidos (Cancelar, Esc, clicar fora) e sair da página perguntam primeiro, pela guarda única
// da aplicação (useUnsavedForms). No Horário geral nada muda: fecha como sempre fechou.
function snapshot(): string {
    return JSON.stringify([
        form.kind,
        form.title,
        form.class_ulid,
        form.day_of_week,
        form.starts_at,
        form.ends_at,
        form.starts_on,
        form.ends_on,
        form.numbering_enabled,
        form.numbering_start,
        form.modality,
        form.location,
        participants.value.map((row) => [row.student, row.starts_on, row.ends_on]),
    ]);
}

const unsaved = useUnsavedForm(form, {
    label: () => (props.activity === null ? 'Novo apoio' : 'Editar apoio'),
    submit: () => submit(),
    isDirty: () => support.value && props.open && snapshot() !== baseline.value,
    // «Sair sem guardar»: quem pediu para sair fecha o diálogo ou muda de página; ao reabrir,
    // o diálogo volta a encher-se do que está guardado.
    discard: () => (baseline.value = snapshot()),
});

/** Fecha sem perguntar: depois de guardar ou de eliminar. */
function close(): void {
    baseline.value = snapshot();
    emit('update:open', false);
}

/** Fecha a pedido de quem está a preencher: com campos mexidos, nos apoios, pergunta primeiro. */
function requestClose(): void {
    unsaved.request(() => emit('update:open', false));
}

function onOpenChange(value: boolean): void {
    if (value) {
        emit('update:open', true);

        return;
    }

    requestClose();
}

// --- Os alunos que acompanha, à vista (variante dos apoios) ----------------------------

const accompanied = computed(() => props.candidates?.accompanied ?? []);
const accompaniedUlids = computed(() => new Set(accompanied.value.map((student) => student.ulid)));
/** Os participantes que não são alunos acompanhados hoje (das turmas, ou de antes): ficam em linhas, como sempre. */
const otherParticipants = computed(() => participants.value.filter((row) => !accompaniedUlids.value.has(row.student)));

function participantOf(student: string): SupportParticipantRow | undefined {
    return participants.value.find((row) => row.student === student);
}

/** A linha do aluno, se participa — como lista de zero ou uma, para o modelo dos campos de data. */
function participantRowsOf(student: string): SupportParticipantRow[] {
    return participants.value.filter((row) => row.student === student);
}

/** «Mais opções» abre-se sozinho quando há ali algo por corrigir: o nome em falta ou um erro do servidor. */
const moreVisible = computed(
    () =>
        moreOpen.value ||
        form.title.trim() === '' ||
        Boolean(form.errors.title || form.errors.class_ulid || form.errors.numbering_start || form.errors.kind),
);

function toggleAccompanied(student: { ulid: string; identification: string }, on: boolean): void {
    if (!on) {
        removeParticipant(student.ulid);

        return;
    }

    if (participantOf(student.ulid) !== undefined) {
        return;
    }

    participants.value = [
        ...participants.value,
        {
            ulid: null,
            student: student.ulid,
            identification: student.identification,
            starts_on: props.today ?? '',
            ends_on: null,
        },
    ];
}

/** Os alunos que se podem acrescentar: os candidatos que ainda não estão na lista. */
const candidateGroups = computed(() => {
    const present = new Set(participants.value.map((row) => row.student));
    const groups: { label: string; students: { ulid: string; identification: string }[] }[] = [];

    if (props.candidates) {
        groups.push({ label: ACCOMPANIED_GROUP, students: props.candidates.accompanied });
        groups.push(
            ...props.candidates.classes.map((group) => ({ label: group.label, students: group.students })),
        );
    }

    return groups
        .map((group) => ({
            ...group,
            students: group.students.filter((student) => !present.has(student.ulid)),
        }))
        .filter((group) => group.students.length > 0);
});

/** Na variante dos apoios os alunos acompanhados escolhem-se à vista; a lista de acrescentar fica para os das turmas. */
const classCandidateGroups = computed(() => candidateGroups.value.filter((group) => group.label !== ACCOMPANIED_GROUP));

function addParticipant(): void {
    if (addStudent.value === '') {
        return;
    }

    const found = candidateGroups.value
        .flatMap((group) => group.students)
        .find((student) => student.ulid === addStudent.value);

    if (found === undefined) {
        return;
    }

    participants.value = [
        ...participants.value,
        {
            ulid: null,
            student: found.ulid,
            identification: found.identification,
            starts_on: props.today ?? '',
            ends_on: null,
        },
    ];
    addStudent.value = '';
}

function removeParticipant(student: string): void {
    participants.value = participants.value.filter((row) => row.student !== student);
}

function submit(): void {
    form.transform((data) => ({
        ...data,
        class_ulid: data.class_ulid === '' ? null : data.class_ulid,
        numbering_start:
            data.numbering_start === '' ? 1 : Number(data.numbering_start),
        // Os apoios (E13): a lista COMPLETA dos participantes; fora de um apoio, nada.
        ...(isSupport.value
            ? {
                  modality: data.modality === '' ? null : data.modality,
                  location: data.location.trim() === '' ? null : data.location.trim(),
                  participants: participants.value.map((row) => ({
                      ulid: row.ulid,
                      student: row.student,
                      starts_on: row.starts_on,
                      ends_on: row.ends_on === '' ? null : row.ends_on,
                  })),
              }
            : { modality: undefined, location: undefined }),
    }));

    const options = { preserveScroll: true, onSuccess: close };

    if (props.activity === null) {
        form.post(base.value, options);

        return;
    }

    form.put(`${base.value}/${props.activity.ulid}`, options);
}

function remove(): void {
    if (props.activity === null) {
        return;
    }

    router.delete(`${base.value}/${props.activity.ulid}`, {
        // A data só conta quando há sessões com registos (o bloco fecha).
        data:
            recordsCount.value > 0 && effectiveFrom.value !== ''
                ? { effective_from: effectiveFrom.value }
                : {},
        preserveScroll: true,
        onSuccess: close,
        onError: (errors) => {
            removeError.value = errors.effective_from ?? null;
        },
    });
}

const title = computed(() => {
    if (support.value) {
        return props.activity === null ? (props.template ? 'Duplicar apoio' : 'Novo apoio') : 'Editar apoio';
    }

    return props.activity === null ? (props.template ? 'Duplicar atividade' : 'Adicionar outra atividade') : 'Editar outra atividade';
});
</script>

<template>
    <Dialog :open="open" @update:open="onOpenChange">
        <DialogContent class="max-h-[90vh] max-w-lg overflow-y-auto" :data-variant="support ? 'support' : undefined">
            <DialogHeader>
                <DialogTitle>{{ title }}</DialogTitle>
                <DialogDescription v-if="support">
                    Marque no horário o apoio a um ou mais alunos que acompanha. Não é preciso que tenham turma consigo.
                </DialogDescription>
                <DialogDescription v-else>
                    Direção de turma, apoio, clube, reuniões, coordenação…
                    Aparecem no teu horário, não geram aulas e cada sessão tem o
                    seu sumário.
                </DialogDescription>
            </DialogHeader>

            <!-- Alvos de toque de pelo menos 44 px em ecrãs estreitos, em TODOS os campos e
                 botões do formulário (também os do Horário); em ecrãs largos, o tamanho de sempre. -->
            <form
                class="space-y-3 [&_button:not([role=checkbox])]:min-h-11 [&_input:not([type=checkbox])]:min-h-11 [&_select]:min-h-11"
                :class="compactFromSm ? 'sm:[&_button:not([role=checkbox])]:min-h-9 sm:[&_input:not([type=checkbox])]:min-h-9 sm:[&_select]:min-h-9' : ''"
                data-testid="timetable-activity-form"
                @submit.prevent="submit"
            >
                <!-- OS BLOCOS PARTILHADOS pelas duas apresentações: escritos uma vez, postos na
                     ordem de cada uma (o Horário geral e os apoios de EE/Inclusão). -->
                <DefineClass>
                    <div class="grid gap-1.5">
                        <Label for="timetable-activity-class"
                            >Turma
                            <span class="font-normal text-muted-foreground"
                                >(opcional)</span
                            ></Label
                        >
                        <NativeSelect
                            id="timetable-activity-class"
                            v-model="form.class_ulid"
                        >
                            <option value="">Sem turma</option>
                            <option
                                v-for="option in classes"
                                :key="option.ulid"
                                :value="option.ulid"
                            >
                                {{ option.label }} · {{ option.subject }}
                            </option>
                        </NativeSelect>
                        <InputError :message="form.errors.class_ulid" />
                    </div>
                </DefineClass>

                <DefineSchedule>
                    <div class="grid items-start gap-3 sm:grid-cols-3">
                        <div class="grid gap-1.5">
                            <Label for="timetable-activity-day">Dia</Label>
                            <NativeSelect
                                id="timetable-activity-day"
                                v-model="form.day_of_week"
                            >
                                <option
                                    v-for="(weekday, index) in WEEKDAYS"
                                    :key="weekday"
                                    :value="index + 1"
                                >
                                    {{ capitalizeFirst(weekday) }}
                                </option>
                            </NativeSelect>
                            <InputError :message="form.errors.day_of_week" />
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="timetable-activity-start">Início</Label>
                            <Input
                                id="timetable-activity-start"
                                v-model="form.starts_at"
                                type="time"
                                required
                            />
                            <InputError :message="form.errors.starts_at" />
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="timetable-activity-end">Fim</Label>
                            <Input
                                id="timetable-activity-end"
                                v-model="form.ends_at"
                                type="time"
                                required
                            />
                            <InputError :message="form.errors.ends_at" />
                        </div>
                    </div>
                    <div
                        v-if="clashes.length > 0"
                        class="space-y-1 rounded-md border border-amber-300 bg-amber-50 p-2 text-xs text-amber-950 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100"
                        role="status"
                        data-testid="schedule-clash"
                    >
                        <p class="font-medium">Nesta semana, a essa hora já há:</p>
                        <ul class="list-disc pl-4">
                            <li v-for="entry in clashes" :key="entry.key">{{ entry.label }} ({{ entry.starts_at }}–{{ entry.ends_at }})</li>
                        </ul>
                        <p v-if="clashes.some((entry) => entry.refused)">
                            Duas atividades suas não podem coincidir no mesmo dia e período: escolha outra hora ou ajuste a que já existe.
                        </p>
                        <p v-else>Pode guardar na mesma, por exemplo se o apoio decorre durante a aula.</p>
                    </div>
                </DefineSchedule>

                <DefineValidity>
                    <div class="grid items-start gap-3 sm:grid-cols-2">
                        <div class="grid gap-1.5">
                            <Label for="timetable-activity-starts-on"
                                >Válido desde
                                <span class="font-normal text-muted-foreground"
                                    >(opcional)</span
                                ></Label
                            >
                            <Input
                                id="timetable-activity-starts-on"
                                v-model="form.starts_on"
                                type="date"
                            />
                            <InputError :message="form.errors.starts_on" />
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="timetable-activity-ends-on"
                                >Válido até
                                <span class="font-normal text-muted-foreground"
                                    >(opcional)</span
                                ></Label
                            >
                            <Input
                                id="timetable-activity-ends-on"
                                v-model="form.ends_on"
                                type="date"
                            />
                            <InputError :message="form.errors.ends_on" />
                        </div>
                    </div>
                </DefineValidity>

                <DefineNumbering>
                    <div class="grid items-start gap-3 sm:grid-cols-2">
                        <div class="flex items-center gap-2 pt-6">
                            <Checkbox
                                id="timetable-activity-numbering"
                                :model-value="form.numbering_enabled"
                                data-numbering-enabled
                                @update:model-value="
                                    (value) =>
                                        (form.numbering_enabled = value === true)
                                "
                            />
                            <Label for="timetable-activity-numbering" class="flex min-h-11 items-center" :class="compactFromSm ? 'sm:min-h-0' : ''"
                                >Numerar as sessões</Label
                            >
                        </div>
                        <div v-if="form.numbering_enabled" class="grid gap-1.5">
                            <Label for="timetable-activity-numbering-start"
                                >Número inicial</Label
                            >
                            <Input
                                id="timetable-activity-numbering-start"
                                v-model="form.numbering_start"
                                type="number"
                                min="1"
                                max="9999"
                            />
                            <InputError :message="form.errors.numbering_start" />
                        </div>
                    </div>
                </DefineNumbering>

                <!-- O HORÁRIO GERAL: os campos e a ordem de sempre. -->
                <template v-if="!support">
                    <div class="grid items-start gap-3 sm:grid-cols-2">
                        <div class="grid gap-1.5">
                            <Label for="timetable-activity-kind">Tipo</Label>
                            <NativeSelect
                                id="timetable-activity-kind"
                                v-model="form.kind"
                            >
                                <option
                                    v-for="kind in kinds"
                                    :key="kind.value"
                                    :value="kind.value"
                                >
                                    {{ kind.label }}
                                </option>
                            </NativeSelect>
                            <InputError :message="form.errors.kind" />
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="timetable-activity-title">Designação</Label>
                            <Input
                                id="timetable-activity-title"
                                v-model="form.title"
                                maxlength="60"
                                placeholder="Ex.: DT 6.º D"
                                required
                            />
                            <InputError :message="form.errors.title" />
                        </div>
                    </div>

                    <ReuseClass />

                    <ReuseSchedule />

                    <ReuseValidity />

                    <template v-if="isSupport">
                        <div class="grid items-start gap-3 sm:grid-cols-2">
                            <div class="grid gap-1.5">
                                <Label for="timetable-activity-modality">Modalidade</Label>
                                <NativeSelect id="timetable-activity-modality" v-model="form.modality" class="min-h-11">
                                    <option value="">Sem modalidade</option>
                                    <option v-for="modality in modalities" :key="modality.value" :value="modality.value">
                                        {{ modality.label }}
                                    </option>
                                </NativeSelect>
                                <InputError :message="form.errors.modality" />
                            </div>
                            <div class="grid gap-1.5">
                                <Label for="timetable-activity-location"
                                    >Local
                                    <span class="font-normal text-muted-foreground">(opcional)</span></Label
                                >
                                <Input
                                    id="timetable-activity-location"
                                    v-model="form.location"
                                    maxlength="80"
                                    placeholder="Ex.: Sala 12"
                                    class="min-h-11"
                                />
                                <InputError :message="form.errors.location" />
                            </div>
                        </div>

                        <fieldset class="space-y-2" data-testid="support-participants">
                            <legend class="text-sm font-medium">Alunos</legend>
                            <p v-if="participants.length === 0" class="text-sm text-muted-foreground">
                                Sem alunos. Uma sessão de colaboração entre profissionais não precisa de alunos.
                            </p>
                            <ul class="space-y-2">
                                <li
                                    v-for="row in participants"
                                    :key="row.ulid ?? row.student"
                                    class="space-y-2 rounded-lg border border-border p-2"
                                    data-testid="support-participant-row"
                                >
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-sm font-medium wrap-anywhere">{{ row.identification }}</span>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            class="min-h-11"
                                            data-testid="support-participant-remove"
                                            @click="removeParticipant(row.student)"
                                            >Retirar</Button
                                        >
                                    </div>
                                    <div class="grid gap-2 sm:grid-cols-2">
                                        <div class="grid gap-1">
                                            <Label :for="`participant-from-${row.student}`" class="text-xs">Entrada</Label>
                                            <Input :id="`participant-from-${row.student}`" v-model="row.starts_on" type="date" class="min-h-11" />
                                        </div>
                                        <div class="grid gap-1">
                                            <Label :for="`participant-to-${row.student}`" class="text-xs">Saída (último dia)</Label>
                                            <Input
                                                :id="`participant-to-${row.student}`"
                                                :model-value="row.ends_on ?? ''"
                                                type="date"
                                                class="min-h-11"
                                                @update:model-value="(value) => (row.ends_on = String(value) === '' ? null : String(value))"
                                            />
                                        </div>
                                    </div>
                                </li>
                            </ul>
                            <div v-if="candidateGroups.length > 0" class="flex gap-2">
                                <NativeSelect v-model="addStudent" aria-label="Acrescentar um aluno" class="min-h-11" data-testid="support-add-select">
                                    <option value="">Acrescentar um aluno…</option>
                                    <optgroup v-for="group in candidateGroups" :key="group.label" :label="group.label">
                                        <option v-for="student in group.students" :key="student.ulid" :value="student.ulid">
                                            {{ student.identification }}
                                        </option>
                                    </optgroup>
                                </NativeSelect>
                                <Button type="button" variant="outline" class="min-h-11" :disabled="addStudent === ''" data-testid="support-add-button" @click="addParticipant">
                                    Acrescentar
                                </Button>
                            </div>
                            <InputError :message="(form.errors as Record<string, string | undefined>).participants" />
                        </fieldset>
                    </template>

                    <ReuseNumbering />
                </template>

                <!-- OS APOIOS DE EE/INCLUSÃO: os alunos que acompanha primeiro; depois a modalidade
                     do apoio, o dia e as horas, o local e a vigência; o resto em «Mais opções». -->
                <template v-else>
                    <fieldset class="space-y-2" data-testid="support-participants">
                        <legend class="text-sm font-medium">Alunos que acompanha</legend>

                        <template v-if="accompanied.length > 0">
                            <p class="text-sm text-muted-foreground">
                                Escolha um ou mais. Não é preciso que tenham turma consigo.
                            </p>
                            <ul class="divide-y rounded-lg border border-border" data-testid="support-accompanied">
                                <li
                                    v-for="student in accompanied"
                                    :key="student.ulid"
                                    class="px-3"
                                    :data-testid="participantOf(student.ulid) ? 'support-participant-row' : 'support-accompanied-option'"
                                >
                                    <div class="flex items-center gap-3">
                                        <Checkbox
                                            :id="`support-student-${student.ulid}`"
                                            :model-value="participantOf(student.ulid) !== undefined"
                                            data-testid="support-accompanied-check"
                                            @update:model-value="(value) => toggleAccompanied(student, value === true)"
                                        />
                                        <Label
                                            :for="`support-student-${student.ulid}`"
                                            class="flex min-h-11 flex-1 cursor-pointer items-center text-sm font-medium wrap-anywhere"
                                            >{{ student.identification }}</Label
                                        >
                                    </div>
                                    <details v-for="row in participantRowsOf(student.ulid)" :key="row.student" class="pb-2 pl-7">
                                        <summary class="inline-flex min-h-11 cursor-pointer items-center text-xs text-muted-foreground underline-offset-4 hover:underline">
                                            Datas de entrada e de saída
                                        </summary>
                                        <div class="grid gap-2 sm:grid-cols-2">
                                            <div class="grid gap-1">
                                                <Label :for="`participant-from-${row.student}`" class="text-xs">Entrada</Label>
                                                <Input :id="`participant-from-${row.student}`" v-model="row.starts_on" type="date" class="min-h-11" />
                                            </div>
                                            <div class="grid gap-1">
                                                <Label :for="`participant-to-${row.student}`" class="text-xs">Saída (último dia)</Label>
                                                <Input
                                                    :id="`participant-to-${row.student}`"
                                                    :model-value="row.ends_on ?? ''"
                                                    type="date"
                                                    class="min-h-11"
                                                    @update:model-value="(value) => (row.ends_on = String(value) === '' ? null : String(value))"
                                                />
                                            </div>
                                        </div>
                                    </details>
                                </li>
                            </ul>
                        </template>

                        <!-- Estado vazio útil: sem alunos acompanhados, o passo seguinte é criar o acompanhamento. -->
                        <div v-else class="space-y-1 rounded-lg border border-dashed border-border p-3 text-sm" data-testid="support-no-accompanied">
                            <p class="font-medium">Ainda não acompanha nenhum aluno.</p>
                            <p class="text-muted-foreground">
                                Para marcar o apoio a um aluno, comece por criar o acompanhamento dele — tenha ou não turma consigo.
                            </p>
                            <Link
                                href="/acompanhamento/alunos"
                                class="inline-flex min-h-11 items-center font-medium text-primary underline underline-offset-4"
                                data-testid="support-go-to-students"
                                >Ir para «Alunos acompanhados»</Link
                            >
                        </div>

                        <!-- Quem já está no apoio sem ser um aluno que acompanha hoje (das suas turmas, ou de antes). -->
                        <template v-if="otherParticipants.length > 0">
                            <p class="pt-1 text-xs font-medium text-muted-foreground">Outros alunos neste apoio</p>
                            <ul class="space-y-2">
                                <li
                                    v-for="row in otherParticipants"
                                    :key="row.ulid ?? row.student"
                                    class="space-y-2 rounded-lg border border-border p-2"
                                    data-testid="support-participant-row"
                                >
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-sm font-medium wrap-anywhere">{{ row.identification }}</span>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            class="min-h-11"
                                            data-testid="support-participant-remove"
                                            @click="removeParticipant(row.student)"
                                            >Retirar</Button
                                        >
                                    </div>
                                    <div class="grid gap-2 sm:grid-cols-2">
                                        <div class="grid gap-1">
                                            <Label :for="`participant-from-${row.student}`" class="text-xs">Entrada</Label>
                                            <Input :id="`participant-from-${row.student}`" v-model="row.starts_on" type="date" class="min-h-11" />
                                        </div>
                                        <div class="grid gap-1">
                                            <Label :for="`participant-to-${row.student}`" class="text-xs">Saída (último dia)</Label>
                                            <Input
                                                :id="`participant-to-${row.student}`"
                                                :model-value="row.ends_on ?? ''"
                                                type="date"
                                                class="min-h-11"
                                                @update:model-value="(value) => (row.ends_on = String(value) === '' ? null : String(value))"
                                            />
                                        </div>
                                    </div>
                                </li>
                            </ul>
                        </template>

                        <div v-if="classCandidateGroups.length > 0" class="flex gap-2">
                            <NativeSelect v-model="addStudent" aria-label="Acrescentar um aluno das suas turmas" class="min-h-11" data-testid="support-add-select">
                                <option value="">Acrescentar um aluno das suas turmas…</option>
                                <optgroup v-for="group in classCandidateGroups" :key="group.label" :label="group.label">
                                    <option v-for="student in group.students" :key="student.ulid" :value="student.ulid">
                                        {{ student.identification }}
                                    </option>
                                </optgroup>
                            </NativeSelect>
                            <Button type="button" variant="outline" class="min-h-11" :disabled="addStudent === ''" data-testid="support-add-button" @click="addParticipant">
                                Acrescentar
                            </Button>
                        </div>
                        <InputError :message="(form.errors as Record<string, string | undefined>).participants" />
                    </fieldset>

                    <div class="grid gap-1.5">
                        <Label for="timetable-activity-modality">Modalidade do apoio</Label>
                        <NativeSelect id="timetable-activity-modality" v-model="form.modality" class="min-h-11">
                            <option value="">Sem modalidade</option>
                            <option v-for="modality in modalities" :key="modality.value" :value="modality.value">
                                {{ modality.label }}
                            </option>
                        </NativeSelect>
                        <InputError :message="form.errors.modality" />
                    </div>

                    <ReuseSchedule />

                    <div class="grid gap-1.5">
                        <Label for="timetable-activity-location"
                            >Local
                            <span class="font-normal text-muted-foreground">(opcional)</span></Label
                        >
                        <Input
                            id="timetable-activity-location"
                            v-model="form.location"
                            maxlength="80"
                            placeholder="Ex.: Sala 12"
                            class="min-h-11"
                        />
                        <InputError :message="form.errors.location" />
                    </div>

                    <ReuseValidity />

                    <!-- O que é do Horário geral: recolhido, com o nome já preenchido. Abre-se
                         sozinho quando há ali alguma coisa por corrigir. -->
                    <details
                        class="rounded-lg border border-border px-3"
                        :open="moreVisible"
                        data-testid="support-more-options"
                        @toggle="(event: Event) => (moreOpen = (event.target as HTMLDetailsElement).open)"
                    >
                        <summary class="flex min-h-11 cursor-pointer items-center text-sm font-medium">
                            Mais opções
                            <span class="pl-1 font-normal text-muted-foreground">(nome no horário, turma, numeração)</span>
                        </summary>
                        <div class="space-y-3 pb-3">
                            <div class="grid gap-1.5">
                                <Label for="timetable-activity-title">Nome no horário</Label>
                                <Input id="timetable-activity-title" v-model="form.title" maxlength="60" required />
                                <p class="text-xs text-muted-foreground">
                                    É como o apoio aparece no seu horário e no Diário. Não escreva aqui o nome do aluno.
                                </p>
                                <InputError :message="form.errors.title" />
                            </div>

                            <ReuseClass v-if="classes.length > 0" />

                            <ReuseNumbering />
                            <InputError :message="form.errors.kind" />
                        </div>
                    </details>
                </template>

                <DialogFooter class="gap-2 sm:justify-between">
                    <div>
                        <Button
                            v-if="activity !== null && !confirmingDelete"
                            type="button"
                            variant="ghost"
                            class="text-destructive"
                            data-remove-activity
                            @click="confirmingDelete = true"
                        >
                            {{ recordsCount > 0 ? 'Terminar' : 'Eliminar' }}
                        </Button>
                        <span
                            v-if="activity !== null && confirmingDelete"
                            class="grid gap-2 text-sm"
                            data-confirm-remove-activity
                        >
                            <span v-if="recordsCount > 0" data-closes-activity>
                                Esta atividade tem
                                {{ recordsCount }}
                                {{
                                    recordsCount === 1
                                        ? 'sessão com registos'
                                        : 'sessões com registos'
                                }}: não é apagada. Deixa de vigorar a partir da
                                data escolhida e o histórico fica guardado.
                            </span>
                            <span v-else>Eliminar esta atividade?</span>
                            <span v-if="recordsCount > 0" class="grid gap-1">
                                <Label for="timetable-activity-effective-from"
                                    >Deixa de vigorar a partir de</Label
                                >
                                <Input
                                    id="timetable-activity-effective-from"
                                    v-model="effectiveFrom"
                                    type="date"
                                    :min="today"
                                />
                                <InputError
                                    :message="removeError ?? undefined"
                                />
                            </span>
                            <span class="flex items-center gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="destructive"
                                    data-confirm-remove
                                    @click="remove"
                                    >{{
                                        recordsCount > 0
                                            ? 'Sim, terminar'
                                            : 'Sim, eliminar'
                                    }}</Button
                                >
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="secondary"
                                    @click="confirmingDelete = false"
                                    >Não</Button
                                >
                            </span>
                        </span>
                    </div>
                    <div class="flex gap-2">
                        <Button type="button" variant="secondary" @click="requestClose"
                            >Cancelar</Button
                        >
                        <Button type="submit" :disabled="form.processing">{{
                            form.processing ? 'A guardar…' : 'Guardar'
                        }}</Button>
                    </div>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
