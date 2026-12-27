/**
 * Recursos gráficos da personagem «Lápis»: só a convenção de nomes.
 *
 *     <base>/lapis-<nn>-<atitude>-c-mais.webp
 *     <base>/lapis-11-discreto-direita-c-mais.webp   (derivação para o canto direito)
 *
 * Os ficheiros são privados e ficam fora do git (ver docs/lapis-personagem.md). Todas as
 * utilizações têm até 96 px de altura efetiva, por isso só existe a variante C+. A lista dos
 * necessários está também em `LapisCharacterContext::REQUIRED_ASSETS`.
 */
export const ATTITUDES = {
    1: 'sereno',
    2: 'boas-vindas',
    3: 'a-escuta',
    5: 'disponivel',
    11: 'discreto-direita',
} as const;

export type Attitude = keyof typeof ATTITUDES;

export function assetName(attitude: Attitude): string {
    return `lapis-${String(attitude).padStart(2, '0')}-${ATTITUDES[attitude]}-c-mais.webp`;
}

/** Largura da caixa para uma altura, igual ao recorte dos ficheiros (nada salta ao carregar). */
export function widthFor(attitude: Attitude, height: number): number {
    return Math.round(height * (attitude === 11 ? 201 / 352 : 8 / 11));
}
