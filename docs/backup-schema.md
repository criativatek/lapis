# Esquema do backup — v1/legacy vs v2

Fatia 6.2. Este documento é a referência de esquema do ficheiro que
`App\Actions\DataExports\GenerateDataExport` produz e que
`App\Services\Import\Backup\ValidateBackupPayload` valida: que coleções
existem, o que cada uma transporta, e o que cada versão do esquema sabe
restaurar. O mecanismo — passos, autorização, transação, limpeza — está em
[docs/data-import.md](data-import.md); este documento é só o "o quê", não o
"como".

## Princípio, repetido de propósito

**O backup transporta FACTOS; o Lapispro calcula RESULTADOS.** Nenhuma coleção
descrita abaixo contém uma média, uma evolução, uma estatística de turma ou
qualquer outro valor derivado — esses são sempre recalculados, depois do
restauro, pelos serviços canónicos (`BuildResultsProgression`,
`ClassResultsCalculator`). Um backup que alguma vez guardasse um valor
calculado como se fosse um facto duplicaria a lógica de avaliação num
segundo sítio, e esse segundo sítio divergiria do primeiro mais cedo ou mais
tarde. Isto não é uma limitação da Fatia 6.1 — é a razão de ser desta
arquitetura.

**O ficheiro leva texto em claro; a base de dados guarda-o cifrado.** Todo o texto livre sobre um aluno
que a cópia leva (registos, medidas e revisões, comentários, notas de participação, autoavaliação e, desde a v62, a
caracterização do aluno e da turma, as notas dos períodos sem frequência e dos resultados externos…; inventário em
[domain-model.md](domain-model.md) §10.26) é lido pelo modelo ao exportar — por isso viaja em claro, como o nome do
aluno — e volta a ser cifrado ao restaurar. **Correção (v62):** até à v61 este parágrafo incluía a «caracterização»,
mas nem a caracterização do aluno nem a da turma eram exportadas; passaram a sê-lo na v62. Cifrar o próprio ficheiro
da cópia é uma decisão em aberto, fora deste esquema. A cifra em repouso da 0.309.0 não alterou nenhum campo do ficheiro nem
a versão do esquema: um backup de qualquer versão anterior restaura-se tal como antes, e exportar → importar
devolve exatamente o mesmo texto.

## Versões de esquema

Só a versão atual é `Supported`; todas as anteriores, até à 2, são
`LegacyCompatible` — é o que `BackupSchemaCompatibility` devolve
(`CURRENT` ⇒ `Supported`, o resto ⇒ `LegacyCompatible`). A linha da v21 dizia
`Supported` desde que essa foi a versão atual; corrigido a 2026-12-02.

