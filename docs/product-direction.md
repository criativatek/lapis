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
| Autoria e titularidade | Issue #76 (notas privadas das aulas sem titular); [adr/0018-rectification-of-published-classifications.md](adr/0018-rectification-of-published-classifications.md) | A #76 é o primeiro caso em que o princípio 7 obriga a decidir um modelo de titularidade. |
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
