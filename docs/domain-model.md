# Lapispro — Modelo de domínio

**Estado:** descrição do modelo que existe em `main`. Não é uma proposta.
**Referência:** `origin/main` em `bf84ded0` (0.201.1), lido a 2026-12-02 nas
migrations (`database/migrations/`), nos modelos (`app/Models/`) e nas policies.
**Substitui:** a proposta de desenho de julho de 2026, arquivada em
[archive/domain-model-2026-07-proposta.md](archive/domain-model-2026-07-proposta.md).

Como ler:

- Este documento diz **que entidades existem, como se ligam, de quem são e o que
  é guardado**. Não repete colunas: a fonte das colunas são as migrations.
- A numeração de topo (§0 a §11, §13) é a do documento anterior, porque há
  comentários no código que a citam. As secções §12 e §14 são novas.
- **«Não existe»** quer dizer que não há tabela nem modelo. **«Proposta»** quer
  dizer que foi registada como ideia e não está aprovada nem implementada. O que
  não tem nenhuma destas marcas existe no código.
- **[por confirmar]** assinala o que não foi verificado no código para esta
  revisão.

Se este documento e o código divergirem, o código manda e o documento corrige-se.

---

## 0. Convenções transversais

| Convenção | O que está em vigor |
|---|---|
| Base de dados | MySQL (produção 8.0, CI 9.7); os testes locais correm em SQLite, que não aplica as mesmas `CHECK` ([ADR-0001](adr/0001-mysql-instead-of-postgresql.md)). |
| Chaves | `id` numérico interno; `ulid` como identificador estável, usado nas rotas e no backup. |
| Isolamento | `organization_id` em todas as entidades de negócio. O trait `BelongsToOrganization` aplica um filtro global pela organização em curso, resolvida a cada pedido ([ADR-0002](adr/0002-container-resolved-tenancy.md)). |
| Decimais | `DECIMAL` na base e aritmética exata em PHP (`App\Domain\Assessment\Bc`). Nunca vírgula flutuante. |
| Enums | Texto com `CHECK`, e um enum PHP como fonte de verdade (ficam em `app/Models/`, ao lado dos modelos). |
| Eliminação | `RESTRICT` por omissão em tudo o que é pedagógico (§11). |
| Concorrência | `lock_version` nas linhas editadas em grelha ou por mais de uma sessão: pontuações, elementos, classificações, comentários, caderno, observações. |
| Autoria | Colunas `created_by`, `confirmed_by`, `author_id`, `user_id` conforme a entidade (§12). |

**Modelos sem filtro global de organização.** Não usam `BelongsToOrganization`,
de propósito ou por serem filhos de um agregado: `StudentIdentity` (tem a coluna,
não tem o filtro: qualquer consulta tem de filtrar à mão), `ScaleLevel`,
`ItemDomainAllocation`, `ProfileVersionDomain`, `ProfileVersionPeriod`,
`SelfAssessmentQuestion`, `SelfAssessmentResponse`, `InterventionSupportMeasure`,
`InstrumentType`, `ReportTemplate`, `ReportLibraryEntry`, e as tabelas de
plataforma (planos, suporte, métricas).

---

## 1. Mapa de entidades

```text
Organização (pessoal | institucional; responsável; fuso; escala por omissão)
 ├─ Membros (utilizadores; a pertença não tem papel)
 ├─ Identidade da escola (nome oficial, morada, logótipo — para documentos)
 ├─ Ano letivo ─ Períodos · Feriados e interrupções
 ├─ Disciplinas ─ Domínios (hierárquicos)
 ├─ Escalas (do sistema ou da organização) ─ Níveis
 ├─ Perfil de avaliação ─ Versões ─ domínios e pesos · períodos
 ├─ Alunos (pseudónimo) ─ Identidade (nome, n.º, fotografia; cifrada)
 │    └─ Acompanhamentos (aluno ↔ profissional; responsabilidades; vigência; texto cifrado) — §10.11
 └─ Turma (= turma × disciplina; ano letivo; versão do perfil; estado)
     ├─ Professores da turma (titular | coprofessor | observador)
     ├─ Inscrições (aluno ↔ turma; estado; datas)
     │    ├─ Participação na disciplina · Resultados externos
     │    ├─ Caracterização do aluno
     │    └─ Pertença a grupos (intervalos de datas)
     ├─ Grupos (T1/T2)
     ├─ Tempos do horário → Aulas → Sumário · Plano · Assiduidade · Retificações do resultado
     ├─ Elementos de avaliação → Grupos · Questões → Alocação a domínios
     │    ├─ Pontuações (questão × inscrição)
     │    ├─ Comentário por aluno · Observação dos resultados
     │    └─ Importações de grelha
     ├─ Classificações (inscrição × período × âmbito) → Fotografia do cálculo
     ├─ Apreciações por domínio decididas pelo professor
     ├─ Avaliações intercalares · Pautas guardadas (fotografias)
     ├─ Autoavaliações (modelo, perguntas, respostas)
     ├─ Registos pedagógicos → Casos de acompanhamento → «Registado no Inovar»
     ├─ Medidas educativas (aluno, grupo ou turma) → Medidas legais · Revisões
     ├─ Caracterização da turma · Caderno da turma
     ├─ Migrações de perfil
     └─ Relatórios → Secções

Do professor, sem pender de uma turma: outras atividades do horário e as suas
sessões, sequências de aulas, acontecimentos do calendário, exportações e
importações de dados, modelos de relatório pessoais.

Da plataforma (fora da organização): utilizadores, planos e versões, módulos,
subscrições e pagamentos, vouchers, concessões temporárias, Central de Suporte,
métricas de utilização, consumo de IA, definições da plataforma, auditoria.
```

---

## 2. Organização, pessoas e estrutura académica

### 2.1 Organização, utilizadores e pertença

- **`organizations`**: `type` (`personal` ou `institutional`), `owner_id` (o
  responsável), fuso, jurisdição, `default_scale_id` (a «escala da organização»,
  com que os perfis novos abrem), marcas de conta de teste e de classificação de
  utilização, e as datas de pedido de encerramento.
- **`organization_memberships`**: liga um utilizador a uma organização, com a
  data de entrada. **Não tem papel.** Na organização só há duas condições: ser o
  responsável (`owner_id`) ou ser membro.
- **`organization_invitations`**: convites por email, com validade.
- **`organization_identities`**: os dados da escola que saem nos documentos
  (nome oficial, morada, código, logótipo).
- **`users`**: conta global. Capacidades de plataforma em colunas próprias:
  `is_platform_admin`, `is_support_technician`, `can_view_usage_insights`,
  `can_control_usage_collection`.

Uma conta pessoal é uma organização `personal` com um só membro, que é o
responsável. O mesmo esquema serve os dois tipos.

**Não existe** tabela de escolas (`schools`) nem de funções profissionais
(direção, coordenação, direção de turma, Educação Especial). Ver §14.

### 2.2 Ano letivo, disciplinas, turmas, alunos e inscrições

- **`academic_years`** e **`academic_periods`**: o ano (`draft`, `active`,
  `closed`, `archived`) e as suas unidades temporais (semestre, período,
  trimestre, módulo; `draft`, `open`, `closed`, `archived`). Quase tudo o resto
  depende dos períodos: perfis, elementos, classificações, alertas, relatórios.
- **`academic_calendar_exceptions`**: feriados e interrupções. São eles, e só
  eles, que retiram aulas ([ADR-0012](adr/0012-imported-calendar-dates-are-events-not-holidays.md)).
- **`subjects`**: disciplinas da organização.
- **`classes`** (modelo `SchoolClass`): **uma linha é o par turma × disciplina**
  num ano letivo. Guarda ano de escolaridade, designação, a **versão concreta**
  do perfil de avaliação (`assessment_profile_version_id`), o estado
  (`preparation`, `active`, `closed`, `archived`), `archived_at` e
  `is_support_class` (turma de apoio, que reutiliza alunos de outras turmas).
- **`class_teachers`**: liga professores à turma com um papel: `owner`
  (titular), `co_teacher` (coprofessor) ou `observer` (observador). Guarda também
  a cor da turma para esse professor. É a única fonte de «quem leciona hoje» e
  de todas as permissões sobre a turma (§12.1).
- **`class_teaching_periods`** (modelo `ClassTeachingPeriod`): o **histórico da
  responsabilidade** pela turma. Uma linha é um período em que uma pessoa esteve
  ligada à turma, com o papel desse período, `started_at`, `ended_at` (nulo = em
  vigor), a razão do início (`class_created`, `assigned`, `restored`,
  `role_changed`, `backfilled`, `other`), a razão do fim (`member_left`,
  `member_removed`, `role_changed`, `other`) e quem praticou cada ato, quando se
  sabe (`started_by`, `ended_by`). Só identificadores, sem nomes; a organização
  resolve-se pela turma. Um período em vigor corresponde a uma linha de
  `class_teachers`; quando a ligação é apagada (saída ou remoção de um membro) o
  período termina e fica. **É registo, não regra:** nenhuma política o lê e um
  período terminado não dá acesso a nada. Escreve-se num só sítio, pelos eventos do
  modelo pivot `ClassTeacher`, com a razão e o autor dados pelo caminho
  (`ClassTeachingHistory`). A turma é `CASCADE` e as pessoas são `RESTRICT`, como
  em `class_teachers`. Não viaja na exportação pessoal; o restauro abre um período
  novo (`restored`). Leem-no só as páginas do responsável da organização
  («Turmas a Reatribuir» e «Substituições»), completo e por ordem, enquanto a
  turma existir ([membership-lifecycle.md](membership-lifecycle.md)). As
  substituições acrescentaram razões: início `substitution`, `ownership_transfer`
  e `handover`; fim `substitution_ended`, `ownership_transfer` e `handover_ended`.
- **`class_substitutions`** (modelo `ClassSubstitution`): diz que **uma ligação de
  `class_teachers` existe por causa de uma substituição**, e até quando. Dois
  tipos: `temporary` (o substituto, ligação `co_teacher`, enquanto o titular
  mantém a titularidade e o acesso) e `handover` (o anterior titular, ligação
  `observer`, a consultar a turma para a passagem de testemunho). Guarda
  `starts_on`, `expected_end_on` (fim previsto: só informação e pendência),
  `ends_on` (fim efetivo: o **último dia de acesso**, inclusivo, no dia civil da
  organização; obrigatório na passagem de testemunho), `ended_at` e a razão do fim
  (`ended`, `withdrawn`, `expired`, `became_owner`, `link_removed`), e quem criou e
  quem terminou. **Não dá acesso:** quem dá acesso é a ligação, com um papel que já
  existia; esta linha explica-a e é por ela que a ligação é apagada no dia certo
  (`ClassSubstitutions::expireDue()`, pelo comando `classes:end-due-substitutions`
  e, para a própria pessoa, em cada pedido autenticado). Só identificadores, sem
  nomes; a turma é `CASCADE` e as pessoas são `RESTRICT`. Não viaja na exportação
  pessoal. As substituições temporárias são também o intervalo por omissão da vista
  derivada «Enquanto esteve ausente» (§12.6), que não guarda nada.
- **`students`**: só um código pseudónimo. **`student_identities`** (uma por
  aluno): nome e número cifrados (a data de nascimento e o caminho da fotografia não), fotografia. A separação é o
  que permite esvaziar a identidade sem apagar a história (§11).
  **Um aluno tem uma identidade única na organização.** Antes de criar um aluno
  (inscrição manual, aluno novo em «EE/Inclusão», lista de turma) pergunta-se se
  já existe um parecido (`PossibleStudents`, sobre a única regra de semelhança,
  `StudentLikeness`): o sistema **sugere, nunca decide** — «usar este aluno» ou
  «é outro aluno: criar novo» —, e homónimos são pessoas diferentes. O âmbito de
  quem pergunta é o que já alcança hoje: turmas que leciona (sem observador),
  alunos que acompanha e, numa conta pessoal de que é dono, todos os da conta;
  numa instituição nunca os de colegas, e nunca outra organização. O ULID
  escolhido revalida-se no servidor (`find`) e um fora do âmbito responde como um
  que não existe. Usar o existente só acrescenta uma inscrição
  (`StudentEnrollmentService::enrollExisting`): o pseudónimo, a identidade, os
  acompanhamentos, as medidas e os objetivos ficam como estavam.
- **`enrollments`**: a inscrição de um aluno numa turma, com número na turma,
  datas de entrada e saída, estado (`active`, `transferred_out`, `left`,
  `concluded`) e motivo. **É à inscrição, e não ao aluno, que se ligam** as
  pontuações, classificações, registos, medidas, assiduidade e caracterização.
  Um aluno em duas turmas tem duas inscrições independentes.
- **`class_groups`** e **`class_group_memberships`**: grupos de uma turma
  desdobrada. A pertença é um intervalo de datas, por isso «quem estava em T1
  naquele dia» tem sempre resposta. O grupo só interessa ao horário e ao sumário;
  a avaliação é sempre da turma inteira.
- **`subject_participations`**: períodos em que o aluno **não** frequenta a
  disciplina (por exemplo, um percurso alternativo). A ausência de linha
  significa «frequenta».
- **`external_subject_results`**: a classificação vinda de fora para esses
  alunos. Fica em tabela própria e nunca entra no cálculo.

Limitação conhecida: os estados `transferred_out` e `left` só são escritos pela
importação da lista de turma; não há ação manual para marcar uma saída.

**Depois da saída (0.218.0, ajustado na 0.219.0).** Uma inscrição que já não
está ativa mantém todo o histórico legível e entra nos cálculos como antes. O
que se distingue é **uma avaliação nova** do **registo de uma avaliação que o
aluno fez**:

- **Pontuações.** A regra vive num só sítio, `Enrollment::scoreRefusalFor()`.
  São aceites sem exceção quando o elemento foi **comprovadamente aplicado antes
  da saída**: a inscrição tem data de saída (`left_on`) e a data de aplicação do
  elemento não é posterior. Sem data de saída registada, ou com o elemento
  aplicado depois, é precisa a autorização excecional. A aplicação nunca
  presume uma data de saída. Vale para a grelha, a gravação automática e as
  importações de correção.
- **Importação de correção.** Uma linha de um aluno nessa situação não recusa o
  ficheiro: a pré-visualização lista essas linhas, uma a uma, com o motivo; as
  restantes são importadas com confirmação expressa, e o resultado diz quantas
  ficaram de fora e porquê.
- **Autoavaliações.** Uma submissão depois da saída é nova: continua a exigir a
  autorização (`Enrollment::acceptsNewAssessments()`). As já submetidas
  consultam-se na lista da turma, num grupo próprio, só de leitura.
- **Não são bloqueados:** classificações, Pauta, avaliações intercalares e
  comentários por aluno. Concluem a avaliação do período em que o aluno
  frequentou a turma, com os mecanismos de consolidação, retificação e auditoria
  de sempre, e nenhum deles escreve pontuações. Registos novos, medidas novas e
  assiduidade têm regra própria, anterior.

Em «Alunos que já não integram a turma» há três ações, todas com registo de
auditoria:

- **Indicar a data de saída** — um facto, sem justificação: entre a data de
  entrada e hoje. É o que permite lançar as pontuações dos elementos anteriores.
- **Autorizar avaliações após a saída** — com justificação escrita e confirmação
  expressa. O estado, a data e o motivo da saída não mudam. Pode ser retirada; o
  que foi lançado fica. Termina sozinha quando a inscrição muda de estado.
- **Reativar a inscrição** — com justificação e confirmação. A mesma inscrição
  volta a `active`, limpam-se a data e o motivo da saída, e conta para o limite
  de alunos ativos do plano. Nada do que dela depende é tocado.

**Quem pode** — uma só habilidade, `SchoolClassPolicy::grantEnrollmentExceptions`:
numa conta pessoal, quem leciona a turma e não é observador; numa instituição, o
responsável da organização, e só ele. Uma delegação futura muda apenas esse
método. O responsável não passa a ver as turmas dos colegas: tem uma página
própria por turma, a partir de «Retificações», que mostra apenas os alunos que
saíram (nome, número, estado, datas), a autorização em vigor e o histórico — sem
pontuações, classificações, registos ou notas.

**Justificações.** Leem-se no histórico «Autorizações excecionais e saídas», na
página da turma (quem a leciona e não é observador) e na página do responsável.
Vêm dos eventos de auditoria da própria turma; as páginas gerais de atividade
mostram só o nome do evento, nunca a justificação.

As colunas `late_assessment_*` são estado do destino: não vão no backup nem são
escritas pelo restauro, e recuperar histórico por restauro não as concede.

### 2.3 Escalas

- **`scales`**: do sistema (`organization_id` nulo: 1 a 5, 0 a 20, 0 a 100) ou
  da organização. `frozen_at` marca a escala usada por uma versão ativada; mudar
  uma escala congelada cria uma cópia (`derived_from_scale_id`).
- **`scale_levels`**: código, designação, valor, banda de conversão
  (`band_min_normalized`, `band_max_normalized`), `is_negative` e `inovar_code`
  (o texto que sai na exportação para o Inovar).

Uma escala pode não ter níveis (percentagem, 0 a 20). Nesse caso não há menção,
só número.

### 2.4 Conceitos pedagógicos estáveis

- **`domains`**: domínios de uma disciplina, com hierarquia opcional
  (`parent_domain_id`), código, ordem e cor. O peso **não** vive aqui: vive na
  versão do perfil (§3).
- **`instrument_types`**: tipos de elemento de avaliação (teste, ficha,
  trabalho), do sistema ou da organização.

**Não existe** a entidade «critério» (`criteria`). O que a aplicação chama
critério numa grelha é uma questão do elemento (§4); o comentário de critério é
uma coluna dessa questão.

---

## 3. Perfis de avaliação e versões

- **`assessment_profiles`**: a identidade estável (nome, disciplina, ano letivo,
  `current_version_id`). Tem eliminação lógica. `archived_at`
  marca um perfil **arquivado**: deixa de ser sugerido para utilizações novas,
  sem eliminar nem alterar nada do que já foi avaliado. O perfil não tem coluna de
  estado: «disponível» é `current_version_id` não nulo, e «disponível para
  utilizações novas» é isso e `archived_at` nulo (`AssessmentProfile::suggestible()`).
  **`assessment_profile_grade_levels`** lista os anos de escolaridade que cobre.
- **`assessment_profile_versions`**: a regra. Guarda a escala, o modo dos pesos,
  o modo do resultado do período, o modo do acumulado, o tratamento das ausências
  (`exclude_all`, `zero_all`, `zero_unjustified_only`, `exclude_all_warn`), o
  arredondamento (modo, casas e fase) e o estado (`draft`, `active`,
  `superseded`, `retired`).
- **`profile_version_domains`**: os domínios da versão e **os seus pesos**.
- **`profile_version_periods`**: os períodos da versão, o peso de cada um na
  avaliação contínua e se conta para o acumulado.
- **`class_profile_migrations`**: o registo de cada mudança de versão numa turma
  (origem, destino, impacto previsto, motivo, quem confirmou).
- **`class_domain_reassociations`**: o registo de cada reassociação dos elementos
  de avaliação de uma turma aos domínios da versão atual do perfil (decisão 9.6).
  Guarda a versão em vigor, o mapeamento domínio de origem → domínio de destino, o
  estado exato das alocações tocadas antes e depois (`allocations_before` e
  `allocations_after`, por pergunta), o impacto nas propostas mostrado, o motivo,
  quem confirmou e em nome de quem (acesso técnico). Imutável; não toca em
  pontuações, cotações, momentos consolidados nem decisões. Fica fora do backup,
  como `class_profile_migrations`.

**Não existem** `profile_version_criteria`, `profile_version_instrument_types`
nem `profile_version_coverage_rules`.

### 3.3 Regras de versionamento

> **Princípio orientador (responsável, 27/12/2026, DEC-RESP-20261227-T):** as
> evidências de avaliação (pontuação obtida, cotação, resposta registada) são
> independentes dos critérios que as interpretam (domínios, pesos, alocações).
> Reformular critérios — mesmo com instrumentos corrigidos — reinterpreta as
> evidências; nunca as apaga, duplica ou obriga a reintroduzi-las. Ver
> `docs/PRINCIPIOS-DO-LAPISPRO.md` §7. A auditoria estrutural desta capacidade
> está em curso; até lá vale a regra 9.6 (domínios removidos) e a regra
> transitória do ADR-0022 (as questões de domínios retirados contam para a
> classificação do elemento e ficam fora do cálculo do período).

1. Uma versão nasce em rascunho. Ao ser ativada fica congelada e a anterior
   passa a `superseded`. Só há uma versão ativa por perfil.
2. Uma versão congelada não se edita. Mudar domínios, pesos, escala ou regras é
   criar uma versão nova.
3. **A turma aponta para uma versão concreta.** Ativar uma versão nova não muda
   nenhuma turma.
4. Migrar a turma é um ato explícito, com pré-visualização e motivo. Recalcula
   as propostas abertas; as decisões confirmadas e publicadas ficam presas à
   versão em que foram tomadas (`classifications.assessment_profile_version_id`).
   A pré-visualização (migração e reassociação) calcula o «depois» pelo mesmo
   caminho que grava as propostas (`FormalProposalBasis`) e lista tudo o que é
   reescrito: propostas do período, acumuladas e de alunos que não frequentam.
5. Uma decisão lê-se sempre na escala em que foi tomada e nunca é convertida.

**Rótulos para o utilizador.** Os estados guardados não mudam; a interface diz
`draft` → «Em preparação», `active` → «Disponível», `superseded` e `retired` →
«Arquivada» (com «substituída pela versão N» quando há substituta).
`ProfileVersionStatus::userLabel()` é a única tradução. Um perfil arquivado diz-se
«Arquivado»; um perfil sem versão disponível nem em preparação, «Sem versão
disponível» (nunca «Em preparação»).

**Arquivar (9.3).** Arquivar um perfil põe `archived_at`; arquivar a **versão
disponível** passa-a de `active` a `retired` e limpa `current_version_id` (a mesma
escrita controlada de `ActivateProfileVersion` sobre uma linha congelada, nunca no
conteúdo da regra). Recuperar desfaz-o: um perfil volta a ser sugerido; uma versão
`retired` volta a `active`, só se o perfil não tiver outra versão disponível (só
há uma de cada vez). Nada se elimina e as turmas mantêm a versão que têm: o cálculo
lê sempre a versão da própria turma. O que muda é o que se **sugere**: seletores de
perfil das turmas, oferta de «Rever e aplicar alterações», origem de uma
reutilização ou duplicação. O servidor recusa uma atribuição **nova** (criar
turma, trocar perfil, migrar) para uma versão `retired` ou de um perfil arquivado
(`AssessmentProfileVersion::assignmentRefusal()`); uma turma que já a usa guarda o
formulário sem problema. Um perfil com versões ativas, substituídas ou retiradas
nunca é elegível para eliminação (`AssessmentProfilePolicy::delete`). Só quem gere
os perfis (`AssessmentProfilePolicy::archive`/`restore`, a porta de `update`).

**Ações sobre as versões** (todas só do responsável que a `AssessmentProfilePolicy`
já autoriza, nenhuma toca numa turma, classificação ou momento):

- *Histórico* (`assessment-profiles/{perfil}/versions`): versões, datas,
  `activated_by`, `change_note`, turmas por versão e turmas visíveis ao
  utilizador, com a ligação à pré-visualização de impacto.
- *Nota de alteração*: `change_note` da versão em preparação, opcional, até 500
  caracteres. Não entra na auditoria (texto escrito por uma pessoa).
- *Comparação* (`.../versions/compare`): `ProfileVersionComparison`, o mesmo
  documento que a pré-visualização de impacto lê.
- *Descartar a versão em preparação*: só com versão disponível, e só se nenhuma
  tabela a referenciar (`DiscardDraftVersion::REFERENCES`, conferida por um teste
  com as chaves estrangeiras). Evento `profile_version.discarded`.
- *Duplicar no mesmo ano*: `DuplicateAssessmentProfile`, pelo escritor da
  reutilização entre anos; versão 1 em preparação. Evento
  `assessment_profile.duplicated`.
- *Aplicar a uma turma* (`classes.profile-migration.*`, `classes.profile.update`):
  `SchoolClassPolicy::applyProfileVersion` (**só o professor titular**, pivot
  `owner`, nos dois modelos; não os coprofessores, os observadores nem o
  responsável de uma instituição que não leciona a turma — numa organização
  pessoal, uma turma sem titular cai no dono que a leciona). Alargar a regra numa
  instituição é uma decisão de produto por tomar.
- Uma versão nova em preparação herda da versão disponível (ou, se esta foi
  arquivada, da mais recente) as regras de mínimos e, por domínio, as contagens
  esperadas/mínimas de elementos.
- *Domínios removidos* (9.6): uma pontuação dada a um domínio que a versão atual
  da turma já não tem **fica guardada** e mostra-se no contexto da versão em que
  foi registada («Domínio X — versão 2 do perfil; fora do cálculo do período»,
  `RemovedDomainContext`). Nunca regressa ao cálculo do período (desempenho por
  domínio, pauta, acumulado) e os momentos consolidados nunca se recalculam.
  **Exceção (§6.0):** conta para a classificação do elemento, como todas as
  questões aplicáveis, e não para o período (decisão da coordenação, a confirmar
  pelo responsável). Um elemento que ainda usa um domínio retirado pode ser
  guardado como está (a mesma questão, o mesmo domínio, a mesma repartição);
  nunca se cria nem se altera uma associação a esse domínio.
- *Preparar o ano letivo* (9.4, `academic-years/{ano}/prepare`): reutiliza vários
  perfis disponíveis de outros anos pelo mesmo mecanismo da reutilização de um
  perfil (`PrepareAcademicYear`); as cópias nascem em preparação e nada mais se
  copia (turmas, alunos, classificações, pontuações, registos, medidas,
  intervenções).

---

## 4. Elementos de avaliação e recolha

O código e as tabelas dizem `instrument`; a interface diz «elemento de
avaliação». São a mesma coisa.

- **`instruments`** (§4.1): pertence a uma turma e a um período. Tem tipo,
  título, data de aplicação, estado (`draft`, `prepared`, `in_correction`,
  `completed`, `published`, `cancelled`, `archived`), finalidade,
  `counts_toward_classification`, cotação total e os campos da anulação. Tem
  eliminação lógica: elimina-se sem resultados; com resultados, anula-se.
- **`instrument_groups`**: grupos de questões dentro do elemento.
- **`instrument_items`** (§4.2): as questões, com cotação, modo de pontuação,
  marca de bónus e `criterion_note` (comentário privado do professor sobre a
  questão; acompanha a grelha quando esta é copiada para outra turma).
  **Conteúdo ou aprendizagem (P8.1, D1).** `label` (≤500, facultativo) é a
  linha «Conteúdo» da grelha e do formulário: o conteúdo ou a aprendizagem que a
  questão (ou critério de rubrica) avalia, em texto livre, sem lista nacional
  fechada nem campo novo. Já alimenta a «Análise por questão» («Por conteúdo»),
  a importação de grelhas e a cópia de segurança. As sugestões vêm da própria
  turma e das outras turmas da mesma disciplina onde o professor leciona (não as
  que só observa), na mesma organização.
  **Bónus no motor v1.2** (`CalculationEngine::VERSION`; adenda definitiva do
  bónus e DEC-RESP-20261224-C/D). O limite é por aluno × elemento × domínio: o
  bónus soma ao numerador, nunca ao denominador, e só até à margem
  (cotação normal aplicável − pontos normais obtidos). O excedente não passa a
  outro domínio, elemento ou momento, e vários bónus do mesmo domínio somam-se
  antes do limite. Espera enquanto houver uma questão normal desse domínio e
  elemento por corrigir ou em revisão (o resultado fica parcial). Não se aplica
  sem cotação normal aplicável nem a quem faltou a todas as normais. A margem
  conta-se antes do desconto, e um desconto nunca leva o elemento abaixo de 0
  no domínio. As células ficam como o professor as lançou. A explicação leva,
  por domínio, `bonus` (atribuído, aplicado, estado, descontos, piso e
  `adjustment`) e, no topo, `bonus_without_domain`, só onde existem.
  As superfícies não refazem a regra: a grelha de correção, «Avaliações» e o
  PDF da grelha leem o `BonusSummary` do servidor (atribuído, aplicado,
  contributos por questão, `adjustment`, estados). O total da grelha são os
  pontos lançados mais o `adjustment`, com até 2 casas no «Bónus atribuído ·
  Aplicado». Com células por guardar, o total espera pela gravação. Os
  subtotais de grupo com bónus são só descritivos (sem menção). No PDF, a
  pontuação obtida continua a ser a soma das células, com uma nota quando a
  classificação aplica o limite; o painel do acumulado mostra o «Ajuste do bónus»
  de cada elemento.
- **`item_domain_allocations`** (§4.3): que percentagem de cada questão conta
  para cada domínio.
- **`student_item_scores`** (§4.4): a pontuação de uma inscrição numa questão,
  com o estado do resultado (§5), os pontos ou o nível, e `lock_version`. **É o
  facto de base de toda a avaliação.**
- **`enrollment_instrument_applicability`** (§4.5): exceções à regra por omissão
  de que um aluno só é abrangido pelos elementos aplicados enquanto pertencia à
  turma. Normalmente vazia.
- **`instrument_student_comments`**: comentário privado do professor sobre um
  aluno num elemento. Não é copiado com a grelha.
- **`results_analysis_notes`**: a observação geral do professor no separador
  «Resultados» de um elemento.
- **`correction_imports`**: cada importação de uma grelha (Intuitivo ou
  ficheiro), com o ficheiro, o mapeamento e o resumo.

Um elemento de diagnóstico nunca conta para a classificação.

---

## 5. Estados de resultado

Enum `ResultState`, guardado em `student_item_scores.result_state`.

| Estado | Na interface | Entra no cálculo? |
|---|---|---|
| `pending` | Por avaliar | Não. Falta de dado nunca é zero. |
| `assessed` | Avaliado | Sim: é o único estado com número. |
| `absent` | Ausente | Conforme o tratamento das ausências da versão do perfil. |
| `absent_justified` | Ausência justificada | Idem; separado para a opção «zero só nas injustificadas». |
| `exempt` | Dispensado | Não. |
| `not_applicable` | Não aplicável | Não: sai do numerador e do denominador. |
| `annulled` | Anulado | Não. |
| `under_review` | Em revisão | Não; bloqueia a publicação. |

O estado de um aluno num elemento inteiro é **derivado** destas células sempre
que é preciso. Não há tabela para ele.

---

## 6. Resultados: o que é calculado e o que é guardado

**Não há tabelas de resultados calculados.** O resultado de um aluno num
elemento, num domínio, num período ou no ano é calculado em memória sempre que é
pedido, a partir das pontuações e da versão do perfil da turma. As tabelas
`instrument_student_results`, `student_domain_results` e
`student_overall_results`, previstas na proposta de julho, **nunca foram
criadas** (§6.1 e §6.2 do documento anterior).

Há um só motor, `App\Domain\Assessment\CalculationEngine`, com um único ponto de
arredondamento (§9). Grelha, Resultados, Pauta, Quadro Síntese, documentos e
exportações leem as mesmas células calculadas; nenhum ecrã calcula por conta
própria ([ADR-0004](adr/0004-pedagogical-calculation-rules.md)).

### 6.0 A classificação de um elemento (DEC-RESP-20261227-S, [ADR-0022](adr/0022-classificacao-do-elemento-e-o-desempenho-demonstrado.md))

**A classificação de um elemento de avaliação por pontos é o desempenho
efetivamente demonstrado nele: pontuação obtida / cotação total aplicável × 100.**
Fonte única: `InstrumentPointsSummary` (DECIMAL, valor canónico do motor). A
apreciação qualitativa e as cores derivam dela e da escala configurada.

- A cotação aplicável exclui «Não aplicável», dispensadas (adaptação individual),
  anuladas, por avaliar e em revisão; uma falta conta como zero ou fica fora
  conforme a regra de faltas do perfil. Cada questão conta uma vez, seja qual for
  o número de domínios a que está associada. O bónus segue a regra do motor.
- As questões de um **domínio retirado** da versão (§9.6) **contam para a classificação
  do elemento** (todas as questões aplicáveis, como a grelha sempre somou) e **não para o
  período**: no desempenho por domínio, na pauta e no acumulado a §9.6 mantém-se. É o
  mesmo número em todas as superfícies. Decisão da coordenação, a confirmar pelo
  responsável; ponto único `InstrumentPointsSummary::includesRemovedDomainQuestions()`.
- Sem classificação, o **estado** lê-se das células de todas as questões que contam
  (como em «Avaliações»), e não da explicação do motor: um elemento sem domínios
  continua a dizer «Faltou» ou «Dispensado».
- O **desempenho por domínio** é o do motor, domínio a domínio.
- A **média ponderada dos domínios** depende dos pesos do perfil: é a regra do
  período e do acumulado (§6.3, ADR-0004), aparece na grelha como indicador
  secundário («Média ponderada dos domínios») e **nunca** é apresentada como a
  classificação de um elemento. Um `CalculationOutcome` calculado sobre um só
  elemento é essa média — não a classificação dele.
- Não se aplica a rubricas, registos qualitativos nem observação direta, nem ao
  Ensino Superior (regras próprias).
- Nomes nos ecrãs: «Classificação do elemento» (Resultados, Excel), «Pontuação
  obtida» (grelha, documento imprimível; antes «Pontuação bruta»),
  «Classificação» (coluna do documento imprimível), «Apreciação global»
  (Resultados), «Média ponderada dos domínios» (grelha; antes «Global ponderada»).

**Percentagens mostradas: truncadas, nunca arredondadas.** A menção é atribuída
ao valor normalizado sem arredondar; por isso toda a percentagem normalizada
que se mostra ao lado de uma menção (ecrã, CSV, Excel, papel) é cortada à casa
mostrada (`PercentageDisplay` em PHP, `truncatePercent` em TypeScript). Assim
49,46 lê-se 49,4 e nunca 49,5, o limiar de «Suficiente». É só apresentação: o
valor guardado, as bandas e o arredondamento da proposta não mudam.

### 6.3 Período e acumulado

O âmbito (`ClassificationScope`) é `period` ou `accumulated`. O acumulado não é
a média dos períodos: o motor reprocessa os elementos de todas as unidades que
contam, até à do momento.

### 6.4 As duas leituras do ano

Decisão de 2026-09-07. As duas existem lado a lado e nenhuma substitui a outra.

| | O que é | Papel |
|---|---|---|
| **Avaliação contínua** | Média dos resultados formais de cada unidade temporal, com os pesos de `profile_version_periods` quando existem. Também se lê por domínio (§6.4.0). | **Formal.** É dela que sai a proposta de nível. Serviço `ContinuousAssessment`. |
| **Desempenho acumulado** | Os elementos de avaliação do ano reprocessados pelo motor. Cada valor pode ser decomposto na conta que o produziu (§6.4.1). | **Analítico.** Leitura complementar. |

As avaliações intercalares são fotografias e não entram na avaliação contínua.
Uma unidade sem resultado não é um zero e não entra no denominador. Os exemplos
trabalhados estão no documento arquivado, §6.4 a §6.4.1.

**Como cada uma se chama nos ecrãs (0.292.0).** Só linguagem e apresentação; nenhum
valor muda.

| Nome | O que é | Onde se vê |
|---|---|---|
| Resultado do período | Média ponderada dos elementos desse período | Resultados, coluna «Média Ponderada» |
| Avaliação contínua | A leitura formal do ano (acima) | Quadro Síntese, «Leitura anual (avaliação contínua)» |
| Desempenho acumulado | Os elementos do ano reprocessados pelo motor | Estatística, Evolução do aluno, relatórios de evolução |
| Proposta calculada | A proposta do Lapispro **em qualquer unidade com pelo menos uma anterior**: nasce da avaliação contínua até essa unidade (`FormalProposalBasis`), e não só do resultado da unidade. A primeira unidade propõe a partir de si própria | Resultados, Classificações, Pauta |
| Classificação final | A decisão do professor na unidade que fecha o ano | Resultados, Classificações, Pauta, Quadro Síntese |

«Avaliação contínua» nunca nomeia o desempenho acumulado, e vice-versa. A unidade que
fecha o ano só se distingue havendo mais do que uma; o servidor decide-o
(`FormalProposalBasis::isFinalUnit`) e as páginas recebem `isFinalUnit`. Se a
proposta nasce da avaliação contínua até à unidade (qualquer unidade com uma
anterior) di-lo `proposalFromContinuous` (`FormalProposalBasis::isFromContinuous`).
A ponderação incide sobre o resultado formal de cada unidade — nunca sobre
médias acumuladas — e as unidades posteriores à proposta não entram.

