/**
 * A oferta comercial tal como o servidor a decidiu
 * (`App\Support\Commercial\CommercialOffer::publicPayload`). A interface mostra-a;
 * nenhum componente escreve um preço, um prazo ou o número de lugares.
 */
export type Offer = {
    regularPrice: string;
    regularMonthly: string;
    founder: {
        /** Lugares E prazo. Fechada, a condição deixa de ser oferecida. */
        open: boolean;
        price: string;
        monthly: string;
        seats: number;
        deadline: string;
        renewalDiscountPercent: number;
        renewalPrice: string;
    };
    aiAvailable: boolean;
    /** Aviso de indisponibilidade ou, com a IA ativa, o texto da fase experimental. */
    aiNotice: string;
};

/** Junta «(temporariamente indisponível)» ao que se vende sobre IA enquanto ela estiver suspensa. */
export function aiLabel(label: string, offer: Offer): string {
    return offer.aiAvailable
        ? label
        : `${label} (temporariamente indisponível)`;
}
