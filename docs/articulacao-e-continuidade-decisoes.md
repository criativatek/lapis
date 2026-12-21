# Articulação entre profissionais (E14) e continuidade pedagógica (E15) — ponto de situação e decisões

Levantamento de 2026-12-11, sobre a 0.240.0. Parte das orientações aprovadas em
[product-direction.md](product-direction.md) — secção 1.3 (articulação e colaboração) e secção 2
(continuidade pedagógica e substituição de docentes) — e do que a E13 já construiu
([domain-model.md](domain-model.md) §10.19, §10.22, §10.23). Não reabre decisões aprovadas nem repete
a análise da Educação Especial e Inclusão.

As propostas das secções 1.2 e 2.2 foram redigidas para poderem ser aprovadas, ajustadas ou recusadas
uma a uma. **Foram decididas a 2026-12-12**: a secção seguinte regista o que ficou aprovado e com que
ajustamento, e cada proposta leva o seu estado. O texto das propostas mantém-se como foi apresentado;
onde a decisão o ajustou, vale a decisão.

## Decisões de 2026-12-12

Decisões do responsável do produto, sobre as propostas deste documento.

### E14 — Articulação entre profissionais

| Ponto | Decisão |
|---|---|
| **E14-1** | **Aprovada com ajustamento.** Entrada autónoma **«Colaboração»**, independente da área «Educação Especial e Inclusão»; os acessos contextualizados (ficha do aluno acompanhado, Evolução do aluno, medida, elemento de avaliação) mantêm-se. A colaboração passa a ter **três modalidades**: *individual* (comunicações externas preparadas, com seguimento manual); *entre profissionais com contas pessoais* (envio direto de pedidos, respostas e compromissos, sem adesão da escola); e *institucional* (equipas, responsabilidades e processos partilhados). Esta decisão **altera expressamente** a orientação anterior, que excluía a comunicação direta entre contas pessoais ([product-direction.md](product-direction.md), 1.3, ponto 6). Colaborar não dá acesso a turmas, fichas ou processos do outro profissional. **Orientação comercial**, sem plano novo e com distribuição fina revisível: o **Base** recebe e responde a pedidos, acompanha compromissos e gere relações de colaboração; o **Pro** acrescenta iniciar pedidos diretos a outros profissionais; o **Institucional** acrescenta a gestão organizacional, a partilha de processos e a continuidade pedagógica. A colaboração direta entre contas pessoais depende de enquadramento próprio e não atrasa o resto. **Implementada na 0.242.0** a entrada «Colaboração», as duas capacidades por plano e a modalidade individual no Base; a colaboração direta entre contas pessoais fica desenhada, com as condições de ativação, em [colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md). A modalidade entre contas pessoais está implementada desde a 0.254.0; as condições de ativação ficaram cumpridas na 0.259.0 e a **ativação global** foi decidida a 2026-12-13 (abaixo). |
| **E14-2** | **Aprovada. Implementada na 0.241.0.** |
| **E14-3** | **Aprovada.** Implementada na 0.253.0: momento do pedido e aviso do horário próprio só para quem recebe. |
| **E14-4** | **Aprovada com ajustamento.** Os compromissos aparecem no calendário como informação **derivada** dos pedidos, sem acontecimentos duplicados (em vez de um acontecimento pessoal criado por ato expresso). Implementada na 0.253.0: compromissos e pedidos próprios no Calendário e no Painel, derivados dos pedidos, sem acontecimentos guardados. |
| **E14-5** | **Aprovada.** Implementada na 0.253.0: data da intervenção e sessão de apoio do próprio ao concluir. |
| **E14-6** | **Aprovada.** |
| **E14-7** | **Aprovada. Implementada na 0.241.0.** |
| **E14-8** | **Aprovada com ajustamento.** Não se implementam pedidos «de turma»; a arquitetura não os exclui. |
| **E14-9** | **Adiada** (2026-12-12, depois da 0.244.0). |

### E15 — Continuidade pedagógica e substituição

