# Pautas de Avaliação — o que sai em ficheiro

Quatro coisas diferentes saem da Pauta de Avaliação, e confundi-las é a
maneira mais fácil de escrever no passado. Este documento diz o que cada uma
é, de onde tira os números, e o que não pode fazer.

## As quatro saídas

| Saída | Rota | Origem dos números | Deixa registo? |
|---|---|---|---|
| **Impressão** | nenhuma (`@media print` no próprio ecrã) | a pauta viva, respeitando os toggles. Por omissão em **«Numa página»** (0.191.1): a folha compacta — uma célula por domínio «78,0% · B», siglas, 7,5 pt a encolher até caber numa A4 horizontal; a apreciação dos domínios sai sempre, mesmo com o detalhe desligado no ecrã. Em **«Como no ecrã»** sai a grelha tal como está (WYSIWYG). O seletor é lembrado no browser (`lapis:print-layout:evaluation-sheet`) | não |
| **CSV / Excel da pauta atual** | `evaluation-sheets.csv` · `evaluation-sheets.xlsx` | a pauta viva, **sempre completa** (os toggles não chegam ao servidor) | auditoria |
| **CSV / Excel de um momento guardado** | `evaluation-sheets.snapshot.csv` · `.xlsx` | **só o payload congelado** | auditoria |
| **Grelha do Inovar** | `evaluation-sheets.inovar.*` | uma pauta guardada, escrita na grelha da escola | histórico + ficheiro imutável |

A impressão e o ficheiro de dados seguem regras **opostas de propósito**: uma
folha impressa que ignorasse o que o professor escolheu ver seria a ferramenta a
discordar dele; um ficheiro de dados que omitisse colunas em silêncio conforme o
ecrã seria uma armadilha para quem o abre uma semana depois.

## A regra que não pode cair

**O ficheiro de um momento representa esse momento.**

O professor atribui 3 a 10 de novembro e guarda. A 12 muda para 4. A partir daí:

- a **pauta atual** diz 4 — a decisão é sempre reeditável enquanto houver
  autorização, e guardar, exportar ou ter histórico não a fecham;
- o **ficheiro do momento de 10** continua a dizer 3, byte a byte, para sempre;
- quem quiser o 4 em arquivo **guarda um momento novo** e exporta esse.

Isto é fácil de partir por distração: bastaria o exportador chamar
`BuildEvaluationSheet` «para ter os dados frescos». Por isso a separação é
**estrutural** e não um hábito:

- [`EvaluationSheetSnapshotExportController`](../app/Http/Controllers/EvaluationSheetSnapshotExportController.php)
  **não recebe** `BuildEvaluationSheet`, nem o calculador, nem a escala. Recebe
  um escritor e um payload. O presente não está na sala.
- [`EvaluationSheetDocument::fromSnapshot()`](../app/Services/Assessment/Export/EvaluationSheetDocument.php)
  lê o payload e mais nada — nem sequer a paleta de cores de hoje, porque a cor
  que estava no ecrã viajou com a fotografia.
- `EvaluationSheetSnapshotExportTest` exercita a regra **e** verifica-a nas
  assinaturas dos ficheiros.

## A percentagem no ficheiro é truncada, não arredondada

A menção sai do valor normalizado SEM arredondar (limiares 19,5 / 49,5 / 69,5 /
89,5). Se a percentagem se escrevesse arredondada, 49,46 leria-se «49,5» ao lado
de «Insuficiente», e o ficheiro pareceria contradizer-se. Por isso o CSV, o
texto da pauta em papel e as células numéricas do Excel (pauta e Quadro Síntese)
mostram a percentagem normalizada **cortada** a uma casa (`PercentageDisplay`):
49,46 sai 49,4. O valor guardado e a proposta não mudam; pesos e outras
percentagens que não são resultados mantêm o seu formato.

## Uma forma, duas origens

`EvaluationSheetDocument` é a forma partilhada. As colunas do ficheiro da pauta
atual e as do momento guardado são **as mesmas de propósito**: um professor que
junte os dois num mesmo livro está a comparar dois momentos, e colunas
desalinhadas tornariam isso adivinhação. O que nunca se cruza são as origens —
`fromLiveSheet()` e `fromSnapshot()`.

