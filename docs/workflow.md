# Workflow — desenvolvimento assistido por IA

Como o Lapispro é construído: um loop por *slice* vertical, uma equipa de agentes,
e o Codex usado ativamente. Portável — vive no repo, não na config de uma pessoa.

## O loop por slice vertical

Cada funcionalidade entra do fundo ao topo, uma fatia de cada vez:

```
migration → model (+ enum) → policy → service → controller → routes →
Vue (Index/Show/Edit) → testes → composer ci:check → verificação no browser →
avaliação de usabilidade (nível N0–N2) → memória → commit
(versão + changelog: na integração na main, pela coordenação)
```

**Usabilidade** é critério de aceitação ([`PRINCIPIOS-DO-LAPISPRO.md`](PRINCIPIOS-DO-LAPISPRO.md)
§4–§5). Cada PR indica o nível N0–N2 e, se for N1/N2, leva parecer de
usabilidade do revisor; o percurso no browser com conta nova corre em cada
lote de integração. Procedimento em [`usabilidade.md`](usabilidade.md).

Exemplo real (Intervenções, §14): `create_interventions_tables` →
`Intervention`/`InterventionReview` + `InterventionStatus`/`InterventionEffectiveness`
→ `InterventionController` (index/show/store/update/addReview/destroy) → rotas
`module:interventions` → `interventions/{Index,Show}.vue` → `InterventionTest`
(6 testes) → `ci:check` → browser (criar → Nova → Em curso) → `0.14.0` + CHANGELOG
→ commit. Uma fatia = um commit coeso, sempre com a suite verde.

Regra de ouro: **um slice fecha só com `composer ci:check` verde**. A versão
(`config/app.php`) + `CHANGELOG.md` sobem na integração na main, pela
coordenação; as PR de frente abrem sem versão (`PRINCIPIOS-DO-LAPISPRO.md` §13).
O exemplo acima é anterior a esta regra.

### Porque é que o `ci:check` não corre o Prettier

`npm run format:check` esteve na cadeia desde o início e **nunca passou uma
única vez**. O `.prettierrc` veio do scaffold no primeiro commit (`ff50d32`,
`printWidth: 80`) e nunca foi revisto; nenhum ficheiro deste projeto foi alguma
vez escrito pelo Prettier. Ficheiros criados num só commit e nunca mais tocados
continuam a falhar, o que mostra que não é deriva — é que a ferramenta nunca
correu.

Medido a 2026-08-15, sobre `resources/`:

| `printWidth` | ficheiros que falham | churn se formatasse |
|---|---|---|
| 80 (declarado) | 46 | +4075 / −926 |
| 120 (estilo real) | 88 | +1988 / −2282 |

**Nenhuma largura resolve**, porque o Prettier reimprime a partir da AST: código
escrito à mão praticamente nunca coincide com o que ele produziria, seja a que
largura for. A 120 fica pior do que a 80, porque passa a juntar linhas que hoje
estão partidas.

Decisão: o gate sai da cadeia. O estilo continua a ser verificado — o
`eslint.config.js` mantém as regras `@stylistic` (chavetas, linhas em branco
entre instruções) e o `eslint-config-prettier` continua a desligar o que
colidiria com o Prettier caso alguém o volte a adotar. `npm run format` e
`npm run format:check` continuam a existir para quem os quiser correr à mão.

Adotar o Prettier a sério continua a ser uma opção legítima: custa um commit
isolado de ~46 ficheiros e passa a ser enforçado. Não é o que está feito.

## A equipa (`.claude/agents/`)

| Agente | Modelo | Quando |
|---|---|---|
| `explorer` | Haiku | Levantar contexto antes de escrever — localizar ficheiros, referências, dependências. Read-only. |
| `architect` | Opus | **Antes** de decisões estruturais, migrações importantes, causa de erro não-óbvia. Read-only. É o único Opus — usa com moderação. |
| `codex-rescue` | Codex (plugin) | **Implementer por defeito.** Delegação automática do trabalho de implementação, sem esperar por pedido explícito nem por ficar preso duas vezes. |
| `implementer` | Sonnet | Fallback do `codex-rescue` — só quando este não está disponível, falha, ou a tarefa é demasiado pequena/trivial para justificar a delegação. |
| `reviewer` | Sonnet | **Depois de cada slice não-trivial**, antes de fechar. Revisão adversarial independente. Read-only. |

**Sem Fable neste projeto** — `architect` fica em Opus e `reviewer` em Sonnet,
independentemente de como a config global ou o guia externo posicionem o `fable`.

Regra de delegação: `explorer` para contexto → `architect` **só** se a mudança for
estrutural → `codex-rescue` para o código (fallback: `implementer`) → `reviewer`
antes de fechar. Depois da revisão, corrige autonomamente os problemas relevantes.

Porque o `reviewer` importa: numa sessão real apanhou um **bypass de autorização
cross-turma** (publicar uma turma publicava as classificações confirmadas de outra
turma do mesmo ano letivo), uma **pré-visualização de migração que "mentia"**
(mostrava alterações em notas congeladas que a migração deixa intactas), e
**lacunas de concorrência** (escritas cegas sem `lockForUpdate`). O domínio (dados
de menores, tenancy, rastreabilidade) não perdoa — a revisão é obrigatória.

## Codex — usar e abusar

O Codex **não** é o último recurso "só quando encravado". É o **implementer por
defeito**: o trabalho de implementação delega automaticamente ao `codex-rescue`,
e o `implementer` (Sonnet) fica como fallback. Além disso, continua a ser um par
ativo:

- **Segunda implementação** em paralelo à do Claude, para comparar.
- **Diagnóstico independente** antes de uma decisão difícil.
- **Revisão cruzada** de uma fatia já feita.

