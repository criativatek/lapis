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
 * regresso), ao recuperar o rascunho (é consumido) e ao terminar a sessão.
 * Cada valor guarda o DONO (utilizador e organização): outra conta ou outra
 * organização no mesmo separador nunca o vê — é descartado à leitura.
 */

export type ProfileRequirementState =
    'resolved' | 'compatible' | 'in_preparation' | 'none';

/** Um perfil disponível que serve a turma (mesmo ano letivo e disciplina). */
export type RequirementProfile = {
    version_id: number;
    name: string;
    // B2: o ano de escolaridade do perfil («7.º e 8.º») e se não inclui o da turma.
    grade_levels_label?: string;
    grade_level_mismatch?: boolean;
};

export type ProfileRequirement = {
    class: { ulid: string; label: string; grade_level?: string | null };
    has_profile: boolean;
    // B3: o perfil que o ecrã viu — volta como `expected_profile_version`.
    current_profile?: { version_ulid: string; name: string } | null;
    archived: boolean;
    state: ProfileRequirementState;
    can_associate: boolean;
    can_manage_profiles: boolean;
    associate_url: string;
    profiles_url: string;
    create_profile_url: string;
    return_url: string | null;
    profiles: RequirementProfile[];
    sole_profile: RequirementProfile | null;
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

type Owned<T> = { owner: string; value: T };

/** Quem é dono do que se guarda: utilizador e organização atuais. */
export function storageOwner(
    auth:
        | {
              user?: { id?: number | string } | null;
              organization?: { ulid?: string } | null;
          }
        | null
        | undefined,
): string {
    return `${auth?.user?.id ?? 'anónimo'}:${auth?.organization?.ulid ?? 'sem-organização'}`;
}

function storage(): Storage | null {
    try {
        return typeof window === 'undefined' ? null : window.sessionStorage;
    } catch {
        // Armazenamento bloqueado (modo privado restrito): segue sem rascunho.
        return null;
    }
}

function readOwned<T>(key: string, owner: string): T | null {
    const raw = storage()?.getItem(key) ?? null;

    if (raw === null) {
        return null;
    }

    try {
        const stored = JSON.parse(raw) as Owned<T>;

        if (stored?.owner === owner && stored.value !== undefined) {
            return stored.value;
        }
    } catch {
        // Ilegível: descarta-se abaixo.
    }

    // De outra conta ou organização, ou corrompido: não se mostra a ninguém.
    storage()?.removeItem(key);

    return null;
}

/** true só se ficou mesmo guardado (quota cheia ou armazenamento bloqueado: false). */
function writeOwned(key: string, value: unknown, owner: string): boolean {
    const target = storage();

    if (target === null) {
        return false;
    }

    try {
        target.setItem(key, JSON.stringify({ owner, value }));

        return target.getItem(key) !== null;
    } catch {
        return false;
    }
}

/**
 * Só caminhos internos desta origem: nunca «//outro-sítio», um URL absoluto,
 * barras invertidas nem caracteres de controlo (que o browser ignora e que
 * fariam «/\t/outro-sítio» valer como «//outro-sítio»).
 */
export function isInternalPath(url: string | null | undefined): url is string {
    if (
        typeof url !== 'string' ||
        !url.startsWith('/') ||
        url.startsWith('//') ||
        url.includes('\\') ||
        /[\t\n\r]/.test(url)
    ) {
        return false;
    }

    if (typeof window === 'undefined') {
        return true;
    }

    try {
        return (
            new URL(url, window.location.origin).origin ===
            window.location.origin
        );
    } catch {
        return false;
    }
}

export function pendingTask(owner: string): PendingTask | null {
    const task = readOwned<PendingTask>(TASK_KEY, owner);

    return task !== null &&
        isInternalPath(task.return_url) &&
        typeof task.class_ulid === 'string'
        ? task
        : null;
}

export function rememberPendingTask(task: PendingTask, owner: string): boolean {
    if (!isInternalPath(task.return_url)) {
        return false;
    }

    return writeOwned(TASK_KEY, task, owner);
}

export function forgetPendingTask(): void {
    storage()?.removeItem(TASK_KEY);
}

export function saveInstrumentDraft(
    classUlid: string,
    draft: unknown,
    owner: string,
): boolean {
    return writeOwned(DRAFT_PREFIX + classUlid, draft, owner);
}

/** Lê sem consumir. */
export function instrumentDraft<T>(classUlid: string, owner: string): T | null {
    return readOwned<T>(DRAFT_PREFIX + classUlid, owner);
}

/** Lê e apaga: um rascunho recuperado não volta a aparecer. */
export function takeInstrumentDraft<T>(
    classUlid: string,
    owner: string,
): T | null {
    const draft = instrumentDraft<T>(classUlid, owner);
    forgetInstrumentDraft(classUlid);

    return draft;
}

export function forgetInstrumentDraft(classUlid: string): void {
    storage()?.removeItem(DRAFT_PREFIX + classUlid);
}

/** Cancelar a tarefa: esquece a indicação de regresso e o rascunho dela. */
export function cancelPendingTask(owner: string): void {
    const task = pendingTask(owner);

    if (task !== null) {
        forgetInstrumentDraft(task.class_ulid);
    }

    forgetPendingTask();
}

/** Ao terminar a sessão: nada disto fica no separador. */
export function forgetProfileTasks(): void {
    const target = storage();

    if (target === null) {
        return;
    }

    const keys: string[] = [];

    for (let index = 0; index < target.length; index++) {
        const key = target.key(index);

        if (
            key !== null &&
            (key === TASK_KEY || key.startsWith(DRAFT_PREFIX))
        ) {
            keys.push(key);
        }
    }

    keys.forEach((key) => target.removeItem(key));
}

/** «Voltar à pauta de 8.º A» → «à pauta de 8.º A», para «voltamos à pauta…». */
export function destinationOf(returnLabel: string): string {
    return returnLabel.replace(/^Voltar\s+/u, '');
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
