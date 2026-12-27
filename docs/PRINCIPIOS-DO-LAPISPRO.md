# Princípios do Lapispro

**Referência normativa comum e obrigatória do projeto.** Vale para todas as ferramentas (Claude, Codex e outras que venham a intervir), sessões, agentes e subagentes, no planeamento, na implementação e na revisão. As instruções próprias de cada ferramenta (`CLAUDE.md`, `AGENTS.md`) respeitam este documento e não o repetem.

*A tecnologia apoia. O professor transforma.*

**Como ler o estado de cada princípio:**
- **[A]**: aprovado pelo responsável; é norma.
- **[P]**: proposta por validar; aplica-se a título provisório e **não** é norma definitiva.
- A fonte segue entre parênteses. «§n» remete para a especificação de requisitos referida no `CLAUDE.md`.

Os procedimentos detalhados vivem nos documentos referidos. Aqui ficam os princípios. Aplicam-se **independentemente da área funcional, do regime de ensino ou do plano comercial**.

---

> ### Princípio orientador **[A]**
>
> **A simplicidade de utilização é um requisito de qualidade e um critério formal de aceitação de cada funcionalidade do Lapispro. Cada evolução deve aumentar as capacidades da plataforma sem aumentar desnecessariamente a dificuldade de a utilizar. Cabe ao sistema absorver a complexidade técnica sempre que isso seja compatível com o rigor pedagógico, a transparência, a segurança e a autonomia do professor.**
>
> ### Ambição **[A]**
>
> **O Lapispro deve ser suficientemente simples para conquistar um professor nos primeiros minutos e suficientemente completo para continuar a responder às suas necessidades ao fim de vários anos de utilização.**

*A redação original é do responsável, de 25/12/2026.*

---

## 1. Identidade, missão e visão

- **[A]** O Lapispro é uma aplicação para professores do ensino básico, secundário, profissional e superior, que apoia a avaliação, o acompanhamento e a relação pedagógica. (`.impeccable.md`; o resumo em inglês no topo do `CLAUDE.md` ainda diz só «basic/secondary» e cede a este)
- **[A]** A missão e a ambição estão no topo deste documento: simples no primeiro contacto e completo ao fim de anos.
- **[A]** A marca é **Sério · Próximo · Claro**. Nada inventado: sem estatísticas, logótipos, testemunhos ou funcionalidades que não existem. (`.impeccable.md`)

## 2. Princípios pedagógicos

- **[A]** Sete pilares da relação com o professor: **Confiança, Autonomia, Proximidade, Leveza, Inteligência, Continuidade, Identificação**. Toda a alteração responde à pergunta: **«Esta alteração ajuda o professor a terminar o dia com maior tranquilidade?»** (Documento Orientador, 24/12/2026)
- **[A]** As regras pedagógicas não se inventam. Uma regra nova de cálculo ou de avaliação é decisão do responsável. (§1; `docs/adr/0004-pedagogical-calculation-rules.md`)
- **[A]** As regras não negociáveis de avaliação (§13.3), a Definição de Concluído (§30) e o «Não fazer sem perguntar» (§31) estão no `CLAUDE.md`, com espelho no `AGENTS.md`, e não se repetem aqui.

## 3. Autonomia e responsabilidade do professor

- **[A]** **O professor decide.** O sistema propõe e nunca confirma uma classificação por si. (§3.3)
- **[A]** Sempre que a plataforma puder evitar um erro sem retirar autonomia ao professor, deve fazê-lo. (responsável)
- **[A]** **Inteligência funcional:** «Sempre que a plataforma já disponha de informação suficiente para simplificar uma operação, deve aproveitá-la, preservando a autonomia e a capacidade de decisão do professor.» (responsável, 25/12/2026)
- **[P]** Limite: o sistema automatiza configuração e predefinições; nunca decide por si uma classificação, uma menção, uma exclusão ou outra decisão pedagógica sobre um aluno; **nunca preenche resultados de alunos**. (coordenação)

## 4. Simplicidade de utilização

O princípio orientador está no topo deste documento (ver também `docs/product-direction.md` §6.1, ponto 7).

**[A] Os doze princípios de conceção** (responsável, 25/12/2026):

1. **Simplicidade por omissão.** «Apresentar inicialmente apenas o essencial para a realização da tarefa.»
2. **Descoberta progressiva.** «Disponibilizar opções avançadas à medida que se tornam necessárias, sem sobrecarregar o utilizador inicial.»
3. **Configurações inteligentes.** «Utilizar valores predefinidos adequados ao contexto pedagógico, facilmente identificáveis e alteráveis.»
4. **Economia de ações.** «Reduzir operações repetitivas, deslocações entre ecrãs, confirmações redundantes e introdução duplicada de informação.»
5. **Consistência.** «Manter padrões comuns de navegação, terminologia, apresentação, comportamento e interação em toda a plataforma.»
6. **Contextualização.** «Apresentar as ações no momento e no local em que fazem sentido para o professor.»
7. **Reversibilidade.** «Permitir corrigir decisões e recuperar de enganos sem receio de perder trabalho.»
8. **Transparência.** «Assegurar que o professor compreende os resultados, os cálculos, os estados e as consequências das suas decisões.»
9. **Acessibilidade.** «Considerar diferentes níveis de literacia digital, capacidades visuais, dispositivos e condições de utilização.»
10. **Preservação do trabalho.** «Garantir que ações correntes, como recarregar uma página, utilizar o botão «Atrás», mudar de dispositivo ou fechar um separador, não provocam perdas silenciosas de informação.»
11. **Inteligência funcional.** O texto aprovado e o limite proposto estão na secção 3.
12. **Contenção funcional.** «Antes de acrescentar um novo botão, menu, separador, configuração ou ecrã, avaliar se a necessidade pode ser satisfeita através da simplificação, reorganização ou reutilização de elementos existentes.»

- **[A]** «A sofisticação do motor de avaliação deve ser compatível com uma experiência de utilização simples e natural. O professor deve poder começar com muito pouco e aprofundar a utilização da plataforma ao seu próprio ritmo.»
- **[A]** Em contexto de aula: «Cada registo deve exigir o mínimo de interrupção possível, preservando a fundamentação, a rastreabilidade e a integridade da informação.» (responsável, 25/12/2026)
- **[A]** **Complexidade acumulada.** Em cada evolução relevante avalia-se o impacto no conjunto e o que se pode retirar, unificar, automatizar ou passar para segundo plano. Não há regra quantitativa de compensação. (responsável, 25/12/2026)
- **[A]** Servir os três perfis (pouca experiência digital, regular, avançado) sem impor ao primeiro a complexidade do terceiro. (responsável, 25/12/2026)
- **[P]** Fazê-lo por descoberta progressiva em cada ecrã, e não por um modo simples/avançado global. (coordenação)
- **[A]** Configuração inicial progressiva, essencial antes de complementar, ajuda contextual, poder interromper e retomar. (`docs/product-direction.md` §7.1)
- **[A]** Na comunicação com o professor usa-se a 3.ª pessoa, com sujeito subentendido; nunca «tu» nem «você». (responsável, 25/12/2026)

## 5. Critérios de aceitação de funcionalidades

- **[A]** «A simplicidade de utilização passa a constituir um critério formal de aceitação de cada nova funcionalidade, a par da correção dos cálculos, da integridade dos dados, da segurança, da privacidade e da qualidade técnica.» (responsável, 25/12/2026)
- **[A]** A Definição de Concluído (§30) está no `CLAUDE.md`, com espelho no `AGENTS.md`, e não se repete aqui.
- **[A]** «Uma funcionalidade tecnicamente correta, com todos os testes automáticos aprovados, **pode e deve** ser considerada insuficiente para aceitação se apresentar dificuldades de utilização relevantes.»
- **[A]** «Uma revisão independente deverá poder recomendar a correção ou reformulação de uma funcionalidade por razões de usabilidade, mesmo quando a implementação técnica esteja correta.»
- **[A]** Uma PR com impacto na experiência leva um **parecer de usabilidade**: `ACEITAR` · `ACEITAR COM NOTAS` · `CORRIGIR` · `REPENSAR`. A avaliação é proporcional à alteração, sem burocracia. (responsável, 25/12/2026)

