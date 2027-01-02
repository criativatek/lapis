# Gestão de funcionalidades (Backoffice)

`/admin/features`, só para administradores da plataforma. Diz o que existe, o que está disponível
nesta instalação e o que está à espera. **Não liga nem desliga nada**: as alterações fazem-se nas
páginas de gestão que já existem, no servidor ou no código.

## Duas fontes, que não se sobrepõem

| O quê | Onde | Quem escreve |
|---|---|---|
| Descrição e condições de cada funcionalidade | `resources/feature-catalog/catalog.json` (repositório) | quem desenvolve, na mesma PR |
| Situação, responsável, próximo passo, reapreciação, justificação, notas | tabela `feature_followups` | administradores, no Backoffice |
| Estado efetivo | **não se grava**: calcula-se a cada pedido | `App\Support\FeatureCatalog\FeatureStatusResolver` |

O repositório é público: no catálogo só entra **o que existe no código da aplicação**, sem
decisões, responsáveis, motivos internos, valores de configuração nem identificadores de contas.

## O que não pode estar no repositório

Ideias, estudos, trabalho por integrar, motivos e decisões pendentes carregam-se de um ficheiro
local, que não se versiona:

```
php artisan lapis:feature-catalog:import-followups <ficheiro.json> --author=<email de administrador> [--dry-run] [--overwrite]
```

```json
{"version": 1, "features": [
    {"id": "id-do-catalogo", "decision_state": "awaiting_decision", "reason_category": "product", "next_step": "…"},
    {"id": "id-novo", "name": "…", "area": "…", "description": "…", "development": "study"}
]}
```

Campos: `decision_state`, `reason_category`, `reason`, `owner_label`, `priority`, `next_step`,
`review_on`, `notes` (os mesmos valores do ecrã) e, só para o que não está no catálogo, `name`,
`area`, `description`, `development`. Tudo ou nada: um erro em qualquer entrada não grava nenhuma.
Sem `--overwrite`, o que já tem registo não se toca.
Um campo vazio (`""`, ou só com espaços) é recusado: omite-se ou usa-se `null`. Só o ensaio
(`--dry-run`) dispensa o autor. Com `--overwrite` valida-se o que ficaria gravado: não é possível
deixar uma funcionalidade suspensa ou abandonada sem justificação, e `decision_state` omitido (ou
`null`) mantém a situação gravada. `owner_label` é um papel ou uma equipa, **nunca o nome de uma
pessoa**; do responsável e das notas o trilho guarda só que mudaram. Numa linha cujo `id` já consta do
catálogo, `name`, `area`, `description` e `development` são ignorados. Cada gravação fica no trilho.

Cada alteração ao acompanhamento fica no trilho da plataforma (`admin.feature_followup_updated`),
com autor, data, versão em execução e o antes e o depois.

## Acrescentar ou mudar uma funcionalidade

Uma funcionalidade nova, ou uma condição nova (interruptor, data legal, módulo), acrescenta ou
edita a entrada do catálogo na mesma PR.

Campos: `id` (estável, nunca se reutiliza), `name`, `area`, `description`, `purpose`,
`development` (`integrated` ou `partial`),
`version`, `prs`, `docs`, `depends_on`, `gates`, `route` (marca no código), `teacher`
(`path`, `help_article`, `discovery`: `low`/`medium`/`high`), `manage` (página existente),
`experimental`, `audience` (`all`, `platform`).

| `gates[].type` | Campos | Lê |
|---|---|---|
| `switch` | `config` | interruptor booleano |
| `value` | `config`, `label` | se está definido (nunca mostra o valor) |
| `conclusion_days` | — | `RestrictedConclusion`: zero dias é desligado |
| `all_or_list` | `config`, `list` | aberta a todas, ou só às contas da lista (conta-as) |
| `higher_education_real_data` | — | dados reais do superior: nunca a contas ativadas pelo próprio |
| `legal_date` | `config` | se os textos já vigoram, segundo a aplicação; uma data mal escrita aparece como «data inválida» |
| `higher_education_period` | — | `ExperimentalPeriod` |
| `pilot_sandboxes` | — | organizações de ensaio ativas (só a contagem) |
| `ai_pool` | — | plafond da instituição, como o `AiQuota`: o do plano primeiro, depois o do servidor |
| `github_export` | — | se a exportação de reportes está configurada |
| `ai_engine` | — | IA da plataforma ativa, fornecedor aprovado e credencial |
| `ai_feature` | `use_case` | `AiFeatureSwitches` e `AiUseCase`; nas funções só de demonstração, o piloto (`AiPilot`, só a contagem de contas) |
| `module` com `action` | `module`, `action` | exigência de uma só ação (não fecha; diz-se) |
| `module` | `module` | planos em venda; concessões e exceções (só contagens); no superior, também a ativação pelo próprio |
| `experimental_area` | `area` | `ExperimentalArea`; fechada mas com concessões é piloto |
| `higher_education_conditions` | — | condições do superior publicadas |
| `founder_places` | — | `FounderAvailability` (lugares e prazo) |
| `off_in_code` | — | desligada por uma constante no código (declarado) |
| `unverifiable` | — | «Por confirmar» |

`tests/Feature/Admin/FeatureCatalogTest.php` recusa ids repetidos, dependências, rotas,
documentos, artigos, módulos, casos de uso e chaves de configuração que não existam.

## Estados, por ordem de decisão

Fora da aplicação → Bloqueada no código → Desligada ou sem acesso → Por confirmar → Agendada →
Só na plataforma / Só na demonstração / Contas piloto → Disponível (experimental) → Disponível.

O estado é o da instalação em que a página é aberta.

## O que não entra no catálogo

O que ainda não está no código (ver acima). Os interruptores de contenção (autoavaliação só de leitura, numeração de lições congelada) e o
mecanismo antigo de nova aceitação de termos não são funcionalidades.