| Ponto | Decisão |
|---|---|
| **E15-1** | **Aprovada com ajustamento.** Substituição temporária: o titular mantém a titularidade; reutilizam-se as permissões existentes, mas o **substituto é distinto do coprofessor**. O fim previsto é uma pendência; o **fim efetivo é a cessação dos acessos** do substituto, e pode marcar-se com antecedência. Implementada na 0.243.0 (sem início em data futura). |
| **E15-2** | **Aprovada com ajustamento.** Substituição definitiva, com um **acesso temporário e delimitado** do anterior titular para a passagem de testemunho. Implementada na 0.243.0. |
| **E15-3** | **Aprovada.** Implementada na 0.243.0 (a delegação fica por fazer). |
| **E15-4** | **Aprovada com ajustamento.** Distingue-se o **planeamento pessoal** do **planeamento pedagógico institucional da turma**; a continuidade não depende da disponibilidade do professor ausente; a privacidade, a autoria e a titularidade preservam-se. Na 0.243.0: classificação dos dados da turma e garantia de que nada pessoal passa ao substituto; a distinção do planeamento foi decidida depois (ver «Decisões de 2026-12-12 (depois da 0.244.0)»): as sequências ficam pessoais. |
| **E15-5** | **Aprovada.** Implementada na 0.252.0 («Enquanto esteve ausente»). |
| **E15-6** | **Aprovada.** Implementada na 0.244.0. |
| **E15-7** | **Aprovada, por fases.** A transmissão estruturada entre contas pessoais depende de enquadramento próprio. Primeira fase (só documentação) na 0.244.0. |
| **E15-8** | **Decidida.** O histórico da responsabilidade mantém-se completo enquanto a turma existir, nas regras de conservação. |

### Prioridades de execução

1. **E14-2 e E14-7** — regras dos pedidos (0.241.0).
2. **E14-1** — entrada «Colaboração», independente da área «Educação Especial e Inclusão» (0.242.0; a colaboração direta entre contas pessoais fica desenhada).
3. **E15-1 a E15-4** — substituição temporária e definitiva, e o que o substituto lê.
4. **E15-5 e E15-6** — regresso do titular e síntese de passagem de testemunho.
5. **E14-3 a E14-5** — horário, calendário e concretização.
6. **E15-7** — transmissão entre contas pessoais.

O que é independente pode avançar em paralelo. A colaboração direta entre contas pessoais avalia-se, no
seu enquadramento e nas suas condições, sem atrasar o resto. Esta ordem substitui a da secção 3.

## Decisões de 2026-12-12 (depois da 0.244.0)

Decisões do responsável do produto sobre os pontos que a 0.243.0 e a 0.244.0 deixaram em aberto.

| Ponto | Decisão |
|---|---|
| **Planeamento da turma** (E15-4) | **As sequências de aulas ficam pessoais.** O planeamento já aplicado às aulas da turma (sumários previstos e planificação de aulas futuras) é da turma e chega ao substituto, que o lê e continua. Não se desenvolve, por agora, a partilha de sequências. Fecha a parte do planeamento de E15-4 ([domain-model §12.5](domain-model.md)). |
| **Rascunhos de relatórios** (E15-4) | **Os rascunhos de relatórios de outros autores são privados.** Um relatório em rascunho só o lê o seu autor; os finalizados continuam a ler-se pelas regras existentes (quem leciona a turma; o relatório de escola, o responsável). Vale para todos os professores da turma, o substituto incluído, e para a «Passagem de testemunho». **Implementado nesta versão (0.245.0)** ([domain-model §12.2](domain-model.md)). |
| **Colaboração direta entre contas pessoais** (E14-1) | **Desenho aprovado, com ajustamentos** ([colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md)): a identificação do aluno é mínima e **editável**, e associar o pedido a um aluno **não é obrigatório**; os avisos por email não levam **conteúdo pedagógico nem dados de alunos**; os utilizadores do plano **Base podem propor alternativas**; quando se trabalha num contexto institucional **prefere-se o mecanismo institucional**, sem impedir a colaboração pessoal legítima; os **limites e a validade dos convites** definem-se na especificação. **Implementada na 0.254.0** (chave `LAPIS_PERSONAL_COLLABORATION_ENABLED`). **Decisão definitiva de 2026-12-13: ativação global**, sem a ativação faseada por concessões (revogada), destinada a profissionais legitimados a intervir no percurso educativo dos alunos, sem exigir conta institucional da escola, com as capacidades dos planos já aprovadas (Base recebe, responde e propõe alternativas; Pro convida e inicia). As condições de ativação — textos legais com as responsabilidades sobre os dados comunicados, frase de minimização na interface, denúncia pelo suporte, ensaio de fim de vida — ficaram cumpridas na 0.259.0; o procedimento está em [colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md), secções 9 e 13. |
| **Pacote «turma» entre contas pessoais** (E15-7, segunda fase) | **Adiado.** A primeira fase (só documentação) está feita desde a 0.244.0. |
| **Pedidos externos numa instituição** (E14-9) | **Adiado.** |

