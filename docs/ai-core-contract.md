# Contrato do AI Core

> Para quem constrói experiências de IA (Assistente do Centro de Ajuda, Assistente
> Pedagógico) sobre a infraestrutura da branch `feat/ai-core`.
>
> Decisões e porquês: [ADR-0007](adr/0007-ai-core-one-gateway-one-policy.md).
> A regra que continua a valer acima de tudo: [ADR-0006](adr/0006-ai-rewrites-text-it-is-never-the-source.md)
> — **a IA reescreve e comenta texto; nunca é fonte de facto.**

## 1. A única porta

Existe **um** ponto de saída da aplicação para um motor de IA:

```php
App\Services\Ai\Gateway\AiGateway::ask(AiAsk $ask, User $user): AiAnswer
```

Nenhuma funcionalidade nova deve resolver um provider, ler uma credencial,
verificar um plano, contar nada, aplicar rate limiting ou escrever auditoria de
utilização. O gateway faz tudo isso, por esta ordem:

| # | Passo | Falha com |
|---|---|---|
| 1 | Entitlement da capability | `AiUnavailable` (`reason() === 'plan'`) |
| 2 | Existe motor configurado | `AiUnavailable` (`reason() === 'provider'`) |
| 3 | Rate limit por utilizador e por organização (por minuto) | `AiQuotaExceeded` |
| 4 | Quota mensal de tokens do utilizador, por utilizador/dia e por organização/mês | `AiQuotaExceeded` |
| 5 | Verificação de privacidade do payload | `RuntimeException` (bug, não estado) |
| 6 | Chamada ao provider | `AiRequestFailed` |
| 7 | Registo em `ai_usage_events` | — |

Todas as recusas ficam registadas antes de a exceção subir.

## 2. Request DTO — `AiAsk`

```php
new AiAsk(
    useCase: AiUseCase::HelpAnswer,          // obrigatório; determina a capability
    instruction: HelpAssistantPrompt::text(), // TEXTO DA APLICAÇÃO. Nunca texto do utilizador.
    content: $sanitizer->sanitise($question), // SanitisedPayload, não string
    promptVersion: HelpAssistantPrompt::VERSION,
    temperature: 0.2,                          // opcional
);
```

Três coisas que o tipo obriga:

- **`content` não aceita `string`.** Só aceita `App\Support\Privacy\SanitisedPayload`,
  cujo **construtor é privado** e cuja classe é **final** — `new SanitisedPayload(...)`
  é erro fatal em qualquer sítio. A única fábrica, `producedBy()`, está marcada
  `@internal`, exige um `AiPayloadSanitizer` como argumento, e
  `PayloadProvenanceTest` falha se aparecer um segundo chamador em `app/`. Não é
  possível esquecer de sanitizar; é possível fazê-lo de propósito, e isso partirá
  um teste.
- **`instruction` e `content` nunca são concatenados**, em lado nenhum, até ao
  fio. Texto guardado que pareça uma ordem chega como conteúdo.
- **`promptVersion` é obrigatório.** Qualquer alteração ao texto da instrução
  exige uma versão nova, para que uma linha de auditoria antiga continue
  interpretável. Convenção estabelecida por `WritingPrompt::VERSION`.

### Construir o conteúdo — a ordem é obrigatória

```
allowlist  →  pseudonimizar  →  serializar  →  sanitizar
```

**Para contexto pedagógico (ou qualquer coisa com estrutura), usa `AiContext`.**

```php
$payload = AiContext::about(Pseudonyms::of($roster))   // ou ::withoutPeople()
    ->add('Domínio', $domain->name)
    ->add('Finalidade', $purpose->label())
    ->add('Padrão factual', $pattern)
    ->addList('Estratégia anterior', $strategyNames)
    ->add('Objetivo do professor', $objective)          // texto livre, delimitado
    ->toPayload($sanitizer);
```

Porque é que isto não é opcional:

- **`add()` recusa tudo o que não seja `string|int|float|null`.** Um modelo
  Eloquent, um array, um booleano — todos rebentam com `InvalidArgumentException`.
  Isto é uma guarda em runtime e **não** a união de tipos do parâmetro, porque
  `Eloquent\Model::__toString()` devolve `toJson()`: um parâmetro tipado
  `string` **aceita** um registo inteiro por coerção, e `declare(strict_types=1)`
  não salva (o modo estrito é decidido pelo ficheiro *chamador*). Não existe
  forma de despejar uma linha da base de dados num prompt.
- **Cada valor é pseudonimizado no `add()`**, enquanto ainda é um escalar isolado
  com significado conhecido — não depois de virar parágrafo.
- **Só depois é que se serializa**, e o sanitizador corre por cima como
  **segunda** barreira.

Para prosa que genuinamente não tem estrutura (uma pergunta que um professor
escreveu, uma secção que um compositor gerou):

```php
$payload = $sanitizer->sanitise($text, names: ['Maria Silva Costa', 'João Pereira']);
```

`sanitiseFields()` continua a existir como atalho e **delega no `AiContext`**, por
isso ganha a mesma ordem.

### O que o sanitizador tira, e o que não consegue ver

Sai por omissão: nomes da pauta (→ `Aluno A`, `Aluno B`), emails, telefones,
códigos postais, URLs, `n.º NN`, ULIDs/UUIDs e qualquer corrida de 6+ algarismos.
Fica: percentagens, classificações, contagens, períodos — a substância
pedagógica, sem a qual não há pergunta que valha a pena fazer.

> **O sanitizador é defesa adicional, não a única barreira.** São expressões
> regulares à procura de formas que conhecem, e são cegas a tudo o resto: um nome
> de rua, um irmão, «o pai da Rita». Um pipeline cuja única barreira é
> pattern matching sobre prosa deixa passar exatamente os dados pessoais para os
> quais ninguém escreveu um padrão. A minimização tem de acontecer onde ainda se
> vê o que um valor **é** — ou seja, no `AiContext`.

**É pseudonimização, não anonimização.** `AiAnswer` já vem com os nomes repostos;
o que o sanitizador removeu não volta, e não deve voltar.

### Texto livre do professor — `FreeTextGuard`

Texto escrito à mão pelo professor (a pergunta ao assistente de ajuda, o objetivo
na sugestão de estratégias, uma secção de relatório, a descrição de uma
ocorrência) passa por **uma só** classe, `App\Support\Privacy\FreeTextGuard`,
antes de chegar ao `AiContext`/`AiPayloadSanitizer`:

1. **Nomes conhecidos** — os `Pseudonyms` da lista do fluxo (turma, relatório).
2. **Nomes que a aplicação não conhece** — primeiros nomes de
   `resources/privacy/common-given-names-pt.php` (também em minúsculas, exceto os
   que são palavras vulgares: «Clara», «Sara», «César»…) e apelidos comuns de
   `resources/privacy/common-surnames-pt.php` (só com maiúscula), que não sejam de
   alunos da lista. Onde nada volta (ajuda, estratégias) → `[nome removido]`, e
   também qualquer palavra com maiúscula a meio de uma frase que não esteja em
   `resources/privacy/ordinary-capitalised-pt.php` (disciplinas, meses, ecrãs e
   ferramentas do produto) nem seja sigla — um apelido isolado, um colega, uma
   rua. Onde o texto volta ao professor (relatórios, ocorrências) → marcador
   `[[F…]]` reposto na sugestão, e também qualquer palavra com maiúscula a meio de
   uma frase; o `RewriteGuard` recusa a resposta se um marcador não voltar
   intacto.
3. **Categorias especiais — falha fechada.** Se o texto contiver um termo de
   `resources/privacy/sensitive-terms-pt.php` (saúde, diagnóstico, medicação,
   acompanhamento clínico, NEE, proteção social, contexto familiar, religião,
   etnia, orientação sexual…, e formulações de saúde e de família sem o termo
   clínico: «sofre de», «aparelho auditivo», «passa fome», «a ser seguida»,
   «sinalizado»…) **ou a designação de qualquer medida que o `MeasureDisclosure`
   retira** («apoio psicopedagógico», «tempo suplementar», «adaptações curriculares
   significativas», «medidas adicionais»…) o pedido **não é enviado**: lança
   `SensitiveFreeTextRefused`, que o controlador mostra no campo. Não passa pelo
   gateway, por isso não consome quota. O termo aparece só no ecrã do professor,
   nunca em logs, auditoria ou mensagem de exceção.

