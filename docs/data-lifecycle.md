# Ciclo de vida dos dados — retenção, encerramento, backups

Fatia 4, estendido na Fatia 5. Este documento descreve a **política técnica de
conservação de dados** do Lapispro: durante quanto tempo cada tipo de dado
permanece identificável, recuperável, ou é alvo de limpeza técnica — e o que
está efetivamente implementado versus apenas configurado/documentado.

> **Atualização da 0.309.0 — texto sobre alunos cifrado em repouso.** O texto livre sobre um aluno que ainda
> estava em claro (registos, medidas, revisões, comentários da grelha, caracterização e as suas revisões, notas de
> participação, autoavaliação) guarda-se cifrado; a migração converte o que existia. Uma cópia da base de dados
> contém, a partir daí, esse texto cifrado: **sem a `APP_KEY` da instalação não se recupera** — como já acontecia
> para a identidade dos alunos. Inventário e regras em [domain-model.md](domain-model.md) §10.26.

> **Atualização de 2026-12-02.** As secções escritas nas Fatias 4 e 5 afirmavam
> que nada era apagado nem anonimizado automaticamente. Deixou de ser verdade:
> a execução do encerramento de contas pessoais (`retention:execute`), a
> retenção da Central de Suporte, a eliminação por antiguidade das métricas de
> utilização e a eliminação definitiva de turmas existem em `main`. O resumo do
> que corre hoje está em [O que é eliminado ou esvaziado hoje](#o-que-é-eliminado-ou-esvaziado-hoje);
> as secções antigas foram corrigidas onde contradiziam o código e mantêm o
> resto do texto original. O que continua **sem** execução automática está dito
> em cada secção.

O fluxo real de pedido/cancelamento de encerramento (contas pessoais e
organizações institucionais) está descrito em detalhe em
[docs/account-closure.md](account-closure.md) — este documento mantém a
política de retenção; aquele descreve o mecanismo.

A Fatia 6 acrescenta o caminho inverso da exportação — restaurar um backup
gerado pelo próprio Lapispro — descrito em
[docs/data-import.md](data-import.md): o que é efetivamente restaurado, o que
nunca é importado, e a limpeza automática do ficheiro carregado.

## O que esta política cobre e o que não cobre

Este documento descreve o que o Lapispro **se propõe** a fazer aos dados ao longo
do tempo, como decisão de produto e de engenharia. **Não é um parecer
jurídico.** O Lapispro aplica períodos de conservação definidos de acordo com a
finalidade dos dados e as obrigações aplicáveis — mas este documento não
afirma qual é o período legalmente exigido para nenhuma categoria de dado, e
não deve ser lido como tal. Os números aqui descritos são uma política de
produto, ajustável à medida que o enquadramento evolui, e cada escola ou
agrupamento pode ter obrigações adicionais próprias (retenção de processos de
aluno, arquivo escolar, etc.) que este documento não substitui nem cobre.

Configuração dos números: `config/retention.php`. Leitura tipada:
`App\Support\Retention\RetentionPolicy`.

## Dados pedagógicos: ano letivo atual + 3 anteriores

Notas, evidências, propostas de classificação e relatórios permanecem
identificáveis durante o ano letivo atual mais os três anteriores — quatro
anos letivos no total (`config('retention.pedagogical_previous_years_retained')
= 3`).

A contagem é feita em **anos letivos**, nunca em tempo de calendário nem por
comparação direta de `created_at`. `App\Support\Retention\AcademicYearRetentionClassifier`
ordena os anos de uma organização por `starts_on` descendente — a mesma
convenção de ordenação já usada no resto do código — e classifica cada ano
como dentro ou fora da janela de retenção relativamente a um "ano atual" de
referência.

Isto é deliberado: um registo introduzido tarde para um ano anterior (por
exemplo, uma avaliação lançada em setembro sobre o ano letivo que acabou de
fechar) pertence ao ano letivo a que diz respeito, não ao momento em que foi
digitado. Comparar por `created_at` classificaria mal exatamente esses casos.

`AcademicYearRetentionClassifier::currentYearFor()` é uma heurística auxiliar,
só de leitura, para escolher o "ano atual" em relatórios/pré-visualizações: o
ano com `status = Active` quando existe exatamente um; caso contrário, o mais
recente por `starts_on`. Nunca é usada para desencadear qualquer ação
destrutiva — apenas para classificação e apresentação.

**Nenhum processo automático apaga, anonimiza ou arquiva dados pedagógicos por
estarem fora da janela.** O classificador devolve `within_retention: true/false`
por ano — nunca `eligible_for_deletion`. O que fazer com um ano fora da janela
(arquivar, pseudonimizar, apagar) é uma decisão de produto ainda não tomada.

O que existe, e é coisa diferente, é a **eliminação definitiva de uma turma por
ação do professor titular**: só com a turma arquivada e três anos depois do fim
do ano letivo a que pertence (`SchoolClass::eligibleForPermanentDeletionAt`), ou
de imediato quando a turma ainda está em preparação e não tem história
(`SchoolClassHistory`). É um ato manual, por turma, recusado enquanto houver
história que a bloqueie; não é uma purga por antiguidade.

## Conta pessoal encerrada: 60 dias

Quando uma conta pessoal é encerrada, os dados permanecem totalmente
recuperáveis e exportáveis durante 60 dias
(`config('retention.personal_account_closure_days')`). A partir do dia 60,
deixam de estar recuperáveis e a conta passa a **elegível** para a execução do
encerramento. Essa execução existe desde 2026-08-27: `retention:execute`, todos
os dias, esvazia a identidade e mantém as linhas — ver
[account-closure.md](account-closure.md) («Execução do encerramento») e
[O que é eliminado ou esvaziado hoje](#o-que-é-eliminado-ou-esvaziado-hoje).

`App\Support\Retention\ClosureRetention::isPersonalAccountRecoverable()`
implementa esta fronteira com precisão: dia 59 ainda é recuperável (`true`);
dia 60 já não é (`false`) — a comparação é estritamente "menor que", nunca
"menor ou igual".

**Fatia 5 liga esta lógica a um fluxo real** — `users.closure_requested_at` /
`scheduled_deletion_at`, pedido e cancelamento em `/settings/account-closure`.
Detalhe completo, incluindo a guarda de ownership institucional e o bloqueio
de atividade normal durante a janela, em
[docs/account-closure.md](account-closure.md).

## Organização institucional encerrada: 90 dias

Mesma lógica, janela maior — 90 dias
(`config('retention.institutional_closure_days')`) — porque mais pessoas
dependem dos dados de uma organização institucional do que de uma conta
pessoal. `ClosureRetention::isInstitutionalOrganizationRecoverable()` aplica a
mesma fronteira estrita: dia 89 recuperável, dia 90 já não.

**Fatia 5 liga esta lógica a um fluxo real**, simétrico ao da conta pessoal —
`organizations.closure_requested_at` / `scheduled_deletion_at`, pedido e
cancelamento restritos ao responsável (owner), em `/team/closure`. Detalhe
completo em [docs/account-closure.md](account-closure.md).

**Por confirmar (2026-12-02):** `retention:execute` trata contas pessoais e
nunca toca numa organização institucional. Não foi encontrado, nesta revisão,
um executor para o fim da janela de 90 dias de uma organização institucional:
tanto quanto se verificou, ao fim da janela a organização fica elegível e nada
mais acontece.

## Logs técnicos: 90 dias / Auditoria de segurança/institucional: 3 anos

Alvos de política: logs técnicos da aplicação (`storage/logs`) durante 90 dias
(`config('retention.technical_log_days')`); o registo de auditoria de
segurança/institucional (`audit_events`) durante 3 anos
(`config('retention.security_audit_years')`) — mais tempo do que os logs
técnicos, por ser o registo de quem fez o quê, não um detalhe operacional.

**Nenhum dos dois está atualmente aplicado em código — e a Fatia 5
deliberadamente não muda isto.** Não existe rotação de logs nem job de
limpeza de `audit_events` no Lapispro a esta data; nenhum foi adicionado. Isto é
uma lacuna documentada e trabalho futuro — não algo já em execução. Os
valores em `config/retention.php` são o alvo a implementar, não uma descrição
do comportamento atual do sistema.

Os logs técnicos do Laravel (`storage/logs`) são infraestrutura operacional
fora da aplicação (rotação de ficheiros, logrotate ou equivalente ao nível do
servidor) — não algo que este código deva gerir sozinho; alterar essa
infraestrutura está fora do âmbito de qualquer fatia funcional. `audit_events`
é o registo de segurança/auditoria institucional: a Fatia 5 acrescenta uma
**contagem de pré-visualização**, cross-tenant deliberadamente (o mesmo
`withoutGlobalScope('organization')` já usado nos relatórios administrativos
existentes), de quantos eventos têm mais de 3 anos
(`App\Support\Retention\DeletionEligibility::auditEventsOutsideRetention()`,
exposta em `php artisan retention:status`, só de leitura) — mas **nunca purga
um único evento**. O trail de auditoria é crítico para segurança e permanece
intocado; não existe comando de purga para `audit_events` nesta fatia.

## Backups técnicos: 30–60 dias

Rotação de backups técnicos da base de dados: entre 30 e 60 dias
(`config('retention.technical_backup_rotation_days_min')` /
`..._max`). É expressa como intervalo porque o número exato é uma decisão de
infraestrutura/operações, não uma decisão por pedido.

Backup técnico é responsabilidade operacional da plataforma (disaster
recovery); exportação de dados é um pedido do utilizador, gerada sob pedido
mediante ação explícita, e não substitui nem é substituída pelo backup
técnico — são mecanismos com finalidades diferentes. **Esta fatia não altera
a infraestrutura real de backup** — os valores em `config/retention.php` são
apenas a política documentada, não uma alteração ao que já corre em
produção.

Exportações de dados geradas pelo utilizador ficam disponíveis para download
durante 24 horas (`config('retention.data_export_availability_hours')`) antes
de limpeza automática — ver secção seguinte.

## Anonimização — dívida explícita

Pseudonimização — por exemplo, substituir um nome por um identificador
mantendo os registos ligáveis entre si através desse identificador — **não é
anonimização**. Anonimização real e verificada exige que a reidentificação
deixe de ser possível, mesmo cruzando com outras fontes de dados.

**Este código não tem, hoje, nenhum mecanismo capaz de garantir anonimização
real e irreversível.** Até que tal mecanismo exista e seja verificado, este
documento — e o produto — nunca deve afirmar que um dado foi "anonimizado".
As únicas afirmações válidas são "eliminado" (o registo deixou de existir) ou
"pseudonimizado" (o identificador direto foi substituído, mas os registos
continuam ligáveis), e só quando forem verdadeiramente verdade. Anonimização
real fica marcada como dívida técnica explícita, para trabalho futuro.

> **Atualização de 2026-12-02 — o que existe, e o que esta secção continua a
> dizer.** Depois de este texto ser escrito passaram a existir dois mecanismos
> a que o código e outros documentos chamam «anonimização»:
> `AnonymiseClosedAccount` (contas pessoais encerradas: a identidade do
> professor e as identidades dos alunos são esvaziadas ou eliminadas, e as
> linhas pedagógicas ficam — [account-closure.md](account-closure.md)) e
> `AnonymiseSupportRequest` (pedidos de suporte resolvidos há 24 meses —
> [Central de Suporte](#central-de-suporte-adr-0011)). A frase «não tem nenhum
> mecanismo» deixou, por isso, de descrever o código.
>
> A cautela desta secção **não foi levantada**: nenhum dos dois mecanismos foi
> objeto de uma verificação de que a reidentificação é impossível (as linhas
> que ficam continuam ligadas entre si, e pode restar texto livre escrito pelo
> professor). Se o resultado é «anonimização» em sentido jurídico é uma questão
> **por validar**, que este documento não resolve; os textos legais públicos
> não devem assentar nessa qualificação sem essa validação.

## O que é eliminado ou esvaziado hoje

Acrescentado a 2026-12-02. Tudo o que se segue foi lido em `routes/console.php`
e nas ações correspondentes, em `main`.

| O quê | Quando | Quem executa |
|---|---|---|
| Fotografias e logótipo lidos de uma cópia em restauro (`data-imports/<carregamento>-imagens/`) | Com o carregamento: confirmação, cancelamento, falha ou expiração; uma pasta órfã sai com a limpeza horária depois de um dia | `DataImportTempStorage::delete`, `data-imports:prune` |
| Identidade de uma conta pessoal encerrada (professor, identidades e fotografias dos alunos, identidade da escola, texto dos acompanhamentos, textos livres individuais enumerados em [account-closure.md](account-closure.md), nomes dos alunos copiados nos documentos congelados — pautas guardadas e os seus ficheiros, intercalares, momentos e pré-visualizações de impacto); as linhas pedagógicas ficam | Fim da janela de 60 dias | `retention:execute`, diariamente às 03:40 → `AnonymiseClosedAccount` |
| Pedidos de suporte: lembrete aos 23 dias, resolução automática aos 30, esvaziamento aos 24 meses | Ver a matriz da Central de Suporte | `support:retention`, diariamente |
| Métricas de utilização: eventos (35 dias), agregados (180 dias) | Por antiguidade | `usage:prune`, de hora a hora |
| Registos de consumo de IA (`ai_usage_events`): 13 meses de calendário, contando o corrente (`retention.ai_usage_months`) | Por antiguidade | `ai-usage:prune`, diariamente às 03:20 |
| Métricas de utilização de quem se opõe ou pede o encerramento | No próprio momento | `ForgetUsageData` |
| Ficheiros temporários: exportações pessoais, restauros por confirmar, importações de lista de turma e de grelha, exportações para o Inovar. A análise de um restauro (`data_imports.canonical_snapshot`, cifrada desde a 0.332.2) sai quando a sessão termina ou expira — ver [data-import.md](data-import.md#a-análise-do-ficheiro-canonical_snapshot--cifrada-e-com-prazo-0332-1-b-3) | Depois de expirarem | `data-exports:prune`, `data-imports:prune`, `roster-imports:prune`, `correction-imports:prune`, `inovar-exports:prune`, de hora a hora |
| Importação de grelha cancelada ou abandonada (desde 23/12/2026): o ficheiro carregado; no `canonical_snapshot`, os alunos, as respostas, as notas, os totais, os avisos e a metadata da origem, e do `instrument` só ficam `applied_on` e `source_total`; o `original_filename` e a coluna `source_metadata`; no `mapping_snapshot`, tudo menos `mode` e `result_mode`. Ficam os grupos, as perguntas e as cotações, e as contagens do que foi lido | No cancelamento, ou quando o prune encerra uma importação abandonada. Se o disco recusar o ficheiro, o prune volta a tentar | `DiscardCorrectionImport`, usado por `CorrectionImportController::destroy` e por `correction-imports:prune`. As importações encerradas antes desta data não são alteradas |
| Uma turma, definitivamente | Por ação do titular, nas condições descritas acima | Ação manual |

**O que continua sem eliminação automática:** os dados pedagógicos fora da
janela de retenção, os eventos de auditoria (`audit_events`) e os logs técnicos
da aplicação. O estado de cada um em produção (rotação de logs, rotação de
cópias) é da operação e não foi verificado para esta atualização.

## O que NÃO é apagado automaticamente

> **Nota de 2026-12-02.** O primeiro ponto desta lista, tal como foi escrito na
> Fatia 5, dizia que não existia «nenhum job de purga, anonimização ou
> eliminação real de dados». Foi corrigido; a tabela acima diz o que existe.

- Nenhum processo automático apaga dados pedagógicos nem dados de uma
  organização institucional. A execução do encerramento de uma conta pessoal
  esvazia a identidade e mantém as linhas (ver a tabela acima).
- Sair de uma organização ou ser removido de uma turma nunca apaga dados
  pedagógicos — ver [docs/membership-lifecycle.md](membership-lifecycle.md)
  para o que acontece à associação de uma pessoa a uma organização/turma; os
  dados de avaliação em si não são tocados por isso.
- Pedir o encerramento de uma conta pessoal ou de uma organização
  institucional (Fatia 5) também não apaga nada — ver
  [docs/account-closure.md](account-closure.md). O único efeito imediato é
  bloquear escrita pedagógica nova; ao fim da janela de recuperação, o registo
  fica **elegível**, e é o `retention:execute` do dia seguinte que age sobre uma
  conta pessoal.
- A primeira limpeza automática de ficheiros que este produto teve (hoje há
  outras, na tabela acima) é a de ZIPs de exportação de dados expirados — um artefacto de conveniência gerado
  para o utilizador, nunca o dado de origem. `app/Console/Commands/PruneDataExports.php`
  remove o ficheiro do disco privado depois de `expires_at` e limpa o
  `disk_path` da linha correspondente; `DataExportPolicy` já recusa o
  download antes disso, mesmo que a limpeza ainda não tenha corrido. Agendado
  em `routes/console.php` (`data-exports:prune`, a cada hora, junto dos
  restantes prune commands do produto). Não apaga nem toca em nenhum dado de
  origem — só o ZIP gerado.

  A Fatia 5 corrigiu um bug real neste comando: ao correr a partir do
  scheduler (sem pedido HTTP), nenhuma organização está resolvida no
  container, e a query batch (`update(['disk_path' => null])`) sobre
  `DataExport` — tenant-scoped por natureza — lançava
  `TenantNotResolvedException` a cada execução, silenciosamente, desde que a
  Fatia 4 o agendou. O teste existente não apanhou isto porque corria logo a
  seguir a um pedido HTTP simulado, que deixava um tenant "preso" no
  container. Corrigido com `withoutGlobalScope('organization')` — o mesmo
  padrão já usado nos relatórios administrativos cross-tenant — e coberto por
  um teste que força `CurrentOrganization::forget()` antes de correr o
  comando, replicando exatamente a condição real do scheduler.
- A Fatia 6 acrescenta a mesma limpeza para o caminho inverso: `php artisan
  data-imports:prune`, também de hora a hora, fecha qualquer restauro de
  backup ainda por confirmar depois de expirado e remove o ficheiro
  carregado do disco privado — nunca os dados já restaurados. Detalhe em
  [docs/data-import.md](data-import.md).

## Caderno da turma (0.161.0)

`class_notebook_entries` guarda texto livre que **só o autor lê** — nem os
colegas da mesma turma, nem o responsável da organização. A única exceção é
o suporte técnico durante um apoio pedido, que o pode ler e nunca o altera
(decidido a 2026-10-10; desde a 0.161.1 o ecrã não tem indicação de privacidade,
porque tudo no caderno é privado). O ciclo de vida
segue o dos restantes registos pedagógicos, com três notas:

- **Eliminar é soft delete**, como em `evidence_records`: o registo sai do
  caderno e a linha fica, sem «recuperar» na interface. Nenhum job o purga.
- **Arquivar a turma não lhe toca.** O caderno continua consultável pelo
  autor; nada é copiado para outra turma nem para outro ano letivo.
- **Bloqueia a eliminação definitiva da turma** (`SchoolClassHistory`,
  FK RESTRICT, incluindo linhas eliminadas). Uma cascata faria um colega dono
  da turma eliminar os registos privados de outro professor.

Não há eventos em `audit_events` para o caderno, de propósito: a auditoria da
organização é lida pelo responsável, e expor-lhe-ia a existência e o ritmo dos
registos privados. A rastreabilidade fica na linha (`author_id`,
`created_at`, `edited_at`, `deleted_at`). No encerramento de uma conta, as
linhas ficam como todo o restante conteúdo — já ninguém as lê.

**Backup (schema v14).** A exportação de dados leva o caderno de quem
exporta — nunca o de um colega, nem para o responsável da organização — e
nunca os registos eliminados; o restauro só os repõe na conta do autor e
nunca faz reaparecer um registo eliminado no destino. O dump diário da base
(`scripts/backup-database.sh`) é integral: leva a tabela inteira, eliminados
incluídos, como leva os `evidence_records` eliminados. Detalhe em
[backup-schema.md](backup-schema.md#caderno-da-turma-schema-v14).

## Outras atividades do horário (0.168.0)

`timetable_activities` guarda a configuração pessoal do horário de UM professor
(direção de turma, apoios, clubes, reuniões, coordenação). Não é conteúdo pedagógico e
não tem história a proteger, por isso o ciclo de vida é o mais simples:

- **Eliminar a conta ou a organização apaga-as** (`user_id` e `organization_id`
  são CASCADE). Ao contrário do caderno, não bloqueiam nada.
- **Eliminar a turma referida não as apaga**: `class_id` é `NULL ON DELETE` —
  a turma é só uma referência informativa.
- **Arquivar a turma não lhes toca**; a atividade continua no horário do
  professor, porque não é uma aula dessa turma.
- **Anonimização** (`AnonymiseClosedAccount`): as atividades do professor são
  apagadas, sem história a proteger — a única coisa que guardam é a designação
  que ele escreveu (até 60 caracteres).
- **Exportação e backup**: só as do próprio exportador (schema v17); nunca as
  de um colega.
- Nunca geram aulas nem assiduidade.

## Registo por sessão das outras atividades (0.170.0)

`timetable_activity_sessions` guarda o sumário que o professor escreveu em cada
sessão. Ao contrário da atividade, **é texto dele**, e o ciclo de vida protege-o:

- **Só nasce quando o professor guarda.** Ver o horário ou a semana nunca cria
  uma sessão; nada converte atividades existentes em sessões.
- **Eliminar o bloco com registos não apaga**: fecha a vigência e as sessões com
  registos ficam (e continuam a identificar-se pela cópia de título, tipo e
  turma). Sem registos, o bloco e as sessões vazias saem. A FK para a atividade
  é `NULL ON DELETE` — nunca `CASCADE` (apagaria sumários) nem `RESTRICT`
  (partiria a eliminação da conta).
- **Editar o bloco nunca altera uma sessão com registos**: mantém data, horas,
  título, tipo e turma. As sem registos acompanham o bloco ou saem.
- **Eliminar a turma referida não as apaga** (`class_id` `NULL ON DELETE`); apagar
  um ano letivo em rascunho também não (`academic_year_id` `NULL ON DELETE`).
- **Eliminar a conta ou a organização apaga-as** (`user_id` e `organization_id`
  `CASCADE`).
- **Anonimização** (`AnonymiseClosedAccount`): as sessões do professor são
  apagadas **antes** das atividades — são o texto que ele escreveu — e contadas
  em `timetable_activity_sessions`. A tabela chama-se assim, e nunca `sessions`,
  porque a anonimização apaga a tabela de sessões de login do Laravel.
- **Exportação e backup**: só as do exportador (schema v19, coleção
  `timetable_activity_occurrences`); folha «Outras atividades» no Excel de
  «Exportar os meus dados» e Excel próprio do histórico.
- **Permissões**: só o dono vê e edita (404 aos outros); os coprofessores da
  turma associada não têm acesso — a turma é só uma referência. Em acesso técnico
  (ADR-0014) lê-se, não se escreve.
- Recuperação: [activity-sessions-recovery.md](activity-sessions-recovery.md).

## Apoios e diário de intervenção (E13, incremento D)

Um apoio é uma «outra atividade» com alunos; o seu diário são as sessões que ela gera. **Uma sessão
com participantes é história do acompanhamento, não nota pessoal** (D8): o ciclo de vida muda para essas
linhas e só para elas — uma sessão **sem** participantes continua a comportar-se exatamente como acima.

- **Titularidade.** A sessão guarda a autoria (`user_id`). As linhas por aluno
  (`timetable_activity_session_participants`) têm a chave da sessão, do aluno e da organização em
  **`RESTRICT`**, como `lesson_attendances`: apagar a sessão — ou a conta do autor, cuja cascata chega à
  sessão — **falha por inteiro** enquanto houver participantes. As sessões sem participantes continuam a sair
  em cascata com a conta.
- **Texto protegido.** `next_steps` e a observação individual são cifrados em repouso; o `summary` de uma
  sessão com participantes guarda-se cifrado com o prefixo `lapis-enc:v1:` (as linhas antigas continuam em
  claro e leem-se tal como estão). A partilha com os professores da turma é um ato do autor, por registo, e
  desligado por omissão.
- **Encerramento de conta** (`AnonymiseClosedAccount`). Conta **pessoal**: as sessões com participantes ficam
  só como esqueleto — sumário, próximos passos, observações e partilhas eliminam-se com o resto do que o
  professor escreveu (`support_texts`) — e as sem participantes e todas as atividades saem como sempre.
  **Instituição**: as sessões com participantes ficam **como estão**, com a autoria original; os apoios com
  alunos **fecham** (a vigência acaba hoje e os participantes saem com ele; `supports_closed`); as sessões
  sem participantes e as atividades sem alunos saem como sempre.
- **Saída ou remoção de um membro** (`CloseMemberSupports`). Os seus apoios com alunos fecham; as sessões
  ficam. Quem passa a acompanhar um aluno depois lê a fatia dele nas sessões anteriores (D8), nunca as notas
  dos outros alunos nem o sumário.
- **Eliminar o bloco.** Sem registos, sai com os participantes (`CASCADE` da atividade). Com sessões com
  registos fecha, e os participantes saem na mesma data; as sessões ficam.
- **Um participante que sai** (data de saída, inclusiva) fica nas sessões anteriores e não nas seguintes; um
  participante retirado da lista só se apaga se nunca esteve numa sessão — senão sai ontem.
- **Exportação e backup**: só o que o autor escreveu (schema v34); restauro só numa conta pessoal, na conta
  do próprio ([backup-schema.md](backup-schema.md#apoios-e-di%C3%A1rio-schema-v34)). Nunca uma notificação,
  um email, a pesquisa global, o título de uma página nem um contexto de IA.
- Recuperação: [activity-sessions-recovery.md](activity-sessions-recovery.md#apoios-e-diário-de-intervenção-e13-incremento-d).

## Acompanhamentos (E13, incremento C)

`accompaniments` guarda a relação entre um profissional e um aluno, com a finalidade da
intervenção e a informação partilhada — **texto cifrado em repouso** sobre uma criança.

> **Nota de 2026-12-17.** A cifra descrita aqui é a do próprio acompanhamento. O texto das medidas e das suas
> revisões, e a descrição dos registos pedagógicos, estão em campos que ainda **não** são cifrados (extensão em
> curso; ver [educacao-especial-arquitetura.md](educacao-especial-arquitetura.md) §6, «Estado da cifra»). A
> avaliação de impacto do conjunto está em [aipd-dados-alunos.md](aipd-dados-alunos.md).
Nunca se apaga pela aplicação: terminar preenche `ended_at`/`ended_by` e fecha `ends_on`.
Todas as chaves são `restrict`: nem um aluno nem uma conta desaparecem levando a história.

- **O acesso cai no pedido seguinte**: terminar, ou o fim passar, retira o acesso — não há
  permissões em cache.
- **Saída de um membro de uma instituição** (sair ou ser removido): os seus
  acompanhamentos **terminam**, com auditoria (`accompaniment.ended`, motivo
  `member_left` ou `member_removed`), e ficam como **história da instituição**, com a
  autoria original (D8). O novo profissional do mesmo aluno lê a história não privada.
- **Encerramento de conta pessoal** (`AnonymiseClosedAccount`): o texto (`purpose`,
  `shared_note`) de todos os acompanhamentos da conta pessoal é **eliminado** com o resto,
  a identificação dos alunos **sem inscrição** (nome ou iniciais) sai com as identidades
  (`student_identities` da organização), e os acompanhamentos terminam. As linhas ficam,
  como as restantes, sem nada que identifique alguém. Contado em `accompaniment_texts`
  e `accompaniments_ended`.
- **Encerramento de conta de um membro de uma instituição**: os acompanhamentos que tinha
  na instituição terminam (motivo `account_closed`, sem causador) e **ficam com o texto**,
  como história da instituição; a conta deixa de poder autenticar-se.
- **Exportação e backup** (esquema v33): só os do exportador, em qualquer estado; o aluno
  sem turma viaja no bloco da linha, só com pseudónimo se o exportador já não lhe chega.
  **Restauro**: numa conta pessoal, para a mesma conta; numa instituição, não
  (`docs/backup-schema.md`).
- **Fora de qualquer contexto externo**: nada dele entra em pesquisa, notificações, emails,
  títulos de página nem em qualquer pedido à IA.
- **Auditoria** (sem texto nem nomes): criar, atualizar, terminar, e uma abertura da ficha
  por utilizador, aluno e dia. Segue a retenção da auditoria (3 anos).

## Acompanhamento dos registos (0.164.0)

`record_followup_cases` e `record_followup_confirmations` guardam o alerta
de cada caso (aluno × turma × período × tipo) e as declarações «Registado no
Inovar» do professor; a contagem nunca é guardada. Não têm nomes nem texto
livre — só ids, datas e, nas declarações, os ULID e as datas dos registos
abrangidos. Bloqueiam a eliminação definitiva da turma, da inscrição e do
período, como os registos.

**Backup (schema v15).** A exportação leva os casos e todas as declarações
das turmas que quem exporta leciona, e a folha legível «Acompanhamento»; o
restauro liga tudo por ULID, nunca duplica, nunca sobrescreve o destino,
nunca recria um registo eliminado e nunca atribui uma declaração a quem
importa. O dump diário integral leva as duas tabelas. Detalhe em
[backup-schema.md](backup-schema.md#acompanhamento-dos-registos-schema-v15).

## Âncora de leitura de uma medida (0.287.0, E17)

`intervention_reading_anchors` guarda, para a medida da turma que nasceu de uma leitura de resultados, a
observação que a fundamentou: origem (um momento consolidado ou um período lido ao vivo), data da leitura,
domínio, critério com que se escolheram os alunos e, só numa leitura ao vivo, os valores (e bandas) dos
alunos da medida, **cifrados** (`student_values`). **Não tem texto livre**, nem coluna de resultado ou
eficácia, e é **imutável**: nunca se atualiza.

- **Fonte dos valores.** Num momento consolidado, nenhum valor se copia: ficam no conteúdo congelado do
  momento, que já tem o seu ciclo de vida (§3 de [product-direction.md](product-direction.md)). Numa leitura
  ao vivo, os valores só existem na âncora.
- **Eliminação.** Segue a da medida (eliminação lógica; a âncora fica com ela e volta com ela). Nada a apaga
  por si, e a chave é RESTRICT: um momento com medidas apoiadas nele não se elimina.
- **Eliminar uma inscrição.** A âncora não tem chave para a inscrição: identifica os alunos por `enrollment_ulid`
  dentro dos valores. Uma inscrição com uma medida de aluno ou de grupo é impedida de sair pela mesma regra de
  sempre (`intervention_enrollment`, «estratégias e medidas»); numa medida da turma, a inscrição que pode sair
  (sem avaliações) nunca tem valor — só uma entrada «sem dados» —, que deixa de se ler.
- **Encerramento de uma conta pessoal** (`AnonymiseClosedAccount`). **A âncora fica como está.** É a regra que
  já existe para os resultados dos alunos: as classificações, as pautas e os momentos ficam, e o que sai é o texto
  livre. Os valores da âncora são números e bandas desses mesmos resultados,
  cifrados e sem nome; não há texto a apagar. Em instituições fica como história delas.
- **Exportação e restauro (schema v53).** Viaja com a medida; restauro só de inserção, sem reescrever uma âncora
  que a conta já tem. Detalhe em [backup-schema.md](backup-schema.md).
- **Auditoria.** A criação da medida regista só ids, o critério e uma contagem (`reading_anchor`): nunca valores,
  bandas, nomes nem datas de aluno.
- **Fora de qualquer contexto externo**: nada dela entra em pesquisa, emails, títulos nem pedidos à IA.

## Métricas de utilização (0.163.0)

`usage_events` e `usage_daily_rollups` (painel interno `/admin/usage`, ver
[usage-insights.md](usage-insights.md)) guardam, por dia, que funcionalidades
cada conta usou e que ações concluiu — sem conteúdo nem dados de alunos.

| Dados | Prazo | Quem o executa |
| --- | --- | --- |
| Eventos detalhados | **35 dias** (`retention.usage_events_days`, proposta) a contar do instante do evento, **agregados ou não** — no máximo 35 dias e uma hora | `usage:prune`, de **hora a hora** (aos 7 minutos) |
| Agregados diários por pessoa | **180 dias** (`retention.usage_rollups_days`, proposta) depois do dia a que se referem | `usage:prune`, de hora a hora |
| Dias sem dados (`usage_coverage_gaps`: só o dia e o motivo) | o mesmo dos agregados | `usage:prune`, de hora a hora |
| Data de cada primeiro passo (`usage_user_states.first_*_on`) | **180 dias** (o prazo dos agregados); depois fica só «atingido», sem data | `usage:prune`, de hora a hora |
| Estado «atingido» de cada primeiro passo (`first_*_reached`) | enquanto a conta existir | apagado na oposição, no pedido de encerramento e na anonimização |
| Tudo o que é de quem pediu o encerramento | **no pedido** (não no dia 60); o cancelamento não recupera | `RequestPersonalAccountClosure` → `ForgetUsageData` |
| Tudo o que é de quem se opôs | no momento da oposição | definições da conta (ou `lapis:usage-opt-out`) → `SetUsageOptOut` → `ForgetUsageData` |

Se a agregação parar mais tempo do que o prazo dos eventos, os eventos saem na
mesma; os dias que expiram por agregar ficam registados como dias sem dados (só
o dia e o motivo) e o painel mostra-os como «sem recolha», nunca como zero.

É a primeira tabela do produto com eliminação **por antiguidade**, e de
propósito: não são dados do professor nem dos alunos, são um instrumento de
medida, e um instrumento de medida não precisa de se lembrar de tudo para
sempre. O backup diário integral leva-as como leva o resto da base; a
exportação «Exportar os meus dados» não (não são trabalho do professor).

## A regra do ponteiro (0.101.3)

> **Nunca limpar `stored_path`/`disk_path` antes de o ficheiro estar
> comprovadamente removido.**

Não é uma preferência de estilo. O ponteiro é o **único registo de quem eram
os dados** que um upload privado continha: uma vez a `null`, um ficheiro que
sobreviva em disco deixa de ser atribuível a qualquer organização, e a limpeza
retroativa passa a ser feita por data de modificação e a olho. Um ficheiro
retido é um problema; um ficheiro retido *e* órfão é um problema pior.

O que tornava isto fácil de errar: o adaptador local do Flysystem começa o seu
`delete()` por `file_exists()` e sai em silêncio quando este é falso — mas
`file_exists()` responde falso tanto a «não existe» como a «este diretório não
me deixa ver», e só o primeiro é prova. Um diretório privado nasce `0700` (ver
armadilha 10 em [deployment.md](deployment.md)), portanto a segunda hipótese é
real e foi exatamente o que aconteceu em produção.

A resposta está em `App\Support\Storage\RemovalOutcome`, que dá três respostas
em vez de duas — `Removed`, `AlreadyAbsent`, `Failed` — e onde `AlreadyAbsent`
só é devolvido quando a ausência é **verificável**. Tudo o resto, incluindo
«não consegui perceber», é `Failed`, e um `Failed` deixa a linha exatamente
como estava para a execução seguinte tentar de novo.

### Estados finais de `DataImport`, e o ficheiro de cada um

`DataImportStatus::isFinal()` diz que «the uploaded file has no reason to exist
past this point». Até 0.101.3 nada agia sobre essa frase no caso `Failed`.

| Estado | Final? | Quem remove o ficheiro |
|---|---|---|
| `uploaded` / `validated` | não | `data-imports:prune`, passagem 1, depois de `expires_at` |
| `imported` | sim | `DataImportController::confirm()` ao concluir |
| `cancelled` | sim | `DataImportController::destroy()` ao cancelar |
| `failed` | sim | `DataImportController::confirm()` no `catch` — **novo em 0.101.3**; antes ficava indefinidamente |

E por baixo de todos, a **passagem 2** do `data-imports:prune`: qualquer estado
final que ainda tenha `stored_path` depois de expirado tem o ficheiro removido
e o ponteiro limpo, **sem reescrever o estado**. Um import que falhou, falhou;
o que se corrige é o ficheiro que não devia ter-lhe sobrevivido. É a rede por
baixo dos três caminhos da tabela, para o caso de qualquer um deles não ter
conseguido apagar na altura.

### Os irmãos, e onde o desenho é legitimamente diferente

`correction-imports:prune`, `data-exports:prune`, `roster-imports:prune` e
`inovar-exports:prune` passaram a ter a mesma proteção de listagem, o mesmo
delete verificado e o mesmo código de saída. Duas diferenças ficam de pé de
propósito:

- **`roster-imports` e `inovar-exports` não têm ponteiro em base de dados** —
  são pastas por token, identificadas por data de modificação. A regra do
  ponteiro não se lhes aplica; a da listagem sim.
- **`ImportCorrectionGrid` limpa `stored_path` dentro da transação e só depois
  apaga o ficheiro.** É deliberado e está documentado no próprio ficheiro: se a
  transação reverter depois desse ponto, a linha aponta para nada, que é a
  direção segura de falhar. O ficheiro que sobreviva a essa janela **fica sem
  ponteiro** — e é por isso que a varredura de órfãos o apanha na passagem
  seguinte. **Não foi uniformizado**: mexer nas fronteiras de transação de um
  serviço de escrita académica não pertence a uma fatia sobre retenção de
  ficheiros, e o controlo compensatório existe e está testado.

## Configuração de retenção

Os valores por omissão vivem em `config/retention.php` e são lidos através de
`App\Support\Retention\RetentionPolicy`. **Não são configuráveis por
professor** — são uma política de plataforma, uniforme para toda a
instalação.

Overrides ao nível da organização/instituição (por exemplo, uma escola com
obrigação contratual de conservar dados por mais tempo) são uma extensão
futura possível, limitada pelos limites legais/contratuais aplicáveis — não
implementada nesta fatia.

## Central de Suporte (ADR-0011)

| O quê | Janela | Onde vive o número |
| --- | --- | --- |
| Pedido `open` ou `in_progress` | **sem expiração** | — |
| Pedido `waiting_for_user` — lembrete | **23 dias** | `retention.support_waiting_reminder_days` |
| Pedido `waiting_for_user` — auto-resolve | **30 dias** | `retention.support_waiting_auto_resolve_days` |
| Pedido `resolved` — conteúdo completo | **24 meses** de `resolved_at` | `retention.support_resolved_months_retained` |

Executado por `support:retention`, agendado às **03:50** — dez minutos depois de
`retention:execute`, porque os dois podem tocar nas mesmas contas e correr em
série evita que a ordem seja uma questão de sorte.

**A anonimização é verdadeira.** Passados os 24 meses sem suspensão em vigor,
`requester_name`, `requester_email`, `user_id`, `organization_id`, `subject`,
`description`, `technical_reference`, `technical_route` e `retention_hold_note`
vão a **NULL**; as mensagens e os registos de entrega são **apagados**. Sem
marcas de substituição — as colunas nascem nullable exactamente para isto, ao
contrário de `AnonymiseClosedAccount`, que usa marcas porque a linha do
utilizador tem restrições `NOT NULL` a satisfazer.

Sobrevive o que serve estatística e não identifica ninguém: `reference`,
`category`, `source`, `status`, `app_version`, os carimbos temporais, o
`technical_code` (vocabulário fechado) e os campos da suspensão **excepto a
nota**.

**Suspensão (`retention hold`).** Motivo de vocabulário fechado — `legal_dispute`,
`fraud_investigation`, `statutory_obligation`, `formal_proceeding`, `other` —
aplicada e libertada por platform-admin. Trava **apenas** a anonimização: o
lembrete e o auto-resolve continuam a correr. **Libertar não reinicia o
relógio**: a janela conta sempre de `resolved_at`, e um hold levantado depois
dos 24 meses é anonimizado na execução seguinte.

**Reabrir para o relógio.** Uma resposta de quem abriu um pedido resolvido põe
`resolved_at` a NULL: enquanto estiver activo, nada é anonimizado, e a contagem
só recomeça no próximo `resolved_at`.

### Matriz de retenção — Central de Suporte

| Dados | Titular | Estado | Contagem começa | Prazo | Finalidade | Operação final | Suspensão | Backups |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Pedido e mensagens | Quem escreveu (com ou sem conta) | `open` / `in_progress` | — | **sem prazo** | Responder ao pedido em curso | nenhuma | n/a | rotação documentada |
| Pedido e mensagens | idem | `waiting_for_user` | `waiting_since` | **23 dias** | Lembrar quem não respondeu | email de lembrete, uma vez (`waiting_reminder_sent_at`) | **não trava** | idem |
| Pedido e mensagens | idem | `waiting_for_user` | `waiting_since` | **30 dias** | Fechar o que ficou sem resposta | `resolved`, `auto_resolved = true`, mensagem de sistema | **não trava** | idem |
| Pedido, mensagens, entregas | idem | `resolved` | `resolved_at` | **24 meses** | Conservar o histórico enquanto útil | anonimização (ver abaixo) | **trava** | idem |

**A operação final aos 24 meses**, executada por `support:retention` (03:50):

- **NULL** — `requester_name`, `requester_email`, `user_id`, `organization_id`,
  `subject`, `description`, `technical_reference`, `technical_route`,
  `retention_hold_note`.
- **DELETE** — `support_messages`, `support_notification_deliveries`.
- **Sobrevive** — `reference`, `category`, `source`, `status`, `app_version`,
  `technical_code`, carimbos temporais, e os campos da suspensão excepto a nota.

**Reabertura.** Uma resposta de quem abriu um pedido resolvido põe `resolved_at`
a NULL: a contagem dos 24 meses **para**, e só recomeça no próximo
`resolved_at`. Um pedido activo nunca é anonimizado.

**Suspensão.** Motivo de lista fechada (`legal_dispute`, `fraud_investigation`,
`statutory_obligation`, `formal_proceeding`, `other`), aplicada e levantada só
por platform-admin. Trava **apenas** a anonimização — o lembrete e o
auto-resolve correm à mesma. Levantá-la **não reinicia o relógio**: a janela
conta de `resolved_at`, e uma suspensão levantada depois dos 24 meses é
anonimizada na execução seguinte. A nota interna é o único campo do hold que a
anonimização apaga.

**Backups.** Não se declara aqui um prazo próprio para a Central: aplica-se a
rotação de cópias já documentada nesta página, e um pedido eliminado pode
subsistir numa cópia até essa cópia ser substituída. Nenhum prazo novo é
afirmado porque nenhum existe em código para o sustentar.