**Ordem de trabalho a seguir:** concluir as respostas ao contributo 2 da Educação Especial e Inclusão
([educacao-especial-contributos-docentes.md](educacao-especial-contributos-docentes.md)); depois E15-5
(«Enquanto esteve ausente»); depois E14-3 a E14-5 (horário, calendário e concretização).

## 1. E14 — Articulação entre profissionais

### 1.1 O que existe

| Orientação (1.3) | Estado | Onde |
|---|---|---|
| Distinguir notificação, pedido, compromisso e concretização | Feito | Estados fechados e eventos dos pedidos de colaboração (§10.23) |
| Identificar o profissional competente | Feito | Pedido a um membro nomeado ou a uma responsabilidade do acompanhamento (apoio direto, coadjuvação, tutoria, direção de turma, coordenação do plano, consulta) |
| Confirmar disponibilidade, indicar indisponibilidade, propor alternativa | Feito | Gestos de quem recebe; quem pede aceita a alternativa |
| Articulação com as Estratégias e Medidas | Feito | «Pedir colaboração» a partir de uma medida do acompanhamento |
| Articulação com a avaliação | Feito (0.239.0) | Sugestão no aviso de adaptações do elemento de avaliação; a adaptação aplica-se haja ou não pedido |
| Alterações e cancelamentos | Feito (0.239.0) | Retirar o pedido, alterar o prazo (quem pede); cancelar o compromisso (quem assumiu) |
| Avisos e pendências contextualizadas | Parcial | Contagem na navegação; prazos como etiqueta e como pendência na Visão geral (0.239.0); sem lembretes |
| Histórico da colaboração | Feito | Eventos imutáveis, com autor e data |
| Registo da concretização | Feito (0.253.0) | «Concluído», com nota, referência opcional a um acompanhamento e a data em que a intervenção ocorreu |
| Modelo pessoal: preparar comunicações externas e registar o seguimento | Feito | Pedido externo com texto preparado para copiar ou imprimir e seguimento marcado à mão |
| Articulação com o horário dos profissionais | Feito (0.253.0) | Momento do pedido: quem recebe vê, só para si, se tem aula ou apoio nesse momento — um aviso, nunca uma recusa |
| Articulação com o calendário | Feito (0.253.0) | Os pedidos com momento ou prazo aparecem no calendário como informação derivada; nenhum acontecimento é criado |
| Mecanismo transversal, não exclusivo da Educação Especial e Inclusão | Feito (0.242.0) | Entrada «Colaboração» própria, atrás de uma capacidade dos planos; a área «Educação Especial e Inclusão» só é precisa para o que nasce de um acompanhamento |
| Indisponibilidade num pedido a uma responsabilidade | Feito (0.241.0) | Deixa o pedido aberto aos restantes detentores; fecha quando todos a indicaram (E14-2) |
| Quem assumiu e deixou de acompanhar o aluno | Feito (0.241.0) | Pode ainda cancelar o compromisso, e só isso (E14-7) |

### 1.2 Propostas e estado

**E14-1. Onde vivem os pedidos fora da área «Educação Especial e Inclusão».** — *Aprovada com ajustamento. Implementada na 0.242.0 (a parte que não cruza contas).*
Hoje só quem tem a área pede ou responde. *Proposta:* uma entrada própria «Colaboração» (ou dentro de
«Alunos»), com as mesmas páginas e regras, disponível a quem leciona turmas; a área de Educação
Especial e Inclusão continua a mostrá-los no seu contexto. Fica por decidir em que plano entra e se,
numa instituição, é de todos os membros. Sem esta decisão o mecanismo é transversal no desenho mas
não no acesso.

**E14-2. Indisponibilidade num pedido dirigido a uma responsabilidade.** — *Aprovada. Implementada na 0.241.0.*
Hoje o primeiro a responder assume o pedido, e a sua indisponibilidade (ou o cancelamento do
compromisso) fecha-o para os outros. *Proposta:* a indisponibilidade de um deixa o pedido aberto aos
restantes detentores da responsabilidade; só fecha quando todos a indicarem ou quem pede o retirar.

**E14-3. Horário dos profissionais.** — *Aprovada. Implementada na 0.253.0.*
*Proposta mínima, sem leitura nova:* quando o pedido tem dia e horas (o tempo do elemento de avaliação
ou um intervalo indicado por quem pede), quem recebe vê, só para si, se tem aula ou apoio nesse
intervalo — um aviso, nunca uma recusa. Ver o horário de um colega antes de pedir é uma leitura nova
entre profissionais e fica para decisão própria.

