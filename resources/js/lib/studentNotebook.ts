/**
 * A CADERNETA PEDAGÓGICA do aluno (docs/domain-model.md §10.21): os tipos que o servidor envia
 * e as pequenas regras de apresentação partilhadas pela página, pelo formulário e pelo resumo
 * da ficha e da «Evolução do aluno».
 *
 * O servidor decide sempre o que cada pessoa lê (o âmbito avaliado contra a relação de hoje);
 * aqui só se apresenta.
 */
export type NotebookScope = 'private' | 'accompaniment' | 'student_teachers';

export type NotebookOption = { value: string; label: string };

export type NotebookScopeOption = { value: NotebookScope; label: string; description: string };

export type NotebookEntry = {
    ulid: string;
    kind: string;
    kind_label: string;
    body: string;
    occurred_on: string;
    context: 'class' | 'accompaniment' | 'general';
    context_label: string;
    scope: NotebookScope;
    scope_label: string;
    author: string;
    is_own: boolean;
    edited: boolean;
    can_edit: boolean;
    can_narrow: boolean;
    can_delete: boolean;
    /** Só nos registos do próprio. */
    context_token?: string;
    lock_version?: number;
};

export type NotebookSummary = {
    count: number;
    latest: NotebookEntry[];
    href: string;
    can_write: boolean;
};

export type NotebookFormOptions = {
    kinds: NotebookOption[];
    scopes: NotebookScopeOption[];
    contexts: NotebookOption[];
    default_scope: NotebookScope;
    today: string;
    max_length: number;
    /** Alguém acompanha hoje o aluno. Sem ninguém, «Equipa de acompanhamento» fica por agora só com o autor. */
    accompanied?: boolean;
};

const SCOPE_RANK: Record<NotebookScope, number> = { private: 0, accompaniment: 1, student_teachers: 2 };

/** «AAAA-MM-DD» → «DD/MM/AAAA». */
export function notebookDate(value: string): string {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year}`;
}

/**
 * Os âmbitos que um registo pode tomar quando o autor já só pode ESTREITAR a partilha: o atual
 * e os mais estreitos.
 */
export function narrowerOrEqualScopes(options: NotebookScopeOption[], current: NotebookScope): NotebookScopeOption[] {
    return options.filter((option) => SCOPE_RANK[option.value] <= SCOPE_RANK[current]);
}

/** A cor discreta do selo do âmbito: só o «Só eu» se distingue. */
export function scopeBadgeClass(scope: NotebookScope): string {
    return scope === 'private'
        ? 'border-border bg-muted text-muted-foreground'
        : 'border-blue-200 bg-blue-50 text-blue-900 dark:border-blue-800 dark:bg-blue-950/40 dark:text-blue-100';
}