| `schema_version` | Estado | Capacidade |
|---|---|---|
| 63 (atual) | `Supported` | **Aprendizagens com identidade** ([aprendizagens.md](aprendizagens.md)). Acrescenta duas coleções. `learning_entries`: as aprendizagens **do exportador** na organização exportada (também as arquivadas) — `ulid`, `author_email`, `kind` (`learning_content`, `learning_competence` ou `learning_essential`), `label` (≤200), `body` (≤5000 ou `null`), `subject_ulid`, `domain_ulid`, `grade_level`, `parent_ulid`, `merged_into_ulid`, `archived`, `revision` e `aliases` (as outras designações, ≤10, dentro da linha). As de colegas e as do sistema não viajam; a fonte curricular e a referência oficial nunca viajam numa entrada pessoal. Restauro **só para a mesma conta**, **privado**, pela identidade (**o mesmo ulid desta conta é `existing` — ou a aprendizagem que um restauro anterior do mesmo ficheiro recriou noutra organização com um ulid novo, guardado em `restored_from_ulid`; uma designação igual nunca junta nada**), com a guarda de nomes e o máximo de 1000 ativas. A disciplina e o domínio resolvem-se pelo ulid (o que o restauro escreveu ou o que o destino já tem); senão ficam vazios. `learning_links`: as associações das questões (ou grupos, ou elementos) dos elementos que o ficheiro leva, **também as desassociadas** (`removed_at`) — `ulid`, `instrument_ulid`, `group_ulid`, `item_ulid`, `entry_ulid`, `entry_label_snapshot`, `entry_revision`, `source_version_label`, `role`, `share_percent` (texto decimal, só em `component`), `complexity`, `origin`, `created_by_email`, `removed_by_email`, `created_at`, `removed_at`. Restauram-se com o seu elemento (novo ou que já existe) e a sua questão; a aprendizagem resolve-se pelo ulid (a do ficheiro, ou uma do destino da mesma organização ou do sistema) e, se não resolver, a associação fica só com a designação, com aviso na pré-visualização. A mesma aprendizagem já ativa na mesma questão é `existing`. Nada disto entra no cálculo. Ausentes num ficheiro ≤62 ⇒ nenhum: restaura exatamente como antes. Uma versão anterior da aplicação recusa uma cópia 63 (`UnsupportedNewer`): **depois de existirem cópias 63, reverter a aplicação para uma versão anterior deixa essas cópias por restaurar até voltar a esta**. |
| 62 | `LegacyCompatible` | **Cópia completa.** Acrescenta o que a cópia deixava de fora sem motivo escrito — ver [Cópia completa (schema v62)](#cópia-completa-schema-v62): `enrollment_characterisations` (com `source_measures`), `class_characterisations`, `domain_appreciation_decisions`, `subject_participations`, `external_subject_results`, `calendar_events`, `academic_calendar_exceptions`, `lesson_sequences` (com `items`), `student_distinctions` e `students[].birth_date`. Ausentes num ficheiro ≤61 ⇒ nenhuma linha: um ficheiro 60 ou 61 restaura exatamente como antes (provado com cópias de referência geradas pelo código dessas versões, `tests/Fixtures/Backup/`). Uma versão anterior da aplicação recusa uma cópia 62 (`UnsupportedNewer`). |
| 61 | `LegacyCompatible` | **Biblioteca pessoal de descritores** (P8.2; [domain-model.md](domain-model.md)). Acrescenta a coleção `descriptors`: os descritores **do exportador** na organização exportada — `ulid`, `author_email`, `dimension` (`descriptor_consolidated`, `descriptor_difficulty` ou `descriptor_guidance`), `text` (≤200, texto pedagógico sem dados de alunos, em claro também na base de dados), `shared` e `archived`. Os de colegas e as restantes entradas da biblioteca pedagógica (as do sistema) não viajam. Restauro **só para a mesma conta**, em qualquer destino (pessoal ou instituição: a biblioteca não depende de turmas), **privado** (um descritor que vinha partilhado não se partilha sozinho) e **nunca em duplicado**: o mesmo ulid desta conta, ou um descritor desta conta com o mesmo tipo e o mesmo texto (sem distinguir maiúsculas), é `existing`. Respeita o máximo de 500 por pessoa. As observações onde um descritor foi usado já têm o texto copiado (viajam em `instrument_student_comments`): nada as liga ao descritor. Ausente num ficheiro ≤60 ⇒ nenhum. Uma versão anterior da aplicação recusa uma cópia 61 (`UnsupportedNewer`). |
| 60 | `LegacyCompatible` | **Grelhas do Ensino Superior, entrega 2.** Dentro de `higher_education_grids`, cada questão passa a levar `criterion_note` (o critério de correção) e cada estado de estudante `comment` e `comment_version` (o comentário do docente, cifrado em repouso e escrito em claro na cópia, como as restantes colunas cifradas). Ausentes numa cópia ≤59 ⇒ `null`/`0`. Uma versão anterior da aplicação recusa uma cópia 60. |
| 59 | `LegacyCompatible` | **Grelhas de correção por questões (Ensino Superior).** Acrescenta a coleção `higher_education_grids` (`ulid`, `class_ulid`, `component_ulid` ou `season`, `applied_on`, `revision`, `confirmed_at`, `confirmed_by_email` e, dentro de cada uma, `items`, `cells` e `students`). Uma grelha restaura-se inteira ou não se restaura: se a prova ou a época já tiver grelha na conta, fica a da conta. As classificações e tentativas de exame passam a levar `raw_points`/`raw_max` (a fração exata de um resultado de grelha; ausentes em cópias ≤58 ⇒ `null`). Uma versão anterior da aplicação recusa uma cópia 59. |
| 58 | `LegacyCompatible` | **Retificação no Ensino Superior**. Cada inscrição passa a levar `status_reason` (`transfer`, `moved_class`, `cancelled_enrolment`, `excluded_absences`, `annulled_by_mistake` ou `null`): sem ele, uma inscrição anulada por engano voltava a aparecer na pauta depois do restauro. Um valor desconhecido recusa a linha. Acrescenta a coleção `higher_education_corrections` (`ulid`, `class_ulid`, `enrollment_ulid` ou `null`, `kind` `student`/`enrollment`/`unit`, `previous`, `new`, `reason`, `recorded_by_email`, `created_at`): o histórico das retificações, só acrescentado, nunca reescrito; `previous`/`new` viajam em claro (nome e número anteriores), como o nome do aluno. Uma tentativa de exame anulada viaja com `higher_education_exam_attempts[].status = annulled` (mantém a classificação), e o histórico leva as ações `exam_annulled` e `exam_restored`, com o estado anterior em `previous_status`. Uma versão anterior da aplicação recusa uma cópia 58. |
| 57 | `LegacyCompatible` | **Registos — Fase 1** (frases rápidas, materiais, equipamento indisponível, aula de origem). Acrescenta **valores**: três tipos em `evidence_records[].kind` (`behaviour_observation`, `engagement`, `equipment_unavailable`) e `not_applicable` em `homework_status`; e **quatro campos** a cada `evidence_records[]`: `unavailability_reason` (`broken`, `not_assigned`, `technical`, `other`; só em `equipment_unavailable`), `quick_phrases` (as **chaves** das frases rápidas escolhidas — códigos do sistema, nunca texto; até 10, só as do tipo do registo), `lesson_ulid` (a aula de onde o registo partiu; ligada no restauro **depois** das aulas, só se a aula vier no ficheiro e for da mesma turma, senão nula) e `materials` (a lista `{material_key, label}` da situação — chave do catálogo ou `custom:<ulid>`, com o rótulo do momento do registo; só em `missing_material`/`equipment_unavailable`, até 20). O rótulo de cada material é **cifrado em repouso** na base de dados (num material `custom:` é texto do professor, ancorado num registo de um aluno); a cópia lê-o e escreve-o em claro, como as restantes colunas cifradas. Os materiais **viajam dentro do registo** e só se escrevem com ele: um registo `existing`, `deleted` (eliminado no destino) ou `invalid` nunca recebe materiais do ficheiro. Acrescenta a coleção `record_material_preferences` — a personalização do catálogo **do exportador, na organização exportada** (`material_key`, `label` só nos acrescentados, `hidden`, `position`), escrita para a conta que confirma e **só onde ela ainda não escolheu** nada para esse material. Um valor que esta versão não reconhece (frase, material, motivo) cai sozinho, nunca o registo. Ausente num ficheiro ≤56 ⇒ `null`, nenhum material e nenhuma preferência: restaura exatamente como antes. Acrescenta ainda `severity_scheme` a cada `evidence_records[]` (`null` = leitura histórica do G2, `'2026-12'` = «Advertência (G2)») e a coleção `evidence_record_consequences` (`consequence_ulid`, `fact_ulid`, `created_by_email`), restaurada só entre dois registos escritos como novos no mesmo restauro; as que caem contam no resumo. Código anterior recusa um ficheiro v57 (`UnsupportedNewer`): leria os tipos novos como desconhecidos e deixaria cair os registos. Ver [Registos — Fase 1 (schema v57)](#registos--fase-1-schema-v57) |
| 56 | `LegacyCompatible` | **Ensino Superior, unicidade e histórico** (E5). O ano letivo passa a identificar-se por (nível, instituição, designação): as linhas que apontam para um ano (`academic_periods`, `assessment_profiles`, `classes`, `reports`) levam, junto da designação `academic_year`, a referência estável `academic_year_ulid`, e cada ano leva `institution_key` (o nome da instituição normalizado: aparado, espaços colapsados, minúsculas, sem acentos; é derivada do nome e uma chave que não bata certo com ele é recusada). Acrescenta a coleção `higher_education_score_events` — o histórico das classificações, incluindo as decisões de exame (`subject` = `exam_decision`) e os fechos coletivos de melhoria a zero (`improvement_bulk_zero`): `ulid`, `class_ulid`, `enrollment_ulid`, `subject` (`score`, `improvement`, `exam`, `exam_decision`), `component_ulid`, `exam_attempt_ulid`, `action`, estado/valor/pontos de portefólio anteriores e novos (decimais como texto exato), `max_score`, `justification`, `reason` (em claro, como as restantes colunas cifradas), `operation_ulid`, `recorded_by_email`, `created_at` — e `revision` em cada `higher_education_regimes` (ausente ⇒ 1). O histórico restaura-se **só por acréscimo**: o que a conta já tem (pelo ulid, ou pelo mesmo conteúdo) nunca se duplica nem se reescreve. Um ficheiro ≤55 resolve o ano pela designação **dentro do ficheiro e do nível** (nesses ficheiros a designação era única) e cada célula que o restauro grava recebe uma linha de histórico «Importado de cópia (esquema N)» (`action` = `imported`) que regista o valor tal como está e nunca o altera. A justificação das melhorias (`higher_education_improvements.justification`) é cifrada em repouso na base de dados; a cópia lê e escreve-a em claro. **Número de estudante** (`students[].school_number`, texto ≤30, em claro como as restantes colunas cifradas): viaja SÓ para estudantes com inscrições em anos do Ensino Superior, onde é a chave da importação de listas; a cópia escolar continua sem o número (um estudante só da escola não leva o campo). O validador recusa o valor vazio ou só com espaços, com mais de 30 caracteres ou com aspeto de correio eletrónico, e recusa a segunda ficha com o mesmo número (sem distinguir maiúsculas nem espaços nas pontas) na mesma unidade. Resolução do ano: num ficheiro ≥56 a linha traz `academic_year_ulid` (obrigatório quando aponta para um ano) e a designação nunca é procurada; num ficheiro ≤55 a designação resolve-se dentro do ficheiro e do nível, e uma designação repetida é ambígua e recusada. Textos livres do módulo (justificações, motivos): no máximo 2000 caracteres. Os limiares do regime (`global_minimum`, `improvement_max`, `exam_minimum`, `exam_max_score`) são sempre gravados explicitamente: um regime a que falte um deles (ficheiro ≤55 incompleto) é RECUSADO com a razão — nunca fica com o valor por omissão da coluna (`improvement_max` = 1,50) — e um `improvement_max` de 0 volta como 0. Código anterior recusa um ficheiro v56 (`UnsupportedNewer`). |
| 55 | `LegacyCompatible` | **Ensino Superior** ([domain-model.md](domain-model.md)). Acrescenta `education_level` (`school` ou `higher`) e `institution_name` (texto ≤160 ou `null`) a cada ano letivo, e cinco coleções: `higher_education_regimes` (uma por turma: `ulid`, `class_ulid`, `global_minimum`, `improvement_max`, `exam_minimum`, `exam_max_score`, `portfolio_cap`, `criteria`, `created_at`, `updated_at`), `higher_education_components` (`ulid`, `regime_ulid`, `label`, `position`, `weight`, `minimum_value`, `minimum_base`, `max_score`, `allows_portfolio`, datas), `higher_education_component_scores` (`component_ulid`, `enrollment_ulid`, `score`, `status` — `recorded`, `absent` ou `alternative` —, `portfolio_points`, `recorded_by_email`, datas), `higher_education_improvements` (`class_ulid`, `enrollment_ulid`, `value`, `justification`, `recorded_by_email`, datas) e `higher_education_exam_attempts` (`ulid`, `class_ulid`, `enrollment_ulid`, `season` — `normal`, `appeal` ou `special` —, `taken_on`, `score`, `status` — `recorded` ou `absent` —, `recorded_by_email`, datas). Todo o valor decimal viaja como **texto exato** («9.50»), nunca como número de vírgula flutuante. Viajam **sempre que existam**, esteja ou não ativa a capacidade `higher_education` (revogá-la fecha a área, os dados ficam), e restauram-se **sem exigir a capacidade**, como os acompanhamentos; todas as tentativas de exame são preservadas, pela ordem do ficheiro. Validação no restauro: regime único por turma, no máximo seis provas por regime com pesos que somam 100 %, posições distintas, classificação nunca acima da cotação da prova, falta sem classificação, pontos de carteira só onde a prova os admite e dentro do teto e da classificação, melhoria dentro do máximo do regime e sempre justificada, classificação de exame dentro da cotação do regime; um aluno só conta na unidade em que está inscrito. Uma linha incoerente é recusada com uma frase fixa (nunca repete valores); um regime cujos pesos não somam 100 % sai inteiro, com as suas provas. Restauro **só de inserção**: o que a conta já tem nunca é reescrito (igual ⇒ existente, diferente ⇒ conflito, e debaixo de um regime em conflito nada se grava); quem registou só é a conta que restaura quando o ficheiro o diz. Um ano sem os campos novos (ficheiro ≤54) restaura como `school`/`null`. Ausente num ficheiro ≤54 ⇒ nada. Código anterior recusa um ficheiro v55 (`UnsupportedNewer`). |
| 54 | `LegacyCompatible` | **Tipos de pedido de colaboração** (0.303.0; [colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md)). Acrescenta o campo `kind_other` às linhas das coleções `collaboration_requests` e `direct_collaboration_requests`: a especificação de quem escolheu o tipo `other` («Outros»; texto ≤120, **obrigatório** nesse tipo e `null` nos restantes; em claro no ficheiro, cifrado na base de dados). Os cinco tipos anteriores (`observation`, `consultation`, `support`, `collaboration`, `needs_appraisal`) continuam válidos como tipos **históricos**, sem correspondência automática, e restauram-se com o tipo original. Ausente num ficheiro ≤53 ⇒ `null`. Código anterior recusa um ficheiro v54 (`UnsupportedNewer`). Ver [Pedidos de colaboração (schema v42)](#pedidos-de-colabora%C3%A7%C3%A3o-schema-v42) |
| 53 | `LegacyCompatible` | **Âncora de leitura de uma medida** (0.287.0, E17 P2; [domain-model.md](domain-model.md) §10.1). Acrescenta a coleção `intervention_reading_anchors`, uma linha por medida da turma que nasceu de uma leitura de resultados: `ulid`, `measure_ulid`, `source_kind` (`moment` ou `live`), `moment_ulid` (só em `moment`; o momento consolidado a que se liga, nunca uma cópia dos seus valores), `domain_ulid` (nulo = o resultado global), `criterion` (`below_positive`, `persistent_below_positive`, `at_or_above_positive` ou `free_selection`), `read_on`, `basis` (assinatura mínima do ponto lido, só em `live`), `student_values` (só em `live`: por aluno da medida, `enrollment_ulid`, `value` — texto decimal ou nulo, «sem dados», nunca zero —, `band_code`, `band_label`; cifrado na base de dados e em claro no ficheiro), `created_at` e `created_by_email`. Sem texto livre. Restauro **só de inserção**: uma âncora é imutável, por isso a que a conta já tem nunca é reescrita (igual ⇒ existente, diferente ⇒ conflito) e a de uma medida que a conta tem sem âncora é acrescentada; os valores passam para os `enrollment_ulid` que a conta ficou a ter, e um aluno que não foi restaurado fica de fora. Uma âncora de momento cujo momento não vem no ficheiro nem existe na conta fica por restaurar, sem afetar a medida. Ausente num ficheiro ≤52 ⇒ nada. Código anterior recusa um ficheiro v53 (mais recente do que suporta). |
| 52 | `LegacyCompatible` | **Relatórios sobre um momento consolidado** (0.274.0, M5; [domain-model.md](domain-model.md) §10.8). Acrescenta **dois campos** opcionais a cada momento — `statistics` e `statistics_hash`, a leitura estatística da turma congelada na consolidação, com a forma de uma fotografia intercalar e hash canónico conferido ao restaurar (uma leitura que não confere recusa o momento) — e **um** a cada relatório finalizado, `assessment_moment_ulid`, a versão do momento em que se apoia. Ausentes num backup v≤51 ⇒ sem leitura e sem momento. Um relatório cujo momento não vem no ficheiro nem existe na conta restaura-se sem base, com o documento intacto, e a pré-visualização di-lo. Um backup v52 é recusado por código anterior (`UnsupportedNewer`). Desde a #379 a leitura de um momento novo traz também `domain_statistics[].accumulated_students_with_result` (intervenção aditiva no motor, autorizada a título excecional): o conteúdo é opaco ao restauro (só se confere o hash), por isso um momento antigo sem o campo restaura igual. |
| 51 | `LegacyCompatible` | **Exceções à aplicação das adaptações** (0.266.0, EE06; [domain-model.md](domain-model.md) §10.1). Acrescenta a coleção `assessment_adaptation_exceptions`: `ulid`, `instrument_ulid`, `enrollment_ulid`, `measure_ulid`, `adaptation_code`, `outcome` (`not_applied` ou `applied_differently`), `note` (até 300 carateres; cifrada na base de dados e em claro no ficheiro), as datas e os autores por email. Só as dos elementos exportados cuja medida viaja no mesmo ficheiro (da turma ou do acompanhamento de quem exporta). No restauro escreve-se só com o elemento, o aluno e a medida restauráveis, e nunca por cima de uma que exista; uma linha mal formada cai sozinha. **A falta de uma linha não quer dizer que a adaptação foi aplicada.** Ausente num backup v≤50 ⇒ nenhuma. Um backup v51 é recusado por código anterior (`UnsupportedNewer`). |
| 50 | `LegacyCompatible` | **Adaptações curriculares** (0.264.0, EE06; [domain-model.md](domain-model.md) §10.14 e §10.15). Acrescenta **três campos** de texto, opcionais, a cada medida — da turma (`interventions[]`) e do acompanhamento (`accompaniments[].measures[]`): `curricular_changes` (o que se adapta), `curricular_expectations` (o que se espera do aluno) e `curricular_assessment` (como se avalia), até 1000 carateres, cifrados na base de dados e em claro no ficheiro, como o resto da medida — e, em cada `student_goals[]`, `measure_ulids`: as medidas que servem o objetivo, só as que viajam no mesmo ficheiro. «Estratégias e recursos» é `strategy_label`, que já viajava. No restauro, cada ligação refaz-se onde a medida existir e disser respeito ao aluno do objetivo; as outras ficam sem ligação. Ausentes num backup v≤49 ⇒ `null` e nenhuma ligação; um elemento mal formado cai sozinho, nunca a medida. Um backup v50 é recusado por código anterior (`UnsupportedNewer`). |
| 49 | `LegacyCompatible` | **Pedidos diretos nos contextos de origem** (0.260.0; [colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md)). Acrescenta **três campos** às linhas da coleção só de leitura `direct_collaboration_requests`: `moment_on` (`Y-m-d`), `moment_starts_at` e `moment_ends_at` (`HH:MM`, as duas ou nenhuma, só com o dia) — o momento que quem pede escreveu. A **ligação local** do pedido ao aluno, à medida e ao elemento de avaliação (`direct_collaboration_request_links`, na organização de quem pede) **não viaja**, como as ligações dos pedidos internos a uma medida ou a um elemento. A coleção continua a não se restaurar. Ausente num backup v≤48 ⇒ nada. Um backup v49 é recusado por código anterior (`UnsupportedNewer`). Ver [Pedidos diretos entre contas pessoais (schema v47)](#pedidos-diretos-entre-contas-pessoais-schema-v47) |
| 48 | `LegacyCompatible` | **Adaptações do artigo 28.º completas** (contributo 3; [legal-frameworks.md](legal-frameworks.md)). **Sem campos novos**: acrescenta **valores** a um campo que já existia — `interventions[].evaluation_adaptation_code` passa a poder levar as alíneas do artigo 28.º que o catálogo não tinha (`diversified_collection_instruments`, `accessible_formats`, `sign_language_interpretation`, `support_products`, `answer_transcription`, `supervised_breaks`, `colour_coding`, `remote_professional_aptitude_exam`, `leaving_the_room`, `space_or_material_adaptation`, `dictionary_consultation`, `adapted_tests`, `second_language_exam`, `teacher_accompaniment`, `digital_tests`, `enlarged_tests`). Nenhum código existente muda. **Porque sobe a versão:** como na v31 e na v44, um valor novo num campo existente é um facto que um leitor v≤47 não saberia ler — poria a linha de parte —, por isso o código anterior recusa um backup v48 (`UnsupportedNewer`). Um backup v≤47 restaura-se exatamente como antes. |
| 47 | `LegacyCompatible` | **Pedidos diretos entre contas pessoais** ([colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md)). Acrescenta a coleção `direct_collaboration_requests`: os pedidos diretos em que o exportador participou, como quem pede ou como quem recebe, com o que cada parte escreveu e os eventos. É um **registo só de leitura**: o restauro **não recria** relações nem pedidos (a outra parte não está no ficheiro), e passa-lhe ao lado. Ausente num backup v≤46 ⇒ nada. Um backup v47 é recusado por código anterior (`UnsupportedNewer`). Ver [Pedidos diretos entre contas pessoais (schema v47)](#pedidos-diretos-entre-contas-pessoais-schema-v47) |
| 46 | `LegacyCompatible` | **Pedidos de colaboração: momento e concretização** (E14-3, E14-5). Acrescenta **campos** às linhas de `collaboration_requests` que já existiam — `moment_on` (o dia do momento), `moment_starts_at` e `moment_ends_at` (`HH:MM`, as duas ou nenhuma, só com o dia e o fim depois do início) e `completed_on` (o dia em que a intervenção ocorreu) — e um **valor** a `events[].type`: `moment_changed` (quem pede definiu, alterou ou retirou o momento; `to_status` é `null` e `note` é uma frase fixa com o dia e as horas). A **sessão de apoio** referida na conclusão **não viaja**, como a ligação a uma medida ou a um elemento de avaliação. Ausentes num backup v≤45 ⇒ nulos, nunca um erro. Um backup v46 é recusado por código anterior (`UnsupportedNewer`). (A v45 está reservada para outra alteração.) Ver [Pedidos de colaboração (schema v42)](#pedidos-de-colabora%C3%A7%C3%A3o-schema-v42) |
| 45 | `LegacyCompatible` | **Várias responsabilidades num acompanhamento** (`docs/domain-model.md` §10.11). Como a v44, acrescentando **um campo** a cada linha de `accompaniments`: `responsibilities`, a **lista** das responsabilidades do acompanhamento (vocabulário fechado, sem repetidas, nunca vazia, pela ordem do vocabulário). O campo antigo `responsibility` **continua a ser escrito** — é a responsabilidade principal, a primeira da lista —, para a linha continuar legível pelo nome de sempre. Um backup v≤44 não traz a lista: a `responsibility` única lê-se como lista de uma e restaura-se exatamente como antes. Restaurar duas vezes não duplica nenhuma linha da lista. **Porque sobe a versão:** um leitor v≤44 restauraria só a principal e largaria as outras em silêncio; por isso o código anterior recusa um backup v45 (`UnsupportedNewer`). Ver [Acompanhamentos (schema v33)](#acompanhamentos-schema-v33) |
| 44 | `LegacyCompatible` | **Pedidos de colaboração: alteração do prazo** (E14). Como a v43, **sem campos novos**: acrescenta **valores** a um campo que já existia — `collaboration_requests[].events[].type` passa a poder levar `due_changed` (quem pede alterou ou retirou o prazo; `from_status` é o estado em que estava, `to_status` é `null` e `note` é uma frase fixa com as datas) e, na lista fechada que o validador aceita, `commitment_cancelled` (que só existe em pedidos internos, e esses não viajam). **Porque sobe a versão:** um valor novo num campo existente é um facto que um leitor v≤43 não saberia ler — descartaria o evento em silêncio —, tal como na v31; por isso o código anterior recusa um backup v44 (`UnsupportedNewer`). A ligação de um pedido ao elemento de avaliação de onde partiu **não viaja**, como a ligação a uma medida. Um backup v≤43 restaura-se exatamente como antes. Ver [Pedidos de colaboração (schema v42)](#pedidos-de-colabora%C3%A7%C3%A3o-schema-v42) |
| 43 | `LegacyCompatible` | **Banco de recursos e estratégias** (E13, EE17). Como a v42, acrescentando duas coleções — `pedagogical_resources` (os **recursos e estratégias do exportador** nesta organização, também os arquivados, com as etiquetas, o favorito e se estavam partilhados) e `pedagogical_resource_links` (as **referências** a esses recursos nos objetivos e nas sessões do exportador). Os recursos de colegas nunca viajam. Restauro só numa organização **pessoal**, na conta do próprio (um recurso que vinha partilhado volta privado); numa **instituição** os recursos são `unsupported`, com a razão. Uma referência só se restaura quando o recurso **e** o alvo voltam no mesmo restauro. Ausente num backup v≤42 ⇒ nada disto, nunca um erro. Um backup v43 é recusado por código anterior (`UnsupportedNewer`). Ver [Banco de recursos e estratégias (schema v43)](#banco-de-recursos-e-estrat%C3%A9gias-schema-v43) |
| 42 | `LegacyCompatible` | **Pedidos de colaboração** (E14, primeira versão). Como a v41, acrescentando `collaboration_requests`: os **pedidos externos que o exportador preparou** numa conta pessoal (o destinatário de fora, a finalidade, as observações, as estratégias já tentadas, o prazo, o estado e os eventos com as notas). Os pedidos internos de uma instituição não viajam. Restauro só numa organização **pessoal**, na conta do próprio, com o contexto que o restauro escreve ou encontra; numa **instituição** são `unsupported`, com a razão. Ausente num backup v≤41 ⇒ nenhum, nunca um erro. Um backup v42 é recusado por código anterior (`UnsupportedNewer`). Ver [Pedidos de colaboração (schema v42)](#pedidos-de-colabora%C3%A7%C3%A3o-schema-v42) |
| 41 | `LegacyCompatible` | **Caderneta pedagógica do aluno** (§10.22). Como a v40, acrescentando `student_notebook_entries`: os **registos da caderneta pedagógica que o exportador escreveu**, vivos (os eliminados não viajam), sobre os alunos do ficheiro, com o tipo, o texto, a data, o contexto (a turma ou o acompanhamento por ulid, ou «geral») e o âmbito de partilha. Restauro só numa organização **pessoal**, na conta do próprio, nunca em duplicado; um contexto que o destino não tem passa a «geral»; numa **instituição** são `unsupported`, com a razão. Ausente num backup v≤40 ⇒ nenhum, nunca um erro. Um backup v41 é recusado por código anterior (`UnsupportedNewer`). (A v40 está reservada para outra alteração; este código lê um ficheiro v40 como qualquer anterior.) Ver [Caderneta pedagógica (schema v41)](#caderneta-pedag%C3%B3gica-schema-v41) |
| 40 | `LegacyCompatible` | **Rascunhos de síntese e continuação dos objetivos** (E13; cifra dos relatórios). Como a anterior, acrescentando: em `accompaniment_syntheses`, o campo `status` (`finalized` ou `draft`) e os **rascunhos de síntese do próprio exportador**, ancorados nos seus acompanhamentos, com as secções (`sections`) — restauram-se **como rascunhos**, nunca finalizados; em cada objetivo, `continued_from_goal_ulid` (só quando a origem também viaja), religado por ulid no fim do restauro ou deixado sem ligação. O conteúdo dos relatórios passa a guardar-se cifrado na base de dados, mas **viaja em claro** no ficheiro e volta a cifrar-se no restauro. Uma linha de síntese sem `status` é uma finalizada (v38); ausente ⇒ nada disto, nunca um erro. Um backup v40 é recusado por código anterior (`UnsupportedNewer`). Ver [Rascunhos de síntese e continuação dos objetivos (schema v40)](#rascunhos-de-s%C3%ADntese-e-continua%C3%A7%C3%A3o-dos-objetivos-schema-v40) |
| 39 | `LegacyCompatible` | **Perfil pedagógico do aluno** (E13, contributo 1, decisão 5). Como a v38, acrescentando `student_pedagogical_profiles`: os **perfis pedagógicos** dos alunos do ficheiro (os das turmas e os dos acompanhamentos do exportador), **só com as partes que o exportador escreveu por último** — interesses, potencialidades, atividades extraescolares —, com as atividades aninhadas. Restauro só numa organização **pessoal**, na conta do próprio, nunca por cima de um perfil que lá esteja; numa **instituição** são `unsupported`, com a razão; uma atividade de outro tipo que não `extracurricular` cai com um aviso. Ausente num backup v≤38 ⇒ nenhum, nunca um erro. Um backup v39 é recusado por código anterior (`UnsupportedNewer`). Ver [Perfil pedagógico (schema v39)](#perfil-pedag%C3%B3gico-schema-v39) |
| 38 | `LegacyCompatible` | **Sínteses de avaliação** (E13, contributo 1, decisão 1). Como a v37, acrescentando `accompaniment_syntheses`: as **sínteses de avaliação finalizadas do exportador**, com o documento congelado e o hash (na v38 os rascunhos não viajavam; viajam desde a v40). Restauro só numa organização **pessoal**, na conta do próprio, copiado tal como está; numa **instituição** são `unsupported`, com a razão; um documento que não corresponde ao hash recusa-se. Ausente num backup v≤37 ⇒ nenhuma, nunca um erro. Um backup v38 é recusado por código anterior (`UnsupportedNewer`). Ver [Sínteses de avaliação (schema v38)](#s%C3%ADnteses-de-avalia%C3%A7%C3%A3o-schema-v38) |
| 37 | `LegacyCompatible` | **Diário com etiquetas** (E13, contributo 1, decisão 4). Como a v36, acrescentando duas coleções — `diary_tags` (as **etiquetas pessoais do exportador**, também as arquivadas, com favorita/escondida) e `diary_tag_preferences` (as marcas dele nas etiquetas **do sistema**, pelo `system_code`) — e três campos opcionais: nas sessões, `system_tag_codes` e `tag_ulids` (só quando a sessão tem etiquetas); em cada linha por aluno, `appraisal` (só quando há); em cada objetivo, `worked_in_occurrence_ulids`. Restauro só numa organização **pessoal**, na conta do próprio; numa **instituição** as etiquetas pessoais são `unsupported`, com a razão. Ausente num backup v≤36 ⇒ nada disto, nunca um erro. Um backup v37 é recusado por código anterior (`UnsupportedNewer`). Ver [Etiquetas do diário (schema v37)](#etiquetas-do-di%C3%A1rio-schema-v37) |
| 36 | `LegacyCompatible` | Como a v35, acrescentando `student_goals` (E13, EE10): os **objetivos individuais que o exportador criou**, ancorados nos seus acompanhamentos (`accompaniment_ulid`), com as **observações** e as **revisões** que ele próprio registou (aninhadas). Só se restauram numa organização **pessoal**, na conta do próprio; numa **instituição** cada linha é `unsupported`, com a razão. Ausente num backup v≤35 ⇒ zero objetivos, nunca um erro. Um backup v36 é recusado por código anterior (`UnsupportedNewer`): senão descartaria os objetivos em silêncio. Ver [Objetivos individuais (schema v36)](#objetivos-individuais-schema-v36) |
| 35 | `LegacyCompatible` | Como a v34, acrescentando, a cada acompanhamento do exportador, as **medidas ancoradas no aluno** nesse acompanhamento (`accompaniments[].measures[]`, E13, incremento F): os campos da medida, o enquadramento legal e a estampa (copiados tal como estão), as disciplinas por ulid, o contexto (`application_context`), as adaptações em aula (`class_guidance`) e as revisões (`reviews[]`). Restauram-se só com o seu acompanhamento — numa organização **pessoal**, na conta do próprio; numa **instituição** são `unsupported`, com a razão. Os responsáveis nomeados não viajam. Ausentes num backup v≤34 ⇒ nenhuma, nunca um erro. Um backup v35 é recusado por código anterior (`UnsupportedNewer`). Ver [Medidas do acompanhamento (schema v35)](#medidas-do-acompanhamento-schema-v35) |
| 34 | `LegacyCompatible` | Como a v33, acrescentando, às **outras atividades** do exportador, a **modalidade**, o **local** e os **participantes** de um apoio (`timetable_activities[].modality`, `.location`, `.participants[]`), e, às suas **sessões**, o **diário de intervenção** (`timetable_activity_occurrences[].duration_minutes`, `next_steps`, `share_next_steps`, `not_held_reason`, `rescheduled_from_ulid`, `intervention_ulids`, `participants[]`) e o estado **`partial`** (E13, incremento D). Os alunos de um apoio viajam como o bloco `student` dos acompanhamentos (`ulid`, `pseudonym_code`, `display_name` — este só enquanto o exportador ainda o pode ler). Só saem os do exportador e só se restauram numa organização **pessoal**, na conta do próprio; numa **instituição** as linhas que levam alunos não se restauram (`unsupported`, com a razão). Ausentes num backup v≤33 ⇒ nenhum apoio com participantes, nenhuma sessão com alunos, nunca um erro. Um backup v34 é recusado por código anterior (`UnsupportedNewer`): senão descartaria o diário em silêncio. Ver [Apoios e diário (schema v34)](#apoios-e-di%C3%A1rio-schema-v34) |
| 33 | `LegacyCompatible` | Como a v32, acrescentando `accompaniments` (E13, incremento C): os **acompanhamentos de quem exporta** — a relação entre o profissional e um aluno (`ulid`, `professional_email`, o bloco `student`, `responsibility`, `starts_on`, `ends_on`, `ended_at`, `purpose`, `shared_note`). Só saem os do exportador e só se restauram numa organização **pessoal**, na conta do próprio; numa **instituição** não se restauram — as atribuições são o estado do destino — e a pré-visualização di-lo. Um aluno que o exportador só alcança pelo acompanhamento (sem turma sua) viaja dentro da linha, com a identificação que quem o registou escolheu, e restaura-se **sem inscrição**. Ausente num backup v≤32 ⇒ zero acompanhamentos, nunca um erro. Um backup v33 é recusado por código anterior (`UnsupportedNewer`): senão descartaria os acompanhamentos em silêncio. Ver [Acompanhamentos (schema v31)](#acompanhamentos-schema-v33) |
| 32 | `LegacyCompatible` | Como a v31, acrescentando três elementos opcionais e independentes a cada revisão de uma medida (`intervention_reviews[]`, D11): `implementation` (`as_planned`, `partially`, `not_implemented`, `undetermined`), `adequacy` (`adequate`, `partly_adequate`, `no_longer_adequate`, `undetermined`) e `decision` (`maintain`, `reformulate`, `reinforce`, `reduce`, `cease`, `propose_another`), todos `null` quando não registados (= «não avaliada», nunca um valor negativo). O fundamento da decisão é `notes`, que já viajava. Um valor fora da lista fechada é descartado para `null`, nunca adivinhado. `interventions[].expected_end_on` (fim previsto) já viajava e passa a ser escrito pelos formulários. Ausentes num backup v≤31 ⇒ `null`, e nada mais muda; o valor legado `effectiveness = needs_reformulation` restaura-se como está. Um backup v32 é recusado por código anterior (`UnsupportedNewer`): senão descartaria as decisões em silêncio |
| 31 | `LegacyCompatible` | Como a v30, **sem campos novos**: acrescenta **valores** a dois campos que já existiam — `interventions[].support_measure_code` e `interventions[].support_measures[].code` passam a poder levar `psychopedagogical_tutoring` (artigo 8.º, n.º 4, alínea e)), `flexible_attendance_regime` (9.º, n.º 2, alínea f)) e `additional_differentiated_curricular_paths` (10.º, n.º 4, alínea f)) — e `legal_framework_code` (a estampa) pode ler `pt-inclusive-education-2027`: a redação do Decreto-Lei n.º 208/2026, de 3 de novembro, que produz efeitos a 2027-01-01. **Porque sobe a versão:** um valor novo num campo existente é um facto que um leitor v≤30 não saberia ler (tentaria gravar um código que o catálogo dele não tem), tal como `not_held` na v21 — por isso o código anterior recusa um backup v31 (`UnsupportedNewer`). Estampas e níveis copiam-se **tal como estão**, nunca se recalculam nem se convertem no restauro: uma medida de 2026 continua sob a redação de 2018, mesmo restaurada em 2027. **Linhas que a versão não sabe ler:** uma intervenção cujo nível, código de medida ou código de adaptação não existe neste catálogo (por exemplo, vinda de um ficheiro de uma versão posterior) fica **inválida** — a linha, nunca o ficheiro —, com a frase «Medida de suporte ou adaptação com um código que esta versão do Lapispro não conhece.»; nunca se grava um código que depois não se lê. Ausente/anterior (v≤30) ⇒ restaura como antes |
| 30 | `LegacyCompatible` | Como a v29, acrescentando `assessment_profiles[].archived_at` (data ISO 8601, ou `null`): um **perfil arquivado** continua arquivado depois do restauro e não volta a ser sugerido para novas utilizações (9.3 de `docs/product-direction.md`). É um facto do perfil, não de uma versão: arquivar a **versão disponível** é o estado `retired` em `assessment_profile_versions[].status`, que o esquema já transportava. Quem arquivou não viaja, só o facto. Ausente num backup v≤29 ⇒ `null` (não arquivado), e nada mais muda. Um backup v30 é recusado por código anterior (`UnsupportedNewer`): senão descartaria o campo em silêncio e voltaria a sugerir um perfil arquivado |
| 29 | `LegacyCompatible` | Como a v28, acrescentando a **origem `legacy_conversion`** aos momentos de consolidação (`assessment_moments[].origin`): o cabeçalho que integra uma Pauta guardada ou uma avaliação intercalar anteriores à consolidação, sem tocar no conteúdo — E08, conclusão (histórico anterior). Não há campos novos. Um momento convertido tem **exatamente uma pauta** (em `period_sheet_ulid` ou `accumulated_sheet_ulid`, conforme a leitura, a outra nula) **ou** a intercalar, versão 1, nunca `year_final` nem retificação; a fundamentação diz `legacy: true`. Um backup v≤28 restaura como antes (e, no fim, a conversão integra as Pautas e intercalares soltas que trouxe). Um backup v29 é recusado por código anterior (`UnsupportedNewer`). Ver [Histórico anterior à consolidação (schema v29)](#hist%C3%B3rico-anterior-%C3%A0-consolida%C3%A7%C3%A3o-schema-v29) |
| 28 | `LegacyCompatible` | Como a v27, acrescentando às **pautas guardadas** o intervalo de um momento personalizado: `evaluation_sheet_exports[].interval_starts_on` e `interval_ends_on` — E08, conclusão (intervalos personalizados). Ambas nulas ou ambas datas com início ≤ fim; coerentes com `payload.interval` e com o momento que as guarda (`custom`, o mesmo intervalo, data de referência = data final). Um backup v25 a v27 (sem esses campos) restaura como antes. Um backup v28 é recusado por código anterior (`UnsupportedNewer`). Ver [Intervalo personalizado (schema v28)](#intervalo-personalizado-schema-v28) |
| 27 | `LegacyCompatible` | Como a v26, acrescentando aos momentos de **final do ano** a **avaliação contínua do Quadro Síntese** congelada: `assessment_moments[].synthesis` (documento autossuficiente) e `synthesis_hash` — E08, conclusão (parte B). Ambos ou nenhum, só em `year_final`. Um backup v25 ou v26 (sem esses campos) restaura como antes. Um backup v27 é recusado por código anterior (`UnsupportedNewer`). Ver [Avaliação contínua do final do ano (schema v27)](#avalia%C3%A7%C3%A3o-cont%C3%ADnua-do-final-do-ano-schema-v27) |
| 26 | `LegacyCompatible` | Como a v25, acrescentando o estado **anulado** aos momentos de consolidação (`assessment_moments[].status = annulled`) e os seus três dados — `annulled_at`, `annulled_by_email` e `annulment_reason` — e aceitando fundamentações v2 (com o bloco `rectification`) — E08, conclusão. Um backup v25 (sem esses campos) restaura como antes. Um backup v26 é recusado por código anterior (`UnsupportedNewer`). Ver [Momentos anulados (schema v26)](#momentos-anulados-schema-v26) |
| 25 | `LegacyCompatible` | Como a v24, acrescentando `evaluation_sheet_exports` (as **Pautas guardadas**, com o conteúdo congelado e o hash) e `assessment_moments` (os **momentos de consolidação** que as agrupam, com a cadeia de versões, a fundamentação e o motivo das retificações) — E08, terceira etapa. Ausentes num backup v≤24 ⇒ nenhum momento, e tudo o resto importa como antes. Um backup v25 é recusado por código anterior (`UnsupportedNewer`). Ver [Momentos de consolidação e Pautas guardadas (schema v25)](#momentos-de-consolida%C3%A7%C3%A3o-e-pautas-guardadas-schema-v25) |
| 24 | `LegacyCompatible` | Como a v23, acrescentando `lesson_reminders` (issue #76): o **lembrete pessoal do professor numa aula** (`ulid`, `lesson_ulid`, `body`, `owner_email`, `created_at`, `updated_at`). Só saem os lembretes de QUEM EXPORTA — nunca os de um colega da turma nem os legados sem titular — e `lesson_summaries[].private_notes` deixa de existir no ficheiro. Ausente num backup v≤23 ⇒ zero lembretes. Um backup v24 é recusado por código anterior (`UnsupportedNewer`). Ver [Lembretes pessoais das aulas (schema v24)](#lembretes-pessoais-das-aulas-schema-v24) |
| 23 | `LegacyCompatible` | Como a v22, acrescentando `instrument_student_comments` (0.200.0): o **comentário privado do professor sobre um aluno num elemento de avaliação** («Apanhado a copiar na Q2»). Uma linha por (elemento, inscrição), texto até 10 000 carateres (2000 até à 0.33x; ver [Limites de texto alargados](#limites-de-texto-alargados-sem-mudan%C3%A7a-de-esquema)); um comentário vazio nunca existe, logo nunca é exportado. Só saem os dos elementos das turmas que a exportação já inclui. **Não viaja na importação de uma grelha para outra turma** — só no backup, que restaura a mesma turma. Ausente num backup v≤22 ⇒ zero comentários restaurados, nunca um erro, e nada é apagado no destino. Um backup v23 é recusado por código anterior (`UnsupportedNewer`): senão descartaria os comentários em silêncio. Ver [Comentários sobre alunos (schema v23)](#coment%C3%A1rios-sobre-alunos-schema-v23) |
| 22 | `LegacyCompatible` | Como a v21, acrescentando o **comentário privado do professor sobre uma questão/critério** de um elemento de avaliação: `instrument_items[].criterion_note` (texto até 10 000 carateres — 2000 até à 0.33x —, ou `null`). É metadado pedagógico da grelha — nunca uma nota nem um comentário de um aluno — e acompanha a grelha quando esta é copiada para outra. Ausente num backup v≤21 ⇒ `null`, e nada mais muda. Um backup v22 é recusado por código anterior (`UnsupportedNewer`): senão descartaria a coluna em silêncio. Restauro de um backup v21 num código v22: todos os comentários ficam nulos. |
| 21 | `LegacyCompatible` | Como a v20, acrescentando a **causa de uma aula prevista e não realizada** (`lessons[].outcome = not_held`): `outcome_cause` (`strike`, `school_not_operating`, `weather_closure`, `facilities_problem`, `organizational`, `other`), `outcome_teacher_situation` (`adhered` = «Greve do professor», `school_closed` = «Greve — escola encerrada», e os legados `not_adhered` e `not_informed`; só com `strike`; **facultativa**: `null` é «Greve» sem especificação, distinto de `not_informed`, que só vem de registos anteriores; `school_closed` descreve a escola, não é uma declaração individual e **viaja inteira** na exportação de um colega, ao contrário de `adhered`, que viaja reduzida) e `outcome_cause_note` (até 160 carateres; só e obrigatória com `other`). Uma `not_held` não numera nem tem lição: `lesson_number`, `lesson_number_end`, `lesson_unit_key` e a marca manual restauram-se sempre nulos. Ausentes num backup v≤20 ⇒ tudo nulo, e nada mais muda. Uma linha que quebre a coerência (causa sem `not_held`, `not_held` sem causa, situação sem `strike`, `other` sem descrição, assiduidade consolidada) fica **inválida** — a linha, nunca o ficheiro. Um backup v21 é recusado por código anterior (`UnsupportedNewer`): senão descartaria as colunas novas em silêncio e leria `not_held` como um resultado desconhecido. A causa («Greve») é da turma e viaja sempre. **Este ficheiro é a exportação PESSOAL restaurável, não um backup integral** (o manifesto leva `scope: personal` e `reduced_lessons`, as aulas cujo dado reservado viajou reduzido; ausentes num ficheiro anterior). Leva inteiro o que o utilizador que exporta registou (`outcome_recorded_by`), mas o que um colega registou e lhe está reservado viaja no valor válido menos específico — `outcome_reason` de uma ausência passa a `other`, `outcome_teacher_situation` a `null`, e a descrição de `other` a «Reservado» — para a linha continuar restaurável sem entregar o dado (regra única: `LessonOutcomeDetails::mayRead`). A especificação facultativa da greve distingue **`null`** («só Greve», o professor não especificou) de **`not_informed`** (situação desconhecida, só em registos anteriores à especificação facultativa); nenhum se converte no outro, na exportação nem no restauro. Uma `adhered` restaura-se como está, mesmo com a chave `lapis.strike_adhesion_recording` desligada (a chave governa o que se oferece, não o que se guarda). Restauro de um backup v20 num código v21: todos os campos novos ficam nulos. Rollback de código para antes da v21: ver `docs/lesson-outcome-recovery.md`. A recuperação INTEGRAL — com o dado reservado de todos, byte a byte — é a cópia diária da base de dados (`scripts/backup-database.sh`), só da operação; nenhum professor nem dono de organização a obtém por esta via, e não se criou nenhuma permissão nova para isso. **Histórico das correções (`lesson_outcome_rectifications`, coleção opcional da v21):** cada correção do resultado de uma aula (`ulid`, `lesson_ulid`, `rectified_by_email`, `rectified_at`, `kind` = `outcome`|`details`, `previous` e `current` com os seis campos do resultado, `motive` de 3 a 200 carateres). Só viaja o histórico das aulas que **quem exporta pode ler** (as suas, `LessonOutcomeDetails::mayRead`): o de um colega não sai, nem reduzido; o email do autor só vai se for o de quem exporta. **Compatibilidade:** quando a coleção foi acrescentada a v21 ainda não tinha sido publicada (`main` estava na v20), por isso entrou na v21 como chave **opcional e aditiva** — um ficheiro v21 sem ela é válido e restaura-se como antes, e um v≤20 trata-a como lista vazia; não há conversão silenciosa. Restauro: acrescenta-se, nunca sobrescreve; a aula de cada correção tem de ser restaurada (senão a linha fica inválida, nunca o ficheiro); o autor só é reclamado pela conta que o fez (`rectified_by_email` = conta que confirma), caso contrário fica vazio; **reimportar não duplica** (reconhecida pelo `ulid` ou, com ulids novos, pela aula do destino + momento + motivo). Linhas inválidas (motivo curto, resultado `taught`, valores fora dos enums, duplicadas no ficheiro) ficam de fora com uma frase fixa. Recuperação: `lapis:lesson-outcome-recovery-check` |
| 20 | `LegacyCompatible` | Como a v19, acrescentando a **cadeia de retificações** das classificações: `classifications[].rectifies_ulid`, `rectification_reason`, `rectification_note`, `rectified_by_email` e `rectified_at`. Uma decisão publicada que foi corrigida não se edita — outra linha substitui-a e a antiga fica como história (`status = superseded`, com `superseded_by_ulid`). Restaura-se a cadeia **inteira**, da mais antiga à mais recente, ou nenhuma linha dela. Ausentes num backup v≤19 ⇒ nenhuma retificação, e as classificações leem-se exatamente como antes. Um backup v20 é recusado por código anterior (`UnsupportedNewer`). Ver [Retificações de classificações (schema v20)](#retificações-de-classificações-schema-v20) |
| 19 | `LegacyCompatible` | Como a v18, acrescentando `timetable_activity_occurrences` (0.170.0): o **registo por sessão** das outras atividades (o sumário de cada apoio, reunião, clube…), mais `numbering_enabled` e `numbering_start` em `timetable_activities` (ausentes ⇒ `false` e `1`) e o tipo `club`. Só saem as do exportador e só se restauram na conta do próprio autor; uma sessão cuja atividade não se restaura volta como órfã, identificada pela cópia que leva. Ausente num backup v≤18 ⇒ zero linhas, nunca um erro. Um backup v19 é recusado por código anterior (`UnsupportedNewer`). Ver [Outras atividades e as suas sessões (schema v19)](#outras-atividades-e-as-suas-sessões-schema-v19) |
| 18 | `LegacyCompatible` | Como a v17, acrescentando `lessons[].lesson_number_end` e `lessons[].lesson_number_manual` (0.169.0): o professor pode indicar o número de uma aula (e um intervalo, «11–12», quando a aula corresponde a várias lições). `lesson_number_manual = true` marca o número como indicado à mão — nunca é recalculado, e o `lesson_number_end` (inteiro posterior ao início, só com início) é o fim do intervalo, `null` quando a aula é uma só lição. Ausentes num backup v≤17 ⇒ `null` e `false` (nada muda). Copiados tal como estão no restauro, nunca renumerados; um fim que não seja um inteiro posterior ao início, ou uma marca que não seja um booleano, deixa a linha como `invalid`. Os limites são os do formulário: início de 1 a 9999 quando manual e no máximo 10 lições por aula (`lesson_number_end ≤ lesson_number + 9`), senão a linha é `invalid`. Dois intervalos manuais da mesma turma que se sobrepõem (as aulas da mesma lição de grupo partilham o intervalo) deixam as linhas da unidade **posterior** (por `starts_at`) `invalid` — dentro do ficheiro; Contra as aulas que o destino JÁ TEM na mesma turma a regra é outra e **bloqueia o restauro inteiro**: uma aula `new` do ficheiro cujo intervalo FIXO (número indicado à mão, ou aula fechada com número — lecionada ou atividade da turma) coincide ou se sobrepõe ao intervalo fixo de outra lição do destino impede o restauro — a pré-visualização mostra as colisões (só datas, números e rótulo da turma) e não deixa confirmar, e a confirmação recusa antes de gravar o que quer que seja, sem marcar a importação como falhada (continua confirmável depois de o professor corrigir o destino). A mesma `lesson_unit_key` com o mesmo intervalo é a mesma lição e passa; as aulas livres (abertas e não manuais) não contam, o número delas é uma sugestão. Não é uma linha `conflict`: essa seria saltada e deixaria a aula, o sumário, o plano e as faltas de fora — um restauro parcial. Numa ausência do professor ambos são forçados a `null`/`false`, como `lesson_number` |
| 17 | `LegacyCompatible` | Como a v16, acrescentando `timetable_activities` (0.168.0): as **outras atividades** do horário do professor (então ditas «atividades não letivas»: direção de turma, apoio a alunos, reuniões, coordenação). Só saem as de quem exporta, e só se restauram na conta do próprio autor. Ausente num backup v≤16 ⇒ zero linhas, nunca um erro, e nada no destino é tocado. Ver [Outras atividades (schema v17)](#outras-atividades-schema-v17) |
| 16 | `LegacyCompatible` | Como a v15, acrescentando `self_assessment_responses[].numeric_value` (0.167.0): o número que o aluno escreveu numa escala **sem níveis** (0 a 20, percentagem, escala própria da organização), como cadeia decimal (`DECIMAL(6,3)` na base) — `null` quando a resposta é um nível ou um texto. É um valor de uma resposta, nunca uma média nem um cálculo. Ausente num backup v≤15 ⇒ `null` (todas as respostas anteriores são por nível ou por texto); nada mais muda. No restauro, um valor que não seja uma cadeia decimal com até 3 inteiros e 3 casas deixa a linha como inválida, em vez de a gravar como outra coisa; e um número que a pergunta não aceita (escala de níveis, fora dos limites da escala, ou ao lado de um nível) não é escrito — o formulário nunca o teria gravado |
| 15 | `LegacyCompatible` | Como a v14, acrescentando o **acompanhamento dos registos** (0.164.0): `record_followup_cases` (o caso aluno × turma × período × tipo e o alerta que teve) e `record_followup_confirmations` (as declarações «Registado no Inovar», as desfeitas incluídas, com as ocorrências abrangidas como `{ulid, date}`). Referências sempre por ULID, autoria por email. Ausentes num backup v≤14 ⇒ zero linhas, nunca um erro, e nada no destino é tocado. Ver [Acompanhamento dos registos (schema v15)](#acompanhamento-dos-registos-schema-v15) |
| 14 | `LegacyCompatible` | Como a v13, acrescentando `class_notebook_entries` — o **Caderno da turma**: registos privados do professor sobre a turma (título opcional, texto, fixação e as três datas). Só sai o caderno de quem exporta, nas turmas que ensina, sem os registos eliminados; só se restaura na conta do próprio autor. Ausente num backup v≤13 ⇒ zero registos restaurados, nunca um erro, e nada é apagado no destino. Ver [Caderno da turma (schema v14)](#caderno-da-turma-schema-v14) |
| 13 | `LegacyCompatible` | Como a v12, acrescentando `results_analysis_notes` — as observações do professor no separador Resultados de um elemento de avaliação (`context_kind = 'instrument'`, a única forma que existe hoje). Texto livre até 20 000 carateres; uma observação vazia nunca é exportada. Ausente num backup v≤12 ⇒ zero observações restauradas, nunca um erro, e nada é apagado no destino |
| 12 | `LegacyCompatible` | Como a v11, acrescentando a estampa do enquadramento legal: `interventions[].legal_framework_code` e `interventions[].support_measures[].legal_framework_code` — a versão da lei sob a qual o enquadramento foi decidido. Ausentes num backup v≤11 ⇒ `null`, que significa o mesmo que significava antes de a estampa existir: o regime aplicável resolve-se pelo `started_on` da intervenção. Copiada tal como está, nunca recalculada no restauro |
| 11 | `LegacyCompatible` | Como a v10, acrescentando o resultado real da aula (0.146.0): `lessons[].outcome` (`taught`, `teacher_absent`, `class_external_activity` ou `null` = ainda não fechada), `outcome_reason` (só categoria — `training`, `official_duty`, `other` — e só numa ausência do professor), `outcome_note` (≤160 caracteres, só numa atividade da turma), `outcome_recorded_at` e `outcome_recorded_by_email`. Ausentes num backup v≤10 ⇒ uma aula `status = taught` fecha como `taught` e as restantes ficam em aberto (o mesmo backfill da migração). Motivo em texto livre, motivo fora de uma ausência, nota fora de uma atividade ou assiduidade consolidada numa ocorrência sem assiduidade aplicável ⇒ a linha é `invalid` |
| 10 | `LegacyCompatible` | Como a v9, acrescentando `recurring_lesson_slots[].split_lesson_key` e `lessons[].lesson_unit_key` — chaves opacas (ULID, não são dados pessoais) que ligam tempos T1/T2 que são a mesma lição e aulas que são a mesma lição. Ausentes num backup mais antigo ⇒ `null`; presentes mas malformadas ⇒ a linha é `invalid` (nunca desligada em silêncio). Copiadas tal como estão |
| 9 | `LegacyCompatible` | Como a v8, acrescentando aulas e assiduidade — `class_groups`, `class_group_memberships`, `recurring_lesson_slots`, `cancelled_lesson_occurrences`, `lessons`, `lesson_summaries`, `lesson_plans`, `lesson_attendances`. Ausentes num backup mais antigo ⇒ zero aulas restauradas, nunca um erro |
| 8 | `LegacyCompatible` | Como a v7, acrescentando `classes[].is_support_class` — ausente num backup mais antigo, lê-se como `false` (turma normal) |
| 7 | `LegacyCompatible` | Como a v6, acrescentando `interventions[].created_batch_ulid` e `interventions[].support_measures` |
| 6 | `LegacyCompatible` | Como a v5, acrescentando `assessment_profiles[].grade_levels` — um perfil pode agora cobrir mais do que um ano de escolaridade |
| 5 | `LegacyCompatible` | Como a v4, acrescentando os dados completos de anos letivos e disciplinas para os poder criar em segurança. Um perfil só transporta o antigo `grade_level` singular |
| 4 | `LegacyCompatible` | Estrutura, avaliação e acompanhamento pedagógico completos, mas anos letivos e disciplinas continuam match-only por não terem coleção própria |
| 3 | `LegacyCompatible` | Só turmas/alunos/inscrições com `enrolled_on`; elementos de avaliação e classificações não existiam ainda no formato — linhas que os precisassem seriam `unsupported` |
| 2 | `LegacyCompatible` | Como a 3, mas sem `enrollments[].enrolled_on` — uma inscrição sem essa data não pode ser **criada** em segurança |
| < 2 | `Invalid` | Ficheiro recusado por inteiro |
| > 62 | `UnsupportedNewer` | Ficheiro recusado por inteiro — backup de uma versão do Lapispro mais recente do que este código entende |

`App\Support\Import\Backup\BackupSchemaCompatibility` é a única fonte desta
tabela em código (`CURRENT = 62`, `MINIMUM_SUPPORTED = 2`). Não existe
ramificação em nenhum ponto do pipeline com base em `schema_version` — cada
coleção nova simplesmente está ausente (`?? []`) num backup mais antigo, e o
pipeline trata "ausente" e "vazio" da mesma forma. Um backup v2 ou v3 continua
totalmente legível hoje; só não tem as coleções que este documento descreve
como novas na v4.

## As três formas de "restaurável"

Todas as coleções abaixo seguem um destes três padrões — descritos uma vez
aqui em vez de repetidos em cada linha da tabela:

- **Identificada por `ulid`** (uma turma, uma escala, um elemento de
  avaliação, um relatório, …): corresponde por `ulid` no destino → `existing`
  (ou `conflict` se os dados divergirem); se o `ulid` já pertence a **outra**
  organização → `invalid` (unicidade de `ulid` é global, não por
  organização — ver [docs/data-import.md](data-import.md#identidade-e-o-ulid-global));
  caso contrário, verificação de chave de negócio e, por fim, `new`.
- **Linha filha sem `ulid` próprio** (`profile_version_domains`,
  `item_domain_allocations`, `self_assessment_questions` de um modelo já
  existente, `self_assessment_responses`, …): sempre `new` assim que os pais
  resolverem, correspondida para idempotência pela mesma chave natural que a
  base de dados já impõe como única.
- **Referência de sistema/reference** (uma escala de sistema, um tipo de
  elemento de sistema): correspondida **só** por nome/código, **nunca
  criada** — cada instalação semeia a sua própria cópia com o seu próprio
  `ulid` gerado independentemente (`SystemScalesSeeder`,
  `InstrumentTypesSeeder`), pelo que corresponder por `ulid` nunca
  funcionaria entre bases de dados diferentes, mesmo para a "mesma" linha
  conceptual.

## Estrutura

| Coleção | Forma | Notas |
|---|---|---|
| `academic_years` | `ulid`; chave de negócio: rótulo | **Novo na v5.** Transporta `label`, `starts_on`, `ends_on`, `status`, `country_code` e `region_code`; nunca transporta o estado de encerramento (`closed_at`/`closed_by`) |
| `subjects` | `ulid`; chave de negócio: código | **Novo na v5.** Transporta `name` e `code`; as referências nas restantes coleções continuam a usar o nome |
| `classes` | `ulid` | **`is_support_class` novo na v8** (ausente ⇒ `false`; um valor diferente do da turma já existente no destino é `conflict`, nunca sobrescrito). Referencia `assessment_profile_version_ulid` opcionalmente — se a versão não for restaurável, a turma continua a restaurar-se sem perfil (um estado legítimo; o professor atribui um perfil depois) |
| `students`, `enrollments` | `ulid` | Inalterado desde a Fatia 6 |
| `academic_periods` | `ulid` | **Novo na v4.** Ao contrário de anos letivos/disciplinas, um período é criado, não só correspondido — tem `label`, `sequence`, `kind`, `starts_on`/`ends_on` próprios |
| `scales` (+ `levels` aninhados) | Sistema: nome · Custom: `ulid` | Uma escala de sistema (`kind = level`, `organization_id` nulo) nunca é criada, só correspondida; uma escala customizada e os seus níveis são restaurados por inteiro |
| `instrument_types` | Sistema: código · Custom: `ulid` | Mesmo padrão das escalas |
| `domains` | `ulid` | `parent_domain_ulid` ligado em duas passagens — só se o pai também resolver nesta mesma execução |
| `assessment_profiles` | `ulid` | Quais entram depende de quem exporta: ver [Perfis de avaliação ainda não utilizados](#perfis-de-avaliação-ainda-não-utilizados-issue-190) |
| `assessment_profile_versions` | `ulid` | Referencia a escala pelo objeto `{ulid, name, is_system}`, nunca por id — um id de destino não existe ainda em tempo de plano se a escala for `new` no mesmo backup |
| `profile_version_domains`, `profile_version_periods` | Linha filha | Os pesos de domínio e de período de uma versão |

## Avaliação

| Coleção | Forma | Notas |
|---|---|---|
| `instruments` | `ulid` | Inclui `applied_on` — obrigatório, é a data comparada com `enrollments.enrolled_on` na regra de inscrição tardia (§11.4) |
| `instrument_groups` | `ulid` | |
| `instrument_items` (+ `item_domain_allocations`) | `ulid` / linha filha | Cada item pode ter a sua própria escala (`scale_id` nulo herda a da versão do perfil). Desde a v22 leva `criterion_note`, o comentário privado do professor sobre a questão (até 10 000 carateres — 2000 até à 0.33x —, `null` se não houver; ausente num backup anterior ⇒ `null`) |
| `student_item_scores` | Linha filha, chave `(item, enrollment)` | **Vazio não é zero** (§12.4): uma pontuação sem `result_state = assessed` nunca transporta `points_earned` |
| `classifications` | `ulid` | Transporta a **decisão já tomada** (`final_value`, `final_scale_level`, `status`, `confirmed_by`/`confirmed_at`) como facto — nunca a recalcula. Desde a v20 leva também as **retificações** (a cadeia de linhas substituídas, ver [Retificações de classificações](#retificações-de-classificações-schema-v20)). `calculation_snapshot_id` fica sempre nulo no restauro: o histórico de auditoria de uma execução de cálculo específica não é reconstruído, só a decisão final |
| `self_assessment_templates`, `self_assessment_questions`, `self_assessments`, `self_assessment_responses` | `ulid` / linha filha | Uma pergunta sem `ulid` próprio é indexada por `(modelo, role)` quando tem `role`, senão por `(modelo, sequence)` — cobre tanto perguntas novas como perguntas de um modelo já existente. Desde a v16, uma resposta de escala traz `scale_level` **ou** `numeric_value` (nunca os dois); uma turma pode ter várias gerações de modelo (um retirado, com as respostas dadas com os critérios anteriores, e o atual), todas exportadas e restauradas tal como estão |

## Acompanhamento

| Coleção | Forma | Notas |
|---|---|---|
| `interim_assessments` | `ulid` | Escrito uma só vez, nunca atualizado (o modelo já impõe isto) — o restauro só faz `INSERT` |
| `evaluation_sheet_exports`, `assessment_moments` | `ulid` | **Novo na v25.** As Pautas guardadas e os momentos de consolidação. Só `INSERT`, nunca recalculados. Ver [a secção própria](#momentos-de-consolida%C3%A7%C3%A3o-e-pautas-guardadas-schema-v25) |
| `evidence_records` | `ulid` | "Registos pedagógicos" — um apontamento de diário, nunca entra no cálculo. Distinto de `student_item_scores`, que É avaliação. Um registo que o destino tem **eliminado** (o mesmo `ulid`, `deleted_at` preenchido) é `deleted` — nunca reposto por omissão, e já não faz falhar a importação inteira (issue #61); pode ser recuperado por escolha expressa (ver «Registos eliminados no destino e recuperação expressa»). A descrição pode vir vazia exatamente onde o formulário o aceita (`homework`, `participation`, `incident` e, desde a Fase 1, `lateness`, `missing_material`, `positive_behaviour` e os três tipos da v57 — `EvidenceKind::allowsEmptyDescription()`); antes da 0.164.0 esses registos, todos os TPC da grelha incluídos, eram recusados. Desde a v57 leva `unavailability_reason`, `quick_phrases`, `lesson_ulid`, `materials` e `severity_scheme` (ver [a secção própria](#registos--fase-1-schema-v57)) |
| `record_material_preferences` | `material_key` | **Novo na v57.** A personalização do catálogo de materiais do exportador. Ver [a secção própria](#registos--fase-1-schema-v57) |
| `evidence_record_consequences` | `fact_ulid` | **Novo na v57.** A advertência (G2) e os factos que a motivaram, por ulid. Só se restaura entre dois registos escritos como novos no mesmo restauro. Ver [a secção própria](#advertência-g2-associada-aos-factos-mesmo-incremento-v57) |
| `record_followup_cases`, `record_followup_confirmations` | `ulid` / chave natural | "Acompanhamento dos registos" (v15). Ver [a secção própria](#acompanhamento-dos-registos-schema-v15) |
| `accompaniments` | `ulid` | **Novo na v33.** Os acompanhamentos do próprio, com o aluno resolvido **sem precisar de inscrição**. Ver [a secção própria](#acompanhamentos-schema-v33) |
| `student_goals` (+ `observations[]`, `reviews[]`) | `ulid` | **Novo na v36.** Os objetivos individuais do próprio; o aluno resolve-se pelo acompanhamento-âncora. Ver [a secção própria](#objetivos-individuais-schema-v36) |
| `diary_tags`, `diary_tag_preferences` | `ulid` / `system_code` | **Novo na v37.** As etiquetas pessoais do diário e as marcas nas do sistema. Ver [a secção própria](#etiquetas-do-di%C3%A1rio-schema-v37) |
| `pedagogical_resources`, `pedagogical_resource_links` | `ulid` / (recurso, alvo) | **Novo na v43.** Os recursos e estratégias do próprio e as referências a eles nos seus objetivos e sessões. Ver [a secção própria](#banco-de-recursos-e-estrat%C3%A9gias-schema-v43) |
| `interventions` (+ participantes), `intervention_reviews` | `ulid` | "Estratégias e Medidas". Participantes ligados pelas inscrições já resolvidas. Desde a v31 cada revisão leva também `implementation`, `adequacy` e `decision` (ver a tabela de versões) |

## Documentos

| Coleção | Forma | Notas |
|---|---|---|
| `reports` | `ulid` | **Só relatórios `status = Finalized` são alguma vez exportados** — um rascunho recalcula-se a partir dos dados atuais, nunca é um facto congelado. `document`/`document_hash` copiados tal como estão, nunca regenerados — não há nenhuma chamada de IA em todo o pipeline de exportação/importação. Na base de dados o conteúdo guarda-se cifrado (v40, §10.21 do `docs/domain-model.md`); no ficheiro viaja **em claro** e o restauro volta a cifrá-lo |

**Síntese de passagem de testemunho** (E15-6). É um relatório da turma como os outros e viaja **nesta
coleção**, sem campos novos: uma linha com `type = class_handover`, `scope_kind = date_range`, as duas datas
do intervalo, `class_ulid` e o documento congelado com o hash (a nota de quem passa a turma vai dentro do
documento, em `teacher_input.handover_note`). Só a **finalizada**; o rascunho nunca viaja. O restauro copia-a
tal como está, volta a cifrá-la e não a duplica. Uma linha deste tipo sem `class_ulid`, com `enrollment_ulid`
ou cujo documento não corresponde ao hash recusa-se (fica nos problemas por linha), e as restantes restauram
na mesma. Um ficheiro sem nenhuma restaura como sempre. Código anterior a este tipo não reconhece o valor e
recusa a linha («Campos obrigatórios em falta ou inválidos.»), sem afetar o resto do ficheiro.

`ReportSection` (conteúdo de rascunho) e `ReportTemplate`/`ReportLibraryEntry`
ficam deliberadamente fora desta fatia — o `template_snapshot` de um
relatório finalizado já congela tudo o que esse relatório precisa para se
mostrar de novo; ver "Dívida futura" abaixo.

## Aulas e assiduidade

**Novo na v9.** O conjunto mínimo coerente para restaurar o horário e a
assiduidade de uma turma sem inventar nada — nenhuma coleção calcula ou
materializa: `App\Actions\Lessons\MaterializeLessonsForRange` continua a ser
o único sítio onde uma aula futura nasce, mesmo depois de um restauro.

| Coleção | Forma | Notas |
|---|---|---|
| `class_groups` | `ulid`; chave de negócio: `(turma, label)` | Os grupos fixos («T1», «T2») em que uma turma se desdobra. `lessons.class_group_id` e a elegibilidade da assiduidade dependem dele |
| `class_group_memberships` | `ulid`; chave de negócio: `(grupo, inscrição, effective_from)` | Quem pertence a um grupo, e desde quando. Validado: o grupo e a inscrição têm de pertencer à MESMA turma |
| `recurring_lesson_slots` | `ulid`; chave de negócio: `(turma, grupo, dia da semana, horas)` | O horário recorrente. `class_group_id` nulo = turma inteira; quando presente, tem de pertencer à MESMA turma. Necessário porque `MaterializeLessonsForRange` deduplica por `(turma, tempo, início)` — sem o tempo do horário restaurado, aulas repostas seriam duplicadas ao materializar a semana. **`split_lesson_key` novo na v10** (ausente ⇒ `null`; copiado tal como estava) |
| `cancelled_lesson_occurrences` | **Sem `ulid` próprio** — chave natural `(turma, tempo, instante)` | Uma ocorrência que o professor eliminou de propósito. Sem esta coleção, a materialização voltaria a criar a aula. O tempo do horário e o grupo (quando presente) têm de pertencer à MESMA turma |
| `lessons` | `ulid`; chave de negócio: `(turma, tempo, início)` com tempo, ou `(turma, grupo, início)` sem tempo | `attendance_recorded_at` NULL é o estado de qualquer aula lecionada antes desta funcionalidade existir — nunca inferido como "todos presentes". `lesson_number` é copiado tal como estava, nunca renumerado — nem `lesson_number_end` e `lesson_number_manual` (**novos na v18**; ausentes ⇒ `null`/`false`). Contra as aulas que o destino JÁ TEM na mesma turma a regra é outra e **bloqueia o restauro inteiro**: uma aula `new` do ficheiro cujo intervalo FIXO (número indicado à mão, ou aula fechada com número — lecionada ou atividade da turma) coincide ou se sobrepõe ao intervalo fixo de outra lição do destino impede o restauro — a pré-visualização mostra as colisões (só datas, números e rótulo da turma) e não deixa confirmar, e a confirmação recusa antes de gravar o que quer que seja, sem marcar a importação como falhada (continua confirmável depois de o professor corrigir o destino). A mesma `lesson_unit_key` com o mesmo intervalo é a mesma lição e passa; as aulas livres (abertas e não manuais) não contam, o número delas é uma sugestão. Não é uma linha `conflict`: essa seria saltada e deixaria a aula, o sumário, o plano e as faltas de fora — um restauro parcial. **`lesson_unit_key` novo na v10** (ausente ⇒ `null`; copiado tal como estava). O grupo e o tempo do horário (quando presentes) têm de pertencer à MESMA turma |
| `lesson_summaries`, `lesson_plans` | `ulid`; um por aula (`hasOne`, FK restrict) | Parte da mesma entidade que a aula — uma aula lecionada restaurada sem o seu sumário seria incoerente. **A proveniência de sequência (0.160.0)** — `lesson_sequence_id`, `lesson_sequence_item_id`, `sequence_content_hash` — **não viaja**: as sequências viajam desde a v62 (`lesson_sequences`), mas a ligação de cada sumário ao passo de onde veio não; um sumário restaurado fica sem origem conhecida (tratado como conteúdo do professor numa reaplicação) |
| `lesson_attendances` | `ulid`; chave natural `(aula, inscrição)` | `student_id` é sempre derivado da inscrição já resolvida, **nunca** lido do ficheiro. A inscrição tem de pertencer à MESMA turma da aula. Uma linha `present` só é válida numa aula com `attendance_recorded_at` preenchido; antes da consolidação só `absent` (rascunho) é válido |

### Integridade entre turmas

Todo par (grupo/tempo/aula/inscrição ↔ a turma que os deveria conter)
listado acima é verificado antes de qualquer classificação `new`: um
`class_group_memberships` cuja inscrição pertence a outra turma, um
`recurring_lesson_slots`/`lessons`/`cancelled_lesson_occurrences` cujo
grupo ou tempo do horário pertence a outra turma, uma `lesson_attendances`
cuja inscrição pertence a outra turma que a da própria aula — todos ficam
`invalid`, nunca escritos. A comparação nunca é feita por igualdade de
`ulid` em bruto: usa uma IDENTIDADE (`BuildLessonsPlan::classIdentityOfRow()`)
que resolve cada lado ao seu destino REAL — o id de uma linha já `existing`
(lido da base de dados, nunca confiado ao que o backup apenas afirma para
ela) ou o `ulid` de origem partilhado por uma linha ainda `new`. `WriteLessons`
repete a mesma verificação com os ids já escritos, em defesa — nunca a
única guarda.

Uma linha `present` cuja aula (no próprio backup, ou já na base de dados
para uma aula `existing`) ainda não tem `attendance_recorded_at` também é
`invalid` — nunca escrita como facto de uma consolidação que não aconteceu.

**Dados escolares nunca entram no Ensino Superior (O1, esquema 56, vale para qualquer ficheiro).** Uma linha de modelo escolar (registos, medidas, elementos de avaliação e cotações, classificações, autoavaliações, intercalares, Pautas e momentos, relatórios, aulas e assiduidade, caderno da turma, acompanhamento dos registos, comentários, pedidos de colaboração) cuja turma, inscrição ou ano de destino é do Ensino Superior fica `invalid` na pré-visualização, com a razão «Esta turma é uma unidade curricular do Ensino Superior…» ou «Este ano letivo é do Ensino Superior…» (períodos, perfis e relatórios sem turma). Decide-se pelo NÍVEL do ano de destino — o que a conta já tem manda; uma turma nova vai para o ano do ficheiro — e não pelo regime: uma turma sem regime levada para um ano do superior por um `academic_year_ulid` adulterado também não recebe dados escolares. **Comportamento deliberado:** essa turma sem regime cria-se no ano do superior como unidade curricular sem nenhum dado escolar, porque restaurar uma UC que ainda não tem regime é legítimo. As referências só opcionais (outras atividades, as suas sessões, o contexto da caderneta) ficam sem a unidade; um registo da caderneta pedagógica ligado a uma unidade restaura-se como registo geral do aluno, com um aviso (`notice`, não bloqueante) na pré-visualização: nenhuma perda silenciosa. O regime, as notas, as melhorias, as tentativas e o histórico do superior continuam a restaurar na unidade. À escrita, `AssertNoSchoolDataInHigherEducation` relê o nível real de cada destino antes de qualquer escritor escolar e, se uma linha `new` cair no superior, o restauro falha e nada é gravado (o par de `WriteHigherEducation::assertHigherEducationClass()`). No sentido inverso, a pré-visualização diz o que a escrita faz: um regime (e as notas, melhorias, tentativas e histórico) cuja turma fica num ano da ESCOLA — também uma turma `existing` — é `invalid` com «Esta turma é de um ano letivo da escola…», em vez de `new` e de um restauro que falharia à confirmação. Num ficheiro ≤55, uma linha que traga `academic_year_ulid` resolve por ele; se esse ano tiver outra designação, a linha restaura-se com um aviso (`notice`, não bloqueante) a dizer que a referência se sobrepôs à designação. Um número de estudante repetido na mesma unidade é recusado com a razão a nomear a unidade e o código (pseudónimo) da ficha recusada — nunca o nome nem o número.

### Uma referência opcional malformada nunca vira `null`

`class_group_ulid` (em `recurring_lesson_slots`, `cancelled_lesson_occurrences`,
`lessons`) e `recurring_lesson_slot_ulid` (em `lessons`) são opcionais —
ausente ou `null` no JSON significa legitimamente "sem grupo"/"sem tempo do
horário" ("a turma inteira"). Mas um valor PRESENTE que não é um `ulid`
válido é uma coisa diferente: um erro de escrita ou corrupção do ficheiro, e
tratá-lo como `null` reescreveria silenciosamente "a aula de T1" como "a
aula da turma inteira". `ValidateBackupPayload::optionalUlidOrInvalidate()`
distingue os dois casos — chave ausente/`null` passa; um valor presente mas
malformado invalida a LINHA INTEIRA (nunca escreve o campo como vazio).

### A regra que não é como as outras

Uma aula já existente no destino **sem** assiduidade registada (um rascunho
por consolidar) nunca absorve silenciosamente um backup que já traz essa
mesma aula com assiduidade consolidada — seria reescrever um rascunho vivo
pela fotografia de outra pessoa sem ninguém decidir isso. É sempre
`conflict`, nunca fundido (§13.3 do CLAUDE.md — o professor decide), e as
linhas de assiduidade dessa aula ficam `conflict`/`invalid` ao lado dela,
nunca escritas parcialmente.

Do mesmo modo, uma linha de assiduidade nunca é acrescentada a uma aula já
`existing` no destino que não tenha essa exata linha — um instantâneo já
consolidado não ganha linhas que ele próprio nunca escreveu.

### O mapa de inscrições de `writeEnrollments()`

`ExecuteDataImport::writeEnrollments()` devolve `new ∪ existing` (as `existing`
com o `existing_id`, tal como `writeClasses()`/`writeStudents()`), e esse é o
único mapa que TODOS os escritores recebem — estratégias, relatórios, registos,
pontuações, classificações, autoavaliações, comentários, aulas, pertenças a
grupo, assiduidade e acompanhamento. `createdCount` continua a contar só as
inscrições criadas neste restauro.

Antes desta correção o mapa só trazia as `new`: um restauro para uma turma que já
existia deixava as estratégias sem aluno nem participantes, gravava relatórios
de aluno com `enrollment_id = null` (em MySQL isso viola o CHECK
`reports_scope_matches_type_check` e a importação inteira falhava) e saltava em
silêncio as pontuações, classificações e autoavaliações dessas inscrições
(issues #66 e #183).

**Referências que o plano já garantiu nunca viram `null` em silêncio.** Os
escritores resolvem a inscrição (e a turma e a avaliação intercalar dos
relatórios) com `resolveRequiredId()`: devolve `null` só se a linha não tem
referência; se tem e ela não resolve, lança
`UnresolvedRestoreReferenceException`, a transação reverte e a importação falha
de forma visível em vez de gravar um registo que perdeu o aluno.

**Participantes de uma estratégia** cuja inscrição não é restaurável (`invalid`,
`conflict`…) são deixados de fora no plano, e a linha `new` da estratégia leva
um `warning` («Restauro incompleto» na pré-visualização). A estratégia é
restaurada com os restantes participantes.

## Autoria

Todo campo de autoria (`assessed_by`, `confirmed_by`, `overridden_by`,
`created_by`, `reviewed_by`, `finalized_by`, …) é exportado como um **email**,
nunca um id. Na importação, a única correspondência segura é "o autor desta
linha é literalmente quem está a confirmar esta importação" — o email do
`$actor` comparado sem distinguir maiúsculas/minúsculas
(`App\Services\Import\Backup\Concerns\ResolvesBackupReferences::resolveAuthor()`).
**Nunca por nome** — dois utilizadores com o mesmo nome e emails diferentes
são, para este efeito, duas pessoas diferentes.

`results_analysis_notes.created_by`/`updated_by` seguem exatamente esta
mesma regra (`created_by_email`/`updated_by_email`) — as duas colunas já
eram nullable antes desta fatia, o que é o que torna possível deixá-las
vazias em vez de bloquear a linha quando o email não resolve.

### A autoria é metadado histórico, não condição de importação (0.101.4)

Até à 0.101.4 um email que não resolvia tornava a linha inteira `invalid`
quando a coluna de autor era `NOT NULL`. Isso tratava a autoria como uma
credencial que o registo tinha de apresentar para poder existir — e punia
exatamente os casos legítimos:

- o professor mudou de email ou de conta;
- a turma mudou de professor;
- a instituição transferiu a responsabilidade;
- os dados são restaurados noutra conta autorizada.

Hoje a regra é a seguinte, e vale para todos os campos de autoria:

| Situação | O que acontece |
|---|---|
| O email é o de quem confirma a importação | A autoria é preservada e ligada a essa conta |
| O email é outro (ou não existe) | **A linha é importada na mesma**, com o campo de autor vazio e um aviso não bloqueante no pré-visualizador |
| A linha é uma classificação `confirmed` cujo confirmador não resolve | É importada como **`proposed`** — os valores ficam intactos, a confirmação volta a ser uma decisão do professor (§3.3) |

As cinco colunas que eram `NOT NULL` — `interim_assessments.created_by`,
`evidence_records.created_by`, `interventions.created_by`,
`intervention_reviews.reviewed_by`, `reports.created_by` — passaram a aceitar
`null` (migração
`2026_09_22_000100_let_an_imported_record_keep_an_unresolved_author`). A
mesma correção estende-se, na v9, a `lessons.created_by`,
`lesson_plans.created_by` e `cancelled_lesson_occurrences.cancelled_by`
(migração
`2026_11_10_000500_let_imported_lessons_keep_an_unresolved_author`) —
`lesson_summaries.reviewed_by`, `lessons.attendance_recorded_by` e
`lesson_attendances.updated_by` já eram nullable e não mudam. Nenhum caminho
de criação da aplicação escreve `null` nessas colunas: um `null` ali
significa **exatamente uma coisa** — a autoria original não pôde ser
associada e o sistema recusou-se a adivinhar.

O que continua proibido, e é o outro lado da mesma correção:

- **nunca** atribuir a autoria à conta que importa quando isso não é facto;
- **nunca** inventar utilizadores nem criar contas automaticamente;
- **nunca** procurar o email noutras contas da organização de destino. Não é
  só o risco de acertar na pessoa errada: o email do autor é um valor dentro
  de um ficheiro carregado, e esta aplicação autentica por email — bastaria
  editar o JSON para escrever registos pedagógicos assinados por um colega
  que nunca os escreveu. Atribuir a si próprio não é falsificação (a conta já
  podia escrever os seus registos); atribuir a um colega é.

### A `CHECK` que a importação chegou a violar

`classifications_confirmed_has_author_check` (`status <> 'confirmed' OR
confirmed_by IS NOT NULL`) recusa uma classificação confirmada sem
confirmador. Uma classificação `confirmed` cujo email de confirmação não
resolvia chegava ao escritor como `confirmed` + `null` e derrubava a
**transação inteira** — todo o resto do ficheiro perdido por causa de um
email. Não era visível em testes: `addCheck()` só corre em MySQL e a suite
corre em SQLite. O estado efetivo passou a ser decidido no plano, antes de
qualquer comparação, para que uma reimportação continue idempotente (§11,
§44) em vez de classificar como conflito a linha que a própria importação
escreveu como `proposed`.

### Referência histórica

Nada copia o email do autor original para dentro da organização de destino.
A referência histórica segura já existe e já tem política de retenção:
`data_imports.canonical_snapshot` guarda o que o backup dizia — incluindo
todos os `*_by_email` — e `PruneDataImports` decide durante quanto tempo.
Duplicar o identificador de um colega para linhas de uma organização que não
tem relação com ele sobreviveria a essa política e alargaria quem o pode ler.

### Restauro próprio vs clonagem para outro professor

`GenerateDataExport::technicalBackup()` grava `exported_by` (nome/email de
quem exportou), mas esse campo é só proveniência do *ficheiro* — nunca é
usado para atribuir a autoria de uma linha a ninguém, incluindo ao próprio
exportador quando a conta que confirma é outra. Dentro da mesma organização
institucional várias contas escrevem registos, e "quem exportou" nunca é
garantia de "quem escreveu esta linha".

A diferença entre restaurar a própria conta e clonar para outro professor
deixou de ser "tudo ou nada" e passou a ser apenas **quanta proveniência
sobrevive**:

- **Restauro próprio** (mesmo login/email): todo o grafo pedagógico é
  restaurado *com* a autoria.
- **Clonagem para outra conta**: todo o grafo pedagógico é igualmente
  restaurado, *sem* autoria — e sem que nada fique atribuído a quem importou.

Isto não altera nada quanto a acessos. Registos pedagógicos, estratégias e
medidas são autorizados através da **turma**, não da autoria; e a única
política que olha para a autoria (`ReportPolicy::authored()`) compara
`(int) null` com um id real, ou seja, falha fechada. Ver
`tests/Feature/DataImports/ImportAuthorshipPortabilityTest.php`.

**A exceção é o Caderno da turma (v14).** Ali a autoria não é metadado: é
quem pode ler. Numa clonagem para outra conta os registos do caderno **não**
são restaurados — nem sem autor, nem atribuídos a quem importa. Ver
[Caderno da turma (schema v14)](#caderno-da-turma-schema-v14).

## Cópia completa (schema v62)

Um inventário de todas as tabelas de uma organização contra a exportação, confirmado com uma exportação de
ensaio com dados fictícios, encontrou domínios que o professor regista e que a cópia não levava, sem motivo
escrito. A v62 acrescenta-os. As regras são as do resto do ficheiro: **só inserção** (o que o destino já tem fica
como está: igual é `existing`, diferente é `conflict`), referências por `ulid`, autores por email, texto em
claro, e o âmbito de sempre — as inscrições e as turmas que o ficheiro já leva (as turmas que o exportador
leciona) e, para o que é pessoal, só o que é do próprio exportador.

| Coleção | Forma | Regras do restauro |
|---|---|---|
| `enrollment_characterisations` | `ulid`, `enrollment_ulid`, `summary`, `strengths`, `interests`, `needs`, `barriers`, `participation` (≤5000 cada; cifrados em repouso), `updated_by_email`, `last_updated_at`, `source_measures[]` (`ulid`, `support_measure_level`, `support_measure_code`, `original_code` — o código tal como estava escrito —, `legal_framework_code` — a redação pela qual esse código foi lido; opcional, `null` ou um dos códigos conhecidos (um desconhecido recusa a linha) —, `unresolved_annotations`, `confirmed_by_email`, `confirmed_at`) | Uma por inscrição. A inscrição tem de resolver (`new` ou `existing`); se a inscrição do destino já tem caracterização, `existing` (igual) ou `conflict` (diferente, fica a do destino). As medidas de origem só se escrevem com a caracterização; o lote de importação não viaja. Sem revisões. |
| `class_characterisations` | `ulid`, `class_ulid`, `summary`, `updated_by_email`, `last_updated_at` | Uma por turma, com as mesmas regras. |
| `domain_appreciation_decisions` | `ulid`, `enrollment_ulid`, `academic_period_ulid`, `scope` (`period`/`accumulated`), `domain_ulid`, `scale_level` (`{scale, code}`), `decided_by_email` | Uma por (inscrição, período, âmbito, domínio). Uma decisão de uma conta que o restauro não consegue associar **não é atribuída a quem restaura**: fica `invalid`, a pauta volta à proposta e a decisão volta ao professor (§3.3). Na escrita verifica-se, como em `DecideDomainAppreciation`, que o domínio é do perfil da turma e o nível da escala desse perfil. |
| `subject_participations` | `ulid`, `enrollment_ulid`, `state`, `reason`, `reason_detail` (≤64), `note` (≤255, cifrada), `effective_from`, `effective_until` | As janelas de uma inscrição nunca se sobrepõem: no ficheiro, a segunda é recusada; contra o destino, uma janela que se sobreponha a outra já registada é `conflict`. **Entra no cálculo** (`ClassCohort`): sem ela, um restauro voltava a contar o aluno nos resultados da disciplina. |
| `external_subject_results` | `ulid`, `enrollment_ulid`, `period` (`{version_ulid, academic_period_ulid}` ou `null` = ano completo), `origin` (≤64), `scale_level` ou `null`, `level_code` (≤16), `numeric_value` (texto decimal, 0–999,999), `recorded_on`, `note` (≤255, cifrada) | Um por inscrição e período (e um só para o ano completo). Nunca entra no motor de cálculo. |
| `calendar_events` | `ulid`, `author_email`, `type`, `title` (≤200), `starts_on`, `ends_on`, `starts_at`/`ends_at` (`H:i`), `description` (≤2000), `class_ulids` (só turmas que o ficheiro leva) | **Só para a mesma conta**. Um acontecimento com o mesmo tipo, título e datas desta conta é `existing`. As turmas que não vêm no restauro caem da ligação, com aviso. |
| `academic_calendar_exceptions` | `ulid`, `academic_year_ulid`, `type`, `title` (≤200), `starts_on`, `ends_on`, `note` (≤2000), `source` | A estrutura do ano, como os períodos: viajam as de todos os anos que o ficheiro leva. Só entram quando quem restaura é o **responsável** do destino, num ano que o restauro cria ou que ainda pode ser editado, e dentro das datas do ano. A mesma (ano, tipo, datas) é `existing`. Não mexem em nenhuma aula: só contam para as que se materializarem depois. |
| `lesson_sequences` | `ulid`, `author_email`, `subject_ulid`, `academic_year_ulid`, `grade_level` (≤16), `name` (≤160), `items[]` (`ulid`, `summary`, `private_notes`, `resources`, `homework`, ≤16000 cada; a ordem é a do ficheiro) | **Só para a mesma conta**. A disciplina e o ano têm de resolver (viajam no ficheiro). A mesma sequência (ano, disciplina, nome) desta conta é `existing`. |
| `student_distinctions` | `student_ulids` (o par) | A marca «são alunos diferentes» entre dois alunos que o ficheiro leva. Sem `ulid`: o par é a identidade. |
| `students[].birth_date` | `AAAA-MM-DD` ou `null` | Escrita só num aluno criado pelo restauro; um aluno que já existe não muda. Uma data impossível ou futura lê-se como «sem data». |
| `accompaniments[].student.birth_date`, `timetable_activities[].participants[].student.birth_date`, `timetable_activity_occurrences[].participants[].student.birth_date` | `AAAA-MM-DD` ou `null` | A data de nascimento de um aluno **sem turma** (só acompanhado ou só no apoio), com a mesma regra do nome: só viaja quando o nome viaja. Escrita só no aluno que o restauro cria. |
| `classes[].grade_level` | texto (≤16) ou `null` | O ano de escolaridade da turma («7.º»…). Escrito só na turma que o restauro cria; numa turma que já existe não entra na comparação. Ausente num ficheiro anterior ⇒ sem ano, como antes. |
| `interventions[].include_in_report` | booleano | «Destacar no relatório» de uma estratégia ou medida da turma (os relatórios só citam as destacadas). Ausente num ficheiro anterior ⇒ não destacada, como esse código a restaurava. |
| `interventions[]`: `intervention_type_label`, `purpose`, `frequency`, `tracking_indicator`, `origin` | texto (≤255, ≤200, ≤300) ou valor do vocabulário | O que o formulário da estratégia regista (as medidas ancoradas já os levavam). Um valor inválido ou ausente ⇒ sem valor; nunca recusa a linha. |
| `subjects[]` (âmbito) | a mesma forma | Numa conta **pessoal** viajam todas as disciplinas da conta, também as que ainda não têm turma, perfil nem sequência (antes perdiam-se). Numa instituição as disciplinas são da escola e só viajam as que a cópia usa. Restaurar numa **instituição** não cria as disciplinas sem uso (`unsupported`, com o motivo). |
| `classes[].subject_ulid`, `assessment_profiles[].subject_ulid`, `domains[].subject_ulid` | ulid ou `null` | A referência estável da disciplina: o nome não é único na conta (o formulário não o exige e o Ensino Superior cria de propósito uma disciplina com o nome de outra). Com ela, a linha resolve só pela referência. Sem ela (até à v61, e as turmas, perfis e domínios das cópias v62 escritas antes desta correção), pelo nome, como sempre: num nome repetido, nunca ao acaso: ver «Disciplinas com o mesmo nome numa cópia sem referência estável», abaixo. Uma disciplina conta como usada se uma linha a aponta pela referência ou se uma linha sem referência traz o seu nome. |
| `classes[].identity_tone` | cor do vocabulário ou `null` | A cor que o exportador deu à turma. Ausente ou desconhecida ⇒ escolhe-se uma, como antes. |
| `classes[].archived_at` | instante ISO 8601 ou `null` | Uma turma arquivada volta arquivada (antes voltava ativa). Uma data futura, anterior a 1970 ou inválida ⇒ não arquivada. Consequência: como a turma arquivada não aceita escrita (papel na turma, #565), uma **segunda** restauração que traga linhas novas para essa turma recusa-as — para as recuperar, reativa-se a turma antes de restaurar. |
| `instruments[]`: `internal_notes` (≤20000), `cancellation_reason` (≤255), `cancelled_at`, `status_before_cancellation`, `completed_at` | texto, instante ISO 8601 ou estado | As notas internas, a anulação e a data da correção concluída. Quem anulou e quem concluiu não viajam. Um elemento anulado de um ficheiro sem `status_before_cancellation` restaura-se com «em correção» como estado a que a reversão volta (antes ficava sem estado, e reverter a anulação falhava): nunca entra nas estatísticas oficiais sem o professor o rever. Datas anteriores a 1970 ou futuras ⇒ sem data. |

**Verificação da recuperação integral** (`tests/Feature/Backup/FullTeacherRecoveryTest.php`): o trabalho de um ano
de uma professora fictícia, restaurado numa conta e numa organização vazias, compara-se tabela a tabela e campo a
campo (regra em `tests/Concerns/ComparesOrganizationsTableByTable.php`) e pelos valores calculados. Encontrou e
corrigiu, ainda dentro da v62 (por publicar), as linhas da tabela a partir de `accompaniments[].student.birth_date`
(data de nascimento do aluno sem turma, disciplinas sem turma, ano de escolaridade e arquivo da turma, destaque e campos das estratégias,
notas e anulação dos elementos) e ainda: a marca de entrada tardia (`enrollments.is_late_entry`), que não viaja e passa a derivar-se da data no
restauro, pela regra da aplicação (inscrição posterior ao início do ano da turma); e a ligação de uma grelha do
Ensino Superior à linha do histórico que a sua confirmação escreveu (`higher_education_grid_students.transferred_event_id`),
que se perdia quando o restauro regenerava o ulid dessa linha (agora só se liga a um evento da mesma unidade e da
mesma inscrição). A marca de entrada tardia deriva-se também num ficheiro anterior: um ficheiro v60/v61 restaura
agora essa marca, que antes ficava sempre desligada. O que o ensaio viu não voltar tal como estava está declarado
no teste, com o motivo; o que o cenário não preenche (aulas e sumários, presenças, planos, lembretes, horário,
materiais, etiquetas do diário, seguimentos de registos, âncoras de leitura, exceções de adaptação, correções do
superior) tem os seus próprios testes de ida e volta, mas não foi comparado campo a campo neste ensaio.

**Disciplinas com o mesmo nome numa cópia sem referência estável** (`SubjectAmbiguity`). Numa cópia em que as
turmas, os perfis ou os domínios apontam a disciplina só pelo nome (v60, v61 e as v62 escritas antes de
`subject_ulid`), o restauro nunca escolhe «a primeira» nem «a última»:

- **Deteção, antes do restauro.** Um nome é ambíguo quando o ficheiro o dá a duas ou mais disciplinas (ou a
  nenhuma, tendo a conta duas ou mais com esse nome). Com uma só disciplina desse nome no ficheiro, não há nada a
  decidir e nada muda (decisão assumida: uma homónima diferente na conta não faz perguntar).
- **Candidatas.** As disciplinas do ficheiro com esse nome que o restauro consegue usar (novas, ou que já existem na
  conta — também as que lá existem com outros dados, que passam a ser a da conta) e as da conta com o mesmo nome que
  nenhuma delas já é, do mesmo regime (escola ou Ensino Superior). Uma disciplina do ficheiro que não se consegue
  usar (em conflito sem correspondência) nunca se oferece. As turmas da conta que se mostram para ajudar a decidir
  são todas numa conta pessoal ou para o responsável; para os outros membros, só as suas.
- **Conjuntos.** Um perfil, os domínios do perfil e o domínio-pai de um domínio têm forçosamente a mesma disciplina
  e resolvem-se juntos. Uma turma é um conjunto sozinha: a aplicação deixa uma turma usar um perfil de outra
  disciplina, por isso a turma e o perfil nunca se juntam por dedução.
- **Regras automáticas, só as provadamente inequívocas.** (1) Se elementos do conjunto já existem na conta
  (o mesmo ulid) e apontam todos para a mesma disciplina, e ela é exatamente uma das candidatas, o conjunto é dela.
  (2) Por exclusão, só com o ficheiro completo (nenhuma turma, perfil, domínio, sequência ou disciplina recusada na
  validação): estas cópias só levavam disciplinas usadas; se sobra um só conjunto por resolver e uma só disciplina
  do ficheiro com esse nome que nenhuma sequência aponta e nenhum conjunto resolvido usa — e o restauro a consegue
  usar —, é dela. O código da disciplina nas linhas e a regra «só uma das homónimas tem turmas» seriam seguros, mas
  estas cópias não têm essa informação: não se inventam.
- **O professor, só quando é indispensável.** A pré-visualização mostra «Disciplinas com o mesmo nome» e uma janela
  com cada conjunto por resolver (turmas com o ano, o número de alunos e o perfil que usam; perfis com o ano, as
  turmas que os usam e os domínios) e as candidatas (com o código e, se já existem na conta, as suas turmas).
  Escolhe uma disciplina ou «não restaurar estes elementos» (os alunos de uma turma que não se restaura continuam a
  ser restaurados, sem essa turma — está dito na janela). A escolha fica no instantâneo da importação
  (`subject_choices`, validada contra a análise atual, gravada sob bloqueio e só numa importação ainda por
  confirmar) e entra na impressão digital do plano: se o destino ou a escolha mudarem depois da pré-visualização, a
  confirmação é recusada; e, havendo homónimas, a confirmação exige essa impressão digital.
- **Junções impossíveis.** Dois conjuntos levados para a mesma disciplina com elementos que lá teriam a mesma
  identidade (o mesmo código de domínio, o mesmo perfil no mesmo ano, a mesma turma no mesmo ano) voltam a ficar por
  decidir, com o motivo — a base de dados recusá-los-ia a meio do restauro.
- **Nunca ao acaso, e nada a meio.** Enquanto houver um conjunto por decidir, o restauro inteiro fica bloqueado
  (`subject_pending`; o executor recusa antes de escrever). Um conjunto «não restaurar» fica recusado com o motivo;
  o resto restaura-se. Uma disciplina homónima do ficheiro que, depois das escolhas, nenhuma linha usa não é criada.
  Cancelar a importação não deixa nada gravado.
- **Sem passo a mais** para quem não tem disciplinas homónimas, e uma cópia com `subject_ulid` nunca pergunta. Um
  grupo resolvido só pelas regras automáticas aparece numa linha informativa, sem pedir nada.

**O papel na turma conta também para o que já existe.** Uma inscrição ou uma turma que já existe no destino só
recebe estas linhas se quem restaura puder escrever nela: a mesma recusa das turmas do ficheiro (arquivada, só
observada, ou — numa instituição, responsável incluído — não lecionada) aplicada à turma real do
destino. As marcas «são alunos diferentes» cabem ao responsável da organização, como a fusão de alunos: só entram quando
quem restaura é o responsável do destino. Numa inscrição que já existe aplicam-se também, no plano, as regras de
coerência da aplicação (domínio e nível do perfil da turma; período e nível de um resultado externo do perfil da
turma; início de um período sem frequência dentro do ano letivo); na escrita voltam a verificar-se para tudo.

**O restauro não dá mais do que as permissões de quem o faz.** Numa instituição, quem não é o responsável não cria
anos letivos, períodos, disciplinas, escalas, domínios nem perfis de avaliação (o que já existe serve de
referência); um elemento de avaliação com cotação num domínio por criar não entra; e um aluno novo só é criado
quando a sua inscrição numa turma também entra.

As sequências de aulas são uma ferramenta escolar: não entram num ano do Ensino Superior. As exceções do
calendário entram em qualquer ano (a aplicação também as aceita num ano do superior).

As linhas do plano não levam o texto: o escritor lê-o do instantâneo canónico pelo ulid. O resumo do restauro
conta cada coleção (`*_created`), `student_context_not_restored` e `personal_planning_not_restored` (linhas
planeadas como novas que, na escrita, já existiam ou deixaram de ser coerentes). Na caracterização, nas decisões, nos
períodos sem frequência, nos resultados externos, nos acontecimentos e nas sequências, uma linha igual à do
destino é `existing` e uma com outros dados (texto, datas, horas, nível, passos) é `conflict`, e fica a do
destino; as medidas de origem da caracterização e as turmas ligadas a um acontecimento não entram na comparação.
Uma exceção do calendário com o mesmo tipo e as mesmas datas de uma que o ano já tem é `existing`, seja qual for o
título. Os registos
restaurados não escrevem um evento de auditoria por linha (fica o evento do restauro, com as contagens).

**Integridade.** O ZIP tem uma soma de verificação por entrada, e o restauro verifica-a nas entradas que lê
(`backup-lapis.json` e os blocos das pautas): um ficheiro cortado, ou com bytes trocados nessas entradas depois da
exportação, é recusado com «O backup está danificado.» (antes desta versão, uma entrada com a soma
errada levantava um aviso do PHP que a aplicação transformava numa página de erro; agora é o mesmo «danificado»). Não há assinatura
do ficheiro: uma alteração feita à mão que mantenha o JSON válido passa pela validação linha a linha (lista
branca, tipos, limites, referências, âmbito), mas não é detetada como alteração.

## Fotografias e logótipo (entradas próprias, sem mudança de esquema)

Por escolha expressa ao exportar («Incluir as fotografias dos alunos e o logótipo da escola»,
desligada por omissão, com o aviso de que as fotografias de menores passam a circular no
ficheiro). Estão em `App\Support\Backup\BackupImages`, fora do `backup-lapis.json`:

| Entrada | O que é |
|---|---|
| `imagens/indice.json` | que fotografia é de que aluno (`student_ulid`), e o logótipo, cada um com o SHA-256 dos bytes |
| `imagens/alunos/<ulid>.jpg\|png\|webp` | uma por aluno que a cópia leva, tal como foi carregada |
| `imagens/logotipo.jpg\|png\|webp` | o logótipo, só na cópia do responsável da organização |

- **Limites:** as imagens contam à parte dos 50 MB do resto do ficheiro — 5 MB por fotografia
  e 2 MB o logótipo (os limites dos carregamentos), 300 MB e 1500 fotografias no total. O
  carregamento do restauro aceita até 20 MB mais esse total. A exportação nunca escreve o que o
  restauro recusaria: o que não couber fica de fora e o README diz quantas.
- **Leitura:** no carregamento, cada imagem só é lida se o índice a nomear, com um nome do
  padrão fechado, dentro do limite (verificado antes de ler), com o SHA-256 certo e se os bytes
  forem mesmo JPEG, PNG ou WebP; o logótipo também com 32 a 4000 píxeis de lado. As imagens
  aceites ficam numa pasta privada junto ao carregamento, apagada com ele (confirmação,
  cancelamento, falha ou expiração).
- **Restauro:** só acrescenta — uma fotografia num aluno que ficou sem ela, por quem pode gerir
  a lista de uma turma onde o aluno está; o logótipo numa escola sem logótipo, só pelo
  responsável. Se o restauro falhar, os ficheiros escritos são apagados.
- **Com a cópia protegida,** as imagens vão dentro de `copia-lapispro.zip`, cifradas como o resto.
- **Compatibilidade:** uma versão anterior da aplicação ignora as imagens se a cópia couber nos seus limites (500 entradas, 20 MB por entrada, 50 MB no total) e recusa a cópia se não couber; uma cópia sem imagens não muda. Numa reposição de código para uma versão anterior, as cópias que não couberem nesses limites só voltam a restaurar-se com esta.

## Cópia protegida com palavra-passe (invólucro, sem mudança de esquema)

A cifra é um **invólucro** à volta da cópia normal: o `backup-lapis.json` e o resto do ZIP
não mudam, e o esquema também não. Está em `App\Support\Backup\EncryptedBackup`.

**Formato aberto, que se abre sem o Lapispro.** ZIP com AES-256 (WinZip AE-2), que o
7-Zip, o PeaZip, o WinZip, o Keka e o `7z` de Linux abrem. O ficheiro descarregado é um
ZIP **sem cifra** com três entradas:

| Entrada | O que é |
|---|---|
| `LEIA-ME.txt` | como abrir, sem dados pessoais |
| `copia-cifrada.zip` | ZIP com AES-256 cuja palavra-passe é a **chave de recuperação**; uma só entrada, `copia-lapispro.zip`, que é a cópia normal inteira (folha de cálculo, JSON, PDF, README), para que nem os nomes dos ficheiros de dentro fiquem à vista |
| `abrir-com-palavra-passe.zip` | ZIP com AES-256 cuja palavra-passe é a do **professor**; leva `chave-de-recuperacao.txt` |

- **Duas portas, uma cifra dos dados.** Com a chave de recuperação abre-se
  `copia-cifrada.zip`; com a palavra-passe abre-se `abrir-com-palavra-passe.zip`, lê-se a
  chave e abre-se `copia-cifrada.zip` com ela.
- **Chave de recuperação:** 40 símbolos base32 de Crockford em oito grupos de cinco — 38 ao
  acaso (190 bits) e 2 de controlo (uma chave mal escrita é recusada em 1023 de cada 1024 casos) —, gerada no momento ou
  trazida de uma cópia anterior, mostrada uma vez e nunca guardada. Sendo a palavra-passe dos
  dados, a derivação fraca do formato (PBKDF2-SHA1, 1000 iterações) não a enfraquece.
  Reutilizada em várias cópias, a palavra-passe mais fraca dessas cópias abre-as todas.
- **Palavra-passe do professor:** 12 a 99 caracteres ASCII imprimíveis, com pelo menos cinco
  diferentes. Sem acentos nem «ç» e até 99 porque o 7-Zip para Windows lê a palavra-passe na
  página de códigos do sistema e corta-a aos 99; com outra regra a cópia deixaria de abrir
  fora do Lapispro. Os espaços nas pontas contam (não passam pelo `TrimStrings`). A porta que
  abre é tão forte como ela.
- **Integridade e forma:** o AE-2 autentica cada entrada (HMAC-SHA1); o ZIP exterior tem CRC.
  Só se aceita a forma exata que a aplicação escreve: três entradas exteriores sem cifra, os dois
  ZIP guardados sem compressão e não maiores do que o pacote (nada se expande antes de o segredo
  ser verificado) e, dentro de cada um, uma só entrada com AES-256 (nunca em claro nem com a
  cifra antiga do ZIP; a da chave com 1 KB no máximo). O resto é «danificado».
- **Nunca em claro por engano:** a cópia é selada antes de a exportação ficar pronta; uma falha
  deixa a exportação falhada e nada no disco.
- **Nada se guarda:** a palavra-passe e a chave passam pela memória do servidor ao cifrar e
  ao restaurar; não vão para a base de dados, para os registos nem para a sessão
  (`dontFlash`). O ZIP em claro é apagado logo a seguir a ser cifrado; no restauro, a cópia
  aberta é um ficheiro temporário apagado no fim da leitura.
- **Compatibilidade:** uma cópia sem proteção, de qualquer versão, restaura como antes. A
  cópia protegida é reconhecida pelas entradas, não pelo nome.

## O que nunca é importado

Além do que já está documentado em [docs/data-import.md](data-import.md#o-que-nunca-é-importado):
membros, convites, contas de utilizador, segredos, configuração de
plataforma — esta fatia também nunca escreve:

- Resultados calculados de qualquer tipo (médias, evoluções, estatísticas) —
  ver o princípio no topo deste documento
- `Classification.calculation_snapshot_id` — sempre `null` numa linha
  restaurada
- Chamadas a IA — não existem em nenhum ponto deste pipeline
- Os registos de migração de perfil (`class_profile_migrations`) e de reassociação
  dos elementos aos domínios (`class_domain_reassociations`, 0.258.0): auditoria da
  turma na organização, não dado pedagógico do professor. Não são exportados nem
  importados, e não mudaram a versão do esquema; as alocações dos elementos
  (`item_domain_allocations`) viajam já no estado em que ficaram.
- Os códigos dos cartões de autoavaliação (`self_assessment_accesses`, 0.285.0): são
  credenciais, não dados pedagógicos. Não são exportados nem importados, e não mudaram
  a versão do esquema; depois de um restauro geram-se cartões novos.
- `ReportSection`, `ReportTemplate`, `ReportLibraryEntry` (exceto os descritores, v61, e as aprendizagens, v63, do próprio exportador)
- As fontes curriculares (`curriculum_sources`, v63): dados de referência do sistema, sem organização, iguais em
  qualquer instalação; uma entrada pessoal nunca aponta para uma.
- As partilhas de elementos de avaliação entre colegas (`material_shares`,
  [domain-model.md §10.27](domain-model.md)): são relações entre membros de uma
  organização, como os convites. Não são exportadas nem importadas, e não mudaram a
  versão do esquema; a cópia que um colega fez é um elemento como os outros.
- As partilhas de materiais com outros utilizadores do Lapispro (`cross_account_shares`) e a origem das cópias
  (`instrument_origins`), [partilha-de-materiais-entre-contas.md](partilha-de-materiais-entre-contas.md): o
  envelope vive fora de qualquer organização e a origem é só um ponteiro. Não são exportadas nem importadas, e não
  mudaram a versão do esquema; a cópia que a pessoa fez é um elemento como os outros e viaja como tal.
- O registo das aceitações das condições de utilização (`legal_acceptances`, `legal_acceptance_texts`,
  [legal.md, «Aceitação transversal»](legal.md#aceitação-transversal-e-declaração-de-responsabilidade-do-utilizador)):
  é a prova do contrato de uma conta, não dado pedagógico. Não é exportado nem importado, e não mudou a versão do
  esquema — restaurá-lo noutra conta afirmaria uma aceitação que essa conta não fez. A pessoa consulta-o, com o texto
  exato, em Configurações › Perfil › «Condições aceites».
- O histórico de alterações da caracterização (`characterisation_revisions`) e os lotes de importação da
  caracterização (`characterisation_import_batches`): história e operação, não o estado. A caracterização viaja (v62)
  no estado em que está, com a data e o autor da última alteração; o restauro não escreve revisões.
- As substituições e passagens de testemunho entre professores (`class_substitutions`) e as passagens de apoio por
  agendar (`support_handovers`): registo da organização sobre quem acompanha quem, como `class_teaching_periods`.
- O rasto das fusões de alunos (`student_merges`): auditoria de uma operação feita na conta, com a identidade
  descartada; o aluno que ficou viaja como qualquer outro, já com o que a fusão lhe juntou.
- O histórico das importações de grelhas de correção (`correction_imports`) e das próprias exportações e
  restauros (`data_exports`, `data_imports`): operação, com ficheiros temporários; as pontuações que a importação
  escreveu viajam em `student_item_scores`.
- `enrollment_instrument_applicability`: a aplicação não tem hoje nenhum ponto que escreva nesta tabela (a regra da
  inscrição tardia é derivada das datas, §11.4); não há nada a levar.
- A configuração pessoal da Sala de Aula (`classroom_settings`, `classroom_items`): preferências do ecrã, ficam
  fora das cópias da organização (já o dizia o *docblock* da migração).
- O cabeçalho da escola (`organization_identities`, os textos). As fotografias dos alunos e o logótipo viajam só
  por escolha expressa ao exportar (ver «Fotografias e logótipo»).
- O número de aluno fora do Ensino Superior (`students[].school_number`, v56): decisão anterior, mantida.
- As aceitações e os pedidos das áreas experimentais viajam só como CSV de consulta
  (`configuracao/areas-experimentais.csv`) e não se restauram.
- Comercial e operação: subscrições, pagamentos, faturação, *vouchers*, concessões, `organization_module_overrides`,
  lembretes do período experimental, lugares de fundador, suporte, auditoria (vai em CSV de consulta para o
  responsável), utilização e IA.
- O histórico da responsabilidade pelas turmas (`class_teaching_periods`,
  [domain-model.md §2.2](domain-model.md)) — é registo da organização, não dado
  pedagógico do professor: não é exportado nem importado, e não mudou a versão
  do esquema. A turma que o restauro associa ao professor começa um período
  novo, com a razão `restored`, a contar do restauro

## Observações dos Resultados (schema v13)

As observações do professor no separador Resultados de um elemento de
avaliação (`App\Models\ResultsAnalysisNote`) são exportadas e restauradas
desde a v13.

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | identidade da observação |
| `context_kind` | string | só `'instrument'` hoje; qualquer outro valor invalida a linha |
| `instrument_ulid` | ULID | obrigatório; o elemento de avaliação tem de ser restaurável NESTE MESMO backup — nunca uma referência a um instrumento de outra organização, nem a um instrumento fora do backup |
| `body` | texto | até 20 000 carateres (`ResultsAnalysisNote::BODY_MAX_LENGTH`, a mesma constante que o controlador usa); vazio ⇒ nunca exportada (minimização de dados) |
| `created_at` / `updated_at` | ISO 8601 ou `null` | preservadas tal como estavam; ausentes/`null` são aceites, presentes mas malformadas invalidam a linha |
| `created_by_email` / `updated_by_email` | email ou `null` | mesma regra de autoria de todo o resto do backup (ver secção Autoria) |

**Nunca transportado**: `id`, `organization_id`, `instrument_id` numérico,
`lock_version`. `lock_version` é o contador de bloqueio otimista **desta
instalação** — uma observação criada pela importação nasce sempre com
`lock_version = 1`, nunca o contador da instalação de origem.

**Chave e conflito**: o índice único `(instrument_id, context_kind)` do
destino é respeitado sempre, não só quando o ulid já existe noutro sítio —
uma observação restaurada nunca REASSOCIA a outro elemento de avaliação
(um ulid que já existe no destino associado a outro instrumento é
`conflict`, nunca repontado), e um texto que diverge do que já existe no
destino (por ulid OU por `(instrument_id, context_kind)`) é sempre
`conflict`, nunca sobrescrito.

**Âmbito da exportação**: só as observações dos elementos de avaliação que a
própria exportação já inclui — as turmas de que o utilizador é professor
(`class_teachers`), dentro da organização atual. Uma observação de um colega
noutra turma da mesma organização, ou de outra organização, nunca sai.
Também aparecem no `Exportacao-Lapispro.xlsx`, na folha «Observações dos
Resultados» (ano letivo, turma, elemento, data do elemento, texto, última
alteração) e numa linha do «Resumo». Nenhuma média, estatística ou
indicador acompanha o texto — esses recalculam-se sempre ao abrir o
separador Resultados.

**Validação**, além dos campos acima:

- o texto também não pode passar de 65 535 **bytes** (a coluna é `TEXT`):
  20 000 carateres de 4 bytes (emoji) não cabem, e um `INSERT` falhado
  derrubaria a transação inteira do restauro. Os dois limites vivem num só
  sítio, `ResultsAnalysisNote::bodyLimitViolation()`, que o formulário
  (regra `ResultsAnalysisNoteBody`) e este validador usam;
- cada recusa leva um motivo próprio (identificação ou contexto, texto em
  falta, texto acima dos limites, data inválida, duplicado), mostrado na
  pré-visualização sem o texto da observação;
- as datas têm de ser ISO 8601 e são normalizadas para o fuso da aplicação;
- duas linhas com o mesmo `ulid`, ou para o mesmo `(instrument_ulid,
  context_kind)`, no mesmo ficheiro: fica a primeira, as seguintes são
  recusadas.

**Instrumento em conflito**: se o elemento de avaliação mudou no destino
desde a exportação (p. ex. foi concluído ou renomeado), o instrumento é
`conflict`. Uma observação que já existe no destino, com o mesmo ulid e o
mesmo texto, ligada a esse instrumento, é `existing`. Uma observação que
ainda não existe nunca é criada sobre um instrumento em conflito: é
`invalid`, como os grupos e os itens desse instrumento.

**Limitações que ficam**:

- As recusas de domínios que a pré-visualização trata como linhas filhas
  sem identidade própria (`student_item_scores`, `item_domain_allocations`,
  …) continuam fora de «Pontos a rever», como sempre estiveram
  (`BuildImportPlan::$noIssueDomains`). As observações não estão nesse
  grupo: cada recusa aparece.
- Enquanto a importação não for podada, o texto das observações fica em
  `data_imports.canonical_snapshot`, como o de qualquer outra coleção de
  texto livre. A retenção é a de `PruneDataImports`.
- Só existe o contexto `instrument`. Contextos futuros (intercalar, período,
  semestre) exigem uma nova versão do esquema, porque não têm instrumento
  a que se ligar.

## Limites de texto alargados sem mudança de esquema

Na Fase 1 das grelhas (0.33x), o comentário sobre um aluno (`instrument_student_comments.body`)
e o comentário sobre uma questão (`instrument_items.criterion_note`) passaram de **2000 para
10 000 carateres**, **sem migração e sem subir a versão de esquema**: o limite só subiu, por isso
qualquer backup anterior (com textos até 2000) continua válido e restaura igual.

- `body` é cifrado; a importação recusa a linha (`invalid`) se o texto cifrado não couber na
  coluna `TEXT` — a mesma guarda do formulário (`InstrumentStudentComment::bodyLimitViolation`).
- `criterion_note` é texto em claro; acima de `InstrumentItem::NOTE_MAX_LENGTH` é lido como «sem
  nota», como sempre (metadado: a questão restaura-se sem ele).

**Atenção — restaurar um backup NOVO numa instalação ANTERIOR.** Como o esquema não mudou, o
código anterior não recusa o ficheiro por versão: um `criterion_note` com mais de 2000 carateres é
**descartado em silêncio** (fica `null`), e um `body` com mais de 2000 carateres é **recusado como
linha `invalid`** (o comentário não é restaurado; o resto do ficheiro sim). O cenário é raro — a
reposição de uma versão anterior da aplicação faz-se a partir da base de dados, não do backup —,
mas fica registado para o responsável.

## Comentários sobre alunos (schema v23)

O comentário privado do professor sobre **um aluno num elemento de avaliação**
(`App\Models\InstrumentStudentComment`) é exportado e restaurado desde a v23.

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | identidade do comentário |
| `instrument_ulid` | ULID | obrigatório; o elemento tem de ser restaurável NESTE MESMO backup |
| `enrollment_ulid` | ULID | obrigatório; a **inscrição** (aluno × turma), nunca o aluno — tem de ser restaurável neste mesmo backup |
| `body` | texto | até 10 000 carateres (`InstrumentStudentComment::BODY_MAX_LENGTH`; 2000 até à 0.33x) e que, cifrado, caiba na coluna `TEXT` (65 535 bytes; com carateres de 4 bytes o máximo real ronda os 9 187); vazio ⇒ recusado |
| `created_at` / `updated_at` | ISO 8601 ou `null` | como em `results_analysis_notes` |
| `created_by_email` / `updated_by_email` | email ou `null` | mesma regra de autoria do resto do backup |

**Nunca transportado**: `id`, `organization_id`, os ids numéricos e
`lock_version` (o contador de bloqueio otimista desta instalação; um comentário
criado pela importação nasce com `lock_version = 1`).

**Chave e conflito**: o índice único `(instrument_id, enrollment_id)` do destino
é sempre respeitado. Um comentário que já existe no destino (por ulid OU pelo
par elemento/inscrição) com o mesmo texto é `existing`; com texto diferente é
`conflict` e nunca é sobrescrito; um ulid que já existe ligado a outro elemento
ou a outro aluno é `conflict`, nunca repontado. Um comentário cujo elemento ou
inscrição não é restaurável é `invalid`. Duas linhas com o mesmo `ulid`, ou para
o mesmo par, no mesmo ficheiro: fica a primeira.

**Apagar**: a tabela é `RESTRICT` para o elemento e para a inscrição (como
`enrollment_instrument_applicability`) e está em `EnrollmentHistory`: é texto
escrito sobre uma criança e bloqueia a remoção do aluno da turma, em vez de
desaparecer em silêncio.

**Âmbito**: só os comentários dos elementos das turmas que a exportação já
inclui. Aparecem também no `Exportacao-Lapispro.xlsx`, na folha «Comentários
sobre alunos». Nunca saem na importação de uma grelha para outra turma
(`importableInstrumentsFor` não os lê) e só saem no PDF da grelha se o professor
marcar «Incluir comentários».

**Limitações**: tal como as observações, o texto fica em
`data_imports.canonical_snapshot` até a importação ser podada, e cada recusa
leva um motivo fixo, sem repetir o texto.

## Lembretes pessoais das aulas (schema v24)

O lembrete pessoal de UM professor numa aula (`App\Models\LessonReminder`,
issue #76) é exportado e restaurado desde a v24. Substitui a antiga coluna
`lesson_summaries.private_notes`, que era partilhada por todos os professores da
turma e fica vazia e obsoleta.

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | identidade do lembrete |
| `lesson_ulid` | ULID | obrigatório; a aula tem de ser restaurável NESTE MESMO backup |
| `body` | texto | não vazio; até 16 000 carateres e 65 535 bytes |
| `owner_email` | email ou `null` | o do exportador; informativo — nunca escolhe outra conta |
| `created_at` / `updated_at` | ISO 8601 ou `null` | como em `results_analysis_notes` |

**Âmbito**: só os lembretes de quem exporta, nas aulas que a exportação já
inclui. Nunca os de outro professor, nem os legados sem titular. Não aparecem em
nenhuma folha legível. **Titular no restauro**: sempre a conta que importa
(o ficheiro é a exportação pessoal dela); um email do ficheiro nunca
seleciona outra conta, para que um JSON editado não escreva texto privado em nome
de um colega. Nunca há `user_id` NULL num restauro.

**Conflito**: já existe um lembrete DESSA conta nessa aula com o mesmo texto ⇒
`existing`; com texto diferente ⇒ `conflict` (nunca substitui). Um ulid que o
destino já tem para outra aula ou outra conta ⇒ `conflict` (motivo fixo, sem o
texto). Um lembrete cuja aula não é restaurável é `invalid`. Duas linhas com o
mesmo `ulid`, ou para a mesma aula, no mesmo ficheiro: fica a primeira.

**Backups ≤v23**: o `private_notes` de um sumário que é restaurado como `new` e
não está vazio passa a lembrete da conta que importa nessa aula (ulid novo), com
as mesmas regras de `existing`/`conflict`. Se o mesmo ficheiro trouxer também um
lembrete v24 para essa aula, esse prevalece. A coluna obsoleta nunca é escrita.
Um sumário com `content` vazio e SEM nota continua a ser recusado pelo validador.

**Só a nota (≤v23)**: até à 0.203.0, gravar só a nota privada criava um sumário
de `content` vazio, por isso esses ficheiros existem. Num backup `schema_version ≤ 23`
uma linha de `lesson_summaries` com `content` vazio ou ausente e `private_notes`
não vazia (depois de `trim`) é aceite e sai canónica com `content => ''` e
`notes_only => true`. Essa linha NUNCA é um sumário: não entra em
`rows['lesson_summaries']`, não conta como nova/existente/inválida e nunca cria
um sumário vazio. O plano das aulas entrega o texto à lista `legacy_notes`, e o
plano dos lembretes trata-o como qualquer nota legada (titular = quem importa,
ulid novo, um lembrete v24 da mesma aula ganha, a aula tem de ser `new` ou
`existing` de uma turma que a conta leciona, mesmo texto ⇒ `existing`, texto
diferente ⇒ `conflict`) — sem depender de haver um sumário `new`. Num backup v24
o sumário de `content` vazio continua recusado.

## Acompanhamentos (schema v33)

O acompanhamento de UM profissional a UM aluno (`App\Models\Accompaniment`, E13,
incremento C; ver `docs/domain-model.md` §10.11) é exportado e restaurado desde a v33.

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | identidade do acompanhamento |
| `professional_email` | email | o do exportador; o restauro só aceita a linha se for o da conta que importa |
| `student.ulid` | ULID | o aluno |
| `student.pseudonym_code` | texto, até 32 | obrigatório |
| `student.display_name` | texto até 120, ou `null` | a identificação escolhida (nome ou iniciais); `null` para um aluno só com pseudónimo **e** para um acompanhamento terminado de um aluno a que o exportador já não chega |
| `responsibility` | código | `AccompanimentResponsibility` (`direct_support`, `co_teaching`, `tutoring`, `class_direction`, `plan_coordination`, `consultation`). Desde a **v45** é a responsabilidade **principal** (a primeira da lista), mantida para compatibilidade de leitura |
| `responsibilities` | lista de códigos | **v45.** Todas as responsabilidades do acompanhamento, pela ordem do vocabulário: não vazia, sem repetidas, só códigos conhecidos, e contém `responsibility`. Ausente num backup v≤44 ⇒ lista de uma (`[responsibility]`). Uma lista malformada recusa a linha, com a frase fixa de sempre |
| `starts_on`, `ends_on` | datas **que existem**; `ends_on` pode ser `null` | `ends_on ≥ starts_on`; uma data malformada não é «aberta»: recusa a linha |
| `ended_at` | ISO 8601 ou `null` | preenchido num acompanhamento terminado |
| `purpose`, `shared_note` | texto (até 1000 / 2000) ou `null` | o texto escrito pelo exportador, em claro no ficheiro, como o nome do aluno; **cifrados** na base de dados de destino |

**Âmbito**: só os acompanhamentos de quem exporta (`user_id` = exportador), em qualquer
estado; nunca os de um colega nem os que o responsável de uma instituição atribuiu a
outra pessoa. Não leva `id`, `user_id`, `student_id`, `assigned_by` nem `ended_by`. Não há
folha legível no Excel.

**Alunos sem turma**: o aluno que o exportador só alcança pelo acompanhamento não está
em `students` nem em `enrollments` (não tem turma); viaja no bloco `student` da linha.
No restauro resolve-se, por esta ordem, (1) pelo aluno do ficheiro que o plano
restaura (`new` ou `existing`), (2) por um aluno do destino com o mesmo ulid — ou, se o
ulid pertence a outra organização, com o mesmo pseudónimo (idempotência, como em
`classifyStudents()`) —, (3) criando-o **sem inscrição**, com a identificação do bloco
(ou nenhuma). Um pseudónimo já ocupado por outro aluno gera um novo.

**Titular no restauro**: sempre a conta que importa, que é também `assigned_by`; um
`professional_email` de outra conta torna a linha `invalid` (decidido **antes** de olhar
ao destino). **Instituição**: numa organização institucional todas as linhas são
`unsupported` («Numa instituição os acompanhamentos são atribuídos pelo responsável da
organização: os do ficheiro não se restauram»), nenhum aluno é criado e nada é escrito.

**Conflito**: o mesmo ulid no destino para a mesma conta com as mesmas responsabilidades e
início ⇒ `existing`; com dados diferentes ⇒ `conflict` (nunca substitui); de outra conta
⇒ `invalid`, com frase neutra. Com ulids novos, o mesmo profissional + aluno +
responsabilidades + início reconhece-se como `existing`: **reimportar não duplica**.

**Responsabilidades (v45)**: compara-se a **lista inteira** (a de um backup v≤44 é a lista de
uma). O escritor grava a lista em `accompaniment_responsibilities` e a principal na coluna
antiga; numa linha `existing` não toca em nada, por isso repetir o restauro nunca acrescenta
nem repete responsabilidades. Um acompanhamento a que se acrescentou uma responsabilidade
**depois** de feita a cópia e que se restaura por cima dela, com o mesmo ulid, é `conflict`,
como já era quando a responsabilidade única tinha mudado.

**A pré-visualização nunca vê o texto**: as linhas do plano não levam `purpose`,
`shared_note` nem nomes; o escritor lê-os do instantâneo canónico pelo ulid. As razões de
recusa são frases fixas. O limite de alunos do plano não se verifica no restauro,
de propósito e como nas inscrições: `ExecuteDataImport::writeStudents()` e `::writeEnrollments()` (`app/Actions/DataImports/ExecuteDataImport.php`) não consultam `Limits` — nenhum escritor do restauro o faz —, por isso um restauro pode ultrapassar o limite, que depois só bloqueia novas inscrições e novos acompanhamentos.

## Medidas do acompanhamento (schema v35)

As medidas ancoradas no aluno num acompanhamento (`Intervention` com
`accompaniment_id`, sem turma; `docs/domain-model.md` §10.14) viajam **dentro** da
linha do seu acompanhamento, em `accompaniments[].measures[]`. Só saem as ancoradas
nos acompanhamentos do exportador (uma medida continuada por outro profissional
viaja na exportação dele). Nunca entram em `interventions`, que continua a ser só
das turmas.

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | identidade da medida |
| `intervention_type`, `intervention_type_label`, `purpose` | código / texto / código ou `null` | como em `interventions` |
| `motive_code`, `motive_label`, `strategy_code`, `strategy_label`, `objective`, `frequency`, `tracking_indicator`, `description`, `title` | texto (limites dos formulários) | `title` obrigatório |
| `application_context` (até 200), `class_guidance` (até 300) | texto ou `null` | em claro no ficheiro; **cifrados** no destino |
| `status`, `started_on`, `expected_end_on`, `review_on`, `concluded_on` | código / datas **que existem** | uma data malformada recusa a medida |
| `support_measure_level`, `support_measure_code`, `evaluation_adaptation_code`, `legal_mapping_source`, `legal_framework_code`, `support_measures[]` | como em `interventions` | copiados **tal como estão**, nunca recalculados; um código desconhecido recusa a medida |
| `subject_ulids[]` | ULIDs | resolvidos no destino; uma disciplina que o destino não tem não se restaura |
| `created_by_email` | email | informativo: no restauro a autoria é a conta que restaura |
| `reviews[]` | `ulid`, `reviewed_on`, `effectiveness`, `implementation`, `adequacy`, `decision`, `notes` | uma revisão malformada fica de fora, com frase fixa |

Não leva `id`, `student_id`, `accompaniment_id`, `class_id` nem os responsáveis
nomeados (estado do destino).

**Restauro** (`BuildAccompanimentsPlan`, domínio `accompaniment_measures`;
`WriteAccompaniments::writeMeasures`): só com o seu acompanhamento `new` ou
`existing`, numa organização pessoal, para a mesma conta; senão `invalid` («O
acompanhamento desta medida não é restaurado…»). Numa **instituição**, `unsupported`
com a razão. O mesmo ulid no destino (removido incluído) ⇒ `existing`; com ulids
novos, a mesma medida no mesmo acompanhamento (início, tipo e título) ⇒ `existing`:
**reimportar não duplica**. As revisões e a autoria passam à conta que restaura;
`available_for_reports` é sempre falso. A pré-visualização nunca leva texto; as
razões são frases fixas.

**Encerramento de conta pessoal**: `AnonymiseClosedAccount` apaga o texto destas
medidas (motivo, estratégia, objetivo, descrição, frequência, indicador, contexto,
adaptações em aula; o título passa à designação do tipo) e as notas das revisões.

## Caderno da turma (schema v14)

Os registos do **Caderno da turma** (`App\Models\ClassNotebookEntry`) são
exportados e restaurados desde a v14. São texto **privado** de quem o
escreveu — nem os colegas da mesma turma nem o responsável da organização o
leem —, e é isso que torna esta coleção diferente das outras em dois pontos:
quem a exporta e a quem se restaura. (O suporte técnico pode lê-lo no ecrã
durante um apoio pedido, mas exportar e importar dados recusam a sessão de
suporte: o caderno nunca sai nem entra por um backup em nome do professor.)

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | identidade do registo |
| `class_ulid` | ULID | a turma, que tem de vir NESTE MESMO backup; o ano letivo é o da turma (`classes[].academic_year`) — não se duplica |
| `author_email` | email | o autor; por construção, quem exporta |
| `title` | texto ou `null` | até 160 caracteres; vazio ⇒ `null` |
| `body` | texto | até 20 000 caracteres e 65 535 bytes (`ClassNotebookEntry::bodyLimitViolation()`, o mesmo limite do formulário); parágrafos e caracteres tal como estão |
| `is_pinned` | booleano | ausente ⇒ `false` |
| `created_at` / `updated_at` / `edited_at` | ISO 8601 | preservadas; `edited_at` `null` = nunca editado. Presentes mas malformadas invalidam a linha |

**Nunca transportado**: `id`, `organization_id`, `class_id`, `author_id`,
`lock_version`, `deleted_at`. Um registo restaurado nasce com
`lock_version = 0` — o contador de concorrência desta instalação.

**Âmbito da exportação — só o caderno de quem exporta.** `author_id = quem
exporta` **e** turma que ensina (`class_teachers`), na organização atual, e
**sem os registos eliminados** (o *scope* do `SoftDeletes`, como os
`evidence_records`). Um colega da mesma turma, o responsável de uma
organização institucional ou outra organização nunca obtêm o caderno de outro
professor por esta via: cada um exporta apenas o seu. Também aparece no
`Exportacao-Lapispro.xlsx`, na folha «Caderno da turma» (ano letivo, turma,
título, registo, fixado, criado em, editado em) e numa linha do «Resumo».

**Restauro — só na conta do autor.** Ao contrário do resto do backup (ver
[Autoria](#autoria)), um `author_email` que não é o de quem confirma **não**
deixa a autoria vazia: a linha é `invalid` e não é restaurada. Num registo
privado, a autoria é o que decide quem o lê — restaurá-lo sem autor
deixava-o ilegível para sempre, e atribuí-lo a quem importa transferia texto
privado para outra pessoa. A decisão é tomada **antes** de qualquer consulta
ao destino, e a pré-visualização nunca mostra o título, o texto nem o email
do autor de uma linha recusada.

| Situação no destino | Classificação |
|---|---|
| `author_email` ≠ quem confirma | `invalid` — «escrito por outra conta» |
| Mesmo `ulid`, de outro autor | `invalid`, frase neutra; o conteúdo não é comparado (não serve de oráculo) |
| Mesmo `ulid`, **eliminado** depois da exportação | `conflict` — não é reposto nem duplicado |
| Mesmo `ulid`, noutra turma | `conflict` — nunca reassociado |
| Mesmo `ulid`, título/texto/fixação iguais | `existing` |
| Mesmo `ulid`, dados diferentes | `conflict` — o destino nunca é sobrescrito |
| Turma que não é `new` nem `existing` neste restauro | `invalid` |
| Sem `ulid` no destino, mas o mesmo autor tem, na mesma turma, um registo com a mesma data de criação, título e texto | `existing` (ou `conflict` se esse estiver eliminado) — é o que torna idempotente reimportar um backup clonado com `ulid` novo |
| Nenhum dos anteriores | `new` (`ulid` novo se o original existir noutra organização) |

**Registos eliminados.** Seguem a política dos registos pedagógicos: a
eliminação é lógica (`deleted_at`) e não tem «recuperar» na interface. Por
isso um registo eliminado **nunca sai** na exportação, e um restauro **nunca
o faz reaparecer**: se o destino o tem eliminado (pelo `ulid` ou pela chave
de conteúdo), a linha do backup é `conflict` com esse motivo.

**Numa organização institucional**, uma turma criada pelo restauro fica sem
professor atribuído (ver [docs/data-import.md](data-import.md)); os registos
ficam guardados com o autor e voltam a ser visíveis para ele quando for
novamente professor da turma.

**Limitações que ficam**: enquanto a importação não for podada, o texto fica
em `data_imports.canonical_snapshot` (retenção de `PruneDataImports`), como
qualquer outra coleção de texto livre — e só quem pediu a importação a pode
ver.

**Cópias integrais da base.** O dump diário (`scripts/backup-database.sh`)
copia a base inteira sem lista de tabelas, pelo que a tabela, os registos
eliminados e todas as colunas lá estão sem alteração ao script — provado em
MySQL 8.0.43 com o próprio script, restauro numa base limpa e comparação
linha a linha (ver [docs/deployment.md](deployment.md)).

## Acompanhamento dos registos (schema v15)

O acompanhamento dos registos (0.164.0) guarda duas coisas que não se
recalculam a partir dos registos: **o alerta que um caso teve** (quando e com
quantas ocorrências) e **as declarações «Registado no Inovar»** do professor.
A contagem em si nunca viaja — lê-se sempre dos `evidence_records`
restaurados, como em qualquer outro ecrã. As faltas de presença também não
viajam aqui: lêem-se da assiduidade (`lesson_attendances`), que tem a sua
própria coleção desde a v9.

`record_followup_cases`:

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | identidade do caso |
| `class_ulid`, `enrollment_ulid`, `academic_period_ulid` | ULID | têm de vir NESTE backup, ser coerentes entre si (inscrição da turma, período do ano da turma) e ser `new` ou `existing` neste restauro |
| `category` | `homework_not_done`, `lateness`, `missing_material` | outro valor ⇒ `invalid` |
| `alerted_at` / `alerted_count` | ISO 8601 / inteiro ≥ 3, ou ambos `null` | `null` = caso anterior aos alertas. Um sem o outro ⇒ `invalid` |
| `created_at` / `updated_at` | ISO 8601 | preservadas |

`record_followup_confirmations`:

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | identidade da declaração |
| `case_ulid` | ULID | o caso, que tem de vir neste backup |
| `confirmed_by_email` / `undone_by_email` | email ou `null` | autoria (ver abaixo) |
| `confirmed_at` / `undone_at` | ISO 8601 | `undone_at` `null` = em vigor. Quem desfez sem data ⇒ `invalid` |
| `occurrence_count` | inteiro | tem de ser igual ao número de `occurrences` |
| `occurrences` | lista de `{ulid, date}` (1–500) | os registos que a declaração abrangia; `ulid` `null` = registo que um restauro anterior já não recuperou |
| `created_at` / `updated_at` | ISO 8601 | preservadas |

**Nunca transportado**: `id`, `organization_id`, `class_id`,
`enrollment_id`, `academic_period_id`, `record_followup_case_id`,
`confirmed_by`, `undone_by`, `restored_at`. Nada disto é dado de aluno: os
nomes ficam em `students`, e as linhas só apontam para eles por ULID.

**Âmbito da exportação**: os casos das turmas que quem exporta leciona, com
todas as declarações (as desfeitas incluídas — são histórico). No
`Exportacao-Lapispro.xlsx`, a folha «Acompanhamento» mostra o estado legível
de cada caso com três ou mais ocorrências agora ou com linha guardada (ano
letivo, turma, disciplina, n.º, aluno, tipo, período, ocorrências e as suas
datas, estado, alerta, a declaração em vigor com quem e que datas abrangia,
e o histórico das desfeitas), e o «Resumo» ganha a linha «Nº de casos de
acompanhamento».

**Restauro — casos:**

| Situação no destino | Classificação |
|---|---|
| Turma, inscrição ou período que não vêm no backup, não são restauráveis ou não batem certo entre si | `invalid` |
| Mesmo `ulid`, mesma chave, mesmo alerta | `existing` |
| Mesmo `ulid`, mesma chave, alerta diferente | `conflict` — o destino é mantido; as declarações podem juntar-se-lhe |
| Mesmo `ulid`, outra chave | `conflict` — nunca reassociado |
| Sem `ulid` no destino, mas a mesma chave (turma × inscrição × período × tipo) já tem caso | `existing` ou `conflict`, como acima |
| Nenhum dos anteriores | `new` (`ulid` novo se o original existir noutra organização) |

Um caso restaurado guarda o `alerted_at` original. **O restauro nunca corre a
regra do alerta**: não cria alertas, não envia notificações nem emails, e um
caso com três ou mais ocorrências sem linha no backup fica como «anterior aos
alertas», como na primeira instalação da 0.164.0.

**Restauro — declarações:**

| Situação | Classificação |
|---|---|
| Caso `invalid`, ou `conflict` com outra chave | `invalid` |
| Mesmo `ulid` (ou, sem `ulid`, o mesmo caso com a mesma data ao segundo), mesmo estado | `existing` |
| Idem, estado diferente (por exemplo, desfeita no destino depois da exportação) | `conflict` — o destino nunca é sobrescrito |
| Declaração em vigor quando o caso já tem uma em vigor no destino ou noutra linha deste backup | `conflict` — nunca duas em vigor |
| Nenhum dos anteriores | `new` |

Cada ocorrência abrangida é procurada **por ULID no destino**: um registo que
já lá está, vivo, da mesma turma e do mesmo aluno, ou um registo que este
mesmo restauro cria (numa clonagem, com o seu `ulid` novo). Um registo que não
volta — eliminado no destino, recusado neste restauro ou ausente do backup —
**nunca é recriado**: a declaração entra com essa ocorrência como
`{ulid: null, date}`, `occurrence_count` intacto e `restored_at` preenchido.
A pré-visualização mostra-a em «Restauro incompleto», o resumo conta-a em
«Marcações restauradas sem todas as ocorrências», e o caso na consulta diz
«N das M ocorrências declaradas não foram recuperadas» — nunca a apresenta
como totalmente restaurada.

**Autoria.** Segue a regra geral ([Autoria](#autoria)): `confirmed_by` e
`undone_by` só ficam preenchidos quando o email é o de quem confirma a
importação; noutro caso ficam vazios, com o aviso em «Autoria original», e o
ecrã diz «autor não associado no restauro». Uma declaração nunca é atribuída
a quem importa.

**Cópias integrais da base.** O dump diário (`scripts/backup-database.sh`)
copia a base inteira sem lista de tabelas: as duas tabelas lá estão sem
alteração ao script.

## Outras atividades (schema v17)

As outras atividades (0.168.0, então «atividades não letivas») são parte do **horário pessoal** de um
professor — direção de turma, apoio a alunos, clubes, reuniões, coordenação ou cargos.
**Não são aulas**: vivem na tabela própria `timetable_activities`, nunca em
`recurring_lesson_slots`, e restaurá-las nunca cria uma `lessons`, um sumário
nem uma linha de assiduidade.

`timetable_activities` (dez chaves na v17; **doze desde a v19**, com `numbering_enabled` e `numbering_start`; **quinze desde a v34**, ver [Apoios e diário](#apoios-e-di%C3%A1rio-schema-v34)):

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | identidade da atividade |
| `author_email` | email | o dono (o professor que exporta). Só se restaura quando é o da conta que confirma a importação; qualquer outro ⇒ `invalid` |
| `kind` | `class_direction`, `student_support`, `meeting`, `coordination`, `club` (**v19**), `other` | outro valor ⇒ a linha é `invalid` |
| `title` | texto até 60 caracteres | o que o professor escreveu («DT 6.º D»). Nunca aparece nas razões do preview |
| `class_ulid` | ULID ou `null` | referência **informativa** à turma. Se a turma não puder ser restaurada neste restauro, a atividade é restaurada sem turma — nunca perdida |
| `day_of_week` | 1 a 7 | fora disto ⇒ `invalid` |
| `starts_at`, `ends_at` | `HH:MM` | `ends_at` tem de ser posterior a `starts_at` |
| `starts_on`, `ends_on` | `YYYY-MM-DD` ou `null` | vigência (`null` = aberta); uma data presente mas malformada invalida a linha em vez de a abrir |
| `numbering_enabled` | booleano | **v19**. Ausente ⇒ `false`; presente e não booleano ⇒ `invalid` |
| `numbering_start` | inteiro 1–9999 | **v19**. Ausente ⇒ `1`; fora do intervalo ⇒ `invalid` |

**Quem exporta o quê.** `author_email` é sempre o do exportador: um colega
da mesma organização nunca leva as atividades de outro, qualquer que seja o
papel. As atividades não são filtradas pelas turmas exportadas — uma atividade
sem turma continua a ser do horário do professor.

**Idempotência.** A mesma `ulid` na organização ⇒ `existing` (ou `conflict` se
diverge). A mesma atividade restaurada antes com outra `ulid` (a de origem
pertencia a outra organização) reconhece-se pelo que é — tipo, designação, dia,
horas e vigência — e é `existing`. Reimportar o mesmo backup não duplica nada.

**Eliminação.** `user_id` e `organization_id` são `CASCADE`: uma configuração
pessoal não bloqueia a eliminação da conta nem da organização. (Um apoio com
participantes, desde a v34, deixa de ser «só pessoal»: ver
[Apoios e diário](#apoios-e-di%C3%A1rio-schema-v34).)

## Outras atividades e as suas sessões (schema v19)

Cada sessão de uma outra atividade (0.170.0) pode ter o seu registo — o
sumário, o estado e, se a atividade numerar, o número. Vive em
`timetable_activity_sessions` e **não é uma aula**: nunca cria uma `lessons`,
nunca entra em `LessonNumbering`.

**O nome no ficheiro é `timetable_activity_occurrences`, e não `…_sessions`.**
O `SecretScanner` recusa o ficheiro inteiro se alguma chave contiver `session`
(tokens de sessão), e com razão. Por isso a coleção chama-se *occurrences*, e o
número `sequence_number`. Na base de dados e no código a entidade continua a
chamar-se sessão.

`timetable_activity_occurrences` (doze chaves até à v33, nem mais nem menos; **dezanove desde a v34**, ver [Apoios e diário](#apoios-e-di%C3%A1rio-schema-v34)):

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | identidade da sessão |
| `author_email` | email | o dono. Só se restaura quando é o da conta que confirma a importação; qualquer outro ⇒ `invalid` |
| `activity_ulid` | ULID ou `null` | o bloco. `null` quando já não existe: a sessão fica identificada pela cópia |
| `activity_kind`, `activity_title` | tipo; texto até 60 caracteres | a **cópia** que identifica a sessão se o bloco mudar ou desaparecer. O título nunca aparece nas razões do preview |
| `class_ulid` | ULID ou `null` | referência informativa à turma; sem turma restaurável, `null` |
| `occurs_on` | `YYYY-MM-DD` | uma data que não existe no calendário ⇒ `invalid` |
| `starts_at`, `ends_at` | `HH:MM` | `ends_at` posterior a `starts_at` |
| `summary` | texto até 16000 caracteres, ou `null` | o sumário. **Nunca** aparece nas razões do preview |
| `status` | `planned`, `done`, `not_held` | outro valor ⇒ `invalid` |
| `sequence_number` | inteiro ≥ 1 ou `null` | o número da sessão; só conta numa `done` (noutro estado é descartado, como ao sair de «realizada»). Copiado tal como estava, nunca renumerado |

`id`, `organization_id`, `user_id`, `timetable_activity_id`, `class_id` e
`academic_year_id` nunca saem. **O ano letivo não viaja**: no restauro deriva-se
como ao criar a sessão (o da turma, se houver; senão o da organização que
contém a data).

**Quem exporta o quê.** Só as sessões do exportador **com registos** (texto ou
um estado que não seja «por realizar»): uma ocorrência por registar não é um
facto a levar. Nunca as de um colega, qualquer que seja o papel, e não são
filtradas pelas turmas exportadas.

**Idempotência.** A mesma `ulid` na organização ⇒ `existing` (ou `conflict` se
a data, a hora, o estado ou o texto divergem). A mesma sessão restaurada antes
com outra `ulid` reconhece-se pela chave natural — (atividade, data) quando
tem atividade, (designação, data, início) quando é órfã — e é `existing`.
Reimportar o mesmo backup não duplica nada. A atividade resolve-se pelo mapa das
restauradas deste mesmo ficheiro (ou já existentes); se não for restaurável, a
sessão volta como órfã com a cópia que leva.

**Ordem.** As sessões escrevem-se depois das atividades. Um backup v≤18, com
atividades e sem esta coleção, continua a restaurar sem tocar em nada.

## Apoios e diário (schema v34)

Os apoios do horário e o diário de intervenção (E13, incremento D; ver `docs/domain-model.md` §10.12)
viajam **dentro** das duas coleções que já existiam — `timetable_activities` (v17) e
`timetable_activity_occurrences` (v19, o nome evita a palavra «session», que o `SecretScanner` recusa) —,
e a exportação continua a ser só do exportador.

`timetable_activities[]` — três chaves novas (**quinze** no total):

| Campo | Forma | Notas |
|---|---|---|
| `modality` | `individual_support`, `group_support`, `in_class_intervention`, `professional_collaboration`, `other` ou `null` | Outro valor ⇒ a linha é `invalid`. |
| `location` | texto até 80 caracteres, ou `null` | |
| `participants` | lista (até 60) de `{student, starts_on, ends_on}` | `student` = `{ulid, pseudonym_code, display_name}` (`display_name` só se o exportador ainda o pode ler; senão `null`). `starts_on` é uma data que existe; `ends_on` é `null` ou uma data ≥ `starts_on` (a saída é o último dia). **Qualquer** entrada malformada invalida a **linha**, nunca o ficheiro. |

`timetable_activity_occurrences[]` — sete chaves novas (**dezanove** no total), e `status` aceita `partial`:

| Campo | Forma | Notas |
|---|---|---|
| `duration_minutes` | inteiro 1–1440 ou `null` | `null` = a duração do horário. |
| `next_steps` | texto até 4000 caracteres, ou `null` | Em claro no ficheiro, como o sumário; **cifrado** na base de dados de destino. |
| `share_next_steps` | booleano | Ausente ⇒ `false`. |
| `not_held_reason` | `students_absent`, `teacher_absent`, `school_activity`, `holiday_or_break`, `other` ou `null` | Só conta com `status = not_held`; noutro estado é descartado. |
| `rescheduled_from_ulid` | ULID ou `null` | A sessão original, quando esta nasceu de um reagendamento. Ligada no fim do restauro; se a original não foi restaurada, fica sem ligação. |
| `intervention_ulids` | lista (até 20) de ULIDs | As medidas ativas a que a sessão se liga. Só se ligam as que **existem** no destino; as restantes descartam-se sem erro. |
| `participants` | lista (até 60) de `{student, presence, observation, share}` | `presence` ∈ `present`, `absent`, `partial`; `observation` até 2000 caracteres ou `null`; `share` booleano. O mesmo aluno duas vezes ⇒ linha `invalid`. |

**Titular no restauro**: sempre a conta que importa (`author_email`, como antes). **Instituição**: uma
atividade com participantes, e uma sessão com linhas por aluno, são `unsupported` («Numa instituição os
alunos de um apoio são os atribuídos pelo responsável da organização: o que o ficheiro leva sobre eles não
se restaura.») e nada é escrito nem criado; as atividades e sessões **sem** alunos restauram-se como antes
(sessões de uma atividade que não se restaurou voltam órfãs, identificadas pela cópia). **Conta pessoal**:
um aluno do ficheiro que este restauro não consegue restaurar torna a linha `invalid` («Um aluno deste
apoio não pôde ser restaurado: a linha fica de fora.»); um aluno que o ficheiro não leva como seu resolve-se
no destino (mesmo ulid, ou o mesmo pseudónimo) ou **cria-se sem turma** com a identificação do bloco, uma só
vez por restauro.

**A pré-visualização nunca vê o texto**: as linhas do plano não levam participantes, observações,
próximos passos nem o sumário de uma sessão com alunos; o escritor lê-os do instantâneo canónico pelo ulid.
**Idempotência**: como em v17/v19 (mesmo ulid, ou a mesma chave natural); reimportar não duplica nem recria
alunos. **Ordem**: atividades → sessões (os participantes escrevem-se com cada uma; as ligações de
reagendamento no fim). Um backup v33 restaura-se como antes, com coleções vazias.

## Objetivos individuais (schema v36)

Os objetivos individuais (E13, EE10/EE11; ver `docs/domain-model.md` §10.15) viajam numa coleção
própria, `student_goals`. **Só os que o exportador criou**, e de cada um só as observações e as revisões
que **ele** registou — nunca os de um colega, nem o que um colega escreveu num objetivo seu.

`student_goals[]` — vinte chaves, nem mais nem menos (`id`, `organization_id`, `student_id`,
`created_by` e ids de utilizadores nunca viajam; num ficheiro editado à mão caem):

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | |
| `accompaniment_ulid` | ULID | A âncora, que viaja em `accompaniments` no mesmo ficheiro. O aluno resolve-se por ela (não há bloco `student`). |
| `author_email` | texto | O exportador. No restauro tem de ser a conta que importa, senão a linha é `invalid`. |
| `area` | `communication`, `language`, `reading`, `writing`, `mathematics`, `autonomy`, `organisation`, `work_methods`, `social_skills`, `self_regulation`, `participation`, `functional_skills`, `transition`, `other` ou `null` | |
| `description` | texto 1–2000 caracteres | Obrigatória. |
| `initial_situation`, `expected_outcome`, `strategies`, `monitoring_criteria` | texto até 2000 caracteres, ou `null` | Em claro no ficheiro (é o que o próprio escreveu); **cifrados** na base de dados de destino. |
| `starts_on`, `due_on` | data que existe; `due_on` `null` ou ≥ `starts_on` | |
| `indicator_type` | `narrative`, `qualitative_scale`, `frequency`, `percentage`, `duration`, `autonomy_level` | |
| `indicator_unit` | texto até 40 ou `null` | Só numa `frequency`; noutro tipo ⇒ linha `invalid`. |
| `indicator_target` | número ou `null` | Só num tipo numérico e dentro dos seus limites (frequência inteira 0–9999; percentagem 0–100; duração inteira 0–1440). |
| `status`, `status_changed_on` | `in_progress`, `achieved`, `partially_achieved`, `not_achieved`, `suspended`, `replaced`; data ou `null` | Restaura-se **tal como está**: o restauro nunca decide um estado. |
| `share_with_class_teachers` | booleano | |
| `exporter_responsible` | booleano | Os responsáveis reduzem-se a «o exportador era responsável» (minimização); no restauro, a conta que importa. |
| `observations` | lista de `{ulid, observed_on, value, scale_level, autonomy_level, performance, note, occurrence_ulid}` | `value` só num indicador numérico e dentro dos limites; `scale_level` (`not_started`, `emerging`, `developing`, `consolidated`) só numa `qualitative_scale`; `autonomy_level` (`independent`, `occasional_support`, `frequent_support`, `full_support`) e `performance` (`below_expected`, `as_expected`, `above_expected`) em qualquer tipo; `note` até 2000. Uma observação vazia, ou com um valor que o tipo não permite, cai **sozinha** («Uma observação de um objetivo individual tinha campos inválidos e ficou de fora.»). `occurrence_ulid` é a sessão do diário (`timetable_activity_occurrences`; o nome evita «session», que o `SecretScanner` recusa) — só viaja se a sessão for do exportador. |
| `reviews` | lista de `{ulid, reviewed_on, decision, grounds}` | `decision` ∈ `keep`, `reformulate`, `conclude`, `suspend`; `grounds` até 2000 ou `null`. Uma revisão inválida cai sozinha. |

**Instituição**: cada linha é `unsupported` («Numa instituição os objetivos individuais não se restauram:
pertencem aos acompanhamentos, que o responsável da organização atribui.») e nada é escrito. **Conta
pessoal**: o autor primeiro (outra conta ⇒ `invalid`); depois a âncora — um acompanhamento do mesmo ficheiro
que o restauro escreve ou reconhece, ou um da própria conta com esse ulid; sem âncora a linha é `invalid` («O
acompanhamento deste objetivo não pôde ser restaurado: o objetivo também não.»). A autora, a responsável, a
autora das observações e das revisões e quem mudou o estado passam a ser a conta que importa.

**Sessões do diário**: uma observação liga-se à sessão que este restauro escreveu ou reconheceu (pelo ulid do
ficheiro, mesmo que a sessão tenha sido escrita sob um ulid novo) ou que o destino já tem com esse ulid;
senão restaura-se **sem ligação**, e a linha do objetivo diz quantas na pré-visualização («N observação(ões)
apontava(m) para uma sessão do diário que este destino não tem: restaura(m)-se sem essa ligação.»).

**A pré-visualização nunca vê o texto**: as linhas do plano levam só o ulid, a classificação, a âncora e
contagens; o escritor lê os textos do instantâneo canónico pelo ulid. **Idempotência**: o mesmo ulid, ou a
mesma âncora + início + descrição, é `existing`. **Ordem**: acompanhamentos → sessões das outras atividades →
objetivos. Um backup v≤35 restaura-se como antes, sem objetivos.

## Etiquetas do diário (schema v37)

> **Número de esquema: 37.** A v35 é a das medidas ancoradas no aluno e a v36 a dos objetivos
> individuais; o diário com etiquetas é a **v37**.

O diário com etiquetas (E13, contributo 1, decisão 4; ver `docs/domain-model.md` §10.16). **As etiquetas do
sistema nunca viajam** — todos os destinos as têm (a migração cria-as) — e são referidas pelo seu **código
estável** (`reading_reeducation`, `money_exercises`, …). Só viajam as do exportador.

`diary_tags[]` — oito chaves (`id`, `organization_id`, `user_id` e `code` nunca viajam):

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | |
| `author_email` | texto | O exportador. No restauro tem de ser a conta que importa, senão a linha é `invalid`. |
| `label` | texto 1–80 | Obrigatório (espaços repetidos reduzem-se a um). |
| `area` | a lista de `GoalArea` dos objetivos, ou `null` | Nunca um diagnóstico. |
| `default_sentence` | texto até 300, ou `null` | A frase para o sumário gerado. |
| `archived`, `favourite`, `hidden` | booleanos | |

`diary_tag_preferences[]` — `{system_code, favourite, hidden}`, só as que têm alguma marca. Um código que o
destino não conhece, ou uma marca malformada, cai **sem ruído** (é uma preferência de apresentação).

Nos campos que já existiam:

| Onde | Campo | Notas |
|---|---|---|
| `timetable_activity_occurrences[]` | `system_tag_codes`, `tag_ulids` | **Só quando a sessão tem etiquetas** (uma sessão sem etiquetas mantém a forma da v36). As do sistema pelo código; as do exportador pelo ulid (de `diary_tags`). Até 20 de cada. Um código que o destino não conhece, ou uma etiqueta pessoal que não se restaurou, **não se liga** (nunca se adivinha). |
| `timetable_activity_occurrences[].participants[]` | `appraisal` | **Só quando há**: `with_difficulty`, `with_some_support`, `as_expected`, `above_expected`. Um valor fora da lista recusa a linha da sessão (como uma presença inválida); num aluno ausente cai. |
| `student_goals[]` | `worked_in_occurrence_ulids` | As sessões **do exportador** em que o objetivo foi trabalhado (o nome evita «session», que o `SecretScanner` recusa). Uma sessão que o destino não tem não se liga; um valor que não é ulid cai sozinho. |

**Instituição**: cada linha de `diary_tags` é `unsupported` («Numa instituição as etiquetas pessoais do
diário não se restauram: as sessões restauradas ficam só com as etiquetas do sistema.») e as marcas não se
escrevem. **Conta pessoal**: o autor primeiro (outra conta ⇒ `invalid`); o mesmo ulid desta conta, ou uma
etiqueta desta conta com o mesmo nome (sem diferença de maiúsculas, a ativa primeiro), é `existing` — as sessões
do ficheiro passam a apontar para ela; um nome repetido no próprio ficheiro é `invalid`. As marcas **só
ligam** (nunca desfazem uma favorita ou uma escondida que a pessoa já tinha no destino). **A pré-visualização
nunca vê o texto**: as linhas do plano levam só o ulid e a classificação. **Ordem**: acompanhamentos →
outras atividades → **etiquetas** → sessões (que se ligam às etiquetas) → objetivos (que se ligam às sessões).
Um backup v≤36 restaura-se como antes: sem etiquetas, sem apreciações, sem objetivos trabalhados.

## Sínteses de avaliação (schema v38)

As sínteses de avaliação (E13, contributo 1, decisão 1; ver `docs/domain-model.md` §10.17) são relatórios do
motor de relatórios ancorados num aluno acompanhado. Viajam numa coleção própria, `accompaniment_syntheses`
— **nunca** em `reports`, que continua a ser só dos relatórios das turmas (uma linha de `reports` com o tipo
`accompaniment_synthesis` é recusada). **Só as finalizadas do exportador**, como os relatórios: na v38 o rascunho
não viajava (desde a v40 viaja o do próprio — ver [schema v40](#rascunhos-de-s%C3%ADntese-e-continua%C3%A7%C3%A3o-dos-objetivos-schema-v40)). Nunca as de outro profissional.

`accompaniment_syntheses[]` — treze chaves (`id`, `organization_id`, `student_id` e ids de utilizadores nunca
viajam):

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | identidade da síntese |
| `accompaniment_ulid` | ULID | a âncora, que viaja em `accompaniments`; o aluno resolve-se por ela |
| `author_email` | email | o exportador; só a mesma conta a restaura |
| `title` | texto (≤200) | sem o nome do aluno |
| `scope_label` | texto (≤200) | o intervalo, como foi escolhido |
| `starts_on` / `ends_on` | `Y-m-d` | o intervalo, inclusivo; início ≤ fim |
| `created_at` / `finalized_at` | ISO 8601 | `finalized_at` obrigatório |
| `document_version` | inteiro | a forma do documento (`Report::CURRENT_DOCUMENT_VERSION`) |
| `document` | objeto | o documento congelado, com `sections`, **em claro** — como os outros textos cifrados do acompanhamento viajam no ficheiro pessoal; na base de dados guarda-se cifrado, e o restauro volta a cifrá-lo |
| `document_hash` | 64 hex | `Report::hashFor(document)` — tem de corresponder, ou a linha cai com «O documento desta síntese não corresponde ao que foi finalizado: não se restaura.» |
| `based_on_ulid` | ULID ou `null` | a síntese de que esta foi derivada, quando é do exportador |

**Restauro.** Só numa organização **pessoal**, na conta do próprio (o autor primeiro; depois a âncora — um
acompanhamento do mesmo ficheiro que o restauro escreve ou encontra, ou um da própria conta). O documento
copia-se **tal como está**, com o seu hash: o restauro nunca recompõe nem regenera. A proveniência liga-se entre
sínteses do mesmo restauro. O mesmo ulid, ou o mesmo documento (hash) da mesma conta, é `existing` — restaurar
duas vezes não duplica. Numa **instituição** cada linha é `unsupported`, com a razão. As linhas do plano nunca
levam o documento.

Ausente num backup v≤37 ⇒ nenhuma síntese, nunca um erro.

## Perfil pedagógico (schema v39)

O perfil pedagógico do aluno (E13, contributo 1, decisão 5; ver `docs/domain-model.md` §10.20) é da
organização e de quem trabalha hoje com o aluno. No backup pessoal viaja numa coleção própria,
`student_pedagogical_profiles`, com **um perfil por aluno do ficheiro** — os alunos das turmas exportadas e os dos
acompanhamentos do exportador — e, de cada perfil, **só as partes que o exportador escreveu por último**: os
interesses se foi ele o último a mudá-los, as potencialidades idem, e as atividades que ele criou ou alterou por
último. O que outra pessoa escreveu não viaja. Um perfil sem nenhuma parte do exportador não viaja.

`student_pedagogical_profiles[]` — nove chaves (`id`, `organization_id`, `student_id` e ids de utilizadores
nunca viajam):

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | identidade do perfil |
| `student_ulid` | ULID | o aluno — de `students` ou de `accompaniments` do mesmo ficheiro, ou um que já exista no destino |
| `author_email` | email | o exportador; só a mesma conta restaura |
| `interests` / `strengths` | texto (≤2000) ou `null` | `null` quando a parte não é do exportador; **em claro** no ficheiro, cifrado na base |
| `interests_updated_at` / `strengths_updated_at` / `activities_updated_at` | ISO 8601 ou `null` | quando a parte mudou pela última vez |
| `activities` | lista | as atividades do exportador, pela ordem do perfil |

Cada atividade: `ulid`, `kind` (só `extracurricular`; outro valor cai com um aviso, a atividade não se restaura),
`label` (≤120), `weekday` (1–7 ou `null`), `starts_at` / `ends_at` (`HH:MM` ou `null`; as duas ou nenhuma, exigem
o dia, fim depois do início) e `note` (≤300 ou `null`). Uma atividade inválida cai sozinha, com um aviso; o resto
do perfil restaura-se.

**Restauro.** Só numa organização **pessoal**, na conta do próprio (o autor primeiro). O aluno resolve-se, por esta
ordem: um aluno do ficheiro que o restauro escreve ou encontra; o aluno de um acompanhamento do ficheiro que o
restauro escreve ou encontra; um aluno do destino com o mesmo ulid. Sem nenhum, a linha é `invalid`. O mesmo ulid
no destino, ou um aluno que **já tem perfil**, é `existing` — o perfil que lá está **fica como está** (nunca se
funde nem se escreve por cima), e restaurar duas vezes não duplica. O perfil restaurado é da conta que restaura
(autora das partes que traz), com as datas do ficheiro e a versão 0; os ulids voltam quando estão livres. Numa
**instituição** cada linha é `unsupported`, com a razão. As linhas do plano nunca levam texto.

Ausente num backup v≤38 ⇒ nenhum perfil, nunca um erro.

## Rascunhos de síntese e continuação dos objetivos (schema v40)

**Rascunhos de síntese.** A coleção `accompaniment_syntheses` ganha `status`. Uma linha `finalized` é a da v38,
tal e qual; uma linha **sem** `status` lê-se como `finalized` (ficheiros v38). Uma linha `draft` é um **rascunho
do próprio exportador** (criado por ele, ancorado num acompanhamento dele) — nunca o de outro profissional:

| Campo | Forma | Notas |
|---|---|---|
| `ulid`, `accompaniment_ulid`, `author_email`, `title`, `scope_label`, `starts_on`, `ends_on`, `created_at`, `based_on_ulid` | como na v38 | |
| `status` | `draft` | |
| `preset` | texto ou `null` | o intervalo escolhido (`SynthesisIntervals::PRESETS`) |
| `sections[]` | lista (1 a 7) | `key` (`synthesis_*`, sem repetir), `heading` (≤200), `position`, `included`, `edited`, `body` e `generated_body` (texto ou `null`, **em claro**), `data` (objeto ou `null`), `sources` (lista de códigos ou `null`) |

Um rascunho **nunca** leva `document` nem `document_hash`: uma linha `draft` com eles é recusada, como a que
tem campos em falta ou inválidos («Rascunho de síntese com campos em falta ou inválidos.» — a razão nunca
leva o texto). **Restauro:** como as finalizadas (só numa organização pessoal, na conta do próprio; numa
instituição `unsupported`, com a razão), mas o rascunho **volta rascunho** — com as secções como estavam (o
texto editado também), a data de criação do ficheiro e o conteúdo cifrado na base de dados; nunca se
finaliza nem regenera no restauro. O mesmo ulid, ou o mesmo rascunho da mesma conta (âncora, intervalo e data
de criação), é `existing`: restaurar duas vezes não duplica.

**Continuação dos objetivos.** Cada objetivo pode levar `continued_from_goal_ulid` — o objetivo de que este é a
continuação (§10.19 do `docs/domain-model.md`), só quando a origem **também** viaja no ficheiro (é do mesmo
exportador). Um ulid malformado, ou igual ao do próprio objetivo, lê-se como sem ligação. No restauro, a ligação
refaz-se **depois** de escritos todos os objetivos, pelo ulid: origem que não ficou escrita nem existia, de outro
aluno, ou que fecharia um ciclo ⇒ fica **sem ligação** (`NULL`), nunca uma referência inválida; repetir o
restauro não duplica nada.

**Relatórios cifrados em repouso.** Desde esta versão o conteúdo de todos os relatórios (documento, secções e
contributos do professor) guarda-se cifrado na base de dados (`docs/domain-model.md` §10.21). O ficheiro de cópia
leva-o **em claro**, como os outros textos cifrados; o restauro volta a cifrá-lo. O `document_hash` calcula-se
sobre o texto em claro e não muda com a cifra.

Ausente num backup v≤38 ⇒ nenhum rascunho e nenhuma continuação, nunca um erro.

## Caderneta pedagógica (schema v41)

A caderneta pedagógica do aluno (ver `docs/domain-model.md` §10.22) são anotações rápidas, com autor, data,
contexto e âmbito de partilha. No backup pessoal viaja numa coleção própria, `student_notebook_entries`, com **os
registos que o exportador escreveu** — nunca os de um colega, partilhados com ele ou não —, **vivos** (um registo
eliminado é uma decisão, não um facto a levar), e só dos alunos que o ficheiro já leva (os das turmas exportadas e
os dos acompanhamentos do exportador).

`student_notebook_entries[]` — doze chaves (`id`, `organization_id`, `student_id`, `author_id`, `class_id`,
`accompaniment_id` e `lock_version` nunca viajam):

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | identidade do registo |
| `student_ulid` | ULID | o aluno — de `students` ou de `accompaniments` do mesmo ficheiro, ou um que já exista no destino |
| `author_email` | email | o exportador; só a mesma conta restaura |
| `kind` | `achievement` · `difficulty` · `useful_strategy` · `observed_progress` · `participation` · `autonomy` · `other_observation` | lista fechada |
| `body` | texto (1–1000, não vazio) | **em claro** no ficheiro, cifrado na base |
| `occurred_on` | `AAAA-MM-DD` | a data do acontecimento |
| `context` | `class` · `accompaniment` · `general` | um contexto que o ficheiro não leva sai como `general` |
| `class_ulid` | ULID ou `null` | só com `context = class`: uma turma do exportador, em `classes` |
| `accompaniment_ulid` | ULID ou `null` | só com `context = accompaniment`: um acompanhamento do exportador, em `accompaniments` |
| `scope` | `private` · `accompaniment` · `student_teachers` | com quem o autor partilhou |
| `created_at` / `edited_at` | ISO 8601 ou `null` | quando foi escrito e, se foi, editado |

Uma linha que não respeita a lista branca (tipo ou âmbito desconhecidos, texto vazio ou longo demais, data
inválida, contexto sem a referência certa) cai sozinha, com um aviso; o resto restaura-se.

**Restauro.** Só numa organização **pessoal**, na conta do próprio (o autor primeiro). O aluno resolve-se como no
perfil pedagógico: um aluno do ficheiro que o restauro escreve ou encontra; o aluno de um acompanhamento do ficheiro
que o restauro escreve ou encontra; um aluno do destino com o mesmo ulid. Sem nenhum, a linha é `invalid`. O mesmo
ulid no destino (também eliminado) é `existing`; o mesmo registo restaurado antes com outro ulid (o ulid do ficheiro
pertencia a outra organização) reconhece-se pelo aluno, data, tipo, texto e instante de criação e também é
`existing` — restaurar duas vezes nunca duplica. O contexto volta quando a turma (escrita ou encontrada por este
restauro) ou o acompanhamento (da conta que restaura, do mesmo aluno) existem no destino; senão o registo fica
«geral» — o texto não se perde por causa do contexto. O registo restaurado é da conta que restaura, com as datas do
ficheiro e a versão 0. Numa **instituição** cada linha é `unsupported`, com a razão. As linhas do plano nunca levam
texto.

Ausente num backup v≤40 ⇒ nenhum registo, nunca um erro.

## Pedidos de colaboração (schema v42)

Os pedidos de colaboração (E14; ver `docs/domain-model.md` §10.23) viajam numa coleção própria,
`collaboration_requests`. **Só os pedidos externos do exportador** — os que preparou numa conta pessoal para
alguém de fora, que a aplicação nunca enviou: tudo o que lá está foi ele que escreveu. Os pedidos **internos**
de uma instituição não viajam: têm outras partes (quem recebeu, quem assumiu) e as notas delas, que não são do
exportador; são estado da organização, como as atribuições.

`collaboration_requests[]` — quinze chaves, dezanove desde a v46 (`id`, `organization_id`, `student_id`, `requester_id` e ids de
utilizadores nunca viajam):

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | identidade do pedido |
| `author_email` | email | o exportador; só a mesma conta o restaura |
| `accompaniment_ulid` | ULID ou `null` | o contexto, quando é um acompanhamento do exportador (viaja em `accompaniments`; o aluno resolve-se por ele) |
| `class_ulid` / `student_ulid` | ULID | o contexto, quando é uma turma (viaja em `classes`) e o aluno (em `students`); exatamente um dos dois contextos |
| `kind` | código | atuais: `observation_monitoring`, `reflection_advice`, `direct_intervention`, `assessment_adaptations`, `communication_documentation`, `other`; históricos (pedidos anteriores à 0.303.0, sem correspondência): `observation`, `consultation`, `support`, `collaboration`, `needs_appraisal` |
| `kind_other` | texto (≤120) ou `null` | **v54.** A especificação do tipo `other`, obrigatória nesse tipo e `null` nos restantes; em claro no ficheiro |
| `external_recipient` | texto (≤200) ou `null` | a pessoa de fora, como o exportador a escreveu |
| `purpose` / `observations` / `strategies_tried` | texto (≤2000) ou `null` | **em claro** no ficheiro, como os outros textos cifrados do acompanhamento; o restauro volta a cifrá-los |
| `due_on` | `Y-m-d` ou `null` | o prazo pretendido |
| `moment_on` / `moment_starts_at` / `moment_ends_at` | `Y-m-d`, `HH:MM`, `HH:MM` ou `null` | **v46.** O momento do pedido (E14-3): o dia e, opcionalmente, as duas horas (o fim depois do início) |
| `completed_on` | `Y-m-d` ou `null` | **v46.** O dia em que a intervenção ocorreu, indicado ao marcar concluído (E14-5) |
| `status` | código | só os de um pedido externo: `prepared`, `sent`, `answered`, `completed`, `withdrawn` |
| `status_changed_at` / `created_at` | ISO 8601 | |
| `events[]` | lista | `type`, `from_status`, `to_status`, `note` (em claro) e `occurred_at`; o autor é o exportador. Desde a **v44**, `type` pode ser `due_changed` (alteração do prazo; não muda o estado, e a nota é uma frase fixa com o prazo anterior e o novo); desde a **v46**, `moment_changed` (o mesmo para o momento) |

A medida de onde o pedido partiu (`intervention_id`) não viaja, nem o elemento de avaliação (`instrument_id`,
0.239.0): são contexto de trabalho de quem pede, não parte do pedido. Nem a sessão de apoio referida na conclusão
(`completed_session_id`, v46): é uma ligação a outro registo, e só a data da concretização viaja.

**v44.** Não há campos novos; a versão sobe porque `events[].type` ganhou valores. Um evento de um tipo que a
versão que restaura não conhece fica de fora (o evento, nunca o pedido) — e um ficheiro de uma versão posterior é
recusado antes disso.

**v46.** Campos novos (o momento e a data da concretização) e um valor novo em `events[].type`
(`moment_changed`). Ausentes num ficheiro v≤45 ⇒ nulos. Um momento incoerente (horas sem dia, só uma hora, o
fim antes do início) torna a linha `invalid`, como um prazo mal escrito.

**Restauro.** Só numa organização **pessoal**, na conta do próprio (o autor primeiro). O contexto tem de chegar
ao destino: o acompanhamento que o restauro escreve ou encontra (ou um da própria conta), ou a turma e o aluno
do ficheiro (novos ou já existentes) — e o aluno tem de estar inscrito nessa turma; uma linha que não se resolve
é `invalid` e nada se escreve com uma referência partida. O pedido mantém o seu ulid, salvo se esse ulid já
existir noutra organização (então ganha um novo); os eventos ganham ulids novos e ficam em nome de quem
restaura. **Nunca duplica**: o mesmo ulid na conta é `existing`, e o mesmo pedido sob outro ulid (restaurar duas
vezes um ficheiro cujos ulids foram remapeados) reconhece-se pela chave natural — tipo, momento de criação e
finalidade. Numa **instituição** cada linha é `unsupported`, com a razão. As linhas do plano nunca levam texto.

**Encerramento de conta.** Numa conta pessoal os pedidos perdem o texto (destinatário de fora, finalidade,
observações, estratégias, notas dos eventos); fica o esqueleto (tipo, datas, estado, sequência dos eventos).
Numa instituição ficam como estão, com a autoria.

## Pedidos diretos entre contas pessoais (schema v47)

Os pedidos diretos entre duas contas pessoais ([colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md);
`docs/domain-model.md` §10.23) não pertencem a nenhuma organização: vivem num envelope partilhado pelas duas partes.
A exportação pessoal leva, numa coleção própria, `direct_collaboration_requests`, **todos os pedidos diretos em
que o exportador é parte** — o que ele escreveu e, enquanto conteúdo que lhe foi dirigido, o que a outra parte
escreveu.

`direct_collaboration_requests[]` — catorze chaves até à v48, dezassete desde a v49 (`id`, ids de utilizadores, da
relação e endereços de email nunca viajam):

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | identidade do pedido |
| `role` | `requester` ou `recipient` | o papel do exportador neste pedido |
| `counterpart_name` | texto | o nome da outra parte, tal como estava (ou «Conta encerrada») |
| `kind` | código | o mesmo vocabulário dos pedidos internos |
| `kind_other` | texto (≤120) ou `null` | **v54.** A especificação do tipo `other`, como nos pedidos internos |
| `student_label` | texto (≤60) ou `null` | a identificação mínima do aluno escrita por quem pediu; `null` sem aluno associado |
| `purpose` / `observations` / `strategies_tried` | texto (≤2000) ou `null` | **em claro** no ficheiro |
| `due_on` / `completed_on` | `Y-m-d` ou `null` | o prazo e a data em que a intervenção ocorreu |
| `moment_on` / `moment_starts_at` / `moment_ends_at` | `Y-m-d` e `HH:MM`, ou `null` | **v49** — o momento (as horas vão as duas, só com o dia); ausentes num backup v≤48 |
| `status` | código | `sent`, `accepted`, `unavailable`, `alternative_proposed`, `answered`, `completed`, `withdrawn` |
| `status_changed_at` / `created_at` | ISO 8601 | |
| `events[]` | lista | `type` (os dos pedidos internos, mais `student_changed`; `moment_changed` desde a 0.262.0, sem subir a versão: a coleção nunca se restaura), `from_status`, `to_status`, `by` (`self`, `counterpart` ou `null`), `note` (em claro) e `occurred_at` |

**A ligação local não viaja (v49).** Desde a 0.260.0 quem pede a partir de um aluno, de uma medida ou de um
elemento de avaliação guarda, na sua organização, a ligação do pedido a esse contexto
(`direct_collaboration_request_links`). Não entra na exportação — como as ligações dos pedidos internos a uma medida
ou a um elemento — e o pedido exportado não leva nenhum identificador do aluno, da medida ou do elemento.

**Restauro: nenhum.** Um pedido direto é uma troca entre duas pessoas; restaurá-lo noutra conta criaria uma parte
que não consentiu. O importador lê a coleção e passa-lhe ao lado: o ficheiro é o registo do exportador.
**Encerramento de conta:** ver [colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md),
secção 7 — sai o texto que a conta encerrada escreveu e fica o esqueleto.

Ausente num backup v≤41 ⇒ nenhum pedido, nunca um erro.

## Banco de recursos e estratégias (schema v43)

O banco de recursos e estratégias (E13, EE17; ver `docs/domain-model.md` §10.24). **Só viajam os recursos do
exportador** nesta organização — nunca os que colegas partilharam com a escola, nem os favoritos que ele marcou
nesses (não são dele, e o destino pode não os ter). Um recurso cujo texto saiu com o encerramento de uma conta
(título nulo) não viaja. A aplicação não guarda ficheiros: um recurso é só texto e uma ligação.

`pedagogical_resources[]` — doze chaves (`id`, `organization_id` e `user_id` nunca viajam):

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | |
| `author_email` | texto | O exportador. No restauro tem de ser a conta que importa, senão a linha é `invalid`. |
| `kind` | `strategy`, `activity`, `material`, `external_link`, `template` | |
| `title` | texto 1–150 | Obrigatório (espaços repetidos reduzem-se a um). |
| `description` | texto até 2000, ou `null` | |
| `url` | texto até 2048, ou `null` | **Só `http://` ou `https://`**, com servidor. Outra coisa (`javascript:`, `data:`, `file:`) recusa a linha inteira. |
| `source`, `licence_note` | texto até 300, ou `null` | A fonte ou autoria e a nota de licença, escritas pelo próprio. |
| `tags` | lista de `{facet, value}` | `facet` ∈ `area` (o valor é um código de `GoalArea`), `need`, `competence`, `objective`, `free`; valor até 60. Sem repetições. Nunca um diagnóstico. |
| `shared`, `archived`, `favourite` | booleanos | |

`pedagogical_resource_links[]` — `{resource_ulid, target, target_ulid}`: `target` é `student_goal` (um objetivo
de `student_goals`) ou `occurrence` (uma sessão de `timetable_activity_occurrences`; o nome evita «session», que o
`SecretScanner` recusa). Só referências a recursos **do exportador**, em objetivos que ele criou e sessões que ele
registou. Uma referência malformada, ou a um recurso que o ficheiro não traz, cai **sem ruído**.

**Instituição**: cada linha de `pedagogical_resources` é `unsupported` («Numa instituição os recursos pessoais da
biblioteca não se restauram.»), e as referências caem com eles. **Conta pessoal**: o autor primeiro (outra conta
⇒ `invalid`); o mesmo ulid desta conta, ou um recurso desta conta com o mesmo tipo, título e ligação (sem
diferença de maiúsculas, o ativo primeiro), é `existing` — as referências do ficheiro passam a apontar para ele;
um recurso repetido no próprio ficheiro é `invalid`. Um recurso que vinha **partilhado volta privado** (numa conta
pessoal não há com quem partilhar). O favorito restaura-se com o recurso. **A pré-visualização nunca vê o texto**:
as linhas do plano levam só o ulid e a classificação.

**Referências**: escrevem-se **depois** dos objetivos e das sessões, e só quando o recurso **e** o alvo foram
escritos ou encontrados por este restauro — senão a referência cai (nunca uma referência inválida). A ligação é
única: restaurar duas vezes não duplica nada. O resumo conta `pedagogical_resources_created` e
`pedagogical_resource_links_created`. **Ordem**: … → objetivos → sínteses → **recursos → referências**.

Um backup v≤42 restaura-se como antes: sem recursos e sem referências.

## Registos — Fase 1 (schema v57)

Os registos ganham frases rápidas, os materiais de uma situação, o equipamento indisponível e a aula de onde
partiram (desenho técnico da Fase 1 dos registos). Tudo é **aditivo**: um registo antigo continua a ter a forma
da v56, e um backup v≤56 restaura sem nenhum destes campos.

O restauro **não depende** da chave `lapis.records_phase_one_enabled` (publicação em dois passos do plano do
esquema 57): com ela desligada, o ecrã e o servidor não oferecem nem aceitam valores novos numa escrita, mas uma
cópia v57 restaura-se inteira e tudo se lê. Uma cópia v57 continua a ser recusada (`UnsupportedNewer`) por código
anterior, também depois de reverter o código.

`evidence_records[]` — campos novos:

| Campo | Forma | Notas |
|---|---|---|
| `kind` | + `behaviour_observation`, `engagement`, `equipment_unavailable` | Observação comportamental (nunca disciplinar: essa continua a ser `incident`), empenho e equipamento indisponível. Nenhum conta para o acompanhamento dos registos (v15). |
| `homework_status` | + `not_applicable` | O TPC não se aplicava a esse aluno nesse dia: fora do denominador dos relatórios, nunca incumprimento, nunca alerta. «Não verificado» continua a ser a ausência de registo. |
| `unavailability_reason` | `broken`, `not_assigned`, `technical`, `other` ou `null` | Só em `equipment_unavailable`; noutro tipo, ou fora da lista, fica `null`. |
| `quick_phrases` | lista de chaves (até 10) ou `null` | As chaves das frases escolhidas (`QuickPhraseLibrary`), **nunca texto**. Uma chave que não pertence ao tipo do registo cai sozinha. O texto final, já editado, continua em `description`. |
| `lesson_ulid` | ULID ou `null` | A aula de onde o registo partiu. As aulas escrevem-se **depois** dos registos: a ligação faz-se no fim, e só se a aula vier no ficheiro e for da mesma turma. Senão o registo fica sem aula — nunca se adivinha. |
| `materials` | lista `{material_key, label}` (até 20) | Só em `missing_material` e `equipment_unavailable`. `material_key` é uma chave do catálogo (`MaterialCatalogue`) ou `custom:<ulid>`; `label` (1–80) é o rótulo **do momento do registo**, que se copia tal como está. Um material malformado ou repetido cai sozinho. |

**Os materiais viajam com o registo e só com ele.** Escrevem-se quando o registo é escrito como `new`; um
registo `existing`, `conflict`, `deleted` (eliminado no destino depois da exportação) ou `invalid` nunca recebe
materiais do ficheiro — não há materiais órfãos. Um registo eliminado no destino e recuperado por escolha
expressa volta com os materiais que tinha no destino.

`record_material_preferences[]` — `{material_key, label, hidden, position}`: como o exportador organizou o
catálogo **na organização exportada** (ocultos, ordem, materiais acrescentados; `label` só nos `custom:<ulid>`).
Restauro para a **conta que confirma**, na organização de destino, e **só acrescenta**: um material para o qual
a pessoa já tem uma escolha nesse destino fica como está. Uma linha malformada cai sem ruído (é uma preferência
de apresentação). Nunca leva `id`, `organization_id` nem `user_id`.

### Advertência (G2) associada aos factos (mesmo incremento v57)

`evidence_records[]` ganha ainda `severity_scheme`: `null` (o esquema de 2026-08 — o G2 lê-se «Advertência /
Falta de material (G2)») ou `'2026-12'` (o G2 lê-se «Advertência (G2)»). Só numa ocorrência disciplinar
(`incident`); qualquer outro valor, ou um ficheiro ≤56, fica `null` — a leitura histórica. O valor da
gravidade (`g2`…`g6`) nunca muda; só o rótulo.

`evidence_record_consequences[]` — `{consequence_ulid, fact_ulid, created_by_email}`: a advertência (um
`incident` `g2`) e o facto que a motivou (`lateness`, `missing_material`, `homework` `not_done`/`partially_done`
ou `behaviour_observation`), pelos ulids dos dois registos do mesmo ficheiro. Só ids e o autor — nenhum texto,
nenhum nome, nunca `id` nem `organization_id`. Exportam-se só as ligações cujos **dois** registos estão vivos.

**No restauro, uma ligação só se escreve se os DOIS registos forem escritos como `new` neste mesmo restauro** e
passarem as regras do ecrã (`LinkWarningToFacts`): a advertência é `incident` `g2`; o facto é elegível (o
equipamento indisponível nunca); o mesmo aluno (não nulo), a mesma turma, a mesma organização; o facto sem outra
advertência. Caso contrário **cai em silêncio** — nunca um erro, nunca uma escrita parcial — e o resumo da
importação conta-a em `evidence_record_consequences_dropped` (as escritas em
`evidence_record_consequences_created`). Um registo `existing`, `conflict`, `deleted` ou `invalid` nunca recebe
ligações do ficheiro. O autor é a conta que confirma quando o ficheiro diz que foi ela; senão, o autor da
advertência restaurada, ou a conta que confirma quando também esse é desconhecido (a coluna é obrigatória). A guarda de regimes mantém-se: nada do ensino superior entra.

Um ficheiro ≤56 restaura sem ligações e com `severity_scheme` nulo.

## Retificações de classificações (schema v20)

Uma classificação **publicada** não se edita: quando é corrigida, uma linha nova
substitui-a e a antiga fica como história. O par fica ligado nos dois sentidos —
a antiga tem `status = superseded` e `superseded_by`, a nova tem `rectifies` — e
a **vigente** de uma célula (aluno × período × âmbito) é a que não está
substituída. Todos os leitores olham só para essa.

Cada linha de `classifications` ganha cinco chaves, todas `null` quando a linha
não é uma retificação:

| Campo | Forma | Notas |
|---|---|---|
| `rectifies_ulid` | ULID ou `null` | a linha que esta substitui; tem de constar do mesmo ficheiro |
| `rectification_reason` | `entry_error`, `calculation_error`, `review_or_complaint`, `council_decision`, `other` | outro valor ⇒ a linha é recusada |
| `rectification_note` | texto até 1000 caracteres, ou `null` | só existe com os outros quatro |
| `rectified_by_email` | email | o autor, pela mesma convenção de `confirmed_by_email` |
| `rectified_at` | ISO 8601 | quando |

`superseded_by_ulid` já existia e passa a ser usado: é o outro sentido do par.

**Validação** (`ValidateClassificationChains`). O que a base de dados recusa em
MySQL — e a suite, que corre em SQLite, não — recusa-se no ficheiro, antes de
qualquer plano. Cada linha recusada aparece em «Pontos a rever» com o motivo, e
**leva consigo toda a célula**, porque uma cadeia restaurada com um elo a menos é
uma história com um buraco, e uma célula sem a vigente é um aluno sem nota:

- `rectifies_ulid`, `rectification_reason` e `rectified_at` vêm todos ou nenhum
  (a nota e o autor só com eles). O autor **não** faz parte do grupo: uma cadeia
  restaurada sem autor identificado exporta-se com `rectified_by_email = null` e
  tem de poder restaurar-se outra vez;
- `status = superseded` se, e só se, há `superseded_by_ulid`;
- os dois ponteiros apontam para linhas do mesmo ficheiro, da mesma célula, nunca
  para a própria linha; e concordam — se A diz «fui substituída por B», B diz
  «retifico A», e vice-versa. É isto que torna a cadeia **linear** (um
  antecessor, um sucessor);
- sem ciclos; no máximo **uma** linha vigente por célula;
- uma retificação é sempre `published` (ou `superseded`, se foi retificada outra
  vez): é a única coisa que o serviço de retificação escreve.

**Autor.** A autoria de uma retificação segue a regra de todas as outras (0.101.4):
`rectified_by` é a conta a que o email do backup corresponde e, se nenhuma
corresponder, **fica vazio** — o registo mantém-se intacto e nunca é atribuído à
conta que importa, que não fez a retificação. O email do autor original só é
resolvido quando é o da própria conta que restaura (o restauro do próprio
backup). A CHECK `classifications_rectification_complete_check` exige a
referência, o motivo e a data (`rectifies_id`, `rectification_reason`,
`rectified_at`) todos ou nenhum, mas **não** o autor; já o serviço de retificação
grava sempre o utilizador que retifica, nunca nulo. `confirmed_by` e
`overridden_by` das linhas restauradas seguem a mesma regra (vazios quando o
email não se resolve; uma linha `published` sem `confirmed_by` é válida). A
cadeia, os valores, as datas, os motivos e as notas ficam integralmente
preservados. Na pré-visualização aparece «N retificações ficam com «Autor
original não identificado»…», sem nomear o autor nem o seu email (§22.4); o
histórico de uma classificação mostra «Autor original não identificado» nessas
linhas. No resumo, `rectifications_without_original_author` conta-as; o evento de
auditoria `data_import.completed` mantém quem importou como `causer` e leva essa
contagem (`rectifications_without_original_author`), somada também a
`unresolved_author_count`. Associar os autores a outros membros da organização
de destino pelo email é uma melhoria transversal separada, não prevista aqui.

**Restauro** (`WriteClassifications`). As classificações sem cadeia escrevem-se
como sempre. Cada cadeia escreve-se da mais antiga para a mais recente, pela
mesma sequência de `RectifyClassification`, porque a tabela recusa as outras
(uma `superseded` não entra sem sucessora, a sucessora não entra enquanto a
anterior está viva — `classifications_one_live_unique` —, e as duas não entram
uma antes da outra):

1. a mais antiga entra `published`, sozinha e viva, sem ponteiro;
2. (a) passa a `superseded` com o ponteiro a apontar para **si própria** —
   temporário, satisfaz a CHECK e liberta o índice; (b) entra a seguinte, já com
   `rectifies` e os restantes campos da retificação; (c) o ponteiro da anterior passa para a
   seguinte;
3. repete-se ao longo da cadeia. Todas entram `published` menos a última, que
   entra com o estado que o backup lhe dava.

No fim confirma-se que nenhuma linha aponta para si própria e que sobra uma só
vigente; se não, a transação inteira desfaz-se (o restauro corre numa).

**Plano.** Uma cadeia só tem lugar se **todas** as linhas forem `new` e o destino
não tiver já uma vigente nessa célula. Senão as linhas `new` passam a `conflict`
(as que já lá estão ficam `existing`): nunca meia cadeia. Reimportar o mesmo
backup não duplica nada.

**O que não muda.** A retenção não apaga classificações (as chaves estrangeiras
são todas `RESTRICT`), e os ecrãs, relatórios e a Folha de Avaliação já leem só a
vigente. Os ficheiros legíveis (Excel) levam a classificação vigente, uma linha
por célula; o histórico só vive no backup.

## Momentos de consolidação e Pautas guardadas (schema v25)

Antes da v25 as Pautas guardadas e os momentos (`assessment_moments`, E08) não
viajavam: num restauro o histórico da Pauta perdia o tipo do momento, a cadeia de
versões, o motivo das retificações e a fundamentação, e as leituras de cada momento
apareciam como entradas soltas. A v25 leva as duas coleções. **São factos: nada é
recalculado, consolidado ou retificado pelo restauro** (ver o princípio no topo).

`evaluation_sheet_exports` (as Pautas guardadas, as de cada momento e as soltas
anteriores a eles) — todas as das turmas que a exportação já abrange:

| Campo | Forma | Notas |
|---|---|---|
| `ulid` | ULID | identidade |
| `class_ulid`, `academic_period_ulid` | ULID | a turma e o período, que têm de vir neste backup |
| `scope` | `period`, `accumulated` | a leitura |
| `interim_assessment_ulid` | ULID ou `null` | tem de constar de `interim_assessments` |
| `adapter`, `moment_label`, `effective_at` | texto, texto, data ou `null` | o título e a data de referência são os do momento |
| `interval_starts_on`, `interval_ends_on` | data, data (ou `null` as duas) | **v28.** O intervalo da leitura de um momento personalizado; as duas juntas, início ≤ fim, e iguais ao `payload.interval`. `null` nas pautas que não são de um intervalo e em todas as de um backup v≤27 |
| `payload_block`, `payload_hash` | texto, sha256 | **o payload NÃO vai nesta linha**: vai numa entrada própria do zip (ver «Onde viaja o payload»), e a linha diz qual. O documento congelado é lido dali, tal como está, e **o hash é verificado** (`CanonicalPayload`, estável face à reordenação do JSON do MySQL): se não coincide, ou o bloco falta, a linha é recusada |
| `exported_with_warnings`, `warning_count` | booleano, inteiro | |
| `exported_by_email`, `exported_at` | email ou `null`, ISO 8601 | autoria |

**Onde viaja o payload.** Cada payload tem dezenas de KB (medido: ~17 KB compacto e ~35 KB
com `JSON_PRETTY_PRINT` para 6 alunos e 5 domínios; ~69 KB e ~135 KB estimados para 28
alunos) e é a coleção que mais pesa. Por isso viaja **fora** de `backup-lapis.json`, em
entradas do zip `pautas-guardadas/001.json`, `002.json`, … em JSON **compacto**: cada
entrada é um objeto `{"<ulid da pauta>": <payload>, …}` e fecha antes de 8 MB (um payload
maior que isso fica sozinho). O leitor (`ReadBackupUpload`) aceita nesse diretório
**só** nomes do padrão fechado `pautas-guardadas/NNN.json` (qualquer outro recusa o
ficheiro), aplica os limites de sempre (entradas, tamanho por entrada, total) e abre
apenas os blocos que as linhas nomeiam. Um ficheiro JSON solto (sem zip) não tem blocos:
as Pautas ficam recusadas. `backup-lapis.json` mantém os metadados, o hash e a fundamentação
dos momentos (`basis`, pequena).

**Nunca transportado**: `id`, `organization_id`, os ids numéricos e o ficheiro
(`file_*`): o Excel de uma exportação não faz parte do backup, por isso uma Pauta
restaurada fica sem ficheiro para descarregar.

**Pauta exportada para o Inovar (`adapter = inovar`) restaurada.** Perde a folha
Excel gerada na altura e **não se regenera**: a grelha do Inovar depende da grelha
que a escola forneceu, da correspondência de linhas (alunos), dos códigos Inovar e
das escolhas do professor naquele momento, e nada disto está no payload congelado;
além disso a geração lê sempre os resultados ATUAIS, pelo que uma folha refeita hoje
não seria a daquele momento. O que fica é a verdade dita: o histórico e a Pauta
aberta mostram «Exportada para o Inovar. A folha Excel gerada na altura não está
disponível (não é incluída no backup). Os resultados guardados continuam
consultáveis e podem ser exportados em Excel do Lapispro.»; o estado passa a
«Exportada para o Inovar» (não «Guardado»), o botão «Grelha do Inovar» não aparece e
o download do ficheiro dá 404. As exportações CSV/Excel do Lapispro, lidas do payload,
continuam disponíveis.

`assessment_moments`:

| Campo | Forma | Notas |
|---|---|---|
| `ulid`, `class_ulid`, `academic_period_ulid` | ULID | o período pode ser `null` |
| `kind`, `origin` | enums | `interim`, `period_final`, `year_final`, `custom`; `evaluation_sheet`, `inovar_export`, `interim_assessment`, `classification_publish` |
| `label`, `reference_date`, `interval_starts_on`, `interval_ends_on` | texto até 200, datas | |
| `period_sheet_ulid`, `accumulated_sheet_ulid`, `interim_assessment_ulid` | ULID ou `null` | **ou** as duas pautas e nenhuma intercalar, **ou** a intercalar e nenhuma pauta; a origem `interim_assessment` ⇔ intercalar. Têm de constar do mesmo ficheiro |
| `assessment_profile_version_ulid` | ULID ou `null` | a versão do perfil. Entra na exportação mesmo que já não seja a atual da turma |
| `basis`, `basis_hash` | objeto, sha256 | a fundamentação. **Hash verificado** como o das pautas |
| `version`, `root_ulid`, `rectifies_ulid` | inteiro, ULID/`null` | a cadeia |
| `rectification_reason` | texto ou `null` | texto do professor: viaja, como os motivos das retificações de classificações; nunca aparece nas razões da pré-visualização nem na auditoria |
| `status`, `superseded_at` | `valid`/`superseded`/`annulled`, ISO 8601 ou `null` | coerentes entre si (`superseded_at` só no substituído) |
| `annulled_at`, `annulled_by_email`, `annulment_reason` | ISO 8601 ou `null`, email ou `null`, texto ou `null` | **v26.** Só no estado `annulled` (data e motivo obrigatórios; o autor resolve-se como `confirmed_by_email`); ausentes num backup v25 |
| `synthesis`, `synthesis_hash` | objeto, sha256 (ou `null` os dois) | **v27.** A avaliação contínua do Quadro Síntese congelada no final do ano. Ambos ou nenhum; só em `year_final`; **hash verificado** sobre o conteúdo relido (nada se recalcula); ausentes num backup v≤26 |
| `confirmed_by_email`, `confirmed_at` | email ou `null`, ISO 8601 | autoria |

**Validação** (`ValidateAssessmentMomentRows`). Cada linha é recusada por si
(chaves em falta, enums, datas, hash que não coincide), com uma frase fixa e sem
repetir texto do professor. As cadeias são julgadas **por inteiro** e recusadas
**por inteiro**: uma retificação aponta para a versão imediatamente anterior, do
mesmo ficheiro, da mesma turma, período e tipo, que consta como substituída; cada
versão tem no máximo um sucessor; uma substituída tem sucessor; **exatamente uma
versão válida por cadeia** — ou, numa cadeia anulada, **uma só versão anulada, que é a
última, e nenhuma válida**; e uma pauta ou intercalar pertence a um só momento.

**Restauro** (`BuildAssessmentMomentsPlan`, `WriteEvaluationSheetExports`,
`WriteAssessmentMoments`): só `INSERT`, na transação do restauro, depois das
avaliações intercalares, da raiz para as retificações.

| Situação | Classificação |
|---|---|
| Mesmo `ulid` na conta e mesma fundamentação | `existing`. **Nada é reescrito, mesmo que o estado seja outro** (válido no ficheiro e substituído na conta porque foi retificado depois da exportação): fica a versão da conta. Nunca se ressuscita uma versão substituída nem se cria uma segunda versão válida |
| Mesmo `ulid`, outra fundamentação ou outra turma | `conflict` |
| Turma, período, pauta ou intercalar que não são restauráveis, ou que já pertencem a outro momento da conta | `invalid` (ou `conflict`), e **toda a cadeia** com ele |
| Cadeia de que a conta já tem alguma versão | as que a conta não tem são `conflict`: a cadeia da conta nunca é completada a partir de um ficheiro |
| Cadeia que a conta não tem, completa | `new`, com os estados do ficheiro |
| `ulid` de outra organização | clone com `ulid` novo; reimportar reconhece-o pela turma, fundamentação e versão |

Uma Pauta de um momento só se restaura com ele (senão ficava uma entrada solta
num histórico que tem o cabeçalho). **Vale também quando o momento vem no ficheiro
mas é recusado** (fundamentação adulterada, cadeia partida…): as suas Pautas ficam
`invalid`. Só entra solta uma Pauta a que nenhum momento do ficheiro aponta (as
anteriores aos momentos). Num restauro cuja conta já tem o momento, as Pautas novas
do ficheiro que lhe pertencem também não entram. Depois de escrever, confirma-se que cada cadeia criada tem
exatamente uma versão válida; se não, a transação desfaz-se. A versão do perfil
resolve-se por `ulid` (a do ficheiro ou uma que a conta tenha); se não existir fica
`null` — a coluna é anulável e `basis` guarda a identificação textual.
Os momentos não têm
eliminação lógica e não entram nos domínios recuperáveis.

**Autoria.** Segue a regra geral ([Autoria](#autoria)): `exported_by` e
`confirmed_by` só ficam preenchidos quando o email é o de quem confirma a
importação. Caso contrário **ficam vazios** (migração
`2026_12_04_000100_let_a_restored_sheet_or_moment_keep_an_unresolved_author`, que
os torna anuláveis; `down()` recusa-se enquanto houver nulos) e a interface diz
«Autor original não identificado» onde dizia quem confirmou. O resumo conta-os em
`records_without_original_author`.

**Auditoria.** Um só `data_import.completed`, que ganha `assessment_moments_created`
(a contagem). Nenhum evento por momento.

**Dimensão e omissão por tamanho.** A exportação **nunca gera um ficheiro que o
importador recuse**. Antes de fechar o zip soma o tamanho descomprimido de tudo
(com os blocos) e confronta-o com os limites do próprio leitor (as constantes
públicas de `ReadBackupUpload`: 50 MB no total, 20 MB por entrada, 500 entradas;
`lapis.backup.*` só os pode baixar, para os testes). Se passassem, **omite as duas
coleções por inteiro** (Pautas guardadas e momentos: nunca meia cadeia, nunca pautas
sem momento), não grava os blocos, marca-o no manifesto — `evaluation_sheets_omitted:
true` e `evaluation_sheets_omitted_reason: "size"`; ausentes/`false` caso contrário —,
deixa de listar as duas capacidades e di-lo numa frase do `README.txt`. O importador lê
o ficheiro sem erro, restaura tudo o resto e a pré-visualização diz que «o histórico das
pautas guardadas e dos momentos de consolidação não vinha neste ficheiro». Estimativa
(6 turmas × 3 unidades × 4 gravações × 2 pautas = 144 pautas de 28 alunos): ~10 MB
compactos, em 2 blocos, contra ~19 MB com `JSON_PRETTY_PRINT` e tudo no mesmo ficheiro.
O limite de 20 MB do ficheiro **carregado** (comprimido) não é afetado.

**A omissão nunca passa por cópia integral.** Fica registada no próprio pedido
(`data_exports.evaluation_sheets_omitted`, `false` por omissão): o aviso ao gerar
(«este ficheiro NÃO inclui o histórico das pautas guardadas nem dos momentos de
consolidação…»), a lista de exportações (junto do ficheiro em causa), o `README.txt`,
a pré-visualização do restauro e o ecrã de «Importação concluída» dizem-no. Esses
dados continuam na conta de origem.

**Rollback.** Ver [assessment-moments-recovery.md](assessment-moments-recovery.md).

### Momentos anulados (schema v26)

A v26 leva o estado `annulled` dos momentos (ver [domain-model.md §10.8](domain-model.md)):
`annulled_at`, `annulled_by_email` e `annulment_reason`, o texto escrito pelo professor
(viaja como o motivo de uma retificação e nunca aparece na auditoria nem nas razões da
pré-visualização). Uma cadeia anulada restaura-se **inteira**, com as versões substituídas
e a anulada, e **sem nenhuma versão válida**; a invariante verificada depois de escrever
passa a ser «uma versão válida, ou uma só anulada». **Autoria**: `annulled_by` resolve-se
exatamente como `confirmed_by` — só fica preenchido quando o email é o de quem confirma a
importação; senão fica vazio e a interface não nomeia ninguém. As fundamentações v2 (bloco
`rectification`) restauram-se como qualquer outra: o hash verifica-as, e as v1 continuam a
aceitar-se. Um backup v25 não tem estes campos: lê-se como «sem anulações».

### Avaliação contínua do final do ano (schema v27)

A v27 leva, em cada momento `year_final` que a tem, `synthesis` e `synthesis_hash`
(ver [domain-model.md §10.8](domain-model.md)). O documento é versionado
(`version: 1`) e só tem cópias literais: `weights_declared`; `units[]`
(`label`, `weight_percent`); `domains[]` (`name`); e `students[]` com
`enrollment_id`, `class_number`, `name`, a leitura global — `value`, `proposal`,
`level` (`code`, `label`), `decision` (`status`, `level`, `value`) e `units[]`
(`label`, `weight_percent`, `value`, `counted`) — e `domains[]` com a mesma
leitura por domínio. O restauro **só insere**: valida que os dois campos vêm
juntos, que o momento é um final do ano e que o hash confere com o conteúdo
relido; senão o momento (e a sua cadeia) não se restaura, com a razão na
pré-visualização. A síntese viaja com os momentos: se estes forem omitidos por
tamanho, vai com eles (tudo ou nada). Um backup v26 não a tem e lê-se como «sem
avaliação contínua guardada».

### Intervalo personalizado (schema v28)

A v28 leva, em cada pauta guardada, `interval_starts_on` e `interval_ends_on` (datas
`Y-m-d`, ou `null` as duas nas pautas que não são de um intervalo — todas as das v≤27). O
restauro **só insere** e valida, sem recalcular:

- as duas datas vêm juntas, com início ≤ fim, e **dizem o mesmo que o conteúdo
  congelado** (`payload.interval.starts_on` / `ends_on`); um payload que diz intervalo
  com as colunas vazias, ou o inverso, recusa a pauta (e, com ela, o momento);
- um momento cujas pautas são de um intervalo é `custom`, tem **o mesmo intervalo** que
  elas (as duas pautas coincidem entre si), e a data de referência é a data final; se
  não, a **cadeia** do momento não se restaura, com a razão na pré-visualização.

A validação que sempre houve das datas do intervalo do momento (início ≤ fim) mantém-se e
passa a aceitar intervalos que não são o do período, mas só em momentos `custom` com
pautas de intervalo. As pautas e os momentos que não são de um intervalo restauram-se como
sempre.

### Histórico anterior à consolidação (schema v29)

A v29 aceita, em `assessment_moments[].origin`, o valor `legacy_conversion` (rótulo «Histórico anterior à
consolidação»). Um momento assim **só existe como cabeçalho** de um registo que já existia — não leva
conteúdo próprio, e o restauro **só insere** e valida, sem recalcular nem converter:

- **conteúdo:** exatamente uma pauta e nenhuma intercalar, ou só a intercalar. Nunca as duas pautas, e
  a pauta consta na coluna da sua leitura (`period_sheet_ulid` se o âmbito é o período, `accumulated_sheet_ulid`
  se é o acumulado; a outra é nula e nunca se captura depois). As outras origens continuam a exigir as duas
  pautas, ou a intercalar (`assessment_moments_content_check`);
- **versão e tipo:** versão 1, sem retificação, nunca `year_final`; uma retificação de um momento convertido é
  um momento novo de origem `evaluation_sheet` ou `interim_assessment`;
- **fundamentação** (`basis`, com o hash verificado como sempre): `legacy: true`, `profile: null`,
  `unrecorded` (códigos do que não ficou registado: `profile_and_rules`, `accumulated_reading` ou
  `period_reading`, `interval`) e `derivation` (de onde veio o que o registo não dizia: `kind`,
  `reference_date`, `interval`; um registo guardado antes da 0.214.0 pode ainda trazer `formal_kind_not_assigned`, que a leitura tolera). O `content` leva o ulid, a versão e
  o hash do conteúdo como nos momentos nativos;
- **autoria e instante** são os do registo original (`exported_by` / `exported_at` da pauta, `created_by` /
  `created_at` da intercalar); a autoria segue a regra de todas as coleções (nunca quem importa).

Depois de um restauro bem-sucedido, a aplicação corre a conversão sobre a organização de destino: as Pautas e
intercalares soltas que o ficheiro trouxe (um backup ≤ v28 não tem momentos) ficam integradas como
`legacy_conversion`, e um registo que já pertence a um momento (também um que veio no mesmo ficheiro) nunca se
converte outra vez — restaurar de novo não duplica nada. Uma falha da conversão não falha o restauro; corre-se
depois com `php artisan lapis:assessment-moments:convert-legacy`.

## Registos eliminados no destino e recuperação expressa

Um registo que o destino **eliminou depois da exportação** (eliminação lógica)
nunca é `new`: o `ulid` é único na tabela inteira, eliminados incluídos, e um
`INSERT` com ele fazia falhar a importação toda (issue #61). Vale para
`evidence_records`, `interventions`, `instruments` e `assessment_profiles` (os
modelos com `SoftDeletes` no âmbito; o Caderno da turma já o tratava). O plano lê
também os eliminados da organização de destino — e só dessa —, por `ulid` e,
quando o `ulid` vem de outra organização, pela chave de negócio (um gémeo vivo
ganha ao eliminado). Num perfil de avaliação a identidade (ano, disciplina, nome)
verifica-se sempre, porque o índice único também conta os eliminados.

| Classificação | Significado |
|---|---|
| `deleted` | Eliminado no destino; continua eliminado. Linha de topo: `recoverable`, `recovery_label`, `recovery_blocked_reason`. Linha herdada (`inherited: true`): filha de um registo eliminado — grupos, itens, alocações, pontuações, observações e comentários de um elemento; revisões de uma estratégia; versões e pesos de um perfil. |
| `recover` | Eliminado e escolhido para recuperar, e recuperável. Conta como presente no destino para tudo o que depende dele. |

**A recuperação é opção expressa, desligada por omissão.** Recuperar é repor o
registo **tal como estava quando foi eliminado** (`restore()`): nada do ficheiro
se sobrepõe, não se cria duplicado, o `ulid` e o autor mantêm-se. As filhas
comportam-se como as de um pai que já existia: as que lá estão ficam
`existing`/`conflict`; as que faltam e o ficheiro tem voltam como `new`. Não toca
em classificações, no histórico de retificações nem em versões de perfil.

Só se recupera o que se podia eliminar e voltar a ter. Bloqueado ⇒
`recoverable: false` com o motivo, e nunca se executa:

- registo pedagógico, estratégia e elemento: o ator leciona a turma (a mesma
  autorização de editar a turma), a turma existe e, se há inscrição, também;
- trabalho de casa: não pode haver já uma marcação atual do mesmo aluno nesse dia;
- perfil de avaliação: o ator é o responsável da organização de destino e não
  existe um perfil atual com a mesma identidade.

O rótulo de um registo pedagógico («tipo · data · turma · aluno») lê-se do registo
**no destino**, só a quem leciona a turma; a outros sai neutro, sem conteúdo.
Nunca a descrição livre.

**Coerência entre pré-visualização e execução.** O plano devolve um `fingerprint`
(sha256 do plano base — por domínio e linha: `ulid`, classificação,
`recoverable` — sem as linhas de validação). `POST data-imports/{ulid}/confirm`
aceita `plan_fingerprint` e `recover` (`evidence_records`, `interventions`,
`instruments`, `assessment_profiles`: listas de `ulid`). O executor volta a
construir o plano base dentro da transação e dos bloqueios: se o fingerprint já
não coincide, ou se algum `ulid` escolhido já não sai `recover`, recusa
(«Os dados desta conta mudaram desde a análise do backup…»), não grava nada e a
importação continua confirmável. Com seleção, o fingerprint é obrigatório; sem
seleção nem fingerprint o comportamento é o de sempre. O resumo ganha
`evidence_records_recovered`, `interventions_recovered`, `instruments_recovered`
e `assessment_profiles_recovered`. Uma linha `conflict` cujo registo existe com
dados diferentes leva `changed: true` (subconjunto de `conflict`). A versão do
esquema não muda: nada disto altera o ficheiro exportado.

## Perfis de avaliação ainda não utilizados (issue #190)

Até à 0.205.0 só viajavam os perfis ligados a uma versão **em uso** (turma,
classificação ou modelo de autoavaliação do exportador). Um perfil que nenhuma
turma usava ficava fora do ficheiro: um restauro numa conta vazia não o
repunha e, se fosse eliminado, nunca aparecia para recuperar.

Regra de seleção, em `GenerateDataExport`:

- **Quem exporta é o responsável da organização** (`User::owns()`, o que inclui
  todas as contas pessoais): entram **todos os perfis atuais da organização**,
  utilizados ou não, com **todas** as versões (rascunho, ativa, substituída,
  retirada) e tudo o que as versões referenciam — pesos de domínio, períodos
  (mesmo de um ano letivo sem turmas no ficheiro), escala e níveis, domínios,
  disciplina e ano letivo. É a mesma pessoa que cria e altera perfis e a única
  que os recupera (0.204.0). A definição final de «exportação autorizada»
  continua por decidir (product-direction §5.4); esta é a leitura conservadora.
- **Quem exporta é um membro que não é responsável** de uma organização
  institucional: como antes, só os perfis em uso no que lhe pertence.
- **Os perfis eliminados não passam a viajar por esta regra**: um perfil
  eliminado e nunca utilizado é lixo que o professor deitou fora. Um perfil
  eliminado de que uma turma ainda usa uma versão (rascunho; só um pedido forjado
  o consegue, e já não se cria nem se elimina assim) também não viaja: a turma sai
  sem perfil, e a exportação nunca falha por isso. Nunca viajam perfis de outra
  organização.

**A versão do esquema não sobe (continua v24).** São mais linhas das coleções que
já existem, no mesmo formato (`assessment_profiles`, `assessment_profile_versions`,
`profile_version_domains`, `profile_version_periods` e as referências que já
levavam); nenhum campo novo e nenhuma semântica que um leitor v24 interpretasse
mal — já aceitava versões e perfis sem turmas. Um backup anterior, sem estes
perfis, importa exatamente como antes.

No restauro um perfil não utilizado comporta-se como qualquer outro: numa conta
vazia é criado, com as versões e os estados como factos (`is_current` só se
repõe num perfil criado); já existente ⇒ `existing`/`conflict` pelas regras de
sempre, sem duplicar perfis nem versões (identidade por `ulid` e, em
alternativa, ano, disciplina, escalões e nome); eliminado depois da exportação ⇒
`deleted`, recuperável só por escolha expressa do responsável. **Restaurar nunca
aplica uma versão a uma turma nem ativa nada**: nenhuma turma muda de versão por
causa de um restauro.

## Dívida futura (fora do âmbito desta fatia, de propósito)

- Restauro de `ReportTemplate`/`ReportLibraryEntry` — hoje um relatório
  finalizado é autossuficiente (`template_snapshot`), pelo que isto só
  importaria para permitir gerar **novos** relatórios a partir de um modelo
  restaurado, não para reler os já finalizados
- Ligação ao `calculation_snapshot_id` histórico de uma classificação — a
  decisão em si restaura-se; o encadeamento de auditoria da execução de
  cálculo que a propôs, não
- `enrollment_instrument_applicability` (exceções à regra derivada de
  inscrição tardia) — sem nenhum ponto de escrita na aplicação (verificado na
  v62); não é exportada
- Fotografias e logótipo: só se acrescentam (uma fotografia existente não é
  substituída pela da cópia)
