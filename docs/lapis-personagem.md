# Personagem «Lápis» — integração experimental

Estado: **protótipo**, em ramo isolado, desligado por omissão. Nada aqui é decisão aprovada de
produto. A regra «zero mascotes» do `DESIGN.md` continua em vigor (decisão D-P4 pendente).

## Ligar e desligar

    LAPIS_CHARACTER_ENABLED=true
    LAPIS_CHARACTER_ASSETS=lapis-local               # pasta dentro de public/
    LAPIS_CHARACTER_NEW_ACCOUNTS_SINCE=2027-01-01    # vazio: todas as contas são «existentes»
    LAPIS_CHARACTER_EXTENDED=false                   # só ensaio (ver abaixo)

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

## Primeira fase (depois do parecer independente de 27/12)

| Contexto | Atitude | Altura | Quando |
|---|---|---|---|
| Painel de ajuda | 01; 05 com artigos; 03 na pesquisa | 64 | presença «completa» ou «discreta» |
| Acolhimento no Painel | 02 | 72 | conta nova sem turma, uma vez, cartão neutro; figura só em «completa» |
| Canto | 11 (derivada, **só para ensaio**) | 72 | só «completa» |

**Uma figura de cada vez:** painel aberto, depois conteúdo, depois canto (teste em
`LapisHelp.test.ts`).

Fora da primeira fase, só com `LAPIS_CHARACTER_EXTENDED=true`: vazios (05 sem turmas, 08 sem
alunos; 72 px), marco «primeira turma» (06), Novidades (08) e o primeiro contacto.

## Acessos

Com a chave ligada, em **todas** as páginas com sessão: «Ajuda» em texto e o ícone «Reportar
problema» na barra de topo. Não há botão flutuante nem margem reservada à direita; só o fim da
página ganha folga quando há figura no canto. A IA não está no painel: o assistente tem entrada
própria no Centro de Ajuda (sem figura quando disponível).

## Presença

`Completa` · `Discreta` (figura só dentro do painel) · `Desligada`. Escolhe-se em Definições →
Aparência (o painel só liga para lá). Sem escolha: conta nova «completa», existente «discreta».
Guardada em `localStorage`, **por browser** (servidor: decisão pendente).

## Onde nunca há figura

Lista fechada por nome de rota em `App\Support\Help\LapisCharacterContext::EXCLUDED_ROUTES`:
grelhas e correção, resultados, pautas, quadro síntese, classificações, avaliação individual,
relatórios, impressões/PDF/exportações, Sala de Aula e demonstração. Sem exceções. Ecrã novo de
avaliação ou documento: acrescentar o padrão e um caso em `tests/Feature/Help/LapisCharacterTest.php`.
