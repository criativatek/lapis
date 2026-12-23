# CI progressiva (Fase 0 da otimização da CI)

Desde a 0.332.1, o workflow `tests` deixa de repetir trabalho já provado, sem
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

A bateria completa é exatamente a anterior:

- `composer ci:static`;
- `composer setup`;
- `composer test:parallel` (paratest em MySQL e o grupo `serial`);
- `migrate:fresh` seguido de `migrate:rollback`.

Não se retirou, filtrou nem reordenou nenhum teste.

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
   - **todas** as alterações do PR face à base são *modificações* (estado `M`, sem deteção de renomeações) de ficheiros `docs/**/*.md` que já existiam. Um ficheiro novo, apagado ou renomeado, ou qualquer ficheiro fora de `docs/`, leva à bateria completa;
   - **e** a guarda de documentação está ligada. A guarda procura em todo o código versionado leituras de `docs/`: literais `'docs/…'`, `'../docs'`, e enumerações da raiz do repositório (`ls-files`, iteradores sobre `base_path()`). Só são aceites as ocorrências revistas, que estão contadas por ficheiro em `GUARD_ALLOWED`. Uma ocorrência nova desliga a guarda, e tudo volta a correr por completo.
   - Os `.md` da raiz (README, CLAUDE, CHANGELOG e outros) **não** contam como documentação: há testes e código que os leem.
4. **A main só dispensa a bateria com equivalência comprovada** (`.github/scripts/ci_equivalence.py`). São precisas três condições ao mesmo tempo:
   - **Mesmo código.** É uma identidade da árvore Git inteira, em que o conteúdo de `docs/**/*.md` é mascarado só quando a guarda está ligada; os caminhos contam sempre.
   - **Mesmas condições.** Uma impressão digital do ambiente (`.github/scripts/ci_env_fingerprint.sh`) que cobre:
     - a imagem do runner;
     - a versão, as extensões e o `ini` do PHP;
     - o Composer, o Node e o npm;
     - a imagem do MySQL;
     - a **data em Lisboa**, porque há testes que dependem do dia.

     Um componente ilegível torna a impressão única e impede a equivalência.
   - **Execução de confiança.** Uma execução anterior do `tests.yml` deste repositório, não de um fork, em que o **mesmo job** terminou com sucesso e publicou o registo `validado-<job>-<código>-<condições>`. Se essa execução foi um PR, o PR não pode ter alterado nada em `.github/` face à main anterior à integração. Isto é verificado pela API do GitHub com o `head_sha` que o próprio GitHub regista. Assim, quem escreveu o registo foi o workflow da main.
   - Qualquer erro ou resposta inesperada da API leva à bateria completa. O resumo do job indica sempre em que execução se apoiou a dispensa.
5. **Comportamento da aplicação:** nada muda. Só se alteram ficheiros de `.github/`, este documento, a versão e o CHANGELOG.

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

- **Sem tocar no código:**
  - um administrador cria a variável de repositório `CI_OTIMIZACAO` com o valor `off` (Settings → Secrets and variables → Actions → Variables);
  - a partir da execução seguinte, tudo corre por completo, como antes da 0.332.1: rascunhos, documentação e main. Só fica o job `classify` (segundos), que já não dispensa nada;
  - para voltar a ligar, apaga-se a variável.
- **Reversão total:** `git revert` do commit de merge deste PR, num PR normal. O `tests.yml` volta ao da 0.332.0.

## Medir

- **Por execução:** o resumo de cada job mostra o modo, a identidade do código, a impressão digital e, na main, a decisão de equivalência com a ligação para a execução usada como prova.
- **Comparação antes e depois:** usar a API `actions/runs` e os `jobs`, como no estudo, separando por evento e por modo.

<!-- ensaio do modo «docs» (PR empilhado, nunca se integra) -->
