# Análise Avançada da Avaliação (Pro) — fundação (D0)

Estado: **Fatia D fechada na 0.177.0** — D0 fundação, D1 comparação da turma, D2 «Ao longo do ano»
do aluno, D3 pontos fortes e dificuldades, D4 tendências e resultados negativos persistentes, D5 documento Pro
e D6 validação e fecho.

## Decisões aprovadas (Fatia D)

1. Estende-se o que o Pro já tem; a página «Análise da Avaliação» vive na área de Avaliação.
2. Eixo temporal principal: os **períodos**; momentos guardados entram só quando os dados são comparáveis.
3. Regra de evolução inalterada («qualquer alteração à precisão mostrada»), acrescida da **mudança de nível**.
4. Resultado negativo persistente = dois momentos consecutivos, incluindo o mais recente. Não é uma tendência.
5. Tendência = pelo menos **3 pontos**; nota de cautela com menos de **5 alunos**.
6. Listas nominais só para professores autorizados; linguagem factual e respeitadora.
7. Documento Pro (pré-visualização, impressão, PDF).
8. **Não comparar escalas ou critérios diferentes sem demonstrar a comparabilidade.**
9. Protegida pelo módulo `advanced_analytics`.

## O que a D0 entrega

| Peça | Papel |
|---|---|
| `App\Services\Assessment\Advanced\BuildAssessmentTimeline` | A turma ao longo do tempo: pontos (períodos + momentos guardados), células por aluno, disponibilidade e avisos. |
| `TimelineCriteria` | As duas **assinaturas**: escala (tipo + níveis por ordem) e critérios (domínios + pesos). |
| `TimelineComparability` | Diz se dois pontos são comparáveis e, se não, **porquê**, em texto legível. |
| `TimelineMovement` | O movimento entre dois números (a regra existente) e a mudança de nível. |
| `AdvancedAnalyticsUnavailable` | O **serviço** recusa uma organização sem `advanced_analytics`, além da rota. |
| `App\Support\Assessment\ScaleSummary` | Um só escritor da forma «escala que viaja» (Pauta e linha temporal). |
| `BuildResultsProgression::movement()` | A regra de evolução existente, extraída para função pública e estática. `evolution()` chama-a: mesmo resultado, byte a byte. |

Nenhuma classe do motor de cálculo foi alterada: a linha temporal **lê** a `BuildResultsProgression`
e as fotografias guardadas; não calcula nada de novo.

## Princípios que o código faz cumprir

- **Os números são os de sempre.** Teste de paridade valor a valor com a progressão (resultado,
  domínios, nível atribuído, movimento).
- **Um momento guardado é o que foi guardado.** Nunca lê o presente; mudar a decisão da professora
  não move um único número de uma fotografia (teste).
- **Demonstrar, nunca presumir.** Uma fotografia de antes de a escala viajar com ela não tem
  assinatura; `desconhecido` nunca é igual a `desconhecido`. Mudou a escala → níveis recusados e
  percentagens mantidas; mudaram os pesos → percentagens recusadas e níveis mantidos. A razão viaja
  sempre com a recusa.
- **Um nível só tem direção na escala que o define** (ordem `sequence`, linha `is_negative` da própria
  escala); nunca pelo texto da etiqueta.
- **Dados suficientes, ditos com clareza.** `availability` diz quantos pontos comparáveis existem e
  porque ainda não há tendência (precisa de 3). `few_students` assinala períodos com menos de 5 alunos
  com resultado.
- **Privacidade.** Sem identificadores numéricos, sem texto livre (motivos de override), sem
  autoavaliação. Alunos por `ulid` e posição.
- **Custo constante.** O número de queries não cresce com a turma (6 vs 30 alunos: igual).
- **Isolamento.** Tudo corre no âmbito da organização; o serviço recusa sem organização em contexto.

## Limites conhecidos do horizonte de dados

