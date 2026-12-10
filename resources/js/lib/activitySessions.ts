import { router } from '@inertiajs/vue3';
import {
    CircleCheck,
    CircleDashed,
    CircleDot,
    ClipboardCheck,
    CircleX,
} from '@lucide/vue';
import type { Component } from 'vue';
import type { SessionAppraisalValue, SessionGoalOption } from '@/lib/diaryTags';
import type { ResourceReference } from '@/lib/pedagogicalResources';

/**
 * AS SESSÕES DAS «OUTRAS ATIVIDADES» (0.170.0), como o servidor as envia
 * (`ActivitySessionPresenter`): uma sessão que já existe ou a ocorrência do
 * bloco que ainda ninguém registou (`session_ulid: null`).
 *
 * NÃO SÃO AULAS. Nada aqui passa por `WeekLesson`, pelos contadores das aulas,
 * pelo fecho em lote nem pela numeração das lições.
 */
export type ActivitySessionPresentation =
    'planned' | 'prepared' | 'done' | 'partial' | 'not_held';

export type ActivitySessionItem = {
    /** Chave estável na lista (a ulid da sessão, ou atividade + data). */
    key: string;
    session_ulid: string | null;
    /** `null` quando a sessão já não tem bloco no horário. */
    activity_ulid: string | null;
    title: string;
    kind: string;
    kind_label: string;
    /** `Y-m-d`. */
    occurs_on: string;
    /** ISO 8601 com o desvio de Lisboa — o que a ordenação compara. */
    starts_at: string;
    ends_at: string;
    /** `HH:MM`. */
    start_time: string;
    end_time: string;
    school_class: { ulid: string; label: string } | null;
    status: 'planned' | 'done' | 'partial' | 'not_held';
    presentation: ActivitySessionPresentation;
    presentation_label: string;
    summary: string | null;
    has_summary: boolean;
    session_number: number | null;
    numbering_enabled: boolean;
    /** Falso num dia não letivo: a sessão ainda não existe e não se pode criar. */
    registrable: boolean;
    /** Falso quando a sessão ficou fora do padrão atual do bloco. */
    follows_schedule: boolean;
    /**
     * Um apoio com participantes, já com a linha do Diário (só com o módulo do
     * Acompanhamento): o Horário e Aulas e Sumários abrem o registo do Diário.
     */
    is_support?: boolean;
};

export type ActivitySessionAction =
    'save' | 'done' | 'partial' | 'not_held' | 'reopen';

/**
 * O DIÁRIO DE INTERVENÇÃO (E13, incremento D): a linha de uma sessão de apoio
 * como o AUTOR a lê — a mesma forma do Horário, com o que o diário acrescenta.
 * Só o autor recebe isto (`SupportDiaryPresenter`).
 */
export type SupportPresence = 'present' | 'absent' | 'partial';

export type SupportParticipant = {
    /** ULID do aluno. */
    student: string;
    identification: string;
    /** `null` enquanto a sessão não foi registada. */
    presence: SupportPresence | null;
    presence_label: string | null;
    observation: string | null;
    /** Partilhada com os professores da turma (desligado por omissão). */
    share: boolean;
    recorded: boolean;
    /** Diário com etiquetas (decisão 4): a apreciação qualitativa desta sessão. */
    appraisal?: SessionAppraisalValue | null;
    /** Os objetivos do aluno trabalhados nesta sessão. */
    goal_ulids?: string[];
    /** Os objetivos que o autor pode escolher (ativos, de alunos que acompanha hoje). */
    goal_options?: SessionGoalOption[];
};

export type SupportSessionItem = ActivitySessionItem & {
    modality: string | null;
    modality_label: string | null;
    location: string | null;
    scheduled_minutes: number;
    duration_minutes: number;
    next_steps: string | null;
    share_next_steps: boolean;
    not_held_reason: string | null;
    not_held_reason_label: string | null;
    rescheduled_to: {
        session_ulid: string;
        date: string;
        start_time: string;
        end_time: string;
    } | null;
    rescheduled_from: { date: string } | null;
    participants: SupportParticipant[];
    measure_options: { ulid: string; label: string }[];
    measure_ulids: string[];
    /** As etiquetas da sessão, pela ordem em que foram escolhidas (só o autor as recebe). */
    tags?: { ulid: string; label: string }[];
    /** Os recursos da biblioteca referidos na sessão (EE17) — só o autor os lê. */
    resources?: ResourceReference[];
};

export type SupportOption = { value: string; label: string };

/**
 * Esta linha é a de um apoio com participantes, com tudo o que o registo do
 * Diário precisa? É o que decide, no Horário e em Aulas e Sumários, que diálogo
 * se abre — uma atividade sem participantes abre o de sempre.
 */
export function isSupportSession(
    session: ActivitySessionItem | SupportSessionItem,
): session is SupportSessionItem {
    return session.is_support === true && 'participants' in session;
}

/** Uma sessão realizada «por inteiro ou em parte»: a que tem presenças. */
export function supportSessionWasHeld(
    session: Pick<ActivitySessionItem, 'status'>,
): boolean {
    return session.status === 'done' || session.status === 'partial';
}

const ICONS: Record<ActivitySessionPresentation, Component> = {
    planned: CircleDashed,
    prepared: ClipboardCheck,
    done: CircleCheck,
    partial: CircleDot,
    not_held: CircleX,
};

export function activitySessionIcon(
    presentation: ActivitySessionPresentation,
): Component {
    return ICONS[presentation] ?? CircleDashed;
}

/** A chave de `statusTone` deste estado. */
export function activitySessionToneKey(
    presentation: ActivitySessionPresentation,
): string {
    return `session_${presentation}`;
}

/**
 * Ordena por início (instante real, não texto: o desvio de Lisboa muda na
 * última semana de outubro), depois por título e chave. O servidor não
 * desempata o que o ecrã junta com as aulas, por isso a ordem é explícita.
 */
export function compareActivitySessions(
    a: Pick<ActivitySessionItem, 'starts_at' | 'title' | 'key'>,
    b: Pick<ActivitySessionItem, 'starts_at' | 'title' | 'key'>,
): number {
    return (
        Date.parse(a.starts_at) - Date.parse(b.starts_at) ||
        a.title.localeCompare(b.title, 'pt-PT') ||
        a.key.localeCompare(b.key)
    );
}

/** «Sessão 3» — ou nada, quando a atividade não numera: só a data. */
export function activitySessionNumberLabel(
    session: Pick<ActivitySessionItem, 'session_number'>,
): string | null {
    return session.session_number === null
        ? null
        : `Sessão ${session.session_number}`;
}

const dateFormatter = new Intl.DateTimeFormat('pt-PT', {
    weekday: 'short',
    day: 'numeric',
    month: 'short',
    timeZone: 'UTC',
});

/** «ter., 13 de out.» a partir de `Y-m-d`. */
export function activitySessionDateLabel(date: string): string {
    return dateFormatter.format(new Date(`${date}T12:00:00Z`));
}

/**
 * «Realizada — todos presentes»: UM pedido, nenhum campo — o mesmo no Diário e na
 * «Visão geral» do Acompanhamento. A identificação da sessão (a ulid, ou a
 * atividade e a data) não é um campo escrito. Só o autor a pode guardar (o
 * servidor responde 404 a todos os outros).
 */
export function quickDoneSupport(session: Pick<SupportSessionItem, 'session_ulid' | 'activity_ulid' | 'occurs_on'>): void {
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
