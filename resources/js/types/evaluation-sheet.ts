import type { FullAbsenceState } from '@/lib/participation';
import type { SelfAssessmentReading } from '@/lib/selfAssessmentReading';
import type { Coverage } from './assessment';

/**
 * The Pauta de Avaliação read model — mirrors `BuildEvaluationSheet::for()`
 * on the server exactly, plus the presentation-only `color` the controller
 * injects per domain (never sent by the calculation engine itself).
 *
 * ONE SHAPE, NOT THREE VARIANTS. The page never asks the server for a
 * "quantitative view" or a "qualitative view" — every group of information
 * is always in this payload, and a toggle on the page only hides a group
 * visually. Nothing here is recomputed or reshaped client-side.
 */

export type EvaluationSheetDomain = {
    domain_id: number;
    name: string;
    sequence: number;
    weight_percent: string;
    /** Hex string. Identity only — never a "bom/mau" signal (§ briefing). */
    color: string;
    /**
     * Onde a apreciação deste domínio é escrita. SÓ NA PAUTA VIVA — uma
     * fotografia não é sítio para onde continuar a escrever (ver
     * `SheetAddressing` no servidor).
     */
    domain_ulid?: string | null;
};

export type EvaluationSheetOverall = {
    normalized_value: string | null;
    /** Só quando faltou a tudo neste âmbito (B2). */
    full_absence?: FullAbsenceState;
    scale_value: string | null;
    scale_level_id: number | null;
    /** Ausente nos snapshots guardados antes da 0.130.1 — o leitor recorre ao rótulo. */
    scale_level_code?: string | null;
    scale_level_label: string | null;
    result_state: string;
    has_coverage_warning: boolean;
};

/**
 * O que o aluno disse de si próprio — sobre um domínio ou sobre o período.
 *
 * O NÚMERO É O JUÍZO: `code` é o que se mostra, `label` é a menção que o
 * acompanha. `sequence`/`is_negative` existem para dar cor sem ler o rótulo.
 *
 * Nunca entra no cálculo: é informação comparada com a nota, jamais somada a
 * ela (§15).
 *
 * Lida SEMPRE por `@/lib/selfAssessmentReading`: pode ter sido respondida com
 * critérios anteriores (`previous_criteria`) ou ser a proposta anterior quando a
 * nova autoavaliação não tem proposta global (`earlier`), e uma pauta guardada
 * antes disto pode não ter `display` — aí vale o `code`.
 */
export type EvaluationSheetSelfAssessment = NonNullable<SelfAssessmentReading>;

export type EvaluationSheetStudentDomain = {
    domain_id: number;
    name: string;
    sequence: number;
    normalized_value: string | null;
    /** Só quando faltou a tudo neste âmbito (B2). */
    full_absence?: FullAbsenceState;
    weight_percent_applied: string;
    /**
     * A PROPOSTA DO LAPISPRO — a banda em que o quantitativo calculado cai.
     * Continua a significar o que sempre significou, e é por isso que cada
     * fotografia guardada até aqui se lê exatamente como no dia em que foi
     * tirada.
     */
    scale_level_id: number | null;
    /** Ausente nos snapshots guardados antes da 0.130.1 — o leitor recorre ao rótulo. */
    scale_level_code?: string | null;
    scale_level_label: string | null;
    /**
     * A DECISÃO DO PROFESSOR sobre este domínio, quando existe. Null enquanto
     * ninguém se pronunciar — e ausente nas pautas guardadas antes de esta
     * decisão existir, que é a mesma coisa dita de outra maneira.
     */
    decided_scale_level_id?: number | null;
    decided_scale_level_code?: string | null;
    decided_scale_level_label?: string | null;
    has_coverage_warning: boolean;
    coverage: Coverage;
    /** Ausente nos snapshots guardados antes desta funcionalidade — ausência, nunca zero. */
    self_assessment?: EvaluationSheetSelfAssessment | null;
    /**
     * Os instrumentos que entraram no cálculo deste domínio. Ausente nos
     * snapshots guardados e em payloads antigos; presente (eventualmente
     * vazio) na pauta viva — ausência não é «sem elementos».
     */
    elements?: EvaluationSheetDomainElement[];
};

