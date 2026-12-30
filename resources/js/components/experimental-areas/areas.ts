/**
 * As áreas experimentais que têm ecrã de pedido de acesso, pela chave do módulo, e o endereço
 * desse ecrã. O mesmo mapa vive no servidor (App\Support\ExperimentalAreas\ExperimentalAreaPages);
 * é o servidor que decide se o ecrã existe (404 com a área desligada).
 */
export const EXPERIMENTAL_AREA_SLUGS: Record<string, string> = {
    accompaniment: 'educacao-especial',
};

/** O endereço do ecrã do pedido de acesso de uma área, ou `null` se a área não o tiver. */
export function experimentalAreaRequestUrl(area: string): string | null {
    const slug = EXPERIMENTAL_AREA_SLUGS[area];

    return slug ? `/areas-experimentais/${slug}` : null;
}