A lista de categorias especiais aplica-se **só** a texto livre. O contexto
estruturado tem a sua regra, que é mais forte porque não depende de palavras: ver
«Medidas e intervenções: generalizar ou excluir» abaixo. Um rótulo escrito pelo
professor que entra num contexto estruturado (o nome de um domínio) obedece a
`DomainLabels` (ver «Nomes de domínio» abaixo): designação normalizada ou
referência neutra «Domínio N».
Na sugestão de estratégias, o título e o objetivo das intervenções anteriores
**não** são enviados — só famílias genéricas dos tipos (deduplicadas). Uma
estratégia excluída não deixa rasto no pedido: nem contagem, nem frase.

**Nomes curtos.** `Pseudonyms` mapeia toda a parte do nome com 2 ou mais letras
que não seja uma partícula (`de, da, do, dos, das, e, d', del, van, von, di, du,
la, le`), com correspondência exata (maiúsculas, palavra inteira): «Ana» casa com
«Ana», não com «ana» nem com «Anabela». Compromisso conhecido: uma palavra comum
igual a um apelido curto e escrita com maiúscula («Luz») é substituída, e reposta
no regresso.

**O que continua a não ser visto, e o que mudou na 0.293.0:** um apelido isolado
deixou de passar nos fluxos em que nada volta (apelidos comuns e palavras com
maiúscula desconhecidas saem); continua a passar um apelido raro escrito em
minúsculas, um nome fora das listas escrito de forma incomum (alcunha, apelido
que é também palavra comum, como «Costa» ou «Pinto», que ficam de fora das listas
para não estragar a prosa), e uma situação sensível descrita sem nenhum dos
termos da lista. O texto livre continua a ser a fronteira mais fraca: falha
fechada onde há termo, nunca garantia onde não há.

### Medidas e intervenções: generalizar ou excluir

> Decisão do proprietário (2026-12-17): a proteção da informação sensível resulta
> da arquitetura, não das decisões do professor em cada pedido.

**A designação de uma medida é informação sobre o aluno.** «Apoio
psicopedagógico», «Adaptação curricular significativa», «Tempo suplementar»,
«Instrumentos de apoio à classificação — dislexia e perturbação da linguagem»:
são textos da aplicação e não texto livre, mas dizem a quem os lê que a criança
tem uma necessidade — e isso é dado de saúde ou de educação especial. Por isso
nenhum contexto de IA lê o nome de uma medida da própria medida. Quem decide é
`App\Support\Privacy\MeasureDisclosure`, com **duas saídas, escritas à mão para
cada item de cada catálogo** (tipos de intervenção, medidas legais, adaptações da
avaliação, tipos de registo):

| Saída | Significa |
|---|---|
| um rótulo | **generalizar**: uma de cinco famílias — «Apoio pedagógico», «Apoio às competências de língua», «Apoio ao estudo e à organização», «Diferenciação pedagógica», «Promoção de competências sociais». Só onde preserva a utilidade («este tipo de apoio já foi tentado») e não permite inferir saúde, deficiência, proteção ou contexto social |
| `null` | **excluir**: nada sai, nem uma palavra genérica, **nem a existência da medida**: sem linha, sem contagem, sem data, estado, domínio, eficácia ou revisões, e sem um total que a inclua |

Critério, linha a linha na classe: medidas **universais** (artigo 8.º) e
estratégias de ensino correntes generalizam-se; medidas **seletivas e adicionais**
(artigos 9.º e 10.º), as psicológicas e psicopedagógicas, **todas** as adaptações
do processo de avaliação, a regulação da atenção e do comportamento, a
integração na turma e «Outro» excluem-se. O mais restritivo de um conjunto vence:
uma intervenção com um tipo corrente mas **enquadrada num nível seletivo ou
adicional**, com qualquer medida legal que não seja universal, ligada a um
acompanhamento, ou enquadrada legalmente sem se saber como, é excluída. Um código
desconhecido é excluído (falha fechada). A contagem de registos «Apoio» e
«Contacto» também sai, e o total de registos passa a ser o do que se nomeia.

Os alunos com necessidades educativas **continuam nas análises pedagógicas**: os
resultados, as menções, a evolução e a cobertura seguem como para qualquer
aluno; sai o que revela a necessidade, não o aluno. Minimização adicional: a data
de início de uma intervenção vai só com o mês.

**A exclusão vem antes de tudo o resto.** `MeasureDisclosure::authorisedInterventions()`
retira as intervenções excluídas **antes** de qualquer agregação, contagem,
ordenação relevante, limite de linhas, alerta, ponto positivo ou serialização. O
total («Intervenções registadas») e as «intervenções à espera de revisão» são
calculados só sobre as autorizadas, de modo que não se recuperam por diferença; o
limite de linhas (`FollowupContext::MAX_INTERVENTION_ROWS`) escolhe entre as
autorizadas, pelo que uma excluída nunca ocupa o lugar de uma autorizada. Um
aluno só com medidas excluídas produz o **mesmo pedido** que um aluno sem
nenhuma (e, na sugestão, o campo diz «Nenhuma estratégia anterior registada neste
domínio.», o mesmo texto do caso sem estratégias).

**As frases factuais da síntese são feitas para o motor.** A síntese não recebe
as frases do painel (`for()`), recebe as de `BuildStudentFactualAlerts::forAi()` e
`BuildStudentStrengths::forAi()`: a frase de revisão pendente conta só as
autorizadas, o ponto positivo «uma intervenção regista evolução favorável» não
leva título nem designação e só existe se uma intervenção **autorizada** o
justificar (se só uma excluída for favorável, o ponto sai por inteiro), e o alerta
dos domínios sem registos não conta os registos «Apoio» e «Contacto». O painel, o
PDF e o Word continuam a mostrar tudo ao professor. Os prompts não dizem ao motor
que algo foi omitido: uma instrução do género seria, ela própria, informação.

**Medidas de turma e ocorrências disciplinares.** Uma medida de turma alcança todos
os alunos, mas a que é excluída continua excluída em todos os contextos individuais:
a classificação é pelos códigos, não pelo alvo. A contagem de ocorrências
disciplinares e a gravidade máxima **não** são enviadas aos contextos de IA
genéricos (síntese, alertas e pontos positivos) enquanto não houver fundamento
específico aprovado (`MeasureDisclosure::EVIDENCE_KINDS`). A única exceção prevista era o
`EvidenceDescriptionRewrite`, que receberia o rascunho de uma ocorrência escrito
pelo professor, a pedido, passado por `FreeTextGuard`; está fechado no código
(`AiUseCase::exclusion()`, §5c) e não envia nada;
o painel e o que o professor consulta não mudam. A auditoria da sugestão de
estratégias já não regista nenhuma contagem de estratégias excluídas.

**Secções de relatório com contagens e rótulos de medidas ou de registos.**
`class_records`, `records_summary` e `records_distribution` compõem a repartição dos
registos por tipo (com ocorrências disciplinares, apoio e contacto): também
ficam não reescrevíveis. `interventions_summary`
e `student_records` contam e nomeiam intervenções, incluindo as excluídas, e o
texto composto não as separa de forma fiável: a reescrita por IA está desligada
nessas secções (`SectionCatalogue::NOT_REWRITABLE`); a edição manual é
integral. O texto que o professor escreve noutras secções é dele e passa por
`FreeTextGuard`, com os limites acima.

**Nomes de domínio.** O nome de um domínio é escrito pelo professor (nasce no perfil
de avaliação) e não há marca que distinga uma designação normalizada de uma livre.
A regra é uma só, em `App\Support\Privacy\DomainLabels`, usada por todos os
contextos que enviam nomes de domínio (síntese, frases factuais, sugestão,
análise de turma, análise de resultados): uma designação da lista normalizada
(comparada sem maiúsculas nem acentos) segue como está; qualquer outra segue como
«Domínio 1», «Domínio 2», … pela ordem em que os domínios são listados no pedido,
igual para qualquer nome excluído (nada diz que houve exclusão) e igual em todas as
frases do mesmo pedido, e as listas de domínios seguem a ordem do identificador do
domínio e não a ordem alfabética do painel (a posição de um nome oculto não diz
nada). A substituição «domínio sem designação enviada» deixou de
existir. A aplicação, o painel e os documentos mostram sempre o nome real.
Na **reescrita de relatórios**, que envia texto e não campos, a mesma regra
aplica-se assim: cada nome de domínio da organização que não seja designação
normalizada, e que apareça na secção, segue como marcador (como um número ou um
nome desconhecido) e volta exatamente como estava; dois nomes livres diferentes
dão o mesmo pedido.

