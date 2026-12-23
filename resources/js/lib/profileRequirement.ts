/**
 * «Esta turma ainda não tem perfil de avaliação» — o que o servidor descreve
 * (App\Actions\AssessmentProfiles\DescribeProfileRequirement) e a tarefa que o
 * professor deixou a meio enquanto foi tratar do perfil.
 *
 * PORQUÊ sessionStorage (e não localStorage, nem a base de dados):
 * - fica no separador: fecha-se o separador, desaparece — num computador
 *   partilhado da escola não sobra nada para o colega seguinte;
 * - nunca sai do browser: não há migração nem cópia no servidor de um rascunho
 *   que o professor ainda não decidiu guardar;
 * - só guarda a ESTRUTURA do elemento (título, data, cotações, questões) e a
 *   indicação de regresso. Nada de alunos: as adaptações por aluno (o slot
 *   `adaptations`) ficam de fora de propósito.
 * Limpa-se ao concluir (o elemento é guardado), ao cancelar (na faixa de
 * regresso) ou ao descartar o rascunho recuperado.
 */

export type ProfileRequirementState =
    'resolved' | 'compatible' | 'in_preparation' | 'none';

export type ProfileRequirement = {
    class: { ulid: string; label: string };
    has_profile: boolean;
    state: ProfileRequirementState;
    can_associate: boolean;
    can_manage_profiles: boolean;
    associate_url: string;
    profiles_url: string;
    create_profile_url: string;
    return_url: string | null;
    profiles: { version_id: number; name: string }[];
    sole_profile: { version_id: number; name: string } | null;
    drafts: { ulid: string; name: string }[];
    who_can_associate: string | null;
    who_can_manage: string | null;
};

/** A tarefa a retomar quando o perfil estiver resolvido. */
export type PendingTask = {
    class_ulid: string;
    class_label: string;
    // «Voltar a criar o elemento de avaliação de 7.º B»
    return_label: string;
    return_url: string;
    // Há um rascunho do formulário guardado para esta turma?
    has_draft: boolean;
};

const TASK_KEY = 'lapispro:perfil-em-falta:tarefa';
const DRAFT_PREFIX = 'lapispro:perfil-em-falta:elemento:';

function storage(): Storage | null {
    try {
        return typeof window === 'undefined' ? null : window.sessionStorage;
    } catch {
        // Armazenamento bloqueado (modo privado restrito): segue sem rascunho.
        return null;
    }
}

function readJson<T>(key: string): T | null {
    const raw = storage()?.getItem(key) ?? null;

    if (raw === null) {
        return null;
    }

    try {
        return JSON.parse(raw) as T;
    } catch {
        storage()?.removeItem(key);

        return null;
    }
}

function writeJson(key: string, value: unknown): void {
    try {
        storage()?.setItem(key, JSON.stringify(value));
    } catch {
        // Quota cheia ou armazenamento bloqueado: a navegação segue na mesma.
    }
}

/** Só caminhos internos: nunca «//outro-sítio» nem um URL absoluto. */
export function isInternalPath(url: string | null | undefined): url is string {
    return (
        typeof url === 'string' &&
        url.startsWith('/') &&
        !url.startsWith('//') &&
        !url.includes('\\')
    );
}

export function pendingTask(): PendingTask | null {
    const task = readJson<PendingTask>(TASK_KEY);

    return task !== null &&
        isInternalPath(task.return_url) &&
        typeof task.class_ulid === 'string'
        ? task
        : null;
}

export function rememberPendingTask(task: PendingTask): void {
    if (!isInternalPath(task.return_url)) {
        return;
    }

    writeJson(TASK_KEY, task);
}

export function forgetPendingTask(): void {
    storage()?.removeItem(TASK_KEY);
}

export function saveInstrumentDraft(classUlid: string, draft: unknown): void {
    writeJson(DRAFT_PREFIX + classUlid, draft);
}

export function instrumentDraft<T>(classUlid: string): T | null {
    return readJson<T>(DRAFT_PREFIX + classUlid);
}

export function forgetInstrumentDraft(classUlid: string): void {
    storage()?.removeItem(DRAFT_PREFIX + classUlid);
}

/** Cancelar a tarefa: esquece a indicação de regresso e o rascunho dela. */
export function cancelPendingTask(): void {
    const task = pendingTask();

    if (task !== null) {
        forgetInstrumentDraft(task.class_ulid);
    }

    forgetPendingTask();
}

/** O caminho atual (sem o domínio), para comparar com o de regresso. */
export function currentPath(): string {
    if (typeof window === 'undefined') {
        return '';
    }

    return window.location.pathname + window.location.search;
}

export function samePath(a: string, b: string): boolean {
    return (
        a.split('?')[0].replace(/\/+$/, '') ===
        b.split('?')[0].replace(/\/+$/, '')
    );
}
