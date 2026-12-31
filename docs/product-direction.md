# Orientação estratégica do produto

Este documento regista as orientações estratégicas aprovadas pelo responsável do
produto e que condicionam as decisões de arquitetura seguintes. Não é uma
especificação: não descreve ecrãs, tabelas nem papéis. O «porquê» de cada decisão
técnica continua em [adr/](adr/); o estado do que está feito, em
[status.md](status.md).

Cada secção separa três coisas, e a separação é para manter:

| Marca | Significado |
|---|---|
| **Decidido** | Orientação aprovada. Vale como princípio para todas as decisões seguintes. |
| **Proposto** | Ideia funcional registada para não se perder. Não está especificada nem aprovada; não se implementa a partir deste texto. |
| **Por decidir** | Pergunta aberta que uma especificação futura terá de responder. |

---

## 0. Fase do produto — Decidido

O Lapispro ainda não entrou em fase de lançamento comercial. Está publicamente
acessível e tem alguns utilizadores reais, mas nunca foi alvo de promoção ou
divulgação comercial, deliberadamente: o objetivo é continuar a desenvolver,
validar e otimizar com tranquilidade, com um grupo relativamente restrito de
utilizadores. Consequências para as decisões seguintes:

1. Os números de adesão, utilização e retenção não são indicadores de desempenho comercial.
2. Pouca utilização de uma funcionalidade não é, por si só, argumento para a considerar dispensável nem para parar o seu desenvolvimento.
3. A ausência de procura comprovada não é ausência de necessidade.
4. Os indicadores de utilização servem para detetar dificuldades concretas de usabilidade, não para determinar as prioridades estratégicas nesta fase.
5. Os contributos qualitativos de professores e beta testers são particularmente relevantes.
6. A ausência de utilização institucional significativa não invalida as funcionalidades institucionais previstas.
7. Esta é uma fase de construção, maturação, validação e otimização, anterior ao lançamento comercial.

Não é desenvolvimento indiscriminado: continuam a valer a utilidade pedagógica,
a simplicidade, a coerência funcional, a produtividade dos professores e a
redução da burocracia.

---

## 1. Modelos pessoal e institucional, Educação Especial e inclusão

**Aprovado a 2026-12-02**, na sequência da reflexão funcional e estrutural sobre
o estado da aplicação (0.201.x).

### 1.1 Decisão estratégica — Decidido

> O Lapispro desenvolve em simultâneo os modelos pessoal e institucional,
> preparando antecipadamente a aplicação para a utilização por escolas e outras
> instituições de ensino.

A orientação inclui responder progressivamente ao trabalho dos docentes de
Educação Especial e das estruturas de apoio à aprendizagem e à inclusão,
nomeadamente a EMAEI.

Contexto que torna a decisão necessária: em produção só existem contas pessoais,
e o modelo de dados, as permissões e várias páginas já foram desenhados para
instituições. A decisão confirma que esse investimento é para manter e completar,
e não para simplificar em favor do modelo pessoal.

### 1.2 Princípios de evolução — Decidido

1. **Duas perspetivas complementares de trabalho:** uma centrada na turma e na
   docência curricular; outra centrada no aluno e no seu acompanhamento
   individual.
2. **O acompanhamento individual não exige estruturas artificiais.** Não deve ser
   preciso criar turmas, disciplinas ou perfis de avaliação só para acompanhar um
   aluno.
3. **A conta pessoal também serve a Educação Especial.** Um docente de Educação
   Especial beneficia do acompanhamento individual mesmo que a sua escola não
   tenha aderido ao Lapispro Institucional.
4. **O modelo institucional acrescenta colaboração:** articulação entre
   profissionais, gestão de equipas, partilha autorizada de informação,
   monitorização e documentação colaborativa.
5. **Quatro conceitos que não se confundem:**
   - contexto de utilização (pessoal ou institucional);
   - plano comercial e direitos funcionais;
   - funções profissionais, eventualmente acumuláveis;
   - permissões de acesso à informação.
6. **Profissionais associados a um aluno ou processo individual**,
   independentemente da atribuição de turmas.
7. **Autoria, titularidade, privacidade e partilha** são consideradas em todos os
   desenvolvimentos novos.
8. **Reutilizar e alargar os módulos existentes** sempre que possível, sem
   duplicar sistemas de medidas, registos, acompanhamento, horários e relatórios.
9. **Sem dependências rígidas de designações.** A arquitetura acomoda diferentes
   estruturas institucionais, designações e enquadramentos legais; não fica presa
   à designação «EMAEI» nem a documentos específicos.
10. **Enquadramento legal:** a evolução considera o Decreto-Lei n.º 54/2018, na
    redação aplicável, incluindo as alterações introduzidas pelo Decreto-Lei
    n.º 208/2026, de 3 de novembro, designadamente o Plano de Desenvolvimento
    Integral e os novos mecanismos de articulação e acompanhamento.
11. **Dados especialmente sensíveis:** a sua inclusão, a sua partilha e o seu
    tratamento por IA dependem de requisitos específicos de segurança, de
    privacidade e de validação jurídica.

### 1.3 Articulação pedagógica e colaboração institucional — Decidido

Orientação estrutural, aprovada na mesma data.

1. O modelo institucional prevê mecanismos de comunicação e colaboração entre
   docentes curriculares, professores de Educação Especial, professores de apoio,
   diretores de turma, equipas multidisciplinares e outros profissionais
   autorizados.
2. **As medidas educativas não são só documentação.** Podem originar necessidades
   concretas de articulação e de intervenção.
3. **Quatro coisas distintas**, que o desenho não funde:
   - notificação;
   - pedido de colaboração;
   - compromisso assumido;
   - concretização da intervenção.
4. **O mecanismo é transversal e reutilizável.** Não fica limitado à Educação
   Especial, à EMAEI nem à avaliação.
5. Prevê-se a articulação dos pedidos com o horário, o calendário, as medidas
   educativas, os processos de acompanhamento e os mecanismos de notificação.
6. **A colaboração tem três modalidades** (decisão de 2026-12-12, que substitui a
   redação inicial deste ponto — «no modelo pessoal, sem comunicação direta entre
   contas»):
   - **individual** — organizar as necessidades de articulação, preparar
     comunicações externas e registar o respetivo seguimento, à mão;
   - **entre profissionais com contas pessoais** — envio direto de pedidos,
     respostas e compromissos entre duas pessoas, sem adesão da escola. O
     **desenho está aprovado** (2026-12-12, com ajustamentos), implementado
     desde a 0.254.0 (8.8) e com as condições de ativação **cumpridas** na
     0.259.0. **Ativação global decidida a 2026-12-13** — a ativação faseada por
     concessões foi revogada: abre a todas as contas pessoais com as capacidades
     dos planos (Base recebe, responde e propõe alternativas; Pro convida e
     inicia), destinada a profissionais legitimados a intervir no percurso
     educativo dos alunos, **sem exigir conta institucional da escola**. Cada
     profissional responde pelos dados que comunica, nos termos das regras e
     instruções da sua organização escolar;
   - **institucional** — equipas, responsabilidades e processos partilhados.

   Em qualquer das três, **colaborar não dá acesso automático a turmas, fichas ou
   processos do outro profissional**.
7. A partilha respeita a autoria, as responsabilidades profissionais, as
   permissões e o princípio da minimização dos dados.

**Entrada própria e orientação comercial — Decidido (2026-12-12).** A colaboração
tem uma entrada autónoma, «Colaboração», independente da área «Educação Especial
e Inclusão»; os pontos de entrada contextualizados mantêm-se. Não há plano novo, e
a distribuição fina pelos planos é revisível:

| Plano | O que a colaboração permite |
|---|---|
| Base | Receber e responder a pedidos, acompanhar compromissos e gerir as relações de colaboração. |
| Pro | O anterior, e iniciar pedidos diretos a outros profissionais. |
| Institucional | O anterior, e a gestão organizacional, a partilha de processos e a continuidade pedagógica. |

As decisões ponto a ponto estão em
[articulacao-e-continuidade-decisoes.md](articulacao-e-continuidade-decisoes.md). A entrada «Colaboração» e as
duas capacidades existem desde a 0.242.0 (8.8); o desenho da colaboração direta entre contas pessoais —
**aprovado a 2026-12-12** — e as condições para a ativar estão em
[colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md). Os ajustamentos da aprovação:
identificação do aluno mínima e editável, sem obrigar a associar o pedido a um aluno; avisos por email sem
conteúdo pedagógico nem dados de alunos; uma conta Base pode propor alternativas; num contexto institucional
prefere-se o mecanismo institucional, sem impedir a colaboração pessoal legítima; limites e validade dos
convites definidos na especificação. Os pedidos externos numa instituição (E14-9) ficam adiados. A articulação com o horário e o
calendário (ponto 5) aplica-se com as decisões E14-3 a E14-5 (8.8): o aviso do horário só para quem recebe, os
compromissos no calendário como informação derivada e a concretização ligada à data e à sessão de apoio.

### 1.4 O que esta orientação não é — Decidido

Não se pretende, nesta fase:

- implementar um módulo de Educação Especial;
- reformular integralmente o modelo de dados;
- criar papéis ou permissões sem especificação funcional;
- alterar os planos comerciais;
- iniciar uma auditoria geral da arquitetura;
- interromper as correções e melhorias em curso;
- criar antecipadamente estruturas técnicas cuja necessidade concreta ainda não
  esteja definida.

Pretende-se que as próximas decisões de arquitetura a tenham em conta e evitem
opções que dificultem desnecessariamente estas capacidades.

### 1.5 Como aplicar numa decisão de arquitetura

Perguntas a ter presentes numa especificação ou num ADR novo. São uma
orientação, proporcional à natureza de cada desenvolvimento, e não uma etapa
obrigatória: servem para manter a coerência estrutural sem atrasar a evolução da
aplicação. Uma correção ou uma melhoria que não toque em dados novos, acessos ou
partilha não precisa de as percorrer; uma funcionalidade que crie dados sobre
alunos ou os mostre a outras pessoas deve fazê-lo. «Não se aplica» é uma
resposta válida.

- O dado novo tem **autor e titular**? Quem o lê e quem o altera, numa conta
  pessoal e numa instituição?
- A funcionalidade pressupõe que **todo o trabalho passa por uma turma**? Se um
  dia tiver de servir um aluno acompanhado fora de uma turma do profissional,
  o que teria de mudar?
- O acesso é decidido por **permissão sobre a informação**, ou está a ser
  inferido do plano, do contexto ou de uma função?
- Usa **designações fixas** («EMAEI», nome de um documento legal) onde devia usar
  um conceito configurável ou versionado?
- **Duplica** um módulo existente (medidas, registos, acompanhamento, horário,
  relatórios) em vez de o alargar?
- Introduz **dados sensíveis** novos, a sua partilha ou o seu envio à IA? Se sim,
  a validação jurídica e os requisitos de segurança vêm antes.

### 1.6 Ideias funcionais registadas — Proposto

Nenhuma está especificada nem aprovada.

- **Sugestão de pedido de colaboração a partir de uma medida.** Exemplo dado na
  orientação: quando um professor agenda um elemento de avaliação para uma turma
  que inclui um aluno com a adaptação «Leitura de prova», a aplicação pode
  sugerir um pedido de colaboração ao profissional responsável. Este confirma a
  disponibilidade, indica indisponibilidade ou propõe uma alternativa, e o
  professor que pediu é informado da resposta.
  *Nota (0.239.0):* a sugestão a partir do elemento de avaliação passou a
  existir — no aviso de adaptações do elemento, por aluno, para quem pode pedir
  com a turma como contexto (8.8; modelo de domínio §10.23). É uma sugestão: a
  aplicação da adaptação nunca fica condicionada à aceitação de um pedido.
- **Processo individual do aluno** como unidade de trabalho do acompanhamento,
  com profissionais associados.
- **Suporte ao Plano de Desenvolvimento Integral** e aos mecanismos de
  articulação previstos na redação atual do regime.
- **Equivalente pessoal da colaboração:** lista de necessidades de articulação,
  texto de comunicação para copiar e enviar por fora, e registo do seguimento —
  no espírito do que já existe para a mensagem do Inovar nos Registos.
  *Nota (2026-12-12):* é a modalidade **individual** de 1.3, ponto 6, e existe
  desde a 0.238.0 (pedido externo preparado, com seguimento manual). A
  colaboração direta entre contas pessoais deixou de estar excluída: o desenho
  está aprovado (2026-12-12), sem estar implementada.

### 1.7 Perguntas em aberto — Por decidir

- **Onde vive o acompanhamento individual numa conta pessoal** de um docente de
  Educação Especial: os alunos que acompanha não são, em regra, de turmas suas.
  Hoje um aluno existe na organização e chega-se a ele por uma inscrição numa
  turma.
- **Funções profissionais:** que funções existem, como se acumulam e como se
  relacionam com os papéis atuais (responsável ou membro na organização;
  titular, coprofessor ou observador na turma).
- **Associação de um profissional a um aluno:** quem a cria, quem a autoriza,
  quando termina, e o que dá a ver.
- **O mesmo aluno em contas pessoais diferentes** (o professor curricular e o de
  Educação Especial, sem instituição): são registos independentes. Desde
  2026-12-12 a comunicação direta entre contas pessoais está prevista (1.3,
  ponto 6); continua por definir como se identifica o aluno entre as duas contas
  sem duplicar dados pessoais indevidamente e sem abrir as fichas de uma à outra.
- **Planos:** que parte do acompanhamento individual é Base, Pro ou
  Institucional. Para a colaboração, a orientação comercial está decidida (1.3);
  o acompanhamento individual continua fora dos planos.
- **Notificações:** não existe hoje um mecanismo transversal; existe o sino do
  Suporte e os alertas do Painel. Reutilizar, alargar ou criar.
- **Categorias especiais de dados:** que dados de saúde ou equiparados entrariam,
  com que fundamento, e se alguma vez saem para a IA. Liga-se aos pontos por
  validar em [legal.md](legal.md) (dados de menores, categorias especiais em
  texto livre, repartição responsável/subcontratante).

As decisões a tomar sobre a articulação entre profissionais estão redigidas em
[articulacao-e-continuidade-decisoes.md](articulacao-e-continuidade-decisoes.md).

### 1.8 Ligações ao que já existe

Pontos de partida conhecidos; nenhum foi reavaliado para este registo.

| Tema | Onde está hoje | Relevância |
|---|---|---|
| Medidas educativas e enquadramento legal versionado | [legal-frameworks.md](legal-frameworks.md) | Já separa o conceito pedagógico do enquadramento legal, por jurisdição e período de vigência. É o sítio natural para uma redação nova do regime. |
| Contas pessoais e institucionais | [membership-lifecycle.md](membership-lifecycle.md), [adr/0002-container-resolved-tenancy.md](adr/0002-container-resolved-tenancy.md) | Isolamento por organização; a pertença não tem papéis. |
| Planos e direitos funcionais | [adr/0008-plan-versions.md](adr/0008-plan-versions.md), [adr/0015-temporary-capability-grants.md](adr/0015-temporary-capability-grants.md) | A visibilidade decide-se por módulos, nunca pelo nome do plano: já é a separação pedida no princípio 5. |
| Autoria e titularidade | Issue #76 (notas privadas das aulas sem titular; resolvida na 0.203.0 com lembretes pessoais por professor); [adr/0018-rectification-of-published-classifications.md](adr/0018-rectification-of-published-classifications.md) | A #76 foi o primeiro caso em que o princípio 7 obrigou a decidir um modelo de titularidade. |
| Acompanhamento e registos | Registos, casos de acompanhamento, mensagem para o Inovar | Precedente de «preparar uma comunicação externa e registar o seguimento» numa conta pessoal. |
| Horário e «Outras atividades» | Apoios, direção de turma, reuniões como blocos do horário | Onde hoje cabe o tempo de um apoio; privadas do professor. |
| IA | [adr/0006-ai-rewrites-text-it-is-never-the-source.md](adr/0006-ai-rewrites-text-it-is-never-the-source.md), [ai-core-contract.md](ai-core-contract.md) | A IA reescreve texto e nunca é fonte; comentários e notas privadas já ficam fora. |

