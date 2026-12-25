<script setup lang="ts">
import type { RequestPayload } from '@inertiajs/core';
import { router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import SensitiveTextHint from '@/components/accompaniment/SensitiveTextHint.vue';
import DiaryTagPicker from '@/components/activity-sessions/DiaryTagPicker.vue';
import InputError from '@/components/InputError.vue';
import ResourcePicker from '@/components/resources/ResourcePicker.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { Textarea } from '@/components/ui/textarea';
import { useUnsavedSource } from '@/composables/useUnsavedForms';
import { activitySessionDateLabel, supportSessionWasHeld } from '@/lib/activitySessions';
import type {
    ActivitySessionAction,
    SupportOption,
    SupportPresence,
    SupportSessionItem,
} from '@/lib/activitySessions';
import {
    appendGenerated,
    composeSessionSummary,
    suggestedGoalUlids,
    summaryMergeDecision,
} from '@/lib/diaryTags';
import type { DiaryTagLibrary, DiaryTagOption, SessionAppraisalValue } from '@/lib/diaryTags';
import type { ResourceReference } from '@/lib/pedagogicalResources';
import {
    clearSupportSessionDraft,
    readSupportSessionDraft,
    supportSessionDraftKey,
    writeSupportSessionDraft,
} from '@/lib/supportSessionDraft';
import type { SupportSessionDraft } from '@/lib/supportSessionDraft';

/**
 * O REGISTO DE UMA SESSÃO DE APOIO (E13, incremento D; EE09), a pensar no
 * telemóvel: o caminho comum cabe num toque («Realizada — todos presentes», sem
 * nenhum campo) e cada falta ou nota individual custa mais um — nunca texto
 * obrigatório. Alvos de pelo menos 44 px, uma coluna, sem rolagem horizontal.
 *
 * O pedido leva SÓ o que o professor mexeu: o servidor não toca no resto. O
 * que escreve fica num rascunho da sessão do separador (sessionStorage) até
 * guardar, e sobrevive a um recarregamento.
 *
 * Os textos são sobre crianças: descrevem funcionamento, estratégias e passos
 * seguintes — nunca diagnósticos nem dados de saúde — e são cifrados no
 * servidor.
 *
 * DIÁRIO COM ETIQUETAS (contributo 1, decisão 4), no MESMO formulário — não há segundo
 * mecanismo de sumários: as etiquetas estão à vista; «Gerar sumário a partir das etiquetas»
 * compõe um texto simples (sem IA) no campo do sumário, que o professor edita, e nunca apaga
 * o que ele escreveu sem perguntar; por aluno, em «Apreciação e objetivos», a apreciação
 * qualitativa, os objetivos trabalhados e o registo da apreciação num objetivo (um toque por
 * objetivo, nunca automático). Nada disto é obrigatório.
 */
const props = defineProps<{
    session: SupportSessionItem;
    reasons: SupportOption[];
    /** Onde se guarda: `POST` cria a sessão da data, `PUT` edita a existente. */
    endpoint?: string;
    /** A biblioteca de etiquetas de quem regista; sem ela, a secção não aparece. */
    library?: DiaryTagLibrary | null;
}>();

const emit = defineEmits<{ saved: [] }>();

const page = usePage();
const impersonating = computed(() => Boolean(page.props.impersonating));
const base = computed(() => props.endpoint ?? '/acompanhamento/diario/sessoes');
const exists = computed(() => props.session.session_ulid !== null);
const held = computed(() => supportSessionWasHeld(props.session));
const blocked = computed(
    () =>
        processing.value ||
        impersonating.value ||
        (!exists.value && !props.session.registrable),
);

const processing = ref(false);
const errors = ref<Record<string, string>>({});

function initialState(): SupportSessionDraft & {
    tag_ulids: string[];
    resources: ResourceReference[];
    participantsOpen: Record<string, boolean>;
    detailsOpen: Record<string, boolean>;
} {
    const participants: SupportSessionDraft['participants'] = {};
    const participantsOpen: Record<string, boolean> = {};
    const detailsOpen: Record<string, boolean> = {};

    for (const participant of props.session.participants) {
        participants[participant.student] = {
            presence: participant.presence ?? 'present',
            observation: participant.observation ?? '',
            share: participant.share,
            appraisal: participant.appraisal ?? null,
            goals: [...(participant.goal_ulids ?? [])],
            record_goals: [],
        };
        participantsOpen[participant.student] = Boolean(
            participant.observation,
        );
        detailsOpen[participant.student] = Boolean(participant.appraisal) || (participant.goal_ulids ?? []).length > 0;
    }

    return {
        summary: props.session.summary ?? '',
        next_steps: props.session.next_steps ?? '',
        share_next_steps: props.session.share_next_steps,
        duration_minutes: String(props.session.duration_minutes),
        participants,
        measure_ulids: [...props.session.measure_ulids],
        tag_ulids: (props.session.tags ?? []).map((tag) => tag.ulid),
        resources: [...(props.session.resources ?? [])],
        reason: props.session.not_held_reason ?? '',
        reschedule: {
            on: false,
            date: '',
            starts_at: props.session.start_time,
            ends_at: props.session.end_time,
        },
        participantsOpen,
        detailsOpen,
    };
}

const form = reactive(initialState());
const showNotHeld = ref(false);

const draftKey = computed(() =>
    supportSessionDraftKey(
        (page.props.auth as { user?: { id?: number } } | undefined)?.user?.id ?? 0,
        props.session.key,
    ),
);

watch(
    () => props.session.key,
    () => {
        Object.assign(form, initialState());
        showNotHeld.value = false;
        errors.value = {};
        lastGenerated.value = null;
        pendingGenerated.value = null;
        restoreDraft();
    },
);

function restoreDraft(): void {
    const draft = readSupportSessionDraft(draftKey.value);

    if (draft === null) {
        return;
    }

    form.summary = draft.summary ?? form.summary;
    form.next_steps = draft.next_steps ?? form.next_steps;
    form.share_next_steps = draft.share_next_steps ?? form.share_next_steps;
    form.duration_minutes = draft.duration_minutes ?? form.duration_minutes;
    form.measure_ulids = draft.measure_ulids ?? form.measure_ulids;
    form.reason = draft.reason ?? form.reason;
    form.reschedule = draft.reschedule ?? form.reschedule;
    form.tag_ulids = draft.tag_ulids ?? form.tag_ulids;
    form.resources = draft.resources ?? form.resources;

    for (const [student, state] of Object.entries(draft.participants ?? {})) {
        if (form.participants[student] !== undefined) {
            form.participants[student] = {
                ...state,
                appraisal: state.appraisal ?? null,
                goals: state.goals ?? form.participants[student].goals ?? [],
                record_goals: state.record_goals ?? [],
            };
            form.participantsOpen[student] = state.observation !== '';
            form.detailsOpen[student] = Boolean(state.appraisal) || (state.goals ?? []).length > 0;
        }
    }
}

restoreDraft();

function snapshot(source: ReturnType<typeof initialState>): string {
    const { participantsOpen, detailsOpen, ...rest } = source;
    void participantsOpen;
    void detailsOpen;

    return JSON.stringify(rest);
}

// O rascunho só existe enquanto o formulário difere do que o servidor enviou: um
// formulário igual ao guardado não deixa nada para trás (e não sobrepõe, depois,
// dados mais recentes do servidor).
watch(
    () => snapshot(form),
    (current) => {
        if (current === snapshot(initialState())) {
            clearSupportSessionDraft(draftKey.value);

            return;
        }

        const { participantsOpen, detailsOpen, ...draft } = form;
        void participantsOpen;
        void detailsOpen;
        writeSupportSessionDraft(draftKey.value, draft as SupportSessionDraft);
    },
);

// ALTERAÇÕES POR GUARDAR (a guarda única da aplicação, useUnsavedForms): sair da página com o
// registo a meio pergunta primeiro. O rascunho continua a existir — quem sair sem guardar
// encontra o que escreveu ao reabrir a sessão neste separador —, mas deixa de ser preciso
// sabê-lo para não perder o texto. O registo tem vários gestos de guardar (realizada, não
// realizada…), por isso o aviso só deixa ficar ou sair.
useUnsavedSource({
    label: 'Registo da sessão de apoio',
    isDirty: () => snapshot(form) !== snapshot(initialState()),
    isSubmitting: () => processing.value,
    discard: () => {},
});

function setPresence(student: string, presence: SupportPresence): void {
    form.participants[student].presence = presence;

    // Um aluno ausente não tem apreciação desta sessão.
    if (presence === 'absent') {
        form.participants[student].appraisal = null;
        form.participants[student].record_goals = [];
    }
}

// ------------------------------------------------------------ etiquetas e sumário

/** A biblioteca, mais as etiquetas criadas agora («+ nova etiqueta»). */
const createdTags = ref<DiaryTagOption[]>([]);
const libraryTags = computed<DiaryTagOption[]>(() => [...createdTags.value, ...(props.library?.tags ?? [])]);
const appraisalOptions = computed(() => props.library?.appraisals ?? []);
const hasLibrary = computed(() => props.library !== undefined && props.library !== null);

function onTagCreated(tag: DiaryTagOption): void {
    if (!libraryTags.value.some((option) => option.ulid === tag.ulid)) {
        createdTags.value = [tag, ...createdTags.value];
    }
}

type SummaryTag = Pick<DiaryTagOption, 'label' | 'default_sentence' | 'area'>;

/** As etiquetas escolhidas, pela ordem da escolha, com o que o sumário precisa. */
const selectedTags = computed<SummaryTag[]>(() =>
    form.tag_ulids
        .map((ulid): SummaryTag | null => {
            const fromLibrary = libraryTags.value.find((tag) => tag.ulid === ulid);

            if (fromLibrary !== undefined) {
                return fromLibrary;
            }

            const fromSession = (props.session.tags ?? []).find((tag) => tag.ulid === ulid);

            return fromSession === undefined ? null : { label: fromSession.label, default_sentence: null, area: null };
        })
        .filter((tag): tag is SummaryTag => tag !== null),
);

/** Os objetivos trabalhados, por aluno e pela ordem das opções (determinístico). */
const workedGoals = computed(() =>
    props.session.participants.flatMap((participant) =>
        (participant.goal_options ?? []).filter((goal) => form.participants[participant.student]?.goals?.includes(goal.ulid)),
    ),
);

const lastGenerated = ref<string | null>(null);
/** O texto gerado à espera de confirmação (o campo tinha texto escrito pelo professor). */
const pendingGenerated = ref<string | null>(null);
const canGenerate = computed(() => selectedTags.value.length > 0 || workedGoals.value.length > 0);

function generateSummary(): void {
    const generated = composeSessionSummary(selectedTags.value, workedGoals.value);

    if (generated === '') {
        return;
    }

    const decision = summaryMergeDecision(form.summary, lastGenerated.value, generated);

    if (decision === 'ask') {
        pendingGenerated.value = generated;

        return;
    }

    form.summary = generated;
    lastGenerated.value = generated;
    pendingGenerated.value = null;
}

function confirmGenerated(mode: 'replace' | 'append'): void {
    if (pendingGenerated.value === null) {
        return;
    }

    form.summary = mode === 'replace' ? pendingGenerated.value : appendGenerated(form.summary, pendingGenerated.value);
    lastGenerated.value = form.summary;
    pendingGenerated.value = null;
}

// ------------------------------------------------------------ por aluno

function setAppraisal(student: string, value: SessionAppraisalValue): void {
    const state = form.participants[student];
    state.appraisal = state.appraisal === value ? null : value;

    if (state.appraisal === null) {
        state.record_goals = [];
    }
}

function toggleGoal(student: string, ulid: string): void {
    const state = form.participants[student];
    const goals = state.goals ?? [];
    state.goals = goals.includes(ulid) ? goals.filter((value) => value !== ulid) : [...goals, ulid];
    state.record_goals = (state.record_goals ?? []).filter((value) => state.goals?.includes(value));
}

function toggleRecord(student: string, ulid: string): void {
    const state = form.participants[student];
    const current = state.record_goals ?? [];
    state.record_goals = current.includes(ulid) ? current.filter((value) => value !== ulid) : [...current, ulid];
}

function suggestedFor(participant: SupportSessionItem['participants'][number]): string[] {
    return suggestedGoalUlids(participant.goal_options ?? [], selectedTags.value);
}

function appraisalGoalLabel(student: string): string | null {
    const value = form.participants[student]?.appraisal;

    return appraisalOptions.value.find((option) => option.value === value)?.goal_label ?? null;
}

function sameSet(a: string[], b: string[]): boolean {
    return [...a].sort().join() === [...b].sort().join();
}

const PRESENCES: { value: SupportPresence; label: string }[] = [
    { value: 'present', label: 'Presente' },
    { value: 'absent', label: 'Ausente' },
    { value: 'partial', label: 'Parcial' },
];

/**
 * O pedido: só o que mudou em relação ao que o servidor enviou. A ação diz o
 * estado; os campos são acrescentos.
 */
function payload(action: ActivitySessionAction): RequestPayload {
    const data: Record<string, unknown> = { action };

    if (!exists.value) {
        data.activity_ulid = props.session.activity_ulid;
        data.occurs_on = props.session.occurs_on;
    }

    if (form.summary !== (props.session.summary ?? '')) {
        data.summary = form.summary;
    }

    if (form.next_steps !== (props.session.next_steps ?? '')) {
        data.next_steps = form.next_steps;
    }

    if (form.share_next_steps !== props.session.share_next_steps) {
        data.share_next_steps = form.share_next_steps;
    }

    if (form.duration_minutes !== String(props.session.duration_minutes) && form.duration_minutes !== '') {
        data.duration_minutes = Number(form.duration_minutes);
    }

    const changed = props.session.participants
        .map((participant) => {
            const state = form.participants[participant.student];
            const entry: Record<string, unknown> = { student: participant.student };

            if (state.presence !== (participant.presence ?? 'present')) {
                entry.presence = state.presence;
            }

            if (state.observation !== (participant.observation ?? '')) {
                entry.observation = state.observation;
            }

            if (state.share !== participant.share) {
                entry.share = state.share;
            }

            if ((state.appraisal ?? null) !== (participant.appraisal ?? null)) {
                entry.appraisal = state.appraisal ?? null;
            }

            if (!sameSet(state.goals ?? [], participant.goal_ulids ?? [])) {
                entry.goals = state.goals ?? [];
            }

            if ((state.record_goals ?? []).length > 0) {
                entry.record_goals = state.record_goals;
            }

            return entry;
        })
        .filter((entry) => Object.keys(entry).length > 1);

    if (changed.length > 0) {
        data.participants = changed;
    }

    if (
        [...form.measure_ulids].sort().join() !==
        [...props.session.measure_ulids].sort().join()
    ) {
        data.interventions = form.measure_ulids;
    }

    if (form.tag_ulids.join() !== (props.session.tags ?? []).map((tag) => tag.ulid).join()) {
        data.tags = form.tag_ulids;
    }

    // Os recursos referidos (EE17): só quando mudaram.
    if (form.resources.map((resource) => resource.ulid).join() !== (props.session.resources ?? []).map((resource) => resource.ulid).join()) {
        data.resources = form.resources.map((resource) => resource.ulid);
    }

    if (action === 'not_held') {
        data.not_held_reason = form.reason;

        if (form.reschedule.on && form.reschedule.date !== '') {
            data.reschedule = {
                date: form.reschedule.date,
                starts_at: form.reschedule.starts_at,
                ends_at: form.reschedule.ends_at,
            };
        }
    }

    return data as RequestPayload;
}

function submit(action: ActivitySessionAction): void {
    if (blocked.value) {
        return;
    }

    processing.value = true;
    errors.value = {};

    const options = {
        preserveScroll: true,
        onSuccess: () => {
            clearSupportSessionDraft(draftKey.value);
            emit('saved');
        },
        onError: (received: Record<string, string>) => {
            errors.value = received;
        },
        onFinish: () => {
            processing.value = false;
        },
    };

    if (props.session.session_ulid !== null) {
        router.put(`${base.value}/${props.session.session_ulid}`, payload(action), options);

        return;
    }

    router.post(base.value, payload(action), options);
}

function toggleMeasure(ulid: string, on: boolean): void {
    form.measure_ulids = on
        ? [...new Set([...form.measure_ulids, ulid])]
        : form.measure_ulids.filter((value) => value !== ulid);
}

const canNotHeld = computed(() => form.reason !== '');
const hasStudents = computed(() => props.session.participants.length > 0);
</script>

<template>
    <div class="space-y-4" data-testid="support-session-form">
        <p
            v-if="!exists && !session.registrable"
            class="rounded-md border border-dashed p-3 text-sm text-muted-foreground"
            data-testid="support-non-teaching"
        >
            Este dia é não letivo no calendário: não se regista uma sessão.
        </p>
        <p
            v-if="impersonating"
            class="rounded-md border border-dashed p-3 text-sm text-muted-foreground"
        >
            Em acesso técnico só se pode consultar: o registo é do professor.
        </p>
        <p
            v-if="session.rescheduled_from"
            class="rounded-md border border-dashed p-3 text-sm text-muted-foreground"
            data-testid="support-rescheduled-from"
        >
            Sessão reagendada: era a de {{ activitySessionDateLabel(session.rescheduled_from.date) }}.
        </p>
        <p
            v-if="session.rescheduled_to"
            class="rounded-md border border-dashed p-3 text-sm text-muted-foreground"
            data-testid="support-rescheduled-to"
        >
            Reagendada para {{ activitySessionDateLabel(session.rescheduled_to.date) }},
            {{ session.rescheduled_to.start_time }}–{{ session.rescheduled_to.end_time }}.
        </p>

        <!-- O CAMINHO COMUM: um toque, nenhum campo. -->
        <Button
            v-if="session.status !== 'done'"
            type="button"
            class="min-h-12 w-full text-base"
            :disabled="blocked"
            data-testid="support-all-present"
            @click="submit('done')"
        >
            {{ hasStudents ? 'Realizada — todos presentes' : 'Realizada' }}
        </Button>

        <!-- As etiquetas à vista (o que se trabalhou); o resto do diário, por aluno, recolhido. -->
        <section v-if="hasLibrary && library" class="space-y-2" data-testid="support-tags">
            <DiaryTagPicker
                v-model="form.tag_ulids"
                :library="libraryTags"
                :areas="library.areas"
                :extra="session.tags ?? []"
                :disabled="impersonating"
                @created="onTagCreated"
            />
            <InputError :message="errors.tags" />
        </section>

        <!-- Os recursos da biblioteca usados na sessão (EE17): o painel pede-os só quando se abre. -->
        <section v-if="hasLibrary" class="space-y-2" data-testid="support-resources">
            <ResourcePicker
                v-model="form.resources"
                note="Os recursos referidos nesta sessão, como o sumário, só ficam visíveis para si."
                :disabled="impersonating"
                :error="errors.resources"
            />
        </section>

        <section v-if="hasStudents" class="space-y-2" aria-labelledby="support-students">
            <h3 id="support-students" class="text-sm font-semibold">Alunos</h3>
            <ul class="space-y-2">
                <li
                    v-for="participant in session.participants"
                    :key="participant.student"
                    class="space-y-2 rounded-lg border border-border p-3"
                    data-testid="support-participant"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="text-sm font-medium wrap-anywhere">{{ participant.identification }}</span>
                        <div class="flex gap-1" role="group" :aria-label="`Presença de ${participant.identification}`">
                            <button
                                v-for="option in PRESENCES"
                                :key="option.value"
                                type="button"
                                class="min-h-11 min-w-11 rounded-md border px-3 text-sm"
                                :class="form.participants[participant.student].presence === option.value ? 'border-primary bg-primary/10 font-semibold' : 'border-input'"
                                :aria-pressed="form.participants[participant.student].presence === option.value"
                                :data-presence="option.value"
                                :disabled="blocked"
                                @click="setPresence(participant.student, option.value)"
                            >
                                {{ option.label }}
                            </button>
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-x-4">
                        <button
                            v-if="hasLibrary && form.participants[participant.student].presence !== 'absent'"
                            type="button"
                            class="min-h-11 text-sm text-muted-foreground underline underline-offset-4"
                            :aria-expanded="form.detailsOpen[participant.student]"
                            data-testid="support-details-toggle"
                            @click="form.detailsOpen[participant.student] = !form.detailsOpen[participant.student]"
                        >
                            {{ form.detailsOpen[participant.student] ? 'Esconder a apreciação' : 'Apreciação e objetivos' }}
                        </button>
                        <button
                            type="button"
                            class="min-h-11 text-sm text-muted-foreground underline underline-offset-4"
                            data-testid="support-note-toggle"
                            @click="form.participantsOpen[participant.student] = !form.participantsOpen[participant.student]"
                        >
                            {{ form.participantsOpen[participant.student] ? 'Esconder o comentário' : 'Acrescentar um comentário' }}
                        </button>
                    </div>

                    <div
                        v-if="hasLibrary && form.detailsOpen[participant.student] && form.participants[participant.student].presence !== 'absent'"
                        class="space-y-3 rounded-md bg-muted/40 p-2"
                        data-testid="support-details"
                    >
                        <div class="space-y-1">
                            <p :id="`appraisal-${participant.student}`" class="text-xs font-medium text-muted-foreground">
                                Como correu a sessão (opcional)
                            </p>
                            <div class="grid grid-cols-2 gap-1" role="group" :aria-labelledby="`appraisal-${participant.student}`">
                                <button
                                    v-for="option in appraisalOptions"
                                    :key="option.value"
                                    type="button"
                                    class="min-h-11 rounded-md border px-2 text-sm"
                                    :class="form.participants[participant.student].appraisal === option.value ? 'border-primary bg-primary/10 font-semibold' : 'border-input bg-background'"
                                    :aria-pressed="form.participants[participant.student].appraisal === option.value"
                                    :data-appraisal="option.value"
                                    :disabled="blocked"
                                    @click="setAppraisal(participant.student, option.value)"
                                >
                                    {{ option.label }}
                                </button>
                            </div>
                        </div>

                        <div v-if="(participant.goal_options ?? []).length > 0" class="space-y-1" data-testid="support-goals">
                            <p class="text-xs font-medium text-muted-foreground">Objetivos trabalhados (opcional)</p>
                            <ul class="space-y-1">
                                <li v-for="goal in participant.goal_options" :key="goal.ulid" class="space-y-1">
                                    <button
                                        type="button"
                                        class="flex min-h-11 w-full items-center gap-2 rounded-md border px-2 text-left text-sm wrap-anywhere"
                                        :class="form.participants[participant.student].goals?.includes(goal.ulid) ? 'border-primary bg-primary/10 font-semibold' : 'border-input bg-background'"
                                        :aria-pressed="form.participants[participant.student].goals?.includes(goal.ulid) ?? false"
                                        :data-goal="goal.ulid"
                                        :disabled="blocked"
                                        @click="toggleGoal(participant.student, goal.ulid)"
                                    >
                                        <span class="flex-1">{{ goal.description }}</span>
                                        <span
                                            v-if="suggestedFor(participant).includes(goal.ulid) && !form.participants[participant.student].goals?.includes(goal.ulid)"
                                            class="shrink-0 rounded-full bg-muted px-2 text-xs font-normal text-muted-foreground"
                                            data-testid="support-goal-suggested"
                                        >sugerido pelas etiquetas</span>
                                    </button>
                                    <template v-if="form.participants[participant.student].goals?.includes(goal.ulid) && held">
                                        <p v-if="goal.observed" class="pl-2 text-xs text-muted-foreground" data-testid="support-goal-observed">
                                            Já registado neste objetivo a partir desta sessão.
                                        </p>
                                        <button
                                            v-else-if="form.participants[participant.student].appraisal"
                                            type="button"
                                            class="min-h-11 rounded-md border border-dashed px-2 text-left text-sm"
                                            :class="form.participants[participant.student].record_goals?.includes(goal.ulid) ? 'border-primary bg-primary/10 font-semibold' : 'border-input'"
                                            :aria-pressed="form.participants[participant.student].record_goals?.includes(goal.ulid) ?? false"
                                            :data-record-goal="goal.ulid"
                                            :disabled="blocked"
                                            @click="toggleRecord(participant.student, goal.ulid)"
                                        >
                                            Registar no objetivo: {{ appraisalGoalLabel(participant.student) }}
                                        </button>
                                    </template>
                                </li>
                            </ul>
                        </div>
                    </div>

                    <div v-if="form.participantsOpen[participant.student]" class="space-y-2">
                        <Textarea
                            v-model="form.participants[participant.student].observation"
                            class="min-h-24 wrap-anywhere"
                            maxlength="2000"
                            :aria-label="`Comentário sobre ${participant.identification}`"
                            :disabled="impersonating"
                            data-testid="support-observation"
                        />
                        <label class="flex min-h-11 items-center gap-2 text-sm">
                            <Checkbox
                                :model-value="form.participants[participant.student].share"
                                data-testid="support-share"
                                @update:model-value="(value) => (form.participants[participant.student].share = value === true)"
                            />
                            Partilhar com os professores da turma
                        </label>
                    </div>
                </li>
            </ul>
            <InputError :message="errors.participants" />
        </section>

        <section class="space-y-3">
            <div class="grid gap-1.5">
                <Label for="support-duration">Duração (minutos)</Label>
                <Input
                    id="support-duration"
                    v-model="form.duration_minutes"
                    type="number"
                    min="1"
                    max="1440"
                    inputmode="numeric"
                    class="min-h-11 sm:max-w-40"
                    :disabled="impersonating"
                />
                <p class="text-xs text-muted-foreground">Por omissão, a do horário ({{ session.scheduled_minutes }} min).</p>
                <InputError :message="errors.duration_minutes" />
            </div>

            <div class="grid gap-1.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <Label for="support-summary">Observações pedagógicas</Label>
                    <Button
                        v-if="hasLibrary && canGenerate"
                        type="button"
                        variant="outline"
                        size="sm"
                        class="min-h-11"
                        :disabled="impersonating"
                        data-testid="support-generate-summary"
                        @click="generateSummary"
                    >
                        Gerar sumário a partir das etiquetas
                    </Button>
                </div>
                <div
                    v-if="pendingGenerated !== null"
                    class="space-y-2 rounded-md border border-dashed p-3 text-sm"
                    role="alert"
                    data-testid="support-generate-confirm"
                >
                    <p>O campo já tem texto escrito por si. O que fazer com o texto gerado?</p>
                    <div class="flex flex-wrap gap-2">
                        <Button type="button" variant="outline" class="min-h-11" data-testid="support-generate-append" @click="confirmGenerated('append')">Acrescentar no fim</Button>
                        <Button type="button" variant="outline" class="min-h-11" data-testid="support-generate-replace" @click="confirmGenerated('replace')">Substituir</Button>
                        <Button type="button" variant="ghost" class="min-h-11" data-testid="support-generate-cancel" @click="pendingGenerated = null">Cancelar</Button>
                    </div>
                </div>
                <Textarea
                    id="support-summary"
                    v-model="form.summary"
                    class="min-h-28 wrap-anywhere"
                    maxlength="16000"
                    :disabled="impersonating"
                    data-testid="support-summary"
                />
                <InputError :message="errors.summary" />
            </div>

            <div class="grid gap-1.5">
                <Label for="support-next-steps">Próximos passos</Label>
                <Textarea
                    id="support-next-steps"
                    v-model="form.next_steps"
                    class="min-h-24 wrap-anywhere"
                    maxlength="4000"
                    :disabled="impersonating"
                    data-testid="support-next-steps"
                />
                <label class="flex min-h-11 items-center gap-2 text-sm">
                    <Checkbox
                        :model-value="form.share_next_steps"
                        data-testid="support-share-next-steps"
                        @update:model-value="(value) => (form.share_next_steps = value === true)"
                    />
                    Partilhar os próximos passos com os professores da turma
                </label>
                <SensitiveTextHint />
                <InputError :message="errors.next_steps" />
            </div>

            <fieldset v-if="session.measure_options.length > 0" class="space-y-1">
                <legend class="text-sm font-medium">Medidas ativas dos alunos</legend>
                <label
                    v-for="option in session.measure_options"
                    :key="option.ulid"
                    class="flex min-h-11 items-center gap-2 text-sm"
                >
                    <Checkbox
                        :model-value="form.measure_ulids.includes(option.ulid)"
                        :data-measure="option.ulid"
                        @update:model-value="(value) => toggleMeasure(option.ulid, value === true)"
                    />
                    <span class="wrap-anywhere">{{ option.label }}</span>
                </label>
                <InputError :message="errors.interventions" />
            </fieldset>
        </section>

        <section v-if="showNotHeld" class="space-y-3 rounded-lg border border-dashed p-3" data-testid="support-not-held-panel">
            <div class="grid gap-1.5">
                <Label for="support-reason">Porque não se realizou</Label>
                <NativeSelect id="support-reason" v-model="form.reason" class="min-h-11">
                    <option value="">Escolher o motivo</option>
                    <option v-for="reason in reasons" :key="reason.value" :value="reason.value">
                        {{ reason.label }}
                    </option>
                </NativeSelect>
                <InputError :message="errors.not_held_reason" />
            </div>

            <label class="flex min-h-11 items-center gap-2 text-sm">
                <Checkbox
                    :model-value="form.reschedule.on"
                    data-testid="support-reschedule-toggle"
                    @update:model-value="(value) => (form.reschedule.on = value === true)"
                />
                Reagendar para outro dia
            </label>
            <div v-if="form.reschedule.on" class="grid gap-3 sm:grid-cols-3">
                <div class="grid gap-1.5">
                    <Label for="support-reschedule-date">Nova data</Label>
                    <Input id="support-reschedule-date" v-model="form.reschedule.date" type="date" class="min-h-11" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="support-reschedule-start">Início</Label>
                    <Input id="support-reschedule-start" v-model="form.reschedule.starts_at" type="time" class="min-h-11" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="support-reschedule-end">Fim</Label>
                    <Input id="support-reschedule-end" v-model="form.reschedule.ends_at" type="time" class="min-h-11" />
                </div>
            </div>
            <InputError :message="errors.reschedule_date" />
            <InputError :message="errors['reschedule.date']" />
            <Button
                type="button"
                variant="outline"
                class="min-h-11"
                :disabled="blocked || !canNotHeld"
                data-testid="support-confirm-not-held"
                @click="submit('not_held')"
            >
                Confirmar: não se realizou
            </Button>
        </section>

        <InputError :message="errors.action" />
        <InputError :message="errors.occurs_on" />
        <InputError :message="errors.activity_ulid" />

        <div class="flex flex-wrap gap-2">
            <Button
                type="button"
                variant="secondary"
                class="min-h-11"
                :disabled="blocked || (!exists && !hasStudents && form.summary.trim() === '')"
                data-testid="support-save"
                @click="submit('save')"
            >
                {{ processing ? 'A guardar…' : 'Guardar' }}
            </Button>
            <Button
                v-if="session.status !== 'partial'"
                type="button"
                variant="outline"
                class="min-h-11"
                :disabled="blocked"
                data-testid="support-partial"
                @click="submit('partial')"
            >
                Parcialmente realizada
            </Button>
            <Button
                v-if="session.status !== 'not_held' && !showNotHeld"
                type="button"
                variant="outline"
                class="min-h-11"
                :disabled="blocked"
                data-testid="support-not-held"
                @click="showNotHeld = true"
            >
                Não se realizou
            </Button>
            <Button
                v-if="session.status !== 'planned'"
                type="button"
                variant="ghost"
                class="min-h-11"
                :disabled="blocked"
                data-testid="support-reopen"
                @click="submit('reopen')"
            >
                Voltar a por realizar
            </Button>
        </div>
        <p v-if="held && session.participants.length > 0" class="text-xs text-muted-foreground">
            Os alunos que não estavam neste apoio nesta data não aparecem: quem entra ou sai gere-se em Horários e apoios.
        </p>
    </div>
</template>
