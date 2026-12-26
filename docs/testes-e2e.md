# Testes no browser (Playwright)

Regressões de ponta a ponta, num Chromium (e, em parte, num WebKit) verdadeiro,
contra a aplicação a correr. Complementam o PHPUnit e o vitest; não os substituem.

## Como correr

```bash
composer install
npm ci
npx playwright install chromium webkit   # só na primeira vez
npm run test:e2e                         # tudo
npm run test:e2e -- grid-exit            # um ficheiro
npm run test:e2e -- --project=webkit     # só o WebKit
npm run test:e2e:ui                      # modo interativo
npm run types:check:e2e                  # tipos dos testes
npm run lint:check                       # inclui tests/e2e
```

Requisitos: PHP (com SQLite) e Node 22.13 ou superior. Se `php` não estiver no
`PATH`, indique-o em `E2E_PHP`. A porta é a 8090 (`E2E_PORT` muda-a). Um
`npm run dev` ativo tem de ser parado primeiro.

O relatório fica em `playwright-report/`; os rastos das falhas em `test-results/`
(`npx playwright show-trace <ficheiro>`). O registo do servidor fica em
`storage/logs/e2e-server.log`.

## Como se prepara o ambiente

`tests/e2e/support/serve.mjs` corre sozinho antes dos testes:

1. escreve um `.env.e2e` (ambiente `e2e`, SQLite em `database/e2e.sqlite`, sessão em
   ficheiro, correio e filas em memória). O `.env` de desenvolvimento não é lido e
   as variáveis da aplicação herdadas da linha de comandos são descartadas;
2. constrói o frontend se não houver build ou se estiver desatualizado
   (`E2E_BUILD=1` força);
3. `migrate:fresh`, `db:seed` e `db:seed --class=E2ESeeder`;
4. gera os ficheiros fictícios de importação e guarda uma cópia limpa da base;
5. serve a aplicação com o servidor embutido do PHP.

A base é reposta a partir da cópia limpa **antes de cada teste**, por isso os
testes não dependem uns dos outros.

## Dados

Só dados sintéticos: o cenário do `DemoDataSeeder` (turma «7.º A», seis alunos
inventados) e duas contas fictícias, cuja palavra-passe está em
`tests/e2e/support/settings.json`. O `E2ESeeder` recusa correr fora dos ambientes
`e2e` e `testing`. Nunca usar dados nem credenciais reais.

As chaves de funcionalidades não são definidas: testa-se o que a aplicação faz por
omissão. Os testes não ligam nenhuma.

## O que cobre

| Ficheiro | O que verifica |
|---|---|
| `grid-exit.spec.ts` | As classificações da grelha preservam-se ao sair («Atrás», «Avançar», menu, «Guardar e continuar», terminar sessão); o que não se pode gravar não sai sem perguntar; uma gravação lenta não inventa conflitos; o foco inicial. O valor é conferido na base de dados. |
| `signed-out-back.spec.ts` | Depois de terminar sessão, «Atrás» não mostra páginas do professor. |
| `roster-import-privacy.spec.ts` | Um colega com acesso à turma recebe 404 na revisão de uma importação alheia (ver, fotografia, confirmar, desistir). |
| `disabled-features.spec.ts` | Sala de Aula, registos da Fase 1 e turma de demonstração não existem por omissão. |

## Porque o WebKit só corre em parte

Só os testes com a etiqueta `@webkit`: os que dependem do histórico do browser e
da saída da página, que é onde os motores diferem. Correr tudo duas vezes quase
duplicava o tempo sem cobrir mais nada.

## Acrescentar um teste

- Criar um `*.spec.ts` em `tests/e2e/` e importar `test` e `expect` de
  `./support/fixtures` (não de `@playwright/test`), para a base ser reposta.
- A sessão da professora já vem iniciada. Um teste que termine a sessão usa
  `test.use({ storageState: signedOut })` e `login(page)`.
- Para navegar como dentro da aplicação (e ficar no histórico), usar `visit()`.
- Confirmar os efeitos no servidor (`support/data.ts`), não só no ecrã.
- Preferir nomes acessíveis (`getByRole`, `getByText`) e os `data-testid` existentes.
- Enquanto a página está a gravar ou a navegar, não fazer pedidos com
  `page.request` (nem `expect.poll` sobre eles): partilham a sessão e consomem o
  *flash* que a aplicação espera. Esperar primeiro pela página; a base de dados
  pode ler-se a qualquer momento.
- Sem esperas fixas, salvo quando o próprio tempo é o que se testa.
- `{ tag: '@webkit' }` quando o resultado depender do motor.

## Limitações

- Ainda **não corre na CI**.
- SQLite e não MySQL: restrições e concorrência específicas do MySQL ficam para o
  PHPUnit na CI.
- Um só trabalhador: o servidor embutido atende um pedido de cada vez.
- O WebKit do Playwright não é o Safari; não há aparelhos táteis nem SSR.
- O cenário usa o ano letivo 2026/2027 e o relógio é o real.
- Ainda não há regressão visual nem verificações de acessibilidade (o
  `@axe-core/playwright` já está instalado para isso). `test:e2e:update-snapshots`
  fica preparado para quando houver imagens de referência.
