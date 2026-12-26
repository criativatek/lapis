/** Uma entrada de cada tipo que `forgetTeacherWorkOnExit` tem de apagar, e uma que tem de ficar. */
const TEACHER_KEYS = [
    'lapis.lessons.search.last',
    'lapis.lessons.confirmedSummaries',
    'lapis.lessons.return',
    'lapispro:perfil-em-falta:tarefa',
    'lapispro:perfil-em-falta:elemento:turma',
    'lapis:comment-draft:/instruments/i/students/e/comment',
    'lapis:support-session-draft:1:sessao',
    'lapis:roster-import:token',
    'lapispro.classroom.run.v2:ambito',
];

export function seedTeacherStorage(): void {
    for (const key of [...TEACHER_KEYS, 'outra-coisa']) {
        window.sessionStorage.setItem(key, '{}');
    }
}

export function remainingStorageKeys(): string[] {
    return Array.from(
        { length: window.sessionStorage.length },
        (_, index) => window.sessionStorage.key(index) ?? '',
    ).sort();
}
