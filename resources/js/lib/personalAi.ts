/** As frases da via pessoal de IA, iguais às de `AiUnavailable::personalSentence()`. */
const sentences: Record<string, string> = {
    personal_preference_unavailable:
        'A sua preferência é usar a sua conta OpenRouter, que não está disponível aqui. Pode mudar a preferência em A minha conta › Inteligência Artificial.',
    personal_not_entitled:
        'O plano atual não inclui a ligação pessoal a um fornecedor de IA.',
    data_policy:
        'A inteligência artificial não está disponível para este conteúdo.',
    personal_busy:
        'Há outro pedido em curso com a sua ligação pessoal. Aguarde que termine.',
    connection_invalid:
        'A sua ligação pessoal de IA não pode ser usada. Volte a ligá-la na sua conta.',
    personal_cap_reached:
        'Atingiu o limite mensal que definiu para a sua ligação pessoal de IA. Pode alterá-lo na sua conta.',
    personal_off_by_organization:
        'A sua organização não permite ligações pessoais de IA.',
    personal_disabled:
        'A ligação pessoal a um fornecedor de IA não está disponível neste momento.',
    provider_not_approved:
        'O modelo ou fornecedor da sua ligação pessoal já não está aprovado. Escolha outro na sua conta.',
    // Não é da via pessoal, mas todos os ecrãs de IA mostram esta frase tal e qual.
    organization_off: 'A IA está desligada nesta organização, a pedido.',
};

export function personalAiSentence(
    reason: string | null | undefined,
): string | null {
    return reason ? (sentences[reason] ?? null) : null;
}
