# Encerramento de conta e de organização — ciclo de vida recuperável

Fatia 5. Este documento descreve o **mecanismo** de encerramento voluntário e
recuperável de contas pessoais e de organizações institucionais. A **política**
de números (60/90 dias, e o resto da retenção técnica) está em
[docs/data-lifecycle.md](data-lifecycle.md); aqui está como o fluxo funciona.

## O que isto NÃO é

Três conceitos distintos, propositadamente nunca confundidos no código:

| | O quê | Quem decide | Reversível | Onde |
|---|---|---|---|---|
| **Desativação** | Corta o acesso de uma pessoa | Operador (backoffice) | Sim, imediatamente | `users.deactivated_at`, `EnsureUserIsActive` |
| **Encerramento** | Pedido voluntário de fecho, com janela de recuperação | A própria pessoa / o responsável da organização | Sim, dentro da janela | `closure_requested_at` / `scheduled_deletion_at` — este documento |
| **Eliminação definitiva** | Apagar mesmo | Excecional, administrativo | Não | `App\Actions\Users\DeleteUserAccount` |

A desativação (`users.deactivated_at`) e a eliminação definitiva
(`DeleteUserAccount`) já existiam antes desta fatia e **não foram
reaproveitadas** para implementar o encerramento — têm colunas, guardas e
fluxos próprios. Ver `app/Http/Middleware/EnsureUserIsActive.php` para a
desativação.

## O modelo: dois timestamps, sem estado próprio

```
users.closure_requested_at    | organizations.closure_requested_at
users.scheduled_deletion_at   | organizations.scheduled_deletion_at
```

Nenhuma tabela de estado nova, nenhuma enum de lifecycle. A leitura é direta:

| | `closure_requested_at` | `scheduled_deletion_at` |
|---|---|---|
| Ativa | `null` | `null` |
| Encerramento pedido | preenchido | preenchido |
| Recuperada/cancelada | `null` (limpo) | `null` (limpo) |
| Elegível para eliminação | preenchido | `<= now()` |

A exceção é a execução que não conclui por um ficheiro que não sai: essa tem
estado próprio, persistido (`account_closure_incidents` — ver «Encerramento
pendente», em «Execução do encerramento»).

`scheduled_deletion_at` é calculado **uma vez**, no momento do pedido, como
`closure_requested_at + N dias`, lendo `RetentionPolicy` nesse instante — e
fica assim independentemente de a configuração mudar depois. Isto é
deliberado: um pedido já em curso mantém o prazo que foi prometido; um
operador que altere `config/retention.php` no futuro não move a meta a meio
do caminho de ninguém.

A recuperabilidade em si, porém, **não** é decidida por comparação direta a
`scheduled_deletion_at` — é sempre `App\Support\Retention\ClosureRetention`
(já existente, já testada antes desta fatia:
`tests/Unit/Retention/ClosureRetentionTest.php`) que decide, comparando
`closure_requested_at` com a política **atual**. Nas condições normais os
dois cálculos coincidem exatamente; `ClosureRetention` é a autoridade única.

Cancelar **limpa** os dois campos a `null` em vez de gravar um terceiro
estado "cancelado" — não há necessidade de o distinguir de "nunca foi
pedido", e o evento de auditoria (`account.closure_cancelled` /
`organization.closure_cancelled`) já guarda quando e por quem, com timestamp
próprio.

## Conta pessoal

**Pedir:** `POST /settings/account-closure` →
`App\Actions\Accounts\RequestPersonalAccountClosure`. Sempre sobre
`$request->user()` — nunca há um `{user}` na rota, por isso não existe
superfície para pedir o encerramento de outra pessoa por esta via.

**Guarda de ownership institucional (§29):** se a pessoa é `owner_id` de
alguma organização `institutional`, o pedido é recusado com uma mensagem
explícita — nunca se fica sem responsável. A pessoa tem de transferir a
responsabilidade primeiro (`TeamController::transferOwnership`, Fatia 4).

**Métricas de utilização (0.163.0):** o pedido é a única coisa que elimina
logo — as métricas de utilização da pessoa (`usage_events`,
`usage_daily_rollups`, `usage_user_states`), via `ForgetUsageData`, na mesma
transação e com a linha da pessoa bloqueada. Não são trabalho do professor nem
são precisas para recuperar a conta, por isso não esperam pelo dia 60. A partir
do pedido nada mais é registado. Ver [usage-insights.md](usage-insights.md).

