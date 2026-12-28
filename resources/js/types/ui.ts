export type Appearance = 'light' | 'dark' | 'system';
export type ResolvedAppearance = 'light' | 'dark';

export type AppVariant = 'header' | 'sidebar';

export type FlashToast = {
    type: 'success' | 'info' | 'warning' | 'error';
    message: string;
    /** Uma saída para o passo seguinte: um botão no próprio aviso, que abre `href`. */
    action?: FlashToastAction;
    /** Um segundo botão, mais discreto (por exemplo «Consultar» ao lado de «Desfazer»). */
    secondaryAction?: FlashToastAction;
    /** O aviso fica até o professor o fechar. */
    persistent?: boolean;
};

export type FlashToastAction = {
    label: string;
    href: string;
    /** Abre noutro separador, para a página atual (e o que está por guardar) ficar como está. */
    newTab?: boolean;
    /** Por omissão uma visita (GET). «Desfazer» é um POST com os dados do que se desfaz. */
    method?: 'get' | 'post';
    data?: Record<string, unknown>;
};
