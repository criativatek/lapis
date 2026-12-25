# Princípios do Lapispro

**Referência normativa comum e obrigatória do projeto.** Vale para todas as ferramentas (Claude, Codex e outras que venham a intervir), sessões, agentes e subagentes, no planeamento, na implementação e na revisão. As instruções próprias de cada ferramenta (`CLAUDE.md`, `AGENTS.md`) respeitam este documento e não o repetem.

*A tecnologia apoia. O professor transforma.*

**Como ler o estado de cada princípio:**
- **[A]**: aprovado pelo responsável; é norma.
- **[P]**: proposta por validar; aplica-se a título provisório e **não** é norma definitiva.
- A fonte segue entre parênteses. «§n» remete para a especificação de requisitos referida no `CLAUDE.md`.

Os procedimentos detalhados vivem nos documentos referidos. Aqui ficam os princípios.

---

## 1. Identidade, missão e visão

- **[A]** O Lapispro é uma aplicação para professores do ensino básico e secundário, e também do ensino superior, que apoia a avaliação, o acompanhamento e a relação pedagógica. (`CLAUDE.md`; frente do Ensino Superior)
- **[A]** A ambição é ser suficientemente simples para conquistar um professor nos primeiros minutos, e suficientemente completo para continuar a responder às suas necessidades ao fim de vários anos de utilização. (responsável, 25/12/2026)
- **[A]** A marca é **Sério · Próximo · Claro**. Nada inventado: sem estatísticas, logótipos, testemunhos ou funcionalidades que não existem. (`.impeccable.md`)

## 2. Princípios pedagógicos

- **[A]** Sete pilares da relação com o professor: **Confiança, Autonomia, Proximidade, Leveza, Inteligência, Continuidade, Identificação**. Toda a alteração responde à pergunta: **«Esta alteração ajuda o professor a terminar o dia com maior tranquilidade?»** (Documento Orientador, 24/12/2026)
- **[A]** As regras pedagógicas não se inventam. Uma regra nova de cálculo ou de avaliação é decisão do responsável. (§1; `docs/adr/0004-pedagogical-calculation-rules.md`)
- **[A]** Regras que não se negociam (§13.3):
  - vazio não é zero;
  - «Não aplicável» não entra no denominador;
  - a entrada tardia não transforma elementos anteriores em zeros;
  - uma versão ativa de perfil fica congelada.

## 3. Autonomia e responsabilidade do professor

- **[A]** **O professor decide.** O sistema propõe e nunca confirma uma classificação por si. (§3.3)
- **[A]** Sempre que a plataforma puder evitar um erro sem retirar autonomia ao professor, deve fazê-lo. (responsável)
- **[A]** O sistema automatiza configuração, predefinições e preenchimento. **Nunca** decide por si uma classificação, uma menção, uma exclusão ou outra decisão pedagógica sobre um aluno. (responsável, 25/12/2026, «inteligência funcional»)

## 4. Simplicidade de utilização

- **[A]** **A simplicidade de utilização é um requisito de qualidade e um critério formal de aceitação de cada funcionalidade do Lapispro. Cada evolução deve aumentar as capacidades da plataforma sem aumentar desnecessariamente a dificuldade de a utilizar. Cabe ao sistema absorver a complexidade técnica sempre que isso seja compatível com o rigor pedagógico, a transparência, a segurança e a autonomia do professor.** (responsável, 25/12/2026; também `docs/product-direction.md` §6.1, ponto 7)
- **[A]** Princípios de conceção (responsável, 25/12/2026):
  1. **simplicidade por omissão**;
  2. **descoberta progressiva**;
  3. **configurações inteligentes**;
  4. **economia de ações**;
  5. **consistência**;
  6. **contextualização**;
  7. **reversibilidade**;
  8. **transparência**;
  9. **acessibilidade**;
  10. **preservação do trabalho**;
  11. **inteligência funcional** (com o limite da secção 3);
  12. **contenção funcional**: antes de um botão, menu, ecrã ou configuração novo, ver se basta simplificar, reorganizar ou reutilizar.
- **[A]** O professor começa com muito pouco e aprofunda ao seu ritmo. A sofisticação do motor tem de ser compatível com uma experiência simples.
- **[A]** **Complexidade acumulada.** Em cada evolução relevante avalia-se o impacto no conjunto e o que se pode retirar, unificar, automatizar ou passar para segundo plano. Não há regra quantitativa de compensação. (responsável, 25/12/2026)
- **[A]** Servir os três perfis (pouca experiência digital, regular, avançado) sem impor ao primeiro a complexidade do terceiro. (responsável, 25/12/2026)
- **[P]** Fazê-lo por descoberta progressiva em cada ecrã, e não por um modo simples/avançado global. (coordenação)
- **[A]** Configuração inicial progressiva, essencial antes de complementar, ajuda contextual, poder interromper e retomar. (`docs/product-direction.md` §7.1)
- **[A]** Na comunicação com o professor usa-se a 3.ª pessoa, com sujeito subentendido; nunca «tu» nem «você». (DT-16)

## 5. Critérios de aceitação de funcionalidades

- **[A]** Uma funcionalidade só está concluída quando cumpre a Definição de Concluído (§30): autorização no servidor, isolamento por organização, validação no servidor, estados de erro e de carregamento, testes verdes, Pint e Larastan limpos, documentação, sem dados reais, migrações reversíveis, impacto nos planos e na proteção de dados, e passos de validação manual.
- **[A]** **A usabilidade é critério de aceitação.** Uma funcionalidade tecnicamente correta, com os testes verdes, pode ser recusada por dificuldades de utilização relevantes. (responsável, 25/12/2026)
- **[A]** Uma PR com impacto na experiência leva um **parecer de usabilidade**: `ACEITAR` · `ACEITAR COM NOTAS` · `CORRIGIR` · `REPENSAR`. A avaliação é proporcional à alteração, sem burocracia. (responsável, 25/12/2026)
- **[P]** **Níveis N0, N1 e N2**, com 4 ou 12 perguntas. Um «sim» sem prova conta como não verificado. Pelo menos uma simplificação é proposta ou justificada. (coordenação; procedimento em `docs/usabilidade.md`)

## 6. Rigor e transparência da avaliação

- **[A]** O cálculo é determinístico e usa `DECIMAL`, nunca `float`, em tudo o que se torna nota. (§24.4)
- **[A]** As regras de cálculo estão decididas no ADR-0004. Implementar um modo novo é decisão pedagógica. A explicação do resultado nomeia sempre a fase aplicada. (`docs/adr/0004-pedagogical-calculation-rules.md`)
- **[A]** O mesmo conceito pedagógico tem o mesmo significado, a mesma designação e o mesmo comportamento em ecrãs, pautas, relatórios, exportações e explicações, respeitando cada formato. Os valores exatos usados no cálculo e nas decisões preservam-se. (responsável, 25/12/2026)
- **[A]** Os estados «Faltou», «Não aplicável», «Não realizado», «Por avaliar» e o zero mantêm a sua identidade em todas as superfícies. (responsável, 25/12/2026, 13.6)
- **[A]** A apresentação dos resultados é compreensível e não induz interpretações erradas.

## 7. Integridade e preservação dos dados

- **[A]** Não há recálculo retroativo silencioso de momentos consolidados. Uma alteração capaz de modificar classificações, direitos dos alunos ou resultados confirmados aguarda decisão expressa. (responsável)
- **[A]** Para corrigir um engano depois de concluir, o impacto é mostrado antes, há confirmação expressa, o recálculo é coerente, a alteração fica registada e nada muda em silêncio. (responsável, 25/12/2026, 13.2)
- **[A]** **Preservação do trabalho:** recarregar, «Atrás», mudar de aparelho ou fechar o separador nunca perde informação em silêncio. (responsável, 25/12/2026)
- **[A]** Não se apaga histórico, e as migrações são reversíveis. (§31; §30)

## 8. Segurança e privacidade

- **[A]** A aplicação trata dados de alunos, na maioria menores. Proteção de dados, isolamento por organização e rastreabilidade são requisitos estruturais. (`CLAUDE.md`)
- **[A]** O tenant vive no contentor e nunca há fallback para «todas as organizações». (ADR-0002)
- **[A]** Nenhum dado identificativo de um aluno vai para um serviço externo sem autorização. (§31)
- **[A]** Nos URL expostos usa-se ULID e nunca ids sequenciais. (§11.2)
- **[A]** Só se projeta o que o professor escolhe. Os nomes ficam ocultos por omissão onde o ecrã pode ser visto por outros. (D-7)
- **[A]** O repositório é **público**: nada de documentos internos sensíveis nem de dados reais. (responsável)

## 9. Acessibilidade e inclusão

- **[A]** WCAG 2.2 AA. (`.impeccable.md`; `DESIGN.md`)
- **[A]** Mínimo de 12 px no ecrã e alvos de toque de 44 px no telemóvel. (D1)
- **[A]** A cor não estigmatiza o aluno, guarda-se para o que exige atenção e nunca é o único portador da informação. O nível negativo aparece em tom neutro. (D-4; 13.3)
- **[A]** Pensar em diferentes literacias digitais, capacidades visuais, dispositivos e condições de uso. (responsável, 25/12/2026)
- **[A]** A Educação Especial e a inclusão estão integradas no modelo pessoal e no institucional. (`docs/product-direction.md` §1, §8)