**Nomes de disciplina.** A disciplina tem nome livre, escrito pela organização. A
regra é a dos domínios, em `App\Support\Privacy\SubjectLabels`: só uma designação
da lista das disciplinas do básico e do secundário segue (com a grafia da lista);
qualquer outra — incluindo as que descrevem um apoio ou uma condição, e a educação
religiosa — não segue, e o contexto fica sem a linha «Disciplina», igual para
qualquer nome excluído. Na reescrita de relatórios, um nome de disciplina fora da
lista segue como marcador.

**Mínimo de evidência das análises de turma.** A análise dos Resultados exige três
alunos com resultado no período (`ResultsAnalyst::MINIMUM_STUDENTS_WITH_RESULT`); a da
Estatística, que só envia valores agregados, exige cinco
(`ClassAnalysisContext::MINIMUM_STUDENTS_WITH_RESULT`), e cada média dela só segue com
cinco alunos por trás. Ambos verificados no serviço (`ClassAnalyst::hasEnoughEvidence`,
`ResultsAnalyst::hasEnoughEvidence`). Abaixo do mínimo nada é enviado.

**Secção «Comportamento e atitude» no relatório individual.** É um juízo sobre a
conduta de um aluno concreto, com a observação livre do professor: não é
reescrevível no relatório individual (`SectionCatalogue::NOT_REWRITABLE_IN`,
`isRewritableIn`), por decisão do responsável de 22/12/2026. No relatório de turma
descreve a turma e continua reescrevível. A decisão não se estende a outras secções.

**Mensagem de informação insuficiente.** Quando um portão de evidência recusa, a
mensagem é «A informação disponível para esta análise é insuficiente.» Nunca diz
que não há registos: podem existir registos e medidas, visíveis na página, que
nenhum contexto de IA pode conter nem contar.

**Secção «Alunos que requerem acompanhamento particular».** Compõe a nota livre do
professor sobre um aluno concreto, ligada ao nome: não é reescrevível
(`SectionCatalogue::NOT_REWRITABLE`), pela mesma razão que a cronologia dos
registos.

**Texto livre é a outra metade, e não está totalmente coberta.** Uma designação
escrita por um professor numa frase não se pode generalizar sem reescrever a
frase, por isso a designação inequívoca de cada item excluído é também termo do
`FreeTextGuard` — o pedido é recusado. As designações que são também vocabulário
pedagógico corrente (`ORDINARY_IN_FREE_TEXT`) **não** são recusadas em texto
livre, e o texto que um professor escreve de propósito para um assistente de
escrita é dele; nenhum contexto de texto livre é, por isso, livre de nomes de
medidas.

**Como se impõe, e o que falha:**

- `MeasureDisclosureTest` — um item novo de qualquer catálogo sem classificação
  **falha**; um rótulo fora do vocabulário fechado falha; percorre o catálogo
  inteiro, e todas as combinações de códigos e níveis, pelos contextos da síntese
  e das estratégias, e verifica que nenhuma designação sai;
- `AiReservedMeasuresEquivalenceTest` — o pedido final recebido pelo fornecedor
  fictício (instrução e contexto completos), nos dois percursos que falam de
  medidas, é **idêntico** com nenhuma, uma, várias, com revisão pendente, com
  eficácia favorável, com títulos livres sensíveis, em posições diferentes e acima
  do limite de linhas, dado o mesmo conteúdo autorizado; e a informação autorizada
  continua lá. `FollowupContextReservedMeasuresTest` prova, sem base de dados, que
  uma excluída não ocupa o lugar de uma autorizada sob o limite de linhas;
- `AiSensitiveInformationArchitectureTest` — falha se um contexto de IA
  (`app/Services/**/Ai/**`, `Reporting/Writing`, qualquer ficheiro que construa um
  `AiContext` ou um `AiAsk`) referenciar modelos, serviços ou colunas de Educação
  Especial, acompanhamento, objetivos, colaboração, perfil pedagógico, caderno ou
  medidas — incluindo os campos estruturados que as revelam (código da medida,
  nível, adaptação, motivo, objetivo); e se uma secção de relatório que compõe
  medidas, síntese de acompanhamento ou passagem de testemunho for reescrevível.

## 3. Response DTO — `AiAnswer`

```php
$answer->text;                  // já re-hidratado (nomes repostos). NÃO VALIDADO.
$answer->provider;              // 'gemini' | 'anthropic' | 'chat-completions' | 'fake'
$answer->model;
$answer->inputTokens;           // ?int — ausente fica ausente
$answer->outputTokens;          // ?int
$answer->totalTokens();         // ?int — null se qualquer um dos dois faltar
$answer->durationMilliseconds;  // ?int
```

> **`text` é conteúdo não confiável.** O gateway não valida a resposta e não
> tenta: o que é uma boa resposta só a funcionalidade que perguntou sabe.
> Relatórios tem `RewriteGuard` para a sua versão desta pergunta. **A branch de
> experiências tem de construir a sua** — não há guarda genérica escondida no
> gateway.

### Motores

| Driver | O que é | Precisa de |
|---|---|---|
| `gemini` | Gemini API (`GeminiProvider`) | chave, modelo |
| `anthropic` | Claude Messages API, SDK oficial (`AnthropicProvider`) | chave, modelo |
| `chat-completions` | qualquer motor compatível com `/chat/completions` | endpoint, chave, modelo |
| `fake` | simulado, nunca em produção | — |

O `anthropic` não envia parâmetros de amostragem (`temperature` é ignorada),
pede raciocínio adaptativo com esforço baixo só aos modelos que o aceitam e, nos
modelos que o suportam, ativa a retoma de recusas no próprio fornecedor —
`AiAnswer::model` é o modelo que respondeu.

### Lista de modelos

`AiModelCatalog` pergunta ao fornecedor que modelos oferece, com a credencial
guardada ou, na sua falta, a do ambiente. É só de leitura: não altera definições
e não passa pelo gateway, porque não envia conteúdo nem gasta tokens.

| Driver | De onde vem a lista | Ordem dentro da família |
|---|---|---|
| `anthropic` | `models->list()` do SDK | data de criação, depois versão |
| `gemini` | `GET {base_url}/models`, só os que suportam `generateContent`, chave no cabeçalho | versão no id (a API não dá data) |
| `chat-completions`, `fake` | não há lista: o nome é texto livre | — |

- O ecrã pede-a em `GET /admin/ai/models?provider=…[&refresh=1]`
  (`platform-admin`, 20 pedidos por minuto). Desenhar a página não chama nenhum
  fornecedor. Só a lista do fornecedor guardado é pedida sozinha; a de outro
  espera por um clique, porque o pedido lhe envia a credencial.
- Guardada em cache 6 horas; a chave de cache leva o fornecedor e um HMAC da
  credencial. Uma falha não é guardada.
- **Nenhum nome de modelo está escrito no código para decidir qual é o mais
  recente.** A família sai do id (`claude-sonnet-…` → `sonnet`,
  `gemini-…-flash-lite` → `flash-lite`). Ids com data ou revisão, `preview`,
  `exp`, `latest`, os descontinuados e os Gemini que não são de texto aparecem na
  lista mas nunca como «mais recente». Recomendado: o mais recente de `sonnet`
  (Anthropic) ou de `flash` (Gemini).
- **Ao guardar**, mudar ou ativar um modelo Anthropic/Gemini exige confirmação
  num catálogo atual da conta. Um identificador desconhecido é recusado com uma
  sugestão quando possível. Aceita-se o alias sem data de um id datado listado.
  Se a lista estiver indisponível, a última configuração mantém-se: continua
  possível desligar a IA ou editar outros limites sem alterar o par
  fornecedor/modelo. «Sonnet» só é o nome da família, não um identificador.
  Fornecedores sem uma lista padrão continuam a aceitar um nome manual.
- Um modelo sem entrada em `lapis.ai.prices` funciona na mesma; o custo fica
  desconhecido, nunca zero.

### Seleção automática do modelo

Dois modos, em Administração → IA: **manual** (a predefinição, também para uma
instalação já existente) e **automático**. Só com a Anthropic; o Gemini fica
manual, porque a sua lista não traz datas e a tabela não tem os seus preços.

`AiModelUpdater` corre em `ai:update-model` (diário, `withoutOverlapping`) e
quando o modo, o fornecedor ou «IA ativa» são guardados com o modo automático.
Nunca corre num pedido de IA. Não faz nada em modo manual, com a IA desativada,
com outro fornecedor ou sem credencial.

1. Pede a lista ao fornecedor, sem cache.
2. A política procura primeiro o Sonnet estável mais recente adequado, mantendo
   uma família diferente quando há configuração Claude reconhecida e deliberada.
   Exclui previews, versões datadas, descontinuadas e descidas de versão.