/** Um motivo cru pelo qual itens de um instrumento ficaram fora do cálculo do domínio. */
export type EvaluationSheetDomainElementReason = {
    reason: string;
    item_count: number;
    /** Com `not_applicable_to_enrollment`: porque não se aplicava (NotApplicableReason). Pautas guardadas antes não o têm. */
    not_applicable_reason?: string;
};

/**
 * Um instrumento considerado no cálculo de um domínio, com a sua classificação.
 * Todos os valores vêm do servidor; o ecrã só os formata.
 */
export type EvaluationSheetDomainElement = {
    instrument_id: number;
    title: string;
    /** 'YYYY-MM-DD' */
    applied_on: string;
    /** 'dd/mm/yyyy' */
    applied_on_label: string;
    /** Pelo menos um item deste instrumento entrou na fração do domínio. */
    counted: boolean;
    /** A % do instrumento neste domínio; null se nada contou. */
    normalized_value: string | null;
    /** Só quando faltou a tudo neste âmbito (B2). */
    full_absence?: FullAbsenceState;
    /** Já ponderados pela alocação ao domínio. */
    points_earned: string | null;
    points_possible: string | null;
    /** A fatia EFETIVA do denominador do domínio que este instrumento ocupa. */
    weight_percent: string | null;
    /** Itens contados. */
    item_count: number;
    excluded_item_count: number;
    /** Motivos crus: 'absent', 'absent_justified', 'pending', 'exempt', 'not_applicable', 'annulled', 'under_review', 'not_applicable_to_enrollment'. */
    reasons: EvaluationSheetDomainElementReason[];
};

/**
 * `null` when the class has no classification row yet for this student and
 * period — the Pauta shows "—", never a proposal read as if it were one.
 */
export type EvaluationSheetClassification = {
    status: string;
    proposed_value: string | null;
    proposed_scale_level_id: number | null;
    /** Ausente nos snapshots guardados antes da 0.130.1. */
    proposed_scale_level_code?: string | null;
    proposed_scale_level_label: string | null;
    /**
     * A PROPOSTA QUE OS DADOS DE HOJE PRODUZEM — ao lado da que ficou guardada
     * quando alguém correu «propor».
     *
     * As duas coincidem quase sempre e divergem quando algo mudou pelo meio: uma
     * cotação corrigida, um elemento excluído, um teste lançado. Enquanto só a
     * guardada viajava, o ecrã mostrava uma percentagem de hoje ao lado de uma
     * recomendação de antes sem nada que os distinguisse.
     *
     * Ausentes nas fotografias guardadas antes disto existir — e num snapshot
     * não faziam sentido nenhum, porque uma fotografia não tem «hoje».
     */
    current_normalized_value?: string | null;
    current_value?: string | null;
    current_scale_level_id?: number | null;
    current_scale_level_code?: string | null;
    current_scale_level_label?: string | null;
    /**
     * A guardada já não corresponde aos dados. `ConfirmClassification` recusa
     * qualquer decisão neste estado — o professor tem de gerar a proposta outra
     * vez —, e por isso o ecrã tem de o dizer antes de ele tentar.
     */
    proposal_is_stale?: boolean;
    final_value: string | null;
    /**
     * `final_value` é uma percentagem — a escala em que a decisão foi TOMADA é
     * de percentagem. Ausente nas fotografias guardadas antes disto existir:
     * lê-se como «não».
     */
    final_value_is_percentage?: boolean;
    /**
     * O nome da escala em que um valor foi decidido, quando não é a da turma
     * hoje (a turma foi migrada entre versões do perfil). Null/ausente quando é
     * a mesma.
     */
    final_value_scale?: string | null;
    final_scale_level_id: number | null;
    /** Ausente nos snapshots guardados antes da 0.130.1. */
    final_scale_level_code?: string | null;
    final_scale_level_label: string | null;
    override_reason: string | null;
} | null;

