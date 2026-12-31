# Auditoria #516 — percursos de avaliação, escolar e superior

**Revisão analisada:** `7f11da96` (`main`, 0.335.22), a 2026-12-31. Só leitura de código, testes existentes e dados
fictícios. Nenhuma alteração funcional.

## 1. O que esta auditoria cobre, e o que ficou por fazer

O documento-mestre de 27/12/2026 **não está no repositório** e a cópia aprovada não estava disponível nesta
sessão. Por isso:

| Pedido na #516 | Estado |
|---|---|
| Ler `AGENTS.md`, `CLAUDE.md` e os princípios; identificar a revisão e o trabalho em curso | Feito |
| Comparar os percursos escolar e superior | Feito (secções 2 e 3) |
| Mapear D1–D7 e A01–A21 | **Por fazer.** Falta o texto. O repositório usa «D1–D7» para outras decisões (Educação Especial, análise avançada) e «A10» para um cenário antigo do modelo de dados: não são estes códigos |
| Correr os testes existentes em ambiente isolado | Feito em parte (secção 5) |
| Relatório da secção 12 do documento-mestre | Os pontos que a issue enumera estão aqui; a conformidade com o formato da secção 12 não foi verificada |

**Trabalho em curso:** à data, nenhuma PR aberta, nenhuma PR ou ramo sobre a #516.

## 2. Comparação dos percursos

| Etapa | Escolar | Superior |
|---|---|---|
| Criar a prova | `InstrumentBuilder::create`: elemento com finalidade, data e domínios | `CreateGrid`: uma grelha por prova do regime ou por época de exame; pedir outra vez devolve a mesma |
| Questões e cotações | Grupos, domínios, bónus, comentário por questão | Grupo por rótulo, alíneas como questões independentes, critério; sem domínios nem bónus |
| Reutilizar a estrutura | Entre turmas, colegas e contas (esta última desligada por omissão) | Entre grelhas do mesmo docente |
| Correção por questão | `RecordScores`; versão por célula, conflito explícito | `SaveGridCells`; versão por célula, conflito explícito |
| Estados sem valor | Oito (`ResultState`) | Célula: por corrigir, em branco, não aplicável. Estudante: faltou, dispensado |
| Mudar a cotação depois de corrigir | Mostra o impacto aluno a aluno e exige confirmação antes de gravar | Grava; o impacto só se vê depois, na conferência |
| Fechar a correção | «Concluir» e «Reabrir» (`CompleteCorrection`) | Não existe; só uma linha completa pode ser transferida |
| Rever e lançar | Proposta do motor, decisão do professor, confirmar, publicar | Conferência (`GridReview`) e confirmação (`ConfirmGrid`), tudo ou nada |
| Cálculo | `CalculationEngine`: domínios ponderados, 6 casas | `HigherEducationCalculator`: fração exata, uma só divisão no fim |
| Análise por questão, importação de pontuações | Sim | Não (já registado em [superior-grelhas-lacunas.md](superior-grelhas-lacunas.md)) |
| Exportar e imprimir | Excel e PDF do servidor | Excel, CSV e impressão no browser |

### Reutilização

- **Já partilhado:** rascunho local (`useGridDraft`), proteção à saída (`useUnsavedForms`), documento imprimível,
  normalização da nota da questão, autorização da turma e isolamento por organização.
- **Reaproveitável com adaptação:** a análise por questão. A estatística serve; a leitura dos dados
  (`InstrumentItemAnalysis`) está presa ao modelo escolar e precisa de uma fonte própria do superior.
- **Manter separado:** os dois motores de cálculo e os dois conjuntos de tabelas. As regras são diferentes por
  decisão ([ADR-0022](adr/0022-classificacao-do-elemento-e-o-desempenho-demonstrado.md), ponto 7) e a separação dos
  regimes tem testes próprios.

## 3. Constatações

Esforço relativo: **P** (uma ação e os seus testes), **M** (servidor e ecrã), **G** (modelo de dados, cópia de
segurança ou várias superfícies).

### C1. Num ano encerrado, a pauta do superior ainda se altera pelo lançamento direto — prioridade 1, P

A confirmação da grelha recusa e diz «A pauta mantém-se como está até o ano ser reaberto»
(`GridState::closedReason`). O lançamento direto (`SaveHigherEducationClassifications`) e o registo de um exame
(`SaveHigherEducationExamAttempt`) não verificam o estado do ano.

- **Prova:** num teste descartável, com o ano em `closed`, a classificação passou de 12,00 para 5,00 e foi criada
  uma tentativa de exame, ambas sem erro.
- **Alcance:** não foi encontrado um ecrã que encerre um ano do superior. O caso exige um ano já nesse estado (por
  exemplo, vindo de uma cópia de segurança, a confirmar). É uma incoerência latente, não um incidente conhecido.
- **Atenuante:** a alteração fica no histórico, com autor e valor anterior.
- **Falta decidir:** recusar, ou permitir como retificação com motivo.

### C2. Subir a cotação de uma questão corrigida não mostra o impacto antes de gravar — prioridade 2, M