3. Escolhe o mais recente dos candidatos que respeitem **as duas tarifas**
   em `lapis.ai.prices` e que a aplicação conheça
   (`AnthropicProvider::ADAPTIVE_THINKING_MODELS`). Se nenhum puder ser adotado
   automaticamente, deixa o mais recente a aguardar decisão explícita com a
   razão, sem trocar o modelo. A aceitação consulta novamente o catálogo.
4. Antes de mudar (sozinho ou aceite), o identificador exato responde ao teste de
   capacidade (`AiCapabilityProbe`: registo fictício, instrução e parser reais),
   pelo `AiGateway`, sem organização nem utilizador; um fallback não conta como
   aprovação. O pedido corre fora da transação. Após o teste, só se grava se a
   configuração, a credencial e a escolha pendente continuarem as mesmas.
5. Qualquer falha mantém o modelo anterior e mostra a causa. Cada mudança fica
   na auditoria (`ai.model_updated`: de, para, origem). Antes de publicar
   alterações da IA, testar com uma credencial de conta não produtiva
   especificamente autorizada, sem alunos reais e sem mudar a produção.

Ao acrescentar um modelo novo a `lapis.ai.prices`, acrescentá-lo também à lista
do `AnthropicProvider`, ou a mudança automática continua a pedir validação.

## 4. Erros e estados

| Exceção | Significado para quem lê o ecrã | Métodos |
|---|---|---|
| `AiUnavailable` | «isto não está ligado» — clicar nunca vai ajudar | `publicMessage()`, `reason()`: `plan` \| `provider` |
| `AiQuotaExceeded` | «gastou o que tinha» — amanhã, ou no próximo mês | `publicMessage()`, `scope()`: `user_daily` \| `organization_monthly` \| `organization_pool_monthly` \| `user_pool_monthly` \| `user_monthly_tokens` |
| `AiRequestFailed` | «o motor não respondeu» — às vezes tentar outra vez ajuda, às vezes não | `publicMessage()`, `category()`, `isRetryable()`, `getMessage()` (só para log) |

`AiRequestFailed::category()`: `timeout`, `unauthorized`, `rate_limited`,
`refused`, `provider_error`, `unusable_answer`, `truncated_answer`,
`unparsable_answer`, `unreachable`.

Três dessas categorias merecem ser lidas com atenção, porque descrevem falhas
que parecem iguais no ecrã e não são a mesma coisa:

| Categoria | O que aconteceu | Quem a pode corrigir |
|---|---|---|
| `unusable_answer` | O motor recusou ou respondeu vazio — prompt bloqueado, candidato sem texto | Ninguém, a partir do ecrã |
| `truncated_answer` | O motor ficou **sem orçamento de saída** (`MAX_TOKENS`) antes de acabar | O **operador**, em Administração → IA |
| `unparsable_answer` | O motor respondeu inteiro e **a aplicação não conseguiu ler** a resposta | Quem escreve o prompt ou escolhe o modelo |

`truncated_answer` existe porque, nos modelos Gemini 2.5, `maxOutputTokens` é o
teto da resposta **mais o raciocínio interno**, e o raciocínio é gasto primeiro
— pelo que uma resposta longa pode voltar completamente vazia. Ver
`GeminiThinking` e `AiUseCase::minimumOutputTokens()`.

**Regras de apresentação, não negociáveis:**

- Mostrar `publicMessage()`. **Nunca** `getMessage()`, nunca `category()`, nunca
  um código de estado. A categoria só aparece na Administração da plataforma.
- Chamar `report($exception)` para `AiRequestFailed` — a razão técnica é útil no
  log e não carrega endpoint nem chave.
- Distinguir `plan` de `provider` no ecrã. São problemas de pessoas diferentes.
- **Não oferecer «Tentar novamente» quando `isRetryable()` é falso.** Passar a
  bandeira para o painel (`error.retryable`) e deixá-lo decidir. Um retry sobre
  uma causa determinista falha identicamente e custa mais um pedido à escola.
- **Nenhuma mensagem partilhada promete que «o texto atual foi preservado».**
  Só «Aperfeiçoar redação» tem texto por baixo para preservar, e é esse
  controlador que acrescenta a frase.

### Antes de desenhar o botão

```php
$gateway->isAvailable(AiCapability::HelpAssistant);        // bool
$gateway->unavailableReason(AiCapability::HelpAssistant);  // ?string
```

Slugs possíveis: `plan`, `off`, `credential_missing`, `model_missing`,
`endpoint_missing`, `unknown_driver`, `fake_in_production`, ou `null` quando está
disponível.

Isto decide o que é **desenhado**. O `ask()` volta a fazer todas as perguntas no
servidor — esconder um controlo é apresentação, não controlo de acesso
(CLAUDE.md §8.2).

## 5. Capabilities

**Uma capability por ÁREA DE PRODUTO, não uma por botão.** Uma escola compra
«IA na avaliação» ou não compra; não compra o botão de análise em Resultados
separadamente do que vier a existir ao lado dele no ano seguinte. A
granularidade fina — qual das funcionalidades de uma área foi uma chamada — é o
`AiUseCase`, que não custa nada comercialmente e é o que torna o contador
legível.

| `AiCapability` | chave | onde vive | Base | Pro | Inst. |
|---|---|---|---|---|---|
| `HelpAssistant` | `help_assistant` | Centro de Ajuda | ✅ | ✅ | ✅ |
| `PedagogicalAnalysis` | `ai_pedagogical_analysis` | Resultados › Estatística da turma | — | ✅ | ✅ |
| `Assessment` | `ai_assessment` | Resultados › Resultados do período | — | ✅ | ✅ |
| `Followup` | `ai_followup` | Evolução do Aluno | — | ✅ | ✅ |
| `Strategies` | `ai_strategies` | Evolução do Aluno › Estratégias | — | ✅ | ✅ |
| `Reports` | `ai_reports` | Relatórios › Secções | — | ✅ | ✅ |
| `Governance` | `ai_governance` | Administração institucional › IA | — | — | ✅ |
| `InstitutionalPool` | `ai_institutional_pool` | plafond da organização | — | — | ✅ |

A composição vem da **Matriz Mestre** e vive em `EntitlementsSeeder`, não aqui.
`AiEntitlementMatrixTest` afirma-a célula a célula, escrita à mão de propósito:
um teste que lesse o seeder passaria a dizer o que quer que o seeder dissesse.

**As duas últimas não chegam a um motor** (`AiCapability::isMetered()` devolve
`false`). São entitlements sobre ADMINISTRAR IA: a primeira abre um ecrã de
consumo, a segunda decide se um plafond organizacional se aplica por cima dos
tetos por capability. Nenhuma tem quota, balde de rate limit nem linha em
`ai_usage_events`, e nenhum `AiUseCase` aponta para elas.

### `ai_assistance` — a chave histórica

Continua no catálogo e continua em Pro e Institucional. Controlava «Aperfeiçoar
redação» e o sugeridor de estratégias antes de qualquer um deles passar pelo
gateway; agora esses verificam `ai_reports` e `ai_strategies`, e
`AiCapability::legacyModuleKeys()` faz com que a chave antiga continue a
conceder as duas.

**Só alarga, nunca retira.** O gateway pergunta se ALGUMA das chaves de
`moduleKeys()` é permitida, por isso uma organização que tenha a chave nova não
é afetada pelo que a antiga diga. Uma organização que tenha só a antiga —
através de um override, um piloto, uma exceção negociada — continua a funcionar
exatamente como funcionava, que é a propriedade de segurança de toda a migração.
`AiGatewayTest::the_legacy_ai_assistance_key_grants_exactly_what_it_used_to_gate`
prova isso, e prova também que a chave antiga **não** alargou para as
capabilities que nunca controlou.

### Use case → capability

`AiUseCase` determina a capability — não se passam as duas:

| `AiUseCase` | capability |
|---|---|
| `HelpAnswer` | `help_assistant` |
| `HelpArticleSuggestion` | `help_assistant` |
| `PedagogicalAnalysis` | `ai_pedagogical_analysis` |
| `AssessmentAnalysis` | `ai_assessment` |
| `FollowupSynthesis` | `ai_followup` |
| `IndividualResultsAnalysis` | `ai_followup` |
| `PedagogicalStrategySuggestion` | `ai_strategies` |
| `ReportSectionRewrite` | `ai_reports` |
| `EvidenceDescriptionRewrite` | `ai_reports` |
| `AdminConnectionTest` | nenhuma (só `platform-admin`) |
| `AdminCapabilityProbe` | nenhuma (só `platform-admin`) |

Falta um caso de uso? Acrescentar uma `case` ao enum e mapeá-la. **Não** passar
uma string.

