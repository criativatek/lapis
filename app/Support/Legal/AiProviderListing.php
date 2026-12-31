<?php

namespace App\Support\Legal;

/**
 * Se a lista de subcontratantes EM VIGOR HOJE identifica um fornecedor de IA.
 *
 * É A REGRA «NENHUM FORNECEDOR ANTES DA DATA DA LISTA», em código. Um fornecedor
 * aprovado (`lapis.ai.approved_providers`) só recebe pedidos depois de a versão
 * da lista de subcontratantes que o identifica ter entrado em vigor. Antes disso
 * o motor fica indisponível, com o motivo `provider_not_listed`, e o
 * Backoffice recusa ativá-lo (`UpdateAiSettingsRequest`).
 *
 * AS MESMAS DATAS QUE A LISTA PUBLICADA, e só as que estão em vigor: nunca a
 * pré-visualização da versão anunciada. As condições abaixo são as que
 * `LegalDocuments::subprocessors()` usa para escrever a secção «Inteligência
 * artificial»; `AiProviderListingTest` compara as duas, data a data, para que
 * não se possam afastar sem um teste falhar.
 *
 *   anthropic  consta desde a versão do segundo prestador, ou desde a versão do
 *              ensino superior (que retira a Google e deixa só a Anthropic);
 *   gemini     consta com a versão que identifica o fornecedor e deixa de
 *              constar quando a versão do ensino superior a passa a
 *              «Prestadores anteriores»;
 *   outro      não consta de nenhuma versão.
 *
 * O motor simulado (`fake`) não é um fornecedor e não passa por aqui: fora de
 * produção é aceite, em produção é recusado noutro sítio.
 */
final class AiProviderListing
{
    public static function listsInForce(?string $provider): bool
    {
        return match ($provider) {
            'anthropic' => PrivacyVersion::describesAiSecondProvider()
                || (PrivacyVersion::describesAiProvider() && PrivacyVersion::describesHigherEducation()),
            'gemini' => PrivacyVersion::describesAiProvider() && ! PrivacyVersion::describesHigherEducation(),
            default => false,
        };
    }
}
