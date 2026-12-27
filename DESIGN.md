# Design System — Lapispro (aplicação autenticada)

> Criado por /design-consultation a 2026-09-04, a partir de três vozes (Claude
> principal + Codex «Quiet Ledger» + subagente «Papel, Lápis, Tinta»), pesquisa
> competitiva (Additio, iDoceo) e um mockup **aprovado visualmente** (variante
> C2 em `~/.gstack/projects/criativatek-lapis/designs/design-system-20260904/`).
> O `.impeccable.md` continua a mandar no **site público**; este ficheiro manda
> na **app autenticada** e evolui — nunca contradiz — a mesma marca.

## Identidade «F» (0.335.0) — prevalece sobre o que abaixo contrariar

Aprovada pelo responsável para a aplicação autenticada (`<html data-app>`; as páginas públicas
e de entrada não mudam). Valores em `resources/css/app.css`; ajustes globais em
`resources/css/identidade.css`.

- **Barra lateral clara** integrada na página (`#F2F1EC`), no escuro **ardósia** (`#182131`).
  Atual: fundo azul suave, filete âmbar, 600. «Configuração e ajuda» recolhível no rodapé.
  «Aulas e Sumários» com o ícone num marcador âmbar (nunca fundo de linha nem filete).
- **Cor:** papel `#F8F7F3`, tinta `#191E28`, uma tinta de ação `#2153BD` (escuro `#8AB2F4`);
  contornos de campo a 3:1; selecionar não é agir (azul cheio só para agir).
- **Tipografia:** Instrument Sans em tudo; **a saudação do Painel em Manrope 600**
  (auto-alojada, `@fontsource-variable/manrope`), em vez de Newsreader.
- **Painel:** «Hoje» azul, «Sumários» verde e «Pendentes» âmbar (só quando há o que tratar),
  muito suaves, sempre com outro sinal além da cor.

## Contexto de produto

- **O que é:** avaliação para professores portugueses do básico/secundário —
  turmas, grelhas, propostas determinísticas, relatórios. Dados de menores.
- **Quando se usa:** fim do dia, portátil da escola ou telemóvel.
- **A coisa memorável (norte de todas as decisões):**
  **«Alguém tratou disto por mim.»** A emoção-assinatura é ALÍVIO.
- **Eureka de posicionamento:** a categoria (Additio «+150 funcionalidades»,
  iDoceo «Powerful. Helpful. Awesome.») vende PODER e mostra grelhas
  arco-íris. Poder é trabalho. O Lapispro mostra o ecrã **depois** do trabalho
  arrumado — o resumo, não a grelha.

## Direcção estética — «Papel, Lápis, Tinta»

- **Direcção:** o caderno de um professor extraordinariamente organizado:
  papel quente, precisão de registo pautado, calma de trabalho já arrumado.
- **A metáfora é o nome do produto:** proposta do sistema = escrita a
  **lápis** (cinza, itálico, sublinhado tracejado); decisão do professor =
  assente a **tinta** (navy, romano). Uma grelha diz de longe o que ainda é do
  sistema e o que já é de quem decide.
- **Decoração:** intencional — tinta de papel no fundo, lavagens âmbar raras;
  **zero padrões, clipes, rasgados ou skeuomorfismo** (decisão do dono:
  «não é preciso infantilizar»). Profissional e calmo, nunca fofo.
- **Referências:** a variante C2 aprovada; anti-referências: grelhas
  arco-íris do edtech, SaaS branco genérico, gamificação.

## Tipografia

- **UI (tudo):** Instrument Sans — mantida; jogo de pesos faz a hierarquia:
  **650** títulos, **600** subtítulos/rotulagem forte, **450** leitura, 520
  meta. Sentence case; maiúsculas só em códigos («7.º B»).
