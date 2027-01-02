# Aprendizagens com identidade

O que uma questão avalia deixa de depender só do texto livre `instrument_items.label`. Uma aprendizagem é uma
linha da biblioteca pedagógica (`report_library_entries`) com um `ulid` estável; uma questão associa-se a uma ou
mais, pela identidade e nunca pelo nome.

Atrás da flag `lapis.learnings.enabled` (`LAPIS_LEARNINGS_ENABLED`, desligada por omissão): desligada, as rotas
respondem 404 e a grelha fica como era. Não toca em planos, módulos, limites nem no motor de cálculo; não usa IA.

## Modelo

| Tabela / coluna | Papel |
|---|---|
| `report_library_entries`, `kind` em `LearningKind` (`learning_content`, `learning_competence`, `learning_essential`) | a aprendizagem. `label` é a designação curta (≤200), `body` o texto integral. Os leitores antigos filtram pelos seus tipos e nunca as veem. `descriptor_key` fica `NULL` |
| `user_id` + `organization_id` | dono: a biblioteca é pessoal. Sem dono e sem organização = entrada do sistema |
| `subject_id`, `grade_level`, `domain_id` | só para distinguir homónimas e ordenar o seletor; nunca obrigatórios |
| `parent_id` | hierarquia (tema → aprendizagem → descritor); sem interface nesta entrega |
| `merged_into_id` | junção feita pelo professor, reversível; sem interface nesta entrega |
| `curriculum_source_id`, `official_reference` | só em entradas do sistema, vindas de uma fonte registada em `curriculum_sources` |
| `revision` | sobe quando o que a entrada diz muda (`kind`, `label`, `body`) |
| `restored_from_ulid` | o ulid do ficheiro de onde um restauro a recriou com um ulid novo (o original era de outra organização): um segundo restauro reconhece-a por aqui, nunca pelo nome |
| `library_entry_aliases` | outras designações, só para pesquisa; sem repetidas sem distinguir maiúsculas nem acentos (`ReportLibraryEntry::aliasKey()`), regra da aplicação (sem índice único, que dependeria da collation) |
| `curriculum_sources` | fontes curriculares oficiais (documento, versão, `url`, `document_sha256`); uma revisão é uma linha nova (`superseded_by_id`). Começa vazia |
| `learning_links` | a associação. Alvo: `instrument_item_id`, senão `instrument_group_id`, senão só `instrument_id` (nunca item e grupo ao mesmo tempo, regra da aplicação) |

Regras de `learning_links`:

- **Desassociar nunca apaga**: preenche `removed_at`/`removed_by`. Voltar a associar cria uma linha nova.
  Exceção: retirar a própria questão (ou o elemento) do instrumento apaga em cascata as suas associações,
  como as restantes linhas da questão.
- `entry_label_snapshot` e `entry_revision` guardam o que a associação viu no dia em que foi feita. A entrada é
  `nullOnDelete`: se a biblioteca pessoal sair com a conta, a associação fica com a designação.
- **Várias aprendizagens sem distribuição** (`role` e `share_percent` `NULL`): a questão é evidência partilhada de
  todas e a cotação não se reparte nem se atribui por inteiro a cada uma. Só `role = component` com
  `share_percent` (soma validada pelo professor) daria um valor por aprendizagem; sem interface nesta entrega.
- `origin`: `teacher` (o único escrito nesta entrega), `batch`, `copy`, `accepted_suggestion`.
- CHECK em MySQL sobre `role`, `origin` e `share_percent`. As regras sobre colunas com ação referencial (o alvo,
  `removed_by`) ficam na aplicação: o MySQL não aceita CHECK sobre elas.

Nenhuma migração converte `label` em associações: o retroativo é sempre um gesto do professor.

## Leitura e escrita

- `ReportLibraryEntry::learningsVisibleTo($user)`: as do próprio na organização corrente e as do sistema. As de
  colegas nunca.