**Cancelar:** `DELETE /settings/account-closure` →
`App\Actions\Accounts\CancelPersonalAccountClosure`. Recusado fora da janela
de recuperação (`AccountClosureException::noLongerRecoverable`). As métricas
eliminadas no pedido **não** voltam; a recolha recomeça no cancelamento
(`users.usage_resumed_at`), salvo se a pessoa se tiver oposto antes.

**UI:** `resources/js/components/AccountClosure.vue`, na página
`/settings/profile`, no lugar do antigo botão de eliminação imediata em
inglês (`DeleteUser.vue`, removido — ver "Sobre a eliminação imediata"
abaixo). Mostra o pedido/estado/contagem decrescente, nunca decide em JS se é
recuperável — só apresenta o que o backend manda.

## Organização institucional

**Pedir:** `POST /team/closure` → `App\Actions\Organizations\RequestOrganizationClosure`.
Owner-only (`OrganizationMembershipPolicy::requestClosure`, o mesmo padrão de
`remove`/`transferOwnership` da Fatia 4 — `manages()`: `type ===
institutional && $user->owns($organization)`). Um membro recebe 403; um
pedido cross-tenant também (o alvo é sempre a organização corrente resolvida
pelo tenant, nunca um parâmetro de rota).

**Efeito nos membros (§11):** nada é removido. Nenhuma membership, nenhum
`owner_id`, nenhuma turma, nenhum aluno, nenhuma avaliação. O único efeito é
bloquear escrita nova (ver "O que fica bloqueado" abaixo) — para **todos**,
incluindo o próprio owner. Um banner global (`ClosureBanners.vue`, ver
abaixo) avisa qualquer membro, mesmo sem acesso a `/team` (owner-only).

**Cancelar:** `DELETE /team/closure`, owner-only, mesma janela de
recuperação.

**UI:** página `institution/Index.vue`, na rota `institution.index`, com a
secção reutilizável `components/organization/ClosureCard.vue`. A página
«Equipa» mantém apenas a gestão de membros e convites.

## O que fica bloqueado durante a janela

`App\Http\Middleware\EnsureAccountIsOperational`, registado globalmente no
grupo `web` (depois de `ResolveOrganization`, antes de `HandleInertiaRequests`).

A regra é deliberadamente simples: **nunca bloqueia GET/HEAD** — ler continua
sempre possível, o que evita quebrar navegação ou recargas parciais do
Inertia de forma imprevisível. Para pedidos que mutam (POST/PUT/PATCH/DELETE),
se a conta ou a organização corrente estiver em encerramento, só uma lista
explícita de nomes de rota é permitida — tudo o resto recebe 403:

- `logout`
- `account.closure.request` / `account.closure.cancel`
- `organization.closure.request` / `organization.closure.cancel`
- `organizations.switch`
- `data-exports.store`
- `user-password.update`, `password.confirm.store`
- `two-factor.*`, `passkey.*` (prefixos — Fortify/Laravel Passkeys; ver §31,
  "não quebrar passkeys")

Uma lista de permissões, não de bloqueios: o conjunto de rotas seguras
durante o encerramento é pequeno e conhecido: o inverso — enumerar tudo o que
deve ficar bloqueado — cresceria a cada módulo pedagógico novo e falharia
silenciosamente no dia em que alguém esquecesse de o atualizar.

## Multi-organização (§28-§30)

O bloqueio da CONTA aplica-se a qualquer organização em que a pessoa esteja a
trabalhar nesse momento — pedir o encerramento da própria conta impede
atividade em qualquer lado até ser cancelado. O bloqueio de uma ORGANIZAÇÃO
aplica-se apenas a essa organização: mudar para a organização Pessoal, ou
para outra instituição de que a pessoa também seja membro
(`POST /organizations/switch`, sempre permitido), funciona normalmente. Ver
`tests/Feature/Organizations/OrganizationClosureTest.php::closing_one_institution_does_not_affect_the_owners_personal_organization_or_a_second_institution`.

## Exportação durante a janela

Sem bypass de autorização: a pessoa exporta exatamente o que já podia
exportar antes de pedir o encerramento (`DataExportPolicy` inalterada). A
janela apenas garante que `data-exports.store` continua na lista de
permissões do middleware acima.

## Banners e sinalização (§13-§14)

