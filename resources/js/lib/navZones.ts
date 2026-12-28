import type { SharedNavSection } from '@/types';

/**
 * Trabalho diário vs configuração (D3, DT-10) — SÓ APRESENTAÇÃO.
 *
 * O menu continua a ser o do servidor: as mesmas entradas, os mesmos nomes, a
 * mesma ordem e os mesmos destinos. Aqui apenas se diz quais os grupos que se
 * visitam de vez em quando (instituição, configuração, ajuda), para que se
 * distingam à vista. Um grupo só conta se TODAS as entradas forem dessas; «Organização
 * do Ano Letivo» tem «Aulas e Sumários», que é trabalho de todos os dias, e fica fora.
 */
const SETUP_KEYS = new Set([
    'team',
    'class-reassignment',
    'rectifications',
    'organization-audit',
    'institution',
    'assessment-profiles',
    'configuration-sharing',
    'configuration-import',
    'settings',
    'help',
    // «Turma de demonstração» vive na secção «Ajuda», entre o Centro de Ajuda e o Suporte.
    'demo-class',
    'support',
]);

export function isSetupSection(section: SharedNavSection): boolean {
    return (
        section.items.length > 0 &&
        section.items.every((item) => SETUP_KEYS.has(item.key))
    );
}
