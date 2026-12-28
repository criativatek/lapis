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
    /** Cada funcionalidade pedagógica que o site nomeia, por si. */
    aiStrategies: boolean;
    aiReports: boolean;
    /** Aviso de indisponibilidade ou, com a IA ativa, o texto da fase experimental. */
    aiNotice: string;
};

/** A que funcionalidade de IA um texto se refere; sem indicação, às duas. */
export type AiFeature = 'strategies' | 'reports';

/** Junta a indisponibilidade ao que se diz sobre IA, só pelo que está mesmo desligado. */
export function aiLabel(
    label: string,
    offer: Offer,
    feature?: AiFeature,
): string {
    const on = {
        strategies: offer.aiStrategies,
        reports: offer.aiReports,
    };

    if (feature ? on[feature] : on.strategies && on.reports) {
        return label;
    }

    return !feature && (on.strategies || on.reports)
        ? `${label} (em parte temporariamente indisponível)`
        : `${label} (temporariamente indisponível)`;
}
