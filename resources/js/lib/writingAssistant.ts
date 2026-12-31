import { personalAiSentence } from '@/lib/personalAi';

/**
 * Porque é que «Aperfeiçoar redação» não está disponível, numa frase para o professor.
 *
 * Vive aqui, e não no botão, porque o relatório a diz UMA VEZ por cima das secções:
 * repetida em cada secção, a mesma frase enchia o rascunho de ruído sem dizer nada
 * de novo (ensaio transversal de 31/12/2026).
 */
const unavailableText: Record<string, string> = {
    plan: 'O apoio à redação faz parte dos planos Pro e Institucional.',
    provider: 'O apoio à redação não está configurado nesta instalação.',
    off: 'O apoio à redação não está ativado nesta instalação.',
    excluded: 'O apoio à redação não está disponível neste relatório.',
};

export function writingAssistantUnavailableSentence(reason: string | null | undefined): string {
    return unavailableText[reason ?? ''] ?? personalAiSentence(reason) ?? '';
}