**E14-4. Calendário.** — *Aprovada com ajustamento (informação derivada, sem acontecimentos duplicados). Implementada na 0.253.0.*
*Proposta:* ao aceitar um pedido com data, quem assume pode criar um acontecimento pessoal no seu
calendário («Colaboração — {turma}»), por ato expresso; o cancelamento do compromisso ou a alteração do
prazo avisam que o acontecimento existe, sem o alterar sozinhos.

**E14-5. Concretização ligada ao que foi feito.** — *Aprovada. Implementada na 0.253.0.*
*Proposta:* «Concluir» pode referir uma sessão de apoio do próprio ou a data em que a intervenção
ocorreu; continua a não criar nada.

**E14-6. Lembretes de prazo.** — *Aprovada.*
Os prazos são hoje só etiqueta e pendência. *Proposta:* manter assim até existir um mecanismo
transversal de notificações (pergunta aberta em 1.7 de product-direction); nunca email com conteúdo.

**E14-7. Quem assumiu e deixou de acompanhar o aluno.** — *Aprovada. Implementada na 0.241.0.*
Hoje perde todas as ações e o pedido fica «aceite» até quem pede o retirar. *Proposta:* poder ainda
cancelar o compromisso, e só isso.

**E14-8. Adaptações para toda a turma.** — *Aprovada com ajustamento (não implementar; a arquitetura não os exclui).*
A sugestão no elemento de avaliação existe por aluno. *Proposta:* não criar pedidos «de turma»; o
pedido é sempre sobre um aluno.

**E14-9. Pedidos externos numa instituição** — *Adiada (2026-12-12).* (A um serviço de fora da escola): continua por decidir
(adenda de 2026-12-10 das decisões de Educação Especial, ponto 12).

## 2. E15 — Continuidade pedagógica e substituição

### 2.1 O que existe

| Orientação (secção 2) | Estado | Onde |
|---|---|---|
| A unidade é a turma; os dados da turma são da organização | Feito | [membership-lifecycle.md](membership-lifecycle.md), §12 do modelo de domínio |
| Autoria preservada; nada privado se transfere | Feito | Lembretes, caderno, sequências e atividades são do autor; a autoria nunca muda |
| Substituição definitiva | Feito (0.243.0) | Passagem de titularidade numa turma que tem professor, pelo responsável da organização; «Turmas a Reatribuir» para as que ficaram sem professor |
| Histórico dos profissionais envolvidos | Feito (0.240.0) | Histórico da responsabilidade pela turma: quem, com que papel, de quando a quando e porquê; não é regra de acesso |
| Início e fim da responsabilidade | Feito (0.243.0) | Registados quando acontecem; nas substituições, o fim previsto é uma pendência e o fim efetivo é o último dia de acesso |
| Substituição temporária | Feito (0.243.0) | Página «Substituições» do responsável da organização; o substituto identifica-se como «Substituto(a)» e o titular mantém o acesso. Fica por fazer o início numa data futura |
| Substituição iniciada sem o professor ausente | Feito (0.243.0) | Iniciada pelo responsável da organização, sem nenhum gesto do professor ausente |
| Regresso do titular | Feito (0.252.0) | Vista «Enquanto esteve ausente», derivada, durante a substituição e até 90 dias depois |
| Síntese de passagem de testemunho | Feito (0.244.0) | Relatório «Passagem de testemunho», sem IA, a partir do que está registado |
| Quatro categorias de informação | Parcial | Decididas por tipo de dado no acompanhamento (tabela de leitura); por atribuir aos dados da turma |
| Transmissão segura no modelo pessoal | Por fazer | A exportação é por professor e não por turma; o restauro noutra conta existe, sem autoria, mas não é uma transmissão por turma |
| Continuidade no acompanhamento individual | Feito (E13) | Painel «Continuidade», reatribuição com apoios «por agendar» (§10.19) |

### 2.2 Propostas e estado