`resources/js/components/ClosureBanners.vue`, montado em `AppLayout.vue`
(o mesmo local do banner de impersonação, para o mesmo tipo de aviso
transversal), lê os props partilhados `accountClosure` /
`organizationClosure` (`HandleInertiaRequests::share()`). O backend decide
`days_remaining` e `recoverable`
(`App\Support\Retention\ClosureStatusPresenter`, construído sobre
`ClosureRetention` já existente); o cliente só apresenta.

## Auditoria

Quatro eventos novos, todos via `App\Services\Audit\AuditLog` (já existente):
`account.closure_requested`, `account.closure_cancelled`,
`organization.closure_requested`, `organization.closure_cancelled`.
Deliberadamente sem eventos `*.deletion_eligible` — seriam derivados do
próprio `scheduled_deletion_at` e re-gravá-los a cada execução do scheduler
duplicaria o trail sem acrescentar informação nova.

## Elegibilidade e pré-visualização (§8, §18-§20) — nunca elimina

`App\Support\Retention\DeletionEligibility` — cross-tenant por natureza
(`withoutGlobalScope('organization')`, o mesmo padrão já usado nos
relatórios administrativos existentes) — lista, só de leitura:

- contas pessoais e organizações institucionais em encerramento, com dias
  restantes e se já são elegíveis para eliminação;
- exportações expiradas ainda por limpar (a mesma verificação que
  `data-exports:prune` já aplica);
- anos letivos fora da janela de retenção pedagógica, por organização
  (`AcademicYearRetentionClassifier`, já existente);
- contagem de eventos de auditoria fora da janela de segurança (3 anos) —
  só a contagem, nunca a listagem, e nunca purgados.

`php artisan retention:status` (opção `--json`) expõe tudo isto. **Não
apaga nada** — é intencionalmente um comando dry-run. O seu par, o comando
que age, é `retention:execute`, descrito a seguir.

## Execução do encerramento — `retention:execute`

Até 2026-08-27 esta secção não existia, e era esse o buraco: pedir o
encerramento começava uma contagem de 60 dias que chegava a zero **e não
fazia nada**. Os dados ficavam onde estavam, indefinidamente.

### Porque anonimiza em vez de apagar

Não é uma escolha de conveniência, é o que o esquema permite. Há **34 chaves
estrangeiras `ON DELETE RESTRICT` para `users`** (todos os `created_by`,
`confirmed_by`, `reviewed_by`, `activated_by`…) e **40 para
`organizations`**. A decisiva: `audit_events.causer_id` é RESTRICT em todas
as organizações — e o próprio `RequestPersonalAccountClosure` grava
`account.closure_requested` com essa pessoa como causer. **Pedir o
encerramento escreve a linha que torna impossível apagar essa conta.**

Isto não é um acidente para contornar. `AdminAccountController::destroy` já
recusa apagar uma conta com dados e diz porquê; o princípio está escrito lá:
apagar histórico para fazer um delete passar «não está em cima da mesa
(§22.4, §31)». `DeleteUserAccount` sempre só funcionou numa conta que nunca
chegou a ser nada, e é por isso que **não** é o executor.

Então a identidade sai e as linhas ficam. O esquema já pôs os dados pessoais
em sítios nomeados — `users` para o professor, `student_identities`
(`display_name` e `school_number` cifrados) para o aluno, com `students` a
guardar só um pseudónimo. O encerramento esvazia esses sítios e retira os
textos livres individuais enumerados abaixo; uma classificação, um registo ou
um relatório sobrevivem, sob o pseudónimo. Os documentos congelados que copiam o
nome dos alunos (relatórios, pautas guardadas, intercalares, leituras dos
momentos, pré-visualizações de impacto) ficam reduzidos ao esqueleto, como se
descreve abaixo; o registo de auditoria segue regras próprias.

### O que faz, por categoria

