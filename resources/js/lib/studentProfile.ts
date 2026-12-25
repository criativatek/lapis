/**
 * Os tipos da ficha individual e do horário do aluno acompanhado (E13, contributo 1,
 * decisão 5). O servidor decide o que cada pessoa lê (AccompaniedStudentProfile,
 * StudentWeekSchedule); aqui só se apresenta.
 */

export type ProfileCharacterisationRow = {
    class_label: string;
    subject: string;
    strengths: string | null;
    interests: string | null;
    updated_on: string | null;
};

export type ProfileDiary = {
    from: string;
    to: string;
    days: number;
    registered: number;
    done: number;
    partial: number;
    not_held: number;
    present: number;
    partial_presence: number;
    absent: number;
    last_on: string | null;
};

export type ProfileScheduleSummary = {
    week_starts_on: string;
    lessons: number;
    supports: number;
    /** Atividades externas do perfil pedagógico com dia e horas (§10.20). */
    external?: number;
    conflicts: number;
    hidden_classes: number;
};

export type StudentProfile = {
    grade_levels_label: string | null;
    /** `teaches: false` — quem lê não leciona nenhuma turma atual do aluno: a caracterização não lhe abre. */
    characterisation: { teaches: boolean; rows: ProfileCharacterisationRow[] };
    diary: ProfileDiary;
    schedule: ProfileScheduleSummary;
};

/** Aula, apoio ou atividade externa do perfil pedagógico (§10.20). */
export type ScheduleItemType = 'lesson' | 'support' | 'external';

export type ScheduleItem = {
    key: string;
    type: ScheduleItemType;
    starts_at: string;
    ends_at: string;
    label: string;
    detail: string;
    is_own: boolean;
    /** Só num apoio do próprio: abre-se e edita-se a partir do horário. */
    activity_ulid?: string | null;
    in_class: boolean;
    conflict: boolean;
    expected_overlap: boolean;
};

export type ScheduleDay = {
    date: string;
    weekday: number;
    weekday_label: string;
    is_today: boolean;
    non_teaching: boolean;
    /** O calendário diz que o dia é não letivo, mesmo com uma atividade externa marcada. */
    school_closed?: boolean;
    items: ScheduleItem[];
};

export type ScheduleBrief = { type: ScheduleItemType; label: string; detail: string; starts_at: string; ends_at: string };

export type ScheduleConflict = {
    date: string;
    weekday_label: string;
    kind: ScheduleItemType;
    expected: boolean;
    first: ScheduleBrief;
    second: ScheduleBrief;
};

export type StudentWeek = {
    week: { starts_on: string; ends_on: string; previous: string; next: string; is_current: boolean };
    days: ScheduleDay[];
    conflicts: ScheduleConflict[];
    counts: { lessons: number; supports: number; external?: number; conflicts: number; expected: number };
    curricular: {
        available: boolean;
        has_classes: boolean;
        /** Turmas que quem lê leciona. */
        shown: string[];
        /** Turmas atuais do aluno de que quem o acompanha lê só os tempos (CLASS_TIMETABLE). */
        times_only?: string[];
        hidden: { label: string; subject: string; academic_year: string }[];
    };
};

/** «2026-10-15» → «15/10/2026». */
export function dayMonthYear(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}

/** «2026-10-15» → «15/10». */
export function dayMonth(value: string): string {
    const [, month, day] = value.split('-');

    return `${day}/${month}`;
}

/** «1 sessão», «2 sessões» — sem frases feitas com «(s)». */
export function plural(count: number, one: string, many: string): string {
    return `${count} ${count === 1 ? one : many}`;
}

/** A frase de uma sobreposição, sem nomes de alunos: o que é, de quando a quando. */
export function conflictSentence(conflict: ScheduleConflict): string {
    const describe = (brief: ScheduleBrief): string =>
        `${brief.type === 'lesson' ? 'Aula de ' : ''}${brief.label} (${brief.starts_at}–${brief.ends_at}${brief.detail ? `, ${brief.detail}` : ''})`;

    return `${conflict.weekday_label}, ${dayMonth(conflict.date)}: ${describe(conflict.first)} sobrepõe-se a ${describe(conflict.second)}.`;
}

/** Uma atividade externa do perfil pedagógico (§10.20). Hoje só `extracurricular`. */
export type ExternalActivity = {
    ulid: string;
    kind: 'extracurricular';
    kind_label: string;
    label: string;
    weekday: number | null;
    weekday_label: string | null;
    starts_at: string | null;
    ends_at: string | null;
    note: string | null;
};

/** Quem mudou uma parte do perfil por último, e quando. */
export type ProfileChange = { by: string; on: string } | null;

/**
 * O perfil pedagógico do aluno (§10.20): da organização, não da turma. Lê-o e escreve-o quem
 * tem hoje uma relação com o aluno; o servidor só o envia a essas pessoas.
 */
export type PedagogicalProfile = {
    student_ulid: string;
    exists: boolean;
    interests: string | null;
    strengths: string | null;
    activities: ExternalActivity[];
    changes: { interests: ProfileChange; strengths: ProfileChange; activities: ProfileChange };
    lock_version: number;
    edit_href: string;
};

/** «Terça-feira, 17:00–18:30» — ou só o dia, ou nada. */
export function activityWhen(activity: Pick<ExternalActivity, 'weekday_label' | 'starts_at' | 'ends_at'>): string | null {
    if (activity.weekday_label === null) {
        return null;
    }

    return activity.starts_at !== null && activity.ends_at !== null ? `${activity.weekday_label}, ${activity.starts_at}–${activity.ends_at}` : activity.weekday_label;
}

/** «Atualizado por Ana Fictícia a 15/10/2026». */
export function changeSentence(change: ProfileChange): string | null {
    return change === null ? null : `Atualizado por ${change.by} a ${dayMonthYear(change.on)}`;
}