- Em produção só existe hoje o 1.º período com dados; os momentos guardados são poucos.
- Períodos «ao vivo» são recalculados com o perfil e os dados **de hoje** — dizem-no (`basis`).
- Fotografias anteriores à 0.174/0.175 não trazem a escala: comparam percentagens, não níveis.
- Uma mudança de perfil (domínios/pesos/escala) interrompe a comparabilidade e é dita.

## Isolamento do plano Base

`tests/Feature/Assessment/Analysis/BasePagesCharacterizationTest.php` congela, para as quatro
páginas que a análise vai acompanhar (Estatística, Evolução do Aluno, Evolução da Turma, Pauta),
os caminhos de chaves e um hash das props próprias de cada página, em Base **e** em Pro. As
fixtures estão em `tests/Fixtures/AdvancedAnalysis/` (`-text` em `.gitattributes`) e foram
capturadas **antes** de qualquer alteração da D0. Se uma etapa futura mudar o que o Base vê, este
teste falha e obriga a decidi-lo de propósito. Garante também que uma página Base não traz nenhuma
chave da camada avançada, hoje ou amanhã.

`BuildAssessmentTimelineTest::nothing_in_the_application_uses_the_timeline_yet…` garante que, na D0,
nenhum controlador, rota ou componente usa a linha temporal; a primeira etapa que o fizer tem de
juntar o `module:advanced_analytics` e atualizar esse teste de propósito.

## D1 — Comparação da avaliação da turma

**Onde:** `GET classes/{class}/analise-avaliacao` (`assessment-analysis.show`), página «Análise da
Avaliação», dentro de Resultados. Entrada: «Comparar momentos →» no cabeçalho da Estatística (só com o
módulo disponível para leituras novas). Query opcional `de` e `para` (chaves de momento
`period:<ulid>` / `moment:<ulid>`); um valor mal formado é erro de validação, um valor válido mas
inexistente cai no default.

**Pro, em três níveis:** a rota leva `module:advanced_analytics`; o controlador volta a perguntar ao
`Entitlements` (a rota deixa passar um GET de uma organização suspensa, e a análise nova não se produz
nesse estado → 403 «não incluída»); os serviços recusam (`AdvancedAnalyticsUnavailable`). O Base não
chega ao controlador e a resposta 403 não leva nenhum dado da turma.

**`BuildAssessmentComparison`** lê a linha temporal e não tem aritmética própria além de somar e
dividir:
- *Seleção:* por omissão, o momento mais recente com resultados contra o mais próximo, anterior, com o
  qual se demonstra comparabilidade (se nenhum, o anterior mais próximo, para a página dizer porquê).
  Uma escolha explícita é respeitada e ordenada no tempo; nunca é trocada em silêncio.
- *Evolução da turma:* média dos MESMOS alunos nos dois momentos (os que têm resultado em ambos);
  a variação é `BuildResultsProgression::movement()` aplicada a essas duas médias. A média de cada
  momento (todos os que nele têm resultado) aparece à parte. A média por momento é a mesma soma-e-divisão
  da Estatística (teste de paridade).
- *Contagens* progrediram / mantiveram-se / regrediram: por aluno, a regra de movimento existente
  (qualquer alteração na casa decimal mostrada). Paridade com a `evolution` da progressão, para a turma
  e para cada domínio.
- *Variação:* pontos percentuais (p.p.), nunca «percentagem da percentagem».
- *Níveis:* do resultado (faixa) e atribuído (decisão do professor); subiu/manteve/desceu na ordem da
  escala; «passou a positivo/negativo» na linha da própria escala; distribuição por nível nos dois
  momentos. Só com a escala demonstrada igual.
- *Sem comparação artificial:* critérios diferentes → os números aparecem lado a lado, sem variação,
  sem contagens, com a razão; escala desconhecida/diferente → só os níveis são recusados; um aluno com
  resultado num só extremo é «sem comparação» (nunca zero) e entra na contagem `not_compared`.
