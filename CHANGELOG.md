# Changelog — Lapispro

Formato: [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/). Versão semântica pré-1.0 enquanto as fases são construídas.

> **Nota de marca.** O produto chamou-se LÁPIS até à versão 0.78.0. As entradas
> anteriores a 0.79.0 mantêm o nome com que foram escritas: um changelog é um
> registo do que aconteceu, e reescrevê-lo apagaria a própria mudança de marca.

> **Nota de reconciliação técnica (0.85.0).** Existiram **duas versões 0.82.0
> distintas**, em linhagens paralelas que nunca se viram: uma comercial, que
> chegou a produção, e uma de pesquisa do Centro de Ajuda, sobre a qual seguiram
> a 0.83.0 e a 0.84.0. Não eram o mesmo release e não são aqui apresentadas como
> se fossem — os dois corpos estão preservados abaixo sob a entrada 0.82.0,
> cada um sob o título da frente a que pertenceu. A 0.85.0 é o primeiro
> release em que as duas linhagens voltam a ser uma só.

> **Nota de reconciliação (0.99.5).** Entre 2026-08-29 e 2026-08-30 correram
> **duas linhas em paralelo** a partir da 0.88.0: uma de produto (0.89.0 →
> 0.91.0 — condições comerciais e lugares Fundador, diretório de alunos, contas
> de teste), publicada e instalada em produção; e uma do site público (0.89.0 →
> 0.99.4 — landing, multi-página, SSR, SEO). Os números repetem-se porque cada
> linha os atribuiu sem ver a outra. A 0.99.5 funde as duas. As entradas da
> linha do produto ficam com os números com que foram publicadas e instaladas
> (0.89.0, 0.90.0, 0.91.0); as da linha do site, que nunca saíram desta
> máquina, foram renumeradas para **0.91.1 a 0.91.4** — um número de versão é
> único por definição, e `ReleaseVersionTest` afirma-o.

## [0.226.0] — 2026-12-09

> **Uma turma arquivada só se consulta.** Fecham-se as escritas que continuavam abertas numa turma
> arquivada, a lista «Prepare o ano letivo» pode ser dispensada e as grelhas de correção seguem o ano
> letivo escolhido. Aplicação das decisões de 2026-12-09 (product-direction 9.10). Sem migrações.

### Adicionado

- **Dispensar a lista «Prepare o ano letivo»:** havendo um ano letivo, a lista pode ser dispensada no
  Painel e volta a pedido, em «Mostrar preparação do ano». A escolha é guardada neste browser, por
  pessoa, organização e ano letivo (um ano novo volta a mostrá-la). Sem ano letivo não se dispensa.
- **Grelhas de correção por ano letivo:** a lista mostra os elementos do ano letivo escolhido na barra
  superior, com «Ver todos os anos letivos» e «Só {ano}» como em «Turmas». Os filtros da página (período e
  a escolha da turma para uma nova grelha) só oferecem valores do ano em vista.

### Alterado

- **Turmas arquivadas** deixam de aceitar qualquer escrita pedagógica ou administrativa corrente: editar a
  turma, aulas e sumários (incluindo assiduidade, número da aula, lecionada e eliminar), horário e grupos,
  caracterização e as suas importações, medidas e estratégias, ativar. A consulta, as exportações e o
  histórico mantêm-se, e a recusa diz porquê («Esta turma está arquivada: está disponível só para
  consulta. Reative-a para a alterar.»). A interface deixa de oferecer o que o servidor recusa, e o
  horário e os grupos aparecem em modo de leitura.
- **Continuam possíveis numa turma arquivada:** reativar a turma; retificar uma classificação já publicada
  (sem reativar, com justificação e registo, como antes); o que é estritamente pessoal (caderno, lembretes,
  sequências, atividades, relatórios do próprio); desistir de uma importação por concluir (descartar a
  pré-visualização de uma lista ou cancelar uma importação de correções, que só apagam dados temporários);
  a eliminação definitiva nas regras de retenção; e as exportações.
- **Aplicar uma versão do perfil** não muda: continua a ser só do titular da turma.

### Corrigido

- **Listas de elementos de avaliação:** as permissões de todas as turmas da lista leem-se numa só consulta
  (antes, uma por turma).

## [0.225.0] — 2026-12-08

> **Observadores só consultam e turmas arquivadas não inscrevem nem avaliam.** Aplicação das decisões
> complementares de 2026-12-08 (product-direction 9.1 e 9.2), no servidor e na interface. Sem migrações.

### Alterado

- **Observadores de uma turma** passam a ter apenas consulta. Deixam de poder: editar, arquivar ou
  reativar a turma; inscrever, remover ou reativar alunos; importar listas, fotografias, correções ou
  caracterização; criar ou alterar elementos de avaliação; lançar pontuações, comentários ou
  classificações; decidir domínios; alterar aulas, sumários, assiduidade, horário, grupos, medidas e
  registos. Estas operações ficam com o titular e os coprofessores, mantendo as regras mais específicas
  que já existiam.
- **O que é pessoal continua disponível a quem observa:** o caderno da turma e os lembretes pessoais da
  aula (agora com gravação própria, separada do sumário).
- **Turmas arquivadas** não aceitam novas inscrições, avaliações, registos, momentos de avaliação,
  autorizações excecionais nem mudanças de perfil — nem por pedido direto. A consulta, as exportações
  e o histórico mantêm-se, e a reativação é um ato expresso do titular ou de um coprofessor.
- **Ligação de autoavaliação do aluno:** numa turma arquivada deixa de aceitar respostas novas; o que
  já foi respondido continua a ler-se.
- **Faixa de contexto** nas páginas de uma turma: «Está a consultar esta turma como observador» ou
  «Turma arquivada — disponível só para consulta», com «Reativar turma» para quem pode.
- **A interface deixa de oferecer o que o servidor recusa:** botões e formulários de escrita só aparecem
  a quem pode; a grelha não tenta gravar para quem só consulta; quem observa vê o horário, os grupos e
  a assiduidade em modo de leitura.
- **Exportar para o Inovar** (gerar e conferir correspondências) passa a depender só da consulta da
  turma; guardar o momento continua reservado.
- **Restauro de cópia de segurança:** uma turma que quem restaura apenas observa ou não leciona, ou que
  está arquivada, é assinalada na pré-visualização com o motivo e não recebe dados; o resto do ficheiro
  é restaurado.
- **«Ativar turma»** deixa de se aplicar a uma turma arquivada (reativa-se em vez de se ativar).

### Corrigido

- **Lista de elementos de avaliação:** um rascunho de uma turma que só se consulta deixa de oferecer
  «Continuar preparação», que acabava numa recusa.
- **Painel:** «Associar perfil» só aparece como passo a quem pode associar o perfil à turma e quando há um perfil disponível para a sua disciplina; caso contrário diz o que falta e a quem pedir.
- **Painel:** ao ver um ano letivo a que hoje não pertence, deixa de mostrar o número da semana.
- **Quadro Síntese:** num elemento de avaliação com um domínio retirado do perfil atual, vêem-se os pontos e a percentagem registados, assinalados como fora do cálculo atual (os resultados atuais não mudam).
- **Migração do perfil de uma turma:** um domínio que deixa de existir aparece como «retirado», e não «alterado».
- **Perfis de avaliação:** reutilizar um perfil arquivado volta à lista com um aviso, em vez de uma página de erro.
- **Telemóvel:** botões dos diálogos de perfis, ligação «Voltar aos anos letivos» e botões da lista de preparação do ano com a altura mínima de toque.
- **Turmas só de consulta:** quem observa uma turma, ou uma turma arquivada, deixa de ver botões que acabavam numa recusa (conteúdo avaliado das perguntas, «Usar proposta», marcar aulas como lecionadas, editar a turma ou o elemento, importar correções, frequência e resultados externos), e as recusas dizem porquê. O Painel só conta trabalho por fazer nas turmas em que se escreve.
- **Restauro de cópia:** a recuperação de registos eliminados também respeita a turma — uma turma arquivada não recebe registos.
- **Ligação pública da autoavaliação:** numa turma arquivada, a página diz que já não aceita respostas e mantém visível o que foi respondido.
- **Inserir aula:** uma turma arquivada deixa de ser oferecida para uma aula nova.

## [0.224.0] — 2026-12-08

> **Perfis de avaliação: arquivo, preparação do ano letivo, quem aplica versões e domínios removidos.**
> Aplicação das decisões complementares de 2026-12-08 (product-direction 9.3 a 9.6). Uma migração
> aditiva (`2026_12_10_000100`: `assessment_profiles.archived_at`, anulável). Esquema da exportação
> pessoal v30.

### Adicionado

- **Arquivar e recuperar um perfil de avaliação.** Nada é eliminado: as turmas que o usam mantêm a
  versão e os resultados; o perfil deixa de ser sugerido para novas utilizações. Os arquivados ficam
  num grupo próprio na lista, com «Recuperar perfil».
- **Arquivar e recuperar a versão disponível** de um perfil, na página das versões. O conteúdo da regra
  nunca é alterado.
- **«Preparar este ano letivo»:** uma página única e facultativa para reutilizar, de uma vez, perfis de
  outros anos (domínios, ponderações, regras). Não copia turmas, alunos, classificações, pontuações,
  registos, medidas nem intervenções, e di-lo. Cada perfil reutilizado nasce em preparação.
- **Estado «Sem versão disponível»** para um perfil sem versão disponível nem em preparação.

### Alterado

- **Aplicar uma versão nova a uma turma** passa a caber só ao professor titular, nas contas pessoais e
  nas instituições. Quem não pode vê a indicação «Só o professor titular pode aplicar uma nova versão».
  A pré-visualização do impacto e a confirmação expressa mantêm-se.
- **Domínios removidos:** as pontuações registadas num domínio que a versão atual já não tem aparecem
  identificadas com o domínio e a versão do perfil em que foram usadas («… — versão N do perfil; fora
  do cálculo atual»), no Quadro Síntese, na grelha e na edição do elemento.
- **Perfis e versões arquivados não são sugeridos** ao criar uma turma, ao associar ou mudar o perfil, na
  atualização de versão, na duplicação nem na reutilização — e o servidor recusa-os numa atribuição
  nova. Uma turma que já usa a versão continua a funcionar em todo o lado.
- **Eliminar um perfil** exige que nunca tenha tido uma versão disponível.
- **Exportação pessoal v30:** leva o arquivo do perfil; um ficheiro anterior restaura como não arquivado.

### Corrigido

- **Editar um perfil sem versão disponível** deixava de abrir; agora parte da versão mais recente.
- **Domínios e pesos de uma versão congelada** não podem ser criados, alterados nem apagados.

## [0.223.0] — 2026-12-08

> **Painel no ano letivo escolhido e configuração inicial só com o indispensável.** Aplicação das
> decisões complementares de 2026-12-08 (product-direction 9.7 e 9.8). Sem migrações e sem alterações
> aos menus.

### Alterado

- **O Painel segue o ano letivo escolhido** na barra superior: turmas, pendências, «Arrumado hoje»,
  período e preparação do ano são os desse ano, e o cabeçalho diz «Ano letivo …».
- **A ver outro ano:** uma faixa discreta avisa que não é o ano em curso e oferece «Voltar ao ano em
  curso». A régua do dia e as aulas da semana só aparecem quando hoje pertence ao ano escolhido; os
  acontecimentos e as sessões pessoais do professor mantêm-se.
- **«Prepare o ano letivo» deixou de ser uma porta:** havendo um ano letivo, o Painel mostra sempre os
  blocos de trabalho, e a lista passa a acompanhá-los como guia («Continue a preparar o ano letivo»).
- **Só o indispensável:** o perfil de avaliação e a sua associação a uma turma passam a estar marcados
  «Para avaliar» — quem só usa horário, aulas, calendário ou registos não é mandado configurá-los. A
  turma vem antes do perfil na lista.
- **Conforme as permissões:** o «próximo passo» é sempre um passo que a pessoa pode fazer; o que
  depende do responsável da organização diz a quem pedir.
- **Ligações do Painel para os Registos** levam o ano letivo escolhido.

## [0.222.0] — 2026-12-08

> **Configuração inicial e experiência de utilização (E12).** Melhorias pontuais ao arranque, sem
> assistentes obrigatórios, sem formulários novos e sem alterar fluxos pedagógicos. Sem migrações.

### Adicionado

- **«Mostrar primeiros passos»** no Painel: o cartão dispensado pode voltar enquanto houver passos por fazer.
- **«Como começar»** no cartão de primeiros passos (e na preparação do ano), com ligação ao artigo do
  Centro de Ajuda.
- **«Precisa de ajuda?»** no formulário de nova turma e na página da turma.
- **Em «Ativar turma»,** uma linha que explica o que faz enquanto a turma está em preparação.
- **Novo perfil de avaliação** abre com o ano letivo do contexto e, havendo uma só, a disciplina.

### Alterado

- **Nova turma** abre com o ano letivo do contexto escolhido e, havendo uma única disciplina ou um único
  perfil aplicável, essa opção; tudo pode ser mudado.
- **Perfis na turma:** os do ano letivo da turma vêm primeiro e os de outros anos mostram o ano
  (formulário de nova turma e página da turma).
- **Primeiros passos numa instituição** contam o trabalho do próprio professor (alunos, elementos e
  resultados das suas turmas); numa conta pessoal tudo fica como estava.
- **«Turma criada»** deixa de aparecer duas vezes no Painel enquanto a preparação do ano está à vista.
- **«Concluir»** na página da turma volta à lista de turmas, em vez de recarregar a própria página.
- **Nova turma:** ao mudar o ano letivo ou a disciplina, um perfil de outro ano deixa de ficar escolhido
  e, havendo um único perfil do ano e da disciplina, esse vem escolhido.
- **Página da turma:** com um único perfil do ano da turma, o seletor vem com ele escolhido (só é gravado
  em «Associar»).
- **Primeiros passos:** «Elemento de avaliação criado» (em vez de «Instrumento criado»); só o passo
  seguinte possível tem ligação (sem turma, «Criar elemento de avaliação» não oferece um beco).
- **Alvos tocáveis** de pelo menos 44 px em ecrãs estreitos nas ligações dos primeiros passos, no X de
  dispensar, em «Ativar turma», «Concluir», «Importar lista» e nas ligações de «Precisa de ajuda?».
- **Artigo «Como começar»:** «Painel» e «importação da lista de turma»; o artigo da importação passa a
  chamar-se «Importar a lista de turma»; o passo do perfil refere que só conta um perfil disponível.

### Corrigido

- **«Perfil de avaliação para este ano»** só fica concluído com um perfil disponível: um perfil ainda em
  preparação é dito como tal, com «Tornar perfil disponível» (ou «Peça ao responsável…»), e a página da
  turma explica o mesmo, com ligação aos perfis.
- **Painel:** «1 aluno» no singular no cartão da turma.
- **Turma arquivada:** sem os formulários «Adicionar horário» e «Adicionar grupo» e sem o selo «Em
  preparação» ao lado de «Arquivada».
- **A lista de preparação do ano** só oferece o botão (criar ano letivo, configurar disciplinas, criar
  perfil) a quem pode usá-lo; aos restantes membros diz que devem pedir ao responsável da organização.
- **Turma arquivada:** a secção «Adicionar aluno / Importar lista» já não aparece.
- **Nova turma:** ao mudar de disciplina, um perfil da disciplina anterior já não fica selecionado.

## [0.221.0] — 2026-12-08

> **Navegação e integração funcional (E11).** Melhorias pontuais que preservam a turma, o aluno e o ano
> letivo escolhidos e ligam funcionalidades relacionadas, sem reformular os menus nem alterar fluxos
> pedagógicos. Sem migrações.

### Adicionado

- **Atalhos na página da turma.** Uma linha de atalhos para Elementos de avaliação, Classificações,
  Pauta, Análise de resultados, Registos, Estratégias e medidas, Autoavaliação e Aulas, já com a turma
  escolhida. Cada atalho só aparece com o módulo ativo; o de criar um elemento não aparece a quem apenas
  observa a turma.
- **«Voltar à turma»** nas páginas de Estratégias e Medidas, Autoavaliação e Registos, além da ligação à
  lista que já existia.
- **Do aluno para os Registos e de volta.** A ligação da ficha do aluno para os Registos da turma traz de
  volta a esse aluno («Voltar ao aluno»).
- **Pauta, Classificações e Análise da turma ligadas entre si,** no mesmo período, em cada sentido.
- **«Ver todos os anos letivos»** na lista de turmas (`/classes?ano=todos`).
- **«Cancelar»** no formulário de nova turma.

### Alterado

- **Escolher o ano letivo já não leva ao Painel:** o professor fica na página onde estava, quando é uma
  página sem turma nem outro recurso na rota; caso contrário, vai ao Painel como antes.
- **A lista «Turmas» mostra o ano letivo escolhido** (como a descrição sempre disse). As turmas
  arquivadas continuam na sua lista, que abrange todos os anos.
- **Escolha de turma em Pautas, Análise da Turma e Acompanhamento do Aluno** com a mesma ordem: ano
  letivo mais recente primeiro e, dentro dele, a designação.

### Corrigido

- **«Eliminar definitivamente»** só aparece a quem pode eliminar a turma (o titular); a nota de
  elegibilidade continua visível para quem a leciona.
- **«Configurar horários»** só aparece com o módulo das aulas.
- **O menu «Retificações»** só aparece em organizações institucionais (a página só existe aí).
- **«Editar» passa a «Ver»** nos anos letivos, para quem os consulta sem os poder gerir.
- **Escolher o ano letivo não aceita redirecionamentos externos:** a página de regresso é sempre uma
  rota interna resolvida pelo servidor, nunca o endereço recebido no cabeçalho do pedido.
- **Estratégias e Medidas** já não pede confirmação ao sair sem ter alterado nada (o formulário nascia
  «sujo» quando o tipo inicial tem enquadramento legal).
- **Pequenos acertos:** o ano letivo aberto em modo de consulta não se intitula «Editar»; «1 aluno» no
  singular nos cartões das turmas; espaço em falta na legenda da Pauta («…na escala Escala 1 a 5»); a Pauta
  não falha quando o perfil não tem modo de arredondamento; alvos tocáveis de 44px em ecrãs estreitos nas
  ligações novas.
## [0.220.0] — 2026-12-08

> **Perfis de avaliação: histórico de versões legível, comparação, duplicação e descarte.** Sem migrações; o
> esquema da exportação continua na v29. Criar ou tornar disponível uma versão continua a não alterar nenhuma
> turma: aplicá-la a uma turma é sempre decisão expressa, com pré-visualização do impacto.

### Adicionado

- **Histórico de versões do perfil.** Nova página «Versões» (a partir da lista de perfis e da edição) com todas as
  versões: número, estado, datas (criada, disponível desde, arquivada em), quem a disponibilizou, a nota de
  alteração, a escala e quantas turmas a usam. Lista também as turmas que o utilizador pode ver, com a versão que
  cada uma usa e, havendo uma versão disponível mais recente, a ligação para a pré-visualização de impacto.
  Diz expressamente que tornar uma versão disponível não altera nenhuma turma.
- **Estados em linguagem do professor**, sem mudar os estados guardados: rascunho → «Em preparação»; ativa →
  «Disponível»; substituída ou retirada → «Arquivada» (com «substituída pela versão N»). A lista de perfis usa os
  mesmos rótulos e indica a versão disponível e se há uma nova em preparação.
- **Nota de alteração** (opcional, até 500 caracteres) ao editar a versão em preparação; aparece no histórico.
- **Comparar versões.** Comparação só de leitura entre duas versões quaisquer do mesmo perfil (escala, domínios,
  ponderações e regras de cálculo), partilhando a lógica com a pré-visualização de impacto sobre uma turma.
- **Descartar a versão em preparação** quando o perfil já tem versão disponível, com confirmação expressa e
  auditoria. Recusa-se se alguma turma, classificação, momento, autoavaliação ou outra versão a referenciar.
- **Duplicar um perfil no mesmo ano letivo**, pelo caminho da reutilização entre anos: novo perfil com o nome
  «… (cópia)» (editável), versão 1 em preparação, cópia fiel da versão disponível. Não copia turmas nem decisões.

### Alterado

- **Vocabulário dos perfis.** Onde a interface dizia «rascunho», «ativo» e «ativar» sobre versões de perfil passa a
  dizer «em preparação», «disponível» e «Tornar disponível» (nomes de rotas, estados guardados e eventos de auditoria
  não mudam). «Tornar disponível» pede confirmação, que diz que nenhuma turma é alterada, e existe também na página
  «Versões».
- **Lista de perfis legível a 375 px**: cada perfil é uma linha com o estado e as ações por baixo do nome. Quem só
  consulta vê «Ver» em vez de «Editar», uma página sem o título «Editar…» e a versão disponível (não a que está em
  preparação).
- **Comparação**: as regras de mínimos lêem-se em texto («Sem mínimos» quando não há) e cada diferença traz também uma
  palavra («alterado», «novo», «retirado»), sem depender da cor. Mensagens de validação com «motivo» e «nota de
  alteração».

### Corrigido

- **Editar um perfil já disponível perdia as regras de mínimos** da versão e **qualquer edição perdia as contagens
  esperadas/mínimas de elementos por domínio**. A versão nova e as edições seguintes passam a mantê-las.
- **Um observador da turma já não aplica uma versão de perfil.** Pré-visualizar o impacto, confirmar a migração e
  trocar o perfil da turma passam a exigir titular ou coprofessor, como os momentos da avaliação; o observador
  deixa de receber a oferta «Rever e aplicar alterações».

## [0.219.1] — 2026-12-08

> **Alunos que saíram: três ajustes de leitura na grelha e na importação.** Sem migrações; o esquema da
> exportação continua na v29.

### Corrigido

- **Motivo do bloqueio em ecrãs táteis.** Na grelha de pontuações, «Já não frequenta» passa a ser um botão:
  com toque ou teclado abre, sob o nome do aluno, a frase que diz porque a linha está fechada. Antes só
  existia como dica ao passar o rato. Não se imprime nem alarga a coluna enquanto está fechado.
- **Importação de correção: totais que se somam.** O resumo do último passo e a mensagem final distinguem
  os alunos identificados no ficheiro, os importados e os excluídos por já não frequentarem a turma
  (identificados = importados + ignorados + excluídos).
- **Todos os alunos de um elemento já saíram da turma.** A grelha deixa de dizer que nenhum aluno estava
  inscrito: explica que as pontuações estão bloqueadas e indica onde se indica a data de saída ou se dá a
  autorização (numa organização, o responsável). O caso em que realmente não havia ninguém inscrito na data
  mantém a frase de sempre.

## [0.219.0] — 2026-12-08

> **Depois da saída de um aluno: o que ele fez continua a poder ser corrigido.** Ajustes à 0.218.0, que
> não chegou a ser instalada. Sem migrações; o esquema da exportação continua na v29.

### Alterado

- **Corrigir depois não é avaliar de novo.** As pontuações de um elemento comprovadamente aplicado
  antes da saída do aluno lançam-se e corrigem-se normalmente, sem autorização excecional: basta a
  inscrição ter data de saída e o elemento ter sido aplicado até esse dia. Sem data de saída
  registada, ou com o elemento aplicado depois, a autorização continua a ser precisa — a aplicação
  não presume datas. Na grelha, a linha diz qual é o caso.
- **Data de saída.** Em «Alunos que já não integram a turma» passa a ser possível indicar ou corrigir
  a data em que o aluno saiu (entre a data de entrada e hoje), com registo de auditoria.
- **Importação de correção.** Um aluno que já não frequenta a turma deixa de recusar o ficheiro
  inteiro. A pré-visualização lista as linhas que não podem entrar, uma a uma, com o motivo; as
  restantes são importadas depois de uma confirmação expressa, e o resultado diz quantas ficaram de
  fora e porquê.
- **Instituições.** As autorizações excecionais (avaliações após a saída, reativação) e a data de
  saída passam a ser dadas pelo responsável da organização, numa página própria por turma, a partir
  de «Retificações». Essa página mostra apenas os alunos que saíram e as autorizações; não lhe abre
  as turmas dos colegas. Os restantes membros continuam sem esse poder.
- **Autoavaliações.** As autoavaliações já submetidas por alunos que entretanto saíram voltam a
  consultar-se na lista da turma, num grupo próprio e só de leitura. Submeter uma nova continua a
  exigir a autorização.

### Adicionado

- **Histórico das autorizações e saídas**, com as justificações, na página da turma (para quem a
  leciona e não é observador) e na página do responsável. As páginas gerais de atividade continuam a
  mostrar só o nome do evento.

### Corrigido

- **Restauro:** a contagem «registos históricos recuperados» passa a incluir o que só volta porque o
  registo de que depende voltou — revisões de estratégias, respostas de autoavaliação e marcações de
  acompanhamento.

### O que não muda

Classificações, Pauta, avaliações intercalares e comentários por aluno continuam abertos para o período
em que o aluno frequentou a turma, com a consolidação, a retificação e a auditoria de sempre; nenhum
deles escreve pontuações. Os conflitos de turma e de aluno no restauro ficam registados à parte
(issue #214).

## [0.218.0] — 2026-12-08

> **Depois da saída de um aluno: o histórico lê-se, e avaliações novas só por exceção.** Aplicação de
> [product-direction.md §4.2 e §4.3](docs/product-direction.md). Uma migração (três colunas em
> `enrollments`); o esquema da exportação continua na v29.

### Alterado

- **Por omissão, um aluno que já não frequenta a turma não recebe avaliações novas.** As pontuações
  (grelha, gravação automática e importações de correção) e as autoavaliações (preenchidas pelo
  professor ou pela ligação do aluno) são recusadas no servidor, com uma frase que diz porquê e onde
  se resolve. Tudo o que já existe continua visível e a contar como antes: na grelha, a linha fica só
  de leitura, com a etiqueta «Já não frequenta».
- **Uma importação de correção com um aluno nessa situação é recusada inteira**, com a indicação de
  deixar essa linha de fora ou de pedir a autorização.

### Adicionado

- **Duas autorizações excecionais**, na página da turma, em «Alunos que já não integram a turma»,
  ambas com justificação escrita, confirmação expressa e registo de auditoria:
  - **Autorizar avaliações após a saída.** A inscrição não muda de estado; fica escrito quem
    autorizou, quando e porquê. Pode ser retirada (o que foi lançado fica) e termina sozinha quando a
    inscrição muda de estado.
  - **Reativar a inscrição.** A mesma inscrição volta a «Inscrito», limpam-se a data e o motivo da
    saída e conta para o limite de alunos ativos do plano. O histórico não é tocado.
- **Quem as pode dar.** Numa conta pessoal, quem leciona a turma e não é observador. Numa instituição
  ninguém, por agora: o responsável competente ainda não está definido, e a página diz isso mesmo.

### O que não muda

Registos, medidas e assiduidade já tinham regra própria. Classificações, Pauta, avaliações intercalares
e comentários por aluno não são abrangidos. O restauro de um backup continua a repor histórico sem
conceder estas autorizações, que não viajam na exportação.

### Migração

`2026_12_09_000100_add_late_assessment_authorization_to_enrollments` — três colunas anuláveis, sem
alteração de dados; reversível.

## [0.217.0] — 2026-12-08

> **Restauro: o histórico de um aluno que saiu volta, e a inscrição fica como está (issue #189).**
> O estado de uma inscrição, a preservação do histórico e as permissões são três coisas distintas
> ([product-direction.md §4.2](docs/product-direction.md)). Sem migrações; o esquema da exportação
> continua na v29.

### Corrigido

- **Uma inscrição cujo estado mudou desde a exportação já não retém o que dela depende.** Quando o
  aluno foi transferido, saiu ou concluiu depois de o backup ter sido feito, a inscrição era um
  conflito e tudo o que no ficheiro lhe pertencia — pontuações, classificações, autoavaliações,
  registos, medidas, relatórios de aluno, comentários, assiduidade — ficava de fora, mesmo quando
  faltava na conta. Agora a inscrição atual serve de referência: o que falta é reposto, o que já
  existe fica como está e nada é duplicado.
- **O estado atual nunca é alterado pelo restauro**, em nenhum sentido: um backup anterior a uma saída
  não reinscreve nem reativa o aluno, e um backup anterior a uma reativação não o volta a retirar. A
  data de saída, o motivo e o número na turma também não mudam.

### Alterado

- **Pré-visualização.** Estas inscrições têm secção própria, que diz em separado «Estado da inscrição
  — não é alterado» e «Histórico — é recuperado o que falta», com a contagem por tipo de registo e o
  estado no backup e na conta. Deixam de aparecer em «Pontos a rever». A secção lembra que recuperar o
  histórico não permite, por si, lançar novas avaliações a quem já não frequenta a turma.
- **Resumo e auditoria.** O resumo da importação e o evento `data_import.completed` passam a dizer
  quantas inscrições mantiveram o estado e quantos registos históricos voltaram — só contagens.

### O que não muda

A autoria continua a ser a do backup (nunca passa para quem importa), as regras de cada domínio
mantêm-se (o que é só do autor só é reposto ao autor; o que foi eliminado na conta depende de
recuperação expressa) e uma turma ou um aluno cujos dados diferem continuam a ser um conflito.

## [0.216.0] — 2026-12-08

> **Condições comerciais nos Termos e dados de faturação na Política.** Uma versão datada dos textos
> legais, que só aparece quando `LAPIS_LEGAL_COMMERCIAL_DATE` estiver definida: sem essa data (ou com
> uma data futura ou inválida) os documentos ficam byte a byte como estavam, com as datas que tinham.

### Adicionado

- **Termos de Utilização.** A secção «Planos e condições comerciais» passa a dizer quem contrata (a
  entidade responsável), que o Pro é uma subscrição anual, que o pagamento é por transferência
  bancária e o plano é ativado depois de confirmada a entrada do pagamento, quem emite a fatura, que
  a subscrição não é renovada automaticamente, a livre resolução de 14 dias do consumidor e que os
  direitos de consumidor não se aplicam a quem contrata no exercício da sua atividade profissional. A
  secção «Lei aplicável e resolução de litígios» acrescenta a reclamação por escrito, o Livro de
  Reclamações Eletrónico e a referência à resolução alternativa de litígios de consumo.
- **Política de Privacidade.** Os dados de faturação (nome ou designação, NIF, morada e email) e o
  registo de pedidos de subscrição e pagamentos passam a constar de «Dados do professor» e de
  «Durante quanto tempo» (conservados para obrigações fiscais e contabilísticas, sem prazo
  automático de eliminação, e por isso sem prazo indicado).
- **Aviso e versão.** O aviso não bloqueante volta a aparecer com texto próprio
  (`privacy_notice_topic = commercial_terms`) e liga aos Termos; uma conta criada a partir da data
  regista a versão nova dos Termos, e o aceite do formulário de suporte também.
- **Rodapé público.** Ligação externa para o Livro de Reclamações.

### O que deliberadamente não se afirma

Preços, IVA incluído ou excluído, reembolsos fora da livre resolução, renovação automática, adesão a
um centro de arbitragem, foro exclusivo, e se o professor é consumidor ou profissional. O fim do
período pago não termina o plano sozinho; por isso os Termos não prometem que termina.

## [0.215.1] — 2026-12-08

> **Páginas públicas: o que se diz sobre a IA é o que se consegue demonstrar.** Só texto; sem
> alterações de comportamento, de dados ou dos documentos legais.

### Alterado

- **Página inicial.** O cartão «0 nomes chegam à IA» passa a «Pseudónimos — em vez dos nomes de
  alunos que a aplicação conhece, em cada pedido de IA». A aplicação substitui os nomes que
  conhece; não consegue prometer o mesmo sobre um nome invulgar que o professor escreva à mão num
  campo de texto livre, e a Política de Privacidade já o dizia.
- **Funcionalidades e Segurança.** «Em qualquer processamento por IA usa-se só o pseudónimo» e
  «sem dados identificáveis» dão lugar à mesma formulação: os nomes de alunos que a aplicação
  conhece são substituídos por designações genéricas antes de qualquer pedido de IA; os dados são
  pseudonimizados.

## [0.215.0] — 2026-12-08

> **IA: o que é enviado, como é protegido e quem o trata.** Reforço da proteção dos pedidos de
> inteligência artificial e nova versão da Política de Privacidade e do Acordo de Tratamento de
> Dados. Sem migrações e sem alterar o esquema de backup (continua v29). **A versão nova dos textos
> legais só aparece a partir da data definida em `LAPIS_LEGAL_AI_PROVIDER_DATE`, vazia por
> defeito**: sem essa data, a Política e o Acordo ficam exatamente como estavam.

### Alterado

- **A sugestão de estratégias deixou de enviar o título e o objetivo das intervenções já
  registadas.** São texto livre do professor, e é aí que costuma estar a informação mais sensível.
  No seu lugar segue apenas o tipo de cada intervenção, pela designação do catálogo, e a contagem
  das que não têm tipo de catálogo. O objetivo opcional escrito pelo professor continua a existir e
  passa pelas proteções abaixo, com os nomes dos alunos da turma substituídos.
- **Os nomes curtos passam a ser substituídos.** A pseudonimização só tratava isoladamente as
  partes do nome com quatro ou mais letras: «a Ana», «o Rui» ou «o Zé», escritos sozinhos num texto,
  seguiam como estavam. Passam a ser substituídas todas as partes do nome com duas ou mais letras
  que não sejam partículas («de», «da», «dos»…), sempre como palavra inteira e com a maiúscula do
  nome registado. Aplica-se a todos os pedidos de IA.
- **Proteção única do texto escrito à mão** (`App\Support\Privacy\FreeTextGuard`), usada pela
  pergunta ao assistente de ajuda, pelo objetivo da sugestão de estratégias, pela secção de
  relatório e pela descrição de uma ocorrência disciplinar. Antes de qualquer envio: os nomes dos
  alunos conhecidos são substituídos; os nomes próprios mais comuns que não sejam de um aluno
  conhecido são retirados ou, nas reescritas, trocados por um marcador que volta reposto na
  sugestão; e, **se o texto contiver termos que indiquem informação de saúde ou de outra natureza
  sensível, o pedido não é enviado** — o ecrã diz que termo foi encontrado e pede que seja retirado.
  A recusa não consome quota.
- **Ocorrência disciplinar.** A lista de nomes conhecidos passa a incluir todos os alunos que
  passaram pela turma, e não só os que lá estão hoje; o ecrã ganha a verificação no navegador que os
  outros campos já tinham e diz expressamente que o texto é reescrito por inteligência artificial.
- **Reescritas.** Nas duas reescritas (relatório e ocorrência), qualquer palavra com maiúscula a
  meio de uma frase que não seja um nome conhecido sai como marcador e é reposta no regresso; a
  sugestão é recusada se um marcador se perder.
- **Política de Privacidade e Acordo de Tratamento de Dados: versão nova, com data própria.**
  A secção «Inteligência artificial» deixa de contar funcionalidades e descreve os tipos de apoio;
  inclui o aperfeiçoamento da descrição de uma ocorrência; diz que o título, o objetivo e a
  descrição de uma estratégia não são enviados; descreve as proteções do texto escrito à mão e os
  seus limites; e mantém a distinção entre pseudonimização e anonimização. Deixam de afirmar que não
  existe fornecedor de IA. **A redação é tecnologicamente neutra**: os documentos dizem que os
  pedidos são tratados por um prestador externo, na qualidade de subcontratante, e remetem para a
  lista de subcontratantes. O Acordo passa a dizer que uma alteração à lista é comunicada.
- **Página de Segurança.** «IA com dados pseudonimizados» em vez de «IA sem dados identificáveis»,
  e o encerramento de conta descrito como na Política (remove os dados que identificam, depois do
  período de recuperação).
- **Centro de Ajuda.** Os artigos «Privacidade nas funcionalidades de IA» e «Sugestões de
  estratégias» descrevem o comportamento novo.

### Adicionado

- **Lista de subcontratantes, em página própria** (`/subcontratantes`). É o único sítio onde um
  fornecedor é identificado pelo nome, com o seu papel, o país e, para o de IA, as condições de
  utilização e de conservação dos dados tal como constam das condições oficiais do serviço. Antes
  da data da versão nova diz o que a secção «Subcontratantes» da Política sempre disse.
- **Aviso na aplicação** para a versão nova (`privacy_notice_topic = ai_provider`), que volta a
  aparecer a quem já tinha fechado a faixa, no dia em que a versão passa a valer. Não nomeia o
  fornecedor: liga à lista.
- **Testes de regressão de todos os casos de utilização de IA**
  (`AiOutboundPrivacyRegressionTest`): para cada um, o que efetivamente sai não contém nomes
  (incluindo curtos), números, identificadores, descrições de registos nem títulos ou objetivos de
  intervenções; um texto com um termo sensível não gera nenhum pedido. Um caso novo em `AiUseCase`
  sem cobertura faz a suite falhar. `AiProviderLegalVersionTest` amarra os textos legais ao
  comportamento e à neutralidade da redação.

### Para publicar a versão nova dos textos legais

Definir `LAPIS_LEGAL_AI_PROVIDER_DATE` é um ato deliberado, descrito em `docs/legal.md` («Versão que
identifica o fornecedor de IA»). As melhorias técnicas desta versão valem desde a instalação e não
dependem dessa data.

### Limites conhecidos

- A proteção do texto escrito à mão reconhece listas de nomes e de termos, não pessoas nem
  situações: um nome invulgar, uma alcunha ou uma situação sensível descrita por outras palavras
  podem passar. No Centro de Ajuda não há lista de alunos, pelo que só se aplicam os nomes próprios
  comuns e os termos sensíveis.
- A lista de termos sensíveis é deliberadamente larga e pode recusar um texto inofensivo (por
  exemplo, «ansiedade» antes de um teste). A mensagem diz que palavra o causou.
- Uma palavra comum igual a um apelido curto de um aluno, escrita com maiúscula, é substituída e
  volta como o nome do aluno; o professor revê sempre a sugestão antes de a usar.

## [0.214.1] — 2026-12-08

> **Observadores e ordem do histórico (E08).** Dois ajustes finais antes da publicação, sem
> migrações e sem alterar o esquema de backup (continua v29).

### Alterado

- **Os observadores de uma turma consultam e comparam momentos consolidados, mas já não os
  consolidam, retificam nem anulam.** Estas operações ficam reservadas ao professor titular e aos
  coprofessores (`SchoolClassPolicy::manageAssessmentMoments`, que substitui
  `rectifyAssessmentMoments`; a regra fina de «autorização de avaliação» fica para a E09).
  Aplica-se, no servidor, a todas as portas que consolidam: guardar a Pauta (incluindo intervalo
  próprio e «consolidar também»), criar uma avaliação intercalar, confirmar a exportação para o
  Inovar, retificar e anular. **Publicar classificações** continua a ser permitido ao observador
  (é outra permissão), mas a publicação já não consolida o momento final nem lho oferece. Todas as
  leituras (histórico, pauta guardada, intercalar, comparação, CSV/Excel) ficam como estavam; as
  restantes permissões (cotações, classificações, aulas, renomear ou eliminar uma intercalar
  anterior à consolidação) não mudam.
- **Interface.** As permissões vêm do servidor (`canConsolidate` na Pauta e no Inovar,
  `canManageMoments` no histórico, na intercalar e na Estatística; na página das classificações,
  `finalMoment` é nulo para o observador). Sem «Guardar esta pauta», «Consolidar», «Retificar»,
  «Anular», «Guardar como avaliação intercalar» nem a caixa de consolidar o final; a Pauta explica
  porquê.
- **O histórico ordena os momentos pela data de referência da avaliação**, da mais recente para a
  mais antiga, e não pelo instante da gravação (desempate: instante de confirmação e `id`).
  Retificar um momento antigo já não o faz saltar para o topo; dentro de cada momento mantém-se a
  versão em vigor primeiro e as anteriores da mais recente para a mais antiga.

## [0.214.0] — 2026-12-08

> **Histórico anterior à consolidação (E08, decisão do ponto 9 da issue #199 — última etapa).**
> As Pautas guardadas e as avaliações intercalares anteriores aos momentos passam a poder
> integrar o histórico consolidado, sem tocar no conteúdo e sem reconstruir o passado. O esquema
> de backup sobe para a **v29**. **Inclui uma migração** (`legacy_conversion` na origem dos
> momentos e CHECK do conteúdo alargado; só alargamento). A conversão em si é um comando,
> **opcional**: sem ele os registos antigos continuam visíveis como antes.

### Adicionado

- **`php artisan lapis:assessment-moments:convert-legacy [--dry-run] [--organization=] [--class=]`.**
  Idempotente, por organização e em transação por turma. Um momento convertido é só um
  cabeçalho: aponta para o payload ou a fotografia que já existem (nem um byte, nem o hash,
  muda) e não captura nada de novo. Uma intercalar dá um momento `interim`; uma Pauta guardada
  dá um momento com UMA só leitura (a do período ou a acumulada, conforme o âmbito), porque a
  outra nunca foi capturada. Só se convertem registos cujo conteúdo passa a verificação de
  integridade; os restantes ficam como estão e são contados. A saída tem contagens, nunca nomes;
  um evento de auditoria por organização, sem causador.
- **Origem `legacy_conversion`** («Histórico anterior à consolidação»). Autor e instante são os
  originais do registo (o autor pode ser nulo), nunca de quem corre a conversão. O tipo vem só do
  que o registo diz: `interim` se for uma intercalar ou o payload disser intercalar; `period_final`
  se o payload disser final e o título guardado for o título estrutural do final, construído com
  o rótulo do período congelado no payload; `custom` em todos os outros casos (incluindo um
  payload que não diz o momento). Nunca `year_final`. O tipo vem só do próprio registo: não há
  regra de «um formal por unidade», e nenhum registo é despromovido por causa de outro.
- **Fundamentação honesta.** `legacy: true`, `unrecorded` (perfil e regras da altura, a outra
  leitura, o intervalo), `derivation` (de onde veio cada campo do cabeçalho) e `profile: null`; o
  perfil de hoje nunca se copia. Compara-se como «fundamentação não registada».
- **Ao fim de um restauro bem-sucedido** a conversão corre para a organização em causa, para que
  um backup antigo (sem momentos) fique integrado da mesma forma. Uma falha dela nunca falha o
  restauro.
- **Ecrãs.** O histórico lista-os com a etiqueta «Histórico anterior à consolidação» e a nota do
  que não ficou registado; as faixas da pauta e da intercalar dizem o mesmo e não partem sem a
  outra leitura. O apresentador expõe `is_legacy` e `legacy_note`. A secção das pautas soltas
  passa a chamar-se «Histórico anterior à consolidação — registos originais» e só tem o que não
  se pôde converter.
- **Backup v29.** Os momentos convertidos viajam (origem nova, uma só pauta na coluna da sua
  leitura); a validação só os aceita assim. Um backup v28 ou anterior restaura como antes.

### Alterado

- **Retificar um momento convertido** cria uma versão nativa com as duas leituras do estado de
  hoje; a original fica preservada como substituída e a fundamentação regista «fundamentação
  anterior não registada». Anular funciona como nos outros; eliminar uma intercalar convertida
  continua recusado.
- **Comparação de momentos.** Os convertidos entram com a leitura que têm; na que não têm ficam
  «sem leitura». Nos momentos com intervalo personalizado a leitura diz-se «circunscrita ao
  intervalo».
- A linha temporal só trata como «companheira» a leitura acumulada de um momento que tem as duas
  leituras: um registo convertido continua a ler-se exatamente como antes.

### Corrigido

Encontrado na validação no browser da candidata.

- **Retificar e anular passam a ter a mesma permissão de consolidar.** A 0.210.0 excluía os
  observadores de `rectifyAssessmentMoments`, mas guardar a Pauta, criar intercalares e publicar
  classificações continuam autorizados por `update`, que os inclui: um observador consolidava um
  momento e depois não o podia retificar nem anular. A habilidade volta a ser «leciona a turma»
  (igual a `update`) e mantém-se como porta própria para a E09 distinguir os papéis.
- **Confirmação visível** ao guardar a Pauta, retificar, anular e guardar, renomear ou eliminar
  uma intercalar (a mensagem ia em `with('success')`, que nenhum ecrã lê; passa a toast). O texto
  do motivo de uma anulação deixa de sair com ponto duplo.
- **Quadro Síntese guardado** apresenta os valores como o Quadro vivo (uma casa decimal; o documento
  continua a guardar o valor exato), diz «pesos iguais» quando os pesos não foram declarados e
  mostra a proposta e a decisão numa escala numérica. O documento congelado não muda.
- **Um final já consolidado não se duplica em silêncio.** Guardar a Pauta com o título de um final
  (da unidade ou do ano) que já tem momento válido nativo é recusado — «Este momento já está
  consolidado. Para o atualizar, retifique-o no histórico da pauta.» — e o formulário avisa antes de
  submeter, com ligação ao histórico. Não se aplica às intercalares, aos personalizados, à grelha do
  Inovar, nem a um final que só existe convertido (aí guardar cria o momento nativo). Quando o final
  é de uma unidade que ainda não terminou, o formulário avisa que está a consolidar antecipadamente.
  Publicar classificações trata os convertidos da mesma forma (não contam como já consolidado).
- **Unidade que ainda não começou:** em vez do formulário de guardar a Pauta, uma nota.
- **Conversão dos registos antigos:** o tipo vem só do próprio registo. Uma intercalar é sempre
  `interim` (deixa de aparecer como «Personalizado»), e já não se despromove um registo por haver
  outro mais recente na unidade. `formal_kind_not_assigned` deixa de se escrever (a leitura tolera-o
  nos registos já existentes). Uma versão convertida substituída por uma retificação continua a
  mostrar «Histórico anterior à consolidação».
- **Textos e alvos tácteis:** «Ver a leitura acumulada / circunscrita …» na faixa da pauta; a pauta de
  intervalo diz «Leitura circunscrita ao intervalo» em vez de «Âmbito: Período»; o diálogo de anular
  da intercalar deixa de falar em «guarde a pauta de novo»; singular/plural no resumo do restauro; os
  avisos de comparabilidade identificam os momentos pelo título e pela data; alvos de 44 px nas ações
  novas; o «Até» do intervalo não aceita datas futuras.

### Notas

- Pós-migração: `php artisan lapis:assessment-moments:convert-legacy --dry-run` e, se as
  contagens fizerem sentido, o mesmo sem `--dry-run` (docs/deployment.md).
- `docs/assessment-moments-recovery.md`, `docs/backup-schema.md`, `docs/domain-model.md` §10.8 e
  `docs/product-direction.md` §3 atualizados.

## [0.213.0] — 2026-12-07

> **Momentos personalizados com intervalo de datas (E08, decisão do ponto 7 da
> issue #199).** O esquema de backup sobe para a **v28**. **Inclui uma
> migração** (`interval_starts_on` e `interval_ends_on` em
> `evaluation_sheet_exports`, só alargamento).

### Adicionado

- **Intervalo próprio num momento personalizado.** Ao guardar a Pauta com um
  título «Outro…», «Definir intervalo de datas» revela «De» e «Até» (limites: o
  ano letivo da turma; início ≤ fim; fim não futuro). A data de referência passa
  a ser a data final e deixa de se pedir em duplicado. Sem intervalo, um momento
  personalizado continua exatamente como era.
- **As duas leituras, pelo mesmo motor.** A leitura circunscrita ao intervalo
  conta só os elementos aplicados entre as duas datas (inclusive); a leitura
  acumulada vai do início do ano até à data final. A unidade do momento é a que
  contém a data final. Se o intervalo cabe numa unidade, a circunscrita lê-se no
  âmbito do período dessa unidade; se atravessa unidades, com as regras do
  acumulado do perfil até à unidade da data final, limitado ao intervalo. O corte
  por data (`AssessmentCutoff`) ganhou um limite inferior opcional
  (`AssessmentCutoff::between()`), aplicado no mesmo ponto onde sempre foi
  aplicado (`applied_on` dos elementos); sem ele, nada muda.
- **Acompanhamento, não a pauta oficial.** Uma leitura por intervalo não traz
  classificação nem decisão por domínio, e os avisos não dizem «sem
  classificação registada» nem «ainda não decidida»; os avisos de cobertura
  ficam.
- **Ecrãs e documentos.** O histórico, o cartão, a faixa, a pauta guardada aberta
  e os documentos (CSV, Excel e grelha) dizem «Intervalo personalizado: 3 nov –
  12 dez 2026», e as leituras chamam-se «Leitura circunscrita ao intervalo» e
  «Leitura acumulada do ano (até 12 dez 2026)». O apresentador expõe
  `has_custom_interval`.
- **Retificação e anulação** funcionam nos momentos de intervalo: a retificação
  volta a ler as duas leituras com o mesmo intervalo.

### Alterado

- **Uma pauta de intervalo nunca é lida como a pauta da unidade.** O Quadro
  Síntese, a linha temporal, a «pauta anterior» do registo de utilização, o aviso
  de comunicação externa e a prontidão do Inovar passam a excluí-las
  (`EvaluationSheetExport::withoutCustomInterval()`). O tipo de um momento com
  intervalo é sempre «personalizado», mesmo que o título coincida com um título
  estrutural, e nunca conta como momento formal consolidado.

### Notas

- O payload de uma pauta de intervalo é v4 e leva `interval` (datas literais,
  qual das duas leituras é e se atravessa unidades). As pautas da unidade
  continuam em v3, sem a chave: nenhuma fotografia existente muda de hash.
- O backup leva as duas colunas novas das pautas guardadas, coerentes com o
  payload e com o momento (`custom`, com o mesmo intervalo e a data final como
  data de referência). Um backup v25 a v27 importa como antes; um backup v28 não
  é lido por versões anteriores da aplicação.
- Reverter a migração recusa-se, sem alterar nada, enquanto existir uma pauta de
  intervalo.
## [0.212.0] — 2026-12-06

> **Consolidação histórica da avaliação, conclusão da E08 (parte C): comparar
> momentos consolidados.** Só leitura: sem migrações e sem alterações ao
> backup.

### Adicionado

- **Comparar momentos consolidados.** Nova vista só de leitura que põe lado a
  lado, para a turma, por domínio e por aluno, os momentos em vigor (nunca os
  substituídos nem os anulados), na leitura acumulada ou na circunscrita. Lê
  apenas o que ficou guardado em cada momento; um conteúdo cuja integridade
  falha fica de fora e é assinalado.
- **Comparabilidade assinalada.** Quando os critérios mudaram entre dois
  momentos (versão do perfil, escala, arredondamento, ausências, modos, pesos
  ou domínios), ou a fundamentação não ficou registada, os valores mostram-se
  lado a lado, o par aparece como «não diretamente comparável» com a lista do
  que mudou, e não se calcula variação.
- **Sem menu novo.** Acessível a partir das pautas guardadas, da Análise da
  Avaliação e da ficha do aluno.

## [0.211.0] — 2026-12-06

> **Consolidação histórica da avaliação, conclusão da E08 (parte B): publicar
> a meio da unidade, final do ano e final da última unidade numa só operação, e
> o Quadro Síntese no final do ano.** O esquema de backup sobe para a **v27**.
> **Inclui uma migração** (`synthesis` e `synthesis_hash` em
> `assessment_moments`).

### Alterado

- **Publicar classificações a meio da unidade já não consolida o momento final.**
  Quando a unidade já está na fase final (a mesma regra que sugere os momentos),
  publicar continua a consolidar o final do período, sem passo extra. Antes disso,
  as classificações publicam-se e o momento final fica por consolidar; o
  professor pode pedir a consolidação antecipada numa caixa junto de «Publicar
  confirmadas» («Consolidar já o momento final de «…»»), desmarcada por omissão e
  só visível enquanto a unidade não terminou e não há um final válido. O servidor
  decide: a unidade fechada consolida sempre, a não fechada só com o pedido.
  A publicação nunca é impedida nem revertida por causa da consolidação.

### Adicionado

- **Final do ano e final da última unidade numa só operação.** Continuam a ser
  dois momentos distintos, cada um com as suas duas pautas. Ao guardar a Pauta
  na última unidade com o título de um dos dois, se o outro ainda não tem
  momento válido, o formulário oferece «Consolidar também «…»», marcada por
  omissão: os dois momentos (quatro pautas, a mesma data e autor) nascem na
  mesma transação, ou nenhum. Nunca se duplica um momento que já existe, e o
  servidor ignora o pedido fora destas condições.
- **Avaliação contínua do Quadro Síntese no final do ano.** O momento do final
  do ano preserva, congelada e com impressão digital, a avaliação contínua que o
  Quadro Síntese mostra (resultado global e por domínio, com a contribuição de
  cada unidade), em cópias literais. No cartão do momento, a ligação
  «Avaliação contínua (Quadro Síntese)» abre uma página só de leitura, lida
  apenas do documento guardado, que diz o momento, a versão e o estado. Uma
  retificação do final do ano guarda uma síntese nova (e «nada mudou» conta
  também a avaliação contínua). Se a síntese não puder ser construída, o momento
  cria-se na mesma e o cartão diz que a avaliação contínua não ficou registada.

### Notas

- O backup passa a levar `synthesis` e `synthesis_hash` nos momentos de final do
  ano, com o hash conferido ao restaurar; omitem-se com os momentos se estes
  forem omitidos por tamanho. Um backup v25 ou v26 importa como antes; um backup
  v27 não é lido por versões anteriores da aplicação.
- Reverter a migração recusa-se, sem alterar nada, enquanto existir um momento
  com avaliação contínua guardada.
## [0.210.1] — 2026-12-05

> **Backup e restauro: quatro limitações verificadas e resolvidas.** Uma
> migração (`data_exports.evaluation_sheets_omitted`, só alarga). O esquema do
> backup não muda.

### Corrigido

- **Perfil eliminado com uma versão em uso.** Uma turma só pode ser criada com
  uma versão ativa de um perfil existente, e um perfil com turmas associadas a
  qualquer das suas versões já não se pode eliminar. A exportação deixou de
  falhar se esse estado já existir: a versão de um perfil eliminado não viaja.
- **Exportação sem o histórico das pautas.** Quando o ficheiro deixa de fora as
  pautas guardadas e os momentos de consolidação por exceder os limites do
  restauro, isso é dito ao gerar, na lista de exportações e no fim do restauro
  — nunca é apresentado como cópia integral.
- **Pauta exportada para o Inovar e restaurada.** A folha Excel gerada na
  altura não viaja no backup e não pode ser regenerada fielmente; o histórico e
  a pauta aberta dizem-no, e nada é gerado a partir dos resultados atuais. As
  exportações em CSV e Excel do Lapispro continuam disponíveis.

### Adicionado

- **Oposição às métricas de utilização preservada nas reposições.** Cada
  oposição ou retoma fica também registada fora da base de dados (só o
  identificador, o tipo e a data), e `lapis:usage:reconcile-opt-outs` volta a
  aplicar as oposições depois de se repor uma cópia da base de dados. Nunca
  desfaz uma oposição.

## [0.210.0] — 2026-12-05

> **Consolidação histórica da avaliação, conclusão da E08: quem retifica,
> anular em vez de eliminar, e o que mudou nos critérios de uma retificação.**
> O esquema de backup sobe para a **v26**. **Inclui uma migração** (o estado
> «anulado» e os três dados da anulação em `assessment_moments`).

### Adicionado

- **Anular um momento consolidado.** A versão em vigor de um momento pode ser
  anulada, com motivo obrigatório (10 a 1000 caracteres). Nada se apaga: o
  momento, as versões anteriores e as pautas ou a fotografia continuam
  consultáveis, marcados como anulados, com quem anulou, quando e porquê. Um
  momento anulado deixa de contar como consolidado — o momento formal volta a
  ficar por consolidar — e não se retifica; uma versão já substituída não se
  anula. Não há «desanular»: para voltar a consolidar, guarda-se a pauta de
  novo. A ação «Anular» está ao lado de «Retificar» no histórico da Pauta e na
  página da avaliação intercalar, e a faixa de cada pauta guardada diz que o
  momento foi anulado.
- **Critérios de uma retificação.** Ao retificar, a fundamentação da versão nova
  regista o que mudou nos critérios em relação à anterior (versão do perfil,
  escala, arredondamento, ausências, modos de cálculo, pesos dos períodos,
  domínios e ponderações). Se algo mudou, o cartão do momento avisa que os
  resultados das duas versões não são diretamente comparáveis.

### Alterado

- **Quem pode retificar e anular** é o professor responsável pela avaliação —
  quem leciona a turma —, e não apenas quem consolidou o momento. A autoria
  original fica sempre visível («Consolidado por …») e, em cada versão
  retificada, quem retificou e quando («Retificado por … — motivo»).
- **Os momentos formais já não se eliminam.** Uma avaliação intercalar que tem
  momento deixa de poder ser eliminada: anula-se, com motivo. Só as guardadas
  antes da consolidação, que não têm momento, continuam a poder eliminar-se.
- As leituras da análise, do Quadro Síntese, do percurso do aluno, da
  estatística, dos relatórios e do Inovar ignoram o conteúdo de um momento
  anulado, como já ignoravam o de uma versão substituída.

### Notas

- O backup passa a levar o estado «anulado» e os dados da anulação; a autoria de
  quem anulou resolve-se como a de quem consolidou e nunca é atribuída a quem
  restaura. Um backup v25 importa como antes; um backup v26 não é lido por
  versões anteriores da aplicação.
- Reverter a migração recusa-se, sem alterar nada, enquanto existir um momento
  anulado.

## [0.209.0] — 2026-12-04

> **Consolidação histórica da avaliação, terceira etapa (E08): os momentos e
> as Pautas guardadas passam a viajar na exportação de dados e a ser repostos
> no restauro.** O esquema de backup sobe para a **v25**. **Inclui uma
> migração** (o autor de uma Pauta guardada e de um momento passa a poder
> ficar por identificar, como nas outras coleções restauradas).

### Adicionado

- **Exportação.** O ficheiro leva as Pautas guardadas das turmas exportadas e
  os momentos de consolidação, com as versões, o motivo das retificações e a
  fundamentação. O conteúdo das Pautas viaja em entradas próprias do ficheiro,
  compactas. A folha Excel de uma exportação para o Inovar não viaja.
- **Restauro.** Os momentos são repostos tal como foram consolidados: nada é
  recalculado, os conteúdos são conferidos pela sua assinatura e uma cadeia de
  versões restaura-se inteira ou não se restaura. Uma conta que já tem um
  momento fica sempre com a sua versão; nunca passa a haver duas versões
  válidas. Restaurar duas vezes não duplica.
- A pré-visualização do restauro mostra «Pautas guardadas» e «Momentos da
  avaliação».

### Notas

- A autoria só se mantém quando quem restaura é quem tinha confirmado; nos
  outros casos fica «Autor original não identificado».
- Se o histórico das Pautas não couber no tamanho que o restauro lê, a
  exportação não falha: omite essas duas coleções por inteiro, di-lo no
  ficheiro e a pré-visualização do restauro avisa. O resto restaura-se
  normalmente.
- Um backup anterior (até à v24) importa como antes. Um backup v25 não é
  lido por versões anteriores da aplicação.

## [0.208.0] — 2026-12-04

> **Consolidação histórica da avaliação, segunda etapa (E08).** A aplicação
> passa a identificar e a sugerir os momentos formais a partir do calendário
> do ano letivo, a consolidar o final do ano letivo e a consolidar o final do
> período quando as classificações são publicadas. **Inclui uma migração**
> (alarga os valores aceites na origem de um momento).

### Adicionado

- **Momentos formais sugeridos.** Para cada unidade temporal do ano letivo
  (semestre, período ou módulo), a aplicação sabe se o momento intercalar e o
  momento final estão consolidados, por consolidar, ainda por chegar ou não
  realizados, e o mesmo para o final do ano letivo. A Pauta mostra um aviso
  discreto quando o final da unidade aberta está por consolidar, com a ação
  «Consolidar»; o histórico da Pauta lista os momentos formais do ano. A
  aplicação sugere e nunca consolida sozinha.
- **Final do ano letivo.** Consolida-se na Pauta da última unidade do ano,
  com o título do final do ano: a leitura acumulada cobre o ano inteiro e a
  do período fica circunscrita à última unidade.
- **Publicar classificações consolida o final do período**, se ainda não
  houver um momento final válido. Não é uma segunda operação e nunca impede
  nem reverte a publicação.

### Alterado

- A linha temporal da análise, o Quadro Síntese, o percurso do aluno e as
  listas para escolher uma avaliação intercalar leem só a versão em vigor de
  cada momento. Uma versão substituída continua a abrir, marcada como tal, e
  os relatórios e ficheiros já feitos não mudam.

## [0.207.0] — 2026-12-03

> **Consolidação histórica da avaliação, primeira etapa (E08).** Guardar a
> Pauta, exportar para o Inovar ou criar uma avaliação intercalar passa a
> consolidar um momento histórico da avaliação, que preserva a leitura do
> período e a leitura acumulada e pode ser retificado com indicação do motivo.
> **Inclui uma migração** (tabela nova `assessment_moments`; não altera dados
> existentes).

### Adicionado

- **Momentos de consolidação.** Cada momento identifica o tipo (intercalar,
  final de período ou personalizado), a data de referência, quem confirmou e
  as regras em vigor (versão do perfil, escala, arredondamento, pesos dos
  períodos). O conteúdo continua a ser o que já existia: as Pautas guardadas
  e as avaliações intercalares. Não há uma segunda cópia dos resultados.
- **As duas leituras ficam sempre guardadas.** Ao guardar a Pauta numa
  leitura, a outra (período ou acumulada) é guardada com ela.
- **Sem operações novas.** O momento nasce da confirmação que o professor já
  fazia: guardar a Pauta, exportar para o Inovar, criar a avaliação
  intercalar.
- **Retificação com motivo.** Um momento pode ser retificado a partir do
  histórico da Pauta. Fica uma versão nova, válida, e a anterior é preservada
  e continua consultável, marcada como substituída. Se nada mudou desde a
  consolidação, a retificação é recusada.
- O histórico da Pauta passa a mostrar os momentos com as suas versões; a
  Pauta guardada e a avaliação intercalar indicam o momento e a versão a que
  pertencem.

### Notas

- Consolidar não encerra a avaliação nem impede o professor de continuar a
  trabalhar: a Pauta, as classificações e os elementos continuam editáveis.
- As Pautas e avaliações intercalares guardadas antes desta versão continuam
  a abrir como antes e aparecem à parte no histórico.
- Uma avaliação intercalar que pertença a uma cadeia de retificação deixa de
  poder ser eliminada.
- Ficam para etapas seguintes: sugestão automática dos momentos formais,
  final do ano letivo, exportação e restauro dos momentos.

## [0.206.0] — 2026-12-03

> **A exportação de dados passa a incluir os perfis de avaliação ainda não
> utilizados (E10, issue #190).**

### Alterado

- Quando quem exporta é o responsável da organização (o que inclui todas as
  contas pessoais), o ficheiro leva todos os perfis de avaliação da
  organização, com todas as suas versões, mesmo os que nenhuma turma usa. Um
  restauro numa conta vazia repõe-os, e um perfil não utilizado eliminado
  depois da exportação passa a aparecer para recuperação expressa.
- Um membro que não é responsável continua a exportar só os perfis em uso no
  que lhe pertence. Perfis eliminados continuam a não ser exportados.
- O formato do ficheiro não muda (esquema de backup v24) e os backups
  anteriores importam como antes. Restaurar nunca muda a versão do perfil de
  uma turma.

### Testes

- Regressão para os princípios do versionamento: criar e ativar uma versão
  nova não altera as turmas, e alterar domínios preserva pontuações e
  resultados da versão anterior.

## [0.205.0] — 2026-12-03

> **O histórico de auditoria passa a cobrir as operações que faltavam (E06,
> issue #13).** Reutiliza o mecanismo existente: sem módulo novo, sem migração
> e sem alterações de interface além dos rótulos dos eventos novos.

### Adicionado

- Eventos de auditoria para: carregar e remover a fotografia de um aluno;
  eliminar uma planificação; criar, alterar e eliminar perfis de avaliação;
  criar, alterar e eliminar anos letivos e exceções do calendário; feriados
  sugeridos e importação do calendário da escola (um evento agregado cada);
  descarregar a exportação de dados e o ficheiro guardado de uma pauta.
- **Autoavaliação submetida pelo aluno na ligação pública**: fica registada
  sem autor e com a origem indicada. Nunca é atribuída a um professor, mesmo
  que haja uma sessão iniciada no mesmo navegador.
- **Métricas de utilização**: a consulta do painel pela administração fica na
  auditoria da plataforma (uma linha por pessoa, vista e conta em cada 30
  minutos), tal como a concessão da autorização de ver feita no servidor. A
  oposição à recolha e a sua retirada ficam registadas na organização pessoal
  de quem decide, nunca na da escola; quando é executada no servidor a pedido
  da pessoa, fica sem autor.
- O evento do restauro de um backup passa a indicar quantos registos
  eliminados foram recuperados, por tipo.

### Notas

- Os eventos guardam só referências internas, contagens, tipos e datas: nunca
  o conteúdo de fotografias, respostas de autoavaliação, texto escrito por
  pessoas, ligações públicas ou conteúdo de backups.
- Continuam sem evento, por decisão: reordenar grupos, a materialização
  automática de aulas e a navegação normal.

## [0.204.0] — 2026-12-03

> **O restauro de um backup fica mais fiável e passa a permitir recuperar, por
> escolha expressa, o que foi eliminado depois da exportação.** Restaurar para
> uma conta que já tem as turmas deixa de perder o aluno dos registos; um
> registo eliminado depois da exportação deixa de fazer falhar a importação
> inteira; e as notas privadas dos backups antigos deixam de se perder.

### Adicionado

- **Recuperar informação eliminada.** Quando o backup traz registos
  pedagógicos, estratégias e medidas, elementos de avaliação ou perfis de
  avaliação que foram eliminados na conta depois da exportação, a
  pré-visualização lista-os à parte. Por omissão continuam eliminados. Para os
  recuperar é preciso marcar «Quero recuperar informação eliminada» e escolher
  os registos, um a um. O registo volta tal como estava quando foi eliminado:
  nada do ficheiro o substitui, e o que lhe falta e o backup tem é reposto.
- Não é recuperado, e a pré-visualização diz porquê: um registo de uma turma
  que quem importa não leciona; um trabalho de casa quando já há uma marcação
  atual para o mesmo aluno e dia; um perfil de avaliação por quem não é
  responsável da organização.
- A pré-visualização distingue «Alterados» (já existem com dados diferentes;
  fica a versão atual) e «Eliminados», além de novos, existentes, conflitos e
  inválidos, com uma legenda.

### Corrigido

- **Restauro para turmas e inscrições que já existem (issue #66).**
  Estratégias e medidas, participantes, relatórios de aluno, pontuações,
  classificações e autoavaliações ficam ligados ao aluno certo. Antes, a
  estratégia perdia o aluno e um relatório de aluno fazia falhar a importação.
- **Registos eliminados depois da exportação (issue #61).** Uma estratégia, um
  elemento de avaliação ou um perfil eliminado na conta já não faz falhar a
  importação inteira nem é duplicado: o resto do ficheiro é restaurado.
- **Backups antigos com sumário só de notas (issue #183).** Num backup até ao
  esquema v23, um sumário sem conteúdo mas com notas privadas é aceite e as
  notas passam a lembrete pessoal de quem restaura. Não é criado um sumário
  vazio.
- Uma referência a um aluno que não possa ser resolvida interrompe o restauro
  em vez de gravar o registo sem aluno. Participantes de uma estratégia que não
  possam ser associados são avisados na pré-visualização.

### Segurança e integridade

- A confirmação verifica que a conta não mudou desde a análise do backup. Se
  mudou, nada é gravado e pede-se nova revisão da pré-visualização.
- A recuperação é verificada no servidor, dentro da organização de quem
  importa, e nunca altera classificações, o seu histórico de retificações, nem
  versões de perfis.

### Notas técnicas

- O esquema de backup não muda (v24). Os backups anteriores continuam a ser
  lidos como antes.
- Sem migrações.

## [0.203.0] — 2026-12-03

> **As «Notas privadas» das aulas passam a «Lembretes pessoais», um por
> professor.** Até aqui a nota era uma só por aula, sem titular: numa turma com
> mais de um professor, todos a recebiam e qualquer um a podia substituir
> (issue #76). Agora cada professor tem o seu lembrete em cada aula, e só ele o
> lê e altera.

### Alterado

- Na página da aula, o campo chama-se «Lembretes pessoais», com a explicação:
  «Notas de trabalho privadas. Não são partilhadas com outros professores nem
  incluídas nos relatórios pedagógicos.» A mesma designação nas sequências e nos
  diálogos de adiamento.
- Cada professor tem os seus lembretes numa aula, independentes dos de qualquer
  colega. Um coprofessor, um observador ou o responsável da organização não
  recebem os lembretes de outro professor em nenhuma resposta do servidor, e
  gravar o sumário nunca altera os lembretes de outra pessoa.
- Reatribuir a turma não transfere nem altera os lembretes: ficam com quem os
  escreveu.
- «Basear no sumário anterior» traz só o lembrete do próprio. Quando uma aula
  não se realiza, os lembretes descem com o planeamento para a aula seguinte,
  cada um com o seu titular; sem aula seguinte, ficam na última aula como
  lembretes (deixam de ser escritos no texto do planeamento pendente).
- Um lembrete sozinho já não cria um sumário vazio: a aula continua «Por
  preparar».
- Os lembretes continuam fora dos relatórios e do contexto enviado à IA.
- A confirmação de «Eliminar aula» passa a dizer que os lembretes pessoais da
  aula também são eliminados.

### Dados e migração

- Tabela nova `lesson_reminders` (aula, professor, texto). Uma migration move
  para lá as notas existentes: ficam com o professor titular da turma quando há
  exatamente um; quando não há um titular único, o texto é preservado sem
  titular e não é mostrado a ninguém. Nenhum texto é apagado.
- A coluna `lesson_summaries.private_notes` fica vazia e deixa de ser usada;
  sai numa versão posterior.
- A migration não se reverte com lembretes gravados: devolver os textos à
  coluna partilhada voltaria a mostrá-los a todos os professores da turma. O
  rollback é só de código — `docs/lesson-reminders-recovery.md`.
- Um planeamento pendente antigo com um parágrafo «Notas privadas: …» é
  mostrado sem esse parágrafo.

### Exportação e restauro

- Backup **v24**: a exportação pessoal leva os lembretes do próprio (coleção
  `lesson_reminders`) e nunca os de outros professores. O restauro preserva o
  texto e entrega-o a quem restaura — o email do titular que vem no ficheiro é
  só informativo, para um ficheiro editado não poder plantar texto na conta de
  um colega.
- Backups anteriores continuam a ser aceites: as notas privadas que trazem
  passam a lembretes de quem restaura.

## [0.202.0] — 2026-12-03

> **O painel interno de utilização deixa de ter ranking.** Por decisão de
> 2026-12-03, `/admin/usage` já não ordena pessoas em posições nem tem nenhum
> mecanismo de classificação ou comparação competitiva entre utilizadores. Fica
> a visão geral, a lista de contas com informação factual (ordenável e
> filtrável), a ficha individual e os sinais de acompanhamento.

### Removido

- A página «Ranking» (`/admin/usage/ranking`, agora 404), o separador, a rota
  `admin.usage.ranking`, o serviço `UsageRanking` e os tipos e testes
  correspondentes.
- O filtro de antiguidade da conta (`age`), que só existia no ranking. A lista já
  mostra, por pessoa, os dias de observação e a adesão.
- As ordenações «Semanas com atividade» e «Funcionalidades utilizadas», que só
  existiam no ranking. A lista continua a ordenar por última atividade, nome,
  dias ativos e ações; as semanas com atividade continuam na ficha individual.
- As menções a «ranking» nos textos do painel e em `docs/usage-insights.md` e
  `docs/backoffice.md`.

### Não mudou

- A recolha, a agregação, a conservação, a oposição e o texto da Política de
  Privacidade. A classificação das contas (real, teste, interna) é
  categorização para as estatísticas e mantém-se.
- Sem migrations.

## [0.201.1] — 2026-12-02

> **O formulário do elemento de avaliação deixa de falhar em silêncio.** Um
> professor clicou várias vezes em «Preparar grelha de correção» sem ver nada
> acontecer: o servidor recusava, mas o motivo aparecia no topo de um formulário
> longo, fora de vista, e no modo avançado os erros de cada questão nem eram
> mostrados. Saiu da página e perdeu o que tinha escrito.

### Corrigido

- O motivo da recusa aparece junto aos botões, num resumo com todos os erros, e a
  página leva-o à vista. Em cada questão e em cada grupo (modo avançado) aparecem
  os erros do servidor sobre o código, o enunciado, a cotação, o comentário e os
  domínios.
- Antes de submeter, uma nota junto aos botões diz porque não dá para preparar a
  grelha: soma das cotações diferente da cotação total, ou questão com domínios
  cujos pontos não somam a cotação. O botão «Preparar» fica desativado com essa
  explicação; «Guardar» continua disponível. Uma questão sem código (a causa do
  caso) ou com mais de 16 caracteres impede guardar e preparar, e o campo fica
  assinalado.
- Sair do formulário com alterações por guardar pede confirmação (fecho do
  separador e navegação interna). Depois de gravar não pergunta.
- Depois de guardar um rascunho, as questões e os grupos novos passam a ter o
  identificador do servidor, e a gravação seguinte já não os apaga e recria.
- Num elemento que já saiu de rascunho, as mesmas regras impedem também «Guardar
  alterações» (o servidor recusa-o), e a nota diz isso em vez de «guardar continua
  possível».
- As mensagens de validação dizem «cotação da questão», «código da questão»… em
  vez do nome técnico do campo (`items.2.points_possible`).
- Sem migrations.

## [0.201.0] — 2026-11-26

> **O comentário de cada questão passa a ser fácil de encontrar e de escrever.**
> Na 0.199.0 cada questão ganhou um comentário privado do professor, mas só se
> escrevia clicando no código («Q1») na grelha — e nada o anunciava. Agora o
> comentário pode ser escrito nos dois sítios: na grelha, com um ícone sempre
> visível junto ao código, e no próprio formulário de criar e de editar o
> elemento de avaliação.

### Adicionado

- Campo «Critério / comentário (opcional)» em cada questão do formulário de
  criar e editar, nos modos simples e avançado. Ao importar questões de outro
  elemento, o campo vem preenchido com o comentário de origem. Um comentário
  não impede o regresso ao modo simples.

### Alterado

- Na grelha de correção, o código de cada questão mostra sempre um ícone para
  quem pode editar: um balão com «+» discreto quando não há comentário e um
  balão destacado (com o sublinhado pontilhado e o texto ao passar o rato) quando
  há. Sem permissão de edição e sem comentário continua a ser só o código.
- O formulário de edição carrega o comentário atual de cada questão e envia-o
  sempre (texto vazio apaga). Como o campo mostra o valor guardado, editar o
  elemento no formulário nunca apaga um comentário sem o professor o ver. O
  servidor mantém a regra de só gravar o comentário quando a chave vem no
  pedido, o que protege outros clientes.
- Um elemento de avaliação sem resultados registados pode agora ser eliminado,
  na grelha e na página de edição (por exemplo, um rascunho que já não faz
  falta), com confirmação. Assim que existe um resultado, uma nota, uma falta ou
  uma dispensa, só se pode anular, e o servidor recusa a eliminação.
- Sem migrations.

## [0.200.0] — 2026-11-23

> **Comentários sobre alunos nos elementos de avaliação.** Para além do
> comentário de cada questão, o professor pode agora escrever um comentário
> sobre **um aluno** num elemento de avaliação — por exemplo «Apanhado a copiar
> na Q2» ou «Não teve tempo para a Q6». Na grelha de correção aparece um ícone
> junto ao nome: sempre visível quando há comentário (o texto abre ao passar o
> rato ou ao focar com o teclado) e só ao passar o rato na linha quando não há,
> para não atulhar. No separador «Comentários» a nova secção «Por aluno» lista
> os comentários e deixa acrescentar mais. O comentário também aparece no
> acompanhamento do aluno, numa secção «Comentários nos elementos de avaliação».
> **Os comentários são privados do professor**: não entram em cálculos, não
> viajam quando a grelha é copiada para outra turma e só saem no PDF da grelha
> se o professor marcar «Incluir comentários».

### Adicionado

- Comentário por aluno e elemento (`instrument_student_comments`, até 2000
  carateres, um por aluno em cada elemento), gravável também com a correção
  concluída; texto vazio apaga. Recusado em elementos anulados e a quem não
  ensina a turma. Detetam-se duas janelas a gravar ao mesmo tempo.
- Opção «Incluir comentários» na impressão da grelha (desligada por omissão):
  acrescenta, depois da grelha, a observação geral, os comentários das questões
  e os dos alunos, iguais no ecrã, no papel e no PDF.
- Secção «Comentários nos elementos de avaliação» na página do aluno (do mais
  recente para o mais antigo, com ligação ao elemento); só aparece quando há
  comentários, e nunca é enviada à IA.
- Folha «Comentários sobre alunos» na exportação em Excel.

### Alterado

- Um aluno só com comentários escritos sobre ele pode ser removido da turma: o
  Lapispro pergunta antes e avisa que os comentários são apagados (a remoção
  continua recusada se houver avaliações, registos, caracterização, etc.). A
  auditoria regista quantos comentários saíram, nunca o texto.
- Cópia de segurança passa à versão 23 do esquema: `instrument_student_comments`.
  Um backup v22 restaura-se sem comentários; um v23 é recusado por código anterior.
- Uma migration aditiva e reversível (`instrument_student_comments`).

## [0.199.0] — 2026-11-23

> **Comentários nos elementos de avaliação.** A grelha de correção ganha um
> espaço de comentários do professor, sem atulhar a grelha. Cada questão ou
> critério pode ter o seu comentário — por exemplo «Audibilidade 5 + dicção
> 10; nível 4 exige contacto visual» —, que se vê ao passar o rato (ou ao
> focar com o teclado) no código da questão, e se edita ali mesmo. Há um novo
> separador «Comentários», ao lado de «Resultados», onde ficam a observação
> geral (que estava em Resultados) e os comentários de todas as questões. Os
> comentários são privados do professor: não aparecem em relatórios nem para os
> alunos, e nunca são notas nem comentários de alunos.

### Adicionado

- Comentário por questão/critério (`instrument_items.criterion_note`, até 2000
  carateres), gravável mesmo com a correção concluída, como o «Conteúdo».
  Editar o elemento no formulário nunca o apaga.
- Ao copiar a grelha de outro elemento («Importar de outro elemento de
  avaliação»), os comentários das questões vão juntos.
- Separador «Comentários» (`/instruments/{elemento}/comentarios`), com «Geral» e
  «Por questão / critério». Os separadores do elemento passam a ter uma só
  definição, partilhada pela grelha, pelos resultados e pelos comentários.

### Alterado

- A observação geral do professor passa de «Resultados» para «Comentários»; em
  Resultados fica uma ligação. O relatório imprimível dos Resultados continua a
  mostrá-la como antes.
- Cópia de segurança passa à versão 22 do esquema: `instrument_items[].criterion_note`.
  Um backup v21 restaura-se sem comentários; um v22 é recusado por código anterior.
- Uma migration aditiva e reversível (`instrument_items.criterion_note`).

## [0.198.0] — 2026-11-23

> **Reutilizar a grelha de um elemento na criação simples.** A caixa
> «Importar de outro elemento de avaliação» só existia na criação avançada, mas
> é na criação simples, o modo por defeito, que o professor quer copiar, por
> exemplo, as «Apresentações orais» do 7.º A para o 7.º B e o 7.º C. Passa a
> aparecer logo no topo da criação simples, depois da turma, e copia o título,
> a cotação total, as questões e os conteúdos — nunca notas de alunos. Se a
> estrutura importada couber na criação simples, o professor fica nela, com as
> cotações exatamente como na origem; se trouxer bónus, numeração própria ou
> questões de domínios que a turma de destino não tem, passa para a criação
> avançada com uma nota a dizer porquê. Só código; sem migrations.

### Alterado

- O «Conteúdo» de cada questão (a linha «Conteúdo» da grelha) passa a poder
  ser escrito na criação simples, ao lado da cotação, e deixa de impedir a
  volta à criação simples. O pedido de criação simples deixa de recusar o
  rótulo das questões. Os bónus, os grupos com nome e os códigos fora de
  Q1..Qn continuam a ser só da criação avançada.
- Importar um elemento passa a marcar os domínios das questões importadas, na
  criação simples e na avançada; antes, na avançada, os totais por domínio
  ficavam errados depois de importar.

## [0.197.1] — 2026-11-20

> **A lista de turma vem do Inovar, não do Intuitivo.** O diálogo «Importar
> lista de turma», o das fotos e a nota por baixo do formulário de inscrição,
> na página da turma, diziam «Ficheiro Excel exportado do Intuitivo» — mas a
> lista de alunos (modelo EB058e) e as fotografias (modelo EB019) exportam-se
> do Inovar. O texto passa a dizer Inovar ali, na pré-visualização da
> importação, no artigo de ajuda «Importar uma pauta de alunos» (que passa a
> ser encontrado por «inovar») e no cartão «Importação da pauta» do site. A
> importação de correções de testes continua a dizer Intuitivo, porque essa
> folha vem de facto do Intuitivo. Só texto; sem migrations.
>
> Corrige-se também um teste que rebentava sozinho com o calendário:
> `EvaluationSheetReadinessTest` criava o professor com a hora real e só
> depois viajava para 2026-11-20; a partir de 21/11 a subscrição nascia «no
> futuro» e a rota da pauta dava 403. O relógio passa a ficar fixo no `setUp`,
> antes de criar dados.

## [0.197.0] — 2026-11-17

> **Pacote de reunião.** O Lapispro precisa de ligação, e numa reunião de
> avaliação com a rede da escola em baixo o professor fica sem os dados à
> frente. Na Pauta passa a haver «Preparar reunião»: um só ficheiro ZIP, de uma
> turma, com folhas de Excel — a Pauta do período e as dos períodos anteriores
> do ano, o Quadro Síntese e a grelha com os resultados de cada elemento de
> avaliação —, isto é, tudo o que entra no cálculo das classificações. A
> avaliação é contínua, por isso o pacote do período N traz também tudo o que
> está para trás no ano letivo. Um artigo no Centro de
> Ajuda diz o que fazer quando a rede falha e o que levar preparado.

### Adicionado

- Rota `evaluation-sheets.meeting-package`
  (`classes/{class}/pauta-avaliacao/pacote-reuniao/{period}`, com `?momento=`
  como a grelha), no módulo Resultados (plano Base) e declarada antes do
  wildcard `pauta-avaliacao/{period?}`. Autorizada como a Pauta: quem pode ver
  a turma; um colega que não a leciona recebe 403 e um período de outro ano
  letivo ou de outra organização não existe.
- O ZIP leva `1-NN-pauta-….xlsx` (o mesmo ficheiro de «Exportar Excel» da
  Pauta) de cada período do ano até ao pedido — os anteriores no momento final,
  o pedido por último e no momento pedido —, `2-quadro-sintese-….xlsx` (o do
  Quadro Síntese), uma grelha `3-NN-<elemento>-<data>.xlsx` por cada elemento de
  avaliação elegível desses períodos (as pontuações por questão e por aluno e o
  resultado, como a grelha corrigida do elemento), por ordem cronológica e com
  nomes únicos, e um
  `LEIA-ME.txt` com a turma, o período e o momento, a hora de emissão, o que
  entrou, o que ficou de fora e porquê, e o aviso de que é uma cópia que não se
  atualiza, que serve para consultar e não para lançar, e que contém dados de
  alunos identificáveis.
- Entram os elementos elegíveis, pela regra do próprio motor, de todos os
  períodos do ano até ao pedido, agrupados por período no LEIA-ME; os que têm a
  correção por concluir entram assinalados como provisórios. Se o perfil de
  avaliação deixar um período de fora do acumulado, os elementos desse período
  vêm na mesma e o LEIA-ME assinala que não entram no acumulado. Os anulados,
  de diagnóstico, que não contam, ainda em preparação ou de períodos
  posteriores ficam de fora, contados por razão no LEIA-ME. Sem o módulo dos elementos de
  avaliação, ficam de fora as grelhas dos elementos (razão `plan`), sem erro.
  Os nomes dos ficheiros não levam nomes de alunos.
- Nada fica no servidor: o ZIP é escrito num ficheiro temporário e apagado logo
  depois de enviado, com `Cache-Control: private, no-store, max-age=0`.
- Auditoria: um único registo `evaluation_sheets.meeting_package.exported`
  por pacote, sobre a turma, só com contagens e opções (período, momento,
  número de alunos, períodos e Pautas incluídos, documentos incluídos e
  omitidos, elementos incluídos, provisórios, fora do acumulado e omitidos por
  razão) — nunca nomes nem notas.
- Botão «Preparar reunião» na Pauta de Avaliação, junto de «Grelha para
  imprimir»: ligação simples (resposta binária, não uma visita Inertia) com o
  período e o momento que estão no ecrã e um `title` que explica o que traz.
  Não sai impresso.
- Artigo de ajuda «Reunião de avaliação sem Internet: o que levar preparado»
  (`reports.meeting-without-internet`), em «Relatórios e pautas» e ligado à
  Pauta: começa pelo botão «Preparar reunião», diz o que entra e o que fica de
  fora, que os PDF continuam a tirar-se um a um para quem prefere papel e que o
  Mapa de Medidas e a Análise não vêm no pacote, e mantém o conselho de usar os
  dados móveis do telemóvel. Diz que as cópias servem para consultar e não para
  lançar, e que são dados de alunos identificáveis.
- Testes: `MeetingPackageTest`, `MeetingWithoutInternetArticleTest` e a ligação
  «Preparar reunião» em `Show.test.ts`.

### Alterado

- `ClassResultsCalculator::eligibleInstrumentIdsUpTo()`: os elementos elegíveis
  de todos os períodos do ano até um dado período, pela mesma regra de
  elegibilidade do motor e sem a escolha por período do perfil.
- Fonte única dos ficheiros: o que o Excel da Pauta e o Excel do Quadro Síntese
  faziam dentro dos controladores passou para `LiveEvaluationSheet` e
  `ClassSynopsisExport`, que os controladores e o pacote usam; a grelha de cada
  elemento sai de `WriteInstrumentResults`, como já saía. O comportamento dos
  endpoints não muda, incluindo os seus registos de auditoria individuais; o
  pacote não os emite.
- O artigo «grelha de avaliação da turma» passa a apontar para o artigo da
  reunião sem Internet.

## [0.196.1] — 2026-11-15

> **Dois níveis podem ter a mesma designação.** Em muitas escolas a escala é de
> 1 a 5 e os níveis 1 e 2 são ambos «Insuficiente». O diálogo «Personalizar
> escala» recusava nomes repetidos, e a alternativa — uma escala de quatro
> níveis — dava a menção certa mas o número errado («Suficiente» passava a ser o
> nível 2). A proibição sai: cada nível continua a ter o seu número, o seu corte
> e o seu código do Inovar, e é por eles que se distingue.

### Alterado

- `ScaleMentionsRequest` deixa de recusar designações repetidas; o aviso
  imediato do diálogo sai com ela.
- Nas folhas compactas (grelha, pauta, intercalar), dois níveis com a mesma
  designação partilham a sigla («I») em vez de serem tratados como uma colisão
  que trocava todas as siglas pelos códigos; a legenda mostra-a uma só vez.
  Onde o professor escolhe um nível, a lista já mostrava «1 — Insuficiente» e
  «2 — Insuficiente».

## [0.196.0] — 2026-11-12

> **A escala é da escola.** Um professor cuja escola usa quatro menções tentou
> encaixá-las nos cinco níveis do Lapispro deslocando os nomes: os 20–49 %
> passaram a ler-se «Suficiente» e os 90–100 % «Não Observado». O diálogo
> «Personalizar menções» só deixava mudar nomes. Passa a chamar-se
> **«Personalizar escala»**: de 2 a 10 níveis, cada um com a sua designação, o
> corte inteiro «a partir de X %» (o primeiro começa sempre em 0) e o código
> que a escola definiu no Inovar — escrito à mão, com sugestão automática
> (Fraco→F, Insuficiente→I, Suficiente→S, Bom→B, Muito Bom→MB) enquanto o
> professor não lhe mexer —, mais «a partir de que nível é positiva». Ao lado de
> cada linha vê-se o intervalo que os cortes dão («20 – 49 %»); «Adicionar
> nível», «Remover» e «Repor a escala do Lapispro» fazem o que dizem. Por
> defeito nada muda: os perfis novos abrem na «Escala 1 a 5» com os mesmos
> níveis, cortes e códigos de sempre. Códigos repetidos ou em falta dão um aviso
> que não bloqueia; sem código em todos os níveis a escala não exporta para o
> Inovar, e o exportador diz quais.
>
> **Uma vez só, para todos os perfis.** O diálogo ganha o «Nome da escala» e a
> caixa «Usar como escala da organização — os perfis novos abrem com ela». Os
> perfis novos abrem com a escala da organização; os existentes não mudam
> sozinhos (a versão ativa é congelada) e escolhem-na na lista, onde aparece em
> primeiro lugar nas escalas personalizadas, marcada «(escala da organização)».

### Adicionado

- Migration `organizations.default_scale_id` (nullable, FK para `scales`,
  `ON DELETE SET NULL`), reversível. É só um apontador; não viaja no backup nem
  no pacote de configuração.
- `ScaleCutsToBands`: o único sítio que converte cortes em bandas, pela
  convenção do `SystemScalesSeeder` (corte 50 → mínimo 49.500000, máximo do
  nível anterior 49.499999). Com os cortes por defeito dá exatamente a «Escala
  1 a 5» do sistema.
- `SetOrganizationDefaultScale`: a escala da organização move-se com o
  copy-on-write, desmarcar só limpa o apontador que apontava para esta escala e
  nunca aponta para uma escala de outra organização.

### Alterado

- `DeriveScaleWithLabels` passa a `DeriveCustomScale`: os níveis vêm do pedido,
  não da cópia da origem. Enquanto a escala derivada não está congelada
  sincroniza-se em cima (cria, atualiza, apaga os níveis que sobram); congelada,
  cria-se uma nova. O nome da escala é o que o professor escreveu; um nome que já
  existe noutra escala da organização é um erro do campo (só o nome de origem,
  «Escala 1 a N · perfil», ganha « (2)»).
- `POST scales/{scale}/mencoes` recebe
  `{levels: [{label, from_percent, inovar_code}], first_positive_level, scale_name, use_as_organization_default, profile_name}`.
  O campo `labels` deixa de existir.
- Os códigos do Inovar já não são uma lista fechada: `InovarCodeResolver`
  aceita o texto que a escola definiu (1 a 8 caracteres, sem espaços) e F, I, S,
  B, MB ficam só como sugestões por defeito (`DEFAULT_SUGGESTIONS`). A
  validação do pacote de configuração e do backup segue o comprimento da coluna.
- A auditoria `scale.mentions_customised` guarda os níveis completos, a
  fronteira positiva e `organization_default`.

### Corrigido

- Importar um pacote de configuração com uma escala própria falhava com um erro
  de atribuição em massa (`scale_id`); os níveis passam a ser criados pela
  relação da escala.

## [0.195.0] — 2026-11-12

> **A grelha de correção grava sozinha.** Em 2026-11-07 um professor perdeu
> classificações que só existiam no rascunho local do browser. A partir de
> agora, três segundos depois da última alteração, a grelha envia as células
> alteradas para o servidor pelo mesmo pedido que o «Guardar» — só as
> alteradas, com a versão de cada célula — e diz ao lado do contador o que
> está a fazer («Guarda sozinho daqui a instantes.», «A guardar…», «Guardado
> automaticamente às 20:31.»), sem toasts. Ficam de fora, até o professor
> sair delas ou as corrigir, a célula que ainda está a ser escrita e as notas
> acima da cotação; sem ligação não há tentativa (o rascunho local continua a
> proteger) e, quando a ligação volta, grava o que ficou; um erro do servidor
> fica escrito ao lado do botão e a gravação automática espera por uma
> alteração nova em vez de insistir. «Guardar» continua a ser a confirmação
> explícita e «Concluir correção» continua a exigir tudo guardado. Uma célula
> corrigida enquanto a gravação anterior ia a caminho fica agora, e com
> razão, «por guardar» — antes perdia-se em silêncio. Sem migrations.

### Alterado

- `POST instruments/{instrument}/scores` aceita `autosave` (booleano): com
  ele não há toast de sucesso; o aviso de células obsoletas mantém-se.
- Numa aula que não se realizou, a frase do número da lição diz o resultado
  que a aula teve («Turma noutra atividade: esta aula não tem número de
  lição.») em vez de «Professor ausente» para tudo — no editor da página da
  aula e no do cartão da semana.

## [0.194.2] — 2026-11-12

> **Guardar a caixa vazia numa aula ainda não lecionada limpa o sumário.** Um
> professor que se enganava no sumário de uma aula por preparar, apagava o
> texto e carregava em «Guardar» ouvia «O campo content é obrigatório» (ou, no
> browser, «Preencha este campo») — e só saía dali pelo botão «Limpar sumário»
> ou a pensar em eliminar a aula. Agora, numa aula aberta, gravar com a caixa
> vazia faz o que «Limpar sumário» faz: o texto sai, as notas, os recursos e
> o TPC do mesmo pedido ficam, a aula volta a «Por preparar», e a mensagem diz
> «Sumário limpo. A aula foi mantida.» — na página da aula e no cartão da
> semana. Numa aula já lecionada o sumário continua obrigatório, mas a recusa
> passa a dizer «Escreve o sumário desta aula.». Sem migrations.

## [0.194.1] — 2026-11-12

> **Uma aula que não se realizou não tem sumário.** Depois de anular um
> «Lecionada» (ou de registar «Professor ausente», «Turma noutra atividade» ou
> «Aula não realizada»), a página da aula continuava a mostrar o editor de
> sumário com campo obrigatório e «Guardar», como se fosse uma aula normal, e o
> servidor aceitava o texto — a semana passava a mostrá-lo como sumário de uma
> aula que não houve. Agora o servidor recusa-o com a razão; a página mostra
> uma nota («Esta aula não se realizou: não tem sumário. O que estava planeado
> passou para a aula seguinte.») e, se ficou texto gravado por engano,
> mostra-o só para leitura com «Limpar sumário» à mão; o cartão da semana
> deixa de oferecer «Escrever sumário» e «Projetar sumário» nessas aulas. A
> frase do número passa a nomear o resultado certo em vez de «Professor
> ausente» para tudo. Sem migrations.

## [0.194.0] — 2026-11-12

> **Anular um «Lecionada»: a aula não se realizou.** Uma aula fechada por
> engano como lecionada (sumário, número, assiduidade) não tinha volta: a
> correção do resultado recusava-a e o registo retroativo só aceita aulas
> vazias. Passa a haver «Corrigir: a aula não se realizou» na página da aula,
> para quem a fechou, e «Anular lecionada» na área «Retificações», para a
> direção de uma organização institucional, sem ler sumário nem faltas. A aula
> passa a «Aula não realizada» com causa e motivo e perde o número; a
> assiduidade é apagada; sem aulas fechadas a seguir, o sumário passa para a
> aula seguinte e as abertas renumeram-se; com aulas fechadas a seguir, o
> sumário fica no histórico da aula (só o professor o lê) e a numeração fica
> com a lacuna — nenhuma aula lecionada muda de número. Tudo no histórico de
> correções e na auditoria. Sem migrations.

### Adicionado

- `AnnulTaughtLesson`, `PATCH lessons/{lesson}/outcome/annul`,
  `LessonPolicy::annulTaught`, `LessonOutcomeRectification::KIND_ANNULMENT`.
- Página «Aulas fechadas» por turma em «Retificações»
  (`classes/{turma}/retificacoes/aulas`); o índice de «Retificações» passa a
  enviar `lessonClasses` (só identificação das turmas).

## [0.193.0] — 2026-11-11

> **As menções da escola, por perfil — e «Escala 1 a 5» por defeito.** A
> apreciação qualitativa da pauta só existe numa escala de níveis, e um perfil
> criado em «Percentagem» mostrava só números sem dizer porquê. Os perfis novos
> passam a abrir em «Escala 1 a 5»; a Pauta de uma turma cuja escala não tem
> menções diz-o numa linha, com ligação ao perfil; e o professor pode
> «Personalizar menções» — dar aos cinco níveis os nomes que a sua escola usa
> («Muito insuficiente» em vez de «Fraco»). Por defeito nada muda: quem não
> mexer continua a ver Fraco, Insuficiente, Suficiente, Bom, Muito Bom. Os
> níveis, as bandas de percentagem e os códigos Inovar não são editáveis. Sem
> migrations.

### Adicionado

- `DeriveScaleWithLabels`: escala da organização derivada da «Escala 1 a 5»
  (`derived_from_scale_id`), níveis copiados campo a campo, só o nome muda;
  copy-on-write depois de congelada, como o modelo de domínio já previa.
- `POST scales/{scale}/mencoes` e o diálogo «Personalizar menções» no
  formulário do perfil.
- Perfil novo abre com «Escala 1 a 5»; nota na Pauta quando a escala não tem
  menções.

### Alterado

- A Pauta envia a chave nova `schoolClass.profile_edit_url` (nula numa escala
  com menções). As fixtures de caracterização das superfícies Base
  (`tests/Fixtures/AdvancedAnalysis/`) foram regeneradas de propósito por isso.

## [0.192.0] — 2026-11-10

> **Pauta de Avaliação: de onde vem o quantitativo de cada domínio.** A pauta
> mostrava a percentagem de cada domínio sem dizer que elementos de avaliação a
> produziram, e o professor tinha de ir à grelha de correção de cada instrumento
> para o reconstituir. Passa a haver a opção «Elementos de avaliação» em
> «Mostrar:», desligada por omissão: ligada, cada domínio lista por baixo do
> quantitativo os instrumentos que entraram no cálculo — título e percentagem
> obtida em cada um («Teste de Compreensão Leitora · 93,1%») — e, para os que
> não contaram, o motivo («Ausência», «Por avaliar», «Fora do período de
> matrícula»). Passar o rato ou o foco por cima diz os pontos obtidos e a
> cotação ponderada neste domínio, o peso efetivo do instrumento e o número de
> questões. Nada é recalculado: a lista é a explicação que o motor já produz,
> organizada por instrumento, e a soma dos pontos dos elementos contados é o
> quantitativo do domínio. Só na pauta viva: a fotografia guardada não a leva
> (payload v3 intacto), nem o CSV/Excel. «Imprimir» em «Como no ecrã» leva a
> lista; em «Numa página» não cabe e a pauta avisa. Sem migrations.

### Adicionado

- `App\Services\Assessment\EvaluationSheetElements`: agrupa por instrumento os
  `included`/`excluded` da explicação do motor, uma consulta de instrumentos para
  a turma inteira; pontos ponderados pela alocação ao domínio, bónus fora do
  denominador, peso efetivo como fatia do denominador do domínio.
- `BuildEvaluationSheet::for(..., withElements: true)`: cada
  `students[].domains[]` ganha `elements`; o controller da pauta pede-o, a
  `CaptureEvaluationSheet` não.
- `CalculationEngine`: as entradas `included` da explicação passam a registar
  `instrument_id`, como as `excluded` já faziam. Sem alteração de aritmética
  nem de regra — `VERSION` fica.
- `EvaluationSheetViewControls`/`EvaluationSheetTable`: interruptor «Elementos
  de avaliação» (só quando a pauta os traz) e lista por domínio na célula
  «Quant.»; a folha compacta de impressão não muda.

### Alterado

- Fixtures de caracterização regeneradas de propósito, só na Pauta:
  `tests/Fixtures/AdvancedAnalysis/pauta-{base,pro}.{paths.txt,sha256}` (as
  chaves `elements` novas) e as duas entradas «pauta, N.º período» de
  `base-surfaces.json`. Nenhuma outra superfície Base mudou.

## [0.191.2] — 2026-11-08

> **Avaliação intercalar: imprime-se numa página.** A página de uma avaliação
> intercalar é um painel — cartões, distribuição, domínios, mapa — e não tinha
> «Imprimir». Passa a ter: sai um documento próprio, só com o mapa daquela
> data, numa A4 horizontal: n.º e nome, uma célula por domínio com o
> quantitativo e a menção em sigla («78,0% · B»), e a coluna «Menção» com o
> código e a sigla («4 · B»); informação parcial com asterisco e nota; legenda
> das siglas numa linha; letra de 7,5 pt a encolher até caber. Tudo sai do
> retrato guardado — nomes, domínios e menções são os dessa data. O resto da
> página fica no ecrã. Sem migrations.

### Adicionado

- `results/InterimAssessment.vue`: botão «Imprimir», documento
  `PrintableDocument` só para o papel, medição e escala via `printFit`, aviso
  «Imprime-se a N %» na barra de ações. O ficheiro entra no teste-guarda do
  CSS de impressão.

## [0.191.1] — 2026-11-08

> **Pauta de Avaliação: imprime-se numa página.** O «Imprimir» da pauta saía
> como o ecrã está — a grelha a 9 pt, duas colunas por domínio, parágrafos
> explicativos — e uma turma com cinco domínios enchia várias folhas. Passa a
> sair, por omissão, numa só A4 horizontal: uma célula por domínio com o
> quantitativo e a apreciação em sigla («78,0% · B»), domínios em sigla nos
> cabeçalhos («Oral.», «Edu. Lit.»), «Nível» e «Autoav.», legenda das siglas
> numa linha no lugar do parágrafo longo, letra de 7,5 pt a encolher até 6 pt.
> A apreciação de cada domínio sai no papel **mesmo com o detalhe desligado**
> no ecrã; a decisão do professor sai a negrito. O seletor «Disposição» ao lado
> do botão («Numa página» / «Como no ecrã») é lembrado neste browser, e «Como
> no ecrã» imprime exatamente como até aqui. Nada muda no ecrã nem no
> servidor; a pauta guardada não é tocada. Sem migrations.

### Adicionado

- `EvaluationSheetTable`: prop `printCompact` que monta a folha compacta
  (segunda tabela, escondida no ecrã) a partir das mesmas leituras de menção
  que a grelha do ecrã; siglas de `abbreviations.ts`.
- `evaluation-sheets/Show.vue`: disposição do papel lembrada em
  `lapis:print-layout:evaluation-sheet`; medição da folha compacta e escala
  via `printFit` e a prop `fit` do `PrintableDocument`; aviso «Imprime-se a
  N %» junto ao botão.

## [0.191.0] — 2026-11-07

> **Grelha de correção: imprime-se numa página.** Ao imprimir pelo browser, a
> grelha de um elemento de avaliação saía em várias páginas — as perguntas
> partidas em blocos, cada bloco na sua folha, e a legenda das questões no
> fim —, e a leitura de conjunto perdia-se. Passa a sair, por omissão, numa
> só A4 horizontal: um bloco com todas as colunas, cabeçalhos em sigla (o
> número da pergunta, «G.V», «Edu. Lit.») com legenda de uma linha, e a letra
> a encolher até 6 pt. Quando nem assim cabe, as linhas seguem para a página
> seguinte com o cabeçalho repetido; as colunas nunca se partem. A disposição
> em blocos continua disponível no seletor «Disposição». O PDF do servidor
> não muda. Sem migrations.

### Adicionado

- `printFit`: ajuste de uma tabela a uma página (largura e altura, piso de
  6 pt), em funções puras, para reutilizar na pauta e nas intercalares.
- `Abbreviations` (PHP) e `abbreviations.ts`: a mesma regra de siglas nos dois
  lados, com os mesmos casos de teste.
- `PrintableDocument`: prop `fit` que publica a escala como variável CSS.
- Grelha do elemento de avaliação: disposição `uma-pagina` (por omissão na
  pré-visualização) ou `blocos`; siglas e legenda no documento; aviso no ecrã
  com a escala aplicada.

### Alterado

- Em `uma-pagina` a legenda das questões vem desligada por omissão; em
  `blocos` continua ligada. O PDF usa sempre `blocos`.

## [0.190.2] — 2026-11-07

> **Grelha de correção: um rascunho de uma versão anterior já se recupera.**
> Quando a estrutura do elemento de avaliação mudava depois de o professor
> escrever classificações sem as gravar (por exemplo ao associar domínios ou
> editar cotações), o Lapispro limitava-se a oferecer «Descartar rascunho» e
> as notas perdiam-se. Passa a oferecer «Recuperar alterações» com um aviso
> para conferir os valores antes de guardar; as células que já não pertencem
> a nenhuma pergunta ou aluno da grelha são ignoradas. Sem migrations.

### Corrigido

- `instruments/Grid`: um rascunho cuja estrutura já não coincide com a atual
  é recuperável se pelo menos uma célula ainda existir na grelha, numa faixa
  âmbar que indica quantas células serão ignoradas. Só quando nenhuma célula
  se aplica se mantém a mensagem com «Descartar rascunho». Nunca se oferece
  em grelhas só de leitura.

## [0.190.1] — 2026-11-04

> **Grelha de correção: o cabeçalho fica à vista.** Ao corrigir, descer de
> aluno em aluno fazia desaparecer a linha com o n.º das perguntas e as
> cotações, e o professor deixava de saber quanto valia o que estava a
> classificar. A grelha passa a ser um painel que rola nos dois eixos, com o
> cabeçalho (grupos, perguntas, cotações, «Conteúdo») preso ao topo — tal
> como a coluna «Aluno» já o estava à esquerda. Sem migrations.

### Corrigido

- `instruments/Grid`: o contentor da grelha tem altura máxima (75 % do
  ecrã) e rola na vertical e na horizontal, o mesmo padrão da pauta e da
  sinopse; o `<thead>` é `sticky` e opaco, para que nada do que desliza por
  baixo transpareça.
- A barra de deslocação horizontal colada ao fundo da janela deixa de
  esconder as barras nativas do painel (a vertical é o único sinal de que há
  mais alunos abaixo) e só aparece enquanto o fundo do painel está fora do
  ecrã — quando a barra nativa entra no ecrã, a colada sai; nunca há duas.

## [0.190.0] — 2026-11-03

> **Uma conta conta como «Utilização real» até prova em contrário.** Até aqui
> toda a organização nascia «Por classificar» e o segmento «Utilização real» do
> painel ficava a zeros até alguém classificar à mão. Em produção só há contas
> pessoais de professores; as de QA e de teste marcam-se como `test` à mão.
> Uma migration (só metadados da coluna e um backfill), sem alteração de acesso,
> plano ou recolha.

### Alterado

- O valor de origem de `organizations.usage_classification` passa de
  `unclassified` a `real` (DEFAULT da coluna e `Organization::$attributes`).
  Continua a não haver inferência: nada é derivado de `is_test_account`, do nome,
  do email, do plano ou da atividade.
- Backfill único (`2026_11_28_000100_default_usage_classification_to_real`): as
  organizações `unclassified` com `usage_classified_at` nulo, que nenhuma pessoa
  decidiu, passam a `real`. As que um operador pôs em «Por classificar» ficam. O
  `down()` repõe o DEFAULT mas não desfaz o backfill.
- «Por classificar» passa a ser um estado explícito («um operador olhou e ainda
  não decidiu»); o aviso do painel só aparece se houver contas postas assim. Os
  textos dos segmentos, das definições do painel e da documentação acompanham.
- Ficha da conta: ao lado da classificação indica-se «por defeito, ninguém
  decidiu» ou «decidido em {data}».

### Adicionado

- Os cinco cartões de «Em resumo» do painel de utilização dizem QUEM são as
  pessoas, não só quantas: «Ver quem» abre a lista por ordem de nome, com
  ligação à ficha de cada uma e a etiqueta «Interno». O «Primeiro registo útil»
  separa «Chegaram» de «Ainda não». Vem em `headline.people`, da mesma consulta
  e do mesmo âmbito das contagens; sem recolha nova.

## [0.189.1] — 2026-11-02

> **Correção do «Ligados agora»: as sessões são JSON.** A 0.189.0 lia o payload
> da sessão como `serialize()`, mas `config/session.php` guarda as sessões em
> JSON — em produção a deteção do acesso técnico (impersonação) nunca
> funcionava e a pessoa impersonada aparecia como ligada. Sem migrations.

### Corrigido

- `OnlineNow` descodifica o payload no formato de `session.serialization`
  (JSON por omissão; `serialize()` só se a configuração o pedir). Os testes
  passam a gravar as sessões como a aplicação as grava, e um teste afirma o
  formato JSON explicitamente.

## [0.189.0] — 2026-11-02

> **Painel de utilização: «Ligados agora» e linguagem de «contas».** A visão
> geral passa a mostrar, no momento, quem tem uma sessão iniciada, e o painel
> deixa de falar de «organizações» (em produção cada organização é um
> professor): fala de **contas**. É só apresentação — a regra por omissão
> (conta nova «Por classificar»), os segmentos e o esquema ficam como estavam.
> **Sem migrations. A vista «Ligados agora» lê a tabela de sessões que já
> existe, sem criar nenhum registo nem histórico: deixa de mostrar a sessão
> quando ela expira.**

### Adicionado

- **«Ligados agora»** na visão geral de `/admin/usage`, antes dos filtros e
  independente deles: quantas pessoas estiveram ativas nos últimos 15 minutos,
  quantas têm sessão nas últimas 2 horas (`session.lifetime`) e a lista nominal
  (ligação à ficha quando a pessoa já tem estado agregado, etiqueta «Interno»,
  «há N min»), com um botão «Atualizar» que volta a ler só esta secção. Uma
  entrada por pessoa; ficam de fora quem se opôs à recolha, quem pediu o
  encerramento e as contas anonimizadas; o acesso técnico (impersonação) não
  conta como a pessoa estar ligada. Serviço `OnlineNow`.
- A Política de Privacidade, na secção das métricas de utilização, diz que a
  equipa autorizada pode ver no momento que contas têm sessão iniciada, que a
  vista lê o registo de sessão já descrito, não cria registos novos nem guarda
  histórico. A versão da Política não muda (a validação jurídica das métricas
  continua pendente).

### Alterado

- O painel de utilização fala de **contas** em vez de organizações: o filtro
  «Conta» (as contas pessoais aparecem com o nome do professor, e as opções
  trazem o `type`), o aviso «N contas estão por classificar e não entram na
  utilização real.», as descrições dos segmentos e das classificações, a
  definição de «Segmentos», a ficha de uma pessoa («Contas») e a ficha da conta.
  `docs/usage-insights.md` explica que «conta» é a organização pessoal de um
  professor ou uma instituição.

## [0.188.1] — 2026-11-02

> **Textos legais das aulas não realizadas, prontos mas por publicar.** A
> Política de Privacidade e o Acordo de Tratamento de Dados passam a descrever
> o registo de aulas não realizadas (causas fechadas, as três opções de greve,
> quem vê o quê, correções) — mas só a partir de uma data própria,
> `LAPIS_LEGAL_LESSON_SERVICE_DATE`, vazia por defeito. Sem essa data, ou com
> uma data futura, os documentos continuam a mostrar o texto anterior com a
> data anterior. **Nada é dado como aceite em nome de ninguém; sem migrations;
> as duas chaves das aulas não realizadas continuam desligadas por defeito.**

### Adicionado

- `lapis.legal.lesson_service_effective_from` (`LAPIS_LEGAL_LESSON_SERVICE_DATE`,
  `Y-m-d`): a data da versão da Política/Acordo que descreve o serviço letivo.
  Chegada a data, os dois documentos mostram o texto novo com essa data e o
  aviso da Política volta a aparecer a quem o tinha fechado antes, com mensagem
  própria. Fechar o aviso não é aceitar; os Termos não mudam.
- **Aviso prévio, como a Política promete:** a versão nova é anunciada na
  aplicação **7 dias antes** da data — a faixa diz «A partir de … passam a
  descrever …» e dá a ler a versão que vem (`/privacidade?versao=proxima` e
  `/tratamento-de-dados?versao=proxima`, marcadas como «versão que entra em
  vigor em …»); a página em vigor diz que vem uma versão nova. Quem fechar a
  faixa durante o anúncio não a volta a ver na data. Fora do anúncio, o
  parâmetro não mostra nada.
- `docs/legal/lesson-service-policy-proposal.md` §3b: o que continua por
  validar por quem tem competência (enquadramento da adesão, conservação do
  histórico, comunicação das correções, retenção dos backups, se uma alteração
  material exige nova aceitação, aviso prévio, a própria data).

## [0.188.0] — 2026-11-02

> **Uma grelha cheia de classificações já não fica «Por classificar».** Quando
> as perguntas de uma grelha não têm domínio — o que acontece a uma importação
> Intuitivo pergunta a pergunta — a grelha e o separador Resultados dizem-no e
> oferecem o passo em falta: **associar cada grupo a um domínio do perfil da
> turma, uma vez**, sem voltar a introduzir uma única classificação. A partir
> daí a classificação oficial, os resultados por domínio e o acompanhamento da
> turma são calculados como sempre. **Sem migrations.**

### Adicionado

- **«Associar domínios»** na grelha de correção e nos Resultados, visível só
  quando há perguntas sem domínio: um diálogo com um domínio por grupo
  (pré-sugerido quando o nome do grupo já o diz — «GRUPO II - Leitura») e
  `POST /instruments/{ulid}/domains`. Só as perguntas sem alocação recebem uma,
  a 100 %; classificações, cotações e alocações existentes não mudam; um
  domínio fora do perfil ativo é recusado. Registado na auditoria.
- **Setas do teclado na grelha de correção**, como numa folha de cálculo: ← →
  mudam de pergunta na mesma linha (só entre células editáveis; subtotais e
  totais saltam-se), ↑ ↓ mudam de aluno na mesma pergunta, Enter confirma e
  desce, Esc repõe o que a célula tinha ao entrar. ← e → só mudam de célula com
  o cursor no início/fim do texto — a meio, movem o cursor. A célula de destino
  fica selecionada e visível; Tab e o rato continuam a funcionar; numa grelha
  concluída o foco move-se mas nada é editável.
- **Barra de deslocação horizontal sempre à mão:** fixa ao fundo da janela
  enquanto a grelha está à vista, sincronizada com a tabela nos dois sentidos,
  sem scroll horizontal da página; a coluna do aluno continua fixa.
- **Menções qualitativas nos subtotais e no total da grelha:** cada subtotal
  mostra «12/16 · 75,0 % · Suficiente» e o total «68/100 · 68,0 % · Bom», com
  a escala do perfil da turma (sem escala paralela, mesmo arredondamento
  half-up do motor para mostrar, valor exato para decidir). São menções
  indicativas da pontuação bruta — a classificação oficial continua a ser a do
  motor, na coluna da direita — e só existem com a secção (ou a linha) completa:
  uma soma a meio não tem menção nem cor.
- **Cores das classificações**, na grelha (subtotais, total e coluna oficial) e
  nos Resultados: **vermelho** abaixo de 49,5 % (49,5 exato não é vermelho),
  **verde** acima da média da turma nesse grupo/domínio ou no global (igual à
  média não é verde; alunos sem avaliação ficam fora da média, um zero conta);
  o vermelho prevalece; nada é decidido sobre valores arredondados. Temas claro
  e escuro; o significado nunca depende só da cor (texto para leitores de ecrã e
  `title`).
- **Resultados por domínio no separador Resultados:** a tabela por aluno passa a
  «Nº · Aluno · um domínio por coluna · Classificação global · Apreciação
  global»; cada domínio mostra pontos/cotação, percentagem e menção, e a
  classificação global mostra também a soma dos pontos sobre a cotação total.
  Só os domínios tocados pelo instrumento, agregados pelo motor.
- **Linha «Conteúdo» na grelha de correção:** por baixo dos cabeçalhos das
  perguntas, uma célula facultativa por pergunta para o conteúdo avaliado
  («Texto narrativo», «Inferências»…), guardada ao sair da célula no campo da
  pergunta que a impressão (legenda «Descrição») e o Excel já mostravam. Não é
  uma linha de avaliação: não toca em classificações, subtotais nem totais, e
  fica fora da navegação por setas. Editável mesmo com a correção concluída;
  só de leitura num elemento anulado.

### Alterado

- **Vírgula ou ponto na classificação:** `3,5` e `3.5` valem o mesmo; o valor
  mostra-se sempre com vírgula depois de confirmado, sem arredondar. Um texto
  que não é um número (`3,5,1`, `abc`) fica assinalado, não entra na grelha e
  bloqueia o Guardar até ser corrigido ou reposto com Esc. O campo deixou de
  ser numérico (sem setas de incremento); a cotação máxima continua validada.
- A coluna da classificação oficial tem largura mínima e linhas sem quebra: com
  cinco domínios, cada aluno chegava a ocupar 300 px de altura.

## [0.187.2] — 2026-11-02

> **Importação Intuitivo: o 500 do último passo corrigido, a revisão mostra
> todas as classificações e os alunos identificam-se pelo primeiro nome e
> último apelido.** **Sem migrations, sem seeder, sem alterações às aulas não
> realizadas.**

### Alterado

- **«Rever e importar» é a grelha que vai ser criada.** Num detalhe por
  perguntas, a revisão mostra, para cada aluno, a classificação de cada
  pergunta debaixo do seu grupo, o subtotal de cada grupo e o total com a
  cotação global — em vez de uma percentagem e do número de perguntas. Uma
  célula em branco é um traço, nunca um zero; um grupo com uma célula em branco
  não tem subtotal, e o aluno não tem total. A tabela tem o seu próprio scroll
  horizontal e o nome do aluno fica fixo.
- **Identificação dos alunos pelo primeiro nome e último apelido.** Quando a
  plataforma escreve menos nome do que a escola («João Manuel Cunha» contra
  «João Pedro Cunha»), o aluno é associado automaticamente desde que seja o
  único da turma com esse primeiro nome e esse último apelido; as partículas
  («de», «da», «dos», «e») não contam como apelido, e um nome de uma só palavra
  nunca é associado por esta regra. Dois alunos nessas condições continuam a
  ser uma pergunta ao professor. Depois de guardar, a revisão continua a dizer
  por que razão cada par foi feito («Primeiro nome e último apelido»,
  «Confirmado por si»).

### Corrigido

- Confirmar a importação de uma ficha cujo último grupo é uma só coluna com o
  título completo no cabeçalho (por exemplo «GRUPO V - Expressão escrita»)
  terminava em `500`: esse texto era usado como código da pergunta e a coluna
  `instrument_items.code` tem 16 caracteres. O código passa a ser a posição da
  pergunta (`Q17`) quando o original não cabe; o texto inteiro fica como rótulo.
  A transação foi sempre revertida, por isso a tentativa falhada não deixou
  instrumento, grelha nem classificações.

## [0.187.1] — 2026-11-02

> **«Aula não realizada» — as três opções de uma greve.** Numa aula não realizada
> por greve o professor escolhe entre **«Greve»** (sem especificação, a opção por
> defeito), **«Greve do professor»** (uma indicação facultativa de que o próprio
> aderiu) e **«Greve — escola encerrada»** (a escola estava encerrada por causa
> da greve). **Sem migrations, sem seeder, sem alterações ao Intuitivo.** As duas
> chaves continuam desligadas por defeito: nada disto está ao alcance de um
> professor até serem ligadas, o que depende da validação jurídica e da
> atualização dos textos legais (não incluída nesta versão).

### Alterado

- **«Greve — escola encerrada»** (`school_closed`) descreve a escola e não uma
  pessoa: lê-se como a causa por toda a turma, viaja inteira na exportação de um
  colega (não conta como aula «reduzida») e **não depende da chave da adesão**.
  Não é «Não aderi».
- **«Greve do professor»** (`adhered`, antes «Aderi à greve») continua a ser uma
  declaração voluntária e individual, reservada ao professor que a registou, e é
  a **única** opção controlada por `LAPIS_STRIKE_ADHESION_RECORDING`. «Greve» e
  «Greve — escola encerrada» só dependem de `LAPIS_LESSON_NOT_HELD_ENABLED`.
- «Não aderi à greve» e «Adesão não confirmada» (`not_adhered`, `not_informed`)
  já não se oferecem; os registos que os tenham continuam a ler-se, sem conversão.
- O relatório «Serviço letivo» ganha, no bloco pessoal, a linha «Greve — escola
  encerrada».
- **Desligar uma chave depois de haver registos** não apaga nem esconde nada: as
  aulas, a semana, o relatório e a exportação continuam a lê-los, e uma declaração
  já gravada mantém-se ao corrigir outra coisa. O que se desliga é o registo e a
  correção de novos resultados.

## [0.187.0] — 2026-11-01

> **Serviço letivo e importação detalhada do Intuitivo.** Duas frentes numa só
> publicação, porque `main` já as integrou (PRs #121–#139 e #143). **O serviço
> letivo chega com as duas chaves desligadas** — `LAPIS_LESSON_NOT_HELD_ENABLED`
> e `LAPIS_STRIKE_ADHESION_RECORDING` — à espera da validação jurídica e da
> atualização da Política de Privacidade e do Acordo: nada do que recolhe dados
> novos está ao alcance de um professor até lá. **Duas migrations aditivas.**

### Serviço letivo (atrás de `LAPIS_LESSON_NOT_HELD_ENABLED`, desligada)

- **«Aula não realizada».** Uma aula prevista que não se realizou fecha-se com
  uma **causa estruturada**: greve, escola sem condições de funcionamento,
  encerramento por mau tempo, problema nas instalações, razão organizacional ou
  «outra causa» (com uma descrição curta). Não leva número de lição, não conta
  como lecionada, não leva assiduidade nem sumário, e o planeamento desce para a
  aula seguinte, como numa ausência do professor.
- **Greve com especificação facultativa.** Registar só «Greve» é o normal e não
  implica nada; o professor **pode** acrescentar «Não aderi à greve» — e «Aderi à
  greve» só com a segunda chave (`LAPIS_STRIKE_ADHESION_RECORDING`, desligada).
  Nunca se infere (nem do sumário, nem das faltas, nem da própria não realização)
  nem se atribui a outro professor.
- **Registo retroativo.** Uma aula **vazia** anterior a aulas já fechadas pode
  registar-se como não realizada — na página da aula e na vista semanal, com o
  mesmo diálogo —, depois de o ecrã dizer, pela voz do servidor, o que o impede
  (sumário escrito, planeamento pendente, faltas em rascunho, número indicado
  pelo professor, lição partilhada com outro grupo) e de pedir confirmação.
  Nenhuma aula lecionada muda de número; a lacuna fica onde a aula estava.
- **Corrigir o resultado de uma aula**, na página da aula, com **histórico
  auditável** (tabela nova `lesson_outcome_rectifications`: autor, data, valores
  anteriores e novos e motivo, 3 a 200 carateres). Corrige-se a causa, a
  especificação da greve, a descrição e o motivo da ausência, e troca-se entre
  «Professor ausente» e «Aula não realizada» — as únicas passagens que não mexem
  em números, planeamento, sumário nem assiduidade. **De ou para «Lecionada» e
  «Turma noutra atividade letiva» não se corrige** (alteraria a numeração e o
  planeamento): o ecrã diz porquê e nada se renumera em silêncio. Só o titular
  do registo corrige.
- **Correção administrativa excecional**: se o titular deixou a turma, a direção
  da instituição (a competência que já tem para as retificações) pode corrigir
  **apenas a causa**, com motivo, sem ler a especificação, a descrição nem o
  histórico. O único professor que ficou **não** recebe esta competência por o
  ser. **Não tem ecrã nesta versão** (ver `docs/lesson-outcome-recovery.md`).
- **Relatório «Serviço letivo»** (menu de Aulas): por turma e intervalo, as aulas
  previstas partidas em lecionadas, turma noutra atividade letiva, professor
  ausente, não realizadas e ainda sem registo — a soma fecha sempre —, a
  percentagem de aulas dadas (dadas ÷ previstas, com as não realizadas no
  denominador e as sem registo à parte), as causas, a evolução mensal e um bloco
  pessoal com o que o próprio registou. A causa («Greve») é da turma; a
  especificação, a descrição de «outra causa» e o motivo de uma ausência só
  chegam a quem os registou.
- **Exportação pessoal.** O ficheiro que o professor descarrega é a exportação
  **pessoal** (`scope: personal`), não um backup integral — esse é a cópia diária
  da base, só da operação. O dado reservado de um colega viaja reduzido
  («Outro», sem especificação, «Reservado») e o manifesto diz quantas aulas
  foram reduzidas. **Esquema de backup v21**, aditivo: as colunas da causa e a
  coleção opcional `lesson_outcome_rectifications` (o histórico das correções
  **das aulas do próprio**, que se restaura sem duplicar). Um backup v21 é
  recusado por código anterior; um v≤20 restaura-se com os campos novos nulos.

### Alterado — visível mesmo com as chaves desligadas

- **Observadores** de uma turma deixam de poder registar o resultado de uma aula
  (só professores com acesso de escrita).
- **O motivo de uma ausência do professor** só o lê quem a registou; um colega,
  observador incluído, vê que a aula não se deu e que o motivo está reservado.
- **Numeração das aulas abertas.** As aulas abertas anteriores à primeira
  lecionada **conservam o número que já tinham** quando continua livre, ordenado
  e abaixo da seguinte; quando uma aula deixa de numerar, a lacuna fica **onde a
  aula estava** e não no início. Âncora manual continua a contar para trás.
- **Página «Serviço letivo»** e, no relatório da turma, a causa agregada.

### Importação do Intuitivo

- **O Intuitivo abre em «Detalhe por perguntas».** Abria em «Resultados por
  grupos» (cinco números por aluno e um domínio por grupo) e deixava de fora as
  classificações individuais do ficheiro. Agora cotações e classificações vêm do
  ficheiro e nada é pedido ao professor além do que o ficheiro não traz.
  Plickers e «Folha de cálculo» não mudam; os outros modos continuam a um clique.
- **A grelha de correção mostra os grupos do teste.** Com mais de um grupo, uma
  fila nomeia cada grupo com a sua cotação; no fim das perguntas de cada grupo há
  um **subtotal por aluno** (`obtido/máximo`) e o **total** vem com a cotação
  global (a declarada ou, na sua falta, a soma das cotações). Sem ruído de vírgula
  flutuante; célula vazia mostra «—», nunca 0; um teste simples fica como estava.
- Validado de ponta a ponta com a ficha de referência (21 alunos, 17 perguntas,
  5 grupos): 357 classificações persistidas e visíveis, 105 subtotais e 21 totais
  corretos. (Inclui o que a 0.186.2 já trouxe: uma recusa já não aparece como
  «0 alunos».)

### Migrations (aditivas) e recuperação

- `2026_11_26_000100_add_outcome_cause_to_lessons_table` — três colunas nulas em
  `lessons` (causa, especificação perante a greve, descrição).
- `2026_11_27_000100_create_lesson_outcome_rectifications_table` — tabela nova do
  histórico das correções. Sem backfill.
- **Rollback só de código, nunca `migrate:rollback`.** O código anterior ignora a
  coluna e a tabela. Antes de voltar o código atrás: `php artisan
  lapis:lesson-outcome-recovery-check` tem de sair com 0 (com as chaves
  desligadas não existe nenhuma aula não realizada). Com uma não realizada
  gravada, o código anterior não lê a turma.

## [0.186.2] — 2026-11-01

> **Importar do Intuitivo: uma recusa já não parece «0 alunos», e o cabeçalho de
> grupo com nome é lido.** Dois defeitos do mesmo ficheiro real: «GRUPO V (Máximo:
> 24.00)- Expressão escrita» deixava a coluna sem cotação e o ficheiro inteiro
> era recusado — e o assistente abria na mesma, a dizer «0 alunos no ficheiro»,
> o que se lia como um facto sobre a turma. **Sem migrations, sem seeder, sem
> alterações ao motor de cálculo, ao contrato de importação, ao Plickers nem à
> «Folha de cálculo».**

### Corrigido

- **Uma recusa do Intuitivo diz-se no formulário de upload.** Quando a origem
  descreve-se a si própria e o ficheiro volta recusado e sem nenhum aluno, o
  upload falha no próprio formulário, com a causa e a saída («Folha de cálculo»,
  que lê as notas por pergunta mas sem grupos nem cotações), e nada é guardado.
  Antes abria o assistente com «0 alunos no ficheiro» e escondia a frase que diz
  o que corrigir.
- **Cabeçalho de grupo com nome depois do máximo.** Aceita-se exatamente um
  «(Máximo: X)» em qualquer posição do cabeçalho — «GRUPO V (Máximo: 24.00)-
  Expressão escrita» lê-se como grupo «GRUPO V - Expressão escrita», com cotação
  24. O ficheiro de referência passa a ler 21 alunos, 17 perguntas, 5 grupos e
  357 resultados, pronto a confirmar.

### Compatibilidade

- Um cabeçalho com **dois** «(Máximo: …)» era aceite (valia o último, com um
  rótulo estranho) e passa a ser recusado como ambíguo, com a mensagem que já
  existia para uma cotação em falta. Espaços repetidos dentro do rótulo do grupo
  passam a um só.

## [0.186.1] — 2026-10-30

> **Importar um ficheiro que não traz a turma toda.** Quando o ficheiro do
> Intuitivo (ou de qualquer outra origem) tem menos alunos do que a turma — por
> exemplo, dois fizeram a prova em papel —, o passo «Rever e importar» diz agora
> quantos alunos têm resultados e quantos ficam por preencher na grelha. A grelha
> continua a ser da turma e do instrumento, não do ficheiro. **Sem migrations,
> sem seeder, sem alterações ao motor de cálculo nem ao contrato de importação.**

### Corrigido

- **O aviso «alunos da turma que não constam do ficheiro»** contava as
  matrículas todas da turma, incluindo quem já tinha saído ou só entrou depois
  da data de aplicação. Passa a contar só os alunos a quem o elemento de
  avaliação se aplica nessa data (a mesma coorte do emparelhamento e a mesma
  janela de entrada/saída da completude) e diz, por extenso, «N alunos com
  resultados para importar. M alunos da turma sem resultados neste ficheiro.
  Poderá preencher as respetivas classificações na grelha de correção.» Uma linha
  que o professor ignorou não conta como tendo resultados. Sem data de aplicação
  conhecida, vale a turma toda — o mesmo recurso do emparelhamento. Os alunos sem
  resultado continuam sem nenhuma nota registada: nem zero, nem falta.
- **O aviso passa a ver-se**: deixa de ser uma linha cinzenta e pequena e fica
  num bloco «Informação» no passo «Rever e importar».
- **Ordem estável da turma.** A grelha, as exportações e o emparelhamento
  ordenavam por número de turma sem desempate; dois alunos com o mesmo número, ou
  sem número, ficavam por ordem indefinida (e diferente em SQLite e em MySQL).
  Há agora um só critério (`Enrollment::scopeInClassOrder()`): número de turma,
  os sem número no fim, e o `id` a desempatar. Sem nulos nem empates a ordem é a
  que já era.
- **Intuitivo: grupos de uma só coluna.** Uma ficha com um grupo final de uma
  coluna (por exemplo «GRUPO V (Máximo: 24.00)», unido na vertical sobre as
  linhas 1–2) perdia essa coluna em silêncio: lia 4 grupos e 16 perguntas em vez
  de 5 e 17, e o total do aluno deixava de bater com as notas. O parser percorre
  agora as colunas da esquerda para a direita, de B até ao «Total»; cada coluna
  pertence a um grupo unido na horizontal ou é um grupo de uma só pergunta, cuja
  cotação vem do «(Máximo: …)» do cabeçalho. As identidades já existentes
  (`group:N`, `item:group:N:LETRA`) não mudam.
- **Nenhuma coluna é ignorada em silêncio.** Uma coluna com cabeçalho ou números
  que não se consiga atribuir a um grupo, grupos sobrepostos, conteúdo depois do
  «Total», uma cotação em falta ou texto onde devia estar uma nota recusam o
  ficheiro, com uma mensagem que nomeia a coluna ou a célula (nunca valores de
  alunos). Um grupo que declare o seu próprio máximo tem de bater com a soma das
  suas perguntas; se não bater, é um aviso visível.
- **As cotações do Intuitivo vêm do ficheiro e aparecem preenchidas.** Um campo
  de cotação vazio vindo do cliente passa a contar como «por decidir» e cai na
  cotação do ficheiro, na pré-visualização tal como na gravação (antes a
  pré-visualização mostrava «sem cotação» e a gravação usava a do ficheiro). No
  detalhe por perguntas, quando o ficheiro traz cotações, o assistente diz
  «As cotações vêm do ficheiro … Confirme-as ou altere-as se necessário» em vez de
  mandar definir uma cotação por omissão.

## [0.186.0] — 2026-10-30

> **Interrupções do calendário que chegam depois das aulas.** Acrescentar
> férias de Natal, um feriado ou um dia não letivo quando as aulas desses dias já
> existiam deixava essas aulas por corrigir. Agora o responsável vê o que
> acontece antes de gravar, os professores são avisados e corrigem as suas
> turmas, e nada do que está escrito se perde. **Sem migrations e sem alterações ao backup** (o formato do
> ficheiro de cópia de segurança não muda).

### Adicionado

- **Pré-visualização antes de gravar uma interrupção.** Ao criar, alterar ou
  eliminar um feriado ou interrupção em «Feriados e interrupções», o Lapispro
  mostra o que acontece às aulas já criadas nesses dias: o que vai ser corrigido
  (aulas vazias retiradas), o que vai ser preservado (planeamento e registos
  nunca se apagam), a numeração («Atenção à numeração»: por turma, quantas aulas
  por dar mudam de número e que lições ficam sem aula, porque as aulas por dar
  ocupam o lugar das retiradas e as lecionadas mantêm o número) e o que precisa
  de revisão — por turma e por razão, em palavras simples (por exemplo «7.º A:
  1 aula (faz parte de uma lição partilhada com o grupo T2, que continua a ter
  aula)»), sem mostrar aulas nem conteúdo. «Confirmar e aplicar às aulas» grava a interrupção e
  retira as aulas vazias na mesma operação; «Guardar sem alterar as aulas»
  grava como até aqui. Só contam os dias da interrupção que se está a gravar
  (nunca os de outra gravada antes «sem alterar as aulas»), e eliminar uma
  interrupção nunca retira aulas. Se o calendário ou as aulas mudarem entre a
  pré-visualização e a confirmação, nada é gravado e a pré-visualização pede-se
  de novo; se a pré-visualização falhar, o Lapispro avisa que, gravando assim,
  as aulas desses dias ficam por corrigir e os professores passam a ver um aviso
  em «Aulas e Sumários», e pergunta «Guardar sem alterar as aulas?» em vez de
  gravar em silêncio
  (`POST /academic-years/{ano}/exceptions/impact`, com limite de pedidos;
  `reconcile` e `plan_token` em `store`, `update` e `destroy` — recusados numa
  sessão de suporte e sem o módulo «Aulas e Sumários»; sem o módulo, a
  pré-visualização responde que não há aulas a corrigir).
- **Aviso ao professor em «Aulas e Sumários»**: «Há N aulas das tuas turmas em
  dias sem aulas (Interrupção de Natal)», com o nome das interrupções de todas
  as aulas contadas. «Ver e corrigir» mostra, turma a turma, o que vai ser
  corrigido, ONDE FICA cada planeamento — uma linha por aula retirada («O
  planeamento de segunda, 21/12 passa para segunda, 04/01.») e, à parte, o
  planeamento que já estava nas aulas seguintes e avança («O planeamento que já
  estava nas aulas de 04/01 e 05/01 avança para a aula seguinte: 11/01 e
  12/01.»), ou fica guardado como planeamento pendente se o horário acabar —,
  a numeração e as aulas a rever uma a uma, com a razão de cada uma. Só mostra
  datas, turmas e razões, nunca texto pedagógico. Se a pré-visualização falhar,
  «Tentar de novo» sem fechar o diálogo. Quando já só restam aulas para rever à
  mão, o aviso deixa de prometer correção: «Há N aulas … que precisam da tua
  revisão», «Já foi corrigido o que podia ser corrigido automaticamente.» e
  «Ver aulas para rever». Com o ano letivo fechado é só consulta
  (`GET /lessons/calendar-conflicts`, `POST …/preview` e `POST …/regularize`,
  ambos com limite de pedidos — o da confirmação mais estreito). No máximo 150
  aulas com planeamento por confirmação; as restantes ficam para a seguinte.
- A mensagem depois de corrigir diz que o planeamento passou para a aula
  seguinte, sem se perder nada, e que essas aulas foram retiradas.
- **Aviso na página da aula**: «Esta aula cai num dia sem aulas (…)», a dizer o
  que «Ver e corrigir» lhe faz — retirá-la (vazia), retirá-la e passar o
  planeamento para a aula seguinte, deixá-la para a correção seguinte — ou
  porque não é alterada automaticamente, com a razão. A classificação é a das
  turmas todas de quem vê, como em «Ver e corrigir».
- Secção «Esqueci-me das férias de Natal (ou de outra interrupção)» no artigo
  de ajuda «Escrever o sumário de uma aula».

### Alterado

- Uma interrupção criada, alargada, encurtada ou eliminada passa a tratar as
  aulas já criadas, e não só as que ainda vão ser criadas. Os dias libertados
  voltam a ser letivos e as aulas aparecem quando se abrem as semanas. Eliminar
  não apaga aula nenhuma; encurtar retira só as aulas vazias que ainda caiam nos
  dias que continuam na interrupção.
- O diálogo «Eliminar do calendário?» diz agora o que acontece às aulas.
- Cada professor só corrige as suas turmas; o responsável pelo ano retira as
  aulas vazias de toda a organização, mas nunca move o planeamento de turmas que
  não leciona.

### Corrigido

- Na correção, o planeamento de uma aula retirada não cai noutra aula do mesmo
  feriado: passa para a aula seguinte da mesma turma ou grupo. E nunca
  desce por cima de uma aula que já passou, que tem presenças (ou rascunho),
  um número indicado à mão, um sumário revisto ou um plano pendente: essa aula
  com planeamento fica para revisão. Os fluxos de sempre («Professor ausente»,
  «Registar e adiar a preparação») não mudam: a aula seguinte continua a ser a
  aula seguinte, mesmo num feriado ainda por regularizar.
- Aulas já criadas em dias de feriado ou interrupção deixam de ficar em silêncio:
  são retiradas se estiverem vazias, ou sinalizadas ao professor se não puderem
  ser corrigidas automaticamente.
- **Uma lição partilhada (T1/T2) nunca se desfaz.** Se o feriado só apanha um
  dos grupos — a T1 à segunda, com a T2 de terça a ter aula —, a T1 já não é
  retirada (nem vazia, nem com planeamento): fica para revisão («os grupos da
  turma dão esta lição em aulas separadas, e a do outro grupo continua a
  existir»). Retirá-la
  deixava os dois grupos desalinhados para sempre, sem aviso.
- O planeamento nunca salta uma aula num dia sem aulas que fica (por exemplo,
  com um número indicado à mão): essa aula com planeamento fica para revisão,
  em vez de o planeamento anterior ficar depois do dela.
- Com dois públicos na turma (turma inteira e um grupo), criar a próxima aula
  de um deles já não faz o outro saltar a sua próxima aula.
- Quando o horário acaba antes do planeamento, a pendência guarda os textos
  pela ordem das aulas.
- A pré-visualização e a confirmação deixam de poder recusar sempre: quando a
  correção não consegue cumprir o que a simulação previa (uma aula que não pode
  nascer por conflito de horário, uma aula de outro grupo no mesmo tempo), essa
  aula fica para revisão, e a lição partilhada com ela também.
- A confirmação do professor e do responsável já não é recusada só porque
  alguém gravou o primeiro sumário de uma aula fora do que se corrige, ou abriu
  uma semana noutra turma.
- A pré-visualização do professor toma os bloqueios pela mesma ordem de quem
  grava sumários e resultados — sem deadlocks com eles — e o responsável só
  bloqueia as aulas dos dias da exceção que grava (nenhuma, ao eliminar).
- Os textos dos diálogos deixam de chamar «aulas com registos» a todas as que
  ficam para revisão, e «Ver e corrigir» lista as aulas a rever da própria
  pré-visualização. Com o módulo «Aulas e Sumários» só para consulta, ou numa
  sessão de suporte, o aviso mostra «Ver aulas» e diz porquê.
- **Uma aula marcada como lecionada a meio da correção nunca muda de número.**
  A renumeração lia as aulas do retrato da transação; uma aula de hoje fechada
  noutra sessão depois desse retrato (marcar como lecionada só prende a aula)
  podia receber um número novo. Agora a renumeração prende e relê as aulas das
  turmas que renumera, e a guarda final do histórico lê o estado gravado: ou a
  correção recusa (o plano mudou), ou o número fica.
- **O aviso e a página da aula já não pedem para sempre uma correção que não
  acontece.** Quando a próxima aula de um grupo não pode nascer (outro tempo da
  turma, criado antes, ocupa a mesma hora), a classificação já o sabe: o aviso,
  a página da aula e «Ver e corrigir» dizem o mesmo — a aula fica para revisão.
- Um deadlock da base de dados a meio da correção deixa de aparecer como um erro
  sem sentido («SAVEPOINT … does not exist»): a confirmação repete-se até três
  vezes, recalculando tudo, e só então desiste com o erro verdadeiro, sem nada
  gravado.
- Um rascunho de faltas gravado a meio da correção numa aula vazia fora da
  vigência do seu tempo já não é apagado com ela: a aula fica.
- A pré-visualização do responsável prende a turma antes das aulas que retira,
  pela ordem de quem regista resultados.
- Menos trabalho por pedido: a correção materializa cada dia uma só vez (antes,
  cada ocorrência do horário que não podia nascer voltava a materializar o
  intervalo inteiro), a classificação só procura no horário as ocorrências de
  que precisa, e um `plan_token` malformado é recusado antes de qualquer
  bloqueio.
- «N aulas por dar mudam de número» conta-se contra os números de antes da
  correção, e o aviso técnico de aulas sem número só fica registado quando a
  materialização é gravada (as pré-visualizações já não o deixam).
- Concordância: «1 aula vazia é retirada: não tem nada escrito».
- Acessibilidade: os botões «Ver e corrigir» e do diálogo «Não foi possível
  verificar as aulas» têm alvo de 44 px em qualquer largura; os três diálogos
  novos têm um «Fechar» de 44 px e o rodapé com os botões fica sempre à vista;
  ao fechar o diálogo do impacto sem gravar, o foco volta ao «Guardar» (ou ao
  «Eliminar») de onde se partiu.

### Inalterado

- Sem migrations, sem seeder e sem alterações ao backup nem ao motor de
  numeração das aulas já lecionadas.

## [0.185.0] — 2026-10-28

> **Resultados de uma correção, em Excel, e faltas com número.** A grelha de
> correção mostra os pontos de cada domínio ao lado da percentagem; há uma
> exportação nova com o que cada aluno obteve; e «Aulas e Sumários» diz *quem*
> faltou, e não só quantos. **Sem migrations, sem seeder, sem alterações ao
> motor de cálculo, às ponderações, às classificações nem ao contrato de
> importação.**

### Adicionado

- **«Exportar resultados (Excel)»**, ao lado de «Descarregar grelha»
  (`GET /instruments/{instrumento}/grelha/resultados`): uma folha «Resultados»
  com o número e o nome de cada aluno, a pontuação máxima de cada questão, os
  pontos atribuídos por aluno e por questão, os pontos obtidos e possíveis e a
  percentagem de cada domínio, o resultado global e a classificação da escala
  aplicável. O cabeçalho da classificação diz «provisória» ou «oficial»
  consoante a correção esteja em curso ou concluída. Os valores vêm das mesmas
  células que a grelha mostra (`BuildResultsAnalysis::officialCells()`) e vão
  escritos como valores, nunca como fórmulas. Zero atribuído é `0`; questão por
  corrigir fica vazia; «Ausente», «Dispensado» e os restantes estados sem valor
  aparecem pelo seu nome. Rascunhos e instrumentos cancelados recusam (409).
  Autorização igual à da própria grelha (acesso à turma); sem restrição de plano.
- **Pontos por domínio na grelha**, antes da percentagem: `14/15 · 93,3 %`. O
  motor já os calculava; só não chegavam ao ecrã (`Observation` e
  `BuildResultsAnalysis` passam `points_earned` e `points_possible`).
- **Faltas com número em «Aulas e Sumários»**: `3 faltas — N.º 4, 12 e 19`, em
  ordem crescente, sem repetições e com o número real do aluno na turma. Só com
  a assiduidade consolidada, como a contagem. Um aluno sem número na turma
  conta-se à parte (`1 sem número`). Só leitura dos registos existentes
  (`Lesson::absentAttendances()`, carregada na mesma consulta da semana).

### Inalterado

- A grelha em branco («Descarregar grelha») continua a ser o modelo de
  preenchimento offline e o contrato da importação, com as células de resultado
  vazias de propósito.
- «Aulas e Sumários» continua a ser um módulo do plano Pro.

## [0.184.0] — 2026-10-27

> **Disposição do Painel do Professor.** Os blocos de baixo deixam de ser duas
> colunas independentes (a mais curta ficava a meio da página, com um vazio de
> centenas de píxeis ao lado da mais alta) e passam a uma grelha por linhas que
> preenche a largura; o professor pode escolher a ordem em «Organizar painel».
> **Só front-end: sem alterações ao servidor, às props nem migrações; sem seeder.**

### Adicionado

- **«Organizar painel»**, no rodapé de ligações do painel: abre um diálogo (o
  mesmo componente dos restantes) com a lista numerada dos quatro blocos (Esta
  semana, Arrumado hoje, Progresso do período, As minhas turmas), «Subir» e
  «Descer» por bloco, «Guardar», «Cancelar» (também Escape e «Fechar»: repõe o
  que estava guardado) e «Repor disposição original» (só altera a pré-visualização
  até se guardar). A pré-visualização é a própria página, por trás de um fundo
  leve. Foco contido e devolvido ao botão, região `aria-live` e alvos de 44 px em
  ecrãs pequenos; sem arrastar nem escolha de tamanhos.
- **A ordem guarda-se só no browser** (`localStorage`, chave
  `lapis.dashboard.layout.v1:{utilizador}:{organização}`), por pessoa e por
  organização; ids fora da lista dos quatro e duplicados são descartados, ids
  novos entram no fim, JSON inválido volta à ordem original e um bloco ausente
  (sem horário, sem turmas) mantém o lugar guardado para quando voltar. Sem
  storage a página funciona na mesma, só não se lembra.

### Alterado

- **Grelha por linhas** (container query a 56 rem; uma coluna abaixo): «Esta
  semana» e «As minhas turmas» ocupam a linha; «Arrumado hoje» e «Progresso do
  período» emparelham; um bloco sem par ocupa a linha toda, em qualquer ordem. A
  ordem do DOM é a ordem visual e a do teclado (sem `dense`).
- **Cabeçalho e régua «Hoje» não mudam nem se reordenam.**
- **«Esta semana»** com largura mostra os dias à esquerda e «a aproximar-se» à
  direita, e as células dos dias têm a mesma altura.
- **«Arrumado hoje»** sem atividades é só uma linha («0 atividades» · «Ainda nada
  registado hoje.»), sem cartão nem espaço reservado; com atividades diz quantas
  (e as três mais recentes). A turma só aparece à parte quando o título não a
  diz (as sessões das outras atividades): nas aulas, classificações, alertas e
  medidas o servidor já a escreve no título.
- **«Progresso do período»** a toda a largura divide-se em dois painéis (barra e
  datas · elementos por fechar), com metade da altura.

## [0.183.0] — 2026-10-26

> **Cabeçalho do Painel do Professor.** O cabeçalho passa a ter três cartões
> compactos (Hoje, Sumários, Pendentes) e as pendências deixam de ser uma fila
> «Agora / A seguir»: abrem-se, todas e sem prioridades, ao clicar em «Pendentes».
> **Só front-end: sem alterações ao servidor, às props nem migrações; sem seeder.**

### Adicionado

- **Três cartões** (`HeroStat`, sobre as superfícies tintadas): **Hoje** (aulas
  previstas; na Base sem horário, os acontecimentos de hoje), **Sumários**
  (`registados/previstos concluídos` de hoje; âmbar com «N de hoje em falta» só
  quando uma aula de hoje já passada ficou sem sumário; os atrasos anteriores a
  hoje têm um aviso âmbar próprio, «N sumários anteriores em falta», que nunca
  altera o estado de hoje; omitido sem o módulo das aulas) e **Pendentes** (o
  número é exatamente o das linhas da lista; zero ⇒ «Tudo em dia», sem interação).
- **Lista de pendências** (`PendingList`): plana, completa, com turma, atividade e
  ação em cada linha (a linha inteira é a ligação). O estado aberto persiste na
  sessão do browser (`sessionStorage`, opcional).
- **Painel sempre fresco** (`useFreshDashboard` + `lib/historyRestoration`): o
  botão «Atrás» do Inertia repõe as props guardadas sem perguntar ao servidor, por
  isso o critério é «a página foi reposta do histórico» (`popstate`, ou `pageshow`
  do bfcache, registados desde o arranque da aplicação), e não a idade das
  props: um painel → tarefa → «Atrás» de 1 s já não mostra o contador antigo.
  Ao regressar, ou se os dados têm mais de 5 s ao montar ou ao voltar a ficar
  visível o separador, revalida só `dashboard` com uma visita síncrona (nunca
  `router.reload()`, `replace` e sem novas entradas no histórico), no máximo uma
  por reposição. Uma primeira visita normal não faz pedidos extra. A lista aberta
  e o scroll mantêm-se. Um texto `aria-live` anuncia o novo número de pendências.
- **Acabamento do cabeçalho:** «Pendentes» passa a superfície neutra (`plain`) com
  um pequeno ponto âmbar junto ao título, só quando há pendências (o âmbar
  sinaliza o que pede atenção, não identifica um cartão); o aviso de sumários
  anteriores troca o ponto por um ícone de relógio; no telemóvel os cartões
  empilhados ficam compactos (altura do conteúdo, sem alturas iguais forçadas).

### Removido

- **«Agora / A seguir»** (`WorkQueue`) e o `tomorrowHint`.
- **O «próximo passo recomendado»**: o botão de ação primária («Registar o
  sumário…/Abrir a aula…») e a frase de estado por baixo da saudação
  (`statusPhrase`). Mantêm-se «Nova grelha» e «Novo registo», atalhos fixos.

## [0.182.0] — 2026-10-26

> **Retificar uma classificação publicada.** Uma classificação publicada deixa de
> ficar fechada para sempre: o professor pode corrigi-la com «Retificar», com
> motivo obrigatório. Não se edita a linha publicada: cria-se uma nova, já
> publicada, e a anterior passa a «Substituída», ficando no histórico com valor,
> autor, data, motivo e nota. **Há migração (uma coluna de retificação e duas
> CHECKs em `classifications`) e o backup sobe para a versão 20; sem seeder.**

### Adicionado

- **«Retificar» em Classificações e em Resultados.** Diálogo com o novo valor
  (mesmo controlo de «Alterar»), motivo (erro de lançamento, erro de cálculo ou de
  dados, revisão ou reclamação, decisão do conselho, outro com nota obrigatória) e
  avisos: o genérico de que registos fora do Lapispro têm de ser atualizados e, se
  houver uma exportação posterior à publicação, a data e o adaptador (Inovar).
  Retificações sucessivas são permitidas; um marcador na célula abre o histórico.
- **Autorização pela organização da classificação.** Período aberto: quem leciona
  a turma. Ano ou período encerrado ou arquivado: numa conta pessoal, quem leciona,
  com confirmação adicional; numa instituição, só o responsável (mesmo que não
  lecione a turma), com confirmação adicional. Lê sempre o tipo da organização a
  que a classificação pertence, nunca a organização selecionada. A interface só
  mostra o que o servidor permite.
- **Auditoria** `classification.rectified` (valor anterior, novo, motivo, nota e
  se o período estava encerrado). A retificação não toca em instrumentos,
  pontuações, escala, critérios nem perfil, e um elemento em revisão não a bloqueia.
- **Pauta de avaliação.** A linha «Última exportação Inovar» assinala quando há
  classificações retificadas depois dessa exportação.
- **Ajuda** «Retificar uma classificação publicada» e ADR 0018.
- **Página «Retificações» do responsável da instituição.** Entrada de menu
  «Retificações» (grupo «Instituição», só para o responsável de uma organização
  institucional) e duas páginas próprias e mínimas: a lista das turmas com
  classificações publicadas em períodos **encerrados** (com os professores e
  «N publicadas · M retificadas» por período) e a tabela de cada período, com
  número, nome, classificação publicada, data de publicação, o histórico e
  «Retificar». O responsável retifica assim turmas que não leciona **sem que se
  alargue o acesso às turmas** (`SchoolClassPolicy::view` não muda): a página só
  mostra o que está publicado, nunca médias, propostas, autoavaliação, elementos,
  pontuações, observações, assiduidade ou fotografias. Períodos abertos não
  aparecem (404 se forem pedidos). Cada abertura da tabela de uma turma que não
  leciona fica registada na auditoria (`classification.rectifications_viewed`).
  Ajuda «Retificações: a página do responsável da instituição».

### Alterado

- **Backup v20.** A cadeia de retificações viaja inteira (`rectifies_ulid`,
  motivo, nota, data e autor) e restaura-se por ordem, da mais antiga para a mais
  recente. A autoria original só é associada pelas regras existentes; se não puder
  ser identificada fica vazia e o histórico mostra «Autor original não
  identificado» — nunca é atribuída a quem restaura. A auditoria do restauro regista
  o importador e conta as retificações sem autor original. Backups v19 e anteriores
  continuam a importar-se. O Excel legível exporta só as classificações vigentes.
- **Textos** que diziam que a classificação publicada fica fechada ou que a
  substituição ainda não existia.
- **Alvo táctil do marcador de histórico** (o lápis ao lado da classificação
  retificada): passa de 16 a 44 px abaixo de `md` e 36 px a partir de `md`, sem
  mudar o ícone nem a altura da linha. Aplica-se a Classificações, Resultados e à
  página nova.
- `tests/Feature/Dashboard/PendingWorkTest.php` (do painel, 0.179.0): a fixture da classificação «Substituída»
  passa a ter sucessora, porque a base de dados agora recusa uma «Substituída» sem ela.
- `tests/Fixtures/AdvancedAnalysis/base-surfaces.json`: três superfícies de
  «resultados» mudam de hash porque a página passa a levar a prop `rectification`.

### Notas de instalação

- A migração `2026_11_25_000100` acrescenta cinco colunas e duas CHECKs; antes de
  as criar verifica que nenhuma classificação está «Substituída» sem sucessora
  (esperado: 0). Provada em MySQL 8.0.43 e 9.7.1. O rollback só de código é
  seguro: o código anterior ignora as colunas novas e lê só as linhas vivas.
  Reverter a migração depois de existirem retificações apaga o motivo, o autor e a
  data dessas retificações; não o faça sem o decidir.

## [0.181.0] — 2026-10-26

> **Barra superior contextual e navegação inferior (PR C).** A terceira e
> última PR do redesenho do Painel do Professor, e a única que toca na
> estrutura raiz da interface: o cabeçalho de todas as páginas autenticadas e
> o telemóvel. A barra deixa de prometer e passa a dizer: o ano letivo em
> vigor e, nas páginas de uma turma, a turma em vista — com a troca para as
> outras turmas do professor a manter a página. **Sem migrations; sem rotas
> novas; sem políticas novas.** Nenhuma página perde nada: a disciplina
> continua a gerir-se em «Estrutura do Ano Letivo», «Gerir anos letivos» fica
> no menu do ano, e o menu lateral é o mesmo.

### Adicionado

- **Chip da turma** (`ContextBar`): nas rotas com `{class}` ligado, a turma
  em vista («7.º A · Português») abre a lista das turmas do professor no
  mesmo ano letivo — sem arquivadas (a atual entra sempre), sem turmas de
  outro professor, pela mesma regra de `SchoolClassPolicy::view` — e «Todas as
  turmas». **A troca mantém a rota** (`App\Support\Navigation\ClassSwitcher`):
  das classificações do 7.º A vai-se às classificações do 7.º B, com o
  período (que é do ano letivo) a viajar; quando a rota atual leva um aluno,
  uma pauta guardada, uma avaliação intercalar ou outro parâmetro só desta
  turma, o destino é a página da turma, nunca um 404.
- **Atalhos à direita** (`HeaderActions`): pesquisar nos sumários (só com
  `lessons` legível; abre `/lessons?view=semana&foco=pesquisa`, e a página
  põe o cursor no campo), o sino do suporte com a contagem de
  `supportAwaitingReply` no nome acessível e um ponto quando há resposta por
  ler, e o menu da conta (`UserMenuContent`, o mesmo do fundo da sidebar).
- **Navegação inferior no telemóvel** (`MobileNav`, abaixo de `md`): Painel ·
  Aulas (ou Calendário, quando não há `lessons`) · Turmas · Grelhas · Menu,
  construída a partir das mesmas secções que `NavigationBuilder` já filtrou —
  uma posição sem entrada desaparece em vez de inventar um destino — e «Menu»
  abre a sidebar. Alvos de 56px; área segura respeitada; `print:hidden`.

### Alterado

- **A barra superior** fica em 56px (`h-14`) e perde os chips desligados
  «Ano», «Turma —» e «Período» e o atalho «Disciplina». O prop partilhado
  `scope` passa a chamar-se **`workContext`** e a valer
  `{ academicYear, class, classes }`: `class` é `null` numa página sem turma
  em vista e `classes` é vazio sempre que `class` o é. As chaves `subject`,
  `hasSubjects`, `gradeLevel` e `period` saíram — só a barra as lia
  (confirmado por pesquisa no código e por teste).
- **Defeito encontrado pelo caminho:** um prop de página com a mesma chave
  substitui o partilhado, e a página das Classificações já enviava o seu
  próprio `scope` (período/acumulado) — a barra antiga perdia o ano letivo e
  a turma precisamente aí, sem erro nenhum. O nome novo resolve-o e o teste
  da troca a partir das Classificações passa a prová-lo.
- No telemóvel o gatilho da sidebar e os atalhos da barra têm 44px; de `md`
  para cima encolhem para a medida anterior.
- O botão flutuante «Reportar problema» sobe para cima da navegação inferior
  abaixo de `md` (`4.5rem` + área segura) e a reserva no fim da página cresce
  na mesma medida; de `md` para cima nada muda.
- `docs/academic-structure.md`: a regra «Topo = onde se escolhe o contexto»
  continua, mas a disciplina já não se escolhe no topo — lê-se na turma.

### Verificado

- `HandleInertiaRequestsScopeTest` reescrito para o `scope` novo: turma em
  vista em duas rotas de módulos diferentes; `null` sem turma; sem as chaves
  antigas; a lista do chip (mesmo ano, sem arquivadas, sem outro professor,
  sem outro ano; a atual arquivada entra); a troca mantém Registos,
  Classificações com período e Resultados, e cai para a página da turma a
  partir do percurso de um aluno. `ShellNavigationTest`,
  `ReadOnlyNavigationTest` e `AuthenticatedShellSharedPropsTest` inalterados.
- Vitest: `ContextBar.test.ts` (três tipos de página, nenhum botão
  `disabled`, troca de ano), `HeaderActions.test.ts`, `MobileNav.test.ts`,
  e `AppLayout.ssr.test.ts` com o contrato novo do shell em Node.
- QA no browser (Playwright, SQLite isolado): painel, turma, grelhas,
  registos e aulas em 1280 e 390 px, claro e escuro.
- `tests/Fixtures/AdvancedAnalysis/base-surfaces.json` regenerada de
  propósito: a superfície «dashboard (props, com as partilhadas)» mudou porque
  o prop partilhado `scope` passou a `workContext`; as outras superfícies
  Base continuam com o mesmo hash. `AcademicYearContextTest` lê o nome novo.
- O chip da turma custa UMA consulta por página de turma (`ClassSwitcher`,
  disciplina por subconsulta), dentro dos tetos de consultas existentes
  (`StudentProgressTest` §79).

## [0.180.0] — 2026-10-26

> **O novo Painel do Professor (PR B).** A página de entrada passa a ser a
> Proposta C refinada, aprovada a 2026-10-25: o dia à frente, a fila ao lado,
> as turmas à vista. Lê só o que o `DashboardComposer` da 0.179.0 prova — nada
> inventado, nada calculado no ecrã além de ordenar e escrever em prosa. **Sem
> migrations; sem rotas novas; sem alterações ao layout, à sidebar ou à barra
> superior** (a barra contextual é a PR C). Base e Pro decidem-se pelos módulos
> legíveis, nunca pelo nome do plano.

### Adicionado

- **Saudação e frase do dia** (`DashboardHero`): linha do dia (dia da semana,
  período, semana n.ª do ano letivo), saudação em serifa pela hora de Lisboa,
  o estado do dia em prosa só com factos, e uma ação primária — a aula a
  decorrer ou a seguir (Pro) ou o primeiro item da fila — mais «Nova grelha» e
  «Novo registo» pelos módulos.
- **Régua do dia** (`DayRuler`, Pro): as ocorrências de hoje proporcionais ao
  tempo, entre os limites reais do horário desta semana, na cor de identidade
  de cada turma (`ClassIdentityTone`), com a hora atual, o feito em lavagem
  âmbar com visto, e os estados por abrir / a decorrer / por registar. Abaixo
  de 768 px é uma lista vertical com a cor na margem.
- **A fila** (`WorkQueue`): «Agora» é um cartão com a única coisa que não deve
  esperar e a ação à vista; «A seguir» é a lista pautada do resto, por peso
  (sumários por registar, propostas por confirmar, alertas de acumulação,
  medidas em atraso, elementos em correção, confirmadas por publicar, sumários
  anteriores por registar com ligação para consulta). Vazio diz o próximo passo
  (as aulas de amanhã) e nunca inventa.
- **Arrumado hoje** (`DoneToday`): os factos de hoje com a hora em serifa
  itálica, três à vista e «Mostrar o resto do dia».
- **Esta semana** (`WeekAgenda`): segunda a sexta, aulas por dia na cor da
  turma, testes e reuniões, dias não letivos, e os próximos acontecimentos por
  baixo; cada dia é uma ligação (à semana das aulas, ou ao mês do calendário
  na Base). Na Base a semana mantém acontecimentos e datas de avaliação.
- **Régua do período** (`PeriodRuler`): dia n de m, dias que faltam e as marcas
  dos elementos com data no seu estado real; por baixo, só os três elementos
  por fechar mais próximos e «Ver todos» para o resto (nas grelhas). **Na Base
  ocupa o lugar do horário**, com os acontecimentos de hoje e o que se
  aproxima: nada fica vazio.
- **As minhas turmas** (`ClassCards`): faixa na cor da turma, próxima aula
  (Pro) ou último registo (Base), três factos (faltas da semana · medidas em
  curso · a corrigir; na Base registos · medidas · autoavaliações), os elementos
  do período em barras (corrigidos na cor da turma, em correção a âmbar,
  aplicados a lápis, por aplicar a cinza) e as pendências em pílulas — «em
  dia» a esmeralda, «sem perfil de avaliação» quando falta. Sem médias.
- **O fecho** «Tudo guardado — podes fechar.» só quando há turmas, a fila está
  vazia e nenhuma aula de hoje ficou por registar.
- `resources/js/lib/dashboard.ts`: as regras de apresentação (saudação,
  linha do dia, fila, frase, fecho, rótulos de data) em funções puras, com
  testes.

### Alterado

- `DashboardController` entrega `dashboard` (o compositor) e deixa de calcular
  contagens: saem as props `classes`, `totals` e `recordAlerts`. A prontidão do
  ano e os «Primeiros passos» continuam iguais.
- `ClassOverview` expõe `has_profile`, que o cartão mostra como «sem perfil de
  avaliação».
- «Minha atividade» e «Auditoria da organização» passam para o fim da página.
- No telemóvel, «A seguir» mostra quatro ações e abre o resto a pedido
  («Mostrar mais n»); de `md` para cima a lista é inteira. A nota do «Agora»
  diz «por onde começar», sem urgência artificial.
- O botão flutuante «Reportar problema» (`IssueReporter`) passa a ser um disco
  em todos os tamanhos — 44 px no telemóvel, 36 px a partir de `sm` — para não
  cobrir ações nem texto; o rótulo abre-se ao passar ou ao focar e continua
  sempre presente para o leitor de ecrã. A barra superior não muda (PR C).
- `tests/Fixtures/AdvancedAnalysis/base-surfaces.json` regenerada de propósito: a
  superfície «dashboard (props)» mudou porque as props mudaram; as outras
  superfícies Base continuam com o mesmo hash.

### Verificado

- Capturas reais em 1280, 1024, 768 e 390 px, tema claro e escuro, nas contas
  Pro (com e sem pendências) e Base, sem deslocamento horizontal; axe (WCAG
  2.0 A/AA) sem violações nos blocos novos — as duas restantes são do slogan
  da sidebar, pré-existentes; alvos tácteis de 44 px nas ligações dos blocos.

## [0.179.0] — 2026-10-25

> **Fundação de dados do novo Painel do Professor (PR A).** Serviços só de
> leitura em `app/Services/Dashboard/`, um por pergunta do painel — o dia, a
> semana, o que se aproxima, o que falta fazer, o que ficou arrumado hoje, como
> estão as turmas e onde estamos no período —, mais o compositor que decide,
> pelos módulos que a organização pode consultar, que blocos existem. **Nenhum
> ecrã novo ainda**: o painel atual continua igual; estes serviços alimentam a
> PR seguinte. **Sem migrations.** Nada aqui materializa aulas: o dia e a semana
> são uma projeção de leitura das ocorrências do horário (`ScheduleOccurrences`)
> junta às aulas que já existem.

### Adicionado

- **`DashboardContext` / `DashboardContextFactory`.** O que todas as leituras
  partilham, resolvido uma vez por pedido: ano letivo em curso (a heurística de
  `AcademicYearRetentionClassifier`), turmas do professor neste ano e não
  arquivadas, tons de identidade, período em curso, módulos legíveis, e a
  projeção da semana de hoje só com o módulo `lessons`.
- **`TeacherDayAgenda`.** As ocorrências de hoje, as aulas materializadas que lhes
  correspondem (ou inseridas à mão) e as sessões das outras atividades, numa
  lista cronológica com estado (`done`, `pending`, `current`, `upcoming`) e os
  limites reais do horário desta semana, arredondados à hora.
- **`TeacherWeekAgenda`.** Segunda a sexta (fim de semana só quando há algo): aulas
  na cor da turma e com estado, acontecimentos do calendário do professor,
  elementos de avaliação com data, sessões, dias não letivos. Sem `lessons`
  mantém acontecimentos e datas de avaliação.
- **`UpcomingEvents`.** Catorze dias a partir de amanhã, e o fim do período em curso
  sempre, com os dias que faltam.
- **`PendingWork`.** Só trabalho que a base prova que falta: sumários por registar
  (aula terminada, sem sumário, desfecho nulo ou «lecionada», turma não
  arquivada; os últimos 14 dias em lista, os anteriores numa contagem com
  ligação, nunca escondidos), classificações propostas e confirmadas por turma,
  elementos **em correção** com alunos por corrigir (um elemento apenas
  preparado ou aplicado sem correção iniciada é contado à parte, como
  informação, nunca como alerta), alertas de acumulação por tratar e medidas com
  revisão em atraso. Devolve também as pendências por turma, para os cartões.
- **`DoneToday`.** Os factos de hoje com hora, do mais recente para o mais antigo,
  só do próprio professor onde a base diz quem foi; sumário e assiduidade da
  mesma aula numa linha, classificações confirmadas ou publicadas por turma com
  o número. Sem carimbo, não há linha.
- **`ClassOverview`.** Por turma, uma consulta agrupada por facto: alunos ativos,
  próxima aula desta semana e faltas da semana (Pro), medidas em curso,
  elementos do período corrigidos / em correção / aplicados / por aplicar,
  registos no período e último registo, autoavaliações respondidas. Sem médias.
- **`PeriodRuler`.** Dia n de m do período em curso, dias que faltam, e as marcas
  dos elementos com data com o seu estado real.
- **`DashboardComposer`.** O ponto de entrada: descreve o contexto (data, dia da
  semana, período, semana n do ano letivo, módulos) e entrega todos os blocos.
- **Testes** em `tests/Feature/Dashboard/`, com o relógio parado numa segunda-feira
  de outubro de 2026 (já em hora de inverno): um ficheiro por serviço, conta Pro e
  Base, fronteiras do dia à meia-noite de Lisboa, isolamento entre organizações,
  turma arquivada excluída, nenhuma aula materializada, e o orçamento de
  consultas do compositor (48 fixas + 4 por turma; medido com a fixture do
  teste: 57 consultas para três turmas e 76 para oito — a referência para
  futuras otimizações, três das quais por turma vivem em `ScheduleOccurrences`).

### Corrigido

- **O painel atual deixa de contar turmas arquivadas.** Os cartões e os totais do
  `DashboardController` filtram as turmas arquivadas: uma turma arquivada com
  propostas antigas por confirmar já não aparece como «Agora». A prontidão do
  ano, os primeiros passos e os alertas de registos continuam a ler todas as
  turmas, como antes.

## [0.177.2] — 2026-10-23

> **Acompanhamento da Turma (Estatística): Imprimir / PDF.** A página ganha o
> botão «Imprimir / PDF», nos planos Base e Pro. Imprime-se a própria página — os
> indicadores, os gráficos e o mapa da turma que o professor tem no ecrã, no
> período, na data de corte, no universo e na leitura que escolheu —, sem segunda
> composição e sem tocar em cálculos. **Sem migrations; sem alterações às regras de
> acesso; o backup não muda.** (A 0.177.1 é a do Quadro Síntese, noutra frente.)

### Adicionado

- **Imprimir / PDF na Estatística da Turma.** A4 vertical, com cabeçalho (timbre da
  escola, turma, disciplina, ano letivo, período, «Dados até», universo e leitura),
  rodapé com a nota da escola e a data de emissão, e «Página N / T». O PDF é o
  «Guardar como PDF» do diálogo de impressão. Prop nova e aditiva `printDocument`.
- **Gráficos legíveis no papel.** Cada cartão e cada gráfico fica inteiro numa
  página (nunca partido entre duas); as cores de fundo e de série imprimem-se; a
  menção de cada célula do mapa sai escrita (o tom sozinho perde-se a preto e
  branco); com três ou mais períodos, as linhas do gráfico ganham, no papel, a
  tabela dos mesmos valores.
- **O mapa da turma cabe na folha.** Mede-se a tabela ao imprimir e aplica-se um
  `zoom` só ao papel; abaixo de 60 % o ecrã avisa que a letra vai pequena. As linhas
  não se partem e o cabeçalho repete-se.

### Fica fora do papel

- Ligações, seletores (período, «Dados até», universo, leitura), o formulário de
  guardar um momento, a lista de momentos guardados, a leitura individual de um
  aluno e a «Análise com IA» — que nunca se imprime. A leitura secundária das médias
  calculadas sai como o professor a deixou (aberta ou fechada).
- O plano Base continua a não receber, nem a imprimir, a leitura automática de
  movimento (Tendências automáticas): o papel é feito só do que a página recebe.

## [0.177.1] — 2026-10-23

> **Quadro Síntese: Imprimir / PDF.** O Quadro Síntese ganha o botão «Imprimir /
> PDF» ao lado de «Exportar Excel», nos planos Base e Pro. Imprime-se a própria
> página — a vista («Ao longo do ano» ou «Por domínio»), os quantitativos e o
> desempenho acumulado são exatamente os que o professor tem no ecrã, sem segunda
> composição e sem tocar em cálculos. **Sem migrations; sem alterações às regras de
> acesso; o backup não muda.**

### Adicionado

- **Imprimir / PDF no Quadro Síntese.** Papel A4 ou A3 sempre na horizontal, com
  seletor «Papel»: «Automático» propõe o A3 para a vista «Por domínio» e para a vista
  «Ao longo do ano» quando tem mais de 14 colunas, e o A4 caso contrário. O PDF é o
  «Guardar como PDF» do diálogo de impressão. Cabeçalho com timbre da escola, turma,
  disciplina, ano letivo, vista, opções ativas e data de emissão (prop nova e aditiva
  `printDocument`); rodapé «Emitido a …» e «Página N / T».
- **Colunas nunca cortadas.** Ao imprimir mede-se a tabela e aplica-se um `zoom`
  só ao papel para caber na largura útil da folha; abaixo de 50 % o ecrã avisa que a
  letra vai pequena e sugere desligar o acumulado ou os quantitativos. O nome do
  aluno é a primeira coluna de cada linha, as linhas não se partem entre páginas e
  os cabeçalhos repetem-se em todas.
- `PrintableDocument` aceita a prop opcional `paper` (`'A4'` por omissão, `'A3'`):
  os restantes documentos imprimem exatamente como antes.

## [0.177.0] — 2026-10-23

> **Fatia D — Análise Avançada da Avaliação (Pro).** Uma página nova, «Análise da
> Avaliação», e uma secção nova na «Evolução do Aluno» («Ao longo do ano») leem a
> avaliação ao longo do tempo: comparar dois períodos ou momentos guardados, ver os
> pontos fortes e as dificuldades de um momento, e acompanhar tendências e
> resultados abaixo do nível positivo persistentes — sempre com os valores, as
> contagens («8 de 27 alunos») e os critérios que sustentam cada leitura, e com
> avisos de cobertura e de comparabilidade. Tudo se pode levar para o papel: um
> documento gerado na hora, com pré-visualização, impressão e PDF, que diz
> exatamente o que o ecrã diz. Pro (`advanced_analytics`). **Sem migrations; o
> backup não muda; o plano Base e o motor de cálculo não se alteram.** Descreve notas
> e momentos: não é um diagnóstico, não indica causas, não faz previsões nem propõe
> medidas.

### Adicionado

- **Comparação entre dois momentos** (D1). `classes/{turma}/analise-avaliacao`
  (`assessment-analysis.show`), dentro de Resultados, com a entrada «Comparar
  momentos →» na Estatística. Dois períodos (calculados com os dados de hoje) ou
  momentos guardados na Pauta (lidos só do payload congelado). A evolução da turma é
  a dos **mesmos alunos** nos dois momentos, em pontos percentuais, com a regra de
  movimento que Resultados e a Estatística já têm; quantos progrediram,
  mantiveram-se ou regrediram; o mesmo por domínio; mudanças de nível do resultado e
  do nível atribuído, na ordem e na linha da própria escala; lista nominal para os
  professores da turma. **Sem comparação artificial:** se os domínios, os pesos ou a
  escala mudaram — ou não se demonstra que são os mesmos —, os números aparecem lado
  a lado, sem variação, com o motivo; um resultado em falta é «sem comparação», nunca
  zero.
- **Evolução individual do aluno** (D2). Secção «Ao longo do ano» na página do
  aluno (prop `yearReading`, só Pro): dois momentos à escolha, o resultado global, o
  nível e o nível atribuído, cada domínio ao longo do ano e um gráfico factual
  (lacuna, nunca zero). Usa o resultado de cada período, e não a leitura contínua da
  página, e diz-o. Só as células deste aluno saem da turma.
- **Pontos fortes e dificuldades de um momento** (D3). Segunda secção da página da
  análise; um momento (período ou guardado), sem depender da comparação. Média por
  domínio, alunos com valor e abaixo do nível positivo (n, total e proporção) e
  cobertura; domínios de média mais alta e mais baixa (num empate ninguém é
  destacado); alunos abaixo do nível positivo em dois ou mais domínios; destaques
  «pontos fortes» e «a observar» com a sua evidência. A linha positivo/negativo é a
  da escala **desse momento**: uma fotografia anterior à escala viajar não conta
  alunos abaixo dela e diz porquê.
- **Tendências e resultados abaixo do nível positivo persistentes** (D4). Terceira
  secção da página e bloco do aluno. Duas perguntas, nunca misturadas: uma
  **tendência** precisa de pelo menos três momentos comparáveis com valor
  (progressão consistente, regressão consistente, estável ou evolução variável, a
  partir dos passos entre momentos seguidos); um resultado **abaixo do nível
  positivo persistente** precisa de dois, incluindo o mais recente. Só entram na
  linha os momentos demonstravelmente com os mesmos critérios e a mesma escala; um
  momento sem valor ou fora da linha interrompe a sequência; um valor em falta é uma
  lacuna, nunca zero.
- **Documento Pro da análise** (D5). `classes/{turma}/analise-avaliacao/documento`
  (+ `/pdf`), na infraestrutura documental das Fatias B e C. Identificação, avisos
  juntos no topo (cobertura, comparação impossível e porquê, momentos fora da linha,
  poucos alunos), as secções à escolha e a nota de que não é um diagnóstico. Gerado
  na hora e nunca guardado. A estrutura leva o texto já escrito: o Vue da
  pré-visualização e o Blade do PDF não formatam nada, e o texto extraído do PDF é o
  da pré-visualização. **Os nomes são opt-in:** por omissão só contagens, domínios e
  tendências. Auditoria (`assessment_analysis.document.exported`, só no PDF) com
  contagens e opções, nunca um nome ou um valor.
- **Ajuda contextual.** Três artigos: «Comparar momentos, tendências e pontos fortes
  da turma (Pro)», «Imprimir ou guardar em PDF a Análise da Avaliação (Pro)» e «Ver um
  aluno «Ao longo do ano» (Pro)», cada um a ajuda da página que descreve.
- **Validação final** (`FatiaDValidationTest`): paridade do mesmo número entre o
  ecrã, o documento, a Estatística e as exportações da Pauta (CSV de hoje e de um
  momento guardado); **o Base responde o que respondia antes da Fatia D** (`BaseSurfacesUnchangedTest`: 22 superfícies — Resultados, Estatística, Quadro Síntese, Pauta, Histórico, pauta guardada, grelha documental e o texto do seu PDF, CSV de hoje e de um momento guardado, Evolução do Aluno, painel — comparadas com as respostas que o código da 0.175.0 deu sobre os mesmos dados); matriz de acesso (todas as superfícies Pro × Base, suspensa,
  módulo desligado, outra organização, colega, convidado); abrir tudo o que é Pro
  não escreve um byte nos dados; o Base continua a abrir, imprimir e exportar o que
  sempre abriu, sem rasto da camada Pro; dados históricos (fotografias sem escala e
  sem pesos, de âmbito acumulado ou com selo partido, turmas sem perfil ou sem
  períodos, alunos que saíram); o custo de cada superfície não cresce com a turma
  (6, 30 e 60 alunos).
- **Regressão das medidas em lote** (`BulkStatusModuleGateTest`): com o módulo
  `interventions` desligado — por override ou por assinatura suspensa — o lote
  (`interventions.bulk-status`) é recusado e nenhum estado ou evento de auditoria
  muda; a leitura continua; reativar devolve o lote.

### Alterado

- Sem alteração de comportamento: `BuildResultsProgression::movement()` (a regra de
  evolução, pública e estática), `ScaleSummary` (a escala que viaja, num só escritor),
  `BuildAssessmentComparison::studentRow()` e `select()` (partilhados pela turma e pelo
  aluno) e `TimelineStatistics::mean()` (a média da Estatística, numa só cópia). Os
  números da Estatística, de Resultados, da Pauta e das exportações não mudam.
- A fixture de caracterização do Pro da página do aluno acrescenta `yearReading.*`
  (sem essa chave a página é igual à anterior); as do Base não mudam.

### Limites conhecidos

- Em produção só o 1.º período tem resultados hoje: a comparação aparece com dois
  momentos com resultados e as tendências com três momentos comparáveis (por exemplo,
  momentos guardados mais períodos).
- «Calculado com os dados de hoje»: um período é recalculado cada vez que se abre e
  reflete correções entretanto feitas; só um momento guardado é imutável.
- Fotografias guardadas antes de a escala viajar com elas (anteriores à 0.174/0.175)
  só permitem comparar percentagens, não níveis, e não têm linha positivo/negativo.
- A impressão do browser com selo e numeração em todas as folhas é só Chromium
  recente; o PDF do servidor é o caminho fiável.

## [0.176.1] — 2026-10-23

> **O administrador consegue terminar o acesso técnico a uma conta em
> encerramento.** Ao impersonar uma conta que pediu o encerramento, «Terminar
> acesso» devolvia 403 («A sua conta está em processo de encerramento…») e o
> administrador ficava preso na conta impersonada. Só código; sem migrations,
> sem alterações a dados nem ao backup.

### Corrigido

- **«Terminar acesso» bloqueado pelo encerramento.** `EnsureAccountIsOperational`
  recusa toda a escrita de uma conta em encerramento fora de uma lista explícita
  de rotas, e `impersonate.stop` (POST) não constava dela. Passa a constar: a
  rota só repõe a sessão do administrador e regista `admin.impersonation_stopped`,
  sem permitir qualquer alteração à conta em encerramento. Teste de regressão em
  `PersonalAccountClosureTest` (PR #104).

## [0.176.0] — 2026-10-22

> **Estado das medidas em lote.** Em Acompanhamento → Estratégias e Medidas da
> turma, duas ações novas: «Marcar todas como Em curso» (Planeada → Em curso) e
> «Concluir todas as medidas» (Em curso → Concluída). Antes de agir, o diálogo
> diz quantas medidas e quantos alunos abrange, e que se aplica à turma e ao ano
> letivo inteiros e não ao que os filtros mostram. Base. Sem migrations; o backup
> não muda.

### Adicionado

- `POST classes/{turma}/interventions/bulk-status` (`interventions.bulk-status`),
  no módulo `interventions`, com a autorização do botão individual (`update` sobre
  a turma) e o mesmo modo só de leitura. O pedido leva apenas qual das duas
  operações; o servidor recalcula as medidas elegíveis dentro de uma transação, com
  `lockForUpdate`, pelo que repetir o pedido (duplo clique) não repete eventos e uma
  medida que entretanto mudou de estado fica de fora.
- Cada medida alterada escreve o mesmo evento de auditoria do botão individual
  (`intervention.status_changed`, com o utilizador, a data e `bulk: true`); a data de
  conclusão é gravada ao concluir. As medidas noutros estados e os registos de
  acompanhamento não são tocados.
- A página recebe `bulkStatus`: por operação, o nº de medidas e as matrículas
  abrangidas (uma medida da turma inteira abrange os alunos ativos).

### Alterado

- A mudança de estado de uma medida passou para `ChangeInterventionStatus`, que o
  botão individual e o lote partilham. Comportamento do botão individual inalterado.

## [0.175.1] — 2026-10-22

> **«Em curso», «Concluir» e as outras mudanças de estado deixam de pedir
> confirmação sem motivo.** Em Acompanhamento → Intervenções da turma, o aviso
> «Tem alterações por submeter neste formulário» aparecia ao marcar uma
> intervenção como «Em curso» sem o professor ter escrito nada. Só interface;
> sem migrations, sem alterações a dados nem à lógica de acompanhamento.

### Corrigido

- **Aviso de saída indevido.** O guarda de navegação intercetava todas as
  visitas do Inertia, incluindo as que não saem da página (PATCH/PUT/DELETE/POST
  de «Em curso», «Concluir», «Suspender», «Reabrir», remover e remover lote, e
  os filtros, que são GET com `preserveState`). O formulário nasce limpo —
  não era esse o defeito —, mas o aviso aparecia em qualquer uma destas ações
  sempre que o formulário tivesse alguma alteração (por exemplo, depois de
  «Editar»), embora nada se perdesse. Passa a valer só para a navegação que sai da página; continua a avisar ao sair («Voltar», links) e ao
  fechar o separador com dados realmente introduzidos.

## [0.175.0] — 2026-10-22

> **Grelha factual de avaliação da turma.** Na Pauta de Avaliação e no Histórico,
> um acesso novo — «Grelha para imprimir» — abre a Pauta como documento: um aluno
> por linha, com o resultado calculado, a proposta do Lapispro, o nível atribuído
> pelo professor e o estado da classificação, cada um na sua coluna. Pré-visualização,
> impressão e PDF da mesma estrutura, para a Pauta de hoje e para um momento
> guardado — este lido só dos dados congelados —, com gráficos factuais
> opcionais. É gerado na hora e não fica guardado: não é um relatório finalizado.
> Base. Sem migrations; o backup não muda.

### Adicionado

- **O documento, da Pauta de hoje e de um momento guardado.**
  `classes/{turma}/pauta-avaliacao/impressao/{período}` (`?momento=interim|final`)
  e `classes/{turma}/pauta-avaliacao/historico/{registo}/impressao`, cada uma com o
  seu `/pdf`, no módulo `results` (Base) e com a autorização da Pauta. A Pauta de
  hoje lê-se sem a proposta de hoje (`withProposalBasis: false`); um momento
  guardado lê-se só do payload congelado — as suas ações não recebem o construtor
  da pauta — e diz que é um momento guardado, quando e por quem. Um selo adulterado
  dá 409 e nenhum documento.
- **Calculado, proposto e decidido, em colunas e em palavras.** Por domínio, o
  Resultado e a Apreciação (a decidida pelo professor leva «prof.» e guarda por
  baixo a proposta que substituiu); o Global com a banda; a Classificação com a
  Proposta do Lapispro, o Nível atribuído e o Estado (Proposta, Confirmada,
  Publicada); avisos de cobertura. Um nível atribuído vazio diz «não decidido» ou
  «sem classificação» e nunca promove a proposta. Sem valor é «—», nunca zero.
  `PROVISÓRIO` em todas as páginas enquanto algum aluno não tiver nível atribuído.
- **Opções**, numa lista branca: autoavaliação (desligada por omissão),
  gráficos (desligados) e orientação (horizontal por omissão, vertical, automática).
- **Orientação e blocos.** Horizontal compacto por omissão; as colunas dividem-se
  em blocos («Parte i de n»), cada um com Nº e Nome, e **o domínio nunca se parte**.
- **PDF.** Vista própria para o dompdf, timbre partilhado, cabeçalho repetido,
  linhas inteiras, «Página N / T» e selo em todas as páginas; anexo
  `grelha-pauta-<turma>-<momento>-<data>.pdf`, `private, no-store`, nunca nomeado
  com um aluno; auditoria `evaluation_sheets.grid_document.exported` só com
  contagens e opções.
- **Gráficos factuais** (`?graficos=1`): níveis propostos (uma barra por nível da
  escala, incluindo os vazios), níveis atribuídos (à parte e só quando há decisões)
  e média da turma do global e de cada domínio, em eixo absoluto 0–100 e com o n de
  alunos. Contados só do documento, por isso iguais no ecrã, na impressão e no PDF e,
  num momento guardado, calculados dos seus dados congelados. Quem não tem proposta,
  nível ou resultado conta-se à parte (nunca é uma barra a zero); um nível que a
  escala não tem e um resultado acima de 100 % dizem-se numa nota; abaixo de cinco
  alunos, uma nota de cautela. Sem rankings, tendências, interpretação nem comparação.
- **A escala viaja com a Pauta.** `BuildEvaluationSheet` devolve `scale` e a
  fotografia congela-a (payload v3, aditivo), para os gráficos por nível de um
  momento guardado se lerem dela e não da escala de hoje.
- **Artigo de ajuda** «Ver, imprimir e guardar em PDF a grelha de avaliação da
  turma».

### Alterado

- **O texto das células da Pauta está escrito uma só vez.** O CSV e o Excel
  repetiam as regras que distinguem uma proposta de uma decisão; passam a ler
  `EvaluationSheetCellText`, que o documento novo também usa. Saídas inalteradas,
  provadas por ficheiros de caracterização gerados antes da extração.
- **O planador de blocos de colunas** (`InstrumentGridLayout`) aceita a largura do
  item e deixa de pôr num bloco um resumo que, por ocupar a folha, não deixa
  espaço a nenhum item: fica num bloco só seu em vez de passar a margem (afetava
  esta grelha com a autoavaliação; nas grelhas de instrumento só mudava onde o
  bloco antes excedia a folha).
- `EvaluationSheetDocument::fromLiveSheet()` aceita o momento (só dá o título).

### Corrigido

- A grelha de uma turma **sem perfil de avaliação** dizia «Não há alunos nesta
  turma»; passa a dizer o mesmo que a Pauta: não tem perfil de avaliação associado,
  por isso não há pauta a mostrar.

### Limitações

- Só o Chromium recente imprime o selo e a numeração em todas as folhas; o PDF é o
  caminho fiável.
- Uma fotografia guardada antes da 0.175.0 não tem a escala: os gráficos por nível
  dizem que não estão disponíveis (a média desenha-se na mesma).
- O documento conta os alunos da Pauta no âmbito «Período»; não acompanha o âmbito
  acumulado da Estatística (diferenças documentadas em
  `docs/reports-class-documents.md`).
- O `PROVISÓRIO` não distingue o momento intercalar do final, e os dois leem a mesma
  pauta. O CSV e o Excel da Pauta ao vivo continuam a não receber o momento.
- Interpretação, comparação automática e tendências são capacidades Pro e não fazem
  parte deste documento. Ficam de fora o aviso de proposta desatualizada e o Quadro
  Síntese anual.

## [0.174.0] — 2026-10-21

> **Grelha imprimível de um elemento de avaliação.** Na grelha de correção e em
> Resultados, um acesso novo — «Imprimir / PDF» — abre a grelha do teste, ficha ou
> trabalho como documento: um aluno por linha, uma coluna por questão, e a
> pontuação bruta, o resultado, o nível e os domínios no fim. Pré-visualização,
> impressão e PDF da mesma estrutura, com gráficos factuais quando a correção
> está concluída. É gerado na hora e não fica guardado: não é um relatório
> finalizado. Base. Sem migrations; o backup não muda.

### Adicionado

- **O documento.** `instruments/{elemento}/impressao` (pré-visualização) e
  `instruments/{elemento}/impressao/pdf`. Mostra os alunos a quem o elemento se
  aplica — os não abrangidos ficam de fora e são contados —, as questões com a
  cotação e os grupos, a **pontuação bruta** (soma exata dos pontos avaliados
  sobre a cotação, calculada no servidor; sem nada avaliado, «—», nunca zero), o
  **resultado** e o **nível** (as células do motor, as mesmas da grelha de
  correção e de Resultados) e um resultado por domínio quando o elemento toca
  dois ou mais. O rótulo é «Resultado», com a nota de que não é a classificação
  do período. Estados compactos (`—` por avaliar, `Aus`, `AusJ`, `Disp`, `N/A`,
  `Anul`, `Rev`) com legenda; `*` marca a avaliação parcial.
- **Opções.** Pontuação bruta, resultado e nível, resultados por domínio,
  legenda das questões, gráficos e orientação (automática, vertical ou
  horizontal), lidas da query e normalizadas no servidor.
- **Orientação automática e blocos de colunas.** Vertical enquanto tudo cabe,
  horizontal depois; uma grelha larga divide-se em blocos («Parte i de n»), cada
  um com «Nº» e «Nome», cortados em fronteiras de grupo quando possível. O dompdf
  não pagina na horizontal, por isso o corte está na estrutura e **nenhuma
  questão se perde**.
- **PDF.** Timbre partilhado (`Standard` na vertical, `Compact` na horizontal),
  cabeçalho da tabela repetido em todas as páginas, linhas inteiras, cada bloco
  em página nova, «Página N / T», selo «PROVISÓRIO» em todas as páginas de uma
  grelha provisória. Anexo `grelha-<turma>-<título>-<data>.pdf`, `private,
  no-store`; auditoria `instruments.grid_document.exported` só com contagens.
- **Gráficos factuais** (`?graficos=1`, só com a correção concluída): a
  **distribuição dos resultados** por nível da escala (ou por intervalos de 10
  pontos sem bandas), a **média da turma** global e por domínio, num eixo
  absoluto de 0 a 100 % e com o n de alunos, e a **média por questão** com a
  cobertura («20 de 24 avaliados · 2 ausentes»; ausências e dispensas não contam
  como zero). Compostos no servidor e desenhados por caixas no ecrã e por células
  de tabela no PDF — sem Chart.js, sem flexbox. Abaixo de cinco alunos, uma nota
  de cautela; sem barras por aluno e sem rankings.
- **Artigo de ajuda** «Ver, imprimir e guardar em PDF a grelha de um elemento de
  avaliação».
- **Impressão do browser.** `PrintableDocument` ganha `stamp` e `pageNumbers`: o
  selo e «Página N / T» saem nas caixas de margem do `@page`, em todas as folhas.

### Alterado

- **A grelha, Resultados e o documento partilham um só cálculo da turma.**
  `ClassResultsCalculator::forInstrumentCohort()` carrega o elemento para a
  turma inteira numa passagem (mesma configuração, mesmos *inputs* e mesmo motor
  que `forInstruments()`), em vez de uma vez por aluno: o número de consultas
  deixa de crescer com o número de alunos. Os valores são os mesmos.
  `BuildResultsAnalysis` ganha `officialCellsFor()` e `dimensionsAnalysis()`.

### Limitações

- Só o Chromium recente imprime o selo e a numeração em todas as folhas; noutros
  browsers a grelha imprime-se completa, sem eles. O PDF é o caminho fiável.
- Os gráficos só existem com a correção concluída; a média por questão é
  descritiva e fora do motor.
- Interpretação, comparação automática e tendências são capacidades Pro e não
  fazem parte deste documento. A grelha intercalar/semestral não está
  implementada.

## [0.173.1] — 2026-10-20

> **Imprimir passa a imprimir o documento todo, e só ele.** Três defeitos da
> impressão pelo browser, partilhados pelo relatório, pela Pauta de Avaliação e
> pelo Mapa de Medidas Educativas: um relatório longo saía só com a primeira
> página, o mapa saía em branco depois de visitar um relatório ou uma Pauta, e
> a Pauta e o mapa podiam herdar o papel (retrato/paisagem) um do outro. Só
> impressão; sem migrations, sem alterações a dados nem a cálculos.

### Corrigido

- **Relatório e Pauta cortados na primeira página.** Ambos prendiam a folha ao
  `<main>` do layout (`position: absolute; inset: 0`, dentro de um contentor com
  altura e `overflow` próprios). Passam a usar o `PrintableDocument`, que deixa
  a folha no fluxo normal e o browser pagina-a: o relatório de ensaio de 5
  páginas imprime as 5, com o fim do texto e «Docente responsável».
- **Impressão em branco depois de navegar.** O `<style>` sem âmbito de uma
  página (`body * { visibility: hidden }`) ficava carregado na aplicação depois
  de a página sair, e apagava a impressão da seguinte. As regras antigas saíram
  das duas páginas e o `PrintableDocument` repõe a visibilidade da folha.
- **Orientação do papel reativa.** O `PrintableDocument` lia `orientation` só ao
  montar; agora um `watch` reescreve o `@page` quando a orientação ou a margem
  mudam sem o componente remontar, e o elemento sai ao desmontar. A Pauta
  imprime em A4 paisagem, os outros em retrato, em qualquer ordem de navegação.

### Alterado

- **`PrintableDocument`** é só o gancho de impressão (`.document-print`): não
  tem aspeto no ecrã — cada página passa a sua `class` — e ganha a prop
  `compact` (margem de 10 mm, para grelhas largas). O ecrã não muda.
- **Timbre compacto.** Variante `Compact` do timbre dos PDF
  (`LetterheadLayout`, fonte única das medidas para o parcial Blade e para o
  `DompdfPrinter`); a `Standard` é a atual, byte a byte. Nenhum documento a usa
  ainda.

## [0.173.0] — 2026-10-19

> **Mapa de Medidas Educativas.** Em Relatórios, um bloco novo — «Documentos da
> turma» — abre um mapa factual, por turma, dos alunos com medidas registadas
> em Estratégias e Medidas, separadas entre **Implementadas** e **A
> implementar**. Pré-visualização, impressão e PDF da mesma estrutura. É gerado
> na hora e não fica guardado: não é um relatório finalizado. Base. Sem
> migrations; o backup não muda.

### Adicionado

- **O mapa.** `reports/turma/mapa-de-medidas` (escolher a turma) e
  `reports/turma/{turma}/mapa-de-medidas` (+ `/pdf`). Cada aluno ativo com pelo
  menos uma medida aparece uma vez, pela ordem do número na turma, com as
  colunas «Implementadas» e «A implementar»; «—» numa coluna sem medidas. No
  topo, só contagens: alunos da turma, com medidas, implementadas, a
  implementar (medidas distintas — uma medida de grupo conta uma vez). Caixas
  «Implementadas» / «A implementar» para mostrar só uma das colunas. Turma sem
  medidas: «Não existem medidas educativas registadas para os alunos desta turma
  no contexto selecionado.»
- **O critério é o estado real, e vai escrito no documento.** Implementadas =
  em curso, concluídas ou suspensas (com o estado ao lado); a implementar =
  planeadas; canceladas ficam de fora. Não há estado novo nem coluna nova: é uma
  leitura de `InterventionStatus` (`MeasureMapColumn`, `match` exaustivo).
- **O que conta como medida do mapa.** Só as marcadas como disponíveis para
  relatórios — as outras são contadas numa nota, nunca listadas (só as que
  teriam chegado a um aluno ainda na turma ou à turma inteira). Medidas de
  toda a turma num bloco próprio, uma vez; medidas de grupo em cada aluno do
  grupo, «em grupo»; nas medidas de suporte, o nível guardado. Designação pelo
  rótulo estampado (`typeLabel()`) — só nomes do catálogo, nunca texto escrito
  pelo professor: «Outro» sai «Outra medida» e uma linha sem tipo «Medida sem
  tipo registado», nunca a estratégia livre nem o título de preenchimento de
  uma importação antiga.
- **PDF A4** pelo motor dos relatórios (dompdf), com o mesmo timbre e «Página N
  / T»; tabela Aluno | Implementadas | A implementar com o cabeçalho repetido e
  sem partir a linha de um aluno. A exportação fica registada na auditoria
  (`reports.measures_map.exported`), só com contagens.
- **Centro de Ajuda:** «Mapa de Medidas Educativas» (`reports.measures-map`).
- `docs/reports-class-documents.md`: a família «documentos da turma», o
  critério, as decisões e as propostas para a revisão da Matriz V3.

### Alterado

- **Um só núcleo de PDF.** O dompdf (isolamento, fonte, paginação) passou de
  `PdfRenderer` para `App\Services\Documents\Pdf\DompdfPrinter`, com
  `PaperOrientation` (retrato/paisagem); o timbre e o rodapé passaram a partials
  (`documents/partials/letterhead*`) que o relatório e o mapa partilham. O PDF
  dos relatórios é o mesmo (HTML idêntico).
- Na pré-visualização, `PrintableDocument.vue` é o gancho de impressão comum,
  com o `@page` a seguir a orientação. A folha fica no fluxo e pagina como um
  documento (uma turma inteira em várias páginas, cabeçalho da tabela repetido);
  as regras de impressão só valem numa página que tenha a folha, para não
  apagarem a impressão de outras páginas.

### Privacidade e acesso

- Do aluno, só número e nome — sem data de nascimento, n.º de processo,
  fotografia, ids. Das medidas, sem descrição, motivo, objetivo, notas,
  eficácia, datas, domínio nem autor. Os nomes só são desencriptados para quem
  aparece. Nenhuma IA é chamada.
- `module:reports` **e** `module:interventions` (ambos Base);
  `SchoolClassPolicy::view` — um colega que não leciona a turma recebe 403, uma
  turma de outra organização 404. Cada medida pertence à sua turma: um aluno
  inscrito em duas turmas nunca mistura as medidas de uma no mapa da outra.

### Testes

- PHPUnit: `ClassMeasuresMapTest` (47 — seleção, colunas, filtros, contagens,
  grupo/turma inteira/aluno que saiu, aluno em duas turmas, isolamento,
  autorização, entitlements, payload mínimo, PDF = mesma estrutura + auditoria,
  histórico intacto, linhas legadas, nenhum texto livre do professor no ecrã
  nem no PDF, número de consultas constante, sem rede),
  `MeasureMapColumnTest`, `DompdfPrinterTest` (retrato e paisagem).
- Vitest: `MeasuresMap`, `PrintableDocument` e `reports/Index`.

## [0.172.0] — 2026-10-19

> **Uma aula, um número de lição.** Desaparece a caixa «Esta aula corresponde a
> mais do que uma lição». Uma ocorrência de aula corresponde a um único número
> de lição; conteúdos repetidos ou reutilizados tratam-se reutilizando o sumário
> («Basear na aula anterior»), e não com vários números no mesmo registo. O
> «N.º da lição» continua visível, sugerido e editável. Sem migrations; o backup
> não muda.

### Alterado

- **Sem caixa nem «até à lição».** O campo «N.º da lição» (página da aula e
  editor da semana) fica só com o número, e por baixo «Sugerido automaticamente.
  Pode alterar se necessário.» («Pode alterar se necessário.» quando o número foi
  indicado pelo professor ou a aula ainda não tem número). A sugestão, a
  indicação manual, «Repor numeração automática», a pré-visualização e a
  confirmação continuam como na 0.169.0 (ADR-0016).
- **A numeração deixa de saltar.** Era a derivação (`LessonNumbering`) que dava
  o salto: uma aula fixa «12–13» ocupava a 12 e a 13 e a aula seguinte começava
  no fim + 1, a 14. Agora uma aula fixa ocupa só o seu número e a seguinte
  continua a partir dele: depois da Lição 12 vem a 13, mesmo que as duas
  partilhem o conteúdo. A mesma regra nos conflitos e avisos da indicação manual
  (`SetLessonNumber`) e na cadeia posicional da guarda do histórico — a sugestão
  automática e a escolha manual nunca discordam sobre que número está livre.
- **Pedidos antigos não voltam a criar intervalos.** A gravação do sumário (PUT
  da página e PATCH do cartão) e a pré-visualização aceitam a chave do fim
  (`lesson_number_end` / `end`) só vazia — é o que um ecrã anterior envia por
  omissão — e recusam qualquer valor com «Uma aula corresponde a uma só lição.
  Indique apenas o número da lição.», sem escrever nada. Recusa, e não ignora:
  quem a marcou num separador aberto antes da atualização fica a saber.
- **Um fim legado nunca passa a outra aula.** Fica só na aula que o tem e só
  enquanto ela mantiver o número: um T2 que se junte mais tarde a uma lição
  «12–13» fica com a Lição 12; professor ausente numa aula manual passa à
  seguinte só o número; e, num desdobramento (T1/T2), a chave da lição leva o
  número e a marca de manual, mas não o fim.

### Compatibilidade

- `lessons.lesson_number_end` fica na base de dados como **legado** (ADR-0017):
  nenhum valor é apagado nem reescrito, nenhuma aula é renumerada, e as aulas
  antigas continuam a ler-se «Lições 12–13» nas listas, no caderno, nos
  relatórios, nas exportações e no backup (`schema_version` continua 19). O fim
  legado só deixa de contar para a numeração. Uma aula legada passa a uma só
  lição apenas quando o professor edita o número dela — o campo avisa-o — ou
  repõe a numeração automática.
- Numa turma com uma aula legada «12–13», a aula seguinte por preparar passa a
  sugerir 13. As aulas já lecionadas depois dela com a regra antiga (14, 15…)
  ficam com os números que têm.

### Testes

- PHPUnit: `SingleLessonNumberTest` (sugestão a seguir à 12; flag antiga sem
  salto; número manual preservado depois de gravar e recarregar; «Basear» sem
  copiar número, data, estado nem identidade; payload novo sem o fim; payload
  antigo recusado no PUT, no PATCH e na pré-visualização sem escrita; histórico
  byte a byte; professor ausente numa aula legada; isolamento entre
  organizações), e `ManualLessonNumberTest` e `LessonNumberDerivationTest`
  ajustados à regra nova.
- Vitest: `lessonNumber`, `LessonNumberField`, `Show`, `Index` e
  `LessonSummaryEditor`.
- Sem migrations.

## [0.171.0] — 2026-10-17

> **As atividades do calendário passam a falar com as aulas.** Quando uma aula
> coincide com uma visita de estudo, um teste de outra disciplina ou uma reunião
> de turma do Calendário do professor, a página da aula, o editor da semana e a
> pré-visualização das sequências dizem-no — e o professor escolhe entre duas
> ações que nunca se confundem: «Incluir no sumário» (acrescenta a linha e mantém
> o plano) ou «Registar e adiar a preparação» (a aula fica registada como
> atividade e a preparação avança uma aula, depois de uma pré-visualização). Sem
> migrations; o backup não muda.

### Adicionado

- **Coincidência por horas.** Os «acontecimentos do dia» de uma aula
  (`LessonDayEvents`) passam a trazer `coincides` e `coverage`: «todo o dia»
  coincide sempre; com horas, cruza-se a janela diária do acontecimento (repetida
  em cada dia de um acontecimento de vários dias) com a da aula, por sobreposição
  estrita — a aula toda (`whole_lesson`), parte dela (`partial`) ou nenhuma (o
  acontecimento continua na lista, como antes). A regra de visibilidade não muda:
  só os acontecimentos do próprio professor, ligados à turma da aula.
- **Duas ações distintas, com estas palavras.** «Incluir no sumário» (o antigo
  «Adicionar ao sumário») acrescenta a linha ao texto que está a ser preparado,
  não grava sozinho e não muda o estado nem a posição da aula; repetir dá «Já no
  sumário». «Registar e adiar a preparação» abre uma pré-visualização, e nada
  muda até confirmar. Na página da aula as que coincidem aparecem primeiro, num
  bloco `sky` («Esta aula coincide com uma atividade do calendário»), e as outras
  em «Outros acontecimentos do dia»; o editor da semana tem a mesma separação, e
  o cartão marca discretamente «coincide com a aula».
- **«Registar e adiar a preparação».** `PostponeLessonForCalendarActivity`
  regista a aula como «Turma em outras atividades letivas» (a nota é o título do
  acontecimento) pelo mesmo `RecordLessonOutcome` do fecho rápido, e a
  preparação avança uma aula pela cadeia de sempre (`ShiftLessonPlanning`):
  nunca por cima de uma aula já preparada — cada preparação avança uma aula, pela
  mesma ordem —, com a próxima ocorrência do horário criada se for preciso e, sem
  nenhuma até ao fim do ano, como «Planeamento pendente». A pré-visualização
  (`POST lessons/{lesson}/activity-postponement/preview`) corre o mesmo plano
  numa transação sempre revertida e devolve o destino de cada preparação (data,
  «Lição N», excerto — nunca as notas privadas), as faltas em rascunho
  descartadas, os números que mudam e o `plan_token` (que conta
  QUAIS rascunhos vão ser descartados, pelas inscrições, e não só quantos). A
  execução repete o plano e recusa com 422 se o token já não bater (o sumário de
  qualquer aula da cadeia mudou) ou se faltar a confirmação quando mais de uma
  preparação muda de lugar — as que avançam e a que fica pendente contam ambas:
  «A → B, e a de B fica pendente» são duas. Auditoria própria
  (`lesson.postponed_for_calendar_activity`, só ids e contagens).
- **O que fica na aula é o título, no resultado que já existia.** A aula
  original fica «Turma em outras atividades letivas — <título>» (`outcome_note`),
  que se vê ao reabri-la e no registo da turma; o acontecimento continua
  listado nela. As notas do acontecimento NÃO são copiadas para ali — podem ter
  dados pessoais — e continuam completas no calendário; a confirmação diz as três
  coisas (o título que fica, a preparação adiada, as notas no calendário).
- **Nenhuma linha do sumário é retirada; uma linha ambígua bloqueia.** Todo o
  texto da preparação viaja inteiro. «Incluir no sumário» só acrescenta texto ao
  editor e nada guarda de onde veio cada linha, por isso a origem de uma linha
  não se prova pelo texto. Regra: se o `content` da aula tem uma linha que,
  aparados os espaços nas pontas (também o espaço inseparável e outros
  separadores Unicode), é igual à que o botão gera para este acontecimento
  (`LessonDayEvents::summaryLine`, igual a `summaryLineFor` do cliente), a
  pré-visualização E a execução recusam com 422 no campo `activity_line`, ANTES
  de qualquer escrita — nada é alterado. A mensagem nomeia a linha, diz que não
  é possível saber se foi escrita pelo professor ou acrescentada
  automaticamente, e diz como seguir: apagar ou alterar essa linha, guardar e
  tentar de novo. Uma linha que difira em qualquer carácter no meio é texto do
  professor e não bloqueia: viaja com o resto.
- **Sequências.** A pré-visualização de «Aplicar ao calendário» mostra, em cada
  passo, «Coincide com: <título> · Todo o dia / 10:30–11:30» e, no topo, quantas
  aulas coincidem. É só informação: não entra no `plan_token` e não muda o plano.
- **O toast de «Não houve aula» diz o destino real** («A preparação passou para
  a aula de ter., 27/10.», «… ficou como planeamento pendente nesta aula.» ou
  «Esta aula não tinha preparação.»), em vez da flash de sessão `success`, que
  nunca chega a nenhum ecrã.

### Corrigido

- **Perda de conteúdo ao registar «Não houve aula» com texto por guardar.** O
  diálogo emitia `submitting`, o que desligava a guarda de alterações por guardar
  da página; o servidor deslocava o sumário GRAVADO e o texto por guardar (a
  atividade incluída, um acrescento ao plano) não acompanhava o plano. Como os
  `post` do Inertia preservam o estado, o formulário continuava a mostrar o
  texto antigo numa aula já fechada, e gravar — com «Ficar com o meu» no conflito
  de versão — escrevia o plano também aí: o mesmo plano ficava na aula da
  atividade e na seguinte, e o acrescento só sobrevivia na cópia errada. Agora o
  diálogo com alterações por guardar pede «Guardar alterações» primeiro e não
  deixa registar; quando o resultado passa de nulo a um valor, o formulário e o
  rascunho do número refazem-se a partir das props frescas. Na semana, o editor
  aberto numa aula cujo resultado acaba de ser registado fecha-se, em vez de
  ficar com o texto que já saiu. Se a gravação pedida pelo diálogo não for aceite
  (conflito de versão, número por confirmar, texto vazio), o diálogo fecha-se para
  a razão — que está na página, por trás dele — ficar à vista.

### Testes

- PHPUnit: `LessonCalendarActivitiesTest` (âmbito dos acontecimentos, horas e
  cobertura, janela diária, paridade da linha com o cliente, pré-visualização da
  sequência, «Incluir no sumário») e `PostponeLessonForCalendarActivityTest`
  (cascata de uma sequência aplicada e reaplicação sem duplicados, destino com
  conteúdo do professor, pendente, ocorrência materializada, lecionadas e números
  manuais, recusas sem escrita, token desatualizado — também pela troca da aluna
  de um rascunho —, cancelar byte a byte, toast; linha escrita à mão igual à
  gerada e a mesma com espaços nas pontas recusadas na pré-visualização e na
  execução sem escrita; percurso permitido com texto do professor diferente da
  linha gerada, reabrindo a aula original e a de destino).
- Vitest: `lessonDayEvents`, `ActivityPostponeDialog`, `LessonOutcomePanel`,
  `Show`, `LessonSummaryEditor` e `sequences/Index`.
- Sem migrations. Backup sem alteração (`schema_version` continua 19).

## [0.170.0] — 2026-10-17

> **As «Outras atividades» passam a ter um sumário por sessão.** Um professor
> escreve sumário nas sessões de apoio, na direção de turma, na coordenação, nos
> clubes, nas reuniões e noutras atividades — e algumas nem têm turma. As
> «Atividades não letivas» do Horário do Professor (0.168.0) ganham registos por
> sessão e mudam de nome para «Outras atividades». Duas migrations novas, o
> backup passa a `schema_version` 19 e há um comando de verificação para a
> recuperação.

### Adicionado

- **Registo por sessão.** Clicar numa atividade no Horário do Professor abre o
  registo dessa data: a atividade, o tipo, a data, as horas, a turma (se houver),
  o estado, o número (se a atividade numerar) e o sumário (até 16000 caracteres).
  Quatro ações: «Guardar» (mantém o estado), «Guardar e marcar como realizada»,
  «Não se realizou» (o texto fica) e «Voltar a por realizar». Dentro do registo,
  «Editar horário» abre o bloco. O bloco mostra o estado — Preparada, Realizada,
  Não realizada — e o número.
- **Uma sessão só existe quando o professor guarda.** Ver o horário ou a semana
  nunca cria nada, e nenhuma atividade existente é convertida em sessões. Gravar
  é idempotente por (atividade, data): um pedido repetido ou um duplo clique
  nunca duplicam. Para criar, a data tem de ser uma ocorrência do bloco e não
  pode ser um dia não letivo do calendário; uma sessão que já existe edita-se
  sempre, mesmo fora do horário atual.
- **Em «Aulas e Sumários»** as sessões da semana aparecem ao lado das aulas, no
  mesmo dia e por ordem de início, num cartão próprio (tracejado, com o nome da
  atividade, o tipo, a turma, o estado e «Registar sumário» / «Editar sumário»).
  Vêm numa prop própria, `activitySessions`; `lessons` continua só com aulas.
- **Histórico das outras atividades** (`/activity-sessions`): as sessões com
  registos, da mais recente para a mais antiga, com o sumário completo, filtradas
  por atividade — blocos fechados e sessões sem horário incluídos — e por período
  (por omissão o ano letivo atual). Abrir uma sessão consulta-a e edita-a.
- **Exportação.** Uma folha «Outras atividades» no Excel de «Exportar os meus
  dados» e um botão «Exportar» no histórico, que descarrega o Excel do filtro
  atual. O texto escreve-se sempre como texto, nunca como fórmula.
- **Numeração opcional das sessões.** «Numerar as sessões» e «Número inicial», por
  atividade. Ao passar a realizada, a sessão recebe o maior número das sessões da
  mesma atividade, do mesmo professor e do mesmo ano letivo, mais um (nunca abaixo
  do número inicial); ao sair de realizada o número é limpo, sem renumerar as
  outras. Independente da numeração das lições: nunca entra em `LessonNumbering`.
- **Tipo «Clube».**
- **Backup `schema_version` 19:** coleção `timetable_activity_occurrences` (as
  sessões do exportador com registos; o nome evita a palavra `session`, que o
  `SecretScanner` recusa em qualquer chave) e `numbering_enabled` /
  `numbering_start` nas atividades. Um backup v17 ou v18 continua a restaurar.
- **`lapis:activity-sessions-recovery-check`** (só leitura): conta sessões,
  atividades «Clube» e atividades numeradas; sai 0 se não houver nenhuma «Clube»
  (rollback só de código para a 0.169.1 seguro) e 1 se houver. Procedimento em
  `docs/activity-sessions-recovery.md`.
- **Migrations:** `2026_11_24_000100_create_timetable_activity_sessions_table` e
  `2026_11_24_000200_add_session_numbering_and_club_to_timetable_activities`
  (colunas de numeração e `club` na CHECK do tipo). Sem backfill.

### Alterado

- **«Atividades não letivas» passam a «Outras atividades»** em todo o texto: o
  Horário, os diálogos, a pré-visualização do restauro, as mensagens do backup e
  a ajuda («Corrigir o horário e registar as outras atividades», que explica a
  diferença para o desfecho de aula «Turma em outras atividades letivas»).
- **Editar o bloco** continua no lugar e nunca altera uma sessão com registos
  (texto não vazio ou estado diferente de «por realizar»): mantém a data, as
  horas, o título, o tipo e a turma copiados. As sem registos que deixam de bater
  com o padrão saem; as que ainda batem acompanham o bloco. Se ficarem sessões
  com registos fora do novo padrão, um aviso persistente diz quais («2 sessões
  com registos de «DT 6D» ficaram na data e hora anteriores — 13/10 e 20/10 —»).
- **Eliminar o bloco** com sessões com registos já não o apaga: fecha a vigência
  na véspera da data de aplicação («Deixa de vigorar a partir de», por omissão
  hoje, nunca no passado) e apaga só as sessões vazias dessa data em diante; o
  histórico fica. Sem registos, apaga o bloco e as sessões vazias.
- **Os avisos de sucesso do Horário** (adicionar, atualizar, eliminar) passam a
  toast do Inertia: a flash de sessão não aparecia em nenhum ecrã.

### Garantias

- Uma sessão é só do professor que a escreveu: os coprofessores da turma
  associada recebem 404 e não a veem na semana, no histórico nem na exportação —
  a turma é uma referência, nunca uma permissão. Em acesso técnico (ADR-0014) a
  leitura é permitida e toda a escrita é recusada.
- Nunca toca nas aulas: guardar sessões, com ou sem turma, deixa as aulas e os
  números das lições da turma exatamente como estavam. As sessões ficam fora dos
  contadores, do fecho em lote, dos filtros de estado, da pesquisa, da
  numeração, de «Aulas de hoje» e das vistas «Horário» e «Por turma».
- A sessão leva uma cópia do que a identifica (tipo, título, turma, horas). Se o
  bloco mudar, fechar ou desaparecer, continua legível e identificável. A FK para
  a atividade é `NULL ON DELETE`, nunca `CASCADE` nem `RESTRICT`.
- Eliminar a turma referida ou um ano letivo em rascunho não apaga sessões. A
  anonimização apaga as sessões do utilizador antes das atividades.
- A tabela chama-se `timetable_activity_sessions` e nunca `sessions`: a
  anonimização apaga a tabela de sessões de login do Laravel.

### Compatibilidade e recuperação

- **Backup:** v19 é recusado por código anterior (mais recente que o suportado);
  v17 e v18 restauram-se aqui (atividades sem numeração, sem sessões).
- **Rollback só de código para a 0.169.1** é seguro enquanto não houver atividades
  «Clube» (`lapis:activity-sessions-recovery-check` sai 0): a tabela e as colunas
  novas ficam inertes e as sessões guardadas ficam intactas. Com atividades
  «Clube» (sai 1) a 0.169.1 falharia ao ler o tipo: nunca repor código abaixo da
  0.170.0; corrigir para a frente. **Nunca `migrate:rollback`** (apagaria as
  sessões).

### Limites conhecidos

- O histórico mostra por omissão só o ano letivo atual;
  mudar de período é no filtro.
- O ano letivo de uma sessão não viaja no backup: deriva-se no restauro como ao
  criar (o da turma, ou o que contém a data).
- Um bloco com sessões com registos eliminado antes de começar fecha na própria
  data de início (a vigência de um dia), e não desaparece.

## [0.169.1] — 2026-10-17

> **A preparação de uma aula mostra só a aula anterior.** O bloco «Antes desta
> aula (5+)», com várias aulas e «Mostrar mais», obrigava a percorrer demasiado
> antes de chegar ao sumário. Passa a chamar-se «Aula anterior» e mostra uma só
> aula, a mais próxima antes daquela que se está a preparar, com o conteúdo
> completo. Sem migrations; só leitura e apresentação.

### Alterado

- **«Aula anterior» no lugar de «Antes desta aula».** Um só cartão com a data, a
  hora, o número da lição («Lição 11» ou «Lições 11–12»), o estado («Lecionada»
  ou «Preparada — por lecionar») e o conteúdo completo — sumário e/ou plano, TPC
  e recursos —, sem encurtar nem «Ver mais», com as quebras de linha. Desaparecem
  a lista de aulas mais antigas, o contador e o «Mostrar mais». Na página da aula
  e no editor do cartão da semana. Uma ligação discreta, «Ver histórico em Aulas
  e Sumários», abre a vista da turma na semana dessa aula.
- **Que aula é a anterior.** Procura-se na mesma turma e no mesmo público (T1 e
  T2 não se misturam; a turma inteira é outro público) e escolhe-se pela data e
  hora, depois pelo identificador — nunca pelo número da lição, que o professor
  pode ter indicado à mão. Ganha a mais recente das elegíveis, seja lecionada ou
  preparada. Uma lecionada conta mesmo sem texto («Sem sumário registado»); uma
  preparada conta com sumário, recursos, TPC ou plano. Ficam de fora as vazias,
  as eliminadas e as assinaladas como «Não houve aula» (professor ausente,
  turma noutras atividades).
- **`GET lessons/{lesson}/preparation-context`** devolve `{ "lesson": {…} | null }`;
  deixam de existir `limit` e `has_more`. O «Basear no sumário anterior» não mudou.
- **Sem notas privadas, nem através do plano.** O plano pendente guarda as
  notas privadas como último parágrafo; o cartão corta-o, e uma aula cujo plano
  só tenha notas privadas não conta como preparada.
- **Esconde-se quando não há aula anterior elegível**, sem título nem «sem
  aulas».

### Corrigido

- **Texto e ligações compridos já não passam a largura do cartão**, em computador
  e em telemóvel: o cartão e o texto quebram em qualquer ponto (URLs de recursos
  e sumários incluídos).

## [0.169.0] — 2026-10-16

> **O número da lição passa a poder ser indicado pelo professor.** Quem começa a
> usar o Lapispro a meio do ano, ou precisa de acertar a sequência depois de um
> intervalo, indica o número da lição no próprio sumário — na página da aula e no
> cartão da semana — sem inventar sumários anteriores nem configurar nada noutra
> página. A numeração automática continua a ser a sugestão e passa a continuar a
> partir do número indicado. Uma aula pode corresponder a várias lições
> («Lições 11–12»). Há uma migration nova (`lessons.lesson_number_end`,
> `lessons.lesson_number_manual`) e o backup passa a `schema_version` 18. A
> regra está em `docs/adr/0016-lesson-numbering-fixed-and-suggested.md`.

### Adicionado

- **Campo «N.º da lição»** nos dois editores do sumário (página da aula e cartão
  da semana), com o número sugerido já preenchido, a opção «Esta aula
  corresponde a mais do que uma lição» («até à lição») e «Repor numeração
  automática» quando o número foi indicado à mão. Texto de apoio: «A numeração é
  sugerida automaticamente. Pode ajustá-la se começou a utilizar o Lapispro a
  meio do ano ou precisar de acertar a sequência.» Numa aula com o professor
  ausente não há campo — não há lição.
- **Pré-visualização antes de gravar** (`POST lessons/{lesson}/number/preview`):
  conflitos, efeitos noutras aulas e avisos, calculados pelo mesmo plano que a
  gravação usa.
- **Intervalos de lições** em todo o lado onde o número aparece (semana, turma,
  projeção, pesquisa, contexto da preparação, inserção, lote, sequências,
  assiduidade do aluno, registos, relatórios e exportações): «Lição 11» ou
  «Lições 11–12».

### Alterado

- **Números fixos e números sugeridos (`LessonNumbering`).** Uma aula com número
  indicado pelo professor, ou já lecionada, tem número fixo e nunca é
  recalculada; as outras recebem uma sugestão derivada das fixas vizinhas: depois
  da anterior + 1 (saltando números já usados), e, antes da primeira fixa, para
  trás a partir dela (a semana anterior a uma «Lição 11» sugere 10, 9…). Numa
  turma sem números indicados à mão o resultado é o de sempre.
- **Uma semana materializada antes de aulas já lecionadas, sem número livre,
  fica sem número** em vez de receber «o maior número + 1» fora de ordem. Um
  número que uma aula já tinha nunca é retirado por esta regra.
- **A guarda do histórico** (eliminar, inserir, registar resultado, reconciliar o
  horário) continua a recusar o que mudaria o número de uma aula lecionada, mas
  compara com o estado antes da operação: uma turma que o professor deixou com
  números fora de ordem — ou que já os tinha do antigo «maior número + 1» — não
  fica bloqueada para sempre. Antes, nessas turmas, qualquer eliminação,
  inserção ou ausência era recusada; agora passa, e nenhuma aula lecionada muda
  de número.
- **Uma ausência do professor numa aula com número indicado à mão** passa esse
  número à aula seguinte, sem saltos (num grupo T1/T2, o número viaja com a
  lição).
- `lapis:renumber-lessons` nunca toca números indicados pelo professor.
- **Backup `schema_version` 18**: `lessons[].lesson_number_end` e
  `lessons[].lesson_number_manual`, copiados tal como estão; um backup v≤17
  restaura sem fim e sem número manual.

### Proteção dos registos

- Uma alteração manual nunca renumera em silêncio outras aulas com registo
  (sumário ou aula fechada): a lista aparece antes de gravar e tem de ser
  confirmada; as aulas por preparar sem sumário acompanham a sugestão.
- Um número ou intervalo que se sobreponha ao de outra aula fixa da mesma turma é
  recusado no servidor com a aula em causa («A Lição 12 já está atribuída à aula
  de 22/10/2026 (8.º F).»), e nada é gravado — nem o sumário.
- Uma ordem incoerente com as aulas vizinhas é avisada e deixada como está: os
  números das outras aulas não são alterados.
- Validação no servidor: inteiros positivos, fim não anterior ao início, no
  máximo 10 lições por aula.
- Auditoria `lesson.number_set` (números e contagens; nunca texto nem dados de
  alunos).
- **Restaurar um backup numa turma que já tem aulas não duplica lições.** Uma
  aula do ficheiro com número indicado, ou lecionada, cujo número (ou intervalo)
  coincide com o de outra lição fixa que o destino já tem bloqueia o restauro
  inteiro: a pré-visualização mostra cada colisão (datas, números e turma) e não
  deixa confirmar, e a confirmação recusa antes de gravar o que quer que seja,
  sem marcar a importação como falhada. A mesma lição de grupo com o mesmo
  intervalo passa; as aulas livres não contam. Antes, estas colisões não eram
  verificadas.
- **Corrigir o horário nunca perde um número indicado.** Uma aula com número
  indicado pelo professor, mesmo sem sumário, conta como conteúdo: nenhuma
  correção do horário (editar horas no lugar, mudar de turma, «deixa de vigorar
  a partir de», reconciliação da vigência) a apaga, e o tempo passa a pedir
  versionamento por causa dela. A edição do horário já não é recusada numa turma
  com uma correção manual fora de ordem. As mensagens passam a aparecer no ecrã
  (toast) e dizem quando a numeração sugerida de aulas com sumário foi
  atualizada para acompanhar o horário. O aviso persistente da 0.168.0 lista
  também as aulas que ficaram por terem número indicado, e passa a nomear esse
  motivo («sumário, plano, assiduidade ou número da lição indicado pelo
  professor»).

### Recuperação

- **Um rollback só de código para a 0.168.0 (ou anterior) NÃO é seguro depois de
  haver números indicados pelo professor:** esse código ignora as colunas novas,
  volta a derivar as aulas abertas por posição (escreve por cima dos números
  manuais) e as lecionadas manuais fora da posição fazem a guarda antiga recusar
  operações. Manter as colunas não chega (e nunca `migrate:rollback`, que as
  apagaria). O procedimento está em `docs/lesson-numbering-recovery.md`:
  - `php artisan lapis:lesson-numbering-recovery-check` diz o cenário (sai 0 sem
    números indicados nem intervalos: o rollback de código é completo; sai 1 caso
    contrário), com `--export=<ficheiro>` para guardar os números e
    `--restore=<ficheiro> [--apply]` para os repor.
  - `LAPIS_LESSON_NUMBERING_FROZEN=true` congela a numeração: nenhum número que
    já exista muda (nem pelo professor, nem pela renumeração automática, nem pela
    passagem numa ausência); as aulas novas recebem a sugestão e o sumário grava-se
    na mesma. O campo «N.º da lição» fica só de leitura. Restauros de backup
    continuam permitidos.

## [0.168.0] — 2026-10-15

> **O Horário do Professor passa a ser o sítio onde o horário se corrige.** Uma
> importação do PDF raramente sai perfeita; agora o professor, depois de
> importar, cai no Horário do Professor e corrige ali mesmo a turma, o dia, as
> horas e a vigência de cada aula, elimina as que sobram e acrescenta as que
> faltam — sem pedir ajuda ao suporte. E o horário passa a poder ter as
> atividades que não são aulas: direção de turma, apoios, reuniões, cargos.
> Há uma migration nova (`timetable_activities`) e o backup passa a
> `schema_version` 17.

### Adicionado

- **Corrigir uma aula no Horário do Professor.** Clicar num bloco abre um
  diálogo com a turma («Turma · Disciplina»), o dia, as horas, a vigência e a
  data de aplicação quando é exigida, e a opção de eliminar. Há «Adicionar
  aula». Usa as mesmas rotas `lesson-slots` do editor da turma, que continua a
  funcionar na página de cada turma.
- **Mudar a turma de uma aula (e com ela a disciplina).** A nova turma tem de
  ser do professor, da organização, não arquivada e do mesmo ano letivo; o
  grupo e o vínculo «mesma lição» são limpos. Sem histórico, a alteração faz-se
  no lugar e as aulas vazias da turma antiga saem. Com histórico (lecionada,
  fechada, sumário, plano ou faltas, rascunhos incluídos), versiona: a linha
  antiga fecha na véspera da data de aplicação, a nova nasce na turma nova a
  partir dessa data, e as aulas com conteúdo ficam na turma original.
- **«Deixa de vigorar a partir de» ao eliminar uma aula** (opcional): o tempo
  fecha na véspera dessa data, as aulas com conteúdo ficam sempre e só saem as
  vazias fora da vigência. Sem data, o comportamento é o de sempre.
- **Atividades não letivas** (direção de turma, apoio a alunos, reunião,
  coordenação/cargo, outra), numa tabela própria `timetable_activities`:
  designação, tipo, turma opcional (informativa), dia, horas e vigência. Aparecem
  na mesma grelha com aspeto tracejado, sem ligação à turma, e o resumo di-las à
  parte das aulas. São privadas do professor; não se sobrepõem entre si no mesmo
  dia e período, mas podem coincidir com uma aula.
- **Backup:** `timetable_activities` (só as do exportador, restauradas só na
  conta do autor; a turma é só uma referência). Um backup ≤ v16 continua a
  restaurar.
- **Ajuda:** «Corrigir o horário e acrescentar atividades não letivas».

### Alterado

- **Explicação do que ficou preservado.** Quando uma alteração ao horário deixa
  aulas com registos (sumário, plano, resultado ou assiduidade) na turma ou nas
  horas anteriores — mudança de turma ou de horas com histórico, edição no lugar
  em que alguma aula tem conteúdo, ou terminar um tempo —, o professor recebe, ao
  guardar, um aviso a dizer quantas aulas ficaram, em que turma, a que horas e em
  que dias (até 3, «e mais N») e porquê. O aviso fica no topo do Horário do
  Professor e da página da turma até ser fechado; sem nada preservado, a mensagem
  habitual segue sozinha.
- **Editar um tempo no lugar corrige também as aulas vazias já geradas.** Sem
  histórico relevante a edição é retroativa; por isso, ao mudar o dia ou as
  horas, as preparações vazias que ficaram desencontradas do tempo novo saem e a
  turma é renumerada — a vista semanal volta a gerá-las à hora certa. Antes, a
  aula antiga ficava ao lado da nova (ou impedia a nova de nascer). Uma aula com
  qualquer conteúdo (sumário, plano, resultado, assiduidade, rascunho incluído)
  nunca é tocada; com histórico, a alteração continua a versionar.
- **Depois de confirmar uma importação de horário**, o professor é levado ao
  Horário do Professor (e não à lista de turmas), com um aviso a convidar a rever
  e corrigir.

### Garantias

- As atividades não letivas nunca geram aulas: nem a materialização da semana,
  nem «Aulas e Sumários», nem a numeração, nem «Aulas de hoje» as veem.
  Provado em teste.
- Sumários lecionados e aulas preparadas com plano nunca se perdem nem mudam de
  turma, antes ou depois da data de aplicação; só preparações vazias geradas
  pelo horário podem ser retiradas.

### Limites conhecidos

- Numa edição no lugar, uma aula só com assiduidade (ou outro conteúdo) fica nas
  horas anteriores: prevalece a preservação dos dados, e o professor é avisado
  (ver «Explicação do que ficou preservado»).
- A importação automática das linhas «Não é uma aula de turma» do PDF como
  atividades não letivas fica para um pedido posterior.
- As escritas no horário (aulas e atividades) são recusadas durante o acesso
  técnico.
- Sem auditoria, como os tempos de aula.

## [0.167.1] — 2026-10-15

> **Correção.** Duas pessoas ficaram presas em ecrãs sem saída, e ambas
> escreveram à Central de Suporte. Uma conta nova, sem ano letivo nem
> disciplinas, era levada a «Nova turma» com dois seletores obrigatórios vazios.
> E a página de uma avaliação não tinha forma de ir à grelha nem de alterar a
> designação do elemento de avaliação, sobretudo quando não havia alunos
> aplicáveis. Sem migrações.

### Corrigido

- **«Primeiros passos» e «Nova turma» dizem o que falta antes de criar a
  primeira turma.** O passo «Turma criada» do dashboard passa a apontar para o
  pré-requisito em falta, pela mesma ordem da lista «Prepare o ano letivo»: sem
  ano letivo, «Criar ano letivo»; sem disciplinas, «Adicionar disciplina»; com
  ambos, «Criar turma». O formulário «Nova turma» mostra um aviso quando falta o
  ano letivo ou a disciplina, com a ligação para os criar, e o botão «Criar
  turma» fica desativado enquanto faltar um deles. Só o responsável da
  organização cria anos letivos e disciplinas: quem é apenas membro vê a
  indicação de que deve pedir-lhe, em vez de um botão que acabaria numa recusa.
  O campo «Ano de escolaridade» diz que é opcional e limita-se a 16 carateres,
  como o servidor.
- **O perfil de avaliação guarda o ano de escolaridade que ficou escrito.** Em
  «Ano(s) de escolaridade», o que estava escrito mas ainda não tinha sido
  «Adicionado» perdia-se ao guardar; passa a juntar-se à lista. Os erros de cada
  valor (mais de 16 carateres, valor repetido) deixam de ficar escondidos.
- **A página de uma avaliação tem as ações do elemento no cabeçalho.**
  «Abrir grelha de correção» e «Editar elemento de avaliação» (esta escondida
  quando o elemento está anulado) existem mesmo quando não há alunos aplicáveis.
  Antes, a única saída para a grelha era a ligação de cada aluno.
- **Guardar um elemento de avaliação já em uso volta à sua grelha.** Um
  elemento em correção ou concluído regressava ao editor com «Pode continuar a
  preparação mais tarde», que não se aplica; passa a voltar à grelha com
  «Alterações guardadas.». O rascunho continua a voltar ao editor.
- **O artigo de ajuda «Criar uma turma» diz onde se criam o ano letivo e as
  disciplinas** («Organização do Ano Letivo → Estrutura do Ano Letivo») e quem
  o pode fazer.

## [0.167.0] — 2026-10-15

> **A autoavaliação herda os critérios da turma.** Os domínios, as ponderações e
> a escala vêm da versão do perfil aplicada à turma, mostram-se ao professor e ao
> aluno e não se editam na autoavaliação. Em escalas sem níveis (0 a 20,
> percentagem, escalas próprias) responde-se com um número, validado também no
> servidor. Quando os critérios da turma mudam e já há respostas, as respostas
> ficam com os critérios em que foram dadas e o professor pode iniciar uma nova
> autoavaliação com os critérios atuais. Há uma migration nova
> (`self_assessment_responses.numeric_value`) e o backup passa a `schema_version`
> 16.

### Adicionado

- **Critérios herdados, ditos por extenso.** Na lista e na ficha da
  autoavaliação: «Esta autoavaliação utiliza os critérios de avaliação da turma:
  Perfil · versão N · Escala», com os domínios e as ponderações. Para os
  alterar, a página da turma e «Rever e aplicar alterações» — não há um segundo
  fluxo de migração.
- **O aluno vê como é avaliado:** os domínios com as ponderações, a escala da
  turma e, em cada pergunta, como responder («Escolhe um nível de 1 (Fraco) a 5
  (Muito Bom).», «Escreve um valor de 0 a 20, sem casas decimais.»). Sem perfil,
  versão nem termos técnicos.
- **Resposta numérica** em escalas de intervalo, com os limites da escala e a
  precisão da versão do perfil (`rounding_scale`); aceita vírgula decimal. Uma
  resposta fora dos limites ou com casas a mais é recusada no servidor, pela
  sessão do professor e pela ligação assinada do aluno, e nada é guardado.
- **«Iniciar nova autoavaliação com os critérios atuais»**, só quando a turma
  mudou de versão e a autoavaliação já tem respostas. O modelo anterior é
  retirado, nunca apagado; respostas e critérios ficam como estavam e continuam
  visíveis ao professor («Autoavaliação anterior deste período»).
- **Personalizar as perguntas de reflexão** na lista da turma — só as escritas,
  e só enquanto nenhum aluno lhes respondeu. A redação personalizada passa para
  a autoavaliação seguinte. Auditado (`self_assessment.questions_reworded`).
- **A pré-visualização da alteração do perfil explica o efeito na
  autoavaliação:** ainda não aberta, acompanha a nova versão (sem respostas), ou
  fica com os critérios anteriores (com respostas, quantas e de que períodos).
- **Respostas com critérios anteriores identificadas em todos os ecrãs.**
  Resultados, Pauta (ecrã, CSV e XLSX), Quadro Síntese, Estatísticas,
  Classificações, Evolução do aluno (ecrã e impressão), relatórios e o contexto
  enviado à IA dizem «70% · critérios anteriores» (ou «(ant.)» numa célula
  estreita, com legenda e o texto completo no nome acessível), com os critérios
  de origem. Conta qualquer mudança de versão — escala, domínios ou ponderações.
  O valor fica na escala em que foi dado, sem cor da escala atual.
- **Nova autoavaliação sem proposta global:** a proposta anterior não desaparece;
  aparece como «anterior: 70% · critérios anteriores». As respostas por domínio
  vêm só da autoavaliação atual — nunca se combinam modelos.
- **O aluno sabe que critérios está a usar:** enquanto o professor não inicia uma
  nova, a ligação diz «Esta autoavaliação mantém os critérios com que foi
  iniciada.», com os domínios, os pesos e a escala desse modelo.
- **Modo só de leitura da autoavaliação** (`LAPIS_SELF_ASSESSMENT_READ_ONLY`),
  para recuperação: nada se grava (professor, aluno, nova autoavaliação,
  reflexões, modelos) e nenhum backup é restaurado — a confirmação do restauro
  é recusada antes de qualquer escrita e a cópia carregada fica guardada —, tudo
  continua visível. Comando só de leitura
  `lapis:self-assessment-recovery-check` e procedimento em
  `docs/self-assessment-recovery.md`.

### Alterado

- **A pergunta global é a apreciação do aluno**, dita como tal no formulário;
  não há, nem passa a haver, um resultado global calculado da autoavaliação.
- **Um modelo sem respostas acompanha a turma no momento da migração**, auditado
  em nome de quem a confirmou (e do professor representado, em acesso técnico),
  em vez de esperar pela próxima visita.
- **Duas autoavaliações do mesmo aluno no mesmo período** (uma anterior, uma
  nova): Resultados, Pauta, Quadro Síntese, Classificações e Relatórios leem a
  mais recente; a anterior aparece quando não há outra.
- **«Acima»/«abaixo» só entre bandas da mesma escala** no progresso do aluno e
  no relatório.
- Um nível de outra escala deixa de ser ignorado em silêncio: o formulário é
  recusado com a indicação da pergunta.

### Corrigido

- **Uma escala sem níveis já não deixa a autoavaliação por responder.** Uma
  turma em percentagem ou em 0 a 20 responde com um número; uma escala sem
  níveis nem limites válidos diz ao professor o que está mal e como resolver.
- **A ficha de autoavaliação do professor aceitava um aluno de outra turma** da
  mesma conta, pelo identificador no endereço; passa a responder 404 e nada é
  gravado.
- **Um modelo antigo (anterior às perguntas de reflexão) com respostas** era
  completado na escala nova da turma depois de uma migração; passa a sê-lo na
  sua própria escala.
- **Um formulário aberto antes de uma pergunta de reflexão ser reescrita** é
  recusado por inteiro, em vez de guardar a resposta sob a redação nova.
- **O relatório da turma contava só as autoavaliações por nível**; as respostas
  numéricas passam a contar.
- **Depois de restaurar ou clonar um backup**, a autoavaliação do modelo ativo
  continua a ser a atual, qualquer que seja a ordem em que os modelos foram
  recriados (a exportação passa também a listá-los por ordem de criação).

### Dados

- Migration nova: `2026_11_21_000100_add_numeric_value_to_self_assessment_responses_table`
  (`DECIMAL(6,3) NULL`, reversível). Nenhum dado existente é alterado.
- Backup `schema_version` 16: `self_assessment_responses[].numeric_value`
  (ausente num backup ≤ 15, lido como vazio).

## [0.166.0] — 2026-10-15

> **Rever e aplicar uma versão nova do perfil, e acesso técnico bem atribuído.**
> A página da turma diz em que versão e em que escala a turma é avaliada e, se o
> perfil já tem uma versão ativa mais recente, leva à pré-visualização da
> migração. Há uma migration nova (`on_behalf_of_user_id`); nada é reatribuído
> nos registos antigos.

### Adicionado

- **A página da turma mostra o perfil, a versão e a escala.** «Avaliada por:
  Nome · versão N · Escala», sempre a versão da turma e não a mais recente do
  perfil.
- **«Rever e aplicar alterações».** Quando o perfil tem uma versão ativa mais
  recente do que a da turma e quem vê pode alterar a turma, aparece um aviso
  discreto («A turma continua na versão N até rever e aplicar as alterações») e
  um botão que abre a pré-visualização existente. Nada é migrado no ecrã da
  turma: o motivo e a confirmação continuam a ser os da pré-visualização.
- **Depois de confirmar, a mensagem diz o que ficou aplicado:** perfil, versão,
  escala e quantos alunos têm a proposta alterada.
- **«Minha atividade» mostra o que o suporte técnico fez em seu nome**, como
  «Suporte técnico Lapispro» e «Feito pelo suporte técnico, em seu nome». Nunca
  aparece o nome, o email ou o identificador do administrador.

### Corrigido

- **Durante o acesso técnico, uma ação auditada com o utilizador como autor
  explícito ficava em nome do professor.** O registo de auditoria trata agora
  esse caso como os restantes (ADR-0014): autor = administrador e
  `acting_as_user_id` = professor representado.
- **A migração de perfil feita em acesso técnico fica atribuída a quem a fez.**
  `class_profile_migrations.confirmed_by` é o administrador e a coluna nova
  `on_behalf_of_user_id` é o professor representado (vazia quando confirma o
  próprio). A titularidade não muda.
- **Os eventos e migrações anteriores não são reatribuídos:** ficam como estão.
- Migration nova: `2026_11_20_000100_add_on_behalf_of_user_id_to_class_profile_migrations_table`
  (reversível).
## [0.165.1] — 2026-10-14

> **Correção.** Numa turma avaliada em «Percentagem (0 a 100)», os seletores
> da autoavaliação (por domínio e «Classificação que proponho…») abriam só com
> «—». Uma percentagem não tem níveis para escolher, e a turma continuava na
> versão do perfil que tinha quando foi associada, embora o editor do perfil já
> mostrasse uma versão nova em «Escala 1 a 5». Sem migrações.

### Corrigido

- **A autoavaliação diz quando não há níveis para escolher.** Uma pergunta de
  escala cuja escala não tem níveis deixa de aparecer como um seletor vazio:
  aparece uma explicação que nomeia a escala, e a pergunta fica por responder.
  Não se oferece uma escala que a turma não usa.
- **O professor vê em que versão e em que escala a turma é avaliada**, e se o
  perfil já tem uma versão mais recente que a turma ainda não usa. Ativar uma
  versão nova nunca mudou a versão das turmas já associadas, e o formulário
  passa a dizê-lo. O formulário do aluno (ligação assinada) mostra só o nome da
  escala de cada pergunta, nada sobre o perfil ou as suas versões.
- **As perguntas da autoavaliação acompanham a turma enquanto nenhuma
  autoavaliação foi guardada.** Quando a turma passa para outra versão do
  perfil (migração auditável), o modelo antigo é retirado na visita seguinte
  (fica guardado, inativo, e a troca fica na Atividade) e o novo é derivado da
  versão atual, com a escala e os domínios dessa versão. Basta uma
  autoavaliação guardada, mesmo em branco, para o modelo ficar exatamente como
  estava. O aviso ao professor diz isto antes de se gravar.
- **Um formulário aberto antes de a turma mudar de versão é recusado por
  inteiro**, com uma mensagem visível; o formulário reabre com as perguntas
  atuais e é preciso responder de novo. Nada é gravado contra perguntas que já
  não são as da turma, e nada se perde em silêncio. O
  mesmo vale para um pedido com perguntas de outro modelo. Gravar e trocar o
  modelo são serializados pelo mesmo bloqueio da turma que a migração de
  perfil usa.
- **Uma decisão lê-se na escala em que foi tomada.** Depois de uma turma passar
  de «Percentagem (0 a 100)» para «Escala 1 a 5», uma classificação publicada
  como 65 aparecia como «65» na coluna do nível (Classificações, Pauta,
  Resultados, Quadro Síntese, Evolução do aluno e exportações). Passa a ler-se
  «65%», com a nota da escala em que foi decidida, e a Estatística não a coloca
  num nível da escala atual. A exportação para o Inovar não escreve como nível
  uma decisão tomada noutra escala: a coluna fica vazia e o aviso diz porquê.
  O número nunca é convertido nem recalculado.
- **A pré-visualização da migração de perfil explica a mudança.** Mostra a
  escala de origem e de destino, os domínios com os pesos de cada versão e se as
  regras de cálculo mudam, e cada célula traz a proposta antes e depois lida na
  escala certa («78%» → «4 — Bom»). Deixa de dizer «0 alunos afetados» quando é
  só a escala que muda, e conta também as decisões que se mantêm.

## [0.165.0] — 2026-10-13

> **Correção da 0.164.0.** A consulta de «Registos» deixou o registo diário —
> sobretudo o TPC — a três passos: a grelha continuava a existir, mas só
> aparecia em «Registar ▾» → turma → mudar o tipo para «Trabalho de casa». O
> menu passa a servir as duas finalidades, registar e consultar. Sem
> migrações.

### Adicionado

- **«Registos» em três separadores: «Registar TPC», «Panorama da turma» e
  «Pesquisar registos».** O texto de apoio diz as duas finalidades. Os
  restantes tipos de registo criam-se em «Novo registo». A turma vem do URL
  (por exemplo, dos atalhos da página de registo da turma) ou da última
  escolhida nesta sessão; sem nenhuma, a página pede-a — nunca escolhe uma
  por si. O histórico de registos nunca aparece sozinho: só a pesquisa o
  lista.
- **«Registar TPC»: a grelha com todos os alunos da turma na data**, logo à
  vista, sem pesquisa prévia: quem estava na turma nesse dia (as regras de
  entrada e saída da assiduidade), por número, com ou sem marcação anterior.
  Cada linha tem as três escolhas — «Realizou» (verde), «Realizou
  parcialmente» (azul), «Não realizou» (laranja) — com texto, símbolo e
  seleção destacada; quem ainda não foi marcado fica «Não verificado»
  (neutro), nunca presumido. «Marcar todos como realizou» aplica-se só a
  quem está por verificar, e só quando se carrega; depois ajustam-se as
  exceções. Resumo de realizados, parciais, não realizados e por verificar.
  Teclado: Tab muda de aluno, ← → ou 1, 2, 3 escolhem, 0 repõe, ↑ ↓ mudam de
  linha.
- **«Panorama da turma»**: todos os alunos da turma numa só tabela — número,
  nome, TPC não realizados, faltas de material, atrasos e faltas de presença —
  carregada logo que a turma é conhecida, no período em curso (ou noutro
  período, ou num intervalo de datas). Ordenação por número, nome ou cada
  indicador, «Só alunos com ocorrências» e pesquisa rápida de aluno. Cada
  número acima de zero abre o detalhe (datas, ocorrências, registo ou aula de
  origem, mensagem e marcação «Registado no Inovar») e volta ao mesmo ponto;
  as células de casos com alerta mostram se estão por tratar ou registados.
  Distingue «0» (nada registado — não prova cumprimento), «—» (sem dados
  lançados: nenhum TPC verificado, nenhuma assiduidade lançada) e «n.a.»
  (assiduidade não disponível no plano), e diz a cobertura: dias com TPC
  marcado, aulas com assiduidade lançada e aulas dadas por lançar. Sem
  pontuação global nem ordenação de alunos por comportamento.
- No detalhe de um caso de TPC: quantas verificações, quantas «Realizou»,
  «Parcialmente» e «Não realizou», e em quantos dias a turma teve TPC marcado
  sem marcação desse aluno («por verificar», que não conta).
- Na página de registo da turma, atalhos para «Registar TPC da turma» e
  «Panorama da turma».

### Corrigido

- A grelha mostrava os alunos ativos hoje, não os que pertenciam à turma na
  data: um aluno que entrou depois aparecia num dia antigo, e um que saiu
  desaparecia dos dias em que lá esteve. Passa a seguir a data, na grelha e
  no servidor: quem pertencia à turma nesse dia pode receber a marcação desse
  dia, mesmo que já tenha saído (o dia da entrada e o da saída contam); numa
  data em que não pertencia, nunca. Uma inscrição não ativa e sem data de
  saída não deixa saber se o aluno lá estava: aparece só de leitura, com esse
  motivo e a ligação para a turma, e nunca é tratada como elegível. As
  marcações que já existem continuam corrigíveis.
- **Duas pessoas ou dois separadores na mesma grelha deixam de se sobrepor em
  silêncio.** Cada aluno leva a versão da marcação que foi lida; se outra
  sessão a mudou entretanto (alterou, criou ou repôs em «Não verificado»),
  essa linha não é gravada: fica com a escolha do professor, mostra o estado
  atual e quando mudou, e espera por «Manter a minha escolha» ou «Usar o
  estado atual». Os outros alunos gravam-se normalmente; a grelha e o aviso
  dizem «Gravação parcial» (ou «Nada foi gravado») e quais ficaram por
  gravar — nunca um sucesso total. Uma linha já no estado pedido conta como
  gravada, por isso repetir um pedido depois de uma falha de ligação, ou fazer
  a mesma escolha em dois separadores, não dá conflito nem duplica nada.
  Alertas e métricas só contam o que foi de facto gravado.
- Um aluno com dois registos de TPC no mesmo dia (feitos um a um no
  formulário) aparecia com um só estado, e gravar a grelha alterava um deles
  em silêncio. A linha passa a só de leitura, diz porquê e leva à pesquisa
  desses registos; o servidor recusa escrevê-los pela grelha.
- A grelha enviava todas as linhas e contava como «alterado» o que não mudou
  (auditoria e métricas). Agora envia só o que mudou; regravar não muda nada,
  não audita nem conta, e diz «Não havia alterações por guardar».
- Alterações feitas enquanto uma gravação corria eram apagadas pelo
  recarregamento. Ficam, por guardar. O que está por guardar distingue-se do
  que já está gravado (linha marcada e contador), uma falha mantém as
  escolhas, e sair, mudar de turma, de data ou de separador pergunta antes
  (o mesmo aviso das Aulas, com «Guardar e continuar»).
- Repor uma marcação em «Não verificado» apagava sem aviso a observação dessa
  marcação. Agora pergunta antes de guardar.

### Segurança

- Todas as operações continuam a ser autorizadas no servidor: leitura nas
  turmas que a pessoa leciona (uma turma alheia dá 404), escrita com
  `update` na turma. Numa sessão de apoio técnico o panorama e a grelha leem-se;
  as escritas seguem a ADR-0014 (como até aqui), e a marcação «Registado no
  Inovar» continua recusada.

### Interno

- `HomeworkGridRoster` (rol da grelha por data, elegibilidade na data,
  versão por marcação, linhas só de leitura) e
  `ClassRecordPanorama` (os quatro indicadores por aluno, em consultas
  agrupadas sobre `RecordFollowupCounter` e `ConsolidatedAbsences` — o mesmo
  número dos cartões, nunca uma consulta por aluno). Só o separador ativo
  calcula os seus dados. Sem migrações; o backup não muda.
- Gravação da grelha por aluno: com a turma bloqueada, compara a versão
  enviada (`expected`) com a atual e devolve o resultado por linha no flash
  `homework_save` (gravadas, já iguais, em conflito). Um pedido sem versão
  (página antiga) grava como antes.

## [0.164.0] — 2026-10-13

> **Numeração.** Assenta na 0.163.0 (PR #64, «Utilização e acompanhamento»,
> migrações `2026_11_18_*`), integrada antes desta; a migração desta versão,
> `2026_11_19_000100`, ordena depois dessas.

### Adicionado

- **«Registos» passa a ser uma consulta, não uma lista.** A página abre com
  filtros — ano letivo, turma, disciplina (quando há mais de uma), aluno (depois
  de escolher a turma), tipo de registo e período de avaliação, ou um intervalo
  de datas — e com um resumo. A lista de registos só aparece depois de
  «Pesquisar», paginada no servidor (25 por página); «Limpar filtros» volta ao
  âmbito por omissão. Uma pesquisa sem resultados diz-se como tal, distinta do
  estado inicial. O âmbito aplicado está sempre escrito por cima («2026/2027 ·
  Todas as turmas · 1.º Período (14/09/2026 a 16/12/2026) — período em curso»).
- **O período em curso** fica escolhido quando hoje cai num período configurado;
  noutro caso nada é escolhido e a página pede um período ou um intervalo de
  datas. Usam-se os períodos tal como estão configurados (trimestres,
  semestres ou outra organização); nunca se divide o ano nem se assume o ano
  inteiro.
- **Três acessos diretos: «TPC não realizados», «Atrasos», «Faltas de
  material»**, cada um com «N alunos · M ocorrências» e quantos estão por
  tratar. Ao abrir: só os alunos com ocorrências desse tipo, com número,
  nome, turma e quantidade, do que tem mais para o que tem menos (desempate
  por turma, número e inscrição). O detalhe de cada aluno carrega a pedido,
  com todas as datas e «Abrir registo».
- **Alerta à 3.ª ocorrência, persistente.** Quando uma gravação faz um aluno
  chegar a três ocorrências do mesmo tipo, na mesma turma (disciplina) e no
  mesmo período, fica um alerta em «Alertas por tratar» (na consulta e no
  Início) e o aviso aparece também ao gravar. Um só alerta por aluno, tipo,
  turma e período; passar de duas para quatro numa só operação dá um alerta,
  com a contagem real. A grelha de TPC também alerta.
- **Mensagem para o Inovar**, no detalhe e no alerta: pré-visualização
  editável com os modelos do dono do produto para faltas de material, atrasos e
  TPC não realizados — número do aluno, primeiro e último nome, disciplina,
  período, quantidade por extenso e as datas. Diz «quatro» quando abrange
  quatro; duas ocorrências no mesmo dia aparecem como um dia com «(duas
  ocorrências)». Sem número ou sem nome, a frase perde esse troço (nunca
  «null») e pede revisão. «Copiar mensagem para o Inovar» confirma a cópia; se
  o browser recusar, o texto fica selecionado para copiar à mão. Copiar não
  marca nada; editar não altera registos; nada é enviado ao Inovar.
- **«Marcar como registado no Inovar»**, com confirmação explícita: guarda quem,
  quando e que ocorrências abrangia; pode ser desfeito sem perder o histórico.
  «Por tratar» e «Registado no Inovar» distinguem-se em todas as listas. Se um
  registo for corrigido ou eliminado depois, a contagem muda e o detalhe diz o
  que mudou desde a marcação — sem afirmar que o Inovar foi corrigido.
- A página de registo da turma mostra os 10 registos mais recentes e um atalho
  para a consulta da turma; «Abrir» na consulta abre o registo em edição e
  «Voltar à consulta» regressa com filtros, página e caso aberto.
- **«Faltas de presença», quarto acesso direto**, lido da assiduidade das
  aulas — nenhum registo é duplicado. Conta uma falta por aula em que o aluno
  ficou com falta, só depois de a assiduidade da aula ser lançada e só numa
  aula que conta (dada, com assiduidade aplicável): a assiduidade por lançar
  não é falta, um atraso não é falta, e uma correção ou anulação na aula
  reflete-se logo. A data é a da aula. O detalhe diz faltas e dias à parte
  («5 faltas em 3 dias»), lista cada aula com data, hora e número, abre a aula
  e volta à consulta, e diz quantas aulas dadas estão ainda sem assiduidade. A
  aplicação não distingue faltas justificadas de injustificadas, e o ecrã
  di-lo. **Sem alerta à 3.ª e sem mensagem para o Inovar** para as faltas de
  presença (decisão de 2026-10-13).
- **O acompanhamento vai no backup (formato v15) e na exportação de dados.**
  O backup leva os casos (com o alerta que tiveram) e todas as marcações
  «Registado no Inovar», as desfeitas incluídas, ligados por ULID e nunca por
  números internos; o `Exportacao-Lapispro.xlsx` ganha a folha
  «Acompanhamento», com o estado legível de cada caso, e uma linha no «Resumo».
  No restauro: reimportar não duplica; o destino nunca é sobrescrito (um
  alerta diferente ou uma marcação desfeita depois da exportação é um
  conflito na pré-visualização); nunca ficam duas marcações em vigor no mesmo
  caso; um registo eliminado não é recriado, e a marcação que o abrangia
  entra como incompleta — a pré-visualização mostra-o em «Restauro
  incompleto», o resumo conta-a e o caso na consulta diz quantas ocorrências
  não foram recuperadas; referências em falta aparecem em «Pontos a rever»; a
  autoria só é reposta na conta de quem a fez (noutra conta fica «autor não
  associado no restauro», nunca quem importa). **Um restauro nunca cria
  alertas nem envia avisos.** Um backup antigo (≤ v14) restaura-se como
  antes e não toca no acompanhamento do destino.
- Novo artigo de ajuda «Consultar registos e acompanhar TPC, atrasos e
  faltas».

### Alterado

- **O aviso de acumulação da 0.125.0 foi substituído** (decisão do dono do
  produto, 2026-10-12). Era um toast ao gravar, só para atrasos e faltas de
  material, que contava o ano letivo inteiro da turma e se repetia aos 3, 6,
  9…; nem a grelha de TPC nem a importação o disparavam, e regravar o 3.º
  registo voltava a mostrá-lo. Agora há uma só contagem por aluno, turma,
  tipo e período — com TPC não realizados —, um alerta persistente e sem
  ciclos aos 6 e 9. **Consequências:** 2 ocorrências num período + 1 no
  seguinte já não alertam; a contagem recomeça em cada período; um ano letivo
  sem períodos configurados, ou um registo fora deles, não alerta — e a
  aplicação diz «Para receber alertas de acumulação, configure os períodos de
  avaliação e confirme as respetivas datas.» A consulta por datas continua.
- Os casos que já tinham três ou mais ocorrências antes desta versão não geram
  notificações: aparecem nas listas como «Por tratar», com a indicação
  «anterior aos alertas». Nenhum registo existente foi alterado.

- **«Alunos» nos acessos diretos conta alunos distintos** pela ficha do aluno
  na aplicação, nunca pelo nome. Quando há mais casos do que alunos (o mesmo
  aluno numa turma de apoio e noutra turma), o cartão diz também os casos, e
  cada caso tem a sua linha e o seu alerta, com a indicação «também noutra
  turma». Dois alunos com o mesmo nome em turmas diferentes são dois alunos:
  adicionar um aluno a uma turma normal cria sempre uma ficha nova.

### Corrigido

- **A data proposta no formulário de registo** era o dia UTC: entre as 00:00 e
  a 01:00 de Lisboa, no verão, propunha o dia anterior. Passa a ser o dia no
  fuso da aplicação (Europe/Lisbon), no verão e no inverno; uma data
  escolhida pelo professor mantém-se e decide o período.
- **Restaurar o próprio backup depois de eliminar um registo pedagógico** que
  ele contém fazia falhar a importação inteira (issue #61, parte confirmada).
  Agora essa linha é um conflito — «foi eliminado no destino depois da
  exportação e não é reposto» — e o resto do restauro segue. As suspeitas da
  issue sobre estratégias, elementos de avaliação e perfis continuam por
  reproduzir.
- **Um registo pedagógico restaurado para uma turma que já existia** perdia o
  aluno sem aviso e ficava como registo da turma inteira. Passa a manter o
  aluno.
- **Um restauro recusava os registos sem descrição** que o formulário aceita:
  todos os TPC gravados na grelha de TPC, e as participações e ocorrências
  disciplinares sem descrição, apareciam em «Pontos a rever» como «Campos
  obrigatórios em falta ou inválidos» e não voltavam. Passam a ser
  restaurados; o formulário e o restauro leem a mesma regra
  (`EvidenceKind::allowsEmptyDescription()`).

### Segurança

- Todas as leituras (resumos, listas, detalhe, alertas) ficam nas turmas que a
  pessoa leciona; o responsável da organização continua sem ver turmas de
  colegas. Uma turma, um período ou um aluno fora desse âmbito dá 404.
- «Marcar como registado no Inovar» e «Desfazer» exigem poder escrever na turma
  e são recusados numa sessão de apoio técnico (que pode consultar). As regras
  existentes das sessões de apoio para os registos mantêm-se.
- Auditoria `record_followup.confirmed` / `record_followup.unconfirmed`, só com
  identificadores, nunca nomes.

### Interno

- Tabelas `record_followup_cases` (uma linha por chave turma × inscrição ×
  período × categoria, `UNIQUE`, com `alerted_at`/`alerted_count`; a contagem
  nunca é guardada) e `record_followup_confirmations`; índice
  `evidence_followup_idx (organization_id, class_id, kind, occurred_at)`.
  Migração aditiva `2026_11_19_000100`, sem backfill, reversível. Os casos
  bloqueiam a eliminação definitiva da turma, da inscrição e do período, como
  os registos (`SchoolClassHistory`, `EnrollmentHistory`,
  `AcademicYearService`).
- `RecordFollowupCounter` é a única contagem (resumos, listas, detalhe,
  alertas, mensagem). Data pedagógica = `occurred_at`, dias inteiros; numa
  sobreposição de períodos cada data conta só no primeiro por sequência (a
  convenção do calendário), e o ecrã avisa. `RecordFollowupAlerts` lê a
  contagem antes e depois da escrita na mesma transação, com a turma
  bloqueada; o alerta entra por `insertOrIgnore` contra a chave única.
- `DetectEvidenceAccumulationWarnings` removido. A página de registo da turma
  deixou de filtrar (os filtros estão na consulta).
- Backup **schema v15** (`BackupSchemaCompatibility::CURRENT = 15`; a v14
  passa a `LegacyCompatible`): `ValidateRecordFollowupRows` (lista branca),
  `BuildRecordFollowupPlan` (classificação a cada pré-visualização e
  confirmação), `WriteRecordFollowups` (só linhas `new`, na transação do
  restauro, depois dos registos) e `RecordFollowupExport`. Coluna
  `record_followup_confirmations.restored_at` na migração da versão (ainda
  não instalada em lado nenhum). O dump diário integral da base já leva as
  duas tabelas. Regras em `docs/backup-schema.md`.
- `Lesson::whereAttendanceCounts` passa a ser a única regra de «a assiduidade
  desta aula conta», partilhada pela Evolução do aluno, pelo resumo da turma e
  pelas faltas de presença (`ConsolidatedAbsences`).
- Validado com a 0.163.0 (PR #64): a gravação que levanta o alerta continua a
  ser uma só ação nas métricas, o alerta não é um evento, e os alertas
  funcionam com a recolha desligada, com o opt-out e numa sessão de apoio
  técnico (que não deixa rasto nem marca nada).

### Conhecido, fora desta versão

- O possível problema de «Aperfeiçoar redação» na descrição de uma ocorrência
  disciplinar fica registado como **suspeita não reproduzida**; não é tratado
  aqui.

## [0.163.0] — 2026-10-12

### Adicionado

- **Backoffice: «Utilização e acompanhamento» (`/admin/usage`).** Painel
  interno para perceber a adoção do Lapispro — quem o usa, com que
  regularidade, que funcionalidades usa e onde encontra dificuldades — e para
  encontrar quem possa beneficiar de apoio. **Não avalia professores.**
  Definições, dados recolhidos, conservação e ponderação em
  `docs/usage-insights.md`.
- **Visão geral:** utilizadores ativos nos últimos 7 e 30 dias e no período,
  novas contas, primeiro registo útil («1 de 5», com o denominador e as contas
  anteriores à recolha fora dele), evolução semanal (segunda a domingo, gráfico
  e tabela) e mensal, utilização por funcionalidade (ações e elementos afetados
  em colunas separadas, falhas técnicas), sinais de acompanhamento e regresso
  nas semanas seguintes à adesão. Filtros: últimos 7/30/90 dias ou intervalo
  personalizado, plano, organização e segmento.
- **Acompanhamento:** lista pesquisável e paginada (adesão, plano, última
  atividade observada, dias ativos de N observados, ações, funcionalidades,
  sinais, estado descritivo) e, por pessoa, um resumo semanal e por
  funcionalidade — só contagens, sem conteúdos nem histórico de cliques.
- **Ranking de utilização:** por dias ativos (inicial), ações concluídas,
  semanas com atividade ou funcionalidades utilizadas (indicador
  complementar), sempre separados, sem pontuação composta. Empates partilham a
  posição; contas recentes aparecem com «observação parcial (N de M dias)» e
  filtram-se por antiguidade. «Compara a regularidade e as ações concluídas na
  aplicação. Não avalia a qualidade do trabalho pedagógico.»
- **Sinais de acompanhamento**, configuráveis em `config/usage.php`: conta sem
  turma há 7 dias; turma disponível há 7 dias sem primeiro registo útil;
  atividade em 2 das 4 semanas anteriores e nenhuma nos últimos 14 dias; 3
  falhas técnicas em 7 dias. Cada um diz o motivo e a janela; não há sinal com
  recolha insuficiente (conta-se à parte); interrupções letivas, feriados e
  dias não letivos registados não contam para os prazos. Se a agregação parar
  (mais de 60 minutos), os que dependem da atividade ficam por avaliar e o
  painel avisa. Ficam só no painel — nada é enviado automaticamente.
- **Recolha mínima** em `usage_events`, com catálogo fechado
  (`UsageEventType`): dia, funcionalidade, tipo de evento, resultado ou código
  técnico de lista fechada e, nas operações em lote, o número de elementos
  afetados. Sem texto livre, sem JSON, sem alunos, sem URLs, sem mensagens de
  erro, sem IP nem navegador, sem serviços externos. Consultas deliberadas
  (uma por funcionalidade e dia; nunca recarregamentos parciais,
  pré-carregamentos ou pedidos automáticos) e ações concluídas (só depois do
  commit, nunca gravações sem alteração; uma importação de 100 alunos é 1 ação
  com 100 elementos). **Uma ação por pessoa, organização, registo e dia, seja
  criação ou edição**: criar um relatório e editá-lo três vezes no mesmo dia é
  uma ação, e registos diferentes com o mesmo id nunca se fundem (o tipo de
  registo vem do catálogo, `UsageEventType::record()`). A identidade é uma chave
  única, por isso dois pedidos em paralelo gravam uma linha, e os agregados e o
  ranking contam pela mesma definição. As ações são contagens deduplicadas, não
  o registo de todas as operações. Acesso técnico do suporte, tarefas agendadas
  e jobs nunca são registados, nem nada a partir de um pedido de encerramento da
  conta. Uma falha na recolha nunca impede a gravação do trabalho do professor.
- **Edições reais contam:** relatórios (dados, secções, ordem, regenerar,
  restaurar), estratégias e medidas (edição e estado), instrumentos (cabeçalho,
  grupos e itens) e acontecimentos — só quando alguma coisa mudou, e na mesma
  ação que a criação se for no mesmo dia. As impressões digitais que o decidem
  são calculadas em memória e nunca guardadas.
- **Lotes discriminados:** criados, alterados e inalterados guardados à parte
  (`items_created`, `items_changed`, `items_unchanged`). Uma reimportação da
  lista de alunos é uma ação com os alunos criados mais os alterados; as linhas
  iguais contam à parte e uma reimportação só com linhas iguais não conta.
- **Classificação própria das organizações para as métricas**
  (`usage_classification`: Por classificar · Utilização real · Teste e
  demonstração · Interna), decidida por uma pessoa na ficha da conta ou com
  `lapis:usage-classify`, auditada na plataforma. Todas nascem «Por
  classificar»: nada é inferido da atividade, do nome, do plano nem da marca
  comercial «conta de teste», que o painel deixa de ler.
- Agregação diária a cada 15 minutos (`usage:aggregate`) — o painel diz até
  quando os dados estão atualizados e nunca lê dados pedagógicos ao abrir;
  cobertura da recolha registada (`usage_collection_periods`): antes do início
  da recolha os períodos aparecem «sem recolha», nunca como zeros, e semanas e
  meses parciais ou em curso estão assinalados.

### Segurança

- O painel exige **duas** coisas: ser administrador da plataforma **e** ter a
  autorização própria `can_view_usage_insights`, que não é concedida por
  omissão (`php artisan lapis:grant-usage-insights <email>`; depois, na ficha
  da conta, por quem já a tem, com auditoria de plataforma). Verificada no
  servidor em todas as rotas; revogar o administrador revoga-a também. Nunca é
  mostrada a colegas nem a responsáveis de organizações.
- **Ligar e desligar a recolha é uma autorização separada**
  (`can_control_usage_collection`, só com o estatuto de administrador, não
  concedida por omissão): consultar o painel não chega. Verificada no comando e
  na própria ação, lida da base; primeira concessão no servidor
  (`lapis:grant-usage-insights <email> --collection-control`), depois na ficha da
  conta só por quem já a tem e nunca a si próprio; concessão, revogação e cada
  `start`/`stop` auditados; revogar o administrador retira-a.
- Quatro segmentos disjuntos: **Utilização real** (inicial), Teste e
  demonstração, Interna (inclui sempre o pessoal interno) e Por classificar.
  Até alguém classificar as organizações de produção, a utilização real está
  vazia e o painel diz quantas estão por classificar.

### Privacidade

- **A recolha nasce DESLIGADA e só se liga explicitamente:** `php artisan
  lapis:usage-collection start|stop --operator=<email>` (e `status`), com
  auditoria de plataforma. A única fonte de verdade é haver um período aberto
  em `usage_collection_periods` — não há chave de configuração. O período abre
  e fecha no instante da transição (não no primeiro evento, nem na agregação
  seguinte); repetir não duplica; religar deixa o intervalo como «sem
  recolha». Desligar bloqueia logo: a escrita de cada evento, depois do commit,
  confirma no mesmo comando SQL que a recolha continua ligada. Efeito imediato
  em todos os processos, sem caches a refazer.
- **A Política de Privacidade só muda na ativação:** até lá fica como está
  (2026-09-15); a partir do instante do primeiro `start` ganha a secção
  «Métricas de utilização do serviço» (o que é e não é registado, sinais,
  ranking interno, quem vê, interesse legítimo ponderado, direito de oposição,
  prazos) e esse instante passa a ser a versão em vigor — o aviso não bloqueante
  reaparece nesse momento, com o aviso de oposição. Desligar não retira a
  secção. Termos e Acordo de Tratamento de Dados inalterados.
- **«Não registar a minha utilização»** nas definições da conta: pára a
  recolha e elimina de imediato eventos, agregados e primeiros passos, sem tocar
  em dados pedagógicos nem no acesso; nenhum pedido em curso nem agregação
  posterior os reconstitui; quem se opôs sai de todos os números do painel e
  nunca aparece inativo. Voltar a aceitar recomeça a recolha nesse instante, sem
  histórico, com cobertura própria. `lapis:usage-opt-out` continua para pedidos
  por escrito.
- **O pedido de encerramento da conta elimina as métricas de imediato** (não no
  dia 60); cancelar não as recupera.
- **Conservação com limite efetivo (proposta, configurável):** eventos
  detalhados 35 dias, agregados ou não — `usage:prune` passa a correr de hora a
  hora, por isso nenhum evento vive mais de 35 dias e uma hora; agregados por
  pessoa 180 dias. Se a agregação parar mais do que o prazo, os dias que expiram
  por agregar ficam como dias sem dados (só o dia e o motivo), mostrados «sem
  recolha» e nunca usados por sinais; não há reconstituição.
- **Primeiros passos com data limitada:** a data de cada primeiro passo guarda-se
  180 dias (o prazo dos agregados); depois sai e fica só o estado «Atingido —
  data já não conservada», enquanto a conta existir. Nenhum evento posterior nem
  dado pedagógico volta a datá-lo; a data ter saído nunca gera um sinal de falta
  de utilização; os cálculos que precisam de datas leem os agregados. A limpeza
  corre também com a recolha desligada; a oposição e o pedido de encerramento
  apagam data e estado.
- As decisões que faltam (classificação de cada organização de produção, prazos
  e aviso depois da validação jurídica, a primeira concessão do controlo da
  recolha, a data do `start`) e as perguntas para validação jurídica — **não
  concluída** — estão em `docs/usage-insights-decisions.md`, com as fontes
  oficiais consultadas.

### Corrigido

- **Backoffice num telemóvel:** a barra lateral fixa de 240px deixava 135px para
  a página a 375px. Abaixo de `md` passa a barra no topo com navegação
  deslizante; no desktop nada muda.
- A tabela acessível dos gráficos (Estatística da turma, Evolução do aluno e o
  novo painel) alargava a página num telemóvel; deixa de o fazer.

## [0.162.0] — 2026-10-11

### Adicionado

- **Aulas e Sumários: «Pesquisar nos sumários…».** Uma palavra ou uma
  expressão é procurada no texto completo dos sumários de **todo o ano letivo
  selecionado** — e não só na semana à vista —, no servidor
  (`GET lessons/search`). Os resultados aparecem no lugar do calendário,
  mais recentes primeiro, com a turma (e a disciplina, quando é preciso
  distinguir), o grupo, a data, o número da lição, o estado e o sumário
  completo com as ocorrências destacadas. O número de aulas encontradas e o
  número de ocorrências da expressão são ditos à parte; 20 aulas por página.
- Maiúsculas, acentos e quebras de linha não contam («fracoes» encontra
  «Frações»); uma expressão com várias palavras é procurada por essa ordem.
  Só o texto do sumário é pesquisado — nunca as notas privadas, os recursos
  ou o TPC. `%`, `_` e HTML são procurados e mostrados como texto.
- Filtros da pesquisa: turmas (por omissão, as que o calendário mostrava),
  estado — «Lecionadas» (por omissão na primeira utilização), «Preparadas» ou
  «Ambas», com a escolha lembrada neste browser — e, em «Mais filtros», o
  período e as aulas com professor ausente ou turma noutras atividades. O
  âmbito está sempre escrito por cima dos resultados («Ano letivo 2026/2027 ·
  Todas as turmas · Aulas lecionadas»).
- Uma aula preparada diz o que estava previsto, não o que foi dado: o estado
  está em cada cartão, e com as preparadas incluídas a página di-lo. Sem
  resultados, diz-se que não há sumários com aqueles critérios — nunca que o
  conteúdo não foi lecionado.
- «Voltar ao calendário» (ou limpar o campo) repõe a semana, a vista e os
  filtros de antes da pesquisa; a semana nunca muda por causa de um
  resultado. Abrir uma aula e usar «Voltar aos resultados da pesquisa» repõe
  a expressão, os filtros e a página de resultados.
- Novo artigo de ajuda «Pesquisar nos sumários».

### Segurança

- Os últimos resultados da pesquisa, guardados na sessão do browser para o
  regresso de uma aula, ficam associados ao utilizador, à organização e ao ano
  letivo, e são apagados ao terminar a sessão. A pesquisa tem limite de
  pedidos por minuto.

### Alterado

- **A página «Aulas e Sumários» arrumada por função.** Cabeçalho com o título,
  o ano letivo, «Inserir aula» (ação principal, também no telemóvel) e
  «Mais ações» (Selecionar aulas, Marcar aulas como lecionadas…, Atualizar
  aulas desta semana, Sequências de aulas e sumários completos ou
  compactos); depois a consulta (Semana / Por turma / Horário e a pesquisa),
  os filtros, a navegação entre semanas junto do calendário — com a semana e
  os factos dela — e o conteúdo.
- «Selecionar aulas» passou para «Mais ações». A barra da seleção diz quantas
  aulas estão selecionadas e quais se podem selecionar, e tem «Marcar como
  lecionadas», «Limpar seleção» e «Sair da seleção» (também com Escape).

## [0.161.1] — 2026-10-10

### Alterado

- **Caderno da turma: sai a indicação de privacidade** (o cadeado e a frase
  «Privado — acessível ao suporte durante o apoio técnico.»), na página do
  caderno e no cartão da turma. Tudo no caderno é privado, por isso não é
  preciso dizê-lo; o acesso do suporte é o de toda a conta e não uma
  particularidade do caderno.
- O comportamento não muda: o suporte técnico continua a poder ler o caderno
  durante um apoio pedido e nunca o pode alterar, e os testes que o provam
  mantêm-se.

## [0.161.0] — 2026-10-10

Caderno da turma: um espaço privado de cada professor para observações e
informações gerais sobre a turma enquanto grupo, sem obrigar a associar o
registo a um aluno.

### Adicionado

- **«Caderno da turma»**, na página de cada turma, logo a seguir à
  caracterização pedagógica — sem entrada nova no menu principal. O cartão diz
  quantos registos tens e abre o caderno da turma.
- **Registos simples**: texto obrigatório, com parágrafos, e título opcional.
  Data de criação e autor são preenchidos automaticamente; a data da última
  alteração aparece quando o registo foi editado. Sem aluno, categoria ou
  domínio a preencher.
- **Fixar no topo**: os registos fixados aparecem primeiro; os restantes, do
  mais recente para o mais antigo. A ordem usa sempre a data de criação —
  editar um registo antigo não o transforma num registo novo, e fixar não conta
  como edição.
- **Pesquisa** no título e no conteúdo, limitada ao teu caderno naquela turma,
  e paginação de 20 registos.
- **Estado da gravação visível.** Se a gravação falhar (ligação ou servidor), o
  texto escrito fica no formulário e basta voltar a carregar em «Guardar».
  Cancelar não grava; com alterações por guardar, a aplicação pergunta antes de
  as descartar ou de sair da página. Se o registo tiver sido alterado noutro
  separador, a gravação é recusada sem perder o que escreveste.
- **Eliminar pede confirmação** e segue a política dos restantes registos
  pedagógicos: o registo sai do caderno (eliminação lógica).

### Privacidade

- **Privado — acessível ao suporte durante o apoio técnico.** Cada registo
  pertence ao professor que o criou e à turma (e, por ela, ao ano letivo).
  Outros professores da mesma turma não o consultam, pesquisam, alteram nem
  eliminam — nem por acesso direto ao endereço, que responde como se o
  registo não existisse. Alunos e
  encarregados de educação não têm acesso. Tudo isto é verificado no servidor,
  em todas as operações, além do isolamento entre organizações e das regras de
  acesso à turma.
- O caderno **não gera eventos na auditoria da organização**, para que a
  existência e o ritmo dos registos privados não fiquem visíveis ao
  responsável da organização; a rastreabilidade fica no próprio registo.
- **Suporte técnico: lê, nunca altera.** Durante um apoio pedido, o suporte
  consulta o caderno como o professor o vê (lista, pesquisa, paginação); criar,
  editar, fixar, desafixar e eliminar são recusados no servidor, e a
  exportação e a importação de dados também recusam a sessão de suporte. O
  ecrã diz «Privado — acessível ao suporte durante o apoio técnico.»

### Arquivo e ano letivo

- Uma turma arquivada mantém o caderno disponível para o autor. Nada é copiado
  para outra turma nem para outro ano letivo.
- Um caderno com registos impede a eliminação definitiva da turma (como os
  restantes dados pedagógicos), em vez de os apagar em cascata.

### Backup e restauro (schema v14)

- **O caderno entra na exportação de dados** — no `backup-lapis.json` (nova
  versão do formato, 14) e numa folha «Caderno da turma» do Excel, com uma
  linha no «Resumo». Sai só o caderno de quem exporta, nas turmas que ensina:
  um colega da mesma turma, o responsável da organização ou outra organização
  nunca obtêm o caderno de outro professor por esta via. Registos eliminados
  não saem.
- **Restauro só na conta do autor.** Ao contrário do resto do backup, um
  registo escrito por outra conta não é restaurado (nem sem autor, nem
  atribuído a quem importa); a pré-visualização diz porquê sem mostrar o
  título, o texto ou o email do autor. Preservam-se a turma (e o ano letivo),
  o título opcional, os parágrafos, a fixação e as datas de criação,
  alteração e edição.
- **Um registo eliminado no destino nunca reaparece** num restauro: fica em
  conflito, sem ser reposto nem duplicado. Um registo alterado no destino
  depois da exportação também fica em conflito e nunca é sobrescrito.
  Reimportar o mesmo backup não cria duplicados, mesmo numa clonagem para
  outra organização.
- **Backups anteriores (v2 a v13) continuam a ser lidos** e simplesmente não
  trazem caderno: nada é criado nem apagado no destino.
- As cópias integrais diárias da base de dados (`backup-database.sh`) já
  incluíam a tabela nova sem alteração ao script — confirmado com o próprio
  script em MySQL 8.0.43 e restauro comparado linha a linha.

### Técnico

- Tabela `class_notebook_entries` (migração aditiva
  `2026_11_17_000100_create_class_notebook_entries_table`; não altera nenhum
  registo existente). Validada em MySQL 8.0.43: migração, rollback e
  reaplicação.
- `BackupSchemaCompatibility::CURRENT = 14`: coleção `class_notebook_entries`
  (`ValidateBackupPayload`, `BuildClassNotebookEntriesPlan`,
  `WriteClassNotebookEntries`). Testes de portabilidade com exportação e
  restauro reais, validados também em MySQL 8.0.43.
- Desenho em `docs/superpowers/specs/2026-10-09-class-notebook-design.md`.
- Teste-bomba de relógio corrigido (sem alteração ao produto):
  `ProTrialLifecycleTest::trial_duration_survives_a_europe_lisbon_dst_transition…`
  congelava o relógio em 2026-10-10 09:00 depois de criar a conta, e a partir
  dessa manhã a subscrição Base ainda «não tinha começado» no instante
  congelado. Falhava também no `main`; o relógio passa a ser fixado antes.

## [0.160.0] — 2026-10-08

Quatro correções em Aulas e Sumários: aplicar uma sequência sem perder nem
deslocar aulas, o contexto certo ao preparar uma aula, o sumário que nunca volta
ao texto antigo depois de guardado, e «Aulas de hoje» a abrir no dia certo. O
âmbito é o comportamento daqui para a frente: as aulas que já ficaram
desorganizadas não são reorganizadas por esta versão.

### Corrigido

- **Aplicar uma sequência já não faz desaparecer a primeira aula.** A sequência
  emparelhava o elemento *n* com a *n*-ésima aula futura: uma aula já preparada
  (por exemplo, no dia seguinte) «consumia» o primeiro elemento sem o receber, e
  os restantes ficavam deslocados. Agora uma aula preparada que se preserva é
  saltada **sem consumir** nenhum elemento — a sequência continua até encontrar
  um horário livre, por ordem e sem perder nem repetir elementos.
- **Ao aplicar, pergunta-se «A partir de que data pretende aplicar esta
  sequência?».** As aulas anteriores a essa data e as aulas já lecionadas (ou
  fechadas por ausência do professor ou atividade da turma) nunca são alteradas.
  A sequência segue o horário e o calendário letivo da turma (feriados,
  interrupções, aulas eliminadas), incluindo semanas que ainda não tinham sido
  abertas, e respeita o público: turma inteira ou um grupo (T1, T2).
- **Pré-visualização antes de confirmar**, com data, hora, lição e conteúdo de
  cada aula, e o que acontece a cada uma: «Nova», «Atualizada», «Sem
  alterações», «Preservada — já preparada», «Substituir», «… — não é
  alterada». Cada aula já preparada pode ser preservada (por omissão) ou
  substituída, e substituir exige uma confirmação explícita. Cancelar não grava
  nada; uma falha a meio não deixa a sequência aplicada pela metade; se as aulas
  mudarem entre a pré-visualização e a confirmação, a aplicação é recusada e a
  pré-visualização é refeita.
- **Editar uma sequência é diferente de a aplicar.** Guardar a sequência nunca
  altera aulas; depois de guardar uma sequência já aplicada, a aplicação mostra
  onde está aplicada e oferece «Aplicar alterações ao calendário». A
  reaplicação reconhece as aulas que vieram da sequência: atualiza só o que
  mudou, mantém o que o professor editou à mão e retira o conteúdo que ficaria
  duplicado — sem duplicações nem deslocações.
- **Preparar uma aula mostra também as aulas já preparadas.** O painel «Antes
  desta aula» (na página da aula e, em versão compacta, no editor do cartão)
  junta as aulas anteriores lecionadas e as preparadas ainda por lecionar, da
  mesma turma e do mesmo grupo, por data e hora, com o estado de cada uma
  («Lecionada» / «Preparada — por lecionar»). A própria aula e as posteriores
  nunca entram; as mais recentes nunca ficam escondidas pelo limite.
  «Basear no sumário anterior» passa a dizer de que aula vem o texto e em que
  estado está. Na vista Por turma, o bloco anterior diz a que data se refere.
- **O sumário guardado aparece logo em todas as vistas.** Voltar à semana (pelo
  botão «Voltar às aulas da semana» ou pelo «Atrás» do browser) mostrava o texto
  antigo até à navegação seguinte. Uma gravação confirmada passa a prevalecer
  sobre qualquer resposta mais antiga, e a semana revalida-se ao regressar. Na
  página da aula, uma falha do servidor ou da ligação mostra uma mensagem clara
  e mantém o texto escrito para nova tentativa.
- **«Aulas de hoje» abre no dia de hoje** — e não no primeiro dia da semana. Sem
  aulas hoje, abre no próximo dia com aulas, mesmo na semana seguinte,
  respeitando os filtros e o fuso horário da aplicação; sem próximas aulas no
  calendário do ano, diz isso claramente.

### Técnico

- Migração aditiva e reversível `2026_11_16_000100`: `lesson_summaries` ganha
  `lesson_sequence_id`, `lesson_sequence_item_id` (FKs `nullOnDelete`) e
  `sequence_content_hash`. Sem backfill. Não viaja no backup.
- Novas rotas: `POST lessons/sequences/{sequence}/preview`,
  `GET lessons/{lesson}/preparation-context`, `GET lessons/next-day` (todas só
  leitura).
- Testes de numeração T1/T2 com relógio fixo: a 08/10 o `created_at` dos tempos
  passou por cima das datas fixas e 12 testes ficaram vermelhos sem regressão.

## [0.159.0] — 2026-10-04

Projetar o sumário na sala. Cada aula de Aulas e Sumários — na Semana, na vista
Por turma (também nos últimos sumários anteriores) e no Horário — tem
«Projetar sumário», que abre uma apresentação ampla, só de leitura, com o que é
dos alunos e mais nada.

### Adicionado

- **«Projetar sumário»** nos cartões da Semana e da vista Por turma, nos últimos
  sumários anteriores da vista Por turma, nas aulas do Horário (grelha e lista
  do telemóvel) e no editor do cartão («Projetar», para mostrar o texto que se
  está a escrever). No Horário, as três ligações de cada aula passam a ter
  24px de altura mínima (WCAG 2.2, 2.5.8): empilhadas num bloco estreito, já
  não chegava a exceção do espaçamento.
- **A apresentação** ocupa o ecrã: turma, disciplina e grupo como contexto
  («8.º B · Físico-Química · Grupo T1»), «Lição N» com a numeração existente
  (T1 e T2 da mesma divisão com o mesmo número; uma aula sem número fica sem
  número — nunca se inventa um), a data por extenso com o ano («Quinta-feira,
  1 de outubro de 2026») e o sumário completo, com os parágrafos e as quebras
  de linha do professor. Sem sumário: «Esta aula ainda não tem sumário.»
- **Letra grande e fluida**, proporcional à largura do ecrã, com A−/A+ (e as
  teclas − e +) entre 70% e 200%, lembrada no browser; texto e fundo com os
  tokens da casa (contraste ≥ 7:1 medido nos dois temas). O texto nunca é
  cortado: a área de leitura rola, é focável e responde às setas, PageDown e
  End; um endereço sem espaços parte-se em vez de alargar a página. No
  telemóvel ocupa a largura disponível, com controlos de 44px.
- **Ecrã inteiro** (quando o browser o permite) e **Fechar**. O Escape sai
  primeiro do ecrã inteiro e só o seguinte fecha; fechar em ecrã inteiro sai
  dele antes de desmontar. Clicar fora não fecha: um toque perdido na sala não
  tira o sumário do quadro.
- **Só leitura.** Abrir, ampliar, ecrã inteiro e fechar não fazem nenhum pedido
  ao servidor e não mexem na aula. Com o editor aberto e alterações por
  guardar, projeta-se o rascunho, marcado «Por guardar», sem o gravar; ao
  fechar, o rascunho continua no editor.
- **Voltar ao mesmo cartão.** Fechar ou Escape devolvem o foco ao botão que
  abriu, com a mesma semana, filtros, vista e posição: a projeção não é
  navegação e não toca no URL.
- **Só o que é dos alunos.** Os dados passam por uma única porta,
  `projectionFor()` (`lib/lessonProjection.ts`), que devolve uma lista branca
  de oito campos. Notas privadas, recursos, TPC, estado, assiduidade, nomes de
  alunos, acontecimentos do dia e resultado da aula nunca chegam à projeção.

### Corrigido

- Um sumário com um endereço muito longo, sem espaços, saía da largura do
  cartão no telemóvel: o `break-words` não deixa a coluna encolher abaixo da
  palavra mais longa. Os parágrafos do cartão e da projeção passam a
  `wrap-anywhere`.

### Testes

- `lib/lessonProjection.test.ts` (lista branca, data com ano, número, grupos,
  rascunho), `LessonProjection.test.ts` (conteúdo, letra, ecrã inteiro, Escape,
  fechar só depois de sair do ecrã inteiro, nada interno) e seis cenários novos
  em `pages/lessons/Index.test.ts` (abrir sem pedidos nem mudança de URL, foco
  devolvido, rascunho «Por guardar» sem gravar, Horário, últimos sumários
  anteriores, aula sem número).
- Sem migrations e sem alterações de backend: o deploy é só de código, e o
  rollback para a 0.158.0 também.

## [0.158.0] — 2026-10-04

Aulas e Sumários passa a ler-se sem abrir aula a aula. Três vistas sobre as
mesmas aulas — Semana, Por turma e Horário —, com os sumários completos por
omissão, a identidade de cada turma estável em toda a aplicação, e a edição
do sumário no próprio cartão, que grava só o sumário e recusa sobrescrever o
que entretanto se gravou noutra janela.

### Três vistas sobre as mesmas aulas

#### Adicionado

- **Semana.** As aulas por dia, em cartões largos com três zonas: à esquerda
  a hora, a turma e o âmbito; ao centro o sumário inteiro, numa coluna de
  leitura de 72 caracteres, com os parágrafos e as quebras de linha que o
  professor escreveu; à direita o estado, a assiduidade e o fecho rápido. As
  zonas reorganizam-se pela largura real do contentor (consultas
  `@container`), e no telemóvel ficam empilhadas em largura total.
- **«Texto completo / Compacto».** Uma escolha global: completo por omissão;
  compacto recorta cada sumário a duas linhas, com «Mostrar tudo» por cartão.
  Nunca há caixas com scroll interno.
- **Por turma.** A sequência de uma turma, lição a lição, com o último
  sumário ANTES do intervalo, do mesmo grupo e de mais nenhum (a regra de
  «Basear no sumário anterior»): com um grupo escolhido, o desse grupo vem à
  frente e sozinho; com todos, os anteriores de cada grupo ficam lado a lado
  num bloco que se recolhe. O intervalo alarga-se (2 semanas, 4 semanas, ano
  letivo) sem criar aulas: a vista só lê, e uma semana nunca aberta diz que
  não tem aulas registadas em vez de fingir.
- **Horário pelas horas reais.** Cada início e cada fim de aula da semana é
  uma fronteira, e as linhas são os troços entre elas: a mesma hora fica na
  mesma linha em todos os dias, e um troço sem aula em nenhum dia aparece
  como «Sem aulas no horário do professor». Aulas que se cruzam no mesmo dia
  ficam lado a lado, em pistas, e dizem por texto «Em simultâneo com …»; no
  telemóvel agrupam-se sob um cabeçalho horário comum, cada aula e cada
  grupo separados. Continua a não se inventar a grelha da escola: as linhas
  saem das aulas. Os filtros esbatem as aulas em vez de as tirar.
- **«Ver sumário completo»** no Horário leva ao cartão na vista Semana e
  deixa voltar ao horário («Voltar ao horário»), no mesmo sítio.
- **Navegação fixa e discreta**: uma barra de 44px com atalhos para os dias
  (ou para as semanas, num intervalo longo da vista por turma), que assinala o
  dia à vista e não tapa conteúdo.
- **Filtros no URL**: as turmas sempre à vista; estado, «Terminadas por
  confirmar» e sumário em «Mais filtros», recolhidos por omissão; qualquer
  filtro ativo aparece como pílula removível em «A mostrar X de Y».
- **Voltar ao mesmo sítio.** Vista, semana, filtros, densidade, turma, grupo
  e intervalo vivem no URL; «Voltar às aulas da semana» na página da aula
  regressa pelo histórico quando se veio da semana — mesma posição de
  leitura, foco no cartão de onde se saiu.

#### Alterado

- **A turma inteira deixa de estar implícita.** O âmbito diz-se sempre por
  extenso e com um contorno próprio: «Turma inteira» (contínuo), «Grupo T1»
  (tracejado, faixa listrada), «Turma de apoio» (duplo). A cor nunca é a
  única distinção.
- **Estado e identidade separados.** O estado é uma pílula redonda à direita
  (os tons de `statusTone`); a identidade é uma etiqueta quadrada à esquerda.
  O «✓ Sumário» ao lado de «Preparada» saiu: a presença do sumário vê-se no
  texto, e a falta diz o motivo («A aula já foi lecionada e ainda não tem
  registo do que foi dado», «O planeamento passou para a aula seguinte»,
  «Escrever o sumário prepara a aula»).
- **A semana mostra os acontecimentos do dia** do Calendário do professor em
  cada cartão (uma consulta para a semana inteira, só com o Calendário
  acessível), e o editor oferece «Adicionar ao sumário».
- Os botões «Inserir aula» e «Marcar lecionadas» aceitam uma classe de
  tamanho, para chegarem a 44px no telemóvel.

### Editar o sumário no cartão — só o sumário

#### Adicionado

- **`PATCH lessons/{lesson}/summary/content`**
  (`lessons.summary.content.update`). Aceita `content` e `summary_version`, e
  mais nada, e chama `SaveLessonSummary` só com o texto: as notas do
  professor, os recursos e o TPC ficam byte a byte como estavam. Herda tudo o
  resto: o bloqueio da aula, «Por preparar → Preparada», a revisão de uma
  aula lecionada (`reviewed_at`/`reviewed_by`), a auditoria
  (`lesson.prepared`, `lesson.summary_saved`, `lesson.summary_reviewed`), a
  autorização, a recusa durante a impersonação e em modo só de leitura.
- **Editor no cartão**, com Guardar, Cancelar, «Alterações por guardar»,
  contador de 16 000 caracteres, campo que cresce com o texto, Ctrl+Enter e
  Esc.
- **«Tens alterações por guardar»** (`useUnsavedChangesGuard`, partilhado com
  a página da aula): na navegação interna, um diálogo com «Continuar a
  editar», «Sair sem guardar» e «Guardar e continuar» — que só continua
  depois de a gravação ser aceite e, se falhar, fica onde estava com o texto
  intacto. Ao fechar ou recarregar, a proteção nativa do browser.

#### Corrigido

- **Gravações concorrentes já não se sobrescrevem em silêncio.** Duas janelas
  (ou o cartão e a página da aula) ganhavam por ordem de chegada. Agora cada
  gravação leva a versão que o ecrã leu (`lessons.summary_version`) e o
  servidor recusa-a, sob o mesmo bloqueio da aula e antes de escrever o que
  quer que seja, se entretanto alguém gravou. Vale para o `PATCH` novo, para
  o `PUT` da página da aula e para «Limpar sumário». Quem vê a recusa compara
  os dois textos lado a lado e escolhe: combinar no editor (a ação
  principal), continuar só com o seu, ou descartar o seu e ficar com o
  gravado. O rascunho nunca sai do editor sem decisão explícita, e a
  gravação seguinte volta a verificar a versão.
- **`RecordLessonOutcome` apagava o sumário sem eventos** (`summary()->delete()`
  do query builder). Passa a apagar pelo modelo, para a versão subir.

### Cor estável por professor e turma

#### Adicionado

- **`class_teachers.identity_tone`**: o tom de cada turma para cada professor,
  atribuído uma vez quando o professor passa a ter a turma
  (`ClassTeacher::creating`, `ClassIdentityTones::nextFor`: o menos usado
  entre as suas turmas ativas do mesmo ano letivo; em empate, a ordem da
  paleta) e nunca recalculado. Acrescentar, arquivar ou filtrar turmas não
  muda o de nenhuma; a posição numa lista não entra. Aulas e Sumários e o
  Horário do Professor leem o mesmo tom (`lib/turmaTones`).

### Migrations (duas, aditivas e reversíveis)

- `2026_11_15_000100_add_summary_version_to_lessons_table` — `lessons.summary_version`,
  inteiro sem sinal, por omissão 0. As aulas existentes começam em 0.
- `2026_11_15_000200_add_identity_tone_to_class_teachers_table` —
  `class_teachers.identity_tone`, texto anulável com CHECK pela paleta, e um
  preenchimento inicial determinístico (por professor e ano letivo, pela
  ordem de criação da ligação, a mesma regra do menos usado).

**Deploy e rollback.** As duas colunas são novas e têm valor por omissão (ou
são anuláveis): o código da 0.157.0 ignora-as, por isso um rollback só de
código é seguro sem desfazer as migrations. O código novo precisa delas —
migrar antes de servir. Sem alterações a backups nem a exportações: o tom é
apresentação por professor e é atribuído de novo quando uma turma importada
é ligada ao professor.

Verificado num MySQL 8.0.43 descartável (o motor de produção): `migrate:fresh`,
dados fictícios pelas ações da aplicação, `migrate:rollback --step=2` limpo,
`migrate` de novo com o preenchimento a dar os mesmos tons, as aulas intactas,
o CHECK a recusar um tom fora da paleta; e o código da 0.157.0 a ligar
professores, criar aulas, gravar e limpar sumários sobre o esquema novo. Uma
ligação professor–turma criada DURANTE um rollback de código fica sem tom
(`identity_tone` nulo): o ecrã mostra o tom de recurso, como antes desta
versão, até a ligação ser refeita.

## [0.157.0] — 2026-10-03

Release de pendências: oito correções, integradas e verificadas em conjunto.
A mais urgente é a da inserção de aulas — uma inserção em outubro era recusada
por «mudar» a numeração de setembro. As restantes fecham as issues #47 e #21,
o único defeito da #13, duas lacunas encontradas na verificação no browser
(Resultados e importador), o ensaio de recuperação dos backups e os testes de
garantias MySQL, que não conseguiam falhar.

> **Nota de versão.** As PRs desta release foram abertas em paralelo e cada uma
> trazia um número próprio (0.156.1 a 0.156.8), que ainda aparece nas
> mensagens dos seus commits. Nenhum desses números foi publicado: o que chega
> a produção é esta versão, e as entradas abaixo são essas oito, agrupadas.

### «Inserir aula» depois de uma ausência do professor (#55)

«Inserir aula na sequência» a partir de 6 de outubro foi recusada com «Esta
operação mudaria o número da aula de 16/09/2026, que já foi lecionada (Lição
3 → Lição 4). O histórico não é renumerado.» Uma inserção em outubro não tem
nada que mexer em setembro. Reproduzido com dados fictícios: basta haver,
antes de uma aula lecionada, uma aula registada como «Professor ausente». A
execução não mudava número nenhum — era a pré-visualização que se enganava
nas contas, e sem ela o botão «Inserir aula» fica desativado.

#### Corrigido

- **Uma ausência do professor deixou de contar como lição na
  pré-visualização da inserção.** Desde a 0.146.0, uma aula registada como
  «Professor ausente» não numera e fica fora da sequência
  (`LessonNumbering::sequence()`). A pré-visualização montava a turma
  hipotética com TODAS as aulas, ausências incluídas, e
  `previewHypotheticalSequence()` contava cada ausência como uma lição: todas
  as lecionadas depois dela «passavam» para o número seguinte, e a proteção do
  histórico recusava a operação inteira. A execução sempre usou a sequência
  certa, e por isso não mudava número nenhum; mas sem pré-visualização válida
  o diálogo não deixa confirmar. A população da numeração passa a ser decidida
  num só sítio: o serviço põe de fora as ausências, venha a lista de onde vier.
- **A proteção do histórico fica exatamente como estava.** Uma operação que
  mudasse de facto o número de uma aula lecionada continua recusada, na
  pré-visualização e na execução.
- **O diálogo já não mistura pré-visualizações de datas diferentes.** Mudar a
  data antes de a pré-visualização anterior responder deixava as duas a
  correr, e a mais antiga podia chegar depois: uma recusa de outra data
  aparecia ao lado do botão «Inserir aula» ativo — ou, ao contrário, uma
  pré-visualização de outra data ativava o botão. Só a última pedida conta.
  Encontrado na verificação no browser desta correção.

#### Interno

- `InsertLessonAfterTeacherAbsenceTest` reproduz o caso com dados fictícios
  (lecionadas em setembro com uma ausência pelo meio, inserção pedida para uma
  terça de outubro) e falha antes da correção com a mesma mensagem. Depois
  dela, confirma que tudo o que está antes da ocorrência de inserção mantém
  data, número, estado, resultado, sumário e assiduidade; que só a aula
  seguinte da mesma sequência se desloca; que a pré-visualização promete
  exatamente os números que a execução grava; o mesmo numa sequência de grupo
  (T1 com uma ausência, T2 intacta); e que o serviço ignora uma ausência que
  lhe seja passada. `InsertLessonDialog.test.ts` (novo) força as respostas a
  chegar fora de ordem, nos dois sentidos. Sem migrations; nenhum dado é
  alterado.

### Observações dos Resultados gravadas duas vezes seguidas (#49)

Encontrado na verificação no browser dos Resultados (dados fictícios, código
da 0.156.0): o professor grava as observações, continua a escrever no mesmo
separador e grava outra vez — e a segunda gravação era recusada com «As
observações foram alteradas noutra janela. Recarregue a página…». Não havia
outra janela. Seguir o conselho e recarregar deitava fora o que tinha acabado
de escrever.

#### Corrigido

- **Gravar as observações duas vezes seguidas no mesmo separador.** O
  formulário copiava a versão da nota (`lock_version`) uma única vez, ao abrir
  a página; o servidor incrementava-a a cada gravação e a página voltava com a
  nova, mas o formulário continuava a enviar a antiga. Passa a levar a versão
  nova no sucesso da própria gravação.
- **A deteção de conflitos continua igual.** A versão só é atualizada depois
  de uma gravação feita por esta janela; se outra janela gravar entretanto, o
  formulário continua com a versão que leu e o servidor recusa, como antes.

#### Interno

- Dois testes em `Results.test.ts`: a gravação seguinte leva a versão nova; uma
  versão que mudou sem esta janela ter gravado não é copiada. O primeiro falha
  sem a correção. Só frontend. Sem migrations.

### Recusas de linhas filhas na pré-visualização do importador (#51)

Ao importar um backup, a pré-visualização não mostrava as linhas filhas que o
validador tinha recusado. Uma pontuação, uma alocação de item a domínio, um
peso de domínio ou de período, uma pergunta ou resposta de autoavaliação, ou
uma aula cancelada com campos em falta ou inválidos desapareciam sem aviso: o
professor confirmava e perdia essas linhas sem saber.

#### Corrigido

- **«Pontos a rever» passa a listar as recusas das linhas filhas.** O plano
  de importação saltava estes domínios ao juntar as recusas guardadas desde a
  0.155.1; deixou de saltar, e cada recusa conta como inválida no domínio
  respetivo. Cada ponto mostra o nome do domínio em português (os domínios
  que não aparecem na tabela-resumo ganharam nome próprio, em vez de um traço)
  e a frase fixa do validador. **Nunca** o conteúdo da linha recusada:
  valores, textos, códigos de itens ou e-mails não são guardados nem
  mostrados.

#### Sem alterações

- O que se grava não muda: só as linhas `new` são escritas, o validador e o
  esquema do backup são os mesmos, e «Confirmar» continua a depender apenas
  de haver linhas novas.

Sem migrations.

### Auditoria do elemento criado pela importação de grelha (#52, issue #13)

#### Corrigido
- **Auditoria: o elemento de avaliação criado pela importação de grelha de correção passa a registar `instrument.created`.** O contrato de cobertura da 0.145.1 inclui os elementos de avaliação, mas só o formulário manual os registava; a importação criava o elemento e registava apenas `scores.recorded`, pelo que o histórico mostrava notas lançadas num elemento que nunca aparecia como criado. O evento é gravado dentro da mesma transação da importação (uma importação que falha não deixa rasto), com o mesmo nome, sujeito, autor e organização do caminho manual, e propriedades só com ids (`class_id`, `instrument_id`) e a origem `source = correction_import`. Nunca leva nomes de alunos, notas, texto de itens, título nem nome do ficheiro. Importar para um elemento já existente não regista criação. Resolve parcialmente a issue #13.

Sem migrations.

### «Reportar problema» no telemóvel (#50, issue #47)

O botão flutuante «Reportar problema» ficava por cima do conteúdo no
telemóvel. Numa aula, a 375 px de largura, tapava parte das notas do último
«Acontecimento do dia» e metade do seu botão «Já no sumário» / «Adicionar ao
sumário»: a página não deixava espaço por baixo, por isso qualquer controlo que
passasse no canto inferior direito ficava coberto, e o botão tinha só 32 px de
altura, abaixo dos 44 px que o desenho exige para toques.

#### Corrigido

- **Abaixo de `sm`, o fim de cada página rola para fora de baixo do botão.** O
  layout autenticado reserva agora, só em ecrãs pequenos, o espaço do botão
  (44 px), da sua margem e da área segura do dispositivo
  (`env(safe-area-inset-bottom)`). A reserva aplica-se em todas as larguras:
  no computador liberta a ligação «Novidades» do rodapé, que o botão cobria.
- **O botão passa a ser só um ícone nos ecrãs pequenos**, com 44 × 44 px, e a
  posição respeita a área segura. O nome acessível continua a ser «Reportar
  problema» (para leitores de ecrã e foco por teclado) e o texto volta a
  ver-se de `sm` para cima. O que o reporte faz — diálogo, captura, envio — não
  mudou.

Sem migrations.

### Painel «Não houve aula» com a paleta da casa (#54, issue #21)

Fecha a dívida que restava da revisão da 0.146.1 (#21). Dos três pontos
registados, dois já tinham sido resolvidos pela 0.147.0 (fecho rápido de
aulas): a elegibilidade do lote vive numa só função (`canQuickClose`, usada
pela seleção, pela caixa de cada aula e pelo botão do lote), e «Lecionado»
desapareceu — a app diz «Lecionada» em todo o lado, e `Index.test.ts` afirma
que a semana nunca mostra a forma masculina.

#### Corrigido

- **O painel «Não houve aula» usa a paleta da casa.** As cores da ausência do
  professor (âmbar) e das outras atividades letivas (violeta) estavam escritas
  à mão em `LessonOutcomePanel.vue`, numa segunda cópia da decisão que
  `statusTone.ts` já toma para o resto da app. Passa a pedir
  `statusToneClasses(outcome)`: os mesmos tons dos distintivos das aulas, com
  o contraste dos dois temas já verificado. O fundo fica um tom mais forte
  (100 em vez de 50), igual ao dos distintivos.

#### Interno

- Teste novo em `LessonOutcomePanel.test.ts`: cada resultado registado pinta-se
  com as classes de `qualitativeToneClasses` e sem tons 50/300 escritos à mão.
  Só frontend. Sem migrations.

### Backups, ensaio de recuperação e pacote de deploy (#53)

Um ensaio de recuperação a partir do backup diário, numa instalação
descartável fora do servidor, correu bem — e mostrou duas coisas que o
procedimento não dizia, e uma que o script de backup fazia mal. Fecha também
a causa do erro que o `tar` dava em todos os deploys.

#### Corrigido

- **Uma execução manual do backup num dia 1 já não gasta um lugar mensal.**
  `scripts/backup-database.sh` nomeava «monthly» TODAS as execuções do dia 1,
  e a retenção mensal conta ficheiros: a 2026-09-01 ficaram sete mensais do
  mesmo dia, e doze ficheiros deixavam de ser doze meses. Passa a ser mensal
  só o primeiro backup do dia 1; os seguintes são diários (30 dias). Os sete
  de setembro não são apagados nem renomeados — como são os mais antigos,
  saem pela ordem normal sem tirar cobertura a nenhum mês.

- **O `tar` do deploy deixa de sair com erro por causa de `.superpowers`.**
  Um relatório de agente de 2026-09-09 tinha sido versionado à força, apesar
  de `/.superpowers` estar no `.gitignore`, e por isso entrava em todos os
  pacotes; no servidor a pasta pertence a `lapis` com modo 750, e o `tar`,
  que corre como `lapis-deploy`, falhava ao criá-la — em todos os deploys
  desde a 0.146.3, com a aplicação toda escrita na mesma. O ficheiro sai do
  índice (continua no histórico). A partir do próximo pacote, um `tar` com
  erro volta a querer dizer alguma coisa.

#### Documentação

- `docs/deployment.md`, «Ensaio com a aplicação a arrancar sobre a cópia»: o
  ensaio de 2026-10-03 (restauro em MySQL 8.0.43 sem erros, dados idênticos
  byte a byte, estrutura idêntica a um `migrate` limpo da 0.156.0, aplicação a
  arrancar sem migrations pendentes) e o **bloqueio explícito** que qualquer
  ensaio passa a exigir: neutralizar na cópia o SMTP e a IA de
  `platform_settings` e apagar os jobs, ambiente com email em log e IA,
  GitHub, SSR e armazenamento externo desligados, nada de `queue:work` nem de
  `schedule:run`, e provar o bloqueio com um comando antes de servir. Mudar a
  `APP_KEY` não basta: com a chave real, `applyPlatformMailSettings()` impõe o
  SMTP de produção guardado na base por cima de `MAIL_MAILER=log`.
- **Plano de backups com o que o dump não traz:** os ficheiros de
  `storage/app/private` (fotografias de alunos, anexos do Suporte, logótipos),
  com um arquivo com checksum antes de cada deploy até haver cópia diária, e a
  `APP_KEY`, sem a qual os nomes e números de aluno cifrados são ilegíveis —
  uma cópia fora do servidor guardada pelo responsável, confirmada por
  impressão digital sem nunca mostrar a chave.
- «Risco residual»: o dump próprio do CloudPanel (03:15, 7 dias) e o seu
  backup remoto (04:15), cuja configuração não é legível pela conta de deploy
  — por isso continua por provar que exista cópia fora do servidor.

#### Interno

- Só script, documentação e um ficheiro fora do índice; a aplicação não muda.
  Sem migrations. O script corre da pasta da aplicação, por isso a correção
  da retenção só vale depois do deploy.

### Testes de garantias MySQL que não podiam falhar (#48)

Os testes que provam contra um MySQL real as garantias que o SQLite não sabe
dar — Suporte, lugares Fundador e vouchers — não conseguiam falhar. O helper
`assertRejected()` chamava `$this->fail()` dentro do mesmo `try` que apanhava
a recusa do MySQL com `catch (Throwable)`, e por isso apanhava também a
própria falha: uma escrita que o MySQL aceitasse passava por recusada. O CI
mostrava-o como «1 risky» desde a Central de Suporte, e só nesse teste, porque
era o único sem mais nenhuma asserção.

#### Corrigido

- **`assertRejected()` falha quando o MySQL aceita.** Passa a viver num só
  sítio (`Tests\Concerns\AssertsMysqlRejection`), em vez de três cópias, com
  o `fail()` fora do `try`. E só conta como recusa uma recusa do motor por uma
  restrição: integridade (SQLSTATE 23 — UNIQUE, chave estrangeira, NOT NULL),
  CHECK (erro 3819) ou valor fora do domínio da coluna em modo estrito
  (SQLSTATE 22). Uma coluna inexistente, um erro de sintaxe ou a ligação em
  baixo deixam de passar por «garantia provada».
- **Provado contra uma violação real.** Com a CHECK do estado e o UNIQUE da
  referência retirados do schema de rascunho, o helper antigo deixava passar
  `the_reference_and_each_notification_are_unique` e só apanhava a outra por
  acaso, numa contagem final; o novo falha os dois testes com «O MySQL aceitou
  o estado «closed»» e «O MySQL aceitou duas vezes a mesma referência».
- O helper mais estrito mostrou que `seat_number = -1` é recusado pelo tipo
  `UNSIGNED` da coluna (SQLSTATE 22003) antes de a CHECK do intervalo ser
  avaliada. Continua a ser uma recusa do motor, e o comentário diz porquê.
- A mensagem do lugar Fundador fora do intervalo dizia «MySQL aceitou» duas
  vezes.

#### Interno

- 15 testes, 62 asserções, verdes em MySQL 9.7.1 (o do CI) e em MySQL 8.0.43
  (o de produção); sem «risky». Só testes: nenhum código da aplicação mudou.
  Sem migrations.

### Ações do CI (#1, Dependabot)

- `actions/checkout` 7.0.0 → 7.0.1 e `actions/setup-node` 6.4.0 → 7.0.0, com os
  mesmos SHA fixados. O workflow só usa `node-version: '22'`, sem cache nem
  registo, por isso as mudanças da 7.0.0 (ESM, cache 5.1) não o afetam. O
  comentário ao lado do SHA do `setup-node` passa a dizer a versão certa.

## [0.156.0] — 2026-09-30

Um acontecimento marcado no Calendário para uma turma não chegava à aula
desse dia. Quem agendava uma reunião ou uma visita de estudo para o 7.º A
abria a lição dessa tarde e não via nada, e tinha de ir ao Calendário copiar
o texto à mão para o sumário. As duas coisas viviam lado a lado sem nunca se
cruzarem.

### Adicionado

- **«Acontecimentos do dia»** na página de cada aula (Aulas e Sumários): os
  acontecimentos do professor, ligados à MESMA turma — e por isso à mesma
  disciplina —, cujo intervalo de datas cobre o DIA LOCAL da aula, no fuso da
  organização (Europe/Lisbon por omissão). **Não é preciso sobreposição de
  horas**: um acontecimento das 14:10 às 15:00 aparece na lição das 15:10.
  Cada um mostra o título, o tipo, o horário («Todo o dia» quando não tem
  hora) e as notas.
- **«Adicionar ao sumário»**, por acontecimento, acrescenta uma linha no fim
  do sumário (o título e, havendo notas, « — » e as notas) sem apagar o que
  lá está. **Não grava**: o sumário fica por guardar até o professor carregar
  em «Guardar», com o aviso de alterações por guardar de sempre. O botão passa
  a «Já no sumário» quando essa linha já lá está, e desativa-se, com
  explicação, se o sumário passasse dos 16 000 caracteres — nunca corta texto.
  No telemóvel o botão ocupa a largura do cartão e tem o alvo táctil de 44px
  que o DESIGN.md pede.

### Segurança e privacidade

- Os acontecimentos continuam **pessoais**, como no Calendário
  (`CalendarEventPolicy`): numa turma com vários professores, cada um só vê
  os seus. Nunca atravessam organizações (o âmbito da organização aplica-se à
  consulta e à turma).
- Sem o módulo Calendário (`canRead('calendar')`, o mesmo critério das rotas
  `module:calendar`) a consulta nem corre e o bloco não aparece.
- Abrir a aula não escreve nada: não cria sumários, aulas nem ligações.

### Interno

- `App\Services\Lessons\LessonDayEvents`: uma só consulta, pelo índice
  `(organization_id, user_id, starts_on, ends_on)`, ordenada «todo o dia»
  primeiro, depois por hora e por título. O dia local vem de
  `ClassArchivalWindow::timezoneFor()`, a fonte que já existia.
- A lógica do texto acrescentado vive em `resources/js/lib/lessonDayEvents.ts`,
  testada à parte. Sem migrations.

## [0.155.2] — 2026-09-29

Duas dívidas registadas como issues, fechadas juntas: um seletor que ainda
oferecia turmas arquivadas e um teste que falhava ao acaso.

### Corrigido

- **«Configurar horários»** (`classes.schedule-setup`) deixa de listar turmas
  arquivadas. É a mesma regra que a 0.145.4 já aplicava a «Configurar
  manualmente» no Horário do Professor: configurar um horário é configuração
  operacional atual, e por isso decide `archived_at`
  (`SchoolClass::scopeNotArchived`). As turmas de apoio ativas continuam na
  lista. Nada é apagado, e a turma arquivada continua a abrir-se pela sua
  própria página. (#18)

### Interno

- `LessonAttendanceRoundTripTest` deixa de ser intermitente. Procurava a turma
  restaurada com `like '7.º A%'` e sem ordenação, e a `SchoolClassFactory`
  gera rótulos `'7.º '` + letra aleatória. Quando a letra saía `A` (ou `a`,
  porque a collation ignora maiúsculas), havia duas turmas elegíveis e o teste
  podia apanhar a que não tinha aulas. Passa a procurar pelo rótulo exato
  `'7.º A lições'` com `sole()`, que falha alto se um dia houver ambiguidade
  em vez de escolher uma ao acaso. (#14)

## [0.155.1] — 2026-09-26

As observações que o professor escreve no separador **Resultados** passam a
entrar na exportação de dados e no backup, e a ser recuperadas no restauro.
Até aqui, um backup técnico preservava tudo menos esse texto, e um restauro
perdia-o. É a dívida que a 0.155.0 deixou registada, e fecha-se antes de a
funcionalidade ser publicada. A 0.155.0 nunca chegou a produção.

### Exportação

- O `backup-lapis.json` passa ao **`schema_version` 13**, com a coleção nova
  `results_analysis_notes`. Cada observação leva o ulid, o contexto
  (`instrument`), o ulid do elemento de avaliação, o texto, as datas de criação
  e de alteração e os emails de autoria. Nunca leva ids internos nem o
  `lock_version`.
- O `Exportacao-Lapispro.xlsx` ganha a folha **«Observações dos Resultados»**
  e uma linha no Resumo.
- Só saem as observações dos elementos de avaliação das turmas do próprio
  professor, os mesmos que a exportação já incluía. Observações vazias não
  saem.

### Restauro

- A validação aceita a coleção nova. Uma linha malformada, duplicada no
  ficheiro ou com mais texto do que a coluna comporta é recusada sozinha; o
  resto do backup continua a importar.
- O plano de importação mostra as observações novas, existentes, em conflito e
  inválidas. Uma observação só é criada se o seu elemento de avaliação vier no
  mesmo backup e for restaurável. Nunca se liga a outro elemento, nem a um de
  outra organização.
- Um texto diferente do que já existe no destino é **conflito**. Nunca é
  sobrescrito, quer a observação coincida pelo ulid, quer pelo par
  (elemento, contexto) do índice único. Reimportar o mesmo ficheiro não cria
  duplicados.
- A autoria segue a regra de sempre: fica ligada quando o email é o de quem
  importa. Se não for, a observação é importada sem autor e o pré-visualizador
  mostra um aviso. Nunca é atribuída a quem importa.
- As datas são preservadas. O `lock_version` recomeça em 1, porque é o
  contador desta instalação e não o da origem.
- Um backup v12 ou anterior continua a restaurar-se. Não traz observações e
  não apaga as que já existem no destino.
- As linhas que o validador recusa passam a aparecer na pré-visualização, em
  «Pontos a rever», com o motivo de cada uma, e continuam lá quando a página é
  recarregada. Antes desapareciam sem aviso, em todos os domínios. Fica guardado
  só o motivo, nunca a linha recusada nem o seu texto.

### Guardar observações

- Guardar um texto com muitos emojis podia dar **erro 500**. O limite era de
  20 000 caracteres, mas a coluna só comporta 65 535 bytes, e um emoji ocupa
  quatro. O servidor passa a verificar os dois limites antes de escrever e
  responde com uma mensagem que o professor entende. O texto que tentou
  guardar fica no formulário para o poder encurtar, e a observação que já
  estava guardada não muda.
- O formulário e o restauro de backups usam a mesma definição dos dois
  limites.

### Sem migrations

A tabela `results_analysis_notes` é a da 0.155.0. Esta versão não altera o
esquema da base de dados.

### Pacote

O pacote preparado para a 0.155.0 (`058689e4…`) deixa de servir. A publicação
precisa de um pacote reconstruído a partir do SHA de main que integrar esta
versão.

## [0.155.0] — 2026-09-25

Cada instrumento de avaliação ganha um separador **Resultados**, ao lado da
grelha de correção. Mostra a classificação global de cada aluno e a apreciação
correspondente, os resultados e as apreciações por domínio, os indicadores da
turma, as distribuições e um primeiro relatório estatístico descritivo. É a
primeira fase de um sistema de análise pensado para servir também as
avaliações intercalares, as avaliações finais e os instrumentos diagnósticos;
nesta entrega só os instrumentos o usam.

**Não há um segundo motor.** Os valores por aluno são os que o motor de
classificação já produz para um instrumento
(`ClassResultsCalculator::forInstruments`, o mesmo que a Evolução do Aluno lê).
A análise só conta, faz médias e agrupa. Abrir a vista não escreve nada.

- **Só instrumentos concluídos têm resultados oficiais.** Antes de a correção
  estar concluída, o separador explica que os resultados oficiais ficam
  disponíveis depois e não calcula nada. Reabrir a correção retira-os outra
  vez, sem apagar notas nem observações.
- **Grelha e Resultados deixam de se contradizer.** A grelha passa a separar a
  **pontuação bruta** (pontos obtidos / cotação, sem apreciação) da
  **classificação oficial**, que é a mesma de Resultados, pelo mesmo caminho
  de código. Enquanto a correção não termina, esta aparece como
  «provisória». A apreciação sai sempre do valor exato. Um 49,46 % deixa de
  aparecer como «Suficiente» por ser mostrado como 49,5 %: é mostrado com duas
  casas.
- **O limiar vem da escala.** É a fronteira entre as apreciações negativas e
  não negativas da escala configurada (49,5 % na escala 1–5 de sistema). Uma
  escala sem fronteira inequívoca não recebe um limiar inventado, e a página
  di-lo. O limiar aplica-se ao valor exato.
- **Indicadores**, globais e por domínio: alunos avaliados, média, mediana,
  abaixo e acima do limiar. O denominador (alunos avaliados) é sempre dito. Os
  alunos ausentes, dispensados, por classificar, anulados ou não abrangidos são
  contados à parte e nunca como zero, salvo quando a regra de ausências do
  perfil o determina.
- **Distribuições** quantitativa e qualitativa (pela escala configurada), em
  gráficos que escrevem números e percentagens e com a tabela correspondente.
- **Relatório descritivo determinístico**, sem IA e sem atribuir causas. As
  **observações do professor** ficam guardadas à parte
  (`results_analysis_notes`) e sobrevivem a recálculos. Duas janelas a gravar
  ao mesmo tempo nunca perdem texto em silêncio. A versão para impressão
  destinada ao diretor de turma é agregada por defeito e avisa que as
  observações são texto livre a rever antes de partilhar.
- **Avaliação diagnóstica** com a mesma linguagem de avaliação, as mesmas
  estatísticas e o mesmo relatório.
- **Um diagnóstico nunca conta para as médias.** A regra passa a ser garantida
  no servidor, numa política única (`InstrumentEligibility`) que o motor, a
  publicação e a prontidão da pauta leem. Aplica-se seja qual for o estado do
  instrumento e seja qual for o valor gravado, incluindo o que chegar por
  importação de grelhas, importação de dados ou restauro. Os formulários de
  criação e edição e o assistente de importação deixam de mostrar a opção
  «Conta para a classificação» num diagnóstico e dizem, em vez disso, que os
  instrumentos de avaliação diagnóstica não contribuem para as médias
  classificativas. Passar um instrumento a diagnóstico desliga a contribuição,
  sem apagar questões, cotações nem resultados. Voltar a outra finalidade não
  a religa: é o professor que a volta a marcar. Os resultados individuais e as
  classificações já guardadas não mudam.

Os instrumentos que não são diagnósticos contam como sempre contaram: basta
estarem marcados «Conta para a classificação», estejam ou não com a correção
concluída. O separador Resultados continua a só mostrar resultados oficiais
depois de a correção estar concluída.

**Ainda por fazer** (ver
`docs/superpowers/specs/2026-09-25-assessment-results-analysis-design.md` §10):

- As observações ainda não entram na exportação de dados nem no backup
  (`docs/backup-schema.md`).

Migração: `2026_11_14_000100_create_results_analysis_notes_table` (tabela nova,
validada em MySQL 8.0.43 com aplicação e rollback).

## [0.154.3] — 2026-09-24

Uma turma arquivada continuava a ter horário. O Horário do Professor deixava
de a mostrar a partir do dia do arquivamento, mas a materialização e a vista
semanal de Aulas e Sumários nunca souberam dessa regra: o tempo do horário
ficava aberto, e por isso continuavam a NASCER aulas automáticas para datas
posteriores ao arquivamento — uma delas criada onze dias depois de a turma ter
sido arquivada —, que depois apareciam na semana como «Por preparar».

A condição temporal do arquivamento estava escrita num sítio só, o Horário, e
era por isso que só lá se aplicava. Passa a viver em `ClassArchivalWindow`, de
onde os três sítios a leem: a partir do dia do arquivamento, inclusive, a turma
já não tem horário. A materialização corta aí o intervalo — dentro da
transação e depois do bloqueio da turma, para que todos os caminhos que criam
aulas fiquem cobertos —, e a vista semanal deixa de mostrar as ocorrências que
o defeito já tinha deixado para trás.

### Corrigido

- Uma turma arquivada já não materializa aulas para datas iguais ou
  posteriores ao dia do arquivamento, por nenhum caminho. As semanas
  ANTERIORES continuam a materializar-se: naquelas semanas a turma estava
  viva, e arquivá-la hoje não reescreve o que ela foi.
- As ocorrências vazias do horário que ficaram para trás — por preparar,
  abertas, sem sumário, sem plano e sem uma única linha de assiduidade —
  deixam de aparecer na vista semanal a partir desse dia. NENHUMA É APAGADA:
  as linhas ficam na base de dados e a turma arquivada continua a abrir-se.
- Aulas lecionadas, com sumário, com plano, com rascunho de faltas, e TODAS as
  aulas introduzidas à mão continuam a aparecer, arquivada ou não a turma.
  «Por preparar» não quer dizer vazia, e o estado sozinho nunca esconde nada.
- Desarquivar devolve tudo — o horário volta a materializar e as ocorrências
  escondidas reaparecem, porque nunca tinham sido apagadas.

### Interno

- `App\Services\Classes\ClassArchivalWindow`: a regra temporal do
  arquivamento num sítio só, em datas locais da organização.
  `TeacherTimetableController` passou a lê-la de lá em vez de a repetir.

## [0.154.2] — 2026-09-24

Uma atividade retirada do Horário do Professor continuava a aparecer em Aulas
e Sumários — «Por preparar», na sexta seguinte, numa hora em que o horário já
mostrava outra coisa. A aula não era um fantasma do frontend nem uma cópia em
cache: era uma linha real que tinha deixado de ter dono.

`LessonScheduleController::destroy()` lia `$hasLessons` FORA da transação e sem
bloqueio, e só depois decidia entre apagar o tempo ou fechá-lo. Entre essa
leitura e o `delete()` cabia uma materialização — e cabe com facilidade, porque
abrir Aulas e Sumários materializa a semana automaticamente, noutro separador
que o professor nem tem de tocar. A FK `lessons.recurring_lesson_slot_id` é
`nullOnDelete`, pelo que o hard delete não falhava: punha a aula recém-nascida
a NULL e seguia. A partir daí a aula era órfã, e órfã quer dizer invisível:
`ReconcileLessonsWithSlotValidity` só percorre aulas de tempos que ainda
existem, e `WeeklyLessonsQuery` lê `lessons` sem qualquer ligação ao horário.
Nenhuma alteração ao horário lhe voltava a tocar, para sempre.

Três mudanças, e nenhuma delas apaga história:

A leitura de `$hasLessons` passa a correr DENTRO da transação, depois de
bloquear a turma e o tempo (a ordem turma→tempo que `update()` já usava, para
não abrir um deadlock por outro lado). Um tempo com aulas nunca é apagado:
é fechado, e as suas aulas continuam a apontar para ele.

As aulas passam a dizer de onde vieram — `lessons.origin`, `schedule` ou
`manual`. Sem isto uma órfã por eliminação era indistinguível de uma aula
inserida à mão, e as duas só se pareciam por acidente: ambas com a FK a NULL.

A reconciliação passa a ver as órfãs da turma. Remove apenas as de origem
`schedule`, FUTURAS e VAZIAS pelo critério que já existia (`carriesContent()`):
sem resultado, não lecionadas, sem sumário, sem plano e sem uma única linha de
assiduidade, nem rascunho. Sumários, faltas, preparação guardada, aulas
lecionadas, aulas passadas e aulas manuais ficam sempre, e continuam a ser
contadas em `preserved`.

O backfill da coluna é deliberadamente conservador: as aulas que hoje já têm a
FK a NULL nascem `manual`. Não se sabe, em retrospetiva, quais delas foram
órfãs por este defeito e quais foram inseridas pelo professor — e a migração
que adivinhasse errado apagaria trabalho. As órfãs que já existem continuam a
aparecer, e o professor remove-as à mão; o que esta versão garante é que não
nascem mais.

## [0.154.1] — 2026-09-24

O servidor de SSR escutava em `0.0.0.0`. O único cliente dele é o Laravel na
mesma máquina (`http://127.0.0.1:13714`, `config/inertia.php`), mas o processo
aceitava ligações em todas as interfaces do VPS — e `/render` (que corre os
componentes sobre o JSON que lhe derem) e `/shutdown` (que mata o processo)
não perguntam a ninguém quem é. A única coisa entre esses dois pontos e a
Internet era a firewall: uma regra que vive fora do repositório, que nenhum
teste afirma, e que uma regra do fornecedor ou uma tabela de ufw reconstruída
podem deixar cair sem que a aplicação dê por isso.

Passa a escutar só em `127.0.0.1`. O endereço deixa de ser um literal no ponto
de entrada e passa a sair de `resolveListenAddress()`
(`resources/js/ssr/server.ts`), com `INERTIA_SSR_HOST` e `INERTIA_SSR_PORT`
para o caso — que hoje não existe — de o Node ter de correr noutra máquina;
um valor em branco ou inválido volta sempre ao loopback, nunca a um endereço
genérico. Os testes afirmam o endereço do socket que arranca de facto, não só
a constante: a ligação por 127.0.0.1 responde, a ligação pelo IP encaminhável
da máquina é recusada, e o ponto de entrada não pode voltar a trazer um
`0.0.0.0` escrito à mão.

Sem alterações de comportamento para quem usa a aplicação. A firewall
mantém-se como segunda camada — e continua por verificar (ver
`docs/deployment.md`).

## [0.154.0] — 2026-09-23

O cartão de cada aluno em Caracterização pedagógica mostrava, até aqui, um
bloco «Medidas de origem» que só falava com uma importação: as medidas que um
ficheiro da escola trazia. Uma medida registada à mão em Estratégias e
Medidas não aparecia ali — a mesma informação vivia, sem ninguém ter
decidido isso de propósito, em dois lugares que podiam divergir.

Passa a existir um único conjunto de medidas associadas por aluno, lido das
mesmas `Intervention` estruturadas que Estratégias e Medidas já lê — nunca
uma segunda tabela. Uma medida importada e uma medida registada à mão
aparecem lado a lado, cada uma com a sua proveniência visível («Importação
da caracterização» ou «Registo manual», os dois rótulos que
`InterventionOrigin` já tinha), e a que veio de um ficheiro continua a
mostrar o texto exato que esse ficheiro indicava. Adicionar uma medida a
partir deste cartão passa a ser possível sem sair da Caracterização —
«Adicionar medida» abre um diálogo cujo catálogo vem sempre do enquadramento
legal em vigor, nunca de uma cópia local dele, e o nível de cada medida
continua a ser uma resposta da lei, nunca um campo que se preenche à mão. A
mesma regra de dedução que a importação já usava — não duplicar uma medida
que já está ativa para o aluno — foi extraída para um lugar só,
`ActiveSupportMeasures`, e passa a valer também para este registo manual.

Aproveitou-se para fechar um descuido pequeno no formulário da
caracterização: o cartão de um aluno só recolhe e confirma a gravação quando
o pedido tem mesmo sucesso — antes, nada distinguia esse caso de um erro, e
um pedido que falhasse podia dar a entender que o texto escrito se tinha
perdido.

Este release não altera `DecreeLaw54CodeResolver` nem o importador: uma
sigla como CRI continua um recurso, PLNM continua um percurso curricular, e
nenhuma das duas se torna uma medida por este trabalho — os testes que
cobrem isso passam pelo resolvedor existente, não por uma garantia nova.

## [0.153.0] — 2026-09-23

O `ssr.log` de produção tinha quatro erros repetidos — `Cannot read properties
of undefined (reading 'footer')`, `(reading 'sections')`, `(reading 'length')`
e `SyntaxError: Unexpected end of JSON input` — seguidos de arranques limpos,
e sem um timestamp que permitisse ligá-los a uma data ou a um release. Eram
duas causas, não uma. Nenhuma estava num relatório.

### Corrigido
- **O shell autenticado deixou de ser renderizado em Node.** O SSR entrou na
  0.93.0 para as páginas públicas — as que um crawler tem de ler — mas o
  interruptor (`INERTIA_SSR_ENABLED`) é global, e desde então TODAS as
  respostas Inertia iam ao servidor Node, incluindo o painel, os relatórios e
  as grelhas, com a barra lateral (`page.props.nav.sections` / `.footer`) e a
  barra de contexto (`page.props.selectableAcademicYears.length`) que foram
  escritas para um browser que tem sempre essas props. É daí que vêm os três
  `reading 'footer' / 'sections' / 'length'`: um objecto de página a chegar ao
  Node sem as props partilhadas do shell. Reproduzido em `renderToString` com
  dados fictícios (`AppLayout.ssr.test.ts`), que fixa também o contrário — com
  as props que o `HandleInertiaRequests` partilha, o shell renderiza em Node
  sem lançar, com ou sem rodapé, com ou sem secções, com ou sem anos letivos.
  O caminho concreto que em produção deixou passar uma página sem essas props
  não é reproduzível a partir do código (todos os que existem partilham-nas, e
  `AuthenticatedShellSharedPropsTest` passa a afirmá-lo nos três tipos de
  página com shell); o registo abaixo é o que o há-de nomear se voltar. A
  correcção não depende disso: o SSR fica restrito ao que sempre foi para —
  `Welcome`, `marketing/*`, `legal/*` — pelo interruptor por resposta que o
  próprio `HttpGateway` da Inertia expõe (`disable()`), com a regra numa só
  classe, `ServerRenderedPages`, que espelha a de `resolveLayout()` no cliente.
  Quem está autenticado tem JavaScript e nada ganhava com o SSR; os crawlers
  não perdem nada. `ServerSideRenderingScopeTest` afirma-o contra o gateway
  real, com o cliente HTTP falsificado.
- **O servidor SSR já não morre com um pedido malformado.** `ssr.log` mostrava
  séries de erros seguidas de arranques limpos, sem timestamp útil nenhum — o
  padrão de um processo a ser reiniciado, não de um erro a ser tratado. A causa:
  o `createServer` que o `@inertiajs/vite` embrulha à volta de `ssr.ts`
  (`@inertiajs/core/dist/server.js`) faz `JSON.parse` do corpo do pedido FORA de
  qualquer `try/catch`; um POST `/render` com o corpo vazio ou cortado a meio
  lança uma `SyntaxError: Unexpected end of JSON input` que o Node trata como
  unhandled rejection — fatal desde o Node 15. O `ssr.ts` passa a definir o seu
  próprio servidor HTTP, que lê o pedido, valida o JSON dentro de um
  `try/catch` e responde sempre 400/500 formado — nunca deixa o processo
  morrer a meio de uma resposta.
- **Texto em português já não é corrompido em relatórios grandes via SSR.** O
  mesmo `readableToString` concatenava os `Buffer` do pedido como string
  (`data += chunk`), o que parte um carácter UTF-8 multibyte (ã, ç, é, º) que
  caia na fronteira entre dois pedaços de rede. O servidor novo acumula
  `Buffer`s e só descodifica uma vez, com `Buffer.concat(...).toString('utf8')`.
- **Um erro de SSR passa a deixar rasto útil — dos dois lados.** As stacks em
  bruto do `ssr.log`, sem data nem página, eram o Vue em produção: um
  componente que lança durante o `renderToString` vai para
  `app.config.errorHandler` se houver um — e não havia — e senão é só
  `console.error` e segue, com um buraco no HTML e um 200 para o Laravel. O
  `ssr.ts` passa a instalar esse handler em cada render (pelo `withApp` do
  próprio `createInertiaApp`), recolhe TODOS os erros do render — uma prop em
  falta rebenta em dois ramos do template, e o log de produção tinha
  `'sections'` e `'footer'` para a mesma página por isso — e responde 500, que
  para o leitor dá o mesmo render no cliente de sempre e para os registos dá
  o que faltava. No Node, uma linha JSON por erro em `ssr.log`, com timestamp
  ISO, a versão do release (`config('app.version')`, lida em build-time), o
  componente e a rota (só o caminho; nunca a query string, nunca o conteúdo
  da página), o tipo e a primeira frame nossa da stack.
  No Laravel, o `HttpGateway` da Inertia já disparava `SsrRenderFailed` a cada
  falha — com a página inteira, props incluídas — e ninguém ouvia: um
  componente a rebentar em Node, ou um serviço em baixo, não deixava linha
  nenhuma em `laravel.log`. `LogSsrRenderFailure` escreve agora uma
  (`inertia.ssr.render_failed` como erro; `inertia.ssr.unavailable` como
  aviso, porque desligar o serviço é um estado operacional documentado) só com
  componente, caminho, erro, tipo, localização no código e release. Nada de
  nomes, observações pedagógicas, tokens ou cookies — `SsrRenderFailureLoggingTest`
  alimenta-o com uma página cheia de texto sensível fictício e prova que nada
  chega ao registo. O servidor Node vive em `resources/js/ssr/server.ts`,
  coberto por `server.test.ts` sobre HTTP real: corpo vazio, JSON truncado,
  componente que lança, «ç» partido entre dois pedaços de rede, e o processo
  vivo para o pedido seguinte.

## [0.152.4] — 2026-09-22

A tabela de medidas que uma professora enviou continuou a chegar errada à
pré-visualização, tanto colada do Word como enviada em `.xlsx`. A estrutura
real do ficheiro — inspeccionada localmente, nunca copiada para aqui — mostrou
duas geometrias que esta importação nunca tinha visto, e que não eram um
problema de correspondência de nomes nenhum.

**A segunda linha de cabeçalho voltava como aluna.** Um cabeçalho de dois
níveis já era reconhecido, mas só na forma em que a linha de baixo **subdivide**
uma célula fundida da de cima («Apoios» a abrir em «P | M | Ing. | Outros»).
No caderno desta escola os títulos estão escritos **partidos em duas linhas**
para caberem — «Coadju»/«vação», «Psico»/«logia», «Medidas»/«3.º ciclo» — e a
linha de baixo é dona da maior parte das colunas, não de quatro. Não havia
subdivisão nenhuma para reconhecer.

O que havia, e é tão estrutural quanto isso, é que as duas linhas **fecham um
rectângulo**: cada coluna que a segunda linha não escreve está coberta por uma
célula da primeira cuja fusão **termina exactamente ali**. É esse «termina
exactamente ali» que continua a distinguir um cabeçalho de uma coluna-espinha
fundida ao longo de toda a folha — essa atravessa a linha de baixo, não acaba
nela, e é por isso que a primeira aluna nunca é confundida com um cabeçalho.
Um algarismo num título deixou de desqualificar um nível que a estrutura já
provou: «3.º ciclo» é o nome de uma coluna. Um ano com quatro algarismos
continua a desqualificar, em qualquer direcção.

**A primeira aluna voltava quatro vezes.** As suas «MS» e as suas
«Observações» ocupam quatro linhas impressas, escritas uma por linha, com
todas as outras colunas dela fundidas verticalmente ao longo das quatro. A
expansão das fusões repetia — correctamente — os valores para baixo, mas nada
voltava a juntar as quatro linhas numa só: uma criança aparecia como quatro
candidatas quase iguais e a turma inteira abaixo dela era empurrada para fora
das linhas legíveis. Uma linha cujas colunas são maioritariamente cobertas por
uma fusão de cima passou a ser dobrada na linha que a ancora, e as poucas
células que são dela própria são acrescentadas ao valor dessa coluna, linha a
linha — quem escreveu quatro linhas recebe quatro linhas. A maioria é o que
distingue isto de uma coluna-espinha, que cobre uma coluna em quinze e deixa
as outras catorze a cada aluna.

**Uma aluna numerada e discreta desaparecia como legenda.** «18 - Kevin Dias |
MU b)» tem duas células preenchidas e o seu próprio número lê-se como a chave
de um glossário seguida de « - », que é exactamente o padrão por que uma linha
de legenda («MU - Medidas Universais») é reconhecida. O número de ordem de uma
lista de turma passou a ser retirado antes de se perguntar se a célula nomeia
uma pessoa — no único sítio onde a forma de um nome está definida, e não em
cada chamador. Pelo mesmo motivo, uma turma numerada deixou de parecer uma
tabela sem coluna de nomes.

**Um título na célula do canto não é o papel de uma coluna.** «Medidas 3.º
ciclo» fica por cima da coluna dos nomes e lê-se como um título de medidas, o
que excluía a única coluna com alunos da inferência por conteúdo. Quando nada
no cabeçalho identificou ninguém e a primeira passagem não encontrou nada, uma
segunda passagem reconsidera qualquer coluna — mas só onde **todas** as células
preenchidas lêem como nome, nunca uma maioria.

**Um espaço que não era espaço deixava colunas por reconhecer.** Uma tabela
escrita no Word e guardada em `.xlsx` traz um espaço inquebrável no fim de
quase todas as células, e `trim()` não o remove porque não conta como espaço:
«MU » não era «MU», e colunas que a professora rotulou com um código de medida
não eram reconhecidas como nada. No ficheiro real isto sozinho valia três
colunas de medidas. Passou a ser normalizado no único sítio onde as células de
qualquer origem se tornam a matriz, para que a grelha que ela revê e o
cabeçalho por que as colunas são classificadas digam o mesmo.
A geometria real foi reproduzida numa fixture anonimizada — mesmas fusões,
mesmas dimensões, mesmos níveis de cabeçalho, nomes inteiramente inventados —
e o `.xlsx` e o HTML do Word dessa mesma tabela têm de dar a mesma tabela
lógica. O round-trip dos dois pedidos é afirmado para ambos.

### Corrigido

- Um cabeçalho de dois níveis escrito com os títulos partidos entre as duas
  linhas deixou de mandar a segunda linha para a tabela como aluna.
- Uma aluna impressa ao longo de várias linhas fundidas voltou a ser uma só
  linha, com o texto das células altas junto em vez de espalhado por
  candidatas repetidas.
- Uma aluna numerada com poucas células preenchidas deixou de ser lida como
  linha de legenda.
- Uma turma cuja coluna de nomes só tem um título por cima passou a ser
  reconhecida pelo conteúdo quando nada mais identifica ninguém.
- Os espaços inquebráveis que o Word deixa no fim das células deixaram de
  impedir o reconhecimento das colunas que os trazem.

## [0.152.3] — 2026-09-22

A revisão estrutural da importação de caracterização é **dois pedidos**, não
um: o primeiro lê a tabela e propõe uma classificação por linha; o segundo
devolve essa classificação — corrigida ou não — e espera a pré-visualização
por aluno. Em produção, o primeiro passava e o segundo respondia «todas as
linhas foram identificadas como rodapé ou totais» para a mesma tabela que
acabara de ser aprovada no ecrã.

A perda estava no que a palavra «cabeçalho» transportava. Tudo o que ficava
acima do cabeçalho — o título, e sobretudo uma faixa partida em dois ou três
blocos fundidos («Diretor de turma: …» | «N.º de alunos: 24»), que é o topo
habitual de uma folha de caracterização real — era devolvido ao ecrã marcado
como `cabeçalho`, apesar de o primeiro pedido o ter correctamente excluído dos
nomes das colunas. No segundo pedido essa marca é tudo o que existe: cada
linha marcada como cabeçalho é juntada aos nomes das colunas. A faixa voltava
assim a entrar em todos os títulos («N.º de alunos: 24 Medidas MU»), o que
chega para se perder a coluna do nome do aluno — e uma tabela sem coluna de
nome não identifica ninguém em nenhuma das suas linhas.

O caso de uma faixa de uma só célula a toda a largura já era apanhado pela
forma (0.152.1); uma faixa em dois blocos não é uniforme e, depois de as
fusões serem expandidas, é indistinguível de um nível de cabeçalho genuíno. A
distinção passou a ser guardada onde ainda é conhecida — na própria detecção
dos níveis — em vez de ser readivinhada mais tarde a partir de células que já
não a transportam.

### Corrigido
- **Uma linha acima do cabeçalho que não é um nível de cabeçalho deixou de ser
  devolvida como tal.** Continua visível na revisão estrutural, e continua a
  poder ser reclassificada à mão, mas chega marcada como legenda — ignorada —
  para que reenviar a tabela sem lhe tocar reproduza exactamente o resultado
  do pedido que a produziu, em vez de o contradizer.
- **Uma tabela corrigida sem classificação numa linha passa a ser recusada
  pelo nome.** A ausência da decisão que a revisão estrutural existe para
  entregar é um erro estrutural nomeado, nunca um valor por omissão — e muito
  menos «rodapé».

### Testes
- Uma regressão que atravessa os **dois** pedidos, com o segundo construído a
  partir da resposta do primeiro exactamente como o diálogo o constrói ao
  clicar «Continuar» — em HTML de Word e em .xlsx, com a reclassificação
  manual, a coluna ignorada e a recusa por linha sem classificação. Até aqui
  cada pedido era testado sozinho, com uma carga escrita à mão pelo meio: era
  precisamente aí que o defeito cabia.
## [0.152.2] — 2026-09-21

A hipótese de trabalho da 0.152.1 confirmou-se: a tabela real de uma escola
tinha o mesmo cabeçalho a dois níveis descrito nas fixtures — mas a coluna do
nome do aluno não imprime rótulo nenhum, em nenhum dos dois níveis. Sem um
rótulo para se agarrar, o localizador do cabeçalho passava à frente da linha
certa e ia parar à legenda de grupo «Alunos com RTP», repetida por cada coluna
depois de as células fundidas serem expandidas — e essa linha, lida como
cabeçalho, produzia o «0 de 0» observado em produção: nenhuma coluna de
conteúdo por reconhecer.

### Corrigido
- **Uma linha de agrupamento ou de legenda deixou de poder tornar-se
  cabeçalho.** O que já se sabia, antes de expandir as células fundidas, sobre
  qual linha é uma legenda de largura total — ou, sem fusões, qual linha lê
  como uma pelo conteúdo — passa a chegar ao localizador do cabeçalho e ao
  encadeamento dos seus níveis, e não só à classificação do corpo da tabela
  como acontecia até aqui.
- **Um cabeçalho sem rótulo na coluna do nome voltou a ser encontrável.** Uma
  linha sem nenhuma coluna identificadora só passa a ser aceite como cabeçalho
  quando tem muitas outras colunas reconhecíveis — o suficiente para nunca
  confundir uma legenda ou um agrupamento, que nunca têm mais do que uma ou
  duas células preenchidas, com um cabeçalho genuíno.
- **Uma turma com uma coluna vertical de turma («8.º A» a ocupar várias linhas
  por fusão) deixou de duplicar alunos.** Uma linha de agrupamento ou de
  legenda por baixo dessa coluna tinha uma célula a menos do que a largura
  total da tabela — exactamente o número de colunas que a fusão vertical já
  ocupava — e deixava de ser reconhecida como legenda, passando por aluno.

## [0.152.1] — 2026-09-21

A importação multimodal que a 0.152.0 trouxe foi exercitada em produção sobre
uma tabela verdadeira de uma escola, e partiu-se em sítios que nenhum teste
tinha visto. A tabela colada devolveu «Nenhuma linha ficou pronta a importar —
0 de 0», ao lado de um aviso a dizer que uma linha de agrupamento tinha sido
ignorada. A mesma tabela, metida num Excel e importada como ficheiro, devolveu
linhas «Não encontrado» com texto que não correspondia a aluno nenhum, e não
foi possível levá-las até à confirmação.

O que estas correções têm em comum é deixarem de perder coisas em silêncio.

### Corrigido
- **A coluna que diz duas coisas ao mesmo tempo.** «Outras medidas/recursos /
  Observações» é o cabeçalho que as escolas escrevem, e nomeia um destino legal
  e o caderno de observações na mesma frase. Classificava só como medidas, e a
  prosa escrita pela escola — «RTP (12/2020)», «Redução de turma» — era entregue ao
  resolutor de códigos legais, que a lia como uma fila de códigos que não
  conhecia. O texto ia parar a lado nenhum. A coluna passa a alimentar os dois
  destinos: os tokens que são medidas resolvem como medidas, e o texto chega à
  Caracterização.
- **Prosa deixou de ser tratada como código legal.** Entre a célula e o
  resolutor passa a haver uma separação que distingue o que tem forma plausível
  de código legal do que é uma frase. «Teve alta da Terapia da Fala» não é um
  código por interpretar; «b)» continua a ser, e continua por resolver até
  alguém dizer de que medida se trata. Nada é descartado: o que não é candidato
  legal é texto, e o texto tem para onde ir.
- **`MU`, `MS` e `MA` voltaram a ter nível.** Num cabeçalho a dois níveis, o
  «Medidas» de cima junta-se ao «MU» de baixo e a coluna passa a chamar-se
  «Medidas MU». O dicionário de siglas só era consultado contra o cabeçalho
  inteiro, que nunca corresponde — a coluna classificava como medidas mas sem
  nível, e as alíneas por baixo ficavam sem significado. Passa a ser consultado
  também palavra a palavra.
- **Escolher o aluno numa linha por emparelhar passou a incluí-la.** Escolher
  alguém no seletor definia a inscrição mas deixava a linha por marcar, e era
  preciso um segundo gesto que nada anunciava. Quem aponta o aluno está a dizer
  que quer aquela linha.
- **Uma linha de dados deixou de poder desaparecer sem explicação.** O preview
  passa a prestar contas de todas: quantas linhas havia, quantas eram rodapé, e
  se alguma coluna de conteúdo chegou sequer a ser reconhecida. Com zero linhas
  prontas, o ecrã diz porquê em vez de mostrar um botão de confirmação que não
  faz nada — e o botão deixa de aparecer. O diagnóstico é estrutural e não
  transporta texto nem nomes de alunos.

### Nota honesta sobre o «0 de 0»
A causa exacta do «0 de 0» observado em produção com a tabela colada **não foi
reproduzida**. O ficheiro real nunca chegou a ser exercitado aqui: o que existe
são fixtures construídas a partir da estrutura *descrita* dessa tabela —
cabeçalho a dois níveis, «Apoios» fundida sobre quatro colunas, linhas de
agrupamento, legenda no fim. Essas fixtures atravessam correctamente o `.docx`,
o `.xlsx` e a colagem do Word, e devolvem os alunos da turma. Que o «0 de 0»
tenha sido consequência da perda de conteúdo descrita acima é hipótese de
trabalho, não conclusão. O que esta versão garante é que, se voltar a
acontecer, o ecrã diz o que falhou em vez de um número sem explicação.

## [0.152.0] — 2026-09-20

Foi testada em produção uma tabela verdadeira, vinda do Word, com cabeçalhos a
dois níveis, células fundidas, RTP/PEI, MU, MS, MA, coadjuvação, apoios,
tutoria, ATE, educação especial, psicologia e uma legenda no fim. O print colado
não era interpretado. A tabela copiada do Word chegava achatada em texto linear
e o preview devolvia zero linhas. Passar pelo Excel, em certos casos, levava a
tabela como objeto visual e não como células.

Nada disto era culpa do professor, e nenhuma das três coisas se resolve pedindo
a alguém que converta o documento à mão.

### Adicionado
- **Importação multimodal.** Word (.docx), Excel (.xlsx), CSV, colagem do Word,
  do Excel e do Google Sheets, colagem de imagem e carregamento de imagem. Todas
  as origens convergem numa só representação tabular e daí para o parser que já
  existia — matching, confidence, preview e confirmação não souberam que isto
  aconteceu. O importador não foi reescrito; ganhou uma camada à frente.
- **Leitura de .docx** por `ZipArchive` sobre `word/document.xml`, com
  `gridSpan` e `vMerge`, validada por magic bytes antes de se acreditar na
  extensão. Um documento com várias tabelas pergunta qual; assumir a primeira
  estaria certo a maior parte das vezes, e as outras seriam indetectáveis.
- **OCR de imagens no próprio browser.** A imagem pode ter nomes de menores e
  **não sai da máquina**: sem Gemini, sem serviço de OCR, sem API de terceiros,
  sem sequer chegar ao servidor. O reconhecimento não se fica pelo texto — usa
  as coordenadas de cada palavra para reconstruir linhas, colunas e células,
  porque texto linear de uma tabela é texto sem a tabela.
- **Rever a tabela reconhecida** antes de rever os alunos, para origens
  complexas, com as linhas descartadas à vista e não apenas contadas. E corrigir:
  o texto de uma célula, o tipo de uma linha, ignorar uma coluna. A partir daí a
  classificação é da professora, e o servidor honra-a em vez de voltar a
  adivinhar.
- **Sugestão de correção de siglas**, nunca aplicada sozinha. Um `ACN5` lido de
  uma imagem com pouca confiança pode ser `ACNS`; quem decide é quem conhece a
  turma. Uma sigla que a escola escreveu à mão não recebe sugestão nenhuma —
  corrigir um engano de leitura e corrigir o que a escola escreveu são actos
  diferentes.
- **Saída dos dois fluxos.** A Caracterização e as Estratégias e Medidas
  terminavam sem forma de voltar. Passam a ter «Voltar» e «Concluir», com o
  mesmo padrão nas duas, e o destino resolvido no servidor a partir do contexto
  — não por `history.back()`.

### Alterado
- **Importar acrescenta; nunca substitui.** O merge acontece no servidor, dentro
  da transacção, contra o valor lido da base de dados — não contra um texto que
  o browser envie. Se viesse do cliente, um pedido forjado com uma secção vazia
  apagava o que uma professora escreveu à mão, e o servidor obedecia a achar que
  estava a importar. Não existe substituição automática, nem como opção.
- **Reimportar a mesma tabela não duplica texto.** A normalização é só para
  comparar e nunca toca no que fica gravado; e é deliberadamente pouco esperta,
  porque «Dificuldade na leitura» e «Apresenta dificuldade na leitura» não são a
  mesma frase.
- **Uma medida reconhecida passa a criar uma intervenção** em Estratégias e
  Medidas. O código dizia, em comentário, que não o fazia — «deduzir uma medida a
  partir de uma célula seria inventar uma medida que ninguém decidiu». O
  raciocínio estava certo e a premissa deixou de estar: a medida só lá chega
  depois de uma pessoa a confirmar, linha a linha. Sem catálogo novo: reutiliza o
  canónico, a família, o nível legal e o enquadramento datado.
- **O preview diz o que já está registado** e o que vai ser acrescentado, por
  secção, e se uma medida já está activa. Isto era calculado no servidor e não
  aparecia em lado nenhum.

### Corrigido
- **Os assets do OCR passam a viajar no pacote de deploy.** O worker, o núcleo
  WASM e o modelo de português são gerados a partir do `node_modules` no build e
  são gitignored de propósito — e o `lapis:build-package` monta a lista a partir
  do `git ls-files`, portanto ficavam na máquina de quem empacota. Em produção,
  o `characterisation-image-extraction.ts` pede-os por caminho absoluto: a
  importação por imagem teria falhado num servidor onde, do ponto de vista do
  git, não faltava ficheiro nenhum. Mesma armadilha do bundle de SSR na 0.93.0,
  e por isso a mesma correcção — inventariados explicitamente, com um teste que
  o afirma. Com uma diferença: aqui a ausência é erro e não aviso, porque não há
  versão degradada desta funcionalidade para onde cair.
- A tabela do Word deixa de chegar achatada: a área de transferência traz uma
  tabela HTML a sério ao lado do texto simples, e era o texto simples que estava
  a ser lido.
- Células fundidas deixam de deslocar colunas, e a segunda linha de um cabeçalho
  a dois níveis deixa de ser oferecida como aluna — aparecia no preview com um
  selector «Associar a aluno» ao lado.
- «Alunos com RTP» e a legenda do fim deixam de poder ser gravadas como alunos,
  e um aluno que só tenha nome deixa de poder ser descartado como agrupamento ou
  como legenda.
- XLSX, CSV e texto colado passam finalmente pela mesma camada que o Word e o
  .docx. Existiam dois extractores testados e sem um único chamador em produção.
- «0 de 0 linhas» ganha causa, e o que foi descartado é dito com a contagem certa
  e pelo nome certo.
- O texto do diálogo deixa de ser cortado no telemóvel. A verificação de overflow
  passava porque o diálogo cortava o conteúdo em vez de alargar a página: medir
  se a página alarga não é medir se o texto se lê.
- A migration que alargava os tipos de origem corria antes da que cria a tabela,
  porque o Laravel ordena por nome de ficheiro. Numa base de dados nova o deploy
  abortava. Não aparecia em testes porque a suite corre em SQLite e ambas as
  migrations só actuam em MySQL.

## [0.151.0] — 2026-09-20

Um aluno pode pertencer à turma e não frequentar uma das disciplinas — no 8.º F
faz PLNM em vez de Português. Até aqui só havia duas respostas, e ambas erradas:
deixá-lo na pauta a ser avaliado em instrumentos que não fez, ou removê-lo da
turma e perder a história. Esta versão separa **pertença à turma** de
**participação numa disciplina**.

### Adicionado
- **Participação por disciplina**, gerida no contexto da turma e junto da lista
  de alunos, sem menu lateral novo e com o estado dito de forma discreta ao lado
  do nome. Assenta na **inscrição** — uma linha de `classes` já é o par (turma,
  disciplina) —, pelo que deixar de frequentar Português não toca em Matemática:
  são inscrições diferentes. `enrollments.status` nunca é alterado; o aluno
  continua na turma.
- **Vigência temporal**: uma linha de `subject_participations` é um período de
  NÃO-frequência, e a ausência de linha significa «frequenta». É o que torna a
  migração puramente aditiva — todas as inscrições que já existiam continuam a
  significar o que significavam, sem escrever um único registo.
- **Motivo/percurso**, extensível: `alternative_subject` mais um detalhe em
  texto livre. O PLNM é o primeiro caso real, não a definição do domínio — o
  código não conhece a sigla, e o significado canónico continua a ser o do
  `AcronymDictionary` (um percurso curricular, nunca uma medida).
- **Reativação**: o aluno volta aos fluxos normais a partir da data indicada. A
  janela anterior é fechada, nunca apagada; quando a data pedida é o próprio dia
  em que a janela abriu, a janela é removida por nunca ter chegado a valer um
  dia.
- **Resultados externos** (`external_subject_results`): a classificação obtida
  no percurso alternativo, registada para o aluno não ficar sem resultado
  nenhum. Vive em tabela própria precisamente para nunca ser confundida com um
  resultado calculado: não entra em `student_overall_results`,
  `student_domain_results` nem `calculation_snapshots`, e não finge ter
  domínios, critérios, instrumentos ou evidência. Um número cuja escala de
  origem não conhecemos nunca é colocado na escala da turma.
- **Universo da análise**, à escolha do professor e sempre visível: «Apenas
  alunos que frequentam a disciplina» ou «Todos os alunos da turma». A escolha
  afeta denominadores, percentagens, sucesso/insucesso e distribuições de forma
  coerente, e é dita no ecrã e nas exportações.

### Alterado
- **A regra temporal passou a ser duas perguntas, e não uma.** O que assenta em
  evidência lê-se pela data do próprio dado: um instrumento de outubro continua
  do aluno mesmo que a janela de não-frequência abra em janeiro, e um posterior
  já não é dele — e não é um zero dele, pela mesma regra do ingresso tardio
  (§11.4). O balanço final do período lê-se pela situação no momento de
  referência: se aí o aluno já não frequenta, não entra no denominador final.
  Os dois factos são verdadeiros ao mesmo tempo, de propósito. **Nunca há
  pro-rata de alunos nem denominador fracionário.**
- **Uma só lógica central** para «que alunos entram nesta análise»
  (`ClassCohort`), onde antes doze sítios faziam a pergunta cada um à sua
  maneira. E não filtra apenas: rotula, porque um ecrã que apagasse o aluno
  diria dele algo falso.
- As **análises por domínio, critério e instrumento** decidem-se pelos dados que
  cada aluno tem. Quando alguém fica de fora por não existirem dados, o
  relatório di-lo por palavras, com número e proveniência dinâmicos — e nenhum
  texto exportado nomeia o produto.

### Preservado
- **«Não frequenta» não é «não participou»**, nem falta, nem ausência, nem zero,
  nem «sem classificação». É um estado próprio, e nenhum ecrã, relatório ou
  exportação o apresenta como um dos outros.
- **O histórico anterior fica intacto.** Uma classificação interna registada
  antes da mudança é preservada e nunca sobrescrita — mas também não passa
  automaticamente a ser a classificação final da disciplina se, à data de
  referência, o aluno já não a frequenta.
- O **PLNM não é uma medida** e não aparece em Estratégias e Medidas; a
  importação e a caracterização continuam concerns distintos da participação,
  e nenhuma janela de participação é criada automaticamente a partir de uma
  sigla numa folha.

## [0.150.0] — 2026-09-20

A caracterização pedagógica da turma e de cada aluno, e um fluxo para a
importar das folhas que as escolas já têm — a ler o catálogo legal que a
0.148.0 tornou canónico, sem guardar uma cópia dele.

### Adicionado
- **Caracterização pedagógica, dentro da turma**, a seguir à lista de alunos e
  sem menu lateral novo. Por aluno: caracterização, potencialidades,
  interesses, necessidades, barreiras e participação — todas opcionais, nenhuma
  a alimentar cálculo nenhum. A caracterização da turma existe, com uma secção
  só, e é o acessório: não substitui o que se escreve aluno a aluno.
  - Vive na **inscrição**, nunca no aluno: o facto pertence ao par (aluno,
    turma), o que lhe dá de graça o âmbito da turma e do ano letivo e evita que
    um aluno que muda de turma leve consigo o que outro professor escreveu
    noutro contexto.
  - Chama-se «pedagógica» e não «inicial»: pode nascer em setembro, mas
    atualiza-se o ano inteiro.
- **Histórico de revisões** que guarda só o valor anterior das secções que
  mudaram — nem uma fotografia completa a cada vírgula, nem uma caixa que
  sobrescreve sem deixar rasto. Imutável por contrato, fechado por omissão no
  ecrã. Uma gravação que não muda nada não escreve revisão nenhuma, porque
  abrir um aluno, ler e fechar é a coisa mais comum ali.
- **Importação assistida** por tabela colada, CSV ou XLSX, pelos leitores já
  endurecidos do importador de grelhas (zip bombs, codificação verificada,
  fórmulas recusadas). Sem PDF, sem OCR, **sem IA**.
  - **Propor e escrever são dois pedidos.** O primeiro lê o ficheiro no pedido
    que o trouxe e esquece-o — sem pasta temporária, sem token, sem uma segunda
    cópia do texto sobre trinta crianças à espera de ser limpa. O segundo só
    aceita decisões explícitas e revalida cada inscrição contra a turma. Não há
    caminho de código entre um parsing e uma escrita.
  - **Correspondência segura**: n.º de processo, depois nome exato, depois
    subsequência de palavras. Quatro estados — segura, possível, ambígua, não
    encontrada — e só a segura chega pré-selecionada. Nenhuma linha se associa
    a um aluno sem alguém o apontar, e **nunca se cria um aluno**.
  - **Destinos separados**: caracterização, medidas reconhecidas, apoios e
    recursos, e o que não foi reconhecido. Os dois últimos ficam na
    pré-visualização e não se gravam.
  - **Um apoio não é uma necessidade.** Uma coluna «Apoios» tem papel próprio e
    **nenhuma secção**: um Centro de Recursos para a Inclusão é classificado
    como apoio/recurso, mostrado com o token original e com a nota de que não
    há destino estruturado, e **não** é escrito na «Necessidades» da criança só
    porque essa coluna existe. Saber que tipo de coisa algo é não é o mesmo que
    ter onde o pôr — a classificação fica registada para uma futura entidade de
    apoios poder reutilizá-la sem reinterpretar texto histórico.
  - **Proveniência mínima** por importação confirmada: origem, data e quem
    confirmou. Não guarda o documento nem as linhas rejeitadas.

### Alterado
- **O enquadramento legal é lido, não copiado.** O nível de uma medida vem de
  `InterventionLegalFramework::levelFor()` resolvido pela data aplicável, e
  nunca do enum nem do cliente; `null` é uma resposta — «este regime não nomeia
  esta medida» — e recusa gravar. Como o enquadramento expõe artigo, número e
  alínea, «MU b)» resolve para as acomodações curriculares (8.º, n.º 2, b))
  sem nada ser inventado, e «b)» sozinho continua ambíguo **por prova**: o
  diploma tem uma alínea b) em cada um dos três níveis. Medidas que o catálogo
  ganhe passam a ser reconhecidas sem o parser ser tocado.
- **Uma sigla não vira medida porque o catálogo conhece um conceito
  parecido.** O regime nomeia «o plano individual de transição» em 10.º/4 c),
  e «PIT» continua a não resolver: uma coluna com PIT é, muito mais vezes, o
  documento que a escola guarda. O mesmo para RTP e PEI (instrumentos), CRI
  (recurso) e PLNM (percurso).
- `EnrollmentHistory` e `SchoolClassHistory` passam a conhecer as tabelas
  novas: o que está escrito na caracterização **bloqueia** a remoção de um
  aluno e a eliminação de uma turma, como o resto da história pedagógica.

## [0.149.0] — 2026-09-20

A reformulação visual de «Estratégias e Medidas», sobre a fundação legal que a
0.148.0 assentou. A página funcionava e lia-se como um formulário
administrativo longo. Nenhuma regra de negócio muda aqui: esta versão não
toca em domínio, esquema nem catálogo.

### Alterado
- **Escolher medidas passa a ser cards com pesquisa e filtros**, em vez do
  catálogo inteiro numa lista de caixas de 44px com scroll próprio. A pesquisa
  é local sobre o payload já carregado — sem acentos, sem maiúsculas, todas as
  palavras exigidas — e os filtros por família só aparecem para as famílias que
  o catálogo realmente traz.
- **O que já está escolhido vem primeiro.** Um bloco «Selecionadas» acima do
  catálogo, com o nome, a família, o nível e um botão de remover que diz o que
  remove. Antes, saber o que se tinha escolhido obrigava a procurar as caixas
  marcadas uma a uma.
- **Organização por famílias e níveis** — as quatro famílias que a 0.148.0
  passou a produzir (`CatalogueFamily`) tornam-se a estrutura visível da
  página, com a categoria pedagógica preservada como segundo eixo dentro de
  cada uma. «Apoios e recursos» aparece naturalmente no dia em que o
  enquadramento ler um item assim, e não aparece enquanto não ler.
- **Raciocínio pedagógico em sequência** — NECESSIDADE → INTERVENÇÃO →
  OBJETIVO → REVISÃO, numerado. Os mesmos quatro campos, todos opcionais como
  sempre foram.
- **Modo simples**: finalidade, frequência, indicador e descrição passam a uma
  secção que abre. Abre sozinha, e não se deixa fechar, sempre que houver ali
  algo obrigatório, preenchido, com erro, ou uma decisão tomada.
- **Resumo no topo** — quantas estão ativas, que níveis estão mobilizados e
  qual é a próxima revisão, calculado sobre o que a página já recebeu. Conta
  só as abertas e só os níveis que o enquadramento atribuiu; a ordem dos níveis
  é a do diploma, não uma lista escrita no frontend.
- **Filtros em grelha** em vez de sete selects esmagados numa linha, e o filtro
  de estado que o servidor já suportava passa a existir no ecrã.

### Adicionado
- **Camada de apresentação** (`resources/js/lib/interventionPresentation.ts`) —
  consome os metadados canónicos que a 0.148.0 introduziu (`family`,
  `family_label`, `may_carry_measure_level` e `presentation`). **O servidor é a
  fonte**: a metadata canónica vence sempre, incluindo quando responde `null`.
  A derivação local sobreviveu apenas como compatibilidade com um payload que
  ainda não a traga, e nunca corre quando o servidor se pronunciou. Uma
  adaptação ao processo de avaliação continua sem nível, aqui como lá.

### Acessibilidade e mobile
- Cada opção do catálogo é um `input` real dentro de uma `label`: teclado,
  leitor de ecrã e estado «selecionado» passam a vir da semântica. O
  destinatário (Aluno/Grupo/Turma) passou de três botões distinguidos só por
  cor a um grupo de rádios. Alvos de toque a 44px nos que são só ícone.
  A página é utilizável a 390px sem scroll horizontal.

## [0.148.0] — 2026-09-20

Fundação de «Estratégias e Medidas»: separa o **conceito pedagógico** do
**enquadramento legal**, para que a lei possa mudar sem reescrever registos
antigos. Não é ainda a reformulação visual da página.

### Adicionado
- **Catálogo legal completo do regime em vigor.** O catálogo representava 9 das
  15 medidas do Decreto-Lei n.º 54/2018 (na redação dada pela Lei n.º 116/2019 e
  pelo Decreto-Lei n.º 62/2023). As seis em falta não eram opcionais: eram
  **irregistáveis** — enriquecimento curricular e promoção do comportamento
  pró-social (artigo 8.º), percursos curriculares diferenciados (artigo 9.º),
  frequência do ano de escolaridade por disciplinas, plano individual de
  transição e desenvolvimento de metodologias e estratégias de ensino
  estruturado (artigo 10.º). Cada medida passa a citar o artigo, o número, a
  alínea e a designação literal do diploma.
- **Famílias de intervenção** (`CatalogueFamily`): medida de suporte ·
  estratégia pedagógica · adaptação ao processo de avaliação · apoio ou recurso.
  A página mostrava as quatro lado a lado como se fossem a mesma coisa —
  «Apoio à planificação textual» não é medida sob diploma nenhum. A família é a
  **leitura de um enquadramento**, não uma propriedade do item: sem lei
  aplicável nada é medida legal. Uma sugestão continua estratégia até o
  professor a confirmar.
- **Enquadramento legal versionado.** Cada versão declara título, diploma,
  vigência e estado (proposta · publicada e ainda não em vigor · em vigor ·
  histórica), e diz ela própria em que nível põe cada medida e onde a nomeia.
  Uma versão que não esteja em vigor **nunca é aplicada**, mesmo que esteja
  registada — o guarda está no registo de enquadramentos e não em cada chamada.
- **Adaptação ao processo de avaliação: «Instrumentos de apoio à classificação
  — dislexia e perturbação da linguagem».** Deliberadamente **sem nível**:
  aplicá-la não diz nada sobre se o aluno está abrangido por medidas
  universais, seletivas ou adicionais.

### Alterado
- **«Reforço das aprendizagens» → «Antecipação e reforço das aprendizagens»**, a
  designação que o artigo 9.º, alínea d) usa. O código com que o registo é
  guardado **não mudou**.
- **O nível da medida deixa de ser escolhido à mão.** Era pedido ao professor
  que escolhesse «Seletiva» e depois «Apoio tutorial» — repetir algo que a lei
  já decidiu, e deixar os dois discordarem. Passa a ser derivado da medida, na
  página e no servidor. O nível enviado por um cliente antigo continua aceite,
  mas é verificado.
- **Vigência temporal real.** Um enquadramento vigorava «desde sempre»; passa a
  responder pelos seus limites, ambos **inclusivos** (`validUntil` é o último
  dia de vigência, não o primeiro de não-vigência). Uma intervenção datada antes
  de 2018-07-07 resolve para **nenhum** enquadramento — o regime não existia — e
  o registo continua editável.
- **Duas versões a reclamar a mesma data falham alto** em vez de se escolher a
  primeira da lista. Uma data é regida por exatamente um regime; responder pela
  ordem de um array faria a leitura jurídica de um registo depender da ordem por
  que alguém escreveu código.

### Preservação histórica
- **O nível fica guardado** — não é redundância, é o retrato de como a lei lia
  aquela medida naquela data. Recalculá-lo na leitura reclassificaria registos
  antigos no dia em que a lei mudasse.
- **A versão aplicável fica carimbada** no registo (`legal_framework_code`). A
  leitura continua a resolver pela data da intervenção, **nunca por hoje**; o
  carimbo é o que torna uma resolução errada detetável em vez de silenciosa. Um
  enquadramento preservado nunca é re-carimbado.
- **A designação do tipo fica carimbada** (`intervention_type_label`). O rótulo
  de um grupo num relatório vinha do catálogo ao vivo, por isso renomear uma
  designação reescrevia a forma como registos feitos anos antes eram descritos,
  na primeira vez que alguém regerasse o relatório. Passa a ser retrato
  primeiro, catálogo atual como recurso — que é o que todos os relatórios
  fizeram para todos os registos até agora, por isso nada regride num registo
  anterior à coluna. O **agrupamento continua a ser pelo código**: dois registos
  do mesmo tipo não se separam por terem sido escritos em momentos diferentes.

### Notas técnicas
- Migrations **aditivas**: `interventions.legal_framework_code`,
  `intervention_support_measures.legal_framework_code` e
  `interventions.intervention_type_label`, todas nullable; o `CHECK` do catálogo
  alargado de 9 para 15 códigos. Nada é apagado, renomeado ou reescrito.
- O `down()` **recusa-se** quando existem medidas registadas com os códigos que
  a versão anterior do catálogo não conhece, e nomeia-os. Apagar registos reais
  para desfazer uma alteração de esquema não é opção.
- A recuperação do retrato da designação só toca em linhas onde ele está
  provavelmente lá (o `title` é exatamente uma designação que esta aplicação
  gerou para aquele tipo). Texto do professor e marcadores de importação ficam
  a null: um retrato errado é pior do que nenhum — nenhum recorre ao catálogo,
  um errado imprime uma categoria que o registo nunca teve. Foi assim que
  «Legado sem dominio» chegou uma vez a um documento impresso.
- `ValidityWindow::covers()` é a única implementação da vigência, e uma função
  pura em vez de um *trait*: um *trait* herda as assinaturas estreitadas da
  classe que o usa, e o ramo do nulo ficaria morto num sítio e vivo noutro.
- Backup sobe a `schema_version` **12** para transportar o carimbo do
  enquadramento. Ausente num backup mais antigo ⇒ null, que significa o mesmo
  que significava antes de o carimbo existir.
- O catálogo passa a enviar um bloco `presentation` por item (família, nível,
  diploma, artigo, vigência, designação legal) — o contrato que a camada de
  apresentação declara e prefere à derivação que faz hoje.
- **Sem alterações** em IA/Gemini, documentos legais públicos ou composição
  comercial. A proposta de revisão do regime **não** está codificada e nenhuma
  data lhe é atribuída em lado nenhum: continua a ser uma proposta, não
  legislação em vigor.
- Documentação: [docs/legal-frameworks.md](docs/legal-frameworks.md).

## [0.147.0] — 2026-09-17

### Adicionado
- **Fecho rápido de aulas na semana.** Fechar a aula deixou de obrigar a abrir
  cada aula. Na Lista e no Horário, uma aula **aberta que já começou** mostra um
  botão discreto **«✓ Lecionada»** e um menu **«•••»** com **«Professor
  ausente»** e **«Turma em outras atividades letivas»**. O sistema sugere; o
  professor confirma — **nada é marcado por ter passado a hora**.
  - «✓ Lecionada» usa o mesmo pedido da página da aula: **sem rascunho de
    faltas fica «Sem faltas»**; com rascunho, consolida-o.
  - Os dois resultados abrem o mesmo diálogo da página da aula, agora um
    componente partilhado (`LessonOutcomeDialog`) e um só por página.
  - Aula futura: estado normal, sem ação. Aula em curso: estado normal +
    «✓ Lecionada». Aula **terminada e ainda aberta** (hoje ou num dia anterior):
    aviso âmbar com ícone **«Aula terminada · Confirmar estado»**.
  - No telemóvel há um só botão de 44px, **«Fechar aula»**, que abre um menu
    com as três ações em itens de 44px.
- **Lote rápido.** No modo de seleção só as aulas fecháveis têm caixa (nas duas
  vistas — o Horário aceitava qualquer aula); uma barra fixa mostra **«N aulas
  selecionadas»** e **«Marcar selecionadas como lecionadas»**, que abre a
  pré-visualização existente com a lista, as não elegíveis e o motivo, e quantas
  ficam com **«Assiduidade por registar»** (o lote não presume presenças).

### Alterado
- **O estado da aula concorda com «aula».** «Preparado» → **«Preparada»** e
  «Lecionado» → **«Lecionada»** na semana e na página da aula. O estado dos
  instrumentos («Preparado») não muda.
- Sai o botão **«Selecionar todas»**: selecionar tudo às cegas era o contrário
  de confirmar aula a aula.

### Notas técnicas
- A regra de tempo é apresentação pura e testável:
  `lessonQuickCloseState(lesson, now)` / `isQuickClosable` em `lib/lessons.ts`,
  com um `now` reativo atualizado a cada minuto. O servidor mantém exatamente as
  permissões e recusas que já tinha.
- Sem migrations, sem endpoints nem eventos de auditoria novos, sem pedidos por
  cartão: as categorias de ausência chegam uma vez com a semana
  (`absenceReasons`).
- Testes: `QuickCloseLessonsTest` fixa as duas semânticas de assiduidade
  (cartão vs. lote), autorização, resultados e lote sem escrita em aulas alheias
  ou fechadas; Vitest para a derivação temporal e para a página da semana, com
  relógio congelado.

## [0.146.5] — 2026-09-17

> **Número reservado.** A 0.146.4 fica para o hotfix mobile/login preparado em
> paralelo; esta release não a reivindica.

### Alterado
- **«Aulas e Sumários» encontra-se à primeira.** O destino mais repetido do dia
  era um item igual aos outros, com um livro aberto genérico — o mesmo ícone que
  a barra de contexto usa para «Disciplina». Passa a ter um **estado de
  prioridade** distinto do estado ativo: barra fina azul na margem esquerda e um
  fundo ligeiramente mais claro, sem animação, badge nem cor de alerta. Quando o
  professor está em Aulas, o **ativo sobrepõe-se** — preenchimento, peso e texto
  âmbar, e a barra passa a âmbar. A marca é um pseudo-elemento do próprio botão,
  por isso sobrevive ao menu colapsado (só ícone) e à folha móvel. A prioridade
  é um dado de `config/navigation.php` (`priority`), transportado pelo
  `NavigationBuilder`; não há verificação de plano no cliente e a visibilidade
  continua decidida pelo módulo `lessons`. Posição no menu inalterada.
- **Ícone `Presentation`** (quadro de aula, da mesma biblioteca Lucide) em vez de
  `BookOpen`.

### Adicionado
- **«Aulas de hoje» no Painel do Professor**, logo abaixo da saudação: um
  acesso pequeno para `/lessons`, que já abre a semana corrente com o dia de
  hoje selecionado — sem rota nova. Só aparece com o módulo `lessons` com
  escrita (em consulta não há sumário a registar). É o único link para as aulas
  no painel.

Sem migrations. Legal e comercial sem alteração.

## [0.146.4] — 2026-09-17

### Corrigido
- **No telemóvel, quem já tem conta entra sem passar pelo registo.** Abaixo de
  640px a barra só mostrava «Experimentar»; o «Entrar» era o último link do
  menu e, com sessão iniciada, o menu não tinha painel nenhum — o caminho
  natural era Experimentar → Criar conta → «Já tem conta? Entrar». O menu
  abre agora com a ação de conta no topo: **«Entrar»** para visitantes,
  **«Ir para o painel»** para quem tem sessão (nunca os dois), com 44px de
  toque, fecha ao navegar e faz scroll em ecrãs baixos. A 360px a barra
  passava 13px além do ecrã (logótipo + «Experimentar» + menu): abaixo de
  380px o logótipo desce para h-6 e os espaços apertam. O desktop fica igual.
- **«Já tem conta? Entrar» no registo** fica separado do texto legal, com mais
  contraste e área de toque de 44px, sem competir com «Criar conta». Copy legal
  sem alteração.

## [0.146.3] — 2026-09-16

### Corrigido
- **Aulas materializadas fora da vigência do horário deixam de ficar stale.**
  Alterar `starts_on`/`ends_on` de um tempo do horário (edição no lugar,
  revisão versionada ou fecho do tempo) só mexia no tempo — uma aula já
  materializada e agora fora da vigência ficava para sempre na semana,
  como aconteceu com a 8F-AP (sexta 12:20–13:10): a "Lição 2" de 18/09
  continuava em «Aulas e Sumários» depois de a vigência passar a 21/09.
  `ReconcileLessonsWithSlotValidity` remove as aulas do tempo que ficaram
  fora da nova vigência, abertas e sem conteúdo pedagógico (sem resultado,
  sem sumário, sem plano, sem assiduidade), e renumera a turma; uma aula
  fechada, ou com sumário/plano/faltas, nunca é tocada. Corre dentro da
  transação de `LessonScheduleController::update()`/`destroy()` e de
  `MaterializeLessonsForRange`, com a turma bloqueada como qualquer outra
  operação que renumera — reabrir a semana também não recria a ocorrência.
  Não é um cancelamento: a ocorrência deixou de pertencer ao horário, e por
  isso nenhuma `CancelledLessonOccurrence` é criada.

## [0.146.2] — 2026-09-15

### Corrigido
- **Sumário órfão numa aula fechada por «Professor ausente» ou «Turma em
  outras atividades letivas» já não fica preso.** `RecordLessonOutcome` limpa
  agora o sumário da própria ocorrência na mesma transação, mesmo quando
  `ShiftLessonPlanning` não tinha nada para deslocar (uma linha totalmente em
  branco ficava para trás). E `ClearLessonSummary` — que recusava sempre uma
  aula fechada — passa a distinguir `Lesson::isClosed()` de
  `Lesson::isTaught()` (novo método): só uma aula efetivamente lecionada
  continua a recusar; uma aula histórica nesse estado com um sumário
  remanescente (anterior à distinção, ou de importação) pode limpá-lo mesmo
  fechada. O planeamento, o motivo, a numeração e a data/hora da ocorrência
  não são tocados. A Lista/Horário (`WeeklyLessonsQuery`) seguia ainda a
  regra antiga (`isClosed()`) em `can_clear_summary`, divergindo do que a
  página da aula e o backend já permitiam — corrigido para `isTaught()`
  também aí, e coberto por teste que marca lecionada e confirma que o
  sumário nunca é tocado nesse caminho.

## [0.146.1] — 2026-09-15

### Corrigido
- **Aula com resultado registado deixa de parecer pendente.** Depois de registar
  «Professor ausente» ou «Turma em outras atividades letivas», o cartão mostrava
  ao mesmo tempo «Preparado» e o resultado. O domínio já fechava a ocorrência
  numa só operação (`Lesson::isClosed()`, rascunhos de falta descartados,
  planeamento deslocado, lote e «lecionada» recusados) — o defeito era só de
  apresentação: `status` (preparação) e `outcome` (resultado) eram pintados
  lado a lado. Agora há um único estado por aula, derivado uma vez em
  `lessonDisplayState` (`resources/js/lib/lessons.ts`): o resultado da
  ocorrência, se existir; senão a preparação. Aplicado na Lista, no Horário
  (grelha e vista de dia móvel) e no cabeçalho da página da aula.
- **Cor própria para cada resultado**, pela paleta da casa (`statusTone`):
  professor ausente âmbar, turma noutra atividade violeta (novo tom `violet`
  em `qualitativeToneClasses` e `TONE_COLOURS`, nunca devolvido por
  `qualitativeToneFor`). O painel do resultado na página da aula segue a mesma
  cor. O rótulo continua por extenso — a cor é reforço.

### Testes
- `LessonOutcomeTest::a_prepared_lesson_closed_as_external_activity_is_final_in_one_step`
  (rascunhos, assiduidade, planeamento sem sobrescrever, «lecionada» e lote
  recusados, payload semanal).
- Vitest: `lessons.test.ts`, `statusTone.test.ts`, `lessons/Index.test.ts`
  (Lista = Horário, seleção em lote), `lessons/Show.test.ts`.

Sem migrations. Privacidade, DPA e Termos sem alteração.

## [0.146.0] — 2026-09-15

### Adicionado
- **Resultado real da aula.** `lessons.outcome` separado de `status`: `null` (ocorrência ainda não fechada), `taught`, `teacher_absent` e `class_external_activity`. Na página da aula, «Não houve aula» regista **Professor ausente** (motivo só por categoria: Formação, Serviço oficial, Outro; sem texto livre) ou **Turma em outras atividades letivas** (descrição curta opcional, até 160 caracteres). «Marcar como lecionada» passa a gravar também `outcome = taught`.
- **Professor ausente**: não numera, não conta como lecionada, a assiduidade não se aplica (os rascunhos de falta são descartados e o registo é recusado). **Turma em outras atividades letivas**: numera e conta como lecionada para o serviço docente, mas não como desenvolvimento efetivo da disciplina; a assiduidade também não se aplica.
- **Planeamento desloca-se A→B→C** (`ShiftLessonPlanning`), numa só transação e com a turma bloqueada: o planeamento (sumário previsto, recursos, TPC, notas) desce uma posição na sequência do mesmo público (turma inteira ou grupo) até à primeira aula sem planeamento. Cada planeamento existe no fim exatamente uma vez. Sem aula seguinte gravada, materializa a próxima ocorrência do horário; sem ocorrência até ao fim do ano letivo, fica como **Planeamento pendente** em `lesson_plans.planned_summary` da última aula da cadeia, e aparece na página da aula.
- **T1/T2 parcial**: se T2 fica sem aula por ausência do professor, a lição (`lesson_unit_key`) passa à ocorrência aberta seguinte de T2 e cada uma das seguintes recua uma. T1 mantém a sua lição e os grupos podem ficar temporariamente dessincronizados, sem nenhum alinhamento por data.
- **Relatório de turma, secção «Aulas previstas e lecionadas»** (`class_lessons`, módulo `lessons`, não reescrevível): aulas previstas, contabilizadas como lecionadas, com desenvolvimento efetivo da disciplina, professor ausente, turma em outras atividades letivas e por registar, com detalhe cronológico. O motivo da ausência nunca entra no relatório.
- Auditoria: `lesson.outcome_recorded` guarda o resultado, a categoria do motivo, booleanos e contagens. Nunca guarda a nota nem outro texto.

### Corrigido
- **Os rascunhos de falta contavam nos totais de assiduidade.** `ClassAttendanceSummary` e `StudentAttendanceHistory` passam a contar só linhas de aulas com `attendance_recorded_at` e com a assiduidade aplicável. «Por registar» só inclui aulas lecionadas.

### Regras
- Os resultados registam-se por ordem: se uma aula posterior do mesmo público já está fechada, o pedido é recusado antes de qualquer escrita. Uma aula com assiduidade consolidada não pode ficar sem assiduidade aplicável. Uma aula fechada com qualquer resultado não pode ser eliminada nem ter o sumário limpo, não entra no lote «marcar como lecionadas», bloqueia «Inserir aula» e não recebe sequências aplicadas. Se a renumeração mexesse no número de uma aula lecionada, a operação inteira reverte.

### Migrations e backup
- `2026_11_10_000700_add_outcome_to_lessons_table`: cinco colunas nullable (`outcome_recorded_by` com FK `nullOnDelete`), sem CHECK constraints. Backfill `status = taught` → `outcome = taught`. Reversível.
- Backup **`schema_version` 11**: `lessons[].outcome`, `outcome_reason`, `outcome_note`, `outcome_recorded_at` e `outcome_recorded_by_email`. Um backup v≤10 lê `status = taught` como `outcome = taught`. As combinações inválidas (motivo em texto livre, motivo ou nota no resultado errado, assiduidade consolidada sem assiduidade aplicável) tornam a linha `invalid`. Round-trip, compatibilidade v10 e restauro noutra organização testados.

### Sem alteração
### Legal
- **Política de Privacidade (em vigor a 2026-09-15)**: em «Dados do professor», informação operacional da atividade letiva — o resultado de cada aula e, quando aplicável, a categoria de ausência, escolhida entre opções fechadas e sem texto livre sobre o motivo pessoal. Em «Dados dos alunos», os dados pedagógicos incluem o resultado de cada aula e a indicação e descrição curta opcional de atividade letiva da turma.
- **Acordo de Tratamento de Dados (em vigor a 2026-09-15)**: as categorias de dados incluem o resultado da ocorrência da aula e a atividade letiva da turma, e referem a categoria operacional de ausência do professor como não constituindo categoria especial. Finalidade, duração, instruções, subcontratantes e retenção sem alteração.
- **Termos**: sem alteração (2026-09-03), protegidos por hash em teste.
- UI: junto à descrição da atividade, «Evite incluir dados pessoais desnecessários.»

### Sem alteração
- Composição comercial, IA e fórmulas de avaliação.

## [0.145.4] — 2026-09-15

### Corrigido
- **O Horário do Professor mostrava blocos de turmas arquivadas e versões ainda por entrar em vigor.** Caso reportado: «AE 8.º F Experiência para arquivo», sexta 12:20–13:10, aparecia no horário atual (os dados de produção do registo #23 ficam por confirmar). Causa no código: `TeacherTimetableController` escolhia as turmas só por `taughtBy()`, sem olhar ao arquivamento, e dos blocos só filtrava `ends_on >= hoje`, ignorando `starts_on`. Arquivar uma turma não fecha os seus blocos (nem deve, o histórico fica), por isso o bloco aberto continuava a aparecer. A cor vermelha era só o tom `rose` da paleta por posição, sem relação com o estado.
- **A regra passou a ser temporal e por ocorrência.** Um bloco aparece numa semana se, no dia da sua ocorrência nessa semana, `starts_on ≤ dia ≤ ends_on` (NULL = aberto, a mesma regra da materialização) **e** a turma ainda não estava arquivada nesse dia (`archived_at`, no fuso da organização). Uma versão substituída e a sua substituta nunca aparecem juntas; uma versão futura só aparece a partir da semana em que entra em vigor; turmas de apoio válidas aparecem como qualquer outra. A decisão é pelos dados, nunca pelo rótulo nem pela cor. Fronteiras: `starts_on` e `ends_on` são inclusivos; como arquivar grava a hora do momento, uma turma arquivada num dia já não aparece na ocorrência desse mesmo dia (aparece até à véspera).
- **«Configurar manualmente» oferecia turmas arquivadas.** A lista do Horário do Professor é agora configuração operacional atual: só turmas não arquivadas (`archived_at` nulo), incluindo turmas de apoio ativas. O horário semanal continua a ser uma projeção temporal e pode mostrar uma turma arquivada numa semana em que ainda estava ativa, mas essa turma não volta a ser configurável. O teste que exigia que esta lista fosse igual à do seletor `classes.schedule-setup` foi substituído por testes das duas semânticas.

### Adicionado
- **Navegação por semana no Horário do Professor** (`/timetable?week=AAAA-MM-DD`, qualquer dia normaliza para segunda; por omissão a semana atual): «Semana anterior», «Semana atual», «Semana seguinte», e a data em cada coluna. Uma semana histórica mostra o que vigorava então — incluindo turmas depois arquivadas. Uma semana sem blocos diz «Sem aulas nesta semana».

### Sem alteração
- Nada é apagado: turmas, blocos, aulas, sumários e assiduidade ficam intactos; a correção é só de projeção. A página continua a não escrever nada. Sem migrations, backup `schema_version` 10, legal, IA e comercial.

## [0.145.3] — 2026-09-15

### Corrigido
- **`lapis:renumber-lessons` classificava como AMBÍGUA uma turma com um tempo de horário obsoleto.** Caso real: no 8.º F, o tempo de sexta de T1 terminou a 08/09 e nunca teve aulas, e o de quarta que o substituiu foi criado sem `starts_on`. Causa: `SplitLessonKeyInference` contava todos os tempos de grupo da turma. A verificação de versões sucessivas exige que o sucessor tenha `starts_on`, por isso o tempo antigo contava como segundo tempo semanal de T1. Agora um tempo **expirado** (`ends_on` antes de hoje, em Lisboa), **sem aulas** e **sem vínculo** fica fora da inferência: não é ligado, não cria ambiguidade e continua no histórico. Um tempo expirado com aulas continua a contar, porque essas aulas precisam da linhagem, e um tempo com `split_lesson_key` explícito também, para o vínculo ser preservado. Dois tempos do mesmo grupo em vigor ao mesmo tempo continuam a ser AMBÍGUO.

### Sem alteração
- Regra de `split_lesson_key`/`lesson_unit_key`, numeração normal, horário, backup `schema_version` 10, legal, IA e comercial. Sem migrations. **Depois do deploy**, repetir `lapis:renumber-lessons --class=ID` sem `--apply`.

## [0.145.2] — 2026-09-14

### Corrigido
- **T1 e T2 recomeçavam a numeração das aulas.** Uma turma com Lições 1, 2 e 3 via a primeira aula de T1 e a de T2 aparecerem as duas como «Lição 1». Causa: `LessonNumbering` numerava por (turma, grupo), como se cada desdobramento fosse uma turma. A numeração pertence agora à **turma**: uma aula da turma inteira consome um número; as aulas de T1 e T2 que correspondem à mesma lição partilham um número; a aula seguinte da turma continua no número a seguir (1, 2, 3, T1 4, T2 4, 5).
- **Equivalência T1/T2 explícita, nunca inferida da data.** Tempos do horário de grupos com o mesmo `recurring_lesson_slots.split_lesson_key` são a mesma lição. Cada aula de grupo desses tempos fica ligada UMA vez a uma lição (`lessons.lesson_unit_key`): junta-se à lição mais antiga do vínculo a que falte o seu grupo, ou abre uma nova. Um feriado ou cancelamento que só apanhe um grupo não quebra a identidade — a aula seguinte desse grupo é a lição que ficou por dar. Uma aula extra de um tempo sem vínculo é uma lição própria. Suporta T1+T2+T3. Uma aula já ligada nunca muda de lição. Turmas de apoio são outra `SchoolClass` e mantêm sequência própria.
- Materialização, «Inserir aula» e eliminação ligam e renumeram a turma inteira. O deslocamento de «Inserir aula» continua por (turma, grupo) e cada aula deslocada leva a sua lição consigo. A pré-visualização recusa, sem escrever nada, o que a execução recusaria, e mostra o número real de destino. `DeleteLesson` bloqueia a turma antes de renumerar. O plano B da materialização (semana antiga depois de aulas lecionadas) fica registado em `lessons.numbering.out_of_order_fallback`. No funcionamento normal uma aula lecionada continua a nunca mudar de número.

### Adicionado
- **Horário — «Mesma lição que…»**: ao configurar um tempo de grupo, escolhe-se o tempo do outro grupo que é a mesma lição (sugestão pré-selecionada quando há exatamente um tempo de outro grupo sem par). A lista do horário mostra «Mesma lição que T2 · terça-feira 11:00». Desligar só vale para o futuro.
- **`php artisan lapis:renumber-lessons [--apply] [--class=ID]`** — correção histórica controlada. Por turma classifica **SEM GRUPO**, **JÁ LIGADO**, **EMPARELHAMENTO INEQUÍVOCO** (cada grupo com uma só linhagem de tempo e pelo menos dois grupos) ou **AMBÍGUO**. Nas ambíguas não escreve nada — nem vínculos nem números — e reporta. Sem `--apply` só lista «Lição X -> Lição Y» (ids, datas, grupo por id — sem nomes); com `--apply` grava vínculos e números, **aulas lecionadas incluídas** (autorizado para esta correção). Idempotente. **Correr uma vez depois do deploy**, primeiro sem `--apply`.
- Centro de Ajuda: «Escrever o sumário de uma aula» explica a numeração das turmas desdobradas e o vínculo no horário.

### Migrations e backup
- `2026_11_10_000600_add_split_lesson_keys`: duas colunas nullable e dois índices só da chave (um índice `(class_id, …)` passaria a servir a FK e o rollback em MySQL falharia com 1553), sem backfill; reversível.
- Backup **`schema_version` 10**: `recurring_lesson_slots[].split_lesson_key` e `lessons[].lesson_unit_key` (ausentes em backups antigos ⇒ null). Round-trip testado.

### Sem alteração
- Composição comercial, Termos, Privacidade e DPA sem alteração. Chaves opacas, sem dados pessoais.

## [0.145.1] — 2026-09-14

### Corrigido
- **«Registo de atividade» abria um 403 numa conta Pro.** A causa não era o Pro sem um direito: `audit_log` é Institucional por composição (EntitlementsSeeder, comparação pública de planos). O Painel mostrava o link a todos os planos, e o bloqueio chegava como HTML de erro, que o Inertia desenha no seu modal técnico.
- **Módulo não incluído no plano** — uma visita de página a um módulo bloqueado responde 403 com uma página amigável («Esta funcionalidade não está incluída no plano atual.», «Voltar ao painel», «Ver planos» para o responsável) em vez do modal «403». Pedidos JSON e escritas continuam a receber o 403 simples.

### Adicionado
- **«Minha atividade»** (`/activity`) — as ações do próprio professor na organização atual, em todos os planos. Propriedade da plataforma, como a exportação dos próprios dados: sem chave de módulo, sem nova PlanVersion, sem migration. Filtra sempre por `causer_id`, também para o responsável.
- **«Auditoria da organização»** (`/activity/organization`) — a vista transversal que existia em `/activity`, com o mesmo gate `module:audit_log` (Institucional) e a mesma visibilidade. Aparece no Painel e no menu Instituição (responsável) só a quem tem `audit_log`.
- Nomes em português para os eventos do registo; um evento sem nome mostra «Ação registada», nunca a chave técnica.
- Centro de Ajuda: artigo «Minha atividade e auditoria da organização».
- **Cobertura do registo de atividade** — novos eventos no `audit_events` existente: turmas (`class.created/updated/activated/archived/restored/deleted`), grupos T1/T2 (`class_group.*`), inscrições (`enrollment.created/updated/removed/process_numbers_updated/support_reused`, `roster_import.confirmed`), sumário guardado de novo (`lesson.summary_saved`), elementos de avaliação (`instrument.created/updated/deleted/cancelled/cancellation_reverted/correction_completed/correction_reopened`), notas (`scores.recorded`, um por gravação com alterações, também na importação de grelhas), avaliações intercalares (`interim_assessment.*`), registos (`record.created/updated/deleted`, lote de trabalho de casa), autoavaliações (`self_assessment.recorded`). Registados depois da escrita bem-sucedida (dentro da transação onde existe), um por pedido, só com ids e contagens — nunca nomes de alunos, notas ou texto de observações. Sem eventos para páginas, pesquisas, filtros ou rascunhos.

### Composição comercial
- **Sem alteração.** Base, Pro e Institucional mantêm as mesmas PlanVersions; `audit_log` continua só no Institucional.

## [0.145.0] — 2026-09-13

### Documentos legais

- **Política de Privacidade e Acordo de Tratamento de Dados:** a lista de dados
  pedagógicos passa a nomear «aulas e sumários, assiduidade por aula
  (presente/falta)». Alteração de transparência, sem nova finalidade, prazo,
  fundamento ou subcontratante; Termos sem alteração. Datas de entrada em vigor
  por decidir antes do deploy.

### Adicionado

- **Assiduidade por aula (Presente / Falta).** Na página da aula, logo a seguir
  ao sumário, a área «Assiduidade» lista os alunos da aula (fotografia, n.º,
  nome) com um só controlo: «Falta». O professor assinala apenas quem faltou.
  - **Rascunho antes de lecionar.** «Guardar» grava as faltas assinaladas junto
    com o sumário. Um aluno sem falta assinalada ainda NÃO é uma presença
    confirmada — só existem linhas `absent` enquanto `lessons.attendance_recorded_at`
    é NULL.
  - **Consolidação em «Marcar como lecionada»**, na mesma transação e com o
    mesmo lock: falta assinalada ⇒ Falta; restantes alunos elegíveis ⇒ Presente;
    aula ⇒ Lecionada. Qualquer falha (ex.: falta em rascunho de um aluno que já
    não pertence à aula) reverte tudo e é mostrada ao professor, nunca um 500.
    Sem botão extra de confirmação.
  - **Correção posterior** aluno a aluno (Presente ↔ Falta), sem reabrir a aula:
    `updated_by` na linha e `lesson.attendance_corrected` no `audit_events`.
  - **Quem entra na aula** (`LessonAttendanceRoster`): inscrições da turma na
    data da aula (Lisboa); numa aula de grupo, só as pertenças em vigor nesse dia;
    turmas de apoio pela mesma regra. Não usa `ClassRoster::on()`, que filtra o
    estado de HOJE. Uma inscrição terminada sem `left_on` é ambígua: fica fora e
    a página diz quantas. A lista consolidada é um instantâneo — alunos inscritos
    depois não aparecem retroativamente.
  - **Lote «Marcar lecionadas»** só consolida as aulas com faltas já assinaladas;
    as outras ficam lecionadas com «Assiduidade por registar» (o diálogo diz
    quantas) e regista-se depois na página da aula. Nunca se presume presença.
  - **Aulas antigas** ficam «Assiduidade não registada». Nada é convertido.
  - **Evolução do aluno:** cartão «Assiduidade» (aulas com registo, presenças,
    faltas, sem registo, e lista cronológica). **Relatórios:** secções
    `class_attendance` e `student_attendance` («Assiduidade»), módulo `lessons`,
    fora da reescrita por IA. Na lista semanal, «N falta(s)» / «Sem faltas» nas
    aulas registadas.
  - **Não é enviada a IA.** Nenhum payload de IA lê assiduidade.
  - Remover uma inscrição com assiduidade é recusado pela guarda existente
    (`EnrollmentHistory`: «assiduidade»).
- Centro de Ajuda: novo artigo «Registar faltas numa aula» (`lessons.attendance`);
  `lessons.summary` remete para ele.

### Migrations

- `2026_11_10_000400_create_lesson_attendances_table` — `lessons.attendance_recorded_at`/`_by`
  e `lesson_attendances` (único por aula × inscrição; CHECK de estado em MySQL). Reversível.
- `2026_11_10_000500_let_imported_lessons_keep_an_unresolved_author` — `lessons.created_by`,
  `lesson_plans.created_by` e `cancelled_lesson_occurrences.cancelled_by` passam a aceitar NULL
  (autor não resolvido num restore, a mesma política de 2026_09_22). `down()` recusa se houver NULL.

### Backup — `schema_version` 9

- **A assiduidade não desaparece num restore.** O conjunto mínimo coerente entra no backup
  canónico: `class_groups`, `class_group_memberships` (a audiência de uma aula de grupo),
  `recurring_lesson_slots` e `cancelled_lesson_occurrences` (sem eles, a materialização
  duplicava aulas restauradas e ressuscitava as canceladas), `lessons`, `lesson_summaries` e
  `lesson_plans` (a mesma entidade), e `lesson_attendances`. `student_id` deriva da inscrição
  resolvida, nunca do ficheiro.
- Plano (`BuildLessonsPlan`) com as classificações de sempre. Uma aula existente nunca absorve
  a assiduidade do backup nem ganha linhas novas num instantâneo já consolidado (`conflict`).
  Um filho cujo pai (grupo, tempo, aula, inscrição) não se resolve ou está em conflito não é
  escrito — uma aula de T1 nunca passa a aula da turma inteira.
- Restore para turma existente liga a assiduidade às inscrições existentes (mapa próprio; o
  `byUlid` de `writeEnrollments` só tem inscrições novas — dívida registada em `docs/status.md`).
- Autores que não são quem importa ficam NULL, com aviso. Backups ≤ 8 continuam válidos e
  restauram sem aulas.
- Centro de Ajuda: «Exportar os seus dados» diz o que passa a ser incluído.

### Limitações conhecidas

- Fora de âmbito: faltas justificadas/injustificadas, atrasos, comunicação a
  encarregados, limites legais, exportação Inovar.

## [0.144.1] — 2026-09-13

### Corrigido

- **Eliminar uma disciplina em uso dava 500.** `classes`, `assessment_profiles`,
  `domains` e `lesson_sequences` chegam a `subjects.id` com chaves estrangeiras
  RESTRICT, e o `SubjectController::destroy` apagava sem perguntar. Passa a
  perguntar primeiro (`SubjectUsage`): uma disciplina em uso é recusada com uma
  mensagem que diz onde está a ser utilizada, sem SQL e sem cascata. A
  `report_library_entries` (`nullOnDelete`) também bloqueia — apagar tiraria em
  silêncio a restrição de disciplina a estratégias escritas por alguém. O
  botão fica desativado na lista; o servidor continua a ser a autoridade, e uma
  corrida entre verificação e DELETE dá a mesma mensagem, não um 500.
- **Uma turma criada por engano obrigava a arquivar e esperar três anos.** Uma
  turma **em preparação** (nunca ativada — não há caminho de volta de «Ativa»)
  pode ser eliminada logo, com confirmação forte, quando só tem preparação:
  inscrições sem história, grupos T1/T2, horário e as aulas materializadas desse
  horário ainda sem conteúdo. Sai tudo na mesma transação
  (`SchoolClassHistory::clearPreparation`). Bloqueiam elementos de avaliação,
  registos, medidas, intercalares, autoavaliações, relatórios, exportações da
  pauta, migrações de perfil, alunos com história e aulas lecionadas,
  preparadas ou com sumário/planificação. Nunca apaga um `Student`, identidade,
  fotografia ou a inscrição do aluno noutra turma. Turmas ativas e arquivadas
  seguem a regra de retenção de sempre.
- **«Turmas arquivadas» parecia um título sobre as turmas ativas.** Era só a
  ligação discreta para a outra lista; o filtro já estava certo. Passa a botão
  «Ver turmas arquivadas»; a vista de arquivadas tem título próprio e o botão
  «Voltar às turmas» no topo (e no fim, numa lista longa).
- **«Concluir» saía do ecrã numa lista longa de alunos.** Repetido no fim da
  lista, com o mesmo destino e sem mutação.
- **«Voltar às aulas da semana» só existia no topo do sumário.** Repetido no fundo
  da página; leva à semana da própria aula, não guarda nem muda o estado, e
  passa pela mesma guarda de alterações por guardar.

### Adicionado

- **Origem e n.º na turma de apoio.** Por baixo do nome aparece a turma de
  origem e o n.º do aluno nela («8.º F, n.º 12»); com várias origens aparecem
  todas. Só leitura — a inscrição de apoio não herda o número. Âmbito de
  `ReusableStudents` (inscrição ativa, mesmo ano, turma não arquivada que o
  professor leciona), só turmas regulares.
- **Centro de Ajuda.** Novos artigos «Arquivar, restaurar ou eliminar», «Gerir
  disciplinas» e «Escrever o sumário de uma aula»; «Inscrever um aluno numa
  turma» explica a origem na turma de apoio e o «Concluir».

Sem migrations. Termos, Política de Privacidade e DPA sem alteração.

## [0.144.0] — 2026-09-13

### Adicionado

- **Turmas de apoio (Fase 1).** Ao criar ou editar uma turma há uma opção
  facultativa, «Turma de apoio», desligada por omissão — sem ela nada muda. Uma
  turma de apoio é uma turma como as outras (aulas, horário, sumários,
  inscrições próprias) que pode reunir alunos de várias turmas, sem turma-base.
- **«Adicionar aluno existente».** Na turma de apoio, o professor pesquisa pelo
  nome (sem acentos nem maiúsculas) ou pelo n.º de processo entre os alunos das
  turmas que leciona no mesmo ano letivo, e inscreve-o. É o **mesmo aluno**:
  nome, n.º de processo, pseudónimo e fotografia não são copiados nem criados
  de novo — só nasce a inscrição. A turma de origem fica exatamente como estava.
  Homónimos aparecem separados, cada um com a sua turma, n.º e processo.
  Adicionar e importar alunos novos continua disponível logo abaixo.

### Segurança e privacidade

- A pesquisa nunca sai de «só as minhas turmas»: alunos com inscrição ativa em
  turmas não arquivadas do próprio professor, no ano letivo da turma de apoio.
  Outras organizações e turmas de colegas nunca aparecem, e o servidor volta a
  verificar o aluno escolhido. No máximo 20 resultados, só com nome, turma, n.º
  e processo.
- O mesmo aluno não pode ficar duas vezes ativo na mesma turma — recusado no
  servidor com «Este aluno já pertence a esta turma.».

### Notas técnicas

- Migration aditiva `classes.is_support_class` (boolean, default false, sem
  backfill, reversível).
- A inscrição de apoio entra com a data de hoje (limitada ao ano letivo), para
  que instrumentos e aulas anteriores não passem a contar ao aluno (§11.4).
- Remover da turma de apoio usa as regras de sempre (`EnrollmentHistory`): nada
  do aluno nem das outras inscrições é apagado.
- **Cópia de segurança, `schema_version` 8.** `classes[].is_support_class`
  passa a viajar no backup e é restaurado tal como estava. Um backup antigo,
  sem o campo, continua válido e restaura as turmas como normais; uma turma já
  existente no destino com o valor diferente fica em conflito e nunca é
  sobrescrita. Um backup v8 é recusado por uma versão anterior do Lapispro,
  como sempre acontece a um esquema mais recente.
- Migration `2026_11_10_000300`, a seguir à última existente.
- Centro de Ajuda: «Criar uma turma» e «Inscrever um aluno numa turma»
  explicam a turma de apoio, o aluno existente e a diferença para T1/T2.
- Fora de âmbito: presenças, integração com Estratégias e Medidas, IA. A
  avaliação não muda.

## [0.143.0] — 2026-09-13

### Adicionado

- **Numeração sequencial das lições.** Cada aula passa a ter o seu número —
  «Lição 12» — atribuído pela ordem cronológica real dentro da sequência a que
  pertence, e mostrado na lista, no horário e na página da aula. O âmbito da
  sequência é (turma, grupo): numa turma desdobrada, T1 e T2 avançam a ritmos
  diferentes e cada uma conta a partir de 1, tal como o «sumário anterior» já
  fazia. Uma aula já lecionada nunca muda de número: qualquer operação que o
  exigisse é recusada por inteiro, com a data da aula em causa.
- **Vista Horário, a par da Vista Lista.** Um alternador em cima da semana
  desenha as mesmas aulas como grelha — dias em coluna, blocos por aula, com
  número da lição, turma, grupo, hora e estado. As duas vistas leem exatamente
  as mesmas aulas da mesma consulta, alternar entre elas não vai ao servidor e
  não muda a semana apresentada. No telemóvel a grelha mostra um dia de cada
  vez, com seletor de dia, em vez de cinco colunas ilegíveis.
- **Inserir uma aula no meio de uma sequência.** Quando falta uma aula antes das
  que já estão preparadas, a nova ocupa a próxima ocorrência do horário e as
  seguintes deslocam-se para as ocorrências seguintes — as reais, saltando
  feriados e interrupções letivas, e nunca «mais um dia». Antes de confirmar, o
  professor vê o impacto linha a linha: de que dia para que dia, e de que lição
  para que lição. A operação é atómica e recusa-se por inteiro se tivesse de
  atravessar uma aula já lecionada.
- **Marcar aulas como lecionadas em lote**, por quatro modos: hoje, a semana
  apresentada, as aulas selecionadas na lista ou no horário, ou outro intervalo
  de datas. A confirmação diz quantas vão ser marcadas, quantas foram
  encontradas e quais ficam de fora e porquê. O lote usa a mesma regra de
  domínio do botão individual, e nada é alterado parcialmente em silêncio.
- **«Eliminar aula» e «Limpar sumário»**, como duas ações distintas com duas
  confirmações distintas. Eliminar remove aquela ocorrência e os seus dados sem
  tocar no horário recorrente nem nas restantes aulas; limpar apaga o texto do
  sumário e mantém a aula, as notas do professor, os recursos e o TPC. Nenhuma
  das duas atua sobre uma aula já lecionada.
- **Ler o sumário completo sem sair da lista.** Um «Ver sumário completo» abre o
  texto inteiro no sítio, sem ir ao servidor e sem depender do rato.

### Corrigido

- **Aulas duplicadas por horários sobrepostos.** A chave que protegia as aulas
  inclui o tempo do horário que as gerou, pelo que dois tempos distintos da
  mesma turma à mesma hora produziam duas aulas que ela nunca via — e nada, em
  nenhum caminho, verificava a sobreposição. Passa a haver uma regra única
  (`LessonConflicts`) que compara intervalos, e não igualdade de horas
  (14:10–15:00 e 14:30–15:20 sobrepõem-se), e que sabe quem participa em cada
  um: a turma inteira colide com qualquer grupo seu, um grupo colide consigo
  próprio, e dois grupos diferentes continuam a poder ter aula à mesma hora. O
  horário recusa o tempo sobreposto ao ser gravado, com a mensagem a dizer qual
  é o tempo em conflito; a materialização, que corre sozinha ao abrir a semana,
  salta a ocorrência em vez de rebentar a página.
- **A aula eliminada renascia ao recarregar a semana.** Abrir a semana
  materializa-a a partir do horário, pelo que a ocorrência eliminada voltava a
  ser criada no instante seguinte. Passa a ficar registada como cancelada — só
  aquela ocorrência, nunca a rotina, que continua a produzir todas as outras.
- **Rever um tempo do horário que adquiriu histórico durante a gravação**
  devolvia um erro de tipo em vez da pergunta que faltava responder. O ramo sem
  bloqueio passa a fazer a mesma reverificação que o ramo com bloqueio já fazia.

## [0.142.0] — 2026-09-10

### Adicionado

- **Criação conjunta de medidas pedagógicas.** O formulário de Estratégias e
  Medidas permite pesquisar e escolher até dez tipos, criando um registo
  independente por tipo e assinalando apenas a proveniência comum para poder
  remover o lote completo sem ligar os ciclos de vida.
- **Vários enquadramentos pedagógicos/legais.** Cada intervenção pode guardar
  vários pares de nível e medida de suporte, migrando sem perda o par legado e
  mantendo as colunas anteriores compatíveis durante esta transição.
- Os backups de esquema 7 transportam a proveniência dos lotes e todos os pares
  de medidas de suporte.

### Alterado

- A criação em lote calcula o enquadramento automático separadamente para cada
  registo; decisões manuais continuam a ser feitas na edição individual.

## [0.141.1] — 2026-09-10

### Corrigido

- **Sem scroll horizontal a 390px na página da turma.** A linha de ações do
  cabeçalho (Ativar/Editar/Arquivar turma) e a linha «Adicionar aluno»
  (Adicionar fotos/Importar lista/Concluir) não tinham `flex-wrap`; com um
  terceiro botão a mais em cada uma (Arquivar/Restaurar/Eliminar e Concluir,
  respetivamente), o conteúdo passava a ser mais largo do que o ecrã e
  empurrava a página inteira para o lado. Ambas as linhas passam a quebrar
  para uma segunda linha em vez de forçar overflow.

## [0.141.0] — 2026-09-10

### Adicionado

- **Ciclo de vida da turma: arquivar, restaurar, eliminar em definitivo.** Uma
  turma normal já não pode ser apagada diretamente — primeiro tem de ser
  arquivada (`archived_at`, uma coluna nova e ortogonal ao `status` existente,
  tal como já acontecia com `ClassGroup`). Arquivar não apaga nada e tira a
  turma da lista por omissão sem a esconder de vez: continua acessível, listada
  em «Turmas arquivadas», e pode ser restaurada a qualquer momento sem perder
  história. A eliminação definitiva só fica disponível depois de arquivada e de
  decorridos três anos sobre o fim real do ano letivo (`academic_year.ends_on`
  — nunca `created_at` nem `archived_at`), e só quando a turma já não tem
  nenhuma história pedagógica por proteger (`SchoolClassHistory`, o mesmo
  espírito de `EnrollmentHistory`): uma turma arquivada com alunos, avaliações,
  registos ou relatórios recusa a eliminação com uma frase que diz o que fica,
  em vez de um erro de base de dados.
- **«Concluir» no fim da gestão de alunos e fotos.** Depois de importar a lista
  ou tratar fotografias, a turma tem agora um botão explícito de saída — uma
  navegação simples, sem escrever nada —, em vez de o professor ter de recorrer
  ao menu lateral ou ao botão «voltar» do navegador.

## [0.140.4] — 2026-09-10

### Corrigido

- **A fotografia ampliada deixa de ser cortada.** A moldura do diálogo do
  `StudentAvatar` reserva a sua largura também a partir dos 640px — o
  `DialogContent` base impunha `sm:max-w-lg` e o `tailwind-merge` não o
  deixava cair —, e os limites da imagem passam a descontar o padding da
  moldura. Antes, a fotografia ficava mais larga do que a caixa e o
  `overflow-hidden` cortava-lhe os lados; o padding, reduzido, também
  deixa de comer um quarto da largura num telemóvel.

## [0.140.3] — 2026-09-10

### Adicionado

- **Ampliação acessível da fotografia do aluno.** O `StudentAvatar` pode agora
  abrir a fotografia autorizada num diálogo controlado, com teclado, overlay,
  fecho acessível e retorno do foco ao botão de origem, sem alterar o fallback
  quando não existe fotografia ou o carregamento falha.

## [0.140.2] — 2026-09-09

### Corrigido

- **O recheck do lock funciona em SQLite e MySQL.** Os testes de concorrência
  já reconhecem a consulta bloqueada independentemente da quoting do driver,
  mantendo a revalidação do histórico dentro da transação.

## [0.140.1] — 2026-09-09

### Corrigido

- **O histórico pedagógico distingue aulas vazias.** Um `Lesson` materializado
  em preparação, sem sumário ou plano, já não força uma nova versão do horário;
  aulas lecionadas ou com registos pedagógicos continuam a preservar a versão
  histórica.

## [0.140.0] — 2026-09-09

### Adicionado

- **Corrigir uma importação sem apagar a turma.** Uma turma importada com o
  ficheiro errado só tinha uma saída: apagar os alunos um a um e recomeçar — e
  levar com eles tudo o que estava pendurado no registo de cada um. «Adicionar
  ou corrigir fotos» passa a abrir a mesma pré-visualização do resto da
  importação, com uma linha por aluno **já inscrito**, e nada é escrito antes
  da confirmação final. Voltar a carregar a lista de alunos numa turma que já
  existe faz o mesmo: reconhece quem lá está, corrige, e não duplica ninguém.
- **A pré-visualização diz o que vai acontecer antes de acontecer.** Alunos
  reconhecidos, a inscrever, nomes a corrigir, fotos a associar, fotos a
  substituir, ambiguidades por decidir, duplicados e linhas ignoradas — em
  contas ao vivo, que seguem as marcações e as correções à medida que são
  feitas, e não o que o ficheiro trazia.
- **Reconhecimento pelo n.º de processo.** O identificador que a escola dá ao
  aluno passa a ser a primeira coisa a ser comparada, à frente do nome: um nome
  corrige-se, um n.º de processo não. O nome só decide quando é inequívoco, e a
  pré-visualização diz por qual dos dois cada aluno foi reconhecido.
- **Ambiguidade é uma pergunta, não um palpite.** Quando mais do que um aluno
  da turma responde à mesma linha, ela fica de fora da importação e mostra os
  candidatos numa caixa de seleção — com «é um aluno novo» como resposta
  legítima. O sistema propõe; quem decide é o professor (§3.3).

### Corrigido

- **As fotografias de um ficheiro exportado sem os nomes deixam de ser
  deitadas fora.** O modelo EB019 tem uma opção — «colocar o nome ao lado da
  foto» — que é fácil de deixar por marcar, e um ficheiro assim traz as
  imagens e nenhuma legenda. O leitor emparelhava cada imagem com a sua
  legenda e descartava as que não tinham nenhuma, o que nesse caso eram todas:
  o professor via «0 foto(s) associada(s)» e mais nada. As imagens passam a
  chegar sem nome à pré-visualização, onde se atribuem à mão. Nenhuma é
  associada automaticamente — uma foto sem nome não diz de quem é, e a posição
  na grelha não é prova.
- **Reimportar passa a poder corrigir a foto de um aluno que já está inscrito.**
  O caminho da confirmação escrevia a foto no disco e apagava-a a seguir para
  toda a linha que correspondesse a alguém já na turma. Era o beco: depois de a
  turma existir, nenhuma reimportação conseguia lá pôr uma fotografia. A foto
  anterior é substituída pelo mesmo escritor único do caminho manual, que só
  larga a antiga depois de a nova estar no sítio.
- **Uma Relação de Turma com a coluna «SIT.» vazia volta a poder ser
  confirmada.** A regra exigia o código de situação em todas as linhas, e uma
  célula vazia chega ao servidor como nulo — a importação inteira era recusada
  por um ficheiro que a própria pré-visualização já sabia explicar («sem
  situação no ficheiro — o estado da matrícula fica como está»).
- **Desistir de uma correção de fotos volta ao sítio de onde se saiu.**
  «Escolher outro ficheiro» reabria sempre o diálogo do Excel, mesmo para quem
  tinha entrado pelas fotos.
- **Remover um aluno duas vezes deixou de responder «404 Not Found».** A
  inscrição chegava ao controlador pelo binding implícito da rota, e
  `enrollments` não tem soft delete de propósito — apagada, o ULID fica
  irresolúvel no instante seguinte. O botão não se desativava enquanto o
  pedido ia a caminho, por isso o segundo clique — ou um separador aberto há
  uma hora — trazia o 404 cru dentro do modal de erro do Inertia a quem tinha
  acabado de fazer exatamente o que queria. Foi o que se viu no 7.º B, ao
  tentar reconstruir a turma à mão. A inscrição passa a ser procurada na
  turma, e um aluno que já não está lá é respondido com uma frase — «Este
  aluno já não está nesta turma» — que descreve o estado que o professor
  pediu. O botão desativa-se também enquanto o pedido está a caminho, para que
  o segundo clique não chegue a partir.
- **O 404 continua a ser 404 onde tem de ser.** Um ULID de outra turma desta
  organização não recebe a resposta benigna: confirmar que aquela inscrição
  existe seria dizer mais do que quem pergunta tem direito a saber, e os dois
  testes de isolamento da 0.138.2 continuam a exigi-lo (ADR-0002). A recusa
  por história também não mudou — um aluno com avaliações registadas continua
  a ser recusado pela mesma frase da 0.138.2, e nada é apagado em cascata.

### Notas

- Nenhuma migração. Nada nesta versão apaga, recria ou reordena registos:
  resultados, classificações, relatórios, autoavaliações, intervenções e
  evidências ficam onde estavam, e o `pseudonym_code` de cada aluno — a
  identidade técnica de que tudo isso depende — nunca é tocado.
- O fluxo passa a ter documento próprio:
  [docs/roster-import.md](docs/roster-import.md) — os três passos, as regras de
  correspondência, e o que acontece ao remover um aluno. Não confundir com
  `docs/data-import.md`, que é o restauro de um backup da organização.
## [0.139.1] — 2026-09-09

### Corrigido

- **A CI volta a ser um gate.** Um teste da faixa «o suporte respondeu-lhe»
  escrevia o estado do pedido directamente na coluna, saltando a acção do
  domínio que arruma os carimbos que o acompanham. Em SQLite passava — SQLite
  ignora as CHECK constraints —, mas em MySQL a base de dados recusava
  `waiting_for_user` sem `waiting_since`, e a suíte falhava. O estado passa a
  chegar por `ChangeSupportStatus`, como em todo o resto do domínio. Nada muda
  na aplicação: era o teste que estava errado, não a regra — mas enquanto
  falhava, cada release seguia com a CI vermelha e uma falha verdadeira ficava
  indistinguível desta.
- **A migração que dá um papel a uma pergunta de autoavaliação volta a
  reverter.** O `down()` largava o índice único `saq_template_role_unique`, mas
  o InnoDB adopta-o para sustentar a chave estrangeira de
  `self_assessment_template_id` — é a coluna mais à esquerda — e depois recusa
  largá-lo (MySQL 1553), mesmo com o índice da própria chave ainda no sítio. A
  chave passa a sair primeiro e a voltar com a definição com que foi criada.
  Estava escondido atrás da falha acima: a CI nunca chegava ao passo da
  reversão.
- **E a dos grupos de instrumento também.** O mesmo 1553, na direcção
  contrária: a subida já tratava o caso e a descida não. A chave de
  `instrument_group_id` sai antes do índice único que a sustenta, e a coluna
  só depois.

## [0.139.0] — 2026-09-09

As turmas que, em certos tempos, funcionam divididas passam a poder dizê-lo. O
8.º F continua a ser **uma** turma — com uma pauta, um perfil e um conjunto de
alunos —, mas na sexta-feira às 8:30 quem tem aula é o T1, e às 9:20 o T2. A
avaliação não muda de sítio nem por um número.

### Adicionado

- **Grupos de turma, com nomes livres.** «T1» e «T2» não estão escritos em lado
  nenhum do código: «A» e «B», «PL1» e «PL2», «Grupo da manhã» valem o mesmo. Um
  grupo pertence à turma, é único dentro dela, e não tem disciplina, perfil nem
  pauta próprios — não é uma turma artificial, é uma partição que só o horário e
  o sumário conhecem.
- **A secção «Grupos» no ecrã da turma, entre o Horário e os Alunos.** Sem
  assistente: criar, renomear, ordenar, distribuir, mover, permutar e arquivar
  acontecem todos na mesma página, que continua sempre reeditável. Quem não
  pertencer a grupo nenhum aparece debaixo de «Sem grupo», que é um estado
  legítimo e com nome — nem todos os alunos têm de estar num grupo.
- **A distribuição inicial não pergunta datas.** A pertença de cada aluno começa
  no início do ano letivo, ou no dia em que ele entrou na turma, conforme o que
  for mais tarde. Pedir a data seria pedir ao professor que repetisse o que o
  ano letivo já diz — e num aluno de ingresso tardio ele teria de a ir procurar.
- **Mudar de grupo pergunta a partir de quando, e guarda as duas épocas.** A
  pertença atual fecha-se na véspera e nasce outra na data, com a mesma caixa
  explicativa que o horário já usa: «as aulas até ao dia anterior mantêm a
  configuração atual; a partir desta data passa a vigorar a nova». Perguntar
  «quem estava em T1 a 12 de novembro?» continua a dar a resposta de novembro
  depois de o aluno passar para T2 em janeiro.
- **Permutar dois alunos é uma operação só.** Uma data, um pedido, uma
  transação: ou os dois trocam, ou não troca nenhum. Partida em duas chamadas,
  existiria um instante com os dois no mesmo grupo — e, se a segunda falhasse,
  um desequilíbrio que ninguém pediu e que nada assinalava.
- **«Participantes» no editor de horário.** Turma inteira, T1, T2. Só aparece
  numa turma que tenha grupos: um seletor com uma opção seria ruído a sugerir
  uma configuração em falta. Cada aula nasce com o grupo do tempo que a gerou,
  guardado na própria aula.
- **Os sumários dizem de que grupo são.** «8.º F» ou «8.º F · T1», no cartão da
  semana, no cabeçalho do sumário e no separador do browser — a mesma frase
  composta num sítio só, para que os três não possam discordar.
- **Um mecanismo único para «que alunos pertencem a esta aula».** Ainda não há
  presenças nesta aplicação, e é por isso que a resposta é escrita agora: no dia
  em que houver, não pode ser descoberta outra vez dentro desse ecrã e mais uma
  vez dentro do relatório que as conta. Lê pela data da aula, e nunca por «hoje».

### Alterado

- **«Reutilizar o sumário anterior» procura no mesmo grupo, e só nele.** T1 e T2
  avançam a ritmos diferentes: o anterior de «8.º F · T1» é a aula anterior de
  T1, e o de uma aula da turma inteira é a anterior da turma inteira. Quando não
  existe anterior do mesmo grupo a resposta é «não há sumário anterior» — nunca
  o de outro grupo por não haver melhor. Uma sugestão errada custa mais do que
  sugestão nenhuma, sobretudo num campo que se pré-preenche e se pode gravar sem
  reler.
- **Dois grupos diferentes à mesma hora deixam de ser um conflito de horário.**
  A regra passa a ser sobre alunos partilhados e não sobre horas: T1 e T2 em
  simultâneo são permitidos — é literalmente para isso que os grupos existem —,
  enquanto turma inteira + T1, e T1 + T1, continuam a ser conflitos.
- **Uma pertença a um grupo não impede remover um aluno sem história.** Ao
  contrário das dez chaves estrangeiras que uma inscrição já protege — avaliações,
  classificações, registos, medidas —, marcar uma caixa numa secção de arrumação
  não pode tornar um aluno acrescentado por engano indelével para sempre. As
  pertenças saem com a inscrição, na mesma transação, e só depois de estar
  provado que não há uma única avaliação a proteger. O grupo com que cada **aula**
  nasceu vive na aula, e não aqui: nenhuma aula nem nenhum sumário é alterado.

### Compatibilidade

- **Todos os horários e todas as aulas que já existem continuam a ser da turma
  inteira**, sem backfill e sem migração de dados: a coluna nova nasce nula, e
  nulo quer dizer exatamente isso. Nenhum professor tem de rever o horário que
  já configurou.
- **A importação de horários em PDF fica igual.** O parser desta versão ainda
  não lê grupos, e os tempos importados entram como turma inteira; o professor
  pode depois editar o tempo e escolher o grupo. As respostas da
  pré-visualização e da confirmação são, bloco a bloco, as mesmas de antes.
- **Rever um tempo do horário já em vigor continua a não reescrever o passado.**
  Mudar «turma inteira» para T1 a partir de uma data fecha a versão atual e abre
  uma nova; as aulas de novembro ficam com o grupo que na altura era verdade.
- **A avaliação não sabe o que é um grupo.** A pauta, o Quadro Síntese, as
  classificações, os instrumentos e os relatórios continuam a ser da turma
  inteira: nenhum grupo entra num cálculo, numa proposta, num denominador ou num
  filtro. Um caso de teste desdobra uma turma ao meio e compara cinco leituras
  de avaliação antes e depois, exigindo que sejam iguais; outro recusa-se a
  deixar a palavra «grupo» entrar num ficheiro de `Services/Assessment` ou
  `Services/Reporting`.

### Corrigido

- **O ecrã da turma lê a composição dentro do ano letivo, e não pelo relógio.**
  Um professor que preparasse os grupos em agosto, ou na primeira semana de
  setembro, distribuía os trinta alunos e via «T1: 0 alunos» com todos debaixo
  de «Sem grupo» — porque as pertenças começam no primeiro dia do ano e esse dia
  ainda não tinha chegado. E o passo seguinte era pior: «Distribuir alunos»
  voltava a oferecê-los, para o servidor os recusar com «já pertence a um
  grupo». Um aluno de ingresso tardio caía no mesmo buraco, durante os dois
  meses até entrar. Encontrado a validar isto no browser.
- **Corrigir um engano da distribuição inicial deixou de ser impossível.** Pôr o
  João em T2 no próprio dia em que ele foi posto em T1 não fecha uma janela no
  dia em que ela abriu — reescreve-a. Antes, a única data que a validação
  deixava passar era o dia seguinte, o que deixava escrito no histórico que o
  João esteve um dia em T1. Nunca esteve.

## [0.138.2] — 2026-09-08

Dois pontos sem saída nos fluxos de turma. Remover um aluno com história deixa
de dar erro, e a pré-visualização da importação passa a ter volta. Nenhum dado
muda de sítio e nenhuma regra de avaliação é tocada.

### Corrigido

- **Remover um aluno que já tem registos deixou de rebentar.** Todas as chaves
  estrangeiras que chegam a uma inscrição são RESTRICT de propósito — uma
  inscrição é o eixo de tudo o que se avalia, e apagá-la levaria a história
  atrás. Só que a aplicação não sabia disso antes de tentar: a base de dados
  recusava, a recusa subia como erro genérico, e em produção alguém carregou
  três vezes no mesmo botão sem perceber porquê. A pergunta passa a ser feita
  **antes** do apagamento, por `EnrollmentHistory`, que conhece as dez relações
  de uma vez só. Uma inscrição enganada, sobre a qual ainda ninguém escreveu
  nada, continua a apagar-se como sempre; uma com história é recusada com uma
  frase que diz o que lá está — «já tem avaliações registadas e registos nesta
  turma. Estes dados são preservados.» **Nada é apagado em cascata para o botão
  poder funcionar**, e a mensagem não manda o professor executar nenhuma ação
  que a aplicação não tenha: não existe hoje forma manual de marcar uma
  inscrição como transferida — esse estado só é escrito ao importar a relação de
  turma da escola —, por isso a mensagem explica e cala-se.
- **A pauta da turma diz quem já não se pode remover, antes de se tentar.** O
  botão fica visível e desativado, com a razão no tooltip, em vez de desaparecer
  e deixar o professor à procura dele. É apresentação: quem recusa continua a
  ser o servidor, que volta a fazer a pergunta — um separador aberto há uma hora
  mostra o botão como estava e continua a não apagar nada. Custa dez consultas
  por turma, nunca uma por aluno.
- **A pré-visualização da importação de alunos ganhou saída.** Tinha um único
  botão, «Confirmar importação»: quem lá chegasse com o ficheiro errado — do ano
  passado, da turma ao lado — só saía pelo «anterior» do browser, que é um
  mecanismo do browser e não da aplicação. Passa a ter «Escolher outro
  ficheiro», o mesmo que a pré-visualização do horário já tinha, e que devolve o
  professor ao diálogo de carregamento com o ficheiro por escolher. Não inscreve
  ninguém. E desiste mesmo: a pasta temporária daquela importação, com as
  fotografias dos alunos que lá estivessem, é apagada no próprio pedido em vez
  de ficar à espera do prune agendado — que continua a fazer falta para quem
  simplesmente fecha o separador.

## [0.138.1] — 2026-09-08

A conclusão do ano passa a ter um sítio só, e o ecrã das classificações deixa
de prometer uma decisão que não existe. Nenhum número muda.

### Corrigido

- **A síntese da última unidade deixou de repetir a proposta e o nível.** Desde
  que a proposta do último momento passou a ser a média do ano, «Prop. 4 /
  Nível 5» dentro do bloco «Síntese · 2.º Semestre» e «Proposta 4 / Nível
  atribuído 5» no bloco final eram o mesmo juízo escrito duas vezes na mesma
  linha — e nada no ecrã dizia que eram a mesma coisa. A síntese da unidade que
  fecha o ano fica analítica: a média ponderada dela, a evolução, o desempenho
  acumulado quando está ligado, e a autoavaliação. A conclusão do ano lê-se uma
  vez, no bloco «Avaliação Contínua Final». **Os momentos intermédios ficam como
  estavam** — o 1.º semestre continua a mostrar a proposta e o nível dele, que é
  o que ele tem a dizer.
- **Qual é a unidade que fecha o ano vem do servidor** (`closes_the_year`, de
  `ContinuousAssessment::finalUnitOf()`), nunca da posição no array. Funciona
  com dois semestres, três períodos e com o que a escola configurar; um ano com
  uma unidade acrescentada ao fim não passa a limpar a síntese errada.
- **O seletor «período / acumulado» saiu das Classificações.** Prometia um
  segundo âmbito de decisão que nunca existiu: «propor» e «publicar» escreviam
  em linhas de âmbito acumulado, mas confirmar escreve sempre na do período — o
  professor podia gerar propostas que não havia como decidir, convencido de que
  estava a classificar o ano. Com uma classificação global por ano — a da última
  unidade formal — deixou de haver a pergunta a que o botão respondia. A leitura
  acumulada não se perdeu: fica onde é analítica, no Quadro Síntese, com a
  decomposição a abrir em cada valor, e o ecrã leva lá quem a procura.

### Alterado

- No bloco final, «Prop.» e «Nível» passam a **«Proposta»** e **«Nível
  atribuído»** por extenso. É onde a decisão do ano se lê, e uma abreviatura
  poupa espaço onde ele não falta.

A distinção entre âmbito de período e âmbito acumulado **fica inteira para as
apreciações por domínio** — `DomainAppreciationDecision` e
`FinalDomainDecisionController` não foram tocados. Nenhum endpoint, serviço,
tabela ou migração mudou, e a decisão continua a escrever-se por
`classifications.decide`, em âmbito de período.

## [0.138.0] — 2026-09-08

Fechar o ano deixou de ser classificar o último semestre.

### Alterado

- **A proposta da última unidade formal é a avaliação contínua final.** Uma
  unidade a meio do ano continua a propor a partir de si própria — o 1.º
  semestre é o que aconteceu no 1.º semestre. A unidade que **fecha** o ano
  passa a propor a partir da média ponderada dos resultados formais de todas as
  unidades, porque é isso que o professor está a decidir quando a fecha. Com
  77,7 % no 2.º semestre e 64,3 % de média do ano, a proposta é a banda dos
  64,3 %. Vive tudo num sítio só, `FormalProposalBasis`, por onde passam quem
  escreve a proposta e quem a valida antes de deixar confirmar.
- **O resultado estanque não desaparece.** Continua calculado, continua na
  coluna «Quant.», e continua a ser com ele que se lê evolução de uma unidade
  para a outra. O que muda é de que número nasce a proposta — e a explicação
  congelada com a decisão passa a dizê-lo, com as parcelas da média e o retrato
  isolado da unidade guardado a seu lado.
- **O nível atribuído na última unidade é o nível final do ano.** Uma decisão,
  uma linha, dois sítios onde se lê. A distinção entre âmbito de período e
  âmbito acumulado fica inteira para as **apreciações por domínio**, onde há
  mesmo duas perguntas: a leitura de um semestre e a conclusão do ano.

### Corrigido

- **O «Nível» do bloco «Avaliação Contínua Final» mostrava «—» a quem tinha
  acabado de o atribuir.** A leitura procurava uma classificação de âmbito
  acumulado que nenhum ecrã escreve — a Pauta, Resultados e Classificações
  escrevem todas a de período. Não faltava a decisão: procurava-se onde ela não
  estava. Sem endpoint novo, sem serviço novo, sem tabela nova e sem migração.
- **Uma proposta desatualizada já não passa por recomendação de hoje.** A
  proposta é uma linha escrita quando alguém correu «propor»; o quantitativo ao
  lado é calculado agora. Entre os dois pode ter sido corrigida uma cotação — e
  o ecrã mostrava «50,3 %» ao lado de «Proposta do Lapispro: 2», quando a banda
  dos 50,3 % é 3. A pauta passa a trazer a proposta atual e a dizer quando a
  guardada deixou de corresponder, pela mesma comparação que já recusava
  confirmá-la. O professor sabe-o **antes** de tentar, e não pela mensagem de
  erro depois de clicar.
- **O modal de decisão diz de que número a proposta nasce** — «Média ponderada
  final» — e deixou de mostrar o valor na escala («3.000») por cima de uma lista
  de percentagens. É a mesma correção que a grelha levou na 0.137.1, no último
  sítio onde ainda faltava.

### Adicionado

- **«Mostrar desempenho acumulado»,** um segundo controlo no Quadro Síntese. O
  desempenho acumulado é uma leitura analítica: não alimenta a avaliação
  contínua final, não alimenta a proposta e não alimenta o nível atribuído.
  Desligá-lo tira seis colunas de uma grelha larga e não muda conta nenhuma. É
  um controlo à parte do «Mostrar quantitativos», que responde a outra pergunta:
  sem números, esta leitura continua lá; sem esta leitura, os números continuam.

## [0.137.1] — 2026-09-08

Uma coluna, uma unidade.

### Corrigido

- **O «Quant.» global da Pauta é uma percentagem, aqui como em cada domínio.**
  A coluna mostrava o **valor na escala** quando ele existia: um «3.000» ou
  «4.000» em coluna com «47,5%», «62,0%» e «70,0%». Um cabeçalho, duas unidades
  — e o único número que resume a linha era o que não se podia comparar com
  nenhum dos que estavam à sua esquerda. Pior, numa escala de bandas esse valor
  **é** o número do nível, que a coluna «Apreciação» ao lado já dizia melhor e
  sem casas decimais. A Pauta passa a mostrar a percentagem global calculada, a
  mesma leitura que o CSV e o Excel já escreviam em «Global — Percentagem» e a
  mesma que o Quadro Síntese mostra. **Nenhum número muda** — muda qual deles
  está escrito naquela célula.
- **O valor na escala não desapareceu do ecrã.** Numa escala de intervalo — o
  secundário, de 0 a 20 — não há menção nenhuma a nomear e a proposta **é** o
  número. Ele passa para a coluna «Apreciação», que é onde a coluna «Nível
  atribuído» ao lado já o punha pela mesma razão. Sem isto, a correção acima
  teria deixado a proposta global desses professores sem coluna nenhuma.

As três coisas continuam a ser três, cada uma na sua coluna: a **percentagem
global calculada**, a **proposta** e o **nível atribuído** pelo professor. O
motor de cálculo, a proposta, a decisão formal, a exportação para o Inovar e as
fotografias guardadas ficaram intocados: o histórico usa este mesmo componente e
por isso lê a percentagem que guardou, e os ficheiros já separavam as duas
unidades em colunas próprias — estavam certos, e não foram alterados.

## [0.137.0] — 2026-09-08

A avaliação contínua final de cada domínio já estava certa. O que estava errado
era o sítio onde se lia — e um número que ninguém encontra é um número que não
existe.

### O ano de cada domínio passa a ter um bloco próprio

Na 0.136.0 cada bloco de domínio acabava em duas colunas, **«Final»** e
**«Aprec.»**, encostadas ao desempenho acumulado. O cálculo estava certo; a
leitura não. «Final», ao lado de um valor acumulado, lê-se como «o último
valor» — e não como «a média ponderada dos resultados formais do ano neste
domínio», que é o que era. E a **Avaliação Contínua Final** vivia num bloco
estreito no extremo direito, só com o número global.

O Quadro Síntese passa a ler-se por **quatro blocos**, e o cabeçalho — agora com
três linhas — di-lo por palavras:

```
RESULTADOS POR DOMÍNIO   │ SÍNTESE · 1.º SEM. │ SÍNTESE · 2.º SEM. │ AVALIAÇÃO CONTÍNUA FINAL
Oralidade │ Leitura │ …   │ MP Acum Prop …    │ MP Evol Acum …     │ Oralidade │ Leitura │ … │ GLOBAL
```

O último bloco **repete os domínios pelo nome** e fecha com o **Global**, uma vez
só. A pergunta «como é que este aluno terminou em Oralidade?» passa a ter uma
resposta debaixo da palavra «Oralidade», em vez de uma dedução:

```
AVALIAÇÃO CONTÍNUA FINAL · Oralidade
  Média final    62,4 %
  Menção final   3 — Suficiente
```

### «Final» passa a «Média final»; «Aprec.» passa a «Menção final»

Os dois nomes vivem em `ReadingVocabulary` e em `readings.ts`, com o teste de
paridade a comparar as duas cópias — o Excel escreve os mesmos. A explicação
inteira («média ponderada final deste domínio, calculada a partir dos resultados
formais dos períodos/semestres») segue no `title` e no texto acessível, porque a
abreviatura nunca é a única informação.

### Nenhuma conta mudou

Os números são os que `ContinuousAssessment` já mandava no mesmo payload; o que
mudou foi a coluna em que aparecem. As **fotografias intercalares** continuam de
fora, o **desempenho acumulado** continua a ser a leitura complementar e mantém
o painel que o decompõe, a **decisão do professor** continua a escrever-se no
âmbito do ano (`scope = accumulated`) e uma **proposta que ninguém alterou
continua a vigorar**. A página não faz uma consulta a mais: o modelo de leitura
não foi tocado.

### A hierarquia do traço estava invertida

O traço mais forte da tabela era um azul de 4 px **dentro** do bloco de um
domínio, a separar duas colunas internas — e gritava mais alto do que a
fronteira entre os grandes blocos. Passam a existir três forças, todas neutras:
**bloco** (4 px), **grupo** (2 px) e **coluna** (o traço fino da tabela). O azul
do produto fica reservado para a ênfase funcional — o fundo do bloco que carrega
o indicador formal —, e as sínteses passam a tons neutros para que esse fundo
volte a distinguir alguma coisa.

Com **«Mostrar quantitativos» desligado**, as médias saem da grelha e ficam as
palavras da escala: «Suficiente», «Bom» — nunca «3» ou «4» a fazer de menção.
Vale agora também para a proposta e para o nível do bloco global.

### A legenda encurta

Reconstruía a estrutura da tabela por palavras num parágrafo único. Depois de a
grelha passar a dizer-se a si própria, fica o que a UI não consegue mostrar:
a diferença entre as duas leituras do ano, o «prof.», o «Auto N» e as setas de
tendência.

### Excel

A folha «Contínua Final por Domínio» passa a **«Média final»**, **«Proposta
final»**, **«Decisão final»** e **«Menção vigente»**; a coluna «Origem» continua
a dizer «Proposta do Lapispro» ou «Decisão do professor», que é o que descreve.
A folha «Configuração» explica as quatro. Nenhum número muda.

## [0.136.1] — 2026-09-08

Correção **apenas de testes**. Nenhum ficheiro de produção foi alterado — o
comportamento da aplicação é exatamente o mesmo da 0.136.0.

### Corrigido

- **`LessonScheduleTest` deixou de depender da data em que é executado.** Três
  casos — a materialização idempotente de vários horários e as duas variantes de
  «abrir a semana materializa só essa semana» — começaram a falhar a 2026-09-08
  sem nenhuma alteração de código. Os casos fixam a semana que materializam
  (2026-09-07 a 2026-09-13), mas o `starts_on` do horário era «hoje»: assim que o
  relógio real passou segunda-feira, 2026-09-07, essa segunda ficou antes do
  início do horário e a sua aula deixou de nascer. O ficheiro passa a congelar o
  relógio em 2026-09-01 12:00 (`Europe/Lisbon`) no `setUp()` — o primeiro dia do
  ano letivo que os mesmos casos já fixavam, e antes da semana que materializam —,
  o que reconcilia as duas famílias de casos do ficheiro: os de data fixa e os que
  precisam de um «hoje» verdadeiro para a validação de versionamento comparar.
  Um teste que só passa antes de uma data deixa de proteger o que quer que seja
  no dia seguinte.

## [0.136.0] — 2026-09-07

Duas correções que vinham do mesmo sítio: a pauta dizia que havia trabalho por
fazer onde não havia, e o Quadro Síntese fechava o ano num número global sem o
fechar em nenhum domínio.

### Uma proposta por domínio não está à espera de ninguém

**Regra de produto, agora escrita por inteiro:** as propostas qualitativas por
domínio **não precisam de aprovação**. Se o Lapispro propõe «3 — Suficiente» e o
professor não altera nada, «Suficiente» é a apreciação que **vigora**. Não há
pendência, não há nada para clicar, e não se escreve linha nenhuma em
`domain_appreciation_decisions` para o confirmar.

O itálico dizia o contrário. Numa turma de trinta alunos com cinco domínios,
cento e cinquenta células anunciavam trabalho que não existe. Passa a texto
normal, e a frase acessível passa de «ainda não decidida pelo professor» a
«vigente enquanto o professor não a alterar».

**O que passa a ter marca é o contrário.** Quando o professor altera a proposta,
a decisão dele leva o negrito que já tinha **e** um «prof.» em expoente — numa
pauta guardada o anel do botão desaparece, e a espessura da letra ficaria a ser
a única informação de que alguém interveio.

**Isto não vale para o nível atribuído.** Esse é o ato formal do professor e tem
uma pendência verdadeira enquanto ele não o toma: continua em itálico, continua
com o botão «Atribuir» ao lado.

**O histórico arruma-se sozinho.** As fotografias renderizam pelo mesmo
componente, por isso um snapshot antigo — proposta sim, decisão não — passa a
ler-se em texto normal sem que uma linha do payload seja tocada. Nenhum
`payload_hash` muda. E guardar a pauta continua a não converter propostas em
decisões: há agora um teste que o fixa.

### Cada domínio fecha o ano com a sua própria conclusão

Cada bloco de domínio ganha **«Final»** — a avaliação contínua final daquele
domínio — e **«Aprec.»**, a apreciação que vale no fim do ano:

```
Oralidade
  1.º semestre   77,3 %
  2.º semestre   47,5 %
  ------------------------------
  Final          62,4 %  →  Suficiente
```

É a **mesma regra e a mesma função** que produzem o número global: a média dos
resultados formais de cada unidade, com os pesos configurados quando existem.
Um teste passa os mesmos números pelas duas entradas e exige o mesmo resultado —
não há segunda fórmula. As **fotografias intercalares não entram**, e o
desempenho acumulado também não: é a outra leitura do ano, e continua na sua
coluna, em tons neutros.

**A grelha separa três conceitos** pela ordem e por uma barra mais firme: os
resultados formais de cada unidade, o analítico, e o formal final — que leva a
cor do produto porque é dele que sairia uma proposta de nível.

**O professor pode concluir o ano em cada domínio.** Clicar na apreciação final
abre o painel que a decide: a média final e as parcelas de que ela é feita como
contexto, e as menções da escala para escolher. A decisão prevalece, é
reeditável sem limite, e «Usar a proposta do Lapispro» devolve a célula à
leitura do sistema. Nenhuma das duas coisas move a média, a proposta ou os
resultados de cada unidade — e as fotografias já guardadas ficam byte a byte
como estavam.

Escreve-se no sítio canónico que já existia: uma linha de âmbito **acumulado**
na última unidade do ano, exatamente onde a decisão global já vive. Uma decisão
sobre um semestre **não** é reaproveitada como decisão do ano — são linhas
distintas, e há um teste a impedi-lo. A unidade não vai no endereço: é derivada
no servidor pela mesma função que a leitura usa, porque uma decisão escrita numa
unidade que ninguém lê não daria erro, ficaria apenas invisível.

O selector de menções passou a ser **um só componente**, partilhado pela Pauta e
pelo Quadro Síntese: são a mesma escolha, e duas cópias divergiriam na primeira
correção feita só de um lado. O rasto de auditoria é o que já existia, com o
âmbito no registo.

**Os quantitativos desligam-se também aqui.** Com eles desligados a coluna
«Final» sai da grelha e fica a menção — «Suficiente» em vez de «62,4 % ·».

### O Excel

Folha nova, **«Contínua Final por Domínio»**, entre «Domínios» e «Desempenho
acumulado» — a ordem das folhas é a hierarquia das leituras. Uma linha por
(aluno, domínio), com o resultado formal de cada unidade em coluna própria, a
média que eles formam, a proposta, a decisão e a apreciação vigente. A
«Configuração» diz o que entra, o que não entra, e que uma proposta não alterada
vigora.

O motor de cálculo não foi tocado.

## [0.135.0] — 2026-09-07

Um professor abriu o Quadro Síntese e viu, no mesmo domínio, **68 % no 1.º
semestre, 25 % no 2.º e 60 % de desempenho acumulado**. Três números
verdadeiros, e nenhuma maneira de perceber o terceiro. Esta versão responde a
essa pergunta — e a auditoria que a antecedeu confirmou que o motor estava
certo.

### A conta, e não um aviso a dizer «é outro cálculo»

Antes de se mudar uma linha de UI, o valor foi **reconstruído contra dados
reais**:

```
Educação Literária

  1.º semestre     85,00 / 125,00  =  68,000000 %     peso efetivo 81,17 %
  2.º semestre      7,33 /  29,00  =  25,275862 %     peso efetivo 18,83 %
  ------------------------------------------------------------------------
  Desempenho acumulado    92,33 / 154,00  =  59,954545 %   →  60
  Avaliação contínua      (68,000000 + 25,275862) / 2  =  46,637931 %
```

**Não era bug.** O acumulado é UMA fração feita dos elementos todos do ano, e
cada semestre pesa nela o que as suas cotações pesam: um único elemento de 100
pontos no 1.º semestre trazia 125 das 154 cotações. Nenhuma média de semestres
daria 60 % — e é essa a diferença entre as duas leituras que a 0.134.0 nomeou. O
motor de cálculo **não foi tocado**, e há um teste que falha alto se alguém lhe
mexer sem querer.

### Cada valor acumulado abre a conta que o produziu

Clicar num desempenho acumulado abre um painel com os pontos de cada unidade
temporal, o **peso efetivo** que essas cotações criam, a fração que reproduz o
número, e — a pedido — os elementos um a um com a sua contribuição, mais os que
não foram considerados e porquê. A linha `92,33 ÷ 154,00 = 59,954545 %` está lá
escrita: quem tiver os pontos à frente refaz a divisão à mão.

«Peso efetivo» leva sempre o aviso de que **não é um peso configurado por
ninguém** — resulta das cotações e muda à medida que o ano avança. Os pesos
formais das unidades pertencem à avaliação contínua e não tocam neste número.

O valor global abre uma decomposição **diferente**, porque é outra coisa: a
média dos domínios ponderada pelos pesos do perfil, com os domínios sem
elementos a saírem da conta em vez de valerem zero. Decompô-lo em pontos seria
descrever uma conta que não corre.

A decomposição **não viaja com a página**: trinta alunos × cinco domínios × duas
unidades são trezentas células, e a pergunta faz-se sobre uma de cada vez.

### O ano fecha num sítio

O Quadro Síntese ganha o bloco **Avaliação Contínua Final**, depois das sínteses
de cada unidade: a média formal do ano, a proposta que sai dela e a decisão do
professor. Nenhuma síntese respondia pelo ano — cada uma responde por uma
unidade. A proposta formal continua a sair da avaliação contínua e nunca do
desempenho acumulado.

A autoavaliação não aparece neste bloco de propósito: o aluno autoavalia-se em
cada unidade, e não existe uma autoavaliação do ano.

### As palavras que faltavam

- **«P1», «P2» saíram.** Eram uma abreviatura que o ecrã inventava e que não
  correspondia a nada escrito em lado nenhum — uma escola com módulos, ou com
  três períodos, lia «P1» sem ter dado esse nome a coisa alguma. As colunas
  passam a ter o nome que a escola deu à unidade.
- **«Desemp.» passou a «Desemp. acum.»** «Desempenho» sozinho podia ser lido
  como o desempenho do período, que é outro número na mesma linha; «Acum.» é o
  nome que a distinção entre as duas leituras mandou abandonar. O nome inteiro e
  a explicação continuam no `title` e no texto acessível.
- **«A3» passou a «Auto 3».** O «A» podia ser um nível, uma alínea ou um aviso,
  e a legenda que o explicava está no fundo da página, longe de quem está a ler
  a célula. O dado por baixo é exatamente o mesmo.
- **«Preparar fecho [1]» passou a «Preparar fecho · 1 ponto»**, com «1 ponto a
  verificar antes do fecho» no texto acessível. Sem pendências não se anuncia um
  zero.

### O Excel leva a conta escrita

Uma folha nova, **«Desempenho acumulado»**: uma linha por unidade temporal com
os pontos e o peso efetivo, e a linha TOTAL que as soma. Num ficheiro não há
onde clicar, por isso a conta vem escrita. A folha «Elementos de Avaliação»
ganha **Pontos obtidos** e **Cotação** ao lado da percentagem — é a cotação, e
não o resultado, que diz quanto um elemento pesa no ano. E a «Configuração»
explica que o peso efetivo não é configuração nenhuma.

### Nada disto mexeu no cálculo

`ClassResultsCalculator::forAccumulated()` e `CalculationEngine` ficam como
estavam. A única alteração no calculador é um **nome** dado a uma consulta que
já lá estava: a explicação tem de percorrer exatamente a evidência que o motor
percorreu, e duas cópias da regra «o que conta» acabariam por discordar.

## [0.134.0] — 2026-09-07

O Quadro Síntese lia o ano de uma turma pelos **números**. Nesta versão passa a
lê-lo também pelos **momentos**: o que aconteceu, quando, e o que o professor
decidiu em cada um. Com isso vem a regra que faltava escrever por extenso — a
avaliação contínua é a média dos resultados formais, e as intercalares são
fotografias que não entram nela.

### As duas leituras do ano, com nomes e pesos diferentes

O produto passa a ter **duas** leituras do mesmo ano letivo, e a decisão é que
elas coexistam. Não se substituem, não são sinónimos, e não têm o mesmo
destaque:

- **Avaliação contínua** — o indicador **formal**. A média (ou média ponderada,
  conforme a configuração) dos resultados formais de cada unidade temporal. É
  daqui, e não do acumulado, que sai a proposta formal de nível.
- **Desempenho acumulado** — o indicador **analítico**, complementar. O cálculo
  do motor **fica exatamente como estava**: reprocessa os elementos de avaliação
  acumulados até ao momento.

**Porque o segundo mudou de nome.** Enquanto era a única leitura do ano,
«Acumulado» dizia tudo o que havia a dizer. Com as duas lado a lado, o nome
curto passou a ser ambíguo — quem acabou de ler «avaliação contínua» pode supor
que a coluna ao lado é a mesma coisa somada de outra maneira, e não é. Na UI lê-se
**«Desempenho acumulado»**, ou **«Resultado acumulado dos elementos de
avaliação»** onde há espaço, sempre com a sua explicação no texto acessível.

**A hierarquia é visível.** A avaliação contínua leva o azul do produto e a
barra mais firme; os momentos e o desempenho acumulado ficam em tons neutros. No
cenário de demonstração as duas dão **89,73 %** e **89,40 %** para a mesma aluna
— dois números verdadeiros para duas perguntas diferentes, e há um teste que
falha no dia em que coincidirem.

### A avaliação contínua é a média dos resultados formais

- **Uma regra, dita por inteiro.** Um ano tem unidades formais — dois semestres,
  três períodos, os módulos que a escola configurou — e cada uma fecha com um
  resultado. A avaliação contínua é a média desses, e de mais nada. Os
  **momentos intercalares não entram**: uma intercalar é uma fotografia
  informativa do estado do aluno a meio do caminho, serve para acompanhar e para
  ler evolução, e fazer a média de «intercalar, final, intercalar, final»
  contaria duas vezes o mesmo trajeto.
- **Os pesos são os que estão configurados.** `period_weight_percent` já existia
  na configuração do perfil e não era lido por ninguém; passa a ser. Quando
  nenhuma unidade tem peso declarado, todas pesam o mesmo — que é o que «a média
  entre o 1.º e o 2.º semestre» quer dizer em português. Uma unidade que o perfil
  exclui do acumulado fica fora também daqui.
- **Não é o desempenho acumulado**, e os dois ficam lado a lado com papéis
  diferentes — ver a secção acima.
- **Uma unidade sem resultado não é um zero.** Não entra no denominador, e um
  aluno que entrou a meio do ano tem a média das unidades que viveu.

### O Quadro Síntese ao longo do ano

- **Duas vistas do mesmo ecrã, e não um ecrã novo.** «Por domínio» é a leitura
  que a página sempre teve e fica como estava; «Ao longo do ano» é a nova. Para
  cada unidade temporal, o momento intercalar e o final, por ordem cronológica,
  visualmente distintos e com a distinção dita por escrito.
- **Três níveis, com só o primeiro aberto.** Trinta alunos × cinco domínios ×
  quatro momentos × vinte elementos são milhares de células. Chega-se à
  apreciação de cada aluno em cada momento e à média contínua; os domínios
  abrem-se por momento, e os elementos de avaliação por aluno, quando alguém os
  quer ver.
- **Uma fotografia nunca é recalculada.** Se em novembro a proposta era
  «Suficiente», o Quadro continua a dizê-lo em junho. Um momento intercalar que
  ninguém guardou aparece vazio — que é a resposta verdadeira — em vez de ser
  preenchido com os números de hoje.
- **Liga ao que já existe.** O nome de cada aluno abre o Relatório do aluno; o
  Quadro é a leitura da turma e não repete a análise individual.
- **Não criou tabela nenhuma.** Agrega fontes canónicas — a pauta de cada
  unidade, as fotografias guardadas, os elementos e a média contínua. Uma segunda
  cópia dos quantitativos seria uma segunda verdade a manter em dia.

### O Excel do Quadro Síntese

- **Quatro folhas, porque são quatro perguntas**: o quadro, os domínios, os
  elementos de avaliação, e a configuração — a escala, os pesos e a legenda que
  fazem o resto continuar compreensível daqui a três anos.
- **A folha «Domínios» diz, em cada linha e por escrito, se aquele momento entra
  na avaliação contínua**, para que o ficheiro não dependa de quem o lê saber a
  regra de cor.
- **Exporta tudo**, independentemente do que está visível no ecrã: quem o abre
  uma semana depois não tem como saber o que faltava.

### A Pauta de Avaliação

- **O título de uma pauta guardada passou a ser uma escolha.** Os momentos
  estruturais do ano, tirados da configuração, mais «Outro…» para a pauta
  guardada numa reunião. Escrever o título à mão de cada vez era como um
  histórico acaba com «1º semestre», «1.o Semestre» e «Semestre 1» a designarem o
  mesmo momento. O título continua a ser só um título: não muda o momento que
  está a ser guardado, nem a data.
- **A apreciação ganhou cor, pela posição do nível na escala.** O «5» é verde por
  ser o nível mais alto, não por ser cinco: uma escala «NS/S/SB», sem número
  nenhum, pinta-se da mesma maneira. A cor nunca é a única informação — o código
  continua escrito e a frase inteira continua no texto acessível. Uma pauta
  guardada fica sem cor de nível, de propósito: abri-la não pode ir buscar nada
  ao presente.
- **O «A» passou a ter legenda visível**: é a autoavaliação do aluno naquele
  domínio, e a frase diz também o que ela não é — não entra em cálculo nenhum.

### «Preparar fecho» conta pendências, não avisos

- **Cobertura parcial deixou de ser uma pendência.** Um aluno avaliado em todos
  os domínios necessários está avaliado; os elementos que não se realizaram não
  se realizam depois de o momento passar, e não há ali nada que o professor possa
  resolver. Continua na lista, porque é informação útil ao decidir; sai da
  contagem, porque um contador que não desce é um contador que se ignora.
- **Um domínio sem avaliação nenhuma continua a ser uma pendência real**, e
  guardar uma fotografia não limpa nenhuma.

### A IA devolve nomes, e não pseudónimos

- **A frase que o professor via.** Na análise da sua própria turma, «a turma
  acompanha, com exceção dos alunos E e F» — que não identifica ninguém. A
  substituição de volta procurava «Aluno E», e um modelo escreve o prefixo uma
  vez, no plural, com as letras soltas. Passa a reconhecer «Aluno A», «aluno A»,
  «alunos A e B» e «Alunos A, B e C».
- **O artigo sai com o pseudónimo.** «o aluno E» é masculino porque «aluno» é
  masculino, não porque a pessoa o seja: trocar só o pseudónimo produzia «o Marta
  Tomás». As contrações voltam à preposição que são — «dos alunos E e F» → «de
  Eva Salgado e Filipe Andrade». Nada infere género a partir de um nome.
- **Os nomes voltam curtos** — primeiro e último, como uma pessoa chama outra
  numa reunião. Quem reescreve o texto do próprio professor continua a receber o
  nome inteiro.
- **Cobertura parcial deixou de significar «avaliação provisória».** Só a falta
  de informação indispensável — um domínio necessário sem qualquer elemento —
  justifica falar de leitura insuficiente.
- Nada disto toca no provider, no modelo, nas quotas ou no motor de IA.

### Relatórios

- **Imprimir**, a partir do ecrã onde o relatório já está. O que sai é a
  pré-visualização — o mesmo documento que o PDF e o Word levam. Sem página
  paralela: uma composição escrita só para o papel seria uma terceira coisa a
  manter em dia com as outras duas.
- O PDF e o Word já existiam; ficaram afirmados por testes em vez de assumidos —
  o `.docx` é um pacote Word com texto editável e acentos intactos, e o PDF
  referencia fontes em vez de ser uma fotografia da página.

### Notas técnicas

- **Sem migrations.** Nada nesta versão precisou de uma tabela nova.
- O custo do Quadro Síntese **não cresce com o tamanho da turma** — seis alunos e
  trinta custam exatamente as mesmas consultas; o teto é dado pelo número de
  unidades temporais.
- As versões dos prompts de análise subiram, como sobem sempre que o texto muda.

## [0.133.0] — 2026-09-06

A Pauta de Avaliação já era o ecrã onde o professor decide. Nesta versão passa a
sê-lo **também abaixo do juízo global**: cada domínio tem uma apreciação que é
dele, a pauta deixa de escrever números quando o professor pediu uma pauta sem
números, os momentos intercalares deixam de estar escondidos, e a grelha do
Inovar deixa de bloquear por causa de uma informação que a escola já tinha no
ficheiro que carregou.

### A apreciação de cada domínio é uma decisão

- **O professor decide, domínio a domínio.** A apreciação de «Escrita» era
  sempre a banda em que o quantitativo calculado caía, e não havia onde dizer
  outra coisa. Passa a haver: clicar na apreciação abre um painel pequeno com as
  menções da escala configurada, e a escolha fica registada.
- **Três afirmações, todas verdadeiras ao mesmo tempo.** 47,5 % é o que o motor
  apurou, «2» é o que o Lapispro propõe, «3» é o que o professor decidiu. O
  professor não altera o quantitativo e não altera a proposta — altera a leitura
  que assume, e ela fica **ao lado** das outras duas, nunca por cima.
- **Não é um valor.** A decisão sobre um domínio não entra na média ponderada,
  não muda o resultado global e não recalcula coisa nenhuma. O motor de cálculo
  não sabe que ela existe.
- **«Usar a proposta do Lapispro» apaga a decisão** em vez de guardar uma vazia:
  a ausência de linha significa exatamente «ninguém se pronunciou», que é o
  estado natural de um domínio que ninguém reviu.
- **Sempre reeditável.** Não há confirmação, não há publicação e não há fecho por
  domínio. Guardar a pauta, exportar para o Inovar ou ter histórico não fecham
  porta nenhuma. Cada alteração deixa rasto de auditoria com o valor anterior, o
  novo e o domínio.
- **Uma tabela nova, e só com o que é dela.** `domain_appreciation_decisions`
  guarda o nível decidido e mais nada: não guarda o quantitativo, não copia a
  proposta e não guarda médias. Uma consulta por pauta, nunca uma por célula.

### Desligar «Valores quantitativos» passa a desligar os números

- O toggle escondia as percentagens e deixava ficar «4», «3», «2» — que são
  números. Nessa vista as células passam a escrever a **menção da escala**
  («Bom»), e o código continua no texto de cada célula («Bom — código 4»).
- Vale para os domínios, para o global e para o nível atribuído. **As menções
  vêm da escala configurada**: não há nenhuma tabela que converta «4» em «Bom».
- **Nem itálico nem negrito são informação para quem não os vê.** Cada célula
  passa a carregar a frase inteira — «Decisão do professor: 3 — Suficiente.
  Proposta do Lapispro: 2 — Insuficiente.» — no texto acessível, e não só no
  `title`.

### A cobertura deixa de afirmar avaliações que não houve

- «Cobertura parcial — nem todos os elementos previstos foram avaliados» era
  dito também sobre alunos sem avaliação nenhuma. Passa a haver **três estados
  numa só fonte**: completa (nada a dizer), parcial («Embora tenha havido
  avaliação neste domínio, nem todos os elementos previstos foram realizados»)
  e sem elementos («Ainda não há elementos avaliados neste domínio»).
- A frase concessiva só é dita onde **há resultado**. O ⚠ do ecrã, «Preparar
  fecho» e a pauta guardada dizem todos a mesma coisa, porque leem o mesmo sítio.

### Os momentos intercalares saem do esconderijo

- O topo da pauta mostra agora os **dois momentos estruturais** de cada unidade
  temporal, na ordem em que se vivem: «Intercalar 1.º Semestre · 1.º Semestre ·
  Intercalar 2.º Semestre · 2.º Semestre». Uma escola com períodos vê
  «Intercalar 1.º Período» — os rótulos derivam da configuração real, e nada no
  código sabe o que é um semestre.
- **Não é uma segunda noção de «intercalar»**: as Avaliações intercalares
  continuam a ser o que eram. O que faltava era navegação para uma distinção que
  já existia implicitamente, lida das datas do período.
- Os dois momentos leem **exatamente a mesma pauta** — nenhum número muda. O que
  muda é o título sugerido para a fotografia, o que «Preparar fecho» espera
  encontrar, e se a grelha do Inovar leva o nível por omissão.
- **Só os momentos estruturais são separadores.** Guardar mais pautas nunca
  acrescenta separadores: uma fotografia é um registo e vive no Histórico.

### A grelha do Inovar: correspondência por confiança

- **O N.º de processo deixa de ser requisito.** Uma turma escrita à mão não tem
  nenhum, e a exportação inteira ficava bloqueada por uma informação que vinha
  no ficheiro da escola. Passa a ser um sinal forte entre outros.
- Quatro respostas, e a fronteira entre elas é uma só — se o Lapispro escreve ou
  se pergunta: **forte** (escreve), **provável** (diz quem acha que é e espera),
  **ambígua** (não sugere nenhum; o professor escolhe) e **sem correspondência**
  (a linha fica exatamente como estava — nunca um zero, nunca um F).
- **Nomes do meio, acentos, hífenes e partículas deixam de estragar uma
  correspondência óbvia**: «Álvaro Manuel Simões» ↔ «Alvaro Simões». O que não
  existe é aproximação — «Martins» e «Martin» não correspondem, nem sequer como
  sugestão.
- **A mesma matrícula nunca pode ser reclamada por duas linhas.** Se acontece,
  ambas passam a ambíguas em vez de uma delas levar a nota errada.
- **A resposta do professor não é uma instrução**: é reavaliada contra os
  candidatos que aquela linha admite, e uma escolha fora dessa lista é
  descartada. Nenhuma grelha sai com uma linha por identificar.
- **Onde o professor decidiu a apreciação de um domínio, é a decisão dele que a
  escola recebe** — pelo `inovar_code` da banda decidida, nunca pelo número da
  escala nem pelo rótulo. A coluna do nível continua a seguir a sua própria
  regra.

### Ficheiros e histórico

- **CSV e Excel ganham três colunas por domínio**: `Percentagem`, `Apreciação`
  (o que vale) e `Proposta do Lapispro` (sempre preservada), mais
  `Origem da apreciação` no CSV. Num ficheiro não há itálico, e a distinção que
  o ecrã faz pela tipografia só a estrutura a pode fazer.
- **As fotografias congelam as três afirmações.** Uma pauta guardada com a
  decisão «3» continua a dizer «3» depois de a decisão de hoje passar a «4», e
  os ficheiros dela também.
- **Compatibilidade para trás**: uma pauta guardada antes disto não traz as
  chaves `decided_*` nem o tipo de momento, e **nada lhe é atribuído** — ausente
  é «não foi registado», nunca «final» nem «sem decisão inventada». Abre, lê-se e
  exporta-se exatamente como antes. Nenhum registo antigo foi reescrito.

### Documentação

- [`docs/evaluation-sheet-decisions.md`](docs/evaluation-sheet-decisions.md) —
  proposta vs. decisão (global e por domínio), como se lê uma menção, os
  momentos estruturais e os três estados de cobertura.
- [`docs/evaluation-sheet-exports.md`](docs/evaluation-sheet-exports.md) — as
  colunas por domínio, a correspondência por confiança e por que razão
  **`inovar_code` é o valor exportado para o Inovar**.

## [0.132.0] — 2026-09-06

A **Pauta de Avaliação passa a ser o ecrã onde o professor decide**. Já era onde
toda a informação avaliativa estava reunida, e mesmo assim obrigava a sair dela
para atribuir o nível — a decidir noutro sítio a partir do que se tinha acabado
de ver. Nesta versão a pauta reúne também a autoavaliação do aluno, deixa
atribuir e alterar sem sair, e deixa levar cada momento guardado para fora em
CSV e em Excel.

### A decisão, a partir da pauta

- **«Atribuir» onde não há decisão; o próprio valor como «Alterar» onde há.**
  A coluna final deixa de ser só leitura. Clicar abre um painel compacto com o
  que é preciso para decidir e nada mais: o nome do aluno, a **proposta do
  Lapispro**, a classificação que já está atribuída, o global, os domínios, a
  **autoavaliação** e o seletor da escala.
- **Não há segunda fonte de verdade.** A decisão é escrita pelo caminho
  canónico das classificações — a mesma linha, o mesmo `OpenClassification`, o
  mesmo `ConfirmClassification` com o seu bloqueio de linha, a mesma validação e
  **exatamente o mesmo rasto de auditoria** que o ecrã de Classificações deixa.
  A pauta acrescenta o sítio de onde se decide, nunca uma segunda maneira de
  guardar uma nota (§3.3).
- **A proposta nunca é alterada.** O professor altera a decisão dele; o que o
  Lapispro propôs fica exatamente como estava, e continua visível ao lado.
- **A decisão da pauta atual é sempre reeditável** enquanto o professor mantiver
  autorização. Guardar um momento não fecha nada, exportar não fecha nada, ter
  histórico não fecha nada. Um 3 que passa a 4 passa a 4.
- **«Preparar fecho» acompanha no mesmo instante**, porque é uma leitura da
  pauta e não um segundo checklist a manter em dia.

### A autoavaliação, ao lado do resultado

- **O que o aluno disse de si próprio passa a estar na pauta**: o juízo global
  numa coluna curta, e o que ele disse sobre cada domínio em expoente dentro do
  próprio domínio — a mesma escrita que o Quadro Síntese já usava, para não
  haver duas convenções para a mesma coisa.
- **Visível por defeito onde existe**, ocultável pelo mesmo grupo de controlos
  que já governa tudo o resto, e **sem coluna nem interruptor** onde ninguém se
  pronunciou: um controlo para esconder o que não há não é uma opção.
- **Nunca entra no cálculo** (§15). É informação de apoio à decisão, comparada
  com a nota e jamais somada a ela — e há teste que o prova com uma
  autoavaliação no extremo oposto do resultado.
- **A leitura passa a viver num sítio só.** `SelfAssessmentReading` é agora a
  leitura canónica e Resultados delega nela, para que dois ecrãs não possam
  discordar sobre o que o mesmo aluno disse.

### Levar um momento guardado para fora

- **Cada pauta guardada exporta em CSV e em Excel.** Ficheiros do Lapispro,
  para arquivo e leitura humana — coisa diferente da grelha do Inovar, que
  continua onde estava e serve outro destino.
- **O ficheiro de um momento representa esse momento.** Decidir 3, guardar, e
  mudar depois para 4 não altera um único byte do ficheiro daquele momento;
  quem quiser o 4 guarda um momento novo. A separação é estrutural: o
  controlador que serve estes ficheiros **não recebe** o construtor da pauta,
  nem o calculador, nem a escala — não tem por onde chegar ao presente.
- **O Excel é legível por desenho**: título e contexto, cabeçalho em dois níveis
  com os domínios agrupados e pintados com a mesma cor do ecrã (a cor identifica
  o **domínio**, nunca o desempenho), painéis fixos, filtro, números como
  números e níveis como texto.
- **A proposta e a decisão têm colunas separadas.** Num ficheiro não há negrito
  nem itálico, e a distinção que o ecrã faz pela tipografia só a estrutura a
  pode fazer aqui.
- **A pauta atual ganha também o seu Excel**, pelo mesmo escritor e com as
  mesmas colunas — o que muda é a origem, nunca a forma.
- Pautas guardadas antes disto continuam a abrir e a exportar: sem
  autoavaliação, sem código de nível, sem cor. A ausência lê-se como ausência.

### Correções

- **O download do Excel deixa de rebentar em ambiente local.** `tempnam()` emite
  um aviso quando a pasta temporária pedida não serve, e o Laravel converte
  avisos em exceções: o ficheiro morria com 500 sem nada de errado com a pauta.
  Passa a ser escrito para um buffer de saída, sem pasta temporária nenhuma para
  dar errado. Apanhado a validar no browser.
- **«Nível atribuído» voltou a ser duas palavras para um leitor de ecrã.** O
  cabeçalho da coluna fixa quebrava em duas linhas com dois elementos sem espaço
  entre eles, e era anunciado como «Nívelatribuído».

### Auditado e deliberadamente não alterado

- **`ResultsController`.** As duas ocorrências de `level->label` são o payload
  `scaleBands`, que existe para o resolvedor de cor — decide por `is_negative` e
  `sequence`, e nem sequer tem um campo `label` no seu tipo. Onde um nível é
  *mostrado*, em Resultados e no Quadro Síntese, já é o código que aparece.
- **Envio direto para o Microsoft Teams.** Não existe qualquer infraestrutura
  Microsoft no produto — sem Graph, sem OAuth Microsoft, sem OneDrive, sem
  SharePoint. Criá-la de raiz é uma decisão que não se toma sozinho. O CSV e o
  XLSX já são formatos que o Teams abre, e o ponto de extensão para um destino
  futuro está documentado em
  [docs/evaluation-sheet-exports.md](docs/evaluation-sheet-exports.md).

## [0.131.1] — 2026-09-06

Correções de acessibilidade apontadas por auditoria: informação transmitida só
por cor e rótulos em falta.

- **Nota acima da cotação máxima**: deixou de ser assinalada só a vermelho no
  próprio input (a casa não deixa o vermelho tocar numa nota) e só num `title`
  que só aparecia ao pairar o rato. Passa a um aviso sempre visível junto à
  célula (ícone + «excede N pts»), com o `title` mantido como reforço.
- **Migração de perfil**: a linha alterada tinha só cor e negrito a
  distingui-la da inalterada; ganhou a palavra «alterado» e um ícone.
- **Grelha de instrumento**: o input de nota não tinha `aria-label` (o select
  de estado ao lado já tinha); ganhou o mesmo padrão de nome.
- **Relatório de turma**: o campo de nota por aluno só tinha `placeholder`
  (desaparece ao escrever); ganhou `aria-label` com o nome do aluno. E
  «Eliminar rascunho» ganhou confirmação e bloqueio contra duplo clique, no
  mesmo padrão já usado para «Finalizar relatório» no mesmo ficheiro.
- **Migração de perfil**: o campo «Motivo da migração» liga-se agora ao seu
  erro por `aria-describedby`.
- **Sumário de aula**: removido o `autofocus` do textarea, que saltava o
  cabeçalho da página ao abrir.

### Alvos de toque

Doze controlos estavam abaixo dos 44 px que a norma exige para quem usa a
aplicação com o dedo. Subiram: o **número do dia no calendário** (o alvo mais
tocado da grelha em telemóvel, tinha ~26 px), o **«+N mais»** que é o único
acesso aos acontecimentos escondidos de um dia, os botões-ícone das turmas, o
link de editar turma, os botões de editar e remover registos — que passaram
também a identificar-se por `aria-label` em vez de `title`, que os leitores de
ecrã não anunciam de forma fiável —, o seletor «Turma inteira/Alunos» e os
submits da migração de perfil.

Dois ficaram deliberadamente abaixo dos 44 px, com o máximo praticável: o
ícone «Gerir exceções» (dentro de uma célula estreita do calendário, onde 44 px
tapariam o dia acima) e os botões «Alterar»/«Usar proposta» das classificações
(uma grelha usada ao teclado, onde 44 px por linha esconderiam a maior parte
da turma). Densidade e alcance estão em tensão real nestes dois sítios; a
escolha fica registada em vez de silenciada.

### Documentação

- `docs/deployment.md` ganhou a secção **«O MySQL é partilhado com outros 74
  sites»**: o que aconteceu no pico de 2026-09-05, **duas explicações
  plausíveis que foram medidas e são falsas** (para ninguém repetir a
  investigação), o vigia que passa a registar de quem são as ligações quando o
  tecto se aproxima, e a armadilha do relógio da base estar uma hora à frente
  da aplicação — onde o remédio óbvio desloca o histórico.
- `docs/workflow.md` ganhou **«Ferramentas de teste que mentem em silêncio»**:
  o `--profile` que não mede nada, o build em paralelo que parte testes de
  Inertia, o `| tail` que engole um vermelho, e o teste que está verde por
  nunca ter corrido.
- `scripts/mysql-conn-watch.sh` entra no repositório — vivia só no servidor e
  perdia-se numa reinstalação.

## [0.131.0] — 2026-09-06

Correções que saíram de um diagnóstico profundo à aplicação (seis eixos de
análise em paralelo). Nada disto estava a falhar à vista — é tudo do género
que só se descobre no dia em que corre mal.

### Segurança

- **Uma exportação de dados de alunos feita durante uma impersonação deixou de
  ficar registada em nome do professor.** O carimbo de autor da auditoria
  volta a ser resolvido pelo próprio serviço (que sabe distinguir o
  administrador do professor impersonado e marca `acting_as_user_id`), e a
  exportação passa a ser recusada durante impersonação, como já acontecia em
  seis outros pontos da aplicação.
- **Os ficheiros temporários passaram a saber a que turma pertencem.** Um
  token de importação de pauta ou de fotografias identificava uma pasta, não o
  seu dono: quem tivesse o token de outro professor — visto num ecrã
  partilhado, no histórico ou numa captura enviada num reporte — descarregava
  a grelha dele com nomes e números de processo, ou as fotografias dos alunos
  dele. O token passa a nascer ligado à turma (é argumento obrigatório, não
  uma marca que alguém se possa esquecer de pôr) e é verificado antes de
  qualquer leitura.
- **A tabela com os dados pessoais dos alunos ganhou isolamento estrutural.**
  Nome cifrado, data de nascimento, número e fotografia dependiam de cada
  consulta se lembrar de filtrar pela escola; passam a ter o mesmo âmbito
  automático do resto da aplicação.

### Avaliação

- **A aplicação deixou de aceitar regras de cálculo que não cumpre.** As
  colunas do perfil permitiam quatro modos de resultado acumulado, mas o motor
  só implementa um — os outros eram gravados, exportados e ignorados em
  silêncio. Ativar (ou importar) uma versão com uma regra não implementada é
  agora recusado, com o nome da regra na mensagem. Implementá-las é uma
  decisão pedagógica e não se inventa; ver ADR-0004, revisto.
- **A explicação de um resultado deixou de poder mentir.** A fase de
  arredondamento gravada no histórico era a configurada, não a aplicada — um
  registo que dizia «arredondado em cada domínio» quando o motor arredondou
  uma vez no fim. Passa a nomear sempre o que aconteceu.
- Arredondar por defeito e por excesso trocavam de sentido em números
  negativos (`floor(-2,5)` dava −2). Não tocava em notas, mas é o utilitário
  partilhado das estatísticas.

### Integridade e desempenho

- As duas colunas que ligam versões de perfil entre si ganharam chave
  estrangeira — eram as únicas do esquema inteiro sem ela, precisamente no
  histórico que o produto promete manter.
- A página de confirmações deixou de fazer uma consulta por aluno.

### Acessibilidade

- Os erros de validação passam a ser anunciados por leitores de ecrã, em todos
  os formulários de uma vez.

### Testes

- **Quinze testes que existiam para provar o que o SQLite não prova nunca
  tinham corrido** — ficavam presos atrás de variáveis que o CI não definia.
  Passam a correr contra o MySQL real a cada integração.
- O seeder de demonstração corria uma vez por cada teste nos dois ficheiros
  mais pesados da suite; passa a correr uma vez por classe.

## [0.130.2] — 2026-09-05

### Corrigido

- **Nos Registos, compor e confirmar deixaram de ser o mesmo botão.** O
  formulário está sempre aberto, e o único botão chamava-se «Adicionar
  registo» — o nome do que o professor queria fazer, não do que o botão fazia.
  Quem o lia carregava à espera de abrir um registo novo e submetia um
  formulário vazio, e o que aparecia era um erro de validação. Reportado em
  produção (SUP-B7K823).
- O cartão passa a **nomear a fase** — «Novo registo», ou «A editar registo»
  quando se está a alterar um já existente —, e o botão passa a dizer o que
  confirma: «Guardar registo», a par do «Guardar alterações» que a edição já
  usava e do «Guardar trabalho de casa» da grelha de TPC. O verbo do ecrã é um
  só.
- A criação ganha um **«Limpar»** ao lado, para deitar fora o que se compôs sem
  gravar — o par que a edição já tinha em «Cancelar». Fica desativado enquanto
  não houver nada escrito, para não prometer uma ação que não faria nada.

## [0.130.1] — 2026-09-05

### Corrigido

- **Na Pauta de Avaliação o nível passa a ser o número, não a menção
  qualitativa.** Um nível da «Escala 1 a 5» é o par `3` / «Suficiente», e a
  pauta mostrava a menção — mas o documento que um conselho de turma assina
  carrega o número. Passa a mostrar o código do nível nas células de domínio,
  na coluna global e na do nível atribuído; a menção segue no `title` da
  célula, como o ecrã de Classificações já fazia. Reportado em produção
  (SUP-2C774B).
- O CSV da pauta acompanha o ecrã — as colunas por domínio e a global levam o
  código, e deixam de se chamar «Apreciação» para se chamarem «Nível»: uma
  coluna com «5» lá dentro não descrevia uma apreciação.
- **As pautas guardadas antes desta versão continuam a ler-se como no dia em
  que foram guardadas.** O histórico e a pauta viva partilham o mesmo
  componente, e uma fotografia antiga não traz código nenhum: nesse caso o
  leitor recorre à menção que lá está, em vez de mostrar uma coluna vazia.
- A exportação Inovar não muda: continua a levar o `inovar_code` que o Inovar
  exige, que nunca foi nem o código nem a menção.

## [0.130.0] — 2026-09-05

### Adicionado

- **«Preparar fecho»**, dentro da Pauta de Avaliação. Um botão abre uma leitura
  de preparação sobre a própria pauta: o que está completo, o que merece um
  olhar, o que não se aplica — decisões tomadas vs. propostas por decidir,
  lacunas de cobertura e domínios sem resultados (os sinais que o motor já
  levanta, nunca recalculados), elementos em revisão que retêm a publicação,
  autoavaliações submetidas quando a turma as usa nesse momento, e a última
  exportação Inovar como informação, nunca como obrigação. Cada pendência tem
  um «Ver»/«Resolver» que leva ao ecrã onde se trata.
- A lista por aluno nomeia só quem tem pontos a verificar; quem está completo
  não ocupa linha. Três estados no máximo — sem pendências, ponto a verificar,
  informativo/não aplicável — ditos por texto e ícone, nunca só pela cor.
- O momento fala a terminologia do próprio período («Semestre», «Período»,
  «Módulo») e sabe se ainda decorre: a distinção entre momento a decorrer e
  momento que fecha vem das datas e do estado do período — a mesma regra que a
  exportação Inovar já aplicava — e, enquanto o período corre, uma decisão por
  tomar é apenas informativa, nunca um alerta.

### Notas

- **Nada bloqueia o fecho.** O painel informa e alerta; a decisão é sempre do
  professor (§3.3). Não há novo ecrã principal, nova pauta nem novo histórico:
  é uma camada de leitura sobre o que já existe, calculada sobre o estado atual
  da pauta e sem tocar nos snapshots imutáveis.

## [0.129.0] — 2026-09-05

### Adicionado

- **Pautas de Avaliação**, em Avaliação. Uma pauta e não três: abre com tudo o
  que existe — o quantitativo, a apreciação qualitativa por domínio, e a
  classificação sugerida a par da que o professor decidiu. O professor pode
  ocultar grupos de informação, e ocultar é só ver menos: os dados que o
  servidor manda não mudam com o que está escondido.
- A terminologia é a que a escola configurou. A pauta diz «Semestre», «Período»
  ou o que estiver no ano letivo porque lê a configuração temporal — nenhuma
  dessas palavras está escrita no código. Os domínios são os do perfil da
  turma, quaisquer que sejam.
- Cada domínio tem uma cor pastel própria e estável. É identidade visual e
  nunca desempenho: o nome do domínio está sempre visível, e a cor nunca se lê
  como «bom» ou «mau». `domains.color` permite substituí-la.
- **Guardar uma pauta** cria uma fotografia imutável, com hash: os valores, as
  apreciações, as classificações, e também as próprias etiquetas temporais e as
  cores. Renomear «1.º Semestre» em fevereiro não reescreve o que a pauta de
  dezembro dizia, e corrigir uma nota depois não mexe no que ficou guardado.
- **Histórico** das pautas guardadas, com autor, data do momento e data em que
  foi guardada. Várias pautas do mesmo momento coexistem — nenhuma substitui
  outra, e «mais recente» é uma posição na lista e não uma coluna que possa
  ficar a mentir. Um documento que não bata certo com o seu hash não é
  mostrado.
- **Preparar exportação para o Inovar**, a partir da pauta: uma etapa de
  revisão antes de escrever seja o que for, com a correspondência dos alunos
  pelo n.º de processo, o que vai para cada célula, e os avisos. Dados
  pedagógicos em falta avisam e não bloqueiam; só bloqueia o que impede
  tecnicamente produzir um ficheiro válido. O ficheiro gerado fica em disco
  privado e descarrega-se do histórico.
- **Incluir o nível/classificação atribuída** na exportação, à escolha —
  desligado num momento intercalar, ligado quando o período já fechou, lido das
  datas do próprio período. O nível escrito é sempre a decisão do professor e
  nunca a sugestão; sem decisão, a célula fica como estava. A coluna de destino
  é escolhida pelo professor de entre as que a grelha mostra ter: nenhuma das
  grelhas reais a nomeia, e adivinhá-la seria escrever no sítio errado.
- **Exportar CSV** e **imprimir**, a partir da própria pauta. O CSV leva sempre
  tudo, com uma coluna a dizer se o nível é decisão ou proposta — no ecrã isso
  distingue-se pela tipografia, e num ficheiro não há tipografia. A impressão
  leva o que está no ecrã.

### Alterado

- **«Pautas de classificações» foi absorvida pelas Pautas de Avaliação** e saiu
  de Relatórios. O que fazia está hoje em dois sítios melhores: o detalhe do
  período na nova pauta, e a leitura do ano inteiro no Quadro Síntese, que já
  mostrava por período a proposta e a decisão. As três URLs antigas continuam a
  responder, por redirect — um bookmark não deixa de valer só porque o ecrã
  mudou de sítio.

### Interno

- O exportador do INOVAR é reutilizado tal como estava: o leitor da grelha, o
  preenchimento, os códigos e a pré-validação são os mesmos que o fluxo antigo
  usa, e esse fluxo continua a funcionar. A grelha que o professor carrega
  nunca é alterada — fórmulas, estilos e células mescladas voltam intactas.
- Corrigido pelo caminho: a extensão do ficheiro exportado era lida do caminho
  do upload, que é sempre `template.xls`, e por isso uma grelha `.xlsx` saía
  com nome `.xls` — o que o INOVAR recusa importar. Passa a ser perguntada ao
  próprio ficheiro.
- `docs/domain-model.md` descrevia um filtro dos registos do professor nos
  relatórios que nunca existiu em código. As colunas mantêm-se e os dados
  também; o que se corrigiu foi o documento.

## [0.128.0] — 2026-09-05

### Alterado

- **O vocabulário fechou-se em «Grelhas de correção»**: botão «Nova grelha»,
  coluna «Grelha», vazios e todos os «← Voltar» (grelha, detalhe, importação)
  dizem agora o nome do menu. «Elemento de avaliação», «perfil de avaliação» e
  «autoavaliação» ficam — são o conceito pedagógico, não a página.
- **`NativeSelect`**: componente único para selects nativos com a casca da
  casa (chevron, foco, borda) — adoptado nos filtros de Relatórios, Registos
  e Acompanhamento do aluno; os selects dentro de diálogos e de células com
  lógica própria ficam para a vaga seguinte, de propósito.
- **Atalhos da home respeitam os módulos**: cada cartão só aparece se a
  organização puder ler o módulo respectivo (padrão `canRead` da casa); sem
  nenhum legível, a secção não renderiza.
- **A barra de contexto deixou de mostrar a scrollbar do Windows** quando os
  chips não cabem — o deslocamento continua (roda, gesto, teclado), a barra
  cinzenta é que já não risca o topo da app.
- A grelha em modo de consulta ganhou um teste de montagem (notas `readonly`,
  estados `disabled`, aviso presente) — a guarda que faltava à fatia anterior.

## [0.127.0] — 2026-09-05

### Alterado

- **Azul de agir no tema claro**: o botão primário da app clara deixou o navy
  quase-preto herdado do starter e passou ao azul da casa (`hsl(221 78% 50%)`,
  ~5:1 sobre branco) — o mesmo azul com que o site público e o tema escuro já
  agiam. `--ring` acompanha; guardas de paridade e contraste continuam verdes.
- **A grelha de correção explica-se**: o seletor de estado de cada célula
  deixou o «√» nativo do browser — agora é estilizado, com chevron, e o
  dropdown diz os estados por extenso («✓ Avaliado», «Ausência justificada»,
  «Dispensado»…). Zona de título arrumada (estado junto ao título, ações
  agrupadas à direita, «em modo de consulta» como subtítulo) e, em consulta,
  as notas deixam de parecer editáveis.
- **Filtros com o estilo da casa** nas páginas Grelhas de correção e Alunos —
  os selects nativos «Todos ▼» ganharam o traço dos inputs (borda, foco,
  chevron). Em Alunos, as duas pesquisas explicam-se: «Procurar» (no servidor,
  nome completo ou início do pseudónimo) e «Afinar nesta lista» (parte do
  nome, sobre os resultados já carregados).
- **O menu e a página dizem o mesmo nome**: a página do item «Grelhas de
  correção» intitulava-se «Avaliações»; passou a «Grelhas de correção».
- **A home com poucas turmas deixou de ficar vazia**: o cartão «Agora» ganhou
  ligações rápidas da turma (Classificações · Acompanhamento) e, com uma ou
  duas turmas, aparece uma secção «Atalhos» com navegação real (Grelhas de
  correção, Relatórios, Registos, Calendário). Nada inventado — só navegação.
- **Site público**: o CTA da faixa amarela passou de castanho ao azul de agir;
  o cabeçalho móvel já não transborda a 375 px (contentor e alvos ajustados
  em ecrãs pequenos); «O Lapispro» já não parte com «O» órfão; o passo 4
  («Proposta do Lapispro, decisão sua») cabe numa linha como os restantes.

## [0.126.0] — 2026-09-05

### Adicionado

- **«Aperfeiçoar redação» na ocorrência disciplinar dos Registos** (SUP-U8FMAE):
  ao escrever a descrição de uma ocorrência disciplinar, o professor pode agora
  pedir à IA para reelaborar/corrigir o rascunho — exatamente como já acontece
  nas secções dos Relatórios. O botão só aparece para o tipo «Ocorrência
  disciplinar» e só quando o servidor confirma que a IA está disponível;
  escolher, aceitar ou ignorar a sugestão é sempre do professor — **o sistema
  propõe, nunca decide nem grava sozinho** (§3.3). Nenhum texto é gravado por
  este pedido: a sugestão chega por flash e só entra no formulário (ainda por
  submeter) se o professor carregar em «Usar sugestão».
- **Mesma capability dos Relatórios, sem alteração aos planos**: usa
  `ai_reports` (Pro e Institucional) através de um novo caso do enum
  `AiUseCase` (`EvidenceDescriptionRewrite`) — nenhuma capability nova,
  nenhuma mudança na composição comercial dos planos (CLAUDE.md §31).
- **As mesmas barreiras de privacidade dos Relatórios, na área dos Registos**:
  antes de qualquer envio, os nomes dos alunos da turma são substituídos por
  «Aluno A», «Aluno B» (e repostos na sugestão), e cada número, data ou hora do
  rascunho sai como marcador, nunca como algarismo — reaparecem inalterados na
  sugestão. Uma nova guarda (`App\Services\Evidence\Ai\IncidentRewriteGuard`,
  no molde da guarda equivalente dos Relatórios, sem a importar por estarem em
  áreas diferentes do produto) recusa qualquer resposta que altere um número,
  invente uma causa, um diagnóstico, uma medida disciplinar ou uma
  caracterização do aluno que não estivesse já escrita — uma sugestão recusada
  preserva sempre o texto original.

## [0.125.0] — 2026-09-05

### Adicionado

- **«Atraso» e «Falta de material» nos registos de turma** (SUP-RQZPAJ,
  SUP-ZPUQV5, SUP-5LNLBF): dois novos tipos de registo (`EvidenceKind`), ambos
  em «Comportamento e atitudes», ao lado de «Ocorrência disciplinar» e
  «Comportamento meritório» — nunca entram no cálculo da classificação (§14.3).
- **Aviso de acumulação**: quando um aluno atinge um múltiplo de 3 registos de
  «Atraso» ou de «Falta de material» na turma (3.º, 6.º, 9.º…), o professor
  recebe um aviso ao gravar, com o nome do aluno e a contagem, sugerindo um
  registo de comportamento no Inovar (grau 2) para alertar/informar o
  encarregado de educação. A contagem é por aluno (enrollment) na turma, sobre
  todos os registos desse tipo desde que a turma existe — nunca sobre um
  registo lançado à turma toda (`enrollment_id` nulo), que não conta para
  ninguém em particular. Vários alunos a atingir o limiar no mesmo lançamento
  produzem um aviso por aluno, agregado numa única mensagem (o mecanismo de
  toast só aguenta uma). A lógica vive em
  `App\Services\Evidence\DetectEvidenceAccumulationWarnings`, chamada tanto por
  `store()` como por `update()` — um registo pode ser corrigido para «Atraso»
  ou «Falta de material» depois de criado, e essa correção deve poder disparar
  o aviso tal como uma criação nova.
- **Correção sobre o pedido original** (SUP-ZPUQV5 corrige o SUP-RQZPAJ): o
  texto do aviso nunca sugere marcar falta de presença — sugere sempre um
  registo de comportamento no Inovar (grau 2).

## [0.124.7] — 2026-09-05

### Adicionado

- **Uma exceção do calendário ganha um caminho de correção** (SUP-L5U4NC):
  quem gere a estrutura do ano letivo vê agora, na faixa do topo, na célula do
  dia e na agenda de ecrã estreito, um pequeno link para «Estrutura do Ano
  Letivo», onde uma exceção se edita ou elimina. O relato original — «há
  eventos anteriormente criados que aparecem como feriado e não são feriados»
  — vem de importações antigas do calendário que classificavam tudo como
  `holiday`, antes do classificador atual; essas linhas continuam na base de
  dados tal como foram importadas, mas passam a ter, a partir do próprio
  calendário, um caminho direto até onde já era possível corrigi-las.

## [0.124.6] — 2026-09-05

### Corrigido

- **A assinatura já não abre página nova sozinha**: o bloco de fecho do PDF
  emagreceu (14→10 mm por cima, 12→10 mm na linha) e pede `page-break-before:
  avoid` — uma assinatura órfã numa página em branco lia-se como acidente de
  composição. O relatório de demonstração voltou de 3 para 2 páginas.

### Interno

- `.gitignore` passa a cobrir `/.gstack/` e `/tmp/` — estado local do fluxo
  de IA deixou de sujar o `git status`.

## [0.124.5] — 2026-09-04

### Corrigido

- **O cabeçalho dos relatórios em Word deixa de ficar colado ao corpo**
  (SUP-TZX4VG): a margem superior passa a acomodar o timbre completo e mantém
  o início do documento estável, com ou sem logótipo e linhas institucionais.

## [0.124.4] — 2026-09-04

### Alterado

- **O relatório exportado ganhou papel timbrado a sério** (SUP-DTQLDG): o
  bloco da escola fecha com uma régua fina, há mais luz entre o timbre e o
  corpo (margem de topo 36 mm no PDF, 3 cm no Word), e o título do documento
  passa a serifa (DejaVu Serif no PDF, Georgia no Word, Newsreader na
  pré-visualização) — nas três superfícies, porque a pré-visualização é o
  mesmo documento que o ficheiro.

## [0.124.3] — 2026-09-04

### Alterado

- **O gesto «arrumar» fecha a correção** (DESIGN.md §Movimento): ao concluir
  a correção de um elemento, em vez de um toast genérico aparece junto ao
  estado uma linha em serifa itálica — «Arrumado — guardado às HH:MM.» —
  com a hora real de `completed_at` (Europe/Lisbon) e a animação `ink-settle`.
  Só aparece no momento do gesto; ao voltar à página fica o estado normal.
- **Raio hierárquico** (DESIGN.md §Layout): os raios de canto passam a dizer a
  profundidade — controlo 6px · cartão 10px · modal/painel 14px — por uma só
  alavanca no bridge do Tailwind (`--radius-sm/md/lg/xl` em `app.css`), sem
  tocar componente a componente. Pills continuam redondas.

## [0.124.2] — 2026-09-04

Pesquisa no escolhedor de aluno do Acompanhamento — pedido no SUP-HWVGQE
(«se tiver muitas turmas, torna-se mais fácil»).

- Filtro local instantâneo por qualquer parte do nome ou pelo número: os
  nomes já estão em memória nesta página, e o servidor só sabe procurar
  nomes completos (índice cego) — quem tem 28 alunos à frente não quer
  escrever nomes completos.
- Acentos ignorados na comparação; ex-alunos incluídos na pesquisa (a
  história deles é exactamente o que este módulo existe para mostrar);
  vazio honesto quando nada corresponde.

## [0.124.1] — 2026-09-04

Lápis→tinta — a assinatura do DESIGN.md chega às classificações.

### Alterado

- **A coluna Proposta está sempre escrita a lápis**: cinza (`--pencil`),
  itálico, sublinhado tracejado. É a letra do sistema e nunca se veste de
  decisão — «o sistema propõe, o professor confirma» deixou de ser só a frase
  da página e passou a ser o desenho dela.
- **O Nível atribuído assenta a tinta** com o gesto «tinta a fixar»: ~200ms
  de assentamento (`--ease-relief`), re-disparado quando a decisão nasce ou
  muda; `prefers-reduced-motion` respeitado.
- Utilitários novos em `app.css`: `pencil-note` e `ink-settle`.

A guarda da marca (`BrandingTest`) apanhou um «LÁPIS» num comentário meu —
o produto chama-se Lapispro desde a 0.79.0 — e obrigou-me à minúscula. Boa
guarda.

## [0.124.0] — 2026-09-04

O DESIGN.md começa a existir no ecrã — fatias 1 e 2: papel + voz humana +
home de fecho.

### Alterado

- **Papel em vez de ecrã** (tema claro): fundo `hsl(42 30% 97%)`, fios e
  muted aquecidos; os cartões continuam brancos — objectos pousados no papel.
  As guardas de contraste passaram à primeira (o par dos theads foi
  reequilibrado para 40%).
- **Newsreader instalada** pelo mesmo cano da Instrument Sans (plugin de
  fontes do Vite, auto-hospedada) e exposta como `font-serif` — a voz humana,
  em dose pequena.
- **A home é a C2 aprovada**, com dados verdadeiros e nada inventado:
  saudação pela hora de Lisboa em serifa; o estado do dia em prosa («Falta
  confirmar N…» / «Tudo em dia.»); **Agora** = a turma mais pesada com o
  botão «Continuar correção»; **A seguir** em fila pautada; **Arrumado** com
  vistos âmbar (sem horas — a base não as sabe por turma, e não se inventa);
  e o fecho «*Tudo guardado — podes fechar.*» apenas quando é verdade. Os
  minutos estimados do mock ficaram no mock.
- Tokens novos com gémeo escuro: `--pencil` (a cor das propostas, para a
  fatia lápis→tinta) e `--ease-relief` (o easing único dos três gestos).
- Primeiros passos e Preparação do ano intactos.

### Por fazer (fatias seguintes do DESIGN.md)

Grelha lápis→tinta · gesto «arrumar» · raio hierárquico global.

## [0.123.1] — 2026-09-04

O sistema de design da app ganha fonte de verdade: **`DESIGN.md`** — saído de
uma consulta com três vozes (Claude + Codex + subagente independente),
pesquisa competitiva (Additio, iDoceo) e um mockup aprovado visualmente.

- Direcção «**Papel, Lápis, Tinta**» ao serviço do memorável escolhido:
  «alguém tratou disto por mim» — alívio como emoção-assinatura.
- Regras novas com dentes: âmbar é cuidado/feito (nunca CTA, nunca aviso);
  proposta a lápis → decisão a tinta; o vermelho nunca toca numa nota; sem
  clipes nem rasgados («não é preciso infantilizar»); Newsreader em dose
  pequena; home de fecho editorial como norte.
- `CLAUDE.md` passa a apontar: DESIGN.md manda na app, `.impeccable.md` no
  site público.
- Artefactos (3+1 mockups, board, aprovação) em
  `~/.gstack/projects/criativatek-lapis/designs/design-system-20260904/`.

Implementação do sistema fica para fatias próprias — este commit é só a
fonte de verdade.
## [0.123.0] — 2026-09-04

### Adicionado

- **Um único campo "Tem um código?" na página Plano** — substitui os dois
  formulários separados (voucher comercial e código de capacidades) por um
  campo único que resolve por EXISTÊNCIA para que sistema um código pertence:
  se existir em `capability_vouchers` (seja qual for o seu estado) usa
  exclusivamente `RedeemCapabilityVoucher`; senão, se existir em `vouchers`,
  segue o fluxo comercial `free_until` já existente (alvo sempre 'pro'); caso
  contrário, mensagem genérica. Os dois sistemas internos continuam
  intocados e separados — só a apresentação foi unificada — e as duas rotas
  antigas (`settings.plan.redeem-voucher`, `settings.plan.redeem-capability-voucher`)
  continuam a funcionar tal como antes. Nova rota
  `POST settings/plan/code` (`settings.plan.redeem-code`,
  `PlanController::redeemCode()`).
- **"Benefícios ativos" na página Plano** — lista as capacidades temporárias
  ativas da organização (voucher ou atribuição direta), uma linha por
  capacidade mesmo quando dois grants sobrepostos a concedem em simultâneo
  (fica a de expiração mais longa). Leitura pontual sobre `CapabilityGrant`,
  nunca usada para decidir acesso — essa continua exclusivamente em
  `Entitlements`.
- **Prevenção cruzada na emissão manual de códigos** — `AdminVoucherController::store()`
  e `GenerateCapabilityVoucher::handle()` recusam agora um código escrito à
  mão que já exista na tabela do outro sistema, fechando na origem a
  ambiguidade que o campo único acima tem de resolver por precedência.

## [0.122.1] — 2026-09-04

Segunda volta à página de Avaliações («pode fazer muito melhor» — e podia):

- **A acção principal é um botão a sério** — «+ Nova avaliação» navy com o
  menu de turmas por baixo, em vez de um `select` disfarçado de CTA.
  «Importar resultados» passa a botão outline.
- **Filtros com rótulo** (Estado · Finalidade · Período), na grelha que os
  Alunos já usam — um select solto não diz o que filtra até se abrir.
- **Datas em português** — «28/05/2027», `nowrap`, sem partir em duas linhas.
- **Finalidade em chip** discreto (outline), não texto perdido.
- **Barra de progresso** ao lado da fracção — verde quando a correção fechou,
  âmbar enquanto há trabalho; sem alunos aplicáveis não há barra (um vazio
  não é zero, §13.3).

## [0.122.0] — 2026-09-04

A vaga grande do «rever tudo» (SUP-7BAAB7): os componentes de design chegam a
mais de trinta páginas de uma vez.

### Alterado

- **Tabelas**: mais 13 listagens passam a `TableShell` — as densas do
  backoffice entram com o novo `head-class="text-xs"`. Ficam de fora, por
  razões estruturais e de propósito, as grelhas complexas (grelha de
  correção, pauta, resultados, migração de perfis, pré-visualizações de
  importação com múltiplos tbody).
- **Estados vazios**: 14 páginas adoptam `EmptyState`; dropzones,
  placeholders de horário, painéis `<details>` e variantes com markup próprio
  ficam como estão — não são vazios, e converter por converter era perder
  conteúdo.
- **Pílulas de estado com tom em toda a aplicação**: o mapa `statusTone`
  cresce para 30+ estados (suporte, intervenções, inscrições,
  classificações, importações, autoavaliações, anos letivos, comercial) e
  liga-se em 14 páginas. Dois mapas locais de cor morrem
  (`academic-years`, `intervenções`) e o das classificações passa a cumprir
  a regra escrita da casa: **proposto é cinza, confirmado é azul** — «o
  sistema propõe, o professor decide», também na cor. O comercial do
  backoffice mantém o seu mapa próprio (trial âmbar a expirar, suspensa
  vermelha) — semântica de negócio justificada, com gémeos dark.
- `SelfAssessmentController` e o calendário passam a enviar o valor cru do
  estado ao lado do rótulo.

### Guardas

- `statusTone.test.ts` fixa a regra proposto/confirmado e os tons de
  suporte/importações; `TableShell` ganha caso para o `headClass`.

Verificado: ci:check 4233 · vitest 561 · sonda no browser (tema escuro) —
faixas na coluna, «Ativo» verde nos anos letivos, suporte com âmbar à espera.

## [0.121.0] — 2026-09-04

Três reportes do botão na mesma noite (SUP-8Y3Q5Y, SUP-2YH94S/SUP-ASRM6E,
SUP-7BAAB7) — os três fechados aqui.

### Corrigido

- **As faixas do topo passam para dentro da coluna de conteúdo**
  (`AppBanners.vue`, montado no `AppSidebarLayout`). A sidebar é
  `fixed h-svh`: uma faixa montada fora do shell ficava com a ponta esquerda
  debaixo dela e empurrava o shell para fora do ecrã — a «faixa azul por
  baixo» do reporte era o próprio banner a transbordar. Dentro da coluna,
  ocupa a largura certa, empurra o header como conteúdo normal, e o overflow
  vertical é zero (medido). Vale para as quatro faixas: acesso técnico,
  privacidade, encerramento e resposta do suporte.
- **As três páginas do Suporte ganham contentor** (`mx-auto … p-4`) —
  estavam coladas à borda desde sempre (o SUP-ASRM6E de ontem já o dizia na
  0.117.1): título sem respiro, formulário full-bleed.

### Alterado

- **Avaliações (grelhas de correção) recebe a passagem de design**:
  `PageHeader` com as acções no sítio, `TableShell`, `EmptyState`, e as
  pílulas de estado com o tom da casa — «Em correção» âmbar, «Concluída»
  verde, «Agendada» azul — em vez de três cinzentos iguais. É a primeira
  página do backlog a adoptar; «tem de se rever tudo» continua verdade e o
  backlog existe para isso.

## [0.120.1] — 2026-09-04

O contexto de design (`.impeccable.md`) ganha a secção «Aplicação
autenticada»: tokens com marca nos dois temas, as quatro peças partilhadas, a
regra 60/30/10 e a convenção das superfícies — para a próxima mão (humana ou
não) desenhar a partir do que existe em vez de redescobrir.

## [0.120.0] — 2026-09-04

Os quatro padrões repetidos viram componentes, e o Painel ganha as tintas do
site — fatias 3 a 5 do plano «mais cor».

### Adicionado (components/, cada um com o seu teste ao lado)

- **`StatCard`** — o cartão de estatística que o Painel copiava à mão. Assenta
  nas superfícies tintadas de `lib/surfaces.ts` + `card-soft`: a tinta é
  papel, nunca estado, e o número é `tabular-nums`.
- **`EmptyState`** — «estados vazios são vazios, nunca zero» do
  `.impeccable.md` tornado estrutural: título, porquê, e um slot de acção —
  um vazio sem saída é um beco.
- **`PageHeader`** — o Heading com sítio para as acções à direita. Coexiste
  com o `Heading.vue` (84 usos intactos); migração oportunista.
- **`TableShell`** — a moldura de tabela (canto, borda, `overflow-x-auto` do
  mobile, thead com o par AA da 0.119.0); as linhas ficam nas páginas, via
  slots.
- `surfaces.ts` ganha a convenção: superfícies novas só amber/mint/sky/plain
  (a paleta impeccable); violet/rose ficam pelos ecrãs de Estatística que já
  os usam.

### Alterado

- **Painel**: os três cartões de resumo passam a `StatCard` com um tom cada —
  céu = organização, âmbar = pendente, menta = pronto a seguir; tintas
  pálidas, a cor forte da página continua a ser a acção azul. «As minhas
  turmas» usa `PageHeader`; o cru `bg-amber-100` sem gémeo dark passa à
  paleta com gémeos; os cartões de turma ganham `card-soft`.
- **Alunos, Elementos, Turmas, Aulas**: tabelas → `TableShell`; vazios →
  `EmptyState`; cabeçalhos com botões → `PageHeader`. Sem tintas nas
  listagens — ficam calmas de propósito.

### Verificado

12 casos novos de componentes (mordidela provada por mutação no tom do
StatCard) · 559 vitest · 4233 PHPUnit · browser nos dois temas · 375×812 com
zero overflow e a tabela a rolar dentro da própria moldura.

## [0.119.0] — 2026-09-04

O tema escuro recupera a marca, e o chrome ganha identidade — fatias 1 e 2 do
plano «mais cor» aprovado a partir do SUP-UEVAH4.

### O que estava mal

O tema claro tinha a marca (sidebar navy, acentos âmbar); **o escuro era o
zinc genérico do starter kit** — primary branco, sidebar cinzenta com um
`--sidebar-primary: hsl(360 100% 100%)` sem sentido, gráficos de uma família
diferente da do claro. A identidade desaparecia exactamente no tema mais usado.

### Alterado

- **`.dark` reescrito na família do claro**: fundos com cast navy, acção em
  azul claro (um botão volta a parecer um botão), âmbar adaptado no accent,
  sidebar navy coerente com item activo âmbar, gráficos = as cinco tintas do
  claro com mais luz. Chave morta `--sidebar` apagada dos dois blocos (a bridge
  só lê `--sidebar-background`).
- **Item activo da sidebar** ganha a marca nos dois temas — rótulo e ícone em
  `--sidebar-primary` (âmbar) sobre navy-claro.
- **ContextBar com três estados**: com valor → tinta âmbar pálida + borda com
  navy (lê-se o contexto em vigor sem ler); neutro → aspecto antigo;
  desactivado → tracejado + opacidade (distinto de clicável).

### Guardas (`resources/js/lib/themeTokens.test.ts`, vistas vermelhas antes)

- **Paridade**: o `.dark` define exactamente as chaves do `:root` (excepto
  `--radius`). Um token novo sem gémeo escuro parte no commit.
- **Contraste AA calculado do próprio HSL** para os oito pares de que o chrome
  vive, nos dois temas. Apanhou logo um defeito pré-existente do CLARO:
  `muted-foreground` sobre `muted` dava 4.35:1 — abaixo da promessa AA do
  `.impeccable.md` — e é o par dos cabeçalhos de tabela. Escurecido para 43%.

Verificado no browser nos dois temas. Restam as fatias 3–6 (componentes
partilhados, dashboard, ecrãs diários, sonda final).

## [0.118.1] — 2026-09-04

### Corrigido

- **`GenerateCapabilityVoucher` repete agora a guarda `is_platform_admin`** —
  como já faziam `GrantCapabilitiesDirectly` e `DisableCapabilityVoucher`. A
  rota HTTP já estava atrás do middleware `platform-admin`; isto não era uma
  vulnerabilidade web conhecida, mas a Action, chamada diretamente (job,
  comando, teste), não repetia a guarda que as suas irmãs já tinham —
  inconsistência de defesa em profundidade entre Actions do mesmo módulo.

## [0.118.0] — 2026-09-04

O lote autónomo das sugestões do dia anterior — o alarme falso de integridade,
o circuito de suporte a fechar sozinho, e a cor a chegar aos ecrãs diários.

### O alarme falso morre nas linhas antigas

A 0.117.0 corrigiu o algoritmo de hash; esta re-hash as linhas escritas antes
dele. Uma `interim_assessment` ou um `report` antigos guardavam o hash do
`json_encode` ingénuo — no MySQL, que reordena as chaves de uma coluna JSON,
declaravam-se «adulterados» para sempre, mesmo intactos. A migração declara o
conteúdo guardado como nova base: o hash antigo não distinguia uma chave
reordenada de adulteração real — falhava para as duas — e um alarme sempre
aceso ensina a ignorar o verdadeiro. `calculation_snapshots` fica fora: o seu
hashing sempre foi canónico. Três casos novos, com a mordidela provada
(migração neutralizada → vermelho).

### Adicionado

- **«O suporte respondeu-lhe»** — faixa azul em todas as páginas autenticadas
  quando um pedido do próprio utilizador está à espera dele. Sem coluna nova:
  o estado `waiting_for_user` É o marcador — acende quando o operador
  responde, apaga quando o professor responde. A contagem partilhada só soma
  pedidos do próprio — fixado por teste, visto vermelho sem a partilha.
- **O título derivado à vista no reporte** — quem escreve (ou dita) vê «Vai
  entrar como: …» antes de enviar. Texto ditado não tem pontuação e o corte a
  70 às cegas produzia títulos a meio de palavra.
- **Cor semântica nas turmas e nas aulas** — o `statusTone` alastra: turma
  activa verde, aula dada verde, preparada azul, preparação neutra. O
  `badgeVariant` próprio das aulas sai; `/reports` já tinha cor e fica como
  está.

### Operação (sem código, feito em produção a 2026-09-04)

- **O scheduler passou a correr como `lapis`** — o dono das pastas privadas
  `0700`. `data-imports:prune` falhava de hora a hora desde 2026-08-30 por o
  cron viver no `lapis-deploy`; as pré-condições da «saída 1» foram
  confirmadas e o bloco do backup ficou onde as credenciais vivem.
  `docs/deployment.md` reescrito nesse ponto — e deixa de afirmar uma versão
  de produção que envelheceu 70 releases.
- **Reportes 6 e 7 exportados** para o GitHub (issues #3 e #4).
- **Revisão dirigida ao acesso técnico** (0.114.0): mass-assignment fechado,
  gate duplo na rota, 403 no middleware, motivo em enum fechado, auditoria com
  o causer certo — sem achados. Fica a decisão de produto: quais dos 5
  platform-admins devem mesmo ser técnicos.
- **`docs/workflow.md`**: duas sessões, uma working tree — nunca mais; a
  regra do worktree por sessão e do número escolhido depois do último fetch.

## [0.117.3] — 2026-09-03

### Added

- **Núcleo de atribuições temporárias de capacidades.** Presets, códigos,
  atribuições e resgates vivem num subsistema separado dos vouchers comerciais;
  os conjuntos de módulos ficam congelados e o plano/subscrição nunca muda.
- **Duas origens, um único direito temporário.** A emissão/resgate de código e a
  atribuição direta convergem em `capability_grants`, com expiração por data,
  revogação imediata e auditoria.
- **Packs multi-capability.** Um preset ou um código pode conter várias
  capacidades reais do catálogo ao mesmo tempo; todas ficam disponíveis
  enquanto o grant estiver em vigor, e todas regressam ao direito normal do
  plano na mesma expiração/revogação.
- **Backoffice e resgate pela organização.** O operador gere presets e códigos,
  atribui/revoga capacidades na ficha da conta e consulta todo o histórico; o
  titular da organização resgata códigos na página de Plano.
- **Cobertura de ciclo de vida e concorrência.** Os testes prendem datas,
  isolamento, sobreposição, múltiplas capacidades, precedência do bloqueio,
  capacidade sob lock, autorização e autoria dos eventos.

### Changed

- **O resolver canónico reconhece atribuições em vigor.** Uma atribuição só
  promove a `Allowed`; nunca bloqueia e nunca vence um override administrativo
  explícito com `enabled=false`. Nenhum `PlanVersion` é lido, escrito ou
  reinterpretado por esta funcionalidade.

## [0.117.2] — 2026-09-03

Os estados dos elementos de avaliação ganham cor semântica — pedido no reporte
SUP-UEVAH4 («é tudo muito neutro»), cuja captura mostrava três estados
diferentes em três pílulas cinzentas iguais.

### Adicionado

- **`lib/statusTone.ts`** — mapa estado→tom sobre a paleta que já existia
  (`qualitativeToneClasses`), aplicado nas pílulas da lista de elementos e da
  grelha de correção: concluído/publicado verdes, em correção âmbar,
  preparado azul, cancelado vermelho, rascunho e arquivado neutros.
- Mapeado pelo **valor** do enum e nunca pelo rótulo — os rótulos são pt-PT e
  mudam; um estado desconhecido fica neutro em vez de inventar cor. A cor é
  reforço: o rótulo continua sempre lá.

### Guardas

- `statusTone.test.ts`, visto vermelho com o mapa deliberadamente trocado
  antes de verde — inclui a asserção de que as classes vêm da paleta da casa
  e não de uma segunda.

As restantes pílulas de estado da aplicação (turmas, relatórios, aulas, …)
usam o mesmo padrão e ficam para alastrar com o mesmo mapa.

## [0.117.1] — 2026-09-03

O ecrã de Alunos passa a ocupar a largura toda, como o Painel — pedido no
reporte SUP-9S72UL, feito de dentro da aplicação.

### Alterado

- **`/students` perde o `max-w-5xl` centrado.** Num monitor largo era uma ilha
  estreita desalinhada da barra de filtros do topo, que estica sempre; agora
  título, filtros e tabela partilham a mesma régua e a tabela acaba onde a
  barra acaba. Verificado a 1920 (tabela passa de 1024 para a largura útil) e
  a 375 (zero overflow; a tabela rola no seu próprio scroller).

O reporte foi respondido dentro da aplicação — o circuito completo da Central
de Suporte, do botão à resposta, na mesma tarde.

## [0.117.0] — 2026-09-03

> **Nota de âmbito.** Metade destas correcções foi publicada na **0.116.0**,
> cujo commit tinha outro assunto — a captura de ecrã do reporte — e as
> arrastou consigo: o `.env.example`, o `down()` da triagem de suporte, o
> `TestCase` e nove ficheiros de teste. A 0.116.0 não é reescrita, porque um
> changelog regista o que aconteceu; esta entrada descreve o trabalho inteiro,
> e o que resta dele está aqui.

O CI estava vermelho havia dois dias e ninguém tinha visto: cinco runs
seguidos, 36 testes a falhar, e **nenhum deles reproduzível em local**. A
suite local corre SQLite em memória; o CI e a produção correm MySQL. Tudo o
que segue esteve sempre partido — só que no motor onde ninguém olhava.

### O que estava partido no produto, e não nos testes

- **A prova de integridade não sobrevivia a uma leitura.**
  `InterimAssessment::hashFor()` e `Report::hashFor()` faziam `json_encode` do
  array e o hash disso. O MySQL guarda JSON num formato binário próprio e
  devolve o objecto **com as chaves reordenadas**, portanto o hash recalculado
  nunca voltava a bater: `is_intact` e `snapshot_intact` eram `false` para uma
  fotografia intacta e para um relatório finalizado que ninguém tocou. O SQLite
  devolve o texto tal e qual, e por isso a suite nunca viu nada. O padrão certo
  já existia em `CalculationSnapshot` — está agora extraído para
  `App\Support\Hashing\CanonicalPayload` e os três modelos usam-no.
- **`migrate:rollback` rebentava a meio.** O `down()` da triagem de suporte
  largava o índice de `assigned_to` antes da chave estrangeira que depende dele;
  o MySQL recusa (erro 1553) e o SQLite não. A ordem passa a ser chave
  estrangeira, índices, colunas — a única que serve os dois motores.
- **A página de privacidade podia ficar sem responsável pelo tratamento.** As
  seis `LAPIS_LEGAL_*` estavam no `.env.example` presentes e **vazias**, e uma
  chave vazia não cai no default do `config`: `env()` devolve a string vazia.
  Ficam comentadas. Quem copia o ficheiro — o CI, e qualquer instalação nova —
  passa a receber os valores em vigor.

### Alterado

- **Rolar para trás uma conta na condição «promotional» é recusado, e diz
  porquê.** O valor foi acrescentado ao CHECK pela migração do instantâneo
  comercial, portanto estreitar a lista de volta fazia o MySQL recusar o
  `ALTER` com uma mensagem que nomeia a constraint e não a conta. A recusa
  junta-se à que já existia para o preço contratado: relabelar uma conta para
  caber numa restrição antiga seria reescrever o que foi acordado.

### Guardas

- `PlanVersionRollbackSafetyTest`: **a recusa da condição «promotional»** —
  vista vermelha duas vezes, primeiro como o erro 3819 que estava a falhar o
  CI, depois com a guarda errada a responder porque a adesão ao Base grava
  preço e período.
- `TestCase::assertSameJsonPayload()`: compara payloads de colunas JSON sem
  depender da ordem das chaves, mantendo o rigor de tipos que
  `assertEqualsCanonicalizing` deitaria fora. Nove asserções passaram a usá-lo.
- O teste da transacção do trabalho de casa deixou de criar um **trigger em
  sintaxe SQLite** — que nunca correu no motor de produção, e cujo gémeo MySQL
  seria pior, porque `CREATE TRIGGER` faz commit implícito e levaria a
  transacção do próprio teste. Um gancho de modelo prova o mesmo nos dois.
- `ActivateProTrialTest` deixou de listar as tabelas **do servidor inteiro**:
  num servidor partilhado por vários projectos, `billing_profiles` aparecia
  uma vez por base.
- Testes que escreviam valores que o domínio não tem — `role = 'teacher'` em
  `class_teachers`, o código de um nível («NA») numa coluna DECIMAL — passam a
  escrever o que a produção escreve.

## [0.116.0] — 2026-09-03

O primeiro reporte real feito pelo botão (SUP-2B5T3J) trouxe um defeito e duas
instruções — e as três fecham aqui.

### O defeito: a captura saía escura

A imagem chegava toda escurecida a 50%. Causa: ao capturar escondia-se
`[role="dialog"]` e o botão — mas o véu do diálogo
(`data-slot="dialog-overlay"`, `bg-black/50`) é um **irmão** do conteúdo, não
um filho, e ficava na fotografia. Verificado na própria imagem do reporte:
dashboard legível sob um véu uniforme.

### Alterado

- **A captura acontece no clique de «Reportar problema»**, antes de existir
  diálogo — o que elimina o véu pela raiz e dá a imagem do ecrã como ele
  estava no momento do defeito, não depois de duas navegações. Usa a **via
  silenciosa** (redesenho do DOM): um clique para reportar não é um clique
  para responder ao pedido de partilha de ecrã do browser.
- **Capturar não é enviar.** Tudo o que a certificação era continua igual:
  a imagem fica à vista, amplia-se a 1:1, só segue com a caixa marcada, e a
  regra é imposta no servidor. «Repetir captura» mantém a via completa — e
  passa a esconder também o véu.
- **Sem «Assunto» nem «Resumo».** O servidor deriva: o resumo é a primeira
  linha da descrição com os espaços colapsados — texto ditado chega sem
  pontuação — encolhida a 70 caracteres; a categoria nasce «other» e a
  triagem do backoffice reclassifica quando fizer diferença.

### Guardas

- Vitest: **em `silent` o `getDisplayMedia` nunca é tocado** — visto vermelho
  contra a versão antiga, onde a opção não existia.
- PHPUnit: **um reporte só com descrição entra**, com resumo derivado e
  categoria «other» — visto vermelho contra a validação antiga, que exigia os
  dois campos.

## [0.115.1] — 2026-09-03

A apresentação dos planos passa a começar pela entrada gratuita na página
inicial e torna mais clara a condição de lançamento do Pro enquanto ela está
disponível. Não mudam planos, preços, rotas nem condições comerciais.

### Changed

- **Base gratuito em primeiro plano na landing pública.** O bloco de planos
  deixa de mostrar 44,90 € e apresenta o Base gratuito no ano letivo 2026/27,
  com ações separadas para criar uma conta gratuita e conhecer os planos.
- **Preço Fundador como referência principal em `/planos`.** Enquanto a
  campanha Membro Fundador estiver aberta, o cartão Pro apresenta 29,90 €/ano
  como preço principal e 44,90 €/ano como preço regular de referência. Quando
  a campanha fecha, mantém-se apenas o preço regular de 44,90 €/ano.

## [0.115.0] — 2026-09-03

A Política de Privacidade nomeia o GitHub antes de a exportação de reportes
ligar — os pontos 2 e 3 do ADR-0013, que eram a condição legal para configurar
o token.

### Alterado

- **«Subcontratantes»** ganha o GitHub, Inc. — sociedade dos EUA, subsidiária
  da Microsoft — como alojamento do sistema interno de acompanhamento de
  problemas; **«Transferências internacionais»** diz que essa parte não fica
  necessariamente no EEE.
- **«Contactos e suporte»** descreve a exportação como ela é: caso a caso, por
  decisão da equipa, só composição técnica — e diz pela negativa o que nunca
  segue: **o texto que o utilizador escreveu, o nome, o email e as imagens**.
  É a lista `ALLOWED` do `IssueGithubPayload` dita por palavras.
- **«Durante quanto tempo»** ganha a exceção que estava implícita: no fim do
  prazo o issue exportado é reescrito e fechado, que é o máximo que a API do
  GitHub permite — e o histórico de edições fica, acessível à equipa. É
  exactamente por isso que exportar é uma decisão e não um automático.

### Guardas

- **Um caso novo em `SupportPrivacyAlignmentTest`**, visto vermelho contra o
  texto antigo: prende quem recebe, o que nunca segue, o «caso a caso», a
  exceção do histórico de edições — e que não há `**` a fingir ênfase numa
  página que renderiza texto plano.

### Por fazer

O parágrafo da IA (falso desde 2026-09-01) continua bloqueado em confirmar o
tier da chave Gemini. O ADR-0013 regista-o no item 2.

## [0.114.0] — 2026-09-03

> **Escrita como 0.112.0 num ramo paralelo e renumerada no merge.** Esse
> número já tinha sido publicado a partir da outra linha de trabalho — e já
> estava em produção — quando este commit chegou ao `origin`. Duas pessoas
> escolheram o mesmo número porque ambas o escolheram **antes** do último
> `git fetch`; é o único momento em que essa escolha é fiável.

Acesso técnico deixa de ser só "um admin da plataforma pode impersonar
qualquer conta" e passa a ser uma permissão distinta, com motivo e o ator real
preservado no registo de atividade. Ver [ADR-0014](docs/adr/0014-technical-support-access.md).

### Adicionado

- **`is_support_technician`**, uma capability de plataforma distinta de
  `is_platform_admin` — não basta ser admin da plataforma para iniciar acesso
  técnico a uma conta. Autorizada por defeito a quem é promovido a admin
  interno (`lapis:make-admin` ou «Tornar admin da plataforma»), e **revogável
  individualmente**, sem tocar no resto do acesso administrativo, com
  `lapis:grant-support-access {email} --revoke`.
- **Motivo com categoria fechada** ao iniciar o acesso — assistência técnica,
  diagnóstico, manutenção, segurança, incidente, verificação técnica ou outro
  — com referência de pedido e nota opcionais. **Nenhum pedido de suporte é
  exigido**: o acesso não depende de ter existido um.
- **`support_access_id`**, um identificador que junta o início e o fim de uma
  mesma sessão de acesso técnico no registo de atividade, mesmo com o ID de
  sessão PHP a mudar no `Auth::login()`.
- Banner e botão do backoffice atualizados para "Acesso técnico ativo" /
  "Iniciar acesso técnico" / "Terminar acesso" — deixa de se ler como uma
  frase solta sobre impersonação e passa a nomear o que está a acontecer.

### Corrigido

- **O registo de atividade deixava de dizer a verdade a meio de uma sessão de
  acesso técnico.** `AuditLog::record()` atribuía o causer a
  `auth()->user()`, que durante a impersonação já é o professor — qualquer
  ação normal praticada nesse intervalo ficava gravada como tendo sido feita
  por ele, não por quem estava de facto a operar a conta. Corrigido na única
  função que decide isto: quando existe uma sessão de acesso técnico ativa, o
  causer é sempre quem entrou, e a distinção fica em
  `properties['acting_as_user_id']`. Fora de uma sessão de acesso técnico, o
  comportamento é idêntico ao de antes.

### Documentos legais

- Termos, Política de Privacidade e Acordo de Tratamento de Dados passam a
  descrever expressamente o acesso técnico: pessoal especificamente
  autorizado, as finalidades enumeradas, sem depender de pedido prévio, e
  sempre identificado como tal no registo de atividade — nunca como uma ação
  do professor. Versão `2026-09-03` nos três; sem reaceitação forçada.
## [0.113.0] — 2026-09-03

Quem reporta um problema pode ditá-lo em vez de o escrever — e sabe, antes de
falar, quem transcreve a sua voz.

### Adicionado

- **Botão «Ditar»** ao lado de «O que aconteceu», no diálogo de reporte. Fala
  contigo em pt-PT, contínuo, e reata sozinho quando o browser se desliga no
  silêncio — sem isso perde-se a segunda metade da frase e a culpa fica do
  botão. O texto entra numa linha nova a partir do que já estava escrito, e
  edita-se à mão depois de parar.
- **`resources/js/lib/dictation.ts`** — API nativa do browser, zero
  dependências novas, zero código de servidor, zero áudio guardado.

### A decisão que este trabalho obrigou a tomar

A API de reconhecimento de voz do browser é, **por omissão, um serviço
remoto**. A MDN di-lo por palavras suas: «your audio is sent to a web service
for recognition processing». Desde o Chrome 138 existe um modo no dispositivo
(`processLocally`), e a sonda em produção, no Chrome 152, respondeu isto:

```
pt-PT · local  · dictation → unavailable
pt-PT · local  · command   → downloadable
pt-PT · remoto · dictation → available
```

Igual em pt-BR, en-US, es-ES e fr-FR. **Ditado contínuo no dispositivo não
existe hoje, em língua nenhuma**; só existe o nível `command` — «frases curtas
de vocabulário limitado» — que não serve para descrever um defeito em fala
corrida.

Por isso o código **tenta primeiro o dispositivo e cai no remoto**, e por isso o
ecrã diz qual dos dois se aplica **antes** de começar a ouvir. Quem só vê o
aviso depois de falar já falou — e essa é a única decisão que aquele texto
existe para permitir. É também a única diferença de fundo em relação ao sistema
equivalente do Plaanly, que usa o motor remoto sem o dizer em sítio nenhum.

`processLocally` **só fica `true` quando foi verificado**. Num browser sem o
estático `available()` atribuí-la é um no-op silencioso e o áudio segue para a
rede exactamente como seguiria sem ela: nesse caso o modo é `remote`, que avisa,
e nunca `local`, que prometeria o que não pode cumprir.

### Alterado

- **A Política de Privacidade diz quem transcreve.** Parágrafo novo em
  «Contactos e suporte»: que é o próprio navegador e não o Lapispro, que hoje no
  Chrome e no Edge o áudio vai para a Google, que o som **nunca passa por nós
  nem é gravado**, e que o pedido de não escrever nomes de alunos vale igual
  para os ditar.
- **As mensagens de erro deixam de ser nomes técnicos.** `no-speech` — o mais
  comum de todos, porque se chega ao fim de uma pausa e o browser desiste —
  passa a «Não ouvi nada» em vez de fazer parecer defeito o que foi silêncio.

### Guardas

- **16 casos** em `dictation.test.ts`, dois deles vistos a falhar de propósito
  contra a versão partida: o que impede `dictationMode()` de dizer `local` num
  browser onde isso não se pode verificar, e o que impede o aviso de deixar de
  nomear para onde vai o áudio.
- **O texto do aviso vive na biblioteca, não no template** — mesmo motivo por
  que o aviso da captura de ecrã vive no `screenshot.ts`. Um aviso escrito só
  no `.vue` desaparece no primeiro refactor e não há nada que se queixe.
- **Um caso novo em `SupportPrivacyAlignmentTest`**, visto a falhar contra o
  texto anterior. O ditado é o único caminho em que algo do utilizador sai sem
  passar por nós — e é por isso mesmo fácil de não declarar: nada nos nossos
  registos o mostraria.

### Verificado no browser

Chrome 152 em `lapis.test` (tratado como contexto seguro — a API não existe em
`http://`), sessão autenticada: o botão aparece, o aviso está lá antes de haver
voz, o estado alterna para «Parar de ouvir» com o prefixo «A ouvir», e a sessão
termina sozinha com `no-speech` quando não há som. A 375×812: zero overflow
horizontal, botão dentro do viewport, sem sobreposição com a etiqueta.

### Por fazer

Continua o parágrafo da IA — a Política afirma que nenhum dado é enviado para
um fornecedor de IA, falso desde 2026-09-01 —, à espera de confirmar se a chave
do Gemini está em tier pago.

## [0.112.0] — 2026-09-02

A Política de Privacidade passa a dizer o que o botão de reportar recolhe. Entre
a 0.106.0 e a 0.109.0 o código foi à frente do texto, e nada os prendia um ao
outro.

### O que estava mal, com precisão

**Não era falso, era incompleto** — e numa página de privacidade dá no mesmo
para quem a lê. O parágrafo «do formulário do site recolhemos… não guardamos
informação sobre o seu navegador… não aceita ficheiros anexos» sempre esteve
limitado ao formulário público, e esse não mudou: recusa o contexto técnico, e um
teste afirma-o. O que faltava era a frase seguinte — a Política dizia «pode
também abrir um pedido dentro do Lapispro» e nunca dizia o que **esse** recolhe.

### Alterado

- **Três parágrafos novos** na secção «Contactos e suporte»: o contexto do ecrã
  (nome do ecrã, endereço com os identificadores substituídos, família e versão
  do navegador, sistema, tamanho da janela); as mensagens técnicas, os pedidos
  falhados e os erros; e as imagens — com a decisão que as acompanha.
- **O parágrafo do formulário público passa a dizer que é do público.** Uma
  afirmação verdadeira sobre metade de um canal, escrita como se fosse sobre o
  canal inteiro, lê-se como uma promessa que não se cumpre.
- **A LIA fica com o âmbito explícito:** o reporte de dentro da aplicação assenta
  na alínea b) e está fora daquele documento, que trata do canal público. As
  duas linhas da tabela §5 que liam mais largo do que a verdade — «Sem anexos» e
  «User-Agent nunca lido nem guardado» — passam a dizer de que canal falam.
- **A Política avisa o que a aplicação não consegue fazer:** uma imagem de um ecrã
  pode mostrar nomes e classificações, a aplicação não os reconhece dentro de uma
  imagem, e por isso a decisão é de quem a envia — com a imagem à vista.

### Guardas

- **Três casos novos** em `SupportPrivacyAlignmentTest`, vistos a falhar contra o
  texto antigo antes de passarem com o novo. Um deles não lê texto nenhum:
  publica no `/contacto` com contexto técnico e afirma que ele não é guardado —
  porque escrever que o formulário público o recusa não chega, tem de o recusar.
- **Um teste instável corrigido pelo caminho.** `DataExportTest` criava duas
  turmas com `'7.º '.fake()->randomLetter()` e afirmava que a etiqueta de uma
  não aparecia — falso uma vez em cada 26. É o pior tipo de vermelho: o que
  ensina a repetir a suite em vez de olhar para ela.

### Por fazer

O parágrafo da IA continua a afirmar que nenhum dado é enviado para um
fornecedor, e é falso desde 2026-09-01. Fica para quando a facturação do projecto
Google estiver activa **na chave que a aplicação usa** — a API ainda responde
`FreeTier`, e a frase correcta depende disso.

## [0.111.0] — 2026-09-02

Um reporte pode sair para um rastreador externo — **por acto de uma pessoa, e com
a funcionalidade desligada até haver trabalho legal feito**. Ver
[ADR-0013](docs/adr/0013-issue-export.md).

### Adicionado

- **Exportação para GitHub Issues**, com uma **nota obrigatória** escrita por
  quem exporta. A nota não é burocracia: é a única prosa que atravessa a
  fronteira, e tê-la de escrever obriga a ler o pedido antes de o mandar para
  fora. Um botão que exportasse sem nota seria o automático que o Plaanly faz,
  com um clique pelo meio.
- **Lista de permissões, e nunca de exclusões.** `IssueGithubPayload::ALLOWED`
  enumera o que pode sair, e o teste compara por **igualdade** com uma lista
  literal. «Tudo menos o `subject`» vaza no dia em que alguém acrescenta uma
  coluna; isto quebra nesse mesmo dia.
- **Não sai** o resumo, a descrição, nenhuma mensagem, o nome ou email de quem
  reportou, as imagens, nem **a consola** — a única parte do contexto que leva
  texto que a aplicação não compôs. O título também não leva o resumo, pelo
  mesmo argumento da ADR-0011 §14 que o manteve fora dos emails.
- **Expurgo aos 24 meses**, com a limitação escrita: a API não permite apagar um
  issue, só reescrevê-lo e fechá-lo — e o GitHub guarda o histórico de edições.
  Dentro do Lapispro a anonimização apaga; lá fora, reduz. É essa diferença que
  faz de exportar uma decisão e não um passo.

### Desligado, e é essa a condição para existir

Sem `LAPIS_SUPPORT_GITHUB_TOKEN` e `LAPIS_SUPPORT_GITHUB_REPOSITORY` o botão não
aparece e a acção recusa-se a correr. **A ADR-0013 enumera o que falta antes de
ligar** — reescrever a LIA §2 e §5, nomear o GitHub como subcontratante,
declarar a excepção à promessa de eliminação, e confirmar que o repositório é
privado. Nada disso está feito.

### Corrigido

- **68 ficheiros de teste deixam de ter data de validade.** Os fixtures criavam
  subscrições com `starts_at => now()->subDay()` e os testes viajam para datas
  fixas: `AcademicYearCalendarTest` passou a devolver 403 às nove da manhã de
  hoje, quando «ontem à mesma hora» passou a ficar **depois** da data visitada.
  Terceira armadilha desta família em dois dias, por isso varri a suite: 79
  ocorrências passam a uma âncora fixa anterior à data mais antiga que a suite
  visita. Cada uma delas ia partir sozinha, uma a uma, com uma mensagem a apontar
  para outro sítio que não a causa.

## [0.110.0] — 2026-09-02

A fila do backoffice passa a dizer por onde começar e de quem é cada pedido.

### Adicionado

- **Severidade interna** — impede o trabalho, tem alternativa, cosmético. Três
  degraus e não cinco: uma escala em que ninguém sabe distinguir o segundo do
  terceiro dá uma fila ordenada por hesitação.
- **Atribuição** a si próprio, e largar. Uma lista de operadores por quem
  escolher exigiria um ecrã de operadores que não existe; quando houver mais do
  que uma pessoa a triar, isto cresce com um ecrã e não com um campo de texto.
- **Filtros por severidade e por «por atribuir»** na fila, que é a pergunta que
  se faz a uma fila ao abri-la.
- **«Copiar como texto»** na ficha: o pedido inteiro — referência, rota, browser,
  erros, pedidos falhados e consola — pronto a colar onde for preciso. É o que
  dá quase todo o valor de exportar para um rastreador externo, sem transferir
  nada para lado nenhum, e o que vai para a área de transferência é o que está no
  ecrã.

### Isto não é a prioridade que a ADR-0011 §13 recusou

A §13 rejeitou níveis e SLA, e com razão: um nível **mostrado ao cliente** é uma
promessa, e não há promessa nenhuma por trás. A severidade daqui é interna, nunca
devolvida ao professor — exactamente como `technical_code` já não é — e não
notifica ninguém. Se algum dia aparecer num ecrã de utilizador, passou a ser a
coisa que a §13 recusou.

### Uma limitação do MySQL que fica escrita

O par `assigned_to` / `assigned_at` **não tem CHECK**, ao contrário dos outros
pares deste domínio, e não é esquecimento: o MySQL recusa-o com o erro 3823 —
uma coluna usada numa chave estrangeira **com acção referencial** não pode
aparecer num CHECK, e `assigned_to` tem `ON DELETE SET NULL`. As alternativas
eram piores: sem o `nullOnDelete`, apagar a conta de um operador ficaria
bloqueada por um pedido antigo. A invariante passa a viver numa única porta —
`TriageSupportRequest::assign()` grava as duas colunas de uma vez — com um teste
a afirmá-la, que é o que a base faria se pudesse.

### Rasto

`support.severity` e `support.assigned` levam **autor**, ao contrário da criação
de um pedido (ADR-0011 §10): um pedido nasce sem autor no rasto porque o autor
seria o titular dos dados; um acto do operador serve justamente por se saber quem
o praticou. O nome de quem recebe a atribuição **não** entra — um identificador a
mais no rasto é um a mais. Severidade e atribuição sobrevivem à anonimização,
como `resolved_by`.

## [0.109.0] — 2026-09-02

Captura de ecrã e imagens num reporte — e a certificação de quem as envia, que é
a parte que torna isto defensável.

### Adicionado

- **`support_attachments`**, no disco **privado** e sem endereço próprio. Quem
  serve a imagem é um controlador atrás da política do pedido — o mesmo
  `user_id` e mais ninguém. O sistema equivalente do Plaanly guardou as capturas
  num disco público e deixou a rota autenticada: o caminho era adivinhável e a
  autenticação não valia nada.
- **O nome original nunca toca no disco.** Um ficheiro chamado
  «pauta-do-7A-com-notas.png» seria ele próprio um dado pessoal no caminho — e
  um caminho lê-se sem abrir nada.
- **`multipart`, nunca base64 em JSON**, que é a classe inteira de 422 de que o
  código do Plaanly se desculpa em comentários.

### A certificação é uma condição, não um campo

- A captura entra **desmarcada**; é preciso carregar para a tirar.
- Vê-se antes de seguir, com ampliação a 1:1 — uma miniatura dentro de um
  diálogo não se revê.
- A caixa é própria da imagem, separada do resto: *«Revi esta imagem e confirmo
  que não mostra dados sensíveis de alunos.»*
- **Sem essa marca a imagem não segue — e o reporte segue na mesma.** Bloquear o
  envio inteiro ensinaria a marcar sem olhar. A regra vive no servidor: uma
  imagem que chegue sem certificação é descartada, mesmo que o cliente jure o
  contrário.
- Fica registado o que aquele aceite cobria: quantas imagens, se a captura foi
  certificada, e **que aviso concreto foi mostrado**. Saber que alguém aceitou
  não diz o que aceitou.

### O aviso nunca falta, e essa foi a correcção mais importante

A primeira versão só avisava quando o detector reconhecia alguma coisa. Mas o
detector reconhece **formatos** — emails, telefones, identificadores — e um nome
próprio não tem formato. A página de resultados de uma turma, que é uma tabela
com seis nomes de crianças contra as suas classificações, não disparava nada: o
ecrã mais perigoso do produto seria o único a não avisar de coisa nenhuma, e a
ausência de aviso lê-se como «isto é seguro». Agora avisa sempre, e diz mais
quando reconhece mais.

### `modern-screenshot`, e não `html2canvas`

O óbvio não servia. O `html2canvas` traz um analisador de CSS próprio e rebenta
com `Attempting to parse an unsupported color function "oklch"` — e `oklch()` é
o formato em que o Tailwind 4 escreve **todas** as cores deste projecto. Não é
configurável. Descoberto a correr no browser, não a ler documentação: a captura
falhava em silêncio porque o `catch` a engolia. O substituto clona o DOM para um
`foreignObject` de SVG, o que faz o próprio browser interpretar o CSS.

Antes dele, `getDisplayMedia` — que dá a imagem verdadeira, e que em `http://`
local nem existe, porque `navigator.mediaDevices` só aparece em contexto seguro.

### Retenção

A anonimização aos 24 meses apaga as linhas **e os ficheiros**. Apagar a linha e
deixar o ficheiro seria a pior das duas metades.

## [0.108.0] — 2026-09-02

O reporte passa a levar o que aconteceu no browser antes de alguém carregar no
botão — consola, pedidos que falharam e erros por apanhar.

### Adicionado

- **Anéis ligados no arranque da aplicação, e não no clique.** É a única parte
  disto que não se pode fazer de outra maneira: quando alguém carrega em
  «Reportar problema», o erro já aconteceu há dez segundos e a consola já se
  perdeu. 100 linhas de consola, 50 pedidos, 10 erros — em memória, e só saem
  se a pessoa abrir o formulário e enviar.
- **A rede guarda método, rota mascarada e estado. Nunca o URL** — é onde vivem
  os identificadores e os tokens, e um 500 numa rota diz o mesmo sem os levar.
  Um estado `0` é «nem chegou a haver resposta», que é diferente de um 500 e se
  diz diferente.
- **Diagnóstico do ecrã na ficha do backoffice**, com os erros e os pedidos com
  estado ≥ 400 em destaque. Não entra na pesquisa: a fila continua a procurar por
  referência e por email, nunca por dentro do que veio do ecrã de alguém.

### Uma decisão que vale a pena saber

**Um objecto na consola é resumido à sua forma, não serializado.** Um
`console.log(props)` numa página de resultados é uma pauta inteira; guardado
assim, fica `props {alunos,turma}`. Com o tecto de 500 caracteres por linha,
serializar daria um JSON cortado a meio — pior para diagnosticar **e** com os
primeiros nomes lá dentro. Uma string continua a ir tal e qual. Verificado em
browser: o nome e o ULID da página não chegam à base.

### Alterado

- **O aviso no diálogo passa a contar o que segue**, item a item e com os
  números à vista, em vez de dizer «mais nada» — que tinha deixado de ser
  verdade no momento em que os anéis entraram. Um aviso desactualizado é pior do
  que nenhum.

## [0.107.0] — 2026-09-02

Um reporte feito pelo widget passa a dizer de que ecrã saiu e em que browser —
o suficiente para tentar reproduzir sem ter de perguntar, e nada além disso.

### Adicionado

- **`client_context`**, uma coluna JSON em `support_requests`. Uma coluna e não
  uma tabela: há exactamente uma linha destas por pedido, lê-se com ele e
  apaga-se com ele. Uma tabela 1:1 seria mais uma coisa que
  `AnonymiseSupportRequest` teria de se lembrar de limpar — e o que essa acção
  esquece não é um erro que se veja, é uma promessa de eliminação que deixa de
  ser verdade em silêncio.
- **A lista é fechada, e é essa a defesa.** `ClientContext` declara as chaves e
  os vocabulários: o browser vem de uma lista de sete, a versão é um inteiro, o
  viewport tem de ter a forma de um viewport. O que o esquema não reconhece **não
  entra** — não é limpo depois. Sobre dados que um cliente compõe, é a única
  forma de negar por omissão que funciona, e é o oposto de fazer expressões
  regulares sobre um despejo de consola.
- **Família e versão maior, nunca o User-Agent.** A string completa é uma
  impressão digital; «chrome 151» responde à única pergunta que um diagnóstico
  faz. O fuso horário não entra de todo: a aplicação corre toda em
  `Europe/Lisbon`, logo o fuso só distingue quem está fora dele — e aí
  distingue demais.
- **O aviso no diálogo diz agora o browser detectado**, por extenso. O que se
  mostra é o que segue.
- **O convidado não envia nada disto.** `/contacto` continua nos cinco campos do
  formulário, tal como a avaliação de interesse legítimo escrita promete.

### Guardas

- A **sentinela de auditoria** passa a injectar sentinelas também na rota e no
  contexto: é o teste que vai policiar isto sozinho, sem ninguém se lembrar de o
  actualizar.
- A **anonimização** anula `client_context` com o resto do que identifica, e o
  caso de retenção passa a criar o pedido **com** contexto — sem isso, afirmar
  que ele desaparece aos 24 meses seria afirmar coisa nenhuma.

## [0.106.0] — 2026-09-02

Reportar um problema deixa de obrigar a sair de onde se está. Um botão em todas
as páginas autenticadas abre o mesmo pedido de suporte de sempre — mesma fila,
mesmo fio de conversa, mesmo relógio de retenção — já com o ecrã onde a pessoa
estava. Quem encontra um defeito raramente o volta a encontrar depois de navegar
para outro lado, e era justamente essa a informação que se perdia no caminho.

### Corrigido

- **A rota deixa de levar identificadores.** `technical_route` guardava o
  `pathname` do referrer inteiro — `/classes/01M1…/alunos/01M1…/edit` ficava tal
  e qual numa coluna que um operador lê. Numa aplicação onde todas as URLs
  expõem ULIDs (§11.2), isso era guardar um apontador para a criança sobre quem
  o pedido é. Passa a `/classes/:id/alunos/:id/edit`: o nome do ecrã responde
  por inteiro a «onde é que a pessoa estava» e o resto não acrescenta nada.
  Visto a falhar antes de passar.

### Adicionado

- **`RouteMask`**, com um par em TypeScript. A regra vive no servidor — é a
  única porta, e convidado e autenticado passam ambos por ela; o do ecrã existe
  para quem envia **ver** o que envia, não para decidir o que sai. A fronteira
  dos seis algarismos é emprestada do `AiPayloadSanitizer`, e não inventada:
  duas regras diferentes para a mesma pergunta seria uma delas a estar errada.
- **`IssueReporter.vue`** no `AppLayout`, o que o põe em todas as páginas
  autenticadas e o mantém fora do backoffice, do site público e da autenticação,
  que têm outros layouts.
- **O que segue é dito por extenso**, com a rota à vista dentro do diálogo. Um
  aviso genérico não deixa ninguém decidir nada.

### Notas

Primeira fatia do reporte de issues. Sem esquema novo, sem anexos, sem captura
de ecrã e sem qualquer destinatário externo — essas fatias trazem trabalho legal
próprio e não entram à boleia desta.
## [0.105.8] — 2026-09-01

O processo de release passa a garantir que o bundle de SSR que viaja é o do
código que está a ser publicado — nunca um mais antigo.

A correção de SSR da 0.105.4 (`onMounted` em vez de `watch(..., {immediate:
true})` em `reports/Create.vue` e `records/HomeworkGrid.vue`) estava no
código-fonte de produção desde essa versão, ancestral de todas as seguintes.
Nunca chegou a correr lá. `bootstrap/ssr/ssr.js` em produção continuava a ser
o de 30 de agosto — anterior à correção — porque o passo documentado antes de
empacotar era `npm run build`, o script só do cliente, que nunca toca em
`bootstrap/ssr`. `lapis:build-package` inventariava o que encontrasse nessa
pasta sem nunca verificar se correspondia ao código que estava de facto a
publicar: três releases seguidas (0.105.4, 0.105.5, 0.105.6) levaram o
bundle antigo, com o `ERR_INVALID_URL` que a 0.105.4 dizia ter eliminado
ainda vivo em `reports/Create` e `HomeworkGrid`.

### Corrigido

- **`lapis:build-package` já não confia no que estiver em disco em
  `bootstrap/ssr`.** Antes de o inventariar, o comando reconstrói-o de facto
  (`npm run build:ssr`, que já reconstrói cliente e SSR na mesma invocação,
  para os dois nunca virem de dois estados locais diferentes). Um bundle
  desatualizado deixa de ser possível por construção — o que é empacotado é
  sempre o que a reconstrução acabou de produzir, nunca um resíduo de um
  build anterior.
- **Uma reconstrução falhada falha o pacote**, em vez de continuar
  silenciosamente com o bundle antigo que já lá estava. Empacotar sem SSR
  continua a ser válido — a aplicação renderiza no cliente, nunca fica
  partida —, mas só quando a reconstrução correu e não produziu nada, nunca
  quando a reconstrução nem chegou a correr com sucesso.
- Sem alteração funcional às frentes de IA/Gemini das 0.105.5/0.105.6, que
  esta versão preserva integralmente.

## [0.105.7] — 2026-09-01

Um modelo que responde «agora não» deixa de derrubar a funcionalidade.

Ao fim de uma tarde inteira a perseguir isto, o retrato é este: a Google retirou
o `gemini-2.5-flash` a meio do serviço (404), o tier `flash` passou a tarde em
503 — seis em seis pedidos — e os modelos `pro` respondem 429 com esta chave.
Todas essas respostas chegam em **menos de um segundo** e todas dizem a mesma
coisa: *este modelo* não te serve agora. Não dizem nada sobre o pedido. A
aplicação tinha um modelo só e nenhuma segunda hipótese, e um professor que
carregasse no botão não obtinha nada durante horas.

### Adicionado

- **Modelos de recurso** (`LAPIS_AI_GEMINI_FALLBACK_MODELS`), tentados por ordem
  quando o configurado responde **404, 429 ou 503**. Nada muda para quem não
  configurar nenhum.
- **Um 400 não anda à volta dos modelos.** Esse é sobre o pedido, e fazer a
  mesma pergunta malformada a um segundo modelo transforma um defeito em dois.
- **Um timeout também não.** A decisão «uma tentativa, sem repetição» que já
  estava escrita no driver mantém-se inteira, e pela razão que lá está: quem
  esperou por um timeout prefere ser avisado a esperar outra vez. O recurso só
  se aplica às falhas que chegam depressa.
- **Sem predefinição de modelos.** Um nome escrito neste repositório apodrece
  sem aviso — foi exactamente o que aconteceu hoje. Cada instalação declara o
  que verificou.
- **O modelo devolvido é o que respondeu**, não o que foi pedido, ou o registo
  de utilização atribuiria a resposta a quem nunca a deu.

## [0.105.6] — 2026-09-01

A substituta que a própria Google nomeia é lenta de mais para o tecto desta
aplicação. Medido em produção com o mesmo pedido, três vezes cada:
`gemini-3.6-flash` responde em **~30s**, `gemini-3.5-flash` responde **o mesmo**
em **~6s** — e o orçamento de tempo de um pedido é de 20s. Trocar o 404 por um
timeout não é corrigir nada; a 0.105.5 fez metade do trabalho.

### Corrigido

- **Produção passa a `gemini-3.5-flash`.** Mesma resposta, um quinto do tempo,
  dentro do tecto.
- **A linha 3.5 entra na tabela de raciocínio, e as duas metades divergem.** Na
  linha 2.5 a `flash` e a `flash-lite` aceitavam ambas zero e separá-las era
  prevenção. Aqui deixou de o ser: `gemini-3.5-flash` aceita zero e desliga o
  raciocínio; `gemini-3.5-flash-lite` responde **400** a zero e precisa do
  mínimo. A ordem dos prefixos, que existia por precaução, passou a ser o que
  impede um 400.
- **A linha do `3.6-flash` fica**, com a latência escrita ao lado. Uma linha
  desta tabela é um facto sobre um modelo, não uma recomendação para o usar.

## [0.105.5] — 2026-09-01

O Google retirou o `gemini-2.5-flash` e a IA parou em produção. O professor via
«Não foi possível obter uma sugestão neste momento» — a mensagem certa, que não
lhe conta a vida interna do sistema — e o log guardava o motivo: **404**, com o
texto da própria API a dizê-lo por extenso, «this model is no longer available to
new users», e a nomear a substituta.

### Corrigido

- **Produção passa a `gemini-3.6-flash`**, o modelo que a API nomeia no próprio
  404. Verificado antes de trocar: responde 200; o `gemini-2.5-pro` está
  igualmente retirado; o `gemini-flash-latest` responde mas é um apelido que
  muda de modelo por baixo dos pés, o que numa aplicação que promete resultados
  estáveis não é uma economia.
- **A tabela de raciocínio aprende a substituta.** O nome diz «flash» e a
  tentação era herdar-lhe a regra das outras flash — orçamento zero, raciocínio
  desligado. Medido contra a API real: zero dá **400**. Comporta-se como a
  `2.5-pro` e leva o mínimo legal. Aqui o valor pesa mais do que na `pro`: sem
  `thinkingConfig` nenhum, um só aperfeiçoamento de secção gastou **976 tokens a
  pensar de um tecto de 2048** — a mesma forma da avaria que a 0.101.5 corrigiu.
  Com o mínimo, 60 a 90.
- **Nenhuma linha da tabela foi inferida de um nome.** Cada uma foi medida
  contra a API; o resto da linha 3.x continua a não receber `thinkingConfig`
  nenhum, que é sempre um pedido válido.
- **O exemplo no backoffice** deixou de apontar um modelo morto.

## [0.105.4] — 2026-09-01

`reports/novo` carregava o contexto da turma (períodos, alunos, avaliações
intercalares) com um `watch(..., { immediate: true })` — corre dentro do
`setup()`, e o `setup()` é exactamente o que o SSR do Inertia executa no
servidor. O `fetch('/reports/contexto/…')` que essa carga dispara usa uma URL
relativa: no browser resolve contra a origem da página, mas em Node não há
origem nenhuma, e o próprio `fetch` nativo lança `TypeError … ERR_INVALID_URL`.
Como a chamada não tinha `catch`, isso ficava por resolver como rejeição de
promessa sem apanhador — o tipo de falha que um processo Node em produção não
perdoa. O mesmo padrão existia na grelha de trabalho de casa
(`records/HomeworkGrid.vue`), atrás de `<HomeworkGrid v-if="isHomeworkGrid" …>`
em `records/Show.vue`.

### Fixed

- **A carga inicial do contexto de `reports/novo` passa a acontecer em
  `onMounted`**, não num `watch` imediato. `onMounted` nunca corre durante o
  SSR — só `setup()` corre —, por isso o `fetch` relativo deixa de ser
  chamado no servidor. No browser o comportamento é o mesmo de sempre: a
  turma inicial carrega o contexto assim que a página monta, e o
  pré-preenchimento vindo de `preselected` sobrevive a essa primeira carga
  porque só lê `form.class_id`, nunca o reinicia.
- **A mesma correção em `records/HomeworkGrid.vue`**: a carga do lote de
  trabalho de casa também estava presa a um `watch(..., { immediate: true
  })` — mesmo padrão, mesmo risco, ainda que menos grave aqui porque o
  `fetch` já tinha `try/catch` e não deixava rejeição por apanhar.
- Nenhum outro `fetch` relativo do projeto corre fora de `onMounted` ou de um
  manipulador de evento (clique, submissão) — auditados
  `academic-years/ExceptionsManager.vue`, `config-sharing/Export.vue` e
  `landing/LandingVoucher.vue`, todos já disparados só por interacção.


## [0.105.3] — 2026-09-01

A correcção anterior aplicava-se aos diretórios e não aos ficheiros. Verificado
em produção logo a seguir ao deploy da 0.105.2: a pasta nasceu `2770`, como
devia, e o ficheiro lá dentro nasceu **`664`** — com `0660` configurado. O
Flysystem só faz `chmod` a um ficheiro quando lhe passam visibilidade; sem ela o
modo vem do `umask` do processo e o bloco `permissions` fica a valer só para
metade do que diz. Uma configuração correcta que não chegava a nada.

### Corrigido

- **O disco privado declara `visibility => private`**, que é o que faz as
  permissões da 0.105.2 aplicarem-se também aos ficheiros.
- **O teste passa a afirmar essa linha.** Sem ela ficava verde sobre uma
  configuração que o disco ignorava — exactamente o tipo de verde que não prova
  nada. Visto a falhar antes de passar.

## [0.105.2] — 2026-09-01

O disco privado criava as suas pastas legíveis só por quem as escreveu, e a
limpeza corre com outro utilizador. Em produção quem escreve em
`storage/app/private` é o php-fpm e quem arruma é o scheduler — mesmo grupo,
utilizadores diferentes. Com a predefinição do Flysystem (`0700` nas pastas,
`0600` nos ficheiros) o segundo apanha `UnableToListContents` numa pasta da sua
própria aplicação. Já tinha acontecido: a 2026-08-30 matou o
`data-imports:prune` de hora a hora durante 22 horas, e o trait
`PrunesPrivateStorage` nasceu disso — mas trata o sintoma, deixando a falha
visível sem ser fatal. A causa estava por corrigir e voltou a aparecer no log de
produção a 2026-09-01.

### Corrigido

- **O disco privado declara as suas permissões** (`0770` nas pastas, `0660` nos
  ficheiros). `other` continua a zero: privado quer dizer privado, e os dados
  aqui dentro são de alunos. O que muda é só o grupo da aplicação poder ler e
  arrumar o que a aplicação escreveu.
- **Teste que fixa a intenção** — sobre a configuração e não sobre um `stat`,
  porque o modo real depende também do `umask` do processo e não existe de todo
  em Windows, onde metade do desenvolvimento acontece. Inclui a asserção de
  que a correcção não alargou o que «privado» quer dizer.

### Documentação

- **O domínio público é `lapispro.com`**; `lapis.criativatek.com` responde 301 e
  continua a ser o nome do site no CloudPanel — e portanto o caminho em disco.
  A checklist pós-deploy verificava o endereço errado, onde um 301 não prova
  nada. A rota de preços é `/planos`.
- **O alias `lapis-prod` dos exemplos não existe em todas as máquinas.** Fica
  escrito o que funciona no Windows do Pedro (`xapp-root`, com `sudo -u
  lapis-deploy` para código e `sudo -u lapis` para artisan), que foi como a
  0.105.1 foi instalada.

## [0.105.1] — 2026-09-01

Uma conta criada antes dos tetos de turmas e alunos deixou de funcionar, e a
mensagem ficou no log. `2026_09_11_000100` congelou a composição de cada plano
na versão 1 copiando `plans.limits` — e numa instalação onde a coluna ainda
estava a `NULL`, congelou uma versão sem teto nenhum. `Limits::parse()` trata
uma chave em falta como erro de configuração e rebenta, de propósito; só que o
erro estava a montante dele. Resultado: toda a organização fixada nessa versão
apanhava um 500 em cada escrita que conta para um limite — criar uma turma,
inscrever um aluno, e tudo o que depende disso.

Nenhum teste podia ver isto. Numa base de testes aquela migração corre com a
tabela `plans` vazia e não escreve versão nenhuma; o defeito só existe onde os
planos já lá estavam — isto é, em cada instalação real.

### Corrigido

- **Os tetos em falta são preenchidos com os que o plano publicou primeiro.**
  Migração nova, sobre as versões que ficaram sem eles. Preencher um teto
  **ausente** não altera acesso nenhum — não havia termos a preservar, havia um
  buraco de quando os tetos ainda não existiam — e por isso não toca numa
  versão que já declare o seu. Mover a subscrição para a versão mais recente
  respeitaria a letra da ADR-0008 e partiria o seu propósito: entregaria em
  silêncio uma composição de módulos que ninguém contratou.
- **O `composition_hash` é recalculado** na mesma passagem, ou o
  `EntitlementsSeeder` publicaria uma versão seguinte espúria sobre uma
  composição que não mudou.

### Alterado

- **`DemoDataSeeder` aceita a conta que enche** (`config('lapis.demo_teacher_email')`,
  por omissão a professora fictícia). A conta que precisa de dados para
  experimentar nem sempre é a da demonstração.
- **Base de dados local no servidor partilhado `base`** (`127.0.0.1:3306`,
  MySQL 8.4.2) em vez do serviço dedicado na 3308. CI e produção continuam em
  MySQL 9.7 — ver a nota na [ADR-0001](docs/adr/0001-mysql-instead-of-postgresql.md).
  Os testes `*MysqlGuarantees` deixaram de ter a porta em duro e leem `DB_PORT`.

## [0.105.0] — 2026-09-01

Um Perfil de Avaliação só podia pertencer a um ano de escolaridade — uma
string livre e opcional, nunca usada para nada além de etiqueta: a atribuição
de perfil a turma sempre foi manual, filtrada só por disciplina, e o ano
nunca influenciou critérios, pesos, domínios ou escalas. Uma escola que
ensinasse os mesmos critérios a 7.º, 8.º e 9.º tinha de manter três perfis
separados, com o mesmo nome repetido três vezes, para representar o que era
uma única decisão pedagógica.

### Added

- **Um perfil passa a cobrir vários anos de escolaridade.** Novo modelo:
  `assessment_profile_grade_levels` guarda um conjunto de anos por perfil, em
  vez da antiga coluna única `grade_level`. Nada de string composta nem CSV
  numa coluna — cada ano é uma linha própria, com unicidade e índice
  próprios. Não existia (nem foi inventado agora) nenhum enum canónico de
  anos de escolaridade no projeto: o campo continua texto livre, tal como
  sempre foi.
- **Migração sem perda.** Todo perfil existente com um `grade_level` migra
  para exatamente uma linha do novo conjunto; um perfil sem ano fica com o
  conjunto vazio, tal como antes ficava `null`. A migração que remove a
  coluna verifica primeiro se estreitar a chave de unicidade do perfil (que
  deixa de incluir o ano) colidiria com algum perfil existente — e aborta
  em vez de arriscar, se colidir.
- **Interface por chips, não texto livre.** "Ano(s) de escolaridade" passa a
  aceitar 0..N valores, cada um uma etiqueta removível — nunca um campo de
  texto a ser interpretado.
- **Partilha, reutilização e cópias de segurança preservam o conjunto
  inteiro.** A partilha de configuração entre anos letivos sobe para
  `schema_version 2`; um pacote `schema_version 1` já guardado por alguém
  continua a importar-se — o único ano que tinha vira o único elemento do
  novo conjunto — em vez de obrigar a gerar a partilha outra vez. As cópias
  de segurança sobem para `schema_version 6` e continuam a ler cópias antigas
  com um único ano, sem quebrar restauros já feitos. O mesmo princípio, dos
  dois lados.

Não existe nenhum motor de elegibilidade turma↔perfil por ano — não foi
criado agora, e a auditoria confirmou que também não existia antes: a escolha
do perfil de uma turma continua inteiramente manual.

## [0.104.2] — 2026-09-01

Um pedido de suporte era enviado para o silêncio. A Central registava-o, a
equipa via-o, e quem o escreveu ficava sem nada: um aviso de receção existia no
código, mas dizia «Recebemos o seu pedido de suporte» sobre uma tabela de
referência, categoria e estado — um recibo, não uma resposta. E o ecrã de
confirmação prometia, sempre, que uma confirmação tinha sido enviada por email,
mesmo quando o servidor a tinha recusado.

Esta versão dá uma voz à confirmação e obriga a interface a dizer a verdade
sobre ela. **A confirmação não é o registo**: o pedido é gravado primeiro, o
email sai depois do commit, e uma falha de SMTP continua a não desfazer nada.

### Added

- **Confirmação de receção escrita para uma pessoa.** Cumprimenta pelo primeiro
  nome, lamenta o incómodo, diz que a equipa vai analisar o caso e destaca a
  referência `SUP-XXXXXX` — sem prazo nenhum. «Com a maior brevidade possível»
  é uma intenção; «em 24 horas» é um contrato que ninguém assinou, e que se lê
  de volta no dia em que a resposta demora 26. Um teste recusa a lista de
  promessas de prazo.
- **Duas mensagens, porque a promessa é diferente.** A quem tem conta diz-se
  que pode acompanhar o pedido na aplicação, e há botão para lá ir; a um
  visitante diz-se que a equipa lhe escreve para aquele endereço, e não há botão
  nenhum — um visitante não tem portal (ADR-0011 §3), e mandá-lo para um login
  que não lhe serve seria pior do que não o mandar a lado nenhum.
- **Assunto que diz o que é antes de dizer o número**: «Recebemos o seu pedido
  de suporte — SUP-XXXXXX». É a linha que aparece na notificação do telemóvel, e
  é aí que a pessoa fica descansada.

### Fixed

- **A interface deixa de afirmar que enviou um email que não saiu.** Depois de
  criar um pedido, o ecrã lê o estado real da entrega em
  `support_notification_deliveries` — o mesmo registo durável que o backoffice
  lista por entregar e que o botão «Reenviar» actualiza. Se a confirmação
  falhou, diz-se: «o pedido ficou registado normalmente», sem mandar ninguém
  esperar por uma mensagem que não vem.
- **O painel de confirmação do `/contacto` nunca chegava a aparecer.** A
  referência era escrita na flash do Laravel (`->with()`), e a página lia
  `page.props.flash` — dois sítios que não se tocam: a flash do Inertia viaja no
  objeto da página, ao lado dos props e não dentro deles, e só
  `Inertia::flash()` a preenche. Um visitante submetia o formulário e voltava a
  vê-lo em branco, sem referência e sem confirmação.

### Security

- **O resumo do pedido continua a não sair por email, e agora está escrito
  porquê.** A confirmação identifica o pedido pela **categoria**, que é
  vocabulário fechado. O campo que o formulário chama «Resumo» é texto livre — é
  exactamente onde é mais fácil escrever «o aluno João não aparece na turma
  5.ºB» sem pensar —, e um email atravessa servidores que não são nossos. O
  único dado pessoal que a confirmação acrescenta é o primeiro nome de quem
  pediu, a caminho da caixa de correio dessa mesma pessoa.
- **A tabela técnica de entregas continua a não guardar conteúdo.** Um teste
  novo provoca uma recusa 550 cuja mensagem cita o endereço e o servidor, e
  depois procura na linha gravada o corpo do email, o resumo, a descrição, o
  endereço, a mensagem da excepção e o stack trace. Não encontra nada disso —
  fica o tipo de aviso, o papel do destinatário, as tentativas e um
  `failure_code` de vocabulário fechado.

> **Nota de reconciliação (0.104.2).** Esta funcionalidade foi implementada
> como 0.102.0 numa branch isolada, entretanto ultrapassada por outro release
> que já tinha reclamado esse número (composição documental dos relatórios).
> Reconciliada sobre a 0.104.1 e renumerada para 0.104.2 — o corpo do trabalho
> não mudou, só o número.

## [0.104.1] — 2026-09-01

A importação do calendário escolar chamava **feriado** a tudo o que o documento
marcasse. Não era um rótulo infeliz: nesta aplicação «feriado» é uma
`AcademicCalendarException`, e uma exceção letiva é a afirmação de que naquele
dia **não há aula**. Uma «Reunião de avaliação», uma «Apresentação dos alunos» ou
um «Almoço-convívio» lidos da grelha entravam na estrutura do ano como dias sem
aula — e a Fase 5.5 lê essa tabela para decidir que aulas materializar. O ecrã
dizia «Feriados» por cima da lista inteira, e o professor não tinha como
descobrir o que a aplicação estava a afirmar em seu nome.

A causa era uma linha só: no fim de `AcademicCalendarParser::readDayGrid()`, tudo
o que sobrasse dos filtros saía como `AcademicCalendarExceptionType::Holiday`.
Não havia classificação nenhuma a correr — «feriado» era o valor por omissão de
uma pergunta que nunca chegava a ser feita.

**Sem migração e sem reclassificação de histórico.** As duas tabelas e os dois
enums já tinham a forma certa (`holiday`/`school_break`/`non_teaching_day` de um
lado, `meeting`/`activity`/`field_trip`/`other` do outro); o que faltava era a
leitura. As linhas que importações anteriores escreveram como feriado ficam como
estão: distingui-las hoje exigiria reler os ficheiros que já não existem, e
apagar por regra o que um professor possa ter confirmado ou corrigido à mão seria
trocar um erro por outro. Corrige-se o comportamento futuro.

### Fixed

- **«Feriado» deixa de ser o valor por omissão.** `ClassifyCalendarDay` decide
  cada dia com nome por ordem de força da prova: o que o **documento escreve**
  («Feriado municipal», «Dia não letivo», «Reunião de avaliação», «Visita de
  estudo», «convívio», «atividade» que não seja «atividade letiva»); o que a
  **lei** diz daquela data, pelo mesmo `NationalHolidayProvider` que a sugestão de
  feriados já usa e só para o país do ano letivo; o que o documento **pinta**, que
  é como o «Dia de Leiria» — feriado municipal que provider nenhum conhece —
  continua a ser lido como feriado. Sem nenhuma das três, a resposta é o tipo
  **neutro** («Data relevante»), nunca a mais destrutiva.
- **Palavras frágeis não classificam nada.** «Apresentação» não está na lista e
  não vai estar — tanto é o primeiro dia de aulas como um sarau. Fica genérico, à
  vista e por confirmar (§1, §3.3).
- **A espécie classificada chega à base de dados.** Uma reunião lida do documento
  entra no calendário do professor como reunião, e já não como «outro» para toda a
  gente: `events.*.type` aceita as quatro espécies do enum em vez de só `other`.

### Changed

- **«Datas e eventos escolares»**, e já não «Feriados», é o título da secção — com
  o texto que diz o que a lista é de facto. As duas listas anteriores («feriados»
  e «outros acontecimentos») passam a **uma só**, ordenada **por data**, que é a
  ordem por que um calendário se lê; cada linha diz o que é e para onde vai.
- A mensagem final da importação conta «dias sem aula criados na estrutura do
  ano» em vez de enumerar duas das três espécies que a tabela recebe.
- `ParsedAcademicCalendar` passa a devolver `dayExceptions` e `datedEvents` em vez
  de `holidays` e `otherDatedItems`. A segunda lista deixou de ser a gaveta do que
  sobra: é o destino normal de tudo o que um calendário escolar traz e não é um
  dia sem aula.

## [0.104.0] — 2026-08-31

Clareza pedagógica na edição de relatórios e na autoavaliação por link, sem
tocar em cálculos, classificações, planos ou IA.

Na secção «Dificuldades identificadas», cada dificuldade passa a ser um
cartão numerado com o domínio como metadado discreto, as estratégias sob o
seu próprio título e a nota complementar no fim — em vez de três controlos a
competir pelo mesmo espaço. Acrescentar outra dificuldade agora vive numa
zona claramente separada da lista. Nada mudou na estrutura de dados: já
suportava 0..N dificuldades, cada uma com o seu domínio, estratégias e nota
independentes.

Uma ligação de autoavaliação já resolvia a identidade do aluno inteiramente a
partir do token assinado — nunca de um parâmetro do pedido — mas o ecrã
público nunca mostrava esse nome, só o punha no título da aba. Passa agora a
mostrar «Esta autoavaliação corresponde a: <nome>» antes das perguntas, com
indicação para o aluno confirmar e avisar o professor se a ligação for a
errada — uma salvaguarda de identificação, não uma autenticação nova. Do
lado do professor, uma autoavaliação por responder mostra agora esse estado
em vez de nenhum.

Auditada, sem alteração, a inclusão da autoavaliação no relatório: um
relatório de turma não a inclui por omissão (decisão deliberada, §45) e um
relatório derivado de outro preserva a escolha anterior do professor mesmo
que surja conteúdo novo — o mesmo campo `included` governa o rascunho e o
documento final, sem divergência entre pré-visualização e ficheiro.

Auditadas, sem alteração por já estarem corretas: a nomenclatura
«Ano(s) de escolaridade» (todo o ano de escolaridade na aplicação é
singular por natureza) e «Turma(s)» (já pluralizada onde um aluno pode ter
mais do que uma), e a etiqueta comercial «Pro» (já não existe «Plus» visível
em lado nenhum).

## [0.103.1] — 2026-08-31

A 0.103.0 corrigiu o documento e deixou o ecrã para trás. A pré-visualização dos
relatórios promete, no seu próprio template, levar «o mesmo encerramento que o
.docx e o PDF levam» — e cumpria essa promessa reescrevendo o encerramento à mão
e imprimindo o corpo da secção através de `nl2br`. Quando o documento deixou de
dizer «O(A) professor(a)» e passou a produzir listas a sério, o ecrã continuou a
dizer e a fazer o que sempre fizera. Duas apresentações do mesmo documento que
discordam uma da outra são um defeito do documento.

Nenhum cálculo, classificação, peso, domínio ou regra de avaliação é tocado, e
nenhuma migração corre. O que muda é de onde o ecrã lê aquilo que mostra.

### Corrigido

- **O encerramento deixa de ser copy duplicada.** A legenda por baixo da linha
  de assinatura passa a chegar ao ecrã como prop, lida de
  `ReportDocumentBuilder::SIGNATURE_CAPTION` — a mesma constante que as três
  apresentações do ficheiro já liam. O ecrã deixa de ter uma opinião sobre a
  legenda, e por isso deixa de poder discordar dela. O género continua a nunca
  ser inferido de um nome.
- **As listas passam a ser listas também no ecrã.** `ReportController` envia
  agora, por secção, os mesmos `blocks` que o `document.blade.php` e o
  `DocxRenderer` consomem: um parágrafo é um parágrafo, uma lista é um lead-in
  e os seus itens. A pré-visualização imprime `<ul>`/`<li>`, com o lead-in como
  frase acima da lista e não como item dela.

### Alterado

- `ReportDocumentBuilder::blocks()` passa a público. A convenção do
  `Phrase::ITEM_MARKER` continua a ser lida **num só sítio**: o ecrã é a quarta
  apresentação do documento e chama a mesma fronteira, em vez de o frontend
  aprender que existe um marcador. O `body` continua a viajar ao lado dos
  blocos, intacto — é o texto que o professor abre na caixa de edição, e o
  cartão de edição continua a mostrá-lo tal como é escrito.

### Testes

- `resources/js/pages/reports/Show.test.ts` — 11 casos sobre a apresentação:
  a legenda vem do servidor, uma lista é `<ul>/<li>`, o marcador `— ` nunca é
  impresso, o lead-in fica fora dos itens, parágrafos e listas misturados não
  perdem conteúdo nem ordem, e o texto do professor é sempre escapado. Dez dos
  onze falham contra o código anterior.
- `tests/Feature/Reports/ReportPreviewParityTest.php` — 7 casos sobre a costura
  entre os dois lados: os `blocks` que o ecrã recebe são comparados com os que o
  `ReportDocumentBuilder` produz para o mesmo corpo, em rascunho e em relatório
  finalizado. Um ecrã que renderiza bem props que o servidor nunca envia
  continua a ser um ecrã partido.
- Uma sentinela estreita no lado Vue vigia «O(A) professor(a)». Não duplica a
  sentinela documental: vigia a única cadeia que sobreviveu à sua própria
  remoção do documento por não haver, deste lado, nenhum teste a olhar.
## [0.103.0] — 2026-08-31

O relatório dizia a coisa certa e escrevia-a como um programa. «Foram registadas
uma intervenção pedagógica.» «Um aluno autoavaliou-se acima da classificação
atribuída, três abaixo e dois coincidiram com a decisão do professor.» Uma
medida destacada impressa como «— Legado sem dominio.», que é o título que um
processo antigo escreveu para preencher uma coluna NOT NULL. E, por baixo da
assinatura, «O(A) professor(a)» — um formulário a pedir a uma pessoa que risque
uma das hipóteses, num documento que a escola envia a uma família.

Nenhum cálculo, nenhuma fórmula de avaliação, nenhuma classificação, nenhum peso
e nenhum domínio foi alterado. O que muda é a forma como os mesmos factos são
ditos.

### Fixed

- **O título de uma linha importada nunca mais chega ao documento.** A regra
  existia e estava garantida pelo sítio errado: a lista de medidas destacadas
  excluía intervenções sem tipo, e um tipo é prova de que alguém curou a linha —
  mas atribuir um tipo a uma intervenção importada é uma coisa banal de fazer na
  aplicação, e no momento em que alguém o fazia a linha passava a ser citável e
  imprimia «Legado sem dominio». Agora o que decide é
  `Intervention::pedagogicalTitle()`, que lê a estratégia, depois o título,
  depois o rótulo do tipo, cada um através de `PedagogicalText`, e responde nulo
  quando nenhum deles diz nada. Uma linha sem nada para citar é contada, nunca
  citada — como já era antes de ter tipo. O mesmo em `ClassReportSource` e em
  `StudentReportSource`, que usava `displayTitle()` e punha «Intervenção» onde
  devia estar um nome.
- **«Foram registadas uma intervenção pedagógica.»** O verbo estava no plural e
  a contagem podia ser um: a mesma falha que «nenhum aluno mantiveram», noutra
  secção. E com uma única intervenção a frase seguinte deixa de dizer «todas»,
  porque não acrescentava nada ao que a primeira já tinha dito.
- **«O(A) professor(a)» desaparece dos três formatos.** A legenda da linha de
  assinatura passa a ser **«Docente responsável»**: um papel, não um género. O
  género nunca é inferido a partir de um nome, e o documento não precisa dele —
  o que uma linha por baixo de uma assinatura declara é a qualidade em que foi
  assinada. A frase factual do fecho («Relatório finalizado por … em …») fica
  separada e intacta, e um relatório cujo autor não foi resolvido continua a não
  inventar nenhum.
- **«A decisão do professor» e «a proposta do sistema» saem da prosa.** Ambas
  nomeiam factos verdadeiros em vocabulário interno: descrevem como o Lapispro
  pensa, dentro de um documento sobre uma criança. Passam a ser «a classificação
  atribuída» e «a classificação que consta deste relatório é a atribuída pelo
  professor» — o mesmo facto, na linguagem que uma escola usa.
- **A comparação da autoavaliação passa a dizer com o quê.** «Um aluno
  autoavaliou-se acima» é uma frase com um buraco: acima de quê? A ordem estava
  invertida — os desvios primeiro e o termo de comparação três orações depois.
  Agora as coincidências abrem a frase e nomeiam a comparação por inteiro, e os
  desvios apontam para trás: «Em dois casos, a autoavaliação coincidiu com a
  classificação atribuída; um aluno autoavaliou-se acima dela e três abaixo.»
  Onde não há coincidências não há a que apontar, e o primeiro grupo carrega o
  termo completo.

### Changed

- **O período anterior deixa de ser uma label com uma preposição colada.** Dois
  composers construíam «Comparativamente ao» + o rótulo escrito para uma coluna
  de listagem — o mesmo erro de «reporta-se a Ano letivo até ao momento»,
  corrigido numa ponta e deixado de pé na outra. Passa por
  `Scope::previousPeriodClause()`, onde o artigo é uma regra declarada: «ao»,
  porque todas as espécies de período que a aplicação oferece são masculinas em
  `AcademicPeriodKind`, e um período que o chamador não soube nomear produz «ao
  momento anterior» em vez de «ao ».
- **A síntese final passa a sintetizar.** Repetia os dois números que o leitor
  tinha acabado de encontrar, sob um título que prometia uma síntese. Acrescenta
  agora, quando existem, o domínio com melhor resultado médio e o de valor mais
  baixo, e quantos dos alunos comparáveis progrediram face ao momento anterior —
  todos números que outra secção já estabeleceu. Cada oração é omissível por si:
  uma turma com um só domínio, nenhum, ou sem período anterior recebe uma síntese
  mais curta, nunca uma frase partida. Nenhuma causa, nenhum diagnóstico, nenhuma
  recomendação: o que a síntese faz é pôr os factos no mesmo sítio.
- **As listas passam a ser listas.** «Destacam-se as seguintes medidas:» seguido
  de linhas com travessão era um parágrafo com traços lá dentro — uma lista para
  o olho e nada para o ficheiro. O corpo da secção continua a ser texto que o
  professor edita, mas a forma é agora declarada (`Phrase::list()`) e traduzida
  na fronteira do documento: `<ul>` na pré-visualização e no PDF, itens com
  marca a sério no Word, onde alguém vai clicar e acrescentar uma medida.

### Added

- **Uma sentinela sobre o documento acabado.** A que existia lia
  `section->body`, que é o texto que os composers escrevem — e não o documento:
  o título, o subtítulo, os metadados, o fecho, o timbre, o rodapé e a assinatura
  são acrescentados depois. Foi assim que «O(A) professor(a)» sobreviveu a todas
  as revisões da prosa: vivia a jusante do sítio onde alguém estava a olhar. A
  nova rede lê o HTML composto, o texto do .docx e a paginação extraída do PDF
  real. É deliberadamente estreita — cada entrada é uma cadeia que este código é
  conhecido por ter produzido, não uma palavra que pareça técnica —, e não
  substitui nenhum teste: cada comportamento que ela vigia tem também o seu, a
  dizer a regra pela positiva.

### Tests

- `ReportDocumentProseTest`: a legenda neutra nos três formatos, o fecho de um
  relatório assinado, o relatório sem autor resolvido, as listas com 1, 2, 3 e
  nenhum item em HTML e em Word, a paginação real do PDF, e a sentinela.
- `FinalSynthesisTest`: as nove formas da síntese — vários domínios, um só,
  nenhum, domínios sem valor, empate entre extremos, progressão de 0/1/N/todos,
  sem alunos comparáveis, sem período anterior, e sem nada para recapitular —
  mais a verificação de que a síntese não explica, não diagnostica e não
  recomenda.
- `ScopeProseTest`: semestre, período, trimestre, módulo, momento sem nome, e a
  label que já traz artigo.
- E, em `ReportWritingTest`, o caso que deu origem a tudo isto: uma linha legacy
  **tipificada depois** pela aplicação, que é o cenário em que o filtro antigo
  deixava passar o marcador técnico.

## [0.102.0] — 2026-08-31

O relatório de turma dizia a coisa certa e parecia outra coisa. Abria com dois
títulos consecutivos — «Relatório de turma · 7.º A · Ano letivo» por cima de
«Relatório de turma · 7.º A · Português · Ano letivo até ao momento» —, com um
cabeçalho institucional que gastava quatro linhas e um quinto da primeira página
antes de o documento dizer o que quer que fosse, com um logótipo que ninguém
tinha pedido, e com um rodapé que numerava as páginas «1 / 0 · 2 / 0 · 3 / 0».
Nada disto mexe num número: são todos defeitos de composição, e todos visíveis
na primeira linha de um documento que uma escola envia a uma família.

Nenhum cálculo, nenhuma fórmula de avaliação e nenhum dado de aluno foi
alterado. Nenhum documento assinado foi reescrito.

### Fixed

- **Um documento, um título.** O título guardado é escrito para uma *listagem*
  («Relatório de turma · 7.º A · Ano letivo» diz a um professor em qual das onze
  linhas clicar) e estava a ser impresso por cima de um subtítulo que repetia
  quase tudo o que ele já dizia. O novo `DocumentHeading` decide a hierarquia
  uma vez, para os três renderings: um título ainda gerado dissolve-se nos
  próprios metadados e o documento passa a chamar-se pelo seu tipo («Relatório
  de turma»), com «7.º A · Português · Ano letivo até ao momento» por baixo; um
  título que o professor escreveu sobrevive inteiro e é o rótulo de tipo que
  desce para a linha de metadados. A mesma regra nos dois casos — um segmento
  que os metadados já dizem é retirado —, e por isso não existe em lado nenhum
  uma flag a registar se um título foi renomeado.
- **A paginação do PDF deixa de ser «/ 0».** `counter(pages)` é CSS que o dompdf
  **não implementa**: a folha de estilos do próprio motor define um contador
  `page` e não existe `pages` em parte alguma do código, pelo que o total nunca
  foi um número — era um contador por resolver a devolver zero. O rótulo passa a
  ser desenhado pelo `PdfRenderer` depois do render, através do `page_script` do
  canvas, que é o primeiro momento em que o total existe. E se alguma vez não
  existir, imprime «Página 3» em vez de «Página 3 / 0»: um total a zero não é um
  documento de uma página, é um motor que falhou a contar.
- **O subtítulo de um relatório finalizado passa a vir do seu próprio
  instantâneo.** Estava a ser reconstruído a partir das relações vivas, pelo que
  uma turma renomeada em setembro renomeava um relatório assinado em fevereiro —
  precisamente o que §39 existe para impedir.
- **Um logótipo congelado deixa de apontar para a máquina onde foi assinado.** O
  `logo_url` gravado no documento era **absoluto** e levava consigo o `APP_URL`
  do momento: um relatório finalizado num Herd local e lido depois no domínio da
  escola apontava para `http://lapis.test/…` e o browser desenhava uma imagem
  partida no cabeçalho. Passa a ser resolvido pela rota de quem o serve. O
  `ReportLetterhead` esconde a imagem também quando ela falha a carregar, para
  que uma ausência não deixe uma caixa cinzenta.
- **«Nenhum aluno manteve-se» passa a «nenhum aluno se manteve».** Em pt-PT
  «nenhum» é um sujeito negativo e atrai o clítico para antes do verbo; a
  concatenação de uma contagem com um verbo produz a forma errada. Tratado uma
  vez em `Phrase::proclitic()`, e só no caso de zero — «um aluno manteve-se» está
  certo e fica como está.
- **«Finalizado em 19/08/2026 .»** A frase de fecho era montada em Blade a
  partir de blocos condicionais e a mudança de linha antes do ponto final
  tornava-se um espaço. Passa a ser composta como uma só frase no
  `ReportDocumentBuilder`, e é a mesma no HTML, no Word e no PDF.

### Added

- **O logótipo passa a ser uma decisão por relatório.** Nova opção `show_logo`,
  **falsa por omissão**, exatamente como `name_students`: ter carregado um
  logótipo para os ecrãs da escola não é uma decisão sobre o aspeto de todos os
  documentos que saem do edifício. O professor liga-a e desliga-a enquanto o
  relatório for rascunho, no próprio editor; sem logótipo configurado o ecrã
  explica-o em vez de oferecer uma caixa que não faria nada, e sem logótipo não
  há coluna, não há célula e não fica espaço reservado a uma imagem que não está
  lá. A finalização fecha a escolha por construção: `options` não está em
  `EDITABLE_AFTER_FINALIZING` e a política já recusa `update` num relatório
  finalizado — não há uma segunda regra a manter em passo.
- **E um documento já assinado continua a ter o aspeto que tinha.** Uma opção
  falsa por omissão responderia «não» a todos os relatórios finalizados antes
  de ela existir, e tirava silenciosamente o logótipo a documentos que uma
  escola já enviou a famílias. A ausência da opção não é lida como «não»: é
  lida como uma pergunta que o próprio documento já respondeu. Um relatório
  finalizado congelou o seu timbre na assinatura, e é esse timbre congelado —
  `document.identity.logo_path`, e mais nada — que diz se ele imprimia um
  logótipo. Se imprimia, continua a imprimir; se não, continua sem.

  **É compatibilidade de leitura, e só isso.** Não há migração, não há
  backfill, não se escreve `show_logo` em nenhuma linha antiga, e o `document`,
  o `document_hash` e as `options` não são tocados — a resposta é recalculada a
  cada leitura a partir dos bytes congelados. A identidade **atual** da escola
  nunca é consultada para um relatório finalizado: carregar um logótipo hoje
  não o acrescenta a um documento assinado em fevereiro, e removê-lo não lho
  tira. E uma escolha explícita ganha sempre, nos dois sentidos: um relatório
  com `show_logo` a falso e um logótipo congelado não imprime logótipo nenhum,
  porque alguém decidiu — a regra de compatibilidade existe para os documentos
  onde ninguém chegou a ser perguntado. A decisão vive num único sítio,
  `Report::showsLogo()`, para que a pré-visualização, o PDF e o Word não possam
  discordar sobre o mesmo documento.

### Changed

- **Cabeçalho institucional discreto (§50).** Três linhas no máximo: morada e
  localidade juntas, telefone e email juntos, o sítio a fechar — e sem o
  esquema nem a barra final, porque um PDF não é papel clicável. Tipografia
  abaixo da do título do relatório: a escola identifica o documento, não é o
  nome dele.
- **PDF com ar e sem cortes estranhos.** Margens maiores, `orphans`/`widows` nos
  parágrafos, cabeçalhos que não ficam sozinhos no fundo da página, legendas
  agarradas às suas tabelas e linhas de tabela que não se partem ao meio.
- **Word com as mesmas regras.** Margens de 2,5 cm (a medida anterior dava
  linhas longas de mais para 11 pt), `keepNext`/`keepLines` nos títulos,
  `cantSplit` nas linhas das tabelas, ar depois de cada parágrafo e de cada
  tabela, tabulação do rodapé alinhada com a nova medida e bloco de assinatura
  que não se parte.
- **A pré-visualização online é a referência visual.** O mesmo título, o mesmo
  subtítulo, o mesmo cabeçalho e a mesma assinatura que os ficheiros levam, com
  o espaçamento e a largura de leitura de um documento — e já não um terceiro
  fraseado só dela.

### Tests

- `DocumentHeadingTest`, `ReportDocumentCompositionTest` e
  `ReportLogoOptionTest`: nome institucional nos três ficheiros, cabeçalho de
  três linhas, título único, metadados da turma/disciplina/período, URL do
  logótipo nunca absoluto, paginação extraída do PDF real e nunca «/ 0»,
  gramática do caso de zero, e não regressão dos valores pedagógicos.
- As afirmações do logótipo, uma por teste: um relatório nasce sem ele; um
  rascunho liga-o; um rascunho volta a desligá-lo; guardar a escolha não apaga
  as outras opções; a finalização congela-a; um finalizado não muda de ideias;
  mudar a escola depois não altera um documento assinado.
- `ReportLegacyLogoCompatibilityTest`, sobre o documento que ninguém chegou a
  perguntar: um relatório assinado sem a opção e com timbre congelado com
  logótipo mantém-no, nos três formatos; um assinado sem logótipo continua sem
  ele e não ganha um quando a escola carrega o seu; uma escolha explícita ganha
  nos dois sentidos; e um rascunho nunca chega à regra de compatibilidade,
  porque não congelou nada. Mais a prova de que ler não escreve — a renderização
  completa, duas vezes, sem um único `UPDATE`, com `document`, `document_hash` e
  `options` idênticos antes e depois, e a linha antiga a continuar sem a chave
  `show_logo`.
- Os fixtures deixam de conter o nome, a morada, o telefone e o email de uma
  escola real. Os testes afirmam que o documento imprime **o que a identidade
  disser**; um nome real ali dentro é dado real que nenhum deles precisava, e
  lia-se como a resposta estar escrita no código.

### Em aberto, deliberadamente fora desta release

- **`Report::isIntact()` dá falsos negativos em todos os relatórios
  finalizados.** O hash é calculado sobre o array em memória; o MySQL normaliza
  a ordem das chaves da coluna `JSON` ao gravar, pelo que o que volta já não é a
  cadeia que foi assinada. **Não é corrupção de dados**, é uma verificação que
  não pode passar, e é anterior a este trabalho. Mexer no esquema de hash de
  documentos assinados é uma decisão por si só e não entra aqui: fica registada
  em [docs/status.md](docs/status.md).

## [0.101.5] — 2026-08-31

A «Síntese de acompanhamento (IA)» falhava sempre, com uma credencial válida, um
endereço válido e o «Testar ligação» verde de ponta a ponta. A causa não era a
ligação: nos modelos Gemini 2.5, o `maxOutputTokens` não é o tamanho da resposta
— é o tamanho da resposta **mais tudo o que o modelo pensa antes de a escrever**,
e o raciocínio é gasto primeiro. Um pedido de seis secções com um teto de 2048
tokens voltava com `finishReason: MAX_TOKENS` e nenhum texto: o orçamento inteiro
tinha ido para raciocínio que ninguém pediu. Determinista, repetível — e a
interface oferecia «Tentar novamente», que falhava identicamente e custava mais
um pedido à escola de cada vez.

### Fixed

- **O raciocínio deixa de comer o orçamento da resposta.** O `GeminiProvider`
  passa a enviar `thinkingConfig` explicitamente, a partir de uma tabela única em
  `App\Services\Ai\Providers\GeminiThinking`: `0` — sem raciocínio — nos modelos
  que o aceitam (`gemini-2.5-flash`, `gemini-2.5-flash-lite`), o mínimo legal de
  `128` no `gemini-2.5-pro`, que não permite desligá-lo, e **nada** em qualquer
  modelo cujas regras a aplicação não conheça — porque um campo desconhecido é um
  400 nas linhas 1.5 e 2.0, e o nome do modelo é configuração que um operador
  escreve à mão. Nenhum condicional espalhado por controladores: a tabela é o
  único sítio onde a decisão existe.
- **A síntese passa a ter orçamento para as seis secções que pede.** Novo
  `AiUseCase::minimumOutputTokens()` — um mínimo por caso de uso, num enum
  fechado escrito pela aplicação, e não um campo que um caller possa levantar
  (`AiAsk` continua sem nenhum). O `AiGateway` resolve
  `min(teto, max(default, mínimo do caso de uso))` e é o único que constrói o
  pedido que chega ao fio. Só a síntese o levanta (3072); tudo o resto fica no
  default de 2048. Novo teto absoluto `LAPIS_AI_MAX_OUTPUT_TOKENS_CEILING`
  (8192), para que «um caso de uso pode pedir mais» tenha sempre algo por cima.
- **`MAX_TOKENS` deixa de ser confundido com uma falha do fornecedor.** Nova
  categoria `truncated_answer`, distinta de `unusable_answer`: é a única falha
  desta lista que um operador consegue corrigir, e a mensagem do backoffice
  aponta-lhe o teto de tokens. Uma resposta truncada continua inutilizável —
  meia síntese sobre uma criança, sob rótulos que prometem uma leitura inteira,
  continua a ser pior do que nenhuma. Nem o prompt nem o fragmento de resposta
  entram no erro ou no log.
- **A falha do parser deixa de ser confundida com a falha do motor.** Nova
  categoria `unparsable_answer`, aplicada nos cinco sítios onde a aplicação não
  consegue ler uma resposta que chegou inteira. `ai_usage_events` passa a
  conseguir responder à primeira pergunta de quem depura isto: falhou o modelo,
  ou falhámos nós a ler o que ele disse?
- **A interface deixa de prometer que «Tentar novamente» resolve.** As falhas
  deterministas — orçamento esgotado, credencial rejeitada, resposta ilegível,
  prompt bloqueado — chegam ao painel com `retryable: false` e o botão não é
  desenhado. As transitórias — timeout, 429, 5xx, host inacessível — mantêm-no.
  «Ainda não há evidência suficiente» mantém-no também, e de propósito: é a
  única em que a próxima tentativa é exatamente o que funcionaria.

- **O `chat-completions` passa a respeitar o orçamento que o gateway resolveu.**
  O `AiGateway` calcula um orçamento por caso de uso e o `GeminiProvider`
  honrava-o; o `ChatCompletionsProvider` lia apenas o teto com que tinha sido
  construído e deitava fora o `maxOutputTokens` do pedido. A mesma síntese, na
  mesma instalação, com o mesmo caso de uso, recebia 3072 tokens num motor e
  2048 no outro — e no segundo voltava truncada. Uma diferença destas não se
  diagnostica como um erro: diagnostica-se como «este modelo é pior». Os dois
  drivers passam a resolver o orçamento pelo mesmo método, linha por linha.

- **Um teto abaixo de um mínimo declarado recusa, em vez de enviar um número que
  não pode funcionar.** A aritmética era `min(teto, max(predefinição, mínimo))`,
  o que fazia um teto de 2048 transformar em silêncio os 3072 que a síntese
  declara precisar — e a chamada falhava na mesma, como `truncated_answer`, a
  apontar para o modelo quando a causa era uma definição do próprio operador. O
  mínimo de um caso de uso não é uma preferência: é a aplicação a dizer que
  abaixo daquele número a resposta não se produz de todo. Passa a haver uma
  categoria própria, `misconfigured_budget`, determinista e sem «Tentar
  novamente», que nomeia a definição errada. O teto duro continua absoluto —
  nada o ultrapassa.

### Changed

- **«O texto atual foi preservado» sai das mensagens partilhadas.** A frase era
  verdadeira onde foi escrita — ao lado de um parágrafo que o professor tinha
  escrito — e viajava, através de uma exceção partilhada, para cinco
  funcionalidades que nunca tiveram texto nenhum para preservar. Uma síntese de
  Evolução não tem texto por baixo, e tranquilizar alguém de que nada se perdeu
  é estranho quando nunca lá esteve nada. As mensagens partilhadas passam a ser
  neutras («Não foi possível obter uma sugestão neste momento.») e o
  `ReportRewriteController` volta a acrescentar a frase no único ecrã onde ela é
  verdadeira.

- **O backoffice deixa de chamar «máximo» a uma predefinição.** O campo «Máximo
  de tokens de resposta» era o valor **por omissão**, e uma funcionalidade que
  declare precisar de mais sobe acima dele — ou seja, o operador via um máximo
  que era ultrapassado sem explicação, no único ecrã cuja função é responder
  «qual é o limite?». Passa a chamar-se «Tokens de resposta por predefinição», e
  o ecrã mostra agora **os dois números**: a predefinição e o teto duro
  (`LAPIS_AI_MAX_OUTPUT_TOKENS_CEILING`), que é o que nada ultrapassa.

- **O `AiCapabilityProbe` sai do núcleo do gateway.** Estava em
  `App\Services\Ai\Gateway` a importar `FollowupSynthesisPrompt` e
  `FollowupSynthesisParser` de `App\Services\Progress\Ai` — isto é, o componente
  de que todas as funcionalidades dependem passava a depender de uma
  funcionalidade concreta do Acompanhamento. Nada falhava; a seta ficava
  invertida. Mudou para `App\Services\Diagnostics\Ai`, onde é o que sempre foi:
  um diagnóstico de backoffice, que é uma funcionalidade — e uma funcionalidade
  pode depender do gateway e do Progress. Mantém o registo sintético, o parser
  real e o orçamento real; só mudou de morada. Um teste de arquitetura
  (`AiArchitectureTest::the_ai_core_does_not_depend_on_any_feature`) fixa a
  direcção, e foi verificado a falhar contra uma violação plantada — um guarda
  que não sabe falhar é ele próprio uma afirmação falsa.

### Added

- **«Testar capacidade», ao lado de «Testar ligação».** O teste antigo pede a
  palavra «OK» e fica exatamente como está: prova uma credencial, um endereço e
  uma rota para fora do edifício — e passou verde durante toda a avaria, porque
  uma resposta de três tokens não prova nada sobre seis secções. O novo envia a
  **instrução real** da síntese sobre um registo sintético escrito no
  repositório, e exige de volta uma resposta que o `FollowupSynthesisParser`
  aceite — a forma do trabalho real, sob o mesmo orçamento da funcionalidade que
  representa. Nenhum dado de aluno ou de professor é enviado: não há aluno
  nenhum ali. Caso de uso próprio (`admin_capability_probe`), sem organização e
  sem quota, para que o medidor distinga dois diagnósticos que custam ordens de
  grandeza diferentes.

## [0.101.4] — 2026-08-31

A autoria de um registo é um facto histórico **sobre** o registo. O
importador de backups tratava-a como uma credencial que o registo tinha de
apresentar para poder existir: se o email do autor não correspondesse à conta
que estava a confirmar a importação, e a coluna fosse `NOT NULL`, a linha
inteira ficava `invalid`. Isso não bloqueava fraudes — bloqueava a
portabilidade, e exatamente nos casos legítimos: o professor mudou de email
ou de conta, a turma mudou de professor, a instituição transferiu a
responsabilidade, os dados foram restaurados noutra conta autorizada. Em
qualquer deles, o professor perdia à porta todo o acompanhamento pedagógico,
as estratégias e medidas e os relatórios.

Esta versão separa as duas coisas que estavam coladas: **o registo é
importado**, e **a autoria nunca é atribuída a quem não a tem**.

### Fixed

- **Uma classificação confirmada com confirmador não resolúvel derrubava a
  importação inteira.** A `CHECK` `classifications_confirmed_has_author_check`
  recusa `status = 'confirmed'` com `confirmed_by` vazio; a linha chegava ao
  escritor nesse estado impossível e a transação caía com ela — todo o resto
  do ficheiro perdido por causa de um email. Não era visível em testes:
  `addCheck()` só corre em MySQL e a suite corre em SQLite. Passa a ser
  importada como **`proposed`**, com os valores intactos e sem `confirmed_at`
  — a confirmação volta a ser uma decisão do professor (§3.3). O estado
  efetivo é decidido no plano, **antes** de qualquer comparação, para que uma
  reimportação continue a classificar a linha como `existing` em vez de
  conflito (§11, §44).

### Changed

- **A autoria deixou de invalidar linhas.** `interim_assessments.created_by`,
  `evidence_records.created_by`, `interventions.created_by`,
  `intervention_reviews.reviewed_by` e `reports.created_by` passaram a aceitar
  `null` (migração
  `2026_09_22_000100_let_an_imported_record_keep_an_unresolved_author`). Um
  `null` nessas colunas significa uma só coisa — a autoria original não pôde
  ser associada e o sistema recusou-se a adivinhar; nenhum caminho de criação
  da aplicação escreve `null` ali. A reversão da migração recusa-se em voz
  alta se existirem linhas nesse estado, em vez de apagar histórico para
  caber no esquema antigo (§31).
- **O que a janela de importação diz mudou de tom.** A mensagem bloqueante
  «a autoria … só pode ser confirmada com a conta que a criou» foi substituída
  por informação: «A autoria original desta estratégia não pôde ser associada
  à conta atual. Pode continuar a importação — o registo é clonado sem
  atribuir indevidamente a autoria à conta atual.» No pré-visualizador vive
  num bloco próprio, «Autoria original», separado de «Pontos a rever»: uma é
  informação sobre o que **vai** ser escrito, a outra é a lista do que **não**
  vai. O resumo da importação passa a contar «registos importados sem autoria
  associada» e «classificações que ficaram por confirmar», e o evento de
  auditoria leva o mesmo número.

### Security

- **Continua a não haver correspondência de autoria por email contra outras
  contas** — nem sequer contra membros da organização de destino, e agora está
  documentado porquê: o email do autor é um valor dentro de um ficheiro
  carregado, e esta aplicação autentica por email. Bastaria editar o JSON para
  escrever registos pedagógicos assinados por um colega que nunca os escreveu.
  Atribuir a si próprio não é falsificação; atribuir a um colega é. Nenhuma
  conta é criada, nenhum utilizador é inventado.
- **Nenhum email de autor é copiado para dentro da organização de destino.** A
  referência histórica segura já existe e já tem retenção:
  `data_imports.canonical_snapshot` guarda o que o backup dizia e o
  `data-imports:prune` decide durante quanto tempo.
- **Os acessos não mudam.** Registos pedagógicos, estratégias e medidas são
  autorizados através da **turma**, não da autoria, e a única política que olha
  para o autor (`ReportPolicy::authored()`) compara `(int) null` com um id
  real — falha fechada. Coberto por
  `tests/Feature/DataImports/ImportAuthorshipPortabilityTest.php`, que fixa a
  matriz completa: mesma conta, email alterado, outro professor autorizado,
  autor inexistente, autor ausente, classificação confirmada sem confirmador,
  importação parcial, ausência de atribuição falsa e isolamento por
  organização.

## [0.101.3] — 2026-08-31

Um restauro de backup carregado a 2026-08-30 criou a pasta
`storage/app/private/data-imports` — e o `data-imports:prune` passou a falhar de
hora a hora, 22 vezes seguidas, sem que nada visível o dissesse. A causa era
banal: o disk `local` não declara visibilidade, o Flysystem cria diretórios
privados a `0700`, o php-fpm criou-a como `lapis`, e o scheduler corre como
`lapis-deploy` — que só partilha o grupo. A investigação encontrou por baixo
disso dois problemas mais sérios do que a falha em si, e é o que esta versão
corrige.

### Fixed

- **Nunca mais se limpa o ponteiro de um ficheiro que não foi apagado.** Os
  `delete()` dos armazenamentos temporários devolviam `void`, e o adaptador
  local do Flysystem começa o seu delete por `file_exists()` — que responde
  falso tanto a «não existe» como a «este diretório não me deixa ver». Num
  diretório `0700` pertencente a outro utilizador, cada remoção reportava
  sucesso sem apagar nada, e a linha ficava a caminho de ser marcada com «o
  ficheiro carregado foi removido» sobre um ficheiro ainda em disco — o que
  destruiria o único registo de a quem pertenciam aqueles dados. Novo
  `App\Support\Storage\RemovalOutcome` com três respostas em vez de duas, onde
  `AlreadyAbsent` só é devolvido quando a ausência é **verificável**; tudo o
  resto é `Failed` e deixa a linha intacta para a execução seguinte tentar de
  novo. Aplicado a `data-imports`, `correction-imports` e `data-exports`, no
  comando agendado e nos controladores.
- **`data-exports:prune` largava o ponteiro de todas as exportações expiradas
  antes sequer de tentar apagar seja o que for.** Abria com um
  `update(['disk_path' => null])` em bloco e só depois procurava pastas para
  remover, pelo que uma pasta que sobrevivesse ficava órfã no mesmo movimento.
  A ordem foi invertida: apagar, provar que foi, e só então deixar a linha
  esquecer onde estava.
- **Uma importação em estado `failed` guardava o backup indefinidamente.** O
  `catch` do `confirm()` marcava a linha e ia-se embora, e nenhuma passagem do
  prune a apanhava depois: a primeira só olhava para importações abertas, e a
  varredura de órfãos ignora tudo o que uma linha ainda referencia. O ficheiro
  passa a ser removido no momento em que o estado se torna final, e o
  `data-imports:prune` ganhou uma **segunda passagem** que recolhe qualquer
  estado final que ainda tenha ficheiro depois de expirado — sem reescrever o
  estado: um import que falhou continua a dizer que falhou.
- **Uma pasta privada ilegível deixa de rebentar o comando.**
  `Storage::files()`, `directories()`, `allFiles()` e `lastModified()` não são
  cobertos pelo `'throw' => false` do disk — ao contrário de `delete()` e
  `copy()`, o Laravel não os embrulha em try/catch. Passa a ser uma condição
  operacional reportada e contada, nunca engolida e nunca disfarçada de
  sucesso: o comando termina com código de saída não-zero e regista o motivo.
  Aplicado aos cinco prunes através de `PrunesPrivateStorage`.
- **Uma falha numa unidade deixou de afetar as outras.** Um ficheiro
  inalcançável de uma organização não impede a limpeza das restantes.

### Added

- **`php artisan storage:private-status`** (`--json`), só de leitura: responde,
  para cada pasta privada e **com o utilizador que a corre**, se existe, se é
  listável, se é gravável, com que modo e que dono. Sai com código não-zero se
  alguma existir e não puder ser usada, por isso serve como sonda. Correr como
  `sudo -u lapis-deploy php artisan storage:private-status` responde à pergunta
  que ninguém conseguiu responder a 2026-08-30.
- **Sinal explícito de falha para todas as tarefas agendadas.** Cada tarefa em
  `routes/console.php` leva um `->onFailure(...)` que escreve
  `scheduler.task_failed` com o nome do comando.

### Changed

- `docs/deployment.md` — armadilha 10 (as pastas privadas nascem `0700`), nova
  secção sobre que utilizador deve correr o scheduler, e a correção do que a
  própria doc afirmava sobre as permissões e sobre o `scheduler.log`.
- `docs/data-lifecycle.md` — a regra do ponteiro, a tabela dos estados finais de
  `DataImport`, e onde o desenho dos irmãos é legitimamente diferente.

### Known issue (código de terceiros, não corrigido aqui)

- **O `DONE`/`FAIL` do `scheduler.log` não é fiável nesta versão do Laravel.**
  `ScheduleRunCommand::runEvent()` entrega `$event->exitCode == 0` — um
  booleano — ao `Task::render()`, que o compara estritamente (`match`) com
  `TaskResult::Failure->value`, que é o inteiro `2`. Nenhum braço corresponde e
  cai sempre no `default => DONE`: **o ramo `FAIL` é inalcançável**, e toda a
  tarefa agendada imprime `DONE` corra bem ou mal. Foi assim que 22 falhas
  seguidas passaram despercebidas, com `DONE=24, FAIL=0` no mesmo dia em que o
  `laravel.log` registava 21 exceções. Não é corrigido no `vendor/`; a doc
  deixou de o usar como prova de saúde e há agora dois sinais próprios que não
  dependem dele.

### Não incluído nesta versão

- **Nada foi apagado em produção.** O ficheiro do import `failed` que está no
  servidor continua lá, de propósito. A limpeza retroativa é uma fase à parte,
  depois do deploy e da confirmação do executor.
- **Nenhuma permissão foi alterada em produção**, e o disk `local` **não**
  passou a `0770`: abrir leitura ao grupo `lapis` fica pendente do
  esclarecimento das chaves SSH de terceiros (armadilha 6).

## [0.101.2] — 2026-08-30

A Central de Suporte trouxe um canal que os textos legais não descreviam e um
titular que eles não previam. A Política de Privacidade dizia — e dizia bem, à
data — que o suporte se fazia por email, e enunciava o fundamento do tratamento
para «os dados da sua conta». Quem escreve do formulário público pode não ter
conta nenhuma: é, por construção, o caso de «não consigo entrar». Esta versão
alinha o texto com o que o produto passou a fazer, e não o contrário — nenhum
comportamento foi alterado para caber numa frase.

### Changed

- **Nova secção «Contactos e suporte» na Política de Privacidade.** Descreve o
  formulário do site e o email, os cinco campos recolhidos, o que **não** é
  guardado (endereço IP, identificador de navegador, anexos — porque não
  existem), quem acede, o que os emails levam e não levam, e que a referência
  de um pedido não é uma credencial.
- **Fundamento por tipo de contacto.** Diligências pré-contratuais quando o
  contacto prepara uma eventual contratação, execução do contrato quando já é
  utilizador — incluindo quando não consegue autenticar-se —, e interesse
  legítimo para os restantes contactos e para a segurança do canal. Obrigação
  legal apenas onde exista obrigação concreta. **Não se usa consentimento**, não
  há caixa de aceitação, e contactar o suporte não autoriza comunicações
  comerciais. O direito de oposição é indicado onde a base é o interesse
  legítimo.
- **Os três prazos passam a constar da Política**, lidos da mesma configuração
  que a rotina executa: lembrete aos 23 dias, encerramento automático aos 30, e
  24 meses de conservação a contar do encerramento. Um pedido reaberto pára a
  contagem, e o texto di-lo. A secção obrigava-se a declarar os prazos que
  existissem, e estes passaram a existir na 0.101.0.
- **Suspensão excecional de um prazo**, descrita: motivo registado, acesso
  inalterado, e eliminação no ciclo seguinte contada a partir do encerramento —
  não da data em que a suspensão terminou. Não se promete revisão periódica,
  porque não há rotina que a faça.
- **Nova data de entrada em vigor da Política.** Os Termos e o Acordo de
  Tratamento de Dados mantêm a data anterior: não foram alterados.

### Added

- **Informação curta em `/contacto`**, imediatamente antes do botão de envio,
  com as finalidades, os fundamentos possíveis e ligação para a Política. O
  aviso de minimização já existente mantém-se. Sem caixa de aceitação.
- **Aviso informativo a quem já usa o produto**, no topo da aplicação: a
  Política foi atualizada, com ligação para a ler. Fecha-se, não bloqueia nada,
  não pede aceitação e não recolhe consentimento. Usa o mesmo mecanismo do
  cartão de primeiros passos — um carimbo em `users`, sem tabela nova. Compara
  datas e não versões, por isso uma atualização futura da Política volta a
  mostrá-lo sem ninguém ter de limpar coluna nenhuma.
- **Ponderação de interesse legítimo**, em `docs/legitimate-interest-support.md`:
  interesse, necessidade, impacto, expectativas, salvaguardas e conclusão, com
  as alternativas consideradas e afastadas. Documento interno, não publicado.
- **Matriz de retenção da Central de Suporte** em `docs/data-lifecycle.md`, com
  o início da contagem, o prazo, a operação final e o efeito da suspensão para
  cada estado. **Não se declara prazo de backup próprio**: aplica-se a rotação
  de cópias já documentada, e nenhum prazo novo é afirmado porque nenhum existe
  em código para o sustentar.

### Fixed

- **O teste de garantias de MySQL dos vouchers recuava a migração errada.**
  Assumia ser a última, e desde a Central de Suporte deixou de o ser: passa a
  recuar até à sua própria tabela, e a limpar o que não é dele na base
  partilhada.

### Fora desta release

- **Os Termos de Utilização não foram alterados.** A única menção a suporte
  remete para a Política de Privacidade, que passou a cobrir o caso; não há
  promessa de disponibilidade, de anexos nem de conservação que a contradiga.
- **Sem alteração a planos ou direitos.** Base 13 · Pro 28 · Institucional 34,
  três versões, nenhuma acima da v1. Nenhuma capability, nenhum entitlement.
- **Sem worker de filas.** Continua a não haver, e continua a ser decisão.

## [0.101.1] — 2026-08-30

Correção de texto na landing. Não muda nada do que a 0.101.0 entregou: nenhuma
rota, nenhum plano, nenhum preço, nenhuma condição comercial.

### Changed

- **Nova headline.** «Avaliar. Compreender. Agir.» passa a abrir a página, com
  «Menos peso administrativo. Mais espaço para ser professor.» como frase
  secundária. O que antes era o título passa a ser o que o título explica.
- **«Plano Base para sempre» → «Comece pelo Plano Base».** A formulação
  anterior lia-se como uma promessa de gratuidade perpétua, que não é o que as
  condições comerciais dizem. A nova convida a começar sem afirmar por quanto
  tempo.

## [0.101.0] — 2026-08-30

Um professor com um problema tinha um endereço de email e mais nada.
`suporte@lapispro.com` aparecia nos Termos como o canal, e o produto não sabia
que ele existia: nenhuma tabela, nenhum ecrã, nenhuma forma de ver o que estava
por responder. Um pedido perdido era indistinguível de um que nunca chegou, a
conversa vivia em caixas de correio pessoais que ninguém pode auditar nem
apagar, e um texto que quase sempre contém mais dados pessoais do que qualquer
outro que um professor escreve — «o aluno X não aparece na turma Y» — não tinha
prazo nem eliminação. Passa a ter as três coisas. Ver
[ADR-0011](docs/adr/0011-support-centre.md).

### Added

- **Central de Suporte.** Três tabelas novas (`support_requests`,
  `support_messages`, `support_notification_deliveries`), fora da tenancy como o
  resto do domínio da plataforma. Quatro estados e nenhum a mais: `open`,
  `in_progress`, `waiting_for_user`, `resolved`. **Não existe `closed`** — dois
  estados finais que ninguém sabe distinguir é a armadilha que
  `CommercialCondition` já documenta entre `Other` e NULL.
- **Quem não tem conta também pede ajuda.** `/contacto` é público e limitado a 5
  pedidos por minuto. Nome, email, assunto de uma lista de sete, resumo e
  descrição — e um aviso visível para não incluir nomes de alunos nem dados de
  saúde. **O IP e o User-Agent não são guardados**: o IP serve ao limitador e
  morre aí.
- **Quem tem conta acompanha.** `/support` lista os pedidos **que a própria
  pessoa abriu**, com o fio de conversa e a resposta. A identidade vem sempre do
  servidor: o formulário autenticado não aceita nome nem email.
- **Backoffice completo em `Admin > Suporte`.** Fila ordenada pelo trabalho
  (abertos, em curso, à espera, resolvidos), filtros por estado, assunto,
  classificação técnica e suspensão, pesquisa por referência ou email — **nunca
  pelo corpo do pedido** —, ficha com histórico, resposta, mudança de estado,
  classificação técnica, suspensão e retoma da eliminação, e reenvio de avisos.
- **Retry de notificações, durável e manual.** Sem fila e sem worker: em
  produção `QUEUE_CONNECTION=database` e não há processo nenhum a consumir a
  tabela `jobs`, por isso um mailable `ShouldQueue` seria escrito e **nunca
  enviado**. O envio é síncrono depois do commit; o estado de cada entrega fica
  numa tabela técnica que guarda tipo, destinatário **por papel**, tentativas e
  um código de falha de vocabulário fechado — **nunca o corpo, o assunto, o
  endereço, a mensagem da excepção ou a resposta do servidor**. O código é
  deduzido da classe da excepção e do código SMTP numérico, sem ler texto. O que
  falhou aparece no topo do backoffice com um botão, e o reenvio **reconstrói o
  email a partir do pedido**.
- **Emails que não levam o que a pessoa escreveu.** Assuntos fixos («Pedido de
  suporte SUP-XXXXXX recebido», «Novo pedido de suporte SUP-XXXXXX») e corpo com
  a referência, a categoria e o estado. Nunca o assunto livre, nunca a descrição,
  nunca uma mensagem do fio. `Reply-To` é `lapis.support.inbox`; o `From`
  mantém-se, porque mudá-lo partiria o SPF que autoriza o relay actual.
- **`lapis.support.inbox`**, configuração operacional nova, distinta de
  `lapis.legal.support_email` — hoje o mesmo endereço, e um teste afirma-o, mas
  conceitos diferentes: um é para onde a aplicação encaminha, o outro é o canal
  que os Termos declaram. `platform_settings.support_email` **não** é lida e
  não foi tocada, sem fallback automático.
- **`AuditLog::recordPlatformWithoutCauser()`** — método novo, com assinatura
  **sem** parâmetro de causer, para que passar um seja impossível e não apenas
  desaconselhado.
- **`support:retention`**, agendado às **03:50**, dez minutos depois de
  `retention:execute`. Idempotente, uma request por unidade de trabalho, com a
  falha de uma a não interromper as outras, `--dry-run` que mostra apenas
  referências e ULIDs, e contagens de lembretes, auto-resolvidos, anonimizados,
  retidos e falhas.

### Changed

- **A conversa canónica é a do Lapispro.** O email é aviso e recurso, nunca o
  registo. **Não há processamento de email de entrada nesta versão**: responder
  a uma notificação chega à caixa de suporte e **não** entra no histórico — e o
  rodapé de cada email di-lo, em vez de deixar a pessoa descobrir que a resposta
  se perdeu.
- **Reabrir é responder.** Uma resposta de quem abriu um pedido resolvido
  devolve-o a `open` e limpa `resolved_at`, `waiting_since` e o carimbo do
  lembrete. Consequência deliberada: **o relógio da retenção pára** e só
  recomeça no próximo `resolved_at`.
- **A navegação ganha «Suporte»**, ao lado do Centro de Ajuda e com
  `module => null` pela mesma razão — e a razão é mais forte aqui: um professor
  no Base que não consegue entrar na conta é quem mais precisa de falar
  connosco.

### Security/Safety

- **Um pedido é de uma pessoa, não de um inquilino.** Quem o abriu vê-o; um
  colega da mesma organização **não** vê, e o administrador institucional
  também não. `organization_id` é contexto para quem responde e não autoriza
  nada — é a única coluna deste domínio que se parece com tenancy e não é.
- **`SUP-XXXXXX` não é uma credencial.** É um número de protocolo, legível de
  propósito e por isso adivinhável. Não há portal para visitantes, não há GET
  público de um pedido, não há URL assinada e não há recuperação pela
  referência. Quem quer histórico cria conta — e criar conta com o mesmo email
  de um pedido de visitante **não** dá acesso a esse pedido.
- **Retenção 23 / 30 / 24.** Um pedido à espera do utilizador leva um lembrete
  aos 23 dias e resolve-se sozinho aos 30, com uma mensagem do sistema a dizer
  porquê. `open` e `in_progress` **não expiram**: o nosso atraso não pode ser um
  fim de conversa. Um pedido resolvido guarda o conteúdo completo 24 meses.
- **Anonimização verdadeira.** Passados os 24 meses sem suspensão em vigor, os
  campos identificantes vão a **NULL** e as mensagens e as entregas são
  **apagadas**. Sem marcas de substituição — nada de «Pedido anonimizado» nem de
  endereços fictícios. As colunas nascem nullable exactamente para isto, ao
  contrário de `AnonymiseClosedAccount`, que usa marcas porque a linha do
  utilizador tem `NOT NULL` a satisfazer. Sobrevive o que serve estatística e não
  identifica ninguém.
- **A suspensão da eliminação é uma excepção provada.** Motivo de vocabulário
  fechado (`legal_dispute`, `fraud_investigation`, `statutory_obligation`,
  `formal_proceeding`, `other`), aplicada e libertada por platform-admin, com
  nota opcional **interna** que nunca sai para auditoria nem para email. Trava
  **apenas** a anonimização — o lembrete e o auto-resolve continuam. **Libertar
  não reinicia o relógio**: a janela conta de `resolved_at`, e um hold levantado
  depois dos 24 meses é anonimizado na execução seguinte.
- **A criação de um pedido não tem autor no rasto**, tanto de visitante como de
  quem tem sessão iniciada. Parece estranho perder o autor de um acto que o tem,
  e é a escolha entre saber quem abriu um pedido em 2026 e conseguir cumprir a
  promessa de o anonimizar em 2028: um evento de auditoria é imutável. Os actos
  do operador — responder, mudar estado, resolver, suspender, libertar —
  mantêm o autor. **O rasto nunca guarda conteúdo livre**, e um teste com
  sentinela prova-o em vez de o prometer.

### Fora desta release

- **Sem alteração a planos.** O suporte humano existe igual no Base, no Pro e no
  Institucional: não é capability, não é entitlement e não entra em nenhuma
  `PlanVersion`. A composição continua **Base 13 · Pro 28 · Institucional 34**,
  três versões, nenhuma acima da v1. Sem SLA nem prioridade paga.
- **Sem worker de filas.** É uma decisão de desenho, não um adiamento: ver
  Added. Instalá-lo será uma fatia de infraestrutura própria.
- **Duas regras não couberam no esquema.** O MySQL recusa (erro 3823) uma CHECK
  sobre coluna que participa numa chave estrangeira com `SET NULL`, e tanto
  `user_id` como `author_user_id` o são — porque um pedido e uma mensagem têm de
  sobreviver ao apagamento da conta que os escreveu. «Um pedido de visitante não
  tem conta» e «uma resposta de operador tem operador» vivem em guards dos
  modelos, com testes que as afirmam.
- **Nada foi convertido.** Os emails já trocados em caixas pessoais ficam onde
  estão: inventar-lhes um pedido seria fabricar um registo que ninguém escreveu.

## [0.100.0] — 2026-08-30

Os vouchers passam a existir. Até aqui a landing pedia um código e dizia, com
todas as letras, que não o validava; o backoffice guardava o que um operador
escrevesse como texto e assinalava-o como «não validado nem resgatado»; e a
condição `voucher` era uma etiqueta sem nada por trás. Tudo isso era honesto e
nada disso era um motor. A página pública prometia uma confirmação «ao criar a
conta ou já dentro do Lapispro» que não existia em lado nenhum. Passa a existir:
emissão, validação, resgate com reserva e confirmação, e o resultado congelado
no contrato — sem que nenhum voucher toque em módulos, versões de plano ou
direitos.

### Added

- **Motor de vouchers comerciais** (`vouchers`, `voucher_redemptions`). Três
  famílias, e só estas, fechadas também em CHECK constraint: **preço fixo**
  (`fixed_price`), **desconto percentual** (`percent_discount`, 1–100 %) e
  **gratuito até uma data** (`free_until`). Cada família exige exactamente os
  seus campos — recusado em PHP e em SQL. Um voucher move o preço e o termo do
  contrato, nunca o que a conta pode fazer: `Entitlements` não lê estas tabelas.
- **Códigos legíveis e não enumeráveis.** Gerados no alfabeto sem O/0/I/1 que a
  referência bancária já usa, com o prefixo da instalação, por sorteio
  criptográfico e nunca a partir de um id. A comparação é uma só, num só sítio:
  maiúsculas, sem hífens nem espaços — `lpro a3k9 2xq7` é o mesmo código que
  `LPRO-A3K9-2XQ7`, e é a forma normalizada que é única.
- **Validade e limites.** Janela `valid_from`/`valid_until` (NULL = sem limite
  por data), `max_redemptions` (NULL = ilimitado; zero é recusado), desactivação
  por operador. Um voucher emitido é **imutável**: errou-se, desactiva-se e
  emite-se outro, com autoria no rasto.
- **Restrição por plano-alvo.** `plan_id` é uma restrição sobre o alvo, nunca uma
  instrução: o plano vem sempre do fluxo (o checkout, o pedido da página do
  plano), e um voucher restrito apenas recusa o alvo que não coincide. Um
  voucher sem plano serve qualquer alvo que se possa contratar.
- **Resgate com ciclo de vida.** Um resgate com preço nasce como **reserva**,
  presa à mesma janela do pedido de transferência, e passa a **confirmado**
  quando o dinheiro entra. Uma reserva caducada é libertada — apagada, com o
  acontecimento na auditoria — e a capacidade volta ao código. Uma confirmação
  nunca é apagada nem reescrita. Um `free_until` nasce confirmado, porque não há
  dinheiro a esperar. Cada organização resgata cada código **uma vez**.
- **Capacidade sem contador.** Não há `redemption_count`: a capacidade é a
  contagem das linhas vivas (confirmadas + reservas dentro do prazo), feita
  dentro da transação, sob `lockForUpdate` na linha do voucher. Duas
  organizações a disputar o último lugar são serializadas pelo lock — provado
  contra MySQL real.
- **Idempotência antes da capacidade.** Um duplo clique, um refresh ou um retry
  da mesma organização recebem de volta a própria reserva — nunca «esgotado»
  por um lugar que a própria organização detém, mesmo com um único lugar. Um
  código já confirmado por essa organização responde «já utilizado».
- **Checkout com voucher.** O campo opcional no checkout valida o código,
  aplica-o sobre o preço de tabela e emite a referência já com a quantia certa.
  O resultado — a aritmética feita uma vez, incluindo o arredondamento — fica
  congelado no resgate e, na activação, no snapshot comercial do contrato
  (`voucher / preço / moeda`). Um pedido pendente cuja reserva caducou é anulado
  e reemitido com a condição que vale hoje, como já acontecia com o lugar de
  fundador.
- **`free_until` na página do plano.** Resgata-se com o plano-alvo explícito no
  pedido, muda o plano pelo mecanismo normal e congela `voucher / 0 / EUR /
  none / data` no snapshot. A data é `commercial_term_ends_at`, não `ends_at`:
  acabado o termo, a conta deve uma conversa, não um corte de acesso.
- **Backoffice: Admin > Comercial > Vouchers.** Emitir (formulário tipado por
  família, código gerado ou de parceiro), desactivar, e ver utilizações
  derivadas das linhas vivas. Tudo auditado ao nível da plataforma.
- **Validação pública na landing, a sério.** «Tem um voucher?» passa a chamar
  `POST /voucher/validate` e a mostrar a resposta do servidor. Responde em três
  categorias — válido, já não disponível, não reconhecido — e diz onde se
  resgata; nunca diz quanto vale, e nunca resgata nada.
- **Auditoria.** `commercial.voucher_issued`, `voucher_disabled`,
  `voucher_reserved`, `voucher_confirmed`, `voucher_redeemed`,
  `voucher_reservation_released`, `voucher_reservation_expired`.
- **Pré-voo comercial** ganha uma linha informativa com o estado do motor.
  Nunca bloqueia: uma subscrição nascida de um voucher tem termos gravados.

### Changed

- **Fundador e voucher não acumulam.** A decisão acontece antes de se tomar um
  lugar: o voucher aplica-se sobre o preço de tabela, a oferta normal é o preço
  de fundador enquanto a condição estiver aberta, e ganha o preço mais baixo. No
  empate ganha a oferta normal, que não consome o código. Um contrato de
  voucher nunca toma um lugar; um contrato de fundador nunca consome um voucher.
- **Um voucher nunca piora a oferta normal.** Um preço fixo igual ou superior
  ao que o cliente pagaria sem código não é consumido — a compra segue pela
  condição normal e o código fica na mão do cliente.
- **O mesmo plano não é o mesmo contrato.** `ChangeOrganizationPlan::to()` só
  devolve a subscrição em vigor sem tocar nela quando os termos trazidos são os
  que ela já regista; termos diferentes sobre o mesmo plano geram uma linha
  nova, superseded como qualquer outra mudança.

### Security/Safety

- **Rate limiting.** O endpoint público de validação e o resgate autenticado
  estão limitados a 10 pedidos por minuto. Cá fora, «não existe», «foi
  desactivado» e «mal formado» são indistinguíveis — o mapa dos códigos não se
  entrega a quem adivinha.
- **Resgatar exige a conta.** O checkout e a página do plano exigem o dono da
  organização e recusam durante impersonação; o backoffice de vouchers é só
  para administradores da plataforma.
- **Rollback conservador.** A migração recusa recuar enquanto existir um voucher
  emitido ou um resgate gravado — um código distribuído é uma promessa em mãos
  alheias, e desactivar é o mecanismo para o corrigir.

### Fora desta release

- **Créditos de IA não fazem parte deste motor.** Nenhuma família de benefício
  toca em `AiQuota`, `ai_usage_events`, `plan_versions` ou
  `module_plan_version`, e a lista de famílias está fechada nas três comerciais.
  Essa família terá ADR e fatia próprios.
- **O texto legado não foi convertido.** `subscription_payments.voucher_code`
  escrito à mão num pagamento manual continua a ser texto não validado,
  assinalado como tal na ficha. Nenhum resgate foi inferido a partir dele.
- **Nenhuma versão de plano nasceu disto.** Base 13 · Pro 28 · Institucional 34,
  v1 única.

## [0.99.11] — 2026-08-30

O render no servidor está ligado em produção. Node 22 por nvm na conta
`lapis` (o Node 12 do sistema não foi tocado), o bundle a correr como serviço
`lapis-ssr` do systemd com `Restart=always`, a porta 13714 fechada ao exterior
e `INERTIA_SSR_ENABLED=true`.

O que um crawler recebe passou de 13 KB sem um único `<h1>` para 45–185 KB
com o texto todo. Testado a valer: com o serviço parado o site responde na
mesma (volta a render no cliente), e um `kill -9` traz o processo de volta
sozinho.

`docs/deployment.md` passa a dizer o que está instalado, que **cada deploy
tem de reiniciar o serviço** — o Node tem o bundle em memória — e as duas
armadilhas que custaram uma release cada.

## [0.99.10] — 2026-08-30

O bundle de SSR passa a levar as dependências dentro. O Vite externaliza-as
por omissão, o que faz o bundle procurar um `node_modules` ao lado — e em
produção não há nenhum: o que lá chega é o pacote da release, não a árvore da
máquina que constrói. Com `ssr.noExternal`, o Vue, o Inertia e o resto entram
no `bootstrap/ssr/ssr.js` e o Node só precisa desse ficheiro.

## [0.99.9] — 2026-08-30

O bundle de render no servidor nunca chegou a viajar no pacote. A 0.93.0
acrescentou `bootstrap/ssr` à constante `GENERATED` d`o BuildPackageCommand` —
e essa constante não é lida por nada: a lista do pacote é `git ls-files` mais
o carimbo mais `public/build`. O bundle ficou na máquina de quem constrói, o
`inertia:start-ssr` não tinha o que correr, e a única prova disso era um
crawler a ler uma página vazia.

Agora `ssrBundle()` recolhe `bootstrap/ssr` como o `compiledAssets()` recolhe
`public/build`, a contagem do pacote di-lo, e um pacote sem bundle avisa em
vez de calar. `BuildPackageCommandTest` afirma que o `ssr.js` entra quando
existe na máquina.

## [0.99.8] — 2026-08-30

Movimento afinado com as curvas do Motion (via o servidor MCP), em CSS puro —
sem a biblioteca, que numa página que já monta tudo no cliente custaria mais
do que rende. Três variáveis em `app.css`: `--ease-snap` (0,2s), `--ease-spring`
(0,35s) e `--ease-pop` (0,5s com overshoot). São curvas `linear()` de molas:
assentam em vez de pararem a seco, que é a diferença entre uma transição
cronometrada e uma desenhada.

- **O FAQ e a comparação de planos abrem com altura animada.** Era o único
  sítio do site onde algo se movia sem ser animado. `interpolate-size:
  allow-keywords` com `::details-content`; onde o browser não o suporta, o
  `<details>` abre como sempre abriu — não vale um acordeão em JavaScript.
- **A linha de evolução do mosaico «Acompanhamento» desenha-se** à medida que
  entra no ecrã, com `animation-timeline: view()`: sem observer e sem
  JavaScript. Sem suporte, aparece desenhada.
- O `RevealOnScroll` troca o `cubic-bezier` escolhido à mão pela mola de
  0,35s, e a decisão do professor no cartão do herói passa a ter o overshoot
  de 0,5s.
- Os quatro factos por baixo do herói entram escalonados, 70 ms entre cada.

Tudo dentro de `motion-safe`/`prefers-reduced-motion`.

## [0.99.7] — 2026-08-30

Os ícones novos da 0.99.6 chegaram ao servidor e a ninguém: o Cloudflare serve
`favicon.ico`, `icon-*.png` e `og.jpg` com `max-age` de dez anos, e o nome
destes ficheiros nunca muda. Os `<link>` dos ícones, o manifesto e o
`og:image` passam a levar `?v=` da versão da aplicação — a única parte do
endereço que um deploy consegue mover. Um ficheiro estático sem hash no nome
precisa disto para voltar a ser lido.

## [0.99.6] — 2026-08-30

Ícones renderizados do vetor, não redimensionados de um PNG pequeno. Os
`icon-192` e `icon-512` do manifesto tinham sido gerados por ampliação do
`apple-touch-icon` de 180px e mostravam os contornos serrilhados; o
`favicon.ico` tinha um único tamanho de 48px. Agora todos saem de
`favicon.svg` a 1024px (variante escura do vetor sobre o navy da marca, que é
a composição que o ícone sempre teve): `favicon.ico` com seis tamanhos de 16
a 256, `apple-touch-icon` 180, `icon-192` e `icon-512`. O `<link rel=manifest>`
declara `type="application/manifest+json"`.

## [0.99.5] — 2026-08-30

Fusão das duas linhas (ver nota acima). Nada foi reescrito: o site público
desta linha, com as funcionalidades da outra. Uma ligação nova: `/planos`
recebe do servidor se a condição Membro Fundador ainda está aberta
(`FounderAvailability`), tal como a landing antiga recebia, e esconde o
distintivo e a banda Fundador quando fecha.

Uma revisão adversarial da fusão (37 agentes, três lentes, cada achado
sujeito a dois céticos) confirmou doze problemas, todos corrigidos aqui:

- **O hero de `/planos` prometia a condição Fundador mesmo depois de fechada.**
  O distintivo, a banda e a resposta do FAQ já estavam presos ao
  `founder.open`; o primeiro ecrã não estava, e a descrição de SEO também não
  — um snippet sobrevive à promoção. Agora o texto e os chips do hero mudam
  com a condição, e a meta description não a nomeia.
- **A home dizia «sem prazo» sobre o plano Base**, que é gratuito *no ano
  letivo 2026/27* — a única frase materialmente falsa que restava no site.
- **`/seguranca` prometia gestão de sessões e dispositivos**, que não existe.
- Os `Offer` do JSON-LD apontavam para `#planos`, âncora que a home deixou de
  ter na 0.94.0; passam a apontar para `/planos`.
- `Welcome.vue` declarava `plans` e `founder` que ninguém enviava nem lia, e o
  `HomeController` ainda fazia a consulta dos planos por nada. Os testes de
  payload dos planos passam para `/planos`, que é onde eles vivem.
- `commercial.test.ts` montava o FAQ sem a prop obrigatória `founderOpen`.
- `og.jpg` era o hero da 0.93; regenerada a partir do hero actual.
- O CHANGELOG repetia 0.89.0, 0.90.0 e 0.91.0 (uma vez por linha): as da linha
  do produto ficam com o número publicado, as do site passam a 0.91.1–0.91.4.

## [0.99.4] — 2026-08-30

Revisão técnica das nove páginas públicas (headings, alt, alvos de toque,
tamanhos de texto, metas, dados estruturados) e o que dela saiu:

- **JSON-LD em todas as páginas**, não só na home: `WebPage` +
  `BreadcrumbList` (`PublicPages::structuredData()`), e `Organization` em
  `/sobre` com a entidade real de `LegalDocuments::controller()` — nome legal,
  NIF, morada, e-mail. Sem `aggregateRating`, sem perfis sociais inventados;
  `MarketingPagesTest` valida o JSON de cada página.
- `site.webmanifest` + ícones 192/512 (do apple-touch-icon) + `theme-color`.
- Alvos de toque: botão do menu 44px; pills de páginas relacionadas e de
  documentos legais mais altas.
- Notas de preço de 12px para 13px; `/planos` sem salto h1→h3 (h2 invisível
  quando o cabeçalho da secção é o do hero).
- Confirmado: 1 `<h1>` por página, alts descritivos em todas as fotografias e
  capturas, sem scroll horizontal a 390px, 10 metas OG por página.

## [0.99.3] — 2026-08-30

Nas páginas sem faixa de factos (funcionalidades, planos, segurança, sobre) o
cartão do hero colava à faixa navy. `PageHero` passa a ter margem inferior
própria; a home compensa-a na faixa de factos.

## [0.99.2] — 2026-08-30

A faixa de factos deixa de estar sobreposta à base do cartão do hero — meio
em cima do cartão, meio colada à faixa navy, «empoleirada». Passa a uma fila
própria abaixo do hero, com respiro antes da faixa de produto.

## [0.99.1] — 2026-08-30

A grelha bento da home tinha o cartão «Avaliação de alunos» em 2×2 com 60% de
branco e a captura escondida no canto — «empoleirado», nas palavras do Pedro.
Passa a 2×1 com a captura a preencher a metade direita até ao fundo; «Planos»
vira uma faixa horizontal a fechar a grelha, com botão.

## [0.99.0] — 2026-08-30

Passagem de `/polish` e uma armadilha de SSR apanhada pelo caminho.

- **Com o SSR ligado, o `<title>` servido é o do `<Head>` do Vue, não o do
  blade.** As páginas de funcionalidades diziam «Avaliação de alunos |
  Lapispro» ao crawler em vez do título de SEO declarado em `PublicPages`.
  Agora o servidor passa `seoTitle` (o mesmo string) a cada página de
  marketing, e `MarketingPagesTest` afirma que coincidem. Os testes correm com
  o SSR desligado (`INERTIA_SSR_ENABLED=false` no `phpunit.xml`): um servidor
  SSR a correr na máquina fazia falhar três asserções sobre o `<title>`.
- Navegação com seis páginas na barra (entra «Aulas»); Relatórios e Sobre no
  menu móvel e no rodapé.
- `LandingSection`, FAQ e IA alinhados ao tratamento novo: eyebrow sem régua,
  título maior e mais apertado, cartão `card-soft`.
- Faixa de factos toda numérica e verdadeira: 3 regras · 0 nomes chegam à IA ·
  2 fatores + passkeys · 0 €.
- Rodapé com a entidade e a morada (prop partilhado `legalEntity`, da mesma
  fonte que a Política de Privacidade); escondido até estar configurado.

## [0.98.0] — 2026-08-30

Correcções do `/critique` (crítica de design contra o `.impeccable.md`):

- **/planos tem um hero a sério** (`PageHero` com a fotografia do
  planificador, título bicolor, chips); `LandingPricing` ganha `headless` para
  não repetir o cabeçalho por baixo.
- **O único movimento da página**: no cartão do hero, o «confirmar» da última
  linha vira o «5» do professor quando o cartão entra no ecrã — a proposta a
  tornar-se decisão, uma vez, 900ms, e nunca com `prefers-reduced-motion`
  (`HeroCard`, keyframe `pop`).
- **/seguranca deixa de dizer o mesmo duas vezes**: sai `LandingSecurity`
  (as seis medidas já o diziam).
- **Tiles bento com desenho próprio** (`TileArt`): lista de alunos, linha de
  evolução, horário, relatório — em CSS/SVG, sem dados nem afirmações.
- **A linha azul do H1 é sempre uma frase completa**, ou não existe: revistos
  os títulos de Avaliação, Turmas, Aulas, Relatórios e Segurança.
- **Telemóvel**: a fotografia do hero fica acima do cartão em vez de debaixo
  dele — tapava as mãos.

## [0.97.0] — 2026-08-30

Passagem de design com o ui-ux-pro-max («falta um pouco mais design»). A
recomendação para um produto de educação foi «bento grid + soft UI»: cantos de
20–24px, profundidade por duas camadas de sombra em vez de bordas, elevação
por `transform` no hover, fundos off-white, cartões de tamanhos diferentes.

- Utilitários novos em `app.css` (só para as páginas públicas): `card-soft`,
  `card-soft-hover`, `clay-disc` (disco de ícone com gradiente e sombra
  interior), `dots-pattern`, `glow-blue`.
- Home: grelha **bento** — «Avaliação de alunos» ocupa 2×2 com uma fatia da
  grelha real; a faixa de factos sobrepõe a base do cartão do hero.
- `ScreenFrame` ganha a barra de browser (três pontos + barra de endereço).
- Ícones em discos «clay» nos cartões, factos e passos.
- CTA primário em pill com brilho azul (`LANDING_PRIMARY`); botões do CTA
  final e «Ver como funciona» em pill.
- Faixas âmbar e esmeralda com padrão de pontos; títulos de secção maiores e
  mais apertados.

## [0.96.0] — 2026-08-30

Segunda ronda de feedback do ChatGPT sobre a home («7,5/10 — agora é
polimento, confiança e humanização»). Entrou o que se pode fazer com verdade;
ficou de fora o que exigia dados que não existem: **números de prova social**
(«+120 escolas») e **testemunhos** com nome e escola. Quando houver professores
reais a dizê-lo, entram — não antes.

> Nota: o commit 0.95.0 foi feito por outra sessão a meio deste trabalho e
> arrastou parte destas alterações (paleta navy, `HeroCard` em grelha,
> `PhotoBand prominent`). O changelog dessa versão descreve o cartão «Olá,
> Professora Ana» e a foto em círculo, que já não existem. Esta entrada é a
> descrição fiel do estado da página.

- **Paleta azul institucional.** A faixa do produto e o CTA final deixam o
  royal blue (`blue-600`) por um degradê navy `#1E4AB0 → #183B8F → #102A56`
  (`ColorBand`, `LandingFinalCta`). Os botões de ação continuam `blue-600`.
- **Hero com mais produto.** Coluna da fotografia ligeiramente mais larga e,
  sobre ela, uma fatia real da grelha (três alunos por pseudónimo, três
  domínios, «—» para não aplicável, proposta e nível — um «por confirmar»)
  em vez do cartão «resumo de hoje» (`HeroCard`, `PageHero`).
- **Mais pessoas.** Duas fotografias novas, geradas, sem caras
  reconhecíveis: professora inclinada sobre o trabalho de três alunos
  (`teacher-students.webp`, no CTA final — o CTA vende o resultado humano,
  não o caderno) e professora a consultar o portátil numa sala de professores
  (`teacher-laptop.webp`, em «O sistema propõe»).
- **«O sistema propõe. O professor decide.» com protagonismo.** `PhotoBand`
  ganha `prominent`: fundo `slate-50`, título maior, fotografia 4:3 com
  sombra e mais largura.
- **IA a funcionar, não explicada.** O cartão da direita passa a ser um mock
  de «Sugestão de próximo passo · Aluno A07» — leitura dos resultados, proposta
  e os botões «Aplicar sugestão · Editar · Descartar» — com «IA sugere.
  Professor decide.» como legenda. Pseudónimo, não nome: a IA nunca recebe
  um (`LandingAi`). Título: «IA para professores. O professor mantém sempre a
  decisão final.»
- **Menos ar entre secções.** Espaçamento vertical reduzido ~20–25 % em
  `ColorBand`, `LandingSection`, `PhotoBand` e no CTA final.

## [0.95.0] — 2026-08-29

Afinação visual sobre uma referência que o Pedro trouxe (um mockup do
ChatGPT — «esquece o conteúdo, apenas referência visual»). Do mockup entrou o
layout; do mockup NÃO entrou nada do que inventava: «+120 escolas»,
«99,9% disponibilidade», brasões de escolas, caras de crianças, «Assiduidade»,
«Comunicação com encarregados», blog, webinars, telefone. O site não inventa
prova social nem funcionalidades.

- Hero dentro de um cartão arredondado cinza-claro, fotografia a sangrar até
  à borda, cartão «Olá, Professora Ana» com o resumo do dia (dados do cenário
  demo) sobreposto — `PageHero` + `HeroCard`.
- Título em duas cores: a posição em tinta, a promessa em azul
  (`titleAccent`, também nas cinco páginas de funcionalidades, Segurança e
  Sobre).
- Chips de confiança sob os botões: «Sem cartão · RGPD desde a arquitetura ·
  O professor decide».
- Faixa de quatro factos verificáveis por baixo do hero, no lugar onde o
  mockup punha estatísticas: 3 regras de cálculo, pseudónimos, 2FA + passkeys,
  0 € no Base.
- Passos com marcadores redondos azuis e linha tracejada.
- Segurança na home com três cartões ao lado do título.
- CTA final num cartão navy arredondado dentro da medida, com fotografia em
  círculo (só na home) e chips.

## [0.94.0] — 2026-08-29

**O site público deixa de ser uma página só.** O Pedro achou o layout «muito
fraco» e pediu várias páginas e uma direcção «humana, com cor» (fotografia,
blocos de cor cheia, formas arredondadas — Canva for Education, não Linear).
Nove páginas indexáveis, cada uma com o seu H1, título e descrição
(`App\Support\Seo\PublicPages`, a única lista; o blade, o sitemap, o
robots.txt, o bloqueio de tema claro e `MarketingPagesTest` lêem-na):

- `/` — porta de entrada: hero com fotografia, faixa azul com a grelha real,
  seis cartões para as áreas, como funciona, «o professor decide» com
  fotografia, IA e regras, segurança, CTA.
- `/funcionalidades/{avaliacao,turmas,acompanhamento,aulas-e-sumarios,relatorios}`
  — um componente (`marketing/Feature.vue`), cinco textos
  (`components/marketing/features.ts`), cada um com captura real e fotografia.
- `/planos` — os mesmos componentes de preços, comparação, voucher e FAQ.
- `/seguranca` — as seis medidas, a secção existente e os documentos legais.
- `/sobre` — princípios e contacto, com a entidade de `LegalDocuments::controller()`
  (a mesma da Política de Privacidade).

Fotografias geradas por IA sem rostos identificáveis (mãos, sala vazia,
professora de costas, mesa) em `public/images/marketing/`, WebP 1600px.
Peças novas em `components/marketing/`: `MarketingShell`, `PageHero`,
`ColorBand` (azul cheio / âmbar / esmeralda), `ScreenFrame`, `BenefitCard`,
`PhotoBand`. A navegação passa a páginas reais (`navigation.ts`), com a
página actual assinalada no cabeçalho. `PlanCards` sai do `HomeController`
para ser partilhado com `/planos`. Saem `LandingHero`, `LandingFeatures` e os
mocks em CSS que só eles usavam. Home no telemóvel: 14 700px → 9 300px.

## [0.93.0] — 2026-08-29

**Render no servidor** para a landing e as páginas legais. A resposta de `/`
era uma casca de 14 KB sem `<h1>`, sem texto e sem links — tudo chegava com o
JavaScript, que o Google renderiza tarde e com orçamento e que Bing, LinkedIn,
WhatsApp e os bots de LLM não renderizam. Era o achado n.º 1 da auditoria de
SEO. Agora `resources/js/ssr.ts` (modo auto do Inertia 3: o plugin do Vite
embrulha o `createInertiaApp` em `createServer`) corre como
`php artisan inertia:start-ssr`; título e layout ficam num módulo partilhado
(`resources/js/inertia.ts`) para o cliente e o servidor não divergirem.
`RevealOnScroll` passa a nascer visível — no HTML do servidor o texto não pode
estar em `opacity-0` — e só se esconde, já no cliente, o que está abaixo da
dobra. `bootstrap/ssr` entra no pacote de release. Sem o processo Node o
Inertia cai para render no cliente: página igual, só o crawler perde.

**og:image.** O hero real, 1200×630 (`public/images/landing/og.jpg`), em
`og:image`, `twitter:image` (`summary_large_image`) e na `image` do JSON-LD;
as páginas legais partilham-no. Regenerar quando o hero mudar.

## [0.92.0] — 2026-08-29

Landing mais curta: 17 secções passam a 10, e a página passa de ~22 600px para
~14 700px no telemóvel (15 600 → 9 400 no desktop). Os Planos aparecem ao
sexto bloco, não ao décimo segundo. Base: a revisão com o ui-ux-pro-max
(«Minimal single column» — CTA único, muito branco, poucas secções, contacto
visível) e a leitura das capturas full-page.

- **Saíram** «O problema», «Porquê Lapispro?», «O modelo da sua escola»,
  «O dia a dia» e «O que ganha»: repetiam, com outro título, o que o hero e
  Funcionalidades já diziam.
- **Fundiram-se** «O cálculo» (as três regras) em «Inteligência artificial»:
  são a mesma promessa vista de dois lados — o número é determinístico, o
  modelo lê, o professor decide.
- «O dia a dia» virou a tab **Planear** em Funcionalidades, com captura real
  do calendário. Funcionalidades vem logo a seguir ao hero.
- O **hero mostra a grelha de resultados real**, não o mock em CSS.
- **FAQ** de 18 perguntas para 8 (as de intenção de compra e de confiança).
- **Comparação** fechada por omissão (`<details>` nativo): trinta linhas são
  para quem já está a escolher.
- O **CTA final é a única faixa de cor cheia** da página (`blue-600`, texto
  branco) — o azul deixa de ser só botões.
- O rodapé mostra o **e-mail de contacto** das definições da plataforma quando
  existe: uma escola que confia dados de menores procura quem está por trás.

## [0.91.4] — 2026-08-29

Landing com o produto a sério. As secções «Organizar», «Avaliar» e
«Acompanhar» de Funcionalidades mostram agora capturas reais da aplicação —
turma, grelha de resultados e quadro síntese — em vez de mocks em CSS. As
capturas vêm do cenário do `DemoDataSeeder` (alunos fictícios, §26.6), a
2×, recortadas à área de conteúdo, WebP de 48–87 KB em
`public/images/landing/`. «Intervir» e «Documentar» mantêm o mock: nos dados
demo esses ecrãs ainda são formulários vazios, e um formulário vazio vende
menos do que um desenho. O hero também mantém o mock, porque é o único que
mostra proposta e decisão lado a lado.

Saiu a linha descritiva de quatro linhas ao lado do logótipo no cabeçalho.

## [0.91.3] — 2026-08-29

Landing: uma cor de acção. A 0.89.0 pintou de azul o hero e o cabeçalho e
deixou os botões dos Planos, do FAQ e do fecho em navy, e o cartão Fundador em
creme — duas paletas na mesma página. Agora há `LANDING_PRIMARY` em `chrome.ts`
e todos os CTAs passam por ele; o cartão Fundador, a nota Fundador no cartão
Pro e o separador activo de «Funcionalidades» também são azuis. O `primary`
navy da aplicação não muda.

Corrigido o scroll horizontal no telemóvel: a 375px o cabeçalho media 424px
(logo + «Experimentar Lapispro» + botão do menu). Abaixo de `sm` o botão diz
só «Experimentar».

## [0.91.2] — 2026-08-29

A landing e as páginas legais são só claras. Com o sistema em modo escuro, a
0.89.0 aparecia a preto — o Pedro viu-a assim e perguntou «assim?». Marketing
tem um tema; o escuro é uma preferência para trabalhar dentro da aplicação.
O servidor põe `data-theme-lock="light"` no `<html>` para `Welcome` e
`legal/Document` e nunca aplica `dark`; `updateTheme()` respeita o bloqueio;
`useLightThemeLock()` levanta-o ao sair por Inertia para que o painel volte à
preferência real sem reload.

## [0.91.1] — 2026-08-29

Landing pública com base branca. O creme «papel» do cabeçalho, rodapé e das
secções `warm`, e a alternância cinzenta das secções `tinted`, davam à página
um peso que não vinha do conteúdo — o Pedro chamou-lhe «muito mau», e uma
auditoria independente (Codex) chegou à mesma conclusão: competente, mas
monótono e pesado. Esta versão é o primeiro passo da direcção
«caderno branco»: fundo branco em todo o lado, azul (`blue-600`) como cor de
acção (CTAs do hero e do cabeçalho, eyebrows e réguas das secções), a faixa
navy de «O que ganha» passou a azul-claro, e o wash âmbar do hero passou a
azul. A paleta quente sobrevive apenas em modo escuro, onde continua a fazer
sentido. Ficam para os passos seguintes: screenshots reais do produto,
fotografia, e a redução de 17 para ~10 secções.

- `chrome.ts`: `CHROME_SURFACE` e companhia em branco/tokens neutros no tema claro.
- `LandingSection.vue`: `tinted` deixa de pintar; `warm` passa a `blue-50/60`.
- `LandingBenefits.vue`: faixa navy → azul-claro em tema claro.
- Cores do cartão Fundador e dos botões de Planos/CTA final ainda navy/creme — próximo passo.
## [0.91.0] — 2026-08-30

A aplicação passa a saber distinguir uma conta real de uma conta de ensaio. Até
aqui não sabia, e isso parou um deploy: o pré-voo comercial recusou-se a avançar
sobre subscrições em vigor sem condição registada — e fez bem, porque uma conta
de um cliente sem termos gravados é uma dívida por esclarecer. Só que nenhuma
daquelas contas era de um cliente: eram todas de ensaio, incluindo as de
professores parceiros convidados para experimentar o produto. O portão estava a
fazer, sobre uma população inteira, uma pergunta que não se lhe aplicava, e as
únicas saídas eram fabricar contratos que ninguém acordou ou desligar o portão.
Nenhuma das duas é verdade, e a lacuna era estrutural. Passa a haver uma marca
explícita — e continua a não haver contrato nenhum, porque não existe.

### Added

- **Classificação explícita de conta de teste.** `organizations.is_test_account`
  diz que uma organização existe para experimentar o produto. É um booleano e
  não um enum, de propósito: não há hoje um terceiro estado que se consiga
  nomear sem o inventar.
- **Gestão auditada no backoffice.** A ficha da conta mostra se é conta de teste
  ou conta real, e um operador marca ou desmarca com confirmação. Cada alteração
  regista quem decidiu, o valor anterior e o novo. O pedido leva o estado que
  quer, nunca «inverte o que lá estiver».
- **Comando seguro para classificação histórica**
  (`lapis:mark-test-accounts`). Aplica em bloco uma decisão já tomada, pela
  mesma acção que o botão usa e com uma auditoria por organização. Exige um
  administrador identificado, confirmação explícita e um instante-limite
  obrigatório, lido à letra e recusado se for futuro — uma classificação
  histórica que alcança contas ainda por existir seria uma armadilha à espera do
  próximo cliente.

### Changed

- **O pré-voo comercial exclui apenas as contas explicitamente marcadas como
  teste**, e diz quantas excluiu. Uma conta real sem condição registada continua
  a parar o deploy, exactamente como antes.

### Security/Safety

- **Um registo público novo continua a ser conta real**, por omissão da base de
  dados. A coluna está fora do `Fillable` do modelo, por isso nenhum formulário
  — nem um `$request->all()` distraído — a consegue escrever.
- **Nenhuma inferência.** Nada deduz «conta de teste» a partir do email, do
  domínio, do nome, do plano, do id ou da ausência de pagamentos. A marca vem de
  um operador, e só de um operador.
- **Classificar não altera planos, direitos nem snapshots comerciais.** Plano,
  versão do plano, estado, módulos, limites, condição comercial, preço
  contratado e prazo ficam como estavam. Nenhuma conta existente recebeu
  condição comercial: `commercial_condition` e `contracted_price_cents`
  continuam por preencher, porque continua a não existir contrato.

## [0.90.0] — 2026-08-29

«Alunos» deixa de ser uma promessa no menu e passa a ser uma página. A entrada
existia desde a primeira fase da navegação, com o seu módulo e o seu lugar, e
respondia com o *placeholder* de «em breve»: um professor com trezentos alunos
distribuídos por oito turmas não tinha nenhum sítio onde perguntar «onde está o
João?» sem abrir turma a turma até dar com ele. A partir desta versão há um
diretório — encontra a pessoa, mostra em que turmas ela está, e entrega a
pergunta a quem já a sabia responder. Não é uma segunda ficha do aluno: o
**Acompanhamento** continua a ser a leitura pedagógica de uma pessoa e as
**Turmas** continuam a ser a casa administrativa da inscrição. Esta página é o
índice sobre as duas, e por isso não escreve nada.

### Added

- **Diretório central de alunos** (`/students`). A lista dos alunos das turmas
  do professor, cem por página, cada linha com o pseudónimo, o nome, a
  fotografia e todas as inscrições dessa pessoa nas turmas que este professor
  leciona.
- **Pesquisa e filtros.** Pesquisa pelo **nome completo** — através do índice
  cego, que responde a igualdade e mais nada — ou pelo **início do pseudónimo**.
  Filtros por turma, por ano letivo e por estado da inscrição, todos resolvidos
  contra as turmas que o professor vê e não contra a base de dados.
- **Acesso rápido ao acompanhamento individual.** Cada inscrição da linha abre
  o acompanhamento no par (turma, inscrição) correto — a rota que já existia,
  sem rota nova e sem leitura nova.
- **Navegação para o acompanhamento a partir da turma.** A pauta de
  «Turmas → turma» ganha, por aluno, o atalho para o mesmo acompanhamento, que
  até aqui obrigava a sair e a escolher outra vez a mesma turma.

### Changed

- **«Alunos» deixa de ser um *placeholder*.** A entrada do menu passa a apontar
  para um destino real, no mesmo endereço `/students` a que o *placeholder*
  respondia — um marcador criado antes da página existir continua a chegar lá.
  A chave, o módulo, o rótulo e a posição no menu não mudaram.
- **A listagem respeita apenas as turmas do professor.** O diretório parte de
  `SchoolClass::taughtBy()`, o mesmo âmbito que «Turmas» e o «Horário do
  Professor» já usam: os alunos de um colega da mesma escola não aparecem aqui.
- **Suporte explícito a alunos em várias turmas.** Quem está inscrito em mais do
  que uma turma deste professor é **uma linha**, com as suas inscrições listadas
  dentro dela — e não uma linha por inscrição.

### Security/Privacy

- **Isolamento entre organizações testado.** A listagem parte de `Student`, que
  carrega o âmbito global da organização; `StudentIdentity` não o carrega, e por
  isso todas as consultas deste ecrã que lhe tocam declaram `organization_id`
  explicitamente.
- **Isolamento entre professores da mesma organização testado.** Um `ulid` de
  uma turma de um colega não resolve como filtro: a página responde como se
  nenhuma turma tivesse sido pedida, sem confirmar que essa turma existe.
- ***Payload* minimizado.** Sai o pseudónimo, o nome, uma URL para a rota
  guardada da fotografia — nunca o caminho nem os *bytes* — e o mínimo de cada
  inscrição. Nada mais da identidade atravessa a fronteira.
- **Pesquisa sobre `StudentIdentity` protegida explicitamente por
  `organization_id`**, além do âmbito que já a cobria.

## [0.89.0] — 2026-08-29

As condições comerciais deixam de viver na landing e passam a viver na base de
dados. Até aqui, «Gratuito no ano letivo 2026/27» e «Faça parte dos primeiros
250» eram frases numa página: uma adesão não guardava rasto nenhum daquilo que
lhe tinha sido prometido, e o contador dos lugares lia as subscrições com
condição `founder` — uma população que **nenhum fluxo escrevia**. O checkout
marcava a condição no pagamento e a subscrição só passava a fundadora se, dias
depois, um operador o dissesse à mão; o contador mostrava «restam 250» para
sempre, e o 251.º comprador veria o preço de fundador sem forma de saber que
era o 251.º. A partir desta versão, uma adesão grava a condição que lhe foi
dada — com o preço congelado e a data até quando vale — e um lugar de Membro
Fundador é uma linha com um ordinal que a base de dados recusa duplicar. A
decisão está registada na **ADR-0009**.

### Added

- **Condições comerciais gravadas no momento da adesão.** `CommercialTerms`
  decide os termos de uma subscrição a partir do que foi de facto contratado, e
  `ContractedTerms` transporta-os como um valor único — condição, preço em
  cêntimos, moeda, periodicidade e a data até quando o termo comercial vale.
  Deixa de ser preciso ler a base de dados para saber em que condições uma
  conta entrou.
- **Promoção Base 2026/27.** Uma adesão Base nova grava
  `Promotional / 0 / EUR / 2027-08-31` enquanto a janela estiver aberta. As
  contas que já lá estavam **não** são tocadas — nem por migração, nem por
  comando nenhum — porque aplicar a promoção retroativamente afirmaria uma
  coisa que a base de dados nunca teve prova para dizer.
- **Anualidade explícita.** `BillingPeriod::Annual` passa a ficar registado na
  subscrição, onde «subscrição anual» estava simplesmente em falta. O enum não
  tem caso mensal, de propósito: é o único ciclo pago que este produto tem.
- **Lugares de Membro Fundador auditáveis** (`founder_seats`). Cada lugar é uma
  linha com o ordinal prometido, o preço congelado no momento da adesão, quando
  foi tomado, até quando a reserva se aguenta e quando o dinheiro entrou. O
  lugar é **reservado no checkout** — o único momento transacional e auditável
  que existe — e liberta-se sozinho se a janela de transferência passar sem
  confirmação, sem job e sem *scheduler*. Um lugar não é um direito: um Membro
  Fundador tem exatamente os módulos de um Pro normal.
- **A regra dos primeiros 250, imposta pela base de dados.** `UNIQUE` sobre
  `seat_number`, ordinais densos e o teto verificado antes de inserir tornam o
  251.º lugar um estado que a base de dados recusa, e não apenas algo que o
  código desaconselha. O teto comercial vive em `billing.founder.seats`; a
  `CHECK` na tabela é um travão de sanidade num valor deliberadamente mais alto.
- **Pré-voo comercial** (`lapis:commercial-preflight`). Só leitura, sem
  `--apply`, e sai diferente de zero quando há subscrições em vigor sem
  condição registada — para que um procedimento de deploy pare sem ninguém ter
  de ler a saída com atenção. Não classifica contas nem inventa uma noção de
  conta interna: mostra os factos e deixa a leitura a quem sabe.
- **Backoffice comercial: o que foi contratado, em leitura.** O ecrã de conta
  passa a mostrar as condições contratadas — preço, moeda, periodicidade, fim
  do termo, versão de plano — e o lugar de Fundador, se existir. Tudo sem
  edição: são prova imutável, e um campo editável faria a promessa dos 250
  depender de quem escrevesse por cima. As três ocorrências do lugar
  (atribuído, confirmado, libertado) entram no trilho de auditoria.
- **ADR-0009** — «Os primeiros 250» é um lugar, e um lugar é uma linha.

### Changed

- **Checkout Fundador coerente com a reserva e a sua expiração.** O lugar é
  tomado quando o comprador recebe a referência e confirmado quando o pagamento
  entra; uma reserva vencida deixa de contar para os 250 e o lugar volta ao
  bolo. Esgotadas as tentativas de atribuição, o checkout segue ao preço de
  tabela e regista a ocorrência — em nenhum caminho sai um erro de base de
  dados para quem está a comprar.
- **Referências de transferência caducadas passam a ser revalidadas.** Quem
  voltasse ao checkout depois de a reserva expirar recebia de volta a mesma
  referência a 29,90 € — um preço de fundador sem lugar por trás, que já
  ninguém podia honrar. `revalidate()` decide antes: reafirma o lugar se ainda
  o houver, toma um novo se houver vaga, e caso contrário emite a referência ao
  preço de tabela.
- **A landing deixa de oferecer Fundador quando o prazo passou ou os lugares
  esgotaram.** A promessa tinha duas condições de validade e a página continuava
  a fazê-la de qualquer maneira. Passa a ser um booleano vindo do servidor —
  ainda disponível, ou já não — e não um contador público, que continua a ser
  uma decisão comercial por tomar.

### Segurança e salvaguardas

- **Concorrência dos lugares, em quatro camadas.** `UNIQUE(seat_number)`,
  `lockForUpdate()` sobre uma linha que existe sempre, um ciclo de tentativas
  que converge para o menor número livre, e o teto verificado em PHP antes de
  inserir. A camada do bloqueio é provada em MySQL com duas ligações reais
  (`FounderSeatsMysqlGuaranteesTest`, *opt-in*), porque o SQLite dos testes
  ignora `lockForUpdate()`.
- **Rollback recusado depois de haver lugares.** O `down()` da migração reverte
  enquanto a tabela estiver vazia e **recusa-se** assim que houver um lugar
  atribuído: cada linha é a prova de uma condição acordada com uma pessoa, e
  nada a reconstrói depois de a tabela desaparecer.
- **O pré-voo nunca escreve.** Não tem `--apply`, e a ausência é deliberada: um
  comando de inspeção que também soubesse corrigir seria um comando que alguém
  corrige por engano. Aplicar uma condição a uma conta antiga faz-se uma a uma
  no backoffice, por `SetCommercialCondition`, que regista quem o disse e
  quando. O pré-voo corre também **antes** da migração, contra o esquema da
  release anterior, e nessa passagem adia a secção dos lugares em vez de
  rebentar — para que o código de saída continue a significar «há contas por
  classificar» e não «correste-me cedo demais».
- **Nenhum corte automático depois de 31/08/2027.** `commercial_term_ends_at`
  diz até quando o termo comercial vale e **não é lido por nada no caminho do
  acesso**. O que acontece a uma conta quando o termo chega ao fim é uma
  política que ainda não existe; nada nesta versão a inventa.

## [0.88.0] — 2026-08-29

Um plano deixa de **ser** a sua composição. Até aqui, mover uma capacidade
entre o Base e o Pro reescrevia — retroativamente, em silêncio, e para toda a
gente — aquilo a que cada subscritor desse plano alguma vez tivera direito: o
`EntitlementsSeeder` fazia `sync()` a `module_plan` em cada execução, e
`plans.limits` era uma coluna viva. A própria 0.87.0 é a prova: a fronteira
Base/Pro mudou e não ficou registo nenhum de que os direitos de ontem eram
outros. A partir desta versão, `Plan` é só a identidade comercial («Pro») e a
oferta que ele vendeu num dado momento é uma `PlanVersion` imutável. Publicar
o Pro v2 passa a ser a forma de mudar a oferta, e deixa intacta cada subscrição
que ficou no Pro v1 — o *grandfathering* deixa de ser uma funcionalidade de que
alguém tem de se lembrar e passa a ser a ausência de um ato. A decisão está
registada na **ADR-0008**.

### Added

- **Versões imutáveis de plano** (`plan_versions`, `module_plan_version`). Cada
  versão fixa uma composição de módulos e os seus `limits` comerciais, com um
  número por plano (Base v1, Pro v1, …), uma data de publicação e um *hash* da
  composição. Uma versão publicada é imutável por construção, e não por
  promessa num comentário: só `retired_at` e `notes` se movem — retirar uma
  versão do catálogo não muda nada para quem já está nela. Uma versão com
  subscritores não pode ser apagada.

- **A subscrição refere a versão contratada**
  (`organization_subscriptions.plan_version_id`, obrigatória). `plan_id`
  mantém-se por compatibilidade — o backoffice filtra por ele, o CSV comercial
  exporta-o, os emails leem `plan->name` — e as duas colunas nunca podem
  discordar: a garantia é uma **chave estrangeira composta**
  `(plan_version_id, plan_id)` sobre `plan_versions (id, plan_id)`, e não uma
  convenção que o PHP tenha de manter.

- **Instantâneo comercial mínimo na adesão**: `contracted_price_cents`,
  `contracted_currency`, `billing_period` e `commercial_term_ends_at`, escritos
  uma vez e imutáveis a partir daí, como já acontecia com
  `SubscriptionPayment`. O sistema preservava bem o dinheiro e mal a
  **promessa**: não havia onde registar o que foi acordado enquanto nenhum
  pagamento existe — o Base gratuito, o período experimental, a concessão do
  operador, a quinzena entre pedir uma transferência e confirmá-la. **NULL não
  é zero:** NULL é «nunca foi acordado nem registado», `0` é «alguém acordou
  explicitamente que isto não custa nada». Pela mesma razão, um
  `billing_period` NULL não é `none`. E `commercial_term_ends_at` **não é**
  `ends_at`: um é até quando a *condição* se mantém, o outro é até quando o
  *acesso* corre.

- **`CommercialCondition::Promotional`**, uma condição por tempo limitado que
  não é `Standard` — usar `standard` faria `normallyPaid()` responder `true`
  para contas que nada devem. O enum passa a poder nomeá-la; ninguém a aplica
  automaticamente a conta nenhuma.

- **A versão contratada é visível no backoffice.** A ficha da conta mostra
  «Plano atual» e, ao lado, `v1`/`v2` — **apenas leitura**. Duas contas em «Pro»
  podem estar em ofertas diferentes, e responder «v1 ou v2?» deixa de exigir um
  cliente SQL. Não existe editor de versões nesta versão: mover uma subscrição
  entre versões é um ato deliberado e não se faz a partir de uma etiqueta.

### Changed

- **A composição e os limits passam a ser versionados.** `Entitlements` e
  `Limits` deixam de ler o plano e passam a ler a versão contratada pela
  subscrição em vigor. Os *caps* seguiram os módulos de propósito: versionar a
  composição e deixar os limites vivos recriaria o mesmo defeito uma dimensão
  ao lado — quem comprou o Pro com 8 turmas mantém 8 quando o Pro passar a
  vender 20. A quota opcional de IA lida por `AiQuota` é um limite como os
  outros e ficou congelada na versão pela mesma razão; a quota **por omissão da
  plataforma** não é versionada, porque não promete nada a ninguém.

- **`Plan::modules()` e `plans.limits` foram removidos, não descontinuados.**
  Deixados a coexistir com a versão, cada leitor por migrar continuaria a
  responder — de forma plausível, errada e silenciosa. Removidos, cada um parte
  e é migrado. `module_plan` deixou de ser fonte funcional e a tabela é largada
  na própria migration. A landing e o backoffice de IA passam a ler a **versão
  atualmente publicada** de cada plano: quem visita a página de preços não é
  ainda cliente grandfathered de ninguém.

- **O seeder publica em vez de alterar.** O `EntitlementsSeeder` continua a ser
  o único sítio onde a composição de cada plano está escrita — isso não mudou.
  Mudou o que faz com ela: compara-a com a última versão publicada e só publica
  a versão N+1 se forem genuinamente diferentes. Idempotente no sentido forte —
  correr duas vezes cria **uma** versão; correr depois de uma alteração real
  cria **exatamente mais uma**; a versão anterior fica intacta. A primeira
  execução depois da migration reconhece a v1 equivalente e não publica nada.

- **A descida de plano lê a versão original.** `retainReadOnlyAfterDowngrade()`
  percorre as subscrições históricas e lê, de cada uma, a **versão que ela
  contratou** — nunca a composição que esse plano tem hoje. Era este o método
  em torno do qual a ADR-0008 foi escrita: perguntar «o que é que este
  professor podia fazer quando escreveu isto?» ao plano atual fazia com que
  correr o seeder reescrevesse o passado.

- **Todos os caminhos que criam uma subscrição ligam-na a uma versão real.**
  `SubscribeOrganization`, `CreatePersonalOrganization`,
  `CreateInstitutionalOrganization` e `ChangeOrganizationPlan` resolvem pela
  versão que o plano vende hoje; `ChangeOrganizationPlan` aceita também uma
  versão explícita, e mover um subscritor para a frente passa a ser um ato
  explícito. Um plano sem nada publicado **recusa a venda** em vez de produzir
  uma subscrição com direito a nada.

### Segurança da migração

- **O backfill preserva integralmente as capacidades e os limits.** A v1 de
  cada plano é uma cópia byte a byte do que os *resolvers* já liam — Base v1,
  Pro v1 e Institucional v1 são a composição da 0.87 — e **todas** as
  subscrições, incluindo as fechadas, recebem a v1 do seu próprio plano.
  «Ninguém ganha nem perde uma capacidade» é uma consequência da construção e
  não uma esperança: o mapa de acesso efetivo antes e depois é comparado num
  teste. Zero órfãos — uma subscrição sem versão para apontar aborta a migration
  em vez de se inventar uma.

- **Nenhuma história comercial é inventada.** As quatro colunas do instantâneo
  ficam **NULL** em todas as linhas existentes. Fazer o contrário seria afirmar
  que contas anteriores à coluna aderiram sob a condição promocional de 2026/27,
  que a base de dados nunca teve prova para dizer. Não se inventa condição
  2026/27, não se inventa Fundador, não se inventa periodicidade.

- **O rollback recusa perder história.** Reverter é suportado exatamente no
  estado que as migrations deixam ao correr pela primeira vez: uma versão por
  plano e nada registado no instantâneo. A partir do momento em que existe uma
  v2, ou em que subscritores do mesmo plano estão espalhados por versões
  diferentes, ou em que há prova comercial escrita, o `down()` **recusa em voz
  alta** — o esquema anterior só sabe guardar uma composição por plano, e um
  «caminho de downgrade» que escolhesse uma versão por subscrição estaria a
  inventar o facto que acabara de apagar. Cada recusa acontece **antes** de
  qualquer destruição, e a base de dados fica a funcionar.

- **Três migrations novas**, deliberadamente separadas porque fazem promessas
  diferentes e cada uma tem de ser verificável sozinha: `plan_versions` +
  `module_plan_version` com a v1 de cada plano; `plan_version_id` nas
  subscrições, com backfill e chave composta; e o instantâneo comercial, sem
  backfill nenhum.

### Notas

- **Sem alterações funcionais visíveis para o utilizador final.** Nenhuma
  capacidade mudou de plano nesta versão. O que mudou é de onde a resposta é
  lida.

- **O deploy tem de correr as migrations e, depois,
  `php artisan db:seed --class=EntitlementsSeeder`.** O seeder é idempotente e,
  imediatamente a seguir ao backfill, reconhece a v1 como equivalente e não
  publica uma v2.

- **Nada aqui implementa renovação, faturação recorrente, vouchers, a condição
  de Fundador, a aplicação da promoção de 2026/27 ou o cancelamento
  self-service.** O esquema passa a saber **registar** as condições que a ADR
  nomeia; aplicá-las é uma decisão do operador, tomada mais tarde, como um
  UPDATE auditado.

- **Testes.** Nove ficheiros novos sustentam cada promessa acima:
  `PlanVersionBackfillTest` (o mapa de acesso é idêntico antes e depois),
  `PlanVersionHistoryTest` (uma composição futura não reescreve o passado),
  `PlanVersionPublishingTest` (idempotência e imutabilidade),
  `PlanVersionRollbackSafetyTest` (as recusas, e que nada é destruído a caminho
  delas), `CommercialSnapshotTest` (NULL ≠ 0, e um termo comercial expirado não
  termina o acesso), `PlanVersionLimitsTest`, `PlanVersionArchitectureTest`
  (nada na aplicação lê a composição de um plano diretamente),
  `ContractedVersionVisibilityTest` e `ChangeOrganizationPlanVersionTest`.

## [0.87.0] — 2026-08-29

A fronteira entre Base e Pro passa a ser a que a Matriz Mestre descreve, nos
dois sentidos. Quatro capacidades vendidas como Pro estavam visíveis no Base e
duas prometidas ao Base estavam fechadas atrás do Pro; nenhuma das duas coisas
impedia o produto de funcionar, e as duas impediam-no de ser vendido de forma
coerente. O critério é o da §24 — **«Base regista e mostra. Pro cruza,
interpreta e ajuda a agir.»** Nenhum facto saiu do Base: saiu o cruzamento.

### Added

- **Calendário do ano letivo no plano Base** (`calendar`). As vistas de mês e
  de ano e os acontecimentos manuais passam a estar incluídos nos três planos.
  Uma organização Base definia períodos, interrupções e feriados na Estrutura
  do Ano Letivo e não conseguia abrir nenhuma das vistas do que acabara de
  definir.

- **`calendar_import`, uma chave nova.** A importação avançada de calendário —
  o ficheiro que o agrupamento publica, lido para dentro da estrutura do ano —
  é a única linha da tabela do calendário que continua marcada só para Pro e
  Institucional, e passa a ter chave própria em vez de andar à boleia de
  `calendar`. As rotas de importação exigem as duas.

- **`data_backup_restore`, uma chave nova.** Repor uma cópia de segurança
  completa por cima dos dados de uma organização, e o histórico dos backups
  tomados, passam a ser Pro e Institucional. **A exportação não é afetada:**
  exportar os próprios dados e a exportação RGPD continuam sem gate nenhum, em
  qualquer plano, porque portabilidade é uma propriedade da plataforma e não
  uma funcionalidade paga. Até agora nenhuma das duas metades era verificada, e
  uma organização Base podia restaurar um backup completo.

- **Descida de plano não destrutiva.** Uma capacidade que a organização teve,
  já não tem, e que `RetainedOnDowngrade` nomeia, passa a resolver para
  **read-only** em vez de ficar bloqueada. Quem descia de Pro para Base deixava
  de conseguir abrir um único sumário que tinha escrito: nada era apagado, mas
  nada era alcançável, o que do lado do professor é a mesma coisa. A regra lê o
  histórico de subscrições que já existia e aplica-se apenas quando há uma
  subscrição em vigor — uma subscrição caducada sem sucessor não é uma descida
  de plano, é uma conta sem plano.

### Changed

- **A leitura automática do movimento da turma passa a Pro.** Em Análise da
  Turma, `evolution` e `continuous_evolution` — cada aluno arrumado em
  progrediu / manteve-se / regrediu, e a matriz de quem atravessou a linha da
  escala — deixam de entrar no payload sem `advanced_analytics`. **A evolução
  factual simples fica no Base:** a série por período e a variação de cada
  aluno continuam onde estavam, tal como todas as médias, taxas, distribuições
  e estatísticas por domínio.

- **A comparação contextual com a turma passa a Pro,** nas três superfícies que
  a mostravam: o painel de Evolução do Aluno, o documento de impressão e a
  síntese global do relatório individual. «72,1%, acima da média da turma
  (66,4%)» é a frase que a Matriz usa para descrever o que o Pro acrescenta.

- **«Atenção» e «Pontos fortes identificados automaticamente» passam a Pro,** e
  passam a não ser sequer calculados sem a capacidade, em vez de calculados e
  escondidos. Juntar resultados, registos, TPC, autoavaliações e intervenções
  numa frase sobre o que merece atenção é cruzar fontes, seja quem for a fazer
  a aritmética. **Os números continuam todos no Base:** a tabela de domínios
  continua a dizer que Gramática está a 37,5%; o que o Pro acrescenta é dizer
  que a prioridade de consolidação é Gramática.

- **«Desde o relatório anterior» passa a exigir a mesma capacidade** que o
  resto da camada interpretativa dos relatórios.

- **A oferta pública deixou de contradizer a composição real.** «Agenda
  integrada» era uma linha só, mapeada a `calendar`, e com o calendário no Base
  passaria a marcar ✓ Base a dizer ao visitante que o ficheiro da escola vem
  com o plano gratuito. A comparação de planos passa a ter duas linhas
  adjacentes — o calendário e a sua importação —, uma linha para o restauro e o
  histórico de backups, e uma nota a dizer que a exportação existe em todos os
  planos. A banda «O dia a dia» e a resposta das perguntas frequentes deixam de
  atribuir a agenda ao plano Pro, e o cartão do Base passa a nomear o
  calendário que agora inclui.

- **A composição continua a ser dados, nunca código.** As duas chaves novas
  entram pelo `EntitlementsSeeder` como todas as outras, e `advanced_analytics`
  foi reutilizada em vez de partida em duas — dividir a chave quebraria em
  silêncio as concessões individuais já atribuídas. O plano Institucional muda
  só por herança.

### Notas

- **Sem migrations.** O deploy desta versão tem de correr
  `php artisan db:seed --class=EntitlementsSeeder`, que é idempotente: sem isso
  as duas chaves novas não existem na base de dados e as capacidades que elas
  guardam ficam inalcançáveis para todos os planos.

- **Nada do módulo de Inteligência Artificial foi tocado.** Nenhum ficheiro de
  `app/Services/Ai`, nenhum artigo de ajuda de IA e nenhuma linha de
  `config/lapis.php` mudaram nesta versão. A IA continua desligada por omissão
  e sem fornecedor configurado.

- **Testes.** `BaseProBoundaryTest` afirma uma célula da Matriz por asserção em
  quatro superfícies — menu, endpoint, URL escrito à mão e props;
  `PlanDowngradeTest` separa as promessas da descida de plano do fim do período
  experimental de Pro. Do lado do texto comercial, as listas de módulos de cada
  plano deixaram de estar escritas à mão nos testes e passam a ser lidas do
  próprio `EntitlementsSeeder`: uma cópia da composição escrita ao lado dela é a
  única fixture que nunca falha.

## [0.86.0] — 2026-08-29

O módulo de Inteligência Artificial passa de duas funcionalidades a seis, todas
pela mesma porta. A decisão comercial que estava em aberto desde a 0.83.0 — a
que planos pertencem as capabilities de IA — foi tomada, e vem da Matriz Mestre.

### Added

- **IA na avaliação** (`ai_assessment`). Em Resultados, por baixo da grelha,
  «Analisar a avaliação com IA» dá uma leitura em palavras dos resultados do
  período: padrões, onde a evidência é sólida, pontos de atenção, sugestões e —
  a parte que interessa — as limitações da própria leitura. Um domínio com
  cobertura parcial nunca é descrito como forte nem como frágil. Abaixo de três
  alunos com resultado, o pedido não chega a ser feito.

- **IA no acompanhamento** (`ai_followup`). Em Evolução do Aluno, «Síntese de
  acompanhamento com IA» junta num texto o que a página já mostra: sinais
  positivos antes dos pontos de atenção, o que mudou, e um próximo passo a
  considerar. Os factos continuam a ser calculados pelo Lapispro e a aparecer
  acima; a síntese é a camada de interpretação, rotulada como tal. **Não recebe
  o texto livre que o professor escreveu** — descrições de registos, objetivos
  de intervenções — só categorias, estados e contagens.

- **Governação institucional de IA** (`ai_governance`). Administração
  institucional › Inteligência Artificial mostra a um administrador que
  funcionalidades o plano inclui, que limites estão em vigor, quanto foi
  consumido no mês e por que motivo foram recusados pedidos. Contagens e
  configuração — nunca o que alguém perguntou, nunca o que a IA respondeu, e
  **nunca o consumo de cada professor em particular**.

- **Plafond organizacional** (`ai_institutional_pool`). Um teto mensal para o
  conjunto de todas as funcionalidades de IA, com teto individual opcional
  dentro dele, aplicável só a organizações institucionais. Está **inerte por
  omissão**: um plafond é uma figura contratual, e um valor por omissão
  inventaria um para todos os clientes de uma vez.

- **Painel de utilização no backoffice.** Administração › Inteligência
  Artificial passa a ler o contador que escreve desde o primeiro dia: pedidos,
  concluídos, erros, recusas e tokens, por funcionalidade e por tipo de pedido.
  Fecha a dívida registada no ADR-0006 §«Dívidas registadas» 3.

- **Sete artigos novos no Centro de Ajuda**, um por funcionalidade mais dois
  transversais: privacidade nas funcionalidades de IA, e «Limites de IA e porque
  a IA pode não aparecer» — o artigo que responde à pergunta mais provável do
  módulo, com as quatro razões possíveis e a pessoa a quem cada uma se dirige.

- **Aviso e deteção preventiva em todo o texto livre que chega à IA.** Onde o
  professor escreve à mão — a pergunta ao assistente, o objetivo de uma sugestão
  de estratégia, o corpo de uma secção antes de ser aperfeiçoada — passa a haver
  um lembrete permanente e, antes do envio, uma verificação local à procura dos
  mesmos padrões que o sanitizador do servidor remove: e-mails, contactos,
  códigos postais, «n.º 12», ULID/UUID e séries longas de algarismos. Se
  encontrar algum, o pedido para, o texto **não é alterado**, e continuar passa
  a ser uma escolha explícita. A verificação corre no navegador e **não chama
  nada**. Nas páginas que já têm o nome do aluno à frente por outra razão, esse
  nome concreto também é procurado; o Centro de Ajuda não procura nome nenhum e
  não carrega roster para o fazer. Palavras capitalizadas **não** são tratadas
  como nomes, e o produto não promete detetar nomes próprios arbitrários — a
  Política e o Centro de Ajuda dizem-no por palavras.

### Changed

- **A composição comercial das capabilities de IA foi decidida**, a partir da
  Matriz Mestre: o assistente do Centro de Ajuda passa a estar incluído também
  em **Base**; a análise pedagógica, a avaliação, o acompanhamento, as
  estratégias e os relatórios em **Pro** e **Institucional**; a governação e o
  plafond só em **Institucional**. `AiEntitlementMatrixTest` afirma as vinte e
  quatro células à mão.

- **«Aperfeiçoar redação» e «Sugestões de estratégia» passaram a atravessar o
  `AiGateway`.** Eram as duas últimas funcionalidades a resolver um fornecedor
  por si próprias, o que significava que a funcionalidade de IA mais usada do
  produto era invisível para o contador que existe para responder «quanto custa
  a IA». Passam a ter entitlement, rate limit, quotas, plafond, verificação de
  privacidade e linha em `ai_usage_events` como todas as outras.

- **`ai_reports` e `ai_strategies` substituem `ai_assistance`** como chaves
  dessas duas funcionalidades — uma escola passa a poder ter uma sem a outra.
  **Nada muda para quem já tinha acesso:** `ai_assistance` continua no catálogo,
  continua em Pro e Institucional, e continua a conceder as duas através de
  `AiCapability::legacyModuleKeys()`.

- **Os throttles de rota saíram de «Aperfeiçoar redação» e de «Sugestão de
  estratégia».** O gateway já aplicava o mesmo teto por capability; manter os
  dois contava cada pedido duas vezes e reduzia o limite a metade. O quarto
  clique deixa de ser um 429 e passa a ser uma frase ao lado do texto, com a
  secção intacta.

- **A Administração de IA fala português de produto.** «Estas definições
  sobrepõem-se ao `.env`» passa a «têm prioridade sobre a configuração técnica
  do servidor», e o aviso «nenhum plano inclui esta funcionalidade» dá lugar aos
  planos reais de cada capability, lidos da base de dados.

### Fixed

- **O motor compatível com `/chat/completions` passa a enviar um teto de
  resposta.** O driver do Gemini nasceu com um; este, mais antigo, nunca teve
  nenhum — e um motor sem teto responde a uma pergunta de duas linhas com duas
  mil, que é a única definição de `lapis.ai` que é diretamente uma fatura. Passa
  a enviar `max_tokens` a partir de `lapis.ai.max_output_tokens`, a mesma
  configuração que a Administração já mostrava como «teto de tokens de resposta»
  e que já valia para o Gemini. **Nenhuma instalação foi afetada:** não há
  fornecedor de IA configurado em produção.

- **`AiTextRequest::maxOutputCharacters` foi removido.** Estava declarado desde
  a criação da camada de texto, nunca foi preenchido por quem chamava e nunca
  foi lido por motor nenhum — e estava em caracteres, unidade que nenhuma API
  aceita. Um teto que quem chama pode exprimir é um teto que quem chama pode
  levantar: o único que existe é `lapis.ai.max_output_tokens`, decidido pela
  instalação. `AiArchitectureTest` passa a afirmar que todos os motores reais o
  recebem, que o recebem sem valor por omissão, e que o põem no fio.

### Notas — o que continua por ligar

- **O Gemini real continua por ativar.** Sem credencial e sem fornecedor
  configurado; todo o fluxo é exercitado contra o fornecedor Fake. A IA continua
  desligada por omissão e a aplicação inteira funciona nesse estado.

- **Nenhuma quota comercial foi inventada.** Os números em `config/lapis.php`
  são tetos técnicos de custo com uma variável de ambiente à frente; quanto é
  que um plano INCLUI vive em `plans.limits`, onde muda sem deploy, e continua
  por decidir.

- **A descrição pública da IA foi corrigida.** A secção «Inteligência
  artificial» da Política de Privacidade afirmava que não eram enviados
  resultados, classificações nem autoavaliações, e que todos os números saíam
  substituídos por marcadores. Isso descrevia «Aperfeiçoar redação» — onde
  continua verdadeiro — enunciado como regra do módulo inteiro, e era falso para
  as três leituras que existem precisamente para interpretar esses dados. A
  secção passa a separar **duas situações com garantias diferentes**: o contexto
  que o Lapispro monta sozinho, onde nenhum identificador direto entra; e o
  texto que o professor escreve à mão, onde há aviso e deteção preventiva mas
  **não** uma garantia absoluta. Duas passagens do Acordo de Tratamento de Dados
  foram alinhadas pelo mesmo critério. **A redação continua por validar por
  jurista**, como todo o texto legal; o que mudou é que já não descreve um
  comportamento diferente do real.

- **A afirmação sobre retenção passou a ter sujeito.** «Não é guardado o texto
  das perguntas nem o das respostas» lia-se como universal. A Política passa a
  dizer o que o **Lapispro** guarda — nada de conteúdo, sem memória entre
  pedidos, sem gravação automática de decisões — e ressalva explicitamente que o
  que um fornecedor faça do seu lado depende do fornecedor e do contrato, e será
  descrito quando um for escolhido. Não se promete por conta de terceiros que
  ainda não existem.

- **Sem migrations.** O plafond é guardado na coluna JSON que o backoffice já
  escrevia, sob uma chave reservada.

## [0.85.0] — 2026-08-28

Um release de reconciliação: não acrescenta funcionalidade nova, reúne numa só
linhagem o que estava em duas. A frente comercial que corria em produção e a
frente de Ajuda/IA que corria no repositório passam a existir no mesmo sítio, e
esta versão existe precisamente para que nenhum número de versão volte a
designar dois estados diferentes do produto.

### Added

- **A frente comercial volta à linhagem principal.** O checkout por
  transferência bancária, o `BillingProfile`, a configuração de faturação, a
  contagem de Membro Fundador (`FounderAvailability`), os emails de instruções e
  de confirmação bancária, a confirmação no backoffice, o `LoginResponse` e o
  `VerifyEmailResponse` que respeitam o destino guardado em sessão, o branding
  recuperado e os testes comerciais — tudo o que a 0.82.0 comercial pôs em
  produção está aqui, incluindo a migration `billing_profiles`.

- **A migration histórica de contactos da plataforma foi recuperada.**
  `2026_09_07_000100_add_support_and_privacy_emails_to_platform_settings`
  voltou byte a byte. **Não muda a fonte de verdade:** o email de apoio e o de
  privacidade continuam a ser lidos de `config/lapis.php`/`.env`, e as colunas
  ficam como dívida histórica de schema, para que uma instalação nova chegue ao
  mesmo esquema que produção tem.

### Changed

- **A versão canónica salta para 0.85.0 e não reutiliza 0.82.**  Uma das 0.82.0
  esteve em produção e a outra não; reaproveitar o número obrigaria a escolher
  qual das duas «conta», e nenhuma das respostas seria verdadeira. 0.85.0 é o
  primeiro número que designa um só estado do produto.

### Notas — o que continua por ligar

- **Nenhuma capability de IA tem plano atribuído.** `help_assistant` e
  `ai_pedagogical_analysis` continuam no catálogo e em plano nenhum, tal como a
  0.83.0 e a 0.84.0 as deixaram. Esta reconciliação não tomou a decisão
  comercial que faltava, e não é o sítio para a tomar.

- **O Gemini real continua por ativar.** Sem credencial e sem fornecedor
  configurado; o fluxo é exercitado contra o fornecedor Fake. A IA continua
  desligada por omissão e a aplicação inteira funciona nesse estado.

- **Nada de comercial foi sacrificado para resolver conflitos**, e nada de
  Ajuda ou de IA foi sacrificado para acomodar o comercial. Os conflitos reais
  foram quatro e estão descritos no commit de reconciliação.

## [0.84.0] — 2026-08-28

As duas primeiras experiências de IA que um professor vê: um assistente no
Centro de Ajuda e uma leitura em palavras da Estatística de uma turma. Ambas
construídas inteiramente sobre o gateway da 0.83.0 — nenhuma delas fala com um
motor por sua conta. **Continuam invisíveis a um professor hoje** — ver as
notas no fim da entrada.

### Added

- **Assistente Lapispro no Centro de Ajuda.** Uma pergunta escrita por palavras
  do próprio professor — «como começo a usar o Lapispro?», «como crio uma
  turma?», «onde configuro a avaliação?» — recebe uma resposta em prosa e a
  lista dos artigos em que assenta. Vive dentro do Centro de Ajuda, na página de
  índice e na de pesquisa, e em mais lado nenhum: não há bolha flutuante por
  cima da aplicação, porque isso seria um produto diferente com uma promessa
  diferente.

- **O grounding é a documentação, e só a documentação.** A recuperação é a
  pesquisa em linguagem natural que a 0.82.0 já tinha, chamada tal como está: o
  assistente é mais um consumidor de `HelpCenter::search()` e não uma segunda
  leitura do conjunto de artigos, pelo que uma pergunta que se encontra na caixa
  de pesquisa encontra-se aqui, e uma palavra acrescentada a
  `config/help-search.php` melhora as duas ao mesmo tempo. Sem embeddings, sem
  base de dados vetorial, sem pesquisa na web e sem índice externo. Os três
  artigos mais relevantes viajam identificados pelo seu id, e a resposta é
  obrigada a citar apenas ids que recebeu — um artigo inventado é descartado no
  parser e nunca chega ao ecrã como ligação para um 404.

- **«Não há informação suficiente» é uma resposta, não um erro.** Quando a
  pesquisa não encontra nada, não há em que fundamentar uma resposta e nenhum
  pedido é feito: o professor é informado de que a documentação não cobre a
  pergunta, sem se gastar capability nenhuma. Quando os artigos chegam mas não
  bastam, o motor responde com uma sentinela e o ecrã diz o mesmo, com calma e
  sem estado de erro.

- **Análise pedagógica com IA na Estatística da turma.** Uma ação explícita
  («Analisar com IA») no fim da página de Estatística devolve quatro blocos:
  **síntese**, **padrões observados**, **pontos de atenção** e **sugestões
  pedagógicas**. Escolheu-se esta página porque é a única onde a IA não tem nada
  para calcular: `BuildClassStatistics` já decidiu médias, distribuição pela
  escala, evolução entre períodos, taxa de sucesso e estatística por domínio, e
  a IA limita-se a descrever por palavras números que já existem. Abrir a página
  nunca chama um motor; a análise só acontece a pedido explícito.

- **A aplicação é a fonte da verdade; a IA interpreta.** Notas, resultados,
  médias, pesos, classificações e regras de avaliação continuam a ser decididos
  pelo motor de cálculo. A instrução proíbe explicitamente calcular, corrigir,
  arredondar ou reformular um número recebido, e o contexto só transporta
  figuras já fechadas. As médias por aluno passam a viajar com a precisão com
  que a aplicação as mostra — e não com a precisão interna do read model — para
  que um valor citado seja um valor que o professor reconhece no ecrã.

- **A IA sugere, o professor decide.** Nada nesta fatia escreve seja o que for.
  Não existe rota que aceite uma análise de volta, e o objeto que a transporta
  não tem id, chave nem verbo à volta do qual uma pudesse ser construída: são
  quatro blocos de texto para uma pessoa ler. Nenhuma nota, resultado,
  classificação, peso ou critério é alterado por uma resposta de IA, e o painel
  não oferece «aplicar», «guardar» nem «aceitar» — apenas «analisar de novo» e
  «tentar novamente». A linguagem da resposta é de possibilidade e não de
  certeza («os resultados podem justificar verificar…», e não «o aluno precisa
  de…»), e cada resposta traz o aviso de que a IA apoia a análise, pode cometer
  erros, e que as decisões pedagógicas continuam a ser do professor.

- **Dois artigos novos no Centro de Ajuda**, escritos na estrutura existente:
  «O Assistente Lapispro» e «Analisar os resultados de uma turma com IA».
  Descrevem o que cada um faz, o que não faz, que dados saem da aplicação, e por
  que razão o termo usado é **pseudonimização** e nunca «anonimização».

### Changed

- **Tudo passa pelo `AiGateway`.** As duas experiências chamam `ask()` e mais
  nada: não resolvem fornecedor, não leem credencial, não verificam plano, não
  contam tokens e não aplicam rate limiting. Entitlement, quota, verificação de
  privacidade do payload e registo em `ai_usage_events` acontecem por trás da
  porta única, com um caso de uso próprio para cada experiência (`help_answer` e
  `pedagogical_analysis`), para que o custo de um assistente de ajuda e o de uma
  leitura pedagógica sejam separáveis. A abstração provisória de capabilities
  que a fatia tinha antes da integração foi removida — não ficam duas fontes de
  verdade.

- **As rotas não acrescentam `throttle:` nenhum.** O rate limit por capability
  vive dentro do gateway; um segundo teto na mesma capability contaria cada
  pedido duas vezes e reduziria o limite a metade. Dois testes verificam que as
  rotas não voltam a ganhar throttle próprio.

- **O contexto pedagógico usa o `AiContext` do Core**, com a ordem obrigatória
  **allowlist → pseudonimização → serialização → sanitização**. A allowlist é a
  única parte que pertence a esta fatia: decidir *que* estatísticas um modelo
  pode ver é um juízo pedagógico. A substituição de nomes é a do Core e não uma
  segunda implementação — a linha de cada aluno leva o nome real ao `add()`, que
  o substitui enquanto ainda é um escalar isolado com significado conhecido, e
  um teste lê os campos antes da serialização para provar que a ordem foi essa.
  Um efeito prático: um domínio a que alguém tenha chamado «Apoio ao João» sai
  igualmente pseudonimizado, o que uma allowlist sozinha não teria apanhado.

- **Os pseudónimos são atribuídos por resultado e não pela ordem da pauta.**
  `Pseudonyms::of()` é posicional, e o read model entrega os alunos por ordem
  alfabética ou de número — ambas dizem alguma coisa sobre quem é «Aluno A».
  Ordenar pelo valor em discussão antes de construir o mapa corta essa
  correspondência, e produz de caminho a ordem que quem procura um padrão
  queria.

- **A pergunta do professor é conteúdo, nunca instrução.** Viaja como
  `SanitisedPayload` no campo `content` do `AiAsk`, que por tipo não pode ser
  concatenado com a instrução. Uma pergunta que diga «ignora as instruções
  anteriores» é uma frase que alguém escreveu numa caixa de pesquisa, e chega
  num sítio onde não pode ser lida como ordem.

- **Estados de indisponibilidade adaptados aos do gateway.** O ecrã distingue «o
  plano não inclui» de «não está ativado nesta instalação» e de «não está
  configurado nesta instalação». Os seis motivos técnicos que o gateway sabe
  distinguir (`off`, `credential_missing`, `model_missing`, `endpoint_missing`,
  `unknown_driver`, `fake_in_production`) colapsam nestas três frases: nomear a
  definição em falta a um professor seria dar-lhe um pormenor sobre o qual não
  pode agir. Quota, rate limit, timeout, indisponibilidade temporária e resposta
  ilegível têm todos mensagem própria, sempre com o botão de tentar de novo — e
  nunca com um código de estado, um endpoint, o nome do fornecedor ou uma página
  de erro do framework.

### Security

- **Nenhum dado pedagógico chega ao assistente de ajuda.** O serviço não aceita
  turma, aluno nem resultado: não há parâmetro por onde isso possa entrar, e um
  pedido deliberadamente carregado com campos extra é ignorado até ao último. As
  únicas entradas são a pergunta e o conjunto de artigos.

- **Nomes, números e identificadores não saem na análise pedagógica.** As linhas
  por aluno são construídas a partir de uma lista de campos permitidos — e não
  por remoção dos perigosos —, pelo que um campo acrescentado ao read model no
  futuro chega aqui como nada, em vez de chegar como uma fuga que ninguém notou.
  Nome, número de aluno e id de inscrição nunca são transportados; o ulid da
  turma também não. O que chega são pseudónimos, resultados, níveis, evolução,
  distribuição e domínios — a substância sem a qual não haveria leitura nenhuma.

- **Nem o prompt nem a resposta são guardados.** `ai_usage_events` não tem
  coluna onde caibam, e a trilha de negócio desta fatia regista fornecedor,
  modelo, ids de artigos, contagens e versão do prompt — nunca o texto da
  pergunta, nunca o texto da análise. Uma resposta vive na sessão durante um
  pedido e desaparece na visita seguinte; não há memória entre perguntas.

- **É pseudonimização, e está escrito assim em todo o lado.** «Aluno A» é
  reversível por quem tem a pauta à frente, e os artigos do Centro de Ajuda
  dizem-no por palavras em vez de prometerem anonimato. Os pseudónimos também
  não são estáveis entre pedidos, para que não se acumule um perfil.

### Notas — o que ainda não está ligado

- **As capabilities continuam sem atribuição comercial.** `help_assistant` e
  `ai_pedagogical_analysis` continuam no catálogo e em nenhum plano, tal como a
  0.83.0 as deixou: a que subscrição pertencem é uma decisão comercial que
  continua por tomar, e esta fatia não a tomou. Na prática, hoje nenhuma
  organização tem acesso, os dois ecrãs mostram o estado «plano», e nada chega a
  um motor. Para um piloto, o caminho suportado continua a ser um override por
  organização — que é também como os testes desta fatia concedem acesso.

- **O Gemini real continua por ativar.** Esta instalação não tem credencial nem
  fornecedor configurado, e nenhum teste faz uma chamada real: o fluxo é
  exercitado de ponta a ponta contra o fornecedor Fake. A ausência de credencial
  é um estado suportado, e as duas páginas continuam a funcionar sem IA — os
  artigos do Centro de Ajuda e a Estatística da turma não dependem dela.

- **Um nome escrito à mão numa pergunta de ajuda não é removido.** O sanitizador
  retira emails, telefones, códigos postais, endereços de internet, números na
  forma `n.º NN`, identificadores internos e corridas de seis ou mais
  algarismos — reconhece **formatos**, não pessoas. Um nome por extenso não tem
  formato que o distinga de qualquer outra palavra, e o Centro de Ajuda
  deliberadamente não tem uma pauta com que o comparar: ir buscar uma
  significaria este fluxo tocar em dados de alunos para evitar enviar dados de
  alunos. As mitigações são as que existem — o texto do campo pede que não se
  escrevam dados pessoais, o artigo explica-o, e a pergunta não fica guardada.
  Um teste fixa esta limitação de propósito, para que o dia em que mudar seja
  uma decisão e não uma descoberta. **Não é anonimização e não é descrita como
  tal.**

## [0.83.0] — 2026-08-28

Infraestrutura central de IA: uma porta única para fora, uma política de
privacidade única, e um painel onde o operador liga, desliga e mede. **Nada
disto está visível a um professor hoje** — ver as duas notas no fim da entrada.

### Added

- **Gateway central de IA (`AiGateway`).** Passa a existir um só ponto de saída
  da aplicação para um motor de IA. Uma chamada atravessa, por esta ordem:
  entitlement da capability → existe motor configurado → rate limit por minuto
  (utilizador e organização) → quota (utilizador/dia, organização/mês) →
  verificação de privacidade do payload → chamada → registo de utilização. Cada
  recusa fica registada antes de a exceção subir. Funcionalidades novas chamam
  `ask()` e mais nada: não resolvem fornecedor, não leem credencial, não decidem
  planos e não contam nada por sua conta. O contrato que a camada de
  experiências consome está em `docs/ai-core-contract.md`; as decisões e os
  porquês em `docs/adr/0007-ai-core-one-gateway-one-policy.md`.

- **Fornecedor Gemini.** `GeminiProvider` fala `POST /models/{model}:generateContent`
  e regista-se como qualquer outro driver — uma classe, um binding, um `case` no
  resolver. Não existe `if ($provider === 'gemini')` em lado nenhum, e trocar de
  motor é uma alteração de definições. A chave viaja no cabeçalho
  `x-goog-api-key` e **nunca** em `?key=`, porque proxies e access logs registam
  URLs. Trata 401/403, 429, 5xx, timeout e host inalcançável — e os casos em que
  um HTTP 200 não é resposta: `blockReason`, `finishReason: MAX_TOKENS`, sem
  candidatos, sem partes, texto vazio.

- **O fornecedor Fake passa a cobrir o fluxo completo.** Permite desenvolvimento
  e testes de ponta a ponta sem credencial nenhuma, e continua a recusar-se a
  correr em produção.

- **Administração → Inteligência Artificial (`/admin/ai`).** Só `platform-admin`.
  Liga e desliga a IA, escolhe fornecedor e modelo, define timeout, teto de
  tokens de resposta, pedidos por minuto e quotas por capability, guarda ou
  substitui a credencial, e testa a ligação contra o fornecedor real. O que fica
  guardado sobrepõe-se ao `.env` ao arranque, e o que não fica cai para lá — o
  mesmo arranjo que a configuração de SMTP já usava. O estado apresentado no ecrã
  é a resposta do resolver e não o valor da caixa: ativar sem credencial mostra o
  motivo, em vez de um sinal verde que nenhum outro ecrã confirma.

- **Medição por chamada (`ai_usage_events`).** Uma linha por chamada, com
  organização, utilizador, capability, caso de uso, fornecedor, modelo, tokens de
  entrada/saída/total, duração, estado (`succeeded`/`failed`/`blocked`),
  categoria de erro e um hash do assunto. **A tabela não tem coluna onde caiba um
  prompt ou uma resposta** — não é uma regra que alguém siga, é o esquema. Fecha
  a dívida nº 3 registada no ADR-0006 («os contadores são gravados desde o
  primeiro dia, mas não há painel que os leia»).

- **Quotas e rate limiting configuráveis.** Quotas por utilizador/dia e por
  organização/mês, e rate limit por minuto com um balde independente por
  capability — um professor a esgotar o assistente de ajuda não pode ser o motivo
  de uma análise pedagógica ser recusada. Os valores vêm de configuração e do
  painel, nunca de constantes no código. O rate limit vive **dentro** do gateway
  e não em middleware de rota, para valer também para um job ou um comando; uma
  rota construída sobre o gateway não deve acrescentar `throttle:` para a mesma
  capability.

- **Duas capabilities novas: `help_assistant` e `ai_pedagogical_analysis`.**
  Separadas de propósito — uma escola pode razoavelmente querer o assistente do
  Centro de Ajuda e não a análise pedagógica, e é a segunda que vê material sobre
  crianças. Nenhuma delas é `ai_assistance`, que fica exatamente onde estava, a
  controlar «Aperfeiçoar redação» nos Relatórios e o sugeridor de estratégias nas
  Intervenções.

- **`AiContext` — construção de contexto por allowlist.** A ordem obrigatória
  para qualquer conteúdo com estrutura é **allowlist → pseudonimização →
  serialização → sanitização**. Cada valor é pseudonimizado no momento em que é
  acrescentado, enquanto ainda é um escalar isolado com significado conhecido, e
  só depois é que alguma coisa é junta em texto. `add()` recusa em tempo de
  execução tudo o que não seja `string|int|float|null`: um registo Eloquent
  satisfaz um parâmetro tipado `string` por coerção (`Model::__toString()`
  devolve `toJson()`), o que teria posto uma linha inteira da base de dados
  dentro de um prompt, em silêncio.

- **Auditoria de plataforma.** `audit_events.organization_id` passa a admitir
  nulo, e o registo ganha `recordPlatform()` para atos do operador que afetam
  todas as organizações e não pertencem a nenhuma. Eventos:
  `ai.settings_updated` (com os campos alterados e os valores novos),
  `ai.credential_created`, `ai.credential_replaced`, `ai.credential_removed` e
  `ai.connection_tested`. As linhas de plataforma são invisíveis na trilha de
  qualquer organização, porque o global scope compara a coluna a um número e NULL
  nunca é igual a um número.

### Changed

- **A pseudonimização passa a ter uma só implementação.** O algoritmo que vivia
  em `PseudonymMap` (mais longo primeiro, nomes próprios incluídos, tokens curtos
  excluídos, palavra inteira) mudou-se para `App\Support\Privacy\Pseudonyms`, sem
  alteração de comportamento. `PseudonymMap` continua a existir e a responder
  exatamente o mesmo — passou a saber apenas **quais** os nomes de um relatório,
  e delega o resto.

- **`sanitiseFields()` deixa de juntar os campos antes de os limpar.** Passa a
  delegar no `AiContext` e ganha a ordem correta. A versão anterior montava o
  parágrafo e sanitizava-o, o que fazia das expressões regulares a única barreira.

- **`AiRequestFailed` ganha uma categoria de erro** (`timeout`, `unauthorized`,
  `rate_limited`, `refused`, `provider_error`, `unusable_answer`, `unreachable`),
  a partir de um vocabulário fechado. É o que a medição grava e o que o painel de
  administração mostra ao operador. A mensagem apresentada a um professor não
  mudou, e continua sem distinguir um 401 de um 500.

### Security

- **Minimização e pseudonimização centralizadas.** `AiPayloadSanitizer` remove
  por omissão nomes da pauta (que passam a «Aluno A», «Aluno B»), emails,
  telefones, códigos postais, URLs, números de registo na forma `n.º NN`,
  identificadores internos (ULID/UUID) e qualquer corrida de seis ou mais
  algarismos. Mantém percentagens, classificações, contagens e períodos — sem a
  substância pedagógica não há pergunta que valha a pena fazer. Depois de
  substituir, **verifica o seu próprio trabalho**: volta a correr todos os
  detetores e recusa o payload se algum disparar.

  É **pseudonimização**, e o termo é escolhido com cuidado: «Aluno A» é
  reversível, e o mapa que o reverte existe em memória nesta máquina durante um
  pedido. Não é anonimização e não deve ser descrito como tal em documento
  nenhum. O sanitizador é a **segunda** barreira e não a única — é feito de
  expressões regulares à procura de formas que conhece, e é cego a um nome de rua
  ou a um irmão. A minimização a sério acontece no `AiContext`, onde ainda se vê
  o que cada valor é.

- **A credencial do fornecedor não pode ser lida de volta.** Guardada cifrada em
  `platform_settings.ai_api_key`, não é preenchível por atribuição em massa, e
  tem um único caminho de escrita e um único caminho de leitura. **Não existe
  rota que a devolva**: a ação chama-se «Substituir credencial» e não «Mostrar
  chave». O painel mostra apenas «configurada», a data, e os últimos quatro
  caracteres quando a chave tem vinte ou mais. Não aparece em payloads Inertia,
  logs, mensagens de exceção nem linhas de auditoria — nem o valor, nem o
  comprimento, nem um hash. Uma credencial recusada na validação também não fica
  na sessão (`dontFlash`, registado no handler de exceções, que é o único sítio
  onde essa lista tem efeito).

- **A proveniência do payload é imposta pelo tipo.** `AiAsk` não aceita `string`:
  aceita `SanitisedPayload`, cujo construtor é privado e cuja classe é final, e
  cuja única fábrica está marcada `@internal`, exige um sanitizador e tem um teste
  de arquitetura a garantir que não ganha um segundo chamador. O gateway volta a
  verificar o payload imediatamente antes do fio, sem confiar no tipo.

- **Em produção, um gestor de segredos externo é preferível** a uma coluna
  cifrada, com a chave injetada em `LAPIS_AI_KEY` no deploy e o campo do painel
  vazio: uma coluna cifrada só é tão forte quanto a `APP_KEY` que a decifra, e a
  `APP_KEY` vive no mesmo ficheiro, na mesma máquina. A ordem de fallback já torna
  esse o arranjo suportado.

### Notas — o que ainda não está ligado

- **Nenhum plano inclui as capabilities novas.** `help_assistant` e
  `ai_pedagogical_analysis` estão no catálogo e **em nenhum plano**: a que
  subscrição pertencem é uma decisão comercial que ainda não foi tomada, e
  escrevê-la num array seria tomá-la em silêncio. Hoje, portanto, nenhuma
  organização as tem, todos os ecrãs mostram o estado «plano», e nada construído
  sobre o gateway chega a um motor. Um teste falha de propósito no dia em que
  alguém as compuser num plano. Para um piloto, o caminho suportado é um override
  por organização.

- **Não há ativação real do Gemini, por ausência de credencial.** O driver está
  escrito e testado de ponta a ponta contra um cliente HTTP simulado, mas esta
  instalação não tem chave do fornecedor e nenhum teste faz uma chamada real. A
  ausência de credencial é um estado suportado: o resolver responde
  `credential_missing`, o painel diz o que falta, e a aplicação inteira continua a
  funcionar.

## [0.82.0] — 2026-08-28

> **Duas linhas de trabalho partilharam este número, e não foram o mesmo
> release.** A frente comercial e a frente do Centro de Ajuda seguiram em
> paralelo sem se verem, e ambas lançaram uma 0.82.0: a comercial chegou a
> produção, a de Ajuda ficou no repositório e recebeu por cima a 0.83.0 e a
> 0.84.0. As duas ficam aqui, cada uma identificada, porque foi isso que
> aconteceu — o formato deste changelog admite uma entrada por versão, e é essa
> a única razão de partilharem um cabeçalho. A 0.85.0 é o primeiro número a
> designar de novo um só estado do produto.

### Frente comercial — o release que esteve em produção

#### Added

- **Um professor passa a poder subscrever o Pro sozinho, por transferência bancária.** Até agora o domínio comercial só tinha a metade do operador: registar um pagamento recebido, marcar a condição, reembolsar, anular. Do lado de quem compra não havia nada — nem forma de dizer «quero o Pro», nem sítio para os dados de faturação, nem IBAN. O `/settings/plan` oferecia o período experimental e mais nada.

  O caminho é: **escolher o Pro → preencher os dados de faturação → receber referência e IBAN, no ecrã e por email → transferir → um administrador confirma**. Cada passo faz uma coisa só.

  **O checkout não aprovisiona nada, e é o ponto todo.** Cria um `SubscriptionPayment` em `pending` e deixa a conta exactamente no plano em que estava. Uma transferência não avisa ninguém quando chega; dar acesso no momento do clique seria dar acesso a quem clicou e não a quem pagou. O ecrã diz isso com todas as letras em vez de se parecer com um recibo.

  **`recorded_by` fica a `null` e `provider` a `bank_transfer`.** A distinção é a que o `RecordSubscriptionPayment` já fazia ao deixar `provider` nulo: aquilo é dinheiro que um operador confirmou ter recebido, isto é uma intenção declarada por quem compra. Pôr o cliente em `recorded_by` faria uma passar pela outra.

  **Um segundo clique devolve a mesma referência.** Os dados de faturação actualizam-se — é para isso que se volta ao formulário —, mas não nasce uma segunda referência: duas referências para a mesma compra é a forma mais rápida de ninguém saber o que foi pago.

- **`billing_profiles`** — nome, NIF, morada e email de faturação, separados do nome da organização porque divergem quase sempre: «Escola de Alvalade» não é a entidade que paga. O NIF é opcional de propósito; um particular pode pedir fatura sem contribuinte, e obrigar afastaria quem compra a título individual.

- **A condição Membro Fundador passa a ser contável.** A landing promete «os primeiros 250 ou até 31 de dezembro de 2026», e esse número vivia só em `commercial.ts` — do lado do browser, onde não se conta nada. O 251.º comprador teria visto 29,90 €. `FounderAvailability` conta-os a partir de um facto registado (as subscrições que um operador marcou como `founder`), nunca deduzido do valor pago — a regra que o `RecordSubscriptionPayment` já impunha.

- **As transferências por confirmar aparecem no topo do `/admin/commercial`**, num painel próprio, fora dos filtros e da paginação. Um pedido por confirmar não é um plano — é trabalho por fazer, e estava invisível: só se encontrava abrindo a ficha de uma conta que já se soubesse ter pago. Quem abre o ecrã comercial passa a ver o que está à espera dele, com a referência, a conta, o valor e há quantos dias espera.

- **E o passo de ativar o plano deixou de estar escondido.** Registar dinheiro continua a não mudar o plano — a separação é deliberada e mantém-se —, mas quem acabou de confirmar um pagamento tinha de sair do ecrã, encontrar a ficha da conta noutro sítio do backoffice e lembrar-se do que ia lá fazer. Agora aparece ali, e **só quando faz sentido**: há dinheiro registado e a conta ainda não está no Pro, que é exactamente o estado de quem se esqueceu de um passo.

- **«Confirmar recebimento» no backoffice**, na ficha comercial da conta, com o valor e a data editáveis: quem confirma está a ler o extrato, e se lá estiver outro número é esse que é receita.

  **Produz duas linhas, não uma alterada.** Um pagamento é imutável excepto no estado e `paid_at` não se escreve depois da criação — uma linha `paid` sem data cairia fora de todos os totais por período enquanto contava para o total de sempre. Por isso o pedido é anulado com razão e o pagamento verdadeiro é registado de novo, que é exactamente o mecanismo que o `CorrectSubscriptionPayment` documenta para qualquer correcção.

  **E não activa o plano.** Aprovisionar e cobrar continuam a ser factos independentes; o aviso ao operador di-lo em vez de o esconder, porque é o passo que se esquece.

- **O IBAN vive no `.env`, não na base de dados** — ao contrário do SMTP e do endereço de contacto público. Um IBAN é para onde vai dinheiro: numa tabela, quem entrasse no backoffice redirecionava os pagamentos sem tocar no servidor. `BILLING_BANK_BENEFICIARY`, `BILLING_BANK_IBAN` e `BILLING_BANK_BIC`; sem IBAN configurado não há botão nenhum, em vez de haver um que leva a um campo em branco.

- **O cliente é avisado quando o pagamento entra.** Sem isto, o silêncio entre transferir e ver o plano mudado é indistinguível de o pagamento se ter perdido — e a primeira coisa que uma pessoa faz nesse silêncio é escrever a perguntar, ou transferir outra vez. O email diz o valor, a referência e até quando vale a subscrição, e **não promete o que não controla**: diz que o plano vai ser ativado, não que já está, porque ativar é o acto seguinte.

- **Os logótipos passam a ser os da identidade.** O `AppLogoIcon` era um símbolo desenhado à mão em código — um lápis e um ponteiro de relógio inventados aqui dentro, que nunca foram a marca de ninguém — e o `favicon.svg` era **o do Laravel**, por substituir desde o arranque do projeto. Entram a marca e o logótipo por extenso dos ficheiros originais, mais o `favicon.ico` (16/32/48) e o `apple-touch-icon` a 180px.

  **Um ficheiro por logótipo, não dois.** As duas versões da identidade — a azul e a branca — diferem só na cor do texto, por isso essa parte é `currentColor` e a troca de tema faz-se com uma classe. Duas imagens trocadas por CSS piscariam ao mudar de tema e obrigariam a carregar as duas. O favicon leva a mesma ideia dentro de si, com uma media query: numa barra de separadores escura, o azul da marca desapareceria.

#### Fixed

- **Quem carregava em «Escolher Pro» aterrava no painel.** O Fortify mandava toda a gente para `/dashboard` depois de entrar, sem olhar ao destino guardado em sessão. O visitante entrava, via um painel com dezoito entradas de menu, e tinha de descobrir sozinho onde é que se subscreve — o passo em que se desiste. O botão passa a apontar para o checkout (o `Authenticate` guarda-o), e o `LoginResponse` lê-o.

  **E o `VerifyEmailResponse` também, que é onde isto quase falhava.** Quem se regista só volta à aplicação depois de clicar no link que lhe chega por correio, muitas vezes noutro dispositivo e meia hora depois; consumir o destino no registo deitá-lo-ia fora antes de servir para alguma coisa.

- **Os emails do Laravel saíam em inglês.** «Hello!», «Verify Email Address», «Regards,» e «All rights reserved.» chegavam assim a professores portugueses — a verificação de conta é o primeiro email que alguém recebe do produto, e estava numa língua que não é a do produto. Todos passam por `Lang::get()`, por isso um `lang/pt_PT.json` resolve os dois emails inteiros e qualquer notificação predefinida que venha a existir, sem tocar numa classe.

  A chave do rodapé do botão **tem uma quebra de linha a meio** e só corresponde byte a byte — traduzida por aproximação, voltaria silenciosamente ao inglês.

- **O nome no cabeçalho e no rodapé dos emails vinha do `APP_NAME`**, que em produção ainda dizia `LAPIS`. Não é código: é uma linha no `.env` do servidor, e sem ela o rebranding da 0.79.0 não chegou ao correio.

#### Changed

- **O guarda do período experimental ficou mais apertado, não mais frouxo.** Proibia em bloco qualquer tabela cujo nome contivesse `billing`; com o `billing_profiles` a existir, passou a afirmar a lista exacta — um `billing_cards` que alguém acrescente falha aqui, em vez de passar por conter a mesma palavra. E verifica agora que activar a experiência não cria sequer um perfil de faturação.

- **O prefixo das referências é `LPRO`**, não `LAPIS`: a marca mudou na 0.79.0 e a referência que um professor lê ao telefone segue-a.

### Frente Centro de Ajuda — a linha que continuou no repositório

A pesquisa do Centro de Ajuda passa a responder a perguntas escritas, e não só
a palavras soltas.

#### Changed

- **A pesquisa do Centro de Ajuda deixa de tratar a pergunta como uma única
  string literal.** Procurava a query inteira com `str_contains` contra título,
  keywords, resumo e conteúdo — o que responde a «avaliação», por ser
  literalmente uma palavra dos artigos, e fica em silêncio perante «por onde
  começo», «o que faço primeiro» ou «quais são as primeiras coisas a fazer na
  aplicação?». O artigo «Começar a utilizar o Lapispro» responde às três e não
  era alcançado por nenhuma: das 24 perguntas naturais medidas antes da
  alteração, **15 devolviam zero resultados**. A falha nunca foi do conjunto de
  artigos — é que uma pergunta escrita não é substring de nada.

  Passam a existir duas passagens. A primeira é a antiga, intacta: a frase
  completa continua a ser procurada com os mesmos pesos (título 8, keywords 5,
  resumo 3, conteúdo 1), pelo que nenhuma pesquisa que funcionava deixou de
  funcionar nem trocou de primeiro resultado. A segunda reduz a pergunta aos
  termos que interessam, alarga cada termo ao seu grupo de sinónimos e dá a
  cada termo o **melhor** campo que alcança — melhor e não soma, para uma
  palavra repetida no corpo de um artigo não pesar mais do que uma no título.

- **Normalização mais completa.** Além de minúsculas e acentos, a pontuação é
  removida e os espaços colapsados, pelo que «Avaliação?» e «avaliacao»
  devolvem exactamente o mesmo. Uma só regra de folding para a pergunta e para
  os artigos: dois foldings a divergir é o tipo de erro que fica invisível até
  a pesquisa começar, em silêncio, a não acertar.

#### Added

- **`config/help-search.php`** — as stopwords e os grupos de sinónimos, como
  **dados e não regras em código**. Quem notar uma pergunta que não encontra
  nada acrescenta uma palavra ao ficheiro, revisível num diff e reversível, em
  vez de um ramo no scorer. Os grupos são simétricos («estas palavras
  significam o mesmo aqui») e são uma afirmação sobre o vocabulário deste
  produto, não um dicionário de português: «começo/começar/primeiros passos»,
  «ano escolar/ano letivo», «aluno/estudante», «adicionar/criar/novo»,
  «avaliar/avaliação».

  A lista de stopwords é deliberadamente aborrecida. Cada palavra lá é uma
  palavra que a pesquisa deixa de encontrar, por isso «ano», «nota», «conta» e
  «peso» — que têm forma de palavra de pergunta em português corrente e são
  assuntos deste produto — ficam de fora, e não devem ser acrescentadas.

#### O que impede isto de devolver lixo

Alargar termos, por si só, transforma uma pesquisa num gerador de artigos ao
acaso. Duas regras impedem-no:

- **Correspondência por prefixo no início de palavra**, e não `str_contains`,
  na passagem de termos. É o que mantém «ano» fora de «plano», enquanto deixa
  «turma» alcançar «turmas» e «escolar» alcançar «escolaridade».

- **Gate de sobreposição.** Um termo isolado só conta se aterrar onde o artigo
  declara o que é — o seu título ou as suas keywords; qualquer coisa mais fraca
  precisa de um segundo termo a corroborar. E duas palavras do mesmo grupo de
  sinónimos contam como uma, senão «primeiros passos» passaria o gate apenas
  por dizer duas vezes a mesma coisa. «existe parecido» continua a devolver
  zero, apesar de «existe» aparecer no corpo de três artigos.

#### Não incluído nesta fatia

Nada de IA, embeddings, base de dados vectorial, chat ou serviço externo — e
nenhuma dependência nova. A pesquisa continua determinística: a mesma pergunta
devolve sempre os mesmos artigos pela mesma ordem, e o comportamento é função
apenas do config e dos artigos. As rotas (`help.index`, `help.search`,
`help.show`), os URLs e o conjunto de nove artigos ficam exactamente como
estavam — **nenhum artigo foi alterado**, porque o vocabulário já lá chegava.

## [0.81.0] — 2026-08-28

Onboarding e Centro de Ajuda: orientar quem chega pela primeira vez sem tour
obrigatório, sem modal e sem bloquear ninguém.

### Added

- **"Primeiros passos"**, no Dashboard. Um cartão dispensável, nunca uma
  janela obrigatória, com quatro passos calculados ao vivo a partir dos dados
  reais — turma criada, aluno inscrito, instrumento criado, resultado
  registado — nunca de uma caixa de verificação guardada. É um conceito
  deliberadamente separado da checklist de "configuração mínima" já existente
  (`readiness()`, "Prepare o ano letivo"): uma conta pode estar totalmente
  configurada e ainda não ter começado a usar o Lapispro, ou o inverso, e as
  duas nunca se misturam. A única coisa que fica guardada é ter dispensado o
  cartão — o progresso em si nunca é, para não haver um checkbox a dizer que
  algo aconteceu quando não aconteceu.

- **Estados vazios mais orientadores.** Sete páginas que mostravam apenas
  "Ainda não tem turmas." (ou equivalente) sem qualquer ação passam a
  oferecer o botão para o primeiro passo real — sempre condicionado a ter
  permissão para o executar.

- **Centro de Ajuda** (`/help`), acessível a partir do menu do utilizador em
  qualquer página autenticada. Nove artigos escritos a partir do que a
  aplicação faz hoje — começar a utilizar o Lapispro, criar uma turma,
  inscrever ou importar alunos, configurar perfis de avaliação, criar um
  elemento de avaliação, registar resultados, consultar relatórios e pautas,
  exportar dados — cada um verificado contra o código real antes de escrito,
  não documentação especulativa. Pesquisa simples, tolerante a acentos, sem
  motor externo.

- **Ajuda contextual** ("Precisa de ajuda?") nos três pontos da aplicação com
  maior carga cognitiva para quem começa: configurar perfis de avaliação,
  criar um elemento de avaliação, e a pré-visualização da importação de
  alunos.

- **Preparação estrutural para um futuro Assistente Lapispro.** O Centro de
  Ajuda já responde a "encontra um artigo", "pesquisa" e "o que é relevante
  nesta página" através de uma única classe de leitura — o mesmo sítio que um
  assistente viria a consultar. Nada de IA, chat, fornecedor externo ou chave
  de API nesta versão: só a base de conhecimento que uma resposta desse tipo
  precisaria de ler.

## [0.80.0] — 2026-08-28

Backoffice comercial para o superadministrador, construído sobre uma separação
que o modelo não tinha: **plano ≠ condição comercial ≠ pagamento**.

### Added

- **`Admin > Comercial`** (`/admin/commercial`) — contas, subscrições e receita
  numa área própria, reservada ao operador da plataforma. Cartões de resumo,
  listagem paginada com filtros, detalhe comercial por conta e exportação CSV.

- **Condição comercial na subscrição** (`organization_subscriptions.commercial_condition`).
  «Membro Fundador» **não é um quarto plano** — é uma condição de adesão ao Pro,
  e um Fundador tem direito exactamente aos mesmos módulos que um Pro standard.
  `Entitlements` nunca lê esta coluna, por desenho: marcar uma conta como
  Fundadora não lhe dá nada. As condições são `standard`, `founder`, `voucher`,
  `admin_grant`, `institutional`, `legacy` e `other`; `trial` **não** é
  armazenado, porque `status = trial` já o regista de forma imutável, e duplicá-lo
  criaria dois sítios para discordarem.

- **`subscription_payments`** — dinheiro que entrou mesmo, e mais nada. Valor em
  cêntimos inteiros, moeda, estado, método, referência, condição comercial no
  momento do pagamento, código de voucher como texto literal, período pago, data
  de recebimento, autoria e metadata. Sem gateway, sem dados de cartão, sem
  factura ou recibo — nada disso está no âmbito.

- **Registo manual de pagamento recebido.** Como não há gateway, esta é a única
  forma de entrar dinheiro no sistema: uma transferência ou MB WAY que alguém
  confirmou, lançada depois. Registar um pagamento **não mexe no plano** — pagar
  não é provisionar.

- **Correcção sem reescrita.** O modelo recusa, ao nível do próprio Eloquent,
  qualquer update que toque no valor, na moeda, na data de recebimento, na
  organização, no período ou em quem registou. Só o estado se move, e sempre com
  motivo e autoria: **reembolso** (o dinheiro voltou) ou **anulação** (o registo
  estava errado). Corrigir um valor mal lançado é anular com motivo e registar o
  certo — duas linhas e uma trilha, nunca uma linha que mudou de sentido.

- **Auditoria comercial** — `commercial.condition_set`, `commercial.payment_recorded`,
  `commercial.payment_refunded` e `commercial.payment_voided`, na trilha da
  organização-alvo, como todas as acções de operador. O detalhe da conta mostra-as
  a par de `admin.plan_changed`, `admin.subscription_suspended` e
  `admin.subscription_reactivated`.

### Changed

- **`ActivateProTrialTest` deixou de afirmar que não existe nenhuma tabela de
  pagamentos.** Era verdade quando foi escrito e passou a ser deliberadamente
  falso. O que aquele teste protegia continua igual, e é o que passou a afirmar:
  **um trial não toca em dinheiro** — nenhuma linha de pagamento, nenhum cêntimo
  de receita, e continua a não haver gateway, factura, cartão ou checkout.

### Regra de receita

Receita é a soma dos pagamentos com estado `paid`, agrupada por `paid_at` — a
data em que o dinheiro chegou, nunca a data em que alguém o lançou. `pending`,
`failed`, `cancelled` e `refunded` não contam. **Nunca** `nº de contas Pro ×
preço de tabela`: essa conta estaria errada para todas as linhas desta base de
dados, porque uma subscrição Pro pode existir por condição de lançamento,
voucher, trial, concessão administrativa ou acordo institucional, e nenhuma
dessas é 44,90 €.

Sem pagamentos registados, o valor correcto é **0 €**, e o painel diz porquê em
vez de preencher o espaço com uma estimativa.

### Dados históricos

**Nada foi preenchido retroactivamente.** Todas as subscrições existentes ficam
com `commercial_condition` a NULL, apresentado como «Origem não registada» — não
«standard». Uma conta Pro de hoje pode ter chegado ali por concessão do operador,
por um trial que converteu ou por uma condição de lançamento, e a base de dados
nunca guardou a evidência para as distinguir. Um valor errado com ar de certo é
pior do que um desconhecido honesto, por isso é o operador que marca cada uma.

`trial` é a excepção que não precisa de backfill: deriva de `status = trial`,
que `ChangeOrganizationPlan::supersede()` já preserva para sempre.

### Privacidade

A área comercial não transporta um único dado pedagógico (§19). Nem aluno, nem
turma, nem classificação, nem relatório — o entitlement em vigor é enviado como
**contagem**, não como lista de chaves, precisamente para que `students`,
`classes` e `reports` não apareçam sequer como nomes num payload comercial. Os
únicos dados pessoais presentes são o nome e o email do titular da conta, que é
o mínimo para gerir uma subscrição.

### Vouchers

Continuam **sem backend**. Não há tabela de vouchers, campanha, validação nem
resgate, e esta fatia não inventou nenhum: o código é guardado como texto literal
porque escrevê-lo é registar um facto, ao passo que resolvê-lo seria inventar um
sistema que não existe. A `LandingVoucher` continua exactamente como estava.

E a UI di-lo onde o código é **lido**, não apenas onde é escrito. Um «Código: X»
nu, ao lado de um valor em euros, lê-se como se o sistema tivesse verificado
alguma coisa — por isso o código aparece agora marcado como **referência
administrativa, não validada nem resgatada pelo sistema**, e o painel diz o
mesmo do balde «Voucher» na repartição do Pro.

## [0.79.2] — 2026-08-27

Auditoria de fecho do rebranding, fora da landing. A landing não foi tocada.

### Fixed

- **O pacote de configuração descarregava-se como `lapis-configuracao-<data>.json`.** É um ficheiro que um professor envia a outro, e o nome com que chega é marca — passou despercebido em 0.79.0 porque o nome está numa `Content-Disposition`, e não numa string que uma busca por texto visível apanhe. Passa a `Lapispro-configuracao-<data>.json`.

  O `kind` lá dentro — `lapis_configuration_package` — fica exatamente como está: é validado com `in:`, e renomeá-lo rejeitaria todos os pacotes já exportados.

- **`.env.testing.example` ainda declarava `APP_NAME=LAPIS`.** É um ficheiro versionado, e `APP_NAME` alimenta três sítios de uma vez: o `<title>` de todas as páginas autenticadas, o `MAIL_FROM_NAME` e o `name` que o Inertia partilha com os layouts de autenticação. Quem montasse um ambiente de testes a partir dele reintroduzia a marca antiga nos três.

### Added

- **Quatro testes de guarda nas superfícies que faltavam** a `BrandingTest`, escolhidas por serem as que ninguém revisita: a aplicação autenticada (o dashboard — a superfície mais vista do produto, e a que mais tempo levaria a alguém notar que ficou para trás), o email de convite (assunto e corpo — chega sem a aplicação à volta, e é a primeira coisa que alguém de fora lê), o nome do pacote de configuração descarregado, e o `APP_NAME` dos ambientes versionados.

  `downloadable_file_names_carry_the_new_brand` passa também a varrer o `ConfigurationSharingController`.

### Unchanged

- **Os identificadores internos ficam todos.** `config/lapis.php` e as chaves que lê, os nomes das variáveis `LAPIS_*`, os comandos artisan `lapis:*`, `DB_DATABASE=lapis`, `lapis_testing`, `LapisGridContract`/`LapisGridDeclaration`, os nomes definidos `LAPIS_GRID` / `LAPIS_ITEM_*` dentro dos ficheiros Excel, `backup-lapis.json` (nome de entrada dentro do ZIP, lido de volta por `ReadBackupUpload`), as versões de prompt `lapis-rewrite/1` e `lapis-intervention-suggestion/2` (persistidas em `prompt_version`, onde são registo de auditoria), e os prefixos `tempnam()`. Nenhum deles chega ao utilizador; renomear qualquer um é uma migração, não um rebranding.

- **Dois fixtures de teste continuam a dizer `product.name = "LAPIS"`**, agora com o motivo escrito por cima: representam um pacote exportado ANTES do rebranding, que é o que existe no disco de quem já exportou. O campo é informativo e nunca validado, e mantê-los assim afirma que um pacote antigo continua a importar.
## [0.79.1] — 2026-08-27

### Changed

- **Os planos passam a chamar-se Base, Pro e Institucional.** A marca já dá o contexto: num produto chamado Lapispro, «Lapispro Pro» repete-a sem acrescentar nada, e o cartão de preços dizia-a três vezes na mesma linha de visão. Chaves, slugs, entitlements e lógica de acesso intactos — só o `name` que a apresentação lê, propagado pelo `updateOrCreate` do `EntitlementsSeeder`.

- **Nenhum documento afirma que o professor é o responsável pelo tratamento.** Afirmava, e era um pressuposto que não se sustenta: um professor que trate dados de alunos sob a autoridade de uma escola não é o responsável — a instituição é. Atribuir-lhe genericamente essa qualidade atribuía-lhe também obrigações que podem não ser suas.

  Os três documentos passam a assentar no princípio, e não numa escolha por ele: **«Quem introduz dados de alunos no Lapispro deve fazê-lo enquanto responsável pelo tratamento ou devidamente autorizado pelo responsável pelo tratamento competente. Quando a HORIZONLEVEL trata esses dados apenas para prestar o serviço, atua como subcontratante.»** O Acordo diz as duas situações por extenso — o professor a título próprio, e o professor sob autoridade de escola ou agrupamento — e aplica-se às duas.

  **Sem gate, sem declaração, sem caixa de seleção.** A formulação comporta os dois casos precisamente para não obrigar ninguém a fazer, num ecrã de registo, uma qualificação jurídica que pode não saber fazer.

- **A Política troca retórica por facto.** «Não reclamamos [...] fundamento próprio [...] Fazê-lo seria afirmar um poder de decisão sobre a avaliação de menores que o produto não tem» dá lugar a **«Relativamente aos dados pedagógicos dos alunos tratados por conta do responsável pelo tratamento, a HORIZONLEVEL não determina as respetivas finalidades pedagógicas nem define a base jurídica aplicável.»** Diz a mesma coisa, é verificável, e não argumenta.

- **Nenhum documento assume que o professor é consumidor.** Podia contratar no exercício de uma atividade profissional e não o ser. As duas passagens que o classificavam passam a uma ressalva condicional — **«Quando lhe seja aplicável a legislação de proteção dos consumidores, mantém integralmente os direitos que dela resultem»** — verdadeira nos dois casos. Lei portuguesa e tribunais territorialmente competentes nos termos da lei, inalterados.

### Added

- Dois testes de guarda: `no_document_asserts_that_every_teacher_is_the_controller` varre os três documentos por sete formulações que atribuiriam a qualidade de responsável a todo o professor, e `no_document_assumes_the_teacher_is_a_consumer` faz o mesmo para a qualificação de consumidor.

## [0.79.0] — 2026-08-27

### Changed

- **O produto passa a chamar-se Lapispro, em `lapispro.com`.** 185 ficheiros, e um critério de corte só: substituiu-se o que um utilizador lê, não o que o sistema usa para se identificar a si próprio.

  **Substituído:** landing, autenticação, aplicação, menus, títulos, emails, páginas legais, FAQ, título e descrição meta, Open Graph, JSON-LD, rodapé, relatórios gerados, documentação, `APP_NAME` (alimenta `VITE_APP_NAME` e `MAIL_FROM_NAME`), e os nomes dos ficheiros que o professor descarrega — um ZIP chamado `LAPIS-exportacao` mostra o nome antigo a quem o abre meses depois.

  **Intocado:** comandos artisan (`lapis:build-package`, `lapis:make-admin`, `lapis:release-check`, `lapis:repair-overlapping-subscriptions`), `config/lapis.php` e as chaves que lê, os NOMES das variáveis `LAPIS_*`, `DB_DATABASE=lapis`, `LapisGridContract`/`LapisGridDeclaration` e os nomes definidos `LAPIS_GRID` / `LAPIS_ITEM_*` dentro dos ficheiros Excel. O último é um contrato de compatibilidade: renomeá-lo partia todas as grelhas que um professor já descarregou. Renomear qualquer um dos outros é uma migração de infraestrutura, não um rebranding.

  **O acrónimo desapareceu.** «Laboratório de Apoio ao Professor, Informação e Simplificação» já não descreve nada — as iniciais deixaram de coincidir com o nome. Vivia em quatro sítios, incluindo uma secção da landing que assentava inteiramente nele, com as letras destacadas. Essa secção ganhou texto novo sobre a ferramenta; os outros três perderam-no sem substituto.

  **O CHANGELOG não foi reescrito.** As entradas anteriores mantêm o nome com que foram escritas, com uma nota no topo a dizer porquê: reescrevê-lo apagaria a própria mudança de marca.

  **O título SEO perdeu uma palavra.** «Lapispro» é três caracteres mais longo do que «LÁPIS» e empurrou o título para 63, acima dos 60 que um resultado de pesquisa mostra. Saiu «IA» e não «Turmas» — «gestão de turmas» é uma pesquisa que um professor faz, e a IA continua na descrição, no Open Graph, num cabeçalho de secção e no corpo da página.

- **Os documentos legais passam a três, porque são três figuras jurídicas.** A Política de Privacidade descrevia os dados dos alunos como se a plataforma respondesse por eles; não responde. Quem decide que alunos existem, que dados sobre eles são registados e para que servem é o professor — logo é ele o responsável pelo tratamento, e o Lapispro é subcontratante.

  A Política passa a cobrir só o que a HORIZONLEVEL decide: a conta, a segurança, o suporte, a relação comercial. Os dados dos alunos mudam-se para um **Acordo de Tratamento de Dados** próprio, em `/tratamento-de-dados`, público e indexável como os outros dois — um acordo de subcontratação que só se lê depois de aceite é um acordo que ninguém leu.

  **Reclamar uma base legal própria sobre dados pedagógicos seria afirmar um poder de decisão sobre a avaliação de menores que o produto não tem.** Há um teste que falha no dia em que alguém escrever o contrário.

- **Bases legais declaradas, e só para a conta.** Execução do contrato, obrigação jurídica e interesse legítimo. O interesse legítimo vem ponderado, não apenas invocado, e a ponderação aponta para uma restrição concreta que já existia no código: o registo de atividade não guarda IP nem navegador.

- **Os prazos de conservação passam a ser os que o código executa.** O texto lê `config/retention.php`, que é o mesmo sítio de onde `retention:execute` e `data-exports:prune` leem — um documento legal que diz «60 dias» enquanto o comando apaga aos 90 é pior do que um que não diz prazo nenhum. Publicam-se cinco prazos reais; **não se publicam** os dois valores que existem na configuração mas que nenhuma rotina cumpre (retenção pedagógica por antiguidade e purga do registo de auditoria), e a página diz que não existem em vez de os afirmar.

- **Subcontratantes: só os que se conseguem comprovar.** Contabo (alojamento) e Cloudflare (rede), ambos documentados em `docs/deployment.md`. O servidor de correio é configurado pelo operador no backoffice e não é comprovável a partir do repositório — a página diz isso em vez de nomear um fornecedor plausível, e há um teste que falha se aparecer um. As transferências são ditas com o que se sabe e com o que ainda não se pode afirmar: nenhum mecanismo de transferência é invocado, porque nenhum foi verificado.

- **Lei portuguesa e um foro prudente** — «os tribunais territorialmente competentes nos termos da lei», nunca um foro exclusivo. O professor individual contrata como consumidor, e uma cláusula de foro exclusivo contra um consumidor é do género que um tribunal desconsidera. A autoridade de controlo passa a ter nome: **CNPD**.

- **Menores, sem inventar um mecanismo que não existe.** O Lapispro não é oferecido a menores nem a encarregados de educação, e não há caminho na aplicação por onde um consentimento parental entrasse. O texto diz que não o recolhe nem verifica, em vez de descrever uma recolha que não acontece.

- **Categorias especiais, ditas a partir do modelo de dados.** Não há campo nenhum que peça saúde ou NEE — é uma exclusão deliberada, documentada em `docs/domain-model.md` §11.3. O que existe é texto livre, e o texto pede que não se escreva lá o que não há fundamento para tratar. As medidas de suporte descrevem a ação do professor e não o estatuto formal do aluno, que é a distinção que `SupportMeasureLevel` já fazia no código.

- **A exportação deixa de ser apresentada como o direito de portabilidade.** São coisas diferentes: uma é uma funcionalidade do produto, o outro é um direito cujo âmbito a lei define, e apresentar a primeira como cumprimento integral do segundo é a forma educada de o restringir.

- **«Exportação para o INOVAR» passa a «Grelhas preparadas para o INOVAR».** Não existe exportação para o INOVAR: o professor descarrega a grelha do INOVAR, carrega-a aqui, e o Lapispro devolve-a preenchida. O rótulo antigo prometia uma integração que não existe. Na mesma auditoria, **«Auditoria e Segurança» passa a «Registo de Auditoria»** — «e Segurança» num módulo institucional diz, por omissão, que os outros planos não a têm, e o isolamento por organização, a cifra da identidade do aluno, os dois passos e as passkeys existem em todos.

### Added

- **Registo da aceitação dos Termos** (`users.terms_version`, `users.terms_accepted_at`), escrito na mesma transação da conta. Uma repartição de responsabilidades que ninguém consegue demonstrar ter sido aceite não é uma repartição: é uma página no sítio.

  **A versão é a data de entrada em vigor**, e não um número à parte — dois valores que têm de concordar são duas oportunidades para deixarem de concordar. **Vem do servidor, nunca do pedido:** um campo de formulário a dizer que versão foi aceite é um campo que o cliente altera. **Não se guarda IP nem navegador** — seria recolher dados de tráfego, com base legal mais frágil, para uma finalidade que duas colunas já cumprem, e há um teste a garantir que a tabela não ganha onde os pôr. **Sem caixa de seleção:** aceitar os Termos é condição do contrato, não uma escolha separada, e uma checkbox obrigatória não acrescenta consentimento nenhum — só um passo entre o professor e a conta.

- **Testes de regressão da marca** (`BrandingTest`). Um rebranding é uma substituição em 185 ficheiros, e o que falha numa dessas não rebenta: uma página fica com o nome antigo, mais ninguém repara, e passa a haver duas marcas em produção. Duas camadas, porque o SSR está desligado: o que o servidor renderiza testa-se sobre a resposta, e o que vive só num `.vue` testa-se sobre o código-fonte. Apanhou logo dois: `APP_NAME` no ambiente de testes, e o `<Head>` do `Welcome.vue` — cujo comentário já dizia «MUST MATCH `LandingSeo::TITLE`», sem nada a impor. Divergiram nesta própria fatia.

### Fixed

- **O `<Head>` da landing voltou a coincidir com o título renderizado pelo servidor**, e passou a haver um teste a exigi-lo. Encurtar a constante para caber nos 60 caracteres deixara o componente com o título antigo — sintoma invisível: o separador diz uma coisa, o crawler lê outra.

- **O formatador de títulos deixou de reconhecer a marca por acidente.** `/l[áa]pis/i` continuava a acertar em «Lapispro» por coincidência do rebranding; passa a `/lapispro/i`.

### Deferred

- **O módulo Institucional não está disponível para adesão**, e o lançamento é para professores individuais. A landing di-lo, a FAQ di-lo, os Termos dizem-no, e o Acordo de Tratamento de Dados diz que o documento institucional **ainda não existe**.

  **O portão já é estrutural, não uma promessa:** não há caminho self-service para uma organização institucional — `CreateInstitutionalOrganization` só é alcançável por um administrador da plataforma. A lista do que tem de estar fechado antes de a atravessar (contrato institucional, acordo de subcontratação com a instituição como responsável, papéis internos, prazos acordados) está em `docs/legal.md`, e o docblock da ação remete para lá.

## [0.78.0] — 2026-08-27

### Added

- **Termos de Utilização e Política de Privacidade, em `/termos` e `/privacidade`.** Não existiam — e a aplicação trata dados de alunos, na maioria menores. Era o último dos quatro P0 da auditoria de prontidão, e o único que não era código a faltar mas uma obrigação por cumprir.

  **Cada frase foi escrita a partir do que o código faz, e verificada no código.** A identidade do aluno está cifrada e o resto da aplicação usa um pseudónimo — porque é o que `student_identities` e `students` fazem. As sessões guardam IP e navegador; o registo de atividade não. Não há analytics, marketing nem qualquer serviço de terceiros a carregar no navegador: os tipos de letra são servidos do próprio domínio. Os cookies são três, todos necessários ou de funcionamento, e por isso não há pedido de consentimento a inventar.

  **Onde o produto não permitia concluir, o texto diz que está por definir.** A identidade do responsável não existia em lado nenhum do repositório: os quatro valores estão em `config/lapis.php`, todos a `null`, e a página mostra «Por definir» em cada linha em vez de um nome plausível. Há um teste que falha se alguém os encher com um exemplo. Os subprocessadores existem mas a relação jurídica não está clara, pelo que **nenhum é nomeado**. Não se declara lei aplicável, foro, transferências internacionais, DPO nem certificações — nada disso foi validado.

  A secção de IA descreve o que o código faz e nada mais: sugere, não decide, nomes e números saem substituídos, e pode estar desligada — como está. A de retenção descreve os prazos técnicos reais e **não afirma** a diferenciação Base +2 / Pro +5 da Matriz, que não está implementada.

  O texto vive em `App\Support\Legal\LegalDocuments` e não nos componentes Vue: com o SSR desligado, texto escrito num `.vue` não chega à resposta e nenhum teste de servidor lhe poderia tocar. Daqui viaja no payload do Inertia, e doze testes afirmam o que lá está.

### Fixed

- **As páginas legais montavam o shell da aplicação autenticada e rebentavam.** O resolvedor de layout em `app.ts` não tinha caso para `legal/`, pelo que caíam no `default` e recebiam o `AppLayout` — que lê `auth.user.name` e falha sem sessão. Só se via em ecrãs largos, que é onde o menu de utilizador é desenhado; em telemóvel a página parecia correta. São documentos públicos e passam a não ter layout, como a landing.

## [0.77.0] — 2026-08-27

### Added

- **O encerramento de conta passa a ser executado.** Pedir o encerramento, a janela de 60 dias, o `scheduled_deletion_at`, os banners e o `retention:status` existiam todos — e **nada, em momento algum, o levava a cabo**. Uma pessoa podia pedir que a sua conta fosse encerrada, ver a contagem chegar a zero, e os dados ficavam exactamente onde estavam, indefinidamente. `retention:execute` é a metade que faltava, agendada diariamente às 03:40.

  **Anonimiza em vez de apagar, porque é o que o esquema permite.** Há 34 chaves estrangeiras `ON DELETE RESTRICT` para `users` — todos os `created_by`, `confirmed_by`, `reviewed_by` — e 40 para `organizations`. A decisiva: `audit_events.causer_id` é RESTRICT em todas as organizações, e o próprio `RequestPersonalAccountClosure` grava `account.closure_requested` com essa pessoa como causer. **Pedir o encerramento escreve a linha que torna impossível apagar essa conta.** Não é um acidente a contornar: o `AdminAccountController::destroy` já recusava apagar contas com dados, e o princípio está escrito lá — apagar histórico para fazer um delete passar «não está em cima da mesa (§22.4, §31)».

  Então a identidade sai e as linhas ficam. O nome, o email, a password, o 2FA, as passkeys e as sessões desaparecem de `users`; as `student_identities` e as `organization_identities` da organização pessoal são eliminadas, com as fotografias no disco — e é isso que remove toda a PII de aluno, porque `students` só guarda um pseudónimo. Uma classificação, um registo ou um relatório sobrevivem, e deixam de dizer respeito a pessoa identificável.

  **Uma organização institucional nunca é tocada.** Quem é responsável por uma não consegue sequer pedir o encerramento; na execução só pode ser membro, e a saída de um membro não leva as turmas nem os alunos de uma escola. A membership fica deliberadamente: a conta já não autentica, e removê-la deixaria `class_teachers` órfão para aulas que aconteceram mesmo.

### Fixed

- **Uma primeira versão desta ação apagava as identidades de alunos de todas as organizações da plataforma.** `StudentIdentity` **não** usa `BelongsToOrganization` — tem coluna `organization_id` mas nenhum scope global, porque é sempre alcançada através do aluno a que pertence. Um `runFor($org, fn () => StudentIdentity::query()->delete())` não filtra coisa nenhuma e esvazia a tabela inteira. O teste de isolamento apanhou-o antes de sair daqui: um encerramento levava consigo os alunos de um estranho. A consulta passa a filtrar `organization_id` explicitamente, e o aviso ficou escrito no código e na documentação, porque é uma armadilha que a próxima pessoa encontraria da mesma maneira.

## [0.76.1] — 2026-08-27

### Fixed

- **O canonical seguia o domínio por onde o pedido entrava, e não uma decisão.** `url('/')` não lê o `APP_URL` num pedido HTTP — enraíza-se em `$request->root()`; o `APP_URL` só semeia o gerador quando não há pedido nenhum (consola, filas, email). Como esta instalação é servida em **dois domínios**, o mesmo servidor respondia `<link rel="canonical" href="https://lapispro.com">` num host e `…href="https://lapis.criativatek.com">` no outro — com o `APP_URL` apontado ao segundo o tempo todo. Dois domínios a declararem-se ambos originais é conteúdo duplicado com o sinal de posicionamento dividido entre os dois, e a `sitemap.xml` e a linha `Sitemap:` do `robots.txt` introduzidas na [0.76.0] iam amplificá-lo, anunciando um site diferente conforme quem perguntasse.

  Passa a existir **`lapis.public_url`** (`LAPIS_PUBLIC_URL`): o endereço que o site declara como sendo o seu, para o canonical, o `og:url`, o `<loc>` do sitemap, a linha `Sitemap:` e os `url` dos `offers`. **Não é o `APP_URL`, deliberadamente** — o `APP_URL` é para onde o email transacional envia as pessoas (verificação, reposição de palavra-passe, convites), que é outra pergunta com outras consequências. Podem ter o mesmo valor; não podem ser a mesma definição. Por definir, recai no host do pedido, que é a resposta certa numa instalação local e em qualquer site servido num só domínio.

## [0.76.0] — 2026-08-27

### Added

- **A página pública passa a dizer o que o LÁPIS é — para quem lê e para quem indexa.** O `<h1>` era «Mais simples. Mais tempo para o que realmente importa.»: uma posição, não um produto. Passa a **«Menos peso administrativo. Mais espaço para ser professor.»**, imediatamente seguido da frase que faltava — *«O LÁPIS é uma plataforma para professores que reúne avaliação de alunos, gestão de turmas, acompanhamento pedagógico, aulas, sumários e relatórios num único lugar.»* Nenhuma das expressões que descrevem este produto — plataforma para professores, avaliação de alunos, gestão de turmas, acompanhamento pedagógico — aparecia uma única vez na página inteira.

- **Duas secções para as duas metades do produto que a página nunca mencionava.** «Funcionalidades» percorre o ano de avaliação — organizar, avaliar, acompanhar, intervir, documentar — e nenhuma dessas cinco etapas é o horário, a aula, o sumário ou a agenda, que é a maior parte do que um professor abre numa terça-feira. **«O dia a dia»** (`#dia-a-dia`) nomeia as quatro, todas reais e todas Pro. E **«Inteligência artificial»** (`#ia`) diz o que a IA faz — interpreta resultados já calculados, identifica potencialidades, propõe estratégias e o próximo passo, aperfeiçoa a redação de um relatório — e, com o mesmo destaque, o que nunca faz: **IA sugere, professor decide**, nenhuma classificação atribuída, alterada ou decidida por um modelo.

- **`robots.txt` e `sitemap.xml` passam a ser rotas.** Ambos têm de nomear o endereço do próprio site, e um ficheiro estático não o sabe: um `robots.txt` com `https://lapispro.com` lá dentro anunciava o sitemap de produção a partir de qualquer instalação local. `SeoController` usa `url()` e está certo em todos os ambientes por construção. O `public/robots.txt` foi eliminado no mesmo passo — um ficheiro real ali é servido pelo servidor web antes de o Laravel ver o pedido, e a rota nunca chegaria a correr.

- **`App\Support\Seo\LandingSeo`** — título, descrição, canonical, `featureList` e `offers` num só sítio. As mesmas quatro frases eram precisas três e quatro vezes cada (`<title>`, `og:title`, `twitter:title`; descrição em mais três), e literais que têm de concordar são outras tantas oportunidades para deixarem de concordar — de forma invisível, porque nada renderiza mal: a página apenas começa a dizer ao Google uma coisa diferente da que diz ao LinkedIn. Com os valores numa classe, `LandingSeoTest` consegue verificar que o título cabe numa página de resultados, que a descrição cabe num *snippet* e que os preços do *structured data* são exatamente os aprovados.

### Changed

- **Título e descrição.** De «LÁPIS — Mais simples. Mais tempo.» para **«LÁPIS | Plataforma para Professores — Avaliação, Turmas e IA»** (60 caracteres, dentro do que uma página de resultados mostra antes de cortar). A descrição passa a abrir com o que o produto é em três palavras, em vez de com um slogan, e a fechar na posição que o distingue de um gerador de texto. O Open Graph e o Twitter ganham títulos próprios, mais curtos, porque um cartão social corta mais cedo.

- **O `<title>` deixa de dizer duas coisas diferentes.** O servidor renderizava «LÁPIS — Mais simples. Mais tempo.» e, depois da hidratação, o formatador do `app.ts` acrescentava « - LAPIS» ao que o componente pedia — pelo que o separador do browser e o que o robô lia nunca foram a mesma string. O `<Head>` passa a usar um `<title>` filho, que não atravessa o formatador.

- **`featureList` no *structured data*.** Com SSR desligado, o JSON-LD é a única descrição substancial e legível por máquinas que existe no HTML antes de correr uma linha de JavaScript. Passa a listar quinze capacidades reais do catálogo de módulos, e dois `offers` com os preços aprovados: Base a 0 € (com `priceValidUntil` no fim do ano letivo para que o «gratuito em 2026/27» não fique a valer para sempre) e Pro a 44,90 €. Sem `aggregateRating`, sem `review`, sem contagens de utilizadores.

- **As Perguntas passam de dez a dezassete**, com as que respondem a intenção de pesquisa real — o que é o LÁPIS, gerir várias turmas, acompanhar a evolução dos alunos, horário/aulas/sumários, se usa IA, se a IA decide classificações, quanto custa o Pro, se há solução para escolas. Os preços e os limites vêm agora de `commercial.ts`, e não de literais escritos ao lado.

- **Copy semântica distribuída pelas secções existentes**, em vez de concentrada no topo: gestão de turmas e alunos em «Organizar», acompanhamento do progresso em «Acompanhar», relatórios de avaliação em «Documentar», critérios/ponderações/instrumentos em «O modelo da sua escola». «Análises avançadas» e «Sugestões pedagógicas com IA» juntam-se à lista de capacidades dos planos superiores, onde faltavam.

- **Os mocks de produto ganham texto alternativo.** Não são imagens — são DOM —, pelo que um leitor de ecrã percorria a tabela do mock e lia uma coluna de números sem saber que ecrã estava a ver. `ProductWindow` aceita agora um `label`, e as seis utilizações dizem que ecrã do LÁPIS estão a mostrar.

### Security

- **Todas as páginas que não são a página pública passam a ser `noindex, nofollow`.** A aplicação do professor está atrás de autenticação e não tem nada para posicionar, mas duas rotas públicas chegam a um browser sem sessão: a autoavaliação assinada que um aluno abre e um convite institucional. Nenhuma delas deve alguma vez aparecer num resultado de pesquisa, e «precisa de assinatura» deixa de ser resposta a partir do momento em que alguém cola a ligação onde um *crawler* a lê.

## [0.75.1] — 2026-08-27

### Fixed

- **A comparação atribuía ao Pro uma capacidade que é do Base.** «Pontos fortes e potencialidades» estava numa linha só, marcada apenas para Pro e Institucional — mas `BuildStudentStrengths` é **Base** e está escrito no próprio ficheiro que o é: reúne o domínio mais elevado, a subida já calculada, um registo positivo e um objetivo que um acompanhamento marcou como cumprido, tudo a partir do que já estava guardado. O que o Pro acrescenta não é ter pontos fortes, é **nomeá-los sem lhe perguntarem**. A linha passa a ser duas, e a fronteira da Matriz fica legível na tabela: **«Registos positivos e evidência factual»** (Base · Pro · Institucional) e **«Identificação automática de pontos fortes e potencialidades»** (Pro · Institucional). Os cartões acompanham — o Base diz «com registos positivos», o Pro diz «Identificação automática de…».

- **«IA aplicada à avaliação» era uma funcionalidade que não existe.** O produto tem duas capacidades de IA — «Sugestões pedagógicas (IA)» sobre estratégias e medidas, e «Aperfeiçoar redação» sobre uma secção de relatório — e **nenhuma toca numa classificação**. A linha é removida da tabela em vez de reescrita: nomear uma terceira capacidade porque ela aparece na matriz seria inventá-la na página. Ficam as duas que correspondem a código real, e a nota sob a tabela continua a dizer o que a IA faz e onde para. No cartão Pro, «IA pedagógica, na avaliação e nos relatórios» passa a **«IA pedagógica: sugere estratégias e ajuda a aperfeiçoar relatórios»**.

  **IA sugere, professor decide** — e nada na página passa a poder ser lido de outra maneira.

- **O exemplo do campo de contacto no backoffice deixa de ser um endereço com aspeto de definitivo.** O `placeholder` passa a `Ex.: geral@exemplo.pt`, na linha dos restantes exemplos do formulário. O endereço real continua a ser dado em `/admin/settings`, e o botão «Falar connosco» continua a não ser apresentado enquanto lá não estiver nada.

## [0.75.0] — 2026-08-27

### Added

- **A página pública passa a apresentar a oferta comercial completa: três planos, preços, condição Fundador, comparação e voucher.** A secção «Planos» deixa de dizer «preço por anunciar» e passa a **Um LÁPIS para cada forma de trabalhar** — três cartões com a mensagem principal de cada plano, o que inclui, o preço e a fronteira conceptual que os separa: **Base regista e mostra · Pro cruza, interpreta e ajuda a agir · Institucional coordena, partilha e agrega**. Base **gratuito no ano letivo 2026/27 (0 €)**, Pro **44,90 €/ano**, Institucional **sob consulta**.

  **Continuam a existir exatamente três planos.** A oferta **Membro Fundador · 2026** — **29,90 €/ano em vez de 44,90 €/ano**, para os primeiros 250 professores ou até 31 de dezembro de 2026, o que ocorrer primeiro — é uma **condição comercial do LÁPIS Pro**, e está construída para não poder ser lida como um quarto plano: uma faixa dentro da secção Planos, ancorada no cartão Pro, que nunca repete a lista de funcionalidades e diz explicitamente «não é um plano diferente».

  **A faturação é anual, e só anual.** Não há alternador Mensal/Anual e não existe preço mensal cobrável. Os valores «equivalente a menos de 3,75 €/mês» e «equivalente a menos de 2,50 €/mês» aparecem apenas como equivalência de leitura, em itálico e ao lado da frase «Subscrição anual. Não existe pagamento mensal.» — há um teste que remove essas duas equivalências do texto renderizado e falha se sobrar qualquer `/mês` na página.

- **«Compare os planos» — uma tabela derivada das tabelas de entitlements, não escrita à mão.** Cada linha declara as **chaves de módulo** que exige (`advanced_analytics`, `institution_admin`, …) e o plano responde se as tem, a partir do `moduleKeys` que o `HomeController` agora envia. Mover um módulo entre planos no `EntitlementsSeeder` muda a tabela no pedido seguinte, sem ninguém se lembrar de a editar — que é a razão de `plan_module` ser dados (§4.3).

  **Três estados, não dois.** Uma linha que a matriz comercial coloca num plano mas que o produto ainda não implementa é apresentada como **«Em preparação»**, nunca com ✓: omiti-la deturparia a oferta, e assinalá-la como disponível deturparia o produto. Hoje são três — Gestão de licenças, Configuração partilhada e Calendário institucional.

  **Desktop lê-se como tabela; no telemóvel é um acordeão por plano** (`<details>` nativo, como as Perguntas), com as mesmas linhas e os mesmos sinais, lido para baixo em vez de ao lado. Nenhum dos dois provoca scroll horizontal na página.

- **Bloco de voucher, honesto por construção.** Um campo discreto que aceita um código e **nunca finge validá-lo**: não existe backend de vouchers, por isso a página não responde «voucher aplicado» nem «código inválido» — responde que a confirmação é feita ao criar a conta, e o ponto de integração futuro é uma única função (`submit()`).

- **Endereço de contacto público, editável no backoffice.** `platform_settings.contact_email` — distinto do remetente do sistema — dá destino ao botão **«Falar connosco»** do plano Institucional. **Enquanto não estiver preenchido, o botão não é apresentado**, em vez de apontar para um endereço que ninguém lê ou para o no-reply do sistema.

### Changed

- **O último bloco da página passa a ser «Menos trabalho sobre os dados. Mais tempo para trabalhar com os alunos.»**, com a frase que sustenta o produto inteiro dita **uma só vez**, no fim: **«O professor decide. O LÁPIS simplifica o caminho.»** As três mensagens-chave ficam distribuídas por secções diferentes — a carga administrativa nos Planos, a autonomia do professor no fecho, e «o LÁPIS organiza, calcula e acompanha; o professor observa, decide e ensina» sob a comparação, junto à nota que diz o que a IA faz e o que nunca faz.

- **A IA é descrita pelo que realmente faz.** Sob a tabela: sugere estratégias e ajuda a aperfeiçoar a redação de um relatório; **não atribui nem decide classificações**. Nada na página sugere que a IA decide pelo professor.

### Fixed

- **Duas respostas das Perguntas tinham deixado de ser verdade.** «Os planos atuais não definem limites de turmas, de alunos ou de elementos de avaliação» contradizia as quotas que `App\Support\Limits\Limits` e o `EntitlementsSeeder` já impõem no servidor (`{"active_classes":8,"active_students":300}` no Base) — passa a dizer o que o Base realmente inclui (**até 8 turmas e 300 alunos ativos**, arquivados não contam, e chegar ao limite impede criar mais, nunca apaga). «Os preços dos planos Pro e Institucional ainda não foram anunciados» deixou de ser verdade com esta versão, e passa a nomear o **período experimental Pro de 30 dias** que a [0.74.0] introduziu.

## [0.74.2] — 2026-08-27

### Fixed

- **Ativar o período experimental Pro deixa de poder substituir silenciosamente um plano administrativo em vigor.** `ActivateProTrial` só verificava o TIPO da organização (Pessoal) e quem era o seu responsável — nunca QUAL plano estava realmente em vigor. Isso permitia a uma organização Pessoal já colocada manualmente no plano Institucional (o caso real que expôs o problema: duas organizações Pessoais atribuídas administrativamente ao plano Institucional) ativar um Trial na mesma, substituindo o Institucional por um Trial Pro e agendando um regresso automático ao Base — destruindo sem aviso uma atribuição administrativa. O único ciclo autorizado passa a estar explícito e a ser reforçado: **Base (em vigor) → Trial Pro → Base**. `TrialEligibility` ganha a regra canónica — a organização tem de ter exactamente uma subscrição em vigor, e essa subscrição tem de ser o plano Base — e `ChangeOrganizationPlan::startProTrial()` volta a verificá-la, já com a linha da organização bloqueada, imediatamente antes de qualquer escrita. Uma organização Pessoal em Pro, em Institucional, suspensa ou sem nenhuma subscrição em vigor deixa de poder alguma vez iniciar um Trial.

- **O ecrã de Plano deixa de oferecer o Trial a uma organização Pessoal já no plano Institucional.** O mesmo engano existia na apresentação: `PlanController::edit()` decidia o estado `'institucional'` a partir do TIPO da organização, não do plano em vigor — pelo que uma organização Pessoal no plano Institucional não caía em nenhum ramo e acabava, por omissão, classificada como `'eligible'`, mostrando o botão de ativação por cima de um plano atribuído por um operador. O estado passa a ler-se do plano realmente em vigor, e ganha ainda um estado por omissão novo para quando nada está em vigor (uma organização suspensa, ou sem qualquer subscrição) e o Trial nunca foi usado — deixando de ser lido, por engano, como "elegível".

## [0.74.1] — 2026-08-26

### Fixed

- **O backoffice da plataforma deixa de ser acessível apenas escrevendo o endereço à mão.** O `/admin` existe desde a Fatia 1, mas nenhuma parte da aplicação lá levava: o menu lateral é construído a partir dos módulos que a organização tem, e o operador do SaaS não é um módulo de organização nenhuma — pelo que a única forma de lá entrar era escrever o URL. Passa a haver uma entrada explícita, **«Administração da plataforma»**, no dropdown da conta, a abrir a rota canónica `admin.accounts.index`.

  **Só o operador a vê, e é coisa distinta de «Administração Institucional».** O que decide a entrada é `is_platform_admin`, uma propriedade da pessoa — não `organization.is_owner`, não o módulo `institution_admin`. Um administrador institucional continua a ver «Administração Institucional» na sidebar, que administra o *tenant* dele, e nunca vê esta entrada. As duas ficam separadas no sítio, no ícone e na palavra: uma diz «da plataforma», a outra «Institucional».

  **Esconder o link não é o controlo de acesso, e continua a não ser.** Para o ecrã, o cliente recebe **um único booleano**, `auth.is_platform_admin` — nenhuma lista de contas, nenhuma contagem, nada que o payload de um professor comum não pudesse também transportar. Quem force esse valor no cliente compra um link para um 403: `EnsurePlatformAdmin` permanece a autoridade, e a flag é lida da base de dados a cada pedido. Por isso também **não é preciso terminar sessão** depois de `lapis:make-admin` — a navegação seguinte já mostra a entrada.

- **Sair do backoffice passa a dizer para onde se vai.** «← Voltar à app» dizia «a app» dentro de uma aplicação com duas áreas. Passa a **«Voltar ao LÁPIS»**, para o `/dashboard` da aplicação normal. A navegação própria do backoffice — Contas, Nova conta, Email (SMTP) — mantém-se intacta.

## [0.74.0] — 2026-08-26

### Added

- **«Acompanhamento → Aluno» passa a ser um painel de decisão, e não apenas uma leitura do ano.** O ecrã que já existia — resultados, domínios, classificações, autoavaliações, registos, intervenções — ganha três leituras que antes o professor tinha de montar sozinho a percorrer tabelas: **Atenção**, factos que pedem alguma coisa (TPC por realizar, ocorrências nomeadas uma a uma pela sua gravidade real, uma intervenção cuja data de revisão já passou, um domínio sem registos de acompanhamento, uma autoavaliação submetida por analisar); **Pontos fortes**, a metade que faltava, com o domínio mais alto e o de maior subida nomeados e distinguidos entre si; e a ligação a Relatórios pré-preenchida com aluno, turma, ano e período, em vez de uma lista filtrada onde tudo era escolhido outra vez.

  A filosofia é deliberada e está escrita no código: **atenção + progresso + potencial**, nunca só a primeira. Um painel que só soubesse listar problemas seria um retrato incompleto do aluno.

- **A camada interpretativa é Pro, e é gated no servidor.** Estado 360º (rendimento, tendência, regularidade, empenho académico, atitudes e comportamento, acompanhamento, pontos fortes, margem de progressão), alertas analíticos, sinais positivos, «o que mudou», evolução observada após uma estratégia, potencialidades, próximo passo e «preparar conversa» exigem `advanced_analytics` — e uma organização Base não recebe a chave no payload, em vez de a receber e o ecrã escondê-la. Esconder um cartão é apresentação; não o calcular é a resposta.

  Cada dimensão tem um estado neutro explícito e usa-o: sem elementos suficientes, o LÁPIS assinala a limitação em vez de forçar uma leitura. Nenhuma frase prevê uma nota futura, e nenhuma atribui a uma estratégia a causa de um resultado — «foi observada evolução positiva após o início da estratégia» é o registo, e é correlação no tempo, nunca causa.

- **Estratégias e medidas ganham finalidade: Recuperação, Consolidação e Melhoria.** «Melhoria» é uma finalidade de primeira classe, não uma nota de rodapé da recuperação: um ponto forte também merece um passo seguinte. Junto dela, frequência e indicador de acompanhamento, todos opcionais — uma intervenção anterior a esta versão não tem finalidade, e é mostrada como «não especificada», nunca arrumada à força numa das três.

- **«Sugestões pedagógicas (IA)» — o professor escolhe a finalidade e o domínio, e decide sempre.** O LÁPIS propõe uma combinação inicial por finalidade, justificada com o número real que a sustenta, e o professor aceita-a ou escolhe outra. A resposta é uma proposta estruturada (nome, objetivo, aplicação, frequência, indicador, revisão) que **nunca cria uma intervenção sozinha**: adicionar, adaptar, gerar outra ou ignorar são quatro gestos do professor, e o registo só nasce no formulário que já existia, submetido por ele.

  O que sai para o motor é o mínimo: ano, disciplina, domínio, finalidade, o padrão factual observado e as estratégias já aplicadas. Nome, email e número de processo do aluno nunca acompanham o pedido — e um objetivo escrito pelo professor que os contenha é recusado antes de qualquer chamada.

### Fixed

- **A barra de contexto deixa de contradizer a página que está por baixo dela.** Disciplina, ano e turma estavam fixos a vazio em toda a aplicação; num ecrã que já sabia de que turma se tratava, o cabeçalho continuava a dizer «—». Passam a refletir a turma que a própria rota já resolveu, com a mesma verificação de acesso que o resto da página faz. O período mantém-se por preencher: nada na aplicação estabelece hoje um «período atual» canónico como estabelece uma turma, e inventar um seria pior do que deixá-lo vazio.

- **Um número deixa de chegar ao ecrã com a precisão interna do motor de cálculo.** `Phrase::number()` — a única porta por onde uma figura canónica se torna texto, e partilhada com os Relatórios — relocalizava o valor mas nunca o arredondava: quem lhe entregasse «77.766927» lia «77,766927%» numa frase, ainda que todos os sítios que a chamavam estivessem corretos. Passa a arredondar à casa decimal que a aplicação mostra, sobre a própria string decimal, sem nunca converter para vírgula flutuante. Um inteiro continua a ler-se «71%», e não «71,0%».

## [0.73.0] — 2026-08-25

### Added

- **Editar ou remover um horário recorrente (`RecurringLessonSlot`) já em vigor deixa de reescrever o que já aconteceu — passa a criar uma nova versão.** Até agora uma alteração ao dia, à hora ou ao período de um horário reescrevia-o sempre no próprio lugar, mesmo depois de já ter produzido aulas — arrastando consigo qualquer `Lesson` já materializada a partir dele. Um horário que ainda não começou continua a ser editado ou apagado no próprio lugar, porque não há nada a proteger; um horário já em vigor passa em vez disso a fechar-se na véspera da data a partir de quando a alteração deve valer (`effective_from`, pedido explicitamente ao professor) e a abrir uma linha nova a partir dessa data. A linha antiga fica exactamente como estava — mesmo dia, mesma hora, mesmo período —, com as suas próprias `Lesson` a continuar a apontar para ela; se já tinha um fim marcado antes dessa véspera, esse fim nunca é esticado, abrindo de propósito um intervalo em que nenhuma das duas versões está activa. Remover um horário já em vigor deixa igualmente de ser um apagar: a linha fecha-se em vez de ser destruída, preservando as aulas que aponta para ela. `MaterializeLessonsForRange` não precisou de mudar nada — já lia cada horário pelos seus próprios `starts_on`/`ends_on`, pelo que a fronteira entre a versão antiga e a nova é respeitada automaticamente, incluindo a meio de uma semana.

  **O caso do horário cujo próprio início é hoje.** Um horário que só entrou em vigor hoje e ainda não produziu nenhuma aula não tem histórico nenhum a proteger — comporta-se exactamente como um horário futuro: editável e apagável no próprio lugar, sem pedir `effective_from`. Assim que existe pelo menos uma aula de hoje sob esse horário, a alteração passa a exigir `effective_from`, que só pode entrar em vigor a partir de amanhã — nunca hoje, o que reescreveria a aula já criada —, com uma mensagem própria a explicar porquê em vez da mensagem genérica de "início da versão atual". Remover esse horário deixa de ser recusado: a linha fecha-se exactamente em hoje (e não em "hoje menos um dia", que produziria uma data de fim anterior à de início), preservando a aula de hoje e impedindo qualquer nova ocorrência a partir de amanhã.

## [0.72.1] — 2026-08-25

### Fixed

- **O tipo de acontecimento "Outro" passa a aparecer como "Data relevante" em todo o Calendário do Ano Letivo.** "Outro" descrevia mal um acontecimento deliberadamente amplo — uma data que importa para a organização do professor sem ser reunião, atividade ou visita de estudo, e sem implicar ausência de aulas. O valor interno (`other`) mantém-se, pelo que os acontecimentos já existentes deste tipo continuam a funcionar e passam automaticamente a mostrar a nova designação, sem qualquer migração.

- **Os marcos de fim das atividades letivas importados do calendário escolar ganham títulos completos.** "Fim 9.º ano" passa a "Fim das atividades letivas — 9.º ano", e o mesmo para os restantes agrupamentos de anos de escolaridade e ciclos identificados no documento — nunca inventando um nível de ensino que o ficheiro não mencione.

## [0.72.0] — 2026-08-25

### Added

- **"Sugerir feriados nacionais" propõe os treze feriados nacionais portugueses do ano letivo selecionado — nunca os grava sem confirmação.** Dez em data fixa e três presos à Páscoa (Sexta-Feira Santa, Domingo de Páscoa, Corpo de Deus, calculados por aritmética própria e verificados contra o calendário escolar real já usado nesta aplicação), filtrados às datas que realmente caem dentro do ano letivo. Nunca inclui Carnaval, feriados municipais ou regionais — dependem da escola ou da região, e não são um facto nacional. Cada sugestão mostra o seu estado antes de o professor decidir: novo, já existente, designação diferente (a mesma data, um nome diferente do que já lá está — sem nunca criar uma segunda linha), ou conflito.

### Fixed

- **Feriados iguais deixam de poder ser criados duas vezes por vias diferentes.** A regra que decide se um feriado ou uma interrupção "já existe" — pela data e pelo tipo, nunca pelo texto do título — deixou de estar só dentro da importação do calendário escolar e passou a ser a mesma para todos os caminhos: criar à mão, sugerir feriados nacionais, e importar. Um feriado sugerido e confirmado não volta a aparecer como novo ao importar o calendário da escola, e vice-versa; a proveniência de um registo (manual, sugerido, importado) nunca é reescrita só porque uma segunda via reconheceu a mesma data.

## [0.71.1] — 2026-08-25

### Fixed

- **Feriados e interrupções ganham edição explícita, própria e independente do resto do ano letivo.** Até agora as linhas viviam sempre abertas em campos de texto dentro do formulário grande do ano, uma exceção nova caía no fundo de uma lista comprida, e o único "Guardar" — o do ano letivo — dizia, sem querer, que cada linha se gravava sozinha quando nenhuma se gravava. Cada exceção passa a ter os seus próprios três gestos: em repouso é texto, com "Editar" e "Eliminar"; a editar mostra os campos, com "Cancelar" (repõe o que estava gravado, sem pedir nada ao servidor) e "Guardar" (um pedido a sério, próprio, imediato). "Adicionar" mostra a nova linha no topo da lista, não no fundo, com foco automático na designação. Eliminar continua a pedir confirmação, com o mesmo diálogo das outras ações destrutivas da aplicação.

  **As datas de uma exceção passam a ser mais difíceis de errar.** Os campos limitam-se às datas do próprio ano letivo; a data de fim acompanha a de início enquanto forem o mesmo dia (evitando terminar por engano com um intervalo invertido) e deixa de a acompanhar assim que o professor escolhe deliberadamente um intervalo de vários dias. O servidor continua a validar tudo de novo, e as mensagens de erro passam a nomear o campo em português, nunca uma chave técnica como `exceptions.4.title`.

  Os períodos do ano não mudaram — continuam no mesmo formulário, com o mesmo "Guardar ano letivo" de sempre.

## [0.71.0] — 2026-08-25

### Added

- **O Calendário do Ano Letivo passa a deixar importar o calendário escolar publicado pela escola, em Excel.** "Importar calendário da escola" fica junto de "Novo acontecimento", na vista de Mês — sem menu novo. O ficheiro é lido em memória e esquecido: nada é escrito enquanto o professor não rever, linha a linha, o que foi encontrado e confirmar explicitamente. Cada item aceite vai para a sua fonte canónica de sempre — datas de semestre para "Estrutura do Ano Letivo", feriados e interrupções para o domínio criado nesta mesma fase, o que não é classificável com segurança para um acontecimento genérico — e nada é copiado para um sítio novo só por ter sido importado.

  **Nunca uma escolha silenciosa.** Um calendário real trouxe um caso concreto: o 2.º Semestre termina em datas diferentes consoante o ciclo (4, 11 ou 30 de junho). A aplicação não escolhe por adivinhação — mostra as três datas lado a lado e obriga a uma escolha explícita antes de a linha poder ser confirmada; deixá-la por escolher não bloqueia as restantes linhas do ficheiro.

  **Cada linha tem o seu próprio estado, nunca um ficheiro tudo-ou-nada**: novo, já existente (nada a fazer), alterado (mostra o valor atual e o do documento, lado a lado, nunca substituído em silêncio), em conflito, ou fora do ano letivo selecionado. Reimportar o mesmo ficheiro duas vezes não duplica nada — a segunda pré-visualização mostra tudo como já existente.

  **Nada do que não seja claramente reconhecível é descartado.** Um item datado que o documento não permite classificar com confiança fica proposto como acontecimento genérico, por aceitar ou rejeitar — nunca silenciosamente ignorado, e nunca forçado a uma categoria que diria algo que o documento não diz.

## [0.70.1] — 2026-08-25

### Fixed

- **A materialização de aulas passa a respeitar feriados, interrupções letivas e dias não letivos.** Até agora um `RecurringLessonSlot` gerava sempre uma `Lesson` na sua data, mesmo caindo em cima de um feriado recém-marcado. A regra vive no único sítio por onde toda a materialização passa (`MaterializeLessonsForRange`), pelo que se aplica a todos os caminhos de uma só vez — o de "Aulas e Sumários" incluído — e não distingue as três espécies de exceção: todas impedem igualmente a criação da aula. O `RecurringLessonSlot` em si nunca é tocado — a rotina sobrevive ao feriado intacta, e o dia seguinte volta a criar aula normalmente; e nenhuma `Lesson` já existente é apagada ou alterada por esta regra, mesmo que a exceção que a passou a cobrir só tenha sido criada depois.

## [0.70.0] — 2026-08-25

### Added

- **"Estrutura do Ano Letivo" passa a ter um sítio próprio para feriados, interrupções letivas e dias não letivos — e o Calendário do Ano Letivo passa a mostrá-los.** Até agora estas datas não tinham fonte canónica nenhuma na aplicação: não são uma avaliação, não são a estrutura do ano em si, e marcá-las como um acontecimento pessoal (`CalendarEvent`) confundiria «isto impede uma aula» com «isto é uma reunião às 18h», que nunca impede nada. Passam a ter modelo próprio (`AcademicCalendarException`), editado exactamente onde os semestres já são editados — no mesmo formulário, pela mesma pessoa, sob a mesma política — e nunca num menu novo.

  **Três espécies, e só três: feriado, interrupção letiva, dia não letivo.** Um dia só é `starts_on === ends_on`, a mesma convenção que os acontecimentos já usam; uma interrupção de vários dias é um intervalo, não vários registos soltos.

  **É estrutura do ano, e não de um professor.** Ao contrário de um acontecimento (`user_id`, pessoal), uma exceção letiva é da organização inteira — tal como um semestre — e por isso não tem dono: quem pode alterar os períodos do ano pode alterar isto, e mais ninguém.

  **No Calendário, nunca se confunde com um período nem com um acontecimento.** Um dia não letivo ganha um tom cinzento tracejado — deliberadamente fora da paleta de cor dos semestres — e ícone e etiqueta próprios («FERIADO», «INTERRUPÇÃO», «NÃO LETIVO»); uma interrupção de onze dias é dita uma vez só, onde começa, e não onze vezes repetida. Quando um dia é simultaneamente de um período e de uma exceção — 21 de dezembro é 1.º Semestre e é also Interrupção de Natal — o facto operacionalmente relevante desse dia é que não há aula, e é essa a cor que a célula mostra; o período continua dito, com todas as letras, na faixa acima da grelha.

- **Os tons dos semestres no Calendário passam a ser um por período, e não um só para todos.** Setembro e março deixavam de se distinguir um do outro por cor; cada período (pela sua própria `sequence`, nunca pela ordem em que calhou vir numa lista) passa a ter o seu próprio tom muito pálido — três ao todo, para um ano de trimestres não ficar sem cor no terceiro — reutilizado de forma idêntica na faixa do mês, na grelha por dia e na vista de Ano, para as três nunca poderem descrever o mesmo dia de maneiras diferentes.

### Fixed

- Corrigida uma instabilidade pré-existente e documentada em `AcademicYearFactory`: o rótulo aleatório de um ano letivo gerado por fábrica podia colidir com o literal `"2026/2027"` escrito à mão em dezenas de testes, porque `unique()` só evita colisões fábrica-contra-fábrica e nunca fábrica-contra-literal. O intervalo de anos gerados passou de 2020–2070 para 2040–2090, deixando de poder colidir com qualquer ano escrito à mão neste projeto.

## [0.69.6] — 2026-08-25

### Fixed

- **As turmas do "Horário do Professor" deixam de poder partilhar tom por acaso.** O tom saía de uma dispersão do `ulid` de cada turma sozinho — estável, mas cego às outras turmas da página — e com cinco turmas visíveis chegou a acontecer duas ficarem com exactamente a mesma cor, com quatro tons por usar ao lado. A atribuição passa a olhar para o conjunto inteiro de turmas visíveis de uma vez: enquanto couberem na paleta de seis tons, cada uma leva um tom só seu; só a partir da sétima é que os tons voltam a repetir-se. Continua determinística e independente da ordem em que os blocos aparecem — o mesmo conjunto de turmas dá sempre o mesmo mapa de cores.

## [0.69.5] — 2026-08-25

### Fixed

- **As turmas do "Horário do Professor" ganham um sinal visual discreto, para se distinguirem mais depressa ao correr a semana com os olhos.** Cada bloco de aula passa a ter uma barra fina na margem esquerda e uma pequena cápsula em torno do nome da turma, ambas num tom pastel de baixa saturação — nunca cores fortes, nunca uma turma por cor viva. O tom sai do identificador estável da turma (`ulid`), nunca da posição do bloco na lista: a mesma turma tem sempre o mesmo tom, em qualquer dia da semana, em qualquer semana, e nas três leituras da página (dias úteis, fim de semana, agenda de ecrã estreito). A hora, a disciplina e o fundo do bloco continuam tão neutros como sempre; "Sem aulas" continua sem qualquer acento; o nome da turma continua escrito em texto — a cor é reforço, nunca o único identificador.

## [0.69.4] — 2026-08-25

### Fixed

- **O tom estrutural do Calendário deixa de parecer cinzento e passa a bege de papel quente.** O `stone` da ronda anterior cumpria "não mandar na página", mas deixava de se ver — lia-se como um cinzento sujo, quase invisível. Passa a `amber-50` (papel quente, não o âmbar saturado da "Visita de estudo": aquele é moldura e texto de peso 600/700, este é só um enchimento pálido de peso 50, com moldura neutra). Os dois semestres de um ano continuam a partilhar o mesmo tom — nunca uma cor por período — e distinguem-se sempre pelo nome e pelas datas.

- **A faixa de período da vista Mês deixa de ser uma pastilha solta e passa a uma faixa estrutural a sério.** Uma tira baixa e larga, do tamanho da grelha logo por baixo, com o novo bege — em vez das pequenas pastilhas que antes flutuavam soltas e eram fáceis de não ver. Quando dois períodos tocam o mesmo mês, ambos aparecem dentro da mesma faixa, separados por um traço vertical desenhado (mais pesado do que o "·" que já separava o nome de um período das suas próprias datas).

- **A célula do dia deixa de repetir o nome do período que a faixa já diz.** O dia em que um semestre começa mostrava "1.º Semestre" também dentro da própria célula — a um passo de uma faixa que já diz "1.º Semestre · desde 11/09" com muito mais peso, sobre a grelha inteira. Essa repetição foi removida; a grelha do mês fica só com os dias, as avaliações e os acontecimentos.

## [0.69.3] — 2026-08-25

### Fixed

- **O mês que se está a ver passa a ser a coisa mais forte do cabeçalho do Calendário.** "Outubro de 2026" vivia a meio de uma linha esbatida — "Outubro de 2026 · 2026/2027 · 3 avaliações · 4 acontecimentos" — e a primeira pergunta de quem abre um calendário ("em que mês estou?") era a mais difícil de responder da página. O mês passa a título grande do cabeçalho, com a navegação entre meses agrupada ao seu lado numa moldura própria — visualmente distinta do seletor Mês/Ano, que é outra pergunta — e o resto do contexto (ano letivo, contagens) fica pequeno e esbatido, a seguir. `?month=`, navegação anterior/seguinte/início do ano e o regresso ao mesmo mês a partir do Ano ou de uma avaliação continuam exatamente como estavam.

- **A faixa estrutural da vista Mês deixa de ficar presa ao primeiro período do ano.** Mostrava sempre o intervalo completo do período que tocasse a grelha, incluindo os dias de preenchimento dos meses vizinhos — o que nunca chegou a mostrar o semestre errado, mas também nunca dizia a verdade sobre o mês em si: Setembro mostrava "1.º Semestre · 11/09 – 29/01" como se o mês inteiro lhe pertencesse, quando o semestre só abre a 11. A faixa passa a responder pelos limites reais do mês visível — e não da grelha — com a mesma frase "desde"/"até" que a vista Ano já usava para o mesmo problema, através de uma única função partilhada entre as duas vistas (`calendar.ts`), para nunca mais poderem descrever o mesmo mês de duas maneiras diferentes. Dois períodos a tocar o mesmo mês aparecem os dois; um mês que nenhum período toca não mostra faixa nenhuma.

- **O fundo azul que cobria a grelha do mês e os cartões da vista Ano dá lugar a um tom bege muito discreto, e um só.** Cada célula do dia levava um fundo cheio com a cor do período em que caía — um arco-íris de seis cores repartidas por índice — e o mês inteiro ficava pintado só por se estar a meio de um semestre: a estrutura do ano a mandar na página em vez de a servir de contexto. A grelha do mês fica neutra (o período continua nomeado por texto onde começa); os cartões da vista Ano só recebem tom quando um período os cobre de uma ponta à outra, e nunca uma cor por período — um só tom `stone`, discreto e de baixa saturação, propositadamente longe do âmbar já usado pela "Visita de estudo" e pelo acento da marca. A identidade do período continua a nunca depender só da cor: o nome, e agora o "desde"/"até", estão sempre escritos ao lado.

## [0.69.2] — 2026-08-25

### Fixed

- **Dez pontos de polimento no "Calendário do Ano Letivo" e no elemento de avaliação, encontrados na validação manual real das Fases 5.1–5.3.** Nenhum toca na arquitetura, nos dados ou no comportamento já aprovados — só na forma como são apresentados.

  **Um acontecimento com hora passa a mostrar essa hora no cartão do mês** — "REUNIÃO · 16:30" em vez de só "REUNIÃO" — e não só no painel de detalhe. Um acontecimento de dia inteiro continua sem hora nenhuma, verdadeira ou inventada.

  **Eliminar um acontecimento deixa de abrir a caixa nativa do navegador** ("lapis.test diz…") **e passa a perguntar dentro do próprio painel**, com o mesmo desenho das outras confirmações destrutivas da aplicação: "Eliminar acontecimento? «Reunião de Departamento» será eliminada. As avaliações e a estrutura do ano letivo não serão afetadas." — Cancelar volta ao formulário sem pedir nada ao servidor; só Eliminar o faz.

  **A faixa de um período deixa de repetir a sua própria espécie** — "1.º Semestre · Semestre · 11/09 – 29/01" passa a "1.º Semestre · 11/09 – 29/01" — nas vistas de Mês e de Ano.

  **A vista de Ano deixa de chamar "períodos" a um ano de semestres.** O resumo passa a nomear a estrutura real do ano — "2 semestres", "3 períodos", "1 trimestre" — lida do tipo canónico de cada período (`AcademicPeriodKind`) e não adivinhada; um ano com tipos misturados usa o nome neutro "período", nunca inventado.

  **Um mês deixa de ser pintado inteiro com a cor de um período que só o toca em parte.** Setembro, quando um semestre só começa a 11, já não aparece com a cor desse semestre do dia 1 ao 30 — só um mês inteiramente coberto por um único período recebe a sua cor; um mês de transição fica neutro e diz por escrito onde o período realmente começa ou acaba ("1.º Semestre desde 11/09", "1.º Semestre até 29/01"), e um intervalo sem período nenhum deixa de ser atribuído a um vizinho por engano.

  **Abrir uma avaliação a partir do Calendário passa a oferecer "← Voltar ao Calendário", para o mesmo mês de onde se partiu** — em vez de sempre "← Voltar à turma" — pelo mesmo mecanismo de endereço (`?from=…`) que "Avaliações" já usa, sem qualquer novo destino aceite do lado do servidor.

  **A data de uma avaliação passa a aparecer em português — "13/09/2026"** — em vez do formato técnico "2026-09-13", nos dois sítios da página em que aparecia.

  **A descrição do formulário de acontecimentos deixa de prometer uma regra de privacidade em texto de utilizador**, e passa a dizer simplesmente o que se pode lá registar.

  **O formulário de acontecimentos ganha um "Cancelar" explícito**, ao lado do botão principal, em criação e em edição — o X do painel continua a funcionar exactamente como antes.

  **Os tracinhos junto de "3 avaliações", na vista de Ano, foram retirados**: repetiam em desenho, com um tecto de seis, o número que já estava escrito ao lado — não distinguiam período nem espécie, e não diziam nada que o número não dissesse melhor.

  A checklist de turmas do formulário de acontecimentos mantém-se como está: não existe no projeto nenhum componente de seleção múltipla pesquisável para reutilizar, e construir um de propósito para este polimento ficaria fora do âmbito — regista-se como dívida de UX para quando o número de turmas por professor o justificar.

## [0.69.1] — 2026-08-25

### Fixed

- **"Horário do Professor" deixa de deslocar a sexta-feira para uma linha à parte só porque a quinta está vazia.** A grelha desta página, em ecrã largo, distribuía apenas os dias com aulas por um número de colunas que acompanhava a largura do ecrã — e num professor com aulas a segunda, terça, quarta e sexta (sem quinta), a sexta-feira caía na linha seguinte assim que a grelha só tinha espaço para três colunas na mesma linha, quebrando o modelo mental de uma semana lida de uma vez.

  **A semana passa a ser sempre cinco colunas fixas — segunda a sexta —, por esta ordem e nesta posição.** Um dia sem aulas mostra "Sem aulas" em vez de desaparecer, e nada é criado por trás desse rótulo: continua a ser uma página que só lê, tal como já era. Sábado e domingo, quando têm mesmo aulas, aparecem numa linha à parte por baixo — não têm coluna garantida, porque a teriam de ter vazia em todas as semanas de todos os professores para servir os poucos que lá lecionam. Em ecrã estreito mantém-se a leitura anterior: só os dias que têm mesmo aulas, em lista.

## [0.69.0] — 2026-08-25

### Added

- **O "Calendário do Ano Letivo" passa a deixar marcar os acontecimentos que não têm sítio nenhum onde viver.** Até agora o calendário mostrava a estrutura do ano e as avaliações — duas coisas que já existiam noutras páginas e que ele apenas juntava — e não havia forma de lá pôr uma reunião de conselho de turma, a semana da leitura ou uma visita de estudo. Não havia porque essas coisas não existiam em lado nenhum da aplicação: não são um elemento de avaliação, não são um período do ano letivo e não são uma aula. Passam a existir, e a nascer no único sítio onde fazem sentido, que é o próprio calendário.

  **Quatro espécies, e só quatro: reunião, atividade, visita de estudo e "outro".** O conjunto é fechado de propósito. Cada uma destas quatro é uma coisa marcada numa data que não tem casa noutro sítio; o que já tem casa — uma avaliação, um período, uma aula — continua a ser criado e alterado na sua própria página, e não é duplicado aqui. Um tipo fora destes quatro é recusado, e não aceite "por agora".

  **Cada acontecimento pode ter uma data só ou várias, uma hora marcada ou o dia inteiro, e nenhuma, uma ou várias turmas.** A data de fim é opcional: em branco, o acontecimento fica no mesmo dia. Sem hora nenhuma, é um dia inteiro — a ausência de hora é informação, e não uma hora que ficou por escrever. Um acontecimento de vários dias aparece em cada um dos dias que atravessa, e não só no primeiro. As turmas que se podem associar são as que o próprio professor leciona, pela mesma regra que as Turmas e o "Horário do Professor" já usam: a turma de um colega é recusada com uma mensagem, e nunca aceite em silêncio e deixada de fora sem se dizer nada.

  **Cria-se por um botão que está sempre à vista.** "Novo acontecimento" está na vista de Mês, fora da grelha, e funciona sozinho — não é preciso descobrir que se pode carregar num dia. Carregar no número de um dia é um atalho por cima disso, que abre o mesmo formulário já com aquela data. Cada acontecimento marcado no calendário abre, ao ser carregado, o mesmo formulário preenchido, com "Guardar alterações" e "Eliminar"; eliminar pede sempre confirmação primeiro.

  **Um acontecimento é pessoal de quem o criou.** Só o professor que o marcou o vê, e só ele o altera ou elimina — o de um colega não é apenas não-editável: não aparece de todo. Não é um calendário institucional partilhado, e não é um esquecimento: é o que esta primeira versão faz, pela mesma regra que as sequências de aulas já seguem.

  **Eliminar um acontecimento elimina um acontecimento, e mais nada.** As avaliações, a estrutura do ano letivo e o horário têm ciclos de vida inteiramente próprios e não são tocados — a única outra coisa que desaparece são as ligações às turmas daquele acontecimento, que sem ele não querem dizer nada. As turmas, essas, ficam. Isto está coberto por teste que conta os elementos de avaliação, os períodos, as aulas, as aulas recorrentes e as turmas antes e depois da eliminação: agora que estas coisas se veem todas na mesma página, é precisamente aí que seria fácil passar a tratá-las como se fossem a mesma coisa.

  **Uma avaliação continua a ser o mais forte da página, e a diferença nunca é só de cor.** A escada é deliberada: uma avaliação tem o tratamento mais carregado; uma reunião fica num peso intermédio; uma atividade e uma visita de estudo leem-se bem sem competir com as avaliações; e o "outro" é o mais discreto de todos. Nenhuma das quatro se distingue das outras — nem de uma avaliação — apenas pela cor: cada uma traz sempre o seu ícone e a sua etiqueta escrita ("REUNIÃO", "ATIVIDADE", "VISITA", "OUTRO"), pelo que a página continua legível num ecrã monocromático, num ecrã de fraco contraste e para quem não distingue as cores. As faixas dos períodos continuam a ser estrutura — sem moldura, sem ícone, sem peso — exatamente como estavam. Não há aqui escolha de cores nem personalização, e isso não é um esquecimento: uma cor à escolha de cada um tornaria impossível garantir justamente isto.

  **Num dia cheio, o limite passou a contar as duas coisas juntas.** Um dia com duas avaliações e três acontecimentos está exatamente tão cheio como um dia com cinco avaliações: a célula mostra os três primeiros itens e um "+N mais" que abre o resto — o mesmo mecanismo de sempre, agora a contar tudo, e não um segundo mecanismo ao lado do primeiro. Em ecrã estreito, a agenda do mês lista também os acontecimentos, com a hora ou "dia inteiro" e as turmas associadas.

  **A vista de Ano conta-os, e continua a não os enumerar.** Cada mês mostra quantos acontecimentos o atravessam, ao lado da contagem de avaliações que já mostrava e distinguida dela por ícone e por palavra. É uma vista sinóptica, e lê-los um a um é o que a vista de Mês faz, a um clique de cada mês. Um acontecimento que atravessa a fronteira entre dois meses conta nos dois, porque é uma coisa que acontece nos dois.

  **Abrir o calendário continua a não escrever absolutamente nada.** O calendário passou a ter tabela própria, e por isso passou a ser possível escrever nela sem querer: um acontecimento só nasce de um pedido explícito do professor, nunca de se olhar para a página, e o teste que já contava as aulas, as aulas recorrentes e os elementos de avaliação antes e depois de cada pedido passou a contar também os acontecimentos. Uma sessão de suporte pode ver o calendário — olhar não muda nada —, mas não pode criar, alterar nem eliminar um acontecimento em nome de quem está a ser ajudado.

## [0.68.0] — 2026-08-25

### Added

- **"Calendário do Ano Letivo" deixa de ser um marcador e passa a ser uma página a sério, com vista de Mês e vista de Ano.** Até agora a entrada existia no menu mas não levava a lado nenhum: a estrutura do ano — os períodos e os semestres — só se via na página onde é definida, e as avaliações marcadas só se viam numa lista ordenada por data. Faltava o sítio onde as duas coisas se leem juntas, que é como um professor pensa o ano: "em que período estou, e o que está marcado à minha frente".

  **A vista de Mês** mostra o mês inteiro em grelha, de segunda a domingo, com os dias dos meses vizinhos que completam a primeira e a última semana. Cada dia mostra o período do ano letivo em que cai — como faixa discreta, com o nome escrito onde a faixa começa e onde muda, e não repetido em trinta células — e as avaliações marcadas nesse dia, cada uma com o título, a turma e o tipo, e cada uma a ligar à sua própria página. Num dia com muitas avaliações a célula não cresce sem fim: mostra as três primeiras e um "+N mais" que abre o resto e volta a fechar. Navega-se para o mês anterior e para o seguinte, e há sempre a forma de voltar ao ponto de partida. Em ecrã estreito a grelha dá lugar a uma agenda do mês, dia a dia, como a vista semanal de "Aulas e Sumários" já resolve o mesmo problema.

  **A vista de Ano** mostra o ano letivo todo de uma vez: os períodos como faixas, com o seu tipo, as suas datas e quantas avaliações caem em cada um, e os meses do ano com a contagem de avaliações de cada um. É uma vista sinóptica e por isso não enumera as avaliações uma a uma — essa lista já existe em "Elementos de Avaliação", e cem linhas aqui enterrariam justamente aquilo que só esta vista mostra, que é a forma do ano. Cada mês liga à sua própria vista de Mês. As duas vistas são dois endereços, e não dois estados de uma só página: cada uma pode ser guardada nos favoritos e o botão de voltar do navegador funciona entre elas.

  **Uma avaliação nunca se confunde com a estrutura do ano, e a diferença não é só de cor.** Uma faixa de período não tem moldura nem ícone e escreve-se em texto discreto; uma avaliação tem moldura, ícone e peso de texto. A distinção mantém-se num ecrã monocromático e para quem não distingue as cores — e é uma só, deliberada, igual nas duas vistas, sem qualquer opção de personalização.

  **O mês em que o calendário abre segue uma regra simples.** Se hoje cai dentro do ano letivo selecionado, abre no mês de hoje; se não cai — um ano já terminado, ou ainda por começar — abre no primeiro mês desse ano, em vez de mostrar um mês de hoje corretamente vazio.

  **Nada é criado nem alterado por se olhar para o calendário.** Ao contrário da vista semanal de "Aulas e Sumários", que materializa deliberadamente as aulas da semana que mostra, aqui abrir a página, mudar de mês ou atualizar não escreve absolutamente nada — nem uma aula, nem uma aula recorrente, nem um elemento de avaliação — e isso está coberto por teste que conta as três tabelas antes e depois de cada pedido. O calendário não tem tabela própria: lê os períodos onde eles já vivem e as avaliações pela data em que já estão marcadas, sem duplicar nem uma coisa nem outra. Só aparecem as avaliações das turmas que o próprio professor leciona, pela mesma regra que as Turmas e o "Horário do Professor" já usam.

  **As aulas não aparecem aqui, de propósito.** Essa pergunta — "que aulas tenho, quando e onde" — é a do "Horário do Professor", que a responde desde a versão anterior. O calendário responde a outra: "o que é relevante no meu ano". Mostrar as aulas nos dois sítios faria do calendário uma cópia do horário, e por isso não há aqui nem uma aula, nem uma contagem de aulas, nem um indicador de carga. Também não há feriados, interrupções nem reuniões: esses dados ainda não existem na aplicação, e inventar espaço vazio para eles seria prometer o que não está feito.

  **Um ano sem períodos ou sem avaliações continua a dar um calendário correto**, com os seus dias reais e uma indicação de onde se criam os períodos — nunca uma página em branco, e nunca conteúdo inventado para a encher. Uma organização acabada de criar, ainda sem ano letivo nenhum, também não vê um erro: vê o que lhe falta fazer.

### Changed

- **A entrada "Calendário do Ano Letivo" no menu passa a levar à página real.** Era o último marcador do grupo "Organização do Ano Letivo" e apontava para a página "em construção"; passa a apontar para a vista de Mês, no mesmo endereço em que o marcador respondia — quem tenha guardado essa morada nos favoritos continua a chegar ao sítio certo, agora com a página verdadeira. A chave, o módulo, a legenda, a descrição e a posição da entrada ficam exatamente como estavam, e nada muda quanto a quem a vê: a capacidade comercial que a protege existia desde muito antes de haver página por trás dela. "Estrutura do Ano Letivo" e "Horário do Professor" ficaram intocados no mesmo grupo.

## [0.67.0] — 2026-08-25

### Added

- **"Horário do Professor" passa a ser um sítio a sério, e não um botão escondido dentro das Turmas.** Até agora o horário de um professor só existia turma a turma: para saber como era a sua semana inteira era preciso abrir as turmas uma a uma e juntar os blocos de cabeça. Passa a haver uma página própria — "Organização do Ano Letivo → Horário do Professor" — que mostra de uma vez todas as aulas recorrentes de todas as turmas que leciona, agrupadas por dia da semana, com hora de início e de fim, turma e disciplina. Em ecrã largo lê-se como uma semana, uma coluna por dia; em ecrã estreito as colunas empilham-se numa lista agrupada por dia, como a vista semanal de "Aulas e Sumários" já resolve o mesmo problema. Só aparecem os dias em que há mesmo aulas: um sábado vazio não é informação. Cada bloco liga à página da sua turma, no sítio onde esse horário se edita.

  **Os dois caminhos de configuração passam a estar onde o horário se lê.** A mesma página oferece, por baixo da semana, as duas formas que já existiam de preencher um horário: importar o PDF do horário exportado pela escola, e configurar à mão, turma a turma. Nenhuma das duas mudou — são as mesmas rotas, o mesmo importador e o mesmo editor de aulas recorrentes de sempre. Quem ainda não tem horário nenhum não vê uma grelha vazia nem um erro: vê uma explicação clara de que pode importar o PDF ou definir os blocos à mão, com os dois caminhos ali mesmo.

  **A página não escreve absolutamente nada.** Ao contrário da vista semanal de "Aulas e Sumários", que cria deliberadamente as aulas da semana que mostra, um horário é a regra e não as suas ocorrências: abrir esta página não cria nem uma aula recorrente nem uma aula, e isso está coberto por teste que conta as duas tabelas antes e depois. O mecanismo de horários, o importador de PDF e o editor manual ficaram byte a byte como estavam. As Turmas mantêm o seu próprio atalho "Configurar horários", por decisão de produto: quem está dentro de uma turma continua a configurar o horário dali.

### Changed

- **O menu ganha "Organização do Ano Letivo", onde o ano letivo passa a estar todo junto.** O grupo "Organização do ano" passa a chamar-se "Organização do Ano Letivo" e reúne, por esta ordem, o "Calendário do Ano Letivo", a "Estrutura do Ano Letivo" e o "Horário do Professor" — o calendário do ano, a sua estrutura, e a semana do professor dentro dele. "Aulas e Sumários" mantém-se no mesmo grupo, por baixo.

  **"Estrutura do Ano Letivo" mudou de grupo e mais nada.** Vinha de "Configuração", onde estava apenas porque esse grupo existiu primeiro: definir anos letivos, disciplinas e períodos é organizar o ano. A rota (`academic-years.index`), o controlador, as políticas e a disponibilidade em todos os planos ficam exatamente como estavam — um professor do plano Base alcança as mesmas entradas, pela mesma ordem, debaixo de um título diferente. Como esta entrada está disponível em qualquer plano, o grupo deixa de desaparecer para quem não tem o plano Pro: passa a mostrar-se com as entradas a que esse plano tem direito.

  **"Agenda do Ano Letivo" passa a ler-se "Calendário do Ano Letivo", e continua a ser um marcador.** Só a legenda mudou; a chave, o módulo e a capacidade comercial mantêm-se intocados, e nenhuma página foi inventada por trás dela — a página real é construída numa fase seguinte.

## [0.66.9] — 2026-08-25

### Fixed

- **A pontuação já não fica cortada na caixa da grelha de correção.** Um valor escrito à mão como "10,25" cabia mal na caixa anterior (64px, a maior parte tomada pelo espaço reservado às setas) e, alinhado à direita, o excesso ficava simplesmente invisível em vez de forçar a caixa a crescer — o professor via "10,2" mesmo tendo escrito "10,25". A caixa passa de 64 para 80px; as setas continuam a saltar de 0,5 em 0,5, a escrita manual continua livre, e o alinhamento à direita das setas mantém-se exatamente como ficou na correção anterior.

## [0.66.8] — 2026-08-25

### Fixed

- **As setas de cotação, na grelha de correção, passam a avançar de 0,5 em 0,5.** O intervalo herdado da criação do elemento de avaliação era de um quarto de ponto (0,25) — coerente ali, onde as cotações se distribuem por questões, mas estranho ao dar uma nota, onde a prática habitual são meios pontos. As setas passam a percorrer 0 → 0,5 → 1 → 1,5 → ..., sempre travadas na cotação máxima da questão. Escrever a nota diretamente no campo continua a aceitar qualquer valor, incluindo frações menores que 0,5 — só o comportamento das setas mudou.

## [0.66.7] — 2026-08-24

### Fixed

- **As setinhas das cotações, na grelha de correção, deixam de parecer que saltam de sítio.** A caixa de cotação de cada questão tem largura fixa e as setas de incremento do navegador estão encostadas à sua margem direita interior — mas o número estava centrado. Bastava a cotação passar de "5" para "12.5" para os dígitos deslizarem para a esquerda e para a direita dentro da caixa, enquanto as setas ficavam paradas: lido de relance numa grelha inteira, é a posição relativa que muda, e o efeito é o de setas que dançam de célula para célula. O número passa a ser alinhado à direita, com espaço reservado para as setas não ficarem por baixo dos dígitos: o último algarismo fica sempre no mesmo sítio, seja qual for a cotação, e a relação entre número e setas deixa de variar.

  **As setas nativas mantêm-se de propósito.** O pedido era uma posição estável, não a sua remoção — e a grelha já responde às teclas de seta para incrementar, pelo que continuam a ser um recurso a sério e não decoração. A largura da caixa não mudou, e as aparências condicionais — a moldura vermelha de cotação acima do máximo, e o estado desativado — continuam a compor-se corretamente com o novo alinhamento.

### Fixed

- **"Criação simples" deixa de ficar inacessível num elemento de avaliação acabado de abrir.** O relato existia desde a 0.62.1, onde uma auditoria não o conseguiu reproduzir e o deu como não confirmado. Reproduz-se, e a receita é mais simples do que a que então se tentou: abrir um novo elemento de avaliação, **não** marcar nenhum domínio, carregar em "Criação avançada" e tentar voltar logo a seguir a "Criação simples" — sem ter tocado em mais nada. O botão de regresso está desativado. Foi por isso que os testes de regressão de então não apanharam nada: todos marcavam um domínio antes de mudar de modo, e essa marcação preenche os domínios de cada questão pelo caminho, contornando sem querer exatamente a condição que falha na prática.

  **A causa: a verificação de regresso misturava duas perguntas diferentes.** Uma é "a estrutura ainda cabe no formulário curto?" — um único grupo sem nome, questões Q1, Q2, Q3… por ordem, sem títulos próprios e sem bónus. Essa é a pergunta certa, porque é ela que diz se voltar atrás esconderia algo que o professor construiu no modo avançado. A outra é "o formulário já está completo?" — nomeadamente, já foi escolhido algum domínio. Essa é uma questão do momento de submeter, não do momento de mudar de modo; e como um elemento novo começa **sempre** sem domínios, a segunda pergunta reprovava logo à partida um formulário onde nada tinha ainda sido construído. As duas condições relativas a domínios saíram da verificação de modo; todas as verificações estruturais ficaram exatamente como estavam.

  **Nada passou a poder ser submetido incompleto.** A exigência de pelo menos um domínio por questão continua onde sempre esteve e não depende desta verificação: no cliente, o botão "Preparar grelha de correção" continua desativado enquanto faltar um domínio; no servidor, `InstrumentRequest` continua a exigir `min:1` domínios por questão numa submissão real. Só o movimento entre os dois modos, com o formulário ainda por completar, deixou de estar bloqueado. Uma estrutura genuinamente incompatível — um segundo grupo, uma questão com título próprio — continua a impedir o regresso, com a mesma mensagem e sem perder dados, agora coberta por testes nos dois sentidos.

### Fixed

- **As datas em português deixam de aparecer com Maiúsculas A Meio Da Frase.** "Segunda-Feira, 14 De Setembro De 2026" não é português: escreve-se "Segunda-feira, 14 de setembro de 2026", com maiúscula apenas na primeira letra da frase. O texto produzido pela aplicação já estava correto — `Intl.DateTimeFormat('pt-PT', …)` devolve tudo em minúsculas, como deve ser; quem o estragava era a classe CSS `capitalize` aplicada por cima, que põe em maiúscula a inicial de **cada palavra**, incluindo as duas ocorrências de "de" e a metade do dia da semana a seguir ao hífen.

  A classe foi retirada da vista semanal e da página de uma aula, e a primeira letra passa a ser posta em maiúscula sobre o próprio texto, através de um utilitário partilhado (`capitalizeFirst`) em vez de a lógica ser repetida em cada sítio. O editor de aulas recorrentes tinha exatamente o mesmo defeito — dias da semana escritos à mão em minúsculas, apresentados com a mesma classe, tanto na lista de horários como no seletor de dia — e foi corrigido ao mesmo tempo, por ser o mesmo problema mesmo ao lado. Nenhum formato de data mudou: só a forma como é apresentado.

### Fixed

- **Sair de uma aula com o sumário por guardar passa a avisar, em vez de perder o texto em silêncio.** Nada nesta página se guarda sozinho: um sumário escrito a meio, umas notas do professor, um TPC — fechar o separador, atualizar a página ou carregar em qualquer ligação fazia desaparecer tudo sem uma palavra. Passa a haver aviso nos dois caminhos por onde se sai: o do navegador (fechar, atualizar, sair da aplicação) e o de dentro da própria aplicação, que nunca chega a passar pelo primeiro — carregar em "Voltar às aulas da semana", ou em qualquer outra ligação, pede confirmação antes de deixar o texto para trás, com o mesmo `confirm()` do navegador que o resto da aplicação já usa nas suas confirmações.

  **O aviso só aparece quando há mesmo algo por guardar.** É o próprio estado do formulário (`isDirty`) que decide — comparação com os valores com que a página abriu, e não uma bandeira própria a ser mantida à mão. Abrir uma aula e sair sem tocar em nada não pergunta nada. "Basear no sumário anterior" continua a ser só texto colocado no formulário, por guardar, e mantém-se exatamente como estava.

  **Guardar não é sair.** As submissões da própria página — "Guardar" e "Marcar como lecionada" — estão explicitamente isentas: seria absurdo interrogar o professor precisamente sobre o pedido que grava o trabalho. Depois de uma gravação bem sucedida o formulário volta a estar limpo por si só, pelo que o aviso não volta a aparecer logo a seguir a guardar; esse comportamento fica coberto por teste contra a biblioteca real, e não contra uma imitação dela, porque é dele que o aviso inteiro depende. Ambos os ouvintes são removidos quando se sai da página.

### Fixed

- **A ligação de saída de uma aula volta à semana dessa aula, não à página da turma.** Quem entra numa aula vem quase sempre da vista semanal e quer voltar exatamente para lá — continuar a preencher a aula seguinte, ver o que falta na semana. O botão "Voltar à turma" levava à página da turma, um sítio diferente daquele de onde se veio, obrigando a navegar de novo até à semana certa. Passa a ser "Voltar às aulas da semana" e aponta para `/lessons?week=` da segunda-feira da semana da própria aula.

  **A semana é calculada a partir da data da aula, não do caminho percorrido.** Nenhum parâmetro é passado a partir da vista semanal: essa solução só funcionaria para quem chegasse por aí, e cairia silenciosamente numa semana errada para quem entrasse por uma ligação direta, pelo histórico do navegador ou por qualquer outro caminho. A data da aula já está na página, por isso é dela que a semana sai — a segunda-feira da semana ISO correspondente, no calendário de Lisboa e não no de UTC, para que uma aula ao fim da tarde de domingo não seja empurrada para a semana seguinte. O formato produzido é exatamente o `YYYY-MM-DD` que a vista semanal já lê hoje.

### Fixed

- **Abrir a semana passa a mostrar logo as aulas do horário, sem "Preparar aulas desta semana" primeiro.** Um professor com o horário recorrente inteiramente configurado abria "Aulas e Sumários" e via uma semana vazia, com uma mensagem a dizer-lhe que carregasse num botão — o horário existia, as aulas é que ainda não tinham sido criadas. A vista semanal lia apenas aulas já materializadas e nunca olhava para as aulas recorrentes; só o botão manual as criava. Abrir uma semana passa agora a criar as aulas dessa semana automaticamente, antes de a lista ser lida, com a mesma ação idempotente de sempre (`MaterializeLessonsForWeek`) — as aulas que aparecem continuam a ser registos reais de aula, exatamente como já eram, e não uma pré-visualização por gravar.

  **A escrita está estritamente limitada à semana que está a ser vista.** Nunca ao ano letivo inteiro, nunca a uma semana vizinha: abrir a semana de 7 de setembro cria as aulas dessa semana e mais nenhuma, e só ao navegar para a semana seguinte é que as aulas dessa semana passam a existir. Como a criação assenta num `firstOrCreate` sobre um índice único real, reabrir a mesma semana as vezes que forem precisas não duplica nada nem toca no que já lá está — um sumário já escrito, uma aula já marcada como lecionada. Uma sessão de suporte (impersonação) continua a não escrever nada em nome do professor: vê a semana, mas não cria aulas.

  **Isto inverte deliberadamente um princípio anterior desta base de código** — "ler o horário nunca materializa aulas" — que estava explicitamente coberto por um teste. A decisão de produto mudou: a preparação da semana deixa de ser um passo burocrático que o professor tem de se lembrar de fazer. O teste foi reescrito para provar o comportamento novo (ler cria, limitado à semana, idempotente) em vez de ser apagado.

  **O botão manual não desaparece, passa a secundário.** Deixa de ser o passo obrigatório para as aulas existirem e passa a "Atualizar aulas desta semana", com peso visual menor: serve para quem acabou de editar o horário recorrente a meio da semana e quer vê-lo refletido de imediato, sem esperar por um novo carregamento da página. Continua a ser a mesma ação idempotente, pelo que não fazer nada é um resultado legítimo. O estado vazio deixa de dizer "carrega no botão" e passa a descrever o que de facto se passa: a semana não tem aulas no horário recorrente das turmas, ou ainda não há horário configurado.

### Fixed

- **"Importar horário" passa a "Configurar horários" — um único ponto de entrada para as duas formas de preencher o horário de uma turma.** O botão que a versão anterior deixou em Turmas só entrava na importação de PDF, dando a entender que essa seria a única forma de configurar aulas recorrentes — a edição manual, já existente na página de cada turma, continuava sem qualquer ligação direta a partir de Turmas. O botão passa agora a abrir um pequeno passo intermédio, "Configurar horários", com as duas opções lado a lado: "Importar PDF", que continua a levar exatamente à mesma importação de sempre, e "Configurar manualmente", com a lista das turmas do professor e uma ligação direta à secção de horário de cada uma. Nem o mecanismo de importação (leitura do PDF, correspondência de turmas, deteção de conflitos, confirmação) nem o editor manual de aulas recorrentes foram tocados — ambos continuam byte a byte os mesmos; só a forma de lá chegar mudou. Um horário importado continua totalmente editável à mão depois, exatamente como já acontecia.

## [0.66.0] — 2026-08-24

### Added

- **Importar o horário do professor a partir do PDF exportado pela escola.** Configurar à mão, bloco a bloco, as aulas recorrentes de meia dúzia de turmas é meia hora de trabalho no início de cada ano letivo — e o horário já existe, em PDF, exportado pelo sistema da escola (INOVAR). Turmas ganha agora um "Importar horário": carrega-se o ficheiro, o LÁPIS lê a grelha e mostra, turma a turma, exatamente que aulas recorrentes seriam criadas; só depois de confirmar é que alguma coisa é escrita. Cada bloco criado é uma aula recorrente igual a qualquer outra — editável e removível no mesmo sítio de sempre, na página da turma.

  **A grelha é lida pela posição de cada célula na página, nunca pela ordem do texto.** Num horário real, um dia sem aulas não deixa qualquer rasto no texto do ficheiro: uma linha com aula à 2ª e à 4ª feira lê-se, em texto corrido, exatamente como uma linha com aula à 2ª e à 3ª. Contar separadores poria metade do horário no dia errado — com toda a confiança e sem qualquer aviso. Por isso cada célula é colocada na coluna onde está realmente desenhada; um bloco cujo texto passa para uma segunda linha é reconstruído inteiro; e um dia da semana que não apareça em lado nenhum do ficheiro (um professor sem aulas à 5ª feira) continua a não deslocar os restantes. Dois blocos seguidos da mesma turma — 08:30–09:20 e 09:20–10:10 — continuam a ser duas aulas, nunca uma só de 08:30 às 10:10.

  **Nada é adivinhado.** Cada turma do ficheiro ("7º C") é comparada com as turmas que o professor realmente leciona — só as suas, só as da sua organização, só as do ano letivo selecionado — e a correspondência tem de ser exata depois de ignorar acentuação, maiúsculas e o ponto ordinal ("7º C", "7.º C" e "7C" são a mesma turma). Uma turma que não se encontra, ou duas que respondem ao mesmo nome, nunca são resolvidas por palpite: aparecem em "Não associadas", para o professor decidir. Entradas que a grelha usa para outra coisa que não uma aula de turma — apoios, coadjuvações, códigos como "REE - Sem sala" ou "AE_3C_Port" — são mostradas mas nunca importadas como aulas normais.

  **Importar o mesmo ficheiro duas vezes não duplica nada.** Um bloco que já existe no horário da turma é identificado como tal e ignorado; um bloco que se sobrepõe a uma aula já marcada sem ser igual a ela é assinalado como conflito e deixado ao critério do professor — nunca fundido nem substituído automaticamente. Estas verificações são refeitas no momento de confirmar, contra o horário como está nesse instante, e não contra o que a pré-visualização dizia minutos antes. No fim, a mensagem diz quantas aulas foram adicionadas, em quantas turmas, quantas já existiam e quantas ficaram por associar — nunca um "importação concluída" que esconda o que ainda falta resolver.

  **A vigência é pedida uma vez para toda a importação**, e fica em branco por omissão: cada aula fica então limitada pelo ano letivo da própria turma, exatamente como já acontece quando se deixa esse campo vazio no formulário manual. Se o ficheiro for de outro ano letivo, isso é dito de forma bem visível na pré-visualização — sem bloquear a importação, porque pode ser mesmo essa a intenção, e sem nunca mudar o ano letivo selecionado.

  **Criar e editar horários à mão continua exatamente como estava.** Esta importação é um atalho, não uma substituição: o formulário da página da turma, as suas regras de validação e as suas permissões não foram tocados. O PDF carregado é lido em memória e esquecido — nunca é guardado, e não passa a ser fonte de verdade depois da importação. Horários digitalizados (imagem, sem texto) ficam fora do âmbito desta versão e são recusados com uma frase clara em vez de um erro.

## [0.65.1] — 2026-08-24

### Fixed

- **Guardar "Estrutura do ano letivo" deixa de apagar e recriar os períodos existentes.** Abrir a estrutura de um ano letivo já em uso, não mudar nada e carregar em Guardar dava, até agora, um erro interno do servidor sempre que qualquer período já tivesse dados associados — um instrumento, uma classificação, um snapshot de cálculo, uma autoavaliação, um registo, uma intervenção, uma avaliação intercalar ou um relatório. A causa: cada gravação apagava todos os períodos do ano e recriava-os do zero, e a base de dados recusa (com razão) apagar um período com dados dependentes. Cada período passa agora a ter uma identidade própria que atravessa gravações — um período existente é atualizado no lugar, mantendo o mesmo identificador interno, e tudo o que já apontava para ele (notas, classificações, snapshots, instrumentos, ...) continua a apontar corretamente. Guardar sem qualquer alteração deixa de dar erro. Remover um período que ainda tem dados associados continua a não ser permitido, mas passa a mostrar uma mensagem clara em vez de um erro de servidor; um período sem dados associados continua a poder ser removido normalmente. Reordenar períodos (trocar a ordem entre dois) continua a funcionar sem colisões. Editar datas, designação ou tipo de um período que já tem dados continua tão livre como sempre — só a estrutura de gravação mudou, nenhuma restrição pedagógica nova foi introduzida.

## [0.65.0] — 2026-08-24

### Added

- **Criar um Elemento de Avaliação deixa de exigir passar primeiro por uma Turma.** Até agora o único botão "Novo elemento de avaliação" vivia na página de uma Turma — a área global "Avaliação → Elementos de Avaliação" só listava o que já existia, sem qualquer forma de começar a criar um (o texto do estado vazio dizia mesmo "Crie o primeiro a partir de uma turma"). Essa área ganha agora o seu próprio "+ Novo elemento de avaliação", que entra por `/instruments/create`: quando a turma já é conhecida pelo contexto (a partir de uma Turma concreta, como sempre foi), o comportamento mantém-se exatamente o de sempre; quando não é, um passo leve de escolha de turma antecede a criação — só as turmas do próprio professor, nunca as de um colega nem as de outra organização, e um estado vazio claro para quem ainda não tem nenhuma — e escolher uma leva, por navegação normal (não uma submissão), à mesma rota `classes/{turma}/instruments/create` que já existia. O formulário, a validação (`InstrumentRequest`), a associação da turma (`InstrumentBuilder::create`) e a autorização (`SchoolClassPolicy::update`) permanecem byte a byte os mesmos — nada foi duplicado, só a navegação de entrada mudou. Ainda assim entra como funcionalidade nova (não como correção): antes desta fatia não havia, em lado nenhum, uma forma de iniciar esta criação sem já se estar dentro de uma Turma.

  **Turma deixa de duplicar essa gestão.** A secção "Elementos de avaliação" saiu da página de uma Turma — criar e gerir elementos de avaliação passa a viver só na sua área própria; o resto da página de uma Turma continua exatamente como estava.

  **Grelhas de correção não foi tocado.** Corrigir, lançar notas, anular ou reabrir uma correção continuam exatamente como eram — esta fatia mexeu apenas em como se chega ao início da criação.

## [0.64.1] — 2026-08-24

### Fixed

- **Aplicar uma sequência de aulas deixa de apagar sumário, recursos, TPC ou notas que o professor já tivesse escrito à mão.** Dois problemas na Fatia 4: primeiro, desligar explicitamente a opção "Sumário" não impedia o conteúdo de ser copiado sempre que a aula de destino ainda não tinha nenhum sumário — a opção era ignorada exatamente no caso em que mais importava respeitá-la. Segundo, mesmo com uma opção ligada, o valor da sequência substituía sempre o que já estava escrito na aula, em qualquer um dos quatro campos — Sumário, Recursos, TPC, Notas do professor — em vez de só preencher o que estava em branco. Agora uma sequência só escreve num campo quando a opção respetiva está ligada, o item da sequência tem texto nesse campo, e a aula de destino está em branco nesse mesmo campo; falhando qualquer uma destas três condições, o campo fica completamente intocado. Uma aula sem sumário ainda pode passar a existir com conteúdo vazio (nunca com o texto da sequência, se a opção Sumário estava desligada) quando pelo menos outro campo tinha algo genuíno para escrever; se nada havia mesmo para aplicar, a aula é simplesmente ignorada, sem criar um registo vazio. A mensagem apresentada depois de aplicar passa a distinguir aulas efetivamente preenchidas, aulas que já tinham conteúdo próprio e foram preservadas, e itens sem aula disponível — nunca mais uma única contagem de "aplicadas" a esconder o facto de metade da sequência não ter mudado nada.

## [0.64.0] — 2026-08-24

### Added

- **Módulo Aulas e Sumários — Fatia 4: sequências de aulas reutilizáveis.** Um professor com várias turmas da mesma disciplina e ano (ex.: 7ºA, 7ºB, 7ºC) pode agora definir uma vez um plano ordenado de conteúdo de aulas — `LessonSequence` e os seus `LessonSequenceItem` — e aplicá-lo a cada turma sem reescrever o mesmo sumário três vezes. Uma sequência pertence a uma disciplina e a um ano letivo, é opcionalmente limitada a um ano de escolaridade (em branco aplica-se a qualquer turma dessa disciplina, o que a torna utilizável no ensino superior, onde ano de escolaridade não faz sentido), e é pessoal de quem a criou — nunca partilhada com o resto da organização nesta fatia. Deliberadamente secundária: `/lessons/sequences` é uma página própria, com uma ligação discreta a partir da vista semanal, que continua a ser o centro operacional do módulo.

  **Cópia no momento da aplicação, nunca uma ligação viva.** Aplicar uma sequência a uma turma (`ApplyLessonSequence`) escreve o texto de cada item na próxima aula elegível dessa turma — por ordem, a partir de agora, nunca uma aula já lecionada — através do mesmo `SaveLessonSummary` que já deriva Preparado e nunca mexe em Lecionado. A partir desse momento cada sumário é independente: editar a sequência de origem depois de já ter sido aplicada nunca altera as aulas que já a usaram, exatamente a mesma disciplina que já protegia os modelos de relatório desta aplicação.

  **Quatro campos à escolha, notas do professor desligadas por omissão.** Sumário, Recursos, TPC e Notas do professor podem ser copiados independentemente; as Notas do professor começam sempre desligadas e só são copiadas se o professor as pedir explicitamente nessa aplicação em concreto — uma nota escrita a pensar no ritmo de uma turma raramente serve tal e qual noutra. Numa aula que já tem sumário, um campo não selecionado fica completamente intocado; o Sumário em si é sempre escrito quando a aula ainda não tem nenhum, porque a coluna não permite vazio — nunca por acaso, sempre pela mesma regra. Se houver menos aulas elegíveis do que itens na sequência, aplica-se às que existem e o resultado diz exatamente quantas aulas foram preenchidas e quantos itens ficaram sem aula disponível, em vez de falhar.

  **"Basear no sumário anterior", uma conveniência à parte, deliberadamente pequena.** Na página de uma aula sem sumário ainda escrito, um botão oferece copiar o sumário, notas, recursos e TPC da aula anterior mais recente da mesma turma que já tenha sumário — para dentro do formulário atual, ainda por guardar e totalmente editável. Não é uma segunda sequência nem uma ligação entre aulas: é só texto, escrito uma vez, que o professor pode alterar ou substituir como qualquer coisa que tivesse escrito de raiz; nada fica gravado enquanto não for o próprio a carregar em Guardar.

## [0.63.0] — 2026-08-24

### Added

- **Módulo Aulas e Sumários — Fatia 3: um único centro de registo por aula.** O Sumário passa a ser o centro sempre visível da página e a única gravação de conteúdo. A burocracia de planeamento da Fatia 2 — formulário, botões e transições manuais de preparação — foi retirada da experiência; preencher o Sumário deriva automaticamente o estado Preparado, sem ação manual e sem qualquer reabertura artificial.

  Três campos opcionais e recolhíveis completam o registo: **Notas do professor**, privadas e nunca mostradas aos alunos; **Recursos**, como referência ou URL em texto simples nesta primeira versão; e **TPC**, como nota do trabalho atribuído à aula. Estes campos pertencem ao mesmo `LessonSummary` e são guardados em conjunto, sem criar armazenamento paralelo. Deliberadamente não reutilizam `EvidenceRecord` nem o módulo Registos: esse sistema acompanha cumprimento por aluno, enquanto o TPC desta fatia descreve o que foi atribuído numa aula, sem dimensão de aluno — são preocupações diferentes.

  **“Marcar como lecionada” continua explícito e separado.** A transição para Lecionado tem uma ação própria, idempotente e auditada; nunca é inferida ao guardar o Sumário, pela presença de notas, recursos ou TPC, nem pela passagem do tempo. Rever qualquer texto depois de a aula estar lecionada mantém a rastreabilidade sem copiar conteúdo pedagógico ou privado para a auditoria.

## [0.62.1] — 2026-08-24

### Fixed

- **"Registo de Avaliações" passa a "Grelhas de correção" na navegação, no menu da landing e na mock da sidebar.** O nome anterior lia-se como um passo burocrático de arquivo; o novo nome diz o que o professor de facto abre — a grelha onde a correção acontece. Só nomenclatura: a rota, o controlador e a capability continuam `assessments`.

  **Auditado em paralelo, sem alteração de código**: o relato de que "Criação simples" ficava inacessível depois de passar por "Criação avançada" não se reproduz na HEAD atual — o ciclo simples → avançada → simples já preserva os campos comuns e já bloqueia corretamente (sem perder dados) uma estrutura avançada incompatível. Adicionada cobertura de regressão (`InstrumentForm.test.ts`) para os dois casos, sem alterar comportamento.

## [0.62.0] — 2026-08-24

### Added

- **Proteção contra perda de classificações na grelha de correção.** Um professor que edita a mesma grelha em dois separadores, dois browsers ou dois dispositivos deixa de arriscar perder trabalho silenciosamente.

  **Rascunho local imediato.** Cada célula alterada mas ainda não guardada é escrita no `localStorage` do browser (com um pequeno atraso técnico, nunca a cada tecla), isolada por organização, utilizador e elemento de avaliação — um rascunho de outra conta, outro professor ou outro elemento nunca é lido por engano. Ao reabrir a grelha (reload, fecho acidental, falha de rede), um aviso explícito oferece "Recuperar alterações" ou "Ignorar rascunho" — nunca aplicado silenciosamente. Um rascunho cuja estrutura mudou entretanto (questões, cotações ou domínios diferentes) é assinalado como incompatível e nunca aplicado célula a célula por posição ou nome. O rascunho só é apagado depois de o servidor confirmar a gravação; uma gravação falhada ou uma ligação perdida preservam-no.

  **Proteção real no servidor.** Auditado o incidente que motivou esta fatia — duas abas do mesmo professor a guardar alterações diferentes na mesma grelha — confirmou-se por código que o servidor aceitava escritas cegas, sem qualquer verificação de concorrência. Cada célula passa a transportar a sua `lock_version` (coluna já existente na tabela, nunca antes usada); o servidor bloqueia e compara a linha antes de escrever, incrementa a versão quando aceita, e rejeita apenas as células que outro pedido já alterou — as restantes do mesmo lote continuam a gravar normalmente. A grelha substitui as células rejeitadas pelo valor real do servidor e avisa o professor, sem tocar nas restantes edições locais. Cada rejeição fica registada em auditoria (`scores.stale_write_rejected`, só com identificadores técnicos). Autosave automático para o servidor foi deliberadamente **não implementado**: sem uma forma segura e provada de evitar sobrescrever uma edição feita noutro separador, ficou decidido manter o "Guardar" explícito como o único caminho até ao servidor.

  **Indicadores discretos, sem se misturarem com a avaliação em si.** Estado offline ("Sem ligação — N alterações protegidas neste dispositivo") e aviso de edição concorrente noutro separador (via `BroadcastChannel`, só informativo) aparecem em blocos visuais distintos do painel amarelo de resultados por resolver — nunca confundidos com regras pedagógicas.

  **Semântica da avaliação inalterada.** Vazio continua diferente de zero, ausência continua uma decisão explícita nunca inferida, "Guardar" continua a nunca concluir a correção, e nenhuma fórmula ou agregação foi tocada.

## [0.61.2] — 2026-08-23

### Fixed

- **Copy da secção de privacidade e do CTA final da landing, transversal a todos os níveis de ensino.** Duas afinações à correção anterior: "Cada organização acede apenas ao que lhe pertence" passa a "Cada conta acede apenas ao contexto autorizado" (a conta, não a organização, é a unidade que faz sentido tanto no Pro individual como no Institucional); e o parágrafo de RGPD deixa de dizer "o que o LÁPIS garante" — uma afirmação absoluta demasiado forte para uma secção legal — passando a "a conformidade não depende apenas da tecnologia", que distingue corretamente medidas técnicas de responsabilidades do utilizador/organização. O CTA final ("O próximo período pode correr melhor do que o último... Monte um perfil, traga uma turma... Meia hora chega") presumia calendário escolar por períodos e um tom informal — passa a "A próxima etapa pode correr melhor do que a última... Crie o seu perfil de avaliação, importe uma turma..." sem promessa temporal arbitrária. "Não é pedido cartão" clarificado para "Não é necessário cartão de crédito" (ambíguo antes). Só copy — sem alterações de layout, lógica, planos/preços ou segurança real.

## [0.61.1] — 2026-08-23

### Fixed

- **Copy da secção de segurança/privacidade da landing deixa de posicionar o LÁPIS como produto só para menores.** "Isto são dados de menores. A proteção é estrutural, não um acabamento." e "quando uma escola o liga" presumiam sempre uma escola como única decisora e alunos sempre menores — o que não representa o Pro individual (autonomia do titular da conta) nem o ensino superior. A referência a menores mantém-se como caso especialmente sensível, já não como definição universal do produto; o exemplo lateral passa de "turma 9.º B / n.º de processo" para "contexto académico: Turma / Unidade curricular" e "identificador institucional", transversal a básico, secundário e superior. Só copy — sem alterações de layout, lógica ou segurança real.

## [0.61.0] — 2026-08-23

### Added

- **Módulo Aulas e Sumários — Fatia 2 de 6: planeamento antecipado e centro semanal.** `/lessons` deixa de ser o placeholder "em construção" e passa a ser a página operacional real do módulo. O professor pode agora escrever um planeamento (`LessonPlan.planned_summary`) antes da aula acontecer, distinto e nunca copiado silenciosamente para o sumário oficial, e transitar o estado da aula entre Por preparar/Preparado/Lecionado — Preparado exige planeamento ou sumário já preenchido; voltar de Lecionado a um estado anterior é recusado. A vista semanal mostra as aulas de todas as turmas do professor no ano letivo selecionado, com navegação Semana anterior/atual/seguinte, e um botão "Preparar aulas desta semana" que materializa ocorrências em todas as turmas com horário configurado, reutilizando a mesma `MaterializeLessonsForRange` da Fatia 1. O horário recorrente de cada turma (`RecurringLessonSlot`) passa a ser configurável a partir da própria página da turma.

  **Âmbito reduzido face ao plano faseado original**, por pedido explícito: sem notas privadas, recursos, TPC, cumprimento, sequências, continuidade ou faltas/atrasos — ficam para fatias futuras. O ContextBar ainda não tem seletor funcional de turma/disciplina/período (só o ano letivo é real), por isso a vista semanal soma todas as turmas do professor em vez de filtrar por uma só.

## [0.60.0] — 2026-08-23

### Added

- **Módulo Aulas e Sumários — Fatia 1 de 6: ocorrência concreta e sumário simples.** Primeira fatia vertical de um módulo novo (desenho completo em `docs/superpowers/specs/2026-08-23-lessons-summaries-planning-sequences-design.md`, plano faseado em `docs/superpowers/plans/2026-08-23-lessons-summaries-planning-sequences.md`). O professor configura o horário recorrente de uma turma (`RecurringLessonSlot`), materializa ocorrências concretas (`Lesson`) num intervalo dentro do ano letivo — de forma idempotente e nunca como efeito lateral de uma leitura — e escreve/revê o sumário oficial da aula (`LessonSummary`). A primeira gravação nunca marca a aula como lecionada; editar o sumário depois de já lecionada atualiza `reviewed_at`/`reviewed_by` e regista um evento de auditoria sem copiar o texto do sumário.

  **Ainda não incluído nesta fatia** — planeamento antecipado, notas privadas, recursos, TPC, cumprimento, sequências reutilizáveis, continuidade de conteúdo pendente, faltas/atrasos e a vista semanal (chegam nas Fatias 2–6). Todos os modelos são tenant-owned (`BelongsToOrganization`), autorizados por `LessonPolicy`/`RecurringLessonSlotPolicy` através da relação professor↔turma já existente, recusam mutações durante impersonation e usam ULID nas rotas.

## [0.59.0] — 2026-08-23

### Added

- **A grelha de correção passa a poder ser guardada "Em preparação" e retomada mais tarde.** A validação manual da Fatia H mostrou uma confusão conceptual: o formulário de criação não constrói o Elemento de Avaliação (o teste, a ficha, o trabalho) — constrói a respetiva grelha de correção (domínios, questões, cotações, alocações). Duas ações distintas na criação e na edição de uma grelha ainda em preparação — "Guardar e continuar depois" e "Preparar grelha de correção" — tornam isto explícito: guardar persiste a estrutura tal como está, mesmo incompleta (zero questões, cotações por preencher, domínios por definir, soma diferente de 100); preparar aplica todas as validações que já existiam e transita a grelha para "Preparado", o estado que sempre existiu para poder lançar resultados.

  **Reutiliza o estado técnico `draft` que já existia** (`InstrumentStatus::Draft`, agora rotulado "Em preparação" em vez de "Rascunho") — não foi criado nenhum estado novo. O cliente deixa de poder escolher o estado diretamente: envia apenas a intenção (`submission_intent: save|prepare`), e é o servidor que deriva o estado daí.

  **Uma grelha "Em preparação" fica isolada do lançamento de resultados.** Auditados e fechados os pontos que hoje assumiam "existe um Instrument = está pronto": a página de lançamento redireciona para a edição em vez de mostrar uma grelha de alunos incompleta; guardar uma pontuação passa a exigir "Preparado" ou "Em correção" (antes só recusava "Concluído"); a importação de resultados e o descarregamento da grelha Excel deixam de aceitar um elemento em preparação. Nas listagens (Elementos de Avaliação, página da turma, Registo de Avaliações), "Em preparação" aparece com a ação "Continuar preparação", nunca "Abrir"/"Ver resultados".

  **Uma migration reversível** torna `instrument_items.points_possible` opcional — para representar "questão ainda sem cotação" sem usar 0 (que seria indistinguível de uma cotação real de zero). Elementos já existentes em Preparado, Em correção, Concluído ou Anulado não são afetados nem reclassificados. Funciona nos dois modos de criação (simples e avançada), sem sacrificar nenhuma capacidade existente da criação avançada. `ClassResultsCalculator` e `BuildResultsProgression` não foram alterados.

## [0.58.1] — 2026-08-23

### Fixed

- **Precisão e uniformidade da distribuição automática de cotações, na Criação simples.** O smoke manual da v0.58.0 mostrou 100 pontos divididos por 14 questões a gerar 7,1428 — um valor que o próprio input de cotação (`step="0.25"`) rejeita — e o resumo a mostrar "99.99999999999999 / 100". A distribuição automática passa a trabalhar em unidades inteiras de 0,25 (não em pontos brutos arredondados a 4 casas decimais arbitrárias), o que elimina o problema de raiz. O resto de uma divisão não exata deixa de ser todo despejado numa única questão (100/14 já não dá 13×7,00 + 1×9,00) — passa a ser espalhado um passo de cada vez pelas últimas questões, tão uniformemente quanto a grelha de 0,25 permite (100/14 → 6×7,00 + 8×7,25). Os totais apresentados (por questão e por domínio) passam a ser arredondados no próprio valor, não só na apresentação, o que evita o artefacto de vírgula flutuante. A cotação total e a de cada questão passam também a exigir `multiple_of:0.25` no servidor — usando aritmética decimal exata, não comparação de floats — como proteção real, não só uma dica visual do formulário.

## [0.58.0] — 2026-08-23

### Added

- **Vários domínios e várias questões na Criação simples de Elementos de Avaliação.** A validação manual da Fatia H mostrou o modelo anterior demasiado restritivo — 1 domínio, 1 questão. "Criação simples" passa a significar "forma simples de construir a estrutura", não "elemento necessariamente simples": o professor escolhe os domínios avaliados (um ou vários), define quantas questões tem cada domínio (1 por omissão, visível e editável), e ajusta a cotação de cada questão — o peso de cada domínio é sempre **derivado** da soma dessas cotações, nunca pedido diretamente. Cada domínio nasce com uma questão; reduzir a última remove o domínio explicitamente. Excecionalmente, "Editar domínios" numa questão permite dividi-la por mais do que um domínio (ex.: 70%/30%), reutilizando o mesmo `InstrumentDomainAllocations.vue` do modo avançado — agora com um segundo modo de edição em percentagem, fechado por omissão, ao lado do modo em pontos que a Criação avançada já usava. `canUseQuickMode` foi generalizado para múltiplos domínios/questões deixarem de obrigar à Criação avançada; grupos explícitos, bónus e outras estruturas especiais continuam a fazê-lo.

  **Sem tabela nova, sem modelo paralelo.** Cada questão continua a ser um `InstrumentItem` real, com códigos globais Q1…Qn (não reiniciados por domínio) no único grupo implícito de sempre. Nenhum `StudentItemScore` é criado por omissão; guardar continua a nunca concluir o elemento.

  **Grelha Excel redesenhada para refletir a estrutura real.** Cada cabeçalho de coluna passa a mostrar domínio, código, título e cotação máxima, agrupado visualmente por domínio; uma questão multi-domínio continua numa única coluna, assinalada como tal, nunca duplicada. A identidade inequívoca de cada coluna — pensada para uma futura importação — reutiliza o mecanismo de nomes definidos (`LAPIS_ITEM_<coluna>` → ULID) que a grelha de correção já tinha; não foi criada nenhuma folha ou contrato novo. Cabeçalho na linha 1 e alunos a partir da linha 2, como sempre.

## [0.57.1] — 2026-08-23

### Changed

- **Nomenclatura e copy dos modos de criação de Elementos de Avaliação.** "Criação rápida"/"Criação detalhada" passam a "Criação simples"/"Criação avançada" — depois de validação visual, "detalhada" sugeria um fluxo lento, e o modo simples já produz um elemento perfeitamente completo. Novo subtítulo no modo simples ("Crie o elemento com os dados essenciais. O LÁPIS prepara automaticamente a estrutura base.") e descrição do modo avançado reescrita para explicar o motivo de o escolher. A ligação entre modos passa a uma pergunta seguida de uma ação claramente clicável, com indicador visual. Só linguagem — lógica, payloads, validações e testes de domínio inalterados.

## [0.57.0] — 2026-08-23

### Added

- **Criação rápida de Elementos de Avaliação (Fatia H).** A criação passa a abrir num modo curto — turma, designação, tipo, data, período e domínio principal — em vez do formulário completo logo à partida, pensado sobretudo para tablet em contexto de sala de aula (sem modais, sem scroll longo, sem campos avançados visíveis). Escolher um único domínio aloca-lhe automaticamente 100%, reutilizando o mesmo mecanismo do modo detalhado (`InstrumentBuilder`); escolher mais do que um passa para a configuração detalhada de pesos. É possível alternar [Criação rápida]/[Criação detalhada] sem perder o que já estiver preenchido, sempre que a mudança for segura — a alternância bloqueia-se assim que existir estrutura detalhada que ficaria escondida. Um elemento criado no modo rápido é editado depois pelo fluxo detalhado normal, sem distinção.

  **Sem tabela nova, sem modelo paralelo, sem endpoint próprio.** O modo rápido produz exatamente a mesma entidade canónica que o modo detalhado sempre produziu — um `Instrument`, um grupo implícito sem nome, um `InstrumentItem` `Q1` de 100 pontos, uma alocação de 100% — validada no servidor (`quick=true` não pode transportar múltiplos grupos/itens, bónus, estado concluído ou totais diferentes de 100). Nenhuma pontuação ou resultado é criado por omissão; guardar nunca conclui o elemento, exatamente como no modo detalhado. Reforçada a mesma validação de tenancy do fluxo detalhado (período pertence ao ano letivo da turma, domínio pertence ao perfil ativo da turma) para ambos os modos.

## [0.56.0] — 2026-08-23

Release consolidada: reúne tudo o que foi concluído e testado desde a v0.45.9 — a versão confirmada ao vivo em produção (`74e8ff2`, 2026-08-22) — até este commit. Dez releases formais (v0.46.0 a v0.51.0) e cinco bumps informais desde então (v0.52.0 a v0.55.3), já individualmente documentados abaixo, mais as duas correções desta entrada. Zero migrations, dependências, variáveis de ambiente ou alterações de scheduler novas em todo o intervalo.

**Não incluído nesta release** — trabalho auditado, especificado ou iniciado na mesma janela mas deliberadamente deixado de fora: criação rápida de elementos de avaliação em modo simples/detalhado (Fatia H, só auditada), importação Excel "Grelha LÁPIS" para elementos de avaliação (Fatia I, por especificar), perfis de avaliação persistentes entre anos letivos (Fatia C, adiada por decisão de design), refinamento do checklist do painel (Fatia B, nunca retomada) e os itens menores de auditoria da Fatia J — incluindo a origem por explicar do ano letivo "9.º A Teste" no seletor.

### Fixed

- **Último resíduo de inglês visível.** O título por omissão de `AlertError` ("Something went wrong.") só aparecia nos dois ecrãs de 2FA que não o substituem por um próprio; passa a "Ocorreu um erro.". Auditados ambos os fluxos por inteiro — não fica nenhum outro texto em inglês.
- **`docs/deployment.md` apontava para a versão errada em produção.** Dizia 0.37.0/2026-08-20; uma verificação ao vivo por SSH (só leitura) confirmou produção em 0.45.9 @ `74e8ff2`, construída 2026-08-22. Documento corrigido; processo de deploy inalterado.

## [0.55.3] — 2026-08-22

### Changed

- **Copy da secção "O modelo da sua escola" na landing.** Reescrita para deixar claro que domínios, ponderações, escala e organização do ano letivo são estruturas que a escola/instituição define, não decisões individuais do professor. Removida a linguagem técnica "versionado". Layout, ícones e responsividade inalterados.

## [0.55.2] — 2026-08-22

### Changed

- **Ajuste à secção "Porquê LÁPIS?".** Corrigido o acento ("Porque" → "Porquê"). A secção passa a ter fundo próprio — o tom quente de papel já usado no cabeçalho/rodapé (`CHROME_SURFACE`, novo prop `warm` em `LandingSection`), criando uma pausa visual entre as secções brancas envolventes. Restante copy, destaque do acrónimo e layout inalterados.

## [0.55.1] — 2026-08-22

### Added

- **Secção "Porque LÁPIS?" na landing.** Nova nota editorial de marca entre "O Problema" e "Como funciona", explicando o acrónimo (Laboratório de Apoio ao Professor, Informação e Simplificação) com as iniciais destacadas por cor de destaque existente e peso tipográfico — nunca só cor. Compacta, sem cards nem ícones, reutilizando o `LandingSection` e o `RevealOnScroll` já usados no resto da página.

## [0.55.0] — 2026-08-22

### Changed

- **Nomenclatura visível "Instrumento" → "Elemento de Avaliação".** A revisão manual ainda encontrava "Novo instrumento", "Editar instrumento", "Anular instrumento" e mensagens equivalentes espalhadas pela UI e por mensagens de validação/erro do backend — a maior parte já dizia "Elementos de Avaliação" (navegação, listagens), mas não em todo o lado. Corrigidos 17 pontos no frontend (botões, títulos, breadcrumbs, tooltips, diálogos de confirmação) e 14 no backend (exceções de validação, do fluxo de correção, de importação, mensagens do controlador, dois enums de adaptações de avaliação). Só linguagem visível — `Instrument`, `InstrumentController`, rotas técnicas, tabelas e testes mantêm o nome técnico. Deliberadamente não tocado: o texto gerado das secções de relatórios (`app/Services/Reporting/`), porque esse texto passa por um guarda de reescrita (`RewriteGuard`/`WritingGlossary`) que protege a precisão da prosa de documentos oficiais e cuja sincronização exige uma revisão própria, cuidadosa — registado para decisão futura.

## [0.54.3] — 2026-08-22

### Changed

- **Copy da secção "O Problema" na landing.** Eyebrow, título, texto introdutório, os 4 blocos e a frase final reescritos, sem travessões. Layout, grelha, tipografia e numeração 01-04 inalterados.

## [0.54.2] — 2026-08-22

### Changed

- **Dois parágrafos do hero da landing.** Texto sobre avaliação/acompanhamento e sobre turmas/critérios/elementos de avaliação reescritos. Só estes dois parágrafos.

## [0.54.1] — 2026-08-22

### Changed

- **Faixa de níveis de ensino na landing.** "Superior" passa a "Universitário" na hero. Só esta palavra.

## [0.54.0] — 2026-08-22

### Added

- **Editar turma.** Uma turma criada com a designação errada obrigava a apagar e recriar — não havia forma de a corrigir. Ação "Editar turma" nova, descoberta a partir do cartão em Turmas (ícone com aria-label) e da própria página da turma (botão). O formulário só permite alterar a Designação, seguindo a convenção "Ex.: 7.º A" da Fatia E; ano letivo, disciplina e ano de escolaridade ficam bloqueados e explicados como tal — alteram-nos e desalinhariam elementos de avaliação e relatórios já associados. O `FormRequest` já previa este caso (a verificação de unicidade já sabia excluir-se a si próprio); reutilizado tal e qual, sem endpoint paralelo. Mesmo que um pedido tente enviar outros campos, o controlador só lê e grava a designação — o bloqueio é aplicado no servidor, não só escondido na UI.

## [0.53.2] — 2026-08-22

### Changed

- **Bloco de marca no cabeçalho da landing.** Tagline atualizada para "Mais simples. Mais tempo para o que realmente importa." e o conjunto "LÁPIS" + tagline ligeiramente maior (15px→17px / 11px→12px), mantendo "LÁPIS" visualmente dominante. Só este bloco — ícone, cores, resto do cabeçalho e restantes secções inalterados.

## [0.53.1] — 2026-08-22

### Changed

- **Copy do bloco "Três regras" na landing.** Título e os três cartões junto de `#como-funciona` reescritos para descrever vazio/zero, "não aplicável" e entrada tardia com mais precisão. Só texto — layout, tipografia e responsividade inalterados.

## [0.53.0] — 2026-08-22

### Added

- **Convenção transversal de exemplos nos campos.** Vários formulários mostravam um exemplo ("7.º A", "Q1", "Compreensão do texto"...) que parecia um valor já introduzido. Todo o texto de exemplo passa a seguir o padrão "Ex.: …" — 24 campos corrigidos em 17 páginas (turmas, disciplinas, perfis de avaliação, elementos de avaliação, ano letivo, equipa, admin, autenticação, relatórios, importação). Uma regra `::placeholder` global e centralizada (`resources/css/app.css`, reutilizando o token `--muted-foreground` já existente) garante que todo o placeholder da aplicação — incluindo campos nativos fora do componente `Input` — usa a mesma cor ténue e acessível, sem depender de repetir a classe campo a campo. Valores por omissão genuinamente funcionais (cotação total = 100, código de questão auto-numerado "Q1"/"Q2"...) foram auditados e mantidos como valores reais, não convertidos em exemplos. Campos instrutivos ("Nome completo", "Palavra-passe", "Procurar por nome ou email…") mantidos como estão — não são exemplos, são instruções.

## [0.52.0] — 2026-08-22

### Added

- **Ano letivo passa a ser um seletor real na barra de contexto.** "Ano letivo" era uma ligação de navegação para a página de gestão; passa a ser um menu suspenso com o ano atual e até três anos anteriores, cada um selecionável — a escolha grava-se na sessão (mesmo padrão já usado para trocar de organização) e passa a determinar o contexto de toda a app. A lista mostra sempre os anos mais recentes da organização, incluindo um ano ainda em preparação (rascunho) que ainda não seja o "atual" resolvido pela heurística existente — para que o professor consiga entrar nele e continuar a prepará-lo. Selecionar um ano mais antigo não esconde os mais recentes da lista. O acesso à gestão de anos letivos mantém-se, agora como opção separada dentro do menu. Corrigida também a mensagem da Disciplina na barra de contexto, que dizia sempre "Sem disciplinas configuradas" mesmo quando já existiam disciplinas só por não haver nenhuma selecionada — agora distingue os dois casos. Responsividade da barra de contexto ajustada para telemóvel (os seletores ainda não interativos ficam ocultos abaixo do desktop; Ano letivo e Disciplina mantêm-se sempre visíveis).

## [0.51.0] — 2026-08-22

### Added

- **Ligação e autoria em Estratégias e Medidas.** Depois de auditar o módulo, a maior parte do que se pedia já estava construída — o acompanhamento como ação de primeira classe (histórico preservado, nunca sobrescrito), o enquadramento pedagógico/legal, a biblioteca partilhada com Relatórios. Ficavam por fazer duas ligações pequenas: o nome de um aluno numa intervenção individual passa a ligar à sua própria página de Evolução (a ligação inversa já existia); e cada intervenção passa a indicar quem a registou, o que só importa quando uma turma tem mais do que um professor.

## [0.50.0] — 2026-08-22

### Added

- **Revisão de estratégia pendente, na Evolução do Aluno.** `Intervention::needsReview()` já existia — a data que o professor escolheu, já passada, numa estratégia ainda em curso — mas não aparecia em lado nenhum. A secção Estratégias e Medidas do aluno passa a mostrar "Revisão pendente" em cada linha nessa situação, e uma contagem no cabeçalho da secção. Composto inteiramente a partir do método já existente — sem regra nova, sem inferência, sem linguagem de "aluno em risco".

### Fixed

- **`docs/status.md` estava desatualizado.** Continuava a listar "Análise da Turma" como o último placeholder da Fase 3 e como o próximo candidato — já está feito desde a 0.35.0, com o nome de "Estatística".

## [0.49.0] — 2026-08-22

### Added

- **Preparação do ano letivo, no Painel do Professor.** Enquanto a organização não estiver totalmente pronta para o ano, o painel mostra uma checklist de cinco passos — ano letivo ativo, disciplinas configuradas, um perfil de avaliação para este ano, uma turma criada, um perfil associado a essa turma — em vez do antigo ecrã "ainda não tem turmas", que passa a ser só um desses passos. Só o primeiro passo por concluir recebe um botão de ação; os seguintes ficam visíveis mas sem ação até chegar a sua vez. Assim que os cinco estiverem concluídos, a checklist desaparece e o painel volta ao normal (turmas e pendências). Nenhuma rota, página ou ação nova — reutiliza inteiramente a criação de anos letivos, disciplinas, perfis (incluindo a reutilização entre anos já existente) e turmas; a heurística de "ano atual" é a mesma já usada pela barra de contexto. Zero dados de alunos lidos ou escritos.

## [0.48.4] — 2026-08-22

### Changed

- **Bloco de polimento UX: reutilização de perfis, TPC e landing.** A ação de reutilizar um perfil de avaliação passa a mostrar "Reutilizar" por extenso na listagem (não só um ícone), e a própria página lidera com a instrução ("Crie uma cópia deste perfil para outro ano letivo.") em vez do contexto do perfil. Na grelha rápida de trabalho de casa, os três estados ganham símbolos distintos (✓ ◐ ✕) — no desktop mostravam todos o mesmo "✓", distinguidos só pela posição e pela cor — e os contadores passam a badges compactas com símbolo, rótulo curto e número. A landing ganha a copy final da hero ("Mais simples. Mais tempo para o que realmente importa.") e o CTA para visitantes não autenticados passa de "Criar conta" para "Experimentar LÁPIS" em todos os botões de ação (mantido "Criar conta" onde é apenas uma ligação de navegação no rodapé, e a secção de preços ficou fora de âmbito). Sem alterações de domínio em nenhum dos três.

## [0.48.3] — 2026-08-22

### Changed

- **Polimento visual de "Importar configuração" e "Pré-visualizar importação".** Sem alterações ao domínio: mesmo parser, schema, business keys, plano de importação, idempotência, conflitos, escritas, tenancy, autorização, entitlement, limite de 20 MB. O seletor nativo de ficheiro dá lugar a uma zona de arrastar-e-largar (clicável, navegável por teclado, sem esconder o input nativo), com confirmação imediata do ficheiro escolhido — nome, tamanho, "Alterar ficheiro"/"Remover" — sem analisar automaticamente. O aviso de privacidade fica igual em ambas as páginas e na de exportação. A pré-visualização mostra agora a data e a versão em que o ficheiro foi criado, cada elemento da lista com o seu tipo (Ano letivo/Disciplina/Perfil de avaliação), nome e contexto separados, e um resumo do que falta importar. O botão "Importar novos elementos" continua desativado quando não há nada novo.

## [0.48.2] — 2026-08-22

### Changed

- **Polimento visual da página "Partilhar configuração".** Sem alterações ao domínio: mesma whitelist, mesmo preview, mesma idempotência, mesma tenancy. A ação "Importar configuração" passa a estar junto ao título, em vez de solta por baixo; as opções de exportação passam de checkboxes soltas a linhas clicáveis com contexto; um grupo sem opções (por exemplo "Escala" quando a organização não tem escalas próprias) mostra sempre uma frase discreta em vez de ficar vazio; o botão "Gerar e descarregar" começa desativado e só ativa com pelo menos um elemento selecionado, com um resumo em tempo real ("1 elemento selecionado" / "N elementos selecionados"); o aviso de privacidade passa a incluir "registos pedagógicos" na lista do que nunca é exportado.

## [0.48.1] — 2026-08-22

### Fixed

- **A exportação de configuração não descarregava num browser real.** `Export.vue` lia o token CSRF de uma meta tag que o layout nunca renderizava; corrigido a adicionar `<meta name="csrf-token">` a `app.blade.php`. Só afetava o download direto por `fetch()` — todos os outros pedidos da aplicação passam pelo router do Inertia, que já resolve o CSRF sozinho.

## [0.48.0] — 2026-08-22

### Added

- **Reutilização de perfis de avaliação entre anos letivos.** O owner pode escolher um ano letivo já existente, pré-visualizar o mesmo plano New/Existente/Conflito/Inválido da partilha seletiva e criar uma cópia estrutural independente do perfil nesse ano. A cópia recebe uma versão própria em rascunho, nunca é ativada automaticamente e nunca substitui um perfil equivalente; a origem fica intacta. O fluxo reutiliza integralmente as actions de exportação, planeamento e escrita já existentes, corre sob `module:assessment_profiles`, reconfirma o pacote devolvido pelo browser contra a origem e o destino atuais e audita a operação sem dados de alunos.

## [0.47.0] — 2026-08-22

### Added

- **Partilha seletiva de configurações entre professores.** Em Configuração → "Partilhar configuração", um professor escolhe o que quer entregar a um colega — identidade da escola, anos letivos, disciplinas, escalas próprias, perfis de avaliação — e recebe um ficheiro JSON. Nunca inclui alunos, matrículas, classificações, autoavaliações, registos de evidência, intervenções, relatórios, utilizadores, associações, palavras-passe, segredos ou qualquer dado derivado: a lista de campos exportáveis é uma whitelist fechada, e cada perfil de avaliação arrasta consigo apenas o seu ano letivo, disciplina, escala (referenciada por nome quando é uma escala de sistema, incluída quando é própria) e domínios — nunca os resultados de nenhum aluno. "Importar configuração" faz sempre uma pré-visualização primeiro (New/Existente/Conflito/Inválido, por chave de negócio — ano letivo por rótulo, disciplina por código, escala por nome, perfil por ano+disciplina+ano de escolaridade+nome), nunca escreve nada na fase de análise, nunca sobrepõe uma linha existente ou em conflito, e é idempotente (reimportar o mesmo ficheiro não duplica nada). Um perfil importado entra sempre como rascunho — a versão nunca fica ativa sozinha; o professor decide quando a publicar. Atrás do módulo `template_sharing` já existente nos planos Pro e Institucional (Base fica de fora); a sessão de pré-visualização fica amarrada ao organization_id de quem a criou, por isso não pode ser confirmada contra outra organização.

  **Sem tabela nova, sem coluna nova, sem alteração ao modelo de avaliação.** Reutiliza inteiramente o modelo de domínio já existente (`AcademicYear`, `Subject`, `Scale`, `AssessmentProfile`/`AssessmentProfileVersion`/`Domain`) através de duas ações novas e isoladas em `App\Actions\ConfigSharing` — deliberadamente não ramificadas do importador de cópia de segurança (Fatia 6), para a whitelist ficar estruturalmente incapaz de incluir dados pedagógicos, nunca dependente de alguém se lembrar de a manter assim.

## [0.46.0] — 2026-08-22

### Added

- **Registo rápido de Trabalho de casa, em grelha.** Em Ação Pedagógica → Registos, escolher o tipo "Trabalho de casa" numa turma e data já não abre o formulário genérico, aluno a aluno — mostra a turma inteira (só matrículas ativas) numa grelha com três estados por aluno (Realizado / Parcialmente realizado / Não realizado, mutuamente exclusivos, nenhum por defeito — em branco significa sempre "sem informação", nunca "não realizado") e uma "Observação" opcional e recolhida por omissão. Ações em massa ("Marcar todos como…", "Limpar") afetam só os alunos apresentados e continuam editáveis individualmente depois. Uma "Descrição comum" opcional preenche a Observação de cada aluno como ponto de partida, sem apagar o que já tiver sido personalizado numa linha. Contagens ao vivo, um único pedido para a turma inteira, uma só transação (com bloqueio da turma para serializar duas primeiras gravações em simultâneo). Reabrir a mesma turma/data recarrega exatamente o que foi gravado; limpar o estado de um aluno remove (soft-delete) o registo desse aluno para essa data, nunca fica por defeito como "não realizado". Uma eliminação explícita e confirmada apaga o conjunto todo de uma turma/data.

  **Sem tabela nova, sem módulo novo, sem migration.** Reutiliza inteiramente `EvidenceRecord`/`EvidenceKind::Homework`/`HomeworkStatus` (já existentes desde o módulo Registos original, com os três estados já corretos). A identidade de "o mesmo Trabalho de Casa" é deliberadamente simples — turma + tipo + data — e está documentada como tal: nunca existiu unicidade nessa combinação nesta tabela, e o formulário lento já não a impunha; duas tarefas diferentes escritas na mesma turma no mesmo dia através desta grelha continuam, hoje, a ser o mesmo conjunto de registos por aluno. Outros tipos de registo e a edição individual de um registo já existente mantêm-se exatamente como estavam. Nunca entra em `ClassResultsCalculator`/`BuildResultsProgression`/propostas/classificações — é só acompanhamento pedagógico, como qualquer outro registo.

## [0.45.9] — 2026-08-22

### Added

- **Reposição segura de palavra-passe no backoffice.** O detalhe de uma conta em `/admin` ganha "Repor palavra-passe" — envia o link de redefinição normal do Laravel (`Password::sendResetLink`, mesmo broker, mesmo token de utilização única, 60 minutos) para o email da conta, com diálogo de confirmação. Nunca mostra a palavra-passe atual, nunca a altera diretamente, nunca reativa uma conta desativada (essa continua bloqueada no login pela guarda já existente, mesmo depois de repor). Uma segunda ação, "Gerar palavra-passe temporária", reutiliza o mesmo padrão já usado na criação de contas (`Str::password(14)`, nunca persistida em claro) e mostra o valor uma única vez, com botão "Copiar" — nunca recuperável depois de sair da página. Disponível só para platform admin (herda a autorização do grupo de rotas já existente); bloqueado durante impersonação; ambas as ações auditadas sem nunca gravar a palavra-passe ou o token.

### Fixed

- **Uma falha de entrega SMTP ao repor a palavra-passe a partir do backoffice também escapava sem tratamento.** `Password::sendResetLink()` chama o envio da notificação diretamente, sem guarda própria (`Illuminate\Auth\Passwords\PasswordBroker`) — o mesmo padrão de falha corrigido em 0.45.8 para o registo. Corrigido a apanhar a exceção no controlador (o operador está a olhar diretamente para a página da conta, por isso é aí, e não no modelo, que faz sentido avisar de imediato) e a mostrar o mesmo erro já usado para outros estados falhados do broker, em vez de um 500.

## [0.45.8] — 2026-08-22

### Fixed

- **Uma falha de entrega SMTP no email de verificação derrubava o registo inteiro com um 500.** Diagnosticado em produção: `smoke2.local@lapis.test` (domínio local, sem entrega real possível) foi rejeitado pelo relé com um `550`, e a exceção do Symfony Mailer propagava-se por todo o pedido HTTP sem nada a apanhar — apesar de a conta, a organização pessoal, a membership e a subscrição inicial já terem sido criadas com sucesso antes desse ponto (confirmado em produção: zero dados órfãos). O mesmo caminho síncrono (`Registered` → `SendEmailVerificationNotification` → `MustVerifyEmail::sendEmailVerificationNotification()`) é partilhado pelo envio automático do registo e pelo botão "Enviar novamente" — corrigido uma única vez, sobrepondo o método em `App\Models\User` (nunca em código vendor) para nunca deixar uma falha de transporte escapar: `report()` regista o erro para alguém tratar, a conta nunca é marcada como verificada, e a pessoa continua o fluxo normal, vendo "A conta foi criada, mas não foi possível enviar o email de verificação neste momento. Pode tentar reenviá-lo dentro de instantes." em vez de um ecrã de erro. Sem filas nem workers novos — a decisão de não os introduzir nesta correção está registada, dado que produção não tem atualmente nenhum queue worker a correr.

## [0.45.7] — 2026-08-22

### Fixed

- **O campo de email do registo público ficava impossível de editar.** `Register.vue` vinculava `:value="prefillEmail ?? undefined"` ao componente `Input` partilhado — um prop que este não declara (só `defaultValue`/`modelValue`), por isso o Vue reencaminhava-o como atributo bruto direto para o `<input>` nativo, entrando em conflito com o `v-model` interno do componente (`useVModel` do `@vueuse/core`). O resultado: a cada nova renderização do formulário — o que acontece a cada tecla — o valor do campo era reposto a vazio, tornando impossível escrever, colar, editar parte do endereço, Ctrl+A, ou usar Backspace/Delete. Reproduzido em browser real (escrever, colar, editar a meio, substituir tudo, apagar a meio): todas as interações resultavam em campo vazio. Corrigido trocando para `:default-value`, o prop que o componente já declara e que só semeia o valor uma vez — o mesmo padrão já usado corretamente noutros campos da aplicação (ex. Nome em Configurações → Perfil). Auditado todo o `resources/js` por outros usos de `:value` num `Input` editável: nenhum outro encontrado — os restantes são `<option>`, campos `readonly`, ou um componente de apresentação distinto, por isso a correção fica isolada a este campo.

## [0.45.6] — 2026-08-21

### Added

- **Fusão do ramo remoto (`origin/main`) com os 41 commits locais acumulados desde a v0.42.6.** Dois ramos tinham avançado em paralelo sem se cruzar durante quase duas semanas: `origin/main` recebeu diretamente a nova landing page comercial (bullets abaixo); o local recebeu as Fatias 5 (encerramento recuperável de conta e de organização, `0.43.0` mais abaixo), 6 e 6.1 (backup/restauro pedagógico completo, incluindo clonagem entre organizações), a UI de Administração Institucional (`0.45.4`) e a consistência pt-PT (`0.45.5`). Os dois ramos usaram, cada um e de forma independente, o número `0.43.0` para conteúdo diferente; como o CHANGELOG não permite versões repetidas (`ReleaseVersionTest`), a entrega da landing page — que nunca chegou a ser publicada com esse número — entra diretamente aqui em vez de manter uma entrada `0.43.x` própria.
- **Nova página pública em `/`.** A homepage deixa de ser o cartão de visita de quatro pilares e passa a ser a página comercial do produto: problema, como funciona, personalização da avaliação, funcionalidades, o produto em ecrã, o que se ganha, confiança e proteção de dados, planos, perguntas frequentes e chamada final. Cabeçalho público fixo com âncoras e menu para telemóvel, e rodapé com produto e conta.
- **Os cartões de planos são lidos das tabelas de entitlements, não escritos no componente.** `HomeController` devolve cada plano com os módulos que carrega e, do segundo em diante, só o que ACRESCENTA ao anterior — por isso «tudo do LÁPIS Base, mais…» nunca pode divergir de `module_plan`. A tabela «Comparar os três planos» é gerada da mesma fonte. Mover um módulo entre planos no `EntitlementsSeeder` muda a página sem tocar em código de frontend.
- **Sete maquetas fiéis de ecrãs reais** — a proposta de classificação, o perfil de avaliação versionado, a pauta importada, a grelha de correção com os estados por célula, a análise da turma, as estratégias e medidas, e o relatório por secções — construídas com os componentes e os tokens da própria aplicação, e não com imagens. A análise da turma reutiliza o `OutcomeDonut` do dashboard de Estatística: uma página que redesenha um gráfico que o produto já tem está a mostrar algo que o produto não faz. Os dados são representativos; todos os estados e colunas mostrados existem.
- **As funcionalidades são apresentadas como as cinco etapas do ano** — organizar, avaliar, acompanhar, intervir, documentar — em separadores com um ecrã real por etapa, na mesma ordem por que `config/navigation.php` constrói o menu lateral. Uma grelha de quinze cartões iguais era a maneira óbvia de mostrar isto e a errada: quinze cartões dizem «aqui está uma lista», e ninguém lê uma lista. O `tablist` responde às setas do teclado.
- **Uma banda curta com as três regras de cálculo** que uma folha de cálculo não tem — vazio não é zero, «não aplicável» sai da conta, chegar tarde não custa zeros (§13.3, §11.4). Um argumento vale mais numa linha do que explicado.
- **SEO servido pelo servidor.** `description`, `canonical`, Open Graph, Twitter card e JSON-LD `SoftwareApplication` são escritos em `resources/views/app.blade.php` para a componente `Welcome`. Não podem viver no `<Head>` do Inertia: o SSR está desligado, e um robô lê a resposta antes de o bundle correr. Há um teste que fixa isto.

### Changed

- **A página responde ao ponteiro e ao scroll.** As maquetas levantam-se e os três pontos do cabeçalho ganham cor; os cartões de planos levantam-se com a sombra a acompanhar; as linhas das perguntas aquecem e o «+» roda; os separadores das etapas, os cartões do problema, as ligações do menu e do rodapé têm todos estado. Ao entrar em ecrã, cada secção revela-se — as maquetas em escala, o texto a subir — e o traço de acento do sobretítulo, a linha que liga os quatro passos e o traço de cada regra desenham-se da esquerda para a direita. Tudo isto é `motion-safe`: com `prefers-reduced-motion` o conteúdo aparece já colocado e nada se move.
- **Cada maqueta abre «O LÁPIS por dentro».** Clicar numa das janelas abre um diálogo com a estrutura da aplicação — o menu lateral pela ordem real, os seletores de contexto no cabeçalho, as ações da turma e a tabela de proposta e decisão — com cinco explicações que acendem a zona a que dizem respeito. Funciona nos dois sentidos: apontar para uma zona da imagem acende a explicação, e percorrer a lista acende a zona. A lista é o caminho acessível, feita de botões reais — e é por isso que a imagem não tem interatividade própria: um ponto sensível sobre a tabela teria de ser um botão a envolver uma tabela, o que não é válido nem utilizável.
- **O cabeçalho e o rodapé passam a ter tom próprio** — papel frio em claro, carvão azulado em escuro — em vez de serem o fundo da página com um contorno. Num ecrã escuro isso eram três pretos empilhados, e a moldura desaparecia dentro do conteúdo.
- **Barra de progresso de leitura** no limite inferior do cabeçalho, a partir do momento em que a página desce. Decorativa — o número que codifica é o da barra de scroll, que a tecnologia de apoio já expõe.
- **Os cartões de planos mostram no máximo seis módulos** e contam o resto. O Base carrega catorze, o que fazia um cartão mais alto do que um ecrã de portátil — e uma secção de preços que obriga a percorrer duas vezes é uma secção de preços que se salta. A tabela completa continua a um clique.
- **As Perguntas passam a duas colunas** — título e chamada para ação à esquerda, perguntas a ocupar a largura que antes ficava vazia.
- **Copy encurtada** em quase todas as secções. O texto anterior era exato e demasiado longo para uma página que se lê a percorrer.
- A rota `/` passa de `Route::inertia` para `HomeController`, por precisar de ler os planos. Continua a chamar-se `home` e continua a servir a mesma componente `Welcome`.
- Quem visita `/` já autenticado continua a ver a página — o cabeçalho e as duas chamadas para ação trocam para «Ir para o painel» em vez de redirecionar, que é o que se espera de quem chega por um link partilhado e a única forma que não pode entrar em ciclo com o painel.
- **O tour «O LÁPIS por dentro» deixa de existir abaixo de `lg`.** É uma vista de duas colunas cujo objetivo é apontar para uma zona e acender a explicação; num telemóvel colapsa num scroll longo sem nada que o conduza, que é pior do que a maqueta que o visitante já estava a ver. `display: none` tira também o botão da ordem de tabulação, para não ficar nada invisível alcançável. (Os efeitos de hover já não disparavam ao toque — o Tailwind v4 envolve todos os `hover:` em `@media (hover:hover)`.)
- **O tom do cabeçalho e do rodapé passa de azul para o âmbar da marca**, e mais saturado do que a primeira tentativa: `hsl(36 75% 93%)` em claro e `hsl(28 55% 13%)` em escuro, contra os `hsl(38 88% 65%)` do lápis do logótipo. Mesma família, um à luminosidade de papel e outro à de tinta.
- **O tom do texto teve de acompanhar o fundo.** O `text-muted-foreground` é um cinzento escolhido contra branco; sobre o creme novo mede 4,21:1, abaixo dos 4,5:1 que texto normal exige. Saturar o fundo sem mexer no texto teria tornado o rodapé discretamente ilegível. As duas cores de texto do chrome são quentes e medidas — 4,90:1 em claro, 6,77:1 em escuro. O botão «Entrar» ganhou hover próprio pela mesma razão: o token `accent` partilhado é um âmbar pálido escolhido contra branco e, neste fundo, o hover lia-se como não ter acontecido nada.

### Fixed

- **As âncoras do menu pareciam não funcionar em telemóvel, e a culpa era do scroll suave.** A página tem cerca de 13000px num ecrã pequeno; com `scroll-behavior: smooth`, um salto do hero para «Perguntas» animava durante mais de três segundos. Medido com toque emulado, aos 2,5s a página ainda ia a meio caminho (7430 de 8326) — o que quem toca no menu lê como «está partido», não como elegância. Tocar outra vez cancelava a animação a meio, o que explica aterrar «no meio das secções». O scroll suave foi removido: um salto instantâneo é o que uma âncora deve fazer, é igual em todos os browsers incluindo o Safari do iOS, e são menos vinte linhas de código.
- **A gaveta do menu fecha antes de a página rolar.** Enquanto está aberta, o reka-ui põe `overflow: hidden` no body e um scroll pedido nesse momento é simplesmente ignorado. Esperar um número fixo de milissegundos era adivinhação — a animação de fecho não dura o mesmo em todo o lado. Passa a esperar que o painel saia mesmo do DOM, com desistência ao fim de ~1,5s para nenhuma ligação ficar morta.
- **Ao saltar para uma secção, o título ficava a 190px do topo** de um ecrã de 844 — quase um quarto vazio antes de se ler alguma coisa. Ritmo vertical mais apertado no telemóvel e margem de scroll colada ao cabeçalho: passa a 150px, com o topo da secção a 72px.

### Não incluído

- **Preços.** Não existe nenhum preço no produto — nem em configuração, nem em base de dados — e a composição comercial dos planos está na lista do §31. Os cartões mostram o que cada plano CARREGA e dizem «Preço por anunciar» no Pro e no Institucional. O Base diz «Incluído ao criar conta», que é literalmente o que acontece hoje: o registo cria a organização já subscrita ao Base e nada pede cartão.
- Páginas de Termos, Privacidade, Cookies, Sobre e Contacto — não existem, por isso o rodapé não as inventa como links mortos.
- Imagem Open Graph (`og:image`) — sem asset, o cartão grande do Twitter/X renderiza uma caixa vazia, por isso ficou `summary` e não `summary_large_image`.

## [0.45.5] — 2026-08-21

### Fixed

- **Inglês residual na interface, sobretudo em Configurações.** Auditoria global ao `resources/js` confirmou que `lang/pt_PT/{auth,passwords,validation}.php` já estavam completos e ativos (`.env` já define `APP_LOCALE=pt_PT`) — o inglês encontrado era sempre copy fixa nos componentes Vue, nunca mensagens do Fortify/Laravel. Corrigidos Configurações → Perfil, Segurança, Aparência; gestão de 2FA e chaves de acesso (passkeys); páginas de autenticação (login, confirmação de password, etc.); menu do utilizador; exportação de dados; ligações de autoavaliação; e rótulos de acessibilidade (`sr-only`/`aria-label`) em diálogos, painéis laterais, breadcrumb e indicador de carregamento reutilizados em toda a aplicação. Inclui dois toasts que citavam `__('Password updated.')`/"Password temporária" sem qualquer chave `pt_PT` correspondente — ficavam literalmente em inglês em produção. Sem alterar nomes técnicos, enums, rotas, chaves de API ou colunas de base de dados; os dois erros devolvidos pelo pacote externo de passkeys (`@laravel/passkeys/vue`) continuam em inglês por não haver, no projeto, uma forma segura e já usada de lhes definir o idioma.
- **`routes/web.php` com um import fora de ordem** (`InstitutionAdminController` depois de `InstrumentController`, introduzido em 0.45.4), apanhado só agora por `pint --test`.

## [0.45.4] — 2026-08-21

### Fixed

- **O encerramento da organização institucional (Fatia 5) não tinha caminho de UI próprio.** A ação, a janela de recuperação de 90 dias, a reativação e toda a proteção de autorização já existiam e estavam testadas desde a Fatia 5 — mas a única forma de lhes aceder era a secção "Encerrar organização" no fundo de `team/Index.vue` (Equipa), enquanto o item de menu "Administração Institucional" mostrava um placeholder genérico da Fase 7, sem qualquer ligação ao encerramento. Sem alterar a ação, as rotas, a política ou a janela de retenção, a secção passou para uma página própria e mínima em Instituição → Administração Institucional (`institution.index`, `InstitutionAdminController`, componente reutilizável `ClosureCard.vue`), com uma frase explícita a distinguir esta ação — que afeta só a organização institucional — do encerramento da conta pessoal do próprio responsável (Configurações, 60 dias). "Equipa" mantém-se dedicada à gestão de membros e convites.

## [0.45.3] — 2026-08-21

### Changed

- **Clarificado, por auditoria, o comportamento de autoria na clonagem entre organizações (não é um bug).** Registos pedagógicos, estratégias/medidas e relatórios têm autor obrigatório na base de dados — não podem, por regra já existente, ser atribuídos a ninguém que não seja quem os escreveu. Quando o mesmo professor restaura a própria conta para uma organização nova ou vazia, a autoria mapeia-se corretamente, sem qualquer alteração de código — já funcionava. Quando o destino é uma conta genuinamente diferente, esses três domínios ficam corretamente `invalid`; a estrutura e a avaliação sem exigência de autoria pessoal continuam a clonar-se normalmente. A mensagem mostrada nesses casos passa a explicar isto diretamente — "a autoria de X é obrigatória e só pode ser confirmada com a conta que a criou" — em vez de um genérico "não pode ser confirmada com segurança". Ver `docs/backup-schema.md`.

## [0.45.2] — 2026-08-21

### Added

- **Anos letivos e disciplinas restauráveis (`schema_version = 5`).** O backup passa a transportar os dados reais completos dos anos letivos e das disciplinas referenciados pelo grafo pedagógico. Um restauro autorizado para uma organização vazia pode agora criá-los antes das turmas, períodos, domínios, perfis e relatórios que os referenciam, sem inventar datas, estados, país ou código e sem reutilizar um `ulid` pertencente à organização de origem.

### Fixed

- **A clonagem entre organizações (0.45.1) ficava parcial sempre que a organização de destino estivesse genuinamente vazia.** Turmas, inscrições, períodos letivos e domínios continuavam classificados como inválidos porque dependiam do ano letivo e da disciplina resolverem primeiro — e esses dois, até agora, nunca eram criados, só correspondidos por nome. A pré-visualização mostrava "nada novo para importar" mesmo com a clonagem em si a funcionar corretamente para os domínios que não dependiam deles. Resolvido pela mesma correção acima: turmas, inscrições, períodos e domínios já não precisaram de nenhuma alteração própria — resolvem-se corretamente assim que o ano letivo e a disciplina resolvem.

## [0.45.1] — 2026-08-21

### Added

- **Restauro pedagógico para outra organização, com a origem intacta.** Até agora, restaurar um backup para uma organização diferente da que o gerou classificava tudo como não restaurável assim que a organização de origem ainda existisse — mesmo sendo esse exatamente o cenário de copiar dados pedagógicos autorizados para outra conta. Passa a funcionar: quando o `ulid` de uma linha pertence a outra organização, o plano procura agora, só dentro do destino, uma correspondência pela identidade real dessa linha (a mesma chave que a base de dados já usa para a distinguir — ano+sequência de um período, nome de uma escala, rótulo de uma turma, código de um aluno, e por aí em diante; para o punhado de domínios sem essa chave — elementos de avaliação, registos, estratégias — usa-se a combinação de conteúdo que os identifica de forma equivalente, incluindo o hash já guardado num relatório finalizado ou numa avaliação intercalar). Havendo correspondência, é `existente` ou `conflito`, exatamente como uma linha do mesmo destino; não havendo, é `nova`, restaurada com uma identidade própria gerada de raiz — nunca a da origem. A organização de origem nunca é escrita, nunca é lida senão para esta comparação, e nunca perde nenhum dado. Reimportar o mesmo backup para o mesmo destino continua sem criar duplicados, pela mesma correspondência.

### Fixed

- **A verificação de "este registo já existe noutra organização" não via escalas nem tipos de elemento de outras organizações.** `Scale` e `InstrumentType` protegem a visibilidade dos seus registos de sistema com um âmbito de consulta próprio (`scaleVisibility`, `typeVisibility`), não o âmbito genérico `organization` que a verificação removia explicitamente. O resultado: uma escala ou tipo de elemento próprio de outra organização parecia não existir em lado nenhum, caía no caminho de "genuinamente novo" e tentava gravar-se com o `ulid` da origem — falhando com um erro de base de dados em vez de ser tratado como uma clonagem. Corrigido para remover todos os âmbitos da consulta, não só um nome fixo.
- **Um domínio sem correspondência dentro da mesma organização rebentava a classificação.** A verificação da chave de negócio de um domínio (`BuildAssessmentStructurePlan::classifyDomains()`) referenciava a variável que a construía sem a capturar no closure — um erro de PHP a meio da pré-visualização sempre que havia pelo menos um domínio nessas condições.



### Added

- **Restauro completo do grafo pedagógico (schema v2, `schema_version = 4`).** O backup gerado pelo LÁPIS deixa de se limitar a turmas, alunos e inscrições — passa a transportar também períodos letivos, escalas (e os seus níveis), tipos de elemento, domínios, perfis de avaliação e as suas versões (com os pesos de domínio e de período), elementos de avaliação e itens (com as alocações por domínio), pontuações registadas, o registo completo de classificações, modelos e respostas de autoavaliação, avaliações intercalares, registos pedagógicos, estratégias e medidas (com as suas revisões), e relatórios finalizados. Um professor que perca os dados de uma turma pode agora restaurá-la por inteiro a partir de um backup próprio e continuar a trabalhar exatamente onde ficou — o motor de cálculo (`BuildResultsProgression`, `ClassResultsCalculator`) recalcula os resultados a partir dos factos restaurados, nunca de um valor guardado no backup. Ver `docs/backup-schema.md`.
- **O backup transporta factos, nunca resultados.** Nenhuma média, evolução ou estatística de turma é alguma vez exportada ou importada — só o que um professor ou o sistema já escreveu como facto (uma pontuação, uma decisão de classificação já confirmada, uma resposta de autoavaliação). Isto é um princípio estrutural desta fatia, não um detalhe de implementação: duplicar a lógica de cálculo no formato de backup criaria um segundo sítio para essa lógica divergir do primeiro.
- **Escalas e tipos de elemento de sistema, restaurados só por correspondência.** Cada instalação do LÁPIS semeia a sua própria cópia das escalas e tipos de elemento de sistema, cada uma com o seu próprio `ulid` gerado independentemente — por isso estas nunca são criadas por um restauro, só correspondidas por nome/código à instalação de destino. Escalas e tipos de elemento próprios de uma organização continuam a restaurar-se por `ulid`, como qualquer outro registo.
- **Autoria mapeada só quando inequívoca, nunca inventada.** Cada campo de autoria do backup (quem avaliou, quem confirmou, quem criou um registo) é um email — na importação, só é atribuído ao utilizador que está a confirmar essa mesma importação, e só se o email corresponder. Em qualquer outro caso, o campo fica vazio quando a coluna o permite, ou bloqueia a linha inteira quando não permite — nunca é atribuído a outra pessoa da organização de destino.
- **Pré-visualização de importação, agrupada por Estrutura/Avaliação/Acompanhamento/Documentos.** A página de pré-visualização de um restauro passa a mostrar as novas dezenas de domínios organizadas em quatro grupos pedagogicamente reconhecíveis, com contagens de novos/existentes/conflitos/inválidos/não suportados — em vez de uma lista técnica plana. Pontos a rever (conflitos, dados inválidos, linhas não suportadas) continuam sempre visíveis, nunca escondidos, mesmo quando o domínio em causa não tem linha própria na tabela resumo.

### Fixed

- **Nenhum perfil de avaliação estava a ser restaurado.** `AssessmentProfile` não tinha conversão booleana declarada para `is_institutional_template`; o valor viajava pelo JSON do backup como um inteiro (`0`/`1`) em vez de um booleano, e a validação — que exige estritamente um booleano — rejeitava a linha inteira em silêncio. Como todas as versões de perfil dependem do respetivo perfil já ter sido restaurado, o efeito prático era que nenhuma turma recuperava o seu perfil de avaliação, e por isso nenhum resultado se recalculava depois de um restauro. Corrigido com a conversão em falta.
- **A segunda confirmação de um mesmo backup falhava sempre que havia autoavaliações.** As perguntas de um modelo de autoavaliação já existente no destino perdiam a referência ao modelo antes de chegar à escrita, porque a classificação `existing` desse domínio não a transportava — só a `new` o fazia. Corrigido para a incluir também nas linhas já existentes, que é o caminho que uma segunda importação do mesmo backup sempre segue.
- **Tipos de elemento de sistema rebentavam a escrita.** A construção da chave de correspondência de um tipo de elemento de sistema (`instrument_types`) omitia o código nas linhas devolvidas pelo plano, mas a escrita precisa desse código para reconstruir a mesma chave — todo tipo de elemento de sistema (o caso comum, usado por omissão em qualquer elemento de avaliação) fazia a importação falhar.
- **`applied_on` de um elemento de avaliação nunca era restaurado.** Esta coluna é obrigatória na base de dados e é a data comparada com a inscrição de cada aluno na regra de inscrição tardia (§11.4) — sem ela, nenhum elemento de avaliação com pontuações associadas conseguia sequer ser escrito. Adicionada a toda a cadeia: exportação, validação, plano e escrita.



### Added

- **Restauro e importação segura de backup.** Um professor ou responsável pode carregar um backup gerado pelo próprio LÁPIS (o ZIP completo de uma exportação, ou apenas `backup-lapis.json`) em Configurações → Importar dados, rever uma pré-visualização de tudo o que seria criado, existente, em conflito ou não suportado, e só então confirmar — nada é escrito antes da confirmação explícita. Restaura turmas, alunos e inscrições com a identidade original (`ulid`) preservada, o que torna importar o mesmo backup duas vezes seguro (a segunda vez não cria duplicados). Nunca sobrescreve um registo existente que tenha divergido localmente — fica marcado como conflito, nunca em merge silencioso. Anos letivos e disciplinas em falta no destino bloqueiam apenas a turma que os referencia, com uma mensagem clara em vez de inventar dados; elementos de avaliação e classificações são sempre marcados como não suportados nesta versão, por o formato de backup ainda não transportar os dados necessários para os recriar em segurança. Ver `docs/data-import.md`.
- **Segurança de ficheiro dedicada ao restauro.** O ZIP nunca é extraído para disco — só a entrada `backup-lapis.json` é lida diretamente, depois de validar todas as entradas uma a uma (limite de 500 entradas, 20 MB por entrada, 50 MB no total, e rejeição de qualquer nome de entrada com travessia de diretório ou caminho absoluto). Um leitor separado varre o conteúdo à procura de qualquer chave com forma de segredo (password, token, 2FA, passkey, SMTP, etc.) a qualquer profundidade e rejeita o ficheiro inteiro se encontrar alguma — antes mesmo de qualquer campo ser lido para a base de dados.
- **Limitação documentada: identidade global de `ulid`.** `classes.ulid`, `students.ulid` e `enrollments.ulid` são únicos em toda a base de dados, não por organização — restaurar para uma organização diferente da de origem só cria registos novos se a origem já não os tiver. O plano de importação deteta isto na pré-visualização (classificando a linha como inválida, com uma mensagem explícita) em vez de deixar a escrita falhar com um erro SQL bruto.
- `php artisan data-imports:prune`, agendado de hora a hora, fecha restauros por confirmar passado o prazo de expiração e limpa o ficheiro carregado e quaisquer ficheiros órfãos — nunca os dados já restaurados.
- `GenerateDataExport` passa a `schema_version = 3`: cada linha de `enrollments` no backup transporta agora `enrolled_on`, `left_on` e `class_number`, o mínimo necessário para recriar uma inscrição sem inventar uma data. Backups `schema_version = 2` já emitidos continuam legíveis; linhas que precisariam de `enrolled_on` para serem criadas ficam marcadas como não suportadas em vez de inventarem a data em falta.
## [0.43.0] — 2026-08-21

### Added

- **Encerramento recuperável de conta pessoal (60 dias).** Um utilizador pode pedir o encerramento da própria conta em Configurações — a conta fica disponível para recuperação e exportação durante 60 dias; pode reativá-la a qualquer momento dentro desse prazo. Ao fim do prazo, fica apenas **elegível** para eliminação — nada é apagado automaticamente. Bloqueado se a pessoa for responsável por alguma organização institucional ativa, até transferir a responsabilidade primeiro. Ver `docs/account-closure.md`.
- **Encerramento recuperável de organização institucional (90 dias).** O responsável (owner) pode pedir o encerramento da organização — membros, responsável e todos os dados pedagógicos permanecem intactos; só fica bloqueada nova atividade de escrita durante a janela. Qualquer membro vê um aviso, mesmo sem acesso à página de Equipa; só o responsável pode pedir ou cancelar.
- **Bloqueio de atividade normal durante o encerramento.** Novo middleware que permite sempre leitura, e durante uma janela de encerramento ativa restringe escrita a um conjunto reduzido de ações seguras (cancelar o encerramento, exportar dados, terminar sessão, mudar de organização, gerir password/2FA/passkeys). Nunca afeta outras organizações da mesma pessoa nem a organização pessoal.
- **Pré-visualização de elegibilidade para retenção, só de leitura.** `php artisan retention:status` (com `--json`) lista contas e organizações em encerramento com dias restantes, exportações expiradas por limpar, anos letivos fora da janela pedagógica por organização, e a contagem de eventos de auditoria fora da janela de segurança — nunca apaga nada. Visibilidade equivalente, também só de leitura, na ficha de conta do backoffice.
- **Estrutura do Ano Letivo, centralizada em Configuração.** Nova entrada na barra lateral que reúne a gestão de Anos letivos e Disciplinas (já existente, sem alteração de rotas, controllers ou policies) sob um único separador. O seletor de contexto no topo continua a permitir escolher ano letivo/disciplina, mas deixa de ser o único caminho até à sua gestão — e mostra "Sem ano letivo configurado" / "Sem disciplinas configuradas" em vez de um traço vazio quando não existe nenhum. Ver `docs/academic-structure.md`.

### Fixed

- **`data-exports:prune` falhava sempre a partir do scheduler.** Agendado de hora a hora desde a Fatia 4, este comando lançava `TenantNotResolvedException` sempre que corria fora de um pedido HTTP — ou seja, sempre que o scheduler o disparava — porque a sua query de limpeza estava scoped à organização, mas nenhuma organização é resolvida num contexto de consola. O teste existente não apanhou isto por correr logo a seguir a um pedido HTTP simulado, que deixava um tenant "preso" na mesma execução. Corrigido para operar explicitamente entre organizações (`withoutGlobalScope('organization')`), com um novo teste que reproduz a condição real do scheduler.
- **Eliminar a própria conta ressuscitava-a.** `ProfileController::destroy()` invalidava a sessão antes de terminar; ao mover essa ordem para acomodar a nova guarda de encerramento institucional, `Auth::logout()` — chamado sobre a mesma instância que acabara de ser apagada — voltava a inserir a linha ao ciclar o remember token num modelo já marcado como não existente. Corrigido operando sobre uma cópia distinta.
- **Apagar a própria conta sendo responsável por uma instituição só falhava com um erro SQL cru.** `DeleteUserAccount` deixa agora uma mensagem explícita — "transfira a responsabilidade primeiro" — em vez de deixar a restrição de chave estrangeira ser a primeira UX.

### Changed

- O prop partilhado `scope.academicYear` (seletor de contexto no topo) deixou de estar permanentemente vazio — reflete agora o ano letivo atual da organização, pela mesma heurística já testada que os relatórios de retenção usam.

## [0.42.6] — 2026-08-20

### Fixed

- **Criação de turma pouco descoberta na validação manual.** A página Turmas já tinha "Nova turma" como botão principal no topo — mas o estado vazio ("ainda sem turmas") mostrava só texto, sem ação clicável. Passa a ter também um botão "Criar a primeira turma", reutilizando exatamente a mesma rota/formulário/validação/action que "Nova turma" já usa — nenhum fluxo novo. Auditado o seletor de contexto no topo (Ano letivo/Disciplina/Ano/Turma/Período): não tem nenhuma ação de criação — os seletores "Ano", "Turma" e "Período" estão simplesmente desativados (fase futura), nada a remover aí.

## [0.42.5] — 2026-08-20

### Changed

- **A exportação de dados passa a produzir um workbook Excel legível, em vez de CSVs técnicos.** Validação manual encontrou os CSV difíceis de interpretar no Excel — colunas com ids técnicos, sem formatação. `Exportacao-LAPIS.xlsx` substitui os CSV: uma folha "Resumo" (sempre presente) mais uma folha por domínio com dados (Turmas, Alunos, Elementos de Avaliação, Avaliações, Classificações, Autoavaliações, Estratégias e Medidas, Registos, Relatórios) — só as que fizerem sentido para os dados existentes. Cabeçalhos em PT-PT, primeira linha fixa, filtro automático, larguras ajustadas, datas como datas Excel, números como números.
- **Nomes em vez de identificadores técnicos.** Nenhuma folha mostra `organization_id`, `class_id`, `student_id` ou equivalente como coluna principal — os dados são resolvidos para Organização, Turma, Aluno, Disciplina, Ano letivo, etc.
- **Terminologia igual à do resto do LÁPIS.** "Elementos de Avaliação", "Estratégias e Medidas", "Média Ponderada", "Proposta", "Classificação atribuída" — os mesmos termos já usados nas páginas de Classificações e Estratégias, nunca "Instrumentos", "Intervenções" ou "Resultado" genérico. A Média Ponderada e a Proposta são lidas dos mesmos serviços que a página de Classificações já usa (`BuildResultsProgression`, `ScaleProposalResolver`), chamados uma vez por turma — nunca recalculadas nem uma fórmula paralela.
- **`backup-lapis.json` substitui `manifest.json`** como o backup técnico estruturado (ids estáveis, relações, pronto para uma futura importação) — não se destina a leitura direta; o XLSX é o documento para isso.

### Security

- Sem alteração de scope: o XLSX só contém o que o utilizador já podia exportar — as próprias turmas (`class_teachers`), nunca o trabalho pedagógico de colegas, mesmo para o responsável institucional.

## [0.42.4] — 2026-08-20

### Fixed

- **Ações da página Equipa eram só ícones, sem explicação.** Na validação manual foi preciso adivinhar o que "Transferir responsabilidade" e "Remover da organização" faziam. Os dois botões passam a mostrar o texto completo junto do ícone (com `aria-label` e `title` PT-PT), em vez de depender só do ícone — não fica dependente de hover, funciona em ecrãs táteis, e não obriga a adivinhar.
- Copy do diálogo de confirmação de transferência ajustada ao texto sugerido: "Vai transferir a responsabilidade da organização para {Nome}. Deixará de ser responsável e continuará como membro da organização."

## [0.42.3] — 2026-08-20

### Fixed

- **"Transferir responsabilidade" na página Equipa não tinha confirmação forte.** Substituído o `confirm()` genérico do browser pelo componente `Dialog` já usado em "Sair da organização" e "Delete account" — indica o nome de quem vai passar a responsável, que o utilizador atual deixa de o ser e continua como membro. Clicar no ícone só abre o diálogo; só o botão "Transferir responsabilidade" dentro dele envia o pedido. Proteção contra duplo-clique preservada.

## [0.42.2] — 2026-08-20

### Fixed

- **Transferência de responsabilidade redirecionava o antigo responsável para uma página que já não podia ver.** A transferência em si sempre funcionou corretamente (confirmado pelo próprio registo de auditoria de produção) — o bug estava no destino do redirecionamento: `TeamController::transferOwnership` enviava sempre para `/team`, uma página só para o responsável (`OrganizationInvitationPolicy::viewAny`). Quem acabou de transferir a responsabilidade deixa de o ser nesse preciso instante, por isso a página seguinte devolvia sempre 403 — uma transferência bem-sucedida parecia ter falhado. Corrigido para redirecionar para `dashboard`, o mesmo destino já usado por `OrganizationController::switch()` e `OrganizationMembershipController::leave()` exatamente por esta razão.
- Botões "Transferir responsabilidade" e "Remover da organização" na página Equipa ganham proteção contra duplo clique.

## [0.42.1] — 2026-08-20

### Added

- **Fatia 4 — UI de governação de membros e exportação.** Página Equipa ganha "Remover da organização" e "Transferir responsabilidade" por membro, com confirmação forte; página de definições de perfil ganha "Sair da organização" (ou a instrução para transferir primeiro, se for o responsável) e a ligação para "Exportar os meus dados"; nova página "Turmas a Reatribuir" no grupo Instituição, com seleção de um membro atual por turma órfã.

## [0.42.0] — 2026-08-20

### Added

- **Fatia 4 — saída e governação de membros.** Um membro pode sair de uma organização institucional, o responsável pode remover outro membro e pode transferir a responsabilidade para um membro atual. As três mutações de governação recusam sessões de suporte impersonadas e deixam rasto de auditoria.
- **Reatribuição de turmas sem professor.** Turmas em preparação ou ativas sem qualquer linha em `class_teachers` são detetadas como estado derivado, sem coluna nem migração, e podem ser atribuídas pelo responsável a um membro atual da mesma organização.
- **Exportar os meus dados.** Qualquer conta, em qualquer plano, pode pedir uma cópia ZIP dos dados a que tem acesso — as próprias turmas e o que lhes está associado, nunca o trabalho pedagógico de colegas. Um responsável institucional recebe adicionalmente a lista da equipa e o registo de auditoria a que já tinha acesso, nunca dados pedagógicos nominais extra. Gerado de forma síncrona para `storage/app/private`, nunca público; fica disponível 24 horas e é depois removido por `data-exports:prune` (agendado a cada hora). Inclui `manifest.json` e um `README.txt` que enumera o que nunca é incluído (password, 2FA, passkeys, tokens de sessão/convite, segredos de configuração).
- **Arquitetura de política de conservação de dados.** `config/retention.php` fixa os alvos de retenção (dados pedagógicos: ano letivo atual + 3 anteriores; conta pessoal encerrada: 60 dias; organização institucional encerrada: 90 dias; logs técnicos: 90 dias; auditoria: 3 anos; backups técnicos: 30–60 dias; exportações: 24 horas), lidos por `App\Support\Retention\RetentionPolicy`. `AcademicYearRetentionClassifier` conta sempre em anos letivos (ordenação por `starts_on`), nunca por `created_at`, e nunca marca nada como "elegível para eliminação" — só `within_retention`. `ClosureRetention` implementa a fronteira de recuperabilidade (estritamente "menor que"), pronta a ligar a um futuro fluxo real de encerramento — nenhuma coluna nova foi criada para isso.
- Cobertura feature explícita para isolamento entre organizações, manutenção de contas e memberships não relacionadas, transferência imediata de autoridade, reatribuição com e sem co-docente, preservação de alunos/inscrições/evidências/autoria histórica, segurança da exportação (ficheiro privado, sem segredos, negado a quem não pediu) e fronteiras exatas da política de retenção.

### Security

- Saída e remoção retiram apenas as atribuições atuais em `class_teachers` da organização afetada. Nenhum aluno, inscrição ou registo pedagógico é apagado e nenhum campo histórico `*_by`/`causer_id` é reescrito.
- `DataExportPolicy` nega o download a qualquer pessoa que não seja quem pediu a exportação, mesmo dentro da mesma organização — o responsável institucional não pode descarregar a exportação de outro membro.

### Não incluído nesta fatia

- Nenhum job de purga, anonimização ou eliminação de dados reais além da limpeza do próprio ZIP de exportação expirado. Nenhuma coluna de encerramento de conta/organização. Nenhuma role intermédia, resolução de duplicados de alunos, ou alteração a fórmulas/resultados/planos.

## [0.41.1] — 2026-08-20

### Investigado

- **Suposta regressão no fluxo público de convites (Fatia 3).** Reportado um convite válido a ser recusado num `GET /invitations/{token}` sem sessão. Auditados a rota, o controller, `AcceptOrganizationInvitation::findByToken()` e o scope de tenancy em `OrganizationInvitation` — sem defeito encontrado: o lookup por `token_hash` já ignora corretamente o scope de organização antes de qualquer tenant estar resolvido, e um `GET` simples nunca aceita o convite (confirmado ao vivo: o token efetivamente enviado resolveu corretamente e o registo ficou por aceitar). A causa foi um erro de transcrição do token de 64 carateres no relato (`0`↔`O`, `M`↔`m`), não um bug de código.

### Added

- Teste de regressão explícito (`a_bare_get_with_no_session_never_accepts_the_invitation`) que fixa em código o comportamento verificado: um `GET` sem sessão a um convite válido nunca marca `accepted_at`/`cancelled_at` nem cria conta ou membership.

## [0.41.0] — 2026-08-20

### Added

- **Fatia 3 — convites e equipa institucional.** O responsável de uma organização institucional passa a convidar pessoas por email para a organização, em vez de precisar do backoffice do platform admin para cada membro.
- **Página Equipa**, só para o responsável — lista os membros atuais e os convites pendentes, e tem o formulário para convidar. Convidar o mesmo email outra vez renova o convite existente em vez de duplicar; o link anterior deixa de funcionar. Cancelar um convite pendente marca-o, não o apaga — fica no histórico.
- **O link do convite funciona com conta existente ou nova, sem duplicar o registo.** Alguém já com conta é levado a entrar; alguém sem conta é levado a criá-la — reutilizando o registo do Fortify tal como está, com a password sempre escolhida pela própria pessoa e nunca enviada por email. Nos dois casos, ao terminar, a pessoa junta-se automaticamente à organização e é levada ao Painel do Professor já nesse contexto.
- **A prova de acesso ao email não se pede duas vezes.** Quem chega pelo link do convite já demonstrou controlar essa caixa de correio; a verificação de email do Fortify é dada como cumprida nesse preciso caso, em vez de pedida de novo.
- Um utilizador autenticado com um email diferente do convidado nunca aceita em silêncio — vê uma página clara a explicar a situação, com a opção de terminar sessão para abrir o link com a conta certa.

### Changed

- A organização institucional passa a ter membros para além do responsável através deste caminho — o backoffice da Fatia 2 mantém-se disponível para o platform admin, mas deixa de ser o único.

### Não incluído nesta fatia

Remover membro, sair da organização, transferir propriedade, coordenador/direção ou qualquer papel intermédio — ficam para a Fatia 4.

## [0.40.0] — 2026-08-20

### Added

- **Fatia 2 — organização institucional e multiutilizador base.** Infraestrutura mínima para uma organização ter mais do que um utilizador, sem ainda construir convites, página Equipa ou papéis intermédios.
- **O backoffice cria organizações institucionais.** A mesma página «Nova conta» ganha a escolha entre Pessoal e Institucional. O responsável pode ser um utilizador novo (que fica também com a sua própria organização pessoal, como qualquer conta nova) ou um utilizador já existente (a sua organização pessoal mantém-se intocada). Criação atómica: organização, dono no `owner_id` **e** no pivot de membership, e subscrição — nunca um dono sem membership, que é o que impedia a Fatia 1 de ter algo real para gerir.
- **Gestão mínima de membros no backoffice.** A ficha de uma organização institucional ganha um bloco «Membros» — nome, email, Responsável/Membro, estado — e um formulário para o platform admin adicionar um utilizador já existente por email. Não é um convite: sem token, sem aceitação. Pertencer à organização pessoal e a uma institucional ao mesmo tempo é o suporte para isto.
- **Seletor de organização.** Quem pertence a mais do que uma organização vê, no menu do utilizador, a lista de organizações com um indicador da atual; quem só tem uma continua sem ver nada de novo. Trocar (`POST /organizations/switch`) exige pertencer à organização alvo — verificado no servidor, nunca só pela UI — e leva sempre ao Painel do Professor, nunca a uma página com um id da organização anterior.

### Changed

- **Módulos e plano passam a acompanhar a organização selecionada, não a sessão de login.** Ao trocar de organização, os `modules` e o menu lateral recalculam-se a partir da subscrição da organização atual — confirmado sem logout entre uma organização Base e uma Pro/Institucional.
- O predicado de subscrição inicial (`CreatePersonalOrganization`) foi extraído para `SubscribeOrganization`, partilhado agora com a criação institucional — a mesma regra escrita uma só vez, não duplicada.

### Não incluído nesta fatia

Convites por email, página Equipa, remoção ou saída de membro, transferência de propriedade, papéis coordenador/direção — ficam para as Fatias 3 e 4.

## [0.39.0] — 2026-08-20

### Added

- **Fatia 1 — segurança multiutilizador.** Prepara o que acontece no dia em que uma organização tiver mais do que um membro, sem ainda construir convites, equipa ou seletor de organização — só as duas regras de fronteira que têm de existir antes de qualquer uma dessas coisas.
- **Registo de atividade: um membro vê só os seus próprios eventos; o responsável da organização vê o registo inteiro.** Até aqui `/activity` mostrava os últimos 100 eventos da organização a qualquer pessoa autenticada, sem filtro. Passa a aplicar `causer_id = utilizador` para um membro normal, e sem filtro para quem é dono (`organizations.owner_id`) — porque o registo de atividade é uma função de segurança institucional, não um diário pessoal. Numa organização pessoal o resultado não muda: há sempre uma só pessoa, por isso as duas regras devolvem os mesmos eventos.
- **Configuração partilhada passa a ter dono.** Anos letivos, disciplinas, perfis de avaliação e escalas não têm variante "pessoal" — pertencem sempre à organização inteira. Um membro continua a lê-los e a usá-los (uma turma precisa de um perfil de avaliação para ser avaliada); só o responsável da organização os cria, edita ou apaga. Numa organização pessoal, o dono é a única pessoa que lá está — nada muda para quem usa o LÁPIS sozinho hoje.
- Nas páginas afetadas, os controlos de criar/editar/apagar deixam de aparecer a um membro sem essa permissão, em vez de aparecerem e falharem com 403 ao serem usados. A autorização em si continua só no servidor — a UI só evita o percurso morto.

### Changed

- `OrganizationPolicy`, `ReportPolicy` e `ReportTemplatePolicy` já implementavam exatamente esta regra (ler é de todos, escrever é do dono); o predicado que cada uma duplicava à sua maneira foi extraído para `User::owns()`/`ownsCurrentOrganization()`, para as quatro policies novas apontarem ao mesmo sítio.

## [0.38.4] — 2026-08-20

### Changed

- **A secção «Apagar definitivamente» deixa de falar em desativar "a conta".** Depois de separar utilizador, subscrição e eliminação no resto da ficha (0.38.3), esta frase continuava a misturar os três sob um único "conta". Passa a nomear as duas peças certas: desativar um **utilizador** bloqueia a pessoa; a eliminação definitiva é a exceção, só possível sem dados associados. Sem alteração à regra de bloqueio, ao endpoint `DELETE` ou ao que conta como dependência.

## [0.38.3] — 2026-08-20

### Changed

- **A ficha da conta no backoffice separa visualmente o que é da pessoa, o que é administrativo e o que é da organização.** No bloco «Dono», os campos de nome/email passam a ter o seu próprio subtítulo («Dados do utilizador»), e as ações de suporte — verificar email, promover a admin, aceder como utilizador, desativar — ficam num bloco «Ações administrativas» separado, em vez de tudo misturado sob um único título. Sem alteração a rotas, validação, `email_verified_at`, `deactivated_at`, guardas ou lógica de subscrição — só layout e texto.
- **Nomes de botão mais precisos sobre o que cada ação afeta.** «Guardar dados» → «Guardar alterações»; «Impersonar (suporte)» → «Aceder como utilizador» (com explicação em tooltip); «Desativar conta» / «Reativar conta» → «Desativar utilizador» / «Reativar utilizador»; «Suspender» / «Reativar» da subscrição → «Suspender subscrição» / «Reativar subscrição». A distinção que já existia — desativar tira o acesso a uma pessoa, suspender tira o produto à organização — fica explícita nos próprios rótulos, não só no texto de apoio por baixo.

## [0.38.2] — 2026-08-20

### Fixed

- **O formulário de editar utilizador ganha um rótulo próprio e feedback ao guardar.** O código já existia desde a Fatia 0, mas os assets de produção em `public/build` tinham sido compilados antes desse commit — quem validasse em `http://lapis.test` via build estático via a versão anterior, sem nenhuma das alterações da Fatia 0. Corrigido reconstruindo os assets. Aproveitado para tornar o controlo explícito («Editar utilizador», acima dos campos, em vez de inputs soltos) e para o guardar deixar de ser mudo: passa a mostrar a mesma notificação de sucesso que criar ou apagar uma conta já mostram.

## [0.38.1] — 2026-08-20

### Fixed

- **A lista de contas não tinha botão para criar uma conta.** A rota `/admin/accounts/create` sempre existiu, mas só se lá chegava a escrever o URL à mão — a página nunca teve o link. `/admin` ganha "Nova conta".

## [0.38.0] — 2026-08-20

### Added

- **O backoffice passa a gerir contas, não só a criá-las.** Até aqui o Superadmin provisionava uma conta e ficava sem forma de a editar. `/admin/accounts/{organização}` ganha um formulário para corrigir nome e email — mudar o email repõe a verificação a zero, e a conta segue o fluxo normal a partir daí. Fica registado em auditoria (`admin.user_updated`).
- **Desativar uma conta é diferente de suspender uma subscrição, e agora ambos existem.** Suspender (já existia) tira o plano à organização inteira; desativar (novo) tira a uma pessoa a capacidade de entrar, sem tocar no plano — a distinção que passa a fazer sentido no dia em que uma organização tiver mais do que um membro. Nova coluna `users.deactivated_at`. O bloqueio corre por middleware (`EnsureUserIsActive`) e por `Fortify::authenticateUsing`, para apanhar as três portas de entrada: o formulário de login, uma sessão já aberta no momento da desativação, e passkeys/"lembrar-me". Um administrador não se consegue desativar a si próprio nem ao último admin da plataforma ainda ativo.
- **Remoção definitiva, excecional e protegida.** `DELETE /admin/accounts/{organização}` só avança numa organização pessoal, sem dados pedagógicos associados (turmas, alunos, inscrições, elementos de avaliação, registos, intervenções, relatórios, perfis de avaliação) e sem rasto de auditoria — o que, na prática, só acontece numa conta que nunca chegou a ser usada. Havendo qualquer coisa, recusa com a lista do que bloqueia; nunca apaga histórico para o delete passar. Uma organização institucional nunca é apagada por aqui.
- A lista de contas (`/admin`) e a ficha de cada uma passam a mostrar o estado de acesso da pessoa — separado do estado da subscrição, que já lá estava.

## [0.37.1] — 2026-08-20

### Fixed

- **As mensagens de erro das palavras-passe deixam de ser códigos.** Quem definia uma palavra-passe via «validation.password.mixed» ou «validation.password.uncompromised» — o identificador interno da mensagem, não a mensagem. Faltavam ao ficheiro de português **47 mensagens de validação**, entre elas todas as das regras de palavra-passe. Agora dizem o que corrigir: «A palavra-passe tem de conter pelo menos uma letra maiúscula e uma minúscula», ou «Esta palavra-passe já apareceu numa fuga de dados pública e não pode ser usada. Escolha outra — de preferência várias palavras sem relação entre si.»
- **Os requisitos aparecem antes de falhar, não depois.** As páginas de criar conta e de definir nova palavra-passe passam a listar o que é exigido — comprimento, maiúsculas e minúsculas, algarismo, símbolo — em vez de os revelar uma recusa de cada vez. A lista é gerada a partir das regras reais do servidor, por isso não pode divergir delas.
- **As sete páginas de autenticação passam a estar em português.** Entrar, criar conta, recuperar e definir palavra-passe, confirmar palavra-passe, autenticação em dois passos e verificação de e-mail estavam em inglês, como vieram do template original.

## [0.37.0] — 2026-08-20

Três módulos novos — Relatórios, Acompanhamento do Aluno e a área de ação
pedagógica reescrita — mais a reorganização da navegação que os passou a
arrumar. Nenhuma fórmula de avaliação mudou.

### Added

#### Relatórios

- **Um relatório passa a ser um objeto da aplicação, não um download.** É criado, editado, finalizado, exportado, listado e reutilizado. Um relatório derivado de outro herda o que já foi escrito e mantém a referência ao original.
- **Relatório de turma**, com as secções que descrevem os dados: quem é a turma, a leitura principal, a distribuição das classificações atribuídas, os domínios, a evolução, o diário de bordo, o que o professor declarou sobre a planificação, as intervenções registadas e um fecho. Cada frase nomeia a leitura de que fala — uma percentagem sem a sua base não é um facto.
- **Relatório individual**, construído a partir da mesma leitura da turma. O número do aluno e o da turma saem do mesmo cálculo, por isso «72,1%, acima da média da turma (66,4%)» são dois números do mesmo momento e não podem discordar entre si.
- **Relatório por registo de diário**, com a unidade nunca convertida. «10 verificações de trabalho de casa, realizadas em 8 registos» é uma afirmação sobre verificações; transformá-la numa percentagem de alunos seria dizer outra coisa. Cada contagem leva o seu denominador em texto.
- **Relatório institucional** (plano Institucional), que se recusa a juntar escalas incompatíveis. «1 a 5» e «0 a 20» não são um eixo comum: as classificações são agrupadas por escala, cada grupo tem o seu parágrafo e a sua taxa, e não há total nenhum na página. As «Notas de comparabilidade» dizem sempre o que não pôde ser comparado.
- **Camada pedagógica — perguntada, nunca inferida.** O LÁPIS guarda ocorrências disciplinares e registos de mérito; não guarda comportamento nem atitude. As secções que caracterizam comportamento, nomeiam dificuldades ou propõem medidas escrevem a partir das respostas do professor, e de nenhum dado.
- **Finalizar congela o documento.** Ao finalizar, texto, estrutura, números, timbre, âmbito temporal e as respostas do professor são copiados para dentro do relatório e selados. Uma nota corrigida em maio, um logótipo trocado ou o nome oficial do agrupamento reescrito não alteram o relatório assinado em fevereiro — reimprimi-lo não corre uma única consulta.
- **Exportação em PDF e Word**, as duas a partir da mesma estrutura final. Um rascunho sai carimbado RASCUNHO em ambos os formatos.
- **Modelos de relatório.** Um modelo guarda a organização de um documento — que secções entram, por que ordem, com que tom — e nunca o seu conteúdo. Há modelos do sistema, da escola e pessoais; um relatório pode começar a partir de um, e um rascunho pode ser guardado como modelo.
- **Reordenar as secções de um rascunho**, com o rato ou pelo teclado.
- **Biblioteca pedagógica** de dificuldades, estratégias e objetivos, que sugere sem preencher: o que o professor escolhe é copiado no momento da escolha, por isso reescrever uma entrada em setembro não muda o que um relatório de fevereiro diz.
- **Análise Pedagógica nos Relatórios** é uma capacidade nova dos planos Pro e Institucional. As secções descritivas continuam no plano Base — o que distingue os planos é o relatório poder *interpretar*.

#### Acompanhamento do Aluno

- **O ano de um aluno contado como uma história, não como um painel.** Onde está → como evoluiu → em quê → o que aconteceu, que é a ordem das perguntas que um professor faz. Quatro indicadores no topo e nem mais um, cada um a dizer a que leitura pertence.
- **Nada é recalculado.** A página lê os números canónicos que já existem, junta o percurso por período e as autoavaliações, e escolhe — não há motor de cálculo novo, logo não há forma de discordar do resto da aplicação.
- **A ficha do aluno mostra as suas intervenções** e permite abrir uma nova sobre o aluno que está a ser lido, sem procurar a turma.

#### Estratégias e Medidas

- **Uma intervenção passa a registar o raciocínio, não só a ação:** porquê, o quê, para quê, e o que se observou depois. Nada disto é obrigatório — registar algo pequeno continua tão rápido como era, e uma intervenção antiga mostra «sem objetivo registado» em vez de um objetivo inventado.
- **Acompanhar uma intervenção ao longo do tempo.** «+ Acompanhamento» acrescenta ao histórico sem editar a intervenção: cada entrada é datada e lida para a frente — iniciada, acompanhada, avaliada, concluída. Funciona no telemóvel.
- **«Rever em»**, a data do próprio professor, e a única coisa que torna uma intervenção pendente. Nenhuma regra a inventa a partir do tempo decorrido.
- **Dois estados novos:** «suspensa» (pausada, pode retomar) é diferente de «cancelada» (abandonada), e uma apreciação pode dizer «necessita de reformulação».

#### Apoio à redação (opcional, por configurar)

- **Um botão que oferece dizer melhor uma secção, e não escreve nada de novo.** Diz «Aperfeiçoar redação» e não «Gerar com IA», porque as frases foram escritas a partir de dados verificados antes de alguém clicar. Uma secção de cada vez, a proposta aparece ao lado do parágrafo que substituiria, e «Manter atual» é um botão a sério.
- **Sem fornecedor escolhido, deliberadamente.** O LÁPIS é instalado com esta camada desligada e sem nenhuma empresa nomeada: não há motor, endereço nem modelo por omissão. Enquanto não for configurada por quem administra a instalação, a funcionalidade anuncia-se como indisponível — e os Relatórios funcionam inteiramente sem ela. Os factos nunca vêm daqui: só a redação.

### Changed

- **O menu passou a estar ordenado pelo trabalho do professor** — organizar, avaliar, acompanhar, intervir, documentar — e não pela ordem em que foi construído. As áreas transversais ficam em baixo.
- **«Instrumentos» é agora «Elementos de Avaliação»** e **«Intervenções» é agora «Estratégias e Medidas»**: a segunda área é mais larga do que as medidas formais — abrange diferenciação, apoio ao estudo, apoio à interpretação de enunciados e estratégias de autorregulação. Os endereços não mudaram.
- **Cada entrada do menu diz para que serve**, em tooltip e no nome lido por um leitor de ecrã, antes de o professor clicar.
- **«Resultados» deixou de ser um sítio para onde se navega.** A pergunta é «como está esta turma?»: o seletor abre agora a leitura da turma, e a grelha operacional onde se decide uma classificação está a um clique dela. Nenhuma rota foi removida.
- **Os títulos das secções da barra lateral usam o amarelo da marca**, discreto e mais legível do que o cinzento que substituem.

### Fixed

- **Intervenções importadas antes de o módulo ter tipos deixam de imprimir o que a importação deixou para trás.** Um título «Legado sem dominio» e uma descrição «x» estão genuinamente guardados, mas numa lista leem-se como uma categoria e uma observação pedagógicas, que não são.
- **Um relatório só explica a diferença entre registos e alunos quando ela existe.** Dizer «8 registos sobre 8 alunos» é ruído; dizer «10 verificações em 8 registos» é informação.
- **A pré-visualização da identidade da escola deixa de ser espremida** para uma coluna estreita nas Definições.
- Os relatórios deixaram de fazer perguntas cujas respostas nunca chegariam a ser impressas.

## [0.36.0] — 2026-08-19

### Definições → Identidade da escola

- **A escola passa a poder identificar-se uma vez.** Nome oficial, nome curto, morada, código postal, localidade, telefone, email e website, mais os dados administrativos opcionais — código da escola, NIF, departamento, país e um texto de rodapé.
- **Logótipo com carregamento, substituição e remoção.** PNG, JPG ou WebP até 2 MB; o ficheiro fica em armazenamento privado e só é servido a quem pertence à organização. Substituir apaga o anterior.
- **Nada é obrigatório.** Uma escola que hoje só sabe o nome guarda o nome; um campo deixado em branco fica por preencher e não como texto vazio. O que é escrito é guardado tal como foi escrito.
- **Pré-visualização do cabeçalho.** Mostra exatamente o que um documento vai imprimir, sem linhas vazias quando faltam contactos, e diz quando ainda não há nada configurado.
- **Quem administra a organização altera; quem lá trabalha vê.** Uma escola nunca lê nem sobrepõe a identidade de outra.
- **Preparação para os documentos.** A identidade fica disponível num ponto único para que os relatórios e exportações futuros a recebam já pronta, em vez de cada um voltar a pedir estes dados. Esta versão não gera ainda nenhum documento.

## [0.35.0] — 2026-08-18

### Resultados → Estatística: uma visão geral de desempenho

- **A turma lida como um todo.** Uma página nova que agrega o que Resultados e o Quadro Síntese já mostram — médias, distribuição, domínios, evolução — sem recalcular nada: os números são os mesmos, apenas contados e agrupados.
- **Quatro indicadores no topo**: o resultado da turma, a taxa de sucesso, quantos alunos têm resultado e como evoluiu. Cada um diz sobre quantos alunos foi calculado, porque uma percentagem sem a sua base é um número que ninguém pode conferir.
- **Gráficos com linguagem própria.** A forma segue os dados — um momento é um número, dois são duas pontas, três ou mais ganham série — e o Chart.js só é carregado quando é mesmo preciso.
- **Onde a turma se espalha, e o mapa da turma.** O valor está sempre escrito; a cor só o reforça. Escolher um domínio ou uma classificação realça esses alunos em toda a página, sempre com forma de limpar a seleção.

### Avaliação contínua: qual é o resultado do momento

- **A leitura principal deixa de ser sempre a média isolada do período.** No primeiro momento do ano, a Média Ponderada do período é o resultado; a partir daí é a Média Ponderada Acumulada, que é o que traduz a avaliação contínua e aquilo que a classificação acompanha.
- **A regra vem do perfil, não do calendário.** É lida da configuração de continuidade de cada período, por isso funciona com semestres, trimestres ou períodos, e uma escola cujo segundo período não acumule vê a leitura ajustar-se sozinha.
- **A média isolada continua disponível** como leitura suplementar, com um comutador «Avaliação contínua / Só neste período» que muda os resultados apresentados — e nunca as classificações nem a taxa de sucesso.
- **Duas evoluções, com nomes diferentes.** «Evolução do desempenho» compara o trabalho de cada período; «Evolução na avaliação contínua» compara o resultado que respondia em cada momento. Um aluno pode cair vinte pontos como período e cinco como ano: as duas frases são verdadeiras e não se substituem uma à outra.

### A classificação atribuída é a fonte oficial

- **Taxa de sucesso, distribuição e mudanças de nível contam as classificações que o professor atribuiu** — não as menções em que as médias calhem cair. Uma média em «Bom» com nível 2 atribuído conta como negativa.
- **Uma proposta não é uma decisão.** Só uma classificação confirmada ou publicada conta; quem ainda não foi classificado fica à parte e fora dos denominadores, nunca como insucesso.
- **A distribuição mostra o valor da classificação.** «2», «3», «4» em destaque, com a menção da escala por baixo como referência. Numa escala numérica agrupa pelos valores efetivamente atribuídos, sem inventar intervalos.
- **A distribuição estatística das médias mantém-se**, agora recolhida e claramente identificada como leitura secundária.

### Quem progrediu, e quem mudou de nível

- **Duas leituras separadas.** Quantos alunos progrediram, mantiveram-se ou regrediram nos resultados calculados; e quantos passaram para um nível igual ou superior ao limiar da escala, ou abaixo dele.
- **A linguagem vem da escala.** «Passaram para nível igual ou superior a 3» em vez de «passaram a positivo» — e o número vem da configuração, não do código: uma escala 0–20 com o limiar em 10 diz 10.
- **Progredir e ser positivo são coisas diferentes**, e passam a ter visuais distintos: um aluno pode descer e continuar positivo, ou subir e continuar negativo.

### Avaliações intercalares

- **«Dados até»**: ver a turma como estava numa data, sem gravar nada.
- **Guardar esse momento como Avaliação intercalar** — uma fotografia imutável, com nome próprio, listada e reabrível.
- **Comparar a intercalar com o final do período**, aluno a aluno e domínio a domínio, na leitura que o período usa: acumulado contra acumulado quando há continuidade, com o desempenho isolado por baixo.
- **Exportar para INOVAR a partir da própria fotografia**, com os códigos que a escala tinha nessa data.
- **O passado não se reescreve.** Uma fotografia antiga que não registou determinada leitura diz «—» em vez de a ir buscar aos dados de hoje.

### Importação de turmas: a coluna SIT

- **Os cinco códigos passam a ser reconhecidos**: X (matriculado), TR (transferência), MT (mudou de turma), AM (anulou matrícula) e EF (excluído por faltas). Antes só TR era interpretado e os restantes entravam como matriculados.
- **A reimportação corrige o estado.** Um aluno que passa a MT deixa de constar da turma corrente; se voltar a X, regressa — sem duplicar matrícula nem aluno.
- **Um código desconhecido ou vazio não altera nada** e é assinalado na pré-visualização, que passa a mostrar «MT — Mudou de turma» e a indicar a mudança de estado.
- **Nada é apagado.** O aluno, a identidade, a matrícula e todo o histórico mantêm-se; a exclusão por faltas é um estado administrativo e não gera classificação, zero nem falta.

### Alunos da turma e alunos do histórico

- **Os ecrãs correntes mostram apenas quem está na turma hoje**; a página da turma passa a listar à parte, recolhidos, os alunos que já não a integram, com o motivo em palavras.
- **O histórico mantém-se intacto.** Resultados, classificações e avaliações intercalares dos períodos em que estiveram inscritos continuam a incluí-los.
- **Um registo novo de intervenção ou de evidência só nomeia alunos da turma atual**; editar um registo antigo continua a preservar os participantes que ele já tinha.

### Acessibilidade e linguagem

- **Nenhuma leitura depende da cor**: todos os ícones são decorativos e acompanhados de texto, os valores estão sempre escritos e os controlos anunciam o estado.
- **Animações respeitam `prefers-reduced-motion`** e todas as superfícies têm variante para modo escuro.
- **Percentagens e plurais em pt-PT**, e cada figura diz de que base foi calculada.

## [0.34.0] — 2026-08-16

### O ano inteiro numa página — Quadro Síntese

- **Uma turma lê-se ao longo do ano, não um período de cada vez.** O Quadro Síntese põe os períodos lado a lado, com os domínios em linha, para se ver o percurso de cada aluno de uma vez em vez de abrir três ecrãs e comparar de cabeça.
- **A evolução entre períodos aparece assinalada.** Subiu, manteve-se, desceu — indicado junto ao valor, sem transformar a tabela num semáforo.
- **Média Ponderada e resultado acumulado com nome próprio.** Cada número diz o que é. Uma média do período e um acumulado do ano são coisas diferentes e deixam de aparecer como se fossem a mesma.
- **Cada domínio tem a sua menção qualitativa.** Ao lado do valor, a menção que lhe corresponde na escala do perfil — sem limiares fixos escritos no código: quem os define é a escala da turma.
- **Domínios visualmente separados.** Cabeçalho discreto, corpo neutro e um separador ténue, para a tabela se ler por blocos em vez de ser uma parede de números.

### Classificações — a decisão é do professor

- **O Nível ou a Classificação atribuída edita-se onde o aluno se vê.** Em Resultados, sem navegar para outro sítio e sem perder o contexto de quem se está a avaliar.
- **Já não é preciso uma proposta prévia para decidir.** Um professor pode atribuir a classificação mesmo quando o sistema não tinha proposto nada — o sistema propõe, nunca decide.
- **Uma classificação confirmada continua editável até ser publicada.** Confirmar é decidir, não fechar. Depois de publicada fica bloqueada, e o LÁPIS explica porquê em vez de falhar em silêncio.
- **A decisão é registada na escala em que foi tomada**, e não na percentagem que a originou.

### Autoavaliação — o aluno na primeira pessoa

- **O formulário está organizado em três blocos:** «O meu desempenho», «A minha reflexão» e «Sobre o trabalho realizado».
- **Tudo é escrito na primeira pessoa.** É o aluno que fala sobre o seu trabalho, e o texto passou a soar assim.
- **«Nível» ou «Classificação», conforme a escala da turma** — a palavra vem da escala do perfil e não de um pressuposto sobre o ano de escolaridade.
- **A pergunta sobre o que melhorar sabe em que momento do ano está.** Fala do próximo período, do próximo semestre ou do fim do ano letivo consoante o calendário real da turma, em vez de assumir trimestres.
- **O aluno deixou de ver o valor calculado enquanto se autoavalia.** A autoavaliação é a leitura dele, não uma confirmação da do sistema.

### Turmas — Relação de Turma e dados administrativos

- **A importação da Relação de Turma (EB058e) guarda também o N.º de processo e a data de nascimento.** Reimportar preenche o que falta sem apagar o que já lá estava.
- **Nova secção «Dados administrativos» na página da turma**, para corrigir ou preencher à mão o N.º de processo de um aluno.

### Exportar para INOVAR

- **A grelha que o INOVAR dá é a grelha que o LÁPIS devolve.** O ficheiro `.xls` da escola é carregado, preenchido e devolvido — nada é gerado de raiz e mais nada no ficheiro é alterado.
- **Os alunos são identificados pelo N.º de processo, nunca pelo nome.** Dois alunos podem partilhar um nome, e uma nota escrita na pessoa errada não é um erro que alguém apanhe a ler.
- **As menções são escritas como F, I, S, B e MB**, a partir da correspondência declarada em cada nível da escala de sistema.
- **Uma pré-validação antes de gerar seja o que for:** que alunos e domínios foram correspondidos, quantas menções ficam prontas, e o que está a impedir o resto.
- **Uma célula sem menção fica por preencher.** Nunca é preenchida com a menção mais baixa.
- **Os resultados calculados com informação parcial são explicados por nome:** que aluno, que domínio, que elemento de avaliação, em que data, e o que ficou registado nesse elemento. Um vazio continua a não ser uma falta.
- **Disponível nos planos Pro e Institucional.** A funcionalidade é opcional: quem não a usa não passa a precisar de N.º de processo em lado nenhum.
- **A grelha carregada é apagada do servidor assim que o ficheiro preenchido é entregue**, e uma limpeza periódica remove o que ficar para trás.

### Correções

- Botão «Gerar ficheiro INOVAR» passou a descarregar mesmo o ficheiro.
- O seletor de ficheiro da grelha deixou de ser praticamente invisível.
- Concordância de singular e plural nos avisos de cobertura parcial.
- O sombreado de evolução no Quadro Síntese ficou circunscrito à célula.
- Os seeders de dados de referência deixaram de poder apagar níveis de escala que não criaram — uma instalação em uso pode correr as migrações e o seeder sem perder nada, e as escalas criadas por cada escola ficam intactas.

## [0.33.0] — 2026-08-15

### Importar resultados de outra plataforma — Intuitivo

- **As exportações do Intuitivo passam a poder ser lidas pelo LÁPIS.** A mesma entrada de Avaliações — «Importar resultados de outra plataforma» — aceita agora o ficheiro `.xlsx` do Intuitivo além da exportação do Plickers, com o mesmo percurso de quatro passos e a mesma regra de fundo: o LÁPIS mostra o que encontrou e só escreve quando o professor confirma. Disponível nos planos Pro e Institucional, como já estava.
- **Um teste com vários grupos é um instrumento, não vários.** Um enunciado dividido em GRUPO I a GRUPO IV continua a ser um único teste, com uma data e uma cotação. Criar quatro instrumentos separados seria descrever mal aquilo que o aluno fez.
- **Cada grupo pode contar para um domínio diferente.** É o que torna esta importação útil: o mesmo teste pode avaliar Leitura, Educação Literária, Gramática e Escrita, e cada bloco vai para o domínio a que pertence, em vez de o teste inteiro ir para um só.
- **O grupo do ficheiro não é o domínio.** O LÁPIS não deduz o domínio do nome do grupo — «GRUPO II» não diz nada sobre o que foi avaliado, e adivinhar a partir de um número romano seria inventar pedagogia. Nenhum domínio vem pré-selecionado, e quando a avaliação conta para a classificação cada grupo participante precisa de um escolhido pelo professor.

### Três níveis de detalhe

- **Por grupos** é o caminho normal do Intuitivo, e o que vem escolhido de origem: cada grupo dá um resultado, com a cotação que o próprio ficheiro declara.
- **Resultado global** importa apenas a classificação do teste. Continua a ser o caminho normal do Plickers, que não mudou.
- **Detalhe por pergunta** conserva a correção questão a questão. «Item 1» pode repetir-se em cada grupo sem se confundir: uma pergunta é identificada pelo grupo a que pertence, e não pelo número que tem dentro dele.
- **O detalhe de origem fica guardado mesmo quando não é importado como avaliação.** Importar por grupos escreve os resultados dos grupos, mas as perguntas e as suas pontuações continuam registadas na importação — servem para conferir contas, diagnosticar e auditar, sem passarem a avaliações que ninguém pediu.

### Contas que têm de bater certo

- **O que o ficheiro soma e o que o LÁPIS calcula são comparados e mostrados.** A soma das perguntas confere com a cotação do grupo, a soma dos grupos com o total do teste, e a soma das pontuações de cada aluno com o total que o ficheiro lhe atribui.
- **O total do ficheiro é conferência, nunca substituição.** Havendo divergência, o LÁPIS avisa em vez de corrigir por sua conta. Diferenças de arredondamento próprias do formato são toleradas; um ficheiro estruturalmente incompatível é recusado.
- **Um grupo só tem resultado quando é inteiramente conhecido.** Faltando a pontuação de uma pergunta desse grupo, o grupo fica sem resultado — somar as restantes daria um número mais baixo com aspeto de nota.

### O que os vazios continuam a não ser

- **Uma célula vazia não é um zero.** Também não é falta, falta justificada, dispensa nem «não aplicável». O que um vazio significa no Intuitivo ainda não está demonstrado, e atribuir-lhe um significado por conveniência seria decidir sobre a avaliação de um aluno sem fundamento. Fica por avaliar, à espera do professor.

### Ficheiros de origem — segurança e privacidade

- **Só é aceite o formato que foi efetivamente verificado.** Um ficheiro que não seja inequivocamente compatível é recusado com uma mensagem clara, em vez de ser interpretado por aproximação. Formatos com macros não são suportados.
- **O ficheiro é validado antes de ser aberto.** Tamanho, número de componentes internos e dimensão depois de descomprimido são verificados primeiro, o que impede que um ficheiro pequeno e malicioso se expanda até esgotar o servidor.
- **Nada dentro do ficheiro é executado.** Fórmulas não são calculadas, ligações a outros documentos não são seguidas e macros não são lidas. O que é importado é o que está escrito nas células.
- **As propriedades pessoais do documento não entram no LÁPIS.** O nome de quem criou ou modificou o ficheiro, e os caminhos da máquina onde foi gravado, não são guardados nem registados; da folha conserva-se apenas o necessário à importação.

## [0.32.1] — 2026-08-15

### Subscrições — uma de cada vez

- **Suspender uma conta passa a retirar mesmo o acesso.** Era o efeito visível do problema: uma organização podia ter mais do que uma subscrição em vigor ao mesmo tempo, e suspender a mais recente deixava a anterior voltar silenciosamente a vigorar. Na prática, «suspensa» podia significar «despromovida para o plano Base», enquanto o ecrã dizia que estava suspensa. A suspensão passa a abranger todas as subscrições em vigor.
- **Uma organização passa a ter, no máximo, uma subscrição em vigor num dado instante.** A regra vive num único sítio, por onde passam todas as mudanças de plano: a subscrição anterior é encerrada no mesmo instante em que a nova começa, sem intervalo e sem sobreposição.
- **Uma conta criada com plano Pro ou Institucional nasce já nesse plano.** Antes nascia em Base e recebia o plano escolhido por cima, no mesmo pedido — que era a origem do problema. Deixa de ser escrita uma subscrição para ser encerrada um instante depois.
- **O histórico é preservado.** Cada mudança de plano deixa a subscrição anterior no registo, com o plano, as datas e o estado que teve. Nenhuma linha é eliminada: o que passa a ser impossível é a sobreposição, não a existência de histórico.
- **Reativar retoma a mesma subscrição** que a suspensão pôs em pausa, e nunca uma que já tinha terminado.
- **Pedir o plano que já está em vigor não faz nada**, em vez de acumular subscrições idênticas.

### Reparação de dados

- **Um comando de operação repara as sobreposições que já existiam**, sem apagar nada: encerra as subscrições que tinham sido substituídas sem nunca terem sido encerradas, e mantém aquela que já era a efetiva — por isso a reparação não altera o plano de ninguém. Corre primeiro em simulação, e recusa-se a agir sobre qualquer caso que não reconheça, deixando-o intacto para decisão humana.

## [0.32.0] — 2026-08-15

### Importar resultados de outra plataforma — Plickers

- **Os resultados de um teste aplicado noutra plataforma podem agora entrar no LÁPIS sem ser copiados à mão.** A partir de Avaliações, «Importar resultados de outra plataforma» lê a exportação, mostra o que encontrou e só escreve quando o professor confirma. Disponível nos planos Pro e Institucional.
- **O caminho normal importa a classificação que a plataforma já calculou.** O Plickers dá um resultado por aluno — 55%, 85% — e é esse que é importado. Reconstruir as cotações de vinte perguntas para obter um número que já existe era trabalho sem produto, e produzia um número *diferente* assim que uma pergunta valesse mais do que outra.
- **O detalhe pergunta a pergunta é opcional**, numa caixa que ninguém tem de tocar. Só quem quiser conservar a correção questão a questão no LÁPIS é que define cotações, chaves de resposta e domínios por questão.
- **O professor escolhe o domínio avaliado.** O LÁPIS não o infere pelo texto das perguntas. Quando a avaliação conta para a classificação, o domínio é obrigatório — um resultado que conta para domínio nenhum é um resultado que não conta para nada, em silêncio.
- **O período é determinado pela data de aplicação** e continua visível e alterável. Uma data que não caia inequivocamente num período não inventa nenhum: pede que o professor escolha.
- **A correspondência entre os alunos do ficheiro e os da turma é conservadora por decisão.** Nome exato e nome normalizado associam; tudo o resto fica «Por associar» à espera do professor. Não há aproximação silenciosa, o número do cartão do Plickers nunca é lido como número de aluno, e o mesmo aluno não pode receber duas linhas do ficheiro. Trinta alunos por associar é preferível a um resultado no aluno errado.
- **Uma importação pode ser cancelada em qualquer passo.** Descarta o ficheiro temporário e a análise, e não toca em nada já avaliado.
- **Cada análise é uma importação nova**, com identificador, resumo e conteúdo próprios. Dois ficheiros com o mesmo nome e conteúdos diferentes deixam de se confundir — a identidade de uma importação vem do que o ficheiro diz, nunca de como se chama.

### O que os vazios continuam a não ser

- **Um aluno sem resultado na plataforma fica por avaliar.** Não recebe zero, não recebe falta, não recebe falta justificada e não recebe dispensa. «Não participou nesta aplicação» é um facto sobre a plataforma de origem, e uma ausência é um acontecimento que só o professor regista.
- **Um zero obtido continua a ser um zero.** A distinção entre «não tem resultado» e «teve zero» é a razão de ser de todo este fluxo.
- **O resultado original fica guardado.** «Resultado na plataforma: 85%» continua a poder ser consultado depois de o ficheiro ser eliminado.

### Correção — dizer o que falta

- **A grelha passa a dizer quem falta resolver, pelo nome**, em vez de recusar a conclusão com um botão cinzento. «Falta resolver 1 resultado antes de concluir a correção. Por avaliar: Marta Tomás.»
- **Uma célula por decidir identifica-se como «Por avaliar»**, na própria linha e no seletor de estado, em vez de um travessão que se confunde com uma célula vazia qualquer.
- **Guardar passa a confirmar que guardou.** Era a única ação da página que gravava sem dizer nada, o que era indistinguível de um botão que não funciona. Sem alterações pendentes, a página di-lo em vez de deixar o botão mudo.
- **Concluir a correção continua a ser um ato explícito do professor.** Guardar persiste trabalho; concluir declara-o terminado, e nada o faz automaticamente.

### Proteção de dados

- **Uma falha de gravação deixa de poder levar a exportação para os registos de erro.** A mensagem de uma exceção de base de dados interpola os valores gravados, e o valor aqui é o ficheiro inteiro — nomes e respostas de trinta alunos. O conteúdo é retirado no ponto da falha; o código de erro é preservado.
- **O ficheiro carregado vive em armazenamento privado e por pouco tempo**: apagado ao importar, apagado ao cancelar, e as sessões abandonadas são encerradas pelo comando de limpeza.
- **A proveniência guardada é minimizada.** Depois da importação, os nomes da plataforma de origem são descartados — a correspondência já diz quem é quem.

### Operação

- **Os dados de referência passam a ser sincronizados em todos os deploys**, não apenas no primeiro. Uma nova capacidade é dado de referência: alterar o seeder sem o executar deixa os planos existentes sem ela, que foi exatamente o que aconteceu com esta funcionalidade.

## [0.31.0] — 2026-08-15

### Instrumentos — grupos e secções

- **Um instrumento pode agora ter secções.** Um teste organiza-se em «Grupo I», «Grupo II», «Parte A» — e a grelha passa a mostrá-lo assim, em vez de uma lista contínua de questões. A estrutura é independente dos domínios: uma secção pode alimentar vários domínios e um domínio pode ser avaliado em várias secções.
- **A numeração das questões passa a ser por secção.** Um mesmo instrumento pode ter «1, 2, 3» no Grupo I e «1, 2, 3» no Grupo II, como acontece num enunciado real. Até aqui o código tinha de ser único em todo o instrumento, o que obrigava a numerações artificiais.
- **Um instrumento simples continua sem estrutura nenhuma.** Quem não precisa de secções não vê nenhuma: o grupo implícito não aparece no ecrã nem obriga a decidir nada.
- **Corrigida a edição estrutural.** Reordenar secções ou renumerar questões deixa de poder colidir com a numeração antiga a meio da gravação, e a edição do cabeçalho (título, data, tipo, peso) passa a estar coberta por testes de regressão.

### Resultados — proposta na escala do perfil

- **A Proposta deixa de ser a percentagem repetida.** Passa a ser o resultado lido na escala que a versão do perfil congelou — um 4, um 16, um 80%, um «Bom». O Resultado continua a ser o valor normalizado em percentagem: são duas colunas com dois significados.
- **As três famílias de escala têm tratamento próprio.** Escalas por níveis usam as bandas configuradas; escalas numéricas usam o intervalo da própria escala (`min + (normalizado/100) × (max − min)`), arredondado pela regra do perfil — genérico para 0–20, 1–20, 0–10 ou qualquer outro; escalas percentuais só são arredondadas. Nenhuma escala está escrita no código.
- **Uma escala sem bandas aprovadas diz que está por configurar**, em vez de mostrar um vazio silencioso. O LÁPIS não infere limiares: o nível é atribuído pelo professor.

### Correção — concluir e reabrir

- **Uma correção pode agora ser dada por concluída.** Até aqui um instrumento entrava em «Em correção» na primeira nota e ficava lá para sempre: uma correção terminada era indistinguível de uma abandonada, e a grelha continuava editável por descuido.
- **«Concluir correção» é recusada enquanto faltar decidir alguma célula aplicável**, e a recusa diz quantas faltam. Contam como decididas a ausência, a dispensa, o «não aplicável» e a anulação — são decisões que o professor já tomou. Só «por avaliar» e «em revisão» mantêm a correção aberta.
- **A barra de progresso e o botão não podem discordar.** Quem vê 6/6 consegue sempre concluir; quem vê 4/5 é sempre recusado — a regra passou a viver num único sítio, usado pelos dois.
- **Uma correção concluída fica em modo de consulta** e a gravação é recusada no servidor, não apenas escondida no ecrã. Fica registado quem concluiu e quando.
- **«Reabrir correção» volta atrás** e devolve as células a editáveis. Nem concluir nem reabrir mexem numa única classificação: concluir é uma afirmação sobre o trabalho do professor, não sobre os resultados dos alunos.

### Resultados — cobertura parcial

- **O aviso ⚠ passa a explicar-se.** Ao passar o rato — ou o foco do teclado — indica o instrumento e o dia: «Teste de Compreensão Leitora · 15/10/2026 — Ausência: 3 questões sem classificação.»
- **«Cobertura insuficiente» passou a «Cobertura parcial».** Se a cobertura fosse mesmo insuficiente, o LÁPIS não devia produzir resultado nenhum. O que acontece é que há resultado e ele assenta em parte dos elementos aplicáveis.
- **Quando não há resultado, o aviso diz outra coisa: «Sem elementos avaliados».** São dois fenómenos diferentes e deixam de partilhar a mesma frase.
- **Uma entrada tardia nunca é descrita como falta.** O aluno que entrou depois de o instrumento ter sido aplicado é excluído do cálculo pela mesma regra, mas não faltou a nada — e o aviso não o pode dizer.
- **As ocorrências são agrupadas por instrumento**, não por célula: quem faltou a um teste de três questões faltou a um teste. Uma questão repartida por dois domínios conta uma só vez no resultado global.
- O cálculo não mudou. Nenhum valor, arredondamento ou classificação é afetado por esta alteração.

## [0.30.0] — 2026-08-14

### Alunos

- **Os dados de um aluno já inscrito passam a ser editáveis.** Nome, número e data de entrada corrigem-se no lugar, a partir da própria turma. Até aqui um simples erro de escrita obrigava a eliminar o aluno e voltar a criá-lo — com tudo o que isso arrastava atrás. A ação «Editar» aparece na coluna Ações, antes de «Eliminar».
- **Um aluno «(sem identidade)» passa a poder receber nome.** Ao guardá-lo, a identidade cifrada é criada e a listagem passa imediatamente a mostrar o nome real. O campo abre vazio, nunca pré-preenchido com o texto marcador.
- **Corrigir a data de entrada corrige também o «ingresso tardio»**, nos dois sentidos: adiar a entrada marca-o, antecipá-la limpa-o. Não fica um aviso desatualizado a dizer o contrário do que a data diz.
- **A correção é sempre uma edição, nunca uma recriação.** O pseudónimo, o `Student` e o `Enrollment` mantêm-se — e com eles ficam intactos instrumentos, resultados, avaliações, registos, intervenções, autoavaliações, relatórios e fotografias. É a garantia de que corrigir um nome não desliga o histórico pedagógico do aluno a quem pertence.

### Fotografias

- **Gestão individual da fotografia**: adicionar, substituir e remover, aluno a aluno, a partir do mesmo diálogo de edição — sem outro ícone na tabela. Até aqui a única via era a importação em lote do ficheiro do Inovar.
- **O aluno que entra a meio do ano deixa de ficar sem fotografia.** Inscreve-se à mão, edita-se, associa-se a fotografia — sem gerar nem importar de novo o ficheiro completo da turma.
- **Uma só implementação de armazenamento**, em `StudentPhotoService`: a importação em lote e a gestão individual passaram a partilhar o mesmo disco privado, o mesmo esquema de nomes e a mesma limpeza. A importação do Inovar continua a funcionar exatamente como antes.
- **Substituir uma fotografia deixa de acumular ficheiros órfãos**, e uma falha a meio deixa de os criar: se a nova referência não chegar a ser gravada, o ficheiro acabado de escrever é removido e a fotografia anterior fica intacta; se uma inscrição falhar durante a importação, a fotografia já escrita para essa linha é limpa. Ao remover, a referência é apagada primeiro — uma limpeza física falhada regista um aviso e nunca faz a aplicação voltar a apontar para um ficheiro que o professor mandou remover.
- **A fotografia continua opcional e continua privada.** Nada é bloqueado por não existir; o ficheiro nunca sai do armazenamento privado, é servido apenas pela rota autorizada, e a validação lê o conteúdo do ficheiro em vez de confiar na extensão.

### Miniaturas

- **Uma miniatura do aluno junto ao nome**, para o professor ligar depressa nome a rosto — sobretudo no início do ano ou numa turma nova: na lista da turma, na grelha de correção, nas classificações, nos resultados e no resumo de avaliação. É ajuda visual e nada mais: não entra em relatórios, registos, intervenções nem em qualquer conteúdo que atravesse a fronteira da IA.
- **Quem não tem fotografia mostra um marcador do mesmo tamanho**, para que a ausência nunca desalinhe as colunas — e uma imagem que falhe a carregar cai para esse mesmo marcador, em vez de deixar uma imagem partida.
- **A fotografia adapta-se à densidade da grelha, não o contrário**: 34 px na lista da turma, 24 px nas grelhas, sem aumentar o espaçamento vertical das linhas. Na grelha de correção, onde a coluna do aluno compete com as colunas de lançamento, a miniatura recolhe em ecrãs estreitos. O nome nunca é escondido em favor da fotografia.

## [0.29.1] — 2026-08-14

### Documentação

- **A solução registada para a armadilha 6 estava errada, e o deploy da 0.29.0 provou-o.** Criar um SSH user dedicado (`lapis-deploy`) não impede o CloudPanel de reescrever a `authorized_keys`: fê-lo na mesma, com as mesmas três chaves de terceiros, 24 segundos depois de a nossa chave ter funcionado. O nome partilhado nunca foi a causa. A solução que resulta é `~/.ssh/authorized_keys2`, que o `sshd` lê e o painel não gere. Fica também registado que continua por esclarecer porque é que chaves de terceiros são injetadas num utilizador deste site — pertencem ao grupo `lapis`, logo leem o `.env`.
- **Armadilha nova: o utilizador de deploy tem de ser dono do código.** Os diretórios pertenciam ao antigo user `deploy` a `750`, e o `lapis-deploy` — no grupo, mas não dono — não conseguiu escrever: 845 ficheiros recusados, `config/app.php` na versão anterior, e o script a dar a extração por concluída na mesma. Fica documentado o `chown` correto (código para quem faz deploy, `storage` e `bootstrap/cache` para o utilizador web com escrita de grupo) e a razão de nunca se usar `chmod 777` — o problema é de propriedade, e `777` mascara-o dando escrita a outras equipas do VPS.
- **Verificar a extração por checksum, não pela versão.** O `tar` falha ficheiro a ficheiro e o `|| true` engole o erro; comparar `config/app.php`, `composer.lock` e `manifest.json` entre local e servidor é o que distingue um deploy real de um que não escreveu nada. Acrescentado à checklist, com o teste de propriedade e escrita a correr **antes** de entrar em manutenção.
- **`.agents` e `.superpowers` acrescentados às exclusões do pacote.** Estão no `.gitignore`, mas o `tar` não o lê — foi assim que 6 MB de skills e fontes TTF foram parar a produção. Documentado também que o servidor tem Node 12, demasiado antigo para o Vite: os assets são sempre compilados localmente.

## [0.29.0] — 2026-08-14

### Intervenções

- **Módulo reconcebido.** Deixou de ser «uma medida de apoio, para um aluno, com duração» e passou a «uma ação pedagógica intencional», que pode ser pontual ou continuada. O registo rápido é o essencial: escolher quem, escolher o tipo, guardar — sem título obrigatório, sem descrição obrigatória (salvo no tipo «Outro»), sem estado nem duração a preencher.
- **Aluno, grupo ou turma.** Uma intervenção pode dirigir-se a um aluno, a um grupo de dois ou mais, ou à turma inteira. Uma intervenção de turma não nomeia alunos de propósito — a turma é o destinatário — mas continua a aparecer ao filtrar por qualquer aluno dela.
- **Catálogo de 29 tipos**, agrupados por contexto (aprendizagem, avaliação, métodos de estudo e autonomia, atenção e autorregulação, comportamento, integração). O contexto é sempre deduzido do tipo, nunca escolhido pelo professor.
- **Domínio disciplinar opcional**, com três leituras distintas: sem domínio específico, um domínio, ou todos os domínios. Só domínios reais da disciplina — «avaliação» ou «comportamento» são contextos, não domínios.
- **Enquadramento pedagógico/legal opcional**, recolhido por defeito. A maioria das intervenções é prática corrente e não precisa dele. Quando o tipo corresponde inequivocamente a uma medida formal, o enquadramento é preenchido e pode ser alterado ou removido; quando apenas se aproxima de uma, é **sugerido** e só fica registado se o professor confirmar — uma sugestão por confirmar não é guardada de todo.
- **Medidas de suporte e adaptações no processo de avaliação são coisas distintas.** Dar tempo suplementar a um aluno regista a adaptação e deixa o nível da medida por especificar: usar uma adaptação nunca significa, por si só, que o aluno está abrangido por medidas universais, seletivas ou adicionais. As duas podem coexistir quando o professor assim o decidir.
- **Monitorização preservada.** Estado, data de fim prevista, conclusão e as apreciações periódicas de eficácia continuam exatamente como estavam, como ações separadas do registo.
- **«Disponível para relatórios»**, ativo por defeito: marca elegibilidade para uso futuro pelo módulo de Relatórios, que não é alterado nesta versão — nada é copiado nem gerado automaticamente.
- **Listagem com filtros** por aluno, tipo, contexto, domínio, período, disponibilidade para relatórios e nível de medida.

### Preparação multijurisdição

- **A intervenção é pedagógica e global; o enquadramento legal é jurisdicional.** «Apoio à organização da escrita» significa o mesmo em qualquer país; o que varia é se alguma legislação o enquadra. O catálogo de tipos deixou de conter qualquer conhecimento jurídico.
- **Portugal passou a ser uma implementação isolada**, com toda a sua terminologia — níveis de medida, medidas e adaptações — fechada no seu próprio enquadramento jurídico.
- **Jurisdição por organização**, com um fallback de compatibilidade para Portugal enquanto uma organização não tiver a sua definida. Uma jurisdição indicada explicitamente para a qual não exista enquadramento **não** herda o português: fica simplesmente sem enquadramento legal.
- **Funciona plenamente sem enquadramento legal.** Uma escola numa jurisdição ainda não suportada regista intervenções normalmente, com tipos, destinatários, domínios, datas, estado, eficácia e filtros — apenas sem a camada jurídica, e sem lhe ser mostrada a taxonomia de outro país.
- **A língua da interface nunca decide qual a lei aplicável.** Uma escola portuguesa pode trabalhar em inglês, e uma escola estrangeira em português.
- **Alterações legislativas futuras não reclassificam o passado.** O enquadramento é resolvido pela data da própria intervenção, e o que ficou decidido é guardado no momento e nunca recalculado — abrir ou editar uma intervenção antiga não a reinterpreta à luz de legislação posterior.

## [0.28.1] — 2026-08-13

### Documentação

- **Duas armadilhas novas no deploy, apanhadas durante o deploy da 0.28.0.** O SSH user `deploy` não é exclusivo deste site — é um nome genérico partilhado com outros sites do VPS, e a sua `authorized_keys` é reescrita por fora, apagando a chave que o painel do LAPIS diz ter guardado. Fica documentado o sintoma enganador (permissões e `sshd -T` aparecem corretos), o sinal fiável (o tamanho do ficheiro: ~90 bytes por chave) e a solução (criar um SSH user com nome único em vez de reutilizar o `deploy`). A segunda: tentativas repetidas fazem o `fail2ban` banir o IP, e `Connection timed out` significa ban — não chave recusada.
- **Estado de produção atualizado.** A produção estava na 0.25.0, não na 0.27.0 — o deploy da 0.28.0 apanhou três versões de uma vez. Fica o aviso para confirmar sempre a versão real no servidor antes de assumir de onde parte um deploy, já que o servidor não tem `.git` e nada indica de fora que commit lá está.

## [0.28.0] — 2026-08-13

### Avaliações

- **Novo módulo Avaliações.** Vista orientada ao fluxo do professor sobre os instrumentos já criados — "o que está a acontecer", não "o que construí". Lista com filtros por Estado, Finalidade e Período, estado derivado por avaliação e progresso sempre contado por alunos, nunca por células (ex.: "12/20", nunca uma contagem de células do tipo "117/200").
- **Página operacional da avaliação.** Resumo com alunos aplicáveis, concluídos, por corrigir, faltas e em revisão; estado individual por aluno (Corrigida, Por corrigir, Faltou, Em revisão, Situação especial, entre outros). Alunos fora do período de matrícula ficam sempre destacados à parte, nunca misturados com os restantes nem a contar para o progresso.
- **Reutilização total da grelha de correção e do fluxo de Instrumentos.** Corrigir a partir de Avaliações abre a mesma grelha já existente — sem nova rota de notas, sem novo sistema de correção. Navegação Avaliações → correção → "Voltar a Avaliações" quando a origem é o novo módulo; o fluxo antigo mantém "Voltar à turma".
- **Criar avaliação reutiliza o fluxo existente de Instrumentos.** "Nova avaliação" pede a turma (não há turma ambiente numa lista que cruza turmas) e abre o formulário de Instrumentos já existente, sem segundo formulário. O período vem pré-preenchido quando o filtro ativo pertence ao ano letivo da turma escolhida; caso contrário, o professor escolhe normalmente.
- **Campo "Finalidade" no formulário de instrumento.** Diagnóstica / Formativa / Sumativa / Outra — antes só existia como valor interno, sem forma de o professor o escolher.
- **Avaliações diagnósticas com "Contabiliza para classificação" a Não por defeito.** Só quando o professor não decide explicitamente o contrário — uma escolha explícita, em qualquer sentido, é sempre respeitada e nunca sobreposta automaticamente, incluindo ao editar uma avaliação diagnóstica já existente.

### Grelha de correção

- **Apreciação qualitativa por domínio.** Junto ao total já existente, cada domínio do instrumento passa a mostrar pontos, percentagem e menção qualitativa própria — agregada a partir da contribuição de cada questão alocada ao domínio, nunca a pontuação isolada de uma única questão.
- **Badges cromáticos consistentes por banda qualitativa**, reutilizáveis fora da grelha — a cor deriva da posição estrutural da banda na escala, nunca do texto do rótulo, para não se perder com escalas personalizadas ou traduzidas.
- **Resultados parciais claramente distintos dos definitivos.** Um domínio com questões ainda por corrigir nunca mostra uma menção qualitativa como se fosse a palavra final.
- **Mesma escala e mesma lógica qualitativa em todo o lado.** Nenhum limiar novo — a apreciação por domínio usa exatamente as mesmas scale bands e a mesma função que já geravam a apreciação global.

## [0.27.0] — 2026-08-13

### Adicionado

- **Ligação de autoavaliação por aluno, sem login.** Em Autoavaliações → turma → período, "Ligações para os alunos" gera uma ligação assinada e temporária (7 dias) por aluno — sem conta nem password — para o aluno preencher a sua própria autoavaliação no próprio dispositivo. Fica registado como preenchido pelo aluno, distinto de quando o professor preenche em entrevista. Disponível apenas nos planos Pro e Institucional (módulo novo `self_assessment_links`), não no plano Base.

## [0.26.0] — 2026-08-12

### Adicionado

- **Módulo Registos concluído.** Os 10 tipos de registo (Trabalho de casa, Participação, Progresso, Dificuldade, Ocorrência disciplinar, Comportamento meritório, Apoio, Contacto, Atividade, Observação) passam a ter campos condicionais próprios — Situação, Participação observada, Domínio relacionado (opcional, só Progresso/Dificuldade), Gravidade, Avaliação global + Incluir no relatório — com dicas curtas e placeholders por tipo. O agrupamento em Aprendizagem/Comportamento e atitudes/Acompanhamento é sempre calculado a partir do tipo (`EvidenceKind::group()`), nunca escolhido pelo professor nem gravado em coluna própria. Editar e eliminar (com confirmação) ficam disponíveis na listagem, com filtros por aluno, tipo e período. Um aviso discreto lembra que os registos não alteram a classificação; uma síntese neutra por tipo resume o que está listado, sem juízos de valor.
- **Registar vários alunos de uma vez.** Ao criar um registo, o campo Aluno passa a alternar entre "Turma inteira" e uma grelha de checkboxes com "Selecionar todos"/"Limpar seleção" — sem ter de percorrer um dropdown aluno a aluno. Cada aluno selecionado fica com o seu próprio registo independente (editável e eliminável à parte), não um registo partilhado.
- **Preparação de dados para relatórios (interface por fazer).** Um registo de Atividade pode ser marcado "Incluir no relatório" — sinalização por registo, distinta de `classes.include_evidence_in_report`/`enrollments.include_evidence_in_report` (essas continuam a decidir se o livro de registos aparece no relatório). Ficam prontos os scopes reutilizáveis (`forClass`, `forEnrollmentOrWholeClass`, `inPeriod`, `inGroup`, `autoSelectableForReport`) que uma futura interface de Relatórios vai usar — esta entrega não altera `ReportsController` nem `resources/js/pages/reports/*`.

### Corrigido

- **Dois testes de Registos davam falso positivo.** Ficaram desatualizados quando `participation_level`/`activity_evaluation` passaram a obrigatórios nos respetivos tipos: o pedido falhava a validação e voltava para trás, e `assertRedirect()` não distinguia isso de um sucesso — o registo nunca chegava a ser criado.
- **Descrição opcional (Trabalho de casa/Participação/Ocorrência disciplinar) podia rebentar a inserção.** A coluna `description` é `NOT NULL` na base de dados; omitir o campo enviava `NULL` para a queda. Passa a gravar `''` quando não preenchida.
- **Erro de tipos no formulário de Registos.** Um tipo local `Record` (a forma de um registo na listagem) tapava o genérico nativo `Record<K, V>` do TypeScript, usado no dicionário de metadados por tipo — `vue-tsc` nunca tinha corrido sobre este ficheiro. Renomeado para `EvidenceRecordRow`.

## [0.25.0] — 2026-08-01

### Alterado

- **Cotação por domínio passa a ser em pontos, não em percentagem.** Ao criar/editar um instrumento, escolhem-se primeiro os domínios avaliados; ao criar cada questão, a cotação de cada domínio insere-se diretamente em pontos (uma questão pode tocar mais do que um domínio). A cotação total da questão é só de leitura, somada automaticamente. Um painel-resumo no final do formulário mostra o total por domínio, atribuindo a cada um só a parte da questão que lhe foi cotada — nunca a questão inteira duplicada nos vários domínios que toca. A base de dados e o motor de cálculo continuam em percentagem por dentro; a conversão é só de apresentação.

### Corrigido

- **O seletor de domínio de cada questão mostrava todos os domínios da turma**, não só os escolhidos no topo do formulário para aquele instrumento.

## [0.24.0] — 2026-08-01

### Adicionado

- **Grau de gravidade nas ocorrências disciplinares.** Ao escolher "Ocorrência disciplinar" nos Registos, aparece um campo obrigatório antes da Descrição com 5 graus: Advertência/Falta de material (G2), Perturbação ligeira da aula (G3), Indisciplina/Falta de respeito (G4), Infração grave (G5), Infração muito grave (G6).
- **"Incluir dados que constam nos Registos do professor" passa de Registos para Relatórios.** A checkbox por registo individual nunca teve efeito nenhum (a pauta nunca leu essa flag). Substituída por uma definição ao nível da turma (omissão) com exceção por aluno, ambas geridas na página do relatório da turma.

### Alterado

- **Três designações de tipo de registo:** "Comportamento positivo" → "Comportamento meritório (G1)"; "Nota" → "Observação"; "Ocorrência" → "Ocorrência disciplinar".

### Corrigido

- **Ineficiência no formulário de instrumento**: a lista de questões por domínio recalculava-se a cada tecla premida em qualquer campo, em vez de só quando a lista de questões muda.

## [0.23.0] — 2026-07-31

### Adicionado

- **Opção "Outro…" no tipo de instrumento, com designação livre.** Ao criar ou editar um instrumento, escolher "Outro…" no campo "Tipo" mostra um campo de texto para o professor escrever a sua própria designação. O `InstrumentType` já estava desenhado para isto (linhas próprias por organização, "o professor pode adicionar as suas") — só faltava a interface. Reutilizar a mesma designação depois não cria um tipo duplicado; volta a usar o mesmo.

## [0.22.6] — 2026-07-31

### Corrigido

- **O dropdown "Tipo" ao criar um instrumento aparecia sem nenhuma opção em produção.** `instrument_types` estava vazio — o deploy inicial (2026-07-27) só correu o `EntitlementsSeeder`, não os outros dois seeders de referência obrigatórios (`SystemScalesSeeder`, `InstrumentTypesSeeder`) que `DatabaseSeeder`/`ReferenceDataSeeder` sempre correm juntos. Corrigido a correr `InstrumentTypesSeeder` diretamente em produção (idempotente); `docs/deployment.md` passa a apontar para `ReferenceDataSeeder` (os três) em vez de só o `EntitlementsSeeder`, para não repetir a lacuna num futuro deploy de raiz.

## [0.22.5] — 2026-07-31

### Corrigido

- **"Associar fotos" dava erro 500 em produção (`UnableToCreateDirectory`).** Efeito colateral da limpeza dos ficheiros de teste poluídos (0.22.3): as pastas `storage/app/private/roster-imports` e `student-photos`, ao serem geridas pelo user `deploy` por SSH, ficaram sem permissão de escrita para o grupo (`750`), e o site corre como `lapis` — só partilha o grupo com `deploy`, não é dono. Corrigido diretamente no servidor (`chmod g+rwX`) e documentado em `docs/deployment.md` como uma nova armadilha a evitar da próxima vez que se mexer nestas pastas por SSH.

### Adicionado

- **Nota explicativa sobre os modelos Intuitivo a usar na ficha da turma.** Junto aos botões "Importar lista"/"Adicionar fotos" (e nas descrições dos respetivos diálogos, e no passo de fotos da pré-visualização da importação), indica-se agora qual o modelo esperado: EB058 (Excel) para a lista de alunos, EB019 (Word) para as fotos.

## [0.22.3] — 2026-07-31

### Corrigido

- **Ficheiros de fotos exportados num formato Word "normal" (imagens inline modernas + nomes em texto simples numa tabela) extraíam sempre 0 fotos, silenciosamente.** `PhotoFileParser` só reconhecia o formato específico do export "Intuitivo" (imagens VML + legendas em `w:altChunk`). Confirmado diretamente com um ficheiro real do utilizador: agora reconhece também o formato de tabela (linha de fotos + linha de nomes separada, imagens via `<w:drawing>`/`<a:blip>`), como alternativa quando o formato original não encontra nada.
- **A resolução do caminho das imagens dentro do ficheiro assumia sempre um caminho absoluto ("/media/imagem.jpg"), mas um documento Word "normal" usa caminhos relativos à pasta `word/` ("media/imagem.jpg").** Confirmado que isto fazia com que as imagens do segundo formato nunca fossem encontradas mesmo depois de reconhecidas — corrigido para resolver cada convenção corretamente (regra OOXML: `/` no início = raiz do ficheiro; sem `/` = relativo a `word/`).

## [0.22.2] — 2026-07-31

### Corrigido

- **Mensagens de sucesso como "N foto(s) associada(s)." ou "Instrumento anulado." nunca apareciam — eram guardadas com `->with('status', ...)`, mas o sistema de toasts só reage a `Inertia::flash('toast', [...])` (o padrão já usado por outros controllers, ex. `EvidenceController`, `InterventionController`).** Sem feedback visível, uma associação de fotos que resultasse em "0 associadas" parecia exatamente igual a uma que tivesse funcionado — impossível distinguir uma falha silenciosa de sucesso. `ClassPhotoImportController`, `RosterImportController` e `InstrumentController` (anular/reverter) passam a usar `Inertia::flash('toast', ...)`, tal como os restantes.

## [0.22.1] — 2026-07-31

### Corrigido

- **Na pré-visualização da importação de turma, era possível confirmar a importação sem as fotos escolhidas chegarem a ser associadas.** "Adicionar fotos" exige dois passos — escolher o ficheiro Word e depois clicar em "Adicionar fotos" — mas nada impedia avançar diretamente para "Confirmar importação" depois de só escolher o ficheiro, saltando o segundo clique sem qualquer aviso. Os logs do servidor confirmaram exatamente isto: nenhum pedido ao passo de anexar fotos chegou a ser feito. `Preview.vue` passa agora a mostrar um aviso e a bloquear "Confirmar importação" enquanto houver um ficheiro de fotos escolhido e ainda não submetido.
- **Um deploy anterior enviou por engano o `storage/app` local (fotos de teste e pastas temporárias de importação de dias anteriores) para produção**, poluindo `storage/app/private/student-photos` e `roster-imports` com ficheiros que nenhum aluno real referenciava. Ficheiros órfãos removidos do servidor (confirmado, zero referências na base de dados de produção); o comando de empacotamento em `docs/deployment.md` passa a excluir sempre `storage/app` — conteúdo carregado é específico de cada ambiente e nunca deve viajar num pacote de código.

## [0.22.0] — 2026-07-31

### Adicionado

- **Rodapé com a versão da aplicação e uma página "Novidades".** Todas as páginas da área do professor passam a mostrar, no rodapé, a versão atual (`v{versão}`) e um link "Novidades" que abre `/novidades` — uma página com o histórico completo de alterações, lido diretamente do `CHANGELOG.md` do repositório (versão, data, categoria e descrição de cada alteração). `App\Support\Changelog\ChangelogParser` faz o parsing do ficheiro; a página não depende de organização/tenant, porque o changelog é igual para todos os professores.

## [0.21.19] — 2026-07-31

### Corrigido

- **"Adicionar fotos" na ficha da turma parecia não fazer nada: a caixa de upload ficava aberta e as fotos não apareciam.** `submitPhotos()` nunca fechava o diálogo depois de submeter — ao contrário de `enroll()` (mesma página) e do fluxo de anulação de instrumentos, que já fecham o seu próprio diálogo em `onSuccess`. Como o redireccionamento do upload volta para a mesma página (`classes.show`), o Inertia reaproveita a instância do componente em vez de a recriar, por isso o estado local do diálogo nunca era reposto sozinho. `photoDialogOpen.value = false` no `onSuccess` resolve — as fotos já associadas corretamente ficavam sempre por trás do diálogo aberto.

## [0.21.18] — 2026-07-31

### Corrigido

- **O recurso ao pseudónimo como alternativa (0.21.17) mostrava-o também na coluna "Nome", indistinguível de um nome real.** Como o pseudónimo já tem a sua própria coluna dedicada onde faz sentido, repeti-lo na coluna do nome escondia o problema em vez de o sinalizar. Todos os mesmos pontos passam a mostrar `(sem identidade)` quando a identidade não existe, deixando claro que é um dado em falta e não um nome válido.

## [0.21.17] — 2026-07-31

### Corrigido

- **Um aluno sem registo de identidade (nome/foto) deixava de conseguir abrir a ficha da turma, relatórios, resultados, avaliação de intervenções, evidências, autoavaliação e a grelha do instrumento — erro 500 "Attempt to read property display_name on null".** Todos os pontos que liam `$student->identity->display_name`/`photo_path` assumiam que a identidade existe sempre; no ambiente local, a tabela `student_identities` acabou vazia (dados perdidos localmente, não em produção). Estes pontos passam agora a usar `optional($student->identity)->display_name`, com o pseudónimo do aluno como alternativa quando a identidade não existe — a app deixa de rebentar mesmo com dados incompletos, mostrando o pseudónimo até a identidade ser restaurada (ex.: reimportando a turma).

## [0.21.16] — 2026-07-30

### Alterado

- **Formulário de instrumento reorganizado por domínio (Tarefa 1).** `InstrumentForm.vue` (partilhado por `Create.vue` e `Edit.vue`) deixa de mostrar uma lista única e plana de questões. O professor escolhe primeiro, em "Domínios avaliados", quais os domínios que o instrumento cobre; cada domínio marcado ganha a sua própria secção com "+ Adicionar questão", e uma questão criada aí já nasce alocada a 100% a esse domínio. A secção "Sem domínio associado" mantém-se para perguntas sem alocação, sem alterações de comportamento. O editor de alocações por questão foi extraído para `InstrumentDomainAllocations.vue`, reutilizado nas duas secções, para que uma pergunta continue a poder repartir-se por vários domínios manualmente. Ao abrir um instrumento existente em `Edit.vue`, os domínios já usados pelas suas perguntas ficam pré-marcados, para que nenhuma pergunta desapareça de vista até o professor mexer nas caixas. Nenhuma alteração de backend, esquema, rotas ou validação.

## [0.21.15] — 2026-07-30

### Corrigido

- **Importar a estrutura de outro instrumento podia copiar alocações de domínio que a turma de destino não avalia.** A revisão final do plano de importação encontrou que a mesma disciplina (`subject_id`) não garante o mesmo conjunto de domínios: duas turmas podem partilhar a disciplina mas ter versões de perfil diferentes (ano/turma distintos), cada uma com os seus próprios domínios. `InstrumentController::importableInstrumentsFor()` passa agora a filtrar as alocações de domínio de cada pergunta pelos domínios que a turma de destino realmente avalia (`InstrumentBuilder::domainsFor()`) — uma alocação para um domínio que a turma de destino não segue é descartada em vez de copiada, evitando dados de domínio inconsistentes.

## [0.21.14] — 2026-07-30

### Adicionado

- **Importar a estrutura de outro instrumento ao criar um novo (Tarefa 2/2).** O formulário de "Novo instrumento" ganha um seletor "Importar de outro instrumento", com os candidatos que a Tarefa 1 já filtra (turmas do próprio professor, mesma disciplina). Ao escolher um e clicar em "Importar questões", copia-se o título, a cotação total, o indicador de bónus e todas as perguntas (com as suas alocações de domínio) para o formulário — tudo continua totalmente editável depois, e nada além da estrutura é copiado (nunca notas de alunos). Fecha o plano de importação de estrutura de instrumentos.

## [0.21.13] — 2026-07-30

### Adicionado

- **Backend para importar a estrutura de um instrumento como ponto de partida (Tarefa 1/2).** `InstrumentController::create()` passa a enviar uma nova prop Inertia `importableInstruments` — os instrumentos das próprias turmas do professor autenticado, filtrados à mesma disciplina da turma alvo (nunca a de um colega, nunca de outra disciplina, onde as alocações de domínio não fariam sentido). Só estrutura viaja: código, enunciado, pontuação possível, indicador de bónus e alocações de domínio por pergunta — nunca notas de alunos. A Tarefa 2 (frontend) consome esta prop em `instruments/Create.vue` para oferecer "importar de um instrumento existente".

## [0.21.12] — 2026-07-30

### Corrigido

- **`PUT /instruments/{instrument}` aceitava `status: 'cancelled'` fora do fluxo dedicado de anulação.** A validação de `InstrumentRequest` ainda listava `cancelled` como um valor de estado aceite pela edição genérica — encontrado na revisão final do plano de edição de instrumentos. Isto contornava por completo `cancel()` (Tarefa 4/6): nenhum motivo era exigido, e `cancelled_at`/`cancelled_by`/`status_before_cancellation` ficavam todos por preencher. Um instrumento assim "anulado" tornava-se ilegível para "Reverter anulação" — que tentaria repor `status_before_cancellation` (`null`) na coluna `status`, não anulável. Só `InstrumentController::cancel()`/`revertCancellation()` devem produzir ou consumir este valor; a lista de estados aceites pela edição genérica deixou de incluir `cancelled`.

## [0.21.11] — 2026-07-30

### Adicionado

- **Interface de edição/anulação de instrumentos em `Grid.vue` (Tarefa 6/6).** A grelha ganha o link "Editar instrumento" e o botão "Anular instrumento" (abre um diálogo com motivo obrigatório, `POST .../cancel`). Enquanto anulado, a grelha mostra uma faixa com o motivo e o botão "Reverter anulação" (`POST .../revert-cancellation`), e todas as caixas de nota e seletores de estado ficam desativados — o link de editar, o botão de anular e o botão Guardar desaparecem por completo, já que o backend recusa estas ações com 403 enquanto o instrumento está anulado (Tarefas 3/4). Fecha o plano de edição de instrumentos iniciado na Tarefa 1.

## [0.21.10] — 2026-07-30

### Adicionado

- **Formulário de edição de instrumentos (Tarefa 5/6).** A lógica de `instruments/Create.vue` foi extraída para um novo `InstrumentForm.vue` partilhado (mesmo padrão já usado em `assessment-profiles/ProfileForm.vue`), com `Create.vue` a passar a ser um invólucro fino sobre ele. O placeholder mínimo de `instruments/Edit.vue` (Tarefa 3) é substituído pelo formulário real, pré-preenchido com os dados atuais do instrumento. Uma questão que já tem notas lançadas (`has_scores`, enviado pelo backend desde a Tarefa 3) tem agora o botão de remover desativado, com um tooltip a explicar porquê — a face visível da proteção que `InstrumentBuilder::update()` já impõe no servidor desde a Tarefa 2.

## [0.21.9] — 2026-07-30

### Adicionado

- **Anulação reversível de instrumentos (Tarefa 4/6).** Novas rotas `POST instruments/{instrument}/cancel` (motivo obrigatório) e `POST instruments/{instrument}/revert-cancellation`, que repõe o estado exato anterior à anulação — o ciclo anular/reverter pode repetir-se sem limite. Enquanto anulado, o instrumento fica só-leitura: `edit()`, `update()` (Tarefa 3) e agora também `saveScores()` recusam o pedido com 403. A grelha (`show()`) passa a enviar `status` (valor bruto) e `cancellation_reason`, para a Tarefa 6 construir a interface de anular/reverter no `Grid.vue`.

## [0.21.8] — 2026-07-30

### Adicionado

- **Fundação para a edição de instrumentos (Tarefa 3/6).** Novas rotas `GET instruments/{instrument}/edit` e `PUT instruments/{instrument}` — ainda sem interface própria (`instruments/Edit.vue` é por agora um placeholder mínimo; a Tarefa 5 constrói o formulário real). `InstrumentRequest` ganha autorização própria: sem isto, um professor sem acesso à turma recebia um erro de validação (422) em vez de acesso negado (403) sempre que o pedido também tivesse dados inválidos, porque a validação do pedido corre antes de qualquer autorização no corpo do controlador. Um instrumento anulado (funcionalidade da Tarefa 4) já fica preparado para ficar só-leitura nestas duas rotas.

## [0.21.7] — 2026-07-30

### Corrigido

- **Trocar o código de duas perguntas existentes na mesma edição fazia `InstrumentBuilder::update()` rebentar com um erro 500.** `instrument_items` tem uma constraint `unique(instrument_id, code)`, e o `update()` introduzido na Tarefa 2/6 passou a atualizar cada pergunta mantida no lugar, uma de cada vez — se a pergunta A (código `Q1`) troca para `Q2` enquanto a pergunta B (`Q2`) troca para `Q1`, escrever a nova pergunta A primeiro colide com o código ainda em uso pela B (o MySQL não tem constraints únicas diferíveis). Isto nunca acontecia na implementação antiga de apagar-tudo-e-recriar, porque nada existia ainda quando as novas linhas eram criadas — uma regressão introduzida especificamente pela mudança para a atualização no lugar. `update()` passa agora por duas fases dentro da mesma transação: primeiro atribui a cada pergunta mantida/editada um código temporário garantidamente único (derivado do seu próprio `id`), só depois é que qualquer uma recebe o código final — nenhum estado intermédio pode colidir com a constraint. Sem alteração de comportamento visível para o caso comum (sem troca de códigos).

## [0.21.6] — 2026-07-30

### Adicionado

- **Fundação para a edição de instrumentos (Tarefa 2/6).** `InstrumentBuilder::update()` deixa de apagar todas as perguntas e recriá-las (o que falhava assim que qualquer nota já existisse) e passa a comparar o que já existe com o que foi submetido: uma pergunta mantida ou editada atualiza-se no lugar (mantém o `id` e as notas já lançadas), uma pergunta nova é criada, e uma pergunta removida só é aceite se não tiver nenhuma nota lançada — caso contrário a atualização inteira é rejeitada sem nada ser escrito. Baixar a cotação de uma pergunta abaixo da maior nota já lançada nela também é rejeitado. Sem nenhuma rota ou interface nova ainda — a lógica de negócio fica pronta para as próximas tarefas a ligarem.

## [0.21.5] — 2026-07-29

### Adicionado

- **Fundação para a edição de instrumentos (Tarefa 1/6).** Nova coluna `status_before_cancellation` em `instruments`, para uma futura anulação/reversão poder repor o estado exato anterior. `InstrumentItem` ganha `scores()`, para saber se uma questão já tem notas lançadas antes de a deixar remover ou baixar a cotação. Sem mudança de comportamento visível ainda — as próximas tarefas deste plano constroem a edição em cima disto.

## [0.21.4] — 2026-07-29

### Corrigido

- **A grelha de correção deixava lançar uma nota acima da cotação máxima de uma questão.** Nem o frontend nem o backend impediam isto — o `max` do campo numérico é só decorativo no HTML, e a validação do pedido em `InstrumentController::saveScores()` não tinha nenhum limite ligado à questão. `RecordScores::save()` passa agora a verificar, antes de abrir a transação, se cada nota lançada excede a cotação máxima da sua questão — se sim, nada é escrito e a exceção `ScoreExceedsMaximumException` chega ao professor como erro de validação. Aplica-se também a questões de bónus: bónus só isenta uma questão do denominador (§4.2), nunca sobe o teto da própria questão. Na grelha (`Grid.vue`), a célula com nota acima do máximo fica visualmente marcada (borda e texto a vermelho) e o botão "Guardar" fica desativado enquanto isso não for corrigido — feedback imediato em vez de só depois de tentar guardar.

### Alterado

- **Revisão da coluna "Apreciação Qualitativa" da grelha de classificação.** O comentário sobre `percentFor()`/`qualitativeLabelFor()` em `instruments/Grid.vue` afirmava "mirrors CalculationEngine" de forma demasiado ampla; passa a dizer exatamente o que é espelhado (a exclusão de itens de bónus do denominador e o casamento inclusivo de bandas) e o que não é (ponderação por domínio, elegibilidade/entrada tardia, `absence_mode` — regras que só o `CalculationEngine` aplica). O cabeçalho "Apreciação Qualitativa" ganha um tooltip a deixar claro que é um indicador só deste instrumento, não a classificação oficial da turma/período. `percentFor()` e `qualitativeLabelFor()` foram extraídas para um novo módulo puro `resources/js/lib/instrumentQualitativeRating.ts` — sem alteração de comportamento — para que a lógica fique isolada e trivialmente testável no dia em que este projeto adotar um test runner de frontend (ainda não existe nenhum).

## [0.21.2] — 2026-07-29

### Adicionado

- **Percentagem e apreciação qualitativa na grelha de classificação.** `instruments/Grid.vue` ganha uma coluna "Apreciação Qualitativa" e a célula do Total passa a mostrar também a percentagem. Ambas são calculadas no cliente, reativamente, à medida que o professor edita as classificações — sem precisar de recarregar a página. A percentagem usa como denominador só os itens já avaliados (nunca a cotação total fixa do instrumento), para que um item por avaliar nunca puxe a percentagem para baixo — a mesma regra "vazio não é zero" que já governa o total. A apreciação qualitativa lê as bandas da escala do perfil de avaliação da turma (`scaleBands`, enviado por `InstrumentController::show()`); mostra "—" sempre que nada está avaliado, ou quando a turma não tem perfil, ou o perfil usa uma escala sem bandas (ex.: "Escala 0 a 20") — nunca um rótulo adivinhado.

## [0.21.1] — 2026-07-29

### Corrigido

- **O emparelhamento de fotos por nome nunca batia certo com um ficheiro real do Intuitivo.** Verificado diretamente contra os ficheiros reais desta sessão: a folha de fotos em Word usa só primeiro+último nome nas legendas ("Afonso Mordomo"), enquanto a lista Excel traz o nome completo com nomes do meio ("Afonso Pito Mordomo") — a comparação por igualdade de string normalizada nunca via os dois como iguais, pelo que nenhuma das 30 fotos reais alguma vez associava. `RosterImportPreviewBuilder::findPhotoIndex()` passa a comparar por subsequência de palavras (as palavras de um nome aparecem, pela mesma ordem, dentro do outro) em vez de igualdade exata, testado nos dois sentidos para cobrir tanto a legenda abreviada como o nome completo. `normalize()` mantém-se inalterado para as outras utilizações (deteção de duplicados, verificação de já-inscrito) — só o emparelhamento de fotos muda.

## [0.21.0] — 2026-07-29

### Adicionado

- **Fotos para alunos já inscritos.** O detalhe da turma passa a aceitar um ficheiro Word de fotografias mesmo depois de a lista ter sido confirmada. O emparelhamento reutiliza a mesma normalização por nome da pré-visualização da importação, guarda cada correspondência em armazenamento permanente e mantém sem alteração os alunos sem fotografia correspondente. Ficheiros Word inválidos regressam ao formulário com erro de validação e a ação continua restrita aos professores da turma.
- **Ativação de turmas.** Uma turma em preparação apresenta agora a ação «Ativar turma» no cabeçalho. A ação atualiza o estado para ativa, o detalhe devolve simultaneamente o valor técnico e o rótulo traduzido, e o botão desaparece depois da ativação.

## [0.20.8] — 2026-07-29

### Alterado

- **A importação de lista de turma passa a ser duas fases sequenciais em vez de um único diálogo confuso.** O diálogo original perguntava tudo de uma vez — Excel, mais uma checkbox opcional "Queres associar fotos?" que revelava um segundo input de ficheiro Word — e os professores achavam pouco claro. `classes/Show.vue` agora só pede o Excel; `RosterImportController::store()` deixou de aceitar `photos` (a validação e o `PhotoFileParser` saíram deste método por completo) e a pré-visualização nasce sempre sem fotos. Um novo endpoint `POST classes/{class}/roster-imports/{token}/photos` (`RosterImportController::attachPhotos()`) anexa o Word DEPOIS, reaproveitando o mesmo `$token` — e faz o emparelhamento por nome contra os dados ATUAIS do cliente (`rows` no pedido), não contra uma cópia do Excel no servidor, para que correções de nome já feitas na pré-visualização não sejam ignoradas. `RosterImportPreviewBuilder` ganha `matchPhotosToRows()`, extraído para reutilizar a normalização de nome já existente em vez de duplicar a lógica de `build()`. `roster-imports/Preview.vue` ganha uma secção "Adicionar fotos" que envia o ficheiro Word mais `form.rows` via `router.post` (nunca axios) e volta a semear `form.rows` a partir das `props.rows` atualizadas no `onSuccess`, já que o `useForm` local não se re-deriva sozinho de props alteradas.

## [0.20.7] — 2026-07-29

### Corrigido

- **A confinação de `photo_temp_path` ao próprio token (0.20.4) ainda era contornável.** Uma revisão posterior mostrou que a verificação `str_starts_with($caminho, $pastaDoToken.'/')` podia ser enganada por um caminho como `roster-imports/{token}/../{outroToken}/0.jpg`: começa literalmente pelo prefixo exigido, mas o Flysystem resolve o `..` embutido dentro da própria raiz do disco (só rejeita travessia que escape da raiz), acabando por ler a foto de OUTRA importação. Em vez de tentar tornar a verificação de string mais esperta, `confirm()` deixa de aceitar qualquer caminho vindo do cliente: as linhas passam a indicar a foto só por `photo_index` (posição) e `photo_extension` (extensão, validada por allowlist alfanumérica — nunca pode conter `/` nem `.`), e é o próprio servidor que reconstrói o caminho a partir destes dois valores estreitos mais o `token` que já controla via rota. Sem `isWithinThisImportsTempFolder()` a decidir se confia ou não num caminho — deixou de existir caminho nenhum vindo de fora para confiar.

## [0.20.6] — 2026-07-29

### Adicionado

- **Correção manual de foto na pré-visualização da importação.** O desenho original exigia que o professor pudesse "trocar foto mal associada" ou associar uma foto a um aluno sem correspondência automática, mas nenhuma das 11 tarefas implementou isto — a pré-visualização só permitia incluir/excluir, editar nome e número. `RosterImportController::store()` passa agora também `photos` (todas as fotos extraídas do ficheiro Word, incluindo as que não bateram certo com nenhum nome). Em `roster-imports/Preview.vue`, cada linha ganha uma miniatura "sem foto" mais uma miniatura por cada foto ainda disponível para essa linha — uma foto já atribuída a OUTRA linha desaparece das opções até essa linha ser reatribuída, impedindo que duas linhas fiquem com a mesma foto.

## [0.20.5] — 2026-07-29

### Adicionado

- **Limpeza agendada das importações de turma abandonadas.** Um professor que carrega uma lista (com fotos) e nunca chega a confirmar deixava a pasta temporária (`storage/app/private/roster-imports/{token}/`), com fotografias reais de alunos, para sempre no disco — só `confirm()` alguma vez chamava a limpeza. Novo comando `roster-imports:prune` (agendado a correr de hora a hora em `routes/console.php`) remove pastas de importação com mais de 6 horas sem atividade. Cumpre a promessa já assumida no desenho («o ficheiro carregado não é retido indefinidamente») e no próprio docblock de `RosterImportTempStorage`.

## [0.20.4] — 2026-07-29

### Corrigido

- **Um erro de validação ao confirmar a importação destruía as fotos já carregadas.** `RosterImportController::confirm()` tinha `Gate::authorize()` e `$request->validate()` dentro do mesmo `try/finally` que apaga a pasta temporária do token — uma linha inválida (nome vazio, número de turma fora do intervalo) fazia a `finally` apagar as fotos antes da exceção de validação chegar ao professor. Ao corrigir e reenviar, todas as fotos falhavam silenciosamente. Autorização e validação passam agora a correr ANTES do `try/finally`; só o ciclo que processa as linhas (que precisa mesmo das fotos temporárias) fica protegido pela limpeza garantida.
- **`photo_temp_path` era um caminho controlado pelo cliente, usado sem confirmar que pertencia a este pedido.** Nada impedia (em teoria) que um pedido manipulado apontasse para a pasta temporária de OUTRO token e associasse a foto de outra importação a um aluno sem relação nenhuma. `confirm()` agora confirma que o caminho está confinado à pasta do próprio token (`roster-imports/{token}/...`) antes de o ler e copiar — um caminho fora daí é tratado como se não houvesse foto, nunca copiado.

## [0.20.3] — 2026-07-29

### Corrigido

- **`PhotoFileParser` emparelhava fotos e legendas errado no documento real do Intuitivo.** O algoritmo usava uma única variável "imagem pendente": ao processar um grupo de N imagens seguido de N legendas (a estrutura real da grelha de fotos do Intuitivo, ex. 6 fotos por linha), cada nova imagem sobrescrevia a pendente, descartando as anteriores — só a última imagem de cada grupo de 6 sobrevivia para ser emparelhada (incorretamente) com a primeira legenda seguinte. Confirmado diretamente contra o ficheiro real: 30 imagens e 30 legendas no documento, mas apenas 5 pares corretos produzidos. Substituída a variável única por uma fila FIFO: cada legenda reclama a imagem mais antiga ainda não emparelhada — comportamento idêntico ao anterior no caso alternado simples, correto também no caso agrupado. Nova fixture `DocxFixtureBuilder::buildGrouped()` reproduz a estrutura agrupada real para o teste de regressão.

## [0.20.2] — 2026-07-27

### Alterado

- **Removida a gama numérica redundante no dropdown de escalas.** O nome da escala já a inclui («Escala 0 a 20», «Escala 1 a 5») — o `(0 a 20)` acrescentado a seguir duplicava a informação. O `<option>` volta a mostrar só o nome.

## [0.20.1] — 2026-07-27

### Alterado

- **Rótulo da gama numérica no dropdown de escalas.** `(0.000 a 20.000)` passa a `(0 a 20)` — o cast `decimal:3` do backend mantém-se (precisão para cálculo), só a apresentação no `<option>` deixa de mostrar casas decimais desnecessárias.

## [0.20.0] — 2026-07-27

### Adicionado

- **Escalas no perfil de avaliação.** A escala de sistema «Escala 1 a 5» passa a ter as bandas normalizadas aprovadas e propõe os níveis Fraco, Insuficiente, Suficiente, Bom e Muito Bom sem retirar ao professor a confirmação final. O motor mantém-se puro e recebe as bandas como value objects.
- **Escalas personalizadas inline.** O formulário de perfil agrupa escalas de sistema e personalizadas, mostra a gama numérica e permite criar uma escala personalizada (nome, mínimo e máximo) num diálogo Inertia sem perder o rascunho já preenchido.

### Corrigido

- **`Scale` nunca aplicava isolamento de organização.** O método `bootScale()` seguia a convenção de arranque de *traits* (`boot{NomeDoTrait}`), mas «Scale» é o nome da própria classe, não de um trait usado por ela — o Eloquent nunca chamava este método. Na prática, o scope `scaleVisibility` nunca filtrava nada (todas as escalas de todas as organizações ficavam visíveis) e `organization_id` nunca era carimbado na criação. Exposto pelo primeiro teste real a criar uma escala personalizada pela aplicação. Corrigido com um `boot()` próprio (`parent::boot()` + registo do scope/hook), o padrão que o Eloquent efetivamente invoca.

## [0.19.6] — 2026-07-27

### Alterado

- **Hero da homepage** (`/`): título passa a "LAP-IS", com "Laboratório de Apoio ao Professor — Informação e Simplificação" e "O seu LÁPIS digital para avaliar, organizar e ensinar." como sub-mensagem. Cabeçalho da homepage mantém a tagline curta ("Mais tempo para ensinar"); o `AppLogo.vue` (páginas autenticadas) passa a mostrar a frase completa.

## [0.19.5] — 2026-07-27

### Corrigido

- **Boot da app crashava (500) se a password SMTP guardada não decifrasse.** `AppServiceProvider::applyPlatformMailSettings()` lia `mail_password` (cast `encrypted`) sem proteção — uma ciphertext que já não bate certo com a `APP_KEY` atual (chave rodada, ou a linha vir de outra base de dados) derrubava **todos** os pedidos, não só o envio de email. Agora decifra explicitamente com `Crypt::decryptString()` num `try/catch`: se falhar, regista o erro e usa o mail do `.env`, sem 500. O operador tem de voltar a guardar as definições de SMTP em `/admin` para o email voltar a funcionar.

## [0.19.4] — 2026-07-27

### Documentação

- **Guia do backoffice** ([docs/backoffice.md](docs/backoffice.md)): tornar-se admin (`lapis:make-admin`), gestão de contas, criar/provisionar, impersonar, e **configuração de SMTP**. Inclui o mapeamento Encriptação→porta→scheme e a config real de produção — `mail.criativatek.com` só escuta **587/STARTTLS** (465/SSL dá `Connection refused`; sondado do VPS). `status.md` e `README.md` atualizados.

## [0.19.3] — 2026-07-27

### Corrigido

- **Backoffice não mostrava toasts.** O `AdminLayout` não montava o `<Toaster />`, por isso o resultado do «Enviar email de teste» (e do «Guardar») disparava mas nunca aparecia. Adicionado — o teste de SMTP passa a reportar sucesso/erro visível.

## [0.19.2] — 2026-07-27

### Corrigido

- **SMTP SSL (porta 465) não enviava.** O override passava `ssl`/`tls` como `scheme`, mas o Symfony Mailer quer `smtps` (TLS implícito, 465) — caso contrário o envio falha. Mapeado: `ssl → smtps`; TLS/nenhuma usam STARTTLS (o default `null`).

## [0.19.1] — 2026-07-27

### Corrigido

- **SMTP: campo «Mailer» era um footgun.** Pedia-se um valor que devia ser sempre `smtp`, e pôr lá o host partia o envio. Removido — o mailer do sistema é sempre SMTP (o override fixa `mail.default=smtp`). O «Enviar email de teste» passa a aceitar um **destinatário** à escolha, para o teste chegar a um inbox real.

## [0.19.0] — 2026-07-27

### Adicionado

- **Backoffice — impersonação de suporte (Slice 5).** O admin da plataforma vê a app como um professor para dar apoio: botão «Impersonar» no detalhe da conta, **banner âmbar** persistente («A ver a app como X — Terminar») e regresso à sua sessão. **Nunca impersona outro admin.** Início e fim **auditados** na trilha da org-alvo — é a ação mais sensível.

## [0.18.0] — 2026-07-27

### Adicionado

- **Backoffice — definições de SMTP (Slice 4).** O operador configura o **email do sistema** (verificação, reset, convites) a partir do backoffice: tabela `platform_settings` (linha única, password **cifrada**) que **sobrepõe o `.env`** em runtime (no boot). Página com o formulário SMTP (password write-only — em branco mantém a guardada) e botão **«Enviar email de teste»**. Desbloqueia o registo self-service assim que houver um SMTP real.

## [0.17.0] — 2026-07-27

### Adicionado

- **Backoffice — criar/provisionar conta (Slice 3).** O operador cria um professor (ou escola) a partir do backoffice: nome, email, password (opcional — gera uma temporária se em branco) e plano. Reutiliza `CreatePersonalOrganization` (user + org + subscrição), aplica o plano escolhido e marca o email verificado (contas provisionadas saltam a verificação). Audita `admin.account_created`.

## [0.16.0] — 2026-07-27

### Adicionado

- **Backoffice — gestão de contas (Slice 2).** Página de detalhe de cada organização com ações do operador: **verificar email** do dono, **mudar plano** (Base/Pro/Institucional), **suspender/reativar** subscrição, e **conceder/revogar** admin da plataforma. Mostra dono, subscrição e módulos ativos resolvidos. Cada ação fica na **trilha de auditoria da org-alvo** (via `runFor`).

### Corrigido

- **Resolução de entitlements não-determinística:** duas subscrições com o mesmo `starts_at` (ex.: mudar de plano no mesmo segundo do registo) podiam resolver para a antiga. `Entitlements::resolve` (e as queries do backoffice) passam a desempatar por `id` — a subscrição mais recente ganha sempre.

## [0.15.0] — 2026-07-27

### Adicionado

- **Backoffice de plataforma — fundação + lista de contas (Slice 1).** Área `/admin` para o operador do SaaS, fora do scope de tenant: coluna `is_platform_admin` em `users` (nunca mass-assignable), middleware `platform-admin` (403 para professores), comando `php artisan lapis:make-admin <email> [--revoke]`, e `AdminLayout` próprio. Primeira página: lista de **todas** as organizações (cross-org) com dono, plano, estado da subscrição e verificação de email — paginada e pesquisável.

## [0.14.1] — 2026-07-23

### Documentação

- **Onboarding portável para um novo contribuidor:** `README.md` (porta de entrada), `docs/workflow.md` (fluxo assistido por IA — equipa de agentes, Codex ativo, loop por slice, armadilhas SQLite-local vs MySQL-CI), `docs/status.md` (feito / bloqueado / falta), `docs/deployment.md` (CloudPanel · lapis.criativatek.com).
- **Orquestrador no repo:** os 4 agentes (`explorer`/`architect`/`implementer`/`reviewer`) passam a viver em `.claude/agents/` — `reviewer` usa `sonnet` (**sem Fable neste projeto**). `AGENTS.md` na raiz para o Codex. Secção «Orquestração & fluxo de IA» no `CLAUDE.md`.

## [0.14.0] — 2026-07-23

### Adicionado

- **Intervenções (§14).** Medidas de apoio por aluno com ciclo de vida (nova → em curso → concluída/cancelada) e apreciações periódicas de eficácia (sem efeito / parcialmente eficaz / eficaz / inconclusivo). Ligadas à inscrição e, opcionalmente, a um domínio; podem marcar-se para o relatório. **Nunca entram no cálculo** (§14.3). Concluir carimba a data de conclusão. Item «Intervenções» do menu passa a construído.

## [0.13.0] — 2026-07-23

### Adicionado

- **Autoavaliação (§15).** O aluno reflete por domínio, em entrevista com o professor: uma pergunta de escala 1–5 por domínio do perfil, e uma reflexão. **Comparada com a avaliação, nunca somada a ela** (§14/§15) — o resultado calculado de cada domínio aparece ao lado da autoavaliação, mas não há FK para os resultados. Template derivado automaticamente dos domínios da turma. Item «Autoavaliações» do menu passa a construído.

## [0.12.0] — 2026-07-23

### Adicionado

- **Registos / Evidências (§14).** O diário de bordo do professor: entradas qualitativas por turma (10 tipos — participação, ocorrência, comportamento, contacto…), opcionalmente sobre um aluno e um domínio, com data e a opção «incluir no relatório». **Nunca entra no cálculo** (§14.3): não tem peso nem FK para resultados. Soft delete. Um registo dirigido tem de apontar para um aluno da própria turma e um domínio da própria disciplina. Item «Registos» do menu passa a construído.

## [0.11.0] — 2026-07-23

### Adicionado

- **Trilha de auditoria (§22.4).** Tabela `audit_events` imutável e tenant-scoped: os eventos que tocam o registo de um aluno deixam uma linha com o autor, o momento e o contexto (valores, motivo). Emitidos pelos serviços que detêm cada ação — confirmação e alteração de classificação (com o motivo), publicação (evento único em lote), migração de perfil, ativação de versão, exportação de pauta (§22.5). Página «Registo de atividade» só-leitura.
- Decisão: tabela própria em vez de `spatie/laravel-activitylog` — o requisito é isolamento por organização + eventos de domínio (não diff de modelos), e uma tabela focada encaixa exato sem dependência nova.

## [0.10.0] — 2026-07-23

### Adicionado

- **Relatórios — pauta de classificações.** Por turma, a pauta dos alunos × períodos com as classificações **decididas** (confirmadas ou publicadas); uma proposta nunca aparece como nota. Imprimível (só a pauta, sem o shell) e exportável em CSV (com BOM UTF-8 para os acentos abrirem bem no Excel). Item «Relatórios» do menu passa a construído.

## [0.9.0] — 2026-07-22

### Adicionado

- **Painel do Professor.** Substitui o placeholder do starter kit por um painel real: saudação, resumo (turmas, classificações por confirmar, por publicar) e cartões por turma com as pendências e atalhos para Classificações/Resultados. Só mostra trabalho já criado — não decide nada. Agregação numa única query (join a `enrollments`), scoped à turma e à organização.

## [0.8.1] — 2026-07-22

### Corrigido (revisão independente da publicação + migração)

- **Bypass de autorização na publicação (P0):** `PublishClassifications` filtrava por período+âmbito mas não por turma; como os períodos pertencem ao ano letivo, publicar uma turma publicava as classificações confirmadas de outra turma do mesmo ano (mesmo de outro professor). Passa a filtrar por `enrollment_id` da turma. Teste com duas turmas no mesmo período.
- **Pré-visualização da migração mentia (P0):** mostrava «antes→depois, alterado» para classificações confirmadas/publicadas que a migração deixa intactas. Agora cada célula tem estado — `mantida` (decisão congelada), `sem proposta`, ou `recalculada` (antes/depois) — e só as recalculáveis contam para os totais.
- **Migração criava propostas não mostradas:** o re-cálculo passa a `refreshOnly` — só atualiza propostas em aberto existentes, nunca cria novas que o professor não viu na pré-visualização.
- **Concorrência:** confirmação de migração e publicação correm agora sob `lockForUpdate` com re-verificação do estado dentro da transação (evita registos de auditoria contraditórios e escritas cegas).
- Contagens da pré-visualização, do registo e do toast agora coincidem (vêm todas do mesmo documento). Guard `under_review` restrito aos instrumentos que contam.

## [0.8.0] — 2026-07-22

### Adicionado

- **Migração de perfil auditável (§10.2, A4).** Uma turma com resultados só muda de versão de perfil através de uma migração registada: pré-visualização por aluno do valor antes/depois em cada período, confirmação com motivo obrigatório, e um registo `class_profile_migrations` imutável.
  - Ativar uma nova versão **não** migra as turmas automaticamente — elas continuam na versão que produziu os seus resultados até uma migração explícita.
  - Ao migrar, as propostas em aberto recalculam sob a nova versão; as classificações confirmadas ou publicadas mantêm-se na versão antiga (o histórico não é recalculado).
  - `ClassController::updateProfile` passa a encaminhar para a migração quando a turma já tem decisões, em vez de trocar a versão em silêncio.

### Corrigido

- `MigrateClassProfile`: a relação `profileVersion` em cache era usada após a troca da FK, recalculando sob a versão antiga. Passa a apontar para a nova versão antes de re-propor.

## [0.7.0] — 2026-07-22

### Adicionado

- **Publicação da classificação (§13.2).** Botão «Publicar confirmadas»: as classificações confirmadas passam a `published` (comunicadas). Publicar **não recalcula nada** — só muda o estado e `published_at`.
  - Um elemento `under_review` (reclamação pendente) **bloqueia** a publicação da classificação desse período (§5); a contagem de retidas é reportada ao professor.

## [0.6.0] — 2026-07-22

### Adicionado

- **Resultado acumulado (§6.3, Q4).** Toggle «Por período / Acumulado» nas classificações. Com `accumulated_mode = all_valid_year_elements`, o motor reprocessa os elementos brutos de todos os períodos contribuintes até ao período em causa — **não** a média das médias dos períodos (que sobreponderaria os primeiros elementos).
  - Período e acumulado são decisões distintas para o mesmo (aluno, período): coexistem na tabela por âmbito.
  - O ingresso tardio atravessa o acumulado corretamente: o aluno é avaliado só pelos elementos que o alcançam (Filipe: só o 2.º período; nunca um zero).
  - `ClassResultsCalculator::forScope/forAccumulated`; proposta e confirmação passam a ser scope-aware.
  - DemoDataSeeder ganha um instrumento no 2.º período para o acumulado ter conteúdo.

## [0.5.0] — 2026-07-22

### Adicionado

- **Decisão de classificação (§7).** O motor propõe, o professor confirma. Tabelas `classifications` e `calculation_snapshots`, serviços `ProposeClassifications` e `ConfirmClassification`, e a página por turma/período.
  - A proposta determinística nunca é sobrescrita; o valor final do professor vive ao lado dela.
  - Alterar a proposta exige um motivo — garantido por CHECK em MySQL (`<=>` null-safe) **e** ao nível do serviço (cenário A10). Verificado com CHECK real em MySQL.
  - A confirmação congela um `calculation_snapshot`: cópias literais dos inputs, versão das regras, explicação estruturada e `payload_hash` SHA-256. Nunca atualizado.
  - Alunos sem resultado calculável (ausência total, ingresso tardio) **não** recebem proposta — nunca um zero.
  - Uma só classificação viva por (aluno, período, âmbito) via coluna gerada `status_active_flag`.
- **Página inicial LÁPIS.** Substitui o ecrã do starter kit Laravel; marca navy + âmbar, tema claro/escuro.

### Corrigido

- CHECK do A10 no `domain-model.md` estava incompleto: rejeitava o próprio estado `proposed` (`final_value` nulo vs proposta preenchida). Corrigido para admitir "sem decisão final" com ambas as colunas `final_*` nulas.
