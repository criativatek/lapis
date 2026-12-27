# ADR-0022 — A classificação de um elemento é o desempenho demonstrado nele

- **Status:** Accepted (princípio do responsável, DEC-RESP-20261227-S, 27/12/2026). Implementação no ramo `fix/classificacao-do-instrumento`; a integração e a publicação estão reservadas ao responsável.
- **Date:** 2026-12-27
- **Altera:** [`docs/domain-model.md`](../domain-model.md) §6 (nova §6.0) e [`docs/reports-class-documents.md`](../reports-class-documents.md) (grelha imprimível).
- **Não altera:** [ADR-0004](0004-pedagogical-calculation-rules.md). As regras do período, do acumulado, da avaliação contínua, das ponderações, das escalas e do arredondamento ficam como estão. O `CalculationEngine` não muda (versão 1.2).

## Contexto

O motor calcula o resultado de um aluno sobre um conjunto de elementos como a **média ponderada dos domínios**, com os pesos do perfil da turma. É a regra decidida para o período e para o acumulado (ADR-0004).

A mesma conta, feita sobre **um único elemento**, era apresentada como a classificação desse elemento: em «Resultados» («Classificação global» e «Apreciação global»), no PDF e no Excel da grelha, no Quadro Síntese, no acompanhamento individual e na pré-visualização do impacto de mudar a cotação. Num teste com Leitura (36 pts) e Educação Literária (64 pts), pesos 50/50, um aluno com 69/100 via **75,7 % «Bom»** em vez de **69,0 % «Suficiente»**. A grelha de correção já mostrava os 69 % («Pontuação bruta»), e desde a 0.300.0 (E16, 17/12/2026) punha a média ponderada em segundo plano («Global ponderada», sem menção). O mesmo teste tinha portanto dois números e duas menções, conforme o ecrã.

## Decisão

1. **A classificação de um elemento de avaliação por pontos é a pontuação obtida sobre a cotação total aplicável, × 100.** É o desempenho efetivamente demonstrado nele.
2. **A fonte é única:** `App\Services\Assessment\InstrumentPointsSummary` (`forInstrument`, `figureFor`, `classification`). Em DECIMAL, no valor canónico do motor (`CalculationEngine::canonical`, seis casas). A menção e a cor derivam deste valor e da escala configurada.
3. **A cotação aplicável** é a das questões sem bónus que o motor põe no denominador: «Não aplicável», dispensada (incluindo a adaptação individual), anulada, por avaliar e em revisão ficam fora; uma falta entra como zero ou fica fora conforme a regra de faltas do perfil. Cada questão conta uma vez, esteja associada a um, a vários ou a nenhum domínio. O bónus segue a regra do motor (limitado por domínio; nunca mais de 100 %).
   As questões de um **domínio retirado** da versão do perfil **contam para a classificação do elemento** e não para o período (decisão da coordenação, 27/12/2026, a confirmar pelo responsável): o elemento soma todas as questões aplicáveis, como a grelha sempre somou, e é o mesmo número em todas as superfícies. A decisão 9.6 do domain-model continua a valer, sem alteração, no período (desempenho por domínio, pauta, acumulado). Ponto único: `InstrumentPointsSummary::includesRemovedDomainQuestions()`, por onde passam todas as superfícies. Uma primeira versão que as excluía (provisória, revertida no mesmo dia) descontava duas vezes o bónus desses domínios, perdia «Faltou» e dava dois números ao mesmo elemento. Quem inverter a decisão tem de resolver antes quatro pontos (ver o docblock): (1) o ajuste do bónus desses domínios (`bonus_without_domain`) seria descontado duas vezes; (2) a participação («Faltou») lê todas as questões normais; (3) uma questão repartida entre um domínio atual e um retirado conta inteira; (4) a «Pontuação obtida» e os subtotais da grelha (somados no cliente, `Grid.vue`) e a mesma coluna do PDF continuariam a somar todas as questões.
   O **estado** de um aluno sem classificação (faltou, dispensado, por avaliar…) lê-se das células de todas as questões que contam, como em «Avaliações» — nunca da explicação do motor, que só vê as questões dos domínios do perfil.
   A percentagem mostra-se **cortada**, nunca arredondada, em todas as superfícies (domain-model §6).
4. **Vazio não é zero.** Sem nada corrigido não há classificação; um elemento que não se aplica ao aluno (datas, frequência) também não.
5. **O desempenho por domínio mantém-se** (motor, domínio a domínio).
6. **A média ponderada dos domínios** é um indicador complementar: legítimo e inalterado na avaliação periódica (pauta, intercalares, períodos, finais, Quadro Síntese ao nível do período e do ano, acumulado, Inovar); secundário na grelha («Média ponderada dos domínios», sem menção); **nunca substitui** a classificação do elemento.
7. Não se generaliza a rubricas, registos qualitativos ou observação direta, nem ao Ensino Superior, que tem regras próprias.

## Onde se aplica

`InstrumentResultsContext` passa a dar, na dimensão `global`, a classificação do elemento, e a média ponderada à parte (`weightedObservations()`, chave `weighted` nas células). Leem-no: Resultados e a sua impressão, a grelha (só `weighted`, em segundo plano), o PDF e o Excel da grelha, «Desde o início desta medida», o relatório descritivo e os indicadores da turma desse elemento. Leem a fonte única diretamente: «Avaliações», a grelha («Pontuação obtida»), o acompanhamento individual («Últimas avaliações»), os elementos do Quadro Síntese e a leitura «Neste elemento» do impacto de uma mudança de cotação.

## Consequências

- O mesmo elemento tem o mesmo número e a mesma menção em todas as superfícies.
- Os resultados periódicos e finais não mudam (provado em `InstrumentClassificationTest`).
- Não há dados persistidos a migrar: a classificação de um elemento nunca foi guardada. As fotografias já guardadas (momentos consolidados, relatórios finalizados) ficam como foram gravadas.
- Quem precisar de um «resultado de um elemento» lê `InstrumentPointsSummary`. **Ler `CalculationOutcome::normalizedValue` de um cálculo feito sobre um só elemento e apresentá-lo como a classificação desse elemento é um erro**: é a média ponderada dos domínios.
