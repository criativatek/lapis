# Enquadramento legal das Estratégias e Medidas

Como o Lapispro separa **o que o professor fez** de **como a lei lê o que ele fez** —
e porque é que essa separação é o que permite a legislação mudar sem reescrever
registos antigos.

Leitura obrigatória antes de mexer no catálogo de Estratégias e Medidas.

## As duas camadas

| Camada | Onde vive | Muda quando |
|---|---|---|
| **Conceito pedagógico** | `App\Models\InterventionType` | Muda a prática pedagógica |
| **Enquadramento legal** | `App\Support\Interventions\*Framework` | Muda a lei |

`InterventionType` é **internacional e não conhece lei nenhuma**. «Apoio à
planificação textual» significa o mesmo em Lisboa e em Lyon. O que difere é se
alguma jurisdição enquadra legalmente esse ato — e isso vive inteiramente atrás
de `InterventionLegalFramework`.

Consequência prática: **não existe** `InterventionTypePortugal` nem
`InterventionType2027`. Uma alteração legislativa é um *framework* novo, nunca um
fork do catálogo pedagógico.

## As quatro famílias

Um item do catálogo pertence a uma de quatro famílias (`App\Models\CatalogueFamily`):

| Família | O que é | Pode ter nível? |
|---|---|---|
| `support_measure` | Medida nomeada pelo diploma em vigor | **Sim** — só esta |
| `pedagogical_strategy` | Ensino corrente | Não |
| `evaluation_adaptation` | Adaptação ao processo de avaliação | Não |
| `resource_support` | Apoio ou recurso mobilizado (CRI, técnico especializado) | Não |

A família **não é propriedade do item** — é propriedade do item *lido por um
framework*. `InterventionLegalFramework::familyFor()` é quem responde. Sob
`NullLegalFramework` tudo é `pedagogical_strategy`, porque sem lei nada pode ser
uma medida legal.

Uma sugestão (`LegalMappingMode::Contextual`) é **estratégia pedagógica** até o
professor confirmar. Chamar-lhe medida antes disso seria a aplicação a decidir um
facto jurídico sobre uma criança.

> **Dívida conhecida:** nenhum item do catálogo atual é `resource_support`. O
> Lapispro nunca ofereceu CRI nem recursos especializados como itens próprios, e
> inventá-los é precisamente o que o projeto proíbe (§1). A família existe para
> que a distinção seja representável no dia em que um desses itens for
> adicionado, e está exercitada nos testes.

## Identidade estável

Aquilo que fica guardado é sempre o **código** (`snake_case`), nunca o label:

- `InterventionType::TutorialSupport->value` → `'tutorial_support'`
- `SupportMeasureCode::TutorialSupport->value` → `'tutorial_support'`

**Renomear um label é seguro. Mudar um código reescreve o significado de todos os
registos já feitos sob ele.** Foi assim que «Reforço das aprendizagens» passou a
«Antecipação e reforço das aprendizagens» — a designação do artigo 9.º, alínea d)
— sem tocar em `learning_reinforcement`.

### A designação do tipo é estampada, não relida

Um relatório agrupa intervenções por tipo e dá um rótulo a cada grupo. Esse
rótulo **não pode** vir do enum ao vivo: renomear um label reescreveria a forma
como registos feitos anos antes são descritos, na primeira vez que alguém
regerasse o relatório.

Também **não pode** vir do `title`. Esta base de código já tentou isso e
reverteu: `title` é escrito como `strategy_label ?? type->label()`, por isso
muitas vezes nem é a designação de um tipo, e em linhas importadas guarda o que
um processo antigo lá pôs — foi assim que «Legado sem dominio» chegou a um
documento impresso como se fosse uma espécie de ação pedagógica. O `title` não
consegue distinguir uma designação de texto livre.

