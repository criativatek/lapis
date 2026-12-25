/**
 * As páginas da turma de demonstração vivem em `/demonstracao/*`. Nenhuma
 * entrada do menu real fica ativa lá: os fragmentos de `match` (por exemplo
 * `/evolucao` de «Acompanhamento › Aluno») também apareceriam nos caminhos da
 * demonstração e sugeririam uma área real com dados reais.
 */
export const DEMO_PATH = '/demonstracao';

export function isDemoPath(pathname: string): boolean {
    return pathname === DEMO_PATH || pathname.startsWith(`${DEMO_PATH}/`);
}