**[A] Antes da implementação, avaliar:**
- o problema real que se pretende resolver;
- a frequência de utilização prevista;
- os utilizadores que beneficiarão;
- a possibilidade de resolver através de mecanismos existentes;
- o impacto na simplicidade global;
- a alternativa mais simples que satisfaça integralmente a necessidade.

**[A] Durante a implementação, garantir:**
- coerência com os padrões existentes;
- minimização dos passos;
- ausência de configurações desnecessárias;
- proteção contra perda de informação;
- comportamentos previsíveis;
- compatibilidade com os diferentes contextos de utilização.

**[A] As doze perguntas de verificação:**
1. «Um professor que nunca utilizou a plataforma percebe intuitivamente o que deve fazer?»
2. «Consegue identificar onde iniciar a operação?»
3. «Compreende a terminologia utilizada?»
4. «Consegue concluir a tarefa sem consultar um manual ou pedir ajuda?»
5. «Existem passos, cliques, confirmações ou configurações dispensáveis?»
6. «A plataforma pode assumir automaticamente alguma decisão segura e reversível?» (com o limite proposto na secção 3)
7. «É evidente o que acontece depois de cada ação?»
8. «É possível corrigir um engano com facilidade?»
9. «As mensagens de erro explicam o problema e indicam como resolvê-lo?»
10. «A funcionalidade acrescenta complexidade visual ou cognitiva a quem não precisa dela?»
11. «A experiência mantém-se simples nos diferentes dispositivos previstos?»
12. «A nova funcionalidade dificulta algum percurso anteriormente simples?»

- **[A]** Os **percursos reais no browser** (oito condições), a distinção entre agentes e professores e os três perfis de utilização estão em `docs/usabilidade.md` §4.
- **[P]** **Níveis N0, N1 e N2**, com 4 perguntas essenciais nas N1 e as 12 nas N2. Um «sim» sem prova conta como não verificado. Pelo menos uma simplificação é proposta ou justificada. (coordenação; procedimento em `docs/usabilidade.md`)

## 6. Rigor e transparência da avaliação

- **[A]** O cálculo é determinístico e usa `DECIMAL`, nunca `float`, em tudo o que se torna nota. (§24.4)
- **[A]** A classificação de um elemento de avaliação por pontos é o desempenho efetivamente demonstrado nele: pontuação obtida / cotação total aplicável × 100. O desempenho por domínio mantém-se; a média ponderada dos domínios é um indicador complementar, legítimo na avaliação periódica, secundário na grelha, e nunca substitui a classificação do elemento. (responsável, 27/12/2026, DEC-RESP-20261227-S; `docs/adr/0022-classificacao-do-elemento-e-o-desempenho-demonstrado.md`)
- **[A]** As regras de cálculo estão decididas no ADR-0004. Implementar um modo novo é decisão pedagógica. A explicação do resultado nomeia sempre a fase aplicada. (`docs/adr/0004-pedagogical-calculation-rules.md`)
- **[A]** O mesmo conceito pedagógico tem o mesmo significado, a mesma designação e o mesmo comportamento em ecrãs, pautas, relatórios, exportações e explicações, respeitando cada formato. Os valores exatos usados no cálculo e nas decisões preservam-se. (responsável, 25/12/2026)
- **[A]** Os estados «Faltou», «Não aplicável», «Não realizado», «Por avaliar» e o zero mantêm a sua identidade em todas as superfícies. (responsável, 25/12/2026)
- **[A]** A apresentação dos resultados é compreensível e não induz interpretações erradas.

## 7. Integridade e preservação dos dados

