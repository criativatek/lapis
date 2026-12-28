/** As frases da via pessoal de IA, iguais às de `AiUnavailable::personalSentence()`. */
const sentences: Record<string, string> = {
    connection_invalid:
        'A sua ligação pessoal de IA não pode ser usada. Volte a ligá-la na sua conta.',
    personal_cap_reached:
        'Atingiu o limite mensal que definiu para a sua ligação pessoal de IA. Pode alterá-lo na sua conta.',
    personal_disallowed_by_organization:
        'A sua organização não permite ligações pessoais de IA.',
    personal_disabled:
        'A ligação pessoal a um fornecedor de IA não está disponível neste momento.',
    provider_not_approved:
        'O modelo ou fornecedor da sua ligação pessoal já não está aprovado. Escolha outro na sua conta.',
};

export function personalAiSentence(
    reason: string | null | undefined,
): string | null {
    return reason ? (sentences[reason] ?? null) : null;
}
