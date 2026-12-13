# ADR-0019 — Leitura do consumo de IA por utilizador, só para o operador da plataforma

- **Status:** Accepted.
- **Date:** 2026-12-12
- **Altera:** a nota de `AiUsageSummary` de que o consumo nunca se lê por pessoa.
  Continua verdadeira para as organizações.
- **Não altera:** [ADR-0007](0007-ai-core-one-gateway-one-policy.md). O que se
  mede é o mesmo: `ai_usage_events` não tem coluna para perguntas, respostas ou
  conteúdo pedagógico.

## Contexto

O operador da plataforma paga o motor de IA e responde por ele. Os totais por
funcionalidade não dizem se o consumo de um mês vem de muitas pessoas ou de uma
só, nem de que conta. `AiUsageSummary` excluía a leitura por pessoa e pedia que
quem precisasse dela a justificasse num ADR; é este.

## Decisão

1. **Uma leitura mensal por utilizador e conta, só para o operador da
   plataforma**, e apenas para quem tem a autorização própria de utilização e
   acompanhamento (`platform-admin` e `usage-insights`). Contagens, tokens, custo
   estimado, funcionalidades usadas e último uso.
2. **As organizações não a recebem.** O ecrã institucional continua sem valores
   por pessoa: um responsável que visse quem usou mais teria um ranking de
   colegas, que o produto não faz. Uma organização com o limite esgotado resolve-o
   com o limite, não com nomes.
3. **Não há posições, pontuações nem comparação.** A ordem por tokens é só a ordem
   da lista.
4. **Consulta e exportação ficam na auditoria da plataforma**, com o mês pedido.
5. **Os registos têm prazo** (`retention.ai_usage_months`, 13 meses de calendário
   por omissão), aplicado por `ai-usage:prune`. O mês corrente nunca é apagado,
   porque os limites o contam.
6. **O custo é uma estimativa** a partir de um preço de tabela por modelo
   (`lapis.ai.prices`). Um modelo sem preço não tem custo, e o total diz que o
   exclui.

## Consequências

- A leitura vive em `AiUsagePerUser`, separada de `AiUsageSummary`, para que o ecrã
  institucional não a possa herdar sem uma alteração visível.
- O histórico de consumo deixa de existir para lá do prazo.
