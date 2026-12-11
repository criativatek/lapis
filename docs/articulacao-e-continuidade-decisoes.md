# Articulação entre profissionais (E14) e continuidade pedagógica (E15) — ponto de situação e decisões a tomar

Levantamento de 2026-12-11, sobre a 0.240.0. Parte das orientações aprovadas em
[product-direction.md](product-direction.md) — secção 1.3 (articulação e colaboração) e secção 2
(continuidade pedagógica e substituição de docentes) — e do que a E13 já construiu
([domain-model.md](domain-model.md) §10.19, §10.22, §10.23). Não reabre decisões aprovadas nem repete
a análise da Educação Especial e Inclusão.

As propostas abaixo estão redigidas para poderem ser aprovadas, ajustadas ou recusadas uma a uma.
Nenhuma está implementada.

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
| Registo da concretização | Parcial | «Concluído», com nota e referência opcional a um acompanhamento; sem ligação a uma sessão ou a uma aula |
| Modelo pessoal: preparar comunicações externas e registar o seguimento | Feito | Pedido externo com texto preparado para copiar ou imprimir e seguimento marcado à mão |
| Articulação com o horário dos profissionais | Por fazer | — |
| Articulação com o calendário | Por fazer | — |
| Mecanismo transversal, não exclusivo da Educação Especial e Inclusão | Parcial | O modelo de dados e as regras são transversais (um pedido nasce de uma turma ou de um acompanhamento); o acesso está atrás da área «Educação Especial e Inclusão» |

### 1.2 Decisões a tomar

**E14-1. Onde vivem os pedidos fora da área «Educação Especial e Inclusão».**
Hoje só quem tem a área pede ou responde. *Proposta:* uma entrada própria «Colaboração» (ou dentro de
«Alunos»), com as mesmas páginas e regras, disponível a quem leciona turmas; a área de Educação
Especial e Inclusão continua a mostrá-los no seu contexto. Fica por decidir em que plano entra e se,
numa instituição, é de todos os membros. Sem esta decisão o mecanismo é transversal no desenho mas
não no acesso.

**E14-2. Indisponibilidade num pedido dirigido a uma responsabilidade.**
Hoje o primeiro a responder assume o pedido, e a sua indisponibilidade (ou o cancelamento do
compromisso) fecha-o para os outros. *Proposta:* a indisponibilidade de um deixa o pedido aberto aos
restantes detentores da responsabilidade; só fecha quando todos a indicarem ou quem pede o retirar.

**E14-3. Horário dos profissionais.**
*Proposta mínima, sem leitura nova:* quando o pedido tem dia e horas (o tempo do elemento de avaliação
ou um intervalo indicado por quem pede), quem recebe vê, só para si, se tem aula ou apoio nesse
intervalo — um aviso, nunca uma recusa. Ver o horário de um colega antes de pedir é uma leitura nova
entre profissionais e fica para decisão própria.

**E14-4. Calendário.**
*Proposta:* ao aceitar um pedido com data, quem assume pode criar um acontecimento pessoal no seu
calendário («Colaboração — {turma}»), por ato expresso; o cancelamento do compromisso ou a alteração do
prazo avisam que o acontecimento existe, sem o alterar sozinhos.

**E14-5. Concretização ligada ao que foi feito.**
*Proposta:* «Concluir» pode referir uma sessão de apoio do próprio ou a data em que a intervenção
ocorreu; continua a não criar nada.

**E14-6. Lembretes de prazo.**
Os prazos são hoje só etiqueta e pendência. *Proposta:* manter assim até existir um mecanismo
transversal de notificações (pergunta aberta em 1.7 de product-direction); nunca email com conteúdo.

**E14-7. Quem assumiu e deixou de acompanhar o aluno.**
Hoje perde todas as ações e o pedido fica «aceite» até quem pede o retirar. *Proposta:* poder ainda
cancelar o compromisso, e só isso.

**E14-8. Adaptações para toda a turma.**
A sugestão no elemento de avaliação existe por aluno. *Proposta:* não criar pedidos «de turma»; o
pedido é sempre sobre um aluno.

**E14-9. Pedidos externos numa instituição** (a um serviço de fora da escola): continua por decidir
(adenda de 2026-12-10 das decisões de Educação Especial, ponto 12).

## 2. E15 — Continuidade pedagógica e substituição

### 2.1 O que existe

