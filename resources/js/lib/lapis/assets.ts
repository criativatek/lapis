/**
 * Recursos gráficos da personagem «Lápis» (EXPERIMENTAL): só a convenção de nomes.
 *
 *     public/images/lapis/lapis-<nn>-<atitude>-<c|c-mais>.webp
 *
 * A variante escolhe-se pela altura EFETIVA em píxeis CSS: até 96 px usa-se a C+
 * (aparas mais longas, lê-se em pequeno); acima, a C. Ver docs/lapis-personagem.md.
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

export const ASSET_BASE = '/images/lapis';

export function variantFor(height: number): 'c' | 'c-mais' {
    return height <= SMALL_VARIANT_MAX_HEIGHT ? 'c-mais' : 'c';
}

export function assetName(attitude: Attitude, height: number): string {
    return `lapis-${String(attitude).padStart(2, '0')}-${ATTITUDES[attitude]}-${variantFor(height)}.webp`;
}
