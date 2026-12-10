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
    | 'mark_completed';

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
    created_on: string;
    external: boolean;
    awaiting_me: boolean;
};

export type RequestEvent = {
    ulid: string;
    type: string;
    label: string;
    actor: string;
    occurred_at: string;
    note: string | null;
    to_status_label: string | null;
};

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
    created_at: string;
    is_requester: boolean;
    measure: { label: string | null } | null;
    completed_with: string | null;
    events: RequestEvent[];
    actions: RequestAction[];
    completion_accompaniments: { ulid: string; label: string }[];
    blocked_reason: string | null;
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

/** O texto de cada gesto e se pede (ou exige) uma nota. */
export const ACTIONS: Record<RequestAction, { label: string; note: 'required' | 'optional' | 'none'; noteLabel: string; tone: 'primary' | 'outline' | 'danger' }> = {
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
};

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
