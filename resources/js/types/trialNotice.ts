/**
 * O aviso de fim do período experimental Pro, como o servidor o envia
 * (`App\Support\Trial\TrialNotices::payload`). Os textos vêm prontos do
 * servidor — os mesmos dos emails —, e a página só os desenha.
 */
export type TrialNoticeStage =
    'seven_days' | 'three_days' | 'one_day' | 'ended';

export type TrialNoticeAction = {
    label: string;
    href?: string;
    /** «Continuar no Base»: dispensa o aviso, não navega. */
    dismiss?: boolean;
    primary: boolean;
    id: string;
};

export type TrialNotice = {
    stage: TrialNoticeStage;
    title: string;
    paragraphs: string[];
    /** A linha curta da faixa do topo. */
    strip: string;
    /** A versão compacta do cartão no telemóvel (a linha e a frase dos registos). */
    compact?: string;
    /** DD/MM/AAAA, no fuso da organização. */
    endsAt: string;
    daysLeft: number;
    /** Dispensado no Painel nesta etapa: some do Painel e da faixa, fica no Plano. */
    dismissed: boolean;
    /** Dispensado (na faixa ou no Painel): a faixa do topo não aparece. */
    stripDismissed: boolean;
    /** Um pedido de adesão já em validação: sem botões de adesão. */
    pending: { message: string; label: string; href: string } | null;
    /** A condição Membro Fundador (enquanto disponível) ou a oferta regular. */
    offer: { kind: 'founder' | 'regular'; title: string; text: string } | null;
    actions: TrialNoticeAction[];
    dismissUrl: string;
};