| Categoria | Ação |
|---|---|
| `users` — nome, email, `email_verified_at` | **Anonimizado**: nome genérico, email `anonimizado-{ulid}@invalido.local` |
| `users` — password, `remember_token`, 2FA | **Invalidado**: password passa a um valor que não é hash válido, 2FA e token limpos |
| `users.deactivated_at`, `anonymized_at` | **Carimbados**: `EnsureUserIsActive` recusa a sessão; `anonymized_at` é o que torna o comando idempotente |
| `passkeys`, `sessions` (do utilizador) | **Eliminados** |
| `classroom_settings`, `classroom_items` (do utilizador) | **Eliminados** — as preferências e os textos próprios da Sala de Aula (frases, atividades, leitura, mensagem de fecho) são da pessoa, não de uma organização. Ver [sala-de-aula.md](sala-de-aula.md) |
| `usage_events`, `usage_daily_rollups`, `usage_user_states` (do utilizador) | **Já eliminados no pedido de encerramento** (métricas de utilização, 0.163.0); a anonimização volta a chamar `ForgetUsageData` por segurança, e não encontra nada. Ver [usage-insights.md](usage-insights.md) |
| `student_identities` da organização pessoal | **Eliminados** — a identificação direta do aluno (nome, número, data de nascimento, fotografia) |
| `organization_identities` da organização pessoal | **Eliminados** |
| Fotografias de aluno dessa organização | **Eliminadas** do disco |
| `organizations.name` da organização pessoal | **Anonimizado** (a organização fica: 40 chaves RESTRICT apontam-lhe) |
| Texto livre sobre cada aluno, na organização pessoal: `instrument_student_comments.body`, `evidence_records.description` dos registos de um aluno (também nos eliminados; as notas da turma ficam) `enrollment_instrument_applicability.reason`, `enrollment_characterisation_source_measures.raw_token` e o rótulo dos materiais acrescentados (`custom:`) em `evidence_record_materials.label` dos registos de um aluno | **Substituídos** pelo marcador `[removido]` (colunas obrigatórias; cifrado onde a coluna se lê cifrada) |
| …e ainda `student_item_scores.state_reason` (exceto os códigos de máquina do motor, por lista exata), `classifications.override_reason` e `.rectification_note`, `enrollments.late_entry_note`, `.import_note` e `.late_assessment_reason`, `subject_participations.note`, `external_subject_results.note`, `self_assessments.reflection`, `self_assessment_responses.text_value`, as seis secções de `enrollment_characterisations`, nas revisões delas (`characterisation_revisions.previous_values`) os valores anteriores (ficam as secções, sem valor), e `enrollment_characterisation_source_measures.unresolved_annotations` | **Esvaziados** |
| Medidas de turma dirigidas a um aluno ou a um grupo (`interventions` com `target_type` `student`/`group`) | **Esvaziadas** como as ancoradas no acompanhamento: textos e notas das revisões; o título passa à designação do tipo. As dirigidas à turma inteira ficam |
| Relatórios da organização pessoal, de todos os tipos | **Reduzidos ao esqueleto** como as sínteses: secções sem texto, `teacher_input` vazio, título com a designação do tipo e, nos finalizados, documento com o tipo, o intervalo, as datas e os títulos das secções (hash recalculado) |
| Pautas guardadas da organização pessoal (`evaluation_sheet_exports`) | **Reduzidas ao esqueleto**: o `payload` fica com a versão, o âmbito, a turma, o período, o momento, os domínios, a escala e o intervalo, mais `erased: true`; saem os alunos, os avisos (dizem o nome de cada um), a leitura escrita no Inovar e o nome de quem a guardou (passa a «Conta encerrada»). `payload_hash` é recalculado sobre o esqueleto. `warning_count` e `exported_with_warnings` ficam como estavam (são contagens) e deixam de corresponder a `payload.warnings`, que fica vazio |
| Ficheiros das pautas exportadas (`file_disk`/`file_path`, a grelha do Inovar preenchida) | **Eliminados** do disco, antes da transação; `file_path`, `file_checksum` e `original_extension` ficam a null — a mesma forma de uma pauta restaurada de um backup, que o ecrã já mostra como «Exportada para o Inovar» sem ficheiro |
| Avaliações intercalares da organização pessoal (`interim_assessments`) | **Reduzidas**: a `snapshot` perde as linhas por aluno (`students: []`, `erased: true`) e fica com a turma, o período, a escala, os domínios e os números da turma (resumo, evolução e distribuições — contagens e médias); `snapshot_hash` recalculado. A `note` do professor é **esvaziada**; o nome do momento fica |
| Momentos de consolidação da organização pessoal (`assessment_moments`) | **Reduzidos**: a leitura estatística (`statistics`) pela regra das intercalares e a síntese do ano (`synthesis`) sem as linhas por aluno (ficam as unidades, os pesos e os domínios), com os dois hashes recalculados. O motivo de uma retificação (`rectification_reason`) e o de uma anulação (`annulment_reason`) passam ao marcador `[removido]` onde havia texto; onde não havia ficam nulos (as restrições da tabela ligam-nos à versão e ao estado). A fundamentação (`basis`) fica como está: tem ulids, versões e hashes, e também os nomes do perfil, da escala e dos períodos — configuração, não alunos. Os hashes das pautas e das intercalares guardados nela deixam de coincidir com os recalculados; nenhum leitor os compara |
| Pré-visualizações de impacto confirmadas (`class_profile_migrations` e `class_domain_reassociations`, `impact_preview`) | **Nome de cada aluno substituído** por «(sem identidade)», o texto que a leitura já usa para um aluno sem identidade; os valores, os períodos e as contagens ficam. O motivo (`reason`, obrigatório) passa ao marcador `[removido]` |
| Títulos dos momentos guardados: `evaluation_sheet_exports.moment_label` e `payload.moment.label`, `assessment_moments.label`, `interim_assessments.name` | **Mantidos**: escolhem-se dos títulos estruturais do ano (ou são o texto curto dado ao momento) e são o que identifica cada registo na lista da turma |
| Turmas, avaliações, registos, relatórios | **Preservados** (as linhas), sob o pseudónimo |
| Organização institucional de que seja membro | **Intocada**, incluindo a membership |