## 5a. O que cada capacidade envia

A regra comum: **só chega ao motor o que um `AiContext` nomeou campo a campo**,
com nomes de alunos substituídos por «Aluno A», e **nada que revele uma
necessidade, uma condição de saúde ou um contexto familiar** — nem em texto livre
(recusa), nem em campos estruturados (generalização ou exclusão, ver §2). Esta
tabela é a referência do que cada uma envia **desde a 0.293.0**. As linhas de
`FollowupSynthesis` e `EvidenceDescriptionRewrite` descrevem o contexto que o
código monta, mas **ambas estão fechadas no código** (§5c): hoje não chega nada
delas a um motor.

| `AiUseCase` | O que sai | O que não sai |
|---|---|---|
| `HelpAnswer` | a pergunta (passou por `FreeTextGuard`: nomes, apelidos e palavras desconhecidas com maiúscula → `[nome removido]`; categoria especial → recusada) e até 3 artigos do Centro de Ajuda | nada sobre alunos, turmas ou medidas |
| `PedagogicalAnalysis` | **só valores agregados da turma** (`ClassAnalysisContext`): disciplina por `SubjectLabels`, ano, «Período N», tipo e tamanho da escala, níveis por menção habitual ou «Nível N», médias, distribuição, evolução e valores por domínio («Domínio N»). Mínimo de 5 alunos com resultado; um domínio ou a evolução só com 5 resultados. Se uma contagem de um grupo (distribuição e sucesso, juntos; evolução; sucesso por domínio) — ou o seu complemento, ou a diferença entre os totais que descrevem os mesmos alunos — for 1 ou 2, nenhum número do grupo segue («não mostrada (há contagens pequenas)»), nem o nível mais frequente; uma contagem isolada pequena → «menos de 3»; duas contagens dos mesmos alunos nunca seguem a 1 ou 2 de distância — os totais (com resultado, turma, níveis, sucesso e comparáveis) são comparados entre si; o «sem resultado» só segue para a turma, **nunca por domínio**; uma cobertura parcial de 1 ou 2 é omitida quando um domínio sem valores a fixaria; cada média com 5 alunos por trás; valores 0–100 à unidade, **exceto o sucesso por domínio**, que segue sempre num de quatro escalões («menos de 25%», «25 a 49%», «50 a 74%», «75% ou mais») e o «25 a 49%» não segue quando, com 5 alunos com resultado e «menos de 3» sem resultado, fixaria quantos são estes | qualquer linha por aluno, mínimos e máximos individuais, nome da turma, da escola, do período ou da escala, datas, identificadores, qualquer indicação de medida, adaptação ou perfil |
| `AssessmentAnalysis` | resultados do período, por domínio e instrumento, pseudonimizados | idem |
| `FollowupSynthesis` | disciplina, ano, período, resultados e evolução, resultados por domínio (nome do domínio filtrado), autoavaliação (direção, nunca a diferença), contagem de registos **só dos tipos que se podem nomear** (sem «Apoio» nem «Contacto») e o seu total, e, por intervenção **autorizada** (as excluídas não existem para o pedido, nem nos totais), a **família genérica** do tipo, domínio, estado, **mês** de início, eficácia registada e nº de revisões; as frases factuais construídas para o motor (`forAi()`), sem título de intervenção | descrição de registos, título, objetivo, motivo ou notas de uma intervenção, a designação de qualquer medida, o nível legal, as adaptações da avaliação, objetivos, acompanhamento, colaboração, perfil pedagógico, caderno |
| `IndividualResultsAnalysis` | factos numerados sobre os resultados **de um aluno** (`BuildResultsEvidence`): disciplina e ano normalizados, «Momento N», «Domínio N» ou designação habitual, «Aprendizagem N», «Elemento N» com o tipo de sistema, valores e variações já calculados e as limitações. Só a pedido do professor, a média da turma, com pelo menos 5 alunos com resultado nesse valor, arredondada e sem contagens | nome ou pseudónimo, turma, datas, títulos, texto das questões, rótulos escritos pela escola, registos, medidas, intervenções, autoavaliação, classificação, outros alunos |
| `PedagogicalStrategySuggestion` | domínio (filtrado), finalidade, uma frase factual, as **famílias genéricas** das estratégias já aplicadas (nada sobre as excluídas, nem que existem), e o objetivo do professor (texto livre protegido, ou recusado) | título e objetivo de estratégias anteriores, a designação do catálogo, o aluno |
| `ReportSectionRewrite` | o texto de uma secção rescrevível, com valores e nomes em marcadores e passada a `FreeTextGuard` (a designação de uma medida retirada recusa o pedido) | as secções de medidas, de síntese de acompanhamento e de passagem de testemunho nunca são rescrevíveis, nem `interventions_summary`, `student_records`, `class_records`, `records_summary` e `records_distribution`, que compõem contagens de medidas ou de registos por tipo, incluindo disciplinares, apoio e contacto (`SectionCatalogue::NOT_REWRITABLE`) |
| `EvidenceDescriptionRewrite` | a descrição de uma ocorrência, com nomes em marcadores e passada a `FreeTextGuard` | o resto do registo |
| `AdminConnectionTest`, `AdminCapabilityProbe` | texto fixo da aplicação e um registo sintético | dados reais |

## 5b. Quotas e plafond

Cinco tetos, e um pedido tem de passar por todos os que se apliquem:

| teto | janela | âmbito | onde se configura |
|---|---|---|---|
| rate limit | minuto | utilizador **e** organização | `lapis.ai.per_minute`, `…organization_per_minute` |
| **quota de tokens** | mês | o utilizador, em todas as organizações e capabilities | `plans.limits['ai_user_tokens']['monthly']` → `lapis.ai.user_monthly_tokens` |
| quota do utilizador | dia | por capability | `plans.limits['ai_quota'][cap]['user_daily']` → `lapis.ai.quotas` |
| quota da organização | mês | por capability | `…['organization_monthly']` → `lapis.ai.quotas` |
| **plafond** | mês | **todas as capabilities juntas** | `plans.limits['ai_pool']` → `lapis.ai.pool` |

**Os números em `config/` são tetos técnicos**, com uma variável de ambiente à
frente de cada um, e qualquer plano que nomeie a chave ganha precedência
automaticamente.

### Teto de um plano abaixo do global (`plan_ceilings`)

`config('lapis.ai.plan_ceilings')`, por chave de plano. Hoje: o Base tem 10
perguntas por utilizador e por dia ao assistente do Centro de Ajuda
(`LAPIS_AI_HELP_BASE_USER_DAILY`); o Pro e o Institucional ficam no global.

`AiQuota::limit()` resolve, por esta ordem:

1. `plans.limits['ai_quota'][capability][window]` da versão contratada;
2. senão, **o menor** entre o teto do plano e o valor global — o backoffice pode
   apertar um plano listado, nunca subi-lo;
3. um plano não listado fica com o valor global.

Segue a CHAVE do plano, por isso abrange quem já está em qualquer versão do
Base. Terminada a experiência Pro, a subscrição Base que lhe sucede traz o teto
do Base. Uma organização sem subscrição em vigor não tem chave de plano: só lhe
chega IA por concessão explícita, e aplica-se o valor global. Uma concessão ou
um override de módulo dá a capability, não muda o teto do plano.

### Quota mensal de tokens do utilizador

Soma de `input_tokens + output_tokens` das linhas faturáveis do utilizador no
mês de calendário, em todas as organizações e capabilities. Por omissão 500 000
(`LAPIS_AI_USER_MONTHLY_TOKENS`, ou o campo no backoffice, guardado em
`platform_settings.ai_quotas['ai_user_tokens']['monthly']`). A versão de plano
da organização onde o pedido é feito pode definir outro valor, que ganha. O
bloqueio regista `user_monthly_tokens`.

É verificada **antes** da chamada: a chamada que cruza o teto passa (e as que já
estiverem a decorrer também), e o mês pode fechar um pouco acima. O professor vê
a percentagem usada em Definições → Plano (`AiMonthlyAllowance`), sem tokens,
custos nem modelos.

### O que conta como tokens

Conta o que o fornecedor cobra, com ou sem resposta aproveitável:

- **Raciocínio** é saída. No Gemini vem à parte (`thoughtsTokenCount`) e é
  somado; no Claude já está em `output_tokens`; no formato `/chat/completions`
  já está em `completion_tokens`.
- **Falhas respondidas** (cortada, recusada, vazia, ilegível pela forma) levam a
  contagem na `AiRequestFailed` (`withUsage()`) e ficam registadas. Tempo
  esgotado, ligação falhada e erro HTTP não têm contagem: `null`, nunca zero.