**Dois formatos de CSV.** O CSV abre-se por duplo clique no Excel em português, por
isso o formato de omissão usa `;` como separador de campos e `,` como separador
decimal (`CsvDialect::Portuguese`). O CSV convencional — `,` entre campos e `.`
nas casas decimais — continua disponível com `?formato=convencional`
(`CsvDialect::Conventional`), em ambas as rotas (`evaluation-sheets.csv` e
`evaluation-sheets.snapshot.csv`); qualquer outro valor cai no formato de
omissão. **Só muda a formatação, nunca os valores** (percentagens e valor na
escala têm os mesmos dígitos); o BOM e o nome do ficheiro são os mesmos. A
auditoria regista o dialeto em `csv_dialect`. O motor de cálculo não é tocado.

No ficheiro, a **proposta** e a **decisão** têm colunas separadas. Num CSV não há
negrito nem itálico, e a distinção que o ecrã faz pela tipografia só a estrutura
a pode fazer aqui; «Origem do nível» di-lo por palavras.

Isso vale para o juízo global **e para cada domínio**. Cada domínio sai em três
colunas — `Percentagem`, `Apreciação`, `Proposta do Lapispro` — mais
`Origem da apreciação` no CSV:

| Coluna | O que é |
|---|---|
| `X — Percentagem` | o **quantitativo calculado** pelo motor. Não muda por causa de decisão nenhuma. |
| `X — Apreciação` | o que **vale**: a decisão do professor quando existe, a proposta quando não existe. |
| `X — Proposta do Lapispro` | a banda em que o quantitativo caiu, **sempre preservada**. |
| `X — Origem da apreciação` | «Decisão do professor» ou «Proposta do Lapispro», dito por palavras. |

**Quantitativo calculado ≠ apreciação decidida.** São três afirmações distintas
e simultaneamente verdadeiras: 47,5% é o que o motor apurou, «2» é o que o
Lapispro propõe, «3» é o que o professor decidiu. Nenhuma apaga as outras, e o
professor não altera nenhuma das duas primeiras — só a sua.

Uma pauta guardada antes de esta decisão existir não traz as chaves
`decided_*`, e a ausência delas **é** a informação: ninguém se pronunciou. O
ficheiro histórico continua a dizer exatamente o que dizia.

O que é proposta e o que é decisão — no global e por domínio — está em
[evaluation-sheet-decisions.md](evaluation-sheet-decisions.md).

## Guardar consolida um momento (E08)

**Guardar uma pauta é consolidar um momento** — sem segunda operação
([product-direction §3.2.5](product-direction.md)). Na mesma transação, o
Lapispro guarda a pauta no âmbito que o professor escolheu, captura a pauta
**companheira** no outro âmbito (período ↔ acumulado) com o mesmo título, data
de referência e autor, e cria o cabeçalho do momento (`assessment_moments`,
[domain-model.md §10.8](domain-model.md)) que aponta para as duas. A
companheira é capturada pelo **mesmo** `CaptureEvaluationSheet` (adaptador
`snapshot`, sem ficheiro): não há um segundo motor nem uma terceira cópia dos
resultados. Se a companheira falhar, falha tudo e nada fica a meio.

- **A exportação para o Inovar** consolida da mesma maneira (`origin =
  inovar_export`): a pauta com ficheiro é a do período, a companheira é a
  acumulada. A ordem ficheiro/base de dados não mudou — o ficheiro é escrito
  primeiro e removido se o registo, a companheira ou o cabeçalho falharem.
- **Um momento guardado pelo Inovar vê-se no Quadro Síntese e na linha
  temporal.** A intercalar consolidada pela exportação aparece como as outras
  fotografias, lida só do payload congelado e identificada («guardada com a
  exportação para o Inovar»). É apenas informativa: nunca é fonte do que se
  exporta ([product-direction §3.10](product-direction.md)). Se o mesmo momento
  tem uma pauta própria e uma do Inovar, aparece uma só entrada (a versão em
  vigor mais recente).