- *Origem e cautelas:* cada momento diz de onde vêm os dados («calculado com os dados de hoje» /
  «guardado a …»), a cobertura (alunos com resultado, cobertura parcial) e há nota quando os momentos
  são de tipo diferente (a diferença inclui correções entretanto feitas) e quando há menos de 5 alunos.
- *Explicações:* sete textos curtos («como se calcula»), do servidor.

**Privacidade:** lista nominal para quem pode `view` a turma (os seus professores), tal como a
Estatística e a Evolução do Aluno; sem ids numéricos, sem texto livre, sem autoavaliação.

**Desempenho:** a comparação é aritmética sobre a linha temporal já em memória (no máximo a pergunta
do plano); a página custa o mesmo número de queries com 6 ou 30 alunos.

**Testes:** `AssessmentComparisonTest` (serviço + página), `Show.test.ts` e `assessmentComparison.test.ts`.
O teste de arquitetura da D0 passou a exigir que toda a rota que chega ao controlador leve
`module:advanced_analytics`. As fixtures de caracterização do Base não mudaram (a entrada na
Estatística usa as props partilhadas `modules` e `readOnlyModules`, sem props novas).

## D2 — «Ao longo do ano» na Evolução do Aluno

**Onde:** secção exclusiva Pro da página «Evolução do Aluno» (`classes/{class}/evolucao/{enrollment}`),
depois de «Em que domínios». Query opcional `de` e `para` (chaves `period:<ulid>` / `moment:<ulid>`),
validadas como na D1; a `leitura` da página mantém-se ao trocar de momentos.

**Pro, sem rasto no Base:** a prop `yearReading` só existe com `advanced_analytics` (nem para o Base,
nem para uma organização suspensa, para a qual `allows()` é falso); a linha temporal nem sequer é
construída. O serviço `BuildStudentYear` recusa de seguida (`AdvancedAnalyticsUnavailable`). O teste de
caracterização do Base não mudou; o do Pro (`student-pro`) foi regenerado de propósito — acrescenta só
`yearReading.*` — e, com essa chave removida, a página Pro é byte a byte a de antes.

**`BuildStudentYear`** (sobre a linha temporal, sem aritmética própria):
- usa `BuildAssessmentComparison::studentRow()` — a função que a página da turma usa para o mesmo
  aluno — e `select()` para a escolha dos dois momentos: turma e aluno nunca discordam sobre quem subiu
  (teste de paridade, e paridade com a `evolution` da progressão);
- só oferece os momentos em que ESTE aluno tem resultado; por omissão, os dois últimos;
- *não repete o que a página já diz:* «Como evoluiu» (últimos dois momentos na leitura escolhida) e
  «Em que domínios» (acumulado e última variação) ficam como estão. A secção acrescenta a escolha livre
  de dois momentos, a mudança de NÍVEL (e a travessia da linha da escala), cada domínio em todos os
  momentos, e a origem dos dados e os limites de comparabilidade;
- *outra leitura, dita:* usa o resultado de cada período por si (o de Resultados), não a leitura
  contínua; a secção e a explicação «Que resultado é este» dizem-no;
- *sem comparação artificial:* critérios diferentes → números lado a lado, sem variação e com a razão;
  escala desconhecida/diferente → só os níveis são recusados; um domínio ou resultado em falta num
  extremo é «sem comparação», nunca zero;
- *gráfico factual:* resultado global e domínios nos momentos que partilham os critérios do último
  (círculo = fim de período, quadrado = momento guardado); sem valor há uma lacuna, nunca um zero; os
  momentos que ficam de fora dizem-se; com menos de dois pontos não há gráfico, há uma frase. Tabela
  acessível com os mesmos números;
- *não é diagnóstico:* uma descida ou um nível negativo são dois números; não se procura persistência
  (é da D4) e não se sugere causa.

**Privacidade:** só as células deste aluno saem da turma; não viaja nenhum nome de colega nem a
contagem de colegas com resultado (que a página da turma mostra ao professor da turma). Mesmas regras
de acesso (`view` da turma; a matrícula tem de ser da turma do URL).