### Organizações institucionais

Quem é responsável (`owner_id`) de uma instituição **não consegue sequer
pedir** o encerramento (`RequestPersonalAccountClosure` recusa e manda
transferir a responsabilidade primeiro). Logo, na execução, a pessoa só pode
ser membro — e a saída de um membro não pode levar as turmas, os alunos nem
as avaliações de uma escola. **A membership fica deliberadamente**: a conta já
não consegue autenticar-se, e remover a linha deixaria `class_teachers`
(também RESTRICT) órfão para aulas que aconteceram mesmo. Pela mesma razão, os
períodos dessa pessoa no histórico da responsabilidade pelas turmas
(`class_teaching_periods`) ficam como estão: guardam só identificadores, e uma
conta anonimizada já não identifica ninguém.

> **A armadilha que isto já apanhou.** `StudentIdentity` **não** usa
> `BelongsToOrganization`: tem coluna `organization_id` mas nenhum scope
> global. Um `runFor($org, fn () => StudentIdentity::query()->delete())`
> **não filtra nada** e esvazia a tabela de todas as organizações da
> plataforma. Aconteceu na primeira versão desta ação e foi o teste de
> isolamento que o apanhou. Qualquer consulta a este modelo tem de filtrar
> `organization_id` explicitamente.

### Ordem: ficheiros primeiro, base de dados depois

Os caminhos das fotografias vivem nas linhas que estão prestes a ser
apagadas, e os das pautas exportadas nas linhas que vão perder o caminho. Uma paragem entre os dois passos deixa linhas órfãs a apontar para
ficheiros que já não existem — e a execução seguinte termina o trabalho,
porque é idempotente. A ordem inversa deixaria ficheiros que ninguém
voltaria a encontrar.

Um ficheiro que recusa sair — uma fotografia ou o ficheiro de uma pauta
exportada — **trava essa conta nessa passagem**, antes de qualquer escrita na
base de dados (`ClosureFilesRemain`). A conta não é anonimizada, continua
devida e `retention:execute` volta a ela na passagem seguinte; os ficheiros que
já saíram não contam como falha da segunda vez. As outras contas do lote seguem
normalmente.

O disco local responde com sucesso a `delete` também quando o ficheiro já não
existia, e a ausência não se volta a verificar: a resposta do disco é a que conta.

### Comando e agendamento

```bash
php artisan retention:execute --dry-run   # conta e lista, sem alterar nada
php artisan retention:execute             # executa
php artisan retention:execute --limit=50  # lote menor
```

Agendado **diariamente às 03:40** (fuso da aplicação, Europe/Lisbon) em
`routes/console.php`, com `withoutOverlapping()`. Diário e não horário: a
janela mede-se em dias.

**O dry run não imprime dados pessoais** — só ids internos e a data do
pedido. É algo que um operador corre para decidir se avança, não uma forma de
ler os nomes de quem pediu para ser esquecido.

### Contas encerradas antes da 0.335.14 — `lapis:closure-texts-backfill`

`retention:execute` não volta a uma conta já anonimizada. Para aplicar a essas
contas os passos de texto livre acrescentados na 0.335.14
(`AnonymiseClosedAccount::eraseIndividualTexts`, que inclui o passo das sínteses)
existe um comando pontual:

```bash
php artisan lapis:closure-texts-backfill           # simula (por omissão): só contagens
php artisan lapis:closure-texts-backfill --apply   # executa
```

Só considera contas com `anonymized_at` preenchido e, em cada uma, só a
organização pessoal. A simulação calcula as contagens com os mesmos métodos,
dentro de uma transação que é sempre desfeita. Cada conta é uma transação; o
que já foi retirado não se reescreve nem se conta, e só uma passagem que mude
alguma coisa fica na auditoria (`account.closure_texts_backfilled`, só
contagens), registada na mesma transação da conta. A saída tem ids internos e contagens.

**O comando de reposição cobre apenas os textos de `eraseIndividualTexts`.** A
redução dos documentos congelados, os motivos dos momentos e das mudanças de
perfil e a remoção dos ficheiros (`eraseFrozenDocuments` e o passo de ficheiros
que o precede) correm só no encerramento.

### Falhas

Cada conta é a sua própria unidade de trabalho. Uma que falhe é registada no
log (só o id, nunca a pessoa), contada, e o comando **continua para a
seguinte** — depois sai com código diferente de zero, para que o scheduler
não reporte `DONE` por cima de um encerramento que não aconteceu. Como a
operação é idempotente, a execução seguinte volta a tentar.

Uma fotografia ou o ficheiro de uma pauta exportada que se recuse a ser
apagado é registado (só ids) e **deixa o encerramento definitivo dessa conta
pendente**: a conta conta como falha (código de saída diferente de zero), fica
devida e é tentada na passagem seguinte. O resumo do comando diz quantos ficheiros ficaram
(`evaluation_sheet_files_failed`, `student_photos_failed`); o registo tem os
ids e a classe da exceção (`error`), nunca a mensagem nem o caminho. Avançar com
o encerramento esqueceria o caminho e deixaria o ficheiro no disco sem nada que
apontasse para ele.

#### Encerramento pendente — estado persistido e conta bloqueada

A pendência tem estado próprio, persistido, em `account_closure_incidents`
(`App\Models\AccountClosureIncident`, uma linha por conta). Tudo passa por
`App\Actions\Accounts\AttemptAccountClosure`, a porta comum ao agendamento e ao
Backoffice:

| Estado | O que quer dizer | A conta |
|---|---|---|
| `pending` | Uma tentativa deixou ficheiros por eliminar; o encerramento definitivo **não** está concluído | Por anonimizar e **bloqueada**: `EnsureUserIsActive` termina a sessão e recusa a entrada («O encerramento desta conta, que pediu, está a ser concluído e já não é possível iniciar sessão. Se tiver alguma dúvida, contacte o suporte do Lapispro.») |
| `resolved` | Uma tentativa seguinte eliminou tudo e concluiu o encerramento | Anonimizada, como qualquer encerramento |
| `confirmed` | Alguém da plataforma confirmou a resolução no Backoffice (quem e quando ficam registados) | Anonimizada |

Só se avança (`pending` → `resolved` → `confirmed`); a linha nunca se apaga. A
linha guarda as **tentativas**, a **primeira** e a **última falha**, a última
tentativa, as contagens da última falha e, em `failures`, até 50
**referências técnicas controladas**: o tipo de ficheiro, a tabela e o id do
registo que aponta para ele, o disco e o motivo em vocabulário fechado
(`App\Support\Accounts\ClosureFileFailureReason`): `permission_denied`
(«permissão negada» — a pasta não permite escrita ao processo, ou o disco disse
«Permission denied»), `refused` (o disco respondeu que não eliminou) e
`disk_error` (outra exceção do disco, com o nome curto da classe). No disco local,
um `delete` que responde sucesso não chega: se o ficheiro estiver atrás de uma
pasta que o processo não consegue atravessar (parece ausente, mas continua lá),
conta como `permission_denied`. **Nunca o
caminho, o nome do ficheiro nem a mensagem do disco.**

Regras:

- **Nunca se dá como encerrada uma conta com ficheiros por eliminar** — a regra
  de sempre (`ClosureFilesRemain` antes de qualquer escrita); a pendência só a
  torna visível e acompanhada.