Com 9 + 9 em 20 pontos (18,00), passar a primeira questão de 10 para 20 grava sem aviso e a conferência passa a
propor 12,00. **A pauta não muda** sem nova conferência, e uma conferência antiga é recusada; esta PR fixa essa garantia
num teste. Descer abaixo de uma pontuação lançada já é recusado. O percurso escolar mostra o impacto antes, como
pede o §7 dos [princípios](PRINCIPIOS-DO-LAPISPRO.md).

### C3. As pontuações por questão do superior não deixam rasto — prioridade 2, P

`SaveGridCells` guarda só o último valor, o último autor e a versão; não grava evento de auditoria. No escolar, cada
gravação regista `scores.recorded`, com contagens e sem os valores. A classificação na pauta do superior tem histórico
completo; a lacuna é só a das questões e da sua estrutura.

### C4. Os testes no browser não correm na CI — prioridade 3, M

Existem três testes de ponta a ponta para a grelha do superior, mas o workflow `tests` não chama o Playwright. Uma
regressão no percurso real só se deteta quando alguém os corre.

### C5. Sem análise por questão nem importação no superior — prioridade 3, M e G

Lacunas conhecidas. Só avançar se o documento-mestre as pedir.

## 4. Código, configuração e oferta

| Capacidade | No código | Por omissão | Em produção |
|---|---|---|---|
| Área do Ensino Superior | Sim | Por concessão, fora dos planos | Não verificado |
| Ativação autónoma | Sim | Desligada | Não verificado |
| Dados reais no superior | Sim, com condições e 2FA | Desligados | Não verificado |
| Comentários por estudante na grelha | Sim | Desligados | Não verificado |
| IA em dados do superior | Excluída no código | Sem interruptor que a ligue | Decorre da versão publicada |

O texto do site sobre o superior depende da configuração: com a área fechada diz que o acesso é ativado caso a
caso; com a ativação autónoma aberta anuncia a experimentação gratuita até à data configurada. O que está de facto
publicado não foi verificado.

## 5. Testes

Ambiente: worktree isolada, PHP 8.4.23, Node 22.24, SQLite em memória, correio e filas simulados, sem fornecedor de IA.

| Comando | Resultado |
|---|---|
| `paratest tests/Feature/HigherEducation` | 464 testes: 438 passaram e 26 falharam na primeira execução (ver nota); as nove classes afetadas passaram todas na repetição isolada |
| `paratest tests/Feature/Assessment` | 2026 testes: 2025 passaram, 1 saltado |
| `paratest tests/Feature/Import` | 700 testes: 699 passaram e 1 falhou (ver nota); a classe afetada passou na repetição isolada (19) |
| `paratest tests/Unit` | 2490 passaram |
| `phpunit tests/Feature/Tenancy` · `tests/Feature/Documentation` | 17 e 5 passaram |
| `vitest run`, superior e `pages/instruments` | 672 testes: 670 passaram e 2 excederam 5 s com a máquina sob carga; o ficheiro afetado passou sozinho (39) |
| `playwright test --project=chromium higher-education-grid` | 3 passaram: criar, corrigir, retomar e confirmar; conflito entre separadores; copiar, exportar e imprimir |

**Nota.** As falhas PHP foram de ficheiros temporários: várias baterias em simultâneo na mesma worktree partilharam os
discos falsos de `storage/framework/testing`. Repetidas com uma pasta `storage` por processo (`LARAVEL_STORAGE_PATH`),
passaram todas. A bateria completa não correu localmente; corre na CI.

**Não corrido aqui:** MySQL (sem servidor local; as regras `CHECK` e os bloqueios só se provam na CI, em MySQL 9.7),
Larastan, `vue-tsc`, ESLint, WebKit, regressão visual e acessibilidade.

## 6. Riscos, dependências e reversão

- **Dependência principal:** a cópia aprovada do documento-mestre. Sem ela não se afirma conformidade com D1–D7 nem
  A01–A21.
- **C1 e C2 mudam o que o docente pode fazer:** precisam de decisão do responsável e de parecer de usabilidade.
- **C3** pode ficar só por contagens, sem migração. Guardar valores anteriores exige tabela, prazo de conservação e
  cópia de segurança: passaria a G.
- **Reversão:** C1, C2 e C3 (por contagens) revertem-se com o código, sem migrações. Esta PR só traz documentação e um
  teste.

## 7. Primeira alteração recomendada

**C1:** aplicar `closedReason` também ao lançamento direto, aos exames e às melhorias, com a mesma mensagem, depois de
decidido se a retificação é permitida. É pequena, reversível e faz a aplicação cumprir o que já diz ao docente.

## 8. Perguntas para o responsável

1. Onde está a cópia aprovada do documento-mestre de 27/12/2026, e que partes se podem citar num repositório público?
2. Num ano do superior encerrado, o lançamento direto deve ser **recusado até o ano reabrir** (recomendado) ou
   permitido como retificação com motivo?
3. Ao mudar a cotação de uma questão já corrigida no superior, deve exigir-se a confirmação do impacto antes de gravar,
   como no escolar?
4. Para as pontuações por questão, basta registar quem gravou e quantas células mudaram (recomendado), ou é preciso
   guardar cada valor anterior?