**Desempenho:** o número de queries da página é o mesmo com 6 ou 30 alunos.

**Testes:** `StudentYearTest` (serviço e página), `YearReading.test.ts`.

## D3 — Pontos fortes e dificuldades da turma

**Onde:** segunda secção da página «Análise da Avaliação» (`classes/{class}/analise-avaliacao`), abaixo
da comparação, com ligação interna no topo. Query `momento` (chave `period:<ulid>` / `moment:<ulid>`),
validada como `de`/`para`; as duas secções partilham o URL e cada uma conserva o que a outra mostra.
Pro nos mesmos três níveis da D1 (rota `module:advanced_analytics`, controlador, serviço).

**`BuildClassStrengths`** lê UM ponto da linha temporal — não precisa de um segundo momento — com a
escala e os critérios desse momento:
- *Linha entre positivo e negativo:* a do próprio momento (`band.is_negative`). Um momento guardado antes
  de a escala viajar com ele, ou uma escala sem níveis, não tem linha: não se contam alunos abaixo do
  nível positivo, e a página diz porquê (nunca se empresta a linha de hoje).
- *Contagens com denominador, sempre:* «8 de 27 alunos». Por domínio: média (a mesma soma-e-divisão da
  Estatística; teste de paridade com `period_series`), alunos com valor, alunos abaixo do nível positivo
  (n, total e proporção) e cobertura (`none` / `few` (<5) / `incomplete` / `complete`, com a cobertura
  parcial contada). Um domínio sem resultados é listado, não omitido.
- *Mais alta e mais baixa:* só com dois ou mais domínios com média; **num empate ninguém é destacado** e o
  empate é dito (empate, todos iguais, ou um só domínio → nada a destacar). Cada destaque diz o outro
  extremo («a mais baixa é …») para a afirmação assentar nos números mostrados.
- *Alunos com resultado abaixo do nível positivo em dois ou mais domínios:* distribuição (nenhum / um /
  dois ou mais, sobre os alunos com valor em pelo menos um domínio) e lista nominal só desses alunos, com
  os domínios e valores que a sustentam.
- *Pontos fortes e resultados a observar:* descrições dos números ao lado, cada uma com evidência
  (`{domain, count, of}`): média mais alta; domínios sem nenhum aluno abaixo da linha; média mais baixa;
  maior proporção abaixo da linha (comparada por produto cruzado, única, entre ≥2 domínios); alunos em
  dois ou mais domínios; cobertura (sem resultados / poucos alunos / parcial / incompleta). O que os
  dados não sustentam não se produz.
- *Não é diagnóstico nem recomendação:* «abaixo do nível positivo» descreve uma nota; nenhuma causa,
  previsão ou medida é sugerida (há um teste sobre as palavras do payload).

**Privacidade:** os únicos nomes que saem são os da lista dos alunos em dois ou mais domínios (e só para
quem pode `view` a turma); sem ids numéricos nem texto livre. **Desempenho:** aritmética sobre a linha
temporal em memória; o custo da página não cresce com a turma. O Base não muda (Estatística e restantes
páginas intactas; a página da análise devolve 403 sem estes dados).

**Testes:** `ClassStrengthsTest` (real + sintética), `StrengthsSection.test.ts`, `Show.test.ts`.

## D4 — Tendências e resultados abaixo do nível positivo persistentes

**Onde:** terceira secção da página «Análise da Avaliação» (turma, domínios e cada aluno) e um bloco novo
dentro de «Ao longo do ano» na «Evolução do Aluno» (prop `yearReading.trends`, só Pro). Sem rotas novas:
o Pro continua nos mesmos três níveis (rota `module:advanced_analytics`, controlador, serviços).