- **A companheira nunca aparece solta.** O histórico lista momentos; cada um
  mostra as duas leituras, com as mesmas saídas (CSV, Excel, grelha para
  imprimir, e o ficheiro do Inovar na leitura que o tem).
- **O tipo do momento** vem do separador (intercalar) e do título: o título
  estrutural sugerido para o período é um final de período; um título escrito
  pelo professor é um momento personalizado.
- **Intervalo personalizado (E08, v28).** Com um título «Outro…», «Definir
  intervalo de datas» dá ao momento o seu `[De, Até]`, e a data de referência é a
  data final. A leitura circunscrita conta só os elementos aplicados entre as duas
  datas (no âmbito do período, se cabe numa unidade; com as regras do acumulado até
  à unidade da data final, se atravessa); a acumulada vai do início do ano até à data
  final. As duas pautas levam `payload.interval` (v4) e as colunas
  `interval_starts_on`/`interval_ends_on`, **não trazem classificação nem decisão**
  e nunca contam como a pauta da unidade: o CSV, o Excel e a grelha dizem, onde
  identificam o âmbito, «Intervalo personalizado: 3 nov – 12 dez 2026 · Leitura
  circunscrita ao intervalo» (ou «… · Leitura acumulada do ano (até 12 dez 2026)»).
- **Não fecha nada.** A pauta atual, as classificações e os elementos continuam
  editáveis exatamente como antes; o que se guardou não muda.
- **Retificar** um momento cria a versão seguinte, com motivo (as duas pautas
  são capturadas de novo a partir do estado de hoje), e deixa a anterior
  preservada como substituída. Se nada mudou, recusa-se.
- **Pautas guardadas antes desta versão** não têm cabeçalho: continuam a abrir
  como sempre e aparecem no histórico como «guardadas antes da consolidação
  histórica».
- O que a lista de utilização conta não muda: a companheira não é uma ação nova.
- **Final do ano letivo.** Guardar a pauta da **última** unidade temporal com o
  título estrutural do final de ano («Final do ano letivo» + o rótulo do ano
  letivo, que a lista oferece só nessa unidade) consolida um momento
  `year_final` com as mesmas duas leituras dessa unidade. Noutra unidade esse
  título é apenas um título personalizado.
- **Publicar classificações** consolida o final do período, se ainda não houver
  um válido (origem `classification_publish`), sem pedir mais nada ao professor;
  se a captura não for possível a publicação segue e o momento continua a
  sugerir-se na Pauta e no histórico.
- **Sugestões.** A Pauta avisa, discretamente, quando o final da unidade aberta
  (ou do ano) terminou sem ser consolidado, e o histórico lista os momentos
  formais do ano com o seu estado. É uma leitura do calendário e dos momentos
  válidos: nada é criado por abrir uma página.
- **Versões substituídas** não entram em leituras analíticas nem em listas para
  escolher; continuam a abrir-se e nada se reescreve.

## A autoavaliação no ficheiro: de que critérios vem

A coluna de autoavaliação (a global e a de cada domínio) escreve o que a célula
mostra e, quando **não** vem dos critérios atuais da turma, **de onde vem** — um
«70%» respondido numa escala de percentagem nunca pode ler-se como um 70 da
escala de hoje. Um só ajudante,
[`SelfAssessmentReading::exportText()`](../app/Services/Assessment/SelfAssessmentReading.php),
serve o CSV e o Excel:

| Leitura | Célula |
|---|---|
| critérios atuais | o valor: `4`, `70%`, `15,5` |
| `previous_criteria` | `70% (critérios anteriores: Avaliação final · versão 1 · Percentagem (0 a 100))` |
| `earlier` (a nova autoavaliação não tem proposta global) | `anterior: 70% (critérios anteriores: …)`, ou `anterior: 4 (critérios: …)` se os critérios eram os atuais |

