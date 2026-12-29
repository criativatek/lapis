# Educação Especial e Inclusão — primeira versão e roadmap

Documento de trabalho da E13, pedido pelo
[referencial funcional](educacao-especial-referencial-funcional.md) («Trabalho solicitado», pontos 5 a
7). Assenta na [matriz de lacunas](educacao-especial-matriz-de-lacunas.md), na
[validação legislativa](educacao-especial-validacao-legislativa.md) e na
[arquitetura proposta](educacao-especial-arquitetura.md). O que precisa de aprovação está em
[decisões a aprovar](educacao-especial-decisoes.md).

**Estatuto: incrementos A a E APROVADOS a 2026-12-09 e IMPLEMENTADOS** nas versões 0.227.0 a 0.231.0
(registo por versão em [product-direction.md §8.8](product-direction.md)), ainda **não publicados**, com os ajustamentos de
[decisões aprovadas](educacao-especial-decisoes.md#decisões-aprovadas): a área chama-se
«Acompanhamento» e tem entrada própria na navegação (D10); os professores da turma conhecem os apoios,
medidas, estratégias e adaptações que lhes dizem respeito (D7); a revisão das medidas distingue
implementação, eficácia, adequação e decisão (D11). Os incrementos F a K continuam por aprovar. A
publicação de qualquer incremento exige autorização própria.

Data: 2026-12-09.

> **Estado em 0.335.13 (2026-12-29).** Os incrementos descritos abaixo estão nas versões publicadas: o
> módulo «Acompanhamento» (`accompaniment`, «Educação Especial e Inclusão») continua fora dos planos e
> abre-se só por concessão a uma organização. A lista dos alunos acompanhados tem filtros por
> responsabilidade, turma, ano de escolaridade, nível e tipo de medida, modalidade de apoio e medidas a
> rever (EE03, 0.335.13); escola, ciclo e grupos transversais continuam por fazer. A colaboração direta
> entre contas pessoais está implementada e desligada por omissão (`LAPIS_PERSONAL_COLLABORATION_ENABLED`).
> A cópia de segurança está no esquema v60. Pormenor e evidência na
> [matriz de lacunas](educacao-especial-matriz-de-lacunas.md#estado-em-033513-2026-12-29).

---

## 1. Avaliação crítica do referencial

O referencial tem 24 áreas e marca onze como P0. Confrontadas com o código:

- **O valor diário está em quatro coisas:** saber quem acompanho (EE01, EE03), ver o essencial de cada
  aluno (EE04), ter os apoios no horário (EE08) e registar a sessão em segundos (EE09). O resto dos P0
  ou é consequência destas (EE02 Painel, EE18 Agenda) ou é transversal (EE23).
- **Metade do que o referencial pede sobre medidas já existe** (EE05, EE12): tipo, fundamento,
  estratégia, objetivo, vigência, estado, revisão com apreciação. Faltam pormenores baratos.
- **As adaptações à avaliação (EE07) são o ganho mais barato de todos:** já estão registadas como
  medidas; falta mostrá-las onde fazem falta, no momento de avaliar.
- **A documentação (EE13) é onde o risco é maior e a pressa menor:** a lei mudou, a regulamentação
  falta, e produzir documentos antes de haver registos é a burocracia que o referencial quer evitar.
- **Simplificar:** EE06 (texto por secções, não um planeador curricular), EE18 (integrar, sem motor de
  tarefas), EE17 (etiquetas na biblioteca existente, sem repositório de ficheiros).
- **Adiar:** EE15 (equipas), a colaboração entre contas de EE14, EE16 com ficheiros, EE20, EE24 — por
  dependerem de funções profissionais por definir, de uso institucional real ou de decisões de
  conservação.
- **Não fazer nesta fase:** EE22 sobre dados de Educação Especial.

## 2. A primeira versão recomendada

**«Acompanhamento individual»: saber quem acompanho, ter os apoios no horário e registar cada sessão
em segundos — sem turmas fictícias.**

É a menor versão que um docente de Educação Especial usaria todos os dias, e a que prova a peça
central da arquitetura (o acompanhamento) antes de se construir sobre ela.

| Inclui | Não inclui |
|---|---|
| Acompanhamentos: criar, terminar, listar (EE01) | Papéis profissionais, equipas, sinalizações |
| Alunos acompanhados no diretório existente (EE03) | Leitura de resultados e registos das turmas alheias |
| Página do aluno com o essencial: identificação, medidas ativas, adaptações, apoios, diário (EE04) | Objetivos com indicadores (EE10, EE11) |
| Apoios do horário com participantes, modalidade e local (EE08) | Conflitos entre horários de docentes ou do aluno |
| Sessão com presença e nota por aluno, estado parcial, motivo de não realização (EE09) | Documentos RTP/PEI/PIT/PDI (EE13) |
| Blocos no Painel: alunos, apoios de hoje, revisões a vencer (EE02, EE18) | Anexos, portal de família, IA, integrações |
| Segurança: política única, matriz de rotas, auditoria, cifra, exportação e encerramento (EE23) | Medidas ancoradas fora da turma |

Funciona por inteiro numa **conta pessoal**, que é onde há utilização real; numa **instituição**
funciona com atribuição pelo responsável.

**Critério de sucesso** (o do referencial): a partir da agenda do dia, registar uma sessão realizada
com todos presentes custa um toque e nenhum campo obrigatório; uma falta ou uma nota individual custa
mais um toque cada. Mede-se o tempo, não o volume de registos.

## 3. Incrementos

Cada incremento é uma PR coerente, com testes, e pode ser publicado sozinho.

### A. Enquadramento legal de 2027 — **independente da Educação Especial e com prazo**

O Decreto-Lei n.º 208/2026 produz efeitos a **1 de janeiro de 2027** e altera as listas de medidas que
as Estratégias e Medidas já usam. Não é uma funcionalidade nova: é manter correto o que existe.

- Nova versão do enquadramento, aplicável a partir de 2027-01-01; a de 2018 fica histórica.
- Listas de medidas por versão; códigos distintos para a mesma designação em níveis diferentes.
- Corrigir os dois sítios que resolvem o regime pela data de hoje em vez da data de início da medida.
- Não se re-enquadram medidas existentes: a história legal não se reescreve.
- **Depende de:** leitura final do diploma por quem valida; decisão sobre a apresentação das medidas
  em curso na passagem de ano civil.
- **Aceitação:** uma medida iniciada em dezembro de 2026 mantém o enquadramento de 2018; uma iniciada
  em janeiro de 2027 usa o novo; o Mapa de Medidas mostra cada uma com o seu.

### B. Melhorias baratas no que existe — sem estrutura nova

- **Correção:** uma medida de grupo deixa de aparecer, no relatório individual e na «Evolução do
  aluno», a alunos que não pertencem ao grupo.
- **Fim de vigência** de uma medida editável no formulário.
- **Decisão na revisão** (manter, reformular, reforçar, reduzir, cessar, propor outra), opcional e
  nunca automática (EE12).
- **Adaptações à avaliação à vista** (EE07): aviso discreto no elemento de avaliação e na grelha
  («N alunos com adaptações») e lista operacional da turma, derivados das medidas existentes.
- **Aceitação:** medida concluída ou suspensa não aparece no aviso; medida de grupo só nos seus
  participantes; escolher «cessar» não muda o estado da medida; número de consultas constante.

### C. Acompanhamento — a espinha (requer aprovação da arquitetura)

- Acompanhamento com início, fim, autor e tipo de responsabilidade; política de aluno única.
- Aluno sem inscrição na conta pessoal; diretório «turmas ∪ acompanhamentos».
- Página do aluno em modo de consulta, com o separador do acompanhamento.
- Auditoria, exportação, restauro, encerramento de conta e limite do plano.
- **Aceitação:** sem atribuição nem turma, todas as rotas do aluno respondem como «não existe»;
  terminar corta o acesso no pedido seguinte; um professor com turmas e acompanhamentos vê ambos sem
  trocar de conta; um teste de guarda classifica todas as rotas com dados de aluno.

### D. Apoios e diário (EE08, EE09)

- Participantes, modalidade e local nos apoios do horário.
- Sessão com presença (presente, falta, parcial) e nota por aluno, motivo de não realização, próximos
  passos, ligação opcional a medidas ativas.
- Sessões com participantes passam a história do acompanhamento.
- Interface móvel em primeiro lugar.
- **Aceitação:** o critério de sucesso de 2; um aluno que sai do apoio fica nas sessões anteriores e
  não nas seguintes; encerrar a conta do autor não elimina sessões com participantes.

### E. Painel e agenda (EE02, EE18)

- Blocos «alunos que acompanho», «apoios de hoje» e «revisões a vencer», atrás do módulo.
- Um docente sem turmas vê um Painel útil.
- **Aceitação:** nenhum bloco mostra um aluno sem acompanhamento ou turma; um apoio aparece uma só vez
  no dia; custo de consultas constante.

**A primeira versão é C + D + E.** A e B são anteriores e independentes.

### Depois da primeira versão (ordem indicativa)

| Incremento | Conteúdo | Depende de |
|---|---|---|
| F. Medidas no acompanhamento | Medida ancorada no acompanhamento, sem turma; responsáveis | C; regra de partilha com a turma |
| G. Continuidade | Síntese de transição; «medidas do ano anterior por rever», com decisão expressa — **bases feitas** (painel «Continuidade», decisão manter/ajustar/terminar, continuar um objetivo, reatribuição autorizada; [domain-model §10.19](domain-model.md)) | B, F |
| H. Objetivos e progresso | Objetivo com indicador de lista curta e observações datadas; bloco na «Evolução do aluno» | C; enquadramento jurídico |
| I. Articulação pessoal | «Necessidade de articulação»: texto preparado e registo do seguimento | C |
| J. Documentos | Tipo «documento do aluno»; secções alimentadas pelos registos; instrumentos por versão legal | A, F, H; regulamentação e validação jurídica |
| K. Instituição a sério | Delegação da competência de atribuir; regra de leitura alargada; colaboração entre contas | Uso institucional real; funções profissionais |

### Ajustamento de 2026-12-09 ao contributo de uma professora de Educação Especial — Decidido

O primeiro contributo direto de uma docente (registado em
[educacao-especial-contributos-docentes.md](educacao-especial-contributos-docentes.md)) reordena o que
vem depois da primeira versão. **As sínteses de avaliação passam a P0**: são essenciais à primeira
versão pedagogicamente completa do Acompanhamento. A sequência preferida, ajustável pelas dependências
técnicas, é:

| Ordem | Incremento | Inclui |
|---|---|---|
| 1 | Medidas e adaptações independentes da turma | Adaptações em aula, mapa de adaptações à avaliação, âmbito por disciplina e contexto, responsabilidades, vigência e revisão, avisos, consulta rápida |
| 2 | Objetivos individuais | Qualitativos e quantitativos; situação inicial, resultado, prazo, estratégias, indicadores, apreciações, revisão; autonomia, apoio, desempenho e evolução distintos |
| 3 | Diário com etiquetas | Biblioteca personalizável de atividades e estratégias, favoritos, sumário editável sem IA, apreciação qualitativa por aluno, ligação aos objetivos |
| 4 | Monitorização e sínteses de avaliação (**P0**, sem IA) | Por aluno e intervalo: sessões, presenças, atividades, objetivos, apreciações, observações, indicadores, estratégias, medidas, revisões e decisões; motor de relatórios existente; editável e validada |
| 5 | Ficha individual e horário do aluno | Visão transversal dentro das permissões; horário curricular, apoios e outros compromissos; conflitos de horário; sem dados clínicos |
| 6 | Continuidade pedagógica (**bases feitas**, [domain-model §10.19](domain-model.md)) | Objetivos e medidas anteriores, revisão, estratégias úteis, síntese de transição, reatribuição autorizada |
| 7 | Caderneta partilhada, pedidos de colaboração e recursos (**primeira versão em 0.238.0**, [domain-model §10.22–§10.24](domain-model.md)) | Incrementos posteriores |

**Passo 5 — estado (2026-12-10): implementado, por publicar.** Primeira versão só de leitura, sem esquema novo
([domain-model §10.18](domain-model.md)): a **ficha individual** no topo da página do aluno acompanhado
(identificação, ano e turmas de hoje, potencialidades e interesses da caracterização já existente — só das
turmas que quem lê leciona —, medidas e adaptações, objetivos em curso, apoios, contagens do diário e o resumo
do horário) e o **horário do aluno**, uma semana com datas que junta as aulas das turmas que quem lê leciona e
todos os apoios do aluno, com as sobreposições como aviso (nunca bloqueia nem decide). Só para quem acompanha
hoje o aluno; nada muda para os professores das turmas.

Ficam como decisões em aberto do passo 5, por decidir pelo responsável do produto:

- **Contactos dos encarregados de educação** — fundamento, finalidade e quem os lê.
- **Atividades extraescolares e outros compromissos**, incluindo terapias e intervenções técnicas — como
  descrevê-los pela finalidade pedagógica sem revelar dados de saúde, e quem os regista e lê.
- **Horário curricular das turmas que quem acompanha não leciona** — hoje não se lê (o horário de uma turma é
  de quem a leciona); abri-lo, só os tempos e com que âmbito, é uma regra de leitura nova.

Ficam registados como evolução futura, sem implementação nesta fase: consulta de documentos oficiais
(depois de definidas as regras de anexos), sem relatórios médicos; e o assistente de Inclusão (LIA),
sem reativar a IA.

**Passos 5 a 7 — o que a 0.238.0 acrescentou (2026-12-10): em `main`, por publicar.** As decisões de
2026-12-10 ([product-direction](product-direction.md) 8.10) responderam às três questões do passo 5: estão
implementados o **perfil pedagógico** com as atividades extraescolares e a leitura do **horário curricular**,
só os tempos, por quem acompanha ([domain-model §10.20](domain-model.md)); os contactos dos encarregados de
educação ficaram como proposta e as terapias só preparadas. O passo 6 ganhou as regras de continuidade que faltavam (objetivos «Por
rever», «Adequada em parte», apoios «por agendar» na reatribuição; §10.19). O passo 7 tem a primeira versão
das três partes:

- **Caderneta pedagógica partilhada** (§10.22): registos com tipo, data, contexto e autor, e três âmbitos de
  partilha escolhidos pelo autor.
- **Pedidos de colaboração** (E14, §10.23): entre membros de uma instituição, dirigidos a um membro ou a uma
  responsabilidade; numa conta pessoal, externos e manuais. Desde a 0.239.0 articulam-se com a avaliação
  (sugestão no aviso de adaptações de um elemento, sem condicionar a adaptação), os prazos são uma pendência
  derivada, o compromisso pode ser cancelado por quem o assumiu e o prazo alterado por quem pede.
- **Banco de recursos e estratégias** (EE17, §10.24): biblioteca pessoal, partilha opcional com a escola,
  referências em objetivos e sessões, sem ficheiros.

Fica para depois do passo 7: a biblioteca institucional curada, os lembretes de prazo dos pedidos (a 0.239.0
mostra os prazos como pendência, sem enviar nada), os pedidos
externos numa instituição e as restantes propostas da
[adenda de 2026-12-10](educacao-especial-decisoes.md#adenda-de-2026-12-10); e, como antes, documentos, anexos,
equipas, família e IA.

### Validação experimental de 2026-12-12 — contributo 2

A validação experimental do módulo por uma professora de Educação Especial, numa conta pessoal, trouxe
quatro dificuldades de utilização ([contributo 2](educacao-especial-contributos-docentes.md)), tratadas em
intervenções próprias, sem alterar planos nem concessões. As três primeiras linhas não têm esquema novo:

| Dificuldade | Estado |
|---|---|
| Perda de texto por guardar nos formulários da área | Feito (0.245.0): a guarda de alterações por guardar das Aulas cobre todos os formulários da área ([domain-model §10.12](domain-model.md)). |
| Marcar um apoio a um aluno acompanhado sem turma | Feito (0.245.0): o diálogo dos apoios, aberto da área, põe primeiro os alunos acompanhados (§10.12). |
| Começar uma medida a partir de «Medidas e adaptações» | Feito (0.245.0): ação «Registar medida», com o formulário da ficha do aluno (§10.14). |
| Mais de uma responsabilidade no mesmo acompanhamento | Feito (0.246.0): uma ou mais responsabilidades por acompanhamento, na tabela `accompaniment_responsibilities` (migração `2027_01_02_000100`). |

## 4. Transversal a todos os incrementos

- **Testes:** isolamento entre organizações, matriz de rotas por relação com o aluno, exportação e
  restauro com ficheiros anteriores, encerramento de conta. As migrações e os testes de isolamento
  correm também em MySQL.
- **Privacidade:** nenhum campo clínico; campos novos de texto sensível cifrados; nada em emails,
  notificações, pesquisa ou IA; avaliação de impacto antes de qualquer dado de saúde.
- **Publicação:** cada incremento com migração aditiva e reposição só de código; nenhuma
  funcionalidade da E13 é publicada sem autorização própria.
- **Planos:** sem alteração; piloto por concessão à organização.

## 5. Produto

- **Designação de trabalho:** «Acompanhamento» — descreve o que o professor faz, serve a Educação
  Especial sem a nomear como um módulo à parte, e serve também o diretor de turma ou o professor de
  apoio.
- **Público da primeira versão:** docentes de Educação Especial e de apoio com conta pessoal.
- **Diferenciação:** o registo diário custa segundos e os documentos saem do que já foi registado;
  sem rankings, sem pontuações globais, sem decisões automáticas.
- **Fora do âmbito:** plataforma oficial do processo do aluno, substituto do sistema de gestão da
  escola, repositório clínico.

## 6. Validação com docentes

Pedida pelo referencial (ponto 8) e **por fazer** (D15): não se contactaram docentes sem autorização. A
primeira versão está pronta para ser validada; os cenários estão em 6.1. Perguntas de fundo:

1. Que tarefas se repetem todos os dias e quanto tempo levam.
2. Como é hoje registada uma sessão de apoio, e onde.
3. Que documentos são pedidos, por quem, e com que frequência.
4. Quantos alunos e quantos apoios por semana tem uma carteira típica.
5. O que muda de escola para escola.
6. O que seria suficiente para usar a aplicação todos os dias, e o que seria só «bom de ter».

Um protótipo navegável do registo da sessão no telemóvel é a melhor forma de fazer estas perguntas.

### 6.1 Cenários de validação da primeira versão

Para sessões curtas (20 a 30 minutos), no telemóvel do próprio docente, numa organização de
demonstração com **dados fictícios** e o módulo «Acompanhamento» concedido. Cada cenário tem um objetivo
observável; mede-se o tempo e anota-se onde a pessoa hesita, sem a ajudar.

| # | Cenário | Quem | O que se observa |
|---|---|---|---|
| 1 | «Comece a acompanhar a Aluna X, que não é de nenhuma turma sua; identifique-a só pelas iniciais.» | Docente de Educação Especial, conta pessoal | Encontra a área; percebe que o nome não é obrigatório; tempo até ao acompanhamento criado |
| 2 | «A Aluna X tem apoio individual às terças e um apoio em grupo às quintas com o Aluno Y. Ponha isso no horário.» | Idem | Modalidade, alunos e local sem ajuda; o apoio aparece no dia certo |
| 3 | «A sessão de hoje correu como previsto e estavam todos.» | Idem | Registo em menos de 60 segundos e num só toque; se procura campos obrigatórios que não existem |
| 4 | «Hoje o Aluno Y faltou e a Aluna X esteve só metade; deixe uma nota sobre a X e os próximos passos.» | Idem | Falta e presença parcial por aluno; nota individual; se percebe o aviso sobre diagnósticos |
| 5 | «Partilhe com a diretora de turma da X a estratégia que está a resultar.» | Idem, e depois a diretora de turma | Encontra a partilha item a item; a diretora de turma vê-a na «Evolução do aluno» e não vê o resto |
| 6 | «A sessão de amanhã não se vai realizar por atividade da escola; passe-a para sexta.» | Idem | Motivo e reagendamento sem ajuda |
| 7 | «Abra a aplicação de manhã: o que tem para fazer hoje?» | Idem | A visão geral responde sem navegar; nada a empurra para criar turmas |
| 8 | «Numa instituição: atribua a Aluna X à docente de Educação Especial e termine-o no fim do período.» | Responsável da organização | Atribuição e fim; confirma que não lê o conteúdo |
| 9 | «Quando avalia esta turma, há alunos com adaptações à avaliação?» | Professor de uma disciplina | Encontra o aviso no elemento de avaliação; só vê designações |

**No fim de cada sessão:** o que usaria todos os dias, o que faltou, o que sobrou, e se a linguagem é a da
escola. As respostas registam-se fora do repositório; daqui só saem conclusões para a especificação seguinte.
