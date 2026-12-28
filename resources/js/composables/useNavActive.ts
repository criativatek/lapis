import { usePage } from '@inertiajs/vue3';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { DEMO_PATH, isDemoPath } from '@/lib/demoPath';
import { sectionKeyFor } from '@/lib/navSection';
import type { SharedNavItem } from '@/types';

/**
 * Qual é a entrada do menu da página que se está a ler. Uma, e uma só.
 *
 * O ENDEREÇO EXATO JÁ NÃO CHEGA. «Turma» é uma entrada sobre várias rotas históricas, e as
 * páginas profundas (uma turma, uma grelha, uma pauta) assinalam a secção a que pertencem
 * (`lib/navSection.ts`). Os fragmentos extra de `match` vêm da configuração do menu (§36).
 */
export function useNavActive(): (item: SharedNavItem) => boolean {
    const { isCurrentUrl, currentUrl } = useCurrentUrl();
    const page = usePage();
    const pageUrl = () => new URL(page.url, 'http://localhost');

    return (item) => {
        // Na turma de demonstração nenhuma entrada real fica ativa (dados fictícios): só a
        // própria «Turma de demonstração», que declara `/demonstracao` no seu `match`.
        if (isDemoPath(currentUrl.value)) {
            return item.match.includes(DEMO_PATH);
        }

        const section = sectionKeyFor(currentUrl.value);

        if (section !== null) {
            return item.key === section;
        }

        if (item.href && item.href.includes('?')) {
            // Uma vista do mesmo painel (`/superior?vista=anos`): é a atual com os MESMOS
            // parâmetros, ou numa página que a entrada declara em `match` (uma UC).
            return (
                (isCurrentUrl(item.href) &&
                    sameParameters(
                        pageUrl().search,
                        new URL(item.href, 'http://localhost').search,
                    )) ||
                item.match.some((fragment) =>
                    currentUrl.value.includes(fragment),
                )
            );
        }

        if (item.href && isCurrentUrl(item.href)) {
            // O painel em `/superior` não é a atual quando se está numa das suas vistas.
            return !pageUrl().searchParams.has('vista');
        }

        return item.match.some((fragment) =>
            currentUrl.value.includes(fragment),
        );
    };
}

function sameParameters(first: string, second: string): boolean {
    const normalise = (search: string) =>
        [...new URLSearchParams(search).entries()]
            .map(([key, value]) => `${key}=${value}`)
            .sort()
            .join('&');

    return normalise(first) === normalise(second);
}
