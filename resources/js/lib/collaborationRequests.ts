/**
 * Pedidos de colaboração (E14): os tipos que o servidor envia e as poucas funções de que
 * as páginas precisam. Quem lê o quê e quem pode fazer o quê decide-o o servidor
 * (CollaborationRequestAccess): a interface só mostra as ações que recebe em `actions`.
 */

export type RequestPhase = 'request' | 'commitment' | 'completed' | 'closed';

export type RequestAction =
    | 'accept'
    | 'unavailable'
    | 'propose_alternative'
    | 'answer'
    | 'complete'
    | 'accept_alternative'
    | 'withdraw'
    | 'follow_up'
    | 'mark_sent'
    | 'mark_answered'
    | 'mark_completed'
    | 'cancel_commitment'
    | 'change_due'
    | 'change_moment'
    /** Só nos pedidos diretos entre contas pessoais: quem pede altera a identificação mínima do aluno. */
    | 'change_student';

/**
 * O prazo como pendência DERIVADA (calculada no servidor com o dia da organização, só em
 * pedidos que ainda não fecharam): ultrapassado, hoje, ou nos próximos 7 dias. Não há
 * lembretes: é só uma etiqueta.
 */
export type RequestDeadline = { state: 'overdue' | 'today' | 'soon'; days: number; label: string };

export type RequestRow = {
    ulid: string;
    href: string;
    kind_label: string;
    status: string;
    status_label: string;
    phase: RequestPhase;
    student: string;
    context_label: string;
    counterpart: string;
    due_on: string | null;
    deadline?: RequestDeadline | null;
    created_on: string;
    external: boolean;
    awaiting_me: boolean;
    /** Quem lê já indicou indisponibilidade neste pedido (a uma responsabilidade): não espera por ele. */
    declined_by_me?: boolean;
    /** Um pedido direto entre contas pessoais (o envelope fora das organizações). */
    direct?: boolean;
};

export type RequestEvent = {
    ulid: string;
    type: string;
    label: string;
    actor: string;
    occurred_at: string;
    note: string | null;
    to_status_label: string | null;
    /** Frase fixa do servidor: num pedido a uma responsabilidade, pôr-se de fora não o fecha. */
    detail?: string | null;
};

/**
 * O momento do pedido (E14-3): o dia e, se indicado, as horas. Lido pelas duas partes.
 */
export type RequestMoment = { on: string; starts_at: string | null; ends_at: string | null; label: string };

/**
 * O aviso de horário (E14-3): SÓ para quem recebe, do SEU horário. Nunca chega a quem pede.
 * `hours`: o momento tem horas (senão, o dia inteiro).
 */
export type RequestScheduleNotice = { hours: boolean; items: { kind: 'lesson' | 'activity'; label: string; starts_at: string; ends_at: string }[] };

export type RequestDetail = {
    ulid: string;
    kind: string;
    kind_label: string;
    status: string;
    status_label: string;
    phase: RequestPhase;
    external: boolean;
    student: { identification: string; href: string | null };
    context_label: string;
    requester: string;
    recipient_label: string;
    assignee: string | null;
    purpose: string | null;
    observations: string | null;
    strategies_tried: string | null;
    due_on: string | null;
    deadline?: RequestDeadline | null;
    /** O dia da organização: o mínimo de um prazo novo. */
    today?: string;
    created_at: string;
    is_requester: boolean;
    measure: { label: string | null } | null;
    /** O elemento de avaliação de onde o pedido partiu: só para quem pede; a ligação só enquanto o puder abrir. */
    instrument?: { label: string; href: string | null } | null;
    completed_with: string | null;
    moment?: RequestMoment | null;
    schedule_notice?: RequestScheduleNotice | null;
    /** A data em que a intervenção ocorreu (E14-5), lida pelas duas partes. */
    completed_on?: string | null;
    /** Concretizado numa sessão de apoio: `label` só para quem a registou; quem pede lê só que existe. */
    completed_session?: { label: string | null } | null;
    /** As sessões de apoio do próprio que concluir pode referir (só a quem acompanha hoje o aluno). */
    completion_sessions?: { ulid: string; label: string; occurs_on: string }[];
    events: RequestEvent[];
    actions: RequestAction[];
    completion_accompaniments: { ulid: string; label: string }[];
    blocked_reason: string | null;
    /** Um pedido direto entre contas pessoais: o aluno é só a identificação mínima escrita por quem pede (ou nenhuma). */
    direct?: boolean;
    /** Onde se enviam os gestos (por omissão, os pedidos internos). */
    endpoint?: string;
    /** Para onde volta «Voltar» (por omissão, a lista). */
    back_href?: string;
    /** A identificação do aluno tal como está (para a alterar); nula sem aluno associado. */
    student_label?: string | null;
    /** A relação de colaboração terminou (ou uma das contas foi encerrada): o pedido fica como história. */
    relationship_ended?: boolean;
    /**
     * De onde partiu um pedido direto (0.260.0, a ligação local): SÓ para quem o fez, na organização
     * onde o ligou. Quem recebe nunca o recebe.
     */
    origin?: DirectRequestOrigin | null;
};

