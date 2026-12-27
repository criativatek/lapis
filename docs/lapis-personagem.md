# Personagem «Lápis» — integração experimental

Estado: **protótipo**, em ramo isolado, desligado por omissão. Nada aqui é decisão aprovada de
produto. A regra «zero mascotes» do `DESIGN.md` continua em vigor (decisão D-P4 pendente).

## Ligar e desligar

    LAPIS_CHARACTER_ENABLED=true
    LAPIS_CHARACTER_ASSETS=lapis-local      # pasta dentro de public/

Desligada (omissão), o servidor não partilha nada e a aplicação fica como sempre.

## Recursos: privados, fora do git

**Os PNG originais e qualquer derivado nunca entram no repositório, que é público.** Ficam numa
pasta local (`public/lapis-local/`), ignorada por `.git/info/exclude` (não pelo `.gitignore`):

    lapis-<nn>-<atitude>-<c|c-mais>.webp
    lapis-11-discreto-direita-c-mais.webp

`c-mais` até 96 px de altura efetiva (ficheiros com 192 px); `c` acima (320 px). Caixa 8:11
(pose 11: 7:11). Sem o ficheiro, ou se falhar a carregar, aparece uma cápsula **provisória**
que não imita a personagem. O servidor lista o que existe; só isso é pedido.

A atitude 11 original espreita da margem esquerda. A «direita» é uma **derivação** (espelho do
corpo com o traço azul redesenhado para continuar ascendente), gerada por um script que está
fora do repositório. As aparas e a luz ficam espelhadas. Precisa de aprovação ou de uma pose
própria.

## Onde aparece

| Contexto | Atitude | Altura | Figura só com presença |
|---|---|---|---|
| Acesso na margem direita | 11 (direita) | 72 (48 em «discreta») | completa ou discreta |
| Painel de ajuda | 05 com artigos, 01 sem; 03 na pesquisa | 64 | completa ou discreta |
| Acolhimento no Painel (sem turma) | 02 | 96 | completa (o texto fica sempre) |
| Marco «primeira turma» | 06 | 72 | completa (o texto fica sempre) |
| Sem elementos / sem turmas | 05 | 96 | completa |
| Turma sem alunos | 08 | 96 | completa |
| Novidades | 08 | 72 | completa |

Presença (`Completa` / `Discreta` / `Desligada`): no painel e em Definições → Aparência, guardada
em `localStorage` (**por browser**; persistir no servidor exige migração: decisão pendente).
«Reportar problema» está no painel **e** no menu da conta. Abaixo de `md` não há figura a
flutuar: o acesso é «Ajuda», na barra de topo.

## Onde nunca aparece

Lista fechada por nome de rota em `App\Support\Help\LapisCharacterContext::EXCLUDED_ROUTES`:
grelhas e correção, resultados, pautas, quadro síntese, classificações, avaliação individual,
relatórios, impressões/PDF/exportações, Sala de Aula e demonstração. Exceção estreita em
`EMPTY_STATE_ONLY_ROUTES` (`instruments.index`): só o estado vazio, sem acesso nem painel.
Ecrã novo de avaliação ou documento: acrescentar o padrão e um caso em
`tests/Feature/Help/LapisCharacterTest.php`.

## Só para comparar no protótipo

`localStorage['lapis.prototype.corner'] = {"height":48|72|96,"position":"canto"|"meio"|"topo"}`.