- **Voz humana (dose pequena):** **Newsreader** — APENAS na saudação do dia
  («Boa tarde, Ana.»), nas horas do «Arrumado» (itálico: *Guardado às 18:42*)
  e na frase de fecho (*Tudo guardado — já pode fechar.*). Nunca em botões,
  tabelas, títulos de secção ou navegação.
- **Dados/tabelas:** Instrument Sans com `font-variant-numeric: tabular-nums
  lining-nums`; decimais alinhados; números à direita. (Sem terceira fonte.)
- **Escala:** display 32/38·650 — heading 22/28·650 — subheading 17/24·600 —
  body 15/22·450 — table 14/20·450 — label 13/18·600 — meta 12/16·520.
- **Loading:** Google Fonts (Instrument Sans já servida; Newsreader
  `wght@400;500;600` + itálico), com fallback serif/sans real.

## Cor

- **Abordagem:** balanced. Uma regra acima de todas: **âmbar é cuidado/feito,
  nunca CTA e nunca aviso.**
- **Claro (papel):** fundo `#FAF8F2` (papel, nunca branco puro) · cartão
  `#FFFFFF` · tinta/texto e ACÇÃO `hsl(221 78% 50%)` (azul de agir — o `--primary` claro desde 0.125.0; era navy #1B2A46) ·
  secundário `#5C6577` · fios `#E8E4DA` · hover-linha `#F5F1E8` ·
  lápis-proposta `#646C7E` · **âmbar** `#F4BB57` + lavagem `#FBEED3` ·
  esmeralda guardado/dados `#0E7A5F` + `#E3F1EA` · erro de sistema `#B0392F`.
- **Escuro («ardósia», mesmo matiz 219 — já instalado na 0.119.0):** fundo
  `#0F1626`-família · superfícies `#16202F`/`#1D2A3F` · fios `#29364D` ·
  texto-giz `#EAE7DE` · secundário `#939DB0` · lápis `#8B93A6` · âmbar
  `#F4BB57` intocado · esmeralda `#3FAE8F` · erro `#D26A62`.
- **Semântica de estados:** continua em `lib/statusTone.ts` /
  `lib/qualitativeTone.ts` (verde/azul/âmbar/neutro sobre a paleta da casa; o
  nível negativo de uma escala fica neutro, dito pelo seu nome, D6/DT-14). O âmbar-marca vive no CHROME (item
  activo, foco, régua de secção, coluna activa, pilha do feito).
- **Avisos informativos = azul-céu** (`sky-50` com borda `sky-300` e texto
  `sky-900`; escuro `sky-950`/`sky-200`): o que pede atenção sem ser erro do
  sistema. A aplicação é progressiva; ainda há avisos âmbar noutras áreas.
- **«O vermelho nunca toca numa nota.»** Resultados baixos são tinta como os
  outros — a caneta vermelha é do professor, não da app. Vermelho = só erros
  de sistema. Corolário: zero gamificação (sem streaks, badges, mascotes).
- **Guardas:** `themeTokens.test.ts` já calcula AA dos pares nos dois temas e
  paridade de chaves — qualquer evolução destes valores passa por lá.

## Espaço

- **Base:** 4px; **escala deliberadamente irregular:** 4 · 8 · 12 · 16 · 24 ·
  32 · 48 · 64.
- **Densidade:** confortável-densa — linhas de grelha 40px (48px com
  controlos); padding de superfícies 24px (16px mobile); 32–48px entre
  regiões; alvos tácteis ≥44px. Cansaço pede menos alvos e mais separação,
  não espaço vazio gigante.

## Layout

- **Abordagem:** híbrida — grelha disciplinada nas listas e formulários;
  **entrada do dia editorial** (a home é «quanto falta», em prosa, antes de
  qualquer número: cabeçalho com três cartões → Pendências consultáveis →
  Arrumado hoje → «já pode fechar»).
- **Painel do Professor — blocos:** cabeçalho e régua «Hoje» fixos; por baixo,
  quatro blocos (Esta semana, Arrumado hoje, Progresso do período, As minhas
  turmas) numa **grelha por linhas** (container query a 56 rem, uma coluna
  abaixo), na ordem que o professor escolhe em «Organizar painel» (diálogo com
  botões Subir/Descer, sem arrastar; pré-visualização na própria página; só
  `localStorage`). Largos ocupam a linha, meios
  emparelham, um meio sem par ocupa a linha toda; **ordem do DOM = ordem visual
  = ordem do teclado, sem `dense` nem alturas artificiais**. Um bloco curto
  (Arrumado hoje vazio) é uma linha, não um cartão; um bloco alto sozinho
  divide-se em dois painéis em vez de esticar.
- **Grelhas de notas = registo pautado:** sem linhas verticais; fios
  horizontais 1px; nome do aluno fixo à esquerda (âncora humana, 500);
  cabeçalho sticky; lavagem âmbar té-nue na coluna activa; célula vazia =
  traço curto (vazio ≠ zero, §13.3, também no pixel); «não aplicável» sai
  visivelmente do ritmo; sem zebra; validação por linha, nunca célula a
  célula verde.
- **Largura:** listas densas a toda a largura da coluna (regra SUP-9S72UL);
  páginas de leitura `max-w-3xl/4xl` centradas.
- **Raio hierárquico:** controlo 6px · cartão 10px · painel 14px · pílula
  999px. Nada de arredondamento bolha universal. Sombras raras
  (`card-soft` existente); hierarquia por tom de fundo, borda e espaço.

## Movimento

- **Abordagem:** minimal-funcional com 3 gestos assinados, e mais nenhum:
  1. **Arrumar** — fechar uma grelha encaixa o cartão na pilha «Arrumado»
     (~280ms, assentamento físico curto) e escreve a hora em serifa itálica.
  2. **Tinta a fixar** — confirmar proposta: lápis→tinta em ~200ms
     (peso 400→500), sem modal, sem confete.
  3. **Já pode fechar** — autosave silencioso; no fim, a linha esmeralda
     «Tudo guardado — já pode fechar.» Dar autorização de ir embora é o momento
     mais fiel à marca.
- **Easing único:** `cubic-bezier(.22, 1, .36, 1)` (`--ease-relief`);
  duração micro 50-100ms · curta 150-250ms · média 250-400ms.
- `prefers-reduced-motion` respeitado; nunca animar notas a contar, nunca
  celebrar com confetti.

## Componentes de referência (já existem — usar, não recriar)

`PageHeader` · `StatCard` (tons amber/mint/sky/plain de `lib/surfaces.ts`) ·
`EmptyState` (vazio diz o próximo passo) · `TableShell` (+`head-class`) ·
`statusTone`/`qualitativeTone` (cor semântica pelo VALOR do enum) ·
`card-soft`. Novos ecrãs compõem com estas peças.

## Registo de decisões

| Data | Decisão | Racional |
|------|---------|----------|
| 2026-09-04 | Sistema criado; memorável = «alguém tratou disto por mim» | Escolha do dono em /design-consultation |
| 2026-09-04 | Metáfora lápis→tinta para proposta→decisão | Regra pedagógica §3.3 tornada assinatura visual on-name |
| 2026-09-04 | Âmbar ressemantizado: cuidado/feito no chrome; pílulas de dados intocadas | Ponte entre marca e statusTone sem partir o instalado |
| 2026-09-04 | Sem clipes/rasgado/skeuomorfismo | Feedback do dono no board: «não é preciso infantilizar» |
| 2026-09-04 | Newsreader em dose pequena (saudação/horas/fecho) | Voz «Próximo» sem virar revista; custo ~30KB aceite |
| 2026-09-04 | Home de fecho editorial (C2 aprovada) | Eureka: a categoria vende poder; nós vendemos alívio |
| 2026-09-04 | Vermelho nunca em notas; zero gamificação | Ética visível; a avaliação é do professor |
