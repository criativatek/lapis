# Pedidos de pagamento por transferência

O ciclo de vida de um pedido de subscrição Pro pago por transferência bancária, do checkout à confirmação no Backoffice. O
código de referência está em `app/Actions/Commercial/` (`RequestBankTransferPayment`, `ConfirmBankTransferRequest`,
`CorrectSubscriptionPayment`) e em `app/Support/Commercial/PendingTransferRequests.php`.

## Estados

| Estado (`PaymentStatus`) | Significado | Receita? | Alerta «por confirmar»? |
|---|---|---|---|
| `pending` (dentro do prazo) | O comprador recebeu os dados e ainda não confirmámos a entrada | Não | **Sim** |
| `pending` (prazo passado) | Os dados já não valem para uma transferência nova; o pedido continua confirmável | Não | Não — lista recolhida «com o prazo passado» |
| `paid` | O dinheiro entrou (linha própria, criada pela confirmação) | **Sim** | Não |
| `cancelled` | Anulado: substituído pelo pagamento recebido, reemitido no checkout, ou anulado por um operador | Não | Não |
| `internal_test` | Um ensaio da própria equipa, nunca uma compra | Não | Não |

Só `paid` conta como receita (`PaymentStatus::countsAsRevenue()`), e todos os indicadores comerciais
(`CommercialMetrics`, `CommercialListing::paymentTotals()`, as conversões dos períodos experimentais em
`TrialBackoffice`, `FounderStanding`) leem apenas `paid`. Um pedido marcado como teste nunca lá chega.

## Prazo de validade

- **15 dias** (`billing.bank_transfer.window_days`, `BILLING_BANK_WINDOW_DAYS`), contados do instante do pedido.
- Guardado no pedido, em `subscription_payments.expires_at` (imutável, como o valor), e também em `metadata.expires_at`.
- O comprador vê a data no ecrã do pedido (`settings/CheckoutPending`) e no email com os dados
  (`BankTransferInstructionsMail`): é o «prazo de validade, indicado no pedido» dos Termos.
- A reserva do lugar de Membro Fundador e a reserva de um voucher usam a mesma janela.
- **Pedidos anteriores à coluna** não foram reescritos: ficam com `expires_at` a NULL e com o prazo que lhes foi comunicado
  em `metadata.expires_at` (a janela em vigor quando foram criados), que é o que `SubscriptionPayment::transferExpiresAt()` lê para eles.
  Nenhum pedido antigo ganhou um prazo que não lhe foi anunciado.
- Passado o prazo, o pedido sai do alerta «transferências por confirmar». Se o comprador voltar ao checkout, recebe uma
  referência nova e o pedido antigo é anulado com o motivo registado (`RequestBankTransferPayment::revalidate()`).

## Pagamento tardio

Um pedido pendente com o prazo passado **continua confirmável** na ficha comercial da conta:

1. o ecrã mostra «Expirou a dd/mm/aaaa» junto do estado;
2. o formulário de confirmação mostra o aviso e pede a caixa «Confirmo um pagamento recebido depois do prazo do pedido»
   (`acknowledge_expired`); sem ela, o servidor recusa com a data à vista;
3. a confirmação regista o pagamento como sempre e acrescenta o evento `commercial.expired_request_confirmed`
   (referência, prazo, data de entrada do dinheiro, `paid_after_expiry`) e, no pagamento, `metadata.confirmed_after_expiry`.

Um pedido já anulado (por exemplo, reemitido no checkout) não se confirma: um pagamento que chegue por essa referência
regista-se à mão («Registar pagamento»), com a referência.

## Teste interno

Um pedido de transferência que foi um ensaio da equipa marca-se como teste interno:

- **No Backoffice**, ficha comercial da conta, «Marcar como teste» (só para administradores da plataforma): motivo obrigatório
  (3 a 255 caracteres) e a confirmação «Confirmo que nenhum pagamento foi recebido por este pedido».
- **No servidor**, para guiões de operação: `php artisan lapis:payments-mark-internal-test --reference=PREFIXO-XXXXXX
  --reason="…" [--operator-id=N] [--apply]`. Sem `--apply` só descreve o pedido. Sem `--operator-id`, o evento fica sem autor
  pessoal (`channel=console`). Nunca imprime nomes nem emails.

Regras (`CorrectSubscriptionPayment::markInternalTest()`):

- só um pedido de transferência **pendente**, sem `paid_at` e sem subscrição associada (dentro ou fora do prazo);
- a linha fica com o valor, a referência e as datas originais; muda o estado, com motivo, autor e instante;
- evento `commercial.payment_marked_internal_test` no trilho (valor, referência, estado anterior, motivo, prazo, canal);
- o lugar de Membro Fundador ainda por confirmar reservado **por este pedido** e a reserva de voucher que ele segurava são
  libertados, com o mesmo motivo (eventos próprios);
- é um estado final: não se anula, não se reembolsa, não se confirma, e o modelo recusa qualquer mudança de estado a partir dele;
- em MySQL, a regra `subscription_payments_internal_test_check` recusa um teste com data de pagamento.

O histórico anterior (o pedido, o evento `commercial.payment_requested`, e os seguintes) não se apaga nem se altera.

## Migrações

- `2027_03_31_000100_add_expires_at_to_subscription_payments` — coluna `expires_at` e índice `(status, expires_at)`; aditiva,
  idempotente, sem preencher o passado.
- `2027_03_31_000200_allow_internal_test_subscription_payments` — estado `internal_test` na regra de estados e a regra nova do
  teste sem pagamento (só MySQL/MariaDB); idempotente; a descida recusa-se, antes de qualquer DDL, se houver testes marcados.