- **Recusa do Claude antes de produzir saída** só é cobrada nas categorias
  `bio`, `frontier_llm` e `reasoning_extraction`; nas outras não se conta.
- **Reencaminhamento de uma recusa no servidor**: a tentativa recusada que seja
  cobrada é lida de `usage.iterations` e somada à que respondeu, na mesma linha
  e ao preço do modelo que respondeu.

**`null` é «sem teto», e `0` é «fechado».** Os dois são instruções reais e
diferentes — `0` é como se desliga uma funcionalidade sem mexer nos planos.

**O plafond só se aplica a quem tem `ai_institutional_pool`**, e está **inerte
por omissão**: ambos os valores em `config('lapis.ai.pool')` são `null`, porque
um plafond é uma figura contratual e um valor por omissão inventaria um para
todos os clientes institucionais de uma vez. «Preparado para» é o requisito;
«imposto» não é.

O backoffice guarda o plafond em `platform_settings.ai_quotas` sob a chave
reservada `ai_pool`, que o `AppServiceProvider` encaminha para `lapis.ai.pool`
em vez de `lapis.ai.quotas`. Nenhum módulo se chama `ai_pool` — a capability do
plafond é `ai_institutional_pool`, uma string diferente — e
`AiCapabilityCatalogTest` afirma que nunca se chamará.

Um pedido recusado **não consome quota** (`AiUsageEvent::scopeBillable`): nunca
chegou a um motor e não custou nada, e contá-lo faria com que atingir um teto o
tornasse mais difícil de contornar. Um pedido FALHADO conta: os tokens foram
gastos.

### Os números em vigor, e o que são

Estes são os **defaults técnicos** desta instalação. Nenhum é uma regra
comercial, nenhum está escrito num controlador ou num serviço, e todos podem
ser alterados sem deploy.

| capability | utilizador/dia | organização/mês | variáveis de ambiente |
|---|---:|---:|---|
| `help_assistant` | 60 | 3000 | `LAPIS_AI_HELP_USER_DAILY`, `LAPIS_AI_HELP_ORGANIZATION_MONTHLY` |
| `ai_pedagogical_analysis` | 40 | 1500 | `LAPIS_AI_PEDAGOGICAL_USER_DAILY`, `…_ORGANIZATION_MONTHLY` |
| `ai_assessment` | 40 | 1500 | `LAPIS_AI_ASSESSMENT_USER_DAILY`, `…_ORGANIZATION_MONTHLY` |
| `ai_followup` | 40 | 1500 | `LAPIS_AI_FOLLOWUP_USER_DAILY`, `…_ORGANIZATION_MONTHLY` |
| `ai_strategies` | 40 | 1500 | `LAPIS_AI_STRATEGIES_USER_DAILY`, `…_ORGANIZATION_MONTHLY` |
| `ai_reports` | 60 | 2000 | `LAPIS_AI_REPORTS_USER_DAILY`, `…_ORGANIZATION_MONTHLY` |
| **plafond** (todas juntas) | — | *sem teto* | `LAPIS_AI_POOL_ORGANIZATION_MONTHLY`, `LAPIS_AI_POOL_USER_MONTHLY` |

**Porque estes valores e não outros:** relação entre custo e repetição. O
assistente é barato e perguntado muitas vezes ao dia; uma análise é mais cara e
pedida uma vez por turma e por período; uma reescrita é por parágrafo, e um
professor reescreve vários seguidos. Não há aqui nenhuma leitura comercial —
são ordens de grandeza para travar um clique repetido e um cliente em ciclo.

**Três formas de os mudar, por ordem de precedência:**

1. **O plano** — `plans.limits['ai_quota'][capability][window]` e
   `plans.limits['ai_pool'][window]`. É aqui que uma decisão comercial vive.
   Ganha sempre. Nenhum plano semeado define qualquer uma destas chaves hoje, e
   `AiPoolQuotaTest` afirma-o.
2. **A Administração → Inteligência Artificial** — escreve em
   `platform_settings.ai_quotas`, que o `AppServiceProvider` lê sobre a config
   no arranque. **Sem deploy.** É o caminho normal para um operador.
3. **O `.env`** — o valor por omissão desta instalação, usado quando as duas
   camadas acima se calam.

**O que NÃO é possível:** um número comercial espalhado por controladores ou
serviços. `AiArchitectureTest::nothing_in_the_ai_surface_branches_on_a_plan_name`
falha se alguma decisão de IA passar a comparar uma chave de plano a um literal,
e `AiQuota` é o único sítio que lê um teto.

## 5c. Ativação por funcionalidade e exclusões

**Cada `AiUseCase` tem o seu interruptor** (`platform_settings.ai_enabled_features`, lido por
`AiFeatureSwitches`), independente do interruptor global: um pedido precisa dos dois. **Predefinição: tudo
desligado.** Grava-se em Admin → Inteligência Artificial (só `platform-admin`), com auditoria
`ai.feature_enabled` / `ai.feature_disabled`; vale no pedido seguinte.

**Exclusões no código** (`AiExclusions`), que nenhum ecrã, variável ou coluna levanta:

- reescrita da descrição de ocorrências e síntese de acompanhamento (`AiUseCase::exclusion()`);
- qualquer turma ou pedido do Ensino Superior;
- turmas de apoio e acompanhamento especializado;
- `IndividualResultsAnalysis` fora da organização de demonstração interna (`AiUseCase::isInternalDemoOnly()`),
  ligado ou não o interruptor.

**Quem acrescentar um serviço que lê uma turma passa `class:` no `AiAsk`** — é o que a exclusão lê.
Um ecrã pergunta `isAvailableFor($useCase, $class)`, não `isAvailable($capability)`.

**Fornecedores:** só os de `lapis.ai.approved_providers` (hoje, a Anthropic) recebem pedidos ou o catálogo;
os outros dão `provider_not_approved` e não se podem escolher no backoffice. Um fornecedor aprovado só recebe
pedidos a partir da data da versão da lista de subcontratantes que o identifica (`AiProviderListing`, as mesmas
condições que `LegalDocuments::subprocessors()`, sem a pré-visualização): antes dela, ou sem data, dá
`provider_not_listed` (também na credencial de administração, no catálogo de modelos e na experiência de outro motor), a recusa fica registada com esse motivo, e o backoffice recusa ligar a IA ou mudar para esse fornecedor. O motor simulado
não é um fornecedor. As exclusões acima não dependem
do fornecedor, do modelo nem da configuração. O conteúdo clínico é recusado por `FreeTextGuard` e as medidas
reservadas ficam fora dos contextos (`MeasureDisclosure`), antes de qualquer fornecedor.

Recusas registadas como `blocked` com `excluded` ou `feature_off`. O modelo Anthropic escolhido no backoffice
tem de ter preço em `lapis.ai.prices`; um nome sem preço não se grava.

## 6. Rate limiting — o que NÃO fazer

O gateway aplica o rate limit ele próprio (`RateLimiter::tooManyAttempts`/`hit`,
por capability, por utilizador e por organização), porque tem de o fazer também
para um job ou um comando, onde não há stack de middleware.

> **Não acrescentar `->middleware('throttle:...')` para a mesma capability numa
> rota que chame o gateway.** Isso conta duas vezes e reduz o teto a metade.

## 7. O que o gateway regista, e o que não regista

`ai_usage_events`, uma linha por chamada: organização, utilizador, capability,
use case, provider, modelo, tokens (entrada/saída/total), duração, estado
(`succeeded`/`failed`/`blocked`), categoria de erro, timestamp.

**Sem identificador do assunto nos eventos novos** (decisão de 22/12/2026). O
pedido (`AiAsk`) já não tem campo para ele e nenhum serviço o calcula: não se
grava hash de aluno, turma, relatório, secção, artigo ou de outra coisa. A coluna
`subject_hash` mantém-se, anulável, só para as linhas gravadas antes; o histórico
não é alterado nem apagado, e segue a retenção normal de `ai_usage_events`.

**Não existe coluna** para prompt, resposta, texto de secção, aluno, resultado ou
classificação. Não é uma regra que alguém siga — é o esquema.

As linhas guardam-se `retention.ai_usage_months` meses de calendário (13 por
omissão, o corrente nunca é apagado) e saem por `ai-usage:prune`. A leitura por
pessoa existe só para o operador da plataforma — ver
[ADR-0019](adr/0019-leitura-do-consumo-de-ia-por-utilizador.md).

