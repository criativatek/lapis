<?php

namespace Tests\Support;

/**
 * Para os testes que usam um fornecedor real (com o pedido simulado): põe em
 * vigor as versões da lista de subcontratantes que identificam a Google e a
 * Anthropic, sem as quais nenhum fornecedor recebe pedidos
 * (`AiProviderListing`). A regra e a recusa antes da data são testadas em
 * `AiProviderListingTest`.
 */
trait ListsAiVendorsInForce
{
    protected function listAiVendorsInForce(): void
    {
        config([
            'lapis.legal.ai_provider_effective_from' => '2026-01-01',
            'lapis.legal.ai_second_provider_effective_from' => '2026-01-01',
            // Sem a versão do ensino superior, que retiraria a Google da lista.
            'lapis.legal.higher_education_effective_from' => null,
        ]);
    }
}