export type EvaluationSheetStudent = {
    enrollment_id: number;
    class_number: number | null;
    name: string;
    overall: EvaluationSheetOverall;
    domains: EvaluationSheetStudentDomain[];
    classification: EvaluationSheetClassification;
    /** M1: não há com que propor (nem média, nem avaliação contínua). Só quando é verdade; ausente nas pautas guardadas. */
    no_proposal_basis?: true;
    coverage: Coverage;
    /**
     * O juízo GLOBAL do aluno sobre si próprio — a resposta à pergunta global e
     * nunca a média do que disse por domínio. Ausente nos snapshots guardados
     * antes desta funcionalidade.
     */
    self_assessment?: EvaluationSheetSelfAssessment | null;
    /**
     * Where this student's decision is written to, and whether it may still be
     * written. LIVE SHEET ONLY — a snapshot carries neither, because neither is
     * a statement about the past (see `SheetAddressing` on the server).
     */
    enrollment_ulid?: string | null;
    can_decide?: boolean;
    can_use_proposal?: boolean;
};

/**
 * What the teacher is being ASKED FOR on this class's scale — mirrors
 * `DecisionScale::toPayload()`. The same payload Resultados and Classificações
 * receive, so the three screens cannot offer three different decisions.
 *
 * `levels` is the closed list on a scale made of bands, and empty on an
 * interval scale, where `min_value`/`max_value` are the definition instead.
 */
export type EvaluationSheetDecisionScale = {
    /** «Nível atribuído» on a scale of bands, «Classificação atribuída» on an interval. */
    label: string;
    classifies_by_level: boolean;
    levels: { id: number; code: string; label: string }[];
    min_value: string | null;
    max_value: string | null;
};

export type EvaluationSheet = {
    class_id: number;
    academic_period_id: number;
    scope: string;
    domains: EvaluationSheetDomain[];
    students: EvaluationSheetStudent[];
};

/**
 * «Preparar fecho» — the readiness reading over the sheet, mirroring
 * `EvaluationSheetReadiness::for()` exactly. THREE STATES AND NEVER MORE:
 * `ok`, `attention`, `neutral` («não aplicável»/informativo). There is no
 * "error" on purpose — a pending decision is the teacher's to make, not a
 * fault to fix, and nothing in this payload blocks anything (§3.3).
 */
export type EvaluationSheetReadinessState = 'ok' | 'attention' | 'neutral';

/** Where a line's «Ver» goes. The server names the destination, never the URL. */
export type EvaluationSheetReadinessAction =
    | 'classifications'
    | 'results'
    | 'self-assessments'
    | 'self-assessment'
    | 'inovar'
    | null;

export type EvaluationSheetReadinessItem = {
    key: string;
    state: EvaluationSheetReadinessState;
    label: string;
    detail: string | null;
    action: EvaluationSheetReadinessAction;
};

export type EvaluationSheetReadinessPending = {
    state: EvaluationSheetReadinessState;
    label: string;
    action: EvaluationSheetReadinessAction;
    /** «view»: a ligação diz «Ver» (não há nada a resolver: faltou, ou não se aplica); por omissão, «Resolver». */
    verb?: 'view';
};

export type EvaluationSheetReadinessStudent = {
    enrollment_ulid: string | null;
    class_number: number | null;
    name: string;
    pending: EvaluationSheetReadinessPending[];
};

export type EvaluationSheetReadiness = {
    /** The moment named by its OWN configuration — never a hardcoded word. */
    moment: {
        period_label: string;
        kind_label: string;
        is_closing: boolean;
        kind?: SheetMomentKind;
        label?: string;
    };
    summary: {
        students_total: number;
        students_with_notes: number;
        students_ready: number;
        /** PENDÊNCIAS REAIS — trabalho por fazer. É este que o badge conta (§31). */
        attention_count: number;
        /**
         * Avisos informativos — cobertura parcial e afins. Não há neles nada
         * que o professor possa resolver, e por isso ficam fora do badge.
         * Opcional para uma leitura produzida antes de a distinção existir.
         */
        notice_count?: number;
    };
    items: EvaluationSheetReadinessItem[];
    students: EvaluationSheetReadinessStudent[];
};

/**
 * Um dos DOIS MOMENTOS ESTRUTURAIS de uma unidade temporal: o intercalar, a
 * meio, e o final, que a fecha. Não é uma segunda noção de «avaliação
 * intercalar» — é qual dos dois momentos a pauta está a preparar.
 */
export type SheetMomentKind = 'interim' | 'final';