export type DirectRequestOrigin = {
    student: string;
    measure: string | null;
    instrument: { label: string; href: string | null } | null;
};

/**
 * Um pedido direto a um colega, visto do contexto de onde partiu (0.260.0): a ficha e a
 * «Evolução do aluno», a medida. Só o tipo, o estado, a fase, o colega e a ligação.
 */
export type LinkedDirectRequest = {
    /** Nos pedidos de uma medida (0.262.0): o aluno do pedido — uma medida de grupo tem vários. */
    student?: string;
    href: string;
    kind_label: string;
    status_label: string;
    phase: RequestPhase;
    counterpart: string;
};

/**
 * As quatro coisas que a orientação aprovada manda não confundir (product-direction 1.3):
 * a notificação (só uma contagem, na navegação), o pedido pendente, o compromisso assumido
 * e a intervenção concretizada. «Encerrado» é o que acabou sem seguimento.
 */
export const PHASES: Record<RequestPhase, { label: string; tone: string }> = {
    request: { label: 'Pedido pendente', tone: 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100' },
    commitment: { label: 'Compromisso assumido', tone: 'border-blue-300 bg-blue-50 text-blue-900 dark:border-blue-800 dark:bg-blue-950 dark:text-blue-100' },
    completed: { label: 'Intervenção concretizada', tone: 'border-emerald-300 bg-emerald-50 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-100' },
    closed: { label: 'Encerrado', tone: 'border-border bg-muted text-muted-foreground' },
};

export const DEADLINE_TONES: Record<RequestDeadline['state'], string> = {
    overdue: 'border-red-300 bg-red-50 text-red-900 dark:border-red-800 dark:bg-red-950 dark:text-red-100',
    today: 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100',
    soon: 'border-border bg-muted text-foreground',
};

/**
 * O texto de cada gesto e se pede (ou exige) uma nota. `date` é o gesto de alterar o prazo:
 * pede uma data (vazia para o retirar) e nenhum texto.
 */
export const ACTIONS: Record<RequestAction, { label: string; note: 'required' | 'optional' | 'none' | 'date' | 'moment' | 'student'; noteLabel: string; tone: 'primary' | 'outline' | 'danger' }> = {
    accept: { label: 'Aceitar', note: 'optional', noteLabel: 'Nota (opcional): o que se compromete a fazer, quando', tone: 'primary' },
    unavailable: { label: 'Indicar indisponibilidade', note: 'required', noteLabel: 'Motivo', tone: 'outline' },
    propose_alternative: { label: 'Propor alternativa', note: 'required', noteLabel: 'A alternativa que propõe', tone: 'outline' },
    answer: { label: 'Registar resposta', note: 'required', noteLabel: 'Resposta', tone: 'primary' },
    complete: { label: 'Concluir', note: 'optional', noteLabel: 'Nota (opcional): o que foi feito', tone: 'primary' },
    accept_alternative: { label: 'Aceitar a alternativa', note: 'optional', noteLabel: 'Nota (opcional)', tone: 'primary' },
    withdraw: { label: 'Retirar o pedido', note: 'optional', noteLabel: 'Motivo (opcional)', tone: 'danger' },
    follow_up: { label: 'Nota de seguimento', note: 'required', noteLabel: 'Nota de seguimento', tone: 'outline' },
    mark_sent: { label: 'Marcar como enviado', note: 'optional', noteLabel: 'Nota (opcional): como e quando enviou', tone: 'primary' },
    mark_answered: { label: 'Registar a resposta recebida', note: 'optional', noteLabel: 'Resposta recebida (opcional)', tone: 'primary' },
    mark_completed: { label: 'Marcar como concluído', note: 'optional', noteLabel: 'Nota (opcional)', tone: 'outline' },
    cancel_commitment: { label: 'Cancelar o compromisso', note: 'required', noteLabel: 'Motivo (quem pediu vai lê-lo)', tone: 'danger' },
    change_due: { label: 'Alterar o prazo', note: 'date', noteLabel: 'Novo prazo (deixe vazio para retirar o prazo)', tone: 'outline' },
    change_moment: { label: 'Alterar o momento', note: 'moment', noteLabel: 'Momento (deixe o dia vazio para o retirar)', tone: 'outline' },
    change_student: { label: 'Alterar a identificação do aluno', note: 'student', noteLabel: 'Identificação do aluno (deixe vazio para a retirar)', tone: 'outline' },
};

/**
 * A frase do aviso de horário (E14-3), para quem recebe: o que tem no SEU horário no momento
 * do pedido. É só um aviso — nunca impede responder.
 */
export function scheduleNoticeText(notice: RequestScheduleNotice): string {
    if (notice.items.length === 0) {
        return notice.hours ? 'Não tem aulas nem outras atividades no seu horário a essa hora.' : 'Não tem aulas nem outras atividades no seu horário nesse dia.';
    }

    const parts = notice.items.map((item) => `${item.label} (${item.starts_at}–${item.ends_at})`).join('; ');

    return `${notice.hours ? 'A essa hora tem' : 'Nesse dia tem'}: ${parts}.`;
}

/** O momento como as duas partes o leem: «20/10/2026, 10:00–10:50», ou só o dia; nulo sem dia. */
export function momentSentence(on: string, startsAt: string, endsAt: string): string | null {
    if (on === '') {
        return null;
    }

    return startsAt !== '' && endsAt !== '' ? `${shortDate(on)}, ${startsAt}–${endsAt}` : shortDate(on);
}

export function shortDate(value: string): string {
    const [year, month, day] = value.slice(0, 10).split('-');

    return `${day}/${month}/${year}`;
}

export function dateTime(value: string): string {
    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return date.toLocaleString('pt-PT', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

/**
 * O TEXTO PREPARADO de um pedido externo (conta pessoal), para copiar ou imprimir e enviar
 * por fora. Determinístico, sem IA: só o que quem pede escreveu, pela ordem do formulário.
 * A aplicação não envia nada.
 */
export function composeRequestText(request: Pick<RequestDetail, 'kind_label' | 'recipient_label' | 'student' | 'context_label' | 'purpose' | 'observations' | 'strategies_tried' | 'due_on'>): string {
    const lines: string[] = [];

    lines.push(`Pedido de colaboração — ${request.kind_label}`);
    lines.push(`Para: ${request.recipient_label}`);
    lines.push(`Aluno: ${request.student.identification}`);
    lines.push(`Contexto: ${request.context_label}`);

    if (request.due_on) {
        lines.push(`Prazo pretendido: ${shortDate(request.due_on)}`);
    }

    lines.push('');
    lines.push('Finalidade');
    lines.push((request.purpose ?? '').trim());

    if (request.observations && request.observations.trim() !== '') {
        lines.push('');
        lines.push('Observações relevantes');
        lines.push(request.observations.trim());
    }

    if (request.strategies_tried && request.strategies_tried.trim() !== '') {
        lines.push('');
        lines.push('Estratégias já tentadas');
        lines.push(request.strategies_tried.trim());
    }

    return lines.join('\n');
}

/** Um tipo de pedido que o servidor oferece (0.303.0): a nota explicativa só existe nas categorias atuais. */
export type KindOption = { value: string; label: string; note?: string | null };

/** A designação do tipo escolhido; em «Outros», com a especificação («Outros — …»). */
export function kindDisplayLabel(kinds: KindOption[], kind: string, other: string): string {
    const label = kinds.find((option) => option.value === kind)?.label;

    if (label === undefined) {
        return '—';
    }

    const specification = other.trim();

    return kind === 'other' && specification !== '' ? `${label} — ${specification}` : label;
}
