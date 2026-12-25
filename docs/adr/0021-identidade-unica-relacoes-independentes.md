# ADR-0021 — Uma identidade global, cinco relações funcionalmente independentes

- **Status:** Accepted como orientação arquitetural. **Ainda não implementado**: cada fase de implementação precisa de autorização própria.
- **Date:** 2026-12-24
- **Vai alterar, quando for implementado:**
  - [`docs/account-closure.md`](../account-closure.md), porque o encerramento passa a ser de cada relação e não só da conta;
  - [`docs/membership-lifecycle.md`](../membership-lifecycle.md), porque o vínculo passa a ter fim registado.
- **Não altera:**
  - [ADR-0002](0002-container-resolved-tenancy.md): o tenant continua resolvido por pedido;
  - [ADR-0015](0015-temporary-capability-grants.md): as concessões temporárias;
  - a composição dos planos nem as regras de avaliação.

## Contexto

A mesma pessoa pode ter a sua área pessoal, ter ou não uma subscrição individual e pertencer a várias instituições, em níveis de ensino diferentes, ao mesmo tempo ou em sucessão. A utilização individual e a institucional devem ser independentes.

O modelo atual não separa bem estas relações:

- há um único estado de encerramento ao nível da pessoa (`users.closure_requested_at`), e o seu efeito estende-se a todas as organizações (ver `EnsureAccountIsOperational` e `AnonymiseClosedAccount`);
- a pertença a uma instituição é uma linha que se apaga, sem estado «terminado»;
- a área pessoal só se encerra juntamente com a identidade.

## Decisão

Há **uma identidade global única**, à qual se ligam **cinco relações funcionalmente independentes**. A cessação de uma relação **não determina automaticamente** a cessação de nenhuma outra. A única exceção é o encerramento da identidade global, que é por definição a composição explícita das restantes.

Cada relação tem estados, efeitos, permissões, auditoria e conservação próprios.

| Relação | Estados | Efeitos do seu fim | Permissões enquanto termina | Auditoria | Conservação |
|---|---|---|---|---|---|
| **Cancelamento da subscrição individual** | Em vigor → cancelada (não renova) → terminada | Regresso ao plano Base no fim do período, com identidade, histórico pessoal e exportação. As funções pagas cessam. Nada se apaga só por causa do cancelamento. | Plenas até ao fim do período, ressalvadas as obrigações legais e contratuais | Evento na área pessoal | Regras do plano Base e da retenção |
| **Encerramento da área pessoal** | Ativa → em encerramento (60 dias, recuperável) → encerrada | Só os dados da organização pessoal. Identidade, acesso e vínculos institucionais ficam intactos. | Durante os 60 dias, **só a área pessoal** fica limitada; as funções institucionais continuam integrais | Evento na área pessoal | Janela de recuperação (`retention.personal_account_closure_days`) e depois execução |
| **Cessação de um vínculo institucional** | Ativo → terminado, com data e motivo | Só nessa organização. A história institucional fica, com a autoria. | O acesso a essa organização termina | Evento na instituição (já existe) | A instituição conserva a sua história |
| **Manutenção dos outros vínculos** | Cada vínculo tem o seu estado | Nenhum efeito pela cessação de outro | Inalteradas | — | Inalterada |
| **Encerramento da identidade global** | Ativa → em encerramento (recuperável) → encerrada (anonimizada) | Termina a subscrição, encerra a área pessoal, cessa cada vínculo restante, revoga credenciais e anonimiza a identidade | Operação distinta, **expressamente confirmada**, com as consequências mostradas antes | Evento de identidade, só com contagens (já existe) | Anonimização; sem eliminação física quando há história |

### Invariantes

1. **Não há transferência automática de dados de alunos** entre organizações, nem de uma instituição para a área pessoal. Cada exportação é de uma organização, a atual, e só do que a pessoa lá pode ver.
2. **O fim comercial de um módulo não é o fim de uma permissão institucional.** O plano ou a concessão decidem que áreas estão abertas; o vínculo e a atribuição a turmas decidem o que a pessoa pode ver e exportar.
3. **Reabertura:** quem encerrou a área pessoal pode criar uma área nova **vazia** com a mesma identidade, se esta estiver ativa. Não se recuperam dados eliminados nem se reativam subscrições pagas sem manifestação expressa.
4. **Mantêm-se** as regras atuais: quem é titular de uma instituição não encerra a identidade sem transferir a titularidade; anonimiza-se em vez de eliminar quando há história; a exportação existe em todos os planos.

### Mobilidade profissional

O modelo tem de servir a mudança de agrupamento, a colocação temporária, a acumulação em várias instituições, as funções simultâneas em níveis de ensino diferentes, o regresso a uma instituição anterior e o uso individual em paralelo. Cessar um vínculo preserva a identidade, os outros vínculos, a continuidade dos registos institucionais e a rastreabilidade. O regresso a uma instituição anterior é um **vínculo novo**: a história anterior continua a ser da instituição e nada se transfere automaticamente.

## Consequências

- O encerramento deixa de ser um interruptor único: a execução divide-se em área pessoal, efeitos por organização e identidade. O comportamento atual do encerramento da identidade mantém-se e deve ser fixado por testes de caracterização antes de qualquer alteração.
- A pertença ganha um fim registado, em vez de a linha ser apagada. É uma migração aditiva, e as verificações de «é membro» passam a considerar só os vínculos ativos.
- A janela de encerramento da área pessoal deixa de bloquear as instituições, e sair de uma instituição continua possível durante essa janela.
- É preciso uma operação própria para encerrar a área pessoal e para a reabrir vazia.
- O cancelamento da subscrição é um pedido de não renovação. Não implica integrar pagamentos.
- Proteção de dados: cada relação tem o seu apagamento, a sua janela e a sua auditoria, e fica mais claro quem responde por cada conjunto de dados. A ressalva de [`docs/data-lifecycle.md`](../data-lifecycle.md) sobre a validação jurídica da anonimização mantém-se.
