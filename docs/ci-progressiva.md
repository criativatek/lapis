# CI progressiva (Fase 0 da otimização da CI)

Desde a 0.333.1, o workflow `tests` deixa de repetir trabalho já provado, sem
retirar nenhum teste da bateria que é obrigatória antes de integrar. Este
documento explica o mecanismo, as garantias e a reversão. O estudo que o
fundamenta está fora do repositório
(`lapis-preservation/ci-otimizacao/estudo-ci-sustentavel-20261223.md`).

## O que corre, e quando

| Situação | `static` (obrigatório) | `ci` (obrigatório) | `ci-rapida` (auxiliar) |
|---|---|---|---|
| PR pronto (não rascunho), alteração funcional | bateria completa | bateria completa | não corre |
| PR em **rascunho** | bateria completa | **falha de propósito**: «bateria completa por correr» | testes das áreas alteradas e Tenancy, em MySQL |
| Rascunho marcado **«Ready for review»** | bateria completa | bateria completa | não corre |
| PR **só de documentação** (ver abaixo) | dispensado, verde | dispensado, verde | não corre |
| **Push à main** | bateria completa, **salvo equivalência comprovada** | igual | não corre |

A bateria completa corre os mesmos comandos de antes (ver «Bateria repartida em fatias»):

- `composer ci:static`;
- `composer setup`;
- `composer test:parallel` (paratest em MySQL e o grupo `serial`);
- `migrate:fresh` seguido de `migrate:rollback`.

Não se retirou, filtrou nem reordenou nenhum teste.

## Bateria repartida em fatias

A bateria PHPUnit corre no job `ci-fatia`, uma matriz de 4 máquinas, cada uma com o seu MySQL 9.7 e 4 processos. O job `ci` continua a ser a verificação obrigatória e passa a agregar as fatias. `static` não muda.

- **Divisão** (`.github/scripts/ci_shard.py plano`): por ficheiro de teste, determinística, equilibrada pelos segundos medidos em `.github/ci-pesos.json`. Um ficheiro novo entra sozinho, com um peso estimado. Os pesos só mexem no tempo, nunca no que corre.
- **Grupo `serial`:** corre inteiro e em sequência, só na fatia 1. O `migrate:rollback` corre só na fatia 1.
- **Prova de cobertura** (`ci_shard.py verificar`, no job `ci`): cada fatia pede ao PHPUnit a lista completa de testes do `phpunit.xml` (sem olhar à divisão) e grava o JUnit do que executou. O `ci` falha se um teste da lista não correu, se correu duas vezes, se correu um teste que não está na lista, se as listas diferem entre fatias ou se falta uma fatia. O total aparece no resumo do job.
- **`ci` corre sempre** (`always()`): numa execução cancelada fica vermelho em vez de «saltado», que o GitHub contaria como sucesso.
- **Equivalência:** cada fatia decide com as suas condições; o registo `validado-ci-*` só é publicado se as 4 correram, com a mesma impressão digital, e a cobertura passou.
- **`CI_OTIMIZACAO=off`:** uma só fatia, com `composer test:parallel`, como antes.
- **Custo:** cada PR pronto ocupa 5 jobs longos em simultâneo (4 fatias e `static`), de um limite de 20 da conta. Com vários PR prontos ao mesmo tempo há fila.
- **Regenerar os pesos:** descarregar os artefactos `ci-fatia-*` de uma execução e correr `python3 .github/scripts/ci_shard.py pesos */paralelo.xml */serie.xml`.

Se o `phpunit.xml` ganhar outra pasta de testes, o `ci_shard.py` falha e pede a atualização de `SUITE_DIRS`. Se o `composer test:parallel` mudar, atualizar também o passo «Run Tests».

## Garantias

1. **Nenhum PR com alteração funcional fica verde sem a bateria completa.**
   - Em rascunho, o `ci` termina a vermelho, e o GitHub não deixa integrar rascunhos.
   - Ao marcar «Ready» (evento `ready_for_review`) corre a bateria completa.
   - Um push posterior volta a correr a bateria completa.
2. **A verificação rápida nunca satisfaz uma obrigatória.**
   - Corre num job à parte, `ci-rapida`, que não deve ser marcado como obrigatório. Num job saltado o GitHub reporta sucesso, por isso não pode ser verificação obrigatória.
   - Os jobs `ci` e `static` correm mesmo que o `classify` falhe (`!cancelled()`). Nesse caso correm em modo completo.
   - Um modo desconhecido, ou «docs» fora de um PR, faz o job **falhar**.
3. **Critério de «só documentação», conservador e verificável** (`.github/scripts/ci_classify.py`):
   - o PR tem como base a **main**. Um PR empilhado pode mudar de base sem voltar a correr a CI;
   - o checkout é um commit de merge com **dois pais**, e o primeiro é a base indicada pelo GitHub. Se não for, não há diff fiável;
   - **todas** as alterações face à base são *modificações de conteúdo* (estado `M`, mesmo modo de ficheiro, sem deteção de renomeações) de ficheiros `docs/**/*.md` que já existiam. Um ficheiro novo, apagado ou renomeado, uma mudança de modo, ou qualquer ficheiro fora de `docs/`, leva à bateria completa;
   - **e** a guarda de documentação está ligada. A guarda procura, em todo o código versionado e fora de linhas que sejam só comentário, qualquer menção a um caminho `docs/`. Isto inclui literais, interpolações e `../docs`, e também enumerações da raiz (`ls-files`, `base_path()`, `basePath()`, `getcwd()`, `dirname(__DIR__…)`, `__DIR__.'/..'`, `allFiles(`, `process.cwd`, `readdirSync`, `import.meta.glob(**)`).
     - As 77 ocorrências de hoje foram revistas uma a uma e estão aprovadas pelo **hash do texto da linha** (`GUARD_ALLOWED`; a lista gera-se com `python3 .github/scripts/ci_classify.py --guard-report`).
     - Uma linha nova ou alterada desliga a guarda, e tudo volta a correr por completo.
   - Os `.md` da raiz (README, CLAUDE, CHANGELOG e outros) **não** contam como documentação: há testes e código que os leem.
   - **Na prática, isto raramente dispara.** Cada PR do projeto também altera `config/app.php` e o `CHANGELOG.md`, e com isso deixa de ser só documentação. A poupança vem sobretudo da equivalência na main e dos rascunhos.
