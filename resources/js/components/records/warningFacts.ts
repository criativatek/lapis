/**
 * «Advertência (G2) associada aos factos» — o JSON de
 * `GET /records/{record}/advertencia/factos` (EvidenceController::warningFacts)
 * e os caminhos de associar e retirar.
 */
export type WarningFact = {
    ulid: string;
    kind: string;
    kind_label: string;
    detail_label: string | null;
    occurred_at: string;
    /** Já associado a ESTA advertência. */
    linked: boolean;
    /** Associado a outra advertência: cada facto motiva no máximo uma. */
    linked_elsewhere: boolean;
    /** Sempre falso: nada vem marcado. */
    preselected: boolean;
};

export type WarningFactsResponse = {
    warning: { ulid: string; occurred_at: string };
    facts: WarningFact[];
};

export function warningFactsUrl(warningUlid: string): string {
    return `/records/${encodeURIComponent(warningUlid)}/advertencia/factos`;
}

export function warningFactUrl(warningUlid: string, factUlid: string): string {
    return `${warningFactsUrl(warningUlid)}/${encodeURIComponent(factUlid)}`;
}
