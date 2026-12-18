# Educação Especial e Inclusão — arquitetura proposta

Documento de trabalho da E13, pedido pelo
[referencial funcional](educacao-especial-referencial-funcional.md) («Trabalho solicitado», ponto 4).
Parte da [matriz de lacunas](educacao-especial-matriz-de-lacunas.md) e da
[validação legislativa](educacao-especial-validacao-legislativa.md); o faseamento está no
[roadmap](educacao-especial-roadmap.md) e o que precisa de aprovação em
[decisões a aprovar](educacao-especial-decisoes.md).

**Estatuto: APROVADA a 2026-12-09**, com os ajustamentos registados em
[decisões aprovadas](educacao-especial-decisoes.md#decisões-aprovadas) e na secção 10 deste documento,
que prevalecem sobre o texto anterior onde diferirem. Em implementação nos incrementos A a E. Os nomes
de entidades são nomes de trabalho.

Data: 2026-12-09, sobre o código da 0.225.0.

---

## 1. O problema, numa frase

Tudo o que a aplicação sabe sobre um aluno está preso ao par **aluno × turma que eu leciono**. Um
docente de Educação Especial acompanha alunos que não são de turmas suas, ao longo de vários anos,
com várias pessoas à volta. A arquitetura tem de abrir essa segunda forma de chegar a um aluno sem
criar uma segunda aplicação dentro da primeira.

## 2. Princípios de desenho

Decorrem do referencial, de [product-direction.md](product-direction.md) (secções 1, 2, 4, 8 e 9) e das
restrições encontradas na auditoria.

1. **Um só aluno.** Reutiliza-se a entidade de aluno existente (identidade cifrada, pseudónimo). Não
   se cria um «aluno de Educação Especial».
2. **Uma só espinha para a E13, a E14 e a E15.** Acompanhamento individual, colaboração entre
   profissionais e continuidade pedagógica assentam na mesma ligação profissional–aluno, datada e
   auditada. Três módulos independentes duplicariam essa ligação três vezes.
3. **Estender antes de criar.** Horário, sessões, medidas, registos, relatórios, Painel e exportação
   já existem; a matriz diz, área a área, o que se estende. Só se cria o que não tem onde viver.
4. **A segunda via de acesso é única e explícita.** «Só as minhas turmas» continua a valer. O acesso
   por acompanhamento decide-se num único sítio, é testado por matriz de rotas e nunca é uma pesquisa
   aberta à organização nem uma extensão das competências do responsável.
5. **Menor privilégio por tipo de informação.** Acompanhar um aluno não dá acesso a tudo o que os
   professores das suas turmas escreveram. Lê-se o necessário, por regra aprovada, testada por tipo.
6. **A lei é um parâmetro, não um nome de tabela.** Designações de instrumentos, estruturas, prazos e
   listas de medidas vêm do enquadramento legal versionado. Nenhuma entidade ou coluna se chama PDI,
   RTP, PEI, ELAI ou Gestor.
7. **Trabalho diário primeiro, documento depois.** O registo de uma sessão de apoio tem de custar
   segundos. Os documentos produzem-se a partir do que já foi registado.
8. **Sem artifícios.** Um docente de Educação Especial não cria turmas curriculares fictícias,
   disciplinas inventadas nem perfis de avaliação para poder trabalhar.
9. **Privado continua privado.** Lembretes e notas pessoais nunca mudam de dono, nem numa
   reatribuição.
10. **Segurança desde o esquema.** Texto sensível novo nasce cifrado; ligações nascem com início, fim
    e autor; o que é novo entra na exportação, no restauro e no encerramento de conta desde o primeiro
    dia.

## 3. A peça nova: o acompanhamento

**Acompanhamento** (nome de trabalho) é a ligação entre **um profissional e um aluno numa
organização**, com data de início, data de fim, quem a criou e um tipo de responsabilidade. Faz duas
coisas, e são as duas que hoje faltam:

- **É a segunda origem de acesso** a um aluno, a par da turma lecionada.
- **É a âncora** do que se regista sobre o aluno e não pertence a nenhuma turma (apoios, diário,
  objetivos, mais tarde medidas e documentos do processo).

```
Aluno (existente) ──< Inscrição >── Turma ──< Professores da turma (titular, coprofessor, observador)
   │                                              (via existente: «as minhas turmas»)
   │
   └──< Acompanhamento >── Profissional          (via nova: «os alunos que acompanho»)
            │   início · fim · criado por · tipo de responsabilidade · estado
            │
            ├── participações em apoios do horário  ──> sessões (presença, nota individual)
            ├── objetivos e observações              (fase posterior)
            ├── medidas sem turma                    (fase posterior)
            └── documentos do processo               (fase posterior)
```

### 3.1 O que o acompanhamento é e não é

| É | Não é |
|---|---|
| Uma atribuição datada e auditada, criada por quem tem competência | Um papel do utilizador nem um «perfil de Educação Especial» |
| Acumulável: o mesmo professor leciona turmas e acompanha alunos, na mesma conta | Uma nova conta ou um novo tipo de organização |
| Revogável: terminar corta o acesso no pedido seguinte e fica na história | Uma ligação que se apaga sem rasto |
| O sítio onde uma responsabilidade legal se regista como **tipo** («coordena o plano», por exemplo) | Uma tabela «gestores» nem «equipas» |

O tipo de responsabilidade é um vocabulário curto e configurável (por exemplo: apoio direto,
coadjuvação, coordenação do plano, consulta). O **Gestor de Apoio à Inclusão** do Decreto-Lei n.º
208/2026 é, na lei, uma atribuição por aluno e acumulável, preferencialmente do diretor de turma:
cabe aqui como um tipo de responsabilidade cuja designação vem do enquadramento legal em vigor, e não
como perfil profissional.

### 3.2 Nos dois contextos

| | Conta pessoal | Instituição |
|---|---|---|
| Quem cria o acompanhamento | O próprio | Quem tiver competência — proposta: o responsável da organização, num único método de política, delegável mais tarde |
| De onde vem o aluno | De uma turma sua, ou criado diretamente **sem inscrição** | Da organização, escolhido por quem atribui; o profissional não pesquisa alunos da organização |
| O que o profissional vê de outras turmas | Não há outras turmas | Só o que a regra de leitura permitir (3.3) |
| Colaboração | Preparar uma comunicação e registar o seguimento, sem partilha de dados | Fase posterior, entre contas |
| Identificação do aluno | A decidir: nome, ou só pseudónimo/iniciais | Nome (a instituição é a origem) |

Na conta pessoal passa a ser possível ter um aluno **sem inscrição em turma**: é a alteração que
dispensa a turma fictícia. Tem três consequências que a especificação resolve à cabeça: o limite de
alunos ativos do plano passa a contar inscrições ativas **ou** acompanhamentos ativos; o diretório e a
exportação passam a partir de «turmas ∪ acompanhamentos»; e o encerramento de conta elimina também
estes dados.

### 3.3 Regra de leitura

O acesso decide-se numa política de aluno com uma única pergunta — *este utilizador leciona uma turma
do aluno, ou tem um acompanhamento vigente?* — e uma tabela de leitura por tipo de dado:

| Informação | Quem a escreveu | Lida por quem acompanha |
|---|---|---|
| Identificação mínima, turma, ano, disciplina | A turma | Sim |
| Medidas ativas do aluno (designação, nível, estado, datas) e adaptações à avaliação | A turma | Sim — é a razão de ser do acompanhamento |
| Apoios, diário, objetivos do acompanhamento | O próprio profissional | Sim |
| Resultados, classificações, pauta | A turma | **Por decidir** (proposta: não na 1.ª versão) |
| Registos, comentários por elemento, caracterização | Cada professor da turma | **Por decidir** (proposta: não na 1.ª versão) |
| Caderno, lembretes, notas privadas | O autor | Nunca |

E em sentido inverso, o que o profissional regista no acompanhamento **não aparece** aos professores
das turmas do aluno sem uma regra de partilha aprovada.

Abrir a ficha de um aluno acompanhado e exportar um documento do acompanhamento deixam um evento de
auditoria sem conteúdo (quem, quando, que tipo). Não se audita toda a leitura da aplicação: só o que
for classificado como especialmente sensível.

## 4. O que se reutiliza e como se estende

| Necessidade (referencial) | Mecanismo existente | Extensão proposta | Novo |
|---|---|---|---|
| EE01 Perfil | Pertença a várias organizações; política única por habilidade | Política de aluno alargada | **Acompanhamento** |
| EE03 Lista transversal | Diretório de alunos | Predicado «turmas ∪ acompanhamentos»; filtros «acompanhados por mim» e «com medidas» | — |
| EE04 Ficha individual | «Evolução do aluno», caracterização, medidas, registos | Página do aluno como índice de leitura, por separadores, sobre os serviços existentes | Separador do acompanhamento |
| EE05 Medidas | Estratégias e Medidas com catálogo legal versionado | Fim de vigência; decisão na revisão; mais tarde, âncora no acompanhamento em vez da turma | — |
| EE06 Adaptações curriculares | Medida ACNS/ACS | Bloco de texto opcional, quando houver documento de destino | — |
| EE07 Adaptações à avaliação | Medidas da família «adaptação à avaliação» | Leitura derivada: aviso no elemento e lista operacional da turma | — |
| EE08 Horários e apoios | «Outras atividades» do horário (tipo apoio a alunos), recorrência, vigência | Participantes, modalidade e local | Participantes do apoio |
| EE09 Diário | Sessões das outras atividades (um pedido, idempotente) | Presença e nota por aluno, estado «parcial», motivo de não realização, ligação a medidas | Participações da sessão |
| EE02 Painel, EE18 Agenda | Compositor do Painel, pendências derivadas, calendário pessoal, lembretes | Blocos «alunos que acompanho», «apoios de hoje», «revisões a vencer» | — |
| EE10/EE11 Objetivos e progresso | «Evolução do aluno» como local de consulta | Bloco «Objetivos» | Objetivo e observações datadas |
| EE12 Eficácia | Revisões de medidas com apreciação | Decisão fundamentada como campo opcional | — |
| EE13/EE21 Documentação e relatórios | Motor de relatórios (rascunho → finalizado → derivado, modelos, DOCX/PDF) | Secções novas; tipo «documento do aluno»; designações vindas do enquadramento legal | — |
| EE14 Colaboração | Padrão «caso → texto preparado → seguimento» dos Registos | Generalização para «necessidade de articulação» | Entre contas: mais tarde |
| EE19 Continuidade | Autoria preservada; reutilização entre anos | Acompanhamento com datas; síntese de transição; medidas do ano anterior «por rever» | — |
| EE23 Segurança | Isolamento, políticas, auditoria, matriz de rotas | Matriz de rotas do aluno; auditoria de abertura; campos novos cifrados | — |

O que **não** se reutiliza, e porquê:

- **Turmas de apoio** como contentor da carteira de alunos: obrigam a inventar turma e disciplina, não
  alcançam alunos de turmas alheias e partem a história por inscrição.
- **Grupos da turma** como grupos de apoio: pertencem a uma turma. O grupo de um apoio é o conjunto
  dos seus participantes.
- **Registos da turma** como diário de intervenção: escrever na turma de um colega exigiria permissão
  de escrita nessa turma.

### 4.1 Fronteira entre os três sítios onde se escreve sobre um aluno

Para não haver três lugares para a mesma frase:

- **A sessão de apoio** diz o que se fez naquele dia (presença, nota curta, próximos passos).
- **A revisão da medida** diz se a medida está a resultar e o que se decide.
- **O registo da turma** fica para o professor da turma.

### 4.2 Titularidade das sessões

Hoje uma sessão de «outra atividade» é escrita pessoal e é eliminada com a conta. Isso está certo
para uma reunião ou um cargo; deixa de estar certo quando a sessão tem alunos. Proposta: **uma sessão
com participantes passa a ser história do acompanhamento** — mantém o autor, não é eliminada em
cascata com a conta e segue as regras de conservação da história pedagógica. Uma sessão sem
participantes fica como é.

## 5. Enquadramento legal

A aplicação já separa o conceito pedagógico do enquadramento legal, por versão e por data
([legal-frameworks.md](legal-frameworks.md)). A validação legislativa confirma que esse desenho é o
certo e acrescenta três exigências:

1. **Uma versão nova do enquadramento com efeitos a 2027-01-01.** As listas de medidas mudam (a
   diferenciação pedagógica deixa de ser medida listada; as tutorias passam a universais; há uma
   medida seletiva nova; o PIT deixa de ser medida adicional; «percursos curriculares diferenciados»
   existe em dois níveis, pelo que o nível não pode derivar da designação). Esta parte **não depende
   da Educação Especial**: afeta as Estratégias e Medidas que já existem.
2. **Instrumentos documentais com vigência própria.** RTP, PEI e PIT continuam válidos para os alunos
   já identificados até ao fim de 2026/2027; o PDI aplica-se às novas identificações. É coexistência
   **por aluno**, não um corte por data. O enquadramento passa a declarar também os instrumentos e as
   suas designações.
3. **O que depende de regulamentação por publicar fica de fora**: circuitos com as ELAI, modelo
   oficial do PDI, indicadores estatísticos, regras de conversão. A lei não prevê nenhuma plataforma
   nem formato digital do PDI; não se assume estrutura além do que o diploma enumera.

## 6. Segurança e privacidade

Requisitos de arquitetura, não uma lista de verificação final:

- **Autorização no servidor**, numa política única, por turma ou por acompanhamento vigente. Esconder
  um botão não é autorização. Um teste de guarda falha se aparecer uma rota com dados de aluno por
  classificar.
- **Sem acesso por pertença.** Pertencer à organização, ou ser o seu responsável, não dá acesso aos
  dados de um acompanhamento.
- **Isolamento entre organizações** inalterado; contas pessoais não comunicam.
- **Texto sensível novo cifrado em repouso** desde a criação. Os campos existentes não se convertem
  nesta fase.

  **Estado da cifra (atualização de 2026-12-17, conferida no código).** O princípio acima vale para o que o
  módulo criou: `accompaniments` (finalidade e informação partilhada), objetivos do aluno e suas observações e
  revisões, caderno, perfil pedagógico, pedidos de colaboração e conteúdo das adaptações curriculares estão
  cifrados por campo. **Continuam em claro**, por serem campos anteriores ao módulo e reutilizados por ele, o
  `title`, a `description`, o `objective`, as designações de motivo e de estratégia e a `frequency` de uma
  medida (`interventions`), as `notes` das suas revisões (`intervention_reviews`) e a `description` dos
  registos pedagógicos (`evidence_records`). Uma medida ancorada num acompanhamento usa estes mesmos campos.
  A extensão da cifra a estes campos **está em curso, noutra frente**; este documento não a dá por feita e
  será atualizado quando houver versão publicada. Entretanto vale a regra de minimização: descrever
  funcionamento, necessidades e estratégias, nunca diagnósticos.
- **Minimização.** Os campos do acompanhamento pedem funcionamento, necessidades e estratégias — não
  diagnósticos. Não há campo clínico nem anexos clínicos na primeira versão.
- **Revogação e história.** Início, fim e autor em todas as ligações.
- **Auditoria** de criar, terminar e reatribuir acompanhamentos, e da abertura e exportação do que for
  classificado como especialmente sensível, sempre sem conteúdo.
- **Sem fugas laterais.** Nenhum dado do acompanhamento em emails, notificações, pesquisa global,
  títulos de página, nem em contexto enviado à IA. A barreira de texto livre da IA mantém-se como
  está.
- **Portabilidade e fim de vida.** Exportação pessoal (só o que o próprio escreveu), restauro (as
  atribuições não se restauram: são estado do destino) e encerramento de conta tratam os dados novos
  explicitamente.
- **Aprovação não é assinatura.** Um estado «aprovado» na aplicação nunca se apresenta como a
  assinatura que a lei pede.
- **Antes de dados de saúde:** avaliação de impacto e enquadramento jurídico. Sem isso, não se
  recolhem.

**IA:** nenhuma funcionalidade de IA específica da Educação Especial nesta fase.

## 7. Módulo, planos e navegação

- As funcionalidades novas ficam atrás de **uma chave de módulo própria**, verificada no servidor.
  Um piloto faz-se por concessão à organização, sem alterar a composição dos planos.
- A composição comercial **não muda** com esta proposta. Fica registado um facto que a condiciona: o
  horário e as «outras atividades», de que os apoios dependem, pertencem hoje ao módulo das aulas.
- **Navegação:** a proposta não cria um menu de Educação Especial na primeira versão. O aluno
  acompanhado aparece em **Alunos**, os apoios no **Horário**, o dia e as pendências no **Painel**. Se
  a validação com docentes mostrar que é preciso uma entrada própria, parte-se da interface existente
  (secção 6 de product-direction).

## 8. O que esta arquitetura não inclui

- Papéis profissionais novos, equipas, processos de sinalização, fluxos de aprovação.
- Portal de aluno ou família.
- Anexos e documentação clínica.
- Integrações externas.
- IA sobre dados de Educação Especial.
- Qualquer estrutura que dependa de regulamentação ainda não publicada.

## 9. Riscos principais

| Risco | Como a arquitetura o trata |
|---|---|
| A segunda via de acesso contornar «só as minhas turmas» | Um só método de política; matriz de rotas; sem pesquisa aberta |
| O profissional passar a ler tudo o que a turma escreveu | Tabela de leitura por tipo; por omissão, não |
| Um módulo paralelo de medidas, diário ou agenda | Extensão dos mecanismos existentes; fronteira de 4.1 |
| Pressupostos legais não confirmados em código | Designações e listas no enquadramento versionado; nada do que falta regulamentar |
| Texto sensível sem proteção | Cifra dos campos novos (os campos de medidas anteriores ao módulo ainda em claro: ver §6, «Estado da cifra»; extensão em curso); sem campos clínicos; avaliação de impacto: [aipd-dados-alunos.md](aipd-dados-alunos.md) |
| Modelo institucional sem uso real | A primeira versão funciona por inteiro numa conta pessoal |
| Dados novos fora da exportação e do encerramento | Entram nos três desde o primeiro incremento |

## 10. Ajustamentos da aprovação (2026-12-09)

Prevalecem sobre as secções anteriores.

1. **O acompanhamento é geral (D2).** É a relação contextual entre um profissional e um aluno numa
   organização, com responsabilidade, vigência, autoria e permissões próprias. Serve a Educação
   Especial e fica preparado para tutores, diretores de turma, gestores de apoio à inclusão e outros
   profissionais autorizados. O tipo de responsabilidade é o que distingue os usos; o desenho não
   assume que quem acompanha é docente de Educação Especial.
2. **Contagem por aluno (D3).** Para o limite do plano, cada aluno conta uma única vez por
   organização, tenha as turmas e os acompanhamentos que tiver.
3. **Identificação (D4).** Pseudónimo, iniciais ou nome; o nome nunca é obrigatório, e a escolha é
   de quem regista, com fundamento legítimo.
4. **O que a turma conhece (D7)** — substitui a linha correspondente de 3.3 e a recomendação de
   «nada». Os professores da turma veem, no seu âmbito: os apoios relevantes (quando e em que
   modalidade), as medidas que lhes compete implementar, as estratégias pertinentes para a
   disciplina, as adaptações à avaliação aplicáveis e o que for **expressamente partilhado** com a
   turma por quem acompanha. Não veem o diário, as notas individuais das sessões nem observações
   não partilhadas. A partilha é um ato de quem escreve, item a item, nunca um efeito automático.
5. **Continuidade (D8).** Numa instituição, o histórico do acompanhamento pertence à organização:
   sobrevive à saída do profissional, mantém a autoria original e pode ser continuado por quem for
   depois autorizado (um acompanhamento novo do mesmo aluno dá acesso ao histórico autorizado do
   anterior, não às notas privadas). Numa conta pessoal pertence ao titular da conta e segue as
   regras de exportação, conservação e encerramento.
6. **Área «Acompanhamento» (D10)** — substitui a recomendação de 7 de não criar entrada própria.
   Há uma área na navegação com: visão geral, alunos acompanhados, horários e apoios, diário de
   intervenção, medidas e adaptações relevantes, agenda e pendências. Reutiliza os componentes e os
   serviços de Alunos, Horário e Painel em vez de os copiar, e mostra a cada pessoa só o que as suas
   funções e permissões permitem.
7. **Revisão das medidas (D11).** A revisão distingue o que se observou, se a medida está a ser
   implementada, a apreciação de eficácia, a adequação e a decisão fundamentada. Todos os elementos
   novos são opcionais; nenhum é derivado nem muda o estado da medida sozinho.
8. **E14 e E15 (D14).** A articulação entre profissionais (product-direction 1.3: notificação,
   pedido, compromisso, concretização; e o equivalente pessoal de preparar uma comunicação e registar
   o seguimento) e a continuidade pedagógica e substituição de docentes (secção 2: atribuições com
   início e fim, categorias de informação, nada de privado transferido) assentam no acompanhamento.
   A primeira versão implementa só o que os incrementos A a E pedem; o resto fica preparado.
9. **Disponibilização experimental (D12).** As funcionalidades novas ficam atrás de uma chave de
   módulo própria, concedível a organizações selecionadas pelos mecanismos de concessão existentes,
   sem alterar a composição dos planos.