Por isso existe `interventions.intervention_type_label`: uma coluna que só
alguma vez contém uma designação. Toda a leitura passa por
`Intervention::typeLabel()` — **snapshot primeiro, enum ao vivo como fallback**.

O fallback não é uma resposta degradada: é a resposta certa para um registo
feito antes de a coluna existir, e é o que todos os relatórios fizeram para
todos os registos até agora. Nada regride por ficar a null.

O **agrupamento continua a ser pelo código**, nunca pela designação — dois
registos do mesmo tipo não se separam em dois grupos só porque foram escritos
em momentos diferentes.

## Versionamento

`InterventionLegalFramework` descreve **uma jurisdição durante um período da sua
história**:

```
code()              'pt-inclusive-education-2018'   ← identifica a VERSÃO, nunca reutilizar
title()             «Regime jurídico da educação inclusiva»
legalReference()    o diploma, com os que o alteraram
wording()           a forma curta, para o ecrã: «DL 54/2018, na redação do DL 62/2023»
validFrom()/validUntil()
status()            draft | future | active | historical
coversDate($date)   se vigorava nesta data
levelFor($measure)  o nível que ESTA versão dá à medida, ou null se não a nomeia
legalReferenceFor() artigo, número, alínea, designação legal, vigência
measureLabel()      o nome que ESTA versão dá à medida (o código é estável, a redação não)
```

As duas versões portuguesas partilham a mecânica em
`PortugueseInclusiveEducationRegime`; cada uma só escreve a sua tabela
`measures()` — **uma entrada por medida, com o nível, o artigo e a designação** — e
dela se derivam `levelFor()`, `legalReferenceFor()` e as listas dos formulários.
Nenhuma destas três coisas é uma cópia da outra, por isso não podem divergir.

`LegalFrameworkRegistry::find()` **salta qualquer versão cujo `status()` não seja
aplicável**. Uma proposta legislativa pode estar registada, ser testada e estar
pronta para o dia em que entrar em vigor, sem nunca chegar a um professor. O
guarda está no registry e não nos *call sites*, para que não dependa de alguém se
lembrar de um `if`.

`NullLegalFramework` é um estado **válido**, não degradado: uma escola numa
jurisdição sem framework regista intervenções normalmente, só sem enquadramento
legal. Nunca empresta a taxonomia de outro país.

## História

Três mecanismos, todos necessários:

1. **A data manda.** `LegalFrameworkResolver` resolve pelo `started_on` da
   intervenção, **nunca por hoje**. Uma intervenção de 2026 editada em 2030
   continua a ser lida sob o regime de 2026.
2. **O código é estampado.** `legal_framework_code`, em `interventions` e em
   `intervention_support_measures`, guarda a versão sob a qual o enquadramento
   foi decidido. A leitura continua a resolver pela data; a estampa é o que torna
   uma resolução errada **detetável** em vez de silenciosa.
3. **O nível é guardado.** `support_measure_level` não é redundância: é o
   snapshot de como a lei lia aquela medida naquela data. Recalculá-lo na leitura
   reclassificaria registos antigos no dia em que a lei mudasse.

Uma estampa preservada **nunca é re-estampada**. Quando uma edição não diz nada
sobre enquadramento, o enquadramento antigo sobrevive *com a sua estampa
original*.

## O nível é derivado, nunca escolhido

O nível de uma medida é fixado pelo diploma que a nomeia. Pedir ao professor que
escolha «Seletiva» e depois «Apoio tutorial» é pedir-lhe para repetir algo que a
lei já decidiu — e deixa os dois discordarem.

- **UI:** um só select, com as medidas agrupadas por nível (`optgroup`). O nível é
  lido a partir da medida escolhida.
- **Servidor:** `levelFor()` deriva o nível a partir do framework aplicável à
  data. O `level` enviado pelo cliente continua a ser aceite (clientes antigos,
  importação) mas é **verificado, nunca aceite em confiança**.
