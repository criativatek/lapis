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
npm run test:e2e:visual                  # só as imagens de referência
npm run test:e2e:a11y                    # só a acessibilidade
npm run test:e2e:update-snapshots        # regravar as imagens de referência
npm run test:e2e:ui                      # modo interativo
npm run types:check:e2e                  # tipos dos testes
npm run lint:check                       # inclui tests/e2e
```

Requisitos: PHP (com SQLite) e Node 22.13 ou superior. Se `php` não estiver no
`PATH`, indique-o em `E2E_PHP`. A porta é a 8090 (`E2E_PORT` muda-a; dois worktrees a correr ao mesmo tempo precisam de portas
diferentes, e os testes recusam um servidor que não seja o seu). Um
`npm run dev` ativo tem de ser parado primeiro.

O ambiente não é totalmente à parte do checkout:

- o `npm run build` lê as variáveis `VITE_*` do `.env` de quem desenvolve e
  reescreve o `public/build`;
- a aplicação servida escreve em `storage/` (sessões, registos, ficheiros
  temporários da importação).

O relatório fica em `playwright-report/`; os rastos das falhas em `test-results/`
(`npx playwright show-trace <ficheiro>`). O registo do servidor fica em
`storage/logs/e2e-server.log`.

## Como se prepara o ambiente

`tests/e2e/support/serve.mjs` corre sozinho antes dos testes:

1. escreve um `.env.e2e` (ambiente `e2e`, SQLite em `database/e2e.sqlite`, sessão em
   ficheiro, correio e filas em memória). A aplicação PHP não lê o `.env` de
   desenvolvimento e as variáveis dela herdadas da linha de comandos são
   descartadas (o build do Vite lê as `VITE_*`, ver acima);
2. constrói o frontend se não houver build ou se estiver desatualizado (`app/`,
   `resources/`, `routes/`, `vite.config.ts`, `package-lock.json`; `E2E_BUILD=1`
   força);
3. `migrate:fresh`, `db:seed` e `db:seed --class=E2ESeeder`;
4. gera os ficheiros fictícios de importação e guarda uma cópia limpa da base;
5. serve a aplicação com o servidor embutido do PHP.

A base é reposta a partir da cópia limpa **antes de cada teste**, por isso os
testes não dependem uns dos outros.

## Dados

Só dados sintéticos: o cenário do `DemoDataSeeder` (turma «7.º A», seis alunos
inventados), duas contas fictícias com essa turma e uma conta acabada de criar,
sem nada. A palavra-passe está em
`tests/e2e/support/settings.json`. O `E2ESeeder` recusa correr fora dos testes no
browser: exige o ambiente `e2e`, o ficheiro `.env.e2e` carregado, a
autorização `E2E_SEEDER_ALLOWED` que só esse ficheiro traz e uma base SQLite.
Nunca usar dados nem credenciais reais.

As chaves de funcionalidades não são definidas: testa-se o que a aplicação faz por
omissão. Os testes não ligam nenhuma.

## O que cobre

| Ficheiro | O que verifica |
|---|---|
| `grid-exit.spec.ts` | As classificações da grelha preservam-se ao sair («Atrás», «Avançar», menu, «Guardar e continuar», terminar sessão); o que não se pode gravar não sai sem perguntar; uma gravação lenta não inventa conflitos; o foco inicial. O valor é conferido na base de dados. |
| `signed-out-back.spec.ts` | Depois de terminar sessão, «Atrás» não mostra páginas do professor. |
| `roster-import-privacy.spec.ts` | Um colega com acesso à turma recebe 404 na revisão de uma importação alheia (ver, fotografia, juntar fotografias, confirmar, desistir). |
| `disabled-features.spec.ts` | Sala de Aula, registos da Fase 1 e turma de demonstração não existem por omissão. |
| `creation.spec.ts` | Primeiro contacto (caminho para começar, todas as entradas do menu abrem, sem erros na consola); ano letivo → disciplina → turma → elemento de avaliação, conferidos na base e na organização certa; grelha numa turma com perfil; registo pelo formulário público até à confirmação do e-mail. |
| `visual.spec.ts` | Regressão visual das páginas principais, em claro e escuro. |
| `a11y.spec.ts` | axe-core nas mesmas páginas: falha só com violações novas. |

## Porque o WebKit só corre em parte

Só os testes com a etiqueta `@webkit`: os que dependem do histórico do browser e
da saída da página, que é onde os motores diferem. Correr tudo duas vezes quase
duplicava o tempo sem cobrir mais nada.

## Regressão visual

Oito páginas (login, Painel, turmas, turma, grelha, pauta, nova turma, novo
elemento), em claro e escuro, a 1366×900: 16 imagens, cerca de 2,7 MB no
repositório (`tests/e2e/visual.spec.ts-snapshots/`).

Para serem repetíveis:

- o seeder corre numa data fixa (`frozenNow`, em `support/settings.json`) e os
  testes pedem as páginas nessa data, com o cabeçalho `X-E2E-Now`, que só o
  servidor dos testes entende (`support/frozen-clock.php`); o browser usa a mesma;
- a faixa dos textos legais é fechada, as animações desligadas, e tapam-se o
  rodapé (onde está a versão da aplicação) e os pseudónimos dos alunos (sorteados a cada seed);
- não se tolera nenhum píxel diferente, sem margem de cor (`maxDiffPixels: 0` e
  `threshold: 0`; o valor por omissão, 0,2, deixava passar uma mudança de tom num
  fundo). Um algarismo trocado numa nota muda só cerca de 50 píxeis;
- antes de cada imagem confirma-se em texto o que a página tem de mostrar
  (notas, totais, resultados da pauta, alunos).

**Limites:** a tabela de alunos da página da turma tem deslocamento horizontal
e a última coluna («Ações») fica em parte fora da imagem. A grelha é fotografada
numa janela maior (1920×1600) para caber inteira.

Quando uma alteração de aspeto é intencional, regravar com
`npm run test:e2e:update-snapshots`, **ver as imagens** e juntá-las à PR.

**As imagens dependem do sistema operativo** (o nome termina em `-win32` ou
`-linux`). Só existem as de Windows. Na CI em Linux são precisas referências
próprias, geradas num job manual dedicado, no mesmo ambiente onde se comparam
(por exemplo no contentor oficial `mcr.microsoft.com/playwright:v1.66.1`, ainda
não experimentado: falta-lhe o PHP).

## Acessibilidade

axe-core com as regras `wcag2a`, `wcag2aa`, `wcag21aa` e `wcag22aa`.
`tests/e2e/a11y-baseline.json` guarda as violações que já existiam (regra,
impacto e seletor). Um teste falha só com violações novas; as que desaparecem
são avisadas na saída. Regravar a linha de base, depois de confirmar o que mudou:

```bash
npm run test:e2e:a11y:update
```

Em modo de atualização os testes avisam e não validam nada. Correr a suite inteira
com `--update-snapshots` também regrava a linha de base.

O seletor inclui classes CSS: uma mudança de classes num elemento que já falhava
aparece como violação nova. O axe deteta só parte dos problemas de
acessibilidade; não substitui a verificação com teclado e leitor de ecrã.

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

- Ainda **não corre na CI** (ver a proposta abaixo).
- Só foi experimentado em Windows.
- SQLite e não MySQL: restrições e concorrência específicas do MySQL ficam para o
  PHPUnit na CI.
- Um só trabalhador: o servidor embutido atende um pedido de cada vez.
- O WebKit do Playwright não é o Safari; não há aparelhos táteis nem SSR.
- O cenário usa o ano letivo 2026/2027; fora das imagens e da acessibilidade, o
  relógio do servidor é o real.

## Proposta de integração na CI

**Proposta, por aprovar. Nada em `.github/` foi criado ou alterado.**

### Tempos medidos

Num portátil de desenvolvimento com Windows, um trabalhador, já com o frontend
construído:

| Parte | Testes | Tempo |
|---|---|---|
| Funcional, Chromium | 22 | 143 a 217 s |
| Funcional, WebKit | 5 | 39 a 59 s |
| Regressão visual | 16 | 121 a 197 s |
| Acessibilidade | 16 | 125 a 215 s |
| Suite completa, com preparação | 60 | 7,5 a 11,9 min |

### Minutos e custos

Os tempos num runner Linux **não foram medidos**. Estimativa, a confirmar na fase
manual: 4 a 6 min de preparação (PHP, Node, dependências, browsers, build) mais
8 a 12 min de testes, cerca de **15 min por execução**.

Minutos por mês = PR por semana × execuções por PR × 15 × 4,3. Com 3 execuções
por PR:

| PR por semana | Minutos por mês (estimativa) |
|---|---|
| 5 | cerca de 970 |
| 10 | cerca de 1 900 |
| 20 | cerca de 3 900 |

Uma execução noturna acrescenta cerca de 450 min por mês.

A [documentação do GitHub](https://docs.github.com/en/billing/concepts/product-billing/github-actions)
diz que os runners padrão são gratuitos em repositórios públicos, como este é:
custo de minutos zero. Se passar a privado, estes minutos passam a contar para a
quota do plano.

### Armazenamento

- **Referências no Git:** cerca de 2,7 MB por sistema operativo. Cada imagem
  regravada fica no histórico; com referências Linux, o total duplica.
- **Artefactos:** relatório e rastos só quando falha, com retenção de 7 dias; a
  ordem de grandeza esperada é de poucas dezenas de MB por falha (não medido). A
  quota de artefactos depende do plano (500 MB no plano gratuito) e a página
  citada não diz que os repositórios públicos estejam isentos.
- **Cache:** browsers, Composer e npm, dentro dos 10 GB por repositório.

### Passos, um de cada vez

1. **Manual** (`workflow_dispatch`): medir tempos, gerar as referências Linux e
   confirmar a estabilidade.
2. **Noturna** sobre a `main`, durante cerca de duas semanas.
3. **Em PR, não obrigatória**, para PR prontas (não em rascunho), com filtro de
   caminhos (`app/`, `bootstrap/`, `config/`, `database/`, `lang/`, `resources/`,
   `routes/`, `tests/e2e/`, `composer.lock`, `package-lock.json`, `vite.config.ts`,
   `playwright.config.ts`).
4. **Obrigatória**, quando houver um histórico sem falhas falsas. Sugestão: o
   funcional primeiro; o visual só depois, porque é o mais sensível ao ambiente.

### Exemplo (não experimentado)

**O projeto `visual` falha em Linux e em macOS enquanto não houver referências
próprias** desses sistemas. Por isso o exemplo não o corre: o job `visual` fica
comentado até haver referências Linux. O `a11y` usa uma linha de base gerada em
Windows, ainda por confirmar em Linux.

```yaml
name: e2e
on:
  workflow_dispatch:
permissions:
  contents: read
jobs:
  e2e:
    runs-on: ubuntu-24.04
    timeout-minutes: 30
    steps:
      - uses: actions/checkout@v4 # fixar por SHA, como nos outros workflows
      - uses: shivammathur/setup-php@v2
        with: { php-version: '8.4', coverage: none }
      - uses: actions/setup-node@v4
        with: { node-version: '22', cache: npm }
      - run: composer install --no-interaction --prefer-dist
      - run: npm ci
      - uses: actions/cache@v4
        with:
          path: ~/.cache/ms-playwright
          key: playwright-${{ runner.os }}-${{ hashFiles('package-lock.json') }}
      - run: npx playwright install --with-deps chromium webkit
      - run: npx playwright test --project=chromium --project=webkit --project=a11y
      - if: failure()
        uses: actions/upload-artifact@v4
        with:
          name: e2e
          retention-days: 7
          path: |
            playwright-report/
            test-results/

  # Quando houver referências Linux. Para as criar: correr uma vez com
  # `--update-snapshots`, descarregar as imagens do artefacto, vê-las e juntá-las
  # numa PR. Só depois passa a comparar.
  #
  # visual:
  #   (os mesmos passos de preparação, instalando só o chromium)
  #   - run: npx playwright test --project=visual
```
