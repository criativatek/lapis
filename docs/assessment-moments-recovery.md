# Momentos de consolidação no backup — recuperação e rollback

A v25 do esquema do backup (E08, terceira etapa) acrescenta as coleções
`evaluation_sheet_exports` e `assessment_moments` ([backup-schema.md](backup-schema.md)) e
a migração `2026_12_04_000100_let_a_restored_sheet_or_moment_keep_an_unresolved_author`, que
torna anuláveis `evaluation_sheet_exports.exported_by` e `assessment_moments.confirmed_by`
(só alarga; nenhum dado é alterado).

A v26 (conclusão da E08) acrescenta o estado `annulled` e as colunas `annulled_at`,
`annulled_by` e `annulment_reason`, e substitui os CHECKs do estado e das datas de
`assessment_moments`, pela migração `2026_12_05_000100_allow_annulling_an_assessment_moment`.

A v27 (conclusão da E08, parte B) acrescenta `assessment_moments.synthesis` (JSON) e
`synthesis_hash` (a avaliação contínua do Quadro Síntese no final do ano), com um CHECK em
MySQL (os dois nulos ou os dois preenchidos), pela migração
`2026_12_06_000100_add_year_synthesis_to_assessment_moments`.

A v28 (intervalos personalizados) acrescenta `evaluation_sheet_exports.interval_starts_on` e
`interval_ends_on` (datas anuláveis), com um CHECK em MySQL (as duas nulas, ou as duas
preenchidas com início ≤ fim), pela migração
`2026_12_07_000100_add_custom_interval_to_evaluation_sheet_exports`. Só alarga: todas as pautas
de hoje ficam com as duas a `null`, que é «não é de um intervalo». A validação do restauro
aceita, em momentos `custom`, um intervalo que não é o do período, desde que as duas pautas, o
payload e o momento digam o mesmo ([backup-schema.md](backup-schema.md#intervalo-personalizado-schema-v28)).

A v29 (histórico anterior à consolidação) acrescenta a origem `legacy_conversion` aos momentos
e alarga o CHECK do conteúdo, pela migração
`2026_12_08_000100_allow_legacy_conversion_moment_origin`. Não há colunas novas: um momento
convertido é só um cabeçalho que aponta para uma pauta (na coluna da sua leitura, a outra nula)
ou para uma avaliação intercalar já existentes, sem lhes tocar. O comando
`php artisan lapis:assessment-moments:convert-legacy [--dry-run] [--organization=] [--class=]`
cria-os, é idempotente e opcional, e corre também no fim de um restauro bem-sucedido
([backup-schema.md](backup-schema.md#hist%C3%B3rico-anterior-%C3%A0-consolida%C3%A7%C3%A3o-schema-v29)).

## Regra

O rollback é **de código**. O `down()` da migração só repõe `NOT NULL` se nenhuma linha tiver
autor nulo; senão recusa-se, sem alterar nada. Não se apaga nenhum momento para o conseguir.
O `down()` da migração da v26 recusa-se, sem alterar nada, enquanto existir um momento
anulado: reescrever-lhe o estado seria falsificar o registo. O da v27 recusa-se enquanto
existir um momento com síntese: apagá-la seria destruir história. O da v28 recusa-se enquanto
existir uma pauta de intervalo: perder-lhe as datas transformaria a leitura de um troço do
tempo, em silêncio, numa «pauta da unidade». O da v29 recusa-se enquanto existir um momento
convertido: reescrever-lhe a origem ou o conteúdo seria falsificar o registo. O rollback **de
código** para a 0.213.0 sobre uma base com momentos convertidos rebenta ao ler a origem nova
(`AssessmentMomentOrigin::from`): é uma recuperação da base de dados inteira (cópia diária) ou
avançar para a frente; por isso o comando só se corre depois de o deploy estar estável. Antes de
o correr, o rollback de código é completo (nada na base mudou).

## Teste em MySQL

`BackupAssessmentMomentsMysqlTest` (opt-in com `RECTIFICATION_MYSQL_SCRATCH=1`, como o das
retificações; a CI liga-o) prova numa base real a ida e volta de uma cadeia com versão
substituída e válida, os hashes depois de reler o JSON do MySQL (decimais incluídos), os
CHECKs (incluindo os do estado anulado) e a migração da nulidade, e a ida e volta de uma cadeia
anulada, com a migração da v26 a recusar-se a reverter sobre ela, os CHECKs da v29 (uma só pauta,
ou a intercalar, só com a origem convertida; as outras origens continuam a exigir as duas) e a
migração da v29 a recusar-se a reverter, a ida e volta de um final do ano
com a sua síntese (o hash depois de reler a coluna JSON), o CHECK da síntese e a migração da v27
a recusar-se a reverter. O mesmo mundo corre em SQLite em
`AssessmentMomentsRoundTripTest`.

## Código anterior (v24) sobre o esquema novo

Funciona: ignora a possibilidade de autor nulo, e um momento restaurado sem autor aparece com
«—» no lugar de quem confirmou. Um backup **v25** é recusado pelo código anterior
(`UnsupportedNewer`), como o v26; os exportados antes são v≤24 e restauram sem momentos. Um
backup v25 restaura sem anulações e um v26 sem avaliação contínua guardada; um backup v27 também
é recusado pelo código anterior. Código anterior à v28 sobre uma base que já tenha pautas de intervalo: ignora as colunas e lê-as
como pautas da unidade (Quadro Síntese, linha temporal), o que as confunde com a intercalar ou o
final — o rollback de código só é seguro enquanto nenhum momento tenha intervalo próprio. Código
anterior à v26 sobre uma base que já tenha momentos
anulados: um estado que desconhece (`annulled`) rebenta ao ler o momento — o rollback de código
só é seguro enquanto nenhum momento tenha sido anulado, ou com a migração a recusar-se a
reverter, e o rollback é, portanto, da base de dados inteira (cópia diária).

## Recuperação integral

É a cópia diária da base de dados, que inclui as duas tabelas sem alteração ao script.

**Repor uma cópia anterior à atualização.** Uma cópia feita antes das migrações
não conhece as tabelas criadas depois (`assessment_moments`). Carregá-la por cima
de uma base já migrada repõe as tabelas que a cópia traz e **deixa ficar as
novas**: o registo das migrações volta ao estado antigo, e a migração seguinte
falha ao tentar criar uma tabela que já existe. Por isso a reposição faz-se sobre
uma base vazia — elimina-se primeiro a base (ou as tabelas que a cópia não traz)
e só depois se carrega a cópia. Ensaiado em MySQL 8.0 com dados fictícios, desde
a 0.204.0 até à 0.214.0: depois de repor assim, os dados ficam idênticos aos de
antes da atualização e o código anterior lê-os normalmente.

**Voltar só o código.** O código da 0.204.0 lê uma base já migrada, enquanto não
existirem momentos anulados, pautas de intervalo personalizado nem momentos
convertidos (os estados que o código anterior não conhece). Depois de existirem,
a recuperação é a reposição integral descrita acima.