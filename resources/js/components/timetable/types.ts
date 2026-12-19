import type { ActivitySessionItem } from '@/lib/activitySessions';

/**
 * Os tipos que o Horário do Professor e os seus diálogos partilham. Vêm do
 * servidor tal e qual (TeacherTimetableController::index).
 */
export type TimetableSlot = {
    ulid: string;
    day_of_week: number;
    starts_at: string;
    ends_at: string;
    occurs_on?: string;
    starts_on: string | null;
    ends_on: string | null;
    already_in_vigor?: boolean;
    requires_versioning?: boolean;
    class_group_id?: number | null;
    class_group_label?: string | null;
    /** `id`: o corpo dos pedidos a `lesson-slots` leva o id da turma. */
    school_class: {
        id?: number;
        ulid: string;
        label: string;
        identity_tone?: string | null;
        /** `false` numa turma que só observa: consulta-se, não se edita. */
        can_update?: boolean;
    };
    subject: string;
};

export type TimetableClassOption = {
    id?: number;
    ulid: string;
    label: string;
    subject: string;
    identity_tone?: string | null;
    can_update?: boolean;
};

/** O dia e as horas de uma célula livre da grelha (0.267.0). Sempre editáveis no diálogo. */
export type TimePrefill = { day_of_week: number; starts_at: string; ends_at: string };

/**
 * Uma marcação já existente na semana mostrada, para o aviso ANTES de guardar. `refused`: outra
 * atividade do próprio, que o servidor não aceita à mesma hora; as restantes só avisam.
 */
export type BusyTime = TimePrefill & { key: string; label: string; refused?: boolean };

/** A vigência que um horário ou uma atividade NOVOS propõem (0.276.0): o ano letivo do contexto, do dia de hoje ao fim. */
export type DefaultValidity = { starts_on: string; ends_on: string; label: string };

/** O que o próprio já tem no horário (OwnSupportSchedule::commitments). */
export type Commitment = TimePrefill & {
    key: string;
    kind: 'lesson' | 'support' | 'activity';
    ulid: string | null;
    label: string;
    detail: string;
    /** Uma aula: a turma e a ligação para «Aulas e Sumários» dessa semana, filtrada por ela. */
    class_ulid?: string;
    href?: string;
    /** Uma outra atividade: a sessão dessa data, para registar o sumário. */
    occurrence?: ActivitySessionItem | null;
};

export type TimetableActivity = {
    ulid: string;
    kind: string;
    kind_label: string;
    title: string;
    day_of_week: number;
    starts_at: string;
    ends_at: string;
    starts_on: string | null;
    ends_on: string | null;
    school_class: { ulid: string; label: string } | null;
    /** Numeração opcional das sessões (0.170.0). */
    numbering_enabled?: boolean;
    numbering_start?: number;
    /** Sessões com registos: se houver, eliminar o bloco fecha-o em vez de o apagar. */
    records_count?: number;
    /** A ocorrência do bloco na semana mostrada, com o estado da sessão dessa data. */
    occurrence?: ActivitySessionItem | null;
    /** Apoios (E13): modalidade, local e participantes. Ausentes nas restantes atividades. */
    modality?: string | null;
    modality_label?: string | null;
    location?: string | null;
    participants?: SupportParticipantRow[];
};

/** Um participante de um apoio (E13, EE08), com as datas de entrada e de saída. */
export type SupportParticipantRow = {
    /** `null` num participante acabado de acrescentar. */
    ulid: string | null;
    /** ULID do aluno. */
    student: string;
    identification: string;
    starts_on: string;
    ends_on: string | null;
};

export type SupportCandidates = {
    accompanied: { ulid: string; identification: string }[];
    classes: {
        label: string;
        students: { ulid: string; identification: string; class_number?: number | null }[];
    }[];
};

export type TimetableActivityKindOption = { value: string; label: string };

export const WEEKDAYS = [
    'segunda-feira',
    'terça-feira',
    'quarta-feira',
    'quinta-feira',
    'sexta-feira',
    'sábado',
    'domingo',
];