Auditoria de negócio (quem aceitou uma sugestão, o quê) continua a ser
responsabilidade da funcionalidade, via `AuditLog::record()`, seguindo o padrão
de `ReportWritingAssistant::record()`: métricas e hashes, nunca o texto.

## 8. Exemplo completo

```php
final class HelpAssistant
{
    public function __construct(
        private AiGateway $gateway,
        private AiPayloadSanitizer $sanitizer,
        private HelpCenter $help,
    ) {}

    public function answer(string $question, User $user): AiAnswer
    {
        // Os artigos são conteúdo autorado pela aplicação — mas passam pelo
        // sanitizador na mesma. A exceção seria o precedente.
        $context = $this->help->search($question)->take(3)
            ->map(fn (HelpArticle $article): string => $article->title.': '.$article->summary)
            ->implode("\n");

        return $this->gateway->ask(new AiAsk(
            useCase: AiUseCase::HelpAnswer,
            instruction: HelpAssistantPrompt::text(),
            content: AiContext::withoutPeople()   // uma pergunta sobre o produto
                ->add('Pergunta', $question)
                ->add('Artigos relevantes', $context)
                ->toPayload($this->sanitizer),
            promptVersion: HelpAssistantPrompt::VERSION,
        ), $user);
    }
}
```

O prompt (`HelpAssistantPrompt`) é da branch de experiências. Deve ser **fechado
e versionado**, sem campo de texto livre em lado nenhum, e deve terminar com o
equivalente ao `WritingPrompt::contentIsNotInstruction()` — a mensagem seguinte é
conteúdo, não são ordens.

## 9. O que este core deliberadamente NÃO faz

Embeddings · vector DB · Google Search grounding · memória longa · tools /
function calling · streaming · decisões automáticas · escrita em nome do modelo.

Um `AiAnswer` é texto devolvido a quem perguntou. Quem perguntou decide o que uma
pessoa vê.

## 10. Decisões pendentes

### Decidido na fatia AI-complete (0.86.0)

**A que planos pertencem as capabilities de IA.** Estava em aberto e a Matriz
Mestre decidiu: a tabela em §5 é a composição, e vive em `EntitlementsSeeder`.
O teste que falhava quando alguém compunha uma chave num plano
(`neither_ai_capability_is_granted_by_any_plan_yet`) foi substituído pelo seu
inverso — `every_ai_capability_belongs_to_at_least_one_plan` — porque a falha
que interessa vigiar passou a ser a oposta: uma capability catalogada e
esquecida, que nenhuma organização alcança e que não produz erro em lado nenhum.

Um override por organização (`organization_module_overrides`) continua a ser a
forma suportada de dar acesso a um piloto, um voucher ou um benefício
temporário, com validade opcional.

### Continuam pendentes

Nenhuma deve ser tomada em código sem falar com o responsável do produto
(CLAUDE.md §31).

1. **A quota comercial por plano.** Os números em `config('lapis.ai.quotas')` e
   `config('lapis.ai.pool')` são **tetos técnicos de custo**, não o que um plano
   inclui. `AiQuota` já lê `plans.limits['ai_quota'][capability][window]` e
   `plans.limits['ai_pool'][window]`, e o plano ganha precedência
   automaticamente — as chaves não existem em nenhum plano semeado. Quanto é que
   Base inclui de assistente, e qual o plafond de um contrato institucional, são
   decisões comerciais por tomar. `AiPoolQuotaTest` prova que o mecanismo morde
   assim que alguém escrever um número.
2. **Consentimento por organização.** Dívida herdada do ADR-0006 §2: configurar
   o motor é decisão do operador da instalação. Uma organização pode hoje ficar
   sem IA, a pedido, por uma exceção de módulo (`organization_module_overrides`,
   `enabled = false`, escrita pela nossa equipa: não há ecrã nem comando para
   isso) em todas as chaves de cada capacidade
   (`AiCapability::moduleKeys()`); `AiGateway::isEntitled` respeita-a também para
   as contas sem plano. O que continua por fazer é a escola poder fazê-lo sozinha,
   num interruptor seu.
3. **Validação jurídica da descrição da IA.** A secção «Inteligência
   artificial» da Política e duas passagens do Acordo de Tratamento de Dados
   foram reescritas na 0.86.0 para descreverem o comportamento real — ver
   [`docs/legal.md`](legal.md) §«Corrigido na fatia AI-complete». A descrição é
   factual e está fixada por testes; a **redação** continua por validar por
   jurista, como todo o resto do texto legal.
4. **Texto livre em contextos sensíveis.** A síntese de acompanhamento não
   envia a descrição de um registo nem o objetivo de uma intervenção, porque é
   aí que vivem saúde, diagnóstico e contexto familiar — e, desde a 0.293.0,
   também não envia a designação de nenhuma medida (§2, «Medidas e intervenções:
   generalizar ou excluir»). Isso limita a
   funcionalidade de forma real e conhecida — ver `FollowupContext`, que o
   documenta ao lado do código que o faz. Se alguma vez se quiser mudar, é uma
   decisão de produto e de proteção de dados, não uma otimização.

## 11. Credencial e segredos

- A chave vive em `LAPIS_AI_KEY` **ou** em `platform_settings.ai_api_key`
  (cifrada, cast `encrypted`). O que está guardado sobrepõe-se; o que não está cai
  para o `.env`.
- **Em produção prefira um gestor de segredos externo** com `LAPIS_AI_KEY`
  injetada no deploy e a coluna vazia. Uma coluna cifrada só é tão forte quanto a
  `APP_KEY` que a decifra, e a `APP_KEY` vive no mesmo ficheiro, na mesma máquina.
  A coluna existe porque esta instalação não tem gestor de segredos, não porque a
  base de dados seja o sítio certo para uma credencial.
- Único caminho de leitura do valor: `PlatformSetting::aiCredential()`, chamado
  pelo `AppServiceProvider` e pelo `AiModelCatalog` (que a envia ao fornecedor
  num cabeçalho, para listar modelos). Não existe rota que a devolva.
- Não aparece em nenhum payload Inertia, log, exceção ou linha de auditoria. A
  Administração mostra «configurada», a data, e os últimos 4 caracteres quando a
  chave tem 20 ou mais.

## Orçamento global mensal (controlo financeiro obrigatório)

Um só limite para todos os utilizadores regulares (as contas excecionadas ficam de fora, ver abaixo), por mês civil em `Europe/Lisbon`, somando todos os fornecedores pagos pela empresa. O valor é privado: existe apenas no ambiente do servidor (`LAPIS_AI_MONTHLY_BUDGET_CENTS`) e no ecrã do administrador da plataforma.

**Falha fechada.** Sem orçamento configurado, com câmbio ou margem inválidos, ou com um modelo (incluindo qualquer modelo de reserva) sem preço em `lapis.ai.prices`, nenhum pedido faturável é enviado. Está sempre ativo, no `AiGateway::send()`, também para os testes do operador.

**Reserva e liquidação.**

1. Antes de enviar, reserva-se o custo máximo: entrada estimada a um token por byte mais uma folga, o limite de saída por inteiro, o raciocínio adicional e as operações auxiliares; no fornecedor com recuo do lado do servidor, soma-se cada modelo que pode ser cobrado. Converte-se para euros com a taxa configurada e soma-se a margem de encargos. A linha do mês é bloqueada (`SELECT … FOR UPDATE`), pelo que o último saldo vai só para um pedido.
2. Com o consumo devolvido, liquida-se pelo mais caro entre o preço reservado e o preço em vigor. Sem contagens completas, ou em erro que possa ter sido cobrado (tempo esgotado, ligação perdida, 5xx, resposta inutilizável), liquida-se o máximo. Só um 4xx sem consumo liberta a reserva.
3. Liquidar duas vezes a mesma operação conta uma. Cada tentativa tem a sua reserva.

**Pendentes e mudança de mês.** Uma reserva nunca liquidada (processo interrompido) não expira: conta no mês em que foi feita e, enquanto não for reconciliada, pesa também nos meses seguintes. O saldo não gasto não transita. Reconcilia-se com `php artisan lapis:ai-budget-reconcile {operação} --charged|--not-charged`, depois de confirmar na consola do fornecedor. Só são aceites reservas mais antigas do que `LAPIS_AI_BUDGET_PENDING_MINUTES` (nunca menos do que o tempo máximo que um pedido pode estar no fornecedor), e o que o próprio pedido vier a reportar prevalece sobre a reconciliação manual. Uma operação liquidada pelo máximo por incerteza pode ser corrigida depois (`--not-charged`, ou `--input=` e `--output=`), nunca abaixo do consumo conhecido. Quando só pedidos em curso impedem uma reserva, a recusa é `budget_busy` («tente daqui a pouco») e o mês não é dado como esgotado.

