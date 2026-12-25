/**
 * Como se escreve o bónus do motor v1.2 nas superfícies (grelha, painel do acumulado). Só texto:
 * os números vêm do servidor (App\Services\Assessment\BonusSummary) e nada se recalcula aqui.
 */

/** Até duas casas, vírgula decimal, sem zeros à direita: 1 · 1,5 · 1,33 (DEC-RESP-20261224-D, B3). */
export function formatBonus(value: string | number): string {
    return String(Number(Number(value).toFixed(2))).replace('.', ',').replace('-', '−');
}

/** Porque é que um bónus não se aplicou por inteiro (os estados do motor). */
export const BONUS_STATE_TEXT: Record<string, string> = {
    pending_mandatory: 'à espera das questões por corrigir',
    absent: 'sem efeito: faltou às questões normais',
    no_normal_points: 'sem efeito: sem cotação normal aplicável',
};

/** «Bónus atribuído: 4 · Aplicado: 2» — o conjunto, nunca repartido por questão (BONUS-2). */
export function awardedAppliedText(awarded: string, applied: string): string | null {
    return Number(awarded) > 0 ? `Bónus atribuído: ${formatBonus(awarded)} · Aplicado: ${formatBonus(applied)}` : null;
}