## 10. Arquitetura funcional e regimes de ensino

- **[A]** Os direitos funcionais ficam em tabelas (módulos, planos), e as rotas são protegidas por `module:`. A verificação faz-se no servidor; esconder um menu é só apresentação. (§8.2)
- **[A]** **O Ensino Superior é uma frente autónoma.** Não se transportam para ele configurações, terminologia e fluxos que só fazem sentido no básico e secundário. (responsável, 25/12/2026)
- **[A]** Navegação: preservar o contexto, usar padrões uniformes e seguir percursos orientados para tarefas reais. (`docs/product-direction.md` §6.1)
- **[P]** **Cinco pilares funcionais:** Planeamento pedagógico · Gestão da aula · Registo e acompanhamento das aprendizagens · Avaliação e classificação · Comunicação e prestação de contas, com a IA como dimensão transversal. (responsável, 25/12/2026, **em análise**; não define menus)

## 11. Utilização responsável da inteligência artificial

- **[A]** A IA da plataforma está **desligada**. Reativá-la e escolher um fornecedor são decisões do responsável. (responsável; §31)
- **[A]** A IA nunca decide pelo professor, e nenhum dado identificativo de um aluno vai para um serviço externo sem autorização. (§3.3; §31)
- **[A]** Nenhuma funcionalidade depende da IA para ser simples. (responsável, 25/12/2026)

## 12. Sustentabilidade económica e eficiência de recursos

- **[A]** Gerir os agentes e as sessões com critério:
  - reutilizar análises e revisões que continuem válidas;
  - evitar duplicação e consultas repetitivas;
  - usar verificações automáticas para tarefas repetitivas;
  - fechar o que terminou.

  (responsável, DEC-L ponto 9)
- **[A]** Não criar burocracia nem consumo de recursos desproporcionados ao benefício. (responsável, 25/12/2026)
- **[A]** As decisões comerciais, os preços, as fronteiras entre planos e qualquer despesa pertencem ao responsável. (§31; responsável)

## 13. Qualidade técnica e prevenção de regressões

- **[A]** Cada commit leva a versão em `config/app.php` e o `CHANGELOG.md`, com `composer ci:check` verde. (`docs/workflow.md`)
- **[A]** A bateria completa corre sobre o candidato final a publicação. Não se reduz a cobertura para ganhar velocidade nem se desligam guardas para ultrapassar bloqueios. (responsável, DEC-L ponto 5)
- **[A]** Publicar em produção, migrar em produção e ativar funcionalidades em experimentação exige autorização expressa. (§31; responsável)
- **[A]** As guardas automáticas são preferíveis a listas de verificação manuais quando é possível medir. (prática em vigor; ver `docs/usabilidade.md` §6)

## 14. Colaboração e independência crítica entre agentes

- **[A]** Revisão independente e adversarial depois de cada alteração não trivial. Todo o parecer diz o **âmbito revisto, a versão analisada e as limitações**. (responsável, 24/12/2026)
- **[A]** Não há concordância automática. Uma discordância fundamentada é explicitada, com alternativas. (responsável)
- **[A]** A verificação por agentes distingue-se da validação por professores reais. Quem conhece a arquitetura avalia mal a intuitividade, e os ensaios com professores têm importância crescente. (responsável, 25/12/2026)
- **[A]** Uma contradição entre instruções ou entre frentes é identificada e comunicada, e não resolvida em silêncio. Reconciliar informação contraditória cabe à coordenação, não ao responsável. (responsável)

## 15. Governação e alteração dos princípios

- **[A]** **Este documento é a fonte única dos princípios transversais.** Cada princípio tem uma só fonte normativa, e as instruções de cada ferramenta respeitam-no e remetem para ele. (responsável, 25/12/2026)
- **[A]** As alterações ficam no controlo de versões. **As alterações substantivas aos princípios estratégicos dependem de autorização expressa do responsável.** (responsável, 25/12/2026)
- **[A]** Uma ferramenta de IA nova que intervenha no projeto enquadra-se nesta arquitetura: lê este documento e tem as suas instruções próprias, que remetem para ele. (responsável, 25/12/2026)
- **[A]** A validação no repositório é automática (`tests/Feature/Documentation/PrinciplesArchitectureTest.php`). Verifica três coisas: que este documento existe, que o `CLAUDE.md` e o `AGENTS.md` mantêm a declaração obrigatória, e que as referências aqui feitas a ficheiros existem.
- **[A]** As decisões reservadas ao responsável estão em §31 e nas decisões registadas. Quando uma é necessária, prossegue-se com o trabalho independente que não dependa dela.