### 1.9 Reserva sobre o enquadramento legal

O Decreto-Lei n.º 208/2026, de 3 de novembro, está publicado no Diário da
República:
<https://diariodarepublica.pt/dr/detalhe/decreto-lei/208-2026-1190370815>.
Produz efeitos a partir de 1 de janeiro de 2027. A publicação e a data de
produção de efeitos foram confirmadas pelo responsável do produto a 2 de
dezembro de 2026.

**As implicações funcionais e jurídicas concretas do diploma não foram
analisadas para este registo**, incluindo as do Plano de Desenvolvimento
Integral e dos mecanismos de articulação e acompanhamento, e nada dele está
codificado: o catálogo em vigor na aplicação é o do Decreto-Lei n.º 54/2018
descrito em [legal-frameworks.md](legal-frameworks.md). Essa análise faz-se
aquando da especificação das funcionalidades que dele dependam: ler o texto
publicado, confirmar o regime transitório, e registar a nova redação no catálogo
de enquadramentos — onde uma versão ainda não vigente nunca é aplicada.

---

## 2. Continuidade pedagógica e substituição de docentes

**Aprovado a 2026-12-02.** Complementa a secção 1: é um caso concreto dos
princípios de titularidade, autoria e partilha, e aplica-se aos dois modelos.

### 2.1 Orientação — Decidido

1. O Lapispro prevê mecanismos de continuidade pedagógica em situações de
   substituição temporária ou definitiva de professores.
2. **A unidade é a turma.** A informação necessária à continuidade é
   disponibilizada por turma, porque um professor pode ser substituído por
   profissionais diferentes nas várias turmas que leciona.
3. **No modelo institucional**, uma turma pode ser atribuída a outro professor,
   temporária ou definitivamente, dando-lhe acesso autorizado à informação
   pedagógica existente, sem duplicar dados e preservando o histórico e a
   autoria dos registos.
4. **O regresso do titular está previsto:** quem volta consegue conhecer e
   continuar o trabalho feito durante a sua ausência.
5. **A substituição institucional não depende só do professor ausente.** Tem de
   poder ser iniciada sem a sua intervenção.
6. **Quatro categorias de informação**, distinguidas claramente:
   - a informação pedagógica necessária à continuidade do ensino;
   - a informação pedagógica suscetível de partilha;
   - a informação privada de cada profissional;
   - a informação especialmente sensível ou sujeita a restrições específicas de
     acesso.
7. **A substituição não altera a autoria** dos registos já produzidos **nem dá
   acesso automático às notas privadas** de quem foi substituído.
8. **Responsabilidade pedagógica delimitada no tempo.** A evolução prevê
   atribuições de responsabilidade pedagógica com início e fim, preservando o
   histórico dos profissionais envolvidos. É o que permitirá substituições
   temporárias e definitivas, o regresso do professor titular e outras situações
   de alteração ou partilha de responsabilidades pedagógicas. O respetivo modelo
   de dados não é definido nem implementado agora.
9. **A issue #76 resolve-se independentemente da substituição.** A titularidade
   das notas privadas das aulas não espera pela futura funcionalidade. A solução
   respeita a autoria e a privacidade da informação e não compromete a
   continuidade pedagógica.
10. Esta orientação é considerada nas decisões futuras sobre titularidade dos
    dados, permissões, gestão de turmas, restauro e colaboração institucional.

### 2.2 O que esta orientação não é — Decidido

Não se pretende implementar já esta funcionalidade, criar estruturas técnicas
novas nem iniciar uma auditoria geral. Pretende-se que as decisões de
arquitetura atuais não comprometam esta evolução.

### 2.3 A estudar — Proposto

Nenhuma destas ideias está especificada nem aprovada.

- **Transmissão no modelo pessoal.** Preparar e transmitir, de forma segura e
  autorizada, a informação pedagógica de uma turma específica: documentação para
  consulta e, quando viável, dados que o outro professor possa importar.
- **Âmbito possível da informação transmitida:** caracterização da turma,
  alunos, perfis de avaliação, elementos de avaliação, resultados, sumários,
  planeamento, estratégias e medidas educativas, registos pedagógicos e
  atividades futuras.
- **Preparação da transição pedagógica:** uma síntese da situação da turma, do
  trabalho realizado, das atividades pendentes e do que é relevante para quem
  assume funções.

### 2.4 Perguntas em aberto — Por decidir

- **Em que categoria cai cada tipo de dado existente.** *Respondido para os
  dados da turma (2.7):* a classificação está em
  [domain-model.md §12.5](domain-model.md). Os dois pontos lá assinalados foram
  *decididos a 2026-12-12*: os rascunhos de relatórios de outros autores são
  privados (implementado na 0.245.0) e as sequências de aulas ficam pessoais — o
  planeamento já aplicado às aulas da turma chega ao substituto.
- **Substituição temporária:** *respondido (2.7).* O substituto tem as
  permissões de quem leciona sem ser titular, o titular mantém a titularidade e
  o acesso, e a substituição termina por ato expresso ou no fim efetivo marcado.
- **Quem inicia e quem autoriza** uma substituição numa instituição:
  *respondido (2.7)* — o responsável da organização. A delegação continua por
  decidir (4.6).
- **Regresso do titular:** o que lhe é mostrado do período de ausência. O
  substituto não mantém acesso depois do fim (2.7).
- **Transmissão entre contas pessoais:** a exportação pessoal é por professor e
  não por turma, e o restauro é aditivo, existe em todos os planos e não atribui
  autoria a quem importa. Uma transmissão por turma é um pacote novo, uma variante da
  exportação existente, ou só documentação? *Decidido por fases:* só documentação
  desde a 0.244.0 (2.8); o pacote «turma» entre contas está **adiado**
  (2026-12-12).
- **Fundamento para transmitir dados de alunos** de uma conta pessoal para outra,
  sem instituição que o enquadre. Requer validação jurídica.
- **Planeamento e atividades futuras:** as sequências de aulas não viajam hoje
  na exportação pessoal. *Decidido (2026-12-12):* as sequências ficam pessoais;
  não se desenvolve, por agora, a sua partilha.

As decisões a tomar sobre a continuidade pedagógica e a substituição estão
redigidas em
[articulacao-e-continuidade-decisoes.md](articulacao-e-continuidade-decisoes.md).

### 2.5 Ligações ao que já existe

Pontos de partida conhecidos; nenhum foi reavaliado para este registo.

| Tema | Onde está hoje | Relevância |
|---|---|---|
| Reatribuição de turmas | [membership-lifecycle.md](membership-lifecycle.md) («Class reassignment»), página «Turmas a Reatribuir» | Já existe para turmas que ficaram sem professor quando um membro sai ou é removido. É um estado derivado, definitivo, e não cobre a ausência temporária nem o regresso. Desde a 0.240.0 (aplicação pontual de 2.6), a ligação removida deixa um período terminado no histórico da responsabilidade pela turma, e a página diz ao responsável quem lecionava a turma e até quando. |
| Papéis na turma | Titular, coprofessor, observador | São a base do acesso de um substituto (o de quem leciona sem ser titular) e de quem fica em passagem de testemunho (só consulta) — ver 2.7. |
| Lembretes pessoais das aulas (antes «Notas privadas») | Issue #76, resolvida na 0.203.0; [domain-model.md §10.6](domain-model.md) | Cada professor tem os seus, e só ele os lê; a reatribuição da turma não os transfere. Resolvido independentemente da substituição (ponto 9 de 2.1): um substituto não recebe os lembretes do titular. |
| Dados reservados ao autor | Caderno da turma, lembretes pessoais das aulas, sessões das «Outras atividades», sequências, causa de uma aula não realizada | São do autor e não passam ao substituto (2.7; [domain-model.md §12.5](domain-model.md)). |
| Exportação e restauro pessoais | [backup-schema.md](backup-schema.md), [data-import.md](data-import.md) | O mecanismo mais próximo de uma transmissão entre contas; lacunas conhecidas nas issues #61 e #66. |
| Partilha de configuração | «Partilhar / Importar configuração» (Pro) | Precedente de um pacote transmitido entre contas, limitado a configuração e sem dados de alunos. |
| Documentos da turma | [reports-class-documents.md](reports-class-documents.md), «Preparar reunião» | Material de consulta já gerável por turma; ponto de partida para a síntese de transição. |
| Autoria no restauro | [adr/0018-rectification-of-published-classifications.md](adr/0018-rectification-of-published-classifications.md) | Regra já assumida: a autoria nunca passa para quem importa. |

### 2.6 Aplicação pontual (0.240.0): histórico da responsabilidade pela turma — Implementado

Sem responder às questões de 2.4, que continuam por decidir, foi aplicada a parte
do ponto 8 de 2.1 que não depende delas: **preservar o histórico dos profissionais
envolvidos**.

- **O que existe.** Um registo por período em que uma pessoa esteve ligada a uma
  turma: o papel, o início, o fim, a razão de cada um (lista fechada) e quem
  praticou o ato, quando se sabe. Escreve-se sozinho em todos os caminhos que
  ligam ou desligam um professor de uma turma — criar a turma, reatribuí-la,
  restaurar uma cópia, sair da organização e ser removido dela. As ligações que
  já existiam ficaram com um período em vigor, a contar da data da ligação. Ver
  [domain-model.md §2.2](domain-model.md) e
  [membership-lifecycle.md](membership-lifecycle.md).
- **É registo, não regra de acesso.** Quem leciona hoje, e tudo o que isso
  permite, continua a decidir-se como antes. Um período terminado não dá acesso
  a nada.
- **Uma só leitura.** Em «Turmas a Reatribuir», o responsável da organização vê,
  por turma, quem a lecionou por último e até que dia. Só o nome e a data; quando
  a pessoa já não é identificável, a página não a nomeia.
- **O que não viaja.** O histórico é da organização e não entra na exportação
  pessoal; uma turma restaurada começa um período novo.

Continuam por decidir, e sem implementação: a substituição temporária e o papel do
substituto; atribuições com fim previsto; o regresso do titular e o que lhe é
mostrado do período de ausência; quem inicia e quem autoriza uma substituição; a
transmissão de uma turma entre contas pessoais; e o que cada uma das quatro
categorias de informação de 2.1 permite a quem teve, ou vai ter, a
responsabilidade por uma turma. O histórico anterior a esta aplicação não foi
reconstruído. As propostas correspondentes, redigidas para decisão, estão em
[articulacao-e-continuidade-decisoes.md](articulacao-e-continuidade-decisoes.md)
(E15-1 a E15-8).

### 2.7 Aplicação: substituição de docentes numa instituição — Implementado

Aplica as decisões de 2026-12-12 sobre a substituição temporária e definitiva
(pontos 1 a 5, 7 e 8 de 2.1), só no modelo institucional.

- **Quem.** O responsável da organização inicia, altera e termina, numa página
  própria («Substituições», junto da Equipa). Não depende do professor ausente.
  Gerir quem leciona uma turma não a abre a quem gere: a página mostra a turma,
  a disciplina, o ano, quem lhe está ligado, com que papel e as datas — nunca o
  que a turma contém.
- **Substituição temporária.** O substituto passa a lecionar a turma, com as
  permissões que já existiam para quem a leciona sem ser titular; não foram
  criadas permissões nem papéis. **O titular mantém a titularidade e o acesso.**
  O substituto é distinto de um coprofessor: aparece como «Substituto(a)» a quem
  leciona a turma e ao responsável, e lê, no topo da turma, quem substitui e até
  quando.
- **Fim previsto e fim efetivo.** O fim previsto é informação: gera uma pendência
  para o responsável e nunca retira acesso. O fim efetivo é o **último dia de
  acesso**, inclusivo, no dia civil da organização, e pode marcar-se com
  antecedência; no dia seguinte o acesso cessa, **mesmo que nenhuma tarefa
  agendada corra**. O responsável pode terminar de imediato, e o próprio
  substituto pode sair.
- **Substituição definitiva.** Numa turma que tem professor, o responsável passa
  a titularidade a outro membro. O anterior titular sai da turma ou fica com
  **acesso só de consulta, delimitado**, para a passagem de testemunho: nasce
  com o último dia marcado, o responsável pode prorrogá-lo ou terminá-lo, e
  cessa pela mesma garantia. «Turmas a reatribuir» continua a ser o caminho das
  turmas sem professor.
- **Autoria e privacidade.** A substituição não altera a autoria de nada. O
  substituto lê e escreve o que é da turma; o que é pessoal de cada professor
  (lembretes das aulas, caderno da turma, sequências, outras atividades, a causa
  de uma aula não realizada) não passa. A classificação por tipo de dado está em
  [domain-model.md §12.5](domain-model.md).
- **Histórico.** Tudo fica no histórico da responsabilidade pela turma (2.6), com
  razões próprias, e o responsável lê-o completo, por ordem, enquanto a turma
  existir; uma conta encerrada e anonimizada aparece sem nome. A auditoria guarda
  só identificadores e datas.

Ver [membership-lifecycle.md](membership-lifecycle.md) («Substituições») e
[domain-model.md §2.2](domain-model.md).

Continuam por decidir ou por implementar: a substituição com início numa data
futura (hoje começa no próprio dia); a delegação da competência do responsável; e a
transmissão de uma turma entre contas pessoais (adiada a 2026-12-12). O regresso do
titular e a vista do período de ausência estão em 2.8 (E15-5). O **planeamento
pedagógico da turma** ficou decidido a 2026-12-12:
o que já está aplicado às aulas da turma chega ao substituto, e as sequências de
aulas — modelos por disciplina e ano, sem ligação a uma turma — continuam
pessoais ([domain-model.md §12.5](domain-model.md)).

### 2.8 Aplicação: síntese de passagem de testemunho (E15-6) e primeira fase de E15-7 — Implementado

Das decisões de 2026-12-12 sobre a continuidade
([articulacao-e-continuidade-decisoes.md](articulacao-e-continuidade-decisoes.md)), foi aplicada a **E15-6** e,
com ela, a **primeira fase de E15-7**.

- **O que existe.** Em Relatórios, um tipo novo — «Passagem de testemunho» —: um documento da turma para quem a
  vai assumir, ou para o titular deixar preparado antes de uma ausência. Diz a situação da turma, a matéria
  lecionada (aulas e últimos sumários), a avaliação feita e por fazer, as medidas em curso, os alunos a
  acompanhar e as pendências, num intervalo de datas, e fecha com uma nota livre de quem passa a turma. É
  composto sem inteligência artificial, só a partir do que está registado e pelos leitores que os outros
  ecrãs já usam; revê-se, finaliza-se, imprime-se e exporta-se em PDF e Word como qualquer relatório. Ver
  [reports-class-documents.md](reports-class-documents.md) e [domain-model.md §10.8](domain-model.md).
- **Sem mecanismo novo de acesso.** Prepara-a quem leciona a turma sem ser observador; lê-a quem leciona a
  turma — e é por isso que chega a quem passa a lecioná-la numa substituição. Editar e finalizar é só do autor.
- **As quatro categorias de 2.1, aplicadas.** Entra o que é necessário à continuidade e é da turma. Não entram
  os dados reservados ao autor (lembretes pessoais, caderno da turma, comentários privados, sequências e planos
  de aula), os motivos de ausência e as causas de aulas não realizadas, nem nada do acompanhamento individual
  de um aluno. Os nomes dos alunos só entram se o autor o escolher.
- **Modelo pessoal (primeira fase de E15-7): só documentação.** Numa conta pessoal o documento imprime-se ou
  exporta-se e entrega-se por fora da aplicação. Nenhum dado é transmitido entre contas.

Continuam sem implementação: a segunda fase de E15-7 (um pacote «turma» importável por outro professor),
**adiada** a 2026-12-12; e a opção de incluir no documento uma tabela de resultados por aluno.

**Aplicação — Implementado: «Enquanto esteve ausente» (E15-5).** O titular que regressa de uma substituição
temporária — ou que quer ver, enquanto ela decorre, o que está a ser feito — conhece o trabalho registado na sua
ausência, sem nenhum gesto de regresso: nunca perdeu o acesso (E15-1).

- **Vista derivada, sem dados novos.** Na página da turma, uma entrada discreta — «Enquanto esteve ausente» para o
  titular, «Trabalho de outros professores» para o substituto e os coprofessores — abre o que **outras pessoas**
  criaram ou alteraram na turma num intervalo: por omissão, o da última substituição temporária (do início ao fim
  efetivo, ou até hoje se ainda decorre); escolhe-se outra substituição da turma ou um intervalo livre. Aulas e
  sumários (data, número da lição, estado, quem registou o sumário, o estado da aula e a assiduidade), elementos
  de avaliação (criados, alterados, alunos classificados, correção concluída, anulados), classificações de
  período (confirmadas, alteradas, retificadas, publicadas), momentos de avaliação consolidados, registos
  pedagógicos (contados por tipo), estratégias e medidas da turma criadas ou revistas, relatórios da turma
  finalizados e alterações à caracterização — sempre com a autoria.
- **Só o que quem lê já lê.** Abre-a quem leciona a turma sem ser observador. Nunca aparecem lembretes pessoais,
  o caderno da turma, comentários privados, sequências, outras atividades, a causa de uma aula não realizada ou o
  motivo de uma ausência (a aula diz-se «Não realizada»), rascunhos de relatórios de outros autores, nem nada do
  acompanhamento individual de um aluno.
- **Quando aparece.** A entrada só existe com uma substituição temporária a decorrer ou terminada há no máximo
  **90 dias**. Quando a substituição termina, o titular lê na faixa da turma uma linha — «Durante a substituição
  de … a … (…), foram registadas N aulas por outros professores.» — com «Ver o que foi feito» e «Dispensar»; a
  dispensa fica guardada no próprio dispositivo, por pessoa e por substituição. Sem entrada de menu, sem
  notificações nem emails. Numa conta pessoal não há substituições e nada aparece.

Ver [domain-model.md §12.6](domain-model.md) e [membership-lifecycle.md](membership-lifecycle.md)
(«Substituições»).

---

## 3. Consolidação histórica da avaliação

**Aprovado a 2026-12-03.** Aplica-se aos dois modelos. Parte do que a aplicação
já faz — fotografias do cálculo, avaliações intercalares, Pautas guardadas,
versões de perfis e retificação de classificações — e orienta a sua evolução
para um histórico coerente da avaliação.

### 3.1 Decisão estratégica — Decidido

> O Lapispro permite a coexistência de duas perspetivas: a avaliação dinâmica,
> que reflete os dados e os resultados atuais, e a avaliação histórica, que
> preserva a situação da avaliação num determinado momento, independentemente
> das alterações posteriores.

Contexto que torna a decisão necessária: hoje um período já decorrido é
recalculado cada vez que se abre e reflete as correções feitas depois; só uma
classificação confirmada, uma fotografia guardada ou um relatório finalizado
fixam o passado ([domain-model.md §6.8](domain-model.md)). A decisão confirma
que as duas leituras são para existir lado a lado e que nenhuma substitui a
outra.

### 3.2 Momentos de consolidação — Decidido

1. **Momentos formais de consolidação:**
   - avaliações intercalares;
   - finais de período;
   - finais de semestre;
   - final do ano letivo.
2. **A aplicação identifica e sugere automaticamente os momentos formais**,
   respeitando a organização do calendário escolar.
3. **A consolidação depende da confirmação do professor.** A aplicação sugere;
   não consolida sozinha.
4. **O professor pode criar momentos personalizados**, além dos formais.
5. **Sem operações em duplicado.** Sempre que uma confirmação já feita num fluxo
   existente — por exemplo, numa avaliação intercalar — seja suficiente para
   consolidar a informação, não se exige uma segunda operação.

### 3.3 Perspetivas da avaliação preservadas — Decidido

Cada momento preserva duas leituras:

1. **A avaliação acumulada** desde o início do ano letivo até ao momento de
   referência, respeitando o perfil de avaliação e as regras aplicáveis.
2. **A avaliação circunscrita** ao período ou ao intervalo temporal considerado.

A avaliação circunscrita é também um instrumento de acompanhamento pedagógico:
não implica necessariamente uma proposta de classificação oficial.

### 3.4 Retificação e encerramento — Decidido

1. **Um momento histórico pode ser retificado, mediante indicação do motivo.**
2. **Preservam-se a versão original e as versões retificadas**, com
   identificação clara da versão válida.
3. **Os resultados históricos não são recalculados nem substituídos
   silenciosamente** em consequência de alterações posteriores.
4. **Consolidação histórica e encerramento formal da avaliação são coisas
   distintas.**
5. **A consolidação não impede, por si só, o professor de continuar a
   trabalhar.**

### 3.5 Integração transversal — Decidido

O histórico da avaliação **não é um novo módulo autónomo no menu principal**.
Enriquece progressivamente as funcionalidades existentes, nomeadamente:

- Pautas;
- avaliações intercalares;
- análise de resultados;
- ficha do aluno;
- relatórios;
- acompanhamento pedagógico;
- estratégias e medidas;
- Educação Especial e inclusão (secção 1);
- continuidade pedagógica e substituição de docentes (secção 2).

As integrações futuras respeitam as regras de autoria, acesso e partilha da
informação (princípio 7 de 1.2; categorias de informação de 2.1).

### 3.6 O que esta orientação não é — Decidido

Não se pretende, nesta fase, implementar funcionalidades, criar migrations,
alterar o modelo de dados nem iniciar uma auditoria geral. As orientações de 3.7
não são uma decisão antecipada sobre tabelas novas nem sobre mecanismos
específicos de armazenamento.

### 3.7 Orientações estruturais — Proposto

Orientações para a futura especificação. Indicam o que privilegiar; não fixam
uma solução técnica.

- **Reutilizar o motor de cálculo existente.**
- **Aproveitar o que já fixa o passado:** fotografias de cálculo, avaliações
  intercalares, Pautas guardadas, versões de perfis e mecanismos de retificação
  já implementados.
- **Sem fontes históricas redundantes ou contraditórias.** Um mesmo momento não
  deve poder ser lido de dois sítios com resultados diferentes.
- **Preservar a fundamentação dos resultados históricos:** o que entrou no
  cálculo e com que regras, e não só o valor final.
- **Identificar as alterações de critérios, ponderações ou perfis** que
  condicionem a comparação entre momentos.
- **Compatibilidade futura com exportação e restauro.**
- **Simplicidade dos fluxos de trabalho.**

### 3.8 Questões para futura especificação — Por decidir

Matérias a aprofundar durante a preparação da implementação.

- **Conteúdo de cada fotografia histórica:** que informação concreta é
  necessária.
- **Intervalos da avaliação circunscrita:** como se definem.
- **Articulação com os mecanismos históricos existentes** (3.9).
- **Comparação da evolução** individual e coletiva.
- **Alterações de perfis de avaliação:** como se tratam.
- **Apresentação dos momentos e das respetivas versões.**
- **Permissões de consulta e de retificação.**
- **Exportação e restauro** da informação histórica.

### 3.9 Ligações ao que já existe

Pontos de partida conhecidos; nenhum foi reavaliado para este registo.

| Tema | Onde está hoje | Relevância |
|---|---|---|
| O que é persistido e o que é calculado | [domain-model.md §6.8](domain-model.md) | Descreve o ponto de partida: os resultados de um período são calculados sempre que são pedidos e refletem correções posteriores. |
| Momentos e fotografias | [domain-model.md §6.5](domain-model.md) | Cada unidade temporal já tem um momento intercalar, lido só da fotografia guardada, e um momento final, lido do estado de hoje. Uma fotografia nunca é recalculada. |
| As duas leituras do ano | [domain-model.md §6.4](domain-model.md), [adr/0004-pedagogical-calculation-rules.md](adr/0004-pedagogical-calculation-rules.md) | Avaliação contínua (formal) e desempenho acumulado (analítico) já coexistem; são a base das perspetivas acumulada e circunscrita de 3.3. |
| Fotografia do cálculo | [domain-model.md §7.2](domain-model.md) | Existe e documenta a proposta em que uma decisão assentou. É escrita só quando o professor confirma uma classificação; o fecho de período e o fecho de ano estão previstos e não escrevem fotografias. |
| Avaliações intercalares e Pautas guardadas | [domain-model.md §10.8](domain-model.md), [evaluation-sheet-exports.md](evaluation-sheet-exports.md) | Já são fotografias com conteúdo congelado e hash, confirmadas pelo professor: precedente direto do ponto 5 de 3.2. |
| Versões de perfis | [domain-model.md §3](domain-model.md) | Cada classificação guarda a versão do perfil em que foi tomada; é o que permite identificar alterações de regras entre momentos. |
| Retificação | [adr/0018-rectification-of-published-classifications.md](adr/0018-rectification-of-published-classifications.md) | Uma classificação publicada não se edita, substitui-se, com motivo, autor, data e uma só versão válida: o mesmo princípio de 3.4, hoje limitado às classificações. |
| Relatórios finalizados | [adr/0005-reports-are-documents-not-downloads.md](adr/0005-reports-are-documents-not-downloads.md) | Um relatório finalizado guarda o documento inteiro e não recalcula. |
| Análise da avaliação | [advanced-assessment-analysis.md](advanced-assessment-analysis.md) | Evolução e comparação calculadas a partir do estado de hoje; é onde a comparação entre momentos consolidados terá de se articular. |
| Exportação e restauro | [backup-schema.md](backup-schema.md), [data-import.md](data-import.md) | As avaliações intercalares e as classificações, com as suas retificações, já viajam na exportação pessoal; a fotografia do cálculo não é reconstruída no restauro. |

#### Estado de implementação: da 0.207.0 à 0.214.0

Implementadas oito etapas, sem alterar nada do que ficou decidido acima.
**Primeira etapa — feito:** o cabeçalho de um momento (`assessment_moments`,
[domain-model.md §10.8](domain-model.md)) que aponta para o conteúdo congelado
que já existia — as duas Pautas guardadas (período e acumulado) ou a fotografia
intercalar — com a fundamentação, a versão e a autoria; ligado aos fluxos de
confirmação existentes (guardar a pauta, grelha do Inovar, avaliação
intercalar), sem segunda operação (3.2.5); retificação com motivo e versões
preservadas (3.4); consulta dentro do histórico da Pauta e das páginas
existentes, sem entrada de menu nova (3.5). **Não fecha a avaliação**
(3.4.4–3.4.5).

**Segunda etapa — feito:** sugestão dos momentos formais a partir do calendário
do ano letivo (3.2.2 e 3.2.3): final de cada unidade, intercalar de cada
unidade e final do ano, com estado derivado (consolidado, por consolidar, ainda
não chegou, não realizado), na Pauta (aviso discreto com a ação «Consolidar») e
no histórico («Momentos formais»), sem notificações, sem preferências novas e
sem criar nada por leitura; momento de final de ano (`year_final`), na última
unidade, com o título estrutural do ano; consolidação ao publicar as
classificações de um período (origem `classification_publish`), sem segunda
operação e sem nunca impedir a publicação; e a consulta histórica (linha
temporal, Quadro Síntese, percurso do aluno, comparação, listas para escolher)
a ler só a versão em vigor de cada momento (3.4.2).

**Terceira etapa — feito:** exportação e restauro dos momentos e das Pautas
guardadas no backup pessoal (esquema v25), com a cadeia de versões, a
fundamentação e o motivo das retificações; só inserção, sem recalcular, sem
consolidar e sem retificar, e sem atribuir a autoria a quem importa
([backup-schema.md](backup-schema.md)).