Dois caminhos:

```bash
# CLI direto (arranca no repo; lê o AGENTS.md)
codex

# a partir do Claude Code, o subagente:
#   agentType: codex:codex-rescue
```

**Caveat Windows:** o sandbox do Codex é instável a **escrever** — se o Codex não
conseguir aplicar uma alteração, lê o diagnóstico dele e aplica o fix no Claude.
Isto é sobre fiabilidade de escrita, não motivo para reservar o Codex para
emergências.

## Verificação no browser (após mudança de UI)

Padrão usado em todas as fatias:

1. Chrome com debugging: `chrome --remote-debugging-port=9222 --user-data-dir=<tmp>`.
2. MCP `chrome-devtools`: `navigate_page` → login demo (`ana.martins@lapis.test` / `password`).
3. Navegar para a página; `take_snapshot` para os uids; `fill`/`click` nos inputs Vue.
4. `take_screenshot` para confirmar; `list_console_messages` (erros/warns) deve vir limpo.

## Testes e armadilhas de ambiente

**Local corre SQLite in-memory; a CI corre MySQL 9.7.** SQLite **não** valida CHECK
constraints, colunas geradas nem comprimentos de VARCHAR — a CI é a rede de
segurança. Armadilhas já vividas (todas reais):

- `addCheck()` nas migrations só corre em MySQL/MariaDB (guardado por `getDriverName()`).
- Palavra reservada MySQL (ex.: `trigger`) numa coluna precisa de backticks no CHECK.
- **VARCHAR curto demais para o próprio valor** — `filled_by VARCHAR(16)` rejeitava
  `'teacher_interview'` (17 chars) em MySQL; SQLite deixava passar. Confere os
  comprimentos contra os valores dos enums/CHECK.
- `whereKey($ulid)` coage a string para `int` numa coluna id — resolve ULID sempre
  por `where('ulid', $x)`.
- Relação em cache após update de FK: `$class->update(['..._id' => $v])` não recarrega
  `$class->profileVersion`; usa `setRelation()` antes de reusar.
- `pluck('valor', 'coluna_enum')` rebenta se a coluna-chave tem cast enum — usa
  `mapWithKeys(fn ($row) => [$row->status->value => ...])`.
- `npm run build` corre `php artisan wayfinder:generate`: um **parse-error PHP em
  qualquer ficheiro** faz o build falhar com um `RolldownError` críptico — diagnostica
  com `php artisan wayfinder:generate --with-form`.
- Páginas Vue **novas** precisam de `npm run build` antes de os testes de Inertia as
  resolverem (senão "Not a valid Inertia response").

Antes de fechar algo com CHECK/colunas geradas: confia na CI (MySQL) ou corre um
`migrate:fresh` real contra a BD MySQL local (`base`, :3306).

### Ferramentas de teste que mentem em silêncio

- **`php artisan test --profile` não mede nada.** O Collision retira o
  `--profile` dos argumentos antes de o wrapper `laravel/pao` o ler, e o pao só
  liga o colector se o vir lá. A opção corre sem erro e devolve resultados sem
  perfil nenhum — quem procurar os testes lentos não recebe nada e não percebe
  porquê. Usar **`PAO_DISABLE=true php artisan test --profile`**. Sem isto
  mede-se por amostragem e conclui-se mal: a suite parecia não ter ponto quente
  e tinha o `DemoDataSeeder` a correr **uma vez por teste** em 63 ficheiros
  (37 s num só, ~7% da suite inteira).
- **`--filter` a correr em paralelo com `npm run build` parte testes de
  Inertia.** O build troca os hashes dos assets a meio, e qualquer teste que
  renderize um blade com `@vite`/`@fonts` falha com `ViteException: Unable to
  locate file in Vite manifest` — uma falha que não tem nada a ver com o
  código em causa. Build e phpunit correm **em série**, nunca ao mesmo tempo.
- **`php artisan test | tail -1` devolve o código de saída do `tail`.** Uma
  suite vermelha passa por verde. Ler o JSON (`result`), não o exit code de um
  pipeline.
- **Um teste pode estar verde por nunca ter corrido.** Três ficheiros
  `*MysqlGuaranteesTest` estavam presos atrás de `*_MYSQL_SCRATCH=1`, variáveis
  que a CI não definia: 15 testes escritos precisamente para provar o que o
  SQLite não prova, verdes por ausência desde sempre (corrigido em 0.131.0).
  Ao ver um `skipped`, perguntar **porquê** — e se a condição que o salta
  alguma vez é falsa em algum ambiente.

## Versão, changelog, memória

- Na integração na main, a coordenação incrementa `config/app.php` `version` (semver pré-1.0) **e** `CHANGELOG.md`. As PR de frente abrem sem versão (`PRINCIPIOS-DO-LAPISPRO.md` §13).
- Guarda decisões técnicas, armadilhas e feedback do utilizador em memória (não código efémero).

## Duas sessões, uma working tree — não

A 2026-09-03 duas sessões de IA trabalharam no mesmo checkout e o dia inteiro
foi a prová-lo: duas releases numeradas 0.112.0 (uma já em produção quando a
segunda chegou ao `origin`), commits retidos horas para não fotografar edições
alheias a meio, e um pacote de deploy que só não saiu de uma árvore suja
porque o `lapis:build-package` recusa e obrigou a um worktree limpo.

A regra: **cada sessão paralela trabalha no seu `git worktree`**
(`git worktree add ../LAPIS-b main`), e o número de versão escolhe-se **depois
do último `git fetch`** — nunca antes do trabalho. Quando um commit já está em
produção, a reconciliação é **merge, nunca rebase**: o
`lapis:release-check --expect-commit` compara contra o hash, e reescrever a
história deixa produção a apontar para código que já não existe.