**Duas perguntas, duas regras, nunca misturadas** (`TrajectoryReading`, função pura):
- **Tendência — pelo menos 3 momentos** comparáveis com valor. Os passos entre momentos seguidos são a
  regra de movimento que já existe (`BuildResultsProgression::movement()`: qualquer alteração na casa
  decimal mostrada, sem tolerância escolhida à parte). Todos subiram → *progressão consistente*; todos
  desceram → *regressão consistente*; todos iguais → *estável*; qualquer outra coisa (subidas e descidas,
  ou uma pausa pelo meio) → *evolução variável*. Com menos de 3 valores é «sem momentos suficientes»: dois
  pontos são uma comparação, não uma tendência. A regra é estrita de propósito (uma pausa não é
  «progressão consistente»; 70,0 → 70,2 → 69,9 é «variável») e os passos aparecem sempre.
- **Resultado abaixo do nível positivo persistente — 2 momentos.** Abaixo do nível positivo no momento
  MAIS RECENTE e no anterior (contando para trás enquanto cada um for negativo). Não é uma tendência, não
  é uma previsão e não é um diagnóstico: dá o nº de momentos seguidos, os valores e os momentos.
  - o momento mais recente tem de ter valor: sem valor, ou «continua» não se pode confirmar
    (`no_recent`, quando o último valor anterior estava abaixo da linha) ou não há nada a dizer
    (`no_value`/`insufficient`);
  - um momento sem valor ou deixado fora da linha **interrompe** a sequência: não se adivinha o que
    aconteceu no buraco;
  - uma banda que a escala não consegue posicionar é `unknown`, nunca «não negativo».

**A linha (`TimelineSeries`):** ancorada no momento mais recente com resultados; só entram os momentos
que, comprovadamente, têm os mesmos critérios (domínios e pesos) E a mesma escala que ele. Os outros ficam
de fora, com o motivo, no sítio onde estão (e interrompem uma sequência). Um momento sem resultados para
ninguém não é um momento da linha. Um aluno sem valor num momento tem uma **lacuna** — dita, nunca zero.

**A turma (`BuildClassTrends`)** lê com os mesmos alunos: a tendência da turma e de cada domínio é a da
média dos alunos com valor em TODOS os momentos da linha (a média de todos, com o seu total, aparece ao
lado). Contagens com denominador: alunos por tendência e «k de n com valor no momento mais recente» em
resultado abaixo do nível positivo persistente, global e por domínio. Lista nominal de todos os alunos
(só para quem pode `view` a turma), com filtro e o detalhe por domínio.

**O aluno (`BuildStudentYear`)** usa a mesma função: o resultado global e cada domínio, com valores,
tendência, passos, lacunas, momentos fora da linha e a sequência abaixo do nível positivo com os valores
e momentos que a sustentam. Turma e aluno não discordam (teste de paridade).

**Linguagem:** factual. Nenhum diagnóstico, previsão, causa ou recomendação (há testes sobre as palavras
do payload e as explicações dizem «não é um diagnóstico de dificuldades de aprendizagem»).

**Privacidade e desempenho:** sem ids numéricos nem texto livre; o aluno só recebe as suas células;
aritmética sobre a linha temporal em memória (o custo da página não cresce com a turma). Base intacto: a
fixture `student-base` não muda; a `student-pro` só acrescenta `yearReading.trends.*` (sem essa chave a
página Pro é igual à anterior — verificado).

**Testes:** `TrajectoryReadingTest`, `TimelineSeriesTest` (unitários); `ClassTrendsTest` (turma real com
série de quatro pontos e linhas temporais sintéticas); `StudentYearTest`; `TrendsSection.test.ts`,
`YearReading.test.ts`, `trajectories.test.ts`.

## D5 — Documento Pro da Análise da Avaliação

**Onde:** `GET classes/{class}/analise-avaliacao/documento` (pré-visualização, `assessment-analysis.document`)
e `.../documento/pdf` (`assessment-analysis.document.pdf`), com a ligação «Documento (imprimir ou PDF) →»
no cabeçalho da página da análise. Gerado na hora e **nunca guardado**; o PDF é streamed e não fica em
lado nenhum. Mesma infraestrutura documental das Fatias B e C: `PrintableDocument` + `DompdfPrinter` +
timbre da escola + rasto de auditoria só com contagens.

