import type { InertiaLinkProps } from '@inertiajs/vue3';
import type { LucideIcon } from '@lucide/vue';

export type BreadcrumbItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
};

export type NavItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
    icon?: LucideIcon;
    isActive?: boolean;
};

/**
 * A teacher menu entry as shared from the backend (config/navigation.php,
 * filtered by NavigationBuilder). `href` is null for a page a later phase will
 * build; `built` is true only for pages that already exist.
 */
export type SharedNavItem = {
    key: string;
    label: string;
    /** One line on what the page is for. Null on items that need no explaining. */
    description: string | null;
    /** Extra path fragments that should mark this entry as the current one. */
    match: string[];
    icon: string;
    /** A frequent destination, marked quietly in the sidebar — never the same look as the active entry. */
    priority: boolean;
    phase: number;
    href: string | null;
    built: boolean;
};

export type SharedNavSection = {
    label: string | null;
    items: SharedNavItem[];
};

export type SharedNav = {
    sections: SharedNavSection[];
    footer: SharedNavItem[];
};

/** The class a `{class}`-bound route put in view — the one its controller already authorised. */
export type ScopeClass = {
    ulid: string;
    label: string;
    subject: string;
    gradeLevel: string | null;
};

/** A class the header chip can switch to, with the destination the server worked out (ClassSwitcher). */
export type ScopeClassOption = ScopeClass & {
    href: string;
    is_current: boolean;
};

/**
 * The header context. `academicYear` reflects the organization's resolved
 * academic year once one exists (session selection with the
 * AcademicYearRetentionClassifier fallback); `class` is the turma in view, or
 * null on a page without one; `classes` is empty whenever `class` is.
 */
export type WorkScope = {
    academicYear: string | null;
    class: ScopeClass | null;
    classes: ScopeClassOption[];
};

export type SelectableAcademicYear = {
    ulid: string;
    label: string;
    is_current: boolean;
    /** Só no contexto do ensino superior: a instituição do ano (o nome do ano pode repetir-se). */
    institution?: string | null;
};

/**
 * O contexto do ensino superior (D2/D3), partilhado SÓ com contas que têm a capacidade
 * `higher_education`: sem ela a chave não existe. `active` é verdadeiro quando o ano
 * selecionado é do superior — não há «regime» guardado.
 */
export type SharedHigherEducation = {
    active: boolean;
    /** A página é comum aos dois níveis e preserva o contexto de origem do separador. */
    common?: boolean;
    href: string;
};

/**
 * O que quem vê a turma pode fazer nela (`ClassAccess` no servidor, partilhado
 * em todas as páginas de uma turma). APRESENTAÇÃO: esconde o que o servidor
 * recusaria; a regra é de `SchoolClassPolicy`.
 */
export type ClassAccess = {
    ulid: string;
    /** Papel «observador»: consulta, não altera dados da turma. */
    observer: boolean;
    /** Turma arquivada: só consulta (sem novas inscrições nem avaliações). */
    archived: boolean;
    canUpdate: boolean;
    canManageRoster: boolean;
    canAssess: boolean;
    canWriteRecords: boolean;
    canRestore: boolean;
    /** Só existe quando a turma tem uma substituição em vigor. */
    substitution?: ClassSubstitutionNotice;
    /**
     * Só para o titular, depois de uma substituição temporária terminar (E15-5): o que foi
     * feito na sua ausência, numa linha que se pode dispensar.
     */
    returnNotice?: ClassReturnNotice;
};

/**
 * A linha «Durante a substituição de … a …» da faixa da turma (E15-5). `dismiss_key` identifica
 * a pessoa e a substituição: dispensada, não volta a aparecer nesse dispositivo.
 */
export type ClassReturnNotice = {
    substitution: string;
    /** Sem nome quando a conta de quem substituiu já foi encerrada. */
    name: string | null;
    from: string;
    to: string;
    lessons: number;
    href: string;
    dismiss_key: string;
};

/**
 * As substituições em vigor numa turma, como quem a leciona as vê: os professores da turma com
 * o papel por palavras, e a situação da própria pessoa quando é ela a substituta ou está em
 * passagem de testemunho. Só apresentação: o acesso é o da ligação à turma.
 */
export type ClassSubstitutionNotice = {
    mine: {
        kind: 'temporary' | 'handover';
        /** Sem nome quando o titular já não é identificável, ou quando a turma não tem titular. */
        titular: string | null;
        expected_end_on: string | null;
        ends_on: string | null;
    } | null;
    team: { name: string | null; role: string; self: boolean }[];
};

/** «Níveis em que leciono»: preferência pessoal, só de interface. */
export type TeachingLevels = 'school' | 'higher' | 'both';

/** Partilhado SÓ com a disponibilização do superior ligada; sem ela, a chave não existe. */
export type SharedTeachingLevels = {
    preference: TeachingLevels | null;
    /** O alternador «Escola | Ensino Superior» (quem leciona nos dois, com acesso). */
    switcher?: boolean;
    /** Pode ativar o superior e leciona lá: o cartão do Painel. */
    activationAvailable?: boolean;
};

/** Só para contas que se ativaram sozinhas na fase experimental do superior. */
export type SharedHigherExperiment = {
    syntheticDataOnly: boolean;
    /** `dd/mm/aaaa`, só quando o fim está próximo. */
    endsOn: string | null;
    /** O período terminou: a área está só para consulta. */
    ended: boolean;
    /** `dd/mm/aaaa`, o último dia do período de conclusão em curso. */
    concludingUntil?: string | null;
    /** `dd/mm/aaaa`, com o fim próximo: até quando ainda se poderá concluir. */
    conclusionEndsOn?: string | null;
    /** `dd/mm/aaaa`, só com dados reais e sem o fim próximo. */
    experimentalUntil: string | null;
    /** Falta aceitar a versão em vigor das condições: não se pode alterar. */
    conditionsPending: boolean;
    /** A conta está autorizada para dados reais, mas falta a autenticação em dois passos. */
    twoFactorRequired: boolean;
};