Nada é convertido nem comparado. Um momento guardado antes de estas chaves
existirem (`display`, `previous_criteria`, `criteria`, `earlier`) exporta o
código, como sempre exportou: o ficheiro histórico continua a dizer exatamente o
que dizia.

## A grelha do Inovar: de quem é cada linha

É a pergunta mais perigosa deste fluxo. Uma menção escrita na linha errada sai
da escola como se fosse a nota daquela pessoa, e ninguém a apanha a ler. Por
isso a resposta é **por confiança** e não por uma chave só —
[`InovarStudentMatcher`](../app/Services/Export/InovarStudentMatcher.php).

| Confiança | Quando | O que acontece |
|---|---|---|
| **Forte** | o N.º de processo coincide dos dois lados; ou o nome coincide no primeiro e no último e não há outro candidato | o Lapispro escreve |
| **Provável** | o nome é forte mas o N.º de processo diverge; ou o número aponta uma pessoa e o nome outra | diz quem acha que é, e **espera** |
| **Ambígua** | dois candidatos plausíveis | não sugere nenhum: o professor escolhe |
| **Sem correspondência** | nada bate certo | a linha fica **exatamente como estava** — nunca um zero, nunca um F |

**O N.º de processo deixou de ser requisito.** É um sinal forte quando existe
dos dois lados; quando o Lapispro não o tem, não penaliza — o nome responde à
mesma pergunta. Uma turma escrita à mão exporta.

**Nome forte é primeiro e último**, depois de normalizar acentos, maiúsculas,
hífenes, apóstrofos e partículas («de», «do», «da»…). Nomes do meio podem
existir só de um lado ou estar abreviados: «Álvaro Manuel Simões» ↔
«Alvaro Simões». O que **não** existe é aproximação — «Martins» e «Martin» não
correspondem, nem sequer como sugestão automática.

**A mesma matrícula nunca pode ser reclamada por duas linhas.** Irmãos com o
mesmo primeiro e último nome, uma linha duplicada: ambas passam a ambíguas, em
vez de uma delas levar a nota errada.

**A resposta do professor não é uma instrução.** Cada escolha é reavaliada
contra os candidatos que aquela linha admite; uma escolha fora dessa lista é
descartada e a linha volta a pedir resposta. O ficheiro é sempre relido do
disco.

**As colunas da grelha reconhecem-se pelo cabeçalho, sem aproximações.** A
comparação com os domínios do perfil ignora acentos, maiúsculas, espaços
repetidos e pontuação («Compreensão Oral», «COMPREENSAO ORAL» e
«Compreensão-oral» são o mesmo nome) e **mais nada**: nada de prefixos nem de
distância de edição
([`InovarHeaderName`](../app/Support/Export/InovarHeaderName.php)). Uma coluna
só se associa sozinha quando **exatamente um** domínio tem aquele nome e
nenhuma outra coluna o reclama. Os cabeçalhos «Nível» e «Classificação» (por
exemplo «NIVEL», «Classificação final») não são domínios: são candidatos à
**coluna do nível**, sugerida no ecrã mas só preenchida depois de o professor a
escolher e de incluir o nível — sem confirmação expressa nada lhes é escrito.

**Uma coluna sem correspondência única pergunta-se.** Sem nenhum domínio, com
vários, ou duas colunas com o mesmo nome: o professor associa-a a um domínio do
perfil da turma ou escolhe «Não preencher esta coluna», que a deixa exatamente
como está no ficheiro. A escolha viaja da revisão para a confirmação como as das
linhas (`column_mappings`) e **o servidor revalida-a sempre**: só vale um
domínio do perfil desta turma, cada domínio só pode ter uma coluna (também não
vale um que outra coluna já reconheceu pelo nome), e uma coluna já reconhecida
não é reatribuída. O que falhar é descartado e a coluna continua por responder.

**O que bloqueia** são três coisas: uma coluna que ainda não foi associada nem
mandada deixar (a mensagem diz o que fazer), uma escala sem correspondência
INOVAR, e um N.º de processo repetido dentro do próprio ficheiro. Uma linha por
identificar não é um erro — é uma pergunta —, mas nenhuma grelha sai enquanto
ela estiver em aberto.