**Fiel por construção.** O documento é a estrutura que `BuildAnalysisDocument` compõe a partir dos
**mesmos três payloads** que a página mostra (`BuildAssessmentComparison`, `BuildClassStrengths`,
`BuildClassTrends`), pedidos com a mesma query (`de`, `para`, `momento`) e validados como na página. A
estrutura é uma lista de blocos simples (cabeçalho, parágrafo, chave/valor, lista, tabela) com o texto JÁ
ESCRITO (`DocumentFormat` diz os números como a página: «62,0%», «+8,5 p.p.», «8 de 27 alunos»): nem o Vue
da pré-visualização nem o Blade do PDF formatam, arredondam ou reescrevem nada. Os testes seguram isto de
três maneiras: célula a célula contra os payloads da página; a pré-visualização é exatamente a estrutura do
serviço; e o texto extraído do PDF contém, palavra a palavra, tudo o que a pré-visualização diz.

**Conteúdo:** identificação (turma, disciplina, ano letivo, escala, momentos comparados, momento analisado,
linha de tendências); **avisos** juntos no topo (cobertura, comparação que não se pode fazer e porquê,
momentos fora da linha, poucos alunos, falta de linha positivo/negativo); depois, por secção — comparação
entre momentos (turma, domínios, mudanças de nível), pontos fortes e dificuldades de um momento (domínios,
destaques com evidência, alunos abaixo do nível positivo em mais de um domínio) e tendências e resultados
persistentes (regras lado a lado, linha, turma e domínios) — com valores, contagens, denominadores e os
critérios; e, no fim, a nota de que descreve notas e momentos e não é diagnóstico, previsão nem
recomendação.

**Opções** (apresentação, lidas contra uma lista fechada, nunca alargam o que o professor pode ver):
`secoes` (`comparacao`, `pontos-fortes`, `tendencias`; nenhuma = todas) e `alunos` (`1`/`0`). **Os nomes
são opt-in:** por omissão o documento só traz contagens, domínios e tendências; com `alunos=1` acrescenta as
listas nominais (quem pode `view` a turma, como no ecrã). A página tem as opções e o PDF herda o que o ecrã
mostra.

**Pro, nos mesmos três níveis:** rotas com `module:advanced_analytics`; o controlador volta a perguntar ao
plano (uma organização suspensa passa o gate da rota num GET e não recebe uma leitura nova → 403); o serviço
recusa. Base, suspensa e override → 403 sem dados e sem rasto. Isolamento: outra organização → 404; colega
que não leciona a turma → 403.

**Auditoria** (`assessment_analysis.document.exported`, só no PDF): formato, secções, se incluiu nomes, os
momentos escolhidos e contagens (alunos, domínios, momentos comparáveis, destaques) — nunca um nome, um
valor ou um texto livre. Nenhum dos pedidos escreve nada da avaliação.

**Desempenho:** o custo (nº de queries) da pré-visualização e do PDF é o mesmo com 6 ou 30 alunos.

**Testes:** `AnalysisDocumentTest` (estrutura, paridade, PDF, Pro, autorização, auditoria, desempenho),
`Document.test.ts`, e o teste da ligação em `Show.test.ts`. A guarda de arquitetura da linha temporal passou
a exigir o gate do módulo nas três rotas.

## Comparação entre momentos consolidados (E08)

Uma página só de leitura, `evaluation-sheets/Compare` (rota `evaluation-sheets.compare`,
`classes/{class}/pauta-avaliacao/historico/comparar`), sem menu novo: liga-se a partir das
pautas guardadas (com pelo menos dois momentos em vigor), da Análise da Avaliação e do percurso
do aluno (vista individual). Serviço: `CompareAssessmentMoments`; controlador próprio, sem o motor
de cálculo.

