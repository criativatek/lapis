# ADR-0023 — A oferta comercial numa só fonte, e a renovação do Membro Fundador

- **Status:** Accepted.
- **Date:** 2026-12-27
- **Complementa:** [ADR-0009](0009-founder-seats.md) (os lugares não mudam: não há reinício de contagem nem extensões automáticas).

## Decisão

1. `config/billing.php` é o único sítio com preços, prazo, lugares e desconto. Não há
   substituição por `.env`: um valor antigo num servidor não pode reverter uma decisão.
   `App\Support\Commercial\CommercialOffer` é quem os transforma na oferta que a landing,
   `/planos`, o checkout, o SEO e o email mostram.
2. Campanha Membro Fundador até **31/03/2027 inclusive** (Europe/Lisbon) ou até 250
   adesões elegíveis. **29,90 € finais nos primeiros 12 meses**. Mesmo plano Pro.
   Pro regular: **49,90 € finais por 12 meses**, sem renovação automática.
3. Nas renovações anuais consecutivas, **20 % sobre o preço regular em vigor** (percentagem,
   não preço fixo; arredonda para baixo).

## Quatro conceitos, calculados por `FounderStanding`

| Conceito | Regra |
|---|---|
| Identificação | Lugar confirmado, pagamento Fundador ou marca do operador. Não se perde. |
| Direito ao desconto | Há um primeiro período pago e não houve interrupção. |
| Validade | Até ao último dia do período pago, inclusive: a renovação pedida até lá é consecutiva, mesmo que o pagamento seja confirmado depois, dentro da janela de transferência. |
| Interrupção e reativação | Um período pago que começa depois de o anterior acabar, ou um período terminado sem renovação. A reativação paga o preço regular. |

Não há período de tolerância. Se vier a ser decidido um, é uma regra em `FounderStanding`.

## Preservação do compromisso anterior

A página anterior anunciava «29,90 € / ano» sem o limitar ao primeiro ano. Para não retirar
uma condição prometida:

- os lugares tomados (reservados ou confirmados) antes do marco renovam ao **mais baixo entre
  29,90 € e o desconto de 20 % sobre o regular em vigor**;
- os lugares posteriores seguem a regra geral dos 20 %;
- como os outros, perdem a condição se interromperem as renovações anuais consecutivas.

O marco é `billing.founder.legacy_cutoff` (hora de Lisboa). No servidor define-se
`BILLING_FOUNDER_LEGACY_CUTOFF` com a data e hora da publicação; por omissão é
`2026-12-31 23:59:59`, o fim da campanha anterior. Compara-se com a data do lugar ou do
primeiro pagamento Fundador; não há coluna nova.

É uma preservação de compromisso, **reversível por decisão do responsável antes das primeiras
renovações**.

## O preço mostrado é o preço pedido

O checkout envia `quoted_price_cents`. Se, ao confirmar, o valor a pedir for superior, nada
é criado (nem o lugar é tomado), a pessoa é informada e tem de confirmar o novo valor. Um
pedido ainda válido mantém o valor que congelou.

## Inteligência artificial

Os avisos públicos e da conta seguem `AiExternalCommunication`: suspensa, dizem que está
temporariamente indisponível; disponível, mostram o texto da fase experimental. Não é preciso
publicar código para trocar.

## Fora de âmbito

Lembretes de renovação por email, cobrança recorrente e uma campanha posterior.