/**
 * Um momento no topo da pauta. UM POR (unidade temporal × momento) — e apenas
 * os estruturais: uma fotografia guardada não é um separador, vive no
 * Histórico (§20).
 *
 * `ulid` é o do PERÍODO; o par (`ulid`, `moment`) é que identifica o separador.
 * Os rótulos derivam sempre da configuração real do ano letivo.
 */
export type EvaluationSheetPeriod = {
    ulid: string;
    moment: SheetMomentKind;
    label: string;
    kind_label: string;
    /** A frase inteira: «Momento intercalar do 1.º Semestre». */
    moment_label: string;
    selected: boolean;
};

/**
 * What the «Consolidar este momento» (antes «Guardar esta pauta») form opens with. Both fields are editable —
 * the title is only a suggestion built from the period's own configuration,
 * and `starts_on`/`ends_on` are the boundaries the server will enforce anyway,
 * shown so the teacher is not refused after the fact.
 */
export type EvaluationSheetSaveDefaults = {
    period_ulid: string;
    moment_label: string;
    /**
     * Os títulos dos momentos estruturais do ano, por ordem cronológica — para
     * o campo do título ser uma escolha e não uma caixa em branco (§20). O
     * `moment_label` acima é sempre um destes, para a lista abrir no momento em
     * que o professor está (§21).
     */
    moment_titles: string[];
    /** O título estrutural do final do ano letivo; só na última unidade temporal. */
    year_final_title?: string | null;
    /**
     * «Consolidar também»: título estrutural guardado → título do OUTRO final
     * (do ano / da última unidade) que ainda não tem momento válido. Decidido
     * pelo servidor; vazio fora da última unidade.
     */
    companion_titles?: Record<string, string>;
    /** Que consolidação a ligação «Consolidar» pediu; null no uso normal. */
    consolidating?: 'period_final' | 'year_final' | null;
    /** Os títulos de finais estruturais que já têm momento consolidado nativo (retifica-se no histórico). */
    consolidated_titles?: string[];
    /** O título do final desta unidade, e se ela já está na fase final. */
    final_title?: string;
    final_closes?: boolean;
    /** Falso numa unidade que ainda não começou: não há nada para guardar. */
    unit_started?: boolean;
    /** O limite do «Até» de um intervalo próprio: o menor entre hoje e o fim do ano. */
    interval_max_ends_on?: string;
    effective_at: string;
    starts_on: string;
    ends_on: string;
    /** Os limites do intervalo próprio de um momento personalizado: o ano letivo da turma. */
    year_starts_on?: string;
    year_ends_on?: string;
};

/**
 * The frozen document — `CaptureEvaluationSheet`'s payload, read back verbatim.
 *
 * EVERYTHING NEEDED TO REDRAW THE SCREEN IS IN HERE. Nothing on the snapshot
 * page joins anything live: not the class, not the period's current name, not
 * today's domain colours. `period` in particular is the label as it read at the
 * time, and renaming a period afterwards must never rewrite the past.
 */
export type EvaluationSheetSnapshot = {
    version: number;
    scope: string;
    class: { label: string; subject: string; academic_year: string };
    period: { label: string; kind_label: string };
    /**
     * `kind` só existe nas fotografias tiradas depois de os dois momentos
     * estruturais passarem a distinguir-se. Ausente é «não foi registado» —
     * nunca «final»: uma fotografia não ganha, anos depois, uma afirmação que
     * ninguém fez sobre ela.
     */
    moment: { label: string; effective_at: string; kind?: SheetMomentKind };
    author: { name: string };
    domains: EvaluationSheetDomain[];
    students: EvaluationSheetStudent[];
    /** Sentences in pt-PT, never raw payload — read months later by a person. */
    warnings: string[];
};

/**
 * One row of history. There is no persisted "is latest": the list arrives
 * ordered and the first row is the most recent one, marked in the UI only.
 */
