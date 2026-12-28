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

## Preservação do compromisso anterior (decisão do responsável, 27/12/2026)

A página anterior anunciava «29,90 € / ano» sem o limitar ao primeiro ano. Decidido:

- quem adquiriu o lugar **antes da alteração comercial** mantém a renovação anual a **29,90 €**,
  enquanto renovar consecutivamente;
- os lugares posteriores pagam 29,90 € nos primeiros 12 meses e depois têm 20 % de desconto
  sobre o regular em vigor;
- em ambos os casos não há renovação automática, e uma interrupção perde o benefício.

A separação é `billing.founder.legacy_until`, um **instante** no formato `AAAA-MM-DD HH:MM:SS` (hora de
Lisboa; qualquer outro valor vale como ausente e fica no log; `lapis:billing-check-founder-cutoff`
verifica-o na publicação): conta a
reserva do lugar (ou o pagamento Fundador, ou a marca do operador) feita **antes** dele. O guião de
publicação define `BILLING_FOUNDER_LEGACY_UNTIL` com o momento do deploy, para que a página nova
nunca venda o regime antigo. Sem valor em produção, quem já tem lugar fica no regime antigo e os
Termos não descrevem os dois. O mesmo instante data a versão dos Termos (`LegalDocuments`), com
aviso na aplicação e sem nova aceitação. Não há coluna nova.

Contas marcadas como Fundador só pelo operador, sem lugar nem pagamento, e marcadas antes do
instante, mantêm a condição anterior sem gastar um lugar.

## Regras do período pago

- O primeiro ano prova-se com um pagamento: um lugar confirmado sem dinheiro não conta.
- A interrupção decide-se pela cobertura dos pagamentos recebidos: devolver um duplicado ou uma
  renovação só retira o que esse pagamento cobria.
- **Primeiro ano reembolsado** (incluindo a livre resolução): a condição de Membro Fundador
  cessa e o lugar é libertado, com a campanha aberta ou fechada. O que existia até então deixa de
  contar; uma subscrição posterior é feita às condições então em vigor (com a campanha aberta,
  pode voltar a aderir, com um lugar novo). Os Termos dizem-no.
- No registo manual, um pagamento com condição Fundador exige as datas do período.
- Um registo manual sem datas de período só conta se o valor for o de uma anuidade; é lido a partir
  da data do pagamento e, pago a tempo, continua o período anterior.
- Com o período pago e antes da janela de renovação (30 dias antes do fim) não se emite outra
  referência, para Fundadores ou não.
- Confirmar um pedido antigo exige um lugar: sem lugar, a confirmação é recusada.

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
