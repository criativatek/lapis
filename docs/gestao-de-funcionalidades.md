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

O repositório é público: no catálogo não entram decisões, responsáveis, motivos internos, valores
de configuração nem identificadores de contas.

Cada alteração ao acompanhamento fica no trilho da plataforma (`admin.feature_followup_updated`),
com autor, data, versão em execução e o antes e o depois.

## Acrescentar ou mudar uma funcionalidade

Uma funcionalidade nova, ou uma condição nova (interruptor, data legal, módulo), acrescenta ou
edita a entrada do catálogo na mesma PR.

Campos: `id` (estável, nunca se reutiliza), `name`, `area`, `description`, `purpose`,
`development` (`integrated`, `partial`, `branch`, `prototype`, `study`, `not_started`),
`version`, `prs`, `docs`, `depends_on`, `gates`, `route` (marca no código), `teacher`
(`path`, `help_article`, `discovery`: `low`/`medium`/`high`), `manage` (página existente),
`experimental`, `audience` (`all`, `platform`).

| `gates[].type` | Campos | Lê |
|---|---|---|
| `switch` | `config` | interruptor booleano |
| `value` | `config`, `label` | se está definido (nunca mostra o valor) |
| `days` | `config` | período em dias; zero é desligado |
| `all_or_list` | `config`, `list` | aberta a todas, ou só às contas da lista (conta-as) |
| `legal_date` | `config` | data de entrada em vigor |
| `open_until` | `config` | data de fim; sem data é fechada |
| `ai_engine` | — | IA da plataforma ativa, fornecedor aprovado e credencial |
| `ai_feature` | `use_case` | `AiFeatureSwitches` e `AiUseCase` |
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

Os interruptores de contenção (autoavaliação só de leitura, numeração de lições congelada) e o
mecanismo antigo de nova aceitação de termos não são funcionalidades.

## Ainda por fazer

Histórico de decisões próprio, alertas de esquecimento, diagnóstico por conta, verificação
informativa na CI das configurações sem entrada no catálogo e métricas de adoção agregadas.
