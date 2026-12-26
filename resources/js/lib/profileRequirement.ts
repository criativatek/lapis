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
 * Limpa-se ao concluir (o elemento é guardado), ao descartar, ao cancelar (na
 * faixa de regresso), ao terminar a sessão e quando expira.
 * Cada valor guarda o DONO (utilizador e organização): outra conta ou outra
 * organização no mesmo separador nunca o vê — é descartado à leitura.
 *
 * O rascunho NÃO é consumido ao ser recuperado: fica no separador até ser
 * guardado, descartado ou expirar, para que um recarregamento acidental não o
 * perca. Enquanto o formulário está aberto, mantém-se atualizado.
 *
 * Recuperar sozinho ou só oferecer? O rascunho leva `resume`:
 * - `true` enquanto o professor está mesmo a meio do regresso (a visita para o
 *   perfil arrancou) ou com o formulário recuperado aberto. `resume` sozinho
 *   não basta: o formulário só o recupera sozinho, com «Voltámos…», se houver
 *   a TAREFA EM ESPERA desta turma com regresso a esta página, ou se esta
 *   página acabou de ser recarregada (F5). Sem nenhuma das duas (a tarefa foi
 *   cancelada, expirou ou o professor foi lá por outro caminho), é oferecido;
 * - `false` depois de uma saída falhada ou cancelada, ou quando o professor
 *   saiu do formulário sem guardar → ao reabrir o formulário DESSA turma,
 *   só se oferece, com discrição: «Há um texto por guardar de 14:32.
 *   [Recuperar] [Descartar]». Nunca se preenche um formulário sem o professor
 *   pedir.
 *
 * VALIDADE: 24 horas desde a última gravação (PROFILE_TASK_TTL_MS), além do
 * fim do separador que o sessionStorage já impõe. Porquê 24 h: cobre um dia de
 * aulas com o separador aberto (sair para o perfil, voltar à noite) e o
 * recarregamento do dia seguinte de manhã cedo; mais do que isso, um texto
 * esquecido num separador que ficou aberto num computador partilhado deixaria
 * de ser trabalho em curso para passar a ser resto. A tarefa em espera segue
 * a mesma validade. Um registo sem data (anterior à validade) conta como
 * expirado.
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

/**
 * Interruptor de «Terminar sessão» (forgetProfileTasks): enquanto ligado, as
 * gravações em segundo plano do rascunho são recusadas.
 */
let writesSuspended = false;

/** 24 horas: ver a nota «VALIDADE» acima. */
export const PROFILE_TASK_TTL_MS = 24 * 60 * 60 * 1000;

type Owned<T> = {
    owner: string;
    value: T;
    // Quando foi gravado (ms). Ausente nos valores gravados antes da validade.
    saved_at?: number;
    // Só nos rascunhos: recuperar sozinho (true) ou apenas oferecer (false).
    resume?: boolean;
};

type OwnedRecord<T> = { value: T; savedAt: number; resume: boolean };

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

function readRecord<T>(key: string, owner: string): OwnedRecord<T> | null {
    const raw = storage()?.getItem(key) ?? null;

    if (raw === null) {
        return null;
    }

    try {
        const stored = JSON.parse(raw) as Owned<T>;
        const savedAt =
            typeof stored?.saved_at === 'number' ? stored.saved_at : null;
        // Sem data (gravado antes da validade existir) conta como expirado:
        // não se sabe a idade, e na dúvida não se mostra.
        const expired =
            savedAt === null || Date.now() - savedAt > PROFILE_TASK_TTL_MS;

        if (stored?.owner === owner && stored.value !== undefined && !expired) {
            return {
                value: stored.value,
                savedAt: savedAt as number,
                resume: stored.resume === true,
            };
        }
    } catch {
        // Ilegível: descarta-se abaixo.
    }

    // De outra conta ou organização, expirado ou corrompido: não se mostra a
    // ninguém.
    storage()?.removeItem(key);

    return null;
}

function readOwned<T>(key: string, owner: string): T | null {
    return readRecord<T>(key, owner)?.value ?? null;
}

