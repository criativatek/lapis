# Educação Especial e Inclusão — matriz de lacunas EE01–EE24

Documento de trabalho da E13, pedido pelo
[referencial funcional](educacao-especial-referencial-funcional.md) («Trabalho solicitado», pontos 1
e 2): a auditoria EE01–EE24 e a matriz de lacunas que dela resulta.

- **Data:** 2026-12-09.
- **Código auditado:** `main` na versão 0.225.0 (`340578c0`). Todos os caminhos são relativos à raiz
  do repositório.
- **Método:** confronto, só de leitura, do referencial com modelos, migrações, rotas, políticas,
  serviços, páginas, testes e documentação. Nada foi executado nem alterado; os testes não foram
  corridos.
- **Estatuto:** **factos verificados no código** da 0.225.0: «Estado», «Evidência»,
  «Reutilização» e «Lacuna». Propostas de solução: orientação interna: documentação privada.
- **Documentos irmãos:** [validação legislativa](educacao-especial-validacao-legislativa.md),
  [arquitetura](educacao-especial-arquitetura.md), [decisões](educacao-especial-decisoes.md).

**Conclusão em quatro frases.** Nada de EE01 existe, e EE02, EE03, EE04 e EE18 existem só na forma
«as minhas turmas»: são parciais para um docente curricular e inexistentes para quem acompanha
alunos fora das suas turmas. O que existe cobre bem a medida e a sua revisão (EE05, EE12) e tem um
motor documental sólido (EE13, EE21); não existem objetivos com indicadores (EE10), anexos de aluno
(EE16) nem ligação entre adaptações à avaliação e elementos de avaliação (EE07). A sessão das
«Outras atividades» é a base natural do horário de apoios e do diário (EE08, EE09), mas hoje é
escrita pessoal, sem alunos associados. O bloqueio estrutural comum é que tudo está ancorado em
turma + inscrição.

## Leitura rápida