4. **A main só dispensa a bateria com equivalência comprovada** (`.github/scripts/ci_equivalence.py`). São precisas três condições ao mesmo tempo:
   - **Mesmo código.** É uma identidade da árvore Git inteira, em que o conteúdo de `docs/**/*.md` é mascarado só quando a guarda está ligada; os caminhos contam sempre.
   - **Mesmas condições.** Uma impressão digital do ambiente (`.github/scripts/ci_env_fingerprint.sh`) que cobre:
     - a imagem do runner;
     - a versão, as extensões e o `ini` do PHP;
     - o Composer, o Node e o npm;
     - as versões de cada extensão do PHP;
     - a imagem do MySQL;
     - o número de CPUs e a memória (GiB);
     - a versão do Git e a profundidade do clone;
     - a **data em Lisboa e em UTC**, porque há testes que dependem do dia.

     Um componente ilegível torna a impressão única e impede a equivalência.
   - **Execução de confiança.** Uma execução anterior do `tests.yml` deste repositório, não de um fork, em que o **mesmo job** terminou com sucesso e publicou o registo `validado-<job>-<código>-<condições>`. Se essa execução foi um PR, o PR não pode ter alterado nada em `.github/` face à main anterior à integração. Isto é verificado pela API do GitHub com o `head_sha` que o próprio GitHub regista. Assim, quem escreveu o registo foi o workflow da main.
   - Qualquer erro ou resposta inesperada da API leva à bateria completa. O resumo do job indica sempre em que execução se apoiou a dispensa.
5. **Comportamento da aplicação:** nada muda. Só se alteram ficheiros de `.github/`, este documento, a versão e o CHANGELOG.

## Riscos residuais (revisão independente, 23/12)

- **Registo forjado por código do próprio PR.** O registo `validado-*` é publicado pelo job, e o job corre código do PR (scripts do Composer, testes). Código malicioso que extraísse o token de execução do runner poderia publicar o nome de outra árvore sem tocar em `.github/`. Isso exige alguém com escrita no repositório. O PR continua obrigado a passar a bateria; o que se dispensaria era só a repetição na main. Mitiga-se com a proteção da main (arquitetura D) e com CODEOWNERS em `.github/`.
- **Várias verificações `ci` no mesmo commit.** Um rascunho fica vermelho e, depois de «Ready», o mesmo commit fica verde. O GitHub usa o resultado mais recente. Isto confirma-se no ramo-canário antes de ativar a proteção (ensaios do plano operacional).
- **Mudança de base de um PR.** Não volta a correr o workflow. Isto já era assim antes desta alteração. O modo «docs» deixou de agravar o problema, porque exige a base `main`.

## Compatibilidade

- **Proteção da main (arquitetura D).** As verificações obrigatórias continuam a chamar-se `ci` e `static` e vêm do GitHub Actions.
  - Uma dispensa por documentação ou por equivalência termina com os dois jobs a `success` legitimamente.
  - O rascunho termina com `ci` a `failure`.
  - Não se deve marcar o `ci-rapida` nem o `classify` como obrigatórios.
- **Runners privados do GitHub (2 vCPU).** Funciona sem alterações. O `--processes=4` fica como está e fica para afinar na fase do runner, porque nos runners públicos de 4 vCPU é o valor ótimo.
- **Runners próprios.** Os scripts precisam de `bash`, `git`, `python3` e, no job `ci`, de acesso ao `docker inspect` do contentor MySQL.
  - Sem `docker inspect`, a impressão fica única e a main corre sempre por completo. É seguro, mas não poupa.
  - As variáveis `ImageOS` e `ImageVersion` só existem nos runners do GitHub. Num runner próprio entra «indisponível», e a equivalência só funciona entre execuções desse mesmo regime.

## Reversão

- **Sem tocar no código** (repõe também a bateria numa só máquina):
  - um administrador cria a variável de repositório `CI_OTIMIZACAO` com o valor `off` (Settings → Secrets and variables → Actions → Variables);
  - a partir da execução seguinte, tudo corre por completo, como antes da 0.333.1: rascunhos, documentação e main. Só fica o job `classify` (segundos), que já não dispensa nada;
  - para voltar a ligar, apaga-se a variável.
- **Reversão total:** `git revert` do commit de merge deste PR, num PR normal. O `tests.yml` volta ao anterior.

## Medir

- **Por execução:** o resumo de cada job mostra o modo, a identidade do código, a impressão digital e, na main, a decisão de equivalência com a ligação para a execução usada como prova.
- **Comparação antes e depois:** usar a API `actions/runs` e os `jobs`, como no estudo, separando por evento e por modo.