**O que lê.** Só o conteúdo congelado dos momentos **em vigor** da turma — o estado `valid`, nunca
um momento substituído por uma retificação nem um anulado. Nomes, números, domínios, escala, níveis
e classificações são as cópias literais de cada momento; nada vem do estado de hoje (a única consulta
viva é o identificador da matrícula, para a ligação ao aluno). Um conteúdo que falha a verificação
de integridade fica de fora e é assinalado, nunca mostrado. A seleção é por ordem cronológica
(`reference_date`, depois `id`), no máximo 8 momentos (os mais recentes). A leitura é a **acumulada**
(por omissão) ou a **circunscrita ao período**; nas pautas usa-se a pauta dessa leitura.

**O que mostra.** Turma: alunos avaliados, média global, distribuição por nível (quando a escala
congelada o permite), classificações positivas e negativas e, por domínio, a média em cada momento.
Alunos: o resultado global (valor, nível e classificação decidida) em cada momento e, na vista
individual, também por domínio. Os valores têm uma casa decimal (meio para cima, aritmética decimal)
e a variação é em pontos percentuais entre momentos consecutivos.

**Intercalares.** A fotografia intercalar guarda resultados por aluno, por isso entra também na vista
individual: o valor da leitura escolhida, o nível global (só na leitura acumulada, que é a que o
nível da fotografia descreve) e a média por domínio. Não traz classificação decidida comparável (fica
sem ela) e, na leitura circunscrita ao período, não tem distribuição por nível. Uma fotografia sem
alunos fica «sem dados individuais». As classificações positivas e negativas vêm do `success` da
fotografia a partir da v3 (a v1 e a v2 contam outra coisa).

**Comparabilidade.** Entre cada par de momentos consecutivos compara-se (`BasisFactors`, o mesmo código
que regista o que mudou numa retificação): versão do perfil, escala, arredondamento, tratamento de
ausências, modos de cálculo, pesos dos períodos, conjunto de domínios e ponderações. Com algum fator
diferente o par é «não diretamente comparável», com a lista dos fatores; sem fundamentação registada
(momentos restaurados ou antigos) a comparabilidade é «desconhecida». Nos dois casos os valores
aparecem lado a lado e **não se calcula variação nem tendência**. Os domínios emparelham-se pelo
identificador congelado; um domínio que só existe num momento aparece só nesse.

**Limites.** A versão do motor de cálculo (`engine_version`) não conta como fator. A comparação não
pondera os alunos que entram ou saem da turma entre momentos: um aluno que só consta de um deles
mostra «—» no outro e não tem variação.

## D6 — Validação e fecho (0.177.0)

**Âmbito:** só validação, documentação, ajuda contextual, CHANGELOG e versão. Nenhuma funcionalidade nova;
o motor de cálculo e o plano Base não mudam. Sem migrations; o backup não muda.

### O que a validação afirma, com o conjunto (`FatiaDValidationTest`)

