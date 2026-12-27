/**
 * Recursos gráficos da personagem «Lápis» (EXPERIMENTAL): só a convenção de nomes.
 *
 *     <base>/lapis-<nn>-<atitude>-<c|c-mais>.webp
 *     <base>/lapis-11-discreto-direita-c-mais.webp   (derivação para o canto direito)
 *
 * Os ficheiros são privados e ficam fora do git (ver docs/lapis-personagem.md). A variante
 * escolhe-se pela altura EFETIVA em píxeis CSS: até 96 px usa-se a C+ (aparas mais longas,
 * lê-se em pequeno); acima, a C.
 */
export const ATTITUDES = {
    1: 'sereno',
    2: 'boas-vindas',
    3: 'a-escuta',
    4: 'pensativo',
    5: 'disponivel',
    6: 'contente',
    7: 'concentrado',
    8: 'curioso',
    9: 'cumplice',
    10: 'tranquilizador',
    11: 'discreto',
    12: 'em-repouso',
} as const;

export type Attitude = keyof typeof ATTITUDES;

export const SMALL_VARIANT_MAX_HEIGHT = 96;

export function variantFor(height: number): 'c' | 'c-mais' {
    return height <= SMALL_VARIANT_MAX_HEIGHT ? 'c-mais' : 'c';
}

/**
 * A pose 11 original espreita da margem ESQUERDA (olha para a direita). No canto direito usa-se
 * a derivação «direita»; o original nunca é espelhado em CSS (inverteria o traço).
 */
export function assetName(attitude: Attitude, height: number): string {
    const side = attitude === 11 ? '-direita' : '';

    return `lapis-${String(attitude).padStart(2, '0')}-${ATTITUDES[attitude]}${side}-${variantFor(height)}.webp`;
}

/** Largura da caixa para uma altura, igual ao recorte dos ficheiros (nada salta ao carregar). */
export function widthFor(attitude: Attitude, height: number): number {
    return Math.round(height * (attitude === 11 ? 7 / 11 : 8 / 11));
}
