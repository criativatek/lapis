# ADR-0024 — Ligações pessoais de IA: cinco eixos, sem troca

**Estado:** implementada atrás de interruptor **desligado**.

## Contexto

O professor pode associar a sua própria conta de IA e pagar diretamente ao fornecedor. A plataforma não
tem custo de inferência nesta via, e não pode tê-lo por engano.

## Decisão

Cinco perguntas independentes, avaliadas em cada pedido:

| Eixo | Regra |
|---|---|
| Direito funcional | A capacidade de IA vem do plano, como sempre. A ligação pessoal nunca concede capacidade. Poder usá-la é um direito próprio, `ai_personal_connection`; uma exceção por organização desligada proíbe-a |
| Autorização sobre os dados | `AiDataPolicy` reutiliza `AiExclusions`: Ensino Superior, turmas de apoio e casos de uso fechados ficam bloqueados seja quem for o pagador. O sanitizador e o `MeasureDisclosure` valem igual |
| Fornecedor aprovado | `lapis.ai.personal.providers` e um catálogo versionado. OpenRouter primeiro, por OAuth PKCE S256. Cada pedido leva um só modelo, `provider.only`, `allow_fallbacks:false`, `data_collection:"deny"`, `zdr:true`, `max_price`, sem `models`. Resposta de destino fora da lista: rejeitada, ligação suspensa |
| Origem do financiamento | `AiFundingSource::Personal`. Escolha explícita (predefinição guardada ou o próprio pedido). **Nunca há troca automática**, em nenhum sentido |
| Titular | Só a ligação do próprio; nunca numa sessão de apoio técnico |

- A via pessoal **não toca no livro orçamental** (`AiBudgetLedger::reserve()` recusa `Personal`), não usa
  nenhuma credencial da plataforma, não conta para quotas da plataforma e fica fora dos relatórios de
  consumo da plataforma. O esgotamento do orçamento não a para; o interruptor de emergência
  (`AiExternalCommunication`) para-a.
- A ligação pertence à pessoa (sem âmbito de organização); a chave é cifrada (cast `encrypted`, `APP_KEY`),
  fica fora de JSON, props, logs, auditoria, exportações e cópias, e é apagada ao desligar, substituir ou
  encerrar a conta. «Desligar» não anula a chave no fornecedor: o ecrã liga à página onde o professor a apaga.
- Desligada a funcionalidade depois de usada, quem escolheu pagar com a sua conta é **recusado**, e não
  passado para a plataforma.
- Interruptores, ambos desligados por omissão: `LAPIS_AI_PERSONAL_CONNECTIONS_ENABLED` e
  `LAPIS_AI_PERSONAL_OPENROUTER_ENABLED`. Desligados, iniciar uma ligação devolve 404. A gestão de ligações existentes e de chaves
  revogadas recentemente mantém-se disponível nas Configurações. O menu fica oculto em sessões
  de apoio técnico. A presença do menu nunca substitui a autorização no servidor.
- O direito `ai_personal_connection` é independente das quotas da plataforma. Os testes criam o
  módulo e simulam o direito. Esta alteração não o atribui a nenhum plano.