/** true só se ficou mesmo guardado (quota cheia ou armazenamento bloqueado: false). */
function writeOwned(
    key: string,
    value: unknown,
    owner: string,
    resume?: boolean,
): boolean {
    const target = storage();

    if (target === null) {
        return false;
    }

    const record: Owned<unknown> = { owner, value, saved_at: Date.now() };

    if (resume !== undefined) {
        record.resume = resume;
    }

    try {
        target.setItem(key, JSON.stringify(record));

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

    // Um gesto deliberado do professor: volta a permitir gravar.
    writesSuspended = false;

    return writeOwned(TASK_KEY, task, owner);
}

export function forgetPendingTask(): void {
    storage()?.removeItem(TASK_KEY);
}

/**
 * Grava (ou atualiza) o rascunho do elemento desta turma. `resume` diz se, ao
 * reabrir o formulário, se recupera sozinho (true) ou só se oferece (false).
 */
export function saveInstrumentDraft(
    classUlid: string,
    draft: unknown,
    owner: string,
    options: { resume?: boolean; background?: boolean } = {},
): boolean {
    // Depois de «Terminar sessão», uma gravação em segundo plano (o formulário
    // a desmontar, a sincronização) não ressuscita o rascunho apagado. Só um
    // gesto do professor (sair para o perfil, recuperar) volta a permitir.
    if (options.background === true && writesSuspended) {
        return false;
    }

    if (options.background !== true) {
        writesSuspended = false;
    }

    return writeOwned(
        DRAFT_PREFIX + classUlid,
        draft,
        owner,
        options.resume ?? false,
    );
}

/** Lê sem consumir. */
export function instrumentDraft<T>(classUlid: string, owner: string): T | null {
    return readOwned<T>(DRAFT_PREFIX + classUlid, owner);
}

/** O rascunho com a hora em que foi gravado e se é para recuperar sozinho. */
export function storedInstrumentDraft<T>(
    classUlid: string,
    owner: string,
): { draft: T; savedAt: number; resume: boolean } | null {
    const record = readRecord<T>(DRAFT_PREFIX + classUlid, owner);

    return record === null
        ? null
        : {
              draft: record.value,
              savedAt: record.savedAt,
              resume: record.resume,
          };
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
    writesSuspended = true;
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

/**
 * Esta página é a que o browser acabou de RECARREGAR (F5), e não uma visita
 * Inertia posterior? Só aí um rascunho a meio pode voltar sem a tarefa.
 */
export function isReloadOfCurrentPage(): boolean {
    if (typeof window === 'undefined' || typeof performance === 'undefined') {
        return false;
    }

    const entry = performance.getEntriesByType?.('navigation')?.[0] as
        PerformanceNavigationTiming | undefined;

    if (entry?.type !== 'reload') {
        return false;
    }

    try {
        const loaded = new URL(entry.name);

        return (
            loaded.pathname + loaded.search ===
            window.location.pathname + window.location.search
        );
    } catch {
        return false;
    }
}

export function samePath(a: string, b: string): boolean {
    return (
        a.split('?')[0].replace(/\/+$/, '') ===
        b.split('?')[0].replace(/\/+$/, '')
    );
}

/**
 * Há trabalho do F1 por guardar NESTE separador, deste dono: a tarefa em espera
 * ou um rascunho de elemento de avaliação (oferecido ou recuperado)? Usado
 * antes de mudar de organização: o dono muda e esse texto deixa de estar
 * disponível aqui (nunca passa para a outra organização).
 *
 * Não apaga nada ao ler: os rascunhos de outro dono ficam como estão (são
 * descartados, como sempre, quando o formulário os tenta ler).
 */
export function unsavedProfileWork(
    owner: string,
): { class_label: string | null } | null {
    const task = pendingTask(owner);

    if (task !== null) {
        return { class_label: task.class_label };
    }

    const target = storage();

    if (target === null) {
        return null;
    }

    for (let index = 0; index < target.length; index++) {
        const key = target.key(index);

        if (key === null || !key.startsWith(DRAFT_PREFIX)) {
            continue;
        }

        try {
            const stored = JSON.parse(target.getItem(key) ?? 'null') as Owned<{
                class_label?: unknown;
            }> | null;
            const savedAt =
                typeof stored?.saved_at === 'number' ? stored.saved_at : null;

            if (
                stored?.owner === owner &&
                stored.value !== undefined &&
                savedAt !== null &&
                Date.now() - savedAt <= PROFILE_TASK_TTL_MS
            ) {
                const label = stored.value?.class_label;

                return {
                    class_label:
                        typeof label === 'string' && label !== ''
                            ? label
                            : null,
                };
            }
        } catch {
            // Ilegível: não é trabalho de ninguém.
        }
    }

    return null;
}
