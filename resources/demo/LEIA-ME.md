# Turma de demonstração — cenário e snapshot

**Dados fictícios.** Alunos, classificações e ponderações são inventados e
apresentados como exemplo, sem caráter normativo. Nenhum nome corresponde a uma
pessoa: são nomes inventados com apelidos de fantasia, todos marcados
«(fictício)».

## A chave (desligada por defeito)

A demonstração está atrás de `lapis.demo_class_enabled`
(`LAPIS_DEMO_CLASS_ENABLED`, `false` por defeito). Desligada, todas as rotas
`/demonstracao/*` respondem 404 — o recálculo livre e «Usar este perfil como
ponto de partida» incluídos (middleware `demo-class`, `RequireDemoClass`) —, as
props partilhadas não trazem `demoClassEnabled`, e o Painel não mostra os percursos de
entrada nem a ligação discreta. O gerador e a verificação da CI
(`lapis:demo:build --check`) não dependem dela. `DemoClassFlagTest` e
`DemoRealDataSeparationTest` provam a chave, a separação e a saída.

## Os dois ficheiros

| Ficheiro | O que é | Quem o escreve |
|---|---|---|
| `portugues-7.v1.json` | O **cenário**: só factos — 24 alunos, 5 domínios e ponderações de exemplo, 8 elementos, cotações, células (pontos, falta, «não aplicável», por registar), datas, as variações e o exemplo de decisão do professor. Nenhum resultado. | À mão, numa revisão. |
| `portugues-7.v1.snapshot.json` | O **snapshot**: o que o motor real calculou sobre o cenário — a pauta (`BuildEvaluationSheet`), por domínio, o estado de cada elemento, a pauta de cada variação e as três experiências (ver abaixo). | Só o gerador, `php artisan lapis:demo:build`. |

**Um só motor (arquitetura C).** O gerador semeia o cenário pelos serviços
reais de escrita (`ProfileBuilder`, `ActivateProfileVersion`,
`StudentEnrollmentService`, `InstrumentBuilder`, `RecordScores`,
`CompleteCorrection`) numa **SQLite em memória criada pelo próprio comando**
(`DemoGeneratorConnection`, com uma guarda que recusa qualquer outra ligação) e
lê-o pelos serviços reais de leitura. Nenhuma percentagem, nível ou proposta é
escrita à mão, e nenhuma fórmula foi adaptada.

**A CI regenera o snapshot e falha se ele diferir** (`lapis:demo:build --check`).
Quem mudar o motor, os serviços de leitura ou o cenário tem de regenerar, rever
o diff e confirmar que as situações abaixo continuam a existir
(`tests/Feature/Demo/DemoSnapshotTest.php` falha se alguma desaparecer). Se
desaparecerem, ajustam-se **os dados fictícios**, nunca o motor.

## O cenário

- Português, 7.º ano, «7.º X (turma fictícia)», 1.º período de 2026/2027.
- «Escala 1 a 5» do sistema, com as bandas do `SystemScalesSeeder`.
- Domínios do `DemoDataSeeder`, com ponderações **de exemplo**: Oralidade 20 %,
  Leitura 25 %, Educação Literária 20 %, Escrita 20 %, Gramática 15 %.
- 8 elementos diversificados: ficha diagnóstica (não conta), teste de
  compreensão leitora (com um item dividido entre Leitura e Escrita),
  apresentação oral, ficha de leitura da obra, questão-aula de gramática, texto
  de opinião (com bónus), teste do 1.º período e observação da participação oral.
- Casos difíceis: ingresso tardio (n.º 24, a 05/11), falta ao teste do período
  (n.º 7), «não aplicável» na apresentação oral (n.º 12), elemento diagnóstico,
  classificações por registar no «Texto de opinião» (n.ºs 2, 4, 9 e 11) e
  níveis 1 a 5 (n.º 15 no nível 1, n.º 3 no nível 5).