export type EvaluationSheetHistoryEntry = {
    ulid: string;
    moment_label: string;
    /** From the SNAPSHOT, never from the period as it is configured today. */
    period_label: string | null;
    period_kind_label: string | null;
    scope: string;
    scope_label: string;
    effective_at: string | null;
    exported_at: string;
    author: string | null;
    /** Qual dos dois momentos estruturais. Null nas guardadas antes disso. */
    moment_kind?: SheetMomentKind | null;
    status_label: string;
    /** What produced the record: 'snapshot' when it was merely kept, 'inovar' when a grid was generated. */
    adapter: string;
    has_file: boolean;
    /** Exportada para o Inovar, mas a folha Excel de então já não existe (não viaja no backup). */
    inovar_file_unavailable?: boolean;
    /** Só na leitura de um intervalo personalizado (E08): as datas e os rótulos vêm escritos pelo servidor. */
    has_custom_interval?: boolean;
    interval_starts_on?: string;
    interval_ends_on?: string;
    /** «3 nov – 12 dez 2026». */
    interval_label?: string;
    /** «Leitura circunscrita ao intervalo» / «Leitura acumulada do ano (até 12 dez 2026)». */
    reading_label?: string;
    warning_count: number;
    warnings: string[];
};

/**
 * A column of the uploaded grid that is NOT a domain — somewhere the level
 * could go.
 *
 * `header` is normally null: neither real INOVAR grid names the column that
 * carries the level, which is exactly why the teacher chooses it rather than
 * the system guessing «the one after the domains». The samples are the first
 * values found on the students' own rows, so the column can be recognised.
 */
export type InovarLevelCandidate = {
    column: string;
    header: string | null;
    samples: string[];
};

/** One mention that will be written into one cell of the grid. */
export type InovarExportCell = {
    column: string;
    domain: string | null;
    band: string | null;
    code: string | null;
    writable: boolean;
    partial: boolean;
    /** Se aquela menção é a decisão do professor sobre o domínio (§31). */
    decided: boolean;
    /** D-6: faltou a tudo neste domínio (só quando é verdade). Não muda o que se escreve. */
    full_absence?: FullAbsenceState;
};

/**
 * QUANTA CERTEZA HÁ de que uma linha da grelha é um aluno desta turma.
 *
 * As duas primeiras escrevem-se; as duas últimas perguntam-se. Ver
 * `App\Domain\Export\InovarMatchConfidence` no servidor, que é quem decide.
 */
export type InovarMatchConfidence = 'strong' | 'probable' | 'ambiguous' | 'none';

/** Um aluno da turma, oferecido como escolha para uma linha por identificar. */
export type InovarMatchCandidate = {
    enrollment_id: number;
    class_number: number | null;
    name: string;
    process_number: string | null;
};

/**
 * One line of the grid, as the FILE sees it: which student it matched, what
 * goes into it, and the level if the teacher includes one.
 *
 * `level` is the teacher's DECISION or null. Never a proposal, never a zero —
 * null leaves the cell exactly as the grid had it.
 */
export type InovarExportRow = {
    row: number;
    process_number: string | null;
    name: string;
    /** Só quando o Lapispro escreve sem perguntar — ver `confidence`. */
    matched: boolean;
    /** Quanta certeza há, e o que dizer sobre ela. */
    confidence: InovarMatchConfidence;
    confidence_label: string;
    /** Se a exportação espera por uma resposta do professor sobre esta linha. */
    needs_teacher: boolean;
    chosen_by_teacher: boolean;
    /** O aluno do Lapispro em jogo, para o professor comparar com a grelha. */
    lapis_name: string | null;
    lapis_process_number: string | null;
    enrollment_id: number | null;
    /** Entre quem esta linha pode ser escolhida. Ids, não pessoas. */
    candidates: number[];
    /** A razão, em palavras curtas — nunca só uma cor (§35). */
    issues: string[];
    domains: InovarExportCell[];
    level: string | null;
};

/**
 * Uma coluna da grelha com nome, e o que o Lapispro fez dela: associou-a a um
 * domínio (sozinho ou por escolha do professor), foi mandada deixar, ou espera.
 */
export type InovarColumnRow = {
    inovar_column: string;
    inovar_header: string;
    lapis_domain: string | null;
    lapis_domain_id?: number | null;
    mapped: boolean;
    /** O professor mandou não preencher esta coluna. */
    ignored?: boolean;
    /** Por associar ou ignorar — bloqueia a exportação. */
    needs_mapping?: boolean;
    mapped_by_teacher?: boolean;
    issues: string[];
};

