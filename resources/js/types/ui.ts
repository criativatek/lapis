export type Appearance = 'light' | 'dark' | 'system';
export type ResolvedAppearance = 'light' | 'dark';

export type AppVariant = 'header' | 'sidebar';

export type FlashToast = {
    type: 'success' | 'info' | 'warning' | 'error';
    message: string;
    /** Uma saída para o passo seguinte: um botão no próprio aviso, que abre `href`. */
    action?: { label: string; href: string };
};
