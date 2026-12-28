# Personagem «Lápis»

Primeira fase aprovada: presença discreta no acolhimento de contas novas, o Lápis a espreitar no
canto e integração na ajuda. O Lápis deve saber desaparecer.

## Interruptor e presença

    LAPIS_CHARACTER_ENABLED=false            # interruptor do servidor (omissão)
    LAPIS_CHARACTER_ASSETS=lapis             # pasta dentro de public/
    LAPIS_CHARACTER_NEW_ACCOUNTS_SINCE=      # AAAA-MM-DD; vazio: sem cartão de acolhimento

Em produção (proposta para a 0.335.0): `LAPIS_CHARACTER_ENABLED=true` e
`LAPIS_CHARACTER_NEW_ACCOUNTS_SINCE=2026-12-27`, definidos no `.env` antes da publicação.

Com o interruptor desligado o servidor não partilha nada, a rota de escrita responde 404 e a
aplicação fica como sempre.

Ligado, cada professor escolhe em Definições → Aparência: **Completa** (canto, painel de ajuda e
acolhimento), **Discreta** (só no painel de ajuda) ou **Desligada** (sem figura). **A omissão é
«Discreta»** desde a 0.335.10 (DEC-RESP-20261228-AH), para contas novas e para as existentes que
nunca escolheram; as escolhas expressas («Completa», «Desligada») preservam-se. A escolha fica na
conta (`users.lapis_presence`, migração aditiva e reversível; vazio = sem escolha = discreta,
e «desligado» só existe se o professor o escolheu) e não no browser, para não passar de um professor para outro no
mesmo computador. É apagada na anonimização da conta. Não entra na cópia de segurança dos dados.

No browser fica só a marca «já viu o acolhimento», por conta (`lapis.moment.welcome.<id>`).

## O que muda na interface

Com a presença «Desligada» (só por escolha expressa) **nada muda**: o acesso à ajuda e o botão
flutuante «Reportar problema» ficam como sempre. A única novidade é a escolha em Definições →
Aparência (e, nas contas novas, o cartão de acolhimento, que só oferece «Ligar o Lápis» a quem o
desligou; a quem já o tem em «Discreta» ou «Completa» não há convite).

Só com «Completa» ou «Discreta» há «Ajuda» e o ícone «Reportar problema» na barra de topo, sem
botão flutuante. «Ajuda» tem texto a partir de `lg`; no telemóvel e no tablet é só o ícone (nome acessível
«Ajuda»), e os chips do ano e da turma encolhem com reticências, para a barra ficar numa linha
de 56 px sem se sobrepor aos atalhos (0.335.10). O painel tem só ajuda local (artigos da página, pesquisa, Centro de
Ajuda, reporte). Nada disto depende da IA. Sem os recursos gráficos, comporta-se como desligada.

## Onde há figura

| Contexto | Atitude | Altura | Quando |
|---|---|---|---|
| Painel de ajuda | 01; 05 com artigos; 03 na pesquisa | 64 | «Completa» ou «Discreta» |
| Acolhimento no Painel | 02 | 72 | conta nova sem turma, uma vez; «Completa» (com «Desligada», o cartão deixa ligar; com «Discreta», o cartão não tem figura nem convite) |
| Canto, a partir de 768 px | 11 | 72 | «Completa» |

Uma figura de cada vez: painel, depois acolhimento, depois canto. O canto tem 44×72 px de área
ativa e o conteúdo ganha a folga correspondente à direita enquanto ele existe; está em `z-5`,
por isso qualquer barra ou cabeçalho fixo da página fica por cima. **Abaixo de 768 px não há
canto**, para não tapar conteúdo: o acesso à ajuda é o «Ajuda» (44 px) da barra de topo. Sem animações em repouso; a revelação ao passar
ou focar respeita `prefers-reduced-motion`.

**Nunca** em grelhas e correção, resultados, pautas, quadro síntese, classificações, avaliação
individual, relatórios, impressões/PDF/exportações, Sala de Aula e demonstração: lista fechada por
nome de rota em `App\Support\Help\LapisCharacterContext::EXCLUDED_ROUTES`. Ecrã novo de avaliação
ou documento: acrescentar o padrão e um caso em `tests/Feature/Help/LapisCharacterTest.php`.

## Recursos: privados, fora do git

**Os PNG originais e as derivações nunca entram no repositório, que é público** (`.gitignore`
exclui `public/lapis/`). A app precisa de cinco ficheiros em `public/lapis/` (WebP, 192 px de
altura, variante C+):

    lapis-01-sereno-c-mais.webp
    lapis-02-boas-vindas-c-mais.webp
    lapis-03-a-escuta-c-mais.webp
    lapis-05-disponivel-c-mais.webp
    lapis-11-discreto-direita-c-mais.webp

Se faltar um, não há figura nem escolha de presença; a ajuda continua completa. Se uma imagem
falhar a carregar, saem todas: nunca há imagem partida nem substituto.

**DERIVAÇÃO PROVISÓRIA, para apreciação do responsável.** A `lapis-11-discreto-direita` é uma
derivação própria, não um original: a pose 01 inclinada 16°
e cortada a direito junto à margem. A pose 11 original espreita da esquerda e espelhá-la inverteria
as aparas e o traço.

O guião das derivações, as somas sha256 e o passo que as acrescenta ao pacote de publicação vivem
fora do repositório (ferramenta de publicação). O passo corre em todas as publicações.