- **Bónus.** Por decisão do responsável, as células de bónus sem atribuição
  ficam vazias no exemplo original (contam como «por registar» e impedem a
  conclusão da correção, como na aplicação) e recebem, na variação «Concluir a
  correção», **valores fictícios explicitamente determinados** (0, e 2 pontos
  para o n.º 19), para a correção poder ser concluída. A regra da aplicação não
  foi alterada nem as células vazias foram convertidas em zero.
- Nenhum resultado passa de 100 % e todos os alunos têm nível, no exemplo
  original e em todas as variações (afirmado no teste).

## As variações pré-calculadas

1. **«Concluir a correção do «Texto de opinião»»** (`concluir-correcao`):
   regista as classificações em falta (n.º 2: 19/20 e 1 de bónus; n.º 4: 14/20 e
   1 de bónus; n.º 9: 3/20; n.º 11: falta), os bónus sem atribuição (0; n.º 19:
   2) e conclui a correção pelo serviço real, que agora a aceita.
2. **«Experimentar outras ponderações»** (`outras-ponderacoes`): as mesmas
   classificações com Oralidade 10 %, Leitura 20 %, Educação Literária 20 %,
   Escrita 30 % e Gramática 20 % (também fictícias).

## As sete situações e os valores que o motor deu

Valores do `normalized_value` (resultado global, em %) tal como o snapshot os traz.

Valores com seis casas, arredondados à 6.ª casa (meio para cima) como o motor os dá desde a D-3; nenhum nível nem proposta mudou com essa correção.

| # | Situação | Aluno | Antes (exemplo original) | Depois | Variação |
|---|---|---|---|---|---|
| 1 | A percentagem muda e o nível não | N.º 4, Dinis Tinteiro (fictício) | 75,043555 % · nível 4 | 75,307060 % · nível 4 | Concluir a correção |
| 2 | Passagem do nível 2 para o 3 | N.º 2, Bento Marcador (fictício) | 46,558731 % · nível 2 | 50,228033 % · nível 3 | Concluir a correção |
| 3 | A proposta de classificação muda | N.º 9, Iolanda Lápis (fictício) | 71,098311 % · nível 4 | 67,429009 % · nível 3 | Concluir a correção |
| 4 | Outras ponderações: uns mudam de nível, outros não | N.º 3, Celeste Caderno (fictício): 5 → 4; N.º 18, Sancho Marcador (fictício): 3 → 4; os outros 22 mudam só a percentagem (por exemplo, N.º 1: 84,066754 % → 83,519204 %, nível 4) | N.º 3: 89,661762 % · 5; N.º 18: 69,308027 % · 3 | N.º 3: 88,631574 % · 4; N.º 18: 69,908976 % · 4 | Outras ponderações |
| 5 | A cobertura muda por uma falta | N.º 11, Leonor Caderno (fictício) | 74,039073 % · nível 4 · sem aviso | 74,039073 % · nível 4 · **com aviso de cobertura** | Concluir a correção |
| 6 | O efeito de um bónus (abaixo do máximo) | N.º 19, Telma Caderno (fictício) | 77,822649 % · nível 4 | 78,277194 % · nível 4 | Concluir a correção |
| 7 | Proposta calculada ≠ decisão do professor | N.º 18, Sancho Marcador (fictício) | Proposta: 69,308027 % · nível 3 (Suficiente) | Decisão fictícia: 4 (Bom), só apresentada, nunca gravada | Exemplo original |

Os casos difíceis do exemplo original: n.º 24 (ingresso tardio) com 74,869047 %
· nível 4, sem zeros nos elementos anteriores à matrícula; n.º 7 (falta ao teste
do período) com 79,613043 % · nível 4 e aviso de cobertura; n.º 12 («não
aplicável» na apresentação oral) com 70,756148 % · nível 4, a Oralidade
calculada só com a observação; n.º 15 com 15,050889 % · nível 1.

Distribuição dos níveis propostos no exemplo original: 1 — 1 aluno · 2 — 2 ·
3 — 8 · 4 — 12 · 5 — 1.

## As três experiências (demo-B)

O snapshot traz também, em `experiences`, três leituras dos **serviços reais**,
feitas pelo `DemoExperiencesReader` dentro do mesmo gerador (e da mesma SQLite
em memória). O cenário só **escolhe** o que mostrar (`experiences.analysis` e
`experiences.progress`); nenhum número é escrito à mão.