/** Everything the preparation screen shows, straight from the file on disk. */
export type InovarExportPreparation = {
    students: InovarExportRow[];
    domains: InovarColumnRow[];
    /** Os domínios do perfil da turma, para associar uma coluna por reconhecer. */
    profile_domains: { id: number; name: string }[];
    summary: {
        matched_students: number;
        unmatched_students: number;
        /** Quantas linhas ainda esperam por uma resposta do professor. */
        students_needing_teacher: number;
        mapped_domains: number;
        /** Colunas à espera de o professor as associar ou mandar deixar. */
        unmapped_domains: number;
        ignored_domains?: number;
        ready_cells: number;
        warnings: string[];
        blocking_errors: string[];
    };
    /** Os alunos da turma, para as listas de escolha. */
    candidates: InovarMatchCandidate[];
    source: {
        label: string;
        reference_label: string | null;
        /** A leitura que se escreve: a avaliação contínua até à unidade, dita por palavras. */
        reading?: { kind: string; through_label: string; statement: string };
    };
    level: {
        candidates: InovarLevelCandidate[];
        /** On for a moment that closes the period, off for one taken along the way. */
        default_include: boolean;
        /** Only when the FILE names the column. Null means the teacher chooses. */
        suggested_column: string | null;
        unavailable_reason: string | null;
    };
    /** Qual dos dois momentos estruturais esta grelha vai congelar. */
    moment?: SheetMomentKind;
    moment_label: string;
    effective_at: string;
};

/**
 * O tipo de um momento de consolidação. `year_final` nasce ao guardar a Pauta
 * da última unidade temporal com o título estrutural do final do ano letivo.
 */
export type AssessmentMomentKind = 'interim' | 'period_final' | 'year_final' | 'custom';

/** O estado de um momento formal do ano letivo — derivado, nunca guardado. */
export type FormalMomentState = 'consolidated' | 'to_consolidate' | 'not_yet' | 'not_done';

/**
 * Um momento formal do ano letivo (final de cada unidade, intercalar de cada
 * unidade, final do ano) e o seu estado. A aplicação sugere; nunca consolida
 * sozinha.
 */
export type FormalMoment = {
    key: string;
    type: Exclude<AssessmentMomentKind, 'custom'>;
    type_label: string;
    /** O separador da Pauta onde se consolida. */
    moment: SheetMomentKind;
    period_ulid: string;
    unit_label: string;
    /** O título estrutural com que se consolida. */
    title: string;
    state: FormalMomentState;
    state_label: string;
    /** O momento válido, quando está consolidado. */
    moment_ulid: string | null;
    /** A Pauta certa, no separador certo, com o diálogo «Guardar» aberto; só quando está por consolidar. */
    href: string | null;
    starts_on: string;
    ends_on: string;
};

/**
 * O que qualquer ecrã diz de um momento. Os rótulos temporais vêm do conteúdo
 * congelado, nunca do período como está configurado hoje.
 */