**O que se exporta para o Inovar (decisão de 2026-12-21).** A referência da
exportação é sempre a **avaliação contínua formal** até ao momento em causa, com
as decisões do professor. Nunca é o desempenho acumulado, que é analítico, nem
uma fotografia de um intervalo (avaliação intercalar ou leitura circunscrita a um
período), que é só informativa. Nas unidades intermédias, a proposta também
resulta da avaliação contínua até essa unidade; uma unidade sem resultados não
conta como zero, e a média incide sobre os resultados de cada unidade, nunca
sobre médias já acumuladas. Ver
[product-direction.md §3.10](product-direction.md). O alinhamento da
implementação foi aprovado e está em curso
([evaluation-sheet-exports.md](evaluation-sheet-exports.md#a-avaliação-contínua-é-a-referência-do-que-se-exporta)).

**Período aberto por omissão.** Resultados, Classificações e Pauta (e a exportação CSV
da Pauta), sem período no pedido, abrem o corrente (`CurrentPeriod::among`): o que
contém hoje; senão o último já iniciado; senão o primeiro. Um período pedido
explicitamente prevalece. Não se calcula nada: só se escolhe qual mostrar.

**Proposta desatualizada.** A regra de comparação entre a proposta guardada e a que os
dados de hoje produzem é única (`ProposalFreshness`) e é a mesma que
`ConfirmClassification` aplica antes de deixar confirmar; a Pauta, a grelha de
Resultados e as Classificações usam-na para avisar antes de «Usar proposta».
Numa unidade intermédia, o aviso diz também que a proposta passou a resultar da
avaliação contínua até esse período (propostas guardadas antes da mudança; nunca
são reescritas sozinhas, e as confirmadas ficam intactas).

### 6.5 Momentos e fotografias

Cada unidade temporal tem dois momentos (`SheetMomentKind`): intercalar e final.

- O momento final lê-se do **estado de hoje**. A Pauta de um período é
  reeditável e reflete correções posteriores.
- O momento intercalar lê-se **só** da fotografia guardada. Sem fotografia,
  aparece vazio.
- Uma fotografia nunca é recalculada.
- Também conta como fotografia do momento a pauta guardada **com a exportação
  para o Inovar** (`adapter = 'inovar'`, âmbito do período): lê-se só do
  payload congelado e a interface diz «guardada com a exportação para o
  Inovar». Por momento aparece uma só entrada, a mais recente em vigor
  (versões substituídas ou anuladas ficam de fora, como em todo o lado).

### 6.6 Apreciação por domínio

Por domínio há a proposta (calculada) e, quando o professor se pronuncia, uma
linha em **`domain_appreciation_decisions`**. A proposta vigora sem precisar de
aprovação; a tabela só guarda as alterações do professor. O valor quantitativo
não muda com nenhuma das duas.

### 6.7 Quadro Síntese

`BuildClassSynopsis` agrega a Pauta viva, as fotografias guardadas, os elementos
e a avaliação contínua. Não tem tabela própria.

Na unidade que fecha o ano (havendo outras antes, `closes_year` no momento), a coluna
do semestre mostra a apreciação do **próprio resultado do semestre**; a proposta e a
decisão guardadas nessa unidade são a classificação final do ano e vivem na «Leitura
anual (avaliação contínua)», já identificadas. Os domínios não mudam.

As fotografias que o Quadro Síntese mostra (avaliações intercalares e pautas
guardadas, incluindo as guardadas pela exportação para o Inovar) são
informativas. Nenhuma é fonte de uma exportação para o Inovar (§6.4, decisão de
2026-12-21): o Quadro Síntese e a linha temporal leem-nas, as fontes da
exportação não.

### 6.7-A Análise por questão (leitura descritiva, F1-C)

`InstrumentItemAnalysis` descreve, por questão, grupo, domínio e conteúdo, o que
o elemento pediu aos alunos avaliados. **Não é resultado**: o motor nunca a lê.
É aritmética decimal (`Bc`) sobre as células e a única fonte da «Média por
questão» do ecrã Resultados e do PDF da grelha. A turma é a do motor (as
inscrições menos quem entrou depois da data de aplicação, saiu antes ou não
frequentava a disciplina nesse dia). Só entra na média uma célula `assessed`
com pontos; ausência, dispensa, «não aplicável» e por avaliar ficam fora da
média e contam-se como cobertura («vazio não é zero»). Média = pontos obtidos ÷
cotação entre os avaliados, a 1 casa, half_up; o bónus não é limitado a 100 %.
As agregações juntam as células avaliadas (Σ obtidos ÷ Σ possíveis): o bónus soma
ao numerador e nunca ao denominador (§4.2 do motor) e, por domínio, cada questão
pesa pela sua atribuição percentual ao domínio. Não há sinais interpretativos:
os limiares são uma decisão por tomar (DR-7) e `signals` é uma lista vazia.

### 6.8 O que é persistido e o que é calculado

| Persistido (facto ou decisão) | Calculado sempre que é pedido |
|---|---|
| Pontuações por questão e inscrição | Resultado de um aluno num elemento |
| Estrutura do elemento e alocações a domínios | Resultado por domínio |
| Versão do perfil: pesos, escala, regras | Resultado do período e desempenho acumulado |
| Classificação: proposta registada, decisão, estado | Avaliação contínua, global e por domínio |
| Fotografia do cálculo, ao confirmar (§7.2) | Proposta de nível enquanto não é registada |
| Apreciação por domínio alterada pelo professor | Estatística, Quadro Síntese, Análise da Avaliação |
| Avaliação intercalar, Pauta guardada e momento de consolidação (§10.8) | Pauta viva |
| Relatório finalizado (§10.8) | Panorama e contagens de registos e de faltas |
| Caso de acompanhamento e o alerta que teve | Numeração sugerida das aulas não fixas |
| Número da lição de uma aula fixa (§10.6) | Documentos gerados na hora (grelhas, Mapa de Medidas) |

Consequência a ter presente: um período já decorrido é recalculado cada vez que
se abre e reflete correções feitas depois. Só uma classificação confirmada, uma
fotografia guardada ou um relatório finalizado fixam o passado.

---

## 7. Decisão: classificações

### 7.1 `classifications`

Uma linha por inscrição × período × âmbito. Guarda a versão do perfil, a
proposta (valor e nível), a decisão do professor (valor e nível finais), o motivo
quando difere da proposta, quem confirmou, quando foi publicada e `lock_version`.
Estados: `proposed`, `confirmed`, `published`, `superseded`.

- **Proposta e decisão são coisas distintas.** O Lapispro calcula e propõe; o
  professor atribui, confirma e publica. Uma proposta nunca passa a decisão
  sozinha.
- **Uma classificação publicada não se edita: substitui-se**
  ([ADR-0018](adr/0018-rectification-of-published-classifications.md)). A
  retificação cria uma linha nova já publicada e marca a anterior `superseded`.
  A cadeia fica em `rectifies_id` e `superseded_by_id`, com motivo, autor e data.
  Um índice único garante uma só linha viva por célula.

### 7.2 `calculation_snapshots`

Fotografia imutável do cálculo (dados, versão do motor, hash), ligada à
classificação. **É escrita num só momento: quando o professor confirma uma
classificação** (`ConfirmClassification`). O enum `SnapshotTrigger` prevê também
fecho de período, fecho de ano e migração de perfil, mas nenhum desses caminhos
escreve fotografias hoje. Não substitui os resultados calculados: documenta a
proposta em que uma decisão assentou.

---

## 8. Diagrama do núcleo de avaliação

```mermaid
erDiagram
    organizations ||--o{ classes : tem
    assessment_profiles ||--o{ assessment_profile_versions : versiona
    assessment_profile_versions ||--o{ profile_version_domains : pesa
    assessment_profile_versions ||--o{ profile_version_periods : abrange
    assessment_profile_versions ||--o{ classes : "avalia (versão concreta)"
    scales ||--o{ scale_levels : tem
    scales ||--o{ assessment_profile_versions : usada_por
    classes ||--o{ enrollments : inscreve
    students ||--o{ enrollments : tem
    students ||--|| student_identities : identifica
    classes ||--o{ instruments : aplica
    instruments ||--o{ instrument_items : contem
    instrument_items ||--o{ item_domain_allocations : aloca
    domains ||--o{ item_domain_allocations : recebe
    instrument_items ||--o{ student_item_scores : pontuada
    enrollments ||--o{ student_item_scores : obtem
    enrollments ||--o{ classifications : recebe
    classifications }o--o| calculation_snapshots : assenta_em
    classifications ||--o| classifications : retifica
```

---

## 9. Cálculo e precisão

1. A unidade interna é a percentagem do máximo. Tudo é normalizado à entrada e
   convertido para a escala só no fim.
2. **Há um único ponto de arredondamento pedagógico**, na proposta, com o modo e
   as casas da versão do perfil. Entre a pontuação e a proposta, a única
   operação de precisão é a do valor canónico (a percentagem de cada domínio e a
   global), guardado com seis casas: desde a D-3 (DEC-RESP-20261225-L) arredonda
   a meio para cima a seis casas, em vez de truncar
   (`CalculationEngine::canonical()`). A mesma regra vale para os valores nesta
   unidade produzidos fora do motor: a média da avaliação contínua
   (`ContinuousAssessment`, de que sai a proposta das unidades seguintes à
   primeira, global e por domínio), a percentagem de cada elemento
   (`EvaluationSheetElements`) e a contribuição de cada domínio
   (`AccumulatedBreakdown`). Um valor exato com até seis casas sai exato —
   69,5 % deixou de chegar à proposta como 69,499999 — e os restantes só mudam
   na sexta casa. As bandas são contíguas a seis casas (69,499999 | 69,500000):
   um valor canónico cai sempre numa delas. O que já foi confirmado ou consolidado não é
   recalculado: as propostas confirmadas, os snapshots e as pautas guardadas
   mantêm o valor com que foram feitos.
3. Nunca vírgula flutuante, em colunas ou em variáveis.
4. Denominador zero é um estado («sem elementos»), nunca um zero.
5. Quando a versão do perfil não define o tratamento das ausências, o código
   recua para «excluir com aviso» (`exclude_all_warn`). A proposta de julho dizia
   «sem valor por defeito»; o comportamento real é este recuo.

As etapas 3 a 6 da tabela do documento anterior (resultado do elemento, do
domínio, do período e acumulado) descreviam colunas de tabelas que não existem:
hoje são valores em memória.

---

## 10. Módulos adjacentes

### 10.1 Medidas educativas («Estratégias e Medidas»)

- **`interventions`**: o raciocínio do professor (necessidade, estratégia,
  objetivo, revisão), para um aluno, um grupo de alunos ou a turma
  (`target_type`). Estados: `new`, `in_progress`, `concluded`, `suspended`,
  `cancelled`. Tem eliminação lógica e autor. **Duas âncoras, exclusivas**
  (incremento F, §10.14): a turma (`class_id`, como sempre) ou o aluno num
  acompanhamento (`student_id` + `accompaniment_id`, `class_id` nulo). Uma só
  tabela, um só formulário: não há «medidas de Educação Especial» à parte.
- **Estado da cifra (2026-12-17).** Só as colunas indicadas como cifradas o estão. `title`, `description`,
  `objective`, `motive_label`, `strategy_label`, `frequency` e `tracking_indicator` de `interventions`, e as `notes` de
  `intervention_reviews`, estão **em claro** na base de dados; a extensão da cifra a estas colunas está em curso
  (outra frente). Ver [educacao-especial-arquitetura.md](educacao-especial-arquitetura.md) §6.
- **`intervention_enrollment`**: os alunos de uma medida de grupo.
- **Conteúdo de uma adaptação curricular** (0.264.0, EE06): três colunas opcionais e cifradas em
  `interventions`, iguais para as duas âncoras; ver §10.14.
- **`intervention_student_goals`** (0.264.0): os objetivos individuais que a medida serve; ver §10.15.
- **`intervention_support_measures`**: as medidas do catálogo legal associadas,
  com o nível e a versão do enquadramento sob a qual foram decididas.
- **`intervention_reviews`**: acompanhamentos datados. Cada revisão distingue,
  todos opcionais e independentes (D11): a **apreciação** do efeito
  (`effectiveness`, linguagem de observação; o valor legado `needs_reformulation`
  continua legível, com a marca «registo anterior», mas já não se oferece), a
  **implementação** (`implementation`: como previsto, parcialmente, não foi
  implementada, ainda não é possível dizer), a **adequação** (`adequacy`:
  continua adequada, adequada em parte, já não responde, ainda não é possível
  dizer) e a **decisão fundamentada** (`decision`: manter, reformular, reforçar,
  reduzir, cessar, propor outra medida), cujo fundamento é a nota da própria
  revisão (obrigatória para tudo menos «manter»). Ausência é «não avaliada»,
  nunca um valor negativo. **Nada é derivado nem automático:** uma decisão
  «cessar» não altera o estado da medida (muda-se por ação própria). O CHECK das
  três colunas existe só em MySQL.

**Quem uma medida alcança.** Uma única regra,
`App\Support\Interventions\MeasuresReachingEnrollment` (também exposta como
`Intervention::forEnrollment()`), decide por `target_type` e nunca por um
`enrollment_id` nulo: individual → a inscrição nomeada (pivô; a coluna só nas
linhas antigas sem pivô); grupo → só os participantes; turma → todas as
inscrições. Todos os leitores por aluno a usam (relatório individual, «Evolução
do aluno» e, a partir dela, o contexto de IA e os alertas, o relatório de turma,
a deteção de duplicados `ActiveSupportMeasures`, a pré-visualização da
importação, o Mapa de Medidas). Uma medida ancorada no aluno não nomeia
inscrições e nunca é alcançada por esta regra: lê-se do lado da turma por
`StudentAnchoredMeasures` (§10.14). `ActiveSupportMeasures` considera também a
medida viva ancorada no mesmo aluno, para a turma não criar uma segunda.

**Fim de vigência.** `interventions.expected_end_on` é escrito pelos formulários
(opcional, nunca antes de `started_on`). Passada a data a medida **não fecha**:
mostra «vigência terminada — rever» e entra uma vez nas «medidas a rever»
(`Intervention::needingReview()`, o mesmo mecanismo da data de revisão), até
haver uma revisão datada em ou depois do fim.

**Adaptações à avaliação à vista** (EE07, derivadas, sem tabela):
`App\Services\Interventions\AssessmentAdaptations`. Conta medidas com
`evaluation_adaptation_code` decidido, ou cujo código legal é uma adaptação
curricular, em estado **«Planeada» ou «Em curso»** (todos os caminhos de criação
gravam «Planeada»; filtrar só «Em curso» esconderia quase tudo). Concluídas,
suspensas e canceladas ficam de fora. Com a data do elemento de avaliação conta
a medida já iniciada e cuja vigência não tinha terminado; sem data (ou no
documento da turma) a referência é hoje. Só designações do catálogo; nunca
motivo, objetivo, descrição nem notas. Uma adaptação da turma inteira vem à
parte e não entra na contagem de alunos. Inclui, no aviso dentro da aplicação, as
adaptações das medidas ancoradas no aluno que se aplicam à turma (§10.14); o
documento impresso (`respectReportFlag`) leva só as da turma.

**Preparar e avaliar um elemento** (EE06, parte 2; 0.265.0; sem dados novos). A vigência à
data de um elemento é UMA regra, `App\Support\Interventions\AdaptationValidity` (estado de
hoje «Planeada» ou «Em curso», já começada, vigência por terminar), em consulta e em memória;
quem entrou na turma depois da data não aparece, porque o elemento não se lhe aplica. Usam-na,
por `AssessmentAdaptations`:
- **o formulário do elemento**, para a data e a turma escolhidas, antes de gravar
  (`instruments.adaptations`, JSON, `SchoolClassPolicy::assess`), agrupada por adaptação
  (`ElementAdaptations`). Numa adaptação curricular lê-se também «Como se avalia»
  (`CurricularAdaptationContent::assessmentFor`), e nada mais da medida;
- **a folha de preparação** (`instruments.preparation-sheet`), documento próprio, pedido de
  propósito: nome, número e designação; «Como se avalia» só com `?como=1`, e sem isso o texto
  não sai do servidor. Um observador lê-a, sem ações;
- **a grelha de correção**: um marcador junto ao nome, que se abre com rato, toque ou teclado e
  se pode esconder (preferência do browser). Não entra em nenhum cálculo;
- **o Painel**: em cada elemento próximo, quantos alunos têm adaptações (`countsForElements`, uma
  consulta para todos, nenhuma sem elementos), com ligação à folha;
- **«Desde o início desta medida»** (`SinceMeasureStarted`), pedida ao abrir, numa adaptação
  aberta que nomeia alunos: os doze elementos mais recentes em que esteve em vigor, com a célula
  da grelha (`officialCells`), e, no acompanhamento, as sessões do Diário ligadas à medida. Os
  resultados só os recebe quem leciona a turma (D6). Não conclui nada, não calcula eficácia e não
  cria pendências. Como a aplicação não guarda desde quando uma medida está suspensa ou
  concluída, a leitura só se oferece enquanto está aberta.

- **`assessment_adaptation_exceptions`** (0.266.0; `AdaptationExceptions`, o único sítio que as
  escreve e lê): a **exceção** ao previsto, por elemento × inscrição × medida × código da adaptação
  — «Não foi aplicada» ou «Aplicada de outra forma», com uma nota curta opcional, cifrada. Regista-a,
  corrige-a e retira-a quem avalia a turma (`assess`), a partir do dia do elemento e só numa
  adaptação desse aluno em vigor nessa data; lê-a quem lê os resultados do elemento. **A falta de
  registo não quer dizer que a adaptação foi aplicada**: não há valor para isso, nem confirmação,
  pendência, contagem ou aviso, e nenhum texto o sugere. Mostra-se no elemento, no marcador da
  grelha e, junto ao resultado, em «Desde o início desta medida» e ao lado de uma revisão da
  medida (0.288.0); quem acompanha sem lecionar a turma não a lê. Não se regista por aluno numa adaptação da turma inteira.
  *Fim de vida:* se a medida deixa de estar em vigor, a exceção continua a ler-se e a poder
  retirar-se; com a medida ou o elemento eliminados (eliminação lógica) deixa de se ler e volta com
  eles; uma turma com alunos não se elimina; retirar um aluno da turma pede confirmação antes de as
  apagar (`EnrollmentHistory`); no encerramento de uma conta pessoal apagam-se as notas e ficam os
  valores. A auditoria leva ids e o valor, nunca a nota. Viaja na exportação pessoal (esquema v51).

  *Em documentos* (0.269.0, EE21): só na síntese de avaliação (§10.17) e no relatório
  individual (§10.8), só do autor que leciona a turma do elemento
  (`AdaptationExceptions::forReport`), e só o facto — elemento, data e valor. A nota só quando o
  autor a pede expressamente.

Nunca aparecem na grelha imprimível, nas exportações da turma, na Pauta, no pacote de reunião, na
projeção, na pesquisa, em emails, em títulos nem em contextos de IA; o Mapa de Medidas continua a
levar só designações. Os leitores são uma lista fechada, verificada por teste
(`ElementAdaptationsTest`).
- **`report_library_entries`**: biblioteca de dificuldades, estratégias e
  objetivos, partilhada com os Relatórios. A medida guarda cópia do texto
  escolhido, não uma ligação.
  **Descritores pessoais (P8.2, D2).** A mesma tabela guarda a biblioteca
  pessoal de descritores: `kind` `descriptor_consolidated`,
  `descriptor_difficulty` ou `descriptor_guidance` (`DescriptorDimension`),
  `user_id` (o dono; `cascade`), `label` (o texto, ≤200, em claro: um texto
  pedagógico; uma guarda de melhor esforço contra nomes de alunos recusa o nome de
  um aluno das turmas do autor escrito com maiúscula e pede confirmação quando a
  palavra está em minúsculas), `descriptor_key` (o texto normalizado, com índice
  único por organização, dono e tipo), `shared_at`
  (partilhado com a escola, só numa instituição) e `archived_at` (arquivar nunca
  apaga). Lê-se só por `descriptorsVisibleTo()` (os do próprio e os partilhados
  por quem ainda é membro ativo da organização);
  os leitores dos tipos antigos nunca os veem. O seletor rápido do editor da
  observação de um aluno **copia** o texto para a observação: alterar ou arquivar
  o descritor não muda o que já foi escrito. Cópia de segurança: esquema 61
  (`descriptors`). Encerramento de uma conta pessoal: os descritores dessa conta
  saem.

O catálogo legal (hoje, as medidas do Decreto-Lei n.º 54/2018) **vive em código
versionado, não em tabelas**: ver [legal-frameworks.md](legal-frameworks.md).
Uma versão ainda não vigente nunca é aplicada.

**Os cinco grupos** (contributo 3, 2026-12-13; 0.255.0). Onde se escolhe ou se lê
uma medida, tudo se organiza em: medidas universais (artigo 8.º), seletivas
(9.º), adicionais (10.º), adaptações ao processo de avaliação (28.º) e outras
acomodações e estratégias pedagógicas (sem artigo). O grupo **não se guarda**:
deriva-se do nível estampado e dos códigos do registo, pela redação da data de
início (`App\Models\MeasureGroup`; rótulos do enquadramento,
`groupLabel()`). As adaptações do artigo 28.º passaram a ser modeladas por
redação (`adaptationReferencesFor()`), com códigos novos para as alíneas que o
catálogo não tinha; **nenhum código existente mudou**. Uma medida ou adaptação
que a lei nomeia sem tipo pedagógico próprio escolhe-se pelo nome
(`measure:…`/`adaptation:…`, `CataloguePick`) e grava-se como «Adicionar medida» da
Caracterização sempre gravou: tipo `other`, designação estampada em
`intervention_type_label`, enquadramento manual. «Grupo · designação ·
referência» de um registo é uma leitura única
(`App\Support\Interventions\MeasureReferences`), usada pela lista e pela página
da medida, pela ficha do aluno, pelo separador «Medidas e adaptações», pelo aviso
de adaptações, pela Evolução do aluno, pelo Mapa de Medidas e pela síntese do
acompanhamento; a **concretização para o aluno** (estratégia, adaptações em aula,
contexto, descrição) mostra-se sempre à parte. Relatórios finalizados não mudam
(o documento está congelado).

#### Âncora de leitura (E17, P2; 0.287.0)

Uma medida pode nascer de uma **leitura de resultados** (a página «Análise da avaliação») e, se nasce, guarda
a observação que a fundamentou. Nada disto é obrigatório: criar uma medida continua a funcionar exatamente como
sempre, e uma medida sem âncora é uma medida completa.

- **`intervention_reading_anchors`**: no máximo uma por medida da turma (`intervention_id` único). Guarda
  `source_kind`, `assessment_moment_id` (só em `moment`), `domain_id` (nulo = o resultado global), `criterion`,
  `read_on` (a data em que se leu), `basis` (assinatura mínima do ponto lido, só em `live`) e `student_values`
  (cifrado, só em `live`). **Sem texto livre e sem coluna de resultado, causa ou eficácia.**
- **Duas origens.** `moment`: o ponto lido é um momento histórico consolidado (§10.8). A âncora aponta para o
  momento e **não copia valor nenhum** — o conteúdo congelado do momento é imutável e já é a evidência.
  `live`: o ponto é um período lido com os dados de hoje, que nada congela; a âncora guarda, cifrados, só os
  valores dos alunos da medida (`enrollment_ulid`, `value`, `band_code`, `band_label`; sem dados = nulo, nunca
  zero), com a assinatura do ponto (versão do perfil, escala, pesos dos domínios, denominador). Um momento
  guardado que ainda não tem cabeçalho de consolidação (anterior à consolidação) não serve de origem: a medida
  nasce sem âncora, e o aviso di-lo.
- **Imutável.** Nasce com a medida e nunca se reescreve: alterar depois uma pontuação, uma classificação ou a
  decisão do professor não muda o que ficou registado — o momento consolidado não se move (retificá-lo cria uma
  versão nova, e a âncora continua ligada à versão que se leu) e os valores ao vivo são os de então. O modelo
  recusa qualquer `update`.
- **Construída no servidor.** O pedido de criação traz só três chaves — `reading_anchor` {`leitura`: a chave do
  ponto temporal (`period:<ulid>` ou `moment:<ulid>`, como na Análise), `criterio`, `dominio`: o ulid do domínio
  ou nada} — e `BuildReadingAnchor` **relê** a leitura com os mesmos serviços da página
  (`BuildAssessmentTimeline`, `ClassDomainStudentReading`). Nunca aceita valores, bandas nem nomes do cliente.
  Exige que quem cria possa ver a turma e que a organização tenha `advanced_analytics`; os alunos são os da
  própria medida (a turma inteira numa medida da turma). Dentro da mesma transação da medida. Se a leitura já não
  se reproduz (o momento mudou, o domínio saiu, o critério deixou de se aplicar à escala, sem Análise no plano),
  **a medida cria-se sem âncora e a resposta di-lo** (aviso); nunca falha por causa dela.
- **Critérios que respeitam a escala** (`ReadingAnchorCriterion`): «abaixo do nível positivo», «abaixo do nível
  positivo em momentos seguidos» (a leitura persistente de `TrajectoryReading`, sobre a série até ao ponto lido),
  «no nível positivo ou acima» (consolidação, aprofundamento) e «escolha livre». Os três primeiros dependem de a
  escala **do momento lido** desenhar a linha entre positivo e negativo: sem ela só a escolha livre se aplica e
  diz-se porquê — nunca se empresta a linha da escala de hoje. O critério descreve **como a lista foi pedida**,
  não rotula os alunos nem diz porque estão onde estão, e o professor pode alterar a lista antes de gravar.
- **Da análise à estratégia ou à medida** (`ClassDomainStudentReading`; `studentReading` no payload da Análise,
  `?dominio_leitura=<ulid do domínio>`): para um ponto e um domínio, os alunos um a um (valor, banda,
  «abaixo do nível positivo», «sem dados») e a elegibilidade de cada critério, derivados dos **mesmos dados** de
  `BuildClassStrengths` e `BuildClassTrends` (há teste de paridade). O denominador é sempre dito; um aluno sem
  valor aparece como «sem dados», nunca como zero. O formulário de «Estratégias e Medidas» abre pré-preenchido por
  `?alunos[]=<ulid da inscrição>&leitura=&criterio=&dominio_leitura=` (uma medida de grupo, ou de um aluno):
  **uma estratégia pedagógica corrente não é uma medida formal**, por isso o pré-preenchimento pede
  `legal_framing = none` — sem enquadramento legal e sem medidas de suporte —, e o professor pode escolher outro
  caminho antes de gravar. Uma medida ou adaptação escolhida pelo nome é uma escolha expressa e mantém o
  enquadramento habitual. Quem já saiu da turma aparece na lista (`in_class` falso) e não se pode selecionar; o
  aviso «Nasce desta leitura» lê `prefill.reading_summary`, que é só apresentação e não volta no pedido.
- **Quem lê.** Qualquer professor da turma que abra a medida vê a origem, a data, o domínio e o critério. Os
  **valores** (do momento congelado ou guardados na âncora) só os recebe quem lê os resultados — a regra de
  «Desde o início desta medida» (`canRead('instruments')` e lecionar a turma) — e **apenas os dos alunos que a
  medida alcança hoje** (`MeasuresReachingEnrollment`). O aviso, em texto estático: «Registo do que se viu
  quando a estratégia foi decidida. Não é uma medida de eficácia.»
- **O que não é.** Não mede a eficácia da medida, não estabelece causalidade, não infere aprendizagens
  específicas de um domínio a partir de um resultado genérico e não depende de IA. Não altera planos, módulos
  nem permissões. Nunca aparece em documentos da turma, pauta, pacote de reunião, pesquisa, emails, títulos nem
  contexto de IA.
- **Antes e depois** (P3, 0.288.0; `MeasureDomainComparison`, `interventions.comparison`, pedida ao abrir): só
  numa medida com âncora. No domínio dela (ou no resultado global), os elementos que contam para os resultados
  (`InstrumentEligibility`) anteriores a `started_on` e os desse dia em diante, até hoje; o valor de cada aluno da
  medida em cada lado é o do motor de sempre (`ClassResultsCalculator::forElements`, com as regras do perfil em
  vigor) e a variação é `BuildResultsProgression::movement()`. **Nada se guarda.** Sem valor é «sem dados», nunca
  zero. Não há subida nem descida quando os pesos ou a escala de hoje não são, demonstravelmente, os da leitura
  guardada (`TimelineComparability`) ou, no resultado global, quando os domínios com valor diferem entre os dois
  lados; diz-se ainda se o grupo mudou (só numa âncora `live`). Exige lecionar a turma, `canRead('instruments')` e
  `advanced_analytics`. Não é uma medida de eficácia.
- **Ao lado de uma revisão** (P5, 0.288.0; `MeasureReviewContext`): o antes e depois, a implementação e a adequação
  já registadas, a frequência e o indicador, as exceções da medida (só a quem lê resultados) e as sessões do Diário
  ligadas — numa medida da turma só as de quem vê; numa do acompanhamento, as que já lê. Só mostra: não
  pré-preenche nem torna obrigatório nenhum campo da revisão.
- **Auditoria, portabilidade e fim de vida.** A criação regista só ids, critério e contagem
  (`InterventionAuditProperties::readingAnchor`). Viaja na exportação pessoal (esquema v53) e restaura-se só por
  inserção. Detalhe em [data-lifecycle.md](data-lifecycle.md) e [backup-schema.md](backup-schema.md).

### 10.2 Registos pedagógicos e acompanhamento

- **`evidence_records`**: registos qualitativos datados, por turma e, quase
  sempre, por inscrição. Tipos: TPC, ocorrência, comportamento positivo,
  participação, progresso, dificuldade, apoio, contacto, atividade, nota, atraso
  e falta de material. Tem eliminação lógica e autor. A `description` está, em 2026-12-17, **em claro** (extensão da cifra em curso). **Nunca entram no
  cálculo.**
- **`record_followup_cases`**: o caso inscrição × turma × período × tipo (TPC
  não realizado, atraso, falta de material) e o alerta que teve, à terceira
  ocorrência.
- **`record_followup_confirmations`**: a declaração «Registado no Inovar», com
  quem, quando e o que abrangia. Pode ser desfeita.

As faltas de presença não são registos: leem-se da assiduidade das aulas
(§10.6) e não geram alerta. Nada é enviado ao Inovar; o professor copia o texto.

### 10.3 Autoavaliação

- **`self_assessment_templates`** (por versão do perfil e turma) e
  **`self_assessment_questions`** (por domínio, com o tipo de resposta).
- **`self_assessments`**: a autoavaliação de uma inscrição num período (`draft`,
  `submitted`, `reviewed`), com quem a preencheu.
- **`self_assessment_responses`**: resposta por nível, texto, sim/não ou número
  (escalas sem níveis).

A autoavaliação herda domínios, pesos e escala da versão do perfil da turma e
**nunca é somada nem entra no cálculo**. Não há resultado global calculado.

**Acesso do aluno (0.285.0, módulo `self_assessment_links`).** O aluno não tem
conta. `self_assessment_accesses` guarda **uma linha por inscrição e período** —
o cartão: código de 8 caracteres (alfabeto sem ambíguos, mostrado `XXXX-XXXX`),
cifrado para se poder reimprimir e em HMAC para se procurar, com `expires_at`
(7 dias), `revoked_at`, `reopened_at` e `created_by`.

- **Entrada.** Endereço comum `/auto`; o QR e a ligação pessoal são esse endereço
  com o código no fragmento (`/auto#CODIGO`), que nunca chega aos registos do
  servidor. O código certo abre uma autorização de sessão de 45 minutos para essa
  única autoavaliação, confirmada contra a linha em cada pedido.
- **Computadores partilhados.** O formulário é servido uma só vez por cada entrada
  (e outra a seguir a um erro de validação): qualquer outro pedido termina a
  autorização e volta a `/auto`. Ao fim do tempo da autorização o ecrã limpa-se.
  As páginas do aluno e a dos cartões vão com `no-store`, cifram o histórico do
  Inertia (terminar, ou terminar sessão, deita a chave fora) e, quando o browser as
  repõe («Atrás», separador reaberto, bfcache), são pedidas outra vez ao servidor
  (`useServerCopyOnly`). O código trazido no endereço não fica numa entrada do
  histórico a que se volte com «Atrás».
- **Entregue é fechado.** Havendo autoavaliação atual (modelo ativo) que não seja
  rascunho, gravada pelo aluno ou pelo professor, o lado público só diz que foi
  entregue. **Reabrir** não toca na autoavaliação: marca `reopened_at` e gera um
  código novo; a gravação seguinte, de quem for, volta a fechar.
- **Anular e reemitir** invalida o código anterior. Anular apaga o código e
  mantém a linha.
- **Ligações assinadas** emitidas antes: só abrem enquanto não existir linha para
  essa inscrição e período e nada estiver entregue. A ligação não desenha o
  formulário: abre a mesma autorização de sessão (nunca para além da validade da
  própria ligação) e segue para o formulário, com as mesmas regras de um código.
  Um `POST` para a ligação não grava nada.
- **Quem entra.** Turma não arquivada, inscrição que aceita novas avaliações
  (E09) e módulo ativo. Uma recusa diz sempre o mesmo, seja qual for a razão.
- **Adivinhação.** Só as falhas contam, endereço a endereço (`SelfAssessmentCodeAttempts`):
  200 códigos errados por endereço em 10 minutos (um IPv6 conta como o seu /64), e
  depois esse endereço espera até ao fim da janela. O espaço é 31^8 ≈ 8,5 × 10^11
  códigos (39,6 bits); 200 em 10 minutos são, no máximo, 28 800 tentativas por dia e
  por endereço, ou seja, da ordem de uma em dez mil de acertar em *algum* cartão
  (com alguns milhares em uso), e um código acertado abre um formulário, uma vez.
  **Não há teto que pare toda a gente.** Passados 3000 erros de todo o lado numa
  janela fica só um aviso no registo (um número, nunca códigos nem endereços) e o
  limite baixa para 20 erros apenas nos endereços que já enviaram tantos; um
  endereço com o registo limpo (uma turma que acabou de se sentar) nunca é
  afetado. Uma sala, ou duas, atrás do mesmo endereço não é travada. Limite
  conhecido: quem estiver dentro da mesma rede pode esgotar o limite desse
  endereço e fazê-lo esperar até 10 minutos.
- **Código no endereço.** O QR e a ligação pessoal levam o código no fragmento.
  Um pequeno `script` no `<head>` da entrada tira-o da barra de endereços antes de o
  *bundle* carregar (fica só em memória até ser enviado) e a entrada do histórico da
  sessão fica sem ele. **Limite que não se resolve:** o histórico global do navegador
  regista o endereço tal como foi aberto, fragmento incluído (verificado no Edge e
  no Firefox). O que o limita: um cartão só serve até ser entregue, caduca aos
  7 dias e o código é apagado um dia depois; num computador partilhado o código
  escreve-se (não deixa endereço), e o QR é para o telemóvel do aluno.
- **Códigos expirados.** `self-assessment-codes:prune` (diário, 03:20) apaga
  `code_encrypted` e `code_hash` das linhas expiradas há mais de um dia
  (`EXPIRED_CODE_RETENTION_DAYS`); a linha fica (é ela que mantém mortas as
  ligações assinadas antigas e o estado entregue/reaberto). É idempotente, não toca
  em cartões em uso e deixa um evento de auditoria só com a contagem.
- **Permissões.** Gerar, ver o código, imprimir, anular e reabrir: `assess` (quem
  leciona, sem observadores, turma não arquivada).
- **Retenção.** A linha sai com a inscrição, com o período e com a organização
  (cascata); o código sai um dia depois de expirar (acima). Não vai em exportações
  nem backups.

### 10.4 Importações e exportações

- **`correction_imports`**: importação de grelhas de correção (§4).
- **`data_exports`**: a exportação pessoal («Exportar os meus dados»).
- **`data_imports`**: o restauro de uma exportação, com pré-visualização.
- **`evaluation_sheet_exports`**: Pautas guardadas e exportações da Pauta
  (§10.8).
- **`characterisation_import_batches`**: importações da caracterização (§10.7).

A importação da lista de turma não deixa tabela própria: escreve alunos e
inscrições. O formato do ficheiro de exportação está em
[backup-schema.md](backup-schema.md).

**Não existem** `import_jobs` nem `import_row_errors`.

### 10.5 Auditoria

**`audit_events`**: registo imutável de quem fez o quê, por organização, com o
utilizador causador. Em acesso técnico, o que o técnico faz fica em seu nome, com
o professor representado ([ADR-0014](adr/0014-technical-support-access.md)).

**Cobertura (E06, issue #13).** Cada ação que muda dados, ou que entrega dados
de alunos, deixa um evento nomeado (`dominio.acao`) emitido pelo serviço ou pelo
controlador que a concretiza — dentro da mesma transação da escrita ou logo
depois do sucesso, nunca num pedido recusado ou revertido. Uma operação em lote
deixa **um** evento agregado, com contagens. As propriedades levam só ids,
contagens, tipos e datas de calendário: nunca texto escrito por pessoas, nomes
de alunos, nomes ou caminhos de ficheiros, respostas, tokens ou URLs assinados.
Acrescentados pela E06: `self_assessment.submitted_by_student` (sem causador, de
propósito: o aluno não tem conta — `AuditLog::recordWithoutCauser()`; a origem diz se
entrou com o código do cartão ou com uma ligação assinada),
`self_assessment.access_issued` / `.access_reissued` / `.access_revoked` /
`.access_reopened` (0.285.0: ids e contagens, nunca o código),
`student_photo.uploaded` / `.removed`, `lesson_sequence.deleted`,
`assessment_profile.created` / `.updated` / `.deleted`, `academic_year.created` /
`.updated` / `.deleted`, `academic_calendar_exception.created` / `.updated` /
`.deleted`, `academic_calendar.holidays_added`, `academic_calendar.imported`,
`data_export.downloaded`, `report.exported` (também ao descarregar o ficheiro
guardado de uma pauta), `privacy.usage_metrics_opted_out` /
`privacy.usage_metrics_opt_out_withdrawn` (na organização **pessoal** da pessoa)
e, na plataforma, `admin.usage_insights_viewed` / `admin.usage_insights_granted`
/ `admin.usage_insights_revoked` (ver [usage-insights.md](usage-insights.md)).
A oposição executada no servidor a pedido da pessoa (`lapis:usage-opt-out`) fica
**sem causador** e com `via: console`: não foi ela que agiu. O restauro de um
backup deixa um só `data_import.completed`, que desde a 0.205.0 leva também a
recuperação seletiva de eliminados por domínio (`recovered_by_domain`: quantos,
nunca quais). Com «reconciliar aulas», a escrita de uma exceção do calendário fica no evento
`lesson.calendar_reconciled` (que já leva a operação e os ids), sem duplicado.
Os momentos de consolidação (E08) deixam `assessment_moment.consolidated`
(`kind`, `origin`, `class_id`, `academic_period_id`, `reference_date`,
`version`), emitido ao guardar a pauta ou a grelha do Inovar, e
`assessment_moment.rectified` (`class_id`, `previous_moment_id`, `version`,
`kind`) e `assessment_moment.annulled` (`class_id`, `version`, `kind`). Ao publicar as classificações de um período o evento é o mesmo, com
`origin: classification_publish`: a publicação (`classification.published`) e o
momento são dois factos distintos, cada um com o seu evento, e nenhum se
duplica. Na avaliação intercalar não há segundo evento: o
`interim_assessment.created` que já existia passa a levar `assessment_moment_id`.
**O motivo da retificação ou da anulação e os títulos não vão para a
auditoria**: vivem no momento.

**Auditoria não é histórico pedagógico.** A auditoria responde a «quem fez o
quê e quando», para segurança e prestação de contas; o histórico pedagógico
(retificações, versões, pautas guardadas) é conteúdo do trabalho do professor e
tem as suas próprias regras. Uma coisa não substitui a outra.

**Sem evento, de propósito:** a navegação e a leitura normais; reordenar grupos;
a materialização automática de aulas; fechar o aviso de privacidade (não é uma
preferência). As autorizações excecionais previstas em
[product-direction.md](product-direction.md) (E08, E09 e E10) serão auditadas
quando existirem; nada disso está implementado.

### 10.6 Horário, aulas e sumários

- **`recurring_lesson_slots`**: os tempos do horário de uma turma (dia, horas,
  vigência, grupo opcional). Corrigir o horário versiona; nunca apaga aulas com
  conteúdo.
- **`lessons`**: cada aula. Guarda o estado de preparação (`preparation`,
  `prepared`, `taught`) e, à parte, o **resultado real** (`outcome`: `taught`,
  `teacher_absent`, `class_external_activity`, `not_held`), com a causa quando
  não se realizou. Guarda também o número da lição, `lesson_number_manual`,
  `summary_version` e as marcas da assiduidade.
- **`lesson_summaries`**: um por aula, com o sumário, os recursos e o TPC, e a
  proveniência quando veio de uma sequência. A coluna `private_notes` está
  vazia e obsoleta desde a 0.203.0 (sai numa versão posterior).
- **`lesson_reminders`**: os «Lembretes pessoais» — um por aula e por professor
  (`lesson_id`, `user_id`, `body`), privados do titular.
- **`lesson_plans`**: o texto planeado para uma aula, à parte do sumário; é
  onde fica a preparação deslocada de outra aula (ausência, adiamento).
- **`lesson_attendances`**: presença ou falta por aula e inscrição.
- **`cancelled_lesson_occurrences`**: ocorrências do horário eliminadas, para
  não voltarem a nascer.
- **`lesson_outcome_rectifications`**: histórico das correções do resultado de
  uma aula, com motivo.
- **`lesson_sequences`** e **`lesson_sequence_items`**: sequências de aulas
  preparadas pelo professor, aplicáveis ao calendário.
- **`timetable_activities`** e **`timetable_activity_sessions`**: «Outras
  atividades» (direção de turma, apoios, reuniões, clubes) e o registo de cada
  sessão. Nunca geram aulas nem números de lição. Um **apoio** (tipo `student_support`)
  ganha modalidade, local, participantes e diário de intervenção — ver §10.12; é a mesma
  tabela e o mesmo horário, não um segundo.

Regras:

- **Numeração** ([ADR-0016](adr/0016-lesson-numbering-fixed-and-suggested.md),
  [ADR-0017](adr/0017-one-lesson-one-number.md)): uma aula com número indicado
  pelo professor, ou já lecionada, é fixa e nunca muda. As restantes são
  sugestões recalculadas. Uma aula, um número; `lesson_number_end` é legado.
- Uma aula que não se realizou não tem número, sumário nem assiduidade.
- As aulas nascem do horário quando a semana é aberta (materialização), fora
  dos feriados e das interrupções do ano letivo.

**Lembretes pessoais (issue #76, resolvida na 0.203.0).** Até à 0.202.0 a nota
privada era a coluna `lesson_summaries.private_notes`, sem autor: qualquer
professor da turma a recebia e podia substituí-la. Desde a 0.203.0:

- Cada professor tem o seu lembrete em cada aula. Só o titular o lê e altera;
  coprofessor, observador e responsável da organização nunca recebem o de
  outro. Toda a leitura e escrita passa por `App\Services\Lessons\LessonReminders`.
- Reatribuir a turma não muda a titularidade. Não há partilha voluntária.
- Quando uma aula não se realiza, os lembretes descem com o planeamento para a
  aula seguinte, cada um com o seu titular.
- Não entram em relatórios nem no contexto enviado à IA. Na exportação pessoal
  só saem os do próprio (backup v24); no restauro ficam de quem restaura.
- Eliminar a aula apaga os lembretes de todos os professores nessa aula;
  encerrar a conta apaga os lembretes dessa conta.
- `user_id` nulo é um lembrete legado da migração, numa turma que não tinha um
  titular único: o texto está preservado e não é servido a ninguém.
- Reverter para código anterior: [lesson-reminders-recovery.md](lesson-reminders-recovery.md).

### 10.7 Caracterização e caderno da turma

- **`enrollment_characterisations`**: caracterização do aluno, ancorada na
  inscrição (síntese, potencialidades, interesses, necessidades, barreiras,
  participação).
- **`class_characterisations`**: caracterização da turma.
- **`characterisation_revisions`**: histórico, só com o valor anterior das
  secções alteradas.
- **`enrollment_characterisation_source_measures`**: medidas reconhecidas numa
  importação.
- A redação das letras das medidas: o lote (`characterisation_import_batches`)
  e cada medida de origem guardam em `legal_framework_code` a redação do
  DL 54/2018 pela qual o ficheiro foi lido. As letras das medidas universais
  mudaram com o DL 208/2026 e um documento não diz de quando é: a
  pré-visualização lê o ficheiro pelas duas redações e, se alguma linha muda de
  medida, o professor indica de quando é o documento (sugere-se a redação do
  início do ano letivo da turma). As medidas criadas ficam datadas pela data de
  referência dessa redação. A confirmação recusa se a redação mudar desde a
  pré-visualização. Nas importações anteriores a coluna fica a `NULL`.
- **`class_notebook_entries`**: caderno da turma. Registos do professor sobre a
  turma enquanto grupo, com autor, eliminação lógica e `lock_version`.

### 10.8 Relatórios e documentos históricos

- **`reports`** e **`report_sections`**: um relatório é um documento, não um
  download ([ADR-0005](adr/0005-reports-are-documents-not-downloads.md)). Em
  rascunho recalcula; ao ser finalizado guarda o documento inteiro
  (`document`, `document_hash`) e a cópia do modelo (`template_snapshot`).
  **Cada relatório diz de que dia são os dados** (0.269.0; `ReportNotices`): em
  rascunho, «Calculado com os dados de …», a data da última leitura
  (`options.data_read_on`, escrita por `ComposeReport`; à parte, as secções
  geradas de novo noutro dia); finalizado, «Emitido a …, com os dados dessa
  data», ou com a data da leitura se não foi nesse dia; sobre uma avaliação
  intercalar, a origem dos resultados. A linha fica congelada no documento
  (`notices`) e sai no ecrã, no PDF e no Word. Um documento finalizado antes
  disto não se reescreve: a linha só aparece no ecrã. No formulário, um período
  com um final consolidado **em vigor** (`period_final` ou `year_final`) diz a
  data dele e que os números podem diferir, com ligação ao momento; só informa.
- **Relatório sobre um momento consolidado** (0.274.0, M5; `ReportScopeKind::Moment`,
  `reports.assessment_moment_id`). A base de um relatório de turma ou de aluno é a
  «Situação atual» (o relatório de trabalho, que recalcula) ou um «Momento
  consolidado» (o relatório histórico). O histórico aponta para uma **versão
  concreta** do momento (chave `restrict`, sem cascata) e lê só o que ela guardou:
  `assessment_moments.statistics` e `statistics_hash`, a leitura estatística da
  turma congelada **na consolidação** (opção B da especificação), com a forma
  exata da fotografia de uma avaliação intercalar (`BuildStatisticsSnapshot`, a
  mesma extração que a intercalar usa) e hash canónico. Captura-se em
  `ConsolidateAssessmentMoment::header()` pelo mesmo `BuildClassStatistics` e **sem
  corte**, como a Pauta final; num intervalo próprio fica nula (as secções dizem
  que não está disponível) e numa intercalar não se duplica (a leitura é a
  fotografia). Se a captura falhar, o momento cria-se na mesma, sem ela
  (`CaptureMomentStatistics`). Uma retificação captura a leitura com os dados do dia
  dela. **Os momentos anteriores ficam sem leitura e não se reconstrói nenhuma**:
  aparecem desativados no formulário. O relatório nunca chama o motor de cálculo
  (`ClassReportSource::fromMoment` reutiliza a transformação da intercalar); a
  leitura principal escolhe-se pela regra única (`PrimaryResultScope`) com o perfil
  do momento. Registos, medidas, assiduidade e aulas leem-se no dia, limitados ao
  intervalo do momento (`interval_starts_on` até `reference_date`). Um hash que não
  confere impede criar o relatório; num rascunho existente abre com aviso e não
  finaliza. Escolher um momento **intercalar** abre o relatório intercalar de
  sempre (`interim_assessment_id`); não há segundo caminho. A linha de origem
  («Com base no momento consolidado …, de … (versão N)») fica congelada ao
  finalizar. **Retificação e anulação** (`MomentReportBasis`, só no ecrã, nunca no
  documento guardado): um rascunho sobre uma versão substituída avisa, com a data e
  o motivo, e mantém a versão até «Atualizar para a versão em vigor»
  (`UpdateReportMoment`, que mantém o texto escrito); sobre um momento anulado avisa
  e `FinalizeReport` recusa; um finalizado mostra a nota «entretanto retificada» ou
  «entretanto anulada» e a ação «Criar relatório sobre a versão em vigor»
  (`DeriveReport`). Nada se reemite. Sem regras de permissão novas.
  **Contagem da média acumulada por domínio** (#379, M1): `domain_statistics[]`
  ganhou `accumulated_students_with_result`, o número de alunos que entram na média
  acumulada do domínio, contado nas mesmas linhas da média (a progressão completa, H1).
  É uma **intervenção aditiva no motor, autorizada a título excecional pelo
  responsável**: nenhuma fórmula, ponderação, classificação ou arredondamento muda
  (`BasePagesCharacterizationTest` prova o payload igual sem o campo). Os momentos
  anteriores não o têm e não se reescrevem: o relatório conta nos alunos da leitura
  só quando são toda a população da média; senão mostra «n/d» com uma nota
  (`ClassReportSource::domainCoverageOnPrimaryScope`).
- **Relatório individual, «Medidas: previsto, aplicação e apreciação»**
  (0.269.0, EE21; `student_measures`): secção opcional, desligada por omissão,
  com os três blocos de §10.17. Só medidas com `available_for_reports` e que
  chegam ao aluno (`MeasuresReachingEnrollment`); nunca reescrevível pela IA.
- **`report_templates`**: modelos do sistema, pessoais (`user_id`) ou
  institucionais. Guardam estrutura, nunca dados.
- **`interim_assessments`**: avaliação intercalar, guardada como fotografia com
  hash.
- **`evaluation_sheet_exports`**: Pauta guardada e exportações da Pauta, com o
  payload congelado e o hash. `interval_starts_on` e `interval_ends_on`
  (anuláveis; ambas nulas ou ambas preenchidas com início ≤ fim, CHECK em MySQL)
  dizem que a pauta é a **leitura de um intervalo personalizado** (E08): as
  leituras que tomam a pauta guardada por «a pauta da unidade» excluem-nas por
  consulta (`EvaluationSheetExport::withoutCustomInterval()`). `payload.interval`
  leva as mesmas datas, qual das duas leituras é (`circumscribed` ou
  `accumulated`) e se atravessa unidades; o payload passa a v4 (as pautas da
  unidade continuam em v3, sem a chave).
- **`assessment_moments`** (E08, primeira etapa): o **cabeçalho** de um momento
  histórico da avaliação. **Não guarda resultados**: aponta para o conteúdo
  congelado que já existe — ou as **duas** pautas guardadas
  (`period_sheet_id`, leitura circunscrita ao período, e `accumulated_sheet_id`,
  leitura acumulada do ano) **e nenhuma** intercalar, ou **uma**
  `interim_assessment_id` e nenhuma pauta (invariante validada no serviço e, em
  MySQL, por CHECK). Acrescenta o que o conteúdo não diz sozinho: o tipo
  (`interim`, `period_final`, `year_final`, `custom`), o título e a data de
  referência, o intervalo da leitura circunscrita (cópia das datas do
  período), a origem (`evaluation_sheet`, `inovar_export`,
  `interim_assessment`, `classification_publish`: o fluxo que o confirmou) e a
  **fundamentação** (`basis` + `basis_hash`: versão e nome do perfil, escala,
  arredondamento, ausências, pesos dos períodos, versão do motor e as versões
  e hashes dos payloads apontados — só cópias de valores, nunca texto livre).
  **Versões**: `version`, `root_id`, `rectifies_id` (única), `rectification_reason`
  (obrigatório numa retificação), `status` (`valid`/`superseded`/`annulled`),
  `superseded_at` e, na anulação, `annulled_at`, `annulled_by` e
  `annulment_reason` (obrigatórios no estado anulado, nulos nos outros; CHECK em
  MySQL). Imutável: depois de criado só mudam o estado e as colunas que lhe
  correspondem, e só de válido para substituído (retificação) ou de válido para
  anulado (anulação, sempre da versão em vigor; não há «desanular» e um
  anulado não se retifica). Uma cadeia anulada fica sem versão válida, com as
  versões preservadas. `confirmed_by` é sempre quem criou **essa** versão: o
  autor original na versão 1, quem retificou nas seguintes; quem pode consolidar,
  retificar ou anular decide-se numa só habilidade, `SchoolClassPolicy::manageAssessmentMoments`
  (0.214.1: o professor titular e os coprofessores; os observadores da turma consultam
  e comparam, mas não consolidam, retificam nem anulam; publicar classificações continua a
  ser permitido ao observador, sem consolidar o final; a «autorização de avaliação» mais fina é da E09).
  **Ordem do histórico** (0.214.1): as cadeias apresentam-se pela data de referência da
  versão em vigor (numa cadeia anulada, a da versão anulada), da mais recente para a mais
  antiga, com desempate pelo instante de confirmação dessa versão e pelo `id`; dentro de
  cada cadeia a versão em vigor vem primeiro e as anteriores a seguir, da mais recente para a mais antiga. **Não se elimina nenhum momento formal**: uma
  avaliação intercalar com momento anula-se; só as anteriores à consolidação
  (sem cabeçalho) se eliminam. As leituras «em vigor» (`inForce()` nas pautas e
  nas intercalares) excluem o conteúdo de momentos substituídos e anulados.
  **Avaliação contínua no final do ano** (0.211.0): o momento `year_final` leva
  também `synthesis` (JSON) e `synthesis_hash` (CHECK em MySQL: os dois nulos ou
  os dois preenchidos) — a avaliação contínua do Quadro Síntese congelada
  (`CaptureYearSynthesis`, lida de `BuildClassSynopsis`, sem cálculo novo): um
  documento autossuficiente e versionado (`version: 1`) com unidades, domínios e,
  por aluno, o resultado contínuo global e por domínio com a contribuição de cada
  unidade, em cópias literais. É escrito na criação de qualquer `year_final`
  (guardar a pauta, a operação única com o final da última unidade, uma
  retificação — que captura uma síntese nova); os outros tipos ficam com `null`,
  tal como um final do ano cuja síntese não pôde ser construída. Imutável como o
  resto do momento; verificada ao abrir (falha fechada) numa página só de
  leitura, `assessment-moments.synthesis`, dentro do histórico da Pauta.
  **Publicar e consolidar** (0.211.0): publicar classificações consolida o
  final do período se a unidade já está na fase final; a meio da unidade só a
  pedido expresso (`consolidate_final`). Guardar a pauta na última unidade pode
  consolidar numa só operação o final do ano e o final da unidade (`consolidate_also`),
  sempre como dois momentos distintos, na mesma transação.
  **Fundamentação v2**: a fundamentação de uma versão retificada leva um bloco
  `rectification` — o hash da fundamentação anterior e a lista de fatores que
  mudaram, por código (`profile_version`, `scale`, `rounding`, `absences`,
  `domain_mode`, `period_mode`, `accumulated_mode`, `period_weights`, `domains`,
  `domain_weights`, `previous_basis_unrecorded`) — e por isso entra no hash; a da
  versão original não se toca, e as v1 (sem o bloco) continuam a ler-se. Na
  fotografia intercalar só se compara o que ela guarda (não tem pesos de
  domínios). **Exportação e restauro** (v25 e v26, [backup-schema.md](backup-schema.md)): os
  momentos e as Pautas guardadas viajam no backup pessoal com os hashes, o estado
  anulado incluído; o restauro só insere, sem recalcular, sem consolidar,
  retificar nem anular, mantém a cadeia e a invariante de uma só versão válida
  (ou, numa cadeia anulada, de uma só versão anulada, a última) e deixa `confirmed_by` (e
  `exported_by` da Pauta) nulo quando a autoria original não se associa a uma
  conta. **O que não é:** não fecha a avaliação (a pauta viva, as
  classificações e os elementos continuam editáveis), não recalcula nada, e
  não é um módulo novo — nasce de «Guardar» na Pauta, da grelha do Inovar e da
  avaliação intercalar e da publicação das classificações, sem segunda
  operação. Os registos anteriores a esta versão ficam sem cabeçalho e
  continuam a abrir como sempre — até serem integrados (parágrafo seguinte).
  **Histórico anterior à consolidação** (0.214.0, esquema v29;
  `ConvertLegacyAssessmentRecords`, comando
  `lapis:assessment-moments:convert-legacy`): uma Pauta guardada ou uma avaliação
  intercalar sem momento pode ganhar um cabeçalho de origem `legacy_conversion`
  que só aponta para o conteúdo existente — nem um byte do payload, da fotografia
  ou do hash muda, e nada se captura de novo. Uma pauta é UMA só leitura (a do seu
  âmbito, na coluna respetiva; a outra nunca existiu e não se reconstrói com o
  estado de hoje nem se emparelha por heurística). O que se escreve vem só do que o
  registo diz: título, data de referência (`effective_at`, ou a do dia em que foi
  guardada, dito na fundamentação), autoria e instante originais (a autoria pode ser
  nula); as datas do período são as de hoje, porque nenhum registo as guarda, e a
  fundamentação di-lo. O tipo: `interim` se o registo é uma intercalar ou o payload
  diz intercalar; `period_final` se o payload diz final e o título é o estrutural
  construído com o rótulo do período **congelado**; `custom` nos outros casos
  (incluindo payload que não diz o momento); nunca `year_final`. O tipo vem só do
  próprio registo: pode haver vários momentos válidos do mesmo tipo e unidade, e
  as leituras `tipo:período` ficam com o mais recente. Guardar a Pauta (ou publicar
  classificações) ao lado de um convertido cria o momento nativo; um final já
  consolidado de forma nativa não se duplica em silêncio (recusa-se, e retifica-se).
  A fundamentação leva `legacy: true`, `profile: null` (o perfil de hoje
  nunca se copia), `unrecorded` e `derivation`. Só se converte o que passa a
  integridade, nunca o que já pertence a um momento (em qualquer estado) nem a leitura
  de um intervalo. Retificar um convertido cria uma versão nativa com as duas
  leituras; anular funciona como nos outros; as leituras «em vigor» dão o mesmo
  resultado antes e depois.
  **Intervalo personalizado** (0.213.0, esquema v28): um momento `custom` pode ter
  o seu intervalo `[início, fim]` (`interval_starts_on` / `interval_ends_on` do
  momento e das duas pautas), dentro do ano letivo da turma, com início ≤ fim e fim
  não futuro. `reference_date` é a data final e `academic_period_id` a unidade que
  **contém a data final** (uma data entre duas unidades pertence à última que já
  começou). **As duas leituras, pelo mesmo motor e pelo corte por data
  (`AssessmentCutoff`, que ganhou um limite inferior opcional — `between()` —
  aplicado onde sempre foi: `instruments.applied_on`, em
  `ClassResultsCalculator::instrumentsInScope`):** a **leitura circunscrita** conta só
  os elementos aplicados entre as duas datas, inclusive. Se o intervalo cabe numa
  só unidade lê-se no âmbito do **período** dessa unidade; se atravessa unidades,
  com as regras do **acumulado** do perfil (`contributes_to_accumulated` incluído)
  até à unidade que contém a data final, **limitado ao intervalo**. A **leitura
  acumulada** é o âmbito acumulado dessa unidade com corte superior na data final
  (do início do ano até lá). É acompanhamento (§3.3 do product-direction): as duas
  pautas **não trazem classificação nem decisão por domínio** (`classification`
  nula, `decided_*` nulos), e os avisos não dizem «sem classificação registada» nem
  «ainda não decidida»; os de cobertura ficam. O tipo é **sempre `custom`**, mesmo
  que o título coincida com um estrutural, e nunca conta como momento formal; não
  há «consolidar também». Retificar volta a ler as duas com o **mesmo** intervalo.
  **Uma pauta de intervalo nunca é lida como a da unidade:** `withoutCustomInterval()`
  em `BuildClassSynopsis` (pautas estruturais), `BuildAssessmentTimeline` (pontos
  guardados), `ExternalCommunicationNotice`, `EvaluationSheetReadiness` (última
  exportação Inovar) e na «pauta anterior» do registo de utilização;
  `SuggestFormalMoments` só lê os tipos formais. O apresentador expõe
  `has_custom_interval` e escreve os rótulos («Intervalo personalizado: 3 nov – 12
  dez 2026», «Leitura circunscrita ao intervalo», «Leitura acumulada do ano (até 12
  dez 2026)»).
  **Final do ano letivo** (`year_final`): consolida-se na Pauta da **última**
  unidade temporal do ano (a de maior `sequence`) quando o título é o
  estrutural do final de ano — «Final do ano letivo» + o rótulo do ano letivo,
  derivado da configuração; noutra unidade é um título personalizado. Guarda as
  mesmas duas leituras dessa unidade (a acumulada cobre o ano até à data de
  referência; a do período é a circunscrita à última unidade) e não lê o Quadro
  Síntese nem a avaliação contínua.
  **Ao publicar classificações**: confirmada a publicação, e se não existir um
  momento **válido** `period_final` para a turma e o período, consolida-o na
  operação seguinte à publicação (título estrutural, data de referência por
  omissão, autor quem publica). Fica **fora** da transação da publicação, com a
  sua própria: se a captura não for possível (data fora do período, turma sem
  perfil, falha inesperada), a publicação segue intacta e não se cria momento.
  Publicar os dois âmbitos cria um só.
  **Sugestão dos momentos formais** (leitura, nada se guarda): para cada unidade
  temporal, o final (por consolidar quando a unidade fechou segundo
  `SheetMomentKind::closes` e não há momento válido) e o intercalar (por
  consolidar enquanto a unidade decorre na fase intercalar, «não realizado»
  quando fechou sem ele); depois da última, o final do ano. Só conta a versão
  **válida** de cada cadeia. Sem sugestões para turmas sem perfil, arquivadas
  ou sem resultados avaliados. A aplicação sugere; nunca consolida por causa do
  calendário.
  **Consulta e versões**: as leituras analíticas (linha temporal da análise
  avançada, Quadro Síntese, percurso do aluno, comparação, listas para escolher
  uma intercalar) usam só a versão **em vigor**; uma substituída continua a
  abrir-se, marcada, e nada do que ficou guardado se reescreve.
  **Comparação entre momentos** (só leitura, sem migração nem cópia): a página
  `evaluation-sheets/Compare` (`CompareAssessmentMoments`) põe lado a lado, para a
  turma, os domínios e cada aluno, o conteúdo congelado dos momentos **em vigor**
  (`status = valid`), identificando os alunos pela matrícula guardada no payload;
  um conteúdo que falha o hash fica de fora e é assinalado. Entre cada par de
  momentos consecutivos compara os fatores da fundamentação (`BasisFactors`, os
  mesmos que a retificação regista) e os conteúdos: com algum fator diferente o par
  é «não diretamente comparável»; sem fundamentação registada, «desconhecida». Em
  ambos os casos não se calcula variação. Pormenor em
  [advanced-assessment-analysis.md](advanced-assessment-analysis.md).

| Guarda fotografia (não muda com a configuração) | Lê sempre o estado de hoje |
|---|---|
| Relatório finalizado | Relatório em rascunho |
| Avaliação intercalar | Pauta viva, Resultados, Estatística, Quadro Síntese |
| Pauta guardada | Nomes de alunos e turmas em ecrãs não congelados |
| Momento de consolidação (cabeçalho das duas pautas ou da intercalar, com versões) | |
| Classificação e a sua fotografia do cálculo | Contagens de registos e de faltas |
| Sessão de uma «Outra atividade» (cópia do tipo e do título) | |
| Migração de perfil (impacto previsto) | |

Os documentos gerados na hora (grelha de um elemento, Pauta como documento,
Mapa de Medidas, Análise da Avaliação, pacote de reunião) **não ficam
guardados**: são produzidos a partir do estado do momento.

O hash de um relatório finalizado calcula-se sobre uma **forma canónica** do
documento (`App\Support\Hashing\CanonicalPayload`: chaves ordenadas), porque o
MySQL reordena as chaves de uma coluna JSON. `Report::isIntact()` não depende por
isso da ordem em que a base as devolve, e os hashes anteriores à 0.117.0 foram
recalculados pela migração `2026_09_30_000100`.

**Síntese de passagem de testemunho** (E15-6; [reports-class-documents.md](reports-class-documents.md),
«Síntese de passagem de testemunho»). Um documento da turma para quem a vai assumir, **no motor de relatórios
existente**: `reports.type = class_handover` (`ReportType::ClassHandover`), ancorado na turma e num intervalo de
datas (`scope_kind = date_range`; o intervalo termina, no máximo, no hoje da organização). Rascunho em
`report_sections`, finalização que congela em `document` com hash, derivação e os mesmos renderizadores — nada
de novo no ciclo de vida. Compõe-se **sem IA** a partir do que já está registado, sempre pelos leitores
existentes (`ClassLessonRecord`, `InstrumentCompleteness`, `ClassMeasuresMap` com `AssessmentAdaptations`,
`RecordFollowupCaseBook`, `PendingWork`, `SuggestFormalMoments`), em oito secções fixas: identificação e
período de referência, situação da turma, trabalho realizado, avaliação, medidas e estratégias em curso, alunos
a acompanhar, pendências conhecidas e a **nota de quem passa a turma** (`teacher_input.handover_note`, texto
livre do autor). **Esquema** (`2026_12_31_000100_allow_class_handover_reports`, aditiva): nenhuma coluna nova;
a CHECK `reports_scope_matches_type_check` (só MySQL) ganha o braço do tipo — turma obrigatória, sem
inscrição, aluno nem acompanhamento —, e a reversão recusa-se com sínteses gravadas. **Quem**: prepara quem
leciona a turma sem ser observador (`SchoolClassPolicy::prepareHandover`, também numa turma arquivada, como
qualquer relatório da turma); lê e exporta quem leciona a turma, edita e finaliza só o autor (`ReportPolicy`,
sem regra nova) — é a leitura por quem leciona que faz o documento chegar ao substituto. **Nunca entram**
lembretes pessoais, caderno da turma, comentários privados e notas internas dos elementos, sequências e
planos de aula, motivos de ausência e causas de aulas não realizadas (essas aulas saem somadas), nem nada do
acompanhamento individual (§12.4); os nomes dos alunos só com `name_students`. **Sem modelos**
(`ReportType::hasTemplates()`) e **sem IA** em secção alguma (`SectionCatalogue::NOT_REWRITABLE`;
`ReportWritingAssistant` recusa o tipo). O conteúdo — secções, nota e documento — guarda-se cifrado (§10.21); a
finalizada viaja na coleção `reports` da exportação pessoal ([backup-schema.md](backup-schema.md)). Numa conta
pessoal serve para imprimir ou exportar e entregar por fora (primeira fase de E15-7): **não há** pacote
importável nem transmissão entre contas.

### 10.9 Calendário

- **`calendar_events`**: acontecimentos do professor (`user_id`), ligados a zero
  ou mais turmas por **`calendar_event_school_class`**.
- **`academic_calendar_exceptions`**: feriados e interrupções da organização
  (§2.2).

Um acontecimento informa a aula; só um feriado ou uma interrupção a retira.

**Fonte derivada: os pedidos de colaboração (E14-4).** O calendário (vista Mês) e o Painel (a semana e «a
aproximar-se») mostram também os **compromissos** que o professor assumiu e os **pedidos seus ainda abertos**
que têm um dia — o do momento do pedido, se existir, e senão o do prazo (§10.23). São **informação derivada**,
lida dos pedidos a cada pedido (`CollaborationCalendarItems`, sobre `CollaborationRequestAccess::datedBetween`):
**nenhuma linha em `calendar_events`**, por isso nada fica duplicado nem desatualizado — um pedido que fecha ou
muda de prazo ou de momento sai ou muda de dia no pedido seguinte. Cada item leva só uma etiqueta curta
(«Colaboração: compromisso», «Momento de pedido», «Prazo de pedido»), as horas do momento (se houver) e a
ligação ao pedido; nunca o aluno, o tipo, a outra parte nem texto livre, porque o calendário pode ser projetado
ou partilhado. Só com a capacidade `collaboration`. A vista Ano não os conta.

### 10.10 Plataforma (resumo)

Fora do âmbito pedagógico; cada área tem documento próprio.

| Área | Tabelas | Documento |
|---|---|---|
| Planos e direitos | `plans`, `plan_versions`, `modules`, `module_plan_version`, `organization_subscriptions`, `organization_module_overrides` | [ADR-0008](adr/0008-plan-versions.md) |
| Comercial | `subscription_payments`, `vouchers`, `voucher_redemptions`, `founder_seats`, `billing_profiles` | [ADR-0009](adr/0009-founder-seats.md), [backoffice.md](backoffice.md) |
| Concessões temporárias | `capability_grants`, `capability_vouchers`, `capability_grant_presets` e pivôs | [ADR-0015](adr/0015-temporary-capability-grants.md) |
| Central de Suporte | `support_requests`, `support_messages`, `support_attachments`, `support_notification_deliveries` | [ADR-0011](adr/0011-support-centre.md) |
| Métricas de utilização | `usage_events`, `usage_daily_rollups`, `usage_user_states`, `usage_collection_periods`, `usage_coverage_gaps`, `usage_aggregation_state` | [usage-insights.md](usage-insights.md) |
| IA | `ai_usage_events` (consumo; nunca conteúdo) | [ADR-0006](adr/0006-ai-rewrites-text-it-is-never-the-source.md), [ADR-0007](adr/0007-ai-core-one-gateway-one-policy.md) |
| Definições | `platform_settings` | [backoffice.md](backoffice.md) |

A visibilidade de uma funcionalidade decide-se pelos módulos da versão do plano,
nunca pelo nome do plano.

### 10.11 Acompanhamento (E13, incremento C)

O **acompanhamento** é a relação contextual entre **um profissional e um aluno**, numa
organização, com uma ou mais responsabilidades, vigência e autoria. É a **segunda origem de acesso**
a um aluno, a par da turma lecionada (§12.4), e a âncora do que mais tarde se registe
sobre o aluno sem pertencer a nenhuma turma. Não é exclusivo da Educação Especial: o
vocabulário de responsabilidades é geral (apoio direto, coadjuvação em sala, tutoria,
direção de turma, coordenação do plano do aluno, consulta e acompanhamento) e nenhuma
entidade ou coluna leva o nome de um instrumento legal.

Tabela `accompaniments`:

| Coluna | Notas |
|---|---|
| `ulid` | Nas rotas. |
| `organization_id`, `student_id`, `user_id` | O profissional é membro da organização; `restrict` em todas as chaves — nada se apaga levando a história atrás. |
| `responsibility` | `AccompanimentResponsibility`: o código fica guardado, a designação é texto de apresentação traduzível. **Legado** desde as responsabilidades múltiplas (ver abaixo): guarda a responsabilidade **principal** — a primeira da lista —, escrita em paralelo; nenhuma leitura decide por ela. A retirar numa versão futura. |
| `starts_on`, `ends_on` | Vigência. `CHECK (ends_on >= starts_on)` em MySQL; o serviço valida em qualquer motor. |
| `purpose`, `shared_note` | **Cifrados** (`encrypted`). A finalidade da intervenção só a lê quem acompanha; `shared_note` é o campo **«O que fazer na aula com este aluno»** (0.289.0; antes «Informação partilhada»; a coluna e a chave do backup mantêm o nome), o único texto livre do acompanhamento escrito para os professores das turmas do aluno: indicações só pedagógicas, que não repetem o perfil pedagógico, as medidas nem os objetivos partilhados. A interface pede para **não** escrever diagnósticos nem informação clínica (D9). Não há segundo campo com o mesmo público. |
| `assigned_by` | Quem atribuiu (o próprio numa conta pessoal; o responsável numa instituição). |
| `ended_by`, `ended_at` | Terminar nunca apaga: preenche-se o fim e fecha-se `ends_on`. |

Vários profissionais podem acompanhar o mesmo aluno, e o mesmo profissional pode ter
acompanhamentos **sucessivos** do mesmo aluno.

**Responsabilidades múltiplas** (decisão de 2026-12-12; `docs/educacao-especial-decisoes.md`).
Um profissional acumula responsabilidades sobre o mesmo aluno — coadjuvação em sala **e**
apoio direto, por exemplo. Tem-nas no **mesmo** acompanhamento: ninguém cria dois
acompanhamentos do mesmo aluno por acumular responsabilidades.

- **Onde vivem.** Tabela `accompaniment_responsibilities` (`accompaniment_id`,
  `responsibility`): uma linha por responsabilidade, `unique` no par, `CHECK` do vocabulário
  em MySQL, chave `cascade` (a linha é parte do acompanhamento, não história própria; quem
  mudou a lista fica na auditoria). É uma tabela, e não uma coluna JSON, porque «quem
  acompanha hoje o aluno com a responsabilidade X» se resolve **em SQL** (§10.23).
- **Como se leem.** `Accompaniment::responsibilities()` — sempre pela **ordem do
  vocabulário**, nunca pela ordem em que foram escolhidas — e, para apresentar,
  `responsibilitiesLabel()` («Apoio direto, Coadjuvação em sala»). Todas as superfícies que
  mostravam a responsabilidade mostram a lista: a lista de acompanhados, a ficha, o bloco
  «Acompanhamento» na Evolução do aluno, os acompanhamentos anteriores, as atribuições da
  organização, a reatribuição, o painel de continuidade, as sínteses, a caderneta e o
  contexto de um pedido de colaboração.
- **Como se escrevem.** Só por `Accompaniment::syncResponsibilities()` (criar, alterar as
  condições, reatribuir, restaurar). **Nunca zero:** os formulários exigem pelo menos uma
  (caixas de verificação), as ações recusam uma lista vazia e o modelo garante uma linha em
  qualquer gravação.
- **A coluna antiga fica.** `accompaniments.responsibility` é escrita em paralelo com a
  principal (a primeira da lista), para que a reposição do código da versão anterior
  continue a funcionar e nada se perca. Um acompanhamento gravado por esse código (sem
  linhas na tabela nova) lê-se pela coluna antiga, tanto em PHP como nas consultas
  (`Accompaniment::scopeHoldingResponsibility`). Uma alteração da responsabilidade feita
  **pelo código anterior** a um acompanhamento que já tenha linhas não se reflete na lista.
- **Responsabilidades não são modalidades.** A responsabilidade é do profissional para com
  o aluno; a **modalidade** (apoio individual, em grupo, intervenção em sala…) é de cada
  apoio do horário (§10.12) e escolhe-se lá. Nenhuma deriva da outra nem a restringe.
- **Um acompanhamento por profissional e aluno, em cada período.** Criar um segundo
  acompanhamento do mesmo profissional ao mesmo aluno, com vigência sobreposta, é recusado
  — seja qual for a responsabilidade — e a recusa aponta para as condições do que já
  existe, onde se acrescenta a responsabilidade. Sucessivos (sem sobreposição) continuam a
  poder existir. Alterar as datas de um não pode **criar** uma sobreposição com outro.
- **Os que já existiam em duplicado não se fundem.** Antes desta regra só se recusava a
  mesma responsabilidade em simultâneo, por isso podem existir dois acompanhamentos
  vigentes do mesmo profissional ao mesmo aluno, com responsabilidades diferentes. São
  histórias distintas (finalidade, datas, objetivos, medidas e registos próprios): continuam
  a funcionar e a poder ser alterados, cada um por si; só não podem passar a ter a mesma
  responsabilidade.
- **Alterar as responsabilidades** de um acompanhamento é uma alteração das condições
  (`AccompanimentPolicy::updateTerms`), auditada em `accompaniment.terms_updated` com as
  listas de códigos antes e depois (`responsibilities_before`, `responsibilities_after`),
  sem texto nem nomes. Retirar uma responsabilidade não termina o acompanhamento nem muda o
  acesso ao aluno: muda só a quem chegam os pedidos dirigidos a essa responsabilidade.
- **O acesso não depende das responsabilidades.** A relação «acompanha hoje» (§12.4) é a
  vigência do acompanhamento; nenhuma regra de leitura se alarga ou estreita com a lista.
- **Migração** `2027_01_02_000100`: cria a tabela e copia a responsabilidade de **cada**
  acompanhamento existente (vigente, terminado ou agendado) para uma linha — idempotente,
  sem tocar em `accompaniments`. A reversão recusa-se enquanto houver um acompanhamento com
  mais de uma responsabilidade (a coluna antiga só guarda uma); sem nenhum, larga a tabela.

**Em vigor** (`Accompaniment::scopeCurrent`): não terminado, já começado e ainda não
passado do fim. Lê-se sempre da base de dados no pedido — não há permissões em cache —,
por isso terminar, ou o fim passar, retira o acesso no pedido seguinte.

**Alunos sem turma.** Numa conta pessoal pode criar-se um aluno diretamente num
acompanhamento: um `Student` **sem inscrição, turma, disciplina nem perfil de
avaliação**. A identificação é a escolha de quem o regista (D4): só o pseudónimo (o
aluno não tem linha em `student_identities`), iniciais, ou nome — ambos guardados em
`student_identities.display_name`, cifrados, com o índice cego de sempre. O nome nunca é
obrigatório. `Student::identificationLabel()` devolve o que foi escolhido, ou o
pseudónimo. Numa instituição não se criam alunos por esta via.

**Limite do plano.** Cada aluno conta **uma única vez** por organização, seja qual for o
número de turmas ou de acompanhamentos (D3): `Limits::usageFor()` conta os alunos com
inscrição ativa **ou** acompanhamento vigente, e `Limits::studentIsCounted()` faz a mesma
pergunta sobre um aluno (inscrever, reativar e acompanhar usam-na). Os limites comerciais
não mudam.

**Atribuição numa instituição** (D5). Uma só competência, `AccompanimentPolicy::assign`
(hoje `$user->owns($organization)`), delegável mais tarde sem tocar nos controladores.
O responsável escolhe o aluno **navegando por turmas** (turma → alunos ativos) ou pelo
**pseudónimo exato**; lê, ao atribuir, o rótulo da turma e a identificação do aluno — a
mesma que já lê nas exceções de inscrição e nas retificações — e nenhuma fotografia,
resultado ou nota. Os profissionais nunca têm pesquisa da organização. Quem atribui não
escreve o conteúdo: a finalidade e a informação partilhada são de quem acompanha. O
responsável vê a **lista** das atribuições (quem acompanha quem, responsabilidades,
datas), nunca o conteúdo. Quando um membro sai ou é removido, os seus acompanhamentos
**terminam** (com auditoria), sem se apagarem e com a autoria original.

**Módulo.** A chave `accompaniment` existe no catálogo e **não está em nenhuma versão de
plano**; abre-se a organizações selecionadas por concessão (override da organização ou
concessão temporária, ADR-0015). Preços, planos e versões de plano não mudam.

**Fora de âmbito neste incremento** (prepara-se, não se implementa): visão geral,
medidas ancoradas no acompanhamento, objetivos, documentos do processo, pedidos de
colaboração, equipas, anexos, IA. Nada em `accompaniments` obriga a duplicar alunos,
medidas, horário ou registos mais tarde. (Os apoios no horário e o diário chegaram no
incremento D: §10.12.)

### 10.12 Apoios e diário de intervenção (E13, incremento D)

**Não há horário nem diário paralelos.** Um apoio é uma «outra atividade» do horário
(`timetable_activities.kind = 'student_support'`) e o diário nasce das suas sessões
(`timetable_activity_sessions`): a recorrência, a vigência, a edição, o fecho, o
registo idempotente por (atividade, data) e o bloqueio da atividade são os de sempre
(`SaveActivitySession`, `ReconcileActivitySessions`, `RemoveTimetableActivity`).

| Tabela / coluna | Notas |
|---|---|
| `timetable_activities.modality`, `.location` | Modalidade (lista fechada, `SupportModality`: apoio individual, em grupo, intervenção em contexto de sala, sessão de colaboração entre profissionais, outra) e local (texto curto, opcional). Só num apoio. `CHECK` em MySQL. A modalidade é do **apoio**; não deriva das responsabilidades do acompanhamento nem é restringida por elas (§10.11). |
| `timetable_activity_participants` | Os alunos de um apoio, com `starts_on` e `ends_on` (a saída é o **último dia**, inclusivo, como a vigência). O mesmo aluno pode ter períodos sucessivos; nunca dois que se cruzem. `organization_id` e `student_id` são `restrict`; a chave da atividade é `cascade`. Uma sessão de colaboração entre profissionais normalmente não tem participantes. |
| `timetable_activity_sessions.status` | Acrescenta **`partial`** (parcialmente realizada). Conta como realizada para o número e para o fecho do dia (`TimetableActivitySessionStatus::wasHeld`). |
| `…sessions.duration_minutes` | Duração real; `NULL` = a do horário (calculada, nunca copiada). |
| `…sessions.next_steps`, `.share_next_steps` | Próximos passos: texto **cifrado** (`encrypted`); a partilha com os professores da turma é um ato do autor, por sessão, desligado por omissão. |
| `…sessions.not_held_reason` | Motivo (`SessionNotHeldReason`: aluno(s) ausente(s), docente ausente, atividade da escola, interrupção/feriado, outra). Obrigatório ao marcar «não realizada» **no diário**; opcional no registo genérico do Horário. |
| `…sessions.rescheduled_from_id` | O reagendamento é a **mais simples** das hipóteses: uma sessão «por realizar» na nova data, ligada à original. Não há motor de reagendamento nem sessão avulsa. Auto-referência `nullOnDelete`. |
| `…sessions.has_participants` | Verdadeiro quando a sessão tem linhas por aluno: decide a cifra do sumário e a regra de titularidade. |
| `timetable_activity_session_participants` | A linha por aluno de uma sessão: presença (`SessionPresence`: presente, ausente, presença parcial), observação individual (**cifrada**) e `share_with_class_teachers` (por registo, desligado por omissão). **A chave da sessão é `restrict`**, como o `lesson_attendances` faz para a história que não se apaga. |
| `timetable_activity_session_interventions` | A ligação opcional da sessão às **medidas ativas** dos alunos que lá estiveram — escolhidas, nunca escritas: lidas por `AccompaniedMeasures`, a mesma regra do resto do acompanhamento. |

**O sumário.** A coluna `summary` mantém-se; sem participantes guarda-se em claro como
sempre. Numa sessão **com** participantes escreve-se cifrada com o prefixo
`lapis-enc:v1:` (`App\Casts\ProtectedSessionSummary`): as linhas antigas continuam a ler-se
tal como estão, nada se converte em massa, e a pesquisa e a exportação leem sempre o texto
claro (não há pesquisa nos sumários das outras atividades).

**O fluxo de um toque.** «Realizada — todos presentes» é **um pedido** —
`POST /acompanhamento/diario/sessoes` com `activity_ulid`, `occurs_on` e `action=done`
(ou `PUT …/{sessão}` com só `action=done`) —, **sem nenhum campo obrigatório**: cria a sessão
da data com uma linha «presente» para **cada participante nessa data** (entrada ≤ data ≤ saída;
quem saiu antes ou entrou depois nunca é acrescentado). Uma falta ou uma observação individual
são só entradas de `participants[]` no mesmo pedido; ações: `save`, `done`, `partial`,
`not_held`, `reopen`.

**Titularidade e continuidade (D8).** Uma sessão **com participantes é história do
acompanhamento**, não nota pessoal: guarda a autoria e não se apaga em cascata com a conta
do autor (a chave dos participantes é `restrict`, e a cascata a partir da conta falha por
inteiro). Uma sessão **sem** participantes comporta-se exatamente como sempre (é eliminada com
a conta). No encerramento de conta, numa **conta pessoal** as sessões com participantes ficam
só como esqueleto — sumário, próximos passos e observações eliminam-se com o resto —; numa
**instituição** ficam como estão, com a autoria, e os apoios com alunos fecham (vigência acaba
hoje, os participantes saem). O mesmo fecho acontece quando um membro sai ou é removido
(`CloseMemberSupports`); as sessões ficam.

**Quem lê o quê (D6, D7, D8)** — implementado por `SupportStudentSlice`, declarado nas linhas
`SUPPORT_*` de `StudentReadingTable`, um teste por tipo:

| Informação | Autor | Quem acompanha o aluno hoje | Professor da turma | Responsável que não acompanha |
|---|---|---|---|---|
| Que o aluno tem um apoio: dia, hora, modalidade, profissional (nunca o local) | Lê | Lê | Lê | Não |
| Sessões do aluno: data, hora, modalidade, estado, presença e a **observação sobre ele** (de qualquer autor, também de quem já saiu) | Lê | Lê (só a fatia dele) | Não | Não |
| Sumário, próximos passos, observações dos **outros** alunos | Lê | Não | Não | Não |
| Observação individual **marcada «partilhar»** e próximos passos **marcados** | Lê | Lê | Lê (no bloco «Acompanhamento» da «Evolução do aluno», poucos e recentes) | Não |

Terminar um acompanhamento retira a leitura da história no pedido seguinte. Os lembretes
pessoais e as notas privadas nunca se transferem.

**«Hoje».** Todas as decisões de «hoje» dos apoios (janela de entrada e saída dos participantes,
quem acompanha hoje, a fatia do aluno, o aviso da turma, o fecho de apoios de quem sai, o «hoje» e
«esta semana» do diário) usam o dia **local da organização** (`Organization::today()`,
`Accompaniment::tenantToday()` / `todayFor()`), nunca o do servidor; a leitura da fatia acaba à
meia-noite da organização, e um participante que sai «hoje» ainda está nas sessões de hoje.

**Início do acompanhamento.** O guarda `StartMoveGuard` (registado por `SupportStartGuard`, de forma
idempotente) recusa mover o início para **depois** de uma sessão em que o aluno ficou registado sob esse
profissional.

**Decisões do responsável do produto (incremento D).** Quem acompanha **não** lê os próximos passos de
outros autores, salvo marcados como partilhados; a sobreposição de duas atividades do mesmo professor
continua **recusada** (só as aulas dão aviso); no encerramento de uma conta pessoal os textos eliminam-se e o
esqueleto fica; o aviso de aula coincidente só cobre turmas que o professor leciona sem ser como
observador.

**Ligação ao módulo.** O horário e as «outras atividades» vivem no módulo `lessons`; a área
«Acompanhamento» tem as suas rotas atrás de `module:accompaniment` (`/acompanhamento/horarios`,
`/acompanhamento/diario`) que reutilizam os mesmos pedidos, ações e serviços. Uma organização só
com a área tem os seus apoios e o diário; com as duas, o mesmo apoio aparece no Horário, nas
vistas semanais e no Painel **uma só vez**. Participantes só se aceitam com a área concedida.
Planos e `EntitlementsSeeder` não mudam.

**Sem fugas laterais.** Os textos novos nunca entram na pesquisa global, em emails,
notificações, títulos de página, nem em qualquer `AiContext` (o teste de exclusão da IA cobre
as novas tabelas). A auditoria só leva contagens e vocabulário fechado:
`support_session.registered|changed|cancelled|rescheduled|sharing_changed`,
`support.participant_added|participant_removed`.

**Quem pode ser participante** (`StudentAccess::maySupport`, um só sítio): um aluno com
inscrição **ativa** numa turma que o autor leciona **sem ser como observador**, ou que o
autor acompanha hoje. Quem não cumpre responde como um aluno que não existe.

**O diálogo dos apoios** ([contributo 2](educacao-especial-contributos-docentes.md), dificuldade 3). O
diálogo que cria e edita um apoio é o das «outras atividades» (`TimetableActivityDialog`) — um só
componente, um só pedido (`TimetableActivityRequest`), as mesmas regras de sobreposição. Aberto a partir
de «Educação Especial e Inclusão» («Horários e apoios», «Apoios por agendar» e «Marcar apoio» na ficha
do aluno, que leva a `/acompanhamento/horarios?aluno={aluno}`) muda **só a apresentação**
(`variant="support"`): chama-se «Novo apoio» / «Editar apoio»; os **alunos que o profissional acompanha
hoje** vêm primeiro, à vista e com um toque cada, tenham ou não turma com ele; seguem-se a **modalidade
do apoio**, o dia e as horas, o local e a vigência; o tipo de atividade não se escolhe (é sempre «apoio
a alunos») e o que é do Horário geral — o nome com que aparece no horário (obrigatório, já preenchido com
a modalidade ou «Apoio»), a turma e a numeração — fica recolhido em «Mais opções». Os alunos das turmas
que leciona continuam a poder ser acrescentados. Sem alunos acompanhados, o diálogo di-lo e leva a
«Alunos acompanhados». O nome no horário não leva o nome do aluno. Quem pode participar decide-o sempre o
servidor (`StudentAccess::maySupport`); no Horário geral o diálogo é exatamente o de antes
(`TimetableActivityDialog.test.ts` guarda o retrato). A **modalidade** é do apoio, não do
acompanhamento: a responsabilidade do profissional para com o aluno é outra coisa (§10.11).

**A grelha semanal** (0.267.0; sem esquema novo). `WeekGrid` é **um** componente, usado no Horário do Professor, em
«Horários e apoios» e no horário do aluno (§10.18): dias × horas, blocos que se cruzam lado a lado, horas livres.
É só apresentação — emite «hora livre» (dia, início, fim) e cada página abre os diálogos que já existiam
(`TimetableActivityDialog`, `TimetableSlotDialog`), com o dia e as horas postos e editáveis; a duração proposta é a
que o professor mais usa nessa semana (50 minutos sem nada para imitar) e nunca entra pelo bloco seguinte. Não há
rotas, permissões nem registos novos: um apoio é a mesma atividade nos três horários, uma vez em cada. Em «Horários
e apoios» mostram-se também, só para consulta, as aulas das turmas em que o próprio escreve e as suas outras
atividades (`OwnSupportSchedule::commitments`); as aulas só com o módulo legível. O diálogo avisa **antes** de guardar do
que, na semana mostrada, coincide; o aviso nunca impede. **As regras não mudaram:** um apoio sobre uma aula do
próprio (coadjuvação incluída) ou sobre o que o aluno já tem guarda-se e avisa; duas atividades do **mesmo**
professor à mesma hora continuam recusadas. Com o plano em só-leitura não há horas livres, e as aulas de uma turma
que só se observa consultam-se. Teclado: as horas livres são uma paragem de Tab, com setas entre elas.

**Copiar, colar, duplicar, mover e arrastar** (0.276.0; sem esquema novo, o backup não muda). Só atividades (`timetable_activities`,
apoios incluídos); os tempos de aula têm o seu mecanismo de versões. Rotas `POST …/{atividade}/move` e `…/copy` (e `mover`/`copiar`
em `/acompanhamento/horarios/atividades`), só do autor (404 aos outros). **Copiar** (`CopyTimetableActivity`) cria uma atividade
nova com a configuração — tipo, designação, turma, modalidade, local, numeração e os participantes que ainda contam e que o autor
ainda pode apoiar — e nunca sessões, presenças, observações nem objetivos; a vigência começa na data de aplicação (por omissão hoje,
nunca antes) e acaba onde a de origem acaba. **Mover** (`MoveTimetableActivity`) não reescreve o passado: a atividade em vigor fecha
em `ends_on` = véspera da data de aplicação (hoje, ou o dia seguinte à última sessão com registos, se for depois) e uma atividade
nova, com a mesma configuração e a numeração a continuar, vigora no novo dia e hora a partir dela; as sessões, realizadas ou não,
ficam ligadas à antiga e as semanas passadas mostram-na onde estava; os participantes saem da antiga na véspera. Se a atividade
ainda não começou na data de aplicação, muda no lugar. A sobreposição de duas atividades do mesmo professor continua recusada
(`ActivityClashes`, uma só regra para criar, editar, copiar e mover); uma aula do próprio só avisa. **Vigência por omissão**
(`DefaultValidity`): um tempo de aula ou uma atividade novos propõem do início ao fim do ano letivo do contexto — hoje, se o ano já
começou e não acabou; senão o primeiro dia —, editáveis e vazias = sem limite.

**Alterações por guardar** (contributo 2, dificuldade 2; vale para toda a área). Sair de um formulário
mexido pergunta primeiro. Não há mecanismo novo: é a guarda das Aulas e Sumários
(`useUnsavedChangesGuard`) e o seu diálogo «Tens alterações por guardar»
(`components/UnsavedChangesDialog.vue`, agora fora da pasta das aulas). Cada formulário regista-se
(`useUnsavedForms`: `useUnsavedForm` para um `useForm` do Inertia, `useUnsavedSource` para os outros) e
**uma** guarda, montada no esqueleto da aplicação (`UnsavedFormsGuard`), responde por todos: suspende as
visitas do Inertia (ligações, menus, «Novidades», mudar de organização, terminar a sessão), trava o
«voltar» do browser e pede a proteção nativa ao fechar ou recarregar o separador; fechar um diálogo ou
cancelar uma edição com texto mexido passa pela mesma pergunta. A gravação do próprio formulário nunca é
interrogada; um formulário intacto não avisa; depois de uma gravação aceite, também não. Estão
registados: novo/editar acompanhamento, condições, identificação e reatribuição; objetivo, revisão e
observação de um objetivo; decisão sobre uma medida anterior; medidas do aluno (formulário e revisão);
perfil pedagógico; pedido de colaboração e a nota de cada gesto; recurso e etiquetas da biblioteca;
caderneta; texto das secções de uma síntese; registo de uma sessão de apoio (que mantém, além disso, o
seu rascunho do separador); e o diálogo de um apoio.

### 10.13 Visão geral da área e ligação do Painel (E13, incremento E)

A porta da área é a **Visão geral** (`/acompanhamento`); a lista dos alunos acompanhados
passa a `/acompanhamento/alunos`. Não há separador «Agenda e pendências»: a agenda do dia,
o que está por registar, as próximas sessões, as medidas a rever e os prazos são secções da
Visão geral. Tudo se lê da base de dados no pedido (nenhum contador guardado), **só do que é
do próprio** — acompanhamentos vigentes e apoios criados por si — e com consultas constantes
no número de alunos.

- **Cada apoio uma só vez.** `SupportAgenda` parte as linhas em hoje (por começar, a decorrer
  ou já registadas), por registar (previstos já terminados, de hoje ou de dias anteriores,
  dos últimos 14 dias e dentro do ano letivo em curso, do mais antigo ao mais recente) e
  próximas (7 dias, só as que continuam previstas: cancelada ou reagendada não é «próxima»,
  e um dia não letivo não tem ocorrência).
- **Medidas a rever** são as de `Intervention::needingReview` que chegam a alunos
  acompanhados; só se oferece rever quando quem lê leciona a turma da medida e o módulo das
  medidas está legível — senão é informação, sem ligação.
- **O responsável** que não acompanha ninguém vê só números da gestão e a ligação às
  atribuições; nunca o conteúdo.
- **Painel.** Com o módulo, o contexto do Painel ganha `hasAccompaniment`: a agenda do dia e da
  semana mostram os apoios (só os apoios, se não houver o módulo das aulas; todas as «outras
  atividades», uma só vez, se houver) e há uma única ligação «Acompanhamento: N apoios hoje ·
  M por registar». Sem o módulo, nada disto existe no payload. Quem só acompanha, sem turmas,
  não tem passos de turma ou de perfil como «próximo passo» e o cartão de primeiros passos
  parte dispensado (continua disponível). Desde a 0.232.0 a lista de preparação mostra-lhe só
  o ano letivo como passo; disciplinas, turma e perfis ficam num grupo recolhido, «Só se for
  lecionar turmas», e os primeiros passos dizem o mesmo.
- **«Ainda sem apoio marcado»** só para responsabilidades que implicam sessões de apoio
  (`AccompanimentResponsibility::involvesSupportSessions`: apoio direto e coadjuvação em sala;
  decisão de 2026-12-09, proposta alargável). Com várias responsabilidades no mesmo
  acompanhamento (§10.11), vale quando **alguma** delas implica sessões
  (`Accompaniment::involvesSupportSessions`).
- **Registar no Horário** (0.232.0). Com o módulo, o Horário e Aulas e Sumários recebem a
  linha do Diário (`SupportDiaryPresenter::enrichSupports`) para as sessões dos apoios com
  participantes e abrem o mesmo registo, pelo mesmo pedido (`/acompanhamento/diario/sessoes`).
  As restantes atividades não mudam; sem o módulo nada disto vai no payload.
- **Prazos dos pedidos de colaboração** (0.239.0; §10.23). Em «Prazos e pendências», uma linha **só com
  contagem** para os compromissos do utilizador com o prazo nos próximos 7 dias ou ultrapassado, e outra para os
  pedidos seus, ainda abertos, com o prazo ultrapassado — nunca alunos nem texto. Aparecem também a quem não
  acompanha ninguém (um professor que pede a partir de uma turma). Sem lembretes.
- Nenhuma métrica de volume, nenhuma pontuação, nenhuma comparação.

### 10.14 Medidas independentes da turma (E13, incremento F)

Uma medida, estratégia ou adaptação ligada **diretamente a um aluno**, no contexto
de um acompanhamento. É a mesma `Intervention` das «Estratégias e Medidas» (§10.1),
com a outra âncora — não uma segunda entidade.

**Esquema** (`2026_12_16_000100_anchor_interventions_on_accompaniments`, aditiva):

- `interventions.class_id` passa a nulo; `student_id` e `accompaniment_id`, nulos,
  com chave `restrict`. A CHECK `interventions_anchor_check` (só MySQL) exige
  exatamente uma âncora: turma (`class_id` e nenhum dos outros) **ou** aluno
  (`student_id` + `accompaniment_id`, sem `class_id`, sem `enrollment_id`, alvo
  `student`). Nenhuma linha existente é reescrita; a reversão recusa-se com
  medidas ancoradas no aluno gravadas.
- `application_context` (contexto curto, até 200) e `class_guidance` («Adaptações
  necessárias em aula», até 300, o que a turma lê primeiro) — texto livre
  **cifrado** em repouso.
- `intervention_subjects` (pivô puro): as disciplinas da organização a que a medida
  se aplica; nenhuma = todas.
- `intervention_responsibles` (pivô puro): os profissionais, nomeados, que também
  a implementam — só quem acompanha hoje o aluno ou leciona (sem ser observador)
  uma turma em que ele está inscrito. Nunca nomes em texto.

**Adaptação curricular: o bloco opcional** (EE06, parte 1; 0.264.0,
`2027_02_05_000100_add_curricular_adaptation_to_interventions`, aditiva, sem escrever em linhas
existentes; a reversão recusa-se com dados). Quando a medida **é, ou inclui**, uma adaptação curricular
não significativa (artigo 9.º, n.º 2, alínea b)) ou significativa (artigo 10.º, n.º 4, alínea b)) — os
mesmos códigos nas redações de 2018 e de 2027 —, pelo tipo ou por uma medida legal associada, numa medida
da turma ou do acompanhamento, há quatro elementos curtos, independentes e todos opcionais:

| Elemento | Onde vive |
|---|---|
| O que se adapta | `interventions.curricular_changes` (até 1000, cifrado) |
| O que se espera do aluno | `interventions.curricular_expectations` (idem) |
| Estratégias e recursos | **Reutilizado:** a estratégia que a medida já tinha (`strategy_label`). O bloco mostra-a e o formulário leva até ao campo; não há segunda cópia |
| Como se avalia | `interventions.curricular_assessment` (idem): critérios, tipo de tarefa, cotação |

São colunas da medida, e não uma tabela 1:1, porque o conteúdo é dela, uma só vez, e tem de a seguir sem
código próprio: continuar num acompanhamento novo, a transição de ano, eliminar e recuperar levam-no por
construção. `CurricularAdaptationContent` é o **ponto único** de leitura (`for`, `assessmentFor`,
`appliesTo`). Nunca é uma pendência, não bloqueia nada e o bloco nasce recolhido. Uma medida que deixa de
ser uma adaptação curricular perde o bloco ao guardar — o formulário avisa antes —, para não ficar texto
guardado sem ninguém o ver.

**Quem lê** (`StudentReadingTable::CURRICULAR_ADAPTATION` e `CURRICULAR_ADAPTATION_OF_CLASS`): numa medida
do acompanhamento, quem acompanha hoje o aluno e, se ela se aplica à turma, quem a leciona (é o que lhe
serve para implementar e avaliar, D7) — nunca o motivo, a descrição nem as revisões. Numa medida da turma,
só quem a leciona; quem acompanha o aluno sem a lecionar continua a ler só a designação.

**Onde aparece:** na página da medida, na ficha do aluno acompanhado e em «Medidas e adaptações», e na
«Evolução do aluno», sempre em «Concretização para o aluno», à parte da designação legal; e na síntese do
acompanhamento (§10.17), citado como escrito, só para quem lê o pormenor da medida. **Nunca** no Mapa de
Medidas, na Pauta, no pacote de reunião, na impressão da «Evolução», na pesquisa, em emails ou títulos, nem
em contexto de IA (`AccompanimentAiExclusionTest`; a lista fechada dos ficheiros que o podem nomear está em
`CurricularAdaptationTest`). Os relatórios finalizados não mudam.

**O que a lei liga às adaptações significativas e não se codifica aqui:** até 31/12/2026 uma ACS exige o
programa educativo individual, integrado no RTP (artigo 24.º); a partir de 2027, o plano de
desenvolvimento individual, com a transição pós-escolar (artigos 21.º, 22.º e 25.º). São documentos do
processo, com aprovações e prazos próprios: o bloco não os substitui, não os produz e não verifica se
existem (D13).

Tudo o resto reutiliza-se: fundamento (`motive_*`, descrição), objetivo,
estratégia, vigência (`started_on`, `expected_end_on`), data de revisão
(`review_on`), enquadramento legal pela data de início
(`LegalFrameworkResolver::for(organização, started_on)`, estampado em
`legal_framework_code` — uma medida de dezembro de 2026 fica na redação de 2018,
uma de janeiro de 2027 na de 2027) e as revisões (`intervention_reviews`, D11).
`available_for_reports` é sempre falso: nada disto alimenta relatórios.

**Quem** (`StudentPolicy::manageMeasures`, `StudentMeasureAccess`; 404 a todos os
outros, nunca 403):

| | Quem acompanha hoje o aluno | Professores das turmas do aluno (observadores incluídos) | Responsável sem acompanhamento, membro sem relação, outra organização |
|---|---|---|---|
| Criar, editar, rever, estado, eliminar (medida viva) | Sim | Não (mantêm as suas medidas da turma) | Não |
| Designação, nível, estado, datas, estratégia, contexto, disciplinas, responsáveis, adaptações, «em aula» | Sim | Sim, se a medida se aplica à turma (`ANCHORED_MEASURES`) | Não |
| Motivo, descrição, objetivo, frequência, indicador, revisões | Sim (`ANCHORED_MEASURE_DETAIL`) | Não | Não |
| História de acompanhamentos terminados | Sim, só leitura (`ANCHORED_MEASURE_HISTORY`) | Não | Não |

Uma medida **aplica-se a uma turma** (`StudentAnchoredMeasures`) quando é **viva**
(o acompanhamento a que está ancorada está em vigor), **ativa** («Planeada» ou «Em
curso», vigência por terminar), o aluno tem inscrição **ativa** na turma e a medida
não restringe disciplinas, ou nomeia a da turma, ou nomeia como responsável quem lê.

**Onde se regista** ([contributo 2](educacao-especial-contributos-docentes.md), dificuldade 4). O
formulário é um só — a página `/acompanhamento/alunos/{aluno}/medidas` — e chega-se a ele por dois
lados: pela ficha do aluno e, desde o contributo 2, pelo separador «Medidas e adaptações», com a ação
**«Registar medida»**. O separador recebe `students`, os alunos que o utilizador acompanha **hoje**
(os mesmos a quem `StudentPolicy::manageMeasures` abre o formulário); com um só, a ação vai direta, com
vários escolhe-se o aluno. A ligação leva `?voltar=medidas` — um valor fixo, nunca um endereço —, que
faz a ligação «Voltar» e o redirecionamento depois de registar apontarem ao separador, onde a medida
nova já aparece no grupo do aluno. Não há rota nem permissão novas: a lista serve para escolher, nunca
para autorizar, e quem não acompanha o aluno recebe 404 no formulário e no registo, venha de onde vier.

**Onde se lê.** Quem acompanha: «Medidas e adaptações» e a ficha do aluno (com as
medidas da turma, como antes, e o mapa de adaptações à avaliação de todas as
origens, `AssessmentAdaptations::forStudent`), e a página própria
`/acompanhamento/alunos/{aluno}/medidas` — o mesmo formulário de `interventions/Show`
em modo «acompanhamento». As medidas a rever entram na visão geral com ligação
direta à medida. Os professores da turma: grupo só leitura «Medidas do
acompanhamento do aluno» nas «Estratégias e Medidas» e no Mapa de Medidas (só no
ecrã; o PDF e a impressão levam só as da turma), o mapa de adaptações à avaliação
da turma, o aviso das adaptações nos elementos (`AssessmentAdaptations`, fonte
única) e a «consulta rápida» na «Evolução do aluno». **Uma medida, muitos
leitores**: nunca se copia para a turma.


**Consultar o referencial, sem aluno (0.299.0).** `/medidas-e-adaptacoes`
(`MeasuresReferenceController`, `measures-reference.index`) é uma página de
consulta das medidas universais, seletivas e adicionais e das adaptações ao
processo de avaliação, com o artigo e a alínea e a descrição de cada uma, pela
redação em vigor hoje para a jurisdição da organização (`LegalFrameworkResolver`;
se já se conhece a seguinte, di-lo). Não tem catálogo próprio: serve
`supportMeasureLevels()` e `evaluationAdaptations()` do referencial, as mesmas
listas dos formulários de medidas. É só de leitura (só GET), não leva `{student}`
nem `{class}`, não regista nada e não oferece ligações para criar medidas. Vive
**fora** de `module:accompaniment` e atrás de `module:interventions`, que está em
todos os planos: um professor do Plano Base lê-a sem o acesso ao acompanhamento.
A «Visão geral» de EE/Inclusão e o topo das «Estratégias e Medidas» têm o acesso
rápido; o segundo é o que vê quem não tem a área (o menu esconde-lhe EE/Inclusão).
Cada referencial indica as suas páginas oficiais (`officialSources()`, Diário da
República), que a consulta mostra como ligações. O catálogo das duas redações foi
conferido com o texto oficial a 2026-12-17.
**Fim do acompanhamento e continuidade (D8).** Terminado o acompanhamento, as suas
medidas ficam como história, com a autoria. Quem acompanhar depois o mesmo aluno
lê-as e pode, por um gesto expresso, «Continuar esta medida»: a **mesma** medida
volta a ancorar-se no acompanhamento vigente de quem a continua (autoria, datas,
enquadramento e revisões ficam; o acompanhamento anterior fica na auditoria,
`intervention.continued`). Nunca há renovação automática; uma medida concluída ou
suspensa não se continua.

**Privacidade.** Auditoria com ids e decisões, resumo fixo, nunca texto nem nome
(`InterventionAuditProperties`). Nada em emails, notificações, pesquisa, títulos de
página nem IA (`AccompanimentAiExclusionTest`). Exportação pessoal, restauro e
encerramento: [backup-schema.md](backup-schema.md) (v35); no encerramento de uma
conta pessoal os textos das medidas e as notas das revisões apagam-se (ficam
códigos, datas, enquadramento e decisões).

### 10.15 Objetivos individuais (E13, EE10 e EE11)

Primeira versão funcional dos **objetivos individuais** (contributo 1 de docentes, decisão 3).
Um objetivo é de **um aluno**, na organização, e nasce ancorado no acompanhamento **vigente**
de quem o cria — com a autoria preservada para sempre. Não há segunda biblioteca nem pontuações; a
leitura ao longo do tempo está em «Ao longo do tempo», abaixo.

| Tabela / coluna | Notas |
|---|---|
| `student_goals` | `organization_id`, `student_id`, `accompaniment_id` (a âncora) e `created_by` — todas `restrict`. `area` (lista fechada `GoalArea`: comunicação, linguagem, leitura, escrita, matemática, autonomia, organização, métodos de trabalho, competências sociais, autorregulação, participação, competências funcionais, transição, outra). `description`, `initial_situation`, `expected_outcome`, `strategies`, `monitoring_criteria` são **cifrados** (`encrypted`); só a descrição é obrigatória (na aplicação; a coluna aceita `NULL` porque o encerramento de uma conta pessoal a elimina). `starts_on`, `due_on` (`CHECK due_on >= starts_on` em MySQL). Indicador: `indicator_type` (`GoalIndicatorType`: narrativa, escala qualitativa, frequência, percentagem, duração, nível de autonomia), `indicator_unit` (só frequência), `indicator_target` (`DECIMAL(8,2)`, só nos numéricos). Estado: `status` (`GoalStatus`: em curso, alcançado, parcialmente alcançado, não alcançado, suspenso, revisto/substituído), `status_changed_on`, `status_changed_by`. `share_with_class_teachers` (por objetivo, desligado por omissão). |
| `student_goal_responsibles` | Os responsáveis: **utilizadores**, nunca nomes em texto livre. Só profissionais que acompanham hoje o aluno (ou que já eram responsáveis do objetivo); por omissão, quem cria. Objetivo `cascade`, utilizador `restrict`. |
| `student_goal_observations` | Observação **datada** (`observed_on`, nunca no futuro). Três leituras **separadas**: o valor do indicador (`value` `DECIMAL(8,2)` só nos numéricos e dentro dos limites do tipo; `scale_level` só na escala qualitativa: ainda não iniciado, emergente, em desenvolvimento, consolidado), a **autonomia / necessidade de apoio** (`autonomy_level`: sem apoio, apoio pontual, apoio frequente, apoio total) e a **apreciação do desempenho** (`performance`: abaixo, dentro, acima do esperado). `note` cifrada (evidência descrita, sem ficheiros). `timetable_activity_session_id` opcional (`restrict`) prepara o registo a partir do Diário; o formulário do diário não muda neste incremento. Uma observação vazia é recusada; nenhuma substitui outra; só o autor a anula. |
| `student_goal_reviews` | Revisão datada: `decision` (manter, reformular, concluir, suspender) e `grounds` cifrado. |

**Nada é automático.** Uma observação, um prazo passado ou um valor acima do alvo **nunca** mudam o
estado; uma revisão — mesmo «concluir» — regista a decisão e o fundamento e **não** muda o estado.
Mudar o estado é um pedido próprio (`PUT …/estado`), com a sua data. Não há pontuação global, médias
entre objetivos, nem ordenação por desempenho. O tipo de indicador não muda depois de haver valores
registados (reformula-se com um objetivo novo).

**Quem lê e escreve** (D6, D7, D8) — `StudentGoalPolicy` decide o acesso (404 a quem não acompanha hoje
o aluno), `StudentGoalReader` o que se lê, declarado nas linhas `GOALS_*` de `StudentReadingTable`, um
teste por tipo:

| Informação | Quem acompanha o aluno hoje | Professor/observador da turma | Responsável que não acompanha |
|---|---|---|---|
| Objetivo **ativo** (âncora em vigor), por inteiro, de qualquer autor — um só registo, lido e escrito por todos os que acompanham | Lê e escreve | Não | Não (404) |
| Objetivo ativo **marcado «partilhar»**: descrição, área, prazo, estado e estratégias | Lê | Lê (bloco «Acompanhamento» da «Evolução do aluno», recolhido) | Não |
| Situação inicial, resultado pretendido, critérios, indicador, observações (valores, níveis, notas), revisões (decisões, fundamentos) | Lê | **Nunca**, mesmo partilhado | Não |
| Objetivo que é **história** (a âncora terminou): existência, área, período, estado, autor e o partilhado | Lê (só consulta) | Não | Não |
| O resto de um objetivo-história | Só o autor, se voltar a acompanhar o aluno (só consulta) | Não | Não |

Terminar um acompanhamento retira, no pedido seguinte, toda a leitura de quem o tinha (sem outro
vigente) e torna os objetivos ancorados nele história. A partilha é a regra mais simples coerente com
D7: **um** interruptor por objetivo, que abre a descrição, a área, o prazo, o estado e as estratégias
— e nada das observações nem das revisões.

**Ao longo do tempo** (EE11; 0.270.0; `GoalTimeline`, `goalTimeline.ts`; sem esquema novo). Na página do
objetivo, a quem o lê por inteiro e a partir de **três observações** mostradas: uma linha por observação, da mais
antiga para a mais recente, com as três leituras em colunas; uma leitura não registada diz-se como tal. Nos
indicadores **numéricos** há também um gráfico: pontos nas datas reais, o alvo a tracejado e o eixo a começar em
zero. Os pontos **nunca se unem** e nada se calcula — nem média, nem tendência, nem progresso; um intervalo sem
observações fica vazio, porque não se sabe se o valor se manteve. A tabela diz o mesmo que o gráfico.

- **Objetivo continuado** (§10.19): a vista junta o objetivo **imediatamente anterior**, separado pela data de início
  do novo. Só chega a quem já lia **os dois** por inteiro (`StudentGoalReader::previousInTime`, pelas regras
  `GOALS_ACTIVE` e `GOALS_HISTORY_DETAIL`); de outro autor não chega, mesmo partilhado, e nada o assinala além da
  ligação que já existia. Sem notas nem autores: leem-se na página desse objetivo. Partilham o gráfico só se tiverem
  o mesmo tipo de indicador **e** a mesma unidade; cada alvo vale só no tempo do seu objetivo.
- **Ficha do aluno:** os objetivos ativos agrupam-se por área, por ordem alfabética («Outra» e os sem área no fim), cada
  um com a **última** observação. Nenhuma área tem contagem nem pontuação.
- **Fora daqui:** não se cruza com medidas nem com classificações, não compara alunos e não tem ecrã próprio. Quem só
  leciona a turma não recebe observações, mesmo de um objetivo partilhado.

**Medidas que suportam um objetivo** (EE06, parte 1; 0.264.0; `intervention_student_goals`, pivô puro;
`MeasureGoalLinks`). Uma medida do acompanhamento pode indicar os objetivos do seu aluno que serve; uma
medida da turma, os dos alunos que **nomeia** (aluno ou grupo — nunca uma medida para toda a turma). É
opcional e escolhe-se no formulário da medida; a página do objetivo mostra as medidas que o suportam
(designação, estado, e ligação só a quem as pode abrir). Distingue-se do que já existia: as sessões do
Diário ligam-se a medidas (§10.12) e a objetivos **trabalhados** (§10.16), que são factos de um dia; esta
ligação diz para que serve a medida. **A ligação não abre nada** (`MEASURE_GOALS`): quem acompanha hoje o
aluno lê os objetivos que já lia; quem só leciona a turma liga e lê apenas os ativos **partilhados** com
ela. Um objetivo ligado que quem edita não pode ler não se mostra, não se conta e **não se desliga**;
quando a medida deixa de nomear o aluno, a ligação sai. Numa medida de grupo, a página de um aluno nunca
mostra o objetivo de um colega. Continuar um objetivo (§10.19) leva as ligações às medidas ainda abertas;
o original conserva as suas. Auditoria: quantas ligações mudaram, nunca quais nem o texto.

**Biblioteca.** Ao criar, sugerem-se textos da biblioteca pedagógica existente (`ReportLibraryEntry`):
as entradas `KIND_OBJECTIVE` e o `objective` das estratégias, no âmbito da biblioteca (comuns do
sistema e da organização corrente — nunca de outra), filtradas por área (as dificuldades a que as
estratégias respondem, ou as etiquetas de uma entrada de objetivo) e por texto (`GoalSuggestions`).
Escolher **copia** o texto para a descrição; nunca há ligação.

**Interface.** Separador «Objetivos e progresso» na área — «Objetivos» até à 0.307.0 — (lista dos objetivos ativos dos alunos que acompanho, com
filtros por aluno e estado, sem contagens), secção «Objetivos» na ficha do aluno acompanhado (observação
em **dois toques**: um nível e «Registar»; nota e outro dia em «Mais»), página do objetivo (observações
ao longo do tempo, revisões, estado) e formulário **progressivo** (a descrição primeiro; «Mais
detalhes» abre o resto). Títulos de página genéricos. Na «Visão geral», «Prazos» inclui os objetivos em
curso com o prazo nos próximos 30 dias ou já passado (uma consulta, constante no número de alunos).

**Portabilidade e fim de vida.** Esquema de backup **v36** (`student_goals`, ver
[backup-schema.md](backup-schema.md)): só os objetivos do exportador, com as suas observações e revisões;
restauro só numa conta pessoal, na mesma conta; numa instituição não se restauram. No encerramento de uma
**conta pessoal** os textos eliminam-se e fica o esqueleto (área, datas, estado, níveis); numa
**instituição** ficam como estão, com a autoria.

**Auditoria** sem texto: `student_goal.created`, `.updated` (só os nomes dos campos), `.status_changed`
(códigos de/para), `.reviewed` (código da decisão), `.observation_added` / `.observation_removed`
(contagens). Nada dos objetivos entra na pesquisa global, emails, notificações, títulos de página ou
qualquer `AiContext` (o teste de exclusão da IA cobre as novas tabelas).

### 10.16 Diário com etiquetas, sumário gerado e apreciações (E13, contributo 1, decisão 4)

O registo de uma sessão de apoio ganha **etiquetas** (atividades e estratégias frequentes), um **sumário
gerado das seleções, sem IA**, uma **apreciação qualitativa por aluno** e os **objetivos trabalhados** — no
**mesmo** formulário do Diário (o mesmo do Horário e de Aulas e Sumários, `SupportSessionForm`), pelo mesmo
pedido (`SaveActivitySession`). Não há segundo mecanismo de sumários, e nada disto é obrigatório.

| Tabela / coluna | Notas |
|---|---|
| `diary_tags` | A biblioteca. **Do sistema** (`organization_id` e `user_id` `NULL`, `code` estável e único; só leitura, global) ou **pessoal** (`organization_id` e `user_id` preenchidos; **privada** do dono). `label` (80, obrigatório na aplicação; `NULL` só depois do encerramento de uma conta pessoal), `area` (a lista `GoalArea` dos objetivos — por área e necessidade, **nunca por diagnóstico**), `default_sentence` (300, opcional), `sort_order`, `archived_at` (arquivar nunca apaga). `CHECK` em MySQL: dono coerente e área da lista. O conjunto do sistema — exatamente os quinze exemplos aprovados, sem frases inventadas — entra pela migração, em todos os ambientes. |
| `diary_tag_preferences` | Favorita / escondida, por pessoa e organização (`organization_id`, `user_id`, `diary_tag_id`, único). Também nas do sistema, que não se editam. Configuração pessoal. |
| `timetable_activity_session_tags` | As etiquetas de uma sessão, pela ordem da escolha (o `id` da ligação). Sessão `cascade` (uma sessão sem alunos ainda se apaga com a conta), etiqueta `restrict`. Uma sessão só com etiquetas conta como «com registos» (`withRecords`), por uma subconsulta à tabela de ligação — sem o âmbito das etiquetas, porque corre também sem organização resolvida. |
| `timetable_activity_session_goals` | Os objetivos **trabalhados** na sessão; o aluno é o do objetivo. Sessão `cascade`, objetivo `restrict`. |
| `timetable_activity_session_participants.appraisal` | A apreciação da sessão para esse aluno, opcional, lista fechada (`SessionAppraisal`): com dificuldade, com algum apoio, conforme esperado, acima do esperado. `CHECK` em MySQL. Um aluno ausente não tem apreciação. |

**Reutilizar a biblioteca pedagógica?** Não. `ReportLibraryEntry` é por **organização** (numa instituição,
partilhada por todos os membros) e alimenta os relatórios; as etiquetas pessoais são **privadas** de cada
pessoa e têm favoritas e escondidas **por pessoa**. Seria preciso um filtro por autor que contrariasse o âmbito
dessa tabela, uma tabela de preferências à mesma, e um tipo novo que as consultas e os ecrãs da biblioteca
teriam de excluir. Uma tabela pequena e própria é mais simples e não muda nada do que existe. As etiquetas são
o primeiro passo do banco de recursos e estratégias (EE17), que poderá reunir as duas.

**O pedido.** Além do que já existia: `tags[]` (ulids; `null`/ausente = não mexer) e, por aluno em
`participants[]`, `appraisal`, `goals[]` (objetivos trabalhados; ausente = não mexer) e `record_goals[]`.
Uma etiqueta que não é do sistema nem do autor, desconhecida, ou arquivada e ainda não ligada à sessão
responde «A etiqueta indicada não existe.»; um objetivo que o autor não pode ler para esse aluno, «O objetivo
indicado não existe para este aluno.». Só se escolhem objetivos **ativos** de alunos que o autor **acompanha
hoje** (`StudentGoalReader::workableInSessions`, a regra de `StudentGoalPolicy`); uma ligação a um objetivo que
entretanto passou a história **fica** (nunca se apaga por omissão). Pelas rotas das «outras atividades»
(módulo das aulas) estes campos são `prohibited`. **«Realizada — todos presentes» não muda**: um pedido,
nenhum campo.

**Sumário gerado, sem IA.** «Gerar sumário a partir das etiquetas» compõe, **no navegador**
(`composeSessionSummary`), um texto determinístico pela ordem da escolha: as frases das etiquetas que as têm;
as restantes numa só frase («Atividades e estratégias: A; B.»); os objetivos trabalhados numa linha própria
(«Objetivos trabalhados: X; Y.»). Só entram textos que alguém escreveu — as etiquetas do sistema não têm frase.
O texto vai para o campo do sumário que já existia, para o professor editar; **nunca** substitui o que ele
escreveu sem perguntar (substituir, acrescentar no fim, ou cancelar). O servidor nunca gera nem toca no
sumário por causa das etiquetas.

**Etiqueta privada, conteúdo intacto.** O sumário composto com uma etiqueta pessoal é **texto do professor**:
fica como está quando a etiqueta muda de nome, é arquivada ou sai da sessão; viaja inteiro na cópia de segurança
e volta inteiro no restauro, também quando a etiqueta não se restaura (assinada por outra conta). O
que é privado é a **etiqueta** — o nome só aparece ao dono; a síntese (§10.17) lê da sessão a observação e os
próximos passos como sempre e só **conta** as etiquetas pessoais
(`PersonalTagsKeepPedagogicalContentTest`).

**Apreciação → observação do objetivo.** Para um objetivo trabalhado, com a apreciação escolhida e a sessão
realizada (com o aluno presente e a data não futura), um toque («Registar no objetivo») cria **uma**
`StudentGoalObservation` pela ação de sempre (`RecordGoalObservation`), com a **data da sessão** e a ligação
`timetable_activity_session_id`, escrevendo **uma só** das leituras separadas: «Com dificuldade» → desempenho
abaixo do esperado; «Com algum apoio» → autonomia, apoio pontual; «Conforme esperado» → dentro do esperado;
«Acima do esperado» → acima do esperado. Nunca automático, nunca em todos os objetivos; repetir o pedido não
duplica (uma observação por objetivo, sessão e autor); anula-se na página do objetivo, como as outras.

**Quem lê o quê** — linhas `DIARY_*` de `StudentReadingTable`, um teste por tipo:

| Informação | Autor | Quem acompanha o aluno hoje | Professor da turma | Responsável que não acompanha |
|---|---|---|---|---|
| Etiquetas da sessão (como o sumário) | Lê | Não | Não | Não |
| Apreciação da sessão sobre o aluno | Lê | Lê (na fatia do aluno, de qualquer autor) | **Não** — nem com a observação partilhada | Não |
| Objetivos do aluno trabalhados na sessão | Lê | Lê (a descrição segundo as regras `GOALS_*`) | Não (lê só o objetivo partilhado, nunca as sessões) | Não |
| Etiquetas pessoais | Só o dono (404 aos outros); numa síntese de avaliação só contadas, nunca pelo nome (§10.17) | — | — | — |
| Etiquetas do sistema | Todos (só leitura) | Todos | Todos | Todos |

**Interface.** No formulário: as etiquetas à vista (favoritas e usadas recentemente primeiro, pesquisa sem
acentos, «+ nova etiqueta» sem sair do registo); por aluno, recolhido em «Apreciação e objetivos», a escala
(quatro botões de 44 px), os objetivos (os da área das etiquetas escolhidas marcados «sugerido», nunca
pré-escolhidos) e o registo no objetivo; a nota individual passa a chamar-se «comentário». Uma sessão
habitual — três etiquetas, o sumário gerado e uma apreciação — custa **sete toques e um pedido** (teste de
Vitest). Página «Etiquetas» (`/acompanhamento/etiquetas`, a partir do Diário): criar, editar, arquivar,
reativar, favorita, esconder. A biblioteca vai na página (`diaryTags` no Diário e na Visão geral;
`supportDiaryTags` no Horário e em Aulas e Sumários, nas mesmas condições de `supportReasons`); a lista do
Diário custa as mesmas consultas, haja as etiquetas, objetivos e apreciações que houver.

**Portabilidade e fim de vida.** Esquema de backup **v37** ([backup-schema.md](backup-schema.md)): etiquetas
pessoais e marcas, etiquetas das sessões (as do sistema pelo código), apreciações e objetivos trabalhados;
restauro só numa conta pessoal, na mesma conta; numa instituição as etiquetas pessoais não se restauram. No
encerramento de uma **conta pessoal** as etiquetas pessoais perdem o texto (nome e frase) e ficam arquivadas, as
apreciações saem com os outros textos das sessões, as ligações ficam (esqueleto); as favoritas e escondidas
saem em todas as organizações. Numa **instituição** ficam como estão.

**Sem fugas laterais.** Nada disto entra em emails, notificações, pesquisa global, títulos de página nem em
qualquer `AiContext` (o teste de exclusão da IA cobre as novas tabelas). Auditoria sem texto:
`diary_tag.created|updated|archived|restored` (`updated` só com os nomes dos campos) e, nas sessões, as
contagens `tags`, `appraisals`, `worked_goals`, `goal_observations`.

### 10.17 Sínteses de avaliação (E13, contributo 1, decisão 1)

Uma síntese de avaliação de **um aluno acompanhado, num intervalo de datas**, preparada a partir dos registos
— sessões e presenças, atividades, objetivos e observações, apreciações, medidas e revisões —, editável e
validada pelo profissional. **Sem IA.** Compõe, não conclui: não inventa observações, não tira conclusões que os
registos não sustentem e não confunde frequência das intervenções com eficácia das medidas.

**É um relatório do motor existente** ([ADR-0005](adr/0005-reports-are-documents-not-downloads.md);
[reports-class-documents.md](reports-class-documents.md), «Sínteses de avaliação»), não um segundo motor:
`reports.type = accompaniment_synthesis` (`ReportType::AccompanimentSynthesis`), com o rascunho em
`report_sections` (texto composto + texto do profissional + factos), a finalização que congela tudo em
`document` (com hash; imutável), a nova versão só por derivação (`based_on_report_id`), a autoria e os mesmos
renderizadores de PDF e Word.

**Esquema** (`2026_12_19_000100_anchor_reports_on_accompaniments`, aditiva): `reports.student_id` e
`reports.accompaniment_id`, nulos, chave `restrict`; a CHECK `reports_scope_matches_type_check` (só MySQL)
ganha o braço `accompaniment_synthesis` (aluno e acompanhamento obrigatórios, sem turma nem inscrição). Os
quatro tipos existentes não mudam. A reversão recusa-se com sínteses gravadas (rollback só de código).

**Âncora e intervalo.** O aluno e o acompanhamento **vigente** de quem a prepara. O intervalo é um atalho —
período letivo em curso, últimos 30 dias, ano letivo (do início até hoje) — ou duas datas; conta-se no **dia da
organização** (o seu fuso) e termina, no máximo, hoje (`SynthesisIntervals`). Datas inclusivas. O título é
«Síntese de avaliação · dd/mm/aaaa a dd/mm/aaaa» — sem o nome do aluno, porque vai para a lista e para o nome do
ficheiro.

**O que se junta** (`AccompanimentSynthesisSource`) — só o que **o autor** pode ler, linha a linha da tabela
de leitura (§12.4, `StudentReadingTable`), num número constante de consultas:

| Factos | De onde, e com que regra |
|---|---|
| Sessões previstas | Ocorrências dos apoios do aluno (de qualquer profissional, `SUPPORTS_PLANNED`) em **dias letivos** do calendário (a regra do Diário), enquanto o aluno é participante |
| Sessões registadas | As do aluno, de qualquer autor (`SUPPORT_STUDENT_SLICE`): estado (realizada, parcial, não realizada, por realizar), presença, apreciação; o motivo de uma não realizada só nas do próprio (as outras contam-se) |
| Atividades | As etiquetas do diário só das sessões **do próprio** (`DIARY_SESSION_TAGS`), com o número de sessões. As **do sistema** pelo nome; as **pessoais** só contadas (as sessões do próprio com alguma etiqueta pessoal), nunca pelo nome |
| Objetivos | Os ativos por inteiro (de qualquer autor); a história do próprio por inteiro; a de outro autor só com o partilhado, sem observações nem revisões (`GOALS_*`). Sessões em que foi trabalhado (`DIARY_WORKED_GOALS`), observações e revisões do intervalo |
| Observações | As observações individuais sobre o aluno (a fatia, de qualquer autor). **Nunca o sumário** da sessão (fala do grupo) |
| Próximos passos | Os do próprio e os que outro autor **partilhou** (`SUPPORT_SHARED_NOTES`) |
| Medidas | As ancoradas no aluno (vivas e história, `ANCHORED_MEASURE_DETAIL/_HISTORY`) com pormenor e revisões; as da turma que lhe chegam (`MeasuresReachingEnrollment`) por inteiro só se o autor leciona a turma (`MEASURE_DETAIL`), senão só as **ativas**, com designação, estado e datas (`ACTIVE_MEASURES`). As da turma respeitam `available_for_reports` — as excluídas contam-se, nunca se listam |
| Estratégias | As das medidas e dos objetivos que o autor pode ler |

**Como se compõe** (`Sections/Synthesis/*`, funções puras dos factos, números em algarismos e datas
dd/mm/aaaa). Sete secções, **nenhuma reescrevível pela IA** (`SectionCatalogue::NOT_REWRITABLE`):
«Identificação e âmbito», «Intervenção realizada», «Atividades», «Objetivos e evolução observada», «Medidas,
implementação e decisões», «Observações», «Próximos passos». Cada secção leva os **factos** (tabelas, as mesmas
no ecrã, no PDF e no Word) e um texto editável. Regras:

- Só contagens, datas, valores e o texto registado (citado entre «»). Nenhum adjetivo de apreciação.
- **Etiquetas pessoais: só o dono.** A síntese lê-a quem acompanha o aluno; por isso uma etiqueta pessoal
  nunca entra pelo nome — nem no texto, nem nas tabelas, nem no PDF ou no Word — e conta-se: «N registos com
  etiquetas pessoais». As etiquetas do sistema entram pelo nome.
- Uma frase que termina num texto citado com a sua pontuação final («.», «!», «?», «…») não leva outro ponto.
- «N sessões realizadas» nunca se torna «a medida foi eficaz»: a secção das medidas não fala de sessões.
- Num objetivo, a **primeira e a última** observação do intervalo lado a lado, com os valores e níveis tal como
  foram registados — nunca chamadas progresso.
- **Cada medida em três blocos, sempre separados e pela mesma ordem** (0.269.0, EE21; `MeasureBlocks`):
  «Previsto» (vigência, o que se adapta, o que se espera, como se avalia, estratégia; omite-se o que não foi
  escrito), «Registado sobre a aplicação» (a implementação das revisões e as exceções, com elemento e data) e
  «Apreciação da eficácia» (apreciação, adequação, decisão e fundamento). Sem registo: «Sem informação registada
  sobre a aplicação.» e «Não avaliada.». Nenhum bloco se deduz de outro: não há percentagens de aplicação nem
  resultados de elementos junto da apreciação. Se o autor não leciona uma turma do aluno, uma adaptação leva uma
  frase neutra a dizer que esse registo é de quem a leciona — a mesma, haja ou não exceções.
- **Escolher as medidas e os objetivos** (0.269.0, EE21-4): ao preparar, por omissão entram todos; a escolha guarda-se
  em `options.selection` (ulids), mantém-se ao atualizar e numa nova versão, e o documento diz que é parcial. Não há
  tipos de documento «por medida» nem «por objetivo». Um rascunho restaurado de um backup não traz a escolha: o texto
  fica como estava, e atualizar os factos volta a ler tudo.
- Revisões das medidas como registadas: implementação, apreciação (na linguagem de observação), adequação,
  decisão e fundamento; sem apreciação, **«Não avaliada»**.
- «Próximos passos» parte dos **últimos** próximos passos registados no intervalo; sem registo, fica vazia.
- Sem factos, nada se conclui: uma secção sem registos não tem texto (só «Não há sessões registadas com o aluno
  no intervalo.» na intervenção).

Exemplo («Intervenção realizada»): *«Pelo horário dos apoios de todos os profissionais, e não só dos de quem
preparou esta síntese, estavam previstas 10 sessões com o aluno, em dias letivos do intervalo. Foram registadas 6 sessões: 3 realizadas, 1 parcialmente realizada e 2 não realizadas
(motivos: Docente ausente — 1). […] Nas 4 sessões realizadas, total ou parcialmente, o aluno esteve presente
em 2, com presença parcial em 1 e ausente em 1.»*

**Quem** (`ReportPolicy`, lida no pedido, sem cache):

| Quem | O que pode |
|---|---|
| Quem **acompanha hoje** o aluno (o autor e os outros profissionais) | Abrir, exportar e derivar todas as sínteses do aluno — **exceto o rascunho de outro autor cuja âncora terminou** (continuidade, §10.19): enquanto a âncora vigora, lê-o quem acompanha com o autor; depois, só o autor |
| O **autor**, enquanto o acompanhamento em que preparou o rascunho (a âncora) estiver em vigor | Editar, regenerar, repor, finalizar e eliminar o rascunho |
| O **autor cujo acompanhamento terminou**, enquanto a história dos acompanhamentos do aluno lhe for visível (`StudentAccess::mayReadAccompanimentHistory`, adenda C1 — hoje, enquanto leciona uma turma do aluno) | Abrir as **suas** sínteses, só para ler; exportar as **finalizadas**; eliminar os **seus rascunhos**. Nunca editar, finalizar nem derivar (uma nova versão precisa de um acompanhamento vigente que a ancore). Encontra-as em «Alunos acompanhados → Terminados», na linha do acompanhamento em que as preparou, e na história da «Evolução do aluno» (`AccompanimentNotice::previous`) — só as do próprio, e só enquanto as pode abrir. A ficha do aluno acompanhado continua fechada; eliminar um rascunho volta à lista dos terminados |
| Antigos profissionais que **não são autores**, ou sem essa história; professores das turmas; responsável da organização; outra organização | Nada: 404 |

Um rascunho cuja âncora terminou fica **só de leitura**, também para o autor que continua a acompanhar o aluno
noutro acompanhamento: a página diz porquê, e uma síntese nova ancora-se no acompanhamento em vigor. **O autor
pode eliminar esse rascunho**, enquanto o puder abrir: um rascunho não é um documento assinado, ninguém mais o
pode concluir, e apagá-lo é guardar menos dados sobre o aluno. Uma finalizada nunca se elimina. A história —
as **finalizadas** — fica para quem acompanha depois, com a autoria original (D8); um rascunho nunca passa (§10.19); numa conta pessoal o titular leva as finalizadas na
exportação pessoal. Os professores das turmas e o responsável da organização podem receber o documento pelos
meios do próprio profissional; a aplicação não o partilha. As rotas `reports/{report}` nunca resolvem uma
síntese (`Report::resolveRouteBindingQuery`): nem a lista, nem os modelos, nem «Aperfeiçoar redação» de
Relatórios lhe chegam.

**Armazenamento: cifrado em repouso.** Uma síntese copia textos que no acompanhamento só existem cifrados —
objetivos, observações, próximos passos, a identificação do aluno —; por isso o seu conteúdo também se guarda
cifrado (`App\Casts\ProtectedReportContent`, `App\Support\Reporting\SealedReportContent`), com o prefixo
`lapis-enc:v1:` do sumário protegido:

| Coluna | Numa síntese |
|---|---|
| `report_sections.body`, `.generated_body` | Texto cifrado |
| `report_sections.data` (as tabelas de factos) | Coluna JSON: guarda **uma string JSON** com o JSON cifrado — continua a ser JSON válido em MySQL |
| `reports.document` (o documento congelado) | Idem |
| `reports.title`, `.scope_label`, `.options`, datas, estado | Em claro: é o envelope, sem o nome do aluno nem texto dos registos |

As sínteses foram as primeiras; desde a **cifra dos relatórios** (§10.21) o mesmo vale para todos os
relatórios — também os de turma, com os contributos do professor (`reports.teacher_input`). O **hash**
do documento finalizado calcula-se sobre o documento **em claro** (`Report::hashFor`), não sobre a cifra (que tem
um vetor aleatório): continua a provar o conteúdo e a verificar-se em `isIntact()`. Ler pelo modelo devolve sempre
o texto em claro — ecrã, PDF, Word e exportação pessoal.

**Portabilidade e fim de vida.** Esquema de backup **v38** ([backup-schema.md](backup-schema.md)): as
**finalizadas** do exportador, com o documento congelado e o hash; desde a **v40**, também os **rascunhos do
próprio exportador** (ancorados nos seus acompanhamentos, com as secções), que se restauram como rascunhos —
nunca finalizados — e não se duplicam num segundo restauro. No ficheiro o documento e as secções vão **em claro**, como os outros textos cifrados do acompanhamento (os
objetivos, as observações); o restauro volta a cifrá-lo. Restauro só numa conta pessoal, na mesma conta, copiado
tal como está; numa instituição não se restauram; um documento alterado no ficheiro recusa-se. No encerramento de
uma **conta pessoal** perdem o texto (secções dos rascunhos; nas finalizadas o documento passa a um esqueleto,
também cifrado, com o hash recalculado); numa
**instituição** ficam como estão. Auditoria sem nomes: `report.created`, `report.finalized`, `report.derived`
(títulos sem o nome do aluno), `accompaniment.synthesis.exported` (formato e estado) e
`accompaniment.synthesis.deleted`.

### 10.18 Ficha individual e horário do aluno (E13, contributo 1, decisão 5)

Duas vistas **só de leitura** para quem acompanha hoje o aluno: a **ficha individual**, no topo da página do
aluno (`/acompanhamento/alunos/{aluno}`), e o **horário do aluno** (`/acompanhamento/alunos/{aluno}/horario`).
**Sem esquema novo**: nenhuma tabela, coluna ou migração; tudo se lê do que já existe, pelas regras de sempre.

**Quem.** A mesma porta da ficha (`StudentPolicy::viewAccompanied`): só quem tem hoje um acompanhamento vigente
do aluno. Os professores e observadores das turmas, o responsável da organização, quem já o acompanhou e outra
organização recebem **404**; terminar o acompanhamento corta as duas vistas no pedido seguinte. As duas rotas
estão em `AccompanimentRoutesAreClassifiedTest` e na matriz `AccompanimentRouteMatrixTest`. Abrir o horário
regista o mesmo `accompaniment.student_opened` da ficha (um por utilizador, aluno e dia).

**A ficha** (`AccompaniedStudentProfile` + `StudentProfileCard.vue`) não é uma leitura nova: resume os blocos que
a página já recebia e acrescenta só o que faltava, cada parte pela sua linha de `StudentReadingTable`:

| Bloco | De onde | Regra |
|---|---|---|
| Identificação | `Student::identificationLabel()` e o pseudónimo | `IDENTIFICATION` |
| Ano e turmas | Inscrições **de hoje** (ativas, turma não arquivada): rótulo, disciplina e o `grade_level` das turmas («7.º ano») | `CLASSES` |
| Potencialidades e interesses | As secções `strengths` e `interests` **já existentes** da caracterização pedagógica, só das inscrições de hoje em turmas que **quem lê leciona** (observadores incluídos) e com o módulo das turmas legível. As outras secções nunca. Quem só acompanha lê uma frase a dizer de onde viriam | `CHARACTERISATION` (quem só acompanha: não) |
| Medidas e adaptações | Contagem das medidas ativas, as «adaptações necessárias em aula» e as adaptações à avaliação, com ligação à secção | `ACTIVE_MEASURES`, `ANCHORED_MEASURES`, `AssessmentAdaptations::forStudent` |
| Objetivos em curso | Até três, com a data e as leituras da última observação, tal como foram registadas | `GOALS_ACTIVE` |
| Apoios | Dia, hora, modalidade e profissional (`SupportStudentSlice::planned`) | `SUPPORTS_PLANNED` |
| Diário (últimos 30 dias, no dia da organização) | **Contagens** da fatia do aluno, de qualquer autor: sessões registadas por estado (realizada, parcialmente, não realizada) e, nas realizadas, por presença; data do último registo; as duas observações individuais mais recentes já presentes na página. Nunca o sumário. Uma consulta agregada | `SUPPORT_STUDENT_SLICE` |
| Horário desta semana | Número de aulas e apoios, sobreposições a rever e turmas sem horário legível, com ligação ao horário | ver abaixo |

Contagens são contagens: nada de médias, pontuações, comparações nem «progresso». O número de sessões não diz
nada da eficácia de uma medida.

**O horário** (`StudentWeekSchedule` + `StudentSchedule.vue`) é uma **semana com datas** (segunda a domingo;
`?semana=AAAA-MM-DD` escolhe a semana que contém a data, e uma data inválida dá a semana de hoje — o hoje da
organização, `Organization::today()`). Junta:

- **Aulas** — os tempos do horário (`recurring_lesson_slots`) das turmas do aluno que **quem lê leciona**
  (observadores incluídos), com o módulo das aulas legível. Linha nova `CLASS_TIMETABLE` da tabela de leitura:
  o horário de uma turma é da turma. **Alterado em §10.20:** quem acompanha hoje o aluno lê também os tempos
  (só dia, horas, disciplina e turma) das turmas **atuais** do aluno que não leciona; ficam de fora só as
  turmas em que o aluno já não está hoje, nomeadas (rótulo, disciplina, ano letivo — o que `CLASSES` já abre)
  com a frase de que o seu horário não está disponível ali. Um tempo conta num
  dia quando está em vigor, o aluno está inscrito nesse dia (entrada ≤ dia ≤ saída; sem saída, só a inscrição
  ativa), o dia cabe no ano letivo da turma e não é não letivo no calendário desse ano. Um tempo de turno
  (`class_group_id`) só conta se o aluno pertence ao grupo nesse dia. As aulas mudadas só num dia (aulas
  materializadas) não entram: é o horário, não o registo das aulas.
- **Apoios** — todos aqueles em que o aluno é participante nesse dia, de qualquer profissional: hora,
  modalidade e profissional (`SUPPORTS_PLANNED`). Nunca o local; o título (texto livre) só nos apoios do
  próprio. O calendário é o do diário: o ano da turma do apoio, se a tiver, senão o ano da organização que
  contém a data.

Num dia não letivo não há aulas nem apoios; o fim de semana só aparece se tiver alguma coisa.

**Sobreposições — a regra.** No mesmo dia, um **apoio** (ou, desde §10.20, uma **atividade externa**) e outra marcação cujos intervalos se
cruzam: `início < fim do outro`, dos dois lados (intervalos meio-abertos). **Encostados não se sobrepõem**
(10:00–10:45 e 10:45–11:30). Duas aulas entre si não são assunto deste horário. Uma **intervenção em contexto
de sala** sobre uma aula é uma **coincidência esperada**: mostra-se à parte e não conta como aviso. As
sobreposições são **só um aviso**, visível na ficha e no horário: nada é bloqueado, alterado nem decidido — quem
marcou o apoio ajusta-o, se for preciso, no seu horário (onde a sobreposição de duas atividades do mesmo
professor continua recusada, §10.12). Só se detetam sobreposições entre o que quem lê pode ver.

**Marcar na grelha** (0.267.0; §10.12, «A grelha semanal»). A vista do horário continua a não escrever nada, mas
abre o diálogo dos apoios: uma hora livre leva o aluno, o dia e as horas; um apoio **do próprio** abre-se para
editar; a partir de uma aula marca-se um apoio durante ela (modalidade «contexto de sala»). Aulas, apoios de
colegas e atividades externas só se consultam (a externa liga ao perfil pedagógico). Para isso a página recebe
`support` (`OwnSupportSchedule`) — só dados de quem lê: os seus apoios com este aluno, o que já tem no seu horário
e os alunos que pode escolher — e, nos blocos, `activity_ulid` só nos apoios do próprio. Guarda-se em `supports.*`,
com as regras de sempre. Uma semana passada e um dia não letivo não oferecem horas livres.

**Interface.** A grelha partilhada; no telemóvel, um dia de cada vez com alvos de 44 px; a lista por dia imprime-se. O
título da página é genérico («Horário do aluno»); o nome nunca vai para o título.

**Consultas constantes.** A ficha acrescenta à página uma consulta para a caracterização, uma agregada para o
diário e as do horário da semana; o horário lê tudo de uma vez para a semana (inscrições, turmas lecionadas,
tempos, turnos, participantes, anos letivos e exceções do calendário), seja qual for o número de turmas, tempos,
apoios ou dias (`StudentScheduleTest`, `StudentProfileTest`). O mapa de adaptações à avaliação, que já existia,
continua a custar uma consulta por turma do aluno.

**Sem fugas laterais.** Nada disto entra na pesquisa global, em emails, notificações, títulos de página nem em
qualquer `AiContext` (`AccompanimentAiExclusionTest` cobre os dois serviços novos). Nada muda para os professores
das turmas: não veem nenhuma das duas vistas.

**Fora deste incremento:** contactos dos encarregados de educação (proposta em §10.20, por implementar);
terapias e intervenções técnicas (tipo reservado em §10.20, por abrir); anexos, IA e qualquer partilha nova. As
atividades extraescolares e a leitura do horário curricular por quem acompanha foram decididas e estão em §10.20.

### 10.19 Continuidade pedagógica (E13, EE19; ordem 6 do ajustamento de 2026-12-09)

Quando um aluno muda de profissional — no fim de um acompanhamento, na mudança de ano ou por uma
reatribuição —, quem o acompanha **hoje** encontra na ficha do aluno o que fica dos acompanhamentos
anteriores e **decide o que continua**. **Nada se renova sozinho**, e **nada se abre de novo**: o painel lê
pelas regras que já existiam (§10.14, §10.15, §10.17, §12.4), declaradas nas linhas `CONTINUITY_*` de
`StudentReadingTable`.

**O painel «Continuidade»** (`AccompanimentContinuity`, componente `AccompanimentContinuityPanel`). Existe só
para quem acompanha hoje o aluno (`StudentPolicy::viewAccompanied`) e só quando o aluno tem acompanhamentos
**terminados** na organização (`Accompaniment::scopeEnded`), de qualquer profissional — também do próprio. Sem
eles, não há painel. Num número **constante** de consultas, seja qual for a história. Quatro blocos:

| Bloco | O que mostra, e com que regra |
|---|---|
| Medidas anteriores (`CONTINUITY_MEASURES_TO_REVIEW`) | As medidas ancoradas no aluno em acompanhamentos terminados (`ANCHORED_MEASURE_HISTORY`), com a última revisão. As **abertas** («Planeada», «Em curso») sem decisão de transição aparecem primeiro, **«Por rever na transição»**, com a decisão expressa |
| Objetivos anteriores (`CONTINUITY_PREVIOUS_GOALS`, `CONTINUITY_GOALS_TO_REVIEW`) | Os de acompanhamentos terminados, pela regra `GOALS_HISTORY` / `GOALS_HISTORY_DETAIL`: de outro autor, a existência, a área, o período, o estado, o autor e o **partilhado** (descrição e estratégias, se partilhado com a turma); do próprio, também o resultado pretendido e a **última observação**. Os **«Por rever»** aparecem primeiro, com a marca. Leva a «Continuar» quando o texto se pode ler |
| Estratégias úteis (`CONTINUITY_USEFUL_STRATEGIES`) | Só texto legível: a estratégia das medidas cuja **última revisão** diz «Adequada» e, depois delas, «Adequada em parte» — esta com o rótulo **«Medida adequada em parte»** e as **limitações** escritas nessa revisão (a nota, que quem acompanha hoje já lê pela regra `ANCHORED_MEASURE_DETAIL`); e as estratégias dos objetivos **atingidos** ou **parcialmente atingidos** que quem lê pode ler. «Deixou de ser adequada» nunca entra. Sem conclusões |
| Síntese de transição (`CONTINUITY_TRANSITION_SYNTHESIS`) | A **última síntese finalizada** do aluno que `ReportPolicy::view` deixa abrir, com a ligação; e o caminho para preparar uma nova pelo fluxo de §10.17 |

**Medidas por rever na transição** (`MeasureTransition`, regra pura, sem consultas). Uma medida ancorada num
acompanhamento terminado, ainda aberta, está por rever **enquanto não tiver uma revisão com decisão registada
depois do fim da âncora** (num dia posterior ao último dia; ou no próprio dia, gravada depois do instante em que
o acompanhamento terminou). Abrir a página, o tempo passar ou um prazo vencer **não** a resolvem. A decisão é
um gesto de quem acompanha hoje o aluno (`StudentMeasureAccess::mayDecideTransition`, a porta de «continuar»),
registada como a revisão de sempre (`intervention_reviews`, D11), datada no **dia da organização**:

| Decisão | Código guardado | O que acontece |
|---|---|---|
| Manter | `maintain` | A MESMA medida volta a ancorar-se no acompanhamento vigente de quem decide (como «Continuar esta medida», §10.14), com a autoria e as revisões que tinha |
| Ajustar | `reformulate` | Idem; pede o fundamento. O ajuste faz-se depois na medida, que voltou a ser viva |
| Terminar | `cease` | A medida fica na história com a decisão registada; pede o fundamento. O **estado não muda** — uma decisão nunca muda o estado sozinha |

Uma medida decide-se **uma vez** por transição (a linha fica bloqueada durante a decisão; um segundo pedido
recusa-se). Medidas fechadas e medidas vivas não se decidem aqui (404). Auditoria: `intervention.transition_decided`
(decisão, se continuou, de que acompanhamento, implementação, adequação, se há fundamento — nunca o texto) e,
quando continua, `intervention.continued` com `via = transition`.

**Continuar um objetivo** (`ContinueStudentGoal`, `StudentGoalPolicy::continue`). Num objetivo da história cujo
texto quem acompanha hoje **pode ler** (o próprio, ou de outro autor partilhado com a turma), cria um objetivo
**NOVO** no acompanhamento vigente, com `student_goals.continued_from_goal_id` a apontar para o original. Copia a
área, a descrição e as estratégias; o resultado pretendido e o indicador (tipo, unidade, meta) só quando o
original é do próprio — de outro autor o indicador começa narrativo. Começa hoje (dia da organização), «Em
curso», sem prazo, não partilhado, com quem continua como responsável. **O original nunca muda**: as observações,
as revisões e o estado ficam nele. É idempotente (um segundo pedido leva ao objetivo já criado). Um objetivo
vivo continua-se nele próprio (403); um objetivo de outro autor não partilhado não se continua (403); quem não
acompanha hoje o aluno recebe 404. A página do objetivo liga um ao outro («Continua um objetivo de um
acompanhamento anterior» / «Continuado num objetivo novo»). Auditoria: `student_goal.continued` (ids, tipo de
indicador, se a cópia foi inteira ou só do partilhado).

**Esquema** (`2026_12_20_000100_add_continued_from_goal_id_to_student_goals`, aditiva): uma coluna nula com
chave `restrict` para `student_goals`. A reversão recusa-se com objetivos continuados gravados (rollback só de
código). **Backup v40**: a ligação viaja como `continued_from_goal_ulid` quando a origem também está no ficheiro
(é do mesmo exportador); no restauro refaz-se pelo ulid depois de escritos todos os objetivos. Uma origem que não
ficou escrita, de outro aluno ou que fecharia um ciclo fica **sem ligação** (`NULL`) — nunca uma referência
inválida —, e repetir o restauro não duplica nada. Num ficheiro v≤39 o objetivo novo restaura-se sem a ligação,
como antes.

**Reatribuição autorizada** (`ReassignAccompaniment`, `AccompanimentPolicy::reassign`). Numa **instituição**, o
responsável da organização (quem gere as atribuições) termina um acompanhamento vigente e cria o mesmo — **todas**
as responsabilidades (§10.11) e o mesmo fim previsto — para outro membro, **numa só transação**: ou acontecem as duas coisas,
ou nenhuma. A data é o dia em que o novo profissional começa, no dia da organização: **hoje**, o atual termina já
(como «Terminar», motivo `reassigned`); **um dia futuro**, o atual vigora até à véspera. Nunca no passado. Uma
conta pessoal, quem acompanha, os professores e quem não é responsável recebem 404; um acompanhamento já
terminado não se reatribui. A página só mostra o que o responsável já lê na lista das atribuições. Auditoria sem
nomes nem texto: `accompaniment.reassigned` (ids dos dois acompanhamentos, dos dois profissionais e do aluno,
data, responsabilidades, e os ids dos apoios que passaram e das passagens criadas), além de
`accompaniment.ended` e `accompaniment.created`. Um membro que **já acompanha** o aluno nesse período não recebe
um segundo acompanhamento (§10.11): a reatribuição é recusada, inteira, a dizer que as responsabilidades se
acrescentam ao acompanhamento que ele já tem. Nada muda nos apoios nem nas passagens (`support_handovers`).

**Objetivos «Por rever»** (`GoalTransition`, regra pura, sem consultas). Um objetivo **«Em curso»** cuja âncora
terminou (pelo dia da organização) e que **ninguém continuou** está «Por rever». É **derivado**, não um estado
guardado: `student_goals.status` não ganha valor novo, e o objetivo nunca muda. **Terminar um acompanhamento
nunca conclui nem dá por atingido nenhum objetivo.** Continuar o objetivo (`ContinueStudentGoal`) tira-lhe a
marca, porque passa a ter uma continuação; um objetivo atingido, parcialmente atingido ou interrompido nunca fica
por rever. Mostra-se:

- no painel «Continuidade» (marca por objetivo, nota que explica, e o número no contador «por rever», somado às
  medidas);
- na ficha do aluno, na lista de objetivos de acompanhamentos terminados (que abre sozinha quando há algum por
  rever) e na página do objetivo;
- na página «Objetivos e progresso» e na «Visão geral» do Acompanhamento, **por aluno, só com o número** e a ligação ao
  painel da ficha (`#seccao-continuidade`) — nunca o texto. É uma consulta agrupada por aluno, para os alunos
  que o profissional acompanha hoje.

**A confirmação de «Terminar»** (`EndAccompanimentDialog`) diz o que acontece e o que **não** acontece: o acesso
por esta via cai, o histórico fica, e os objetivos em curso **não** ficam concluídos — ficam «Por rever». A quem
termina o próprio acompanhamento diz **quantos** (contados no servidor, só para os acompanhamentos ainda não
terminados da lista). O responsável de uma instituição, que gere a atribuição e não lê o que nela se registou,
vê a mesma frase **sem número**. A mensagem final repete-o.

**Apoios numa reatribuição** (`ReassignableSupports`, `SupportHandover`). O formulário de reatribuição lista os
apoios do aluno com o profissional que sai — as participações do aluno, vigentes ou futuras, nas atividades
`student_support` **desse** profissional —, mostrando só a modalidade, o dia e as horas (nunca a designação, o
local, os outros alunos nem o diário). **Nenhum vem escolhido.** Para cada apoio escolhido, na mesma transação da
reatribuição (as participações escolhidas são bloqueadas com `lockForUpdate`; um apoio forjado, de outro
profissional ou de outro aluno recusa tudo, 422):

| Passo | O quê |
|---|---|
| A participação antiga | Termina no **último dia** do acompanhamento atual (hoje, se termina já; a véspera, se a mudança é futura); a linha fica, com a história. Uma participação que ainda **não começou** nesse dia apaga-se (não tem história); se já tiver sessões depois da mudança, recusa-se tudo |
| O apoio «por agendar» | Uma linha em `support_handovers`: aluno, acompanhamento novo, acompanhamento e apoio de origem, **modalidade** e data em que a passagem começa. Nada de dia, horas, sala, designação ou compromissos pessoais |
| O que nunca muda | A atividade do profissional que sai (dia, horas, local, designação), os outros alunos dela, as suas sessões e o resto do seu horário. Os apoios **não escolhidos** ficam exatamente como estavam |

Auditoria só com ids: `support.participant_removed` na atividade (`count = 1`, `via = reassignment`) e os ids no
`accompaniment.reassigned`.

*Porque uma tabela e não uma atividade sem horário.* `timetable_activities` exige dia, hora de início e de fim
(`NOT NULL` e `CHECK` da janela), e todas as leituras do horário, das sessões e dos conflitos contam com isso.
Uma atividade «sem horário» seria inválida em todo o lado. A alternativa coerente mais pequena é uma linha
própria, que **não é** uma atividade: só diz que o aluno passou com esta modalidade e espera ser agendado.

*Resolve-se sozinha, por derivação* (`SupportHandover::scopePendingFor`). Fica **por agendar** enquanto o
acompanhamento novo estiver vigente e o aluno não tiver uma participação — aberta, ou que termine na data da
passagem ou depois — numa atividade `student_support` **do novo profissional**. Não há escrita de volta: agendar
é criar o apoio pelo diálogo de sempre. O novo profissional vê:

- em «Apoios», a secção **«Apoios por agendar»**, com «Agendar» a abrir o diálogo de um apoio novo já com o aluno,
  a modalidade e a data de entrada (o dia, a hora e o local escolhe-os ele);
- na «Visão geral», nos prazos, «… por agendar, desde …» (e o aluno deixa de aparecer em «sem apoio marcado»,
  para não se repetir).

O profissional que sai vê, no seu apoio, a participação do aluno com a data de fim. Os dois lados ficam visíveis,
e nenhum lê do outro mais do que já lia.

**Esquema** (`2026_12_21_000200_create_support_handovers_table`, aditiva): `support_handovers` (ULID, organização,
aluno, acompanhamento novo e de origem, apoio de origem com `nullOnDelete`, modalidade com `CHECK` em MySQL, data,
autor). A reversão recusa-se com linhas gravadas (rollback só de código). **Backup sem alteração (v38)**: uma
passagem só nasce de uma reatribuição, que só existe numa **instituição**; o backup pessoal nunca a tem, e uma
instituição não se restaura por backup. A participação terminada viaja como sempre, com a data de fim.

**A competência de reatribuir** fica com quem a tem hoje — o responsável da organização, numa instituição — e é
decidida **num só sítio**: a habilidade `reassign` de `AccompanimentPolicy` (que usa `mayManageAssignments`, a
mesma regra das atribuições). Os controladores e a página não repetem a verificação (há um teste estrutural que o
garante).

*Proposta de delegação (não implementada).* Se uma escola pedir que outra pessoa reatribua:

- **Quem pode receber:** um membro ativo da instituição, escolhido pelo responsável — na prática, o coordenador
  da Educação Especial ou de uma equipa (EMAEI). Nunca um professor por ser titular de uma turma, e nunca numa
  conta pessoal.
- **O que recebe:** só atribuir, terminar e reatribuir acompanhamentos **e** escolher os apoios que passam. Não
  recebe leitura do conteúdo dos acompanhamentos («gerir não é ler»), nem a gestão da equipa ou da organização.
- **Como se concede:** pelo responsável, na gestão da equipa, como uma concessão própria com **prazo** (por
  omissão até ao fim do ano letivo, renovável), guardada numa tabela de delegações (organização, membro,
  competência, desde, até, quem concedeu, quando foi revogada e por quem). Não é um papel novo nem uma coluna no
  membro.
- **Como se revoga:** pelo responsável, a qualquer momento, com efeito imediato; e sozinha quando o prazo acaba ou
  quando o membro sai da organização. Revogar não desfaz nenhuma atribuição feita.
- **Auditoria:** `accompaniment.delegation_granted` / `_renewed` / `_revoked` (ids, prazo); e cada atribuição ou
  reatribuição feita por delegação leva `via = delegation` com o id da delegação. Sem nomes nem texto.
- **Onde muda o código:** só em `mayManageAssignments` (ou numa habilidade irmã que ela consulte), por isso as
  rotas, os controladores e as páginas ficam iguais.

**O que nunca passa** (`CONTINUITY_NEVER_TRANSFERRED`), numa reatribuição ou numa sucessão qualquer: lembretes
pessoais, etiquetas pessoais, **rascunhos** de sínteses, o sumário das sessões e os próximos passos **não
partilhados**, as notas sobre outros alunos, a finalidade escrita pelo profissional anterior. Nada disto muda de dono nem se copia; a finalidade e a informação partilhada
do acompanhamento novo começam vazias. O que é história lê-se pelas regras de sempre: a fatia do aluno nas
sessões de outros autores (presença, observação e apreciação sobre ele, `SUPPORT_STUDENT_SLICE`), o que foi
partilhado, os objetivos e as medidas pelas suas regras e as sínteses **finalizadas**.

**Sem fugas laterais.** Nada da continuidade entra em IA, pesquisa, notificações, emails ou títulos de página
(`AccompanimentAiExclusionTest`). As rotas novas estão em `AccompanimentRoutesAreClassifiedTest` e na matriz
`AccompanimentRouteMatrixTest`.

**Decisões sobre as questões que ficaram em aberto:**

- *Leitura integral de objetivos de outro autor.* Mantém-se a regra `GOALS_HISTORY`: quem acompanha hoje lê, de
  objetivos anteriores de outro autor, o que foi partilhado com a turma, e continua-os nessa medida. Mudar isso é
  uma decisão sobre a regra, não sobre o painel, e não se tomou aqui.
- *Objetivos em curso no fim de um acompanhamento.* Ficam **«Por rever»** (derivado, acima). Terminar não os
  conclui; a confirmação de «Terminar» diz quantos ficam; continuar tira a marca.
- *Estratégias úteis.* «Adequada em parte» conta, com o rótulo e as limitações dessa revisão, depois das
  adequadas. «Deixou de ser adequada» não conta.
- *Apoios numa reatribuição.* Quem reatribui escolhe os apoios que passam (nenhum por omissão); a participação
  antiga termina com a história e o novo profissional recebe o aluno «por agendar» (acima).
- *Delegação da reatribuição.* Fica com o responsável, numa só habilidade; a proposta de delegação está acima e
  não se implementou.
- *A ligação `continued_from_goal_id` no backup pessoal.* Viaja desde o esquema v40 (acima e §10.21), sem
  referências inválidas nem duplicados no restauro.

### 10.20 Perfil pedagógico, atividades externas e horário curricular (E13, contributo 1, decisão 5 — continuação)

Três decisões do responsável do produto (2026-12-10) sobre a ficha do aluno de §10.18: um **perfil pedagógico**
do aluno, a lista das suas **atividades extraescolares** e a leitura do **horário curricular** por quem o
acompanha. Uma quarta — os contactos dos encarregados de educação — fica **por implementar**, com a proposta no
fim desta secção.

**O perfil pedagógico** (`student_pedagogical_profiles`, modelo `StudentPedagogicalProfile`). **Um por aluno**, da
**organização** (não de uma turma): interesses e potencialidades, em texto livre **opcional** e **cifrado em
repouso** (cast `encrypted`). Cada parte — interesses, potencialidades, atividades — guarda **quem a mudou por
último e quando** (`*_updated_by`, `*_updated_at`); não há história campo a campo: o perfil é o **estado atual** do
que se sabe do aluno, não um registo de factos. `lock_version` protege o registo inteiro de gravações cruzadas (a
regra do caderno da turma): uma versão desatualizada recusa-se com uma mensagem que diz para copiar o texto antes
de recarregar. Guardar sem mudar nada não grava, não sobe a versão e não audita; abrir e guardar o formulário vazio
nunca cria um perfil.

A caracterização pedagógica **da turma** (§10.7, secções `strengths` e `interests`) **mantém-se** e continua a
mostrar-se ao lado, identificada como «Potencialidades e interesses na caracterização das turmas» e com a turma de
cada linha. Os dois não se fundem nem se copiam: a da turma é do professor da turma, pelo seu ano; o perfil é do
aluno.

**As atividades externas** (`student_external_activities`, modelo `StudentExternalActivity`). Uma lista curta (no
máximo 12) das atividades **extraescolares pedagogicamente relevantes**: rótulo (até 120 carateres, cifrado),
dia da semana e horas **opcionais** e uma nota curta (até 300 carateres, cifrada). Regras: as horas vêm as duas ou
nenhuma; horas exigem um dia; o fim é depois do início. Só o dia, sem horas, é válido (não entra no horário). O
formulário diz, junto de cada campo, que **não se regista informação de saúde nem clínica**. Uma atividade retirada
da lista **apaga-se** (o perfil é o estado atual; a auditoria conta as retiradas, sem texto); as que ficam mantêm o
seu ulid, e mudar só a ordem não conta como edição.

**O tipo (`kind`).** A coluna existe para que a representação aceite, um dia, outro tipo; **hoje só
`extracurricular`** — o pedido e a importação recusam qualquer outro, e em MySQL uma restrição `CHECK` fecha a
lista na base (com outras duas: dia entre 1 e 7; horas coerentes). Fica **reservado**, sem ser aceite, o tipo
`technical_intervention` — terapia da fala, psicologia, fisioterapia e semelhantes, fora da escola. Se um dia se
abrir, guarda só **a finalidade e o horário** (para o horário do aluno e as sobreposições), **nunca** diagnóstico,
tipo de terapia, notas clínicas nem dados de saúde do prestador. Antes de o abrir têm de existir, por escrito:

1. **Fundamento jurídico** para tratar a informação de que um aluno frequenta uma intervenção técnica — que, por si
   só, pode revelar dados de saúde (categoria especial) — e a revisão da Política de Privacidade e dos termos de
   subcontratação que o descrevem.
2. **Quem lê**: uma linha própria em `StudentReadingTable`, mais estreita do que a das atividades extraescolares
   (por omissão, só quem acompanha hoje o aluno; os professores da turma, no máximo, a indisponibilidade no
   horário, sem o motivo).
3. **Conservação**: quando se apaga (fim do acompanhamento, saída do aluno, fim do ano), com a regra escrita em
   §11.
4. **Exportação**: se viaja no backup pessoal e com que restrições (por omissão, não viaja), e a sua exclusão
   explícita de qualquer `AiContext`, pesquisa, notificação e título.

**Quem lê e quem escreve — a mesma relação.** `StudentAccess::keepsPedagogicalProfile` (política
`StudentPolicy::keepPedagogicalProfile`, 404 a todos os outros): quem tem **hoje** uma relação com o aluno — um
**acompanhamento vigente** dele, ou uma **inscrição ativa** numa turma **não arquivada** que **leciona** (dono ou
coadjuvante; **não** como observador). Linhas `PEDAGOGICAL_PROFILE` e `EXTERNAL_ACTIVITIES` da tabela de leitura
(`accompanying` e `class_teacher`). O responsável da organização sem relação, os observadores, quem deixou de
acompanhar (ou cujo fim previsto já passou), o professor de uma turma arquivada ou de um aluno que saiu e outra
organização não leem nem escrevem nada novo — e o que escreveram fica, com a autoria, para quem trabalha hoje com
o aluno. A autorização corre **antes** da validação: um pedido inválido de quem não tem relação é 404, sem eco.

**Onde se vê.** Na ficha do aluno acompanhado (bloco «Perfil pedagógico», antes da caracterização das turmas) e,
para os professores da turma, na **«Evolução do aluno»** — com o módulo `accompaniment` legível na organização, que
é onde vivem as rotas. Editar é uma página própria (`/acompanhamento/alunos/{aluno}/perfil`, título genérico
«Perfil pedagógico»), de volta à ficha para quem acompanha e à Evolução para quem leciona. As duas rotas estão em
`AccompanimentRoutesAreClassifiedTest` e na matriz `PedagogicalProfileRouteMatrixTest`. Ler o perfil custa três
consultas, seja qual for o número de atividades.

**No horário do aluno** (§10.18). As atividades com dia **e** horas aparecem todas as semanas, nesse dia, como
blocos **«Atividade externa»** com o rótulo (nunca a nota) — fora do calendário escolar, que não as rege — para
quem lê o perfil. Entram nas **sobreposições**: uma atividade externa que se cruze com uma aula ou com um apoio é
um aviso, como os outros (nada é bloqueado). A ficha conta-as no resumo da semana.

**O horário curricular para quem acompanha** (alteração de `CLASS_TIMETABLE`). Quem acompanha **hoje** o aluno (e
só enquanto o módulo está legível) lê os tempos do horário de **todas as turmas atuais** do aluno — também as que
não leciona —, mas **só os tempos**: dia, horas, disciplina e rótulo da turma. Nunca o turno (o rótulo do grupo),
o conteúdo das aulas, sumários, presenças nem ligações; a turma e as aulas continuam a responder a quem não as
leciona como sempre («só as minhas turmas», a mesma resposta que a qualquer colega sem relação). As turmas em que
o aluno já não está hoje continuam fora, nomeadas. Quem deixou de acompanhar, cujo acompanhamento expirou ou não
tem relação não vê nada disto. Os professores da turma continuam a ver só as turmas que lecionam.

**Auditoria.** `student_profile.updated`: o aluno (id), as partes que mudaram, se o perfil foi criado e quantas
atividades foram acrescentadas, alteradas e retiradas — **nunca** o texto, o rótulo nem a nota.

**Sem fugas laterais.** Nada do perfil entra em pesquisas, emails, notificações, títulos de página nem em qualquer
`AiContext` (`AccompanimentAiExclusionTest` procura os nomes novos no código de IA e prova que as marcas do perfil
nunca chegam a um pedido ao motor). A «Evolução do aluno» mostra o perfil fora do bloco que a síntese de IA lê.

**Encerramento de conta** (§11). Numa conta pessoal, os perfis e as atividades da organização pessoal **saem com a
identidade** (são estado atual, sem história a proteger, e numa conta anonimizada mais ninguém os lê). Numa
instituição ficam como estão, com a autoria.

**Esquema** (`2026_12_21_000100_create_student_pedagogical_profiles_tables`, aditiva): duas tabelas novas, sem
chave para `accompaniments`. A reversão recusa-se com perfis ou atividades gravados (rollback só de código).
**Backup v39**: ver `docs/backup-schema.md` — viajam só as partes que o exportador escreveu por último; restauram-se
numa conta pessoal, para a mesma conta, nunca por cima de um perfil que lá esteja; numa instituição não.

**Questões em aberto** (para decisão de produto):

- Uma atividade retirada apaga-se. Se se quiser saber, depois, que atividades o aluno teve num ano, o perfil passa
  a precisar de história (uma data de fim por atividade em vez de a apagar).
- Os observadores das turmas não leem o perfil. Se a leitura sem escrita lhes servir, é uma linha nova da tabela
  de leitura, não uma exceção na política.
- Um professor de uma turma arquivada perde o acesso no dia em que a turma se arquiva; numa mudança de ano, o
  perfil continua para os professores das turmas novas. Pode justificar-se um período de leitura depois do fim do
  ano letivo.

#### Contactos dos encarregados de educação — proposta

**Não implementado.** O que se propõe, para decisão:

- **Onde vive.** Uma tabela própria, `student_guardian_contacts`, da organização e do aluno (como o perfil, não da
  turma): nome, relação com o aluno (lista fechada: mãe, pai, outro familiar, tutor legal, outro), telefone e
  email, ambos opcionais, e uma indicação de contacto preferencial. Texto cifrado em repouso, como a identidade
  do aluno (`student_identities`) — e, como ela, apagado com a identidade quando o aluno sai da organização ou a
  conta pessoal encerra. Nunca dados de saúde, morada, situação familiar ou financeira.
- **Quem lê.** Uma linha `GUARDIAN_CONTACTS` em `StudentReadingTable`: por omissão, **só quem acompanha hoje** o
  aluno e o **diretor de turma** (que ainda não existe como papel — entraria com a delegação de competências do
  incremento K). Os professores da turma, não: o contacto com a família faz-se pela escola. Quem escreve: o
  responsável da organização (ou quem ele delegar), nunca qualquer membro. Cada consulta fica auditada (ids, sem
  conteúdo), como a retificação de classificações.
- **Texto legal.** A Política de Privacidade passa a descrever uma categoria nova de titulares — os encarregados
  de educação — com a finalidade (comunicação sobre o acompanhamento do aluno), o fundamento (o da escola
  enquanto responsável pelo tratamento, que a Lapispro trata como subcontratante numa instituição; numa conta
  pessoal, o do próprio professor), o prazo de conservação e os direitos. O acordo de subcontratação acrescenta a
  categoria. Numa conta pessoal o professor declara, ao registar o primeiro contacto, que tem fundamento para o
  fazer.
- **Exportação.** Não viaja no backup pessoal por omissão (são dados pessoais de terceiros que o professor não
  precisa de levar para outra conta). Na exportação da instituição, sim, para a própria instituição.
- **Conservação.** Enquanto o aluno estiver inscrito na organização; um ano letivo depois da saída, apaga-se (o
  mesmo prazo que se decidir para a identidade do aluno, §11). Nunca em pesquisas, notificações, emails, títulos
  de página nem `AiContext`.

### 10.21 Cifra dos relatórios

O **conteúdo de todos os relatórios** guarda-se cifrado em repouso — os relatórios de turma, os derivados e as
sínteses de avaliação (§10.17), com a mesma forma: `App\Casts\ProtectedReportContent` sobre
`App\Support\Reporting\SealedReportContent`, prefixo `lapis-enc:v1:` (o do sumário protegido).

| Coluna | Forma guardada |
|---|---|
| `reports.document` (o documento congelado) | Coluna JSON: **uma string JSON** com o JSON cifrado — continua a ser JSON válido em MySQL |
| `reports.teacher_input` (os contributos do professor: observação, nota final, dificuldades, alunos a acompanhar com a nota de cada um) | Idem — é texto livre sobre alunos |
| `report_sections.body`, `.generated_body` | Texto cifrado |
| `report_sections.data` | Coluna JSON, como `document` |
| `reports.title`, `.scope_label`, `.options`, `.document_hash`, datas, estado | Em claro: é o envelope |

**Tolerância e cifra progressiva.** Ler pelo modelo devolve sempre o texto em claro, esteja a linha cifrada ou
**ainda em claro** (as linhas anteriores a esta versão; não há conversão em massa na migração). Uma linha antiga
cifra-se quando volta a ser guardada: os contributos ao editá-los, as secções ao guardar qualquer coisa nelas
(também ao regenerar ou ao finalizar). Guardar o mesmo texto não reescreve a cifra. O documento de um relatório
finalizado não muda pelo modelo (`EDITABLE_AFTER_FINALIZING`): fica como estava até ao comando de cifra. Nenhuma
consulta filtra nem pesquisa estas colunas em SQL; quem lê em bruto (`UsageSnapshots`, a migração de rehash) abre
o conteúdo antes de o comparar. O **hash** calcula-se sobre o documento em claro (`Report::hashFor`) e não muda
com a cifra: `isIntact()` continua a verificar-se, antes e depois.

**Comandos** (`App\Support\Reporting\ReportContentSealing`). Idempotentes, por blocos (`--chunk`, 200 por
omissão, cada bloco numa transação), com `--dry-run` que só conta; escrevem **só contagens** por tabela — linhas
lidas, linhas e valores alterados, já na forma pedida, ilegíveis —, nunca conteúdo.

- `php artisan lapis:reports-seal` cifra o que ainda está em claro, finalizados incluídos. O documento cifrado
  abre-se no mesmo texto: o hash continua certo.
- `php artisan lapis:reports-unseal` devolve a claro. As **sínteses ficam cifradas** — nasceram cifradas e nenhuma
  versão que as conheça as lê em claro de outra forma —, exceto com `--include-syntheses`. Um valor que não abre
  com a chave desta instalação nunca se reescreve: conta-se como ilegível e o comando termina com erro.

**Recuperação.** Uma versão anterior a esta lê o conteúdo cifrado como texto ilegível. Antes de voltar a uma
dessas versões (rollback de código ou restauro de uma cópia do código), com a aplicação em manutenção, corre-se
`php artisan lapis:reports-unseal --dry-run` para ver as contagens e depois `php artisan lapis:reports-unseal`
**imediatamente antes** de trocar o código; se a versão de destino já conhece as sínteses cifradas, não é preciso
`--include-syntheses`. Depois de voltar a esta versão (ou a uma posterior), `php artisan lapis:reports-seal` cifra
de novo o que ficou em claro. Seal → unseal → seal deixa o mesmo texto e os mesmos hashes. Sem a `APP_KEY` da
instalação o conteúdo cifrado não se recupera — como o dos outros textos cifrados.

**Cópia de segurança.** No ficheiro (esquema v40) o conteúdo viaja **em claro**, como os outros textos cifrados
da exportação pessoal; o restauro volta a cifrá-lo. Os ficheiros anteriores restauram como antes.

### 10.22 Caderneta pedagógica do aluno (contributo 1, decisão 6)

Decisão do responsável do produto (2026-12-10; `docs/educacao-especial-contributos-docentes.md`, decisão 6 e a
«caderneta interna»): uma **caderneta pedagógica partilhada** por aluno — anotações rápidas de conquistas,
dificuldades, estratégias úteis e observações, com autoria, data, contexto e permissões. **Distinta** do diário de
intervenção (§10.12, sessões de apoio), do caderno da turma (§10.7, o grupo, privado do autor) e dos lembretes
pessoais. Nunca disponível automaticamente a todos os professores.

**O registo** (`student_notebook_entries`, modelo `StudentNotebookEntry`). **Ancorado no aluno**, da organização —
não de uma turma, de uma sessão nem de um acompanhamento. Cada registo tem:

- **tipo** (`kind`, lista fechada, `StudentNotebookEntryKind`): conquista, dificuldade, estratégia útil, evolução
  observada, participação, autonomia, outra observação pedagógica;
- **texto curto** (`body`, até 1000 carateres, não vazio) **cifrado em repouso** (cast `encrypted`);
- **data** (`occurred_on`): por omissão o **hoje da organização** (`Organization::today()`), editável, **nunca no
  futuro**;
- **contexto** (`context`, `StudentNotebookContext`): uma **turma** que o autor leciona hoje ao aluno sem ser
  observador (`class_id`), o **acompanhamento** vigente do autor a esse aluno (`accompaniment_id`), ou **«geral»**.
  Só se escolhe entre os contextos autorizados de quem escreve **no momento em que escreve**
  (`StudentNotebookReader::contextsFor`); um contexto que deixou de o ser fica no registo (é história) e pode
  manter-se ao editar. O contexto **não** abre nem fecha a leitura — isso é o âmbito;
- **autor** (`author_id`) e **âmbito de partilha** (`scope`, `StudentNotebookScope`);
- `lock_version` e `edited_at` (o bloqueio otimista e a marca de edição do conteúdo, a regra do caderno da turma) e
  `deleted_at` (eliminar é soft delete).

**O âmbito — escolha do autor, registo a registo.**

| Âmbito | Quem lê, além do autor |
|---|---|
| `private` («Só eu») | ninguém |
| `accompaniment` («Equipa de acompanhamento») | quem acompanha **hoje** o aluno (`Accompaniment::scopeCurrent`) |
| `student_teachers` («Professores do aluno») | quem tem **hoje** uma relação com o aluno: leciona, sem ser observador, uma turma não arquivada em que ele tem inscrição ativa, ou acompanha-o hoje (`StudentAccess::writesStudentNotebook`, a mesma relação do perfil pedagógico) |

Por omissão `private`. A escolha é **um toque** e o **último âmbito de cada autor fica lembrado**: o âmbito por
omissão é o do último registo que esse autor criou na organização (`StudentNotebookReader::defaultScope`) —
derivado, sem coluna nova, sem nada a exportar. **Nunca** «todos os professores da escola» e **nunca** por
propagação automática: o âmbito nomeia uma relação com o aluno, e essa relação avalia-se **no momento da leitura**,
sem cache. Um professor que deixa de lecionar o aluno deixa de ler os registos partilhados no pedido seguinte; quem
começa a acompanhá-lo passa a ler os da equipa. Os observadores não leem nem escrevem (a mesma decisão do perfil).

**Quem escreve, edita e elimina.** Escreve um registo novo quem tem **hoje** uma relação com o aluno
(`StudentPolicy::writeStudentNotebook`). Abre a caderneta quem escreve hoje **ou** tem nela registos seus vivos
(`StudentPolicy::openStudentNotebook`); a todos os outros — o responsável que não leciona nem acompanha, os
observadores, o professor de outra turma, outra organização — 404, antes de qualquer validação. **Ninguém edita nem
elimina o registo de outra pessoa** (`StudentNotebookEntryPolicy`, 404). O autor edita os seus enquanto trabalha
hoje com o aluno; **depois de deixar de trabalhar com ele** (fim do acompanhamento, saída da turma) **lê só os
seus**, e pode apenas **restringir a partilha** (descer de âmbito: `student_teachers` → `accompaniment` →
`private`) ou **eliminar** — alargar a partilha ou mudar o texto exige uma relação de hoje. Estreitar a partilha
não marca o registo como editado. Uma versão desatualizada recusa-se com a mensagem que diz para copiar o texto.

**Tabela de leitura.** Quatro linhas novas em `StudentReadingTable`: `STUDENT_NOTEBOOK_OWN` (o autor, sempre),
`STUDENT_NOTEBOOK_ACCOMPANIMENT` (quem acompanha hoje; não os professores da turma),
`STUDENT_NOTEBOOK_STUDENT_TEACHERS` (quem tem hoje uma relação) e `STUDENT_NOTEBOOK_PRIVATE_OF_OTHERS` (ninguém).
Toda a leitura passa por `StudentNotebookReader::visible` — nunca há uma consulta à caderneta sem o filtro do âmbito.

**Onde se vê.** Uma página própria, `/acompanhamento/alunos/{aluno}/caderneta` (título genérico «Caderneta
pedagógica»; módulo `accompaniment`): o registo rápido no topo — um campo de texto, o tipo em botões, «Partilhar
com» em três botões, a data e o contexto já preenchidos —, pensado para **menos de 30 segundos no telemóvel**; por
baixo, a lista **do mais recente para o mais antigo** (data do acontecimento, depois a da escrita), 25 por página,
com **filtros por tipo, autor e contexto** e, em cada registo, o tipo, a data, o autor, o contexto e o **selo do
âmbito**. O filtro de autor vai num código opaco (HMAC do id), nunca no id do utilizador. Na **ficha do aluno
acompanhado** e na **«Evolução do aluno»** (com o módulo legível) um bloco «Caderneta pedagógica» mostra os três
registos mais recentes que quem lê pode ler, o total e as portas «Novo registo» e «Abrir a caderneta». As quatro
rotas estão em `AccompanimentRoutesAreClassifiedTest` e na matriz `StudentNotebookRouteMatrixTest`.

**Sem notificações nem auditoria.** Nenhum email nem notificação sobre registos. Como no caderno da turma, **nenhum
`audit_events`**: a auditoria da organização é lida pelo responsável, e um evento por registo expunha-lhe a
existência e o ritmo das anotações sobre um aluno. Nada da caderneta entra em pesquisas, títulos de página nem em
qualquer `AiContext` (`AccompanimentAiExclusionTest` procura `StudentNotebook`/`student_notebook` no código de IA e
prova que o texto de um registo partilhado nunca chega a um pedido ao motor). Sem anexos, sem campos clínicos.

**Encerramento de conta** (§11). Numa conta pessoal os registos da organização pessoal (eliminados incluídos)
**saem com a identidade**. Numa instituição ficam, com a autoria: os partilhados continuam a servir a quem trabalha
hoje com o aluno.

**Esquema** (`2026_12_23_000100_create_student_notebook_entries_table`, aditiva): uma tabela nova, com chave para
`accompaniments` (entra na lista `$later` de `AccompanimentMigrationTest`). Em MySQL, `CHECK` fecham o tipo, o
âmbito e a coerência do contexto (turma ⇔ `class_id`, acompanhamento ⇔ `accompaniment_id`, geral ⇔ nenhum). A
reversão recusa-se com registos gravados, também eliminados (rollback só de código). A chave para `classes` é RESTRICT e
entra em `SchoolClassHistory::RELATIONS`: uma turma com registos da caderneta no seu contexto não se elimina em
definitivo (como com o caderno da turma, eliminar a turma não apaga o que outro professor escreveu). **Backup v41**: ver
`docs/backup-schema.md` — viajam os registos vivos do exportador; restauram-se numa conta pessoal, para a mesma conta,
nunca em duplicado; um contexto que o destino não tem passa a «geral».

**Questões em aberto** (para decisão de produto):

- O âmbito lembrado é o do último registo criado **na organização**, para todos os alunos. Se se preferir um por
  aluno (por exemplo, «Equipa de acompanhamento» só para os alunos que acompanho), é uma consulta diferente, sem
  mudar o esquema.
- Os observadores das turmas não leem a caderneta. Se a leitura sem escrita lhes servir, é uma linha nova da tabela
  de leitura (por omissão, só `student_teachers`).
- Um registo «Equipa de acompanhamento» sobre um aluno que ninguém acompanha hoje fica, por agora, só com o autor —
  e passa a ser lido por quem vier a acompanhá-lo (a relação avalia-se na leitura). O formulário di-lo nesse caso;
  se se preferir impedir a escolha, é uma regra de validação.
- Pesquisa no texto: não existe (o texto é cifrado); os filtros são por tipo, autor e contexto.

### 10.23 Pedidos de colaboração (E14, primeira versão)

Um **pedido de colaboração** é a articulação estruturada entre profissionais sobre **um aluno**, num
**contexto** que já autoriza quem pede (product-direction §1.3; contributo 1 de docentes, decisão 8). Não é
uma conversa: tem estados fechados, e cada gesto é uma transição registada como evento. **Não é o
procedimento legal** de identificação da necessidade de medidas — a interface di-lo junto do formulário, da
lista e de cada pedido, em linguagem neutra.

**Quatro coisas que não se confundem** (product-direction §1.3, ponto 3), e onde estão:

| Conceito | Onde |
|---|---|
| Notificação | Só uma **contagem** (`collaborationRequestsAwaiting`, partilhada pelo servidor só com a capacidade `collaboration`): na entrada «Colaboração» da navegação (até à 0.241.0, na entrada da área), um ponto no «Menu» do telemóvel e o aviso no topo de «Pedidos». Nunca conteúdo, nunca o nome de um aluno, nunca email |
| Pedido (pendente) | `sent`, `alternative_proposed` (e `prepared` num pedido externo) |
| Compromisso | `accepted`, `answered` |
| Intervenção concretizada | `completed` (pode referir um acompanhamento de quem concluiu, a data em que a intervenção ocorreu e uma sessão de apoio sua; nunca cria nada) |

**Esquema** (`2026_12_24_000100_create_collaboration_requests_tables`, aditiva; a 0.239.0 acrescenta
`instrument_id` e dois tipos de evento com `2026_12_27_000200_link_collaboration_requests_to_instruments`, também
aditiva):

| Tabela / coluna | Notas |
|---|---|
| `collaboration_requests` | `organization_id`, `student_id`, `requester_id`, todas `restrict`. |
| `context_class_id` / `context_accompaniment_id` | O contexto: **exatamente um** (`CHECK` em MySQL). A turma que quem pede leciona **sem ser observador** (não arquivada, com o aluno inscrito e ativo), ou o seu acompanhamento **vigente** do aluno. |
| `intervention_id` | Opcional: a medida de onde o pedido partiu (só a vê quem pede). |
| `instrument_id` | Opcional (0.239.0): o **elemento de avaliação** de onde o pedido partiu. Só o vê quem pede — quem recebe lê apenas o que quem pede escreveu. Chave para `instruments` com `nullOnDelete`: eliminar um elemento nunca é bloqueado por um pedido (o pedido fica, sem a ligação; um elemento no lixo deixa simplesmente de aparecer no pedido). |
| `kind` | `CollaborationRequestKind`. Atuais (0.303.0, as que um pedido novo aceita): observação e monitorização, reflexão e aconselhamento, intervenção direta, adaptações à avaliação (`assessment_adaptations`), comunicação e documentação, outros. **Históricos** (pedidos anteriores, sem correspondência automática, lidos com a designação original): observação, consultoria, apoio, colaboração, apreciação de necessidades pedagógicas. `CHECK` aos onze valores. |
| `kind_other` | A especificação de «Outros» (cifrada, até 120 caracteres, obrigatória nesse tipo; `NULL` nos restantes). Backup v54. |
| `recipient_type` | `member` (um membro nomeado, `recipient_id`), `accompaniers` (a **responsabilidade competente**, `recipient_responsibility` ou qualquer uma) ou `external` (só numa conta pessoal, `external_recipient` cifrado). `CHECK` de coerência. |
| `assignee_id` | Quem respondeu e assumiu o pedido. |
| `purpose`, `observations`, `strategies_tried`, `external_recipient` | Texto livre **cifrado** (`encrypted`). A finalidade é obrigatória na aplicação; a coluna aceita `NULL` porque o encerramento de uma conta pessoal a elimina. |
| `due_on`, `status`, `status_changed_at`, `completed_accompaniment_id` | Prazo pretendido (não anterior a hoje, dia da organização; quem pede pode alterá-lo ou retirá-lo enquanto o pedido não fecha), estado (`CHECK`), quando mudou, e o acompanhamento referido na conclusão. |
| `moment_on`, `moment_starts_at`, `moment_ends_at` | O **momento** do pedido (E14-3, opcional): o dia e, opcionalmente, o intervalo de horas — as duas horas juntas, só com o dia e o fim depois do início (`CHECK` em MySQL). Não anterior a hoje; quem pede define-o, altera-o ou retira-o enquanto o pedido não fecha. |
| `completed_on`, `completed_session_id` | A **concretização** (E14-5, opcional, escrita ao concluir): o dia em que a intervenção ocorreu (não futuro) e uma sessão de apoio de quem concluiu (`timetable_activity_sessions`, `nullOnDelete`). |
| `collaboration_request_events` | Um por transição, por nota de seguimento e por alteração do prazo ou do momento: `type` (lista fechada, `CHECK`; a 0.239.0 acrescenta `commitment_cancelled` e `due_changed`; a migração `2027_01_11_000100` acrescenta `moment_changed`), `from_status`, `to_status`, `actor_id` (o autor; vazio só num restauro sem autor identificado), `note` **cifrada**, `occurred_at`. Nunca se edita nem se apaga. Chave do pedido `restrict`. |

A reversão recusa-se com pedidos gravados (rollback só de código); está na lista `$later` de
`AccompanimentMigrationTest`. A migração da 0.239.0 também lá está, e a sua reversão recusa-se enquanto houver
pedidos ligados a um elemento ou eventos dos dois tipos novos (a lista antiga não os aceitaria); sem eles, retira a
coluna e repõe a `CHECK` anterior.

**A responsabilidade competente — a definição mais pequena coerente.** Não há papéis nem equipas. Um pedido a
`accompaniers` chega a **quem acompanha hoje o aluno** (`Accompaniment::scopeCurrent`) com a responsabilidade
indicada — apoio direto, coadjuvação, tutoria, **direção de turma**, coordenação do plano do aluno, consulta —,
ou com qualquer uma; quem pede nunca é destinatário de si próprio. Resolve-se **a cada pedido**: quem começa a
acompanhar o aluno passa a vê-lo; quem deixa de o acompanhar deixa de o ver. Recusa-se criar um pedido a uma
responsabilidade que ninguém (além de quem pede) detém hoje. Um acompanhamento pode ter **várias**
responsabilidades (§10.11): detém a responsabilidade pedida quem a tem **entre as suas**
(`Accompaniment::scopeHoldingResponsibility`), seja ou não a principal; quem a perde por alteração das
condições deixa de ser detentor dela no pedido seguinte — mesmo mantendo o acompanhamento — e «todos os
detentores» (E14-2) conta só quem a detém nesse momento. **Quem aceita ou propõe uma alternativa assume-o**
(`assignee_id`) e daí em diante é só dele. O «diretor de turma» não existe como papel na organização: é a
responsabilidade `class_direction` de um acompanhamento, e é assim que se lhe dirige um pedido.

**Indisponibilidade e cancelamento num pedido a uma responsabilidade (0.241.0; decisão E14-2).** A
indisponibilidade de um detentor **não fecha o pedido**: fica registada como evento `unavailable`, com o autor e
o motivo e **sem mudança de estado**, e o pedido continua `sent`, por assumir, aberto aos restantes detentores
atuais. Só fecha (`unavailable`) quando **todos os detentores atuais** a tiverem indicado — o evento do último
leva a mudança de estado — ou quando quem pede o retira. O **cancelamento do compromisso** segue a mesma regra: o
pedido volta a `sent`, sem `assignee_id`, e só fecha se já não restar nenhum detentor atual que não se tenha posto
de fora. Num pedido a um **membro nomeado** nada muda: a indisponibilidade e o cancelamento fecham-no.

- **Sem esquema novo.** «Quem já se pôs de fora» são os autores dos eventos `unavailable` e
  `commitment_cancelled` do pedido (`CollaborationRequestAccess::hasDeclined`); nenhuma coluna, nenhum tipo de
  evento e nenhuma migração. O que distingue «um detentor indisponível» de «pedido fechado» é o `to_status` do
  evento (vazio, ou `unavailable`).
- **Quem já se pôs de fora** não volta a responder a esse pedido (403 com o motivo), não o conta na navegação e
  vê-o na lista como «Indicou indisponibilidade». Continua a lê-lo, como qualquer pessoa que escreveu um evento
  num pedido (`hasActed`) — também depois de outro o assumir.
- **Um detentor novo** (que começa a acompanhar o aluno depois) vê o pedido enquanto estiver aberto, porque os
  detentores se resolvem a cada pedido. Um pedido já fechado não reabre com a chegada de um detentor novo; e se
  o único detentor que faltava responder deixar de acompanhar o aluno, o pedido fica aberto até alguém o assumir
  ou quem pede o retirar.
- **Quem pede** vê no histórico quem indicou indisponibilidade ou cancelou, o motivo, e a frase fixa que diz se o
  pedido continua aberto.

**Quem assumiu e perdeu a relação (0.241.0; decisão E14-7).** Quem aceitou um pedido a uma responsabilidade e
deixou de acompanhar o aluno com ela já não responde nem conclui, mas pode ainda **cancelar o compromisso** — e só
isso — enquanto for membro da organização (a pertença é a do inquilino). Depois de responder (`answered`) já não há
compromisso por cumprir, e não há nada a cancelar.

**Sempre sobre um aluno (decisão E14-8).** Não há pedidos «de turma», e não se implementam. O esquema não os
impede no futuro: o contexto de um pedido já é a turma (`context_class_id`) e as regras de quem pede e de quem
recebe decidem-se pelo contexto e pelo destinatário; um pedido sem aluno exigiria tornar `student_id` opcional e
rever a resolução dos detentores, que hoje parte do aluno.

**Estados e transições** (`TransitionCollaborationRequest`, a linha bloqueada durante a transição e a permissão
relida depois do bloqueio):

| De | Gesto | Quem | Para | Nota |
|---|---|---|---|---|
| `sent` | aceitar | destinatário | `accepted` | opcional |
| `sent` | indisponível | destinatário | `unavailable`; num pedido a uma responsabilidade fica `sent` enquanto houver outro detentor atual que não a tenha indicado | **obrigatória** (motivo) |
| `sent` | propor alternativa | destinatário | `alternative_proposed` | **obrigatória** (a proposta) |
| `alternative_proposed` | aceitar a alternativa | quem pede | `accepted` | opcional |
| `accepted` | responder | quem assumiu | `answered` | **obrigatória** (a resposta) |
| `accepted` | cancelar o compromisso | quem assumiu (também depois de deixar de acompanhar o aluno) | `unavailable`; num pedido a uma responsabilidade volta a `sent`, por assumir, enquanto houver outro detentor atual que não se tenha posto de fora | **obrigatória** (motivo); evento `commitment_cancelled` — quem pede vê-o na lista e no histórico |
| `answered` | concluir | quem assumiu | `completed` | opcional; pode referir um acompanhamento **vigente** de quem conclui ao mesmo aluno, a **data** em que a intervenção ocorreu e uma **sessão de apoio** sua (E14-5) |
| qualquer exceto `completed`/`withdrawn` | retirar | quem pede | `withdrawn` | opcional |
| `sent`, `alternative_proposed`, `accepted`, `answered` | nota de seguimento | quem pede | (não muda) | **obrigatória** |
| qualquer que não esteja fechado (também `prepared` e os externos) | alterar ou retirar o prazo | quem pede | (não muda) | sem texto livre: evento `due_changed` com uma frase **determinística** («Prazo alterado de … para …», «Prazo definido: …», «Prazo retirado (era …)»), que as duas partes leem no histórico |
| qualquer que não esteja fechado | definir, alterar ou retirar o momento | quem pede | (não muda) | sem texto livre: evento `moment_changed` com uma frase determinística («Momento definido: …», «Momento alterado de … para …», «Momento retirado (era …)») |
| `prepared` → `sent` → `answered` → `completed` | marcar enviado / resposta recebida / concluído | quem pede (externo) | | opcional; ao marcar concluído, a data da intervenção (e a sessão de apoio, nas mesmas condições de concluir) |

Cancelar o compromisso só existe em `accepted`: depois de respondido, conclui-se. O prazo novo não pode ser
anterior a hoje (dia da organização, relido com a linha bloqueada) nem igual ao que o pedido já tem; o resto do
conteúdo continua a não se editar. Os dois gestos passam pela mesma rota e pelas mesmas regras — 404 a quem não é
parte, 403 com o motivo a quem é parte e não o pode fazer agora — e quem deixou de lecionar a turma, ou de
acompanhar o aluno, deixa de os poder fazer como qualquer outro.

A contagem da navegação são os pedidos `sent` por assumir a que o utilizador pode responder e as alternativas
propostas aos pedidos dele (com o contexto ainda em vigor). Os compromissos em curso não contam: estão na
página, à parte.

**Prazos como pendência derivada (0.239.0) — sem lembretes.** Nada se guarda e nada se envia: nem email, nem
notificação, nem alteração à contagem da navegação. Num pedido **que ainda não fechou** e tem prazo, o servidor
calcula, com o dia da organização (`Organization::today()`), uma etiqueta — «Prazo ultrapassado», «Prazo hoje»,
«Prazo amanhã» ou «Prazo em N dias» (até 7) — que aparece nas listas e na página do pedido, a quem pede e a quem
recebe. **Ordem das listas:** os pedidos com essa etiqueta sobem ao topo, do prazo mais antigo para o mais
distante; todos os outros ficam como sempre estiveram, pelos de movimento mais recente (um prazo distante não
altera a ordem). Na «Visão geral» (§10.13) há uma pendência **só com contagens** — os compromissos que o
utilizador assumiu (`accepted`, `answered`) com o prazo nos próximos 7 dias ou ultrapassado, e os pedidos seus
ainda abertos com o prazo ultrapassado —, nunca com alunos nem texto, também para quem pede a partir de uma
turma e não acompanha ninguém (`CollaborationRequestAccess::deadlineCounts`).

**Articulação com a avaliação (0.239.0)** (product-direction §1.3, ponto 5, e §1.6). O aviso de adaptações de um
elemento de avaliação (formulário e grelha; `AssessmentAdaptations`, só designações) passa a poder trazer, por
aluno com adaptações individuais, a ligação **«Pedir colaboração»** e o estado dos pedidos que **quem vê** já fez
a partir desse elemento (`ElementCollaboration`).

- **É uma sugestão, nunca uma condição.** A adaptação aplica-se haja ou não pedido e seja qual for a resposta; a
  frase que o diz acompanha a sugestão, o formulário e o pedido. Um pedido indisponível, retirado ou inexistente
  não muda o aviso.
- **O servidor decide.** A ligação existe para quem pode pedir com **essa turma como contexto** — a regra única
  de `CollaborationRequestAccess` (leciona-a sem ser observador, turma não arquivada, aluno com inscrição ativa) —
  e com a área concedida. Sem a área, o aviso fica exatamente como era e não serve nenhuma identificação nova do
  aluno; um observador vê o aviso de sempre.
- **O formulário** recebe `turma` e `elemento`, e valida que o elemento é dessa turma, não está anulado e que quem
  pede o pode ver (qualquer outro é ignorado na abertura e recusado na gravação). Pré-seleciona o tipo
  «articulação para aplicação de adaptações à avaliação», propõe o início da finalidade — texto determinístico,
  sem IA, só com o título e a data do elemento (desde a 0.335.12, sem as designações das adaptações do aluno, que são informação reservada; quem pede vê a origem numa linha só sua e edita o texto) — e o
  prazo igual à data do elemento, quando ainda não passou.
- **Depois de pedir**, o aviso mostra a quem pediu a fase e o estado de cada pedido seu ligado ao elemento, com a
  ligação para o abrir — nunca texto livre, nunca os pedidos de outro professor. Enquanto tiver um pedido aberto
  para esse aluno e esse elemento, «Pedir colaboração» dá lugar a «Ver pedido» (não é uma unicidade imposta: é só
  o que a interface oferece).
- **Conta pessoal:** o mesmo percurso prepara um pedido externo (`prepared`), sem regras novas.

**Quem** (`CollaborationRequestAccess`, um só sítio; `CollaborationRequestPolicy`; 404 a quem não é parte,
nunca 403; 403 com o motivo a quem é parte mas não pode fazer aquele gesto agora):

| Ator | Criar sobre o aluno | Ler o pedido | Agir |
|---|---|---|---|
| Professor da turma (titular ou coprofessor) | Sim, com a turma como contexto | Só os seus | Os gestos de quem pede, enquanto leciona a turma sem ser observador |
| Quem acompanha hoje o aluno | Sim, com o acompanhamento como contexto | Os seus; os dirigidos à sua responsabilidade enquanto por assumir; os que assumiu | Idem, enquanto o acompanhamento vigora |
| Membro nomeado destinatário | Não (se não tiver outra relação com o aluno) | O que lhe foi dirigido | Os gestos de quem recebe, enquanto é membro |
| Observador da turma, outro professor que não é parte, responsável da organização, membro sem relação, outra organização | Observador e sem relação: não (404) | Não (404) | Não |

**Sem acesso novo ao aluno** (`StudentReadingTable::COLLABORATION_REQUESTS` e
`COLLABORATION_NO_NEW_ACCESS`, ambas negadas às relações com o aluno: lê-se por ser **parte**). Quem recebe lê o
conteúdo do pedido, os eventos, a **identificação do aluno** e o **rótulo do contexto** (turma e disciplina, ou
«Acompanhamento — responsabilidade»). A ficha, o horário, as medidas, os resultados e os registos continuam a
decidir-se em `StudentAccess` (404 a um destinatário sem relação); a ligação ao aluno só aparece a quem já o
acompanha. **Deixar de lecionar a turma, terminar o acompanhamento, o fim passar ou sair da organização corta as
ações novas no pedido seguinte** (sem cache); a história e a autoria ficam: quem pede e quem assumiu continuam a
ler, quem detinha a responsabilidade sem ter respondido deixa de ver.

**Conta pessoal.** Não se presume instituição: o destinatário é sempre **alguém de fora**, em texto livre
cifrado (`external`). O pedido nasce `prepared`; a página mostra o **texto preparado** (composto no navegador,
sem IA, só com o que quem pede escreveu, `composeRequestText`) para copiar ou imprimir, e o seguimento marca-se à
mão. **A aplicação não envia nada.** Numa instituição não há pedidos externos (decisão desta versão: a
articulação interna é entre membros; ver «Questões em aberto»).

**Interface.** Separador «Pedidos» na área (Recebidos / Enviados; numa conta pessoal só a lista própria), com a
fase de cada pedido em etiqueta e sem texto livre na lista; «Novo pedido» escolhe entre os alunos que quem pede
já alcança; o formulário abre-se da ficha do aluno acompanhado («Pedir colaboração»), da «Evolução do aluno» de
uma turma (só com a área e para quem a leciona sem ser observador), de uma medida viva nas «Medidas do
acompanhamento» (pré-preenche o tipo e o início da finalidade) e do aviso de adaptações de um elemento de
avaliação (0.239.0). Alvos de 44 px; títulos de página genéricos.

**Sem fugas laterais.** Nada em emails, notificações com conteúdo, pesquisa global, títulos de página nem em
qualquer `AiContext` (`AccompanimentAiExclusionTest`). Auditoria só com ids e códigos:
`collaboration_request.created` (tipo, tipo de destinatário, contexto, se tem prazo, momento ou medida, se partiu
de um elemento de avaliação e o id desse elemento), `collaboration_request.transitioned` (gesto, de/para, se tem
nota, acompanhamento referido; ao concluir, a data da concretização e o id da sessão referida),
`collaboration_request.followed_up`, `collaboration_request.due_changed` (se ficou com prazo; nunca as datas nem
texto) e `collaboration_request.moment_changed` (se ficou com momento e com horas; nunca as datas).

**Portabilidade e fim de vida.** Esquema de backup **v42** ([backup-schema.md](backup-schema.md)): só os pedidos
**externos** do exportador, com os eventos; restauro só numa conta pessoal, na mesma conta, com ulids remapeados
quando preciso e sem referências partidas; numa instituição não se restauram, e os pedidos internos não viajam.
A **v44** (0.239.0) não acrescenta campos: os eventos passam a poder ser `due_changed`, um valor novo num campo
que já existia — por isso a versão sobe e o código anterior recusa o ficheiro, em vez de descartar o evento em
silêncio. A ligação a um elemento de avaliação **não viaja**, como a ligação a uma medida.
A **v46** (E14-3, E14-5) acrescenta aos pedidos externos o momento (`moment_on`, `moment_starts_at`,
`moment_ends_at`) e a data da concretização (`completed_on`), e os eventos `moment_changed`; a sessão de apoio
referida na conclusão **não viaja**. (A v45 está reservada para outra alteração.)
No encerramento de uma **conta pessoal** perdem os textos e fica o esqueleto; numa **instituição** ficam como
estão.

**A entrada «Colaboração» e as capacidades (0.242.0; decisão E14-1).** Os pedidos deixaram de viver dentro da
área «Educação Especial e Inclusão»: têm uma entrada própria no menu, **«Colaboração»**, e duas capacidades no
catálogo de módulos. A área continua a mostrá-los no seu separador «Pedidos», que leva ao mesmo sítio.

| Capacidade | Planos | O que permite |
|---|---|---|
| `collaboration` | Base, Pro, Institucional | Ver a entrada «Colaboração»; receber e responder a pedidos; acompanhar compromissos; seguir os pedidos próprios; e a **modalidade individual** — numa conta pessoal, preparar um pedido externo e registar o seguimento à mão. |
| `collaboration_initiate` | Pro, Institucional | Iniciar pedidos diretos a outros profissionais: numa instituição, a um membro ou a uma responsabilidade. |

- **Quem cria** (`CollaborationRequestAccess::mayCreateRequests`): numa conta pessoal basta `collaboration` (o
  pedido é sempre externo); numa instituição é preciso `collaboration_initiate`. Sem ela, a instituição recebe,
  responde e segue os pedidos que já existem, e «Novo pedido» e as sugestões contextualizadas não aparecem (as
  rotas de criação respondem 403 com o motivo).
- **O contexto «turma» não exige a área EE/Inclusão**; o que nasce de um acompanhamento continua a exigi-la
  (`areaGranted`): o contexto «acompanhamento» de quem pede e os pedidos dirigidos a quem acompanha o aluno. Sem
  a área, ninguém detém uma responsabilidade, o formulário só oferece as turmas e um membro nomeado, e quem só
  alcançava o aluno pelo acompanhamento não pede.
- **Pontos de entrada contextualizados**, todos mantidos: a ficha do aluno acompanhado e as medidas do
  acompanhamento (dentro da área), a «Evolução do aluno» e o aviso de adaptações de um elemento de avaliação
  (agora para quem tem a capacidade, com ou sem a área).
- **A contagem** (`collaborationRequestsAwaiting`) passa para a entrada «Colaboração» e só é partilhada com a
  capacidade `collaboration`.
- **Nada muda em quem lê:** «ler por ser parte», 404 a quem não é. O módulo `accompaniment` continua fora dos
  planos, por concessão.

**Como as capacidades chegam a quem já tem um plano** (ADR-0008, adenda de 2026-12-12). Uma versão de plano
publicada é imutável e cada subscrição fica na versão que contratou. A migração de dados
`2026_12_29_000100_publish_collaboration_capabilities` acrescenta as duas chaves ao catálogo e publica a **versão
seguinte** de cada plano (a composição anterior mais as chaves que lhe cabem); não altera nenhuma versão
publicada e não move nenhuma subscrição. Quem contratou uma versão anterior recebe-as pela regra de
`App\Support\Entitlements\ExtendedToEarlierVersions`: `Entitlements` junta à composição contratada as
capacidades **nomeadas nessa classe** que a versão corrente do mesmo plano inclui. Só acrescenta, só para a
subscrição em vigor (ou suspensa, em leitura), e nunca reinterpreta a história.

**Horário, calendário e concretização (E14-3 a E14-5; decisões de 2026-12-12).** Migração aditiva
`2027_01_11_000100_add_moment_and_completion_to_collaboration_requests`: só colunas nulas e um tipo de evento a
mais; não escreve nada nos pedidos que já existem (ficam sem momento e sem concretização registada). A reversão
recusa-se enquanto houver um momento, uma concretização ou um evento `moment_changed` gravados (rollback só de
código); está na lista `$later` de `AccompanimentMigrationTest`.

- **O momento (E14-3).** Um pedido pode ter um **momento**: o dia e, se quem pede quiser, o intervalo de horas
  — no formulário («Mais») e no gesto «Alterar o momento», como o prazo. Um pedido que parte de um elemento de
  avaliação propõe o **dia do elemento** (se ainda não passou) e as horas da **primeira aula dessa turma nesse
  dia** (o horário de quem pede, que a leciona); o elemento não tem hora própria. Quem pede edita ou apaga.
- **O aviso de horário, só para quem recebe.** Quem recebe um pedido com momento (o membro nomeado, quem detém a
  responsabilidade enquanto por assumir, quem o assumiu), num pedido ainda aberto, vê na página do pedido o que
  **o seu** horário tem nesse momento — as aulas das turmas que leciona **sem ser observador** (as materializadas e
  as ocorrências do horário por abrir, `ScheduleOccurrences`) e as «outras atividades», entre elas os apoios
  (`ActivityOccurrences`); sem horas, o dia inteiro. Só a turma ou a espécie da atividade e as horas, nunca o
  título livre de uma atividade (`CollaborationMomentSchedule`). **É um aviso, nunca uma recusa.** Diz também
  quando não há nada. **Quem pede nunca vê o horário de quem recebe** — ver o horário de um colega é uma leitura
  nova entre profissionais, não aprovada —, e a página de quem pede não leva aviso nenhum.
- **O calendário (E14-4, informação derivada).** Ver §10.9: os compromissos (`accepted`, `answered`, em que quem
  assumiu ainda pode agir) e os pedidos próprios abertos com dia aparecem no calendário e no Painel, no dia do
  momento ou, sem ele, do prazo — lidos dos pedidos, sem acontecimentos guardados, sem aluno nem texto.
- **A concretização (E14-5).** Ao **concluir** (e ao **marcar concluído** um pedido externo) pode indicar-se a
  **data** em que a intervenção ocorreu (não futura, dia da organização) e, a quem acompanha **hoje** o aluno com
  a área «Educação Especial e Inclusão», uma **sessão de apoio sua**: de um apoio a alunos, realizada (não «não
  realizada»), já ocorrida e com o aluno entre os participantes. Qualquer outra responde «A sessão de apoio
  indicada não existe.». Continua a não criar nada. As duas partes leem a data; **quem pede** lê só
  «Concretizado numa sessão de apoio», sem a abrir nem ver o dia, as horas ou o título; quem concluiu lê a
  espécie, o dia e as horas da sua sessão.

**Colaboração direta entre contas pessoais (0.254.0; implementada e DESLIGADA por chave).** Desenho e condições
de ativação em [colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md) (secções 9 e 12). A
chave `lapis.personal_collaboration_enabled` (`LAPIS_PERSONAL_COLLABORATION_ENABLED`) é falsa por omissão e está
desligada em produção: sem ela, as rotas respondem 404, nada aparece na navegação nem nos dados partilhados, nenhum
email sai, e as tabelas existem vazias.

- **O pedido entre contas não pertence a nenhuma organização.** É um **envelope**
  (`direct_collaboration_requests` e `direct_collaboration_request_events`, sem `organization_id`, como os pedidos de
  suporte) entre duas pessoas ligadas por uma **relação de colaboração** (`collaboration_relationships`), que nasce de
  um **convite** aceite (`collaboration_invitations`, por endereço ou por código) e acaba pelo termo de qualquer das
  duas ou por um **bloqueio** (`collaboration_blocks`). Preferências por pessoa em `personal_collaboration_settings`, entre elas a autorização para
  ser encontrado **pelo nome** (0.271.0, desligada por omissão); um convite feito a partir dessa pesquisa leva `by_name`.
  Migração aditiva `2027_01_20_000100_create_personal_collaboration_tables`: só cria tabelas, CHECK em MySQL (estados,
  canais, par ordenado, relação em vigor ⇔ `active_key`, tipos e estados dos pedidos e dos eventos); a reversão
  recusa-se com dados.
- **Isolamento.** O envelope não tem nenhuma chave para alunos, turmas, acompanhamentos ou organizações; guarda só o
  que foi escrito para as duas partes lerem, cifrado. Só elas o leem (`DirectCollaborationAccess`; 404 a todos os
  outros, ao responsável de uma instituição e ao suporte em sessão de acompanhamento). Nenhum acesso novo a dados de
  alunos de nenhuma organização.
- **O mesmo mecanismo.** Os tipos, os estados e os eventos são os dos pedidos internos (com um valor novo de evento,
  `student_changed`, que nunca aparece num pedido interno nem no seu restauro), os gestos os de um pedido a um membro
  nomeado (sem responsabilidade competente; o momento e o aviso de horário chegaram na 0.260.0) e as páginas as mesmas: a lista
  «Colaboração» e a página do pedido. Numa conta pessoal, com a chave ligada, a entrada ganha os separadores
  «Pedidos» e «Colegas».
- **O aluno é opcional.** Quando existe, é só a **identificação mínima** que quem pede escreveu (`student_label`,
  ≤60 carateres, cifrada) — a aplicação propõe as iniciais e a turma de um aluno das suas turmas, e quem pede edita,
  reduz ou retira, antes e depois de enviar.
- **Planos** lidos da conta pessoal de cada pessoa: `collaboration` aceita, recebe, responde e **propõe
  alternativas**; `collaboration_initiate` convida e inicia. Planos e versões não mudaram.
- **Avisos por email sem conteúdo** (convite, pedido, resposta), só a contas existentes com o endereço verificado e
  os avisos ligados. Contagem na navegação (`personalCollaborationAwaiting`), só numa conta pessoal.
- **Fim de vida.** O encerramento de uma conta termina as relações, elimina os convites, os bloqueios e as
  preferências, e apaga o texto que ela escreveu nos envelopes (fica o esqueleto). A exportação pessoal (esquema
  **v47**) leva os pedidos diretos em que participou, como registo só de leitura — o restauro não os recria.
  `collaboration:sweep-invitations` (diário) expira os convites ao fim de 14 dias e elimina-os 30 dias depois.
- **Nos contextos de origem (0.260.0).** O formulário de pedido a partir de um aluno
  (`collaboration/RequestForm`, as mesmas rotas `alunos/{student}/pedidos…`) ganha, a trabalhar na conta pessoal com a
  chave ligada e `collaboration_initiate`, o destinatário **«Colega no Lapispro»** ao lado do **externo**; numa
  instituição ficam os destinatários institucionais. O pedido a um colega é o pedido direto de sempre, composto do
  contexto (identificação mínima proposta, editável e retirável; finalidade, tipo, prazo e **momento**), com a
  pré-visualização do que o colega lê. A **ligação local** (`direct_collaboration_request_links`: `organization_id`,
  o pedido, `student_id`, `intervention_id` e `instrument_id` nulos) vive só na organização de quem pede e só ele a
  lê — nos contextos de origem (aviso de adaptações do elemento, «Evolução do aluno», ficha do aluno acompanhado,
  medidas do acompanhamento) e na página do pedido. O envelope ganhou o **momento** (`moment_on`,
  `moment_starts_at`, `moment_ends_at`, CHECK em MySQL): o compromisso de quem assumiu e os pedidos abertos de quem
  pede entram no calendário e no Painel (informação derivada, só na conta pessoal), e o **aviso de horário** é só
  do destinatário, do seu horário. Desde a 0.262.0, quem pede altera ou retira o momento enquanto o pedido está
  aberto (`change_moment`, evento `moment_changed`; CHECK alargado em
  `2027_02_01_000100_allow_moment_changed_on_direct_collaboration_events`), e as medidas **da turma** também têm «Pedir
  colaboração» e o estado dos pedidos de quem vê (`MeasureCollaboration`): sempre sobre um aluno, nunca a partir de
  uma medida para toda a turma. Migração aditiva `2027_01_30_000100_link_direct_collaboration_requests_to_contexts`
  (não escreve em dados existentes; a reversão recusa-se com dados). Exportação **v49**: o momento viaja; a ligação
  local não.

**Rotas.** `/colaboracao/pedidos` (lista), `pedidos/novo` (escolher o aluno), `alunos/{student}/pedidos/novo` e
`alunos/{student}/pedidos` (criar), `pedidos/{collaborationRequest}` (ler) e `pedidos/{collaborationRequest}/eventos`
(gestos) — todas atrás de `module:collaboration`, inventariadas em `AccompanimentRoutesAreClassifiedTest` (levam
um aluno ou um pedido) e percorridas em `CollaborationRequestRouteMatrixTest` e, por plano, em
`CollaborationCapabilityMatrixTest`. Os endereços anteriores (`/acompanhamento/pedidos…` e
`/acompanhamento/alunos/{student}/pedidos…`) reencaminham para os novos, com os mesmos parâmetros (307 num
pedido que não seja de leitura).

**Questões em aberto** (para decisão de produto):

- Um pedido a uma responsabilidade cujos detentores mudam depois de alguns se terem posto de fora pode ficar
  aberto sem ninguém que lhe possa responder (até chegar um detentor novo ou quem pede o retirar), e um pedido já
  fechado não reabre com um detentor novo. Pode preferir-se avisar quem pede no primeiro caso.
- Pedidos externos numa instituição (por exemplo, a um serviço de fora da escola) não existem nesta versão.
- O conteúdo do pedido não se edita depois de criado; acrescenta-se uma nota de seguimento, ou retira-se e
  cria-se outro.
- Prazos: desde a 0.239.0 o prazo é uma pendência derivada (etiqueta nas listas e no pedido, contagem na «Visão
  geral»); continua **sem lembretes** — nada é enviado nem agendado.
- A ligação de um pedido a uma medida ou a um elemento de avaliação não viaja no backup pessoal.
- A sugestão a partir do elemento de avaliação só existe para as adaptações **individuais** de um aluno; uma
  adaptação da turma inteira não sugere um pedido (decisão E14-8: o pedido é sempre sobre um aluno).
- As ligações «Pedir colaboração» na ficha do aluno acompanhado e nas medidas do acompanhamento aparecem a
  quem tem a área EE/Inclusão sem verificar a capacidade de iniciar pedidos: numa instituição sem
  `collaboration_initiate` levam a uma recusa com o motivo. Pode preferir-se escondê-las.
- A distribuição das duas capacidades pelos planos é a orientação comercial de 2026-12-12, declarada revisível.
- O aviso de horário só aparece na página do pedido; a lista «Recebidos» não diz que um pedido coincide com o
  horário de quem o lê. As sessões registadas fora do dia da atividade (reagendadas) não entram no aviso.
- Um pedido sem momento nem prazo não tem lugar no calendário; os pedidos recebidos e ainda por assumir também
  não (não são um compromisso de ninguém).

### 10.24 Banco de recursos e estratégias (E13, EE17, primeira versão)

Uma **biblioteca pedagógica pessoal** de quem acompanha — estratégias, atividades, materiais, ligações e
referências externas, modelos — para reutilizar no diário e nos objetivos, com a partilha **opcional** com a
escola numa instituição. **Evolui a biblioteca que já existia** em vez de criar outra: a área «Biblioteca» do
Acompanhamento junta, em secções, os **recursos e estratégias** (`/acompanhamento/biblioteca`), os **partilhados
na escola** (`/acompanhamento/biblioteca/escola`, só numa instituição) e as **etiquetas do diário**
(`/acompanhamento/etiquetas`, §10.16), com os mesmos padrões de favoritos e de pesquisa.

**Não é sobre alunos.** Um recurso serve qualquer aluno; nenhum campo leva dados de um aluno (a interface di-lo
no formulário). **Sem ficheiros nem anexos**: a aplicação nunca guarda o ficheiro nem copia conteúdo externo —
regista a ligação (só `http`/`https`, aberta noutra janela com `rel="noopener noreferrer"`) e a **fonte ou autoria**
e a **nota de licença** que o próprio escreve (direitos de autor: refere-se e liga-se ao original).

| Tabela / coluna | Notas |
|---|---|
| `pedagogical_resources` | De **uma pessoa** numa organização (`user_id`, `organization_id`, `restrict`). `kind` (`PedagogicalResourceKind`: estratégia, atividade, material, ligação ou referência externa, modelo; `CHECK` em MySQL), `title` (150; obrigatório na aplicação, `NULL` só depois do encerramento de uma conta pessoal), `description` (2000), `url` (2048; `CHECK` http/https em MySQL e validação no pedido e no restauro), `source` e `licence_note` (300). `shared_at` (partilhado com a organização; `NULL` = privado, por omissão), `archived_at` (arquivar nunca apaga). Texto em claro, como as etiquetas do diário e a biblioteca pedagógica: é vocabulário de trabalho, não um registo sobre um aluno. |
| `pedagogical_resource_tags` | A organização por **facetas** (`PedagogicalResourceFacet`): `area` (a lista `GoalArea` dos objetivos e do diário), `need` (necessidade pedagógica — sugestões das dificuldades da biblioteca pedagógica, `ReportLibraryEntry`), `competence`, `objective` (o objetivo pedagógico que serve, nunca o de um aluno) e `free` (etiqueta livre: DUA, pictogramas, rotinas…). Até 10 por faceta, 60 caracteres. **Não há faceta nem filtro de diagnóstico.** Recurso `cascade`. |
| `pedagogical_resource_favourites` | Favorito por pessoa e organização — também num recurso partilhado por um colega. Configuração pessoal. |
| `student_goal_resources` | A **referência** a um recurso num objetivo individual (§10.15), com `added_by`. Objetivo `cascade`, recurso `restrict`. |
| `timetable_activity_session_resources` | A referência a um recurso numa sessão do diário (§10.16). Sessão `cascade` (como as etiquetas), recurso `restrict`. Uma sessão só com recursos conta como «com registos». |

**Quem lê o quê** — `PedagogicalResourcePolicy`, `PedagogicalResourceLibrary`, `PedagogicalResourceLinks`; linhas
`RESOURCES_*` de `StudentReadingTable`, um teste por tipo:

| Informação | Dono | Colega da mesma instituição | Quem lê o objetivo por inteiro | Professor da turma | Responsável |
|---|---|---|---|---|---|
| Recurso privado, na biblioteca | Lê e escreve | **404** | — | — | **404** |
| Recurso partilhado com a escola, na biblioteca | Lê e escreve (e deixa de partilhar) | Lê (só leitura, com o nome do autor), favorito, refere; alterar → 403 | — | — | Lê, como qualquer membro |
| Recurso referido num objetivo (`RESOURCES_GOAL_REFERENCES`) | — | — | **Título, tipo e ligação**, por causa da referência, mesmo que o recurso seja privado de um colega; nunca a descrição, a fonte nem as etiquetas | **Não** (nem num objetivo partilhado) | Não (404 ao objetivo) |
| Recurso referido numa sessão (`RESOURCES_SESSION_REFERENCES`) | Lê (o autor da sessão) | — | Não (lê a fatia do aluno, não o registo) | Não | Não |

Quem lê o objetivo por inteiro é quem acompanha hoje o aluno (objetivo ativo) ou o autor (na história) — as
regras `GOALS_*` de sempre; a história de outro autor não mostra as referências. Outra organização: 404 sempre
(âmbito global).

**Referir** (partilha contextual). No formulário do objetivo («Recursos da biblioteca», nos detalhes) e no do
diário (`SupportSessionForm`, o mesmo do Horário e de Aulas e Sumários), um seletor pede a biblioteca **só quando
se abre** (`GET /acompanhamento/biblioteca/opcoes`, favoritos primeiro) — as páginas não a trazem. Pode referir-se
um recurso **do próprio** ou **partilhado com a escola**, por arquivar; um privado de outra pessoa, desconhecido,
de outra organização, ou arquivado e ainda não referido ali responde «O recurso indicado não existe.» e nada se
grava (o objetivo valida as referências antes de se gravar). Uma referência que **já estava** fica, seja qual for
o estado do recurso: uma colega que guarda o objetivo mantém a referência privada da autora, mas não acrescenta
outra. **Antes de confirmar** um recurso **privado** num objetivo, a interface diz que quem lê o objetivo passa a
ver o título, o tipo e a ligação (e que a descrição, a fonte e as etiquetas continuam só do dono); numa sessão, que
só o autor lê, não há aviso. **Retirar a referência** acaba com a leitura no pedido seguinte; **arquivar** o recurso
mantém as referências legíveis como história (marcadas «arquivado»), mas um arquivado não se refere de novo;
**deixar de partilhar** não retira as referências que colegas já fizeram. Pedido: `resources[]` (ulids; ausente =
não mexer) no objetivo (`StudentGoalRules`) e na sessão (`ActivitySessionRequest`; `prohibited` pelas rotas das
«outras atividades» do módulo das aulas).

**Partilhar com a escola** é um gesto expresso do dono, recurso a recurso, só numa **instituição** (numa conta
pessoal recusa-se: não há com quem); privado por omissão, e nada privado se partilha sozinho. Arquivar deixa de
partilhar; reativar volta privado. Os colegas veem «Partilhados na escola» (só os de outros autores; os do próprio
ficam em «Os meus», marcados).

**Pesquisa e filtros** (`?q=`, `tipo`, `area`, `etiqueta=faceta:valor`, `favoritos=1`), sempre dentro do que quem
lê pode ler: título, descrição e etiquetas; favoritos primeiro, depois por título; até 200 por página (a pesquisa
encontra os outros). Um número constante de consultas, seja qual for o número de recursos. No máximo 500 recursos
por pessoa e organização; até 20 referências por objetivo ou sessão.

**Portabilidade e fim de vida.** Esquema de backup **v43** ([backup-schema.md](backup-schema.md)): os recursos do
exportador (com etiquetas, favorito, arquivado e partilhado) e as referências a eles nos objetivos e sessões dele;
restauro só numa conta pessoal, na mesma conta, sem duplicar; uma referência só volta com o recurso **e** o alvo.
No encerramento de uma **conta pessoal** os recursos perdem o texto (título, descrição, ligação, fonte, licença e
etiquetas) e ficam arquivados e privados — as referências ficam como esqueleto; os favoritos saem em **todas** as
organizações. Numa **instituição** os recursos ficam como estão, com a autoria e a partilha que o autor escolheu
(podem estar referidos em objetivos de alunos da organização).

**Sem fugas laterais.** Nada disto entra em IA (`AccompanimentAiExclusionTest` cobre as tabelas e o modelo novos),
emails, notificações, pesquisa global nem títulos de página («Biblioteca»). Auditoria sem texto:
`pedagogical_resource.created` (tipo, número de etiquetas, se tem ligação), `.updated` (só os nomes dos campos),
`.archived`, `.restored`, `.shared`, `.unshared`; `student_goal.resources_changed` (contagens acrescentadas e
retiradas); nas sessões, a contagem `resources`. Rotas atrás de `module:accompaniment`, classificadas em
`AccompanimentRoutesAreClassifiedTest`; a matriz dos atores está em `PedagogicalResourceRouteMatrixTest`.

**Proposta (não implementada): biblioteca institucional curada.** Hoje a partilha é de pessoa para a escola, sem
curadoria. Uma biblioteca institucional — a seleção que a escola recomenda — poderia assentar no que existe sem
mudar a regra «nada privado se partilha sozinho»:

- **Quem cura**: uma competência própria, `PedagogicalResourcePolicy::curate`, por omissão o responsável da
  organização, delegável (como a atribuição de acompanhamentos, incremento K) a uma equipa (por exemplo, a EMAEI
  ou a coordenação da Educação Especial).
- **Como entra**: o autor **propõe** um recurso já partilhado; quem cura **aprova** ou **devolve** com uma nota.
  A aprovação **copia** o recurso para um registo institucional (dono: a organização, com `approved_by`,
  `approved_at` e a referência ao original), para que o autor possa continuar a editar o seu sem mudar o
  aprovado; uma revisão do original propõe-se de novo.
- **Leitura**: uma secção «Biblioteca da escola», só leitura para todos os membros, separada de «Partilhados na
  escola»; as referências a um recurso aprovado sobrevivem à saída do autor.
- **Fim de vida**: retirar da biblioteca institucional arquiva (nunca apaga), e o backup institucional — não o
  pessoal — leva-a.

**Questões em aberto** (para decisão de produto):

- Os professores da turma não veem os recursos referidos num objetivo, mesmo partilhado («estratégias» partilhadas
  são o texto do objetivo). Mostrar-lhes o título e a ligação dos recursos de um objetivo partilhado seria uma
  linha nova de `StudentReadingTable`.
- Quando um membro sai de uma instituição, os seus recursos partilhados continuam partilhados (com a autoria). Pode
  preferir-se que deixem de o ser, ou que passem a uma biblioteca institucional curada.
- O seletor oferece até 40 recursos por pesquisa; uma biblioteca grande pode pedir paginação.

### 10.25 Unificação de alunos (registos duplicados)

Um professor que registou um aluno em EE/Inclusão (um `Student` sem turma, com acompanhamento, medidas, objetivos) e
depois o criou numa turma ficou com **dois `Student` para a mesma pessoa**. Há agora um mecanismo para os unir, **sem
sistema paralelo** de alunos e **sem nunca unir nem apagar automaticamente**: a aplicação sugere, o utilizador revê e
confirma. A prevenção ao criar é de outro ramo; isto trata o que já existe.

- **Regra de semelhança**: uma só (`App\Support\Students\StudentLikeness`: `SAME` e `SIMILAR`), partilhada com a prevenção.
  Dois n.os de processo, ou duas datas de nascimento, diferentes são duas pessoas, seja qual for o nome.
- **Quem pode**: numa conta pessoal, o dono; numa instituição, só o responsável da organização (`StudentPolicy::merge`,
  404 aos outros: um professor não une alunos de colegas). Recusa-se durante uma sessão de suporte. Os dois registos são
  da organização corrente; outra organização é 404.
- **Ecrãs** (fora do gating de módulo, para servir quem só usa EE/Inclusão): `/alunos-duplicados` lista os pares
  prováveis (`FindPossibleDuplicateStudents`) e deixa escolher à mão outros dois; `/alunos-duplicados/rever` mostra lado
  a lado o que cada registo tem (contagens, nunca conteúdo), o que fica, o que passa, o que pede atenção e o que impede.
  «Unir os dois registos» é a única ação que une; diz que **não se desfaz no ecrã**. A lista é limitada (agrupa por
  primeira letra antes de comparar, teto de comparações) e a ligação discreta nos ecrãs «Alunos» e «Alunos
  acompanhados» carrega a contagem em prop diferida. Um par SIMILAR com os dois ativos na mesma turma não se sugere.
- **Comparação de duplicados**: as fichas aparecem uma só vez por grupo de sugestões cruzadas, mas a revisão,
  o registo sugerido para manter e a marcação «São alunos diferentes» continuam sempre restritos a um par real.
  A ligação A/B e B/C não sugere por si A/C e nunca há ação «unir grupo». Os cartões distinguem inscrições
  ativas, histórico sem inscrição ativa e ausência de turmas; estar sem turma não é evidência de duplicação.
- **Prevenção ao criar**: a inscrição em turma e o acompanhamento mostram os alunos parecidos disponíveis no
  contexto, dando a opção de reutilizar a ficha ou criar outra se for uma pessoa diferente. O aviso não bloqueia
  a criação de um homónimo nem revela fichas de outra organização.
- **«São alunos diferentes»**: `student_distinctions` (par ordenado, uma linha por par). O par deixa de ser sugerido. Ao
  unir, os pares do absorvido passam para o que fica e o par entre os dois sai.
- **O que a união faz** (`App\Actions\Students\MergeStudents`, numa transação, com a organização e os dois alunos
  bloqueados por ordem de id): move tudo o que aponta para `students.id` do registo B para o A, por `DB::table()` (inclui
  eliminações lógicas, não dispara eventos nem toca em `updated_at`, autoria ou ids/ulids); apaga o B, já vazio. Se uma
  chave não prevista impedir de apagar o B, tudo reverte. O inventário vive em `StudentReferences` e um teste lê o
  esquema e falha se aparecer uma tabela que a união não conhece.
- **Identificação**: fica o nome escolhido (sugere-se o mais completo); n.º de processo, data de nascimento e fotografia
  preenchem-se onde faltarem; em conflito fica o do A e o impacto di-lo. O índice cego acompanha o nome. O ficheiro da
  fotografia do B (só se ambos tinham) apaga-se depois do *commit*.
- **Mesma turma nos dois**: datas diferentes e no máximo uma ativa coexistem (histórico de reentrada). Duas ativas, ou
  a mesma data: se uma inscrição não tem história nenhuma (`EnrollmentHistory::blocking` e o que só sai com confirmação)
  sai com o que `EnrollmentHistory` diz que sai com ela; se ambas têm, **recusa-se** (qual turma, o quê), sem fundir notas.
- **Perfil pedagógico nos dois**: os textos juntam-se (A, linha em branco, B; a cifra é por *cast*, não por id de linha),
  as atividades passam para o perfil do A e `lock_version` sobe. **Participantes de sessão em duplicado** (único por
  sessão): fica a linha com mais informação, as observações juntam-se; presenças ou apreciações diferentes **recusam**.
  **Dois acompanhamentos do mesmo profissional ao mesmo tempo**: ficam os dois, cada um com a sua história.
- **Rasto** (`student_merges`, sem cascade, ulid absorvido único): organização, aluno mantido, ulid e pseudónimo
  absorvidos, quem, quando, manifesto JSON (tabela → ids movidos/removidos, nunca conteúdo) e os valores de identidade
  descartados, **cifrados**, para o suporte reverter. Na conta pessoal encerrada esses valores saem
  (`AnonymiseClosedAccount`); numa instituição ficam. Auditoria `student.merged` só com ids e contagens.
- **Restauro de cópias de segurança**: um ficheiro anterior à união traz o ulid absorvido; `AbsorbedStudents` (ponto único
  ulid → aluno, por `student_merges`) resolve-o para o que ficou e não recria o registo (`BuildImportPlan`,
  `BuildAccompanimentsPlan`, `BuildPedagogicalProfilesPlan`, `BuildStudentNotebookEntriesPlan`,
  `SupportStudentResolver`). **O formato da exportação não mudou** (versão 51): a cópia nova nunca leva o absorvido.
  Uma ligação antiga com o ulid absorvido responde 404.
- **Importação da lista de turma com várias correspondências**: a linha que criaria um aluno novo e encontra 0 fichas
  cria; com 1 candidato mantém-se a pré-seleção (alterável); com **2 ou mais** não se cria uma ficha por omissão. A
  pré-visualização obriga a escolher, por linha, uma das fichas existentes ou «É um aluno diferente (criar novo)»
  (`new_student`, uma resposta explícita: os homónimos continuam possíveis). O servidor recalcula os candidatos no
  âmbito de quem importa (`PossibleStudents::candidates`) e recusa confirmar enquanto houver uma linha incluída com 2+
  candidatos sem escolha (erro em `rows.N.student_ulid`, sem nomes). Uma linha excluída ou que atualiza uma inscrição
  da turma não pergunta.
- **Registos repetidos sem turma nem dados** (`FindRedundantEmptyStudents`, `MergeRedundantEmptyStudents`,
  `POST /alunos-duplicados/regularizar`): uma secção própria, antes da lista de pares, para as fichas que cumprem
  **todas** estas condições, verificadas no servidor: (a) nenhuma inscrição, de qualquer estado; (b) nenhum dado em
  nenhuma tabela com chave para o aluno — as tabelas vêm do inventário `StudentReferences` (`MOVED` menos as
  inscrições, mais o perfil pedagógico e `student_merges.kept_student_id`) e um teste falha se aparecer uma tabela
  especial que o critério não trate; (c) nenhum atributo de identidade que a ficha gémea não tenha (n.º de processo e
  data de nascimento só se forem iguais aos da gémea; fotografia nunca); (d) **exatamente uma** ficha gémea, com o mesmo
  nome normalizado (`StudentLikeness::nameKey`), na mesma organização e com inscrição; (e) nenhuma marca «São alunos
  diferentes». Quem não cumpre vai para a revisão por pares. A lista mostra, para cada ficha, a que se apaga por união
  e a que fica (nome, turmas) com «nada a transferir»; vêm marcadas por omissão e «Unir os selecionados (N)» pede uma
  confirmação num diálogo que diz que não se desfaz no ecrã. O servidor, com a organização e os dois registos
  bloqueados, volta a verificar (a)–(e) para **cada** ficha, salta e conta a que deixou de cumprir, e usa a
  `MergeStudents` uma a uma (um registo `student_merges` e uma auditoria `student.merged` por união), com a gémea a
  ficar com tudo. Máximo de 200 por pedido; mesma política de união (404 a quem não pode, recusa durante suporte);
  nunca automático nem entre organizações. Devolve quantas uniu e quantas saltou.
- **Revisão de um par com dados nos dois**: mantém-se a revisão por pares; mostra, além das contagens de cada registo,
  «O que passa para o registo que se mantém» por tipo de dado (`plan.moved`) e o que não passa porque ficaria repetido.
- **Importação atómica**: a confirmação de uma importação de lista de turma corre numa só transação, com a
  organização bloqueada: ou entram todas as linhas, ou nenhuma (nem alunos, nem inscrições, nem a auditoria
  `roster_import.confirmed`, nem fotografias novas). Uma falha devolve uma mensagem sem nomes e mantém a pasta
  temporária para se confirmar outra vez. Assim, uma importação nunca fica a meio — o que levava a reimportar a
  mesma lista e a criar fichas repetidas.
- **Auditoria da regularização em lote**: cada união deixa o seu `student.merged`; o lote deixa ainda um
  `student.merge_batch` com as contagens pedidas, unidas e saltadas, sem nomes, na mesma transação.
- **Por reverter**: não há reversão no ecrã; o manifesto e os valores descartados existem para o suporte.


### 10.26 Texto sobre alunos cifrado em repouso (0.309.0)

Um aluno é descrito, sobretudo, por **texto livre que um professor escreve** (um registo, uma
medida, um comentário, uma caracterização). A regra do produto, desde a identidade do aluno, é que esse
texto se guarda **cifrado em repouso** (cast `encrypted`, AES com a `APP_KEY`). A 0.309.0 estende-a a
todos os campos de texto livre sobre um aluno que ainda estavam em claro. O inventário completo — cifrados e
não cifrados, com a razão de cada um — é este.

**Cifrados desde a 0.309.0** (a coluna passa a `TEXT`; a migração `2027_03_10_000100_encrypt_free_text_about_students`
cifra as linhas existentes):

| Tabela | Colunas |
|---|---|
| `interventions` (medida da turma e do acompanhamento) | `title`, `description`, `objective`, `motive_label`, `strategy_label`, `frequency`, `tracking_indicator` |
| `intervention_reviews` | `notes` |
| `evidence_records` (Registos) | `description` (NOT NULL: o vazio guarda-se também cifrado) |
| `instrument_student_comments` | `body` |
| `subject_participations`, `external_subject_results` | `note` |
| `enrollment_characterisations` | `summary`, `strengths`, `interests`, `needs`, `barriers`, `participation` |
| `characterisation_revisions` | `previous_values` (a coluna deixa de ser JSON: `LONGTEXT` com o JSON cifrado, `encrypted:array`) |
| `self_assessments`, `self_assessment_responses` | `reflection`, `text_value` |

**Já cifrados antes**: a identidade do aluno, o acompanhamento, os objetivos, o caderno do aluno, os perfis
pedagógicos, os pedidos de colaboração, as exceções de adaptação, as adaptações curriculares da medida
(`application_context`, `class_guidance`, `curricular_*`), o conteúdo dos relatórios e das sínteses.

**Deliberadamente NÃO cifrados** (e porquê):

- **Catálogo ou enumeração** — `intervention_type_label` (o nome do tipo de medida, do catálogo; é também o
  título que fica numa medida anonimizada), `description_source`, `reason_detail`, `status_reason`, rótulos de
  escala, de domínio e de grupo.
- **Texto da turma, da aula ou da organização, sem um aluno** — o caderno da turma (a pesquisa por SQL do
  título e do corpo é um comportamento aprovado), sumários, planos e notas privadas das aulas, lembretes,
  observações dos Resultados, `class_characterisations.summary`, notas dos períodos intercalares, motivos de
  aulas não realizadas, recursos pedagógicos (pesquisáveis por SQL).
- **Texto que o diário de auditoria já regista por desenho** — `classifications.override_reason` e
  `rectification_note` (a observação do professor numa decisão de classificação fica no rasto de auditoria, que é
  imutável, e na Pauta) e `enrollments.late_assessment_reason` (idem). Cifrar a coluna sem retirar o texto
  do rasto não protegeria nada, e retirá-lo do rasto muda um comportamento aprovado: fica por decisão.
- **Texto administrativo curto** — `enrollments.late_entry_note` e `import_note`.

**Nada disto se filtra, ordena ou pesquisa por SQL** — foi verificado (nenhuma `WHERE`/`LIKE`/`ORDER BY`/`GROUP BY`
sobre estas colunas); a pesquisa, quando existe, faz-se em PHP depois de hidratar o modelo. O que lê estas
colunas sem passar pelo modelo (uma junção que traz o `body` de um comentário) abre o valor à mão
(`InstrumentStudentComment::openBody`). Uma escrita em massa por SQL (`DB::table(...)->update`, `Model::query()->update`)
**não cifra**: escreve-se pelo modelo (ou, num caso como a anonimização de uma conta encerrada, com
`Crypt::encryptString`).

**Rastos em claro retirados.** O resumo da auditoria de uma medida da turma deixou de levar o título
(`Intervenção — 7.º A`); as entradas antigas do diário, que são imutáveis, mantêm o título com que foram escritas.

**Cópia de segurança e importação: sem mudança de esquema.** O ficheiro continua a levar o texto **em claro**, como
os outros textos cifrados (as exportações lêem pelo modelo), e o restauro volta a cifrar ao gravar. Por isso a versão
do esquema (v54) não muda e um ficheiro de qualquer versão anterior restaura-se tal como antes.
Pesquisas, relatórios, o Excel e o PDF, e o pacote de reunião lêem sempre pelo modelo.

**Migração, idempotência e reversão.** Cifra por blocos de 200 linhas; reconhece o que já está cifrado por abrir
com a chave (por isso volta a correr-se sem recifrar); abre e compara o valor cifrado antes de o gravar e só grava
se a linha ainda tiver o valor lido; **nunca apaga** — uma linha que falhe fica em claro e a migração falha sem se
registar. `down()` decifra (as colunas ficam `TEXT`). Fazer só *rollback do código* depois da migração **não é
seguro**: o código anterior lê o valor cifrado como texto ilegível — reverter é `migrate:rollback` desta migração
e só depois trocar o código. Sem a `APP_KEY` da instalação, o que está cifrado não se recupera.

---

### Grelha de correção por questões (Ensino Superior, entrega 1)

Área própria, sem perfis, domínios nem períodos da escola. `higher_education_grids` pertence a **uma** prova do
regime (`component_id`) ou a **uma** época de exame (`season`) de uma unidade; `…_grid_items` são as questões
(rótulo de grupo e cotação `DECIMAL`), `…_grid_cells` as células e `…_grid_students` o estado do estudante.

- **Estados.** Célula: `pending` (por corrigir — vazio não é zero), `scored` (pode ser 0), `blank` (em branco, vale
  zero) e `not_applicable` (sai da cotação aplicável). Estudante: `pending`, `absent` (faltou), `excused`
  (dispensado: o regime não define dispensa numa prova, por isso nada é transferido).
- **Cálculo.** Só uma grelha completa classifica: obtido ÷ cotação aplicável, na escala da prova (ou do exame). A
  pauta guarda o valor truncado a duas casas e a **fração exata** (`raw_points`/`raw_max`), que é a que o motor
  usa; a ponderação é aplicada uma única vez, pelo regime.
- **Pauta.** Gravar células nunca classifica. A confirmação escreve pelos caminhos do lançamento direto (revisões e
  `higher_education_score_events`); substituir um valor lançado à mão exige marca expressa. Unidade arquivada ou
  ano encerrado: nada se aplica, mostra-se o impacto.
- **Concorrência.** Cada célula tem versão que só sobe; um envio sobre versão antiga é conflito.

### 10.27 Partilha de elementos de avaliação entre colegas da escola (primeira versão)

Um professor partilha com **colegas nomeados da mesma organização** a **estrutura** de um elemento de avaliação
com grelha. Enquanto a partilha valer, o colega vê a **versão atual** dessa estrutura (uma alteração do autor
aparece-lhe) e faz uma **cópia** numa turma sua quando quiser; a cópia é dele e já não muda com o original. Não há
partilha entre organizações nem entre contas pessoais (seria uma transmissão nova entre contas, fora desta versão).
O colega não recebe notificação: encontra o elemento na página de criar.

**O que viaja é só a estrutura**, pelo caminho que «Importar de outro elemento» já usa
(`InstrumentController::presentImportSource`): título, cotação total, bónus permitido, questões (código,
conteúdo, cotação, bónus), alocações a domínios **filtradas pelos domínios da turma de destino**, e as notas de
critério, lidas a pedido pela partilha. **Nunca** alunos, pontuações, estados, comentários, observações,
resultados, adaptações nem a turma do colega (a lista leva a disciplina e quem partilhou). Os grupos nomeados não
viajam, como na importação própria.

| Tabela / coluna | Notas |
|---|---|
| `material_shares` | `ulid`, `organization_id` (`restrict`, âmbito de organização), `material_type` (`SharedMaterialType`; só `instrument` nesta versão; `CHECK` em MySQL), `material_id` (polimórfico pelo tipo, sem FK: um elemento apagado deixa de aparecer porque a leitura passa sempre pelo elemento), `shared_by` e `shared_with` (utilizadores, `cascade`), `revoked_at` (`NULL` = ativa). **Uma linha por material e destinatário** (`UNIQUE organization_id, material_type, material_id, shared_with`): partilhar de novo depois de retirar reativa a mesma linha, por isso não é preciso índice parcial. Partilhar consigo próprio recusa-se no código. |

**Quem faz o quê** — `SchoolClassPolicy::shareStructure`, `InstrumentSharing`, `InstrumentShareController`:

- **Partilha e retira** quem leciona a turma do elemento como **titular ou coprofessor**; nunca um substituto
  (substituição temporária em vigor) nem um observador (`InstrumentSharing::holdsSharingAuthority`). Não escreve
  dados da turma, por isso vale numa turma **arquivada**. Uma sessão de suporte técnico não partilha, não retira nem
  copia (403).
- **A partilha vale enquanto quem a fez tiver essa autoridade** (`InstrumentSharing::withLiveAuthority`, aplicado à
  lista, às notas e ao diálogo): continuar membro, com a conta ativa (não desativada, anonimizada nem com
  encerramento pedido), e lecionar a turma do elemento como titular ou coprofessor, sem ser substituto.
- **Perder a turma retira a partilha de vez, sem gesto de ninguém:** quando a ligação de quem partilhou à turma sai,
  passa a observador, ou quando passa a substituto em vigor (eventos de `ClassTeacher` e `ClassSubstitution`), as
  partilhas desse autor para os elementos dessa turma ficam com `revoked_at` (evento
  `material_share.revoked_on_class_change`, só com ids). Recuperar a turma não as reativa. **Sair ou ser removido
  da escola** (`LeaveOrganization`, `RemoveOrganizationMember`) retira também as partilhas **recebidas** por esse
  membro (`material_share.revoked_on_departure`); voltar a entrar não as reativa.
- **Destinatários:** os outros membros **ativos** da organização atual (sem contas desativadas, anonimizadas ou
  com encerramento pedido), resolvidos por `members()` — nunca `exists:`. Um id de fora, de outra organização,
  inativo ou o próprio dão 422. Numa conta pessoal, ou numa escola sem outros membros, a ação não aparece (e o
  pedido dá 404 numa conta pessoal).
- **O colega** vê o elemento em «Partilhados comigo», no seletor de «Importar de outro elemento» da página de criar
  um elemento numa turma sua (`assess` na turma de destino; no máximo as 100 partilhas mais recentes), e «Copiar
  para esta turma» preenche o formulário. As notas lêem-se em
  `classes/{class}/instruments/create/shared/{share}/notes`, só enquanto a partilha vale e só para quem a recebeu
  (senão 404). O pedido de criar leva `shared_source` (a ulid da partilha).
- **Na página do elemento** vai só a contagem (`sharingSummary`); os colegas e as partilhas (`sharing`, prop
  opcional) lêem-se ao abrir o diálogo, pela mesma fila de gravações da grelha.
- **Retirar** tira o elemento da lista do colega e fecha a leitura das notas. As cópias já feitas são de quem as fez
  e ficam. Uma cópia começada antes de a partilha ser retirada grava-se (o trabalho no ecrã não se perde) e fica
  registada com `share_active = false`.
- **Auditoria, só ids e códigos:** `material_share.created`, `material_share.revoked`,
  `material_share.revoked_on_class_change`, `material_share.revoked_on_departure` e `material_share.copied`
  (com o elemento de origem e o novo), e `instrument.created` leva `source_share_id` quando a estrutura veio de uma
  partilha. Nem o título do elemento, nem nomes.
- **Backup:** as partilhas não viajam (são relações entre membros de uma organização, como os convites); a cópia é
  um elemento como os outros e viaja como tal. Não muda a versão do esquema.
- **Plano:** vale onde o módulo `instruments` vale; nenhum direito novo.

### 10.28 Partilha de elementos de avaliação com outros utilizadores do Lapispro (entre contas)

Um professor partilha um elemento de avaliação com **outro utilizador do Lapispro, de qualquer escola ou conta**,
por email. Ao contrário da §10.27, a pessoa recebe uma **fotografia** da estrutura tirada no envio (as alterações
seguintes não lhe chegam) e o envelope vive **fora de qualquer organização** (`cross_account_shares`, sem
`organization_id`), como os convites da colaboração entre contas pessoais. Ninguém lê a organização do outro:
o destinatário só lê a fotografia. Desligada por chave (`lapis.material_sharing_enabled`) e, para enviar, com a
data legal em vigor. A cópia regista a origem em `instrument_origins` (na organização de quem copiou; também
para as cópias da §10.27). Desenho completo, gestos, limites, fim de vida e auditoria em
[partilha-de-materiais-entre-contas.md](partilha-de-materiais-entre-contas.md).

| Tabela | Notas |
|---|---|
| `cross_account_shares` | `ulid`, `material_type` (`instrument`), `channel` (`email`), `sender_id`, `source_organization_id`/`source_material_id` (do lado de quem envia, sem FK, nunca no que o destinatário lê), `email_hash` (índice cego) e `email` cifrado (só enquanto é preciso), `recipient_id`, `message` e `snapshot` cifrados, `snapshot_version`, `snapshot_hash`, `status` (`CollaborationInvitationStatus`, `CHECK` em MySQL), `token_hash` (reservado), `expires_at`, `responded_at`, `revoked_at`, `dismissed_at`. |
| `instrument_origins` | `organization_id` (âmbito), `instrument_id` (único, `cascade`), `origin_type` (`material_share`/`cross_account_share`, `CHECK` em MySQL), `origin_id`, `snapshot_version`, `snapshot_hash`, `created_at`. |

## 11. Arquivo e eliminação

| Comportamento | Onde |
|---|---|
| **`RESTRICT`** (por omissão) | Tudo o que liga a inscrições, alunos, domínios, versões de perfil, utilizadores, períodos, elementos, classificações. A base recusa apagar um aluno com notas. |
| **`CASCADE`** | Só dentro de um agregado sem vida própria: níveis de uma escala, questões de um elemento, alocações de uma questão, filhos de uma versão de perfil. |
| **Eliminação lógica** | `assessment_profiles`, `instruments`, `evidence_records`, `interventions`, `class_notebook_entries`. A linha fica na base. |
| **Anulação por estado** | Classificações (`superseded`), elementos (`cancelled`), pontuações (`annulled`), aulas eliminadas (`cancelled_lesson_occurrences`). |
| **Arquivo** | Anos letivos, períodos, turmas. Reversível; preserva tudo. |
| **Fim com história** | `accompaniments`: terminar preenche `ended_at`/`ends_on` e nunca apaga (§10.11). `class_teaching_periods`: quando a ligação professor–turma é apagada, o período termina (`ended_at`, razão) e fica (§2.2). |

Regras por entidade:

- **Turma:** arquiva-se. A eliminação definitiva só é permitida ao titular, com a
  turma arquivada e três anos depois do fim do ano letivo a que pertence
  (`SchoolClass::eligibleForPermanentDeletionAt`), ou de imediato se ainda está
  em preparação e não tem história. A história que bloqueia está reunida em
  `SchoolClassHistory`.
- **Aluno e inscrição:** não têm eliminação lógica. A saída é um estado da
  inscrição. Remover um aluno da turma é recusado se houver avaliações, registos
  ou caracterização (`EnrollmentHistory`).
- **Elemento de avaliação:** elimina-se sem resultados; com resultados, anula-se.
- **Conta encerrada:** passada a janela de recuperação, a identidade é esvaziada
  e as linhas ficam ([account-closure.md](account-closure.md),
  [data-lifecycle.md](data-lifecycle.md)).
- **Acompanhamento:** termina-se, não se elimina. No encerramento de uma conta, o texto
  (`purpose`, `shared_note`) dos acompanhamentos da conta **pessoal** é eliminado com o
  resto e a identificação dos alunos sem inscrição sai com a identidade; os que o
  profissional tinha numa **instituição** terminam e ficam como história dela, com a
  autoria ([data-lifecycle.md](data-lifecycle.md)).

---

## 12. Autoria, titularidade e permissões

### 12.1 Camadas de acesso

1. **Organização.** O filtro global isola tudo por organização.
2. **Plano.** Os módulos decidem que funcionalidades existem; uma organização
   suspensa fica em leitura.
3. **Organização: responsável ou membro.** Só o responsável cria e altera anos
   letivos, disciplinas, perfis de avaliação e escalas, gere a equipa e reatribui
   turmas sem professor. Numa instituição,
   é também quem retifica classificações de períodos encerrados, numa página
   própria que não lhe abre as turmas dos colegas.
4. **Turma: «só as minhas turmas».** Um professor só vê as turmas em que está em
   `class_teachers`, seja qual for o papel (`SchoolClassPolicy`, o único sítio onde
   se diz «quem escreve numa turma»). O responsável da organização **não** vê as
   turmas dos colegas por o ser. Dentro da turma há três níveis, sem matriz de
   papéis:
   - **consultar** (`view`): titular, coprofessores e observadores;
   - **alterar dados partilhados da turma** (`update`: aulas, sumários, assiduidade,
     grupos, horário, caracterização, medidas, registos, a própria turma):
     titular e coprofessores, **numa turma que não está arquivada**. Um observador
     **não** altera nada partilhado — não inscreve nem remove alunos, não importa
     listas, não cria elementos de avaliação, não lança pontuações nem classificações,
     não consolida, retifica nem anula momentos (product-direction §9.1). Arquivar e
     reativar (`archive`, `restore`) são do titular e dos coprofessores e não dependem
     do arquivo;
   - **inscrever e avaliar** (`manageRoster`, `assess`, e `writeRecords` para os
     registos): as mesmas condições de `update`.

   **Uma turma arquivada só se consulta, exporta (com autorização) e tem histórico**
   (§9.2 e §9.10): nenhuma escrita pedagógica ou administrativa corrente passa —
   editar a turma, aulas e sumários, assiduidade, horário e grupos, caracterização,
   medidas e estratégias, registos, inscrições, avaliações —, e a saída é a
   reativação, um ato expresso. As recusas devolvem 403 com a razão («Esta turma está
   arquivada: está disponível só para consulta. Reative-a para a alterar.», ou a frase
   mais específica da porta). **Continuam a valer numa turma arquivada:** a
   reativação; a retificação de uma classificação já publicada, que tem a sua própria
   autorização (`ClassificationPolicy::rectify`, justificação obrigatória e
   auditoria) e a página de retificações da instituição; desistir de uma operação
   pendente do próprio utilizador (`discardPending`: descartar a pré-visualização de
   uma importação de lista, cancelar uma importação de correções por concluir), que
   só apaga dados temporários; a eliminação definitiva, nas regras de retenção
   existentes; e as exportações e relatórios gerados a partir da turma.

   Só o titular pode eliminar a turma definitivamente. As decisões mais específicas
   mantêm-se (`reviewRectifications`, `grantEnrollmentExceptions`,
   `applyProfileVersion`, `recordOutcome`), e todas recusam também uma turma
   arquivada. O que é estritamente pessoal (caderno da turma, lembretes pessoais das
   aulas, sequências, atividades, relatórios do próprio) é do autor: um observador
   guarda o seu lembrete numa rota própria, e nada disto depende do arquivo.

   **Um substituto e quem fica em passagem de testemunho não são papéis novos**
   (§12.5): o primeiro tem a ligação de um coprofessor, o segundo a de um observador,
   e `SchoolClassPolicy` não os distingue. O que os distingue é a linha de
   `class_substitutions`, que diz até quando a ligação existe.

   **Há uma segunda origem de acesso a um aluno, e só uma: o acompanhamento vigente**
   (§12.4). Não abre as turmas do aluno nem o que os professores da turma escreveram
   sobre ele; abre a ficha contextualizada de quem acompanha, pela tabela de leitura.
5. **Autor.** Alguns dados são só de quem os escreveu (§12.2).
6. **Plataforma.** Administrador de plataforma e técnico de suporte são
   capacidades do utilizador, não papéis numa organização. O acesso técnico entra
   na conta do professor com motivo registado; lê quase tudo e várias escritas
   são recusadas.

### 12.2 De quem é cada dado

| Titularidade | Dados |
|---|---|
| **Da organização**, visíveis a todos os membros | Anos letivos, períodos, feriados, disciplinas, domínios, escalas, perfis de avaliação, identidade da escola. |
| **Da turma**, visíveis a quem a leciona; só o titular e os coprofessores os alteram (§12.1) | Inscrições, elementos e pontuações, classificações, aulas, sumários, assiduidade, registos pedagógicos, medidas, caracterização, relatórios da turma. A causa de uma aula não realizada também é da turma. |
| **Do acompanhamento** | A finalidade da intervenção (`accompaniments.purpose`): só quem acompanha, enquanto o acompanhamento está em vigor. «O que fazer na aula com este aluno» (`shared_note`): quem acompanha escreve; lêem-na os professores das turmas do aluno, os observadores e quem acompanha o aluno hoje. A atribuição (quem, responsabilidade, datas): quem a gere. |
| **Do apoio (sessão com alunos)** | Uma sessão com participantes é **história do acompanhamento** (§10.12): o autor lê-a e escreve-a; quem acompanha o aluno lê a fatia dele; o professor da turma lê só o que o autor marcou partilhar. Numa instituição sobrevive à saída do autor; numa conta pessoal elimina-se o texto com o encerramento. |
| **Só do autor** | Caderno da turma (`author_id`), lembretes pessoais das aulas (`lesson_reminders.user_id`, §10.6), outras atividades e as suas sessões **sem alunos** (`user_id`), sequências de aulas (`user_id`), acontecimentos do calendário (`user_id`), modelos de relatório pessoais, e a especificação da greve e o motivo de uma ausência (só os lê quem os registou). |

Os comentários nos elementos de avaliação (`criterion_note`, comentário por
aluno, observação dos resultados) têm autor registado, não entram em cálculos nem
vão para a IA. A regra de leitura entre coprofessores da mesma turma está
**[por confirmar]**.

Os relatórios separam leitura e escrita (`ReportPolicy`), e distinguem o rascunho
do documento:

- **Em rascunho, o relatório é só do seu autor** (decisão de 2026-12-12). Ninguém
  mais o lê — nem o coprofessor, nem quem substitui o titular, nem o observador,
  nem o responsável da organização: não o abre, não o exporta (PDF, Word,
  impressão), não deriva dele, não o encontra na lista nem nas contagens de
  «Relatórios» (`ReportListing::visibleTo`), e não o leva na sua exportação
  pessoal. Um relatório derivado de um rascunho alheio deixa de nomear a origem
  e de se comparar com ela.
- **Finalizado, lê-o quem leciona a turma, seja quem for o autor.** O relatório de
  escola, que agrega turmas de vários colegas, é do responsável da organização.
- **Edita e finaliza só o autor**, e um relatório finalizado já ninguém edita.

As sínteses de avaliação do acompanhamento têm a sua regra própria (§10.17), que
não mudou.

Colunas de autoria (`created_by`, `confirmed_by`, `reviewed_by`, `rectified_by`)
existem na maior parte das entidades. No restauro de uma exportação, a autoria
**nunca** é atribuída a quem importa: fica vazia e a interface diz «Autor
original não identificado».

### 12.3 O que isto significa na prática

Em produção só existem contas pessoais, em que organização e professor coincidem
(changelog 0.190.0; não reverificado para esta revisão). As regras de partilha
entre professores estão implementadas e cobertas por testes, mas não têm uso
real. A issue #76 foi o primeiro caso em que isso deixou passar um defeito de
titularidade (corrigido na 0.203.0, §10.6).

### 12.4 A segunda origem de acesso: o acompanhamento

**Um só sítio responde a «como se relaciona este utilizador com este aluno?»:**
`App\Support\Accompaniment\StudentAccess`, com `StudentPolicy::viewAccompanied` para a
ficha e `AccompanimentPolicy` para a gestão. Há duas relações e nenhuma outra:

1. **Leciona uma turma do aluno** (observadores incluídos): a regra de sempre, inalterada.
2. **Tem um acompanhamento vigente** do aluno (§10.11).

**Pertencer à organização, ou ser o seu responsável, nunca é uma relação com o aluno.**
O responsável vê a **lista** das atribuições porque as gere, não o `purpose`, a
`shared_note` nem o que se registe sob o acompanhamento. Quem não está relacionado
recebe **404**, nunca 403 (`Response::denyAsNotFound`), incluindo ULIDs forjados de
alunos de outras organizações ou de colegas. Esconder um botão nunca é autorização.

**O que lê quem acompanha** (D6), por tipo de informação — `StudentReadingTable` é a
declaração, e cada linha tem o seu teste:

| Informação | Quem acompanha (sem lecionar a turma) | Professor da turma |
|---|---|---|
| Identificação necessária (pseudónimo, iniciais ou nome, como foi escolhida) | Lê | Lê |
| Turmas do aluno na organização (rótulo, ano, disciplina, nomes dos professores) | Lê | Lê |
| Medidas e adaptações à avaliação **ativas** (designação, nível, estado, datas) | Lê | Lê |
| Motivo e objetivo da medida | **Não** — só se também leciona essa turma | Lê |
| O próprio acompanhamento (finalidade, informação partilhada) | Lê | — |
| Quem mais acompanha, responsabilidades, desde quando | Lê | Lê (bloco «Acompanhamento») |
| Informação partilhada de outros acompanhamentos | Lê | Lê |
| Finalidade escrita por outro profissional | **Nunca** | **Nunca** |
| Classificações, resultados, grelhas, comentários, relatórios, registos, caracterização | **Não** | Lê (como sempre) |
| Caderno da turma, lembretes de outros | **Nunca** | **Nunca** (privados do autor) |
| Fotografia | **Não** (não faz parte da identificação necessária) | Lê |
| Horário curricular (tempos de aula) das turmas do aluno | **Não** — só das turmas que também leciona (§10.18) | Lê (da sua turma) |

**O que os professores da turma leem** (D7): na «Evolução do aluno» da sua turma, um
bloco discreto «Acompanhamento» — que o aluno é acompanhado, por quem, com que
responsabilidade, desde quando, e a informação que quem acompanha **partilhou**. Nunca a
finalidade. Os observadores leem-no em consulta. O bloco só existe se a organização
tiver a área e houver alguma coisa a mostrar (nenhuma outra página muda).

**Acompanhamentos anteriores** (decisão de 2026-12-09). Os acompanhamentos já terminados
(`Accompaniment::scopeEnded`: já vigoraram e deixaram de vigorar; um agendado e cancelado
antes de começar não conta) leem-se num só sítio, `AccompanimentNotice::previous`: quem, com
que responsabilidade, de quando a quando, a nota partilhada e as observações e próximos
passos que o seu profissional partilhou item a item em sessões com o aluno enquanto vigorava
(`SupportStudentSlice::sharedDuring`). Leem-nos os professores das turmas do aluno
(observadores incluídos) — recolhidos no bloco da «Evolução do aluno» — e quem o acompanha
hoje, na ficha do aluno acompanhado: `StudentAccess::mayReadAccompanimentHistory`,
`StudentReadingTable::PREVIOUS_ACCOMPANIMENTS`. Nunca a finalidade, o diário nem o que não foi
partilhado; nenhuma linha da história leva a editar, terminar ou registar.

**Continuidade** (D8). Quem tem hoje um acompanhamento vigente de um aluno lê essa mesma
**história não privada** dos acompanhamentos anteriores dele na organização.
O diário de intervenção (§10.12) segue a mesma regra: quem passa a acompanhar o aluno depois lê
a fatia dele nas sessões anteriores (presença e observação sobre ele, e a data, a modalidade e
o estado da sessão), nunca as notas dos outros alunos.
O painel «Continuidade» (§10.19) junta, para quem acompanha hoje, os objetivos e as medidas
anteriores, as estratégias úteis e a última síntese finalizada, sem abrir leitura nova; e a
reatribuição autorizada não transfere nada privado.

**Auditoria** (sem texto nem nomes): `accompaniment.created`, `accompaniment.updated`,
`accompaniment.ended` e **um** `accompaniment.student_opened` por utilizador, aluno e dia
quando a ficha se abre pela via do acompanhamento (não pela turma).

**Sem fugas laterais.** Nada de `accompaniments` entra na pesquisa global, em
notificações, emails, no título das páginas, nas exportações fora do âmbito de quem o
escreveu, nem em qualquer `AiContext` (há um teste de regressão).

**Matriz de rotas.** Toda a rota com um parâmetro `{student}`, `{accompaniment}`,
`{timetableActivity}` ou `{timetableActivitySession}` está classificada em
`AccompanimentRoutesAreClassifiedTest`, e as matrizes `AccompanimentRouteMatrixTest` e
`SupportRouteMatrixTest` percorrem-as contra outra organização, um membro sem
relação, o responsável que não acompanha, o professor e o observador da turma, e quem
acompanha (vigente, terminado e com o fim já passado). Os objetivos individuais (§10.15)
acrescentam `{studentGoal}` e `{studentGoalObservation}`, percorridos em `StudentGoalRouteMatrixTest`. O horário
do aluno (§10.18, `alunos/{student}/horario`) tem a porta da ficha e entra na matriz com ela.

### 12.5 Substituição de docentes: as quatro categorias aplicadas à turma

A substituição numa instituição (product-direction §2.7) dá ao substituto **o que é
da turma** — exatamente o que qualquer professor dela, sem ser titular, lê e escreve
— e mais nada. As quatro categorias de informação de product-direction §2.1, ponto
6, aplicam-se assim aos dados de uma turma. A tabela descreve as regras que o código
tem; a coluna «Substituto» está coberta por `ClassSubstitutionTest` e
`ClassSubstitutionPrivacyTest`.

| Categoria | Dados | Substituto |
|---|---|---|
| **Necessária à continuidade** — é da turma | Alunos e inscrições, perfil de avaliação, elementos de avaliação e pontuações, comentários por aluno e observações dos resultados nos elementos, classificações, momentos de avaliação, aulas, sumários e planificação das aulas, assiduidade, horário e grupos, medidas e estratégias, registos pedagógicos, caracterização, relatórios **finalizados** da turma (o rascunho é do autor). | Lê e escreve como quem leciona a turma sem ser titular (`SchoolClassPolicy`). Só o titular elimina a turma e aplica uma versão do perfil. Nos relatórios, lê os da turma e só altera os seus (`ReportPolicy`). |
| **Partilhável por ato do autor** | Hoje, nenhum dado da turma tem um ato de partilha (ver abaixo). | — |
| **Privada** — é do autor | Lembretes pessoais das aulas, caderno da turma, sequências de aulas, outras atividades do horário e as suas sessões sem alunos, acontecimentos pessoais do calendário, modelos de relatório pessoais, a causa de uma aula não realizada (greve, motivo da ausência) registada por outra pessoa. | **Nunca passam.** O substituto tem os seus próprios. |
| **Especialmente sensível** | O que é do acompanhamento individual de um aluno (§12.4): finalidade, objetivos, diário, sínteses. | Segue as regras do acompanhamento, não as da turma: lecionar a turma dá só o que a tabela de leitura dá a um professor da turma. |

Quem fica em **passagem de testemunho** tem a ligação de um observador: consulta o
que é da turma e não altera nada partilhado (§12.1).

**Dois pontos decididos a 2026-12-12** (depois da 0.244.0;
[articulacao-e-continuidade-decisoes.md](articulacao-e-continuidade-decisoes.md)):

- **Rascunhos de relatórios — privados.** O rascunho de um relatório é só do seu
  autor; quem leciona a turma, o substituto incluído, lê os relatórios dela
  **finalizados** (§12.2, `ReportPolicy`). A regra vale para todos os professores
  da turma e para todos os tipos de relatório; a «Passagem de testemunho» chega a
  quem assume a turma quando o autor a finaliza. Coberto por
  `ReportDraftPrivacyTest`.
- **Planeamento — as sequências de aulas ficam pessoais.** O planeamento que já
  está nas aulas da turma (sumários previstos e planificação de aulas futuras) é da
  turma, e o substituto lê-o e continua-o: é assim que o planeamento já aplicado
  chega a quem assume a turma. As **sequências de aulas** são outra coisa — modelos
  reutilizáveis por disciplina, ano letivo e ano de escolaridade, do autor, **sem
  ligação a uma turma** — e continuam pessoais. Não se desenvolve, por agora, a
  partilha de sequências; a categoria «partilhável por ato do autor» fica sem dados
  da turma.

### 12.6 «Enquanto esteve ausente»: o trabalho de outros professores numa turma (E15-5)

Uma **leitura derivada**, sem tabela nem coluna novas: `App\Services\Classes\ClassOthersWork` junta o que
**outras pessoas** (um autor conhecido diferente de quem lê) criaram ou alteraram numa turma entre duas datas,
comparando o intervalo — dias civis da organização, inclusivos — com o carimbo do **ato**, não com a data da
aula ou do elemento. Abre-a quem leciona a turma sem ser observador (`SchoolClassPolicy::viewOthersWork`),
também numa turma arquivada; rota `GET /classes/{class}/trabalho-de-outros`.

| Bloco | Fonte da autoria e do momento | O que se mostra |
|---|---|---|
| Aulas e sumários | sumário: auditoria (`lesson.summary_saved`, `lesson.summary_reviewed`, `lesson.summary_cleared`) — `lesson_summaries` não guarda autor; estado: `lessons.outcome_recorded_by/at`; assiduidade: `lessons.attendance_recorded_by/at` | data, n.º da lição, turno, estado («Lecionada», «Não realizada», «Atividade da turma» ou o estado da preparação), quem fez cada ato |
| Elementos de avaliação | criação e alteração: auditoria (`instrument.created`, `instrument.updated`) — `instruments` não guarda autor; alunos classificados: `student_item_scores.assessed_by/at`; correção concluída: `instruments.completed_by/at`; anulação: `cancelled_by/at` | título, tipo, data, estado e os atos |
| Classificações de período | `classifications.confirmed_by/at`, `overridden_by/at`, `rectified_by/at`; publicação: auditoria `classification.published` (sobre a turma: período e quantas) | por período, ato e autor, quantos alunos — sem notas |
| Momentos de avaliação | `assessment_moments.confirmed_by/at` (consolidado ou retificado), `annulled_by/at` | designação, tipo, data de referência, ato |
| Registos pedagógicos | `evidence_records.created_by`, `created_at` | quantos, por tipo e autor — sem o texto; quem altera um registo não fica guardado |
| Estratégias e medidas | `interventions.created_by`, `created_at`; `intervention_reviews.reviewed_by`, `created_at` | título, alvo, estado; só as da turma (as ancoradas num acompanhamento ficam de fora) |
| Relatórios | `reports.created_by`, `finalized_at`, só **finalizados** e só dos tipos que `ReportPolicy::view` abre a quem leciona a turma | título, tipo, data |
| Caracterização | `characterisation_revisions.author_id`, `created_at` | a da turma (data) e de quantos alunos, por autor — nunca o texto |

**Da auditoria** lê-se só quem, quando e sobre que objeto da turma — nunca o resumo nem as propriedades, com a
exceção contada da publicação das classificações (período e número). Um registo sem autor (restauro de uma
exportação, dados antigos) não se atribui a ninguém e fica de fora. Por construção não se consulta: lembretes
pessoais, caderno da turma, comentários por aluno nos elementos, sequências, outras atividades, a causa de uma
aula não realizada e o motivo de uma ausência, rascunhos de relatórios, nada do acompanhamento individual.

**Intervalo por omissão:** a última substituição temporária da turma, do início ao **fim efetivo** (o dia em que
terminou, ou o último dia de acesso se esse veio antes), ou até hoje se ainda decorre. Escolhe-se outra
substituição ou um intervalo livre; sem nenhuma, os últimos 30 dias. Nunca para lá de hoje.

**Entrada e linha de regresso.** A página da turma mostra a entrada só com uma substituição temporária a
decorrer ou terminada há no máximo `ClassOthersWork::WINDOW_DAYS` (90) dias. Ao **titular**, depois de a
substituição terminar e dentro do mesmo prazo, `classAccess.returnNotice` põe na faixa da turma uma linha com o
número de aulas cujo estado outra pessoa registou no intervalo; dispensa-se no dispositivo (`localStorage`, chave
por pessoa e substituição) — sem tabela de preferências. Numa conta pessoal não há substituições: nada aparece.

**Consultas:** número constante, seja qual for o tamanho da turma ou do intervalo (`ClassOthersWorkCompositionTest`, contado).

---

## 13. Questões de desenho da proposta de julho — desfecho

| Questão | Desfecho |
|---|---|
| Q1 Escala por omissão e bandas | Resolvida. Escalas do sistema e escalas da organização com 2 a 10 níveis e cortes próprios (0.196.0). |
| Q2 Ausências no denominador | Resolvida: quatro modos, por versão do perfil (§3, §9). |
| Q3 Arredondamento | Resolvida: um só ponto, com modo e casas por versão. |
| Q4 Acumulado | Resolvida com duas leituras (§6.4). |
| Q5 MySQL ou PostgreSQL | MySQL ([ADR-0001](adr/0001-mysql-instead-of-postgresql.md)). |
| Q6 Formato do Intuitivo | Resolvida na prática: a importação existe e lê o detalhe por pergunta (0.186.1 a 0.188.0). |
| Q7 Mínimos e condições especiais | Há a coluna `minimum_rules` na versão do perfil; o uso está **[por confirmar]**. |
| Q8 a Q10 | Sem decisão registada; ver o documento arquivado. |

---

## 14. O que não existe

### 14.1 Entidades da proposta de julho que nunca foram criadas

| Entidade prevista | Situação |
|---|---|
| `schools` | Não existe. A organização é a unidade; os dados da escola para documentos estão em `organization_identities`. |
| `criteria`, `profile_version_criteria` | Não existem. Uma questão de um elemento faz esse papel. |
| `profile_version_instrument_types`, `profile_version_coverage_rules` | Não existem. |
| `instrument_student_results`, `student_domain_results`, `student_overall_results` | Não existem. Os resultados são calculados em memória (§6). Persisti-los continua a ser uma hipótese de desempenho, sem decisão. |
| `import_jobs`, `import_row_errors` | Não existem. Cada importação tem a sua tabela (§10.4). |
| `evidence_participants` | Não existe. Um registo liga-se a uma inscrição. |
| Notas privadas da aula por autor | Existe desde a 0.203.0: `lesson_reminders` (§10.6, issue #76). |
| Fluxo de encerramento de período com fotografias | Não existe. O estado `closed` existe; nada é congelado ao fechar. |

### 14.2 Orientações aprovadas ainda sem modelo de dados

A orientação estratégica aprovada a 2026-12-02 está em
[product-direction.md](product-direction.md). **Nada do que se segue está implementado nem
especificado**, e este documento não o antecipa:

| Orientação | O que existe hoje | O que não existe |
|---|---|---|
| Modelos pessoal e institucional em simultâneo | Os dois tipos de organização, sobre o mesmo esquema. | Uso real do institucional; papéis na pertença. |
| Educação Especial e inclusão | Medidas educativas com enquadramento legal versionado; caracterização; turmas de apoio; «Outras atividades» para os tempos de apoio; **o acompanhamento** (E13, incremento C, §10.11): a relação profissional–aluno, com alunos sem turma, atrás da chave de módulo `accompaniment`; **apoios no horário e diário de intervenção** (incremento D, §10.12). | Processo individual do aluno; medidas ancoradas no acompanhamento; objetivos; documentos do processo; qualquer suporte ao Decreto-Lei n.º 208/2026. |
| Funções profissionais e permissões sobre a informação | Responsável ou membro; titular, coprofessor ou observador. | Funções profissionais acumuláveis; permissões independentes do papel na turma. |
| Articulação pedagógica | Mensagem para copiar para o Inovar e a declaração «Registado no Inovar»; **pedidos de colaboração** (E14, §10.23): pedido, compromisso e concretização, com a notificação reduzida a uma contagem; entre membros de uma instituição (a um membro ou a uma responsabilidade, com a indisponibilidade de um detentor a deixar o pedido aberto aos restantes, 0.241.0) e, numa conta pessoal, externos e manuais — a modalidade individual. | A **colaboração direta entre contas pessoais**, decidida a 2026-12-12 (product-direction §1.3) e por construir — hoje nenhum registo é partilhado entre duas organizações; o desenho está em [colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md). A entrada «Colaboração», independente da área «Educação Especial e Inclusão», existe desde a 0.242.0. Notificações transversais com conteúdo, equipas e processos. |
| Continuidade pedagógica e substituição de docentes | Reatribuição definitiva de turmas que ficaram sem professor; **o histórico da responsabilidade pela turma** (`class_teaching_periods`, §2.2); **a substituição temporária e a passagem de titularidade numa instituição** (`class_substitutions`, §2.2 e §12.5), com fim previsto, fim efetivo e acesso de consulta para a passagem de testemunho; a síntese de passagem de testemunho (§10.8); **a vista «Enquanto esteve ausente»** (§12.6), derivada; exportação e restauro pessoais (por professor, não por turma). | Substituição com início futuro; delegação da competência do responsável; planeamento pedagógico da turma distinto do pessoal; transmissão de uma turma entre contas. |

A ligação professor–turma guarda histórico (§2.2), só como registo: um período
terminado não dá acesso a nada. Uma substituição não é uma terceira origem de
acesso — é uma ligação à turma como as outras, com data para acabar. O acesso a
um aluno continua a ter só as duas origens de §12.1.