- **[A]** Não há recálculo retroativo silencioso de momentos consolidados. Uma alteração capaz de modificar classificações, direitos dos alunos ou resultados confirmados aguarda decisão expressa. (responsável)
- **[A]** Para corrigir um engano depois de concluir, o impacto é mostrado antes, há confirmação expressa quando a alteração afetar resultados, o recálculo é coerente, a alteração fica registada e nada muda em silêncio. (responsável, 25/12/2026)
- **[A]** **Preservação do trabalho:** recarregar, «Atrás», mudar de aparelho ou fechar o separador nunca perde informação em silêncio. (responsável, 25/12/2026)
- **[A]** Não se apaga histórico sem perguntar (§31); as migrações seguem a Definição de Concluído (§30). Texto no `CLAUDE.md`.
- **[A]** **Liberdade e reversibilidade da configuração pedagógica.** O LÁPISPRO deve permitir ao professor corrigir, reorganizar e reformular os seus critérios de avaliação em qualquer momento, mesmo quando já existem instrumentos corrigidos, preservando o trabalho realizado, assegurando a coerência dos resultados e minimizando a necessidade de intervenção manual. As evidências de avaliação devem ser independentes dos critérios utilizados para as interpretar. A configuração inicial nunca deve constituir uma barreira à continuidade da utilização da plataforma. Uma funcionalidade nova que dependa de critérios não pode tornar irreversível uma escolha de configuração nem obrigar a reintroduzir pontuações, recriar turmas, alunos ou instrumentos, ou abrir um ano letivo artificial. (responsável, 27/12/2026, DEC-RESP-20261227-T)

## 8. Segurança e privacidade

- **[A]** A aplicação trata dados de alunos, na maioria menores. Proteção de dados, isolamento por organização e rastreabilidade são requisitos estruturais. (`CLAUDE.md`)
- **[A]** Tenancy, envio de dados a serviços externos (§31) e identificadores nos URL (§11.2): ver `docs/adr/0002-container-resolved-tenancy.md` e o `CLAUDE.md`, com espelho no `AGENTS.md`.
- **[A]** Na Sala de Aula, só se projeta o que o professor seleciona em «Mostrar no ecrã»; em «Registos mais recentes» e no Painel, os nomes ficam ocultos por omissão. (D-7, responsável, 25/12/2026)
- **[A]** O repositório é **público**: nada de documentos internos sensíveis nem de dados reais. (responsável)

## 9. Acessibilidade e inclusão

- **[A]** WCAG 2.2 AA. (`.impeccable.md`; `DESIGN.md`)
- **[A]** Mínimo de 12 px no ecrã e alvos de toque de 44 px no telemóvel. (responsável, 25/12/2026)
- **[A]** A cor não estigmatiza o aluno, guarda-se para o que exige atenção e nunca é o único portador da informação. O nível negativo aparece em tom neutro. (responsável, 25/12/2026)
- **[A]** Pensar em diferentes literacias digitais, capacidades visuais, dispositivos e condições de uso. (responsável, 25/12/2026)
- **[A]** A Educação Especial e a inclusão estão integradas no modelo pessoal e no institucional. (`docs/product-direction.md` §1, §8)

## 10. Arquitetura funcional e regimes de ensino

- **[A]** Os direitos funcionais ficam em tabelas (módulos, planos), e as rotas são protegidas por `module:`. A verificação faz-se no servidor; esconder um menu é só apresentação. (§8.2)
- **[A]** **O Ensino Superior é uma frente autónoma.** Não se transportam para ele configurações, terminologia e fluxos que só fazem sentido no básico e secundário. (responsável, 25/12/2026)
- **[A]** Navegação: preservar o contexto, usar padrões uniformes e seguir percursos orientados para tarefas reais. (`docs/product-direction.md` §6.1)
- **[P]** **Cinco pilares funcionais:** Planeamento pedagógico · Gestão da aula · Registo e acompanhamento das aprendizagens · Avaliação e classificação · Comunicação e prestação de contas, com a IA como dimensão transversal. (responsável, 25/12/2026, **em análise**; não define menus)

## 11. Utilização responsável da inteligência artificial

- **[A]** Reativar a IA na plataforma e escolher um fornecedor são decisões do responsável. (responsável; §31)
- **[A]** A IA nunca decide pelo professor, e nenhum dado identificativo de um aluno vai para um serviço externo sem autorização. (§3.3; §31)
- **[P]** Nenhuma funcionalidade depende da IA para ser simples. (coordenação)

## 12. Sustentabilidade económica e eficiência de recursos