- **Não apaga nada a mais.** A tentativa é a de `AnonymiseClosedAccount::execute()`.
- **Sem trabalho duplicado.** Um trinco por conta (`Cache::lock`,
  `account-closure:attempt:<id>`, 15 minutos) impede o agendamento e o Backoffice
  de trabalharem a mesma conta ao mesmo tempo; quem chega em segundo não faz
  nada (o comando escreve «já há uma tentativa em curso» e não conta como falha).
  Se a cache não responder, o agendamento continua (corre com
  `withoutOverlapping()`); o Backoffice recusa.
- **Pendências órfãs.** No início de cada execução (fora do `--dry-run`), o
  comando dá como resolvidas as pendências abertas cuja conta já está encerrada
  (uma falha entre a conclusão e o registo, ou uma reversão de código).
- **Acesso técnico.** Não se inicia um acesso técnico a uma conta com o
  encerramento pendente.
- **Sem emails nem avisos a ninguém.** A pessoa já pediu o encerramento; o que
  falta é trabalho da plataforma, e o alerta é no Backoffice.
- **Dentro da janela nada muda**: a leitura continua possível e só as escritas
  ficam bloqueadas (`EnsureAccountIsOperational`). O bloqueio total é só para o
  encerramento pendente.

Uma conta cuja passagem falhou (por ficheiros ou por outra razão) vai para o fim
da fila durante 48 horas (`ExecuteAccountClosures::RECENT_FAILURE_HOURS`, numa
chave de cache): continua a ser tentada sempre que houver lugar no `--limit`, mas
não ocupa o lugar das contas que vêm a seguir — mesmo com `--limit=1`. A marca é
opcional: se a cache falhar, o lote continua e a falha da cache não conta como
falha de encerramento. Um encerramento pendente que falhou nas últimas 48 horas
também vai para o fim da fila pela data persistida (`last_failed_at`), mesmo
sem a marca da cache.

`retention:status` mostra os **encerramentos em atraso**: contas devidas há
mais de 1 dia e ainda por executar (`DeletionEligibility::overduePersonalClosures`),
com a contagem, o id e a data desde a qual são devidas. Como `retention:execute`
corre todos os dias, uma conta nessa lista foi adiada.

#### Desbloquear um encerramento pendente

O ponto de partida é o Backoffice, **Admin > Encerramentos** (`/admin/closures`,
ver [backoffice.md](backoffice.md)): a lista diz a causa técnica, as tentativas
e as datas, e a entrada da navegação mostra quantos pedem atenção. Os passos
abaixo continuam válidos para quem trabalha no servidor.

1. `php artisan retention:status` — anotar os ids em atraso.
2. No log da aplicação, procurar para esse `user_id` / `organization_id`
   `Encerramento adiado: há ficheiros por remover.`, os avisos
   `Foto de aluno não pôde ser removida…` ou
   `Ficheiro de pauta exportada não pôde ser removido…` (dizem que ficheiros,
   por id) e, para outras falhas, `Falha ao executar o encerramento de uma conta.`
   Nos avisos de ficheiro, `error` é a classe da exceção que o disco lançou, ou
   `refused` quando o disco respondeu que não removeu — em ambos os casos, ver
   primeiro as permissões (passo 3).
3. Verificar o disco privado (`storage/app/private`, pastas `evaluation-sheet-exports/`
   e `student-photos/`): as permissões das pastas e o **dono** dos ficheiros têm de
   permitir a remoção ao utilizador que corre o agendamento; um ficheiro criado
   por outro utilizador, ou numa pasta sem permissão de escrita, recusa sair.
4. Corrigidas as permissões, esperar pela passagem diária agendada (03:40), ou
   usar «Tentar novamente agora» no Backoffice (corre com o utilizador do
   servidor web, não com o do agendamento). Os ficheiros que já tinham saído não
   contam como falha; a conta conclui, sai da lista de atraso e a pendência passa
   a `resolved`. Falta então «Confirmar resolução» no Backoffice. Correr `retention:execute` à mão só com autorização
   explícita, depois de `php artisan retention:execute --dry-run`, e com o mesmo
   utilizador do sistema que corre o agendamento (senão os ficheiros podem
   continuar a recusar sair) — ver «Nunca correr à mão contra contas reais»,
   abaixo.

### Auditoria

As cópias dos motivos (de uma mudança de perfil ou de uma reassociação de
domínios) que ficaram em `audit_events.properties` não são alteradas pelo
encerramento: a auditoria segue as suas próprias regras.

A pendência tem quatro eventos próprios, **da plataforma** (`organization_id`
a null, como os outros atos do Backoffice), com o ulid da pendência, o id da
conta, o número da tentativa e a origem (`scheduler` ou `backoffice`) — só ids,
contagens e vocabulário fechado:

