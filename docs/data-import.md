# Restauro e importação segura de backup

Fatia 6, estendida na Fatia 6.1. Este documento descreve o **mecanismo** do
restauro — passos, autorização, transação, limpeza. O **esquema** do próprio
ficheiro — que coleções existem, o que cada uma transporta, o que cada
versão sabe restaurar — está em [docs/backup-schema.md](backup-schema.md).

O fluxo simétrico — gerar o ficheiro que este documento descreve como
restaurável — está em `App\Actions\DataExports\GenerateDataExport` e não
tem documento próprio; a Fatia 5 documentou apenas a política de retenção
associada, em [docs/data-lifecycle.md](data-lifecycle.md).

## Princípio

**É melhor não importar do que importar incorretamente.** Sempre que o
restauro encontrar um risco de perda de dados, quebra de isolamento entre
organizações, conflito irresolúvel ou ambiguidade de titularidade, a linha em
causa é classificada `invalid` e mostrada na pré-visualização — nunca
inferida, nunca escrita à força. O professor decide; o sistema propõe.

## O que é um backup do Lapispro

O ficheiro carregado é ou o ZIP completo que `GenerateDataExport` produz
(`technicalBackup()`), ou apenas o `backup-lapis.json` lá dentro,
carregado isoladamente. Extensões aceites: `.zip`, `.json`. Limite de
carregamento, verificado antes de qualquer leitura do conteúdo: 50 MB mais o
total das imagens facultativas para um ZIP
(`DataImportController::MAX_UPLOAD_KILOBYTES`), 20 MB para um
`backup-lapis.json` sozinho (`MAX_JSON_KILOBYTES`). Para as cópias com
fotografias chegarem à aplicação, os limites de carregamento do PHP
(`upload_max_filesize`, `post_max_size`) e do servidor web têm de aceitar pelo
menos 350 MB, com tempos limite adequados.

**O limite que vale é o do servidor** (`App\Support\Backup\UploadLimit`): o menor
entre o da aplicação, o `upload_max_filesize` e o `post_max_size` lidos em tempo
de execução e, quando configurado, o do servidor web
(`LAPIS_WEB_SERVER_MAX_UPLOAD_MB`, que o PHP não consegue ler). A página de
importação diz esse limite e recusa, antes de enviar, uma cópia maior; a
validação usa-o, com uma mensagem clara; um pedido maior do que o `post_max_size`
volta à página de importação com a explicação, nunca com um 413. Na exportação,
uma cópia maior do que esse limite é assinalada antes de descarregar (no aviso,
no painel da cópia protegida e na lista): não poderá ser reposta pelo
carregamento da aplicação neste servidor, continua a abrir fora dela, e a saída
é exportar sem fotografias.

## Schema version