- **[A]** Gerir os agentes e as sessões com critério:
  - reutilizar análises e revisões que continuem válidas;
  - evitar duplicação e consultas repetitivas;
  - usar verificações automáticas para tarefas repetitivas;
  - fechar o que terminou.

  (responsável, 25/12/2026)
- **[A]** Não criar burocracia nem consumo de recursos desproporcionados ao benefício. (responsável, 25/12/2026)
- **[A]** As decisões comerciais, os preços, as fronteiras entre planos e qualquer despesa pertencem ao responsável. (§31; responsável)

## 13. Qualidade técnica e prevenção de regressões

- **[A]** Cada integração na main leva a versão em `config/app.php` e o `CHANGELOG.md`, com `composer ci:check` verde; as PR de frente abrem sem versão. (responsável, 25/12/2026)
- **[A]** A bateria completa corre sobre o candidato final a publicação. Não se reduz a cobertura para ganhar velocidade nem se desligam guardas para ultrapassar bloqueios. (responsável, 25/12/2026)
- **[A]** Publicar em produção, migrar em produção e ativar funcionalidades em experimentação exige autorização expressa. (§31; responsável)
- **[P]** As guardas automáticas são preferíveis a listas de verificação manuais quando é possível medir. (prática em vigor; ver `docs/usabilidade.md` §6)

## 14. Colaboração e independência crítica entre agentes

- **[A]** Revisão independente e adversarial depois de cada alteração não trivial. Todo o parecer diz o **âmbito revisto, a versão analisada e as limitações**. (responsável, 24/12/2026)
- **[A]** Não há concordância automática. Uma discordância fundamentada é explicitada, com alternativas. (responsável)
- **[A]** A verificação por agentes distingue-se da validação por professores reais. Quem conhece a arquitetura avalia mal a intuitividade, e os ensaios com professores têm importância crescente. (responsável, 25/12/2026)
- **[A]** Uma contradição entre instruções ou entre frentes é identificada e comunicada, e não resolvida em silêncio. Reconciliar informação contraditória cabe à coordenação, não ao responsável. (responsável)

## 15. Governação e alteração dos princípios

- **[A]** **Este documento é a fonte única dos princípios transversais.** Cada princípio tem uma só fonte normativa, e as instruções de cada ferramenta respeitam-no e remetem para ele. (responsável, 25/12/2026)
- **[P]** **Precedência** (proposta da coordenação, por aprovar):
  - uma decisão expressa do responsável prevalece sobre qualquer texto anterior que contrarie, até ser incorporada no documento próprio;
  - a especificação de requisitos («Requirements authority» no `CLAUDE.md`) prevalece nos requisitos; os ADR e `docs/domain-model.md` prevalecem nas decisões que registam, e um ADR posterior à especificação prevalece sobre ela no que decide;
  - `DESIGN.md` e `.impeccable.md` prevalecem no design; `docs/product-direction.md` na direção do produto;
  - este documento prevalece nos princípios transversais;
  - os ficheiros de cada ferramenta (`CLAUDE.md`, `AGENTS.md`) contêm as regras operacionais, que não contrariam este documento;
  - qualquer divergência é comunicada antes de agir.
- **[A]** «A aplicação destes princípios não pode depender da memória de uma sessão, da iniciativa individual de um agente ou da intervenção reiterada do responsável.» (responsável, 25/12/2026)
- **[A]** As alterações ficam no controlo de versões. **As alterações substantivas aos princípios estratégicos dependem de autorização expressa do responsável.** (responsável, 25/12/2026)
- **[A]** Uma ferramenta de IA nova que intervenha no projeto enquadra-se nesta arquitetura: lê este documento e tem as suas instruções próprias, que remetem para ele. (responsável, 25/12/2026)
- **[A]** A validação no repositório é automática (`tests/Feature/Documentation/PrinciplesArchitectureTest.php`). Verifica que este documento existe com as quinze secções, os doze princípios, o princípio orientador e a ambição; que o `CLAUDE.md` e o `AGENTS.md` mantêm a declaração obrigatória; que os agentes remetem para ele; e que as referências a ficheiros existem.
- **[A]** As decisões reservadas ao responsável estão em §31 e nas decisões registadas. Quando uma é necessária, prossegue-se com o trabalho independente que não dependa dela.