| Ponto | O que se prova |
|---|---|
| Comparação entre períodos e momentos guardados | O mesmo número é o mesmo na análise, no documento, na Estatística e na Pauta (CSV de hoje); um momento guardado diz na análise o que o seu próprio CSV diz. |
| Evolução individual | O aluno, a comparação da turma e as tendências concordam sobre o mesmo aluno (a mesma função). |
| Pontos fortes e tendências | Cobertos nas etapas (D3, D4), incluindo cada regra com linhas temporais sintéticas, e re-exercitados sobre dados históricos. |
| Documentos | Paridade célula a célula com os payloads da página; o texto do PDF é o da pré-visualização (D5). |
| Acesso Pro | Matriz: análise, documento, PDF e página do aluno × Pro, Base, assinatura suspensa, módulo desligado, outra organização (404), colega que não leciona (403), convidado (login). Falha fechada em todas, sem dados, sem PDF e sem rasto de auditoria. |
| O Base não se mexe | **Os dados:** abrir todas as superfícies Pro não altera uma única linha de nenhuma tabela de dados (impressão digital por tabela, excluindo só máquina e rasto). **As respostas:** o Base abre, imprime e exporta o que sempre abriu, sem rasto da camada Pro, e `BaseSurfacesUnchangedTest` compara 22 superfícies do Base (Resultados, Estatística, Quadro Síntese, Pauta, Histórico, pauta guardada, grelha documental e o texto do PDF, CSV de hoje e de um momento guardado, Evolução do Aluno, painel) com um sha256 por superfície **capturado com o código anterior à Fatia D** (a `main` na 0.175.0, `5a550693`) sobre os mesmos dados, depois de normalizar só o que varia sem o conteúdo mudar (ULIDs, ids numéricos, datas e a versão): idênticas. O teste prova que sabe falhar e diz QUAL superfície mudou. |
| Dados históricos | Fotografias sem escala e sem pesos, de âmbito acumulado ou com selo partido; turma sem perfil; turma sem períodos; aluno que saiu; aluno sem resultados; só o 1.º período com dados. Cada leitura corre, e diz o que não pode dizer. |
| Desempenho | O nº de queries de cada superfície é o mesmo com 6, 30 e 60 alunos. |

**Regressão das medidas em lote** (`BulkStatusModuleGateTest`): com o módulo `interventions` desligado (override) ou
a assinatura suspensa, `interventions.bulk-status` devolve 403 e nenhum estado nem evento de auditoria muda; a
página mostra «módulo não incluído» (override) ou fica só de leitura (suspensa); reativar devolve o lote.

### Desempenho medido (SQLite em memória, máquina de desenvolvimento; ordem de grandeza)

Queries constantes com o tamanho da turma; o tempo cresce de forma aproximadamente linear.

| Superfície | Queries | 6 alunos | 30 | 60 | 120 |
|---|---|---|---|---|---|
| Análise da Avaliação | 76 | 51 ms | 108 ms | 638 ms | 1,3 s |
| Documento (pré-visualização, com nomes) | 79 | 50 ms | 398 ms | 600 ms | 1,1 s |
| Documento em PDF (com nomes) | 78 | 425 ms | 2,0 s | 2,9 s | 5,1 s |
| Página do aluno (Pro) | 167–168 | 103 ms | 785 ms | 1,2 s | 2,2 s |
| Estatística (Base, referência) | 80 | 54 ms | 394 ms | 616 ms | 1,1 s |

A análise custa o que a Estatística custa. A **página do aluno em Pro** acrescenta ao Base uma leitura da turma
inteira (+73 queries constantes e ≈ +140 ms com 60 alunos: 94 → 167 queries, 141 → 281 ms) porque a secção «Ao
longo do ano» e as tendências assentam na linha temporal da turma; aceitável, e o ponto a otimizar primeiro se
algum dia pesar.

### Limites conhecidos

- Em produção só o 1.º período tem resultados hoje; a comparação precisa de dois momentos com resultados e as
  tendências de três momentos comparáveis.
- Um período é «calculado com os dados de hoje»; só um momento guardado é imutável. As leituras dizem qual é qual.
- Fotografias anteriores à escala viajar (0.174/0.175) só comparam percentagens, não níveis, e não têm linha
  positivo/negativo.
- A tendência é estrita (uma pausa entre subidas é «evolução variável») e usa a regra de movimento que a
  aplicação já tinha (qualquer alteração na casa decimal mostrada); não há tolerância escolhida à parte.
- A impressão do browser com selo e numeração em todas as folhas é só Chromium recente; o PDF do servidor é o
  caminho fiável.
- Não há texto comercial novo (landing, comparação de planos) nesta fatia: fica por decidir com o produto.

### Fora desta fatia

Qualquer interpretação além de contar e ordenar números (causas, previsões, recomendações automáticas); a
exportação das análises em folha de cálculo; a otimização da página do aluno em Pro.