**Quarta etapa — feito (0.210.0, decisões da issue #199):**
*quem retifica* — o professor responsável pela avaliação (quem leciona a
turma), não apenas o autor original, através de uma só habilidade
(`manageAssessmentMoments`, antes `rectifyAssessmentMoments`) que a E09 poderá alargar sem tocar nos
controladores; a autoria original e quem retificou ficam sempre distintas e
visíveis. *Anulação em vez de eliminação* — o estado `annulled`, com motivo,
sem apagar o momento, as versões nem o conteúdo; o anulado deixa de contar como
consolidado e de entrar nas leituras «em vigor»; uma avaliação intercalar que
tem momento deixa de se eliminar. *Alterações de perfil numa retificação* — a
fundamentação da versão nova diz, por códigos estáveis, o que mudou nos
critérios em relação à anterior, e o cartão avisa quando os resultados das duas
versões não são diretamente comparáveis. Exportação e restauro no esquema v26.

**Quinta etapa — feito (0.211.0, decisões da issue #199, pontos 3, 4 e 5):**
*publicar a meio da unidade* — publicar classificações só consolida o final do
período se a unidade já está na fase final; antes disso, só a pedido expresso
(caixa junto de «Publicar confirmadas», desmarcada por omissão), decidido no
servidor e sem nunca impedir a publicação. *Final do ano e final da última
unidade numa só operação* — continuam a ser dois momentos, mas guarda-se a Pauta
uma vez e consolidam-se os dois na mesma transação («Consolidar também…»), sem
duplicar o que já existe. *Quadro Síntese no final do ano* — o momento do final
do ano preserva a avaliação contínua, com a fundamentação, num documento
congelado e com impressão digital, consultável numa página só de leitura dentro
do histórico da Pauta. Exportação e restauro no esquema v27.

**Sexta etapa — feito (0.213.0, decisão da issue #199, ponto 7):** *momentos
personalizados com intervalo de datas* — um momento personalizado pode ter o seu
intervalo `[início, fim]`, dentro do ano letivo da turma, com fim não futuro e
podendo atravessar unidades. Reutiliza o motor de cálculo, sem cálculo novo: a
**leitura circunscrita** conta só os elementos aplicados entre as duas datas
(inclusive) e a **leitura acumulada** vai do início do ano até à data final; a
unidade do momento é a que contém a data final. É acompanhamento (3.3), por isso
não traz classificação nem decisão oficial do período, e **nunca é lida como a
pauta da unidade** (Quadro Síntese, linha temporal, «pauta anterior» do registo
de utilização, aviso de comunicação externa e prontidão do Inovar excluem-na). O
tipo de um momento com intervalo é sempre personalizado e nunca conta como
momento formal. Retificação e anulação funcionam; esquema de backup v28
([domain-model.md §10.8](domain-model.md)).

**Sétima etapa — feito (0.212.0, decisão da issue #199, ponto 8):** *comparação
entre momentos.* Os momentos consolidados em vigor podem ser comparados numa
vista só de leitura (por turma, por domínio e por aluno) que lê apenas o
conteúdo congelado e não apresenta como diretamente comparáveis os resultados
cuja fundamentação sofreu alterações relevantes ou não ficou registada: mostra
os valores lado a lado, com os fatores que mudaram, e não calcula variação nem
tendência.

**Oitava etapa — feito (0.214.0, decisão da issue #199, ponto 9):** *histórico
anterior à consolidação.* As Pautas guardadas e as avaliações intercalares
anteriores aos momentos podem integrar o histórico consolidado, sempre que a
informação existente o permita (`php artisan lapis:assessment-moments:convert-legacy`,
idempotente e opcional). Um momento convertido é só um cabeçalho que aponta
para o conteúdo congelado que já existia, sem lhe tocar; uma Pauta fica com a
única leitura que tem e a outra não se inventa; o perfil e as regras da altura,
que nunca foram guardados, não se copiam do estado de hoje, e a comparação lê-os
como «fundamentação não registada». O que não passa a verificação de integridade
fica como registo original, identificado como histórico anterior à
consolidação. Esquema de backup v29 ([domain-model.md §10.8](domain-model.md)).

**Observadores (0.214.1):** os observadores de uma turma podem consultar e comparar
momentos consolidados, dentro do seu âmbito de acesso, mas não podem consolidar,
retificar ou anular momentos de avaliação (reservado ao professor titular e aos
coprofessores); a «autorização de avaliação» fina fica para a E09. O histórico passa
a apresentar os momentos pela data de referência da avaliação, da mais recente para a
mais antiga.

**Por fazer / Por decidir.** As dez decisões da issue #199 estão todas
implementadas (quarta a oitava etapas). O que fica: a **integração em relatórios**
(os momentos consolidados ainda não alimentam os relatórios finalizáveis) e **nas
áreas de 3.5 ainda não cobertas** (as que não têm ainda entrada própria para o
histórico consolidado); e as **permissões de consulta e de retificação para além
de quem leciona a turma**, que dependem da E09 (3.8).

### 3.10 A avaliação contínua como referência do que se exporta — Decidido

**Decisão pedagógica permanente, aprovada a 2026-12-21.** Aplica-se a todos os
perfis de avaliação e a todas as formas de organização do ano letivo.

1. **A avaliação é sempre contínua.** Em qualquer momento (avaliação
   intercalar, fim de período, de trimestre ou de semestre, fim do ano letivo),
   o que se exporta para o Inovar tem como referência a **avaliação contínua
   formal** até esse momento ([domain-model.md §6.4](domain-model.md)). Respeita
   o perfil de avaliação e as decisões do professor.
2. **A fotografia da prestação do aluno num intervalo temporal é só
   informativa.** Seja uma avaliação intercalar, seja a leitura circunscrita a um
   período (3.3), serve para acompanhar a consistência das aprendizagens, a
   evolução ou a regressão, e a necessidade de estratégias ou medidas. **Nunca é
   fonte dos resultados exportados para o Inovar.**
3. **O desempenho acumulado é uma leitura analítica** e também não é fonte da
   exportação. A avaliação contínua e o desempenho acumulado não se confundem
   nem se substituem.
4. **Os campos preenchidos adaptam-se ao ficheiro do Inovar de cada escola:**
   classificação final, apreciação por domínio, ou ambas. Essa diversidade é
   respeitada sem comprometer a avaliação contínua.
5. **O motor de cálculo não muda.** A decisão determina qual das leituras já
   calculadas alimenta a exportação; não cria uma conta nova.
6. **O que já foi exportado ou guardado não se recalcula.** As exportações
   anteriores, os ficheiros e as fotografias guardadas continuam exatamente como
   foram registados (3.4).

**Regras de aplicação, aprovadas a 2026-12-21:**

- **A proposta segue a mesma leitura.** Nas unidades formais intermédias (por
  exemplo, o 2.º período num ano de três), a proposta da Pauta também resulta da
  avaliação contínua até essa unidade, como já acontecia na unidade que fecha o
  ano. Assim, a Pauta e o que se exporta dizem o mesmo.
- **Na avaliação intercalar**, os resultados disponíveis da unidade em curso
  integram a avaliação contínua com a ponderação do perfil.
- **Uma unidade ou um domínio sem resultados nunca conta como zero** e não entra
  no denominador.
- **Sem dupla contagem.** A ponderação incide sobre o resultado de cada unidade,
  segundo as regras do perfil. Nunca se faz a média de médias já acumuladas, que
  contaria duas vezes os resultados anteriores.
- **A cobertura reflete a informação efetivamente disponível** na data de
  referência.
- **As propostas pendentes podem ser atualizadas**, com indicação clara ao
  professor. As classificações e as decisões já confirmadas ficam intactas.
- **Nada do que é histórico é recalculado**, nem nenhuma exportação anterior.

**Estado da implementação.** A proposta da Pauta nas unidades intermédias já
resulta da avaliação contínua até essa unidade (`FormalProposalBasis`); as
propostas pendentes aparecem como desatualizadas, com a razão dita, e não são
reescritas sozinhas. As colunas de domínio das exportações para o Inovar
escrevem a avaliação contínua por domínio até à unidade exportada, com a
decisão final do ano por domínio (âmbito acumulado, tomada na leitura anual) a
prevalecer na unidade que fecha o ano; uma entrada tardia não gera aviso nas
unidades anteriores à matrícula. Está tudo implementado. Os pormenores estão em
[evaluation-sheet-exports.md](evaluation-sheet-exports.md#a-avaliação-contínua-é-a-referência-do-que-se-exporta).

---

## 4. Organização, autoria, titularidade e partilha da informação pedagógica

**Aprovado a 2026-12-03.** Aplica-se aos dois modelos. Desenvolve o princípio 7
de 1.2 e as quatro categorias de informação de 2.1, e fixa as regras a que as
decisões seguintes sobre acesso, saída de profissionais, saída de alunos e
restauro têm de obedecer.

### 4.1 Autoria, titularidade e acesso — Decidido

1. **Quatro conceitos que não se confundem:**
   - autoria (quem produziu a informação);
   - titularidade (a quem pertence);
   - permissão de consulta;
   - permissão de edição.
2. **A autoria original é preservada**, independentemente da mudança dos
   profissionais responsáveis.
3. **A visibilidade define-se por tipo de informação.** As regras são da
   aplicação, para cada tipo de dado, e evitam configurações manuais
   repetitivas.
4. **Quatro naturezas de informação**, distinguidas claramente:
   - privada;
   - partilhada;
   - institucional;
   - especialmente sensível.
5. **O acesso depende das funções efetivamente desempenhadas** e da relação do
   profissional com o aluno ou com a turma.
6. **Um profissional pode acumular funções diferentes.**

### 4.2 Saída de profissionais e de alunos — Decidido

1. **A informação pedagógica institucional é preservada** quando um professor
   deixa a organização.
2. **A informação estritamente privada é protegida**, incluindo nessa situação.
3. **O histórico pedagógico é preservado** quando um aluno é transferido ou
   deixa de frequentar a turma.
4. **Três coisas distintas**, que o desenho não funde:
   - o estado da inscrição;
   - a preservação do histórico;
   - as permissões de acesso.
5. **A informação histórica pode ser recuperada através de backups sem alterar
   automaticamente o estado atual da inscrição** (issue #189).

### 4.3 Autorizações excecionais — Decidido

1. **Admitem-se autorizações excecionais, justificadas e rastreáveis**,
   incluindo:
   - a introdução de avaliações após a saída do aluno;
   - a reativação expressa de inscrições.
2. **No contexto pessoal**, admite-se a confirmação expressa pelo professor,
   quando autorizado.
3. **No contexto institucional**, a exceção depende da intervenção de um
   responsável competente.
4. **As exceções nunca podem contornar obrigações legais, a privacidade ou a
   integridade dos dados.**

### 4.4 O que esta orientação não é — Decidido

Não se pretende, nesta fase, implementar funcionalidades, criar papéis ou
permissões, alterar o modelo de dados nem iniciar uma auditoria geral. A
orientação não resolve, por si, as issues nela referidas: fixa o princípio a
que a respetiva resolução deve obedecer.

### 4.5 Orientações complementares — Proposto

Não foram aprovadas orientações complementares para esta secção.

### 4.6 Questões para futura especificação — Por decidir

- **Classificação de cada tipo de dado existente** nas quatro naturezas de 4.1,
  e a sua relação com as quatro categorias de 2.1. Continua aberta a pergunta
  correspondente de 2.4.
- **Regra de consulta e de edição por tipo de informação:** quem lê e quem
  altera, em cada função e em cada relação com o aluno ou a turma.
- **Funções profissionais:** quais existem e como se acumulam (pergunta já
  aberta em 1.7).
- **Fronteira entre informação institucional e estritamente privada** quando um
  professor deixa a organização, e quem passa a aceder à primeira.
- **Acesso ao histórico de um aluno que saiu:** quem o consulta, durante quanto
  tempo e com que limites.
- **Autorizações excecionais:** que exceções existem além das duas indicadas.
  As duas indicadas estão implementadas (ver 4.7).
- **Delegação da competência institucional.** Nesta fase o responsável
  competente é o responsável da organização (decidido a 2026-12-07). Fica por
  decidir a quem pode ser delegada.
- **Limites legais das exceções.** Requer validação jurídica.

### 4.7 Ligações ao que já existe

Pontos de partida conhecidos; nenhum foi reavaliado para este registo.

| Tema | Onde está hoje | Relevância |
|---|---|---|
| Camadas de acesso e titularidade de cada dado | [domain-model.md §12](domain-model.md) | Descreve o ponto de partida: dados da organização, da turma e só do autor. As quatro naturezas de 4.1 ainda não estão atribuídas a esses dados. |
| Autoria no restauro | [domain-model.md §12.2](domain-model.md), [adr/0018-rectification-of-published-classifications.md](adr/0018-rectification-of-published-classifications.md) | A autoria nunca passa para quem importa: aplicação já existente do ponto 2 de 4.1. |
| Saída de um professor | [membership-lifecycle.md](membership-lifecycle.md), secção 2 deste documento | A reatribuição de turmas sem professor já existe; a continuidade pedagógica está orientada na secção 2. |
| Estado da inscrição e histórico | [domain-model.md §2.2 e §11](domain-model.md) | A saída de um aluno é um estado da inscrição, e é à inscrição que se liga a história. Os estados de saída só são escritos pela importação da lista de turma. |
| Restauro e estado da inscrição | Issue #189 (fechada, 0.217.0); [data-import.md](data-import.md) | Aplicação do ponto 5 de 4.2: uma inscrição cujo estado mudou serve de referência para repor o histórico em falta, em todos os estados, e o estado atual nunca é alterado. A pré-visualização diz as duas coisas em separado. |
| Restauro sobre turma ou aluno alterados | Issue #214 (0.278.0); [data-import.md](data-import.md) | O mesmo princípio para a turma e o aluno. Com a mesma identidade técnica, os dados atuais ficam e o que falta volta. Quando só coincidem a designação ou o código, a identidade é ambígua: não há associação automática e o que deles depende não é restaurado. |
| Avaliações após a saída e reativação | [domain-model.md §2.2](domain-model.md) (0.218.0 e 0.219.0) | Aplicação de 4.3. Distingue-se a avaliação nova do registo de uma avaliação feita antes da saída, que não precisa de exceção. Classificações, Pauta, intercalares e comentários concluem o período de frequência e não são bloqueados. As duas exceções exigem justificação, confirmação expressa e auditoria: no contexto pessoal confirma quem leciona a turma e não é observador; no institucional, o responsável da organização, numa página que não lhe abre as turmas dos colegas. |
| Dados especialmente sensíveis | Princípio 11 de 1.2; [legal.md](legal.md) | A inclusão, a partilha e o tratamento por IA dependem de validação jurídica. |

---

## 5. Perfis de avaliação e versionamento

**Aprovado a 2026-12-03.** Aplica-se aos dois modelos. Confirma como princípio
o comportamento que o versionamento dos perfis já tem e orienta a sua
consolidação.

### 5.1 Orientação — Decidido

1. **Aproveitar e consolidar os mecanismos de versionamento existentes.**
2. **Criar uma versão nova nunca altera automaticamente as turmas** que
   utilizam versões anteriores.
3. **Aplicar uma versão nova depende de decisão expressa** do professor ou de
   um responsável autorizado.
4. **O impacto é apresentado antes.** Quem decide vê previamente o efeito da
   alteração do perfil nos resultados atuais.
5. **As pontuações e a informação histórica são preservadas** quando são
   alterados ou eliminados domínios.
6. **Os momentos históricos consolidados nunca são modificados
   retroativamente** (secção 3).
7. **Os backups incluem todos os perfis cuja exportação esteja autorizada**,
   mesmo os ainda não utilizados (issue #190).

### 5.2 O que esta orientação não é — Decidido

Não se pretende, nesta fase, implementar funcionalidades, alterar o modelo de
dados nem o esquema de backup. A orientação não resolve, por si, a issue #190:
fixa o princípio a que a respetiva resolução deve obedecer.

### 5.3 Orientações complementares — Proposto

Implementadas na 0.220.0 como aplicação da orientação 5.1, sem decidir as
questões de 5.4:

- **Distinção entre rascunho, disponível e arquivado.** *Aplicado:* só na
  linguagem da interface («Em preparação», «Disponível», «Arquivada»); os estados
  guardados não mudam. (Arquivar um perfil inteiro ou uma versão disponível,
  o estado `retired`, ficou sem ação própria na 0.220.0 e foi aplicado na 0.224.0,
  ver 9.3.)
- **Duplicação de perfis.** *Aplicada* no mesmo ano letivo, pelo caminho da
  reutilização entre anos.
- **Comparação de versões.** *Aplicada*, só de leitura, entre quaisquer duas
  versões do mesmo perfil.
- **Reutilização entre anos letivos.** Já existia; o que a acompanha continua em
  aberto (5.4).
- **Histórico, nota de alteração e descarte** da versão em preparação, e a lista
  das turmas que usam o perfil, com a ligação à pré-visualização de impacto.
- **Mudar o perfil na página da turma (0.256.0).** *Aplicado* sobre os
  mecanismos existentes, sem migrações: uma só lista para associar e para mudar,
  com os perfis disponíveis do ano letivo da turma (a disciplina da turma
  primeiro, depois as outras) e os da disciplina da turma noutros anos, cada um
  com disciplina, versão e escala, e a versão atual identificada. Sem
  classificações, a troca é direta e auditada; com classificações, segue para a
  migração com impacto por aluno e motivo obrigatório, que preserva as decisões
  confirmadas e os momentos guardados. Só quem pode aplicar uma versão nova
  (9.5) muda o perfil. Um perfil de outra disciplina usa outros domínios: a
  página avisa que os elementos da turma deixam de contar até serem associados
  aos novos domínios; nada é apagado e voltar ao perfil anterior repõe-nos.
- **Associar os elementos aos domínios do perfil atual (0.258.0).** *Aplicado*
  sobre os mecanismos existentes: uma página da turma, com a mesma permissão de
  aplicar uma versão (9.5), diz a que domínio atual passa cada domínio que saiu
  do cálculo e mostra, antes de confirmar, o impacto nas propostas em aberto por
  aluno e por período, lido na escala de cada versão como na migração de perfil.
  A alocação de cada pergunta passa do domínio antigo para o escolhido; se a
  pergunta já tinha alocação a esse domínio, as percentagens somam-se numa só
  linha, de modo que a soma continua a ser 100 % e nenhuma pergunta conta duas
  vezes. O motivo é obrigatório e o estado anterior exato de cada alocação tocada
  fica num registo imutável, com auditoria. Só se recalculam as propostas em
  aberto: as pontuações, as cotações, os momentos consolidados, as pautas
  guardadas e as decisões confirmadas ou publicadas não se tocam (3.4, 9.6). Um
  domínio deixado sem destino continua fora do cálculo, como estava. Depois de
  associados aos novos domínios, os elementos já não voltam a contar só por se
  regressar ao perfil anterior: associam-se de novo, pela mesma página. Uma
  sugestão por nome igual é só isso, nunca uma decisão.
- **Domínios novos, alterados, removidos e inalterados (0.258.0).** *Aplicado* na
  pré-visualização da migração de perfil: um domínio só do destino é «novo», um só
  da origem é «removido», nos dois com peso diferente é «alterado» e com o mesmo
  peso é «inalterado». Na página de associação, os de origem são sempre
  «removidos» da versão atual e os de destino «novos» (nenhum elemento da turma os
  usa ainda) ou «inalterados» (já em uso).

### 5.3.1 Encerramento da E10 (0.258.0, 2026-12-14) — Decidido

A E10 fica encerrada com a mudança de perfil na página da turma (0.256.0) e a
associação em conjunto dos elementos aos domínios do perfil atual (0.258.0). O
histórico destas associações fica fora do backup pessoal, como o das migrações de
perfil. Qualquer extensão posterior depende de nova decisão.

### 5.4 Questões para futura especificação — Por decidir

- ~~Quem é o «responsável autorizado»~~ a aplicar uma versão nova, em cada
  modelo — *resolvida:* decidido em 9.5: no contexto pessoal, o professor titular;
  no institucional, o profissional expressamente autorizado. Enquanto essa
  autorização não se puder determinar com segurança, vale a regra restritiva, que é
  a aplicada: o professor titular.
- ~~Domínios alterados ou eliminados:~~ como se preservam e como se apresentam as
  pontuações que deles dependem — *resolvida:* decidido em 9.6 e aplicado (0.256.0
  e 0.258.0, ver 5.3): as pontuações ficam guardadas e fora do cálculo atual, e a
  associação aos domínios do perfil atual faz-se de uma só vez, com impacto.
- ~~Articulação com a consolidação histórica~~ (pergunta aberta em 3.8) —
  *resolvida:* os momentos consolidados nunca se recalculam (3.4, 9.6); a
  reassociação de domínios e a migração de perfil só refrescam propostas em aberto.
- **Exportação «autorizada»:** o que determina que um perfil pode ser
  exportado, e o que a inclusão dos perfis não utilizados implica para o
  esquema de backup e para o restauro (issue #190). *Confirmado em 0.214.0, sem
  alterar código (0.206.0):* o responsável da organização exporta todos os
  perfis, utilizados ou não; os restantes membros exportam apenas os do seu
  contexto autorizado (os que as suas turmas e decisões usam).
- ~~Rascunho, disponível e arquivado~~ — *resolvida:* decidido em 9.3 e aplicado na
  0.224.0 (arquivo do perfil e da versão disponível; as turmas mantêm a versão que
  têm).
- ~~Reutilização entre anos letivos~~ — *resolvida:* decidido em 9.4 e aplicado na
  0.224.0 («Preparar este ano letivo»: só perfis, nunca classificações nem dados
  de alunos).

### 5.5 Ligações ao que já existe

Pontos de partida conhecidos; nenhum foi reavaliado para este registo.

| Tema | Onde está hoje | Relevância |
|---|---|---|
| Perfis e versões | [domain-model.md §3](domain-model.md) | O perfil é a identidade estável e a versão é a regra, com estados próprios. |
| Regras de versionamento | [domain-model.md §3.3](domain-model.md) | A turma aponta para uma versão concreta; ativar uma versão nova não muda nenhuma turma; migrar a turma é um ato explícito, com pré-visualização e motivo. São os mecanismos a aproveitar (pontos 1 a 4 de 5.1). |
| Decisões presas à versão | [domain-model.md §3.3 e §7](domain-model.md) | As decisões confirmadas e publicadas ficam na versão e na escala em que foram tomadas. |
| Consolidação histórica | Secção 3 deste documento | O ponto 6 de 5.1 é o mesmo princípio do ponto 3 de 3.4. |
| Exportação dos perfis | Issue #190; [backup-schema.md](backup-schema.md) | Estado: o backup do responsável da organização já inclui todos os perfis, mesmo os ainda não utilizados; os restantes membros exportam só os do seu contexto autorizado (confirmado em 0.214.0, sem alterar código). |

---

## 6. Navegação e coerência funcional

**Aprovado a 2026-12-03.** Aplica-se aos dois modelos e a todos os
desenvolvimentos de interface.

### 6.1 Orientação — Decidido

> O ponto 7 desta lista passou a critério formal de aceitação: ver
> [`PRINCIPIOS-DO-LAPISPRO.md`](PRINCIPIOS-DO-LAPISPRO.md) §4–§5 e
> [`usabilidade.md`](usabilidade.md).

1. **Preservar o contexto selecionado** — turma, aluno e ano letivo — quando
   adequado.
2. **Acessos diretos entre funcionalidades relacionadas.**
3. **Padrões uniformes** de interação, filtros, tabelas, botões e formulários.
4. **Agrupar as funcionalidades relacionadas** e evitar redundâncias nos menus.
5. **Adaptar a apresentação às responsabilidades e às permissões** do
   profissional.
6. **Privilegiar percursos orientados para as tarefas reais** dos professores.
7. **Aumentar as capacidades da aplicação sem aumentar desnecessariamente a sua
   complexidade.**

### 6.2 O que esta orientação não é — Decidido

Não se antecipa uma reorganização concreta dos menus: qualquer proposta parte
da interface existente. Não se pretende, nesta fase, alterar a interface nem
iniciar uma auditoria geral.

### 6.3 Orientações complementares — Proposto

Não foram aprovadas orientações complementares para esta secção.

### 6.4 Questões para futura especificação — Por decidir

- **Quando é adequado preservar o contexto** e quando deve ser reposto.
- **Que funcionalidades se consideram relacionadas**, para os acessos diretos
  e para o agrupamento nos menus.
- **Quais são os padrões de referência** de filtros, tabelas, botões e
  formulários, e como se aplicam ao que já existe.
- **Como a apresentação se adapta** a funções e permissões ainda por definir
  (1.7 e 4.6).

### 6.4.1 Aplicação pontual (0.221.0) — Implementado

Sem responder às questões de 6.4, que continuam por decidir, a 0.221.0 aplicou os
princípios de 6.1 a melhorias que não mexem na estrutura dos menus nem nos fluxos
pedagógicos:

- **Contexto preservado (princípio 1):** escolher o ano letivo mantém a página
  onde se estava quando a rota não tem turma nem outro recurso; a lista de turmas
  mostra o ano escolhido (com acesso a todos os anos); a ficha do aluno e os
  Registos regressam um ao outro.
- **Acessos diretos (princípio 2):** atalhos na página da turma; ligações entre
  Pauta, Classificações e Análise da turma no mesmo período; «Voltar à turma» nas
  páginas de Estratégias e Medidas, Autoavaliação e Registos.
- **Padrões uniformes (princípio 3):** a mesma ordenação nas listas de escolha de
  turma; «Cancelar» no formulário de nova turma.
- **Apresentação conforme as permissões (princípio 5):** «Eliminar
  definitivamente» só a quem pode; «Configurar horários» só com o módulo das aulas;
  «Retificações» só em organizações institucionais; «Ver» em vez de «Editar» nos
  anos letivos para quem os não gere.

Ficam como proposta, sem implementação: breadcrumbs; reorganização de menus;
contexto do ano letivo no Painel; e a regra de permissões das ações de edição da
turma para quem a observa (a política `SchoolClassPolicy` usa a mesma condição
para ler e para alterar, pelo que um observador pode editar e arquivar a turma e
gerir a lista de alunos). **Decidido a 2026-12-08 e aplicado na 0.225.0 (ver 9.1, 9.2 e 9.9). Regra então sugerida:** `update`, `archive`, `restore` e a
gestão da lista (inscrever, importar, fotografias) só para o titular e os coprofessores;
o observador fica apenas com a leitura. Os elementos e as grelhas seguem a mesma regra:
a avaliação (`canAssess`) só se abre a quem não é observador, numa turma não arquivada.

### 6.5 Ligações ao que já existe

Pontos de partida conhecidos; nenhum foi reavaliado para este registo.

| Tema | Onde está hoje | Relevância |
|---|---|---|
| Contexto de trabalho | [academic-structure.md](academic-structure.md) | Descreve onde se escolhe hoje o contexto de trabalho. |
| Integração sem módulos novos | 3.5 deste documento; princípio 8 de 1.2 | Precedentes do ponto 7 de 6.1: enriquecer o que existe em vez de acrescentar entradas no menu ou duplicar módulos. |
| Visibilidade por módulos | [adr/0008-plan-versions.md](adr/0008-plan-versions.md) | A apresentação já depende dos direitos funcionais; o ponto 5 de 6.1 acrescenta as responsabilidades e as permissões do profissional. |

---

## 7. Configuração inicial e adesão

**Aprovado a 2026-12-03.** Aplica-se aos dois modelos.

### 7.1 Orientação — Decidido

1. **Configuração inicial progressiva.**
2. **Começar a avaliar depois de configurar apenas os elementos essenciais.**
3. **Facilitar a criação ou a importação de turmas e alunos.**
4. **Facilitar a seleção, a criação e a reutilização de perfis de avaliação.**
5. **Ajuda contextual.**
6. **A configuração inicial pode ser interrompida e retomada.**
7. **Facilitar a transição entre anos letivos** e a reutilização das
   configurações anteriores.
8. **Não obrigar à configuração prévia de funcionalidades complementares.**

### 7.2 O que esta orientação não é — Decidido

Não se pretende, nesta fase, implementar funcionalidades, alterar os fluxos
existentes nem iniciar uma auditoria geral.

### 7.3 Orientações complementares — Proposto

Não foram aprovadas orientações complementares para esta secção.

### 7.4 Questões para futura especificação — Por decidir

- **Quais são os elementos essenciais** para começar a avaliar, e quais as
  funcionalidades complementares.
- **Como se guarda e se apresenta o progresso** de uma configuração
  interrompida.
- **Transição entre anos letivos:** o que é reutilizado e o que tem de ser
  refeito. Liga-se à reutilização de perfis entre anos letivos de 5.3.
- **Forma e âmbito da ajuda contextual.**
- **Diferenças entre os modelos pessoal e institucional** na configuração
  inicial.

### 7.4.1 Aplicação pontual (0.222.0) — Implementado

Sem responder às questões de 7.4, que continuam por decidir, a 0.222.0 aplicou os
princípios de 7.1 a melhorias que não criam assistentes, formulários extensos nem
fluxos novos:

- **Configuração progressiva e retomável (princípios 1 e 6):** o cartão
  «Primeiros passos», quando dispensado e com passos por fazer, volta com
  «Mostrar primeiros passos» no Painel; deixa de repetir «Turma criada» enquanto a
  preparação do ano está à vista; e conta o trabalho do próprio professor numa
  instituição (alunos, elementos e resultados das turmas que leciona).
- **Só o essencial (princípios 2 e 8):** criar uma turma exige designação, ano
  letivo e disciplina; o perfil e o ano de escolaridade são opcionais, e o perfil
  pode ser associado depois na página da turma.
- **Criar turmas e alunos (princípio 3):** o formulário de nova turma traz o ano
  letivo do contexto e, havendo uma só opção, essa; a página da turma deixa de
  oferecer «Adicionar aluno» e «Importar lista» numa turma arquivada, explica o
  que faz «Ativar turma» e «Concluir» volta à lista de turmas.
- **Perfis (princípio 4):** ao associar um perfil a uma turma, os do ano letivo da
  turma vêm primeiro e os de outros anos dizem o ano.
- **Ajuda contextual (princípio 5):** «Precisa de ajuda?» no formulário de nova
  turma e na página da turma, e «Como começar» no cartão de primeiros passos.
- **Conforme as permissões:** a lista de prontidão só oferece o botão a quem pode
  fazer o que ele leva a fazer; aos outros diz a quem pedir.

O fluxo para **preparar o ano seguinte** já existe: «Preparar este ano letivo» reutiliza
perfis, sequências de aulas e turmas (0.268.0), e «Trazer alunos de uma turma anterior»
traz os alunos que transitam (0.272.0). Ficam como proposta, sem implementação: a **prontidão a seguir o ano
escolhido** no cabeçalho em vez do ano ativo; a definição dos **elementos
essenciais** para começar a avaliar; e as **diferenças entre a configuração
pessoal e a institucional**.

### 7.5 Ligações ao que já existe

Pontos de partida conhecidos; nenhum foi reavaliado para este registo.

| Tema | Onde está hoje | Relevância |
|---|---|---|
| Importação de turmas e alunos | [roster-import.md](roster-import.md), [data-import.md](data-import.md) | Mecanismos existentes de importação, ponto de partida do ponto 3 de 7.1. |
| Estrutura académica | [academic-structure.md](academic-structure.md), [domain-model.md §2.2](domain-model.md) | Anos letivos, períodos, disciplinas e turmas: o que hoje tem de existir antes de avaliar. |
| Perfis de avaliação | [domain-model.md §3](domain-model.md), secção 5 deste documento | A reutilização de perfis articula-se com o versionamento. |
| Partilha de configuração | «Partilhar / Importar configuração» (Pro), referida em 2.5 | Precedente de reutilização de configuração entre contas. |

---

## 8. Referencial de Educação Especial e Inclusão

**Integrado a 2026-12-08.** O responsável do produto disponibilizou o documento
«LAPISPRO — Educação Especial e Inclusão | Referencial funcional», que passa a
ser um **referencial estratégico permanente** da evolução do produto. Está
preservado na íntegra, sem resumo nem alterações, em
[educacao-especial-referencial-funcional.md](educacao-especial-referencial-funcional.md).

### 8.1 Estatuto do referencial — Decidido

1. **É um referencial estratégico**, não uma especificação rígida nem uma
   obrigação de implementar indiscriminadamente todas as propostas.
2. **O texto original não se edita.** A numeração EE01–EE24, as prioridades, os
   requisitos pedagógicos, as referências e as limitações mantêm-se. Conclusões
   de auditoria, matriz de lacunas, validação legal e decisões de implementação
   ficam em documentos próprios, referidos nesta secção, e nunca dentro do
   original.
3. **Consulta obrigatória.** Qualquer trabalho ou decisão de arquitetura que
   toque em Educação Especial, inclusão, medidas e adaptações, horários e apoios
   especializados, colaboração entre profissionais ou continuidade pedagógica lê
   primeiro o referencial e a secção 1 deste documento.
4. **Não fechar caminhos.** Enquanto as funcionalidades não forem especificadas,
   as decisões de arquitetura evitam soluções que dificultem: o acompanhamento
   transversal dos alunos; a acumulação de funções profissionais; a atribuição
   contextual de responsabilidades; a gestão de medidas e adaptações; os
   horários e apoios especializados; a colaboração entre profissionais; a
   continuidade pedagógica; a proteção de informação especialmente sensível; e a
   reutilização da informação na produção documental.
5. **A navegação não deve obrigar todos os profissionais a trabalhar
   exclusivamente através de turmas curriculares** (liga-se a 1.7 e a 6.1). O
   menu de Educação Especial não se antecipa.

### 8.2 O que esta integração não é — Decidido

Não implementa nenhuma das funcionalidades EE01–EE24, não cria perfis
profissionais, papéis nem menus, e não é a auditoria que o referencial pede. A
auditoria integral, a validação legislativa em fontes oficiais, a matriz de
lacunas, a arquitetura e a definição da primeira versão funcional terão um
pedido próprio.

Não se assume como confirmada a aplicabilidade do Decreto-Lei n.º 208/2026 nem a
dos instrumentos que o referencial dá como por validar. O que está registado em
1.9 é a publicação do diploma e a data de produção de efeitos indicadas pelo
responsável do produto; a análise funcional e jurídica continua por fazer, e
nada dele está codificado.

### 8.3 Orientações complementares — Proposto

Não foram aprovadas orientações complementares para esta secção.

### 8.4 Questões para futura especificação — Por decidir

São as do próprio referencial («Trabalho solicitado ao projeto Lapispro»,
pontos 1 a 10) e as já abertas em 1.7, 2.4 e 4.6. A análise de 2026-12-09 (8.6) responde aos pontos 1
a 7 e 9 com factos e propostas; o ponto 8 (validação com docentes) está por fazer. Nenhuma proposta
está aprovada: as decisões necessárias estão em
[educacao-especial-decisoes.md](educacao-especial-decisoes.md).

### 8.5 Ligações ao que já existe

Pontos de partida conhecidos; nenhum foi reavaliado para este registo.

| Tema | Onde está hoje | Relevância |
|---|---|---|
| Orientação estratégica | Secções 1 e 2 deste documento | Os princípios aprovados a que o referencial dá conteúdo funcional. |
| Medidas e enquadramento legal | [legal-frameworks.md](legal-frameworks.md) | Catálogo versionado por jurisdição e vigência (EE05, EE12, compatibilidade legislativa). |
| Autoria, titularidade e partilha | Secção 4 deste documento; [domain-model.md §12](domain-model.md) | Base de EE01, EE14, EE19 e EE23. |
| Lembretes pessoais e agenda | Lembretes pessoais (0.203.0); horário e «Outras atividades» | Ponto de partida de EE08 e EE18: distinguir o privado do institucional. |
| IA | [ai-core-contract.md](ai-core-contract.md), [adr/0006-ai-rewrites-text-it-is-never-the-source.md](adr/0006-ai-rewrites-text-it-is-never-the-source.md) | Limites já em vigor que EE22 tem de respeitar. |

### 8.6 Análise da E13 (2026-12-09) — documentos de trabalho

A análise que o referencial pede foi feita sobre o código da 0.225.0 e está em quatro documentos, mais
um de decisões. Separam o que é **facto verificado** do que é **proposta**; nenhuma proposta está
aprovada, e nada foi implementado.

| Documento | O que é | Estatuto |
|---|---|---|
| [educacao-especial-matriz-de-lacunas.md](educacao-especial-matriz-de-lacunas.md) | Confronto das 24 áreas EE01–EE24 com o código: estado, evidência, reutilização, lacuna, solução, prioridade, complexidade, dependências, riscos e critérios de aceitação | Factos verificados e propostas |
| [educacao-especial-validacao-legislativa.md](educacao-especial-validacao-legislativa.md) | Legislação confirmada em fontes oficiais, com datas e consequências funcionais | Factos verificados |
| [educacao-especial-arquitetura.md](educacao-especial-arquitetura.md) | Arquitetura integrada para a E13, a colaboração e a continuidade | Proposto |
| [educacao-especial-roadmap.md](educacao-especial-roadmap.md) | Primeira versão funcional recomendada e incrementos | Proposto |
| [educacao-especial-decisoes.md](educacao-especial-decisoes.md) | Decisões de que a implementação depende, com recomendação | Por decidir |
| [educacao-especial-contributos-docentes.md](educacao-especial-contributos-docentes.md) | Contributos diretos de docentes (anonimizados), separados das decisões e das propostas; o primeiro, de 2026-12-09, reordenou o roadmap (sínteses de avaliação passam a P0) | Contributo + Decidido + Proposto |

**Factos que mudam o que estava registado:**

- A reserva de 1.9 fica resolvida quanto à existência e às datas: o Decreto-Lei n.º 208/2026 foi lido
  no texto oficial, está em vigor desde 4 de novembro de 2026 e produz efeitos a 1 de janeiro de 2027.
  As suas consequências funcionais estão na validação legislativa; continua a não haver nada dele em
  código, e a regulamentação de que depende não foi encontrada publicada.
- As listas de medidas mudam a 1 de janeiro de 2027. Isso afeta as Estratégias e Medidas que já
  existem, independentemente da Educação Especial (decisão D1).

**Regra que se mantém:** nenhuma alteração estrutural de código relativa à Educação Especial se integra
antes de aprovados a arquitetura e o âmbito da primeira versão. As decisões aprovadas passam para esta
secção como «Decidido».

### 8.7 Decisões da E13 (2026-12-09) — Decidido

O responsável do produto aprovou as quinze decisões da análise, com ajustamentos. A redação aprovada
está em [educacao-especial-decisoes.md](educacao-especial-decisoes.md#decisões-aprovadas). Em síntese:

1. **O acompanhamento é a base estrutural** — uma relação contextual entre um profissional e um
   aluno numa organização, com responsabilidade, vigência, autoria e permissões próprias. Não é
   exclusivo da Educação Especial. Responde às perguntas de 1.7 sobre onde vive o acompanhamento
   individual e sobre a associação de um profissional a um aluno.
2. **Um só aluno**, que pode não ter turma, e que conta uma única vez para o limite do plano.
3. **Identificação mínima:** pseudónimo, iniciais ou nome; o nome nunca é obrigatório.
4. **Acesso por responsabilidade, finalidade e tipo de informação**, nunca por pertença; o
   responsável da organização atribui e termina, com delegação futura.
5. **Os professores da turma** conhecem os apoios, as medidas, as estratégias e as adaptações que
   lhes dizem respeito e o que lhes for expressamente partilhado — não o diário.
6. **O histórico do acompanhamento preserva-se** com a autoria original; o que é estritamente
   privado nunca se transfere (aplicação da secção 2).
7. **Proteção reforçada:** sem campos clínicos, sem anexos sensíveis, sem IA, texto protegido.
8. **Área «Acompanhamento» na navegação**, que reutiliza Alunos, Horário e Painel. É a alteração de
   menus que 6.2 pedia que partisse da interface existente.
9. **O enquadramento legal de 2027** aplica-se às Estratégias e Medidas sem retroatividade.
10. **Planos e documentos legais não mudam**; a disponibilização experimental faz-se por concessão.
11. **E14 e E15** (1.3 e secção 2) assentam na mesma base e não são módulos independentes.

Autorizam a implementação dos incrementos A a E do
[roadmap](educacao-especial-roadmap.md); não autorizam a publicação.

### 8.8 Aplicação — Implementado

Regista-se aqui, por versão, o que cada incremento do [roadmap](educacao-especial-roadmap.md) passou
a ser no código. Nenhum incremento é publicado sem autorização própria.

**0.227.0 — incremento A (D1).** O enquadramento legal das Estratégias e Medidas tem duas redações do
Decreto-Lei n.º 54/2018: a de 2018/2019, em vigor até 2026-12-31, e a do Decreto-Lei n.º 208/2026,
aplicável desde 2027-01-01. A redação resolve-se sempre pela data de início da medida, nunca pela de
hoje, e fica estampada: nada do que está registado é convertido. Cada redação declara as suas medidas,
com nível, artigo e designação; «percursos curriculares diferenciados» passa a ter dois códigos, um
por nível. As adaptações à avaliação não mudaram de catálogo. Nada que dependa de regulamentação por
publicar foi codificado, e os instrumentos (RTP, PEI, PIT, PDI) continuam sem modelo próprio: a regra
transitória está descrita em [legal-frameworks.md](legal-frameworks.md).

**0.228.0 — incremento B (D7, D9, D11).** Há um só leitor de «que medidas chegam a esta inscrição»
(individual, grupo pelos participantes, turma inteira), usado pelo relatório individual, pela
«Evolução do aluno», pelas sínteses e pela deduplicação: uma medida de grupo deixou de chegar a quem
não é do grupo. A medida tem fim de vigência, que nunca a fecha sozinha. A revisão distingue a
apreciação observada, a implementação, a adequação e a decisão fundamentada, todas opcionais e nunca
derivadas. As adaptações à avaliação leem-se, por derivação das medidas existentes, no elemento de
avaliação, na grelha e no Mapa de Medidas, mostrando só designações.

**0.229.0 — incremento C (D2 a D10, D12).** O acompanhamento existe como relação datada entre um
profissional e um aluno numa organização, com responsabilidade, autoria e histórico, e é a segunda
origem de acesso a um aluno: um só ponto responde a «que relação tem este utilizador com este aluno»
(leciona uma turma sua, tem um acompanhamento vigente, ou nenhuma), e uma tabela explícita diz o que
cada relação lê, com um teste por tipo de informação. Um aluno pode não ter turma e conta uma só vez
para o limite do plano. Numa instituição atribui o responsável da organização, num único método de
política, delegável. A área «Acompanhamento» está atrás de um módulo que não pertence a nenhum plano
e se concede pelos mecanismos existentes. Os textos são cifrados, nada entra na IA, e a exportação, o
restauro e o encerramento tratam os dados novos. **Por decidir:** se o professor da turma deve ver
acompanhamentos já terminados (hoje não vê), e a duração de uma concessão experimental.

**0.230.0 — incremento D (D6 a D10).** Os apoios do horário são as «outras atividades» que já
existiam, com participantes datados, modalidade e local; não há um segundo horário. O diário é a sessão
que já existia, com estado parcial, motivo de não realização, reagendamento, duração, próximos passos,
ligação às medidas ativas e um registo por aluno (presença e observação). O caminho habitual é um só
pedido sem campos. Uma sessão com alunos deixa de ser escrita pessoal: mantém a autoria e sobrevive à
saída do profissional numa instituição. O que os professores da turma leem é o que quem escreve
partilhou, item a item. Ficou decidido manter recusada a sobreposição de duas atividades do mesmo
professor, e o aviso de aula coincidente só para turmas lecionadas sem ser como observador.

**0.231.0 — incremento E (D10).** A área «Acompanhamento» abre numa visão geral construída sobre os
mesmos serviços do Painel do professor (agenda dos apoios a partir das sessões, pendências derivadas,
acontecimentos pessoais), com uma partição única: cada apoio aparece numa só secção. Não há contadores
guardados nem métricas de volume. O Painel do professor ganha só uma linha de entrada, e quem vive dos
acompanhamentos sem turmas deixa de ser empurrado para criar turmas ou perfis. **Fica com isto concluída a
primeira versão funcional (incrementos A a E).** Não há separador «Agenda e pendências»: as secções da
visão geral são a agenda e as pendências, e um segundo ecrã só as duplicaria.

**0.232.0 — ajustes à primeira versão.** Aplica as três decisões de 8.9 e quatro ajustes de uso. Os
acompanhamentos já terminados leem-se num só sítio (`AccompanimentNotice::previous`, com a regra de
quem lê em `StudentAccess` e o recorte do que foi partilhado em `SupportStudentSlice`): recolhidos na
«Evolução do aluno» e na ficha do aluno acompanhado, só leitura. No Horário e em Aulas e Sumários, a
sessão de um apoio com participantes abre o mesmo registo do Diário, pelo mesmo pedido, quando o
módulo está concedido; sem ele, a sessão abre o registo de sempre e não se serve nenhuma identificação
de aluno. A preparação do ano de quem só acompanha deixa disciplinas, turma e perfis num grupo
recolhido, «Só se for lecionar turmas». O botão de fechar dos diálogos ganha área de toque de 44 px no
telemóvel, e a vigência dos blocos do horário lê-se em datas portuguesas.

**0.233.0 — medidas do aluno (incremento F).** Uma medida pode ter como âncora a turma (como sempre) ou o
aluno num acompanhamento; é o mesmo registo de Estratégias e Medidas, com o mesmo formulário, enquadramento
legal pela data de início e revisões. Quem acompanha o aluno escreve; os professores das turmas leem o que
se aplica à sua disciplina (designação, estratégias, adaptações em aula e à avaliação), nunca o
fundamento nem as revisões; ninguém duplica. Uma medida de um acompanhamento terminado só se retoma por
ato expresso («Continuar esta medida»).

**0.234.0 — objetivos individuais e Diário com etiquetas** (contributo docente, decisões 3 e 4). Um objetivo
pertence ao aluno no contexto de um acompanhamento; observações datadas guardam autonomia e desempenho em
separado, sem pontuação global. As etiquetas do Diário são uma biblioteca pequena e própria (pessoal e do
sistema), porque a biblioteca pedagógica é por organização e as etiquetas pessoais têm de ser privadas; o
sumário gerado é composição determinística das seleções, nunca IA, e nunca apaga texto escrito. A apreciação
de um aluno numa sessão pode ser registada como observação do objetivo trabalhado, por ato expresso.

**0.235.0 — sínteses de avaliação** (contributo docente, decisão 5; P0 sem IA). A síntese reutiliza o motor
de relatórios com um tipo próprio, ancorado no aluno e no acompanhamento, mas nunca aparece em Relatórios. A
recolha respeita o mesmo ponto único de acesso (`StudentReadingTable`) e a composição é determinística: junta
factos e textos já escritos, não avalia. Como copia textos que no acompanhamento só existem cifrados, o
conteúdo das sínteses também se guarda cifrado. O autor que deixa de acompanhar o aluno mantém a leitura das
suas sínteses nos termos do histórico de acompanhamentos terminados.

**0.236.0 — ficha individual e horário do aluno** (contributo docente, decisão 5). Uma vista consolidada e
só de leitura, sem dados novos: reutiliza o ponto único de acesso e acrescenta-lhe uma linha para o horário
das turmas (lê-o quem leciona a turma). A deteção de sobreposições é um aviso, nunca uma decisão. Ficam
para decisão os contactos dos encarregados de educação, as atividades extraescolares e outros compromissos
(pela sensibilidade, quando revelam dados de saúde) e a leitura do horário curricular por quem acompanha sem
lecionar a turma.

**0.237.0 — bases da continuidade pedagógica** (EE19; ordem 6 do ajustamento). A transição é uma decisão,
não uma cópia: as medidas vindas de trás ficam por rever até uma decisão expressa, os objetivos continuam-se
um a um como objetivos novos ligados à origem, e a reatribuição só leva o que é institucional. Os rascunhos,
as etiquetas pessoais e o que nunca foi partilhado ficam com quem os escreveu.

**0.238.0 — consolidação do Acompanhamento e colaboração pedagógica** (contributo docente, decisões 5 a 8;
EE17, EE19 e E14; ordem 7 do ajustamento). A continuidade completa-se sem nada automático: os objetivos em
curso de um acompanhamento terminado ficam «Por rever» por derivação, as medidas «Adequada em parte» contam
como estratégias potencialmente úteis, com as suas limitações, e os apoios só passam numa reatribuição quando
quem reatribui os escolhe, «por agendar». A ficha ganha um perfil pedagógico do aluno — da organização, não de
uma turma — e quem acompanha lê os tempos de todas as turmas atuais do aluno. A caderneta, os pedidos e os
recursos assentam nas duas relações com o aluno que já existiam (§12.4 do modelo de domínio): a partilha
nomeia sempre uma relação, avaliada em cada leitura, e nunca abre leitura nova por si; um pedido lê-se por se
ser parte dele. Todos os relatórios passam a guardar-se cifrados. Os contactos dos encarregados de educação, a
delegação da reatribuição e a biblioteca institucional curada ficam como propostas por decidir (8.10).

**0.239.0 — articulação dos pedidos de colaboração com a avaliação** (E14; 1.3, pontos 3 e 5; 1.6). Os pedidos
passam a ligar-se ao trabalho de avaliação sem se tornarem condição dele. No aviso de adaptações de um elemento
de avaliação, quem pode pedir com a turma como contexto encontra, por aluno, «Pedir colaboração»: o formulário
abre com o tipo, o início da finalidade (texto determinístico, sem IA) e o prazo propostos a partir do elemento,
e o aviso passa a mostrar a quem pediu o estado dos seus pedidos. **A adaptação aplica-se independentemente da
resposta**, e a interface di-lo. O prazo deixa de ser só informação: é uma pendência derivada — etiqueta nas
listas e no pedido, contagem na «Visão geral» —, sem lembretes, sem emails e sem mexer na contagem da navegação.
O compromisso pode ser cancelado por quem o assumiu, com o motivo, e o prazo pode ser alterado ou retirado por
quem pede; cada gesto é um evento que as duas partes leem. A ligação ao elemento só a vê quem pede. O módulo, os
planos e as concessões não mudam.

**0.241.0 — regras dos pedidos a uma responsabilidade** (decisões de 2026-12-12, E14-2 e E14-7; 1.3, ponto 3).
Um pedido dirigido a uma responsabilidade deixa de depender do primeiro que responde: a indisponibilidade de um
detentor fica registada, com o motivo, e o pedido continua aberto aos restantes; só fecha quando todos os
detentores atuais a indicaram, ou quando quem pede o retira. O cancelamento de um compromisso devolve-o, do mesmo
modo, a quem mais detém a responsabilidade. Quem assumiu um pedido e deixou de acompanhar o aluno pode ainda
cancelar o compromisso, e só isso, para que o pedido não fique preso a quem já não o pode cumprir. Não há esquema
novo: tudo se deriva dos eventos que já existiam. As restantes decisões de 2026-12-12 — a entrada «Colaboração» e
as três modalidades de 1.3, ponto 6 — ficam registadas e por aplicar.

**0.242.0 — a entrada «Colaboração»** (decisão de 2026-12-12, E14-1; 1.3, pontos 4 e 6). O mecanismo passa a ser
transversal também no acesso: os pedidos de colaboração têm uma entrada própria no menu e deixam de depender da
área «Educação Especial e Inclusão», que continua a mostrá-los no seu contexto. A orientação comercial aplica-se
com duas capacidades — receber, responder, acompanhar compromissos e a modalidade individual em todos os planos;
iniciar pedidos diretos a outros profissionais no Pro e no Institucional —, sem plano novo e sem mexer em
preços, limites ou concessões. As capacidades chegam a quem já tem um plano sem alterar a versão que contratou
(ADR-0008, adenda de 2026-12-12). O que nasce de um acompanhamento continua a exigir a área. A **colaboração
direta entre contas pessoais não é implementada**: fica desenhada, com as condições de ativação, em
[colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md).

**0.253.0 — Horário, calendário e concretização dos pedidos** (decisões de 2026-12-12, E14-3 a E14-5; 1.3, pontos 3 e 5).
Um pedido pode ter um momento — o dia e, se quem pede quiser, as horas; a partir de um elemento de avaliação
propõem-se o dia do elemento e as horas da aula dessa turma. Quem recebe vê, só para si, se tem aula ou apoio
nesse momento: é um aviso, nunca uma recusa, e quem pede nunca vê o horário de quem recebe. Os compromissos
assumidos e os pedidos próprios abertos aparecem no calendário e no Painel no dia do momento ou do prazo, como
informação derivada dos pedidos — nenhum acontecimento é criado, nada fica duplicado nem desatualizado, e o
calendário não mostra alunos nem texto. Concluir pode indicar a data em que a intervenção ocorreu e, a quem
acompanha o aluno, uma sessão de apoio sua; quem pede lê a data e que foi concretizado numa sessão de apoio, sem a
abrir. Continua a não se criar nada ao concluir. O momento e a data da concretização viajam no backup pessoal
(esquema v46).

**0.254.0 — Colaboração direta entre contas pessoais, implementada e desligada** (decisões de 2026-12-12 e posteriores à
0.244.0; 1.3, ponto 6). Dois profissionais, cada um na sua conta pessoal, ligam-se por convite e aceitação (por
endereço ou por código) e trocam pedidos, respostas e compromissos com os mesmos estados, gestos e páginas dos pedidos
internos. O pedido vive num envelope que não pertence a nenhuma organização e não tem nenhuma ligação a alunos,
turmas ou registos de nenhuma das contas; o aluno é opcional e, quando existe, é só a identificação mínima que quem
pede escreve e pode alterar. Uma conta Base aceita, recebe, responde e propõe alternativas; uma conta Pro convida e
inicia. Os avisos por email dizem só que há um convite, um pedido ou uma resposta. Quando as duas pessoas são da
mesma instituição, a aplicação propõe o pedido da instituição, sem impedir o pessoal. Limites dos convites: 14 dias
de validade, 10 por dia, 20 à espera e 30 dias antes de repetir ao mesmo endereço; bloqueio silencioso; nenhuma
resposta revela se um endereço tem conta. A funcionalidade fica **desligada por chave** até estarem reunidas as
condições de ativação ([colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md), secção 9); a
exportação pessoal passa ao esquema v47.

**0.271.0 — Procurar colegas pelo nome** (decisão de 2026-12-14; 1.3, ponto 6). Quem pode convidar procura um professor
pelo nome e convida-o diretamente. Altera a opção anterior de não haver pesquisa de profissionais, com o limite que a
decisão fixou: só aparece quem o autorizar (desligado por omissão), só com o nome e uma informação profissional curta
que a própria pessoa escreve, e o convite continua a depender da aceitação. Não é uma rede social, um diretório
público nem um módulo novo ([colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md), secção 16).

### 8.9 Decisões de 2026-12-09 (consolidação) — Decidido

Respondem às duas questões deixadas «por decidir» em 0.229.0 e a uma terceira, sobre o aviso de apoio
por marcar. Registadas também em
[educacao-especial-decisoes.md](educacao-especial-decisoes.md#adenda-de-2026-12-09-consolidação).

1. **Acompanhamentos terminados continuam visíveis como história.** Os professores das turmas do aluno
   (observadores incluídos) e quem o acompanha hoje veem que houve acompanhamentos anteriores: quem,
   com que responsabilidade, de quando a quando, e a informação legitimamente partilhada — a nota
   partilhada e as observações e próximos passos partilhados item a item enquanto vigorava. Nunca o
   diário, observações por partilhar, a finalidade nem nada sensível. Consultar a história nunca dá o
   direito de agir sobre ela.
2. **Concessão experimental de 90 dias indicativos, renovável e revogável.** Renovar prolonga a partir
   do fim atual; revogar termina já. Quando a concessão termina nada pedagógico se apaga: a área fica
   indisponível e os dados seguem as regras normais de exportação, encerramento e conservação. Os
   planos não mudam. A concessão termina em indisponibilidade (`Locked`), não em só leitura: o estado
   só leitura existe hoje apenas para módulos que um plano deixou de incluir (ADR-0015 fixa que uma
   concessão expirada devolve a resposta do plano). Manter a área em leitura depois do fim é uma
   decisão por tomar.
3. **«Sem apoio marcado» só quando a responsabilidade implica sessões de apoio** — apoio direto e
   coadjuvação em sala. Uma só regra, `AccompanimentResponsibility::involvesSupportSessions()`; a lista
   é uma proposta que o responsável do produto pode alargar.

### 8.10 Decisões de 2026-12-10 — consolidação do Acompanhamento e colaboração pedagógica — Decidido

Decisões do responsável do produto de 2026-12-10, aplicadas na 0.238.0 (8.8). Registadas também em
[educacao-especial-decisoes.md](educacao-especial-decisoes.md#adenda-de-2026-12-10), com as propostas que
ficaram por decidir.

1. **Continuidade sem conclusões automáticas.** Um objetivo em curso cujo acompanhamento termina fica «Por
   rever» — derivado, nunca um estado guardado —; terminar não o conclui. As medidas cuja última revisão diz
   «Adequada em parte» contam como estratégias potencialmente úteis, com as limitações registadas; «Deixou de
   ser adequada» não conta. Numa reatribuição, quem reatribui escolhe os apoios que passam, e passam «por
   agendar», sem copiar horários. A competência de reatribuir fica numa só regra; a delegação fica como
   proposta documentada. Os controlos de toque têm 44 px.
2. **Ficha do aluno.** Um perfil pedagógico — interesses, potencialidades, atividades extraescolares —, do aluno
   e não de uma turma, cifrado; as atividades externas com dia e horas entram no horário do aluno; quem
   acompanha hoje lê o horário curricular, só os tempos, de todas as turmas atuais do aluno. As terapias e
   intervenções técnicas ficam só preparadas, e os contactos dos encarregados de educação não se implementam:
   ficam como proposta documentada ([domain-model.md §10.20](domain-model.md)).
3. **Relatórios cifrados em repouso**, todos, com comandos para cifrar e devolver a claro e um percurso de
   recuperação. A exportação pessoal leva os rascunhos de síntese do autor e a ligação de continuação dos
   objetivos. As etiquetas pessoais são privadas, mas o sumário que as usou é texto do professor e nunca se
   apaga por causa delas.
4. **Caderneta pedagógica partilhada**, distinta do Diário, do caderno da turma e dos lembretes, com três
   âmbitos escolhidos pelo autor registo a registo: «Só eu», «Equipa de acompanhamento» e «Professores do
   aluno». Nunca todos os professores da escola, nunca por propagação automática.
5. **Pedidos de colaboração (E14).** Tipos e estados fechados; a notificação é só uma contagem; numa conta
   pessoal os pedidos são externos e manuais (texto preparado, seguimento marcado à mão). Não são o
   procedimento legal de identificação da necessidade de medidas.
6. **Banco de recursos e estratégias (EE17).** Evolução da «Biblioteca» existente: pessoal, com partilha
   opcional com a escola, referido em objetivos e sessões, sem ficheiros, organizado por necessidades e nunca
   por diagnóstico.
7. **Disponibilização.** O módulo «Acompanhamento» continua fora de todos os planos e só se abre por
   concessão. As concessões experimentais são de 90 dias, renováveis e revogáveis, e o seu termo não apaga
   dados (confirma 8.9, ponto 2). O módulo não se disponibiliza a utilizadores reais sem as condições
   necessárias.
8. **Fora desta fase:** documentos oficiais automáticos, documentação clínica, portal da família, LIA
   especializada, anexos e IA.

---

## 9. Decisões complementares de consolidação (2026-12-08)

**Aprovadas a 2026-12-08**, depois de implementadas as aplicações pontuais das
secções 4 a 7 (0.217.0–0.222.0). Respondem a questões que essas secções deixavam
por decidir. A aplicação de cada uma regista-se em 9.9.

### 9.1 Observadores de uma turma — Decidido

Os observadores têm acesso de consulta à informação autorizada. Não podem:
editar ou arquivar a turma; inscrever, remover ou reativar alunos; importar
informação que altere dados da turma; criar ou alterar elementos de avaliação;
introduzir pontuações ou classificações; consolidar, retificar ou anular
momentos de avaliação; nem alterar informação pedagógica partilhada da turma.
Estas operações ficam reservadas ao titular e aos coprofessores autorizados,
respeitando as permissões específicas existentes. As restrições aplicam-se no
servidor e na interface. As funcionalidades estritamente pessoais, legítimas no
contexto da consulta, não são impedidas.

### 9.2 Turmas arquivadas — Decidido

Uma turma arquivada não aceita novas inscrições nem avaliações. Preservam-se a
consulta, a exportação autorizada e o acesso ao histórico. A reativação é
expressa e cabe a quem tem competência para ela. Rotas ou pedidos diretos não
contornam o estado de arquivo.

### 9.3 Arquivo de perfis e de versões — Decidido

Pode arquivar-se um perfil ou uma versão disponível, desde que: não se eliminem
dados históricos; as turmas existentes mantenham a versão atribuída; os
resultados anteriores não sejam afetados; os perfis arquivados não sejam
sugeridos para novas utilizações; e a recuperação ou reutilização seja expressa
e autorizada. As versões já utilizadas continuam imutáveis.

### 9.4 Reutilização entre anos letivos — Decidido

Simplifica-se a reutilização de perfis, critérios, ponderações, escalas e
configurações pedagógicas reutilizáveis. Nunca se transportam automaticamente
classificações, pontuações, registos pedagógicos ou dados de alunos. A
preparação do ano seguinte é um fluxo simples sobre os mecanismos existentes,
sem assistente obrigatório nem complexo. A transição de alunos com medidas de
suporte à aprendizagem e à inclusão terá regras próprias de continuidade e de
revisão: medidas e intervenções de Educação Especial não se renovam
indiscriminadamente (secção 8).

### 9.5 Quem aplica uma versão nova a uma turma — Decidido

No contexto pessoal, o professor titular autorizado. No contexto institucional,
o profissional expressamente autorizado, respeitando a titularidade dos perfis e
as competências existentes. Não se cria um sistema de papéis para isto. Enquanto
a autorização institucional não puder ser determinada com segurança, vale uma
regra restritiva. A pré-visualização do impacto e a confirmação expressa
mantêm-se.

### 9.6 Domínios removidos — Decidido

As pontuações históricas de um domínio removido são preservadas e apresentadas
no contexto da versão do perfil em que foram registadas. Não regressam
automaticamente ao cálculo atual, e os momentos históricos consolidados não são
recalculados nem alterados.

### 9.7 Navegação e Painel — Decidido

O Painel respeita o ano letivo selecionado e diz claramente em que contexto
está. O contexto mantém-se entre funcionalidades relacionadas. A estrutura dos
menus não muda; as melhorias são progressivas, e nenhuma obriga todos os
profissionais a trabalhar apenas através de turmas curriculares (8.1).

### 9.8 Configuração inicial — Decidido

Pedem-se só os elementos indispensáveis às funcionalidades pretendidas. A
configuração adapta-se progressivamente ao contexto pessoal ou institucional,
às permissões, às funções profissionais e às necessidades concretas. Não se
exige configurar turmas curriculares nem perfis de avaliação para
funcionalidades que deles não dependam. Os perfis profissionais da Educação
Especial não se implementam nesta fase.

### 9.9 Aplicação — Implementado

Regista-se aqui, por versão, o que cada decisão passou a ser no código.

**0.223.0 — 9.7 e 9.8.** O Painel resolve o ano uma só vez, pelo mesmo mecanismo do
seletor da barra superior, e todos os blocos do ano o seguem; quando não é o ano em
curso, uma faixa di-lo e oferece o regresso, e os blocos que são sobre o dia de hoje só
aparecem se hoje pertencer ao ano escolhido. A lista de preparação do ano passou de
porta a guia: os blocos aparecem logo que existe um ano letivo, e cada passo diz para
que serve — o ano letivo para tudo, disciplinas e turma para trabalhar com turmas, o
perfil só «Para avaliar». O próximo passo é sempre um que a pessoa pode executar. Fica
por decidir o que mostrar do dia e da semana num ano que não contém a data de hoje (a
dispensa da lista ficou decidida em 9.10).

**0.224.0 — 9.3 a 9.6.** Um perfil arquiva-se por uma marca própria e a versão disponível
pelo estado «arquivada», sem tocar no conteúdo da regra; as turmas mantêm a versão que
têm, e o que é arquivado deixa de ser sugerido e é recusado pelo servidor em atribuições
novas. A recuperação é um ato expresso de quem gere os perfis. «Preparar este ano letivo»
é uma página única e facultativa sobre a reutilização que já existia; só leva perfis.
Aplicar uma versão nova cabe só ao titular da turma, nos dois modelos — regra restritiva
(a delegação futura ficou diferida, 9.10). As pontuações de um domínio removido
aparecem identificadas com a versão em que foram usadas e ficam fora do cálculo atual; os
momentos consolidados não mudam.

**0.225.0 — 9.1 e 9.2.** A política da turma é o único sítio onde se diz quem escreve:
consultar inclui os observadores; alterar dados partilhados exclui-os; inscrever, avaliar e
registar exigem ainda que a turma não esteja arquivada, e a recusa diz porquê. Uma matriz de
testes percorre todas as rotas de escrita por papel, e um teste de guarda falha se aparecer
uma rota nova por classificar. O caderno e os lembretes pessoais continuam disponíveis a
quem observa. O restauro de cópias respeita o papel na turma e o arquivo. As escritas
partilhadas que ficaram abertas numa turma arquivada, e a retificação de classificações,
foram decididas a 2026-12-09 (9.10) e aplicadas na 0.226.0.

**0.226.0 — decisões de fecho (9.10).** Uma turma arquivada só se consulta, exporta e tem
histórico: «alterar dados partilhados da turma» (`update`) e as portas das aulas, dos
grupos e do horário recusam-na com a razão legível, e a interface deixa de oferecer o que
recusam, mantendo tudo legível (o horário e os grupos aparecem em modo de leitura). Ficam
abertos: reativar; retificar uma classificação já publicada, pela sua própria autorização,
sem reativar; desistir de uma operação pendente do próprio utilizador; a eliminação
definitiva; o que é estritamente pessoal; e as exportações. A aplicação de versões do
perfil não muda (só o titular). A lista «Prepare o ano letivo» pode ser dispensada quando
há ano letivo, e volta a pedido, por ano. A lista global de elementos de avaliação segue o
ano letivo escolhido na barra superior, com «todos os anos» a um clique, como as turmas. As
permissões de várias turmas leem-se numa só consulta.

**0.268.0 — «Preparar este ano letivo» alargada (9.4).** A página passa a ter três blocos
facultativos, uma só confirmação e uma só transação: perfis (o mecanismo de sempre),
sequências de aulas pessoais (copiadas, com as originais preservadas, só o modelo
reutilizável) e turmas em preparação sem alunos (disciplina, ano de escolaridade sugerido
+1 se numérico, designação). Cada bloco exige a sua permissão e o seu módulo; a identidade
de uma sequência (disciplina e nome) e de uma turma (ano, disciplina e designação) recusa o
conjunto quando já existe. A turma só fica associada a um perfil do próprio ano de destino
quando a escolha é inequívoca. Arquivar as turmas do ano anterior e trazer alunos para as
turmas novas ficam de fora. O Painel oferece a ligação num ano ativo, posterior a outro, que
ainda não tem turmas do professor nem perfis.

**0.272.0 — Trazer alunos de uma turma anterior (9.4).** Numa turma normal sem alunos, o
professor escolhe uma turma sua de um ano anterior e marca, um a um ou em conjunto, quem
transita (ninguém vem marcado). O aluno é o mesmo: reutiliza-se a identidade e cria-se só
uma inscrição nova, pelo caminho das turmas de apoio. O ano anterior fica intacto e não
viaja nenhuma classificação, falta, registo, medida ou objetivo; a continuidade de medidas
e objetivos faz-se pelos mecanismos de revisão existentes. Sem novos papéis: quem pode
inscrever na turma de destino e leciona (sem ser observador) a de origem.

### 9.10 Decisões de fecho (2026-12-09) — Decidido

**Aprovadas a 2026-12-09**, a fechar o que 9.2, 9.5, 9.7 e 9.8 deixaram por decidir.
A aplicação regista-se em 9.9 (0.226.0).

**Turma arquivada.** Uma turma arquivada destina-se à consulta, à exportação
autorizada e ao histórico. Não aceita escritas pedagógicas ou administrativas
correntes: edição da turma, aulas e sumários, assiduidade, caracterização, medidas e
estratégias, novas avaliações, inscrições nem qualquer outro registo pedagógico
partilhado. A recusa aplica-se no servidor e na interface, com uma mensagem legível, e
a saída é a reativação, um ato expresso. Mantêm-se disponíveis: a reativação; a
retificação de uma classificação já publicada, que continua a ser possível sem
reativar a turma, com a autorização própria, a justificação obrigatória e o registo de
auditoria, e nunca a um observador; o que é estritamente pessoal (caderno, lembretes,
sequências, atividades, relatórios do próprio); a desistência de uma operação pendente
do próprio utilizador, que só apaga dados temporários; a eliminação definitiva nas
regras de retenção; e as exportações. Os processos automáticos continuam a não tocar
nas turmas arquivadas.

**Aplicar uma versão do perfil.** Sem alteração: só o titular, nos dois modelos. A
delegação futura (coprofessores, responsável da organização ou função delegada)
definir-se-á mais tarde, em conjunto com as funções profissionais e institucionais.

**Lista «Prepare o ano letivo».** Havendo um ano letivo no contexto, pode ser
dispensada, e continua acessível por uma ligação discreta; sem ano letivo não se
dispensa, porque é o único conteúdo. A preferência é por pessoa, organização e ano
letivo: um ano novo volta a mostrá-la. Quando tudo está feito, desaparece sozinha.

**Elementos de avaliação.** A lista global segue o ano letivo escolhido na barra
superior, com a possibilidade de consultar os outros anos, como acontece nas turmas;
os filtros só oferecem valores do ano em vista.

## 10. Presença pública, posicionamento e internacionalização (2026-12-16)

**Aprovadas a 2026-12-16** (frente E22). Condicionam o site público, os textos de
apresentação do produto e a estratégia de pesquisa orgânica. A aplicação regista-se
no CHANGELOG, a partir da 0.280.0.

### 10.1 Identidade pública — Decidido

- O Lapispro apresenta-se como uma **plataforma de apoio aos professores na
  organização e gestão do trabalho letivo** (H1 desde 2026-12-18; antes «de apoio ao
  trabalho dos professores»): uma ferramenta de trabalho profissional, não uma campanha. O
  site é institucional e informativo, não predominantemente comercial.
- **Duas assinaturas complementares, nenhuma substitui a outra** (2026-12-17):
  «A tecnologia apoia. O professor transforma.» é a assinatura institucional
  (filosofia do Lapispro; na aplicação junto ao logótipo e no rodapé do site);
  «Avaliar. Compreender. Agir.» traduz o ciclo de trabalho pedagógico (destaque
  na página inicial e, quando pertinente, nas funcionalidades). Nenhuma é o título.
- A página principal tem conteúdo público e indexável. Não se reduz a um formulário
  de autenticação, mas o **acesso à conta** e a **informação sobre o produto** são
  claramente distintos.
- Mostra-se a aplicação real, com dados fictícios, em vez de fotografias genéricas.
- Preços e condições comerciais ficam na página de planos.
- Cada página explica o que o professor consegue fazer e o benefício concreto para o
  seu trabalho, em vez de enumerar funcionalidades.

### 10.2 Verdade funcional — Decidido

- A apresentação reflete a dimensão funcional completa do produto: avaliação, turmas
  e alunos, acompanhamento pedagógico, organização do trabalho docente, Educação
  Especial e Inclusão, colaboração e inteligência artificial.
- Só se descreve o que está desenvolvido. Uma funcionalidade desligada por omissão ou
  ainda por validar não se anuncia como disponível.
- A apresentação funcional não se confunde com as condições de acesso: uma área pode
  ser apresentada pelo que faz sem se prometer a sua inclusão num plano que não a
  disponibiliza.
- **Inteligência artificial:** é uma capacidade relevante do produto e apresenta-se
  como tal, com o princípio de sempre: a IA apoia, o professor decide. As páginas
  públicas não nomeiam fornecedores; esses vivem na lista de subcontratantes e na
  Política de Privacidade.
- **Educação Especial e Inclusão:** é uma área funcional e estratégica, com página
  própria e relevância igual às restantes. Separam-se as capacidades pedagógicas
  transversais (acompanhamento de alunos com ou sem turma, objetivos, apoios e
  horários, responsabilidades dos profissionais, colaboração) do enquadramento
  legislativo especificamente português.

### 10.3 Posicionamento internacional — Decidido

- **Portugal é o mercado prioritário, não o exclusivo.** Outros países e comunidades
  de língua portuguesa estão contemplados no posicionamento.
- O que é universal apresenta-se como capacidade do produto: perfis de avaliação,
  escalas e níveis, domínios, ponderações, períodos ou semestres, calendário do ano.
- O que é português apresenta-se como específico: integrações com o Inovar e o
  Intuitivo, catálogo legal da inclusão, terminologia como «direção de turma» ou
  «conselho de turma».
- Não se afirma compatibilidade com sistemas educativos cuja adequação não tenha sido
  verificada.
- Traduções e adaptações legislativas a outros países exigem decisão própria.
- Os endereços públicos atuais são a versão em português de Portugal, sem prefixo de
  idioma. Uma variante futura entra com prefixo próprio e `hreflang`, sem alterar os
  endereços existentes.

### 10.4 Pesquisa orgânica — Decidido

- Uma página por intenção real de pesquisa. Não se criam páginas só para palavras-
  -chave, nem conteúdos em massa, nem repetição artificial.
- As expressões relevantes surgem naturalmente nos títulos, textos, exemplos e
  ligações internas.
- Os guias e recursos publicam-se pela qualidade, pertinência e utilidade, não por
  calendário.
- Os endereços públicos já indexados preservam-se. Um redirecionamento permanente só
  se usa quando for indispensável.
- As áreas privadas e os dados dos utilizadores ficam fora do índice.

### 10.5 Porta de entrada e identidade visual (2026-12-17) — Decidido

- A página inicial é **primeiro a porta de entrada** de quem já usa a aplicação e só
  depois a apresentação institucional. A hierarquia é inequívoca, em computador e
  telemóvel: 1) **Entrar na aplicação**; 2) **Conhecer as funcionalidades**;
  3) **Criar conta**, discreta. No cabeçalho, «Entrar» é o botão principal. Não se
  repetem apelos à criação de conta pelas secções; a página de planos é a exceção,
  porque é onde a conta faz sentido.
- Os destaques junto às ações são institucionais, sem promessas absolutas: «Plano Base
  gratuito», «Privacidade desde a conceção», «Autonomia pedagógica do professor».
- **Cor:** o azul é a cor institucional. O amarelo do logótipo (`#f9b04e`, a mesma
  tonalidade do ficheiro original) usa-se pontualmente e só em elementos gráficos
  (barras antes dos títulos de secção, sublinhados, ícones decorativos, separadores).
  Nunca como cor de texto corrido nem em grandes superfícies: sobre branco não tem
  contraste para texto.
- Os logótipos não se alteram (símbolo, tipografia, cores, proporções), nem a
  identidade visual da aplicação.
- O tom procurado: institucional sem ser formal, profissional sem ser frio, acolhedor
  sem ser informal, moderno sem excessos decorativos, centrado na autonomia
  pedagógica do professor.
- **Simplificação da entrada (2026-12-18).** O primeiro ecrã da página inicial tem um
  único H1, «Plataforma de apoio aos professores na organização e gestão do trabalho
  letivo», em dois tamanhos (a primeira parte maior, a segunda menor), sem parágrafo
  introdutório. «Professores» mantém o sublinhado amarelo e «Avaliar. Compreender.
  Agir.» mantém-se por cima. O acesso à aplicação é o elemento com mais destaque e a
  captura fica à direita, centrada verticalmente. Os três destaques ficam discretos
  e a ligação para criar conta não repete «gratuita». Não há cartões de factos por
  baixo: o que diziam está nas páginas de funcionalidades, segurança e planos.
- **A IA não entra no título nem no texto de abertura** (título da página, descrição
  para os motores de busca e partilha social incluídos). Continua nas secções que a
  explicam.
- **Visão integrada (2026-12-18).** A seguir à zona de entrada, a página inicial
  apresenta «Uma visão integrada do trabalho pedagógico» em quatro áreas
  (planeamento e organização; avaliação das aprendizagens; acompanhamento e inclusão;
  colaboração entre professores), cada uma com uma frase e ligações para as páginas de
  funcionalidades. Sem cartões grandes, slogans nem repetições. As particularidades do
  cálculo da avaliação (estados de cada resultado, o que sai do denominador, data de
  entrada na turma, confirmação pelo professor) dizem-se uma só vez, com rigor, em
  /funcionalidades/avaliacao. A IA aparece como apoio transversal ao professor.

---

## 11. Frentes estratégicas E16–E22 e orientação da E17

**Aprovado a 2026-12-16.** Aplica-se aos dois modelos. Esta secção só regista o que foi aprovado; o que está
implementado consta de [status.md](status.md) e do [CHANGELOG](../CHANGELOG.md).

### 11.1 As frentes — Decidido

| Frente | Âmbito | Estado |
|---|---|---|
| **E16** | Produtividade docente: redução de tarefas repetitivas, operações em grupo e reutilização de informação. | Orientação aprovada; sem implementação própria |
| **E17** | Avaliação para a aprendizagem: articulação entre avaliação, evidências, estratégias, medidas, monitorização e reavaliação (11.2 a 11.5). | Orientação aprovada; primeiro bloco em implementação |
| **E18** | Acompanhamento integral do aluno. | Orientação aprovada; sem implementação própria |
| **E19** | Comunicação pedagógica. | Orientação aprovada; sem implementação própria |
| **E20** | Organização do trabalho docente: evolução do Painel do Professor, indicadores operacionais e acessos diretos às tarefas. | Orientação aprovada; sem implementação própria |
| **E21** | Evolução institucional. | Orientação aprovada; sem implementação própria |
| **E22** | Identidade pública, posicionamento e SEO. | Registada na secção 10 |

**Como se coordenam.** Cada frente é dona do seu âmbito e reutiliza o que as outras já construíram: nenhuma cria um
segundo motor de avaliação, um novo sistema de medidas nem um módulo paralelo de acompanhamento. Quando uma
funcionalidade toca duas frentes, fica na que é dona do dado e a outra apenas a liga. As versões e as publicações
coordenam-se entre sessões.

#### Necessidades registadas na E16 — Em estudo

As duas necessidades estão integradas na E16; as soluções estão em estudo e nada está aprovado para implementar.

1. **Distribuir de forma mais prática as ligações de autoavaliação.** Estudar alternativas à entrega manual de ligações
   individuais, como cartões com código QR ou uma ligação comum por turma com autenticação individual simples, sem
   permitir a um aluno aceder às autoavaliações de outros.
2. **Tornar evidente a continuidade da avaliação entre semestres até à classificação final.** Verificar o percurso do
   professor, a ajuda no próprio local e a distinção entre resultado do semestre, avaliação contínua, desempenho
   acumulado e classificação final, sem reformular o motor de cálculo nem reabrir decisões aprovadas.

Critério comum: facilidade de utilização para quem tem pouco tempo para explorar a aplicação.

### 11.2 E17: o ciclo e as suas fronteiras — Decidido

O ciclo é **avaliar → compreender → intervir → monitorizar → reavaliar**, para ajudar o professor a usar os
resultados da avaliação na orientação do ensino, e não apenas no cálculo de classificações. Parte do que existe:
as leituras da Análise Avançada, as «Estratégias e Medidas» com as suas revisões, a autoavaliação, o Diário e o
planeamento. A E17 acrescenta ligações, não módulos.

Três categorias nunca se confundem, nem no dado nem no texto: o **resultado observado**, a **interpretação
pedagógica** e a **decisão do professor**. Nenhuma relação de causalidade entre uma intervenção e a evolução das
classificações é estabelecida automaticamente, nenhuma decisão pedagógica é automatizada e nenhum rótulo é
atribuído a alunos.

### 11.3 E17: princípios — Decidido

1. **Estratégia corrente não é medida formal.** Uma dificuldade observada pode justificar uma intervenção
   pedagógica simples, sem formalização desnecessária.
2. **A seleção de alunos não se limita ao que está abaixo do nível positivo.** O professor também seleciona alunos
   para consolidação, aprofundamento ou enriquecimento, com critérios que respeitam a escala e o modelo de avaliação.
3. **A âncora de leitura preserva a evidência** que fundamentou a decisão (origem, data e valores relevantes). Uma
   alteração posterior dos resultados não reescreve o passado em silêncio. Reutiliza os momentos consolidados quando
   existem e guarda só a informação adicional indispensável.
4. **As comparações respeitam** a comparabilidade dos resultados, a composição dos grupos, os alunos sem dados e as
   alterações dos critérios. A evolução observada não é prova de causalidade.
5. **Não se inferem dificuldades em aprendizagens específicas** a partir de resultados genéricos de um domínio.
6. **O percurso é facultativo, simples e integrado.** Nenhuma etapa obrigatória é acrescentada ao trabalho habitual.
7. **Permissões e direitos funcionais dos planos ficam como estão.** Nenhuma alteração comercial.
8. **Nada depende da IA.** Pode vir a apoiar a interpretação e a redação; o professor decide sempre.

### 11.4 E17: propostas aprovadas — Decidido

| # | Proposta | Estado |
|---|---|---|
| P2 | A medida guarda a observação que a motivou (âncora de leitura) | Primeiro bloco, em implementação |
| P1 | Da análise de resultados à medida ou à estratégia, com a seleção de alunos pronta | Primeiro bloco, em implementação |
| P3 | Comparação antes/depois no domínio visado, sem veredicto | Primeiro bloco, implementada na 0.288.0 (nas medidas com âncora); por publicar |
| P5 | Apreciação fundamentada da eficácia, apoiada no que já se regista | Primeiro bloco, implementada na 0.288.0; por publicar |
| P4 | Alunos com necessidades ou propósitos semelhantes para uma intervenção comum | Orientação para evolução posterior |
| P6 | Autoavaliação ao lado do resultado, só para quem leciona a turma | Orientação para evolução posterior |
| P7 | Síntese em três colunas: observado, interpretado, decidido | Orientação para evolução posterior |
| P8 | Leitura por item ou aprendizagem, só quando os dados o permitirem | Orientação para evolução posterior |

### 11.5 E17: o que esta orientação não é — Decidido

Não cria um segundo motor de avaliação, não substitui o catálogo de medidas, não classifica alunos, não conclui sobre
a eficácia de uma estratégia e não obriga o professor a nenhum passo novo. As propostas posteriores só se
implementam depois de o primeiro bloco estar publicado e de ser conferido o seu uso.

---

## 12. Informação sensível relevante para a intervenção pedagógica

**Aprovado a 2026-12-16.** Frente de evolução do módulo «Educação Especial e Inclusão», aplicável aos dois modelos.
**Não implementada nem disponível.**

Análise de armazenamento e proteção, e avaliação de impacto de referência: [protecao-dados-estrategia.md](protecao-dados-estrategia.md) e [aipd-dados-alunos.md](aipd-dados-alunos.md).

### 12.1 Orientação — Decidido

Permitir aos professores, incluindo os que têm conta individual, o registo reservado de informação sensível relevante
para a intervenção pedagógica, incluindo diagnósticos, sem depender da adesão comercial da escola.

1. A autorização institucional é distinta da adesão comercial da instituição.
2. O professor responde pela legitimidade, necessidade, pertinência e exatidão do que regista, e aceita uma
   declaração específica de responsabilidade profissional, registada e versionada.
3. As obrigações legais do Lapispro são cumpridas pelo Lapispro e não se transferem para o utilizador.
4. Cifragem, acesso restrito, rastreabilidade e confidencialidade.
5. Esta informação está excluída dos serviços de IA, em absoluto.
6. Reutilizam-se ao máximo os mecanismos existentes, com simplicidade e sem burocracia desproporcionada.

O tratamento de dados reais deste tipo só é disponibilizado quando estiverem reunidas as condições necessárias. Até lá,
mantém-se a regra de não escrever diagnósticos nos campos comuns.