## `inovar_code` é o valor exportado para o Inovar

As colunas qualitativas da grelha recebem o **`inovar_code` da banda**: `B`,
`MB`, `S`, `I`, `F`. Nunca o `code` da escala («4»), nunca o rótulo («Bom»).
`code` é o nome curto que a escala dá à banda e vale outra coisa na escala
seguinte; `label` é texto de autor que uma tradução parte. Uma escala sem
correspondência declarada **não é exportável**, e dizê-lo é a resposta —
inventar um código poria em frente de uma escola uma classificação que nenhuma
regra aprovada produziu ([`InovarCodeResolver`](../app/Services/Export/InovarCodeResolver.php)).

**Onde o professor decidiu a apreciação de um domínio, é a decisão dele que
viaja** — pelo `inovar_code` da banda decidida. Onde não há decisão, vai o valor
canónico de sempre; nada é inventado por causa disto.

A **coluna do nível** é outra coisa e continua a seguir a sua regra: leva o
`code` da escala («3», «4», «5»), que é o vocabulário dessa coluna, e só quando
o professor escolhe a coluna — nunca «a coluna a seguir aos domínios».

## A avaliação contínua é a referência do que se exporta

**Decisão pedagógica permanente de 2026-12-21**
([product-direction.md §3.10](product-direction.md)). Em qualquer momento
(intercalar, fim de período, trimestre ou semestre, fim de ano), o que se
escreve na grelha do Inovar tem como referência a **avaliação contínua formal**
até esse momento ([domain-model.md §6.4](domain-model.md)), com o perfil de
avaliação e as decisões do professor.

- **Não são fonte da exportação:** a fotografia de um intervalo (a avaliação
  intercalar ou a leitura circunscrita a um período), que é informativa, e o
  desempenho acumulado, que é analítico.
- **Os campos seguem o ficheiro da escola:** só a coluna do nível, só as
  apreciações por domínio, ou ambas.
- **O histórico não se recalcula:** os ficheiros, as companheiras e as
  fotografias já guardados continuam a dizer o que diziam.

**Estado.** Implementado. As colunas de domínio da grelha escrevem a banda da
**avaliação contínua por domínio** até à unidade exportada
([`ContinuousResultsSource`](../app/Services/Export/ContinuousResultsSource.php)):
o resultado próprio de cada domínio em cada unidade formal, do início do ano até
àquela (inclusive), ponderado pelo perfil através de
`ContinuousAssessment::forDomains`. Nunca uma média de médias acumuladas, nunca
uma unidade posterior, e uma unidade ou um domínio sem resultados nunca conta
como zero. Na primeira unidade a banda é a da própria unidade, por isso a
exportação do 1.º período ou semestre é a que sempre foi. O aviso de cobertura
sai da mesma leitura: avisa quando alguma unidade que entrou tem cobertura
parcial nesse domínio ou não tem resultado para ele; uma unidade em que o aluno
ainda não estava matriculado (entrada tardia, pelas datas de matrícula) não
avisa e nunca conta como zero. Onde o professor decidiu sobre o domínio no
período exportado, vai a decisão dele (âmbito período). **Na unidade que fecha
o ano**, a decisão final por domínio (âmbito acumulado nessa última unidade,
tomada na leitura anual do Quadro Síntese) substitui a banda contínua e tem
precedência sobre uma decisão de período dessa unidade; nas restantes unidades
uma decisão acumulada não conta. A decisão vem da mesma leitura que a banda
(`ContinuousAssessment::forDomains`), nunca de uma segunda. Numa
exportação **intercalar** a fonte é a mesma leitura à data de hoje, com os
resultados já disponíveis da unidade em curso; a fotografia da avaliação
intercalar guardada deixou de ser fonte e continua consultável como informação
(o ecrã antigo, aberto a partir dela, di-lo). O ecrã de preparação afirma «As
menções vêm da avaliação contínua até ao \<unidade\>» (na unidade final, «…, com
as decisões finais por domínio do professor»).