- `LearningLibraryController` (biblioteca, `/aprendizagens`) e `InstrumentLearningLinkController`
  (`PUT /instruments/{instrument}/items/{item}/aprendizagens`, JSON). Associar exige `assess` na turma, como o
  «Conteúdo»; o elemento anulado recusa; nenhuma escrita numa sessão de suporte.
- `ItemLearningLinks::sync()` só retira associações que quem grava tinha no ecrã (`seen_links`) e cuja aprendizagem
  vê; o que outro separador ou um colega acrescentou depois fica. As associações a entradas que a pessoa não vê (de
  um colega da turma, ou sem entrada) só saem se vierem em `remove_links`.
- Cópia de segurança: esquema 63 (`learning_entries`, `learning_links`), ver [backup-schema.md](backup-schema.md).
- Encerramento de conta: as aprendizagens da conta pessoal saem; as associações ficam com a designação.

## Como se estende

Tudo o que se segue é aditivo: colunas nulas, tipos novos ou tabelas novas. Nada obriga a reescrever linhas
existentes nem a uma migração destrutiva.

### Outro alvo de associação (p. ex. um parâmetro de rubrica)

1. Tabela própria do alvo, com `ulid` e `organization_id` (p. ex. `rubric_parameters`).
2. Em `learning_links`, uma coluna nova nula `rubric_parameter_id` (FK, `cascadeOnDelete`) e um índice
   `(rubric_parameter_id, removed_at)`. `instrument_id` continua obrigatório quando o parâmetro é usado num
   elemento; se houver alvos fora de um elemento, torna-se `nullable` numa migração aditiva (alterar a coluna para
   aceitar `NULL` não apaga dados).
3. A regra «um só alvo» passa a incluir a coluna nova, na aplicação (como hoje para item e grupo).
4. `LearningBackupRows`/`ValidateLearningRows`/`BuildLearningsPlan`/`WriteLearnings`: um campo `*_ulid` a mais,
   resolvido pelo mapa do alvo, e o esquema sobe um número.

Uma tabela polimórfica (`target_type`/`target_id`) foi evitada de propósito: sem FK, o isolamento por
organização e a cascata ficariam só na aplicação.

### Outro tipo de entrada (p. ex. parâmetro ou critério)

- Um caso novo num enum próprio (p. ex. `CriterionKind::Parameter = 'criterion_parameter'`) e o seu âmbito de
  leitura, como `learningsVisibleTo()`. `kind` é `VARCHAR(24)` sem CHECK: não há migração.
- Os leitores existentes filtram por tipo e não o veem. `parent_id` liga um parâmetro a uma aprendizagem (ou o
  inverso) sem estrutura curricular paralela.
- Níveis de desempenho e descritores de nível ficam em tabelas filhas da entrada (p. ex.
  `library_entry_levels`), não em colunas da biblioteca.

### Versões das entradas usadas

- Hoje: `revision` na entrada e `entry_revision` + `entry_label_snapshot` na associação. Uma alteração sobe a
  revisão e nunca muda o que uma associação antiga registou.
- Quando algum leitor precisar do texto integral de uma revisão antiga (p. ex. uma rubrica aplicada a uma
  avaliação), acrescenta-se `library_entry_versions` (`entry_id`, `revision`, `kind`, `label`, `body`, e o que o
  tipo tiver, como níveis), só de inserção, escrita no mesmo `saving` que sobe `revision`. A chave
  `(entry_id, revision)` já existe em todas as associações; uma coluna nula `entry_version_id` pode ser
  preenchida a partir dela. Limitação conhecida: das revisões anteriores à criação dessa tabela só se conhece a
  designação (`entry_label_snapshot`), não o texto integral.
- Uma utilização que dependa da versão (p. ex. a rubrica usada num elemento) regista a versão na sua própria
  linha, como `learning_links` já faz: mudar o modelo não muda avaliações antigas.

### Evolução longitudinal

A leitura agrega por `entry_id` (a identidade), nunca por `label`, e mostra as associações sem entrada só pela
designação guardada, por elemento, sem as juntar.