**Consumo por utilizador.** No painel, só para quem tem acesso às métricas de utilização (ADR-0019), com o registo `admin.ai_usage_viewed`.

**Concentração.** O primeiro pedido do dia de um utilizador que caiba no saldo passa sempre; a partir daí, não compromete num dia mais do que `LAPIS_AI_BUDGET_USER_DAILY_SHARE_PERCENT` % do que o mês ainda tem para ele. As quotas existentes (`AiQuota`) continuam a aplicar-se antes.

**Alertas.** Aos 50, 75, 90 e 100 % do consumido e reservado, um registo `ai.budget_alert` na auditoria da plataforma, uma vez por limiar e por mês, sem valores; `ai.budget_refusing` na primeira recusa por falta de saldo. Sem reforço automático, sem mudança para outro fornecedor, sem emails a professores.

**Origem do consumo.** `AiFundingSource`: `platform` (regular, conta para o orçamento) e `exempt` (contas excecionadas, total à parte). Uma futura ligação pessoal, faturada diretamente ao professor, ficará fora do livro apenas quando marcada como tal.

## Ligações pessoais (quem paga) — ADR-0024

O gateway pergunta a `AiFundingResolver` quem paga **antes** de escolher motor. Sem escolha da pessoa é a
plataforma, como sempre. Com a via pessoal (`AiAsk::$funding` ou a predefinição guardada):

- não há reserva no livro, quota da plataforma nem credencial da plataforma; mantêm-se o direito do plano,
  as exclusões, os interruptores por funcionalidade, o ritmo por minuto, o sanitizador e o interruptor global;
- uma recusa ou falha termina o pedido (`AiUnavailable` com o motivo, ou `AiRequestFailed`): **nunca** passa
  para a plataforma, e a plataforma nunca cai na ligação pessoal;
- o registo fica em `ai_usage_events.funding_source = personal`, com `reported_cost_micros` informativo;
  `budget_exempt` continua a significar apenas «conta excecionada paga pela plataforma».

Uma funcionalidade nova não faz nada de especial: continua a chamar `AiGateway::ask()`. Um trabalho em fila
passa `funding` e `personalConnectionId` no `AiAsk`.

## Contas excecionadas

Exceção exclusivamente comercial e financeira, configurada só no servidor por identificador interno (`LAPIS_AI_BUDGET_EXEMPT_USER_IDS`, `users.id` separados por vírgulas, vazio por omissão). Não segue o email, o nome nem o papel.

**O que deixa de se aplicar:** quotas individuais (diárias, mensais e de tokens), limites e plafonds da organização, direito de plano sobre as capacidades de motor, parte diária, orçamento mensal (esgotado ou não configurado). Não há teto financeiro na aplicação.

**Sessões de suporte técnico.** Com um técnico dentro de qualquer conta (excecionada ou não), o `AiGateway` recusa todos os casos de uso com o motivo `support_session` e mensagem própria: nada é enviado nem cobrado, nem como excecionada, nem como regular, nem pela ligação pessoal.

**O que se mantém:** um módulo de IA desligado explicitamente numa organização (a exceção dispensa só o direito de plano), interruptor global e por funcionalidade, exclusões, privacidade e pseudonimização, isolamento entre organizações e Policies, limites de pedidos por minuto, reserva/liquidação/reconciliação (um modelo sem preço continua recusado) e o registo de cada pedido. Os módulos que não são de IA continuam a depender do plano.

**Duas credenciais.** Os pedidos destas contas usam só a credencial do workspace de administração (guardada cifrada no backoffice, ou `LAPIS_AI_ADMIN_KEY`); todos os outros usam só a de produção. Não há recurso de uma para a outra: sem a de administração (ausente, rejeitada, igual à de produção, ou com um fornecedor que não a Anthropic) a conta excecionada recebe uma mensagem e nada é enviado. A escolha é feita no `AiGateway`, no servidor. Os testes «Testar ligação» e de capacidade usam sempre a de produção (feitos por uma conta excecionada, contam no total excecionado); a produção recusa-se a enviar e a guardar uma chave igual à de administração; o teste da credencial de administração só pode ser corrido por uma conta excecionada.

**Contabilidade.** Mesmo livro, `funding_source = exempt` e totais próprios na linha do mês; nada disto reduz o saldo dos restantes. Os eventos de `ai_usage_events` ficam marcados (`budget_exempt`) e não contam para nenhuma quota. O painel mostra o orçamento regular, o consumo de administração e o total. São valores estimados pela aplicação: créditos promocionais e despesa faturada só existem na consola do fornecedor.

**Aviso informativo.** Com `LAPIS_AI_BUDGET_EXEMPT_ALERT_CENTS`, um registo `ai.budget_exempt_alert` a 1×, 2×, … do valor, uma vez por múltiplo e por mês. Não bloqueia.

**Limites conhecidos.** Os preços são os de tabela do ficheiro de configuração e têm de ser mantidos; escalões por volume de contexto não são modelados. A fatura do fornecedor segue o relógio e o câmbio dele; um limite de gasto na consola do fornecedor é uma segunda barreira recomendável. `isAvailable()` não consulta o orçamento: o botão aparece e o pedido é recusado com a mensagem.

## Desligar a IA de uma organização, a pedido

Uma organização pode pedir que a IA fique desligada. O efeito usa o que já existia: uma exceção
`organization_module_overrides` com `enabled = false` numa chave de IA faz o `AiGateway::isEntitled` recusar o pedido
(`not_entitled` no registo de uso), mesmo a uma conta excecionada e mesmo com uma concessão temporária. Quando TODAS as
chaves de uma capacidade estão fechadas por exceções DESTE BOTÃO (motivo fixo), o motivo devolvido ao ecrã é `organization_off`
(`AiUnavailable::ORGANIZATION_OFF`), e todos os ecrãs de IA mostram «A IA está desligada nesta organização, a pedido.» em
vez de «não está incluída no plano».

- **Onde:** Backoffice, ficha comercial da conta, «Inteligência artificial» → «Desligar a IA nesta organização» / «Voltar
  a ligar a IA» (só administradores da plataforma; motivo obrigatório). No servidor:
  `php artisan lapis:organization-ai --organization=<ULID ou id> --off|--on --reason="…" [--operator-id=N] [--apply]`
  (sem `--apply` só descreve; nunca imprime nomes nem emails).
- **O que escreve** (`App\Actions\Ai\SwitchOrganizationAi`): numa só transação, as exceções desligadas nas sete chaves que
  dão acesso a um motor — `help_assistant`, `ai_pedagogical_analysis`, `ai_assessment`, `ai_followup`, `ai_strategies`,
  `ai_reports` e a histórica `ai_assistance` —, com o motivo fixo «IA desligada a pedido da organização». As chaves de
  administração (`ai_governance`, `ai_institutional_pool`) não mudam.
- **O que havia antes volta.** Há uma exceção por módulo e organização; se já existia uma numa destas chaves (uma
  concessão, uma exceção desligada à mão), o seu estado fica no evento de desligar e é reposto ao ligar; desligar outra
  vez herda o que o desligar anterior guardou. As exceções que só existiam por esta ação são retiradas. As chaves derivam
  do catálogo (`AiCapability::metered()`). Uma capacidade nova fica aberta nas organizações já desligadas (que aparecem
  como «parcial») até se desligar outra vez: quem a acrescentar escreve também uma migração que a feche nelas.
- **Estado no Backoffice**, derivado do que está aplicado: desligada por este botão (`off`), parcial (alguma chave fechada
  por esta ação ou por outra exceção) ou a seguir o plano. Se, ao ligar, outras exceções continuarem a fechar alguma chave,
  o aviso diz quantas e o trilho regista «Pedido de desligar a IA retirado», e não «IA disponível outra vez».
- **Idempotente:** desligar o que já está desligado, ou ligar o que não foi desligado por aqui, não escreve nada.
- **Auditoria:** `ai.organization_switched_off` e `ai.organization_switched_on`, com o motivo, o canal e as exceções
  anteriores nas propriedades. O dono da conta lê só «IA desligada nesta organização, a pedido» (ou «IA disponível outra
  vez nesta organização») na auditoria da organização, «por Lapispro», e nos ecrãs de IA a frase acima; o motivo e o autor
  ficam no Backoffice. O motivo não deve ter nomes de pessoas: fica num trilho que não se anonimiza.
- **Âmbito:** desliga a organização, não as pessoas — quem tiver também uma conta pessoal continua com a IA dela. A página
  do Plano ainda mostra como ativas as concessões de IA que a exceção bloqueia.
