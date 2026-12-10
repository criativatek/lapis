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

export type ScheduleItem = {
    key: string;
    type: 'lesson' | 'support';
    starts_at: string;
    ends_at: string;
    label: string;
    detail: string;
    is_own: boolean;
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
    items: ScheduleItem[];
};

export type ScheduleBrief = { type: 'lesson' | 'support'; label: string; detail: string; starts_at: string; ends_at: string };

export type ScheduleConflict = {
    date: string;
    weekday_label: string;
    kind: 'lesson' | 'support';
    expected: boolean;
    first: ScheduleBrief;
    second: ScheduleBrief;
};

export type StudentWeek = {
    week: { starts_on: string; ends_on: string; previous: string; next: string; is_current: boolean };
    days: ScheduleDay[];
    conflicts: ScheduleConflict[];
    counts: { lessons: number; supports: number; conflicts: number; expected: number };
    curricular: {
        available: boolean;
        has_classes: boolean;
        shown: string[];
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