- **Níveis mobilizados:** obtêm-se das medidas selecionadas, cumulativamente.
  Nunca há uma segunda lista escrita à mão.

## Como acrescentar uma versão legislativa futura

1. Nova classe (para Portugal, `extends PortugueseInclusiveEducationRegime` e escrever
   só `measures()` e `mappingFor()`), com `code()` **novo** (nunca reutilizar o de outra
   versão) e `status()` = `Draft` ou `Future`. A versão de 2027 é o exemplo.
2. Registá-la em `LegalFrameworkRegistry`. O registry recusa aplicá-la enquanto o
   estado não for `Active`/`Historical` — pode ser registada e testada sem risco.
3. Dar à versão anterior um `validUntil()` e `status()` = `Historical`. **Não a
   apagar**: é ela que continua a responder por tudo o que foi registado antes.
4. Medidas novas: uma `case` em `SupportMeasureCode` **e** uma migration aditiva
   que alargue o `CHECK` de `intervention_support_measures.support_measure_code`
   (`2026_12_11_000100_add_2027_support_measures_to_catalogue` é o modelo: apaga e
   volta a pôr o `CHECK`, recusa o `down()` se houver linhas com os códigos novos, e
   não faz nada em SQLite). O `CHECK` tem uma cópia literal da lista — é a terceira
   fonte da verdade e custa uma migration por medida nova. Uma versão de backup
   também sobe (ver «Backup»).
5. `supportMeasureLevels()` devolve *payload* (strings), não enums, por isso uma
   versão futura pode **mostrar** uma medida que o enum ainda não tem. Só
   **persistir** exige o passo 4.

## Como revogar ou substituir uma medida sem apagar história

Nunca se remove a `case` do enum. Na versão que a revoga:

- `levelFor()` devolve `null`;
- `legalReferenceFor()` devolve uma `LegalReference` com
  `LegalReferenceStatus::Revoked` (ou `Superseded` + `supersededBy`).

Resultado: a medida **desaparece dos dropdowns** (`supportMeasureLevels()` filtra
por `status->isSelectable()`) e **continua a resolver** para label e citação, para
que um registo antigo não passe a renderizar um vazio. Nenhuma linha é tocada.

## Vigência

`ValidityWindow::covers()` é a única implementação de «esta versão vigorava
nesta data», e todos os frameworks respondem por ela. É uma função pura sobre
os dois limites, e não um trait, porque um trait herda as assinaturas
estreitadas da classe que o usa — em Portugal `validFrom()` não é nullable, o
ramo do null ficava morto ali e vivo noutro lado, e é essa a forma de regra que
acaba subtilmente diferente em dois sítios.

**Ambos os limites são inclusivos.**

- `validFrom` — um diploma que entra em vigor numa data está em vigor **nessa**
  data. O DL 54/2018 foi publicado a 6 de julho de 2018 e entrou em vigor no dia
  seguinte: `validFrom` é 2018-07-07, e uma intervenção datada de 2018-07-07 é
  coberta por ele.
- `validUntil` — nomeia o **último dia** de vigência, não o primeiro dia de
  não-vigência. Um limite exclusivo lê-se como uma data em que a lei ao mesmo
  tempo se aplica e não se aplica, consoante a quem se pergunte, e o erro de um
  dia fica invisível até exatamente um registo cair nele.

Duas versões consecutivas diferem por um dia: uma acaba a 2030-08-31, a
seguinte começa a 2030-09-01. Nunca partilham uma data e nenhuma data cai entre
elas — é isso que permite ao registry tratar **qualquer** data partilhada como
erro de configuração.

Um limite ausente é um limite ausente: `null` significa sem limite desse lado,
nunca «ainda não em vigor». A comparação é por **dia de calendário**, nunca por
instante.

Consequência a conhecer: uma intervenção datada antes de 2018-07-07 resolve
para **nenhum** framework. É a resposta honesta — o regime não existia — e o
registo continua editável, porque a validação não rejeita uma medida que a lei
aplicável não consegue posicionar (guarda apenas o nível submetido).

