# Personagem «Lápis» — integração experimental

Estado: **protótipo**, em ramo isolado, desligado por omissão. Nada aqui é decisão aprovada de
produto. A regra «zero mascotes» do `DESIGN.md` continua em vigor (decisão D-P4 pendente).

## Ligar e desligar

    LAPIS_CHARACTER_ENABLED=true

(`config('lapis.character.enabled')`, `false` por omissão). Desligada, o servidor não partilha
nada e o «Reportar problema» fica como sempre.

## O que faz

- Acesso no canto inferior direito (atitude 11): recolhido, revela-se com o rato ou o foco, abre
  só por clique, toque, Enter ou Espaço. Escape e «Fechar» devolvem o foco.
- Painel sem IA: artigos do Centro de Ajuda da página (ou a ligação ao Centro), «Reportar
  problema», «Ocultar o Lápis». O assistente por IA, quando disponível, é uma entrada à parte.
- Com a figura no canto, o conteúdo cede-lhe uma calha de 44 px à direita (`md:pr-11`), para o
  acesso nunca ficar por cima de texto ou de ações. Oculto o Lápis, a calha desaparece.
- Abaixo de `md` (768 px, incluindo 1366 px com zoom a 200 %) não há figura a flutuar: o
  acesso é o botão «Ajuda» da barra de topo.
- «Ocultar o Lápis» grava `lapis.character.hidden` no `localStorage` (por browser). Reativa-se no
  mesmo painel, em «Ajuda». Persistir no servidor exige migração: decisão pendente.

## Onde nunca aparece

Lista fechada por nome de rota em `App\Support\Help\LapisCharacterContext::EXCLUDED_ROUTES`:
grelhas e correção, resultados, pautas, quadro síntese, classificações, avaliação individual,
relatórios, impressões/PDF/exportações, Sala de Aula e demonstração. Todos os elementos levam
ainda `print:hidden`. Ecrã novo de avaliação ou documento: acrescentar o padrão e um caso em
`tests/Feature/Help/LapisCharacterTest.php`.

## Recursos definitivos

Colocar em `public/images/lapis/`:

    lapis-<nn>-<atitude>-<c|c-mais>.webp

| nn | atitude | nn | atitude |
|----|---------|----|---------|
| 01 | sereno | 07 | concentrado |
| 02 | boas-vindas | 08 | curioso |
| 03 | a-escuta | 09 | cumplice |
| 04 | pensativo | 10 | tranquilizador |
| 05 | disponivel | 11 | discreto |
| 06 | contente | 12 | em-repouso |

Até 96 px de altura efetiva usa-se `c-mais`; acima, `c`. O protótipo só desenha a 11 (canto) e a
01 (painel), ambas a 72 px: bastam `lapis-11-discreto-c-mais.webp` e
`lapis-01-sereno-c-mais.webp`. Transparência real, proporção 2:3 (a caixa é 48 × 72 px; usar
pelo menos 2×, 96 × 144), margem ótica constante. A 11 precisa de pose própria virada para a
esquerda: não espelhar (inverte a assinatura).

Sem o ficheiro (ou se falhar a carregar) aparece a **figura provisória**, um SVG neutro que não
imita a personagem.

### Verificar

1. Copiar os ficheiros e recarregar: o servidor lista o que existe; só esses são pedidos.
2. No inspetor, `[data-lapis-character] img` presente (e `data-lapis-figure="provisório"` ausente).
3. Claro e escuro: sem halos; contraste figura/fundo ≥ 3:1 (se falhar, placa tonal, não sombra).
4. Peso: alvo < 15 KB por pose.

## D1 e D2

As variantes visuais vivem noutro ramo. O componente usa só os tokens do tema (`popover`,
`border`, `accent`, `ring`, `primary`), por isso herda as variantes; para verificar, fazer o
merge local num ramo à parte e capturar com `?design=d1` e `?design=d2`.
