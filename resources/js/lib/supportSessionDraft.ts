import type { ResourceReference } from '@/lib/pedagogicalResources';

/**
 * O RASCUNHO DO FORMULÁRIO DE UMA SESSÃO DE APOIO (E13, incremento D): o que o
 * professor já escreveu sobrevive a um recarregamento da página (um telefone que
 * recarrega o separador, uma rede que cai) até guardar.
 *
 * `sessionStorage`, NÃO `localStorage`, de propósito: são observações sobre
 * crianças, e o rascunho morre com o separador em vez de ficar no navegador do
 * professor. Nada vai para o servidor antes de «Guardar», e guardar apaga-o.
 * Armazenamento indisponível ou cheio nunca parte o formulário.
 */
export type SupportSessionDraft = {
    summary: string;
    next_steps: string;
    share_next_steps: boolean;
    duration_minutes: string;
    participants: Record<
        string,
        {
            presence: 'present' | 'absent' | 'partial';
            observation: string;
            share: boolean;
            /** Diário com etiquetas (decisão 4). Ausentes num rascunho anterior. */
            appraisal?: string | null;
            goals?: string[];
            record_goals?: string[];
        }
    >;
    tag_ulids?: string[];
    /** Os recursos da biblioteca referidos (EE17): título, tipo e ligação. Ausentes num rascunho anterior. */
    resources?: ResourceReference[];
    measure_ulids: string[];
    reason: string;
    reschedule: { on: boolean; date: string; starts_at: string; ends_at: string };
};

const PREFIX = 'lapis:support-session-draft';

export function supportSessionDraftKey(userId: number | string, sessionKey: string): string {
    return `${PREFIX}:${userId}:${sessionKey}`;
}

export function readSupportSessionDraft(key: string): SupportSessionDraft | null {
    try {
        const raw = sessionStorage.getItem(key);

        if (raw === null) {
            return null;
        }

        const parsed = JSON.parse(raw) as Partial<SupportSessionDraft> | null;

        if (parsed === null || typeof parsed !== 'object' || typeof parsed.participants !== 'object') {
            return null;
        }

        return parsed as SupportSessionDraft;
    } catch {
        return null;
    }
}

export function writeSupportSessionDraft(key: string, draft: SupportSessionDraft): void {
    try {
        sessionStorage.setItem(key, JSON.stringify(draft));
    } catch {
        // O armazenamento do navegador é opcional.
    }
}

/** Ao terminar a sessão: as observações sobre alunos não ficam neste separador. */
export function forgetSupportSessionDrafts(): void {
    try {
        const keys: string[] = [];

        for (let index = 0; index < sessionStorage.length; index++) {
            const key = sessionStorage.key(index);

            if (key?.startsWith(`${PREFIX}:`)) {
                keys.push(key);
            }
        }

        keys.forEach((key) => sessionStorage.removeItem(key));
    } catch {
        // O armazenamento do navegador é opcional.
    }
}

export function clearSupportSessionDraft(key: string): void {
    try {
        sessionStorage.removeItem(key);
    } catch {
        // idem
    }
}