## Duas versões para a mesma data: falha explícita

`LegalFrameworkRegistry::find()` recolhe **todos** os candidatos aplicáveis
antes de escolher. Se houver mais do que um, lança
`OverlappingLegalFrameworksException` em vez de devolver o primeiro.

Uma data é regida por exatamente um regime. Responder pela ordem do array faria
a leitura jurídica de todos os registos dessa data depender da ordem por que
alguém escreveu um construtor — em silêncio, e mudando no dia em que essa ordem
mudasse. A alternativa a falhar alto não é «um default sensato»: é uma
classificação legal sobre uma criança escolhida por ordem de array.

Um draft a partilhar data com o regime em vigor **não** é sobreposição: é o
estado normal enquanto uma revisão se prepara. O filtro de estado corre antes.

## Versões em vigor

| Versão | `code()` | Vigência | Estado | Classe |
|---|---|---|---|---|
| Redação até 2026 (DL 54/2018, com a Lei n.º 116/2019 e o DL n.º 62/2023) | `pt-inclusive-education-2018` | 2018-07-07 a **2026-12-31** | `Active` até 2026-12-31, `Historical` depois (aplicável nos dois casos) | `PortugalInclusiveEducationFramework` |
| Redação de 2027 (DL n.º 208/2026) | `pt-inclusive-education-2027` | **2027-01-01** em diante | `Active` | `PortugalInclusiveEducationFramework2027` |

A de 2027 está `Active` e não `Future` de propósito: o diploma está publicado e em
vigor, e quem a mantém longe de qualquer registo anterior a 2027 é `coversDate()`.
Um estado `Future` seria aplicado a **nada**, nem a uma medida que um professor
planeia hoje para fevereiro.

## A redação de 2027 — Decreto-Lei n.º 208/2026

**Fonte.** Decreto-Lei n.º 208/2026, de 3 de novembro (terceira alteração ao
Decreto-Lei n.º 54/2018, com republicação em anexo), *Diário da República*, 1.ª série:
<https://files.diariodarepublica.pt/1s/2026/11/21300/0000300050.pdf>. Entra em vigor no
dia seguinte ao da publicação (2026-11-04) e **produz efeitos a 1 de janeiro de 2027**
(artigo 8.º). Os artigos citados abaixo são os da republicação.

**A data manda, sem retroatividade.** Uma medida cujo `started_on` é 2027-01-01 ou
posterior lê-se pela redação de 2027; uma de 2026-12-31 ou anterior, pela de 2018,
por mais tarde que seja editada. Nada se converte, re-estampa, reclassifica ou muda
de estado. O diploma diz o mesmo no artigo 36.º, n.º 3: da sua aplicação não pode
resultar perda de direitos ou de apoios.

### O que mudou nas listas, artigo a artigo

| Redação de 2018 | Redação de 2027 | Código | No Lapispro |
|---|---|---|---|
| 8.º, n.º 2, a) A diferenciação pedagógica | **8.º, n.º 3**: deixa de constar da lista; a aplicação das medidas universais «assenta na diferenciação pedagógica» | `pedagogical_differentiation` | Sem nível em 2027; referência com o estado «Deixou de ser uma medida» (`Reclassified`). O tipo pedagógico «Diferenciação pedagógica» deixa de ter enquadramento automático em 2027 (é prática corrente) |
| 8.º, n.º 2, b) As acomodações curriculares | 8.º, n.º 4, a) | `curricular_accommodation` | Universal; só muda a alínea |
| 8.º, n.º 2, c) O enriquecimento curricular | 8.º, n.º 4, b) | `curricular_enrichment` | Universal; só muda a alínea |
| 8.º, n.º 2, d) A promoção do comportamento pró-social | 8.º, n.º 4, c) A promoção do comportamento pró-social **e do desenvolvimento pessoal e interpessoal** | `pro_social_behaviour_promotion` | Mesmo código (a medida é a mesma, a designação é mais longa); nome por versão |
| 8.º, n.º 2, e) A intervenção com foco académico ou comportamental em pequenos grupos | 8.º, n.º 4, d) | `academic_focus_small_group` | Universal; só muda a alínea |
| — (em 2018 o apoio tutorial preventivo e temporário só vem referido no n.º 3, não na lista) | **8.º, n.º 4, e) As tutorias psicopedagógicas e outros tipos de apoio tutorial preventivo e temporário** | `psychopedagogical_tutoring` (novo) | Universal; só existe em 2027 |
| 9.º, n.º 2, a) a e) (percursos curriculares diferenciados; adaptações curriculares não significativas; apoio psicopedagógico; antecipação e reforço das aprendizagens; apoio tutorial) | iguais | os de sempre | Seletivas; sem alteração |
| — | **9.º, n.º 2, f) A gestão flexível e temporária do regime de assiduidade aplicável a percursos curriculares diferenciados de carácter temporário, quando adequado à oferta educativa** | `flexible_attendance_regime` (novo) | Seletiva; só existe em 2027 |
| 10.º, n.º 4, a) A frequência do ano de escolaridade por disciplinas; b) As adaptações curriculares significativas | iguais | os de sempre | Adicionais; sem alteração |
| 10.º, n.º 4, c) O plano individual de transição | **Revogada** (artigo 6.º do DL n.º 208/2026) | `individual_transition_plan` | Sem nível em 2027; referência `Revoked`. Fica válido e legível nos registos de 2026 |
| 10.º, n.º 4, d) O desenvolvimento de metodologias e estratégias de ensino estruturado | 10.º, n.º 4, d) A **implementação** de metodologias e estratégias de ensino estruturado | `structured_teaching_methodologies` | Mesmo código; nome por versão |
| 10.º, n.º 4, e) O desenvolvimento de competências de autonomia pessoal e social | iguais | `personal_social_autonomy_skills` | Adicional; sem alteração |
| — | **10.º, n.º 4, f) O desenvolvimento de percursos curriculares diferenciados** (n.º 5: orientado para o enriquecimento e aprofundamento das aprendizagens) | `additional_differentiated_curricular_paths` (novo) | Adicional; só existe em 2027 |

**«Percursos curriculares diferenciados» existem agora a dois níveis** — seletivo
(9.º, n.º 2, a)) e adicional (10.º, n.º 4, f)). O nível já não se deduz da designação,
por isso são **dois códigos**: `differentiated_curricular_paths` (seletivo, o que todos
os registos anteriores têm) e `additional_differentiated_curricular_paths`. O leitor de
siglas da caracterização (`DecreeLaw54CodeResolver`) não os confunde: uma designação
contida noutra mais longa de outra medida («apoio tutorial» dentro de «tutorias
psicopedagógicas e outros tipos de apoio tutorial…») é lida como a mais longa, e uma
alínea só se resolve com o nível («MS f)» é a gestão flexível da assiduidade; «MA f)», os
percursos adicionais).

**A lista das universais é «entre outras»** (8.º, n.º 4), tal como em 2018 (n.º 2), e
o artigo 7.º, n.º 5 mantém que as medidas previstas não prejudicam outras que possam ser
enquadradas — o mecanismo da aplicação para o que não consta da lista (um tipo
pedagógico sem enquadramento legal) não mudou.

### Adaptações ao processo de avaliação (artigo 28.º)

O artigo 28.º muda — n.º 2, b) reescrita («enunciados em formatos acessíveis, nomeadamente
braille, tabelas e mapas em relevo, digitais, com ou sem figuras»), novas k) (instrumentos de
apoio à aplicação de critérios de classificação para dislexia ou perturbação específica da
linguagem, agora na lista geral) e l) (prestação à distância das provas de aptidão
profissional); e n.º 6, novas e) (provas digitais, com ou sem figuras) e f) (provas ampliadas).
O n.º 5 (ensino secundário) **não** muda.

**Não foi modelado:** `EvaluationAdaptationCode` é um catálogo operacional («leitura de
enunciados», «tempo suplementar»…), não a lista do artigo; só uma entrada corresponde a uma
alínea nova, e essa já existia (`classification_support_instruments`, que em 2018 só constava
do n.º 6, c), do secundário, e em 2027 passa também ao n.º 2, k)). Acrescentar um código para
l), e) ou f) seria inventar um item que o catálogo nunca teve; quem o fizer acrescenta o
código, o `CHECK` não é necessário (não há `CHECK` nas colunas de adaptações) e a lista é
comum às duas versões (`evaluationAdaptations()`).

### Regime transitório e instrumentos (RTP, PEI, PIT, PDI)

O artigo 4.º do DL n.º 208/2026 diz, nos números 5 e 6: a partir de 1 de janeiro de 2027 e até
ao final do ano escolar de 2026/2027 o PDI é elaborado apenas para as **novas identificações**,
mantendo-se em vigor para as demais crianças e jovens, até ao final desse ano letivo, os
documentos anteriormente elaborados; o RTP, o PEI e o PIT são **progressivamente integrados**
no PDI. Fica aqui como facto e como fonte; o Lapispro **não tem** documentos destes, tabelas,
nem tipos de documento — apenas o catálogo de medidas. A aplicação não escreve nenhum nome de
instrumento em etiquetas, textos de ajuda ou dicionário que dependa da redação: o dicionário
de siglas da caracterização reconhece `RTP`, `PEI`, `PIT` e `CAA` como siglas **sem expansão**
(como antes), e `PDI` continua «sigla não reconhecida». Nada disto muda com a versão, por isso
não há um método de «instrumentos por versão» nesta fatia — criá-lo agora seria um conjunto de
dados sem nenhum leitor. Quando um documento do aluno precisar de saber que instrumentos uma
data reconhece, o sítio é a versão do enquadramento (`measures()` é o modelo), e a regra
transitória acima é dado, não código.

### O que não se modela de propósito

Tudo o que o diploma remete para regulamentação posterior: o SNAI e as ELAI (artigos 2.º-A
e 4.º, n.º 1 e 2 do DL), o modelo oficial do PDI, os indicadores estatísticos (artigo 5.º do
DL, portaria em 90 dias), a gestão de apoio à inclusão (20.º-A), os Centros de Competência.
Não há circuitos, equipas nem prazos codificados.

### No ecrã

- **Os formulários oferecem o catálogo da data de início escolhida.** O servidor envia todas
  as versões aplicáveis (`legalFrameworkVersions`, com a janela de datas, as listas e o
  catálogo de tipos de cada uma) e o formulário escolhe a que cobre a data. Mudar a data de
  uma versão para outra volta a oferecer a lista certa e **limpa o que não existe na nova**,
  com a frase «A data de início pertence ao regime «DL 54/2018, na redação do DL 208/2026»…
  Foi retirada a medida «…», que não existe nessa redação.» O mesmo vale para «Adicionar
  medida» na Caracterização, que passou a ter uma data de início (por omissão, hoje).
- **O servidor decide outra vez.** `validatePayload()` recusa, com mensagem (422, nunca 500), uma
  medida que a redação da data não nomeia — excepto quando o registo que se edita já a tem
  *sob essa mesma redação* (uma medida revogada continua editável no registo antigo).
- **Mudar a data de uma medida enquadrada para outra redação é recusado**, em vez de converter:
  manter o enquadramento afirmaria a lei antiga numa data nova; recalculá-lo reescreveria uma
  decisão do professor. Quem o quer faz «Remover enquadramento» ou regista outra medida com a
  data certa.
