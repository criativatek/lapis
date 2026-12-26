# AGENTS.md — Lapispro

Instruções para agentes de código (Codex, e qualquer ferramenta que leia
`AGENTS.md`). O Claude Code lê `CLAUDE.md`; este ficheiro é o espelho para o
Codex. **Fonte da verdade completa:** `CLAUDE.md` (regras do projeto) e `docs/`.
Lê-os — aqui fica só o essencial para uma sessão.

> A aplicação trata dados de alunos, na maioria menores. Proteção de dados,
> isolamento por organização e rastreabilidade são requisitos estruturais, não
> um polimento final.

## Princípios do projeto — referência obrigatória

> **O documento `docs/PRINCIPIOS-DO-LAPISPRO.md` constitui a referência normativa comum e obrigatória do projeto. Todas as sessões, agentes e subagentes devem consultá-lo e respeitá-lo antes de iniciar qualquer intervenção. A simplicidade de utilização constitui um critério formal de aceitação de cada funcionalidade. Qualquer incompatibilidade entre instruções do projeto deve ser identificada e comunicada antes de uma intervenção que dependa da sua resolução.**

**Codex:** este ficheiro não importa outros. **Abre e lê `docs/PRINCIPIOS-DO-LAPISPRO.md` no início de cada tarefa**, antes de planear ou alterar código. Procedimento de usabilidade (parecer `ACEITAR` · `ACEITAR COM NOTAS` · `CORRIGIR` · `REPENSAR`): `docs/usabilidade.md`. O resto deste ficheiro são instruções operacionais.

## Referências operacionais (cópia do `CLAUDE.md`)

**Design — [DESIGN.md](DESIGN.md) manda na APP autenticada; [.impeccable.md](.impeccable.md) no site público. Ler antes de tocar em UI**

- **Sem rostos identificáveis** nas fotos; nunca crianças. Capturas reais do produto antes de mocks.

| Document | What it is |
|---|---|
| `docs/product-direction.md` | Approved strategic direction (personal + institutional models, authorship, profiles, navigation, setup). Read the matching section before specifying anything in those areas. |
| `docs/product-direction.md` §0 | **Product phase (pre-commercial launch).** Usage, adoption and retention figures are not commercial KPIs and do not set strategic priorities; read before using usage data to justify cutting or pausing a feature. |
| `docs/educacao-especial-referencial-funcional.md` | **Permanent strategic reference for Educação Especial e Inclusão (EE01–EE24).** Read before any work or architectural decision touching special education, inclusion, measures/adaptations, specialised support, collaboration between professionals or pedagogical continuity. A reference, not a rigid spec; never edit the original text. |

## Stack

Laravel 13.20 · PHP 8.4 · MySQL 9.7 em CI/produção, 8.4 no serviço local `base` (porta **3306**) · Vue 3 + TypeScript ·
Inertia · Vite · Tailwind 4 · Fortify · PHPUnit 12 · Pint · Larastan (nível 7).

## Regras de arquitetura (não-negociáveis)

- **Tenancy no container**, nunca na sessão (`App\Support\Tenancy\CurrentOrganization`).
  O global scope **lança** `TenantNotResolvedException` sem tenant — não o tornes um
  fallback para "todas as organizações". Jobs/comandos/seeders/testes entram num
  tenant com `CurrentOrganization::runFor(...)`. **Nunca `exists:` em dados
  tenant-owned** — usa `new BelongsToCurrentOrganization(Model::class)`. Ver ADR-0002.
- **Entitlements em tabelas**, não hardcoded. Rotas com `->middleware('module:x')`.
- **English no código/BD, pt-PT na UI.** Locale `pt_PT`, `Europe/Lisbon`, `utf8mb4_unicode_ci`.
- **ULID** nos URLs (`getRouteKeyName`), nunca ids sequenciais.
- **DECIMAL**, nunca `float`, para o que vira nota.
- Form Requests validam · Policies autorizam · Actions/Services têm os casos de uso · Enums para estados estáveis. Mass assignment opt-in via `#[Fillable]`.
- Nomes descritivos, nunca abreviados (`organization` não `org`).

## Regras de avaliação (§13.3) — não inventar

- **Vazio ≠ zero.** Nunca um valor mágico; usa os estados de resultado explícitos.
- **"Não aplicável" não entra no denominador.**
- **Ingresso tardio** não transforma instrumentos anteriores em zeros.
- **Versão de perfil ativa é congelada**; alterar cria nova versão, o histórico mantém a referência.
- **O professor decide.** O sistema propõe, nunca confirma sozinho.

## Loop por slice (workflow)

`migration → model → policy → service → controller → routes → Vue → testes →
composer ci:check → verificação no browser → commit`. A versão e o `CHANGELOG.md`
sobem na integração na main, pela coordenação; as PR de frente abrem sem versão.
Detalhe completo e armadilhas em **`docs/workflow.md`**. Estado do projeto e o
que falta em **`docs/status.md`**.

## Definition of Done (§30)

Autorização no backend · isolamento por organização considerado · validação no
servidor · estados de erro e loading · **parecer de usabilidade, proporcional à
alteração (`docs/PRINCIPIOS-DO-LAPISPRO.md` §5; `docs/usabilidade.md`)** · sem perda silenciosa de trabalho
(recarregar, «Atrás», outro aparelho, fechar o separador) · testes verdes · Pint e Larastan limpos ·
docs atualizados · sem dados reais nem segredos · migrações reversíveis · impacto
plano/módulo verificado · impacto proteção-de-dados verificado · passos de validação
manual escritos · funciona em Herd/DBngin.

**Verifica sempre com `composer ci:check` antes de fechar.**

## Não fazer sem perguntar (§31)

Trocar a stack · trocar o motor de BD · Docker local · portal aluno/encarregado ·
pagamentos · escolher provedor de IA · **enviar dados identificáveis de alunos para
serviço externo** · alterar composição comercial dos planos · alterar fórmulas de
avaliação · apagar histórico · SSO · pacote de multi-tenancy · redesenhar a
estrutura raiz da UI · **deploy para produção**.
