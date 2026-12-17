/**
 * Os pesos com que a «Global ponderada» de um elemento de avaliação foi calculada, lidos dos dados
 * (os pesos do perfil da turma para os domínios que o elemento toca) — nunca valores escritos aqui.
 *
 * O motor aplica os pesos proporcionalmente: o peso efetivo de um domínio é o seu peso a dividir pela
 * soma dos pesos dos domínios que têm resultado (um domínio sem resultado fica de fora e os restantes
 * reajustam-se). Aqui mostra-se o caso em que todos os domínios do elemento têm resultado.
 */
export type WeightedDomain = { name: string; weight_percent?: string | null };

export type GlobalWeight = { name: string; weight: number; effective: number };

export function globalWeights(domains: WeightedDomain[]): GlobalWeight[] {
    const weighted = domains.flatMap((domain) =>
        domain.weight_percent != null && Number.isFinite(Number(domain.weight_percent))
            ? [{ name: domain.name, weight: Number(domain.weight_percent) }]
            : [],
    );
    const total = weighted.reduce((sum, domain) => sum + domain.weight, 0);

    if (weighted.length === 0 || total <= 0) {
        return [];
    }

    return weighted.map((domain) => ({ ...domain, effective: (domain.weight / total) * 100 }));
}

export function formatPercentPt(value: number): string {
    return `${(Math.round(value * 10) / 10).toString().replace('.', ',')} %`;
}

/** «Leitura 40 % · Educação Literária 60 %», com o peso efetivo entre parênteses quando difere do peso. */
export function describeGlobalWeights(weights: GlobalWeight[]): string {
    return weights
        .map((entry) => {
            const base = `${entry.name} ${formatPercentPt(entry.weight)}`;

            return Math.abs(entry.effective - entry.weight) < 0.05 ? base : `${base} (efetivo ${formatPercentPt(entry.effective)})`;
        })
        .join(' · ');
}