| Experiência | Página | Serviço real | O que se mostra |
|---|---|---|---|
| A. Corrigir uma avaliação e descobrir dificuldades | `/demonstracao/avaliacao` | `BuildResultsAnalysis::forInstrument` (sem dados individuais) | O «Teste do 1.º período» global e por domínio (N, média, mediana, abaixo do limiar) e as «principais diferenças» do relatório descritivo do motor. O «Texto de opinião» em correção **não tem estatística oficial**; na variação «Concluir a correção» passa a ter (a análise também é calculada para cada variação). |
| B. Conhecer a evolução de um aluno | `/demonstracao/evolucao?aluno=…` | `BuildStudentProgress::for` | N.º 9 (sobe e desce de elemento para elemento), n.º 7 (falta ao teste: sem resultado, cobertura parcial) e n.º 24 (ingresso tardio: os elementos anteriores ficam sem resultado). |
| C. Preparar uma reunião de avaliação | `/demonstracao/reuniao` | `EvaluationSheetReadiness::for` (momento final, sem INOVAR), `BuildClassSynopsis::for`, `CreateReport::forClass` → `ReportDocumentBuilder::build` | A preparação do fecho, o Quadro Síntese e o relatório de turma em pré-visualização: o mesmo array que o `PdfRenderer` e o `DocxRenderer` imprimem. |

**O que o leitor tira, e só isto:** ULID, `links` e o logótipo (não levariam a
lado nenhum na demonstração), as observações do professor da análise (não
existem) e a ação de cada ponto da preparação (fica nula: o painel não mostra
«Ver» nem «Resolver»).

**Registos (evidências): ficam fora.** A escrita de um `EvidenceRecord` vive no
`EvidenceController` (com dono noutra frente), sem um serviço de escrita que o
gerador possa chamar. A evolução do aluno diz que a demonstração não tem
registos, em vez de os simular (`records.total = 0`, afirmado no teste).

**Secções do relatório que pedem o texto do professor** («Cumprimento da
planificação», «Comportamento e atitude», «Principais dificuldades»,
«Propostas de superação»): lidas do `SectionCatalogue` e listadas como
existentes, sem conteúdo inventado.

**Planos.** `experiences.plans` diz, para cada funcionalidade mostrada, o
primeiro plano que a inclui, lido das entitlements semeadas pelo
`EntitlementsSeeder` (`module_plan_version` da versão em vigor de cada plano,
pela ordem de venda). A página só põe etiqueta («Pro») fora do primeiro plano.
Nada é bloqueado: na turma fictícia experimenta-se tudo, e nenhum direito,
plano ou preço foi alterado. Se a composição dos planos mudar, o `--check` da
CI falha e o snapshot é regenerado.

**Tamanho e tempo.** O snapshot passou de 742 KB para cerca de 1,7 MB (o Quadro
Síntese, com os 24 alunos e os elementos de cada um, é mais de metade). Abaixo
dos 2 MB; se crescer além disso, a proposta é dividir por experiência
(`portugues-7.v1.<experiência>.snapshot.json`).

As asserções que garantem que as experiências continuam a mostrar o que existem
para mostrar estão em `tests/Feature/Demo/DemoExperiencesSnapshotTest.php`: a
análise tem dificuldades por domínio vindas do motor; cada aluno da evolução tem
pelo menos uma subida e uma descida; o relatório tem secções não vazias e os
mesmos números da pauta (média da turma, média e positivas por domínio); o
Quadro Síntese tem o mesmo resultado global da pauta, aluno a aluno.

## Os percursos de entrada (demo-E)

O Painel (`resources/js/pages/Dashboard.vue`) ganha dois componentes, e só isso:

| Componente | Onde | Quem o vê |
|---|---|---|
| `components/dashboard/EntryPaths.vue` — «Como quer começar?» | No topo, no lugar dos «Primeiros passos» | Só uma **conta nova**: sem turma neste ano e sem perfil de avaliação, fora do superior, com o módulo de turmas. Ficam de fora quem já trabalha noutro ano (a lista oferece «Preparar este ano letivo») e quem só acompanha alunos. |
| `components/dashboard/DemoLink.vue` — «Turma de demonstração» · «Ocultar a demonstração» | Na linha de ligações do fim do Painel | Todas as contas da escola com o módulo de turmas, exceto enquanto os percursos estão no topo. |
| Entrada `demo-class` de `config/navigation.php` — «Turma de demonstração» (0.335.10) | Barra lateral, Configuração e ajuda › Ajuda, entre o Centro de Ajuda e o Suporte | As mesmas contas que podem abrir a demonstração (`RequireDemoClass::enabled()` + módulo de turmas), fora do superior. Não depende de «Ocultar a demonstração». |

Os três percursos:

1. **Experimentar com uma turma de exemplo** → `/demonstracao/pauta` (um clique a partir do Painel).
2. **Começar com as minhas turmas** → o percurso real que os «Primeiros passos» já calculam (`DashboardController::firstClassStep`): criar o ano letivo, depois as disciplinas, depois a primeira turma. Sem passo ao alcance (o passo é do responsável da organização), não há ligação: fica escrito a quem pedir.
3. **Explorar livremente** → o cartão sai e o Painel fica como estava, sem bloqueios; o foco passa para a frase que o confirma.

**Abandonar, ocultar, retomar.** «Sair da demonstração» é o da faixa (demo-A). «Ocultar a demonstração» tira a ligação discreta (e, numa conta nova, os percursos); «Mostrar a turma de demonstração» volta a pô-la. Quem saiu retoma pela ligação discreta.

**Onde fica a preferência — e porque não há migração.** «Explorei livremente» e «ocultei a demonstração» são preferências de apresentação: vivem no `localStorage` do browser (`lapis.dashboard.demo-entry.v1:<utilizador>:<organização>`, `resources/js/lib/demoEntry.ts`), como a disposição do Painel e a lista «Prepare o ano letivo» dispensada. Não se usou o `onboarding_dismissed_at`: esse campo esconde os «Primeiros passos», e misturá-los faria «Explorar livremente» esconder também a lista de passos de quem acabou de chegar. Consequência aceite: noutro browser os percursos voltam a aparecer até a conta ter a primeira turma. Os níveis de acompanhamento (Completo, Ocasional, Quando solicitado, Desativado) **não** foram persistidos (a proposta da migração em `users` não está aprovada); os percursos respeitam o que já existe: uma conta que já trabalha não vê nada imposto.

**Isolamento.** Entrar não cria nada: `tests/Feature/Demo/DemoEntryPathsTest.php` conta as tabelas reais antes e depois de abrir todas as páginas e confirma que a turma fictícia (nome, alunos, código) não aparece em `/classes`, `/students` nem `/reports`, numa conta nova e numa conta com uma turma real.

## Observação para a frente das grelhas

Na primeira versão do cenário, um aluno com o texto por registar tinha o bónus
registado: o motor contou esse bónus no domínio da Escrita mesmo sem o item de
base. É o comportamento real e não se mexeu; o cenário passou a deixar o bónus
vazio enquanto o texto está por registar, para o exemplo ser claro.

## «Usar este perfil como ponto de partida» (D13)

A única ponte entre a demonstração e os dados reais. Na pauta e nos resultados
por domínio, uma ação abre um diálogo que mostra a estrutura (os 5 domínios, as
ponderações de exemplo e a escala de sistema «Escala 1 a 5») e pede o destino
REAL: o nome do perfil, o ano letivo, a disciplina e, se quiser, o ano de
escolaridade. Só com a confirmação explícita, `POST /demonstracao/perfil`
(`DemoProfileController` → `CreateProfileFromDemo` → `ProfileBuilder::create`)
cria **um** perfil em rascunho na organização ativa.

- **O que atravessa:** os nomes dos domínios e as ponderações, lidos deste
  cenário no servidor (nunca do pedido), e a escala de sistema que o cenário
  nomeia. A descrição do perfil diz que as ponderações são um exemplo fictício.