| Evento | Quando | `causer` |
|---|---|---|
| `account.closure_files_failed` | Cada tentativa que deixa ficheiros por eliminar (com as contagens e os motivos) | null |
| `account.closure_retry_started` | Cada nova tentativa sobre uma pendência aberta | null no agendamento; o operador no Backoffice |
| `account.closure_incident_resolved` | A tentativa que conclui o encerramento | null |
| `account.closure_incident_confirmed` | A confirmação no Backoffice | o operador |

Um evento `account.closure_executed` por encerramento, com `subject` a conta
e **`causer` a null** — ninguém fez isto, foi um agendamento; atribuí-lo à
pessoa que está a ser anonimizada seria falso e seria guardar o id dela em
mais um sítio. As propriedades são **contagens**, nunca nomes, emails ou
dados de aluno.

### Nunca correr à mão contra contas reais

Este é o único comando da aplicação que remove a identidade de uma pessoa, e
não tem confirmação interativa. Correr `retention:execute` em produção sem
autorização explícita é executar apagamentos definitivos. Para inspecionar,
usar sempre `--dry-run` ou `retention:status`.

Visibilidade equivalente, só de leitura, no backoffice
(`AdminAccountController::show`, `admin/AccountShow.vue`): o estado de
encerramento do dono e da própria organização, sem qualquer botão novo —
"eliminar já" está deliberadamente fora do âmbito desta fatia (§19).

A única ação do Backoffice sobre um encerramento é **«Tentar novamente agora»
num encerramento pendente** (Admin > Encerramentos): uma conta cuja janela já
terminou e cujo encerramento já foi tentado. Não antecipa nenhuma janela, pede
confirmação, tem limite de pedidos e passa pela mesma porta e pelo mesmo trinco
do agendamento.

## Sobre a eliminação imediata (`profile.destroy`)

O Lapispro já tinha, desde o scaffold inicial (Fatia 0), um "Delete account"
de auto-serviço imediato — `DELETE /settings/profile`, confirmação por
password, sem janela de recuperação. Ficou por traduzir (ainda em inglês) e
nunca foi adaptado ao domínio do Lapispro.

Manter as duas vias lado a lado — uma imediata e irreversível, outra
recuperável — anularia o propósito desta fatia: ninguém escolheria a
recuperável se a instantânea continuasse ali ao lado. A via de auto-serviço
descoberta passou a ser exclusivamente `AccountClosure.vue` (o pedido
recuperável); o componente `DeleteUser.vue` foi removido por ter ficado sem
utilização.

A rota, o controller (`ProfileController::destroy`) e a ação
(`DeleteUserAccount`) em si **não foram removidos** — continuam a existir e
testados, porque `DeleteUserAccount` é a mesma ação que o backoffice usa
para a eliminação administrativa excecional (`AdminAccountController::destroy`,
Fatia 0). Só deixou de ser a via avançada por defeito.

Esta fatia acrescentou-lhe uma guarda que faltava (§35, dívida da Fatia 4):
`DeleteUserAccount::delete()` recusa explicitamente, com
`AccountClosureException::ownsInstitution()`, apagar quem é dono de uma
organização institucional — antes, isso só falhava com uma `QueryException`
crua da restrição de chave estrangeira (`organizations.owner_id RESTRICT`),
com o SQL como primeira UX.

## O que NÃO está implementado

Deliberadamente fora do âmbito desta fatia (§83) — nenhum destes itens tem
código, nem parcial:

- purga real de dados pedagógicos ao fim da janela;
- anonimização irreversível (ver [docs/data-lifecycle.md](data-lifecycle.md#anonimização--dívida-explícita));
- override de retenção por organização/contrato;
- emails automáticos de aviso (pedido, 30/7/1 dias) — ver nota abaixo;
- restauro a partir do `backup-lapis.json` de uma exportação;
- retenção contratual por cliente, legal hold, arquivo permanente.

### Sobre os emails de aviso (§32)

Não implementados nesta fatia. Preparar `Notification`/`Mailable` sem os
testar nem ativar teria criado infraestrutura morta ou, pior, uma
notificação que parece funcionar mas nunca foi verificada a chegar. A
prioridade desta fatia foi o par UI + `retention:status`, que dá a um
operador a mesma informação por consulta ativa. Fica como dívida futura
explícita, não como omissão silenciosa.