Tabela completa e razão de cada versão em
[docs/backup-schema.md](backup-schema.md#versões-de-esquema).
`App\Support\Import\Backup\BackupSchemaCompatibility::for()` classifica a
versão declarada antes de mais nada acontecer — nenhum ponto do pipeline
ramifica com base em `schema_version`; uma coleção ausente de um backup mais
antigo resolve simplesmente para vazia. Não existe normalizador de versões
anteriores a 2 — não há nenhuma em circulação, então não foi construído
(§56 do briefing original foi deliberadamente deixado de fora).

A Fatia 6.1 subiu o `schema_version` de 3 para 4, acrescentando toda a
estrutura e factos de avaliação e acompanhamento pedagógico — o que antes
era sempre `unsupported` (elementos de avaliação, classificações) agora
restaura-se de facto. Backups v2/v3 já emitidos continuam legíveis.

## Upload → pré-visualização → confirmação

Três passos, três responsabilidades, nenhuma escrita pedagógica antes da
terceira:

1. **Upload** (`POST /data-imports`) — guarda o ficheiro no disco privado
   (`data-imports/`, nunca `public`), lê-o, valida-o e constrói o
   `canonical_snapshot`. Cria uma linha `data_imports` com estado
   `validated`. Nada pedagógico é escrito aqui.
2. **Pré-visualização** (`GET /data-imports/{ulid}`) — reconstrói o plano de
   importação **de novo, a cada visita**, contra o estado atual da base de
   dados — nunca contra uma versão em cache. Mostra, por domínio, quantas
   linhas são novas / existentes / em conflito / inválidas / não suportadas.
   As linhas que o validador recusou no upload (e que por isso nunca entram
   no conteúdo canónico) também contam como inválidas e aparecem em «Pontos
   a rever» com o motivo, em todas as visitas. Desde a 0.155.1 ficam
   guardadas em `canonical_snapshot.validation_issues`, só como descritor:
   domínio, o `ulid` quando é um ULID válido, e a frase fixa do validador.
   A linha recusada em si nunca é guardada, e o seu texto nunca aparece.
   Antes disso, `edit()` reconstruía o plano sem elas e as recusas
   desapareciam da pré-visualização. Desde a 0.157.0 isto vale também para as
   linhas filhas sem identidade própria (pontuações, alocações de itens a
   domínios, pesos de domínios e de períodos, perguntas e respostas de
   autoavaliação, aulas canceladas): o plano já não as salta, entram na
   contagem de inválidas do domínio e aparecem em «Pontos a rever» com o nome
   do domínio e a frase do validador — nunca o conteúdo da linha recusada. O
   que se escreve não muda: só as linhas `new` são gravadas.
3. **Confirmação** (`POST /data-imports/{ulid}/confirm`) — reconstrói o
   plano **outra vez**, agora dentro de uma transação com a linha
   `data_imports` e a organização de destino bloqueadas (`lockForUpdate`), e
   escreve apenas as linhas classificadas `new`.

Rebuilder duas vezes (preview e confirmação) e nunca confiar num plano
antigo é o que torna o mesmo backup seguro de importar duas vezes, e o que
fecha a corrida de dois pedidos de confirmação em simultâneo — o segundo
encontra `canBeConfirmed() === false` sob o mesmo bloqueio e recusa.

## Cópias protegidas com palavra-passe

O carregamento aceita também a cópia protegida (`EncryptedBackup`, descrita em
[backup-schema.md](backup-schema.md)). O campo `secret` leva a palavra-passe **ou** a chave
de recuperação: um valor com a forma de uma chave é tentado primeiro como chave e, se não
abrir, como palavra-passe. Sem segredo, ou com um que não abre a cópia, a resposta é um erro
no campo do segredo; uma cópia alterada é «danificada». A cópia aberta é um ficheiro
temporário ao lado do carregamento, lido como qualquer outra cópia e apagado logo a seguir;
o ficheiro guardado até ao fim da importação é o protegido, e a análise do ficheiro
(`canonical_snapshot`) fica, como em qualquer restauro, cifrada com a chave da aplicação até
confirmar, cancelar ou expirar. O evento `data_import.uploaded` diz se a cópia vinha
protegida.

## Segurança de ficheiro

`App\Services\Import\Backup\ReadBackupUpload` nunca chama
`ZipArchive::extractTo()` — lê apenas a entrada `backup-lapis.json` via
`getFromName()`, depois de validar o arquivo entrada a entrada:

- **Zip Slip**: qualquer nome de entrada com `..`, ou que comece por `/` ou
  `\`, rejeita o ficheiro inteiro. Testado com travessia de diretório,
  caminho absoluto Unix e caminho absoluto Windows.
- **Zip Bomb**: máximo 500 entradas; máximo 20 MB descomprimidos por
  entrada; máximo 50 MB descomprimidos no total. Os limites são lidos do
  `stat` de cada entrada — nunca é preciso descomprimir para os aplicar.
- Ficheiro corrompido, ou ZIP sem `backup-lapis.json` lá dentro: rejeitado
  com uma mensagem em português, nunca um erro técnico. Isto inclui uma
  entrada cujos bytes já não batem certo com a soma de verificação do ZIP
  (ficheiro alterado ou danificado depois da exportação): o aviso que o
  `ZipArchive` levanta é tratado como «O backup está danificado.» (v62; antes
  saía uma página de erro).
- Os limites contam **todas** as entradas do ZIP — a folha de cálculo, os PDF
  dos relatórios finalizados e os blocos das pautas, não só o
  `backup-lapis.json`. É por isso que a exportação omite as pautas e os
  momentos, inteiros, quando não cabem, e que as fotografias dos alunos não
  viajam (ver [backup-schema.md](backup-schema.md#o-que-nunca-é-importado)).

Depois disto, `App\Support\Import\Backup\SecretScanner` percorre o JSON
descodificado **antes** de qualquer whitelisting, à procura de qualquer
chave — a qualquer profundidade — que contenha `password`, `remember_token`,
`two_factor`, `passkey`, `session`, `api_key`/`api_token`, `smtp`,
`invitation_token`, `token_hash`, `token`, `csrf`, `encryption_key`,
`app_key` ou `secret`. Encontrar uma só destas rejeita o ficheiro inteiro —
um genuíno backup do Lapispro nunca as contém a esta profundidade, e o custo de
um falso positivo (pedir para tentar de novo) é seguro; o custo de um falso
negativo não seria.

`App\Services\Import\Backup\ValidateBackupPayload` é a segunda linha de
defesa, e a real: nunca copia uma chave não reconhecida para o
`canonical_snapshot`. Só os campos explicitamente listados por domínio (uma
lista de permissões própria para cada uma das coleções descritas em
[docs/backup-schema.md](backup-schema.md)) alguma vez chegam lá — o
`SecretScanner` é defesa em profundidade, não a única barreira.

## O que é efetivamente restaurado

Desde a Fatia 6.2, todo o grafo pedagógico — anos letivos, disciplinas,
turmas, alunos, inscrições, períodos letivos, escalas, tipos de elemento,
domínios, perfis de avaliação e as suas versões, elementos de avaliação e
itens, pontuações, classificações, autoavaliações, registos pedagógicos,
estratégias e medidas, e relatórios finalizados. Desde a v9 (schema_version
9), também aulas e assiduidade — grupos da turma, pertenças, o horário
recorrente, ocorrências canceladas, aulas, sumários, planificações e
assiduidade lançada. Desde a v13 (schema_version 13), também as observações
do professor no separador Resultados de um elemento de avaliação
(`results_analysis_notes`). Desde a v14 (schema_version 14), também os
registos do Caderno da turma (`class_notebook_entries`) — só o caderno de
quem exporta, e só restaurados na conta do próprio autor (a autoria é o que
decide quem lê um registo privado; ver a exceção em
[docs/backup-schema.md](backup-schema.md#caderno-da-turma-schema-v14)). Desde a v15
(schema_version 15), também o acompanhamento dos registos
(`record_followup_cases`, `record_followup_confirmations`): o alerta que cada
caso teve e as declarações «Registado no Inovar», ligadas aos registos por
ULID e nunca por id; um restauro não cria alertas nem notificações, e uma
declaração cujos registos não voltam entra como incompleta e diz-se assim
(ver [docs/backup-schema.md](backup-schema.md#acompanhamento-dos-registos-schema-v15)). Desde a v62, também a
caracterização do aluno e da turma, as decisões do professor por domínio, os períodos sem frequência de uma
disciplina (que entram no cálculo), os resultados externos, os acontecimentos do calendário e as sequências de aulas
do próprio, as exceções do calendário escolar, as marcas «são alunos diferentes» e a data de nascimento (ver
[docs/backup-schema.md](backup-schema.md#cópia-completa-schema-v62)). A referência coleção a coleção — o que cada uma
transporta e as regras de correspondência — está em
[docs/backup-schema.md](backup-schema.md); este documento mantém-se ao
nível do mecanismo.

Uma exceção permanece deliberada:

| Domínio | Comportamento |
|---|---|
| Resultados calculados (médias, evolução, estatísticas) | **Nunca exportados nem importados.** São sempre recalculados depois do restauro pelos serviços canónicos — ver o princípio em [docs/backup-schema.md](backup-schema.md) |

Anos letivos e disciplinas foram só correspondência até à Fatia 6.2, porque
o backup só transportava o rótulo/nome como texto — sem `starts_on`/
`ends_on` de um ano, sem código de uma disciplina — e inventar esses dados
violaria a mesma regra que proíbe inventar fórmulas de avaliação. A Fatia
6.2 estendeu primeiro o exportador com os dados reais, e só depois deixou
o importador criá-los: hoje seguem exatamente o mesmo padrão de identidade
e clonagem que qualquer outro domínio (secção seguinte).

## Identidade e o `ulid` global

Cada linha nova preserva o `ulid` original do backup (`forceFill()` antes de
`save()` — `HasUniqueIds` só gera um novo `ulid` quando o campo está
vazio). É isto que torna o mesmo backup idempotente: importado duas vezes, a
segunda vez encontra tudo como `existing` e não escreve nada.

Os `ulid` restauráveis têm unicidade **global**, não por organização. Quando
o `ulid` do backup continua a existir noutra organização, o plano faz uma
leitura cross-tenant apenas para detetar essa origem e procura, exclusivamente
no destino, uma linha com a chave natural ou de conteúdo documentada no
esquema. Uma correspondência idêntica é `existing`; dados divergentes são
`conflict`; sem correspondência, a linha é `new` mas o writer deixa o atributo
`ulid` vazio para o Laravel gerar uma identidade nova. A referência ao `ulid`
de origem existe apenas no plano em memória para ligar o grafo nessa execução.

Assim, um backup pode ser clonado para outra organização enquanto a origem
permanece intacta. A segunda importação no mesmo destino é idempotente pelas
chaves naturais/conteúdo, sem tabela persistida de mapeamento. Nenhuma linha da
organização de origem é atualizada, apagada ou reutilizada como destino.

## Conflitos — nunca merge silencioso

Uma linha cujo `ulid` já existe no destino, mas cujos dados divergem (rótulo
de turma diferente, código de aluno diferente, estado de inscrição
diferente), é classificada `conflict`. (Uma inscrição que só difere no estado,
e uma turma ou um aluno com a mesma identidade e dados alterados, têm regra
própria, descrita abaixo.) A pré-visualização mostra-a; a
confirmação **não a escreve por omissão** — nem substitui o registo existente,
nem cria um duplicado. Não existe mesclagem de campo a campo. A única exceção é
o restauro com substituição, uma opção expressa descrita a seguir.

### Restauro com substituição (opção expressa)

Por omissão o restauro só acrescenta. Quando o ficheiro traz registos que o
professor alterou **depois** da cópia, a pré-visualização mostra uma secção
«Registos alterados depois da cópia» e oferece repor os valores da cópia.

- **Domínios:** só três, os registos que se alteram por engano e se repõem sem
  arrastar mais nada (`BuildReplacementPlan`):
  - pontuações por questão (`student_item_scores`), escritas por `RecordScores`,
    o serviço da grelha, com as mesmas regras (estado do elemento, cotação
    máxima, aluno que já não frequentava na data do elemento);
  - comentários sobre um aluno num elemento (`instrument_student_comments`),
    quando é o mesmo par elemento–aluno;
  - o texto de um registo (`evidence_records.description`), quando é o mesmo
    registo: o mesmo aluno, a mesma turma e o mesmo tipo que na cópia (um
    texto nunca passa para o registo de outro aluno).
- **Só o que é do próprio:** uma pontuação lançada, um comentário escrito ou um
  registo criado por outro professor da turma fica como está, com o motivo.
- **Escolha por domínio:** uma caixa por domínio, desligada; a secção diz a data
  da cópia.
- **Ficam de fora:** as classificações confirmadas (corrigem-se por
  retificação, que guarda a história), os relatórios finalizados, a estrutura
  (perfis, elementos, questões, turmas, alunos) e tudo o que não é um registo
  do professor.
- **Pré-visualização:** contagens por domínio e até cinco exemplos com rótulos
  neutros (elemento, questão, turma e número do aluno; nunca nomes nem texto
  livre: um texto aparece como «texto atual» / «texto da cópia»), e as linhas
  que ficam como estão, com o motivo.
- **Confirmação explícita:** a caixa «Quero substituir estes N registo(s) pelos
  valores da cópia», um aviso de que os valores de hoje só se recuperam com uma
  cópia anterior (com a ligação para exportar uma antes), e a confirmação no
  diálogo («Confirmar e substituir»). O servidor exige `replace_confirmed` e,
  por domínio escolhido, a impressão digital dessa parte da pré-visualização
  (`replace[domínio]`). A impressão digital leva também o estado de hoje de cada
  linha (versão, resumo do texto, data da última alteração): uma edição feita
  depois da pré-visualização recusa a confirmação, e ao escrever cada linha é
  relida trancada e comparada. Nada é gravado; a importação continua
  confirmável.
- **Autorização por turma:** cada registo só é substituível se quem restaura
  puder escrever nessa turma agora — `SchoolClassPolicy::assess` para
  pontuações e comentários, `writeRecords` para registos (titular ou
  coprofessor; nunca observador nem turma arquivada). O plano só reconhece
  registos da organização de destino: nunca se substitui nada de outra conta.
- **Recuperação em caso de falha:** a substituição corre na mesma transação do
  restauro, depois dos outros escritores. Uma falha em qualquer ponto desfaz
  tudo o que a confirmação escreveu, inserções incluídas, e a conta fica como
  estava. Não há ficheiros nem serviços externos envolvidos, por isso não é
  precisa uma cópia prévia para repor.
- **Auditoria:** `data_import.replaced`, com as contagens por domínio e os ids
  das linhas substituídas (nunca os valores nem os textos), e
  `replaced_by_domain` em `data_import.completed`; as pontuações deixam também
  o `scores.recorded` da grelha. O resumo do restauro mostra quantos foram
  substituídos.

### Inscrição cujo estado mudou desde a exportação (issue #189)

Uma inscrição com a mesma identidade e **outro estado** (o aluno foi
transferido, saiu, concluiu — ou voltou a estar inscrito) continua a ser a
mesma inscrição. O estado da inscrição, a preservação do histórico e as
permissões são três coisas distintas
([product-direction.md §4.2](product-direction.md)), e o restauro trata-as em
separado:

- **O estado não é alterado.** A linha continua `conflict` (conta em
  «Alterados»: fica a versão atual) e leva `history_anchor`. Nenhum aluno é
  reinscrito, reativado ou retirado por um restauro, em nenhum sentido: um
  backup anterior a uma saída não a desfaz, e um backup anterior a uma
  reativação não volta a tirar o aluno da turma. `left_on`, o motivo e o número
  na turma também não mudam.
- **O histórico em falta é recuperado.** Tudo o que no backup depende dessa
  inscrição — pontuações, classificações, autoavaliações, registos, medidas,
  relatórios de aluno, comentários, assiduidade, pertenças a grupos,
  acompanhamento dos registos — é classificado contra a inscrição atual, como
  contra qualquer inscrição que já existe. O que falta na conta é `new` e leva
  `history_recovery`; o que já lá está fica como está (`existing`, ou `conflict`
  se foi alterado), sem duplicados e sem substituição.
- **Aplica-se a todos os estados** (`active`, `transferred_out`, `left`,
  `concluded`) e nos dois sentidos. O que torna a inscrição a mesma é a
  identidade; o que o restauro nunca pode fazer é movê-la.
- **A pré-visualização diz as duas coisas em separado**, numa secção própria:
  «Estado da inscrição — não é alterado» e «Histórico — é recuperado o que
  falta», com a contagem por tipo de registo. Estas inscrições deixam de
  aparecer em «Pontos a rever».
- **A autoria é a do backup**, pelas regras de sempre (um autor que não é quem
  importa fica por associar; nunca é atribuído a quem importa).
- **As regras de cada domínio continuam a aplicar-se**: o que é só do autor só
  é reposto ao autor, e o que o destino eliminou depois da exportação continua a
  depender de recuperação expressa.
- **Recuperar o histórico não autoriza novas avaliações.** O restauro só escreve
  o que estava no ficheiro; lançar avaliações a um aluno que já não frequenta a
  turma é outra decisão, com as suas regras ([domain-model.md §2.2](domain-model.md)).

O resumo da importação e o evento de auditoria `data_import.completed` levam
duas contagens — `history_reference_enrollments` e `history_records_recovered`
— e nunca que alunos nem que registos.

### Turma ou aluno cujos dados mudaram desde a exportação (issue #214)

É o caso análogo ao da inscrição, com a mesma arquitetura. O que decide é a
**identidade**, e só a identidade técnica é inequívoca:

- **Mesma identidade, dados alterados.** Considera-se a mesma turma ou o mesmo aluno
  quando o `ulid` do backup já existe **nesta organização**. Isto inclui uma
  turma que mudou de designação, que foi reativada ou que mudou a indicação de
  turma de apoio, e um aluno que mudou de código ou de nome.
  - A linha continua `conflict` (conta em «Alterados»: ficam os dados atuais),
    leva `history_anchor` e serve de referência ao que dela depende.
  - Nenhuma turma é renomeada nem muda de estado.
  - Nenhum aluno muda de nome ou de código, e nenhum é duplicado.
  - O que falta na conta volta como `new`, com `history_recovery`: inscrições,
    elementos de avaliação, pontuações, classificações, registos, medidas,
    relatórios, diário, horário e o resto.
  - O que já lá está fica como está.
- **Identidade ambígua.** Quando só coincide a chave de negócio (outra turma com
  o mesmo ano letivo, disciplina e designação; outro aluno com o mesmo código), a
  linha continua `conflict`, **sem** `history_anchor` e sem associação automática.
  O que dela depende no backup não é restaurado e aparece em «Pontos a rever».
  - O motivo diz-o: «Não é associada (associado) automaticamente».
  - O mesmo vale quando o `ulid` do backup existe noutra organização e a chave
    de negócio coincide, mas os dados diferem.
- **A pré-visualização** mostra estas turmas e alunos na mesma secção das
  inscrições da #189, em duas colunas:
  - «O que existe hoje na conta — não é alterado»;
  - «Histórico — é recuperado o que falta», com a contagem por tipo.

  O motivo diz o que mudou (a designação, o estado, o código, o nome), mas não
  mostra os valores. Um aluno aparece só pelo código: nem o nome atual nem o do
  ficheiro, para que uma identidade apagada na conta não reapareça por via do
  backup. Estas linhas deixam de aparecer em «Pontos a rever».
- **O resumo e o evento `data_import.completed`** levam
  `history_reference_classes` e `history_reference_students`, ao lado de
  `history_reference_enrollments` e `history_records_recovered`. São só
  contagens.
- **Continuam a aplicar-se as regras de sempre:**
  - uma turma arquivada, ou em que quem importa só observa ou não leciona,
    continua recusada antes de tudo isto;
  - a autoria é a do backup;
  - o que é só do autor só é reposto ao autor;
  - o que o destino eliminou continua a depender de recuperação expressa.
- **Unificação de alunos.** Um aluno que foi unido a outro depois da exportação
  é encontrado pelo registo que ficou e é tratado como existente, como antes.
  Esta regra não muda.

Uma segunda origem de "existente" independente do `ulid`: um aluno com o
mesmo `pseudonym_code`, ou uma turma com a mesma combinação
ano/disciplina/rótulo, também conta como conflito — não apenas duplicados
por identidade técnica.

## Plano

O restauro existe em todos os planos: as rotas `data-imports.*` exigem
`module:data_backup_restore`, que o Base, o Pro e o Institucional incluem
(migração `2027_04_05_000100`, que publica a versão seguinte de cada plano sem
alterar as anteriores; quem contratou uma versão anterior recebe a chave pela
regra de `ExtendedToEarlierVersions`). A chave continua na rota para que uma
subscrição caducada ou suspensa, ou um bloqueio explícito, fechem o assistente.
O histórico das exportações anteriores é uma chave própria,
`data_backup_history`, do Pro e do Institucional.

## Organização de destino, tenancy e autorização

A importação escreve sempre na organização atualmente resolvida
(`CurrentOrganization`) — nunca numa organização escolhida pelo conteúdo do
próprio backup. `DataImportPolicy::create()` é ao nível de membro, o mesmo
nível de `SchoolClassPolicy::create()`: um restauro é, em substância, criação
de turmas/alunos/inscrições em massa, e esta aplicação nunca reservou essa
ação ao dono.

Ver, confirmar e cancelar uma importação são restritos a quem a pediu
(`requested_by`) — mesmo o dono da organização não pode agir sobre a
importação de outro membro. Uma organização diferente da que pediu nunca
encontra a linha (o âmbito global por tenant devolve 404, não 403).

**O dono institucional não ganha acesso pedagógico global só por
importar.** Numa organização institucional, toda turma criada por um
restauro fica sem professor atribuído — exatamente como qualquer turma
criada manualmente sem ninguém a lecionar ainda —, visível em
`SchoolClass::needingReassignment()` e em `/classes/reassignment`. Numa
organização pessoal, o próprio importador é atribuído automaticamente como
professor, porque nesse contexto não há mais ninguém a quem atribuir.

Bloqueado durante impersonação (`RefusesDuringImpersonation` — nenhuma ação
de suporte pode carregar, confirmar ou cancelar um restauro em nome de
outra pessoa) e durante uma janela de encerramento de conta ou de
organização (`EnsureAccountIsOperational` — ao contrário da exportação,
o restauro **não** está na lista de exceções permitidas durante o
encerramento). Ler a pré-visualização continua sempre permitido nos dois
casos — só a escrita é bloqueada.

### O restauro respeita o papel na turma

Uma turma que **já existe** (reconhecida pelo `ulid` ou pela chave de negócio)
só recebe dados do restauro se o utilizador a puder alterar. Caso contrário a
linha da turma fica `invalid`, com a razão, e nada é escrito nela — as linhas
que dependem dela ficam por restaurar e o resto do ficheiro restaura-se:

- **arquivada**: «Turma arquivada: reative-a antes de restaurar dados para ela.»
  (uma turma arquivada não aceita novas inscrições nem avaliações; a reativação
  é um ato expresso);
- **só observada**: «Só observa esta turma: não pode restaurar dados para ela.»;
- **não lecionada** (numa organização institucional, por quem não é o
  responsável da organização): «Não leciona esta turma: não pode restaurar dados
  para ela.»

Mantêm-se como estavam: organizações pessoais, o responsável da organização, e
as turmas que o próprio restauro cria.

## O que nunca é importado

Nunca, independentemente do que o ficheiro contenha:

- Membros, convites, ou o dono da organização
- Contas de utilizador (`users`) — restaurar dados pedagógicos não é
  restaurar pessoas
- Palavras-passe, segredos de 2FA, passkeys, tokens de sessão ou de convite
- Configuração de plataforma: planos, módulos, entitlements, SMTP, escalas
  de sistema

Estas exclusões não dependem só do `SecretScanner` — `ValidateBackupPayload`
nunca sequer whitelist um campo destes domínios para começar. O
`SecretScanner` é a rede de segurança para o caso de um destes campos
aparecer onde não devia.

## Transação e idempotência

`App\Actions\DataImports\ExecuteDataImport::execute()` corre inteiro dentro
de `DB::transaction()`. Qualquer falha a meio — uma restrição de unicidade
inesperada, uma linha corrompida que passou a validação de campo mas colide
na escrita — reverte tudo o que essa execução teria criado; nunca fica uma
turma restaurada sem os alunos que a acompanhavam. A linha `data_imports`
fica com estado `failed` e uma mensagem em português; o detalhe técnico vai
para `storage/logs/laravel.log`, nunca para o ecrã.

Importar o mesmo backup duas vezes não cria duplicados: a segunda execução
reconstrói o plano contra o estado já restaurado pela primeira, encontra
tudo `existing`, e não escreve nada.

## Limpeza e retenção

O ficheiro carregado expira ao fim do mesmo prazo que uma exportação de
dados fica disponível (`RetentionPolicy::dataExportAvailabilityHours()`,
hoje 24h) — reaproveitado deliberadamente, para não introduzir um segundo
número de configuração a explicar. `php artisan data-imports:prune`, agendado
de hora a hora junto dos restantes comandos de limpeza do produto, fecha
(`cancelled`) qualquer importação ainda aberta passado esse prazo e remove o
ficheiro do disco; numa segunda passagem, remove também qualquer ficheiro
órfão com mais de um dia sem nenhuma linha `data_imports` a apontar para
ele.

### A análise do ficheiro (`canonical_snapshot`) — cifrada e com prazo (0.332.2, B-3)

Até à 0.332.2 o `canonical_snapshot` nunca era apagado e ficava em JSON em
claro: uma segunda cópia, sem prazo, de tudo o que o backup trazia — nomes e
números dos alunos e dos estudantes do superior, observações, justificações,
emails de autores. Passou a ser:

- **cifrado em repouso** (`App\Casts\ProtectedImportSnapshot`): a coluna
  continua JSON, sem migração, e guarda uma string `"lapis-enc:gz1:…"` — o JSON
  comprimido e cifrado com a chave da aplicação. A leitura tolera a forma antiga
  em claro, para que uma sessão validada antes da atualização continue
  confirmável dentro do prazo. Uma forma que esta instalação não consegue abrir
  lê-se como nula, é registada só pelo id, e o restauro é **recusado** (passa a
  `failed`) — nunca «restaurado» com nada;
- **temporário**, por estado:

| Estado | O que fica | Até quando | Como se apaga |
|---|---|---|---|
| `validated` dentro do prazo | ficheiro + análise cifrada | `expires_at` (24h) | — continua a servir o `ExecuteDataImport` |
| `validated` fora do prazo (abandonado) | nada | próxima passagem do prune | passagem 1 (com o ficheiro) ou 3 (ficheiro já ausente) → `cancelled`; se o ficheiro não sair, a análise sai na mesma e o estado espera pela nova tentativa |
| interrompido a meio da escrita | igual a `validated` | — | a transação desfaz-se; segue a linha acima |
| `imported` | resumo (contagens e a indicação das pautas omitidas), auditoria, impressão digital | — | análise apagada **na mesma escrita** que fecha a sessão (`ExecuteDataImport`) |
| `failed` | idem, sem resumo | — | análise apagada no `catch` do `confirm()`, sem depender do ficheiro |
| `cancelled` | idem | — | análise apagada no `destroy()`, sem depender do ficheiro |
| qualquer final que ainda tenha análise cifrada | — | — | passagem 3 do prune, em qualquer idade |
| **análises anteriores à 0.332.2 (em claro)** | ficam como estavam | — | **só** com `php artisan data-imports:prune --retroactive`, corrido à mão, uma vez, com autorização expressa do responsável: é eliminar dados históricos (CLAUDE.md §31). O prune agendado reconhece-as pela forma e não lhes toca |

A consequência assumida: o «registo do que o backup dizia» deixa de existir
depois da sessão — incluindo os emails de autores que não foi possível mapear
(ver `2026_09_22_000100_let_an_imported_record_keep_an_unresolved_author`). A
proveniência que fica é o resumo, a impressão digital e a auditoria.

As grelhas de correção (`correction_imports.canonical_snapshot`) têm o mesmo
padrão antigo e **não** são tratadas aqui.

Confirmar ou cancelar uma importação apaga o ficheiro imediatamente,
independentemente do prazo — não há razão para manter um backup em disco
depois de já ter sido lido para a base de dados, ou depois de o professor
ter desistido dele.

## Auditoria

`data_import.uploaded`, `data_import.completed`, `data_import.failed` e
`data_import.cancelled` — gravados via `App\Services\Audit\AuditLog`, na
organização de destino, com o utilizador que pediu como causador.

## Limitações conhecidas e dívida futura

Deliberadamente fora do âmbito desta fatia (ver §101 do briefing original):

- Correspondência difusa de alunos (por nome semelhante, por exemplo) — só
  correspondência exata por `ulid` ou `pseudonym_code`
- Resolução interativa de conflitos campo a campo — hoje é tudo-ou-nada por
  linha
- Restauro de membros, convites, ou do dono da organização
- Criação automática de contas de utilizador
- Importação de backups de terceiros fora do formato do Lapispro
- Assinatura criptográfica do backup (o ZIP só tem a soma de verificação de
  cada entrada: deteta um ficheiro danificado, não uma alteração feita à mão
  que mantenha o JSON válido)
- A cópia protegida com palavra-passe usa a derivação do formato ZIP (PBKDF2-SHA1, 1000
  iterações) na porta da palavra-passe: é tão forte como a palavra-passe escolhida (mínimo
  de 12 caracteres); a chave de recuperação, aleatória, não tem essa fraqueza
- Restauro com substituição só para pontuações, comentários sobre alunos e o
  texto dos registos; o resto de um registo alterado depois da cópia continua a
  ficar como está

Dívida futura específica do esquema pedagógico (`ReportTemplate`,
`calculation_snapshot_id` histórico, `enrollment_instrument_applicability`)
está documentada em
[docs/backup-schema.md](backup-schema.md#dívida-futura-fora-do-âmbito-desta-fatia-de-propósito).