Estados possíveis, como o referencial define: existente, parcial, inexistente, redundante,
desaconselhado. Nenhum item ficou classificado como «existente», «redundante» ou «desaconselhado»
no seu todo; as sobreposições a evitar estão em
[Sobreposições a evitar](#sobreposições-a-evitar).

| ID | Área | Prioridade do referencial | Estado | O que se reutiliza | O que falta |
|---|---|---|---|---|---|
| EE01 | Perfil | P0 | inexistente | Pertença a várias organizações; padrão de política única delegável | Atribuição profissional–aluno com início, fim, autor e âmbito |
| EE02 | Painel | P0 | parcial | Compositor do Painel, blocos por módulo, pendências derivadas | Blocos sobre alunos acompanhados, apoios do dia e revisões |
| EE03 | Alunos | P0 | parcial | Diretório de alunos, a sua página e os seus testes | Alunos fora das turmas próprias; filtros por medidas e acompanhamento |
| EE04 | Ficha individual | P0 | parcial | «Evolução do Aluno», caracterização, medidas, registos, relatório individual | Vista centrada no aluno; âncora para dados sem turma |
| EE05 | Medidas | P0 | parcial | `Intervention` completa, catálogo legal versionado, revisões | Fim de vigência, responsáveis, várias disciplinas, âncora no aluno |
| EE06 | Adaptações curriculares | P0 | parcial | Medida ACNS/ACS como `Intervention`; biblioteca pedagógica | Conteúdo estruturado; ligação a perfil e elementos de avaliação |
| EE07 | Adaptações à avaliação | P0 | parcial | Catálogo de adaptações; medidas por aluno; Mapa de Medidas | Aviso no elemento de avaliação; lista operacional; validade |
| EE08 | Horários e apoios | P0 | parcial | «Outras atividades», ocorrências virtuais, semana única | Alunos participantes, modalidade, local, aviso de sobreposição |
| EE09 | Diário | P0 | parcial | Sessão com sumário e estado; padrão da assiduidade | Presença e nota por aluno; estado parcial; ligação a medidas |
| EE10 | Objetivos | P1 | inexistente | Padrão das revisões; biblioteca de objetivos; «Evolução do aluno» | Entidade de objetivo, indicador tipado, observações datadas |
| EE11 | Progresso | P1 | parcial | «Evolução do aluno» e o seu documento imprimível | Progresso por objetivo ou competência funcional |
| EE12 | Eficácia | P1 | parcial | Revisões com apreciação, «Rever em», alerta no Painel | Decisão fundamentada como campo; «adequação» |
| EE13 | Documentação | P1 | parcial (motor); inexistente (instrumentos) | Ciclo rascunho, finalizado, derivado; modelos; DOCX/PDF | Estados de aprovação, vários autores, documento sem turma |
| EE14 | Colaboração | P1 | inexistente (entre utilizadores); parcial (pessoal) | Padrão caso, texto preparado, declaração de seguimento | Pedido com contexto, destinatário, prazo, resposta e histórico |
| EE15 | Equipas | P1 | inexistente | Pertença, auditoria, relatórios e modelos institucionais | Sinalizações, processos, tarefas, reuniões, decisões |
| EE16 | Portefólio | P1 | inexistente (ficheiros); parcial (texto) | Registos, comentários, autoavaliações, linha do tempo | Carregar produções; ligar evidências a medidas e objetivos |
| EE17 | Recursos | P2 | parcial | Biblioteca pedagógica; pacote de configuração | Materiais e ficheiros; pesquisa por necessidade; partilha |
| EE18 | Agenda | P0 | parcial | Acontecimentos, sessões, lembretes, dia e semana do Painel | Ligação a aluno; lembrete sem aula; tarefas institucionais |
| EE19 | Continuidade | P1 | parcial | Inscrição como âncora; revisões; relatórios finalizados | Síntese de transição; revisão de medidas entre anos; histórico |
| EE20 | Aluno/família | P2 | parcial | Ligação assinada da autoavaliação | Voz do aluno e da família; partilha controlada |
| EE21 | Relatórios | P1 | parcial | Motor de relatórios, modelos, derivação entre períodos | Síntese por medida, por objetivo, de transição; aluno transversal |
| EE22 | LIA | P2 | parcial | Porta única de IA, saneamento, recusa de texto sensível | Casos de uso de EE |
| EE23 | Segurança | P0 | parcial | Isolamento, políticas, auditoria de escritas, porta única de IA | Autorização por atribuição; auditoria de acesso; cifra de campos novos |
| EE24 | Interoperabilidade | P2 | parcial | Importações e exportações por ficheiro; backup versionado | Formatos estruturados de EE; qualquer integração |

## Estado em 0.238.0 (2026-12-10)

Atualização do estado, não da análise: a leitura rápida acima e a matriz completa abaixo são as de
2026-12-09, sobre a 0.225.0, e não se reescrevem. Esta tabela diz o que existe hoje em `main` segundo o
[modelo de domínio](domain-model.md) (as referências «§» são dele), nada mais. Nada disto está disponível a
utilizadores reais: o módulo «Acompanhamento» está fora dos planos e só se abre por concessão. «Fora desta
fase» segue as decisões de 2026-12-10 ([product-direction](product-direction.md) 8.10).

| EE | Estado agora | O que existe | O que falta |
|---|---|---|---|
| EE01 | parcial | O acompanhamento: relação profissional–aluno com responsabilidade, vigência e autoria, segunda origem de acesso, acumulável com turmas; atribuição e reatribuição pelo responsável numa instituição (§10.11, §10.19, §12.4) | Funções nomeadas; delegação da atribuição e da reatribuição |
| EE02 | parcial | Visão geral da área (agenda do dia, por registar, próximas sessões, medidas a rever, prazos, objetivos «Por rever», apoios «por agendar»), linha no Painel do professor e contagem dos pedidos na navegação (§10.13, §10.19, §10.23) | Reuniões, documentos e tarefas institucionais |
| EE03 | parcial | Lista dos alunos acompanhados, com os acompanhamentos terminados; aluno sem turma numa conta pessoal (§10.11, §10.13) | Lista transversal com os filtros do referencial (escola, ciclo, medidas, modalidade, responsáveis, revisão) e grupos |
| EE04 | parcial | Ficha só de leitura do aluno acompanhado; horário do aluno; perfil pedagógico (interesses, potencialidades, atividades extraescolares); caderneta; painel «Continuidade» (§10.18–§10.20, §10.22) | Contactos dos encarregados de educação; documentos e evidências |
| EE05 | implementado | Medida ancorada na turma ou no aluno num acompanhamento: enquadramento pela data de início, fundamento, vigência e fim, disciplinas, contexto, estratégias, responsáveis nomeados, adaptações em aula, revisões com decisão (§10.1, §10.14) | Recursos ligados à medida (os recursos referem-se só em objetivos e sessões, §10.24) |
| EE06 | parcial | ACNS/ACS como medidas do catálogo legal, lidas nas adaptações à avaliação (§10.1). **Desde a 0.264.0:** conteúdo opcional da adaptação — o que se adapta, o que se espera, estratégias e recursos, como se avalia — e ligação aos objetivos individuais (§10.14, §10.15) | **Desde a 0.265.0**, «Como se avalia» lê-se ao preparar e ao corrigir um elemento, e a medida mostra os elementos desde o seu início (§10.1). Os documentos que a lei associa às adaptações significativas (PEI até 2026, PDI desde 2027) não se produzem nem se verificam (D13) |
| EE07 | parcial | Adaptações à avaliação derivadas das medidas, de todas as origens, no aviso do elemento de avaliação, no Mapa de Medidas e nos mapas da turma e do aluno (§10.1, §10.14). **Desde a 0.265.0:** leitura por adaptação à data escolhida, folha de preparação, indicador no Painel, marcador na grelha e «Desde o início desta medida». **Desde a 0.266.0:** registo opcional da exceção à aplicação, por aluno e adaptação | Validade própria por prova; distinção entre avaliação interna e externa |
| EE08 | implementado | Apoios como «outras atividades» com participantes datados, modalidade e local; reagendamento; horário do aluno com sobreposições como aviso; atividades externas; apoios «por agendar» numa reatribuição (§10.12, §10.18–§10.20) | Modalidade própria para CAA (hoje cabe em «outra») |
| EE09 | implementado | Sessão com presença por aluno, estado parcial, motivo, duração, próximos passos, ligação a medidas, etiquetas, sumário gerado sem IA, apreciação, objetivos trabalhados e recursos referidos (§10.12, §10.16, §10.24) | — |
| EE10 | implementado | Objetivos com área, situação inicial, resultado, prazo, critérios, indicador tipado, estratégias, responsáveis, observações datadas, revisões e estado; continuação; recursos referidos (§10.15, §10.19, §10.24) | Evidências em ficheiro (sem anexos nesta fase) |
| EE11 | parcial | Observações datadas com valor, autonomia e desempenho separados; a primeira e a última do intervalo na síntese (§10.15, §10.17). **Desde a 0.270.0:** «Ao longo do tempo» na página do objetivo, com gráfico só nos indicadores numéricos e o objetivo anterior de um continuado; ficha do aluno por área, com a última observação (§10.15) | Histórico por competência funcional, para lá de cada objetivo (sem pontuação nem «progresso» calculado) |
| EE12 | implementado | Revisão com apreciação, implementação, adequação e decisão fundamentada; decisão de transição; «Adequada em parte» nas estratégias úteis (§10.1, §10.19) | — |
| EE13 | fora desta fase | Motor de relatórios com rascunho, finalizado e derivado, PDF e Word, conteúdo cifrado (§10.17, §10.21) | RTP, PEI, PIT, PDI e documentos oficiais automáticos |
| EE14 | parcial | Pedidos de colaboração com tipo, contexto, destinatário, prazo, estados, notas de seguimento e histórico; caderneta partilhada (§10.22, §10.23) | Lembretes de prazo; pedidos externos numa instituição; consolidação de contributos |
| EE16 | fora desta fase | Observações dos objetivos com a evidência descrita em texto, sem ficheiros (§10.15) | Produções e evidências em ficheiro (anexos) |
| EE17 | parcial | Banco de recursos e estratégias pessoal, por facetas e nunca por diagnóstico, com favoritos, pesquisa, partilha opcional com a escola e referências em objetivos e sessões; etiquetas do Diário (§10.16, §10.24) | Biblioteca institucional curada; materiais em ficheiro |
| EE18 | parcial | Visão geral como agenda e pendências do profissional (§10.13) | Tarefas institucionais distintas dos lembretes privados |
| EE19 | implementado | Painel «Continuidade», decisão de transição das medidas, continuar objetivos, objetivos «Por rever», estratégias úteis, síntese de transição, reatribuição com apoios «por agendar» e o que nunca passa (§10.19, §12.4) | Delegação da reatribuição; leitura integral de objetivos anteriores de outros autores |
| EE20 | fora desta fase | Os interesses do aluno no perfil pedagógico (§10.20) | Voz do aluno e da família; portal da família |
| EE21 | parcial | Sínteses de avaliação por aluno e intervalo, sem IA; a última síntese finalizada no painel «Continuidade» (§10.17, §10.19) **Desde a 0.269.0:** cada medida com o previsto, o registado sobre a aplicação e a apreciação em blocos separados, também numa secção opcional do relatório individual; escolha das medidas e dos objetivos a incluir (§10.17) | Sínteses de reuniões |
| EE22 | fora desta fase | Nada do Acompanhamento entra em IA (`AccompanimentAiExclusionTest`) | LIA especializada |
| EE23 | parcial | Um só ponto de acesso ao aluno (`StudentAccess`), tabela de leitura com um teste por tipo, 404 a quem não tem relação, matrizes de rotas, textos e relatórios cifrados, auditoria sem texto, nada em IA, pesquisa, emails ou títulos (§10.11–§10.24, §12.4) | Auditoria de acessos (leituras), não só de escritas; proteção de anexos, quando os houver |

## Estado em 0.335.13 (2026-12-29)

Atualização factual sobre a tabela anterior, confrontada com o código em `main`; o resto do documento
mantém-se como foi escrito.

- **Publicação.** O módulo `accompaniment` («Educação Especial e Inclusão») faz parte das versões
  publicadas e continua fora de todos os planos: abre-se só por concessão a uma organização
  (`organization_module_overrides`, `database/seeders/EntitlementsSeeder.php`). Deixa de valer a frase
  «nada disto está disponível a utilizadores reais» da secção anterior: está disponível às organizações
  com a concessão.
- **EE01 — várias responsabilidades.** Um acompanhamento tem uma ou mais responsabilidades, numa tabela
  própria (`accompaniment_responsibilities`, migração `2027_01_02_000100`; `App\Models\Accompaniment`). A
  coluna `responsibility` ficou como legado (a principal).
- **EE03 — filtros da lista (0.335.13).** A lista «Alunos acompanhados» (`AccompanimentController::index`)
  ganhou filtros no servidor, com o estado no URL: responsabilidade (nas vistas «Em curso» e
  «Terminados»), turma e ano de escolaridade (`classes.grade_level`) das inscrições ativas do ano letivo
  em curso (ou do mais recente do aluno), medida ou qualquer medida de um nível
  (`SupportMeasureLevel`, `SupportMeasureCode`, lidos como a ficha os lê — `AccompaniedMeasures`),
  modalidade de apoio (`SupportModality`, apoios em vigor hoje) e «com medidas a rever»
  (`Intervention::scopeNeedingReview`). Os filtros da vista «Em curso» só encontram acompanhamentos em
  vigor hoje; nenhum alarga a lista própria (`AccompanimentListFilters`;
  `tests/Feature/Accompaniment/AccompanimentListFiltersTest.php`).
- **EE14 — colaboração entre contas pessoais.** Implementada (`App\Actions\Collaboration`), atrás da chave
  `LAPIS_PERSONAL_COLLABORATION_ENABLED`, **desligada por omissão** (`config/lapis.php`,
  `personal_collaboration_enabled`); desligada, as rotas respondem 404
  ([colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md)).
- **EE24 — cópia de segurança.** O esquema atual é o **v60**
  (`App\Support\Import\Backup\BackupSchemaCompatibility::CURRENT`; mínimo lido: v2), não o v43 da tabela
  anterior.

## Matriz completa

### EE01 — Perfil profissional

- **Estado:** inexistente.
- **Evidência:**
  - `organization_memberships` sem papel; só responsável ou membro (`docs/domain-model.md:100-114`;
    `app/Models/User.php:278`).
  - Papéis só na turma: `class_teachers.role IN ('owner','co_teacher','observer')`
    (`database/migrations/2026_07_18_000700_create_classes_and_students_tables.php:44-54`).
  - Único sítio que decide quem lê e escreve numa turma:
    `app/Policies/SchoolClassPolicy.php:33,164,289-300`.
  - Não há tabela de funções nem de atribuição profissional–aluno (`docs/domain-model.md:1084-1088`;
    `docs/status.md:201-206`).
  - Decisão vigente: «os perfis profissionais da Educação Especial não se implementam nesta fase»
    (`docs/product-direction.md:1042-1043`).
- **Reutilização:**
  - Um utilizador já pode pertencer a várias organizações
    (`app/Http/Middleware/ResolveOrganization.php:49-64`;
    `tests/Feature/Organizations/OrganizationSwitchTest.php`), o que dá a «acumulação» entre conta
    pessoal e instituição.
  - O padrão «uma só habilidade num só método, delegável depois» de
    `SchoolClassPolicy::grantEnrollmentExceptions` (`:131-156`).
  - O papel `observer` como precedente de consulta sem escrita.
- **Lacuna:**
  - Uma ligação profissional↔aluno com início, fim, quem atribuiu e âmbito.
  - Uma política por aluno: hoje só existe `StudentPolicy::viewPhoto`
    (`app/Policies/StudentPolicy.php:19-25`).
  - Quem atribui numa instituição: hoje só o responsável tem competências institucionais.

### EE02 — Painel

- **Estado:** parcial. Existe para o docente curricular; não existe para acompanhamento individual.
- **Evidência:**
  - `app/Http/Controllers/DashboardController.php:30-71`.
  - `app/Services/Dashboard/DashboardComposer.php:33-55`: dia, semana, próximos acontecimentos,
    pendências, feito hoje, turmas, período.
  - As turmas vêm de `taughtBy` (`app/Services/Dashboard/DashboardContextFactory.php:63`).
  - Pendências derivadas, nunca tarefas guardadas: sumários, classificações, correções, alertas de
    registos, revisões de medidas (`app/Services/Dashboard/PendingWork.php:46-83`).
  - Sessões de «Outras atividades» e acontecimentos do próprio (`TeacherWeekAgenda.php:152`;
    `UpcomingEvents.php:32`; `DoneToday.php:163`).
  - Blocos condicionados por módulos (`DashboardComposer.php:87-94`).
  - Testes em `tests/Feature/Dashboard/*`.
- **Reutilização:** toda a arquitetura (compositor, contexto único, blocos por módulo, `ItemState`).
  O tipo `student_support` de `TimetableActivity` já entra no dia e na semana. As «revisões de
  medidas pendentes» já existem (`PendingWork.php`, bloco `reviews`).
- **Lacuna:** blocos sobre alunos atribuídos, apoios do dia com alunos, prazos de revisão,
  documentos e pedidos de colaboração pendentes. Não existe entidade «tarefa», «prazo», «reunião com
  participantes» nem «pedido». Um utilizador sem turmas vê um Painel quase vazio (`has_classes`
  falso).

### EE03 — Alunos (lista transversal)

- **Estado:** parcial. É transversal às turmas do próprio; não vai além delas.
- **Evidência:**
  - Rota `students.index` com `module:students` (`routes/web.php:636-638`).
  - `app/Http/Controllers/StudentDirectoryController.php:68-146`: fronteira em `taughtBy`; filtros
    por turma, ano letivo, estado da inscrição e pesquisa.
  - Pesquisa só por nome exato (índice cego) ou prefixo do pseudónimo (`:220-227`); ordenação por
    número de turma (`:118-144`).
  - Página `resources/js/pages/students/Index.vue`; 24 testes em
    `tests/Feature/Students/StudentDirectoryTest.php`, incluindo
    `a_teacher_does_not_see_the_students_of_a_colleagues_turma` (`:246`).
- **Reutilização:** o controlador, a página e os testes servem como estão, alargando o predicado
  «quem aparece» para turmas ∪ atribuições. A pesquisa progressiva em PHP sobre um conjunto pequeno
  já existe em `app/Services/Classes/ReusableStudents.php:76-123`.
- **Lacuna:**
  - Filtros por escola (não há `schools`: `docs/domain-model.md:1067`), ciclo, medidas, modalidade,
    responsáveis e data de revisão.
  - Grupos de alunos transversais. `class_groups` é de uma turma e só serve horário e sumário
    (`docs/domain-model.md:141-144`).
  - Alunos sem inscrição nas turmas do utilizador nunca aparecem (`whereHas('enrollments')`, `:96`).
  - Deduplicação: `enrollNew` cria sempre um `Student` novo
    (`app/Services/StudentEnrollmentService.php:33-56`). O mesmo aluno em duas turmas do mesmo
    professor são dois registos, salvo em turma de apoio.

### EE04 — Ficha individual

- **Estado:** parcial e fragmentado. Não há uma ficha por aluno: há leituras por inscrição
  (aluno × turma).
- **Evidência:**
  - «Evolução do Aluno»: rotas `student-progress.student` e `.print` (`routes/web.php:1224-1253`),
    sempre por `{class}/{enrollment}` com `Gate::authorize('view', $class)`
    (`app/Http/Controllers/StudentProgressController.php:182-189`). O próprio diretório declara que
    não é uma «segunda ficha do aluno» (`StudentDirectoryController.php:24-35`).
  - Caracterização por inscrição com as secções `strengths`, `interests`, `needs`, `barriers`,
    `participation` e histórico de revisões (`app/Models/EnrollmentCharacterisation.php:16-45,98-103`).
    O código diz expressamente que não é um PDI (`:23-27`).
  - Medidas de apoio importadas (`:82-92`).
  - Medidas e revisões por inscrição
    (`database/migrations/2026_07_23_000400_create_interventions_tables.php:26`).
  - Registos por turma e inscrição (`2026_07_23_000200_create_evidence_records_table.php:27-29`).
  - Assiduidade, autoavaliações e comentários por elemento na mesma página
    (`StudentProgressController.php:227-270`).
  - Relatório de aluno (`ReportType::Student`; `app/Policies/ReportPolicy.php`).
- **Reutilização:**
  - `BuildStudentProgress` e os cartões de `resources/js/pages/student-progress/Show.vue`.
  - As secções da caracterização, que cobrem «potencialidades, interesses, barreiras» com o
    vocabulário certo.
  - `interventions` e `intervention_reviews` para medidas e eficácia; `evidence_records` (tipos
    `support`, `progress`, `difficulty`, `contact`) para histórico.
  - `PrintableDocument` e o relatório de aluno para a saída.
- **Lacuna:**
  - Uma vista centrada no aluno que junte as inscrições a que o utilizador tem direito.
  - Um sítio para informação que não é de nenhuma turma. Tudo ancora em `enrollment_id` ou
    `class_id` (`docs/domain-model.md:138-140,1090-1092`).
  - Objetivos (EE10) e evidências/anexos: não existe nenhuma tabela de anexos pedagógicos. A
    procura por «attachment» nas migrações só encontra o Suporte.
  - Documentos do processo.

### EE05 — Medidas

- **Estado:** parcial (a base mais forte do âmbito).
- **Evidência:** `app/Models/Intervention.php:70-80` (campos), `:137` (participantes), `:197`
  (revisões); `app/Models/InterventionSupportMeasure.php`; catálogo do DL 54/2018 em
  `app/Models/SupportMeasureCode.php:30-48`; enquadramento em
  `app/Support/Interventions/PortugalInclusiveEducationFramework.php:48-76`; rotas `interventions.*`
  em `routes/web.php:1301-1310`; UI `resources/js/pages/interventions/Show.vue`; testes
  `tests/Feature/Interventions/InterventionTest.php`,
  `tests/Unit/Interventions/LegalFrameworkVersioningTest.php`.
- **Reutilização:** tudo. Tipo, fundamento (`motive_*`), estratégia, objetivo, frequência,
  indicador, vigência inicial, estado, níveis cumulativos, revisão e autor já existem.
- **Lacuna:**
  - Fim de vigência: `expected_end_on` existe na coluna, mas nenhum formulário o escreve (só é lido
    em `InterventionController.php:1380`; ausente das regras em `:873-933`).
  - Responsáveis: só `created_by`.
  - Disciplinas: uma medida pertence a uma `class_id`, logo a uma disciplina.
  - Recursos: a família `resource_support` não tem itens (`docs/legal-frameworks.md:45-49`).
  - Decisões estruturadas: ver EE12.
  - Aluno sem turma e continuidade entre anos: ver
    [O modelo `Intervention`](#o-modelo-intervention).

### EE06 — Adaptações curriculares (ACNS/ACS)

- **Estado:** parcial (fraco: só a designação).
- **Evidência:** `SupportMeasureCode.php:38` (ACNS) e `:45` (ACS); `InterventionType.php:36-37`;
  reconhecimento de «ACNS»/«ACS» na importação em
  `app/Support/Characterisation/AcronymDictionary.php:113-119`; texto livre em `description` (5000)
  e `objective` (1000), `InterventionController.php:895-910`. `SubjectParticipation` só diz «não
  frequenta a disciplina» (`SubjectParticipationState.php:16`).
- **Reutilização:** a medida ACNS/ACS como `Intervention` por turma/disciplina; a biblioteca
  `ReportLibraryEntry` (dificuldade → estratégia → objetivo).
- **Lacuna:** não há conteúdo estruturado (aprendizagens, conteúdos, competências, recursos,
  critérios adaptados), nem ligação ao perfil de avaliação ou aos elementos.

### EE07 — Adaptações à avaliação

- **Estado:** parcial (existe o catálogo e o registo; não existe uso operacional).
- **Evidência:** `app/Models/EvaluationAdaptationCode.php:19-42` (leitura de enunciado, leitura de
  prova, tempo suplementar, sala separada, etc.); coluna única `evaluation_adaptation_code` em
  `Intervention.php:64`; mapeamento em `PortugalInclusiveEducationFramework.php:127-132`; família
  própria, sem nível, em `CatalogueFamily.php:50`. Fora do módulo de medidas, o código só é lido por
  exportação e restauro (`GenerateDataExport.php:2340`, `WritePedagogicalRecords.php:215`).
  `Instrument.php:31-46` e `StudentItemScore.php:25-36` não têm nenhum campo de adaptação; a única
  condição por aluno num elemento é `ResultState` «Dispensado»/«Não aplicável»
  (`ResultState.php:22-23`).
- **Reutilização:** as adaptações já são `Intervention` por aluno, com datas e estado;
  `ClassMeasuresMap` e `PrintableDocument` para uma lista operacional; o Mapa de Medidas já as lista
  pela designação.
- **Lacuna:** não há matriz aluno/turma/disciplina, alerta no elemento de avaliação, validade
  explícita, nem distinção interna/externa. A ideia «Leitura de prova → pedido de colaboração» está
  só proposta (`docs/product-direction.md:144-149`).

### EE08 — Horários e apoios

- **Estado:** parcial.
- **Evidência:** tempos de aula recorrentes com vigência e grupo opcional
  (`docs/domain-model.md:651-653`). «Outras atividades» com tipo «Apoio a alunos»
  (`app/Models/TimetableActivityKind.php:12,22`); campos em `app/Models/TimetableActivity.php:35`;
  recorrência semanal com vigência (`TimetableActivity.php:108-125`). Sobreposição validada só entre
  atividades do mesmo professor
  (`app/Http/Requests/Timetable/TimetableActivityRequest.php:126-160`). Turmas de apoio
  (`database/migrations/2026_11_10_000300_add_is_support_class_to_classes_table.php`). Importação de
  horário por PDF (`routes/web.php:800-808`). Testes:
  `tests/Feature/Timetable/TimetableActivityTest.php`, `tests/Feature/Classes/SupportClassTest.php`.
- **Reutilização:** `TimetableActivity` e `ActivityOccurrences` (ocorrências virtuais, dias não
  letivos: `app/Services/Timetable/ActivityOccurrences.php:88-100`); `ActivitySessionWeek`, que já
  alimenta Horário, Aulas e Painel; `RemoveTimetableActivity`, que fecha a vigência em vez de apagar
  (`app/Actions/Timetable/RemoveTimetableActivity.php:36-62`).
- **Lacuna:** a atividade não tem alunos nem grupo (só `class_id` informativo, e apenas de turma
  que o professor leciona: `TimetableActivityRequest.php:106-119`); não tem modalidade (individual,
  grupo, sala, coadjuvação) nem local; não deteta conflito com aulas nem com o horário do aluno; não
  há reagendamento de uma ocorrência (só `not_held`, sem motivo nem nova data); não há visão
  institucional.

### EE09 — Diário de intervenção

- **Estado:** parcial (existe o registo por sessão; falta tudo o que é por aluno).
- **Evidência:** `timetable_activity_sessions` com `summary` (16 000), `status` (`planned`, `done`,
  `not_held`), `session_number` e horas copiadas do bloco
  (`app/Models/TimetableActivitySession.php:42-51`;
  `app/Models/TimetableActivitySessionStatus.php:13-15`). Um só POST idempotente por (atividade,
  data) (`app/Actions/Timetable/SaveActivitySession.php:18-22`; UNIQUE em
  `database/migrations/2026_11_24_000100_create_timetable_activity_sessions_table.php:57`). Diálogo
  «um sumário e quatro ações»
  (`resources/js/components/activity-sessions/ActivitySessionDialog.vue:28-39`). Histórico e Excel
  (`app/Http/Controllers/ActivitySessionController.php:60-114`). Assiduidade por aula, só
  presente/falta (`database/migrations/2026_11_10_000400_create_lesson_attendances_table.php:66-70`).
  Registo «Apoio» por aluno (`app/Models/EvidenceKind.php:17`), em lote mas com um texto comum
  (`app/Http/Controllers/EvidenceController.php:181-217`). Testes:
  `tests/Feature/Timetable/ActivitySessionTest.php`, `ActivitySessionHistoryTest.php`.
- **Reutilização:** `SaveActivitySession` (bloqueios, idempotência); o padrão da assiduidade
  (`RecordLessonAttendance`, `LessonAttendanceList.vue`); `interventions` e `report_library_entries`
  como fonte de estratégias e objetivos a escolher; `intervention_reviews` para a apreciação do
  efeito.
- **Lacuna:** sem presença por aluno; sem estado «parcial»; sem duração real (só as horas do
  bloco); sem objetivos, atividades, estratégias, resultados e próximos passos estruturados; sem
  observação individual num registo de grupo; sem ligação a medidas; sem motivo no «não realizada»;
  a sessão não aparece na ficha nem nos relatórios do aluno.

### EE10 — Objetivos

- **Estado:** inexistente como entidade; vestígios em texto livre.
- **Evidência:** `objective` (1000), `frequency` (200) e `tracking_indicator` (300) em
  `InterventionController.php:910-916`; `InterventionPurpose.php:22-24`; biblioteca com
  `KIND_OBJECTIVE` em `ReportLibraryEntry.php:64`. Não há modelo nem migração de objetivos, metas ou
  medições.
- **Reutilização:** o padrão «história, não campo» de `InterventionReview`; a biblioteca de
  objetivos; a página «Evolução do aluno» como local de consulta.
- **Lacuna:** ponto de partida, meta, prazo, critérios, indicador tipado, responsáveis, estado e
  medições datadas.

### EE11 — Progresso

- **Estado:** parcial (existe para resultados académicos; inexistente por objetivo ou competência).
- **Evidência:** `app/Services/Assessment/Progress/BuildStudentProgress.php:120-140` (momentos,
  classificações, autoavaliações, domínios, registos e medidas na mesma linha do tempo); recusa
  explícita de causalidade em `:61-62`; rotas `student-progress.student` e `student-progress.print`
  (`routes/web.php:1229-1233`); UI `resources/js/pages/student-progress/Show.vue` e `Print.vue`.
- **Reutilização:** a página e o documento imprimível; as regras «ausência não é zero» e
  «coincidência não é causa».
- **Lacuna:** progresso por objetivo ou competência funcional; tudo é por turma/disciplina e por
  inscrição.

### EE12 — Eficácia

- **Estado:** parcial (forte).
- **Evidência:** `app/Models/InterventionReview.php:24` (data, apreciação, nota, autor);
  `InterventionEffectiveness.php:22-26`; apreciação corrente derivada, nunca guardada, em
  `Intervention.php:214-223`; «Rever em» como única fonte de pendência em `Intervention.php:236-257`;
  rota `interventions.reviews.store` (`InterventionController.php:763-809`); alerta no Painel em
  `app/Services/Dashboard/PendingWork.php:319`.
- **Reutilização:** tudo.
- **Lacuna:** a decisão fundamentada (manter, reformular, reforçar, reduzir, cessar, propor outra)
  não existe como campo; «adequação» não existe; `needs_reformulation` mistura uma decisão na lista
  de estados de eficácia.

### EE13 — Documentação (RTP, PEI, PIT, PDI e instrumentos aplicáveis)

- **Estado:** parcial quanto ao motor; inexistente quanto aos instrumentos.
- **Evidência:** `app/Models/Report.php:111-131` (finalizado é imutável);
  `app/Services/Reporting/FinalizeReport.php:95-158` (documento, modelo e timbre congelados);
  `DeriveReport.php:18-46`; `ReportTemplateKind.php:15-24`; `Export/DocxRenderer.php:35` e
  `Export/PdfRenderer.php:27`; rotas `reports.*` (`routes/web.php:1150-1218`). Nenhum código contém
  RTP/PEI/PIT/PDI como documento: só como siglas reconhecidas na importação
  (`AcronymDictionary.php:154`). A caracterização declara «isto NÃO é um PDI»
  (`EnrollmentCharacterisation.php:23-27`).
- **Reutilização:** o ciclo rascunho → finalizado → derivado, modelos pessoais e institucionais,
  DOCX/PDF, timbre, proveniência por secção.
- **Lacuna:** estados de aprovação, vários autores, modelos com estrutura legal, importação,
  secções que leiam a caracterização ou as revisões, documento sem turma (ver
  [Motor de relatórios e documentos](#motor-de-relatórios-e-documentos)).

### EE14 — Colaboração

- **Estado:** inexistente entre utilizadores; parcial no equivalente pessoal.
- **Evidência:** `docs/domain-model.md:1087` e `docs/product-direction.md:175-176` declaram que não
  há notificações transversais nem pedidos. Não existe tabela `notifications` (migrações: só
  `0001_01_01_000002_create_jobs_table.php`). `SupportNotifier` só serve utilizador ↔ equipa de
  suporte (`app/Models/SupportRecipientRole.php:15-16`) e é síncrono
  (`app/Support/Support/SupportNotifier.php:21-26`). Precedente pessoal: mensagem para copiar para o
  Inovar (`app/Services/Evidence/Followup/InovarFollowupMessage.php:9-12`, nunca guardada nem
  enviada) e a declaração «Registado no Inovar» (`routes/web.php:1259-1260`; tabelas em
  `2026_11_19_000100_create_record_followup_tables.php`).
- **Reutilização:** o padrão caso → texto preparado → declaração de seguimento
  (`RecordFollowupCaseBook`, `ConfirmRecordFollowup`); `PendingWork` para pendências do Painel;
  `AuditLog`; `calendar_events` para a data combinada.
- **Lacuna:** pedido contextualizado (aluno, medida ou elemento), destinatário, prazo, resposta,
  lembrete, consolidação e histórico; os quatro conceitos de `product-direction.md` §1.3
  (notificação, pedido, compromisso, concretização).

### EE15 — Equipas

- **Estado:** inexistente (existe só a gestão de pertença).
- **Evidência:** a pertença não tem papel
  (`database/migrations/2026_07_17_000100_create_organizations_table.php:23-30`); o convite também
  não (`2026_08_24_000100_create_organization_invitations_table.php:27-37`). Equipa: convidar,
  remover, transferir responsabilidade, encerrar (`routes/web.php:1380-1393`). Turmas a reatribuir
  (`routes/web.php:460-461`). Sem funções profissionais (`docs/domain-model.md:113-114`). «Reunião»
  existe só como tipo de atividade ou de acontecimento, ambos pessoais
  (`app/Models/TimetableActivityKind.php:13`; `app/Policies/CalendarEventPolicy.php:29-47`). Testes:
  `tests/Feature/Organizations/*`.
- **Reutilização:** `organization_memberships`, `AuditLog`, `reports` e `report_templates`
  institucionais, «Preparar reunião» (pacote de reunião), `capability_grants` (ADR-0015) como modelo
  de concessão delimitada no tempo.
- **Lacuna:** sinalizações, processos, responsáveis, tarefas, reuniões partilhadas, decisões,
  monitorização institucional — tudo.

### EE16 — Portefólio e evidências

- **Estado:** inexistente (ficheiros); parcial (evidências textuais, sem ligação).
- **Evidência:** `app/Models/EvidenceRecord.php:18-34` (12 tipos, por turma e inscrição);
  `InstrumentStudentComment.php:16-24`; `SelfAssessment.php:18-29`. O único anexo do sistema é o do
  Suporte (`SupportAttachment.php:29`); as fotografias são identidade, não evidência.
  `intervention_id` só existe em revisões, participantes e medidas legais; não há ligação
  registo ↔ medida.
- **Reutilização:** Registos, comentários por elemento, autoavaliações e a linha do tempo da
  «Evolução do aluno», que já os junta.
- **Lacuna:** carregar produções; ligar evidências a medidas ou objetivos.

### EE17 — Recursos

- **Estado:** parcial (biblioteca de textos; nada de materiais).
- **Evidência:** `report_library_entries` com dificuldades, estratégias e objetivos relacionados
  por `related_code`, entradas do sistema, pessoais (Pro) e institucionais
  (`app/Models/ReportLibraryEntry.php:14-33,52-55`); a medida copia o texto, não liga
  (`docs/domain-model.md:545-547`). Modelos de relatório do sistema, pessoais e institucionais
  (`app/Models/ReportTemplate.php:56-59`). Módulo `institution_library`
  (`EntitlementsSeeder.php:174`). `lesson_summaries.resources` é texto
  (`2026_08_30_000200_add_optional_details_to_lesson_summaries_table.php:13`). O pacote de
  configuração entre contas leva identidade, anos, disciplinas, escalas e perfis, sem biblioteca nem
  dados de alunos (`app/Actions/ConfigSharing/GenerateConfigurationPackage.php:16,23-56`;
  `routes/web.php:1355-1360`).
- **Reutilização:** `ReportLibraryEntry` (`tags`, `subject_id`, `kind`); o pacote de configuração
  como veículo de partilha; as sequências de aulas como precedente de material reutilizável do
  autor.
- **Lacuna:** ficheiros e materiais adaptados, pesquisa por necessidade, organização DUA, partilha
  entre docentes, direitos de autor.

### EE18 — Agenda

- **Estado:** parcial. Os mecanismos pessoais existem; a distinção institucional/privado não,
  porque não há nada institucional.
- **Evidência:**
  - Acontecimentos do calendário pessoais: `calendar_events.user_id`
    (`database/migrations/2026_09_02_000100_create_calendar_events_table.php:49-60`), política por
    dono (`app/Policies/CalendarEventPolicy.php`), consulta por `user_id`
    (`app/Services/Calendar/AcademicYearCalendarQuery.php:254-255`), módulo `calendar` em Base
    (`routes/web.php:362-371`). Tipos: reunião, atividade, visita, outro
    (`app/Models/CalendarEventType.php:28-31`).
  - «Outras atividades» do horário, com o tipo `student_support`, e sessões com sumário e estado
    `planned|done|not_held` (`app/Models/TimetableActivityKind.php:12`;
    `TimetableActivitySessionStatus.php:13-15`). São privadas do autor
    (`app/Policies/TimetableActivityPolicy.php`, `TimetableActivitySessionPolicy.php`) e pertencem
    ao módulo `lessons`, que é Pro (`routes/web.php:640-655,773-775`).
  - Lembretes pessoais por aula
    (`database/migrations/2026_12_02_000100_create_lesson_reminders_table.php:42-51`;
    `app/Services/Lessons/LessonReminders.php:10-27`).
  - Semana e dia no Painel (`app/Services/Dashboard/TeacherDayAgenda.php`, `TeacherWeekAgenda.php`).
- **Reutilização:** tudo isto. Uma sessão de apoio já é uma «ocorrência com estado e sumário»,
  muito próxima do que EE08 e EE09 pedem. Os lembretes são o precedente de «privado, nunca
  transferido» que o referencial exige na continuidade.
- **Lacuna:**
  - Tarefas e prazos como entidade; hoje só há pendências derivadas.
  - Lembrete privado ligado a um aluno ou sem aula: `lesson_reminders.lesson_id` é obrigatório.
  - Tarefa ou reunião institucional com vários participantes.
  - Uma sessão de atividade não tem alunos associados: só `class_id` opcional e texto livre.
  - As «Outras atividades» são Pro, pelo que um docente de EE em Base não tem horário de apoios.

### EE19 — Continuidade

- **Estado:** parcial.
- **Evidência:** sair ou remover desliga a pertença e os `class_teachers`, sem tocar em dados
  pedagógicos nem em autoria (`docs/membership-lifecycle.md:11-23`;
  `app/Actions/Organizations/LeaveOrganization.php:40-42`, `RemoveOrganizationMember.php:37-39`).
  Reatribuição só de turmas órfãs, sempre como titular e sem histórico
  (`membership-lifecycle.md:57-74`;
  `app/Http/Controllers/ClassReassignmentController.php:25-37`). Medidas com `review_on` nas
  pendências (`app/Services/Dashboard/PendingWork.php:323-336`) e `intervention_reviews` com
  eficácia (`app/Models/InterventionReview.php:19-21`). Reutilização entre anos só de perfis
  (`product-direction.md:1062-1063`). Decisão «medidas não se renovam indiscriminadamente»
  (`product-direction.md:1008-1011`). Testes:
  `tests/Feature/Organizations/ClassReassignmentTest.php`, `OrganizationMembershipTest.php`.
- **Reutilização:** inscrição como âncora do histórico; `intervention_reviews`; caracterização com
  revisões; relatórios finalizados; exportação e restauro pessoais; «Preparar este ano letivo».
- **Lacuna:** histórico de quem lecionou ou acompanhou; atribuição com início e fim; substituição
  temporária e regresso; síntese de transição; ponte entre anos (a história está na inscrição de
  uma turma de um ano — não há fio do aluno entre anos além do `student_id`); revisão obrigatória
  das medidas na transição; recomendações para o ano seguinte.

### EE20 — Aluno e família

- **Estado:** parcial (mínimo: uma só superfície).
- **Evidência:** a autoavaliação por ligação assinada é a única rota sem autenticação com dados de
  um aluno (`routes/web.php:229-233`; `app/Http/Controllers/PublicSelfAssessmentController.php`). O
  módulo `self_assessment_links` é Pro (`EntitlementsSeeder.php:167`). Submissão auditada sem
  causador (`docs/domain-model.md:609-610`). «Construir um portal de aluno/encarregado» está em «não
  fazer sem perguntar» (`CLAUDE.md:80`). A caracterização já tem interesses e potencialidades,
  escritos pelo professor (`docs/domain-model.md:707-709`).
- **Reutilização:** o mecanismo de ligação assinada, expirável e sem conta; os modelos de perguntas
  da autoavaliação; os relatórios PDF/DOCX que o professor entrega por fora.
- **Lacuna:** preferências, interesses e expectativas ditos pelo aluno ou pela família; contributos
  da família; partilha controlada de informação.

### EE21 — Relatórios

- **Estado:** parcial.
- **Evidência:** `ReportType.php:17-20` (turma, aluno, registos, escola); `ReportScopeKind.php`
  (período, acumulado, intercalar, intervalo, ano); secções do relatório individual em
  `app/Domain/Reporting/SectionCatalogue.php:228-283`; medidas no individual em
  `Source/StudentReportSource.php:186-265` (tipo, estado, motivo, objetivo, apreciação corrente,
  n.º de acompanhamentos); Mapa de Medidas em `ClassDocuments/ClassMeasuresMap.php`; pacote de
  reunião em `ClassDocuments/MeetingPackage.php` (só avaliação).
- **Reutilização:** o motor inteiro, os modelos, a derivação entre períodos.
- **Lacuna:** síntese por medida com histórico de revisões; por objetivo; de final de ano ou
  transição; reuniões; relatório do aluno transversal às turmas (um aluno em duas turmas dá dois
  relatórios).

### EE22 — LIA

- **Estado:** parcial (a infraestrutura e os limites existem; os casos de uso de EE não).
- **Evidência:** porta única `AiGateway` (ADR-0007). Casos de uso em
  `app/Services/Ai/Gateway/AiUseCase.php:28-103`: ajuda, análise pedagógica, análise da avaliação,
  síntese de acompanhamento, sugestão de estratégias, reescrita de secção de relatório, reescrita da
  descrição de ocorrência. Capacidades por plano em `docs/ai-core-contract.md:241-250`.
  `AiPayloadSanitizer` com lista de campos permitidos, pseudónimos e autoverificação, e a declaração
  «não é anonimização» (`app/Support/Privacy/AiPayloadSanitizer.php:4-48`). O sugeridor de
  estratégias recusa texto que mencione saúde ou categorias especiais
  (`app/Services/Interventions/Ai/InterventionStrategySuggester.php`, cabeçalho;
  `app/Support/Privacy/FreeTextGuard.php:51`; `SensitiveFreeTextRefused.php:21`). Lembretes e
  comentários ficam fora da IA (`docs/domain-model.md:697,1021-1023`). «A IA reescreve; nunca é a
  fonte» (`docs/adr/0006-*.md`).
- **Reutilização:** tudo o acima; `PedagogicalStrategySuggestion` já cobre «estratégias»;
  `ReportSectionRewrite` cobre «sínteses e relatórios» como reescrita.
- **Lacuna:** adaptação de textos e tarefas, geração de grelhas e materiais, tendências sobre
  objetivos, apoio legislativo fundamentado (não há corpus legal).

### EE23 — Segurança

- **Estado:** parcial. Base forte e testada; faltam as peças específicas de dados especialmente
  sensíveis.
- **Evidência do que existe:**
  - Isolamento que falha fechado: `app/Models/Concerns/BelongsToOrganization.php:27-46`;
    `app/Support/Tenancy/CurrentOrganization.php:36-40`; pertença revalidada em cada pedido
    (`ResolveOrganization.php:53-63`); regra `app/Rules/BelongsToCurrentOrganization.php`; testes em
    `tests/Feature/Tenancy/*` e `tests/Feature/Students/StudentIdentityTenancyTest.php`.
  - Autorização no servidor com matriz de rotas de escrita por papel
    (`tests/Feature/Classes/ClassWriteAccessMatrixTest.php`,
    `ClassWriteRoutesAreClassifiedTest.php:83`).
  - ULID nas rotas; nome e n.º de processo cifrados com índice cego
    (`app/Models/StudentIdentity.php:51-58`).
  - Auditoria imutável (`app/Models/AuditEvent.php`; `app/Services/Audit/AuditLog.php`).
  - Ficheiros em disco privado, servidos por rotas com política (ver [Ficheiros](#ficheiros)).
  - Acesso técnico auditado (ADR-0014).
  - IA com porta única (ver [IA](#ia)).
  - 2FA e passkeys (`config/fortify.php:120-148`).
  - Sem emails com dados de alunos: os únicos mailables são transferência bancária, convite e
    suporte (`app/Mail/`); não existe `app/Notifications`.
- **Reutilização:** tudo o acima. Padrões a reutilizar: `denyAsNotFound`
  (`app/Policies/ClassNotebookEntryPolicy.php`), teste de guarda de rotas, `AiNonWriteTest`,
  `PayloadProvenanceTest`.
- **Lacuna** (face ao que o referencial pede para dados de EE):
  1. Autorização por atribuição, contexto e finalidade: só existe por turma.
  2. Auditoria de leituras: não existe, por decisão de desenho (`docs/domain-model.md:643-645`).
  3. Cifra ao nível do campo: aplica-se à identidade do aluno; o texto pedagógico (caracterização,
     registos, medidas, caderno, sessões) não a usa.
  4. Anexos pedagógicos: não existem, nem a validação de tipo de ficheiro que exigiriam.
  5. Revogação com histórico: `class_teachers` é removido sem rasto
     (`docs/membership-lifecycle.md:62-65`).
  6. Conservação: não há regra de eliminação por antiguidade para dados pedagógicos nem para a
     auditoria (`docs/status.md:156-158`); o encerramento institucional ainda não tem executor
     automático (`docs/status.md:211-218`).
  7. Avaliação de impacto: dados especialmente sensíveis exigem avaliação de impacto e
     enquadramento jurídico antes de serem recolhidos.

### EE24 — Interoperabilidade

- **Estado:** parcial (ficheiros, sim; integração, não).
- **Evidência:** «Não existe integração com o Inovar, o Teams ou gateway de pagamentos: o que sai é
  sempre um ficheiro ou um texto» (`docs/status.md:72-74`). Importações: lista de turma do Inovar e
  fotografias (`app/Services/Import/RosterFileParser.php`, `PhotoFileParser.php`), horário por PDF
  (`app/Services/Import/Timetable/`), calendário (`app/Services/Import/AcademicCalendar/`), grelhas
  do Intuitivo, Plickers e genéricas (`app/Services/Import/Correction/`), caracterização
  (`app/Services/Characterisation/Import`), backup pessoal (`app/Services/Import/Backup/`).
  Exportações: grelha do Inovar (`routes/web.php:953-959,1079-1089`), dados pessoais em ZIP
  (`app/Actions/DataExports/GenerateDataExport.php`), sessões em Excel
  (`ActivitySessionController.php:91`), pacote de configuração. Estados de saída só escritos pela
  importação da lista (`docs/domain-model.md:151-152`).
- **Reutilização:** o fluxo carregar → pré-visualizar → confirmar; `backup-schema.md` versionado;
  `SecretScanner`; a importação da caracterização (já reconhece medidas:
  `enrollment_characterisation_source_measures`).
- **Lacuna:** importação e exportação estruturadas de dados de EE (medidas, documentos do
  processo); qualquer API ou integração.

## Fundações e funcionamento atual

Esta secção é só factual: descreve como a aplicação funciona na 0.225.0, para que a arquitetura
parta do que existe.

### Como existe um aluno e como se chega a ele

- **Modelo.**
  - `students`: `organization_id` + `pseudonym_code`, único por organização, sem nome
    (`database/migrations/2026_07_18_000700_create_classes_and_students_tables.php:57-65`;
    `app/Models/Student.php:25`).
  - `student_identities`: 1:1, nome e n.º de processo cifrados, data de nascimento, fotografia
    (`:68-81`).
  - `enrollments`: único por `(class_id, student_id, enrolled_on)` (`:99`). É o eixo de tudo:
    pontuações, classificações, registos, medidas, caracterização, assiduidade.
- **Aluno sem inscrição.** O esquema permite-o (não há FK de `students` para turma), mas nenhum
  caminho de código o cria: `enrollNew` cria aluno, identidade e inscrição numa transação
  (`StudentEnrollmentService.php:33-83`), e o restauro só cria alunos vindos de inscrições
  exportadas. Nenhum ecrã o alcança: diretório por `whereHas('enrollments')` nas turmas do próprio,
  «Evolução» por `{class}/{enrollment}`, fotografia por inscrição ativa em turma lecionada
  (`StudentPolicy.php:19-25`). A exportação pessoal também parte de
  `class_teachers → enrollments → students`
  (`app/Actions/DataExports/GenerateDataExport.php:182-193`).
- **Único precedente de reutilização do mesmo `Student`.** A turma de apoio
  (`classes.is_support_class`), com `enrollExisting` (`StudentEnrollmentService.php:103-139`). Está
  limitada a alunos com inscrição ativa em turmas do próprio professor, do mesmo ano, não
  arquivadas (`ReusableStudents.php:48-57`). Serve o professor que dá apoio aos seus alunos; não
  serve o docente de EE.
- **Instituição (alunos de turmas de colegas).** O `Student` existente pode ser reutilizado: está
  na mesma organização. Não é necessária uma segunda entidade de aluno. O que teria de mudar:
  1. uma tabela de atribuição (EE01) como segunda origem de acesso;
  2. `StudentPolicy` com `view` baseado em turma ou atribuição vigente;
  3. um processo de escolha do aluno que não seja uma pesquisa aberta à organização, afastada hoje
     pelo comentário de `ReusableStudents.php:21-23` — o responsável atribui, ou um pedido é
     aceite;
  4. uma âncora para os dados do acompanhamento que não seja a inscrição numa turma alheia
     (escrever em `evidence_records` ou `interventions` da turma do colega exigiria `update` nessa
     turma);
  5. a regra do que se lê das inscrições alheias.
- **Conta pessoal (sem organização partilhada).** O aluno do docente de EE é forçosamente outro
  registo `Student`, na organização pessoal dele; o isolamento não permite outra coisa, e
  `docs/product-direction.md:169-172` já o assume. O que tem de mudar é poder criar `Student` +
  identidade **sem** `Enrollment`. Hoje o limite de alunos ativos conta inscrições ativas
  (`StudentEnrollmentService.php:120-131`), a exportação não o veria e nenhum ecrã o listaria. A
  alternativa de curto prazo sem mudar o esquema é uma turma de apoio como contentor, mas isso
  contraria o princípio 2 de `docs/product-direction.md:44-46`. Usar a mesma entidade `Student` com
  um «acompanhamento» como âncora alternativa à inscrição serve os dois contextos com um só modelo.
- **Duplicados.** O mesmo aluno real em duas turmas normais do mesmo professor são dois `Student`
  (o comentário de `EnrollmentController.php:46` confirma-o). Uma lista «por aluno» herdará isto.

### Onde se decide o acesso a dados de alunos

**Por turma lecionada (`class_teachers`).** É a regra geral:

- `SchoolClassPolicy::view/update/manageRoster/assess/writeRecords` (`:33,164,173,183,192`), usada
  por `StudentProgressController` (`:149,184,358,601,806`), `ClassCharacterisationController`
  (`:72,276,315,375`), `InterventionController` (`:194,476,597…`), `EvidenceController`
  (`:52,178…`), `EvaluationSheetHistoryController` (`:184-335`).
- `LessonPolicy` (assiduidade, sumários).
- `ReportPolicy::view` para relatórios de turma, aluno e registos (`teachesSubjectOf`).
- `StudentPolicy::viewPhoto`.
- `scopeTaughtBy` (`app/Models/SchoolClass.php:110`) em diretório, Painel, horário, registos e
  medidas.
- `ReusableStudents`; `GenerateDataExport`.

**Por autoria:** caderno, lembretes, atividades e sessões, sequências, acontecimentos, edição de
relatórios (ver [O que é estritamente pessoal](#o-que-é-estritamente-pessoal-hoje)).

**Por condição na organização, sem lecionar a turma:**

1. **Responsável de instituição — retificações.** `SchoolClassPolicy::reviewRectifications`
   (`:45-51`) abre a página de retificações de uma turma, com nomes e classificações
   (`app/Http/Controllers/ClassificationRectificationController.php:136-175`).
2. **Responsável de instituição — antigos alunos.** `viewEnrollmentExceptions` /
   `grantEnrollmentExceptions` (`:131-156`): nome, número, estado, datas e justificações
   (`app/Services/Enrollments/FormerStudentsPayload.php:32-101`), sem pontuações.
3. **Responsável de instituição — aulas.** Anular uma aula lecionada ou corrigir o seu resultado
   (`app/Policies/LessonPolicy.php`, `annulTaught` e `rectifyOutcomeAsAdministrator`).
4. **Responsável (qualquer tipo) — relatório de escola.** `ReportPolicy::view` para
   `ReportType::School` → `ownsCurrentOrganization`. Agrega turmas de todos os colegas em contagens
   de decisões, sem linhas por aluno
   (`app/Services/Reporting/Source/SchoolReportSource.php:17-45`).
5. **Responsável — auditoria.** `AuditEvent::scopeVisibleTo` devolve todos os eventos da
   organização, com o campo `summary` (`app/Http/Controllers/ActivityController.php`, `present()`).
   O mesmo vai na exportação do responsável (`GenerateDataExport.php:1197-1219`). Os resumos vistos
   levam a designação da turma, não nomes de alunos.
6. **Qualquer membro — dados sem alunos.** Anos letivos, períodos, disciplinas, domínios, escalas,
   perfis, identidade da escola (`app/Policies/OrganizationPolicy.php`, `viewIdentity`) e entradas
   da biblioteca pedagógica da organização (âmbito global em `app/Models/ReportLibraryEntry.php`). A
   biblioteca é texto escrito por pessoas: ponto de atenção se alguém lá escrever casos concretos.
7. **Plataforma.** Em acesso técnico auditado, o técnico de suporte atua como o responsável da
   conta (`routes/admin.php:178-186`; ADR-0014; `docs/domain-model.md:1008-1011`).
8. **Sem conta.** A ligação pública de autoavaliação
   (`app/Http/Controllers/PublicSelfAssessmentController.php:125`).

**Conclusão.** Não foi encontrado nenhum sítio onde um simples membro, sem lecionar a turma, leia
dados de alunos. Os itens 1 a 5 concedem acesso pela condição de responsável; 1 e 2 mostram nomes e
1 mostra classificações. O referencial exclui esse modelo para dados sensíveis («sem acesso
irrestrito por perfil»), pelo que uma função de «direção» ou «coordenação» de EE não deve ser
modelada como extensão destes atalhos.

### Auditoria

- **O que regista.** `audit_events`: organização, `causer_id`, `event` (≤ 48 caracteres),
  `subject_type/id/ulid`, `summary` (≤ 255), `properties` JSON, `created_at`. É imutável
  (`AuditEvent::booted`). Em acesso técnico, o causador é o administrador e `acting_as_user_id` o
  professor (`AuditLog.php:86-131`). Há variantes sem causador e de plataforma (`:59-75,158-227`).
- **Regra de conteúdo.** Só ids, contagens, tipos e datas; nunca texto escrito por pessoas, nomes,
  caminhos ou tokens (`docs/domain-model.md:602-608`).
- **Cobertura.** Escritas e entregas de dados de alunos: `report.exported`,
  `data_export.downloaded`, `student_photo.*`, `enrollment.*`, `assessment_moment.*` e outras.
  Testes em `tests/Feature/Audit/*`.
- **O que não regista.**
  - Navegação e leitura: abrir a ficha, a caracterização, o diretório ou a fotografia.
  - Quem lecionava a turma antes de uma reatribuição.
  - O conteúdo anterior e posterior de uma alteração (isso é histórico pedagógico, quando existe).
  - A pré-visualização de impressão no browser.
- **Leitura.** O próprio vê o seu; o responsável vê tudo (módulo `audit_log`, Institucional,
  `routes/web.php:274-276`). Não há eliminação por antiguidade.

### Exportação, restauro e encerramento

- **Exportação pessoal.** Sem módulo (`routes/web.php:1323-1331`), síncrona, descarregável só por
  quem pediu e até expirar (`app/Policies/DataExportPolicy.php`). O âmbito são as turmas em
  `class_teachers` (`GenerateDataExport.php:182-185`).
  - **Leva:** alunos (ULID, pseudónimo, nome), inscrições, avaliação, registos, medidas, relatórios
    finalizados, aulas e assiduidade; e, só do autor, caderno, lembretes, atividades e sessões.
  - **Não leva** (verificado por pesquisa no gerador, sem ocorrências): caracterização,
    fotografias, n.º de processo e data de nascimento no JSON (o n.º de processo só aparece na
    folha Excel, `:713`), acontecimentos do calendário, sequências de aulas.
  - O responsável recebe a mais só a equipa e a auditoria.
- **Restauro.** Módulo `data_backup_restore`, Pro (`routes/web.php:1347-1353`). Aditivo, com
  pré-visualização. A autoria nunca passa para quem importa; os dados privados só se restauram na
  conta do autor; respeita o papel na turma e o arquivo (`docs/data-import.md`, «O restauro
  respeita o papel na turma»).
- **Regras de versão para uma entidade nova**
  (`app/Support/Import/Backup/BackupSchemaCompatibility.php:191-205`; `docs/backup-schema.md:23-70`):
  - subir `CURRENT` (hoje 30);
  - coleção nova ausente num ficheiro antigo ⇒ lista vazia, sem ramificar por versão;
  - ficheiro mais novo recusado por código antigo (`UnsupportedNewer`);
  - referências por ULID, autoria por email;
  - só factos, nunca valores calculados;
  - classificação de linhas `new/existing/conflict/invalid/deleted`, nunca fusão silenciosa;
  - uma linha inválida não invalida o ficheiro;
  - o que é privado só sai de quem exporta e só volta para a mesma conta.
- **O que um «acompanhamento» teria de fazer para caber.**
  - Exportar alunos alcançados por atribuição, e não só por turma: hoje seriam omitidos, o que
    quebraria a promessa de portabilidade.
  - Decidir se dados institucionais de um aluno de uma turma alheia saem na exportação pessoal de
    quem os acompanha. Proposta: só sai o que o próprio escreveu.
  - Não restaurar atribuições: são estado do destino, como as colunas `late_assessment_*`
    (`docs/domain-model.md:204-205`).
  - Tratar o restauro de um aluno sem inscrição: o mapa de inscrições é o eixo de todos os
    escritores (`docs/backup-schema.md`, secção «O mapa de inscrições de `writeEnrollments()`»).
- **Encerramento.**
  - Conta pessoal: janela de 60 dias; depois, `retention:execute` → `AnonymiseClosedAccount`
    elimina as identidades e fotografias dos alunos e esvazia a identidade do professor; as linhas
    pedagógicas mantêm-se sem identidade
    (`app/Actions/Accounts/AnonymiseClosedAccount.php:112-171,221-237`). `docs/data-lifecycle.md`
    («Anonimização — dívida explícita») regista o limite desta operação.
  - Instituição: janela de 90 dias, ainda sem executor automático.
  - Um módulo com texto sensível sobre alunos tem de entrar explicitamente na ação de
    encerramento: «as linhas ficam» não é aceitável para esse texto.

### Ficheiros

- **Onde vivem.** Num disco privado (`config/filesystems.php:33-66`); o cliente recebe sempre um
  URL de rota, nunca um caminho.
- **Conteúdos e autorização de cada um:**
  - Fotografias (`app/Services/StudentPhotoService.php:26-28`): servidas só por `students.photo`
    com `viewPhoto` (`app/Http/Controllers/StudentPhotoController.php:21-29`). Testes em
    `tests/Feature/Classes/StudentPhotoManagementTest.php:412-592`.
  - Exportações pessoais: `DataExportController.php:114-136`.
  - Pautas guardadas: `EvaluationSheetHistoryController.php:333-342`, com `view` da turma e
    verificação de pertença.
  - Relatórios PDF/DOCX: gerados na hora, com `ReportPolicy::export`
    (`Reports/ReportExportController.php:44,59`).
  - Anexos do Suporte: `IssueReportController.php:64-69`.
  - Logótipo da escola e temporários de importação, estes com limpeza periódica.
- **Não existe** armazenamento de anexos pedagógicos (evidências, documentos do processo,
  relatórios clínicos). Criá-lo exige decidir antes tipos aceites, verificação de conteúdo, limites,
  conservação e cópia dos ficheiros.

### O que é estritamente pessoal hoje

| Dado | Coluna do titular | Como se impõe |
|---|---|---|
| Caderno da turma | `class_notebook_entries.author_id` | `ClassNotebookEntryPolicy` com `denyAsNotFound`; o controlador exige `view` da turma e a política da entrada (`ClassNotebookController.php:126-127,172-173,193-194`); a exportação filtra por autor (`GenerateDataExport.php:228-232`) |
| Lembretes das aulas | `lesson_reminders.user_id`, único por `(lesson_id, user_id)` | Porta única `LessonReminders` (toda a leitura filtra `user_id`, `:35-73`); rota própria com `view` da aula; recusada em acesso técnico (`LessonReminderController.php:39-40`); fora de relatórios e de IA |
| Outras atividades e sessões | `user_id` | `TimetableActivityPolicy`, `TimetableActivitySessionPolicy` (`denyAsNotFound`); consultas por `user_id` (`TeacherTimetableController.php:175,193`) |
| Acontecimentos do calendário | `user_id` | `CalendarEventPolicy`; `AcademicYearCalendarQuery.php:255` |
| Sequências de aulas | `user_id` | `LessonSequencePolicy` |
| Modelos de relatório pessoais; edição de relatórios | `created_by` | `ReportTemplatePolicy`; `ReportPolicy::update/finalize` (a leitura é da turma) |
| Especificação da greve e motivo de ausência | `outcome_recorded_by` | `LessonOutcomeDetails::mayRead` (viaja reduzido na exportação) |

Duas notas:

- A privacidade destes dados é imposta por política e por filtro na consulta; o responsável da
  organização não os lê.
- Nenhum destes dados tem ligação a um aluno. O caderno é por turma; a sessão de apoio só tem
  `class_id` opcional.

### IA

- **Porta única.** `app/Services/Ai/Gateway/AiGateway.php` só aceita `AiAsk`, que só aceita
  `SanitisedPayload` (construtor privado; `tests/Feature/Ai/PayloadProvenanceTest.php`). A sequência
  obrigatória é lista de campos permitidos → pseudonimização → serialização → saneamento.
  `AiContext` rejeita modelos e arrays (`app/Support/Privacy/AiContext.php`). O gateway volta a
  correr `assertClean()` antes do envio.
- **Texto livre.** `FreeTextGuard` substitui nomes da lista da turma, remove nomes próprios comuns
  e **recusa o pedido** se encontrar termos de categorias especiais (saúde, contexto familiar,
  religião, etnia, orientação).
- **O que sai sobre um aluno** (síntese de acompanhamento,
  `app/Services/Progress/Ai/FollowupContext.php:9-55,94-337`): disciplina, ano de escolaridade,
  período, valores do próprio e por domínio, frases factuais determinísticas, contagens e tipos de
  registos, estado, tipo e domínio das medidas, tudo com «Aluno A» não estável entre pedidos.
- **O que nunca sai.** Descrições de registos, objetivos das medidas, detalhe disciplinar, nome,
  número, ULIDs, n.º de processo, fotografia, datas de inscrição, comentários por aluno
  (`StudentProgressController.php:240-244`), lembretes e caderno.
- **Casos de uso**, cada um com a sua capacidade (`app/Services/Ai/Gateway/AiUseCase.php:28-131`);
  Pro e Institucional, exceto o assistente de ajuda. A IA nunca escreve
  (`tests/Feature/Ai/AiNonWriteTest.php`). O consumo é registado em `ai_usage_events`, sem conteúdo.
- **Onde vive a política.** `docs/ai-core-contract.md`, ADR-0006, ADR-0007.
- **Consequência para a EE.** O `FreeTextGuard` recusará grande parte do texto típico de EE, que
  tem termos de saúde. É o comportamento certo. EE22 exige decisão e enquadramento próprios, não um
  relaxamento desta barreira.

### O modelo `Intervention`

**Campos e âmbito**

- Alvo `student | group | class` (`InterventionTargetType.php:12-14`), com contagem de
  participantes imposta (`:31-38`).
- Os participantes são inscrições, na tabela `intervention_enrollment` (`Intervention.php:137-140`).
  `enrollment_id` na própria linha só se escreve para aluno individual.
- `class_id` é NOT NULL
  (`database/migrations/2026_08_14_000100_extend_interventions_for_flexible_targets_and_legal_framework.php:64`).
- A ligação é sempre à inscrição (par aluno–turma), nunca ao aluno.

**Enquadramento legal**

- Resolvido pela data `started_on`, nunca por hoje (`LegalFrameworkResolver.php:13-16`).
- A versão fica estampada em `legal_framework_code` e o nível fica guardado
  (`docs/legal-frameworks.md:117-132`).
- Várias medidas legais por registo em `intervention_support_measures`; uma só adaptação à
  avaliação por registo.

**Estados**

- `new` («Planeada»), `in_progress`, `concluded`, `suspended`, `cancelled` (legado, já não
  oferecido) — `InterventionStatus.php:25-29`, `:66-72`.
- Todos os caminhos de criação gravam «Planeada» (`ClassCharacterisationController.php:373-452`,
  `ApplyCharacterisationImport.php:343-378`).
- Alteração em lote: `interventions.bulk-status`.

**Revisões**

- Cada revisão guarda data, apreciação opcional, nota e autor; pode reagendar ou limpar «Rever em»
  (`InterventionController.php:763-793`).
- Correspondência com os estados do referencial:

| Referencial | Hoje |
|---|---|
| não avaliada | ausência de valor (não é um estado) |
| informação insuficiente | `inconclusive` («Ainda não é possível avaliar») |
| eficaz | `effective` («Evolução favorável observada») |
| parcialmente eficaz | `partially_effective` |
| sem eficácia demonstrada | `not_effective` («Sem evolução observável») |
| — | `needs_reformulation` (a mais; é uma decisão) |

- Decisões (manter, reformular, reforçar, reduzir, cessar): não existem. Só indiretamente pelo
  estado (suspender, concluir), por `needs_reformulation` e pela nota livre.
- Não há regra automática de pendência: só a data escolhida pelo professor
  (`Intervention.php:228-231`).

**Quem vê e quem edita**

- Ver: quem leciona a turma, observadores incluídos (`SchoolClassPolicy.php:33-36`;
  `InterventionController.php:194`).
- Editar, rever, apagar: titular e coprofessores (`SchoolClassPolicy.php:164-167`, `:289-295`),
  qualquer um sobre qualquer medida da turma, sem restrição ao autor.
- O responsável de uma instituição que não lecione a turma não tem acesso.
- Uma turma arquivada não bloqueia a escrita de medidas (`docs/product-direction.md`, 9.9, «por
  decidir»).
- Plano: `module:interventions`, Base.

**Mudança de turma ou de ano**

- A medida fica na turma e na inscrição antigas. Continua editável
  (`InterventionController.php:1051-1056`), mas não aparece na turma nova.
- A deduplicação de medidas ativas é por inscrição
  (`app/Support/Interventions/ActiveSupportMeasures.php`).
- Preparar o ano seguinte só transporta perfis
  (`app/Actions/ConfigSharing/PrepareAcademicYear.php:21`).
- Medidas de uma turma de apoio e da turma curricular do mesmo aluno não se cruzam
  (`docs/reports-class-documents.md:155-156`).

**Aluno sem inscrição**

- Impossível hoje. Além de `class_id` NOT NULL, uma turma exige disciplina
  (`database/migrations/2026_07_18_000700_create_classes_and_students_tables.php:26`).
- O contorno existente é a «turma de apoio» (`SchoolClass.php:29`), que aceita alunos já existentes
  (`SupportClassStudentController.php:21-31`) — é a «estrutura artificial» que
  `product-direction.md` §1.2 quer evitar.

### Versionamento do enquadramento legal

- **Medidas e níveis:** está preparado. Classe nova com `code()` novo e estado `Draft`/`Future`; o
  registo recusa aplicá-la enquanto não for aplicável (`LegalFrameworkRegistry.php:64-66`). A versão
  de 2018 recebe `validUntil()` e passa a histórica. Duas versões para a mesma data falham de forma
  explícita (`:80-86`).
- **Custo por medida nova:** `case` no enum + migração que alarga o CHECK.
- **Medida revogada:** `levelFor()` devolve null e a referência fica `Revoked`/`Superseded`, sem
  tocar em linhas.
- **Nomes de instrumentos (RTP, PEI, PIT, PDI):** não cabem hoje. A interface só conhece medidas,
  níveis, famílias e adaptações (`InterventionLegalFramework.php:36-118`). Seria preciso um método
  novo ou um registo irmão, versionado da mesma forma.
- **Ambiguidade já anotada:** «PIT» é medida no catálogo (`SupportMeasureCode.php:46`) e documento
  nas escolas (`AcronymDictionary.php:30-33`).
- **Lacunas para a transição de 1 de janeiro de 2027:**
  - medidas iniciadas antes continuam lidas pelo regime de 2018, e uma estampa nunca é
    re-estampada — não há mecanismo de re-enquadramento;
  - não há alerta que compare estampa e regime (`docs/legal-frameworks.md:244-247`);
  - `LegalMapping::level()` usa o nível de hoje (`:248-252`);
  - «Adicionar medida» na caracterização resolve o regime por hoje, não por `started_on`
    (`ClassCharacterisationController.php:385-386`).
- Nada do DL 208/2026 está codificado (pesquisa sem resultados em `app/`, `resources/`, `config/`).
  As consequências funcionais estão na
  [validação legislativa](educacao-especial-validacao-legislativa.md).

### Motor de relatórios e documentos

**Reutilizável**

- Catálogo fechado de secções com compositores (`app/Domain/Reporting/SectionKey.php:22-65`).
- Rascunho que se regenera a partir dos dados; edição por secção com proveniência.
- Finalização que congela texto, dados, timbre, logótipo e cópia do modelo.
- Derivação que herda os juízos do professor e nunca os números.
- Modelos de sistema, pessoais e institucionais (`ReportTemplatePolicy.php:41-97`).
- DOCX (PhpWord) e PDF (Dompdf) da mesma estrutura.
- Para documentos sem persistência: o padrão do Mapa (estrutura neutra → ecrã,
  `PrintableDocument.vue`, PDF).

**O que não faz**

- Estados além de rascunho/finalizado: a recusa é deliberada (`ReportStatus.php:14-15`).
- Vários autores: só o criador edita e finaliza (`ReportPolicy.php:70-78`).
- Modelos com estrutura própria: um modelo só arruma secções do catálogo.
- Documento de aluno sem turma: `class_id` é obrigatório fora de «registos» e «escola»
  (`ReportController.php:278-285`).
- Ler a caracterização pedagógica: `EnrollmentCharacterisation` só é usado no seu controlador e na
  importação.
- Eliminar ou arquivar um finalizado (`ReportPolicy.php:89-92`).
- Importar documentos existentes.

**IA**

- Só reescreve uma secção de um rascunho; não escreve nada sozinha (`ReportRewriteController.php`).
- `RewriteGuard` recusa diagnósticos, causas e «medidas universais/seletivas/adicionais» que não
  estivessem no texto (`app/Services/Reporting/Writing/RewriteGuard.php:91-92`).
- A secção de medidas é reescrevível.

### Objetivos, progresso, evidências e anexos

- **Objetivos com indicadores:** não existem. O mais próximo é o texto livre `objective` +
  `tracking_indicator` + `frequency` de uma medida, e a sequência de revisões.
- **Progresso:** a «Evolução do aluno» mostra progresso de resultados académicos por período e
  domínio, não de objetivos. A autoavaliação é por período e nunca é somada.
- **Evidências em texto:** `EvidenceRecord` (inclui os tipos «progresso», «dificuldade», «apoio»,
  «contacto»); casos de acompanhamento só para TPC, atrasos e falta de material
  (`RecordFollowupCategory.php:19-21`); comentários por elemento; autoavaliações.
- **Ficheiros ligados a alunos:** nenhum, além da fotografia.
- **Ligações a medidas:** nenhuma. Na «Evolução do aluno» partilham só a linha do tempo.

### «Outras atividades» e sessões

- **Campos da atividade:** `user_id`, `kind` (direção de turma, apoio a alunos, reunião,
  coordenação/cargo, clube, outra), `title` (60), `class_id` opcional, `day_of_week`, `starts_at`,
  `ends_at`, `starts_on`, `ends_on`, `numbering_enabled`, `numbering_start`
  (`app/Models/TimetableActivity.php:35`; `TimetableActivityKind.php:11-16`). Sem
  `academic_year_id` (`2026_11_22_000100_create_timetable_activities_table.php:24-25`).
- **Privacidade:** do professor. Só o dono vê, edita e apaga; os outros recebem 404
  (`TimetableActivityPolicy.php:31-36`). Coprofessores da turma referida não veem as sessões
  (`TimetableActivitySessionPolicy.php:10-14`). Em acesso técnico lê-se e não se escreve
  (`ActivitySessionController.php:31-33`).
- **Ligação a turma e alunos:** `class_id` é só referência, tem de ser turma que o próprio leciona
  (`TimetableActivityRequest.php:106-119`) e nunca dá permissão. Não há ligação a alunos, grupos ou
  inscrições.
- **Recorrência:** regra semanal com vigência inclusiva; as ocorrências são virtuais e só passam a
  sessão quando o professor guarda (`ActivityOccurrences.php:15-19`;
  `SaveActivitySession.php:15-16`). Dias não letivos do ano da sessão não são registáveis
  (`ActivityOccurrences.php:88-100`).
- **Alterações e cancelamentos:** editar o bloco desloca só sessões sem registos
  (`TimetableActivityController.php:63-69`); eliminar com histórico fecha a vigência
  (`RemoveTimetableActivity.php:36-62`). Cancelar uma ocorrência é a ação `not_held`, que preserva o
  texto e não tem motivo (`app/Actions/Timetable/ActivitySessionAction.php:8-11`). Não há
  reagendamento.
- **O que a sessão regista:** sumário em texto, estado, número opcional por atividade e ano letivo
  (`SaveActivitySession.php:162-176`), e cópia de tipo, título, turma e horas. Não regista
  presenças, duração real, objetivos nem notas por aluno.
- **Painel e semana:** `ActivitySessionWeek` é a fonte única
  (`app/Services/Timetable/ActivitySessionWeek.php:22-39`), usada em `LessonWeekController.php:43`,
  `TeacherTimetableController.php:47` e `DashboardWeek.php:56-63`. No Painel a sessão é um item
  `kind: 'activity'` com estado, que liga ao Horário e não regista no próprio cartão
  (`app/Services/Dashboard/TeacherDayAgenda.php:196-224`). O diálogo de registo abre no Horário e em
  Aulas e Sumários.
- **Titularidade:** `user_id` e `organization_id` são `CASCADE`
  (`database/migrations/2026_11_24_000100_create_timetable_activity_sessions_table.php:42-43`): a
  sessão é escrita pessoal do autor.
- **Exportação e restauro:** atividades desde a v17 e sessões desde a v19, sob o nome
  `timetable_activity_occurrences`; só as do exportador, só as com registos, e só se restauram na
  conta do autor (`docs/backup-schema.md:692-770`; `GenerateDataExport.php:243-254,2908-2911`;
  `ExecuteDataImport.php:244-250`). Procedimento de recuo em `docs/activity-sessions-recovery.md`.
- **Plano:** horário, «Outras atividades», sessões e assiduidade estão atrás de `module:lessons`
  (`app/Http/Controllers/TimetableActivityController.php:45`, `ActivitySessionController.php:54`,
  `routes/web.php:640`), que pertence ao plano Pro (`database/seeders/EntitlementsSeeder.php:166`).

### Turmas de apoio

- **Semântica:** uma `SchoolClass` normal com uma coluna booleana; sem turma-base
  (`2026_11_10_000300_add_is_support_class_to_classes_table.php`, cabeçalho). Tem aulas, horário,
  sumários e inscrições próprias.
- **O que muda:** abre a porta «Adicionar aluno existente» (`routes/web.php:504-507`; numa turma
  normal dá 404: `SupportClassStudentController.php:44,58`).
- **Âmbito dos alunos reutilizáveis:** inscrição ativa numa turma que o mesmo professor leciona, do
  mesmo ano letivo e não arquivada (`app/Services/Classes/ReusableStudents.php:48-57`). Alunos de
  colegas ficam de fora (teste `SupportClassTest.php:323`). Um docente de EE que não lecione as
  turmas de origem não consegue reutilizar ninguém; só criar alunos novos pelo fluxo manual
  (`SupportClassTest.php:245`), duplicando-os.
- **Inscrição de origem:** mantém-se; cria-se uma segunda inscrição do mesmo `Student`, com data de
  entrada «hoje» (`SupportClassStudentController.php:71-76,97-107`; `SupportClassTest.php:379,478`).
- **O que o professor vê:** na turma de apoio vê a turma e o número de origem
  (`ClassController.php:266-272`; `ReusableStudents.php:140-160`). Registos, medidas, caracterização
  e assiduidade ancoram-se na inscrição (`docs/domain-model.md:138-140`), por isso os da turma de
  origem não aparecem na de apoio e vice-versa.
- **Limites do plano:** a turma conta para `ActiveClasses` (`app/Services/ClassService.php:46`); o
  aluno reutilizado não conta de novo para `ActiveStudents` se já tiver inscrição ativa
  (`app/Services/StudentEnrollmentService.php:118-130`).
- **Requisitos:** exige ano letivo e disciplina (`app/Http/Requests/ClassRequest.php:47-48`); o
  perfil de avaliação é opcional (`ClassRequest.php:57-59`).
- **Conclusão para a carteira de EE:** serve mal. Obriga a inventar disciplina e turma (contra o
  princípio 2 de §1.2), não alcança alunos de turmas alheias e parte o histórico por inscrição e por
  ano.

### Aulas, assiduidade e sumário

- **Caminho mínimo:** «✓ Lecionada» na semana é 1 POST sem campos
  (`resources/js/components/lessons/LessonQuickActions.vue:52-67`; `routes/web.php:734`); sem
  rascunho de faltas consolida «sem faltas» (`app/Actions/Lessons/MarkLessonAsTaught.php:65-72`).
  Com sumário são 2 pedidos (PATCH só do texto, `routes/web.php:726`, mais o POST) ou 1 PUT com
  sumário, recursos, TPC e faltas (`app/Http/Requests/Lessons/LessonSummaryRequest.php:38-57`). Há
  lote sem faltas (`routes/web.php:666-667`).
- **Assiduidade:** rascunho de faltas, consolidação na mesma transação, correção linha a linha com
  auditoria; estados só presente/falta; sem nota por aluno
  (`2026_11_10_000400_create_lesson_attendances_table.php`).
- **Resultado:** lecionada, professor ausente, turma em atividade externa, não realizada com causa
  (`app/Models/LessonOutcome.php:11-15`; `LessonNotHeldCause.php:15-20`).
- **Telemóvel:** ações de 44 px e menu próprio (`LessonQuickActions.vue:17-19`); o Horário tem
  agenda em lista abaixo de `lg` (`resources/js/pages/timetable/Index.vue:627`); navegação inferior
  no Painel (`docs/status.md:64`).
- **Serve de diário de EE?** Diretamente não: uma aula exige turma, tempo de horário e numeração, e
  a assiduidade é da turma. Inspira três peças a copiar para a sessão de apoio: rascunho de faltas
  com consolidação, fecho num clique a partir da agenda, e gravação parcial que não apaga os outros
  campos.

### Pedidos entre utilizadores, lembretes e prazos

- **Pedir algo a outro utilizador da organização:** não existe. A Central de Suporte liga o
  utilizador à equipa do Lapispro (`routes/web.php:182-187`; `SupportRecipientRole.php`). O convite
  é o único email entre membros (`app/Mail/OrganizationInvitationMail.php`). Não há tabela de
  notificações e o envio é síncrono (`SupportNotifier.php:21-26`).
- **Lembretes:** um por aula e por professor, só texto, sem data própria
  (`app/Models/LessonReminder.php:23`; `routes/web.php:723`).
- **Coisas com data:** acontecimentos do calendário, pessoais, com tipo, datas e horas
  (`app/Models/CalendarEvent.php`; `CalendarEventPolicy.php`); `interventions.review_on`, que gera
  pendência quando vence (`PendingWork.php:33,323`); alertas de registos à terceira ocorrência
  (`2026_11_19_000100_create_record_followup_tables.php`).
- **Tarefas com prazo:** não existe entidade. As pendências do Painel são sempre derivadas da base
  (`PendingWork.php:20-34`).

### Saída de docente e continuidade

- **Preserva:** turmas, alunos, inscrições, registos, classificações, elementos, autoavaliações,
  medidas, relatórios e todas as colunas de autoria (`docs/membership-lifecycle.md:15-23`).
- **Perde ou não transfere:** a ligação professor–turma sai sem histórico
  (`membership-lifecycle.md:61-65`). Lembretes pessoais, caderno, sequências, acontecimentos,
  atividades e sessões ficam do autor (`docs/domain-model.md:1019`). No encerramento da conta,
  atividades e sessões são eliminadas (`AnonymiseClosedAccount.php:154-161`).
- **Reatribuição:** só turmas sem nenhum professor, só pelo responsável, sempre como titular
  (`membership-lifecycle.md:67-74`). Não há substituição temporária, regresso nem coadjuvação
  atribuível.
- **Entre contas pessoais:** só exportação e restauro por professor (não por turma), aditivo, Pro,
  sem atribuir autoria (`product-direction.md:290-293`).

### Superfícies viradas para aluno e família

- **Autoavaliação por ligação assinada** (`routes/web.php:229-233`): a única com dados de um aluno
  sem autenticação.
- **Sem conta mas sem dados de alunos:** páginas públicas, contacto de suporte
  (`routes/web.php:139`), aceitação de convite (`routes/web.php:242`).
- **Indiretas:** o que o professor projeta ou entrega — «Projetar sumário», relatórios PDF/DOCX,
  pauta impressa. Não há portal, conta de aluno nem envio de emails a famílias.

## Sobreposições a evitar

Onde um módulo desenhado de raiz duplicaria mecanismos que já existem:

| Tentação | O que duplicaria | O que fazer em vez disso |
|---|---|---|
| Tabela «medidas de EE» | `Intervention` e o seu catálogo versionado; a caracterização já recusou uma segunda tabela (`ClassCharacterisationController.php:361-366`) | Estender: âncora, vigência, decisão |
| «Ficha EE» com potencialidades, interesses, necessidades e barreiras | As secções de `EnrollmentCharacterisation`, com histórico de revisões e importação | Resolver a âncora na inscrição, não recriar os campos |
| «Horário de EE» | `timetable_activities` (tipo «Apoio a alunos», recorrência, vigência, fecho sem perda) e `ActivitySessionWeek` | Estender com participantes, modalidade e local |
| «Diário de intervenção» autónomo | `timetable_activity_sessions` e, em parte, `evidence_records` do tipo «Apoio» e `intervention_reviews` | Estender a sessão com participantes, estado parcial e ligação a medidas |
| Matriz própria de adaptações à avaliação | As medidas da família `evaluation_adaptation` | Leitura derivada |
| Gerador de PEI/RTP/PDI à parte | Finalização, derivação, modelos e DOCX/PDF do motor de relatórios | Estender por tipo de relatório e secções |
| Painel de monitorização de revisões | «Rever em» e o bloco do Painel (`PendingWork.php:319`) | Reutilizar o bloco |
| «Agenda» ou lista de tarefas genérica | `calendar_events`, os lembretes das aulas e `PendingWork` | Estender `PendingWork` com as novas pendências |
| «Biblioteca de estratégias» | `report_library_entries` | Acrescentar tipos e etiquetas |
| «Grupos de apoio» sobre `class_groups` ou turmas de apoio | `class_groups` pertence a uma turma e só serve horário e sumário (`docs/domain-model.md:141-144`) | O grupo de EE é o conjunto de participantes da atividade |
| «Pedido de colaboração» pessoal de raiz | O padrão do acompanhamento dos Registos | Generalizar esse padrão |
| Segundo painel ou segunda lista de alunos | `DashboardComposer` e o diretório de alunos | Acrescentar blocos e alargar o predicado |

**Fronteira a fixar no diário.** A sessão diz o que se fez; a revisão da medida diz se resultou; o
registo «Apoio» fica para o professor curricular. Sem essa regra ficam três sítios para a mesma
frase, a somar aos seis de texto livre já apontados em `docs/status.md:107-110`.

## Restrições estruturais

O que qualquer arquitetura para a Educação Especial tem de respeitar:

1. **«Só as minhas turmas» é a única fronteira de acesso dentro da organização**, e está dita num
   só sítio (`SchoolClassPolicy`). Uma via por atribuição tem de ser igualmente única e testada por
   matriz. Nunca pode ser pesquisa aberta à organização nem uma extensão dos atalhos do responsável.
2. **Histórico centrado na inscrição.** Resultados, registos, medidas, caracterização e assiduidade
   pertencem ao par aluno × turma, com `RESTRICT` por omissão (`docs/domain-model.md:948`). O
   acompanhamento precisa de âncora própria. Mover dados existentes para `student_id` quebraria o
   cálculo, o backup (30 versões de esquema) e a regra de que a caracterização de um contexto não
   segue o aluno (`EnrollmentCharacterisation.php:17-21`).
3. **Módulos e planos.**
   - A visibilidade decide-se pelos módulos da versão de plano contratada, mais as substituições
     por organização e as concessões temporárias
     (`app/Support/Entitlements/Entitlements.php:17-25`; ADR-0008, ADR-0015).
   - Há três estados: `Allowed`, `ReadOnly` e `Locked`
     (`app/Http/Middleware/RequireModule.php:34-60`).
   - Um módulo novo entra em quatro sítios: a chave em `EntitlementsSeeder::MODULES` e nos arrays
     de plano (`database/seeders/EntitlementsSeeder.php:38-178`), o que gera uma versão nova de
     plano; `->middleware('module:<chave>')` nas rotas; um item com `'module'` em
     `config/navigation.php`; e a verificação no servidor antes de pôr dados nas props, como
     `StudentProgressController.php:206-218`.
   - Para pilotos sem mexer nos planos: `organization_module_overrides` ou `capability_grants`.
   - Alterar a composição dos planos exige autorização (`CLAUDE.md:80`), e o referencial exclui-o
     nesta etapa.
   - `lessons`, que inclui as «Outras atividades» (os apoios), pertence ao plano Pro. O plano Base
     tem limite de 300 alunos ativos, contados por inscrição (`EntitlementsSeeder.php:188`).
4. **Pertença sem papéis, com o responsável a acumular competências** (retificação, exceções,
   reatribuição, auditoria). Qualquer competência de EE atribuída «ao responsável» agrava a dívida
   de `docs/status.md:137-139`. Usar um método de política único e delegável.
5. **Ligações sem histórico.** `class_teachers` é removido sem rasto. A atribuição de EE tem de
   nascer com início, fim e autor, para suportar continuidade (EE19) e revogação auditável.
6. **Identidade cifrada com índice cego.** Só há pesquisa exata e não há ordenação por nome em SQL.
   Listas transversais grandes obrigam a decifrar em PHP; manter a paginação e conjuntos limitados.
7. **Texto livre especialmente sensível.** Um módulo de EE vai receber texto com categorias
   especiais de dados. Dados especialmente sensíveis exigem avaliação de impacto e enquadramento
   jurídico antes de serem recolhidos; os campos novos devem nascer cifrados e com regra de
   conservação.
8. **Exportação, restauro e encerramento são por turma.** Uma entidade nova que não entre neles
   fica fora da portabilidade e sobrevive ao encerramento da conta.
9. **Titularidade das sessões.** Uma sessão com participantes deixa de poder ser eliminada com a
   conta do autor e passa a seguir as regras de história pedagógica (`RESTRICT`, como
   `lesson_attendances`). O participante não pode depender de «turma que leciono»: exige a
   atribuição profissional–aluno de EE01 (`docs/domain-model.md:1085-1090`).
10. **Institucional sem uso real** (`docs/status.md:189-193`). As regras de partilha estão testadas,
    mas não foram exercitadas por utilizadores. A primeira versão de EE deve funcionar por inteiro
    na conta pessoal.
11. **Contas pessoais não comunicam.** O mesmo aluno em duas contas são registos independentes, sem
    ligação possível. A colaboração no modelo pessoal é «preparar comunicação externa e registar o
    seguimento» (`docs/product-direction.md:94-96`), não partilha de dados.
12. **Designações e lei.** O catálogo legal está em código versionado (DL 54/2018) e nada do
    DL 208/2026 está codificado. Nada de PDI, EMAEI ou ELAI como nomes de entidades ou de colunas:
    as designações vêm do enquadramento versionado.
13. **A IA não é atalho.** Nenhum campo novo entra em contexto de IA sem estar numa lista de
    permitidos; a recusa de texto com categorias especiais mantém-se.
14. **Testes locais em SQLite escondem restrições do MySQL** (`docs/status.md:124`). Os testes de
    isolamento e as migrações novas devem correr em MySQL 8.0 e 9.7.

## Achados a tratar antes de estender

Factos encontrados durante a auditoria que não são lacunas do referencial, mas que condicionam
qualquer extensão. Nenhum foi corrigido nesta etapa.

1. **Medida de grupo lida como medida da turma inteira.** O relatório individual e a «Evolução do
   aluno» tratam `enrollment_id` nulo como «turma inteira» (`StudentReportSource.php:191-203`;
   `BuildStudentProgress.php:942-943`). Uma medida de grupo tem `enrollment_id` nulo, pelo que
   aparece também em alunos que não pertencem ao grupo. É um defeito de âmbito de leitura a
   corrigir antes de EE07, EE11 e EE21; o Mapa de Medidas já lê corretamente, por `target_type`.
2. **Especificação e código divergem na importação da caracterização.** A especificação diz que a
   importação não cria intervenções
   (`docs/superpowers/specs/2026-09-20-class-pedagogical-characterisation.md`, §4.4 e §8); o código
   cria-as (`ApplyCharacterisationImport.php:343-378`).
3. **«Planeada» por omissão em todos os caminhos de criação**
   (`ClassCharacterisationController.php:373-452`, `ApplyCharacterisationImport.php:343-378`).
   Qualquer leitura operacional por estado (alertas de prova, mapa, continuidade) herda este
   enviesamento: filtrar por «Em curso» esconderia quase tudo
   (`docs/reports-class-documents.md:124-131`).
4. **As sessões das «Outras atividades» são eliminadas com a conta do autor.** `user_id` e
   `organization_id` são `CASCADE`
   (`database/migrations/2026_11_24_000100_create_timetable_activity_sessions_table.php:42-43`), a
   política responde 404 a todos menos ao dono
   (`app/Policies/TimetableActivitySessionPolicy.php:28-33`) e o encerramento da conta apaga-as
   (`app/Actions/Accounts/AnonymiseClosedAccount.php:154-161`). Servem como agenda pessoal; tal como
   estão, não servem para guardar intervenção sobre alunos que tenha de sobreviver à saída do
   docente (EE09, EE19).
5. **Nenhuma rota cria coprofessores nem observadores.** Os únicos `teachers()->attach` gravam
   `role: 'owner'` (`app/Services/ClassService.php:50`,
   `app/Actions/Organizations/AssignClassTeacher.php:38`,
   `app/Actions/DataImports/ExecuteDataImport.php:482`). `co_teacher` só aparece na CHECK
   (`database/migrations/2026_07_18_000700_create_classes_and_students_tables.php:54`); as políticas
   e os testes tratam os papéis, mas nenhuma rota os atribui.
6. **`docs/backup-schema.md` estava desatualizado quanto à versão** (dizia 26; o código está em 30,
   `app/Support/Import/Backup/BackupSchemaCompatibility.php:191`). Corrigido com esta documentação.
7. **`expected_end_on` nunca é escrito por um formulário.** A coluna existe, só é lida em
   `InterventionController.php:1380` e está ausente das regras de validação em `:873-933`.

## Limites desta auditoria

- **Nada foi executado.** A auditoria é só de leitura: os testes não foram corridos e nenhum
  comportamento foi observado em execução. Os testes citados foram lidos, não validados.
- **Autorização verificada por amostragem.** As políticas e os serviços centrais foram lidos por
  inteiro; a autorização dos cerca de 110 controladores foi verificada nos que tocam em alunos, não
  um a um.
- **Documentação lida em parte.** Foram lidos na íntegra o referencial, `legal-frameworks.md`,
  `product-direction.md` §1, §8 e §9 e as partes relevantes de `domain-model.md` (§10, §14) e de
  `reports-class-documents.md`. Só por títulos ou excertos: `product-direction.md` §3 e §5,
  `CLAUDE.md`, `evaluation-sheet-decisions.md`, `self-assessment-recovery.md`,
  `characterisation-ocr.md` e as especificações de medidas e de registos.
- **Por confirmar:**
  - que nenhuma secção do relatório de escola desce ao aluno — os compositores não foram lidos até
    ao fim;
  - que nenhum emissor de eventos de auditoria escreve nomes de alunos no `summary` — não foram
    percorridos todos;
  - se a impressão em `student-progress.print` (um GET normal) gera evento de auditoria;
  - a leitura dos comentários por elemento e por aluno entre coprofessores
    (`docs/domain-model.md:1021-1024`);
  - que a caracterização não entra em nenhum contexto de IA do aluno: a pesquisa em
    `app/Services/Ai` e `app/Services/Progress` só encontra o termo em `FollowupContext.php`, cuja
    linha exata não foi lida.
- **Referências `caminho:linha`.** São as registadas na auditoria, sobre o commit `340578c0`. Foram
  conferidas quanto ao intervalo de linhas de cada ficheiro e corrigidas as que o excediam; o
  conteúdo de cada linha citada não foi reconferido uma a uma. Deixam de valer quando o código
  mudar.
- **Fora do âmbito.** A validação legal está na
  [validação legislativa](educacao-especial-validacao-legislativa.md); as questões de operação e de
  infraestrutura não são tratadas neste documento. Não foi feita validação com docentes (ponto 8 do
  referencial).
