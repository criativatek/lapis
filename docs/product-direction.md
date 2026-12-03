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
6. **No modelo pessoal**, sem comunicação direta entre contas, deve ser possível
   organizar estas necessidades, preparar comunicações externas e registar o
   respetivo acompanhamento.
7. A partilha respeita a autoria, as responsabilidades profissionais, as
   permissões e o princípio da minimização dos dados.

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
- **Processo individual do aluno** como unidade de trabalho do acompanhamento,
  com profissionais associados.
- **Suporte ao Plano de Desenvolvimento Integral** e aos mecanismos de
  articulação previstos na redação atual do regime.
- **Equivalente pessoal da colaboração:** lista de necessidades de articulação,
  texto de comunicação para copiar e enviar por fora, e registo do seguimento —
  no espírito do que já existe para a mensagem do Inovar nos Registos.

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
  Educação Especial, sem instituição): são registos independentes; como se
  articula sem comunicação entre contas e sem duplicar dados pessoais
  indevidamente.
- **Planos:** que parte do acompanhamento individual é Base, Pro ou
  Institucional. Os planos não mudam com esta orientação.
- **Notificações:** não existe hoje um mecanismo transversal; existe o sino do
  Suporte e os alertas do Painel. Reutilizar, alargar ou criar.
- **Categorias especiais de dados:** que dados de saúde ou equiparados entrariam,
  com que fundamento, e se alguma vez saem para a IA. Liga-se aos pontos por
  validar em [legal.md](legal.md) (dados de menores, categorias especiais em
  texto livre, repartição responsável/subcontratante).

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

- **Em que categoria cai cada tipo de dado existente.** As quatro categorias de
  2.1 ainda não estão atribuídas a notas privadas das aulas, caderno da turma,
  comentários nos elementos de avaliação, registos pedagógicos, caracterização e
  medidas.
- **Substituição temporária:** que papel tem o substituto na turma, o que
  acontece ao acesso do titular durante a ausência, e como termina.
- **Quem inicia e quem autoriza** uma substituição numa instituição, dado que
  hoje a pertença à organização não tem papéis além do responsável.
- **Regresso do titular:** o que lhe é mostrado do período de ausência, e se o
  substituto mantém algum acesso depois.
- **Transmissão entre contas pessoais:** a exportação pessoal é por professor e
  não por turma, e o restauro é aditivo, exige plano Pro e não atribui autoria a
  quem importa. Uma transmissão por turma é um pacote novo, uma variante da
  exportação existente, ou só documentação?
- **Fundamento para transmitir dados de alunos** de uma conta pessoal para outra,
  sem instituição que o enquadre. Requer validação jurídica.
- **Planeamento e atividades futuras:** as sequências de aulas não viajam hoje
  na exportação pessoal.

### 2.5 Ligações ao que já existe

Pontos de partida conhecidos; nenhum foi reavaliado para este registo.

| Tema | Onde está hoje | Relevância |
|---|---|---|
| Reatribuição de turmas | [membership-lifecycle.md](membership-lifecycle.md) («Class reassignment»), página «Turmas a Reatribuir» | Já existe para turmas que ficaram sem professor quando um membro sai ou é removido. É um estado derivado, definitivo, e não cobre a ausência temporária nem o regresso. Não fica registo de quem lecionava a turma antes: a ligação professor–turma é removida sem histórico, o que o princípio da responsabilidade delimitada no tempo (ponto 8 de 2.1) terá de resolver. |
| Papéis na turma | Titular, coprofessor, observador | Base provável para o acesso de um substituto. |
| Lembretes pessoais das aulas (antes «Notas privadas») | Issue #76, resolvida na 0.203.0; [domain-model.md §10.6](domain-model.md) | Cada professor tem os seus, e só ele os lê; a reatribuição da turma não os transfere. Resolvido independentemente da substituição (ponto 9 de 2.1): um substituto não recebe os lembretes do titular. |
| Dados reservados ao autor | Caderno da turma, sessões das «Outras atividades», sequências, especificação da greve, comentários nos elementos | Já são do autor; falta decidir o que acontece a cada um numa substituição. |
| Exportação e restauro pessoais | [backup-schema.md](backup-schema.md), [data-import.md](data-import.md) | O mecanismo mais próximo de uma transmissão entre contas; lacunas conhecidas nas issues #61 e #66. |
| Partilha de configuração | «Partilhar / Importar configuração» (Pro) | Precedente de um pacote transmitido entre contas, limitado a configuração e sem dados de alunos. |
| Documentos da turma | [reports-class-documents.md](reports-class-documents.md), «Preparar reunião» | Material de consulta já gerável por turma; ponto de partida para a síntese de transição. |
| Autoria no restauro | [adr/0018-rectification-of-published-classifications.md](adr/0018-rectification-of-published-classifications.md) | Regra já assumida: a autoria nunca passa para quem importa. |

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