export type AssessmentMomentSummary = {
    ulid: string;
    kind: AssessmentMomentKind;
    /** «Intercalar», «Final — 1.º Semestre», «Personalizado». */
    kind_label: string;
    title: string;
    period_label: string | null;
    reference_date: string;
    interval_starts_on: string;
    interval_ends_on: string;
    /**
     * Um momento personalizado com intervalo próprio. O servidor di-lo — os
     * ecrãs nunca comparam datas — e escreve os rótulos (sempre enviados; opcionais só para
     * os dados de teste anteriores): «3 nov – 12 dez 2026»,
     * «Leitura circunscrita ao intervalo», «Leitura acumulada do ano (até 12 dez 2026)».
     */
    has_custom_interval?: boolean;
    interval_label?: string | null;
    circumscribed_reading_label?: string | null;
    accumulated_reading_label?: string | null;
    confirmed_at: string;
    /** Quem criou ESTA versão: o autor original na versão 1, quem retificou nas seguintes. */
    confirmed_by: string | null;
    origin: string;
    origin_label: string;
    version: number;
    status: 'valid' | 'superseded' | 'annulled';
    status_label: string;
    is_valid: boolean;
    /** Anulado: nada se apagou, mas já não conta como momento consolidado. */
    is_annulled: boolean;
    /** Preservou a avaliação contínua do Quadro Síntese (só o final do ano, quando foi possível). */
    has_synthesis?: boolean;
    superseded_at: string | null;
    /** O motivo com que ESTA versão retificou a anterior. Null na primeira. */
    rectification_reason: string | null;
    /**
     * Quem confirmou a versão 1 da cadeia — nunca muda. Null só num momento restaurado
     * cuja autoria não foi possível associar («Autor original não identificado»).
     */
    original_author: string | null;
    /** Quem retificou (cria) esta versão e quando. Null na versão original. */
    rectified_by: string | null;
    rectified_at: string | null;
    annulled_at: string | null;
    annulled_by: string | null;
    annulment_reason: string | null;
    /**
     * Um registo anterior à consolidação histórica, ao qual só se acrescentou o cabeçalho (uma só
     * leitura, sem os critérios da altura). O servidor só envia as duas chaves nesse caso.
     */
    is_legacy?: boolean;
    /** O que esse registo não tem, dito pelo servidor. Só vem junto com `is_legacy`. */
    legacy_note?: string | null;
    /** O que mudou nos critérios em relação à versão anterior, por código estável. */
    criteria_changes: { code: string; label: string }[];
    /** Null quando não se sabe (versão original, ou retificação anterior ao registo dos critérios). */
    criteria_comparable: boolean | null;
};

/** Uma versão de um momento, no histórico da Pauta. */
export type AssessmentMomentVersion = AssessmentMomentSummary & {
    /** As duas leituras (período e acumulada); null num momento de fotografia intercalar. */
    readings: EvaluationSheetHistoryEntry[] | null;
    interim: { ulid: string; name: string } | null;
};

/** As versões de um momento: a válida primeiro, as substituídas a seguir. */
export type AssessmentMomentChain = {
    key: string;
    versions: AssessmentMomentVersion[];
};

/** Para onde ir a partir de uma versão substituída. */
export type AssessmentMomentValidLink = {
    ulid: string;
    version: number;
    sheet_ulid: string | null;
    interim_ulid: string | null;
};

/** A retificação que substituiu uma versão, com o seu motivo. */
export type AssessmentMomentSupersededBy = {
    version: number;
    reason: string | null;
    confirmed_at: string;
    confirmed_by: string | null;
};

/** A anulação de uma cadeia, vista de uma versão substituída dela. */
export type AssessmentMomentChainAnnulment = {
    version: number;
    reason: string | null;
    annulled_at: string | null;
    annulled_by: string | null;
};

/** A faixa de uma pauta guardada aberta, ou a etiqueta de uma avaliação intercalar. */
export type AssessmentMomentBanner = AssessmentMomentSummary & {
    /** Só nas pautas: qual das duas leituras se está a ver. */
    reading?: string;
    reading_label?: string;
    other_reading?: { ulid: string; scope_label: string; reading_label?: string } | null;
    valid_version: AssessmentMomentValidLink | null;
    superseded_by: AssessmentMomentSupersededBy | null;
    /** Numa versão substituída cuja cadeia acabou anulada. */
    chain_annulment?: AssessmentMomentChainAnnulment | null;
};

/**
 * O documento da avaliação contínua congelada num final do ano
 * (`CaptureYearSynthesis`, versão 1). Cópias literais: nada se lê do Quadro vivo.
 */
export type YearSynthesisLevel = { code: string; label: string };

export type YearSynthesisReading = {
    /** Percentagem normalizada da média contínua; null sem resultados. */
    value: string | null;
    proposal: string | null;
    level: YearSynthesisLevel | null;
    decision: { status: string; level: YearSynthesisLevel | null; value: string | null } | null;
    units: { label: string; weight_percent: string | null; value: string | null; counted: boolean }[];
};

export type YearSynthesisDocument = {
    version: number;
    weights_declared: boolean;
    units: { label: string; weight_percent: string | null }[];
    domains: { name: string }[];
    students: (YearSynthesisReading & {
        enrollment_id: number;
        class_number: number | null;
        name: string;
        domains: (YearSynthesisReading & { name: string })[];
    })[];
};
