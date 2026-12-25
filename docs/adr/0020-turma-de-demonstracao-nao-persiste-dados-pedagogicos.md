# ADR-0020 — A turma de demonstração não persiste dados pedagógicos

- **Status:** Accepted.
- **Date:** 2026-12-24
- **Estudo:** `lapispro-turma-demonstracao-20261223` (documentos `01-estudo-arquitetural.md`
  e `02-comparacao-alternativas.md`), decisões do responsável D-C1, D-C4 e D13.
- **Não altera:** [ADR-0002](0002-container-resolved-tenancy.md) (a tenancy) nem as regras de cálculo
  de [ADR-0004](0004-pedagogical-calculation-rules.md).

## Contexto

O professor que chega à aplicação precisa de ver o que ela faz com uma turma cheia
(pauta, propostas 1–5, avisos de cobertura, «não aplicável», ingresso tardio) antes de
ter a sua. Uma demonstração que mostrasse números diferentes dos do motor real ensinaria
uma coisa errada; uma demonstração que escrevesse na base de dados misturaria alunos
fictícios com dados reais de menores, que o projeto trata como requisito estrutural.

## Decisão

A **opção C** do estudo (D-C1): **um só motor**, e a demonstração nunca escreve dados
pedagógicos.

1. **Cenário só de factos, versionado** (`resources/demo/*.json`): alunos fictícios,
   domínios, ponderações de exemplo assinaladas como fictícias, elementos, células, datas.
2. **Snapshot gerado pelos serviços reais** (`lapis:demo:build`): o comando semeia o
   cenário numa **SQLite em memória criada por ele próprio**, pelos serviços reais de
   escrita, lê pelos adaptadores reais e grava o snapshot. Recusa correr noutra ligação.
3. **A CI corre `lapis:demo:build --check`** e falha se o motor mudou e o snapshot não foi
   regenerado.
4. **As páginas `/demonstracao/*` só leem o ficheiro**: nenhuma consulta a tabelas
   pedagógicas, nenhuma escrita, nenhum evento de utilização. Testado.
5. **Sem `is_demo`** em nenhuma entidade real. Nada fictício entra nas tabelas reais,
   por isso nada precisa de ser filtrado.
6. **A única escrita real é a D13**, «Usar este perfil como ponto de partida»: por ação
   explícita e com confirmação, cria **um perfil de avaliação real, em rascunho**, só com
   a estrutura (domínios, ponderações de exemplo, escala de sistema), pelo
   `ProfileBuilder::create`, com a mesma Policy, o mesmo módulo e a mesma auditoria da
   criação de perfis. Não copia alunos, elementos, classificações, comentários, documentos
   nem decisões.

## Consequências

- O isolamento vem da **ausência** de dados, não de filtros lembrados em cada sítio.
- Uma alteração ao motor obriga a regenerar e rever o snapshot no mesmo PR.
- A demonstração mostra variações **pré-calculadas**; o recálculo livre (D-C3) é trabalho
  posterior e terá de manter as mesmas garantias (sem persistir, núcleo real).
- Um perfil criado pela D13 é um perfil real como outro qualquer: sem marca de origem, a
  deteção de duplicados faz-se pelo nome na organização.

## Alternativas rejeitadas

- **A — cálculo no navegador** com testes de paridade: uma segunda implementação diverge;
  o estudo mostrou-o no próprio cenário do protótipo (documento 04).
- **B1 — organização-sandbox efémera por sessão**, numa SQLite própria: viável mas cara, e
  o isolamento passaria a depender de uma lista de rotas bloqueadas que cresce com o
  produto.
- **B2 — semear na BD real dentro de uma transação e desfazer** em cada pedido: falha
  aberta na base de dados de produção.
- **B3 — modelos Eloquent em memória** passados aos serviços reais: inviável sobre os
  adaptadores, que leem da BD logo nas ponderações. Um nível abaixo, sobre o núcleo puro,
  é o que a C usa.

## Atualização (#438)

A #438 («Turma de demonstração: recálculo livre (D-C3)») muda duas frases deste ADR; o resto
mantém-se.

- **O D-C3 deixou de ser «trabalho posterior».** O recálculo livre existe: `POST
  /demonstracao/recalcular` volta a calcular a pauta sobre o cenário fictício, em memória, com 0
  consultas e sem organização resolvida, e não guarda nada. A decisão deste ADR (a demonstração
  não persiste dados pedagógicos) continua a valer para ele.
- **A B3 não é inviável em todos os níveis.** Continua rejeitada como alternativa à C — modelos
  em memória passados aos adaptadores que leem da BD. Mas a #438 mostra que, um nível abaixo, os
  serviços reais aceitam modelos em memória: o `scoreInputsFor()` do `ClassResultsCalculator`
  corre sobre subclasses dos modelos reais (`InMemory/FrozenAttributes`), com o que a BD diria
  congelado no snapshot pelo gerador. É a C a usar o núcleo real, não a B3 a substituí-la.