| Orientação (secção 2) | Estado | Onde |
|---|---|---|
| A unidade é a turma; os dados da turma são da organização | Feito | [membership-lifecycle.md](membership-lifecycle.md), §12 do modelo de domínio |
| Autoria preservada; nada privado se transfere | Feito | Lembretes, caderno, sequências e atividades são do autor; a autoria nunca muda |
| Substituição definitiva | Parcial | Só para turmas que ficaram sem professor («Turmas a Reatribuir») |
| Histórico dos profissionais envolvidos | Feito (0.240.0) | Histórico da responsabilidade pela turma: quem, com que papel, de quando a quando e porquê; não é regra de acesso |
| Início e fim da responsabilidade | Parcial | Registados quando acontecem; não há fim previsto |
| Substituição temporária | Por fazer | Os papéis coprofessor e observador existem nas regras, mas nenhum percurso os atribui |
| Substituição iniciada sem o professor ausente | Por fazer | — |
| Regresso do titular | Por fazer | — |
| Síntese de passagem de testemunho | Parcial | Documentos da turma e «Preparar reunião» servem de consulta; não há síntese própria |
| Quatro categorias de informação | Parcial | Decididas por tipo de dado no acompanhamento (tabela de leitura); por atribuir aos dados da turma |
| Transmissão segura no modelo pessoal | Por fazer | A exportação é por professor e não por turma; o restauro noutra conta existe, sem autoria, mas não é uma transmissão por turma |
| Continuidade no acompanhamento individual | Feito (E13) | Painel «Continuidade», reatribuição com apoios «por agendar» (§10.19) |

### 2.2 Decisões a tomar

**E15-1. Substituição temporária numa instituição — o modelo.**
*Proposta:* o responsável da organização atribui um substituto a uma turma, com data de início e fim
previsto opcional. O substituto entra como **coprofessor** (lê e escreve o que é da turma); o titular
**mantém** o seu papel e o seu acesso — a ausência não lhe retira nada, e o regresso não precisa de
nenhum gesto. A substituição termina por ato expresso do responsável ou do substituto; o fim previsto
só gera uma pendência («substituição a terminar»), nunca remove o acesso sozinho. Tudo fica no
histórico da responsabilidade, com a razão «substituição». É o desenho mais pequeno coerente com as
regras de hoje: não cria papéis, e a política da turma não muda.

**E15-2. Substituição definitiva de uma turma que tem professor.**
*Proposta:* o mesmo percurso, com «passar a titular»: o novo professor fica titular e o anterior
deixa a turma (ou fica observador durante um período de passagem, à escolha do responsável). Hoje só
é possível depois de o professor sair da organização.

**E15-3. Quem inicia e quem autoriza.**
Está decidido que o responsável competente é o responsável da organização (4.6). *Proposta:* manter;
a delegação (por exemplo, a uma direção pedagógica) segue a proposta de delegação já descrita para os
acompanhamentos (§10.19), numa só decisão para as duas.

**E15-4. O que o substituto lê — as quatro categorias aplicadas à turma.**
*Proposta:* (a) **necessária à continuidade**, lida por inteiro: alunos e inscrições, perfil de
avaliação, elementos e pontuações, classificações, aulas e sumários, assiduidade, horário, medidas e
estratégias, registos pedagógicos, caracterização, relatórios finalizados da turma; (b)
**partilhável por ato do autor**: sequências de aulas e planeamento futuro, caderno da turma,
comentários privados nos elementos — o autor escolhe o que entrega; (c) **privada**: lembretes
pessoais, rascunhos de relatórios, especificação de greve e motivos de ausência, outras atividades —
nunca passam; (d) **especialmente sensível**: o que é do acompanhamento individual segue as regras
do acompanhamento, e não as da turma.

**E15-5. Regresso do titular.**
*Proposta:* uma vista «Enquanto esteve ausente», derivada (sem dados novos): aulas e sumários,
elementos e classificações, registos e medidas criados ou alterados na turma entre duas datas, com a
autoria. O substituto perde o acesso quando a substituição termina; a sua autoria fica.

**E15-6. Síntese de passagem de testemunho.**
*Proposta:* um documento da turma, no motor de relatórios existente, composto sem IA a partir do que
está registado — situação da turma, matéria lecionada, avaliação feita e por fazer, medidas em curso,
alunos a acompanhar, pendências — com um campo livre de quem passa a turma. Gerável por quem leciona
a turma; no modelo pessoal imprime-se ou exporta-se.

**E15-7. Transmissão entre contas pessoais.**
*Proposta por fases:* primeiro só documentação (a síntese de E15-6 e os documentos da turma);
depois, um pacote «turma» importável por outro professor, variante da exportação existente, que cria
a turma na conta de destino sem atribuir autoria a quem importa. A segunda fase depende de
enquadramento próprio para a passagem de dados de alunos entre duas contas pessoais.

**E15-8. Pormenores do histórico da responsabilidade** (0.240.0): mostrar só o último professor ou
todos desde a última atribuição; durante quanto tempo se mostra o nome de um antigo membro; se o
histórico deve sobreviver à eliminação definitiva da turma.

## 3. Ordem de execução proposta

1. **E14-2 e E14-7** — regras dos pedidos; pequenas, sem esquema novo.
2. **E15-1 a E15-3** — substituição temporária e definitiva numa instituição, sobre o histórico já
   existente e os papéis já existentes.
3. **E15-6** — síntese de passagem de testemunho; serve os dois modelos.
4. **E15-5** — «Enquanto esteve ausente».
5. **E14-1** — colaboração fora da área de Educação Especial e Inclusão; depende da decisão de plano.
6. **E14-3 a E14-5** — horário, calendário e concretização.
7. **E15-7** — transmissão entre contas pessoais.
