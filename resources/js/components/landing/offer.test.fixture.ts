import type { Offer } from './offer';

/** A oferta como o servidor a envia, para os testes dos componentes. */
export function testOffer(open = true, aiAvailable = false): Offer {
    return {
        regularPrice: '49,90 €',
        regularMonthly: 'equivalente a menos de 4,20 €/mês',
        founder: {
            open,
            price: '29,90 €',
            monthly: 'equivalente a menos de 2,50 €/mês',
            seats: 250,
            deadline: '31 de março de 2027',
            renewalDiscountPercent: 20,
            renewalPrice: '39,92 €',
        },
        aiAvailable,
        aiStrategies: aiAvailable,
        aiReports: aiAvailable,
        aiNotice: aiAvailable
            ? 'Fase experimental da IA.'
            : 'As funcionalidades de IA estão temporariamente indisponíveis.',
    };
}