**E15-1. Substituição temporária numa instituição — o modelo.** — *Aprovada com ajustamento. Implementada na 0.243.0.*
*Proposta:* o responsável da organização atribui um substituto a uma turma, com data de início e fim
previsto opcional. O substituto entra como **coprofessor** (lê e escreve o que é da turma); o titular
**mantém** o seu papel e o seu acesso — a ausência não lhe retira nada, e o regresso não precisa de
nenhum gesto. A substituição termina por ato expresso do responsável ou do substituto; o fim previsto
só gera uma pendência («substituição a terminar»), nunca remove o acesso sozinho. Tudo fica no
histórico da responsabilidade, com a razão «substituição». É o desenho mais pequeno coerente com as
regras de hoje: não cria papéis, e a política da turma não muda.

**E15-2. Substituição definitiva de uma turma que tem professor.** — *Aprovada com ajustamento. Implementada na 0.243.0.*
*Proposta:* o mesmo percurso, com «passar a titular»: o novo professor fica titular e o anterior
deixa a turma (ou fica observador durante um período de passagem, à escolha do responsável). Hoje só
é possível depois de o professor sair da organização.

**E15-3. Quem inicia e quem autoriza.** — *Aprovada.*
Está decidido que o responsável competente é o responsável da organização (4.6). *Proposta:* manter;
a delegação (por exemplo, a uma direção pedagógica) segue a proposta de delegação já descrita para os
acompanhamentos (§10.19), numa só decisão para as duas.

**E15-4. O que o substituto lê — as quatro categorias aplicadas à turma.** — *Aprovada com ajustamento; rascunhos de relatórios e planeamento decididos a 2026-12-12 (depois da 0.244.0).*
*Proposta:* (a) **necessária à continuidade**, lida por inteiro: alunos e inscrições, perfil de
avaliação, elementos e pontuações, classificações, aulas e sumários, assiduidade, horário, medidas e
estratégias, registos pedagógicos, caracterização, relatórios finalizados da turma; (b)
**partilhável por ato do autor**: sequências de aulas e planeamento futuro, caderno da turma,
comentários privados nos elementos — o autor escolhe o que entrega; (c) **privada**: lembretes
pessoais, rascunhos de relatórios, especificação de greve e motivos de ausência, outras atividades —
nunca passam; (d) **especialmente sensível**: o que é do acompanhamento individual segue as regras
do acompanhamento, e não as da turma.

**E15-5. Regresso do titular.** — *Aprovada.* *Implementado (0.252.0):* vista derivada na página da turma (entrada durante a substituição e até 90 dias depois) e linha de regresso para o titular na faixa da turma; ver product-direction §2.8 e domain-model §12.6.
*Proposta:* uma vista «Enquanto esteve ausente», derivada (sem dados novos): aulas e sumários,
elementos e classificações, registos e medidas criados ou alterados na turma entre duas datas, com a
autoria. O substituto perde o acesso quando a substituição termina; a sua autoria fica.

**E15-6. Síntese de passagem de testemunho.** — *Aprovada. Implementada na 0.244.0.*
*Proposta:* um documento da turma, no motor de relatórios existente, composto sem IA a partir do que
está registado — situação da turma, matéria lecionada, avaliação feita e por fazer, medidas em curso,
alunos a acompanhar, pendências — com um campo livre de quem passa a turma. Gerável por quem leciona
a turma; no modelo pessoal imprime-se ou exporta-se.

**E15-7. Transmissão entre contas pessoais.** — *Aprovada, por fases; a segunda fase está adiada.*
*Proposta por fases:* primeiro só documentação (a síntese de E15-6 e os documentos da turma);
depois, um pacote «turma» importável por outro professor, variante da exportação existente, que cria
a turma na conta de destino sem atribuir autoria a quem importa. A segunda fase depende de
enquadramento próprio para a passagem de dados de alunos entre duas contas pessoais.

**E15-8. Pormenores do histórico da responsabilidade** — *Decidida.* (0.240.0): mostrar só o último professor ou
todos desde a última atribuição; durante quanto tempo se mostra o nome de um antigo membro; se o
histórico deve sobreviver à eliminação definitiva da turma.

## 3. Ordem de execução proposta (substituída pelas prioridades de 2026-12-12)

1. **E14-2 e E14-7** — regras dos pedidos; pequenas, sem esquema novo.
2. **E15-1 a E15-3** — substituição temporária e definitiva numa instituição, sobre o histórico já
   existente e os papéis já existentes.
3. **E15-6** — síntese de passagem de testemunho; serve os dois modelos.
4. **E15-5** — «Enquanto esteve ausente».
5. **E14-1** — colaboração fora da área de Educação Especial e Inclusão; depende da decisão de plano.
6. **E14-3 a E14-5** — horário, calendário e concretização.
7. **E15-7** — transmissão entre contas pessoais.