**O que fica registado.** Ao guardar a pauta da exportação, o payload congelado
leva `reading = continuous_assessment` e `reading_detail`: a unidade até onde a
leitura vai, as unidades formais que entraram e, por matrícula e domínio, a
banda e o código escritos, as unidades cujo resultado a compôs e se foi uma
decisão do professor (`decided_by_teacher`) e de que tipo (`decision_kind`:
`final_year` ou `period`). Sem migração; as exportações anteriores não têm a chave e
leem-se como sempre se leram.

A coluna do nível já leva a classificação atribuída pelo professor, que na
unidade que fecha o ano nasce da avaliação contínua.

## Depois de um restauro, a folha do Inovar não volta

O ficheiro Excel de uma exportação para o Inovar **não viaja no backup**
(`file_path` fica nulo). Não se regenera, e não por falta de vontade: a grelha
do Inovar precisa da grelha que a escola forneceu, da correspondência das linhas,
dos códigos Inovar e das escolhas do professor, que não estão no payload
congelado — e a geração lê sempre os resultados atuais, por isso uma folha
«refeita» não seria a daquele momento. Uma Pauta guardada com `adapter = inovar`
e sem ficheiro diz-o no histórico, nas leituras do momento e na Pauta aberta
(«Exportada para o Inovar. A folha Excel gerada na altura não está disponível…»),
passa a «Exportada para o Inovar» em vez de «Guardado» e nenhuma ação desses
ecrãs gera uma grelha do Inovar. O CSV e o Excel do Lapispro, lidos do payload,
continuam disponíveis.

## O Excel é do Lapispro, não é a grelha do Inovar

Servem coisas diferentes. A grelha do Inovar preenche o ficheiro que a escola
forneceu e o seu único critério é caber lá dentro. O Excel da pauta serve
arquivo e leitura humana, e por isso tem título, contexto e a leitura da própria
pauta: cabeçalho em dois níveis com os domínios agrupados, painéis fixos,
autofiltro, larguras próprias, números como números e níveis como texto.

**A cor identifica o domínio, nunca o desempenho.** É a mesma decisão da grelha
no ecrã: um verde ao lado de um número passaria a significar «bom», e o ficheiro
começaria a emitir juízos que ninguém escreveu. E nunca é a única informação —
cada domínio está escrito por extenso no cabeçalho.

## Levar a pauta para o Microsoft Teams

**Auditado a 2026-09-06: não existe qualquer infraestrutura Microsoft no
produto.** Nem Graph API, nem OAuth da Microsoft, nem OneDrive, nem SharePoint,
nem Socialite, nem App Registration, nem credenciais. `config/services.php`
tem Postmark, Resend, SES e um token de bot do Slack para notificações
internas — e mais nada. As únicas ocorrências da palavra «Microsoft» no código
são um namespace XML de VML no leitor de fotografias e uma menção legal ao dono
do GitHub.

Um «Enviar para o Teams» direto exigiria criar autenticação Microsoft de raiz —
App Registration, segredos, consentimento da organização, uma dependência
grande — o que é precisamente uma das decisões que o CLAUDE.md manda **não tomar
sem perguntar**. Fica por implementar, e deliberadamente.

O que já está pronto:

- **CSV e XLSX são formatos que o Teams abre nativamente.** Um professor
  descarrega o ficheiro e larga-o no canal ou na equipa — que é hoje o caminho
  real, e não precisa de nada da nossa parte.
- **O ponto de extensão está desenhado.** A cadeia é
  `EvaluationSheetDocument` → escritor (`…CsvWriter` / `…XlsxWriter`) → bytes →
  resposta HTTP. Um destino futuro entra no último passo e em mais lado nenhum:
  um `EvaluationSheetDestination` com um método que recebe o documento (para o
  nome e o contexto) e os bytes, e devolve onde ficaram. O controlador passaria
  a escolher entre «descarregar» e «enviar para \<destino\>»; nem o documento nem
  os escritores mudam uma linha.
- **O que faltaria** é só a autenticação e a escolha do destino (equipa, canal,
  pasta) — nenhuma das duas é uma decisão técnica desta fatia.
