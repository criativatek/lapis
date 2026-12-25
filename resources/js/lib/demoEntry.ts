/**
 * OS PERCURSOS DE ENTRADA e a ligação discreta à turma de demonstração.
 *
 * Três percursos (decisão do responsável): «Experimentar com uma turma de
 * exemplo», «Começar com as minhas turmas» e «Explorar livremente». Só uma
 * conta NOVA os vê, no lugar natural do onboarding (o topo do Painel, onde
 * vivem os «Primeiros passos»). Uma conta que já trabalha não vê nada imposto:
 * tem só uma ligação discreta no fim do Painel, nunca um modal nem um bloqueio.
 *
 * A PREFERÊNCIA («explorei livremente», «ocultei a demonstração») é de
 * apresentação e vive SÓ no browser, como a disposição do Painel
 * (`dashboardLayout.ts`) e a lista dispensada (`readinessDismissal.ts`): sem
 * migração, sem coluna nova, nada enviado ao servidor e nenhuma métrica de
 * utilização. Sem `localStorage` (janela privada, bloqueado) vale só nesta
 * visita. A chave é por pessoa e por organização; não é por ano letivo, porque
 * ocultar a demonstração não é uma escolha que deva voltar sozinha.
 */

import type { ReadinessItem } from '@/components/dashboard/ReadinessChecklist.vue';
import { sheet as demoSheet } from '@/routes/demo';

const KEY_PREFIX = 'lapis.dashboard.demo-entry.v1';

/** Onde a demonstração começa: a pauta da turma de exemplo (rota `demo.sheet`, pelo Wayfinder: renomear a rota não deixa a ligação a apontar para o vazio). */
export const DEMO_ENTRY_HREF = demoSheet.url();

export type DemoEntryPreference = {
    /** Escolheu «Explorar livremente»: os percursos não voltam ao topo do Painel. */
    explored: boolean;
    /** «Ocultar a demonstração»: nem os percursos nem a ligação discreta a mostram. */
    hidden: boolean;
};

export type EntryCta = { label: string; href: string };

/** O que os percursos precisam de saber da prontidão (o mesmo objeto que o Painel já recebe). */
export type EntryReadiness = {
    has_class?: boolean;
    items: ReadinessItem[];
    accompaniment_only?: boolean;
    prepare_year?: EntryCta;
};

export type EntryFirstSteps = { items: { id: string; description: string; cta: EntryCta | null }[] };

export function demoEntryKey(userId: number | string | null | undefined, organizationUlid: string | null | undefined): string {
    return `${KEY_PREFIX}:${userId ?? 'x'}:${organizationUlid ?? 'x'}`;
}

/** Leitura segura: sem storage, ou com um valor estranho, nada fica escolhido. */
export function readDemoEntry(key: string): DemoEntryPreference {
    try {
        const parsed: unknown = JSON.parse(window.localStorage.getItem(key) ?? '{}');

        if (parsed === null || typeof parsed !== 'object') {
            return { explored: false, hidden: false };
        }

        const record = parsed as Record<string, unknown>;

        return { explored: record.explored === true, hidden: record.hidden === true };
    } catch {
        return { explored: false, hidden: false };
    }
}

/** Escrita segura; devolve se ficou guardada (a UI continua a funcionar nesta visita mesmo que não). */
export function writeDemoEntry(key: string, preference: DemoEntryPreference): boolean {
    try {
        if (!preference.explored && !preference.hidden) {
            window.localStorage.removeItem(key);
        } else {
            window.localStorage.setItem(key, JSON.stringify(preference));
        }

        return true;
    } catch {
        return false;
    }
}

/**
 * A demonstração existe para esta conta? Só com a chave ligada no servidor
 * (`demoClassEnabled` nas props partilhadas, `lapis.demo_class_enabled`): desligada,
 * as rotas respondem 404. As rotas `/demonstracao/*` estão do lado das turmas
 * da escola (`module:classes` + `school-class`): sem o módulo, ou no contexto
 * do ensino superior, a ligação levaria a uma recusa. Apresentação apenas; o
 * servidor volta a verificar.
 */
export function demoAvailable(enabled: boolean | undefined, modules: readonly string[], higherEducation: { active: boolean } | null | undefined): boolean {
    return enabled === true && modules.includes('classes') && higherEducation?.active !== true;
}

/**
 * Conta NOVA: sem turma neste ano e sem perfil de avaliação. Ficam de fora,
 * de propósito, as contas que já trabalham noutro ano (a lista oferece
 * «Preparar este ano letivo») e quem só acompanha alunos (não é empurrado para
 * turmas). Um Painel antigo sem `has_class` conta como «tem turma».
 */
export function isNewAccount(readiness: EntryReadiness): boolean {
    if (readiness.has_class !== false || readiness.accompaniment_only === true || readiness.prepare_year !== undefined) {
        return false;
    }

    return !readiness.items.some((item) => item.id === 'assessment_profile' && item.completed);
}

/**
 * «Começar com as minhas turmas» segue o percurso REAL: o passo que os
 * «Primeiros passos» já calculam para a primeira turma (ano letivo →
 * disciplinas → turma, só com o que o professor pode fazer) e, sem ele, o
 * próximo passo da prontidão. Sem nenhum (o passo é do responsável da
 * organização), fica a explicação de a quem pedir.
 */
export function startCta(readiness: EntryReadiness, firstSteps: EntryFirstSteps): { cta: EntryCta | null; waitingFor: string | null } {
    const classStep = firstSteps.items.find((item) => item.id === 'class');

    if (classStep?.cta) {
        return { cta: classStep.cta, waitingFor: null };
    }

    const next = readiness.items.find((item) => item.is_next && item.cta !== null);

    if (next?.cta) {
        return { cta: next.cta, waitingFor: null };
    }

    return { cta: null, waitingFor: classStep?.description ?? readiness.items.find((item) => !item.completed && !item.can_act)?.description ?? null };
}