- **O que não atravessa:** alunos, inscrições, elementos, classificações,
  comentários, documentos, decisões, a disciplina e o ano fictícios. O pedido
  recusa qualquer campo além do nome e do destino.
- **Permissões e limites:** a mesma Policy da criação de perfis (`create`), o
  módulo `assessment_profiles` (um plano suspenso fica só para consulta) e o
  grupo `/demonstracao` (`module:classes`, `school-class`). Sem poder criar, o
  diálogo diz porquê e não oferece o botão.
- **Domínios que já existem:** o `ProfileBuilder` reutiliza um domínio da
  disciplina pelo código (`ProfileBuilder::domainCode`). O diálogo mostra, para a
  disciplina escolhida, o nome que esse domínio já tem (é esse que o perfil
  recebe) e diz que os domínios novos ficam criados na disciplina, mesmo que o
  rascunho venha a ser apagado.
- **Duplicações:** pelo nome, na organização inteira, sem maiúsculas, acentos nem
  espaços a mais — primeiro pela colação da base de dados (a do índice único),
  depois em PHP. Uma violação do índice (por exemplo, um perfil eliminado com o
  mesmo nome, ou dois envios em simultâneo) é um 422 com mensagem, nunca um 500. Sem marca `is_demo` nas entidades reais, e sem depender da nota da
  descrição (que o professor pode apagar). Um nome repetido nunca substitui o
  perfil existente: o diálogo oferece abri-lo ou escolher outro nome, e o
  servidor recusa o pedido.
- **Rasto:** o mesmo registo de auditoria do formulário de perfis
  (`assessment_profile.created`); nenhum evento de utilização.
- **Leitura só a pedido:** o que o diálogo precisa chega numa prop opcional
  (`profileStarter`), calculada só na recarga parcial que o diálogo faz ao abrir.
  Abrir a pauta continua a não ler nenhuma tabela pedagógica.

## O recálculo livre («Experimente alterar», D-C3)

Nas páginas da pauta e dos resultados por domínio, o professor pode alterar as
classificações de um elemento (por aluno), os estados (avaliado, faltou, não
aplicável, por registar) e as ponderações dos domínios. O pedido
`POST /demonstracao/recalcular` recalcula a pauta **em memória**, sem base de
dados, sem organização e sem guardar nada (`DemoCalculator`):

- o cenário com as alterações aplicadas (`DemoScenario::withVariation()`, o mesmo
  caminho das variações pré-calculadas; `null` = «por registar»);
- os `ScoreInput` pelo `scoreInputsFor()` do `ClassResultsCalculator` (a
  `ElementEligibility` decide, pela data de cada elemento, se ele é do aluno);
- o `CalculationEngine` inalterado, a linha de cada aluno pelos métodos da
  `BuildEvaluationSheet` (proposta pelo `ScaleProposalResolver`), o ⚠ pelo
  `CoverageExplanation`, os elementos pelo `EvaluationSheetElements` e o resumo
  da turma por domínio pelo `ResultsAnalyzer`.

O que a base de dados teria dito e não se pode adivinhar (regra do perfil,
bandas, identificadores, que elementos contam, ordem dos alunos e dos itens)
fica congelado no snapshot, na chave `calculation`, escrita pelo gerador com os
métodos reais (`DemoCalculationFrame`).

**Paridade.** `DemoRecalculationParityTest` semeia o exemplo original e 9
variações pelos serviços reais na SQLite em memória do gerador e compara, aluno
a aluno e campo a campo, com o recálculo em memória (e com o pedido HTTP).

**Bónus (motor 1.2).** Como na pauta real (`RecordScores`), o pedido só limita
cada item à sua cotação (o bónus ao seu próprio máximo). Um bónus que leve o
elemento acima da cotação é aceite, e o motor só o conta até à margem do
elemento em cada domínio, por aluno: um aluno com tudo certo fica nos 100 %,
com nível (`DemoBonusAboveCeilingEngineBehaviourTest`). A paridade cobre esse
caso também pelo pedido HTTP. A antiga validação temporária
(`validateBonusCeiling`) saiu com o motor 1.2.