- **Cada registo mostra, discreto, a redação que o enquadrou** («DL 54/2018, na redação do DL
  62/2023») onde já mostrava o enquadramento, e a Caracterização mostra-a por medida. Uma medida
  de 2026 que a lei de 2027 já não lista continua a ver-se como foi registada, com a nota «Deixou
  de ser uma medida / Revogada no regime em vigor». Nunca se esconde nem se reescreve.
- **O Mapa de Medidas Educativas** lê cada medida pelo nível com que foi guardada e pelo nome da
  redação da sua própria data.
- **A importação da Caracterização** escreve medidas que começam **hoje** e resolve-as pela
  redação de hoje; a pré-visualização lê a mesma redação (a mesma data), por isso o que se vê é o
  que se grava.

### Backup

A versão do esquema sobe para **31** sem campos novos: acrescenta *valores* a campos que existem
(`support_measure_code`, `support_measures[].code`, `legal_framework_code`), e um leitor v≤30
não saberia ler um código que o seu catálogo não tem — o mesmo raciocínio da v21 (`not_held`).
O restauro copia códigos, níveis e estampas tal como estão; uma linha com um nível, código de
medida ou código de adaptação que esta versão não conhece fica **inválida e reportada** («Medida
de suporte ou adaptação com um código que esta versão do Lapispro não conhece»), nunca
gravada em silêncio. Ver `docs/backup-schema.md`.

## Fronteiras

- **IA/Gemini:** o catálogo de medidas e níveis **não é injetado** em nenhum
  prompt. `InterventionStrategySuggester` nunca escreve uma `Intervention`, e
  `RewriteGuard`/`IncidentRewriteGuard` bloqueiam «medidas universais/seletivas/
  adicionais» em texto reescrito por IA. Não mexer sem autorização.
- **Entitlements:** o enquadramento legal não é uma funcionalidade comercial.
  Nenhuma medida, nível ou família depende do plano.

## Dívida conhecida

Deliberadamente fora do âmbito desta fatia — que é a fundação, não a
reformulação visual da página.

- **A página ainda não está organizada por família.** O payload transporta
  `family`, `family_label` e `may_carry_measure_level` por tipo, e a lista
  marca com uma etiqueta tudo o que não é estratégia pedagógica. Agrupar o ecrã
  por família, e mostrar `article`/`citation`/`designation` por medida (já
  presentes no payload, ainda não renderizados), é a fatia seguinte.
- **Ainda não existe alerta automático** que compare a estampa
  `legal_framework_code` de um registo com o framework que a data resolve. A
  incoerência é detetável (é para isso que a estampa serve), mas quem a quiser
  ver tem de a procurar.
- **Resolvido na versão de 2027:** `LegalMapping::level()` já não cai num nível «de hoje» — cada
  versão passa o nível explicitamente em `direct()`/`contextual()`, e `SupportMeasureCode` deixou de
  ter `level()`/`currentPortugueseLevel()`/`forLevel()`; qualquer leitura certa para o passado passa
  por `InterventionLegalFramework::levelFor()`. «Adicionar medida» na Caracterização resolve o
  enquadramento pela data de início da medida, e não por hoje.
- **O catálogo está triplicado**: o enum PHP, o `Rule::enum` da validação e a
  lista literal dentro do `CHECK` de `intervention_support_measures`. Uma medida
  nova custa uma migration (a de 2027 é `2026_12_11_000100`). É o preço de ter a garantia no motor de base de
  dados, e o CI (MySQL) é quem a verifica — o SQLite local ignora `CHECK`.
- **As adaptações ao processo de avaliação não são versionadas**: `evaluationAdaptations()` é a
  mesma lista nas duas versões (ver «Adaptações ao processo de avaliação»).
- **Sem itens `resource_support`.** CRI e apoios especializados não existem hoje
  no catálogo; acrescentá-los é uma decisão pedagógica, não técnica.
