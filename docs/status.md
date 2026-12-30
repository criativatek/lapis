# Estado do projeto — onde pegar

Instantâneo do que está feito, o que está bloqueado e o que falta. Detalhe por
versão em [CHANGELOG.md](../CHANGELOG.md); o "porquê" das decisões em [docs/adr/](adr/).
A orientação estratégica aprovada — modelos pessoal e institucional, Educação
Especial e inclusão, articulação entre profissionais — está em
[product-direction.md](product-direction.md) e condiciona as decisões de
arquitetura seguintes. O referencial estratégico permanente de Educação Especial e
Inclusão (EE01–EE24) está em
[educacao-especial-referencial-funcional.md](educacao-especial-referencial-funcional.md):
é referência para decisões de arquitetura. A análise que pede (matriz de lacunas, validação
legislativa, arquitetura, roadmap e decisões a aprovar) está feita e indicada na secção 8.6 de
[product-direction.md](product-direction.md); o que já está implementado consta da secção 2 e, em pormenor, de
[domain-model.md](domain-model.md) (§10.11 a §10.24).
O ponto de situação da articulação entre profissionais (E14) e da continuidade pedagógica (E15), com as
decisões a tomar, está em [articulacao-e-continuidade-decisoes.md](articulacao-e-continuidade-decisoes.md).

**Revisto a 2026-12-02**, sobre `origin/main` em `bfd9e4ce` (código da 0.201.1). Este documento é
uma visão de conjunto: não lista versões nem repete o changelog. As secções 2 a 6
foram atualizadas a 2026-12-14 (0.263.0) no que tinha mudado desde então. O modelo de
dados está em [domain-model.md](domain-model.md).

Marcas usadas: **[C]** confirmado no código ou no GitHub nesta revisão;
**[O]** consta das notas de operação e não foi reverificado em produção;
**[?]** por confirmar.

## 1. Referência

| Item | Valor | Fonte |
|---|---|---|
| Versão em `main` | 0.335.17 (2026-12-30): a experimentação da Educação Especial e Inclusão só abre com os seus textos legais em vigor e a origem da cópia de um elemento grava-se na mesma transação; sem migrações; antes, a 0.335.16 (2026-12-30): sessões de suporte técnico sem alterações na caracterização pedagógica e nas medidas da turma; experimentação da Educação Especial e Inclusão (páginas públicas, condições e pedido de acesso, 2 migrações aditivas) e os seus textos legais, e partilha de elementos de avaliação entre contas (2 migrações aditivas), desligados ou atrás de datas por definir; antes, a 0.335.15 (2026-12-30): partilhar um elemento de avaliação com um colega da escola (1 migração aditiva); infraestrutura de áreas experimentais e textos legais da partilha desligados; antes, a 0.335.14 (2026-12-29): o encerramento de uma conta pessoal retira também os textos livres individuais sobre alunos e um comando pontual trata as contas já encerradas (simulação por omissão); sem migrações; antes, a 0.335.13 (2026-12-29): filtros na lista de alunos acompanhados da Educação Especial e Inclusão; sem migrações; antes, a 0.335.12 (2026-12-29): comentário da grelha do Superior recusado depois de retirada a identificação do estudante (409 com motivo, rascunho preservado), escritas nas sínteses e medidas do acompanhamento recusadas em sessão de suporte, finalidade neutra para medidas reservadas, acessibilidade nos Apoios e filtro nos pedidos; sem migrações; antes, a 0.335.11 (2026-12-28): grelhas do Superior (reutilizar, alíneas, critérios, exportação e impressão); site, planos e ajuda coerentes com o que está disponível; consulta e exportação do Superior depois do fim de um acesso; comandos de apagamento assistido; antes, a 0.335.10 (2026-12-28): ligação permanente «Turma de demonstração» em Configuração e ajuda › Ajuda (entre o Centro de Ajuda e o Suporte, nas mesmas condições das rotas da demonstração, fora do Ensino Superior); Lápis em «Discreta» para quem nunca escolheu (escolhas expressas «Completa»/«Desligada» preservadas; NULL = sem escolha); ícones «Suporte» e «Turmas a Reatribuir» registados; sem migrações; antes, a 0.335.9 (2026-12-28): campanha Fundador até 31/03/2027 (29,90 € 12 meses; renovação 20 %; regime anterior preservado), Pro 49,90 €, oferta comercial numa só fonte; sem migrações; antes, a 0.335.8 (2026-12-28): grelha de correção por questões no Ensino Superior (2 migrações aditivas); antes, a 0.335.7 (2026-12-28): consumo de IA das contas de administração separado do orçamento dos professores, com credencial própria (IA continua suspensa; 1 migração aditiva); antes, a 0.335.6 (2026-12-28): condições versionadas do Ensino Superior com aceitação simples e Condições específicas publicadas; documentos gerais com o Ensino Superior; 1 migração aditiva; antes, a 0.335.5 (2026-12-28): IA com interruptor por funcionalidade, exclusões no código, fornecedores aprovados e aviso de IA antes da resposta (IA continua suspensa; 1 migração aditiva); antes, a 0.335.4 (2026-12-28): títulos dos grupos da barra lateral com traço da marca (A1); antes, a 0.335.3 (2026-12-28): associação segura do perfil à turma (substitui a #412): versão vista, aviso de outro ano, turma arquivada; sem migrações; antes, a 0.335.2 (2026-12-28): novos registos do professor (Esquema 57) e turma de demonstração ATIVADOS em produção; primeiro contacto da demonstração e Centro de Ajuda; sem migrações; antes, a 0.335.1 (2026-12-27): livro orçamental da IA (reserva antes do envio, liquidação, alertas, painel; IA continua suspensa; 1 migração aditiva); antes, a 0.335.0 (2026-12-27): identidade visual F (barra lateral clara, botões «Tinta e lápis», Painel, menu móvel claro), personagem Lápis opcional e desligada por omissão (migração aditiva `users.lapis_presence`), classificação do elemento = pontuação obtida sobre a cotação (ADR-0022), pré-visualização da reassociação igual ao gravado e elementos com domínios retirados; antes, a 0.334.19 (2026-12-27): proteção transversal do trabalho do professor, seguimento dos rascunhos da grelha e das «Novidades», Ensino Superior com retificação de dados e «Níveis em que leciono» (ativação própria desligada); 4 migrações aditivas, esquema 58; antes, a 0.334.18 (2026-12-26): proteção das classificações (rascunhos da grelha e superior), privacidade ao terminar sessão, acessibilidade e testes permanentes no browser (#510–#513 + correções); antes, a 0.334.17 (2026-12-26): a grelha de correção grava antes de sair, conflito à saída explícito, foco só à vista e pré-visualização da importação ligada a quem a carregou (#500); antes, a 0.334.16 (2026-12-25): simplicidade de utilização como critério formal de aceitação, com os princípios em docs/PRINCIPIOS-DO-LAPISPRO.md e o procedimento em docs/usabilidade.md, harmonização do AGENTS.md, dos agentes, do workflow e modelo de PR, só documentação (1 PR); antes, a 0.334.15 (2026-12-25): lote — Sala de Aula (desligada): conflitos entre aparelhos resolvidos pelo professor, sem sobrescrita silenciosa; «Continuar» num só passo; telemóvel e tablet; «Anular» ao apagar; «Começar com» e «Guardado», sem migrações (1 PR); antes, a 0.334.14 (2026-12-25): lote — cada estado de avaliação com o mesmo nome e o seu motivo em todos os ecrãs, PDF e Excel («Não aplicável — entrou depois / já tinha saído / não frequentava»), «Faltou» completo (D-6), percentagens iguais em todo o lado, «Consolidar este momento…» com confirmação, «Desfazer» e «Anular elemento» distintos, sem migrações (2 PR); antes, a 0.334.13 (2026-12-25): lote — Esquema 57 (Fase 1 dos registos e advertências G2) integrado com a chave LAPIS_RECORDS_PHASE_ONE_ENABLED desligada, cópias de segurança no esquema 57, 1 migração nova só na main (1 PR); antes, a 0.334.12 (2026-12-25): lote — mudar a cotação ou a estrutura de um elemento concluído com pré-visualização por aluno e confirmação (13.2), nomes ocultos por omissão nos registos recentes e no Painel (D-7), Sala de Aula integrada e desligada com a sua migração (D-2, D-7, D-8), 1 migração nova só na main (3 PR); antes, a 0.334.11 (2026-12-25): lote — motor 1.2 arredonda a seis casas em vez de truncar (D-3, estendido à média da avaliação contínua), «Atrás» depois de sair já não mostra dados (histórico cifrado nas páginas com sessão), sem migrações (2 PR); antes, a 0.334.10 (2026-12-25): lote — turma de demonstração integrada e desligada (LAPIS_DEMO_CLASS_ENABLED=false), 3.ª pessoa em toda a aplicação com guarda transversal, correções da validação no browser (importação de alunos, datas, N.º, alvos de toque), sem migrações (3 PR); antes, a 0.334.9 (2026-12-25): lote — nível negativo em tom neutro e avisos em azul-céu com ícone, pauta do Superior com cada folha identificada, «Novidades» sem frases cortadas nem matéria técnica, «Faltou» na grelha de resultados e nas classificações, correções da validação no browser, sem migrações (4 PR); antes, a 0.334.8 (2026-12-25): lote — «Faltou» à parte do resultado em todas as superfícies (B2), critérios de correção na «Análise do instrumento», elegibilidade por data numa só regra, 3.ª pessoa no Horário e no calendário, mínimo de 12 px no calendário e na ficha do aluno, perfil progressivo, sem migrações (6 PR); antes, a 0.334.7 (2026-12-25): lote — Painel «A seguir», período pela data, ajuda e níveis de ensino do Superior, «Pontos fortes» com progresso, tipografia mínima de 12 px, ficha da turma e ano letivo mais leves, Aulas na 3.ª pessoa, questão sem cotação sem erros, sem migrações (13 PR); antes, a 0.334.6 (2026-12-25): grelhas (Fase 1) e motor 1.2 — bónus limitado por aluno, elemento e domínio, grelha e «Avaliações» coerentes com o motor, «Faltou · 0%» (B2), alunos não abrangidos sem classificação, conclusão assistida dos bónus, comentários e análise por questão, sem migrações; os momentos consolidados não são recalculados (15 PR); antes, a 0.334.5 (2026-12-25): registos rápidos — sem duplicados ao voltar a gravar, avisos sem nomes, «Excluir dos relatórios» efetivo, relatórios de período pelas datas, descrições facultativas, «Preparar comunicação» e atalho «Registar»; uma migração aditiva (#407, #414, #415, #416, #417); antes, a 0.334.4 (2026-12-25): lote das três frentes — «Agora nesta turma», estados vazios com passo seguinte, disciplina da turma no perfil, menu com destaque, Aulas na 3.ª pessoa, contraste do lápis, «Preparar» recusa anos fechados e desempate determinístico da organização ao entrar, sem migrações (#449, #450, #451, #453, #454, #455, #457, #458); antes, a 0.334.3 (2026-12-25): só infraestrutura de CI — bateria completa em quatro fatias paralelas com prova de cobertura total (41 min → 17 min no mesmo código), sem alterações à aplicação (#452); antes, a 0.334.2 (2026-12-25): Ensino Superior — importação de listas sem ciclos de conflito, fichas das UC só observadas fora da associação e dos avisos com nome, ficha nova só por escolha explícita, sem migrações (#446; a publicar com a #398); antes, a 0.334.1 (2026-12-25): integra na main a versão corretiva 0.334.0 (#447, publicada a partir da 0.333.0): a ficha e a síntese impressas do aluno respeitam «Disponível para relatórios» e as atividades com «Não», sem migrações; antes, a 0.333.9 (2026-12-24): Ensino Superior — confirmação coletiva das associações inequívocas na importação de listas, com conflito 409 sem gravações parciais e escolhas retiradas pedidas de novo, sem migrações (#398); antes, a 0.333.8 (2026-12-24): só infraestrutura de CI — o grupo «serial» da bateria rápida dos rascunhos volta a correr com o PHPUnit diretamente, sem alterações à aplicação nem migrações (#444); antes, a 0.333.7 (2026-12-24): grelhas — a página de criar um elemento deixa de carregar as notas de todas as fontes, lidas a pedido ao importar, sem perder as notas se a página recarregar a meio da leitura, sem migrações (#436); antes, a 0.333.6 (2026-12-24): o rascunho do elemento de avaliação deixa de ser substituído sem perguntar e mudar de organização com trabalho por guardar pede confirmação, só interface (#442); antes, a 0.333.5 (2026-12-24): grelhas — o comentário da questão sem «+» em todos os cabeçalhos e lido a pedido, sem migrações (#441); antes, a 0.333.4 (2026-12-24): leveza — as grelhas sem turmas dizem a causa certa e a dica da ativação do perfil só aparece quando há um passo em «Editar», sem migrações (#439); antes, a 0.333.3 (2026-12-24): a mensagem do total das ponderações diz o total certo e os erros de validação ganham contraste AA, sem migrações (#440); antes, a 0.333.2 (2026-12-24): só documentação — a documentação pública deixa de descrever a infraestrutura de produção, com as versões completas num runbook privado fora do repositório (#430); antes, a 0.333.1 (2026-12-24): só infraestrutura de CI — CI progressiva (Fase 0): rascunhos com bateria rápida auxiliar, PRs só de documentação e pushes à main com equivalência comprovada dispensam a bateria, reversão pela variável CI_OTIMIZACAO=off, sem alterações à aplicação (#428); antes, a 0.333.0 (2026-12-24): as pautas do Ensino Superior passam a sair no Excel da exportação pessoal, também depois de o acesso ao módulo terminar, sem migrações (#433); antes, a 0.332.6 (2026-12-24): o rascunho de um elemento de avaliação fica protegido ao sair para criar o perfil, só interface (#418); antes, a 0.332.5 (2026-12-24): estados vazios com o passo seguinte e erros com solução, só interface (#419); antes, a 0.332.4 (2026-12-24): os dados partilhados da interface deixam de passar de um pedido para o seguinte, sem migrações (#431); antes, a 0.332.3 (2026-12-24): a regra de elegibilidade por data passa a uma função partilhada, sem mudança de resultados nem migrações (#422); antes, a 0.332.2 (2026-12-24): a análise de uma cópia em restauro fica cifrada e é apagada quando o restauro termina, em todos os regimes; as análises anteriores ficam como estavam (a limpeza retroativa só à mão e com autorização), sem migrações (#426); antes, a 0.332.1 (2026-12-23): o encerramento de uma conta pessoal apaga os textos livres do Ensino Superior (justificações e motivos), mantendo notas, faltas, exames e estados, sem migrações (#424); antes, a 0.332.0 (2026-12-23): Ensino Superior em piloto privado, só por atribuição direta e fora dos planos — ano letivo por designação, unidades curriculares com regime, estudantes, notas, melhorias, exames, pauta em PDF e Excel e histórico, com separação total entre regimes verificada no servidor, ajuda sem IA e cópia de segurança no esquema 56; sete migrações aditivas (#365); antes, a 0.331.0 (2026-12-23): relatório de fim de ano com a avaliação contínua congelada no encerramento, decisões posteriores separadas e «Sem resultado» por domínio corrigido (contagem aditiva no motor, autorizada), finalizados intactos, sem migrações (#379); antes, a 0.330.5 (2026-12-23): criar um elemento de avaliação quando falta o perfil — resolvido no próprio contexto, sem perder o que já estava escrito, sem migrações (#390); antes, a 0.330.4 (2026-12-23): anos letivos — criação só em rascunho ou ativo e sem turmas novas em anos encerrados ou arquivados (também em «Preparar o ano letivo»), com importação e restauro preservados, sem migrações (#391); antes, a 0.330.3 (2026-12-23): só infraestrutura de CI — PHPUnit em paralelo, job estático com Vitest e cancelamento de execuções ultrapassadas fora da main, sem alterações à aplicação (#388); antes, a 0.330.2 (2026-12-23): follow-up de privacidade da IA — o botão da análise de turma respeita o mínimo de 3 alunos, os nomes livres na reescrita são reconhecidos com quaisquer maiúsculas, a recusa no envio fica registada, com a IA suspensa e sem migrações (#392); antes, a 0.330.1 (2026-12-23): versão corretiva de privacidade da IA — interruptor global também no catálogo de modelos e no envio, eventos novos sem `subject_hash`, quatro lacunas depois da 0.329.0 e textos fiéis às proteções (#374, #377, #378, #380), com a IA suspensa e sem migrações; antes, a 0.330.0 (2026-12-22): relatório individual — a secção «Assiduidade» diz só as faltas, numa frase (três estados) e numa tabela «Data» e «Faltas» nos rascunhos e relatórios novos; os finalizados mantêm-se como foram gravados, sem migrações; a entrada da 0.329.0 no changelog foi completada depois (PR #375, só documentação); antes, a 0.329.0 (2026-12-22): IA — os contextos enviados à IA deixam de depender de medidas reservadas (sem linhas, contagens nem totais que as revelem; pontos positivos e alertas próprios para a IA; reescrita desligada nas cinco secções de relatório que contam ou nomeiam medidas e registos («Estratégias e medidas implementadas», «Registos e intervenções», «Registos do período», «Síntese» e «Distribuição por categoria»)), sem migrações; antes, a 0.326.0 (2026-12-21): primeiro contacto — o Painel sem turma põe a lista «Prepare o ano letivo» no topo e a frase do topo aponta para o passo real, o primeiro ano letivo nasce ativo com as datas habituais sugeridas, a disciplina só pede o nome (código gerado quando vazio), o menu passa a «Ano letivo e disciplinas» e a turma nova abre nos alunos, sem migrações; antes, a 0.325.0 (2026-12-21): relatórios — correções de paginação, alinhamento e fecho na impressão, no PDF e no Word, sem mexer no conteúdo nem migrações; antes, a 0.324.0 (2026-12-21): a exportação intercalar para o Inovar fica registada como intercalar; antes, a 0.323.0 (2026-12-21): relatório individual — a secção «Assiduidade» passa a dar uma síntese clara e a discriminar só as faltas, agrupadas por data, sem listar as presenças, sem migrações; antes, a 0.311.0 (2026-12-20): IA — a escolha do modelo exige confirmação no catálogo da conta e a atualização automática procura o Sonnet estável mais recente dentro dos preços e capacidades conhecidos, sem migrações; antes, a 0.310.0 (2026-12-20): alunos repetidos — importação com escolha quando há várias fichas possíveis e atómica, regularização assistida das fichas repetidas sem dados, sem migrações; antes, a 0.309.0 (2026-12-20): texto livre sobre alunos cifrado em repouso, com uma migração de dados (repor só o código anterior deixou de ser seguro); antes, a 0.308.0 (2026-12-19): EE/Inclusão — o separador «Objetivos» passa a «Objetivos e progresso», sem migrações; antes, a 0.307.0 (2026-12-19): EE/Inclusão, fluxo de trabalho — o horário da área abre o registo da sessão (apoios e outras atividades) e a aula com o seu sumário, com «Ver no Diário» discreto, sem migrações; antes, a 0.306.0 (2026-12-19): EE/Inclusão, consulta e navegação — medidas e adaptações em caixas recolhíveis, ligação ao Guia de Apoio à Prática do EduQA, acesso ao horário na Visão geral, «Registar» do Painel abre as aulas sem sumário da turma, sem migrações; antes, a 0.305.0 (2026-12-19): parte inferior do Painel (E20) — cartões das turmas com o tipo de turma e as pendências com a ação ao lado, sem faltas nem medidas abertas, e a secção «Atenção pedagógica» (pedidos, prazos e medidas de alunos acompanhados a rever), sem migrações; antes, a 0.304.0 (2026-12-18): página inicial com a visão integrada do Lapispro (E22); antes, a 0.303.0 (2026-12-18): seis categorias nos tipos de pedido de colaboração, com os tipos anteriores preservados nos pedidos existentes e uma migração aditiva (backup v54); antes, a 0.301.0 (2026-12-18): textos legais — o código de acesso da autoavaliação é apagado um dia depois de expirar e o histórico do navegador pode guardar o endereço de entrada; antes, a 0.292.0 (2026-12-17): transição entre semestres e classificação final — nomes («Desempenho acumulado», «Proposta calculada», «Classificação final»), período corrente por omissão, aviso de proposta desatualizada e artigo de ajuda, sem mexer no cálculo; antes, a 0.285.1 corrigiu a coluna «Proposta» da grelha de resultados; a 0.285.0 (2026-12-16) trouxe a autoavaliação com cartões individuais (código e QR), com uma migração aditiva | [C] changelog e Git |
| Versão em produção | 0.335.16, instalada a 2026-12-30 às 09:57 CET (08:57, hora de Lisboa), com as 222 migrações da main aplicadas; antes, a 0.335.15, instalada a 2026-12-30 às 05:51 CET (04:51, hora de Lisboa), com as 218 migrações de então (a nova é `material_shares`); antes, versões 0.335.x anteriores, a última das quais a 0.335.14, reaberta a 2026-12-29 às 20:45 CET (ver o changelog); antes, a 0.334.19, instalada a 2026-12-27 às 05:41 (hora de Lisboa), com as 206 migrações de então; antes, a 0.334.18 (2026-12-26, 21:06), a 0.334.17 com a 0.334.16 (2026-12-26), a 0.334.15 e a 0.334.11 (2026-12-26) e as 0.334.4–0.334.10 (25–26/12, ver o changelog). Nessa altura, a IA estava suspensa e a Sala de Aula, o Esquema 57, a turma de demonstração e a ativação autónoma do Ensino Superior estavam desligados; o Esquema 57 e a turma de demonstração foram ativados na 0.335.2, e a IA, a Sala de Aula e a ativação autónoma do Ensino Superior continuam desligadas. Antes, a 0.334.0, instalada a 2026-12-25 às 00:13 (hora de Lisboa): versão corretiva de privacidade publicada a partir da 0.333.0, só com a #447 (a ficha impressa respeita «Disponível para relatórios»), sem migrações; as 0.333.1–0.333.9 continuam por publicar. Antes, a 0.333.0 (2026-12-24, 07:58), a 0.332.2 (2026-12-24, 05:40) e a 0.330.3, instalada a 2026-12-23 às 14:37 (hora de Lisboa); antes, a 0.330.0, instalada a 2026-12-22 às 23:41 (hora de Lisboa) em [lapispro.com](https://lapispro.com): a assiduidade do relatório individual diz só as faltas, por data, com três estados, sem migrações. Antes, no mesmo dia, a 0.329.0 (19:39), instalada diretamente a partir da 0.327.0 e com as alterações da 0.328.0, que não foi instalada isoladamente; e a 0.327.0 (08:08). A IA está suspensa em produção desde 2026-12-22, 13:26:47 UTC. Antes, a 0.311.0, instalada a 2026-12-20: escolha do modelo de IA confirmada no catálogo, sem migrações. No mesmo dia foram instaladas a 0.310.0 (alunos repetidos, sem migrações) e a 0.309.0 (texto livre sobre alunos cifrado em repouso, com uma migração de dados: repor só o código de uma versão anterior à 0.309.0 deixou de ser seguro); as versões 0.283.0 a 0.308.0 foram instaladas entre 2026-12-17 e 2026-12-20 (ver o changelog). A 0.282.1, instalada a 2026-12-17 em [lapispro.com](https://lapispro.com): redação dos textos legais sobre o fornecedor de IA, sem migrações. A 0.282.0, instalada a 2026-12-16: site público, identidade e SEO (E22, 0.280.0–0.282.0), sem migrações. A 0.278.0, instalada no mesmo dia: restauro sobre turmas e alunos alterados depois da exportação, sem migrações. A 0.277.0, instalada no mesmo dia: um aluno, uma identidade (identificação no painel, inscrever em turma e medidas das turmas na ficha de EE/Inclusão, escolha das divergências na unificação), sem migrações. A 0.276.0, instalada no mesmo dia: horário semanal interativo (copiar, colar, duplicar, mover e arrastar), sem migrações. A 0.274.0, instalada a 2026-12-15: relatórios sobre um momento consolidado (M5), com uma migração aditiva. A 0.273.0, instalada a 2026-12-14: trazer alunos de uma turma anterior (0.272.0) e um aluno, uma identidade, com tabelas novas (0.273.0). A 0.271.0, instalada no mesmo dia: horário semanal em que se marca diretamente (0.267.0), «Preparar este ano letivo» com sequências de aulas e turmas (0.268.0), relatórios que separam o previsto, a aplicação e a apreciação (0.269.0), evolução por objetivo (0.270.0) e procura de colegas pelo nome (0.271.0, com uma migração aditiva). A 0.266.0, instalada no mesmo dia: pedidos de colaboração a partir das medidas da turma (0.262.0), retificações e consultas do Painel (0.263.0) e adaptações curriculares na avaliação (0.264.0–0.266.0), com três migrações aditivas. Antes dela, no mesmo dia, a 0.261.0: a colaboração direta entre contas pessoais ligada para todas as contas (0.259.0), também nos contextos de origem (0.260.0), com uma migração aditiva; e a 0.258.0 (E10: correspondência conjunta dos domínios), com uma migração aditiva. A 0.256.0, instalada a 2026-12-13: mudar o perfil de avaliação na página da turma (E10), sem migrações; antes dela, no mesmo dia, a 0.255.0 (medidas e adaptações organizadas pelos grupos legais, com as referências de artigo e alínea; backup v48), sem migrações. A 0.254.0, instalada no mesmo dia: a colaboração direta entre contas pessoais, implementada e desligada (chave `LAPIS_PERSONAL_COLLABORATION_ENABLED` ausente), com uma migração que cria seis tabelas vazias; antes dela, no mesmo dia, a 0.253.0 («Enquanto esteve ausente» na 0.252.0; momento, calendário e concretização dos pedidos de colaboração), com uma migração aditiva. A 0.251.0, instalada no mesmo dia: motor de texto Claude, consumo e limites de IA e textos legais (0.247.0–0.251.0), com a IA desligada; antes dela, no mesmo dia, a 0.246.0 (várias responsabilidades no mesmo acompanhamento; usabilidade de EE/Inclusão e rascunhos de relatórios de outros autores privados na 0.245.0). A 0.244.0, instalada a 2026-12-12: inclui a 0.241.0 (regras dos pedidos a uma responsabilidade), a 0.242.0 (entrada «Colaboração» em todos os planos, com início de pedidos diretos no Pro e no Institucional), a 0.243.0 (substituição temporária e definitiva de docentes numa instituição) e a passagem de testemunho, com quatro migrações aditivas (`2026_12_29_000100`, `2026_12_30_000100`, `2026_12_30_000200` e `2026_12_31_000100`); a primeira publica a versão seguinte de cada plano sem alterar as versões anteriores nem mover subscrições; a reposição é só de código. A versão anterior, 0.240.0, foi instalada no mesmo dia: inclui a 0.239.0 (pedidos de colaboração articulados com a avaliação, prazos como pendência, cancelar o compromisso e alterar o prazo) e o histórico da responsabilidade pela turma, com três migrações aditivas (`2026_12_27_000100`, `2026_12_27_000200` e `2026_12_28_000100`); a reposição é só de código. A versão anterior, 0.238.2, foi instalada a 2026-12-11: o módulo passa a chamar-se «Educação Especial e Inclusão» (no menu, «EE/Inclusão»), com uma migração de dados que só muda o nome no catálogo de módulos; endereços, chaves e dados não mudam. A 0.238.1, do mesmo dia, corrigiu o menu do professor, que na 0.238.0 mostrava uma cópia inativa «em breve» por baixo de cada ligação. A 0.238.0, também do mesmo dia, trouxe o módulo (então «Acompanhamento», 0.229.0–0.238.0) com doze migrações aditivas, de `2026_12_13_000100` a `2026_12_25_000100`, e cifra dos conteúdos dos relatórios ao gravar. O módulo continua fora de todos os planos: só fica disponível a uma conta por concessão temporária atribuída no backoffice; os relatórios gravados antes da instalação continuam em claro até se correr `lapis:reports-seal`. A versão anterior, 0.228.0, foi instalada a 2026-12-10 (consolidação E09–E12, redação de 2027 das medidas de suporte e correção da visibilidade das medidas de grupo); repor o código dessa versão exige primeiro `lapis:reports-unseal`. As condições comerciais dos Termos estão em vigor desde 2026-12-08 e a versão dos textos legais que identifica o fornecedor de IA desde 2026-12-07 ([legal.md](legal.md)) | [O] |
| Esquema da exportação pessoal | v54 (especificação do tipo «Outros» nos pedidos de colaboração; v53: âncora de leitura de uma medida; v52: relatórios sobre um momento consolidado; v51: exceções à aplicação das adaptações; v50: conteúdo das adaptações curriculares e medidas de cada objetivo; v49: momento dos pedidos diretos; v48: adaptações do artigo 28.º completas; v47: pedidos diretos entre contas pessoais, só leitura; v46: momento e concretização dos pedidos de colaboração; v45: várias responsabilidades no mesmo acompanhamento; v44: alteração do prazo nos eventos dos pedidos de colaboração externos, sem campos novos; v43: recursos e estratégias e as suas referências; v42: pedidos de colaboração externos; v41: caderneta pedagógica; v40: rascunhos de síntese e continuação dos objetivos; v39: perfil pedagógico; antes, v38: sínteses de avaliação finalizadas; antes, v37: objetivos do aluno e Diário com etiquetas; antes, v35: medidas do aluno no acompanhamento; antes, v34: apoios com participantes e diário de intervenção; antes, v33: acompanhamentos; v32: implementação, adequação e decisão nas revisões das medidas; antes, v31: medidas da redação de 2027; v30: arquivo dos perfis de avaliação; v29: momentos e Pautas guardadas, com o estado anulado, a avaliação contínua do final do ano, o intervalo dos momentos personalizados e os momentos convertidos do histórico anterior, E08) | [C] `BackupSchemaCompatibility::CURRENT` |
| Bases de dados | Produção MySQL 8.0; CI MySQL 9.7; testes locais em SQLite | [O] |
| Planos | Base (8 turmas e 300 alunos ativos), Pro e Institucional (sem limites) | [C] `EntitlementsSeeder` |

Chaves de funcionalidade, pelo valor por omissão no código [C]. O estado em
produção só se conhece pelas notas de operação.

| Chave | Por omissão | Em produção |
|---|---|---|
| `lapis.lesson_not_held_enabled` («Aula não realizada») | desligada | ligada desde 2026-11-02 [O] |
| `lapis.strike_adhesion_recording` («Greve do professor») | desligada | desligada [O] |
| `lapis.self_assessment.read_only`, `lapis.lesson_numbering_frozen` | desligadas | chaves de contenção para recuperação [?] |
| `LAPIS_AI_DRIVER` (fornecedor de IA) | vazio: IA indisponível | [?] |
| Recolha de métricas de utilização | não é uma chave: depende de um período aberto na base de dados | ver 4.3 |

## 2. Áreas funcionais implementadas

Tudo o que se segue está em `main` [C]. A coluna «Plano» é o plano mínimo.

| Área | O que faz | Plano | Onde ler |
|---|---|---|---|
| Ano letivo e disciplinas | Anos (o primeiro nasce ativo, com as datas habituais sugeridas), períodos, feriados e interrupções, disciplinas (o código é opcional: vazio, é gerado a partir do nome). Uma interrupção acrescentada tarde mostra o impacto nas aulas antes de gravar. | Todos | [academic-structure.md](academic-structure.md), [ADR-0012](adr/0012-imported-calendar-dates-are-events-not-holidays.md) |
| Perfis de avaliação | Domínios e pesos, escala, regras de cálculo, por versões congeladas na ativação. Histórico de versões legível (Em preparação, Disponível, Arquivada), nota de alteração, comparação entre versões, descarte da versão em preparação e duplicação no mesmo ano. Escalas da organização com 2 a 10 níveis. | Base | [domain-model.md §3](domain-model.md) |
| Turmas, alunos e inscrições | Turmas, turmas de apoio, grupos (T1/T2), fotografias, importação da lista do Inovar, participação por disciplina, diretório de alunos. | Base | [domain-model.md §2.2](domain-model.md), [roster-import.md](roster-import.md) |
| Elementos de avaliação e grelha | Estrutura, cotações e domínios; grelha de correção com teclado e gravação automática; comentários privados; importação do Intuitivo por pergunta; exportação Excel; grelha imprimível. | Base (importações: Pro) | [domain-model.md §4](domain-model.md), [reports-class-documents.md](reports-class-documents.md) |
| Cálculo | Um só motor, aritmética exata, um ponto de arredondamento. Avaliação contínua (formal) e desempenho acumulado (analítico). | Base | [ADR-0004](adr/0004-pedagogical-calculation-rules.md), [domain-model.md §6](domain-model.md) |
| Pauta e classificações | Proposta, nível atribuído, confirmar, publicar; apreciação por domínio; «Preparar fecho»; momentos guardados e consolidados com versões, retificados por quem leciona a turma e anulados (nunca eliminados) com motivo, incluindo momentos personalizados com intervalo de datas (E08); exportação para o Inovar; retificação de classificações publicadas; pacote de reunião. | Base (Inovar: Pro) | [evaluation-sheet-decisions.md](evaluation-sheet-decisions.md), [evaluation-sheet-exports.md](evaluation-sheet-exports.md), [ADR-0018](adr/0018-rectification-of-published-classifications.md) |
| Acompanhamento | Resultados, Estatística, Quadro Síntese, avaliações intercalares, Evolução do Aluno. | Base | [domain-model.md §6](domain-model.md) |
| Análise avançada | Comparação de momentos, pontos fortes e dificuldades, tendências. | Pro | [advanced-assessment-analysis.md](advanced-assessment-analysis.md) |
| Autoavaliação | Modelos e respostas por domínio, herdados da versão do perfil; cartões individuais (código e QR) para os alunos responderem sem conta. | Base (cartões: Pro) | [self-assessment-recovery.md](self-assessment-recovery.md) |
| Registos | Grelha de TPC, panorama da turma, pesquisa, alerta à terceira ocorrência, mensagem para copiar para o Inovar. | Base | [spec de 2026-10-12](superpowers/specs/2026-10-12-student-records-followup-design.md) |
| Estratégias e Medidas | Medidas por aluno, grupo ou turma, com enquadramento legal versionado (Decreto-Lei n.º 54/2018 e, para as medidas iniciadas a partir de 2027-01-01, a redação do Decreto-Lei n.º 208/2026) e Mapa de Medidas. | Base | [legal-frameworks.md](legal-frameworks.md) |
| Consultar medidas e adaptações | Página de consulta (`/medidas-e-adaptacoes`) do referencial em vigor: medidas universais, seletivas e adicionais e adaptações ao processo de avaliação, com artigo e alínea, e pesquisa. Só leitura, sem alunos; atrás do módulo `interventions`, por isso também no Plano Base. Ligação na «Visão geral» de EE/Inclusão e no topo das «Estratégias e Medidas». | Base | [domain-model.md §10.14](domain-model.md) |
| Caracterização e caderno | Caracterização por aluno e da turma, com histórico e importação assistida; caderno da turma, privado do autor. | Base | [spec da caracterização](superpowers/specs/2026-09-20-class-pedagogical-characterisation.md), [spec do caderno](superpowers/specs/2026-10-09-class-notebook-design.md) |
| Horário, aulas e sumários | Horário corrigível, «Outras atividades» com sessões, aulas com sumário, número da lição, assiduidade, aulas não realizadas, sequências, pesquisa nos sumários, relatório «Serviço letivo». | Pro | [ADR-0016](adr/0016-lesson-numbering-fixed-and-suggested.md), [ADR-0017](adr/0017-one-lesson-one-number.md), [lesson-outcome-recovery.md](lesson-outcome-recovery.md) |
| Calendário | Acontecimentos do professor, ligados às aulas com que coincidem. | Base | [ADR-0012](adr/0012-imported-calendar-dates-are-events-not-holidays.md) |
| Relatórios e documentos | Relatórios finalizáveis (turma, aluno, registos, escola), modelos, PDF e DOCX; documentos da turma gerados na hora; impressão numa página. | Base | [ADR-0005](adr/0005-reports-are-documents-not-downloads.md), [reports-class-documents.md](reports-class-documents.md) |
| IA | Reescreve texto; nunca é fonte de dados nem de cálculo. | Pro | [ADR-0006](adr/0006-ai-rewrites-text-it-is-never-the-source.md), [ADR-0007](adr/0007-ai-core-one-gateway-one-policy.md), [ai-core-contract.md](ai-core-contract.md) |
| Painel do Professor | Sem turma, a lista «Prepare o ano letivo» fica no topo e a frase do topo aponta para o próximo passo; o dia, a semana, as pendências e as turmas (cada cartão com o tipo de turma e o que há por tratar, com a ação ao lado); «Atenção pedagógica» com o acompanhamento ou a colaboração; barra superior com o contexto; navegação inferior no telemóvel. | Todos | changelog 0.179.0 a 0.184.0 e 0.305.0 |
| Dados do professor | Exportação pessoal; restauro com pré-visualização. | Exportar: todos; restaurar: Pro | [backup-schema.md](backup-schema.md), [data-import.md](data-import.md) |
| Organização e equipa | Convites, saída e remoção de membros, transferência de responsabilidade, turmas a reatribuir (com o histórico de quem teve a responsabilidade por cada turma), encerramento de conta. | Institucional | [membership-lifecycle.md](membership-lifecycle.md), [account-closure.md](account-closure.md) |
| Auditoria | Registo imutável; «Minha atividade» e auditoria da organização. | Todos / Institucional | [domain-model.md §10.5](domain-model.md) |
| Planos e comercial | Planos versionados, lugares Fundador, vouchers, concessões temporárias, pagamentos registados à mão. | Backoffice | [ADR-0008](adr/0008-plan-versions.md), [ADR-0009](adr/0009-founder-seats.md), [ADR-0015](adr/0015-temporary-capability-grants.md), [backoffice.md](backoffice.md) |
| Suporte | Central de Suporte, acesso técnico auditado, exportação de reportes (desligada por configuração). | Todos | [ADR-0011](adr/0011-support-centre.md), [ADR-0013](adr/0013-issue-export.md), [ADR-0014](adr/0014-technical-support-access.md) |
| EE/Inclusão («Educação Especial e Inclusão») | Alunos acompanhados sem turma fictícia, com responsabilidades e vigência; apoios no horário e diário de intervenção; medidas, objetivos, sínteses de avaliação, ficha e horário do aluno, perfil pedagógico, caderneta, continuidade entre anos e banco de recursos. | Fora dos planos: por concessão | [domain-model.md §10.11 a §10.22 e §10.24](domain-model.md) |
| Colaboração | Pedidos de colaboração, com compromisso, momento e concretização, em seis categorias (Observação e monitorização, Reflexão e aconselhamento, Intervenção direta, Adaptações à avaliação, Comunicação e documentação, Outros com especificação; os pedidos anteriores mantêm o tipo original): entre membros de uma instituição, externos acompanhados à mão e, quando a chave `lapis.personal_collaboration_enabled` está ligada, diretos entre contas pessoais, com convite por email, por código ou a partir da pesquisa de colegas pelo nome (só quem o autoriza; ligada pela data `LAPIS_LEGAL_COLLEAGUE_SEARCH_DATE`). | Base (iniciar pedidos diretos: Pro) | [domain-model.md §10.23](domain-model.md), [colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md) |
| Substituições | Substituição temporária de um docente, com fim previsto e fim efetivo, e passagem definitiva da titularidade; histórico da responsabilidade pela turma; «Enquanto esteve ausente». | Institucional | [domain-model.md §12.5 e §12.6](domain-model.md) |
| Passagem de testemunho | Síntese da turma para quem a vai assumir, composta sem IA a partir do que está registado, com nota de quem a passa. | Base | [reports-class-documents.md](reports-class-documents.md) |
| Métricas de utilização | Painel interno por funcionalidade, sem conteúdos nem dados de alunos. | Backoffice | [usage-insights.md](usage-insights.md) |

Não há páginas por construir no menu. Não existe integração com o Inovar, o
Teams ou gateway de pagamentos: o que sai para fora é sempre um ficheiro ou um
texto que o professor leva.

## 3. Limitações conhecidas

- **Sem ligação à rede, quase nada funciona.** O pacote de reunião é uma cópia
  de consulta; a gravação automática da grelha precisa de rede e, sem ela, fica
  o rascunho local do browser.
- **A ordem do Painel e os rascunhos da grelha vivem no browser**, não na conta.
- **Não há assistente de arranque, de propósito** (nada obrigatório). O Painel
  tem a lista de prontidão do ano e o cartão «Primeiros passos», que se pode
  dispensar e voltar a mostrar («Mostrar primeiros passos»); a lista de
  prontidão não inclui o horário, de que as aulas dependem. Para o ano seguinte
  há «Preparar este ano letivo» (perfis, sequências de aulas e turmas, 0.268.0)
  e «Trazer alunos de uma turma anterior» (0.272.0)
  ([product-direction.md §7](product-direction.md)).
- **Só o responsável da organização cria anos letivos, disciplinas, perfis e
  escalas** [C]. É irrelevante numa conta pessoal e um ponto de bloqueio numa
  instituição.
- **Um período já decorrido é recalculado cada vez que se abre.** Só uma
  classificação confirmada, um momento guardado ou um relatório finalizado fixam
  o passado ([domain-model.md §6.8](domain-model.md)).
- **Migrar uma turma com classificações para outra versão ou outro perfil**
  passa por uma pré-visualização com motivo obrigatório; começa na página da
  turma («Mudar de perfil», 0.256.0).
- **A exportação para o Inovar depende de um código por nível**, escrito pelo
  professor.
- **Uma inscrição não se marca como transferida ou saída à mão.** Só a
  importação da lista de turma escreve esses estados; inscrições inativas sem
  data de saída ficam só de leitura na grelha de TPC.
- **Na importação do Intuitivo**, os alunos que não constam do ficheiro ficam
  por preencher à mão.
- **A impressão fiável é o PDF do servidor**; a do browser varia.
- **A correção administrativa do resultado de uma aula não tem ecrã** quando o
  titular já saiu da turma.
- **Seis sítios para texto livre do professor** (lembretes pessoais da aula, caderno
  da turma, registos, observação dos resultados, comentário por questão,
  comentário por aluno), com regras diferentes de privacidade, de exportação e de
  envio à IA.

## 4. Problemas estruturais em aberto

### 4.1 Defeitos e dívida confirmados

| Problema | Impacto | Estado |
|---|---|---|
| **Notas privadas das aulas sem titular** (issue #76). | Era nulo enquanto não houvesse turmas com mais de um professor. | **Resolvida na 0.203.0** [C]: «Lembretes pessoais», um por professor e por aula (`lesson_reminders`; [domain-model.md §10.6](domain-model.md)). Em produção desde 2026-12-03 (66 notas migradas, todas para o titular único da turma); a coluna `lesson_summaries.private_notes` fica vazia e sai numa versão posterior. Rollback: [lesson-reminders-recovery.md](lesson-reminders-recovery.md). |
| **Backup antigo com sumário só de notas** (para a intervenção E04). Num backup ≤ v23, um sumário com `content` vazio é recusado pelo validador («Campos obrigatórios em falta ou inválidos»), mesmo que traga `private_notes`. | Essas notas não chegam a ser restauradas como lembretes; o resto do ficheiro importa. Preexistente — a 0.203.0 não o criou nem o resolve. | **Resolvida na 0.204.0** [C] (issue #183): só nos backups ≤ v23, o sumário sem conteúdo com notas é aceite e as notas passam a lembrete pessoal de quem restaura, sem criar sumário vazio. |
| **Restauro para uma turma que já existe** (issue #66). Medidas perdem o aluno; um relatório de aluno faz falhar a importação inteira em MySQL. | O restauro na própria conta, depois de apagar parte dos dados, falha ou perde ligações. | **Resolvida na 0.204.0** [C]: todos os escritores do restauro usam o mesmo mapa de inscrições, novas e existentes ([backup-schema.md](backup-schema.md)). |
| **Restauro depois de eliminar dados** (issue #61). | Corrigido para os registos pedagógicos na 0.164.0; medidas, elementos e perfis continuam suspeitos, sem reprodução. | **Resolvida na 0.204.0** [C]: medidas, elementos e perfis eliminados deixam de fazer falhar a importação e ficam eliminados, salvo recuperação expressa na pré-visualização. |
| **Ações sem evento de auditoria** (issue #13): fotografias de alunos, perfis e estrutura do ano letivo. | Lacunas no rasto. | **Resolvida na 0.205.0** [C]: cobertura completada pela E06 (lista em [domain-model.md §10.5](domain-model.md)). |
| **`Report::isIntact()` dava falsos negativos.** O MySQL reordena as chaves de uma coluna JSON, e o hash era calculado sobre a ordem em que o documento foi escrito. | Um relatório intacto dizia-se alterado. Nunca houve corrupção de dados. | **Resolvida na 0.117.0 e na 0.118.0** [C]: o hash passou a ser calculado sobre uma forma canónica e os já gravados foram recalculados pela migração `2026_09_30_000100`, sem alterar conteúdos ([domain-model.md §10.21](domain-model.md)). Confirmado em MySQL 8.0 a 2026-12-14, com relatórios finalizados, cifrados e em claro. |
| **Retificação aparecia no Painel como «publicada hoje».** | Leitura enganadora. | **Resolvida na 0.263.0** [C]: em «Arrumado hoje» conta-se à parte («retificadas»), com a hora dela e só a quem a fez; a página «Retificações» diz «Retificada em» e «Enquanto esteve ausente» deixa de a contar também como confirmada. |
| **Testes locais em SQLite escondem restrições** que o MySQL aplica. | Um teste novo pode passar localmente e falhar na CI ou em produção. | Prática: correr os testes novos em MySQL. |

Dívida de dados: um aluno aparece duplicado entre duas organizações da base de
trabalho local (detetado a 2026-09-07). Não foi alterado, porque não se cruzam
organizações.

### 4.2 Questões de arquitetura por decidir

Nenhuma é uma proposta aprovada.

1. **Titularidade do texto livre.** A issue #76 decidiu-a para as notas das
   aulas (lembretes pessoais do autor, 0.203.0); os restantes sítios de texto
   livre continuam com regras diferentes.
2. **Pertença sem papéis.** Na organização há responsável e membros; os papéis
   só existem na turma. A retificação e a reatribuição já atribuem competências
   ao responsável que, numa escola, são de funções diferentes.
3. **Resultados sempre recalculados.** Simples e coerente, mas um período
   encerrado muda quando se corrige um elemento antigo. Persistir resultados
   continua sem decisão.
4. **Restauro como caminho de recuperação.** Foi pensado para uma conta vazia;
   as lacunas das issues #61 e #66 foram fechadas na 0.204.0. Os dados de uma
   inscrição cujo estado mudou desde a exportação passaram a ser recuperados
   sem alterar esse estado (issue #189, 0.217.0;
   [data-import.md](data-import.md#inscrição-cujo-estado-mudou-desde-a-exportação-issue-189)). Os perfis de avaliação
   que nada utiliza passaram a ir no backup do responsável da organização, e
   por isso são repostos e recuperáveis (issue #190; sem subir a versão do
   esquema, ver [backup-schema.md](backup-schema.md#perfis-de-avaliação-ainda-não-utilizados-issue-190)).
5. **Reversibilidade das versões.** Várias publicações não podem ser revertidas
   depois de usadas; a recuperação depende de comandos de verificação e de chaves
   de contenção ([deployment.md](deployment.md) e os documentos `*-recovery.md`).
6. **Encerramento de período.** O estado `closed` existe; nada é congelado ao
   fechar.
7. **Retenção por antiguidade dos dados pedagógicos e da auditoria.** Os prazos
   estão configurados; nenhuma eliminação por antiguidade está implementada para
   eles ([data-lifecycle.md](data-lifecycle.md)).

### 4.3 Enquadramento legal e operação

- **Textos legais e tratamento de dados.** O estado está em [legal.md](legal.md).
- **Métricas de utilização.** Finalidade, limites e acesso em
  [usage-insights.md](usage-insights.md).
- **Adesão individual à greve.** Construída e desligada por omissão
  ([legal/strike-adhesion-proposal.md](legal/strike-adhesion-proposal.md)).
- **Decreto-Lei n.º 208/2026.** Analisado e codificado desde a 0.228.0 [C]: a
  redação de 2027 das medidas aplica-se às medidas iniciadas a partir de
  2027-01-01, sem retroatividade; as anteriores leem-se pela redação de 2018
  ([legal-frameworks.md](legal-frameworks.md)). Os documentos formais do processo
  (RTP, PEI) não são produzidos.
- **Cópias de segurança e recuperação.** Procedimento em
  [deployment.md](deployment.md).

## 5. Modelos pessoal e institucional

A orientação aprovada a 2026-12-02 é desenvolver os dois em simultâneo, e
inclui a continuidade pedagógica e a substituição de docentes
([product-direction.md](product-direction.md), secções 1 e 2). O ponto de partida é este:

| | Pessoal | Institucional |
|---|---|---|
| Como é representado | Organização `personal`, com um só membro, que é o responsável. | Organização `institutional`, com responsável e membros. |
| Esquema de dados | O mesmo para os dois [C]. | O mesmo para os dois [C]. |
| Uso real | Todas as contas em produção (changelog 0.190.0) [O]. | Nenhum conhecido [O]. |
| Coberto por testes | Sim. | Sim: isolamento, «só as minhas turmas», papéis na turma, reatribuição, retificação pelo responsável. |
| Exercitado por utilizadores | Sim. | Não. A issue #76 (corrigida na 0.203.0) era um defeito de partilha que o uso real teria mostrado. |

**O que o institucional já tem** [C]: convites e gestão de membros, saída e
remoção, transferência de responsabilidade, turmas a reatribuir, papéis na turma
(titular, coprofessor, observador), página «Retificações» do responsável,
auditoria da organização, modelos de relatório institucionais, encerramento da
organização com janela de 90 dias, substituição temporária e definitiva de
docentes, passagem de testemunho e pedidos de colaboração entre membros.

**O que não existe** (ver [domain-model.md §14.2](domain-model.md)): funções
profissionais (direção, coordenação, direção de turma) como papéis da
organização, com permissões independentes do papel na turma; processo
individual do aluno com documentos formais; notificações transversais com
conteúdo; transmissão de uma turma entre contas pessoais. O acompanhamento de um
aluno fora de uma turma existe, na área EE/Inclusão.

As orientações em [product-direction.md](product-direction.md) são princípios
para as decisões seguintes, não trabalho em curso.

**Pendência futura do modelo institucional — encerramento definitivo da
organização.** O pedido de encerramento de uma organização institucional abre
uma janela de recuperação de 90 dias. Falta confirmar o que acontece no fim
dessa janela e, se for o caso, resolver: `retention:execute` só executa o
encerramento de contas pessoais, e nesta revisão não foi encontrado executor
equivalente para a organização ([data-lifecycle.md](data-lifecycle.md),
«Organização institucional encerrada: 90 dias»). Sem urgência enquanto não
houver instituições em produção; a tratar antes de as haver.

## 6. Trabalho em curso

As PR #142 e #73 estão abertas sem atividade; a #142 é provavelmente obsoleta [?].
«Mudar de perfil» na página da turma foi integrado na 0.256.0, em substituição da
PR #170.

## 7. Fontes de informação

| Para saber | Ler |
|---|---|
| O que mudou em cada versão | [CHANGELOG.md](../CHANGELOG.md): a fonte mais completa, cronológica |
| Que entidades existem e de quem são | [domain-model.md](domain-model.md) |
| Porque se decidiu assim | [adr/](adr/) (0001 a 0019; não existe 0010) |
| Para onde vai o produto | [product-direction.md](product-direction.md) |
| Desenho de uma funcionalidade | [superpowers/specs/](superpowers/specs/), pela data e pelo nome |
| Exportação e restauro | [backup-schema.md](backup-schema.md), [data-import.md](data-import.md) |
| Retenção e encerramento | [data-lifecycle.md](data-lifecycle.md), [account-closure.md](account-closure.md), [membership-lifecycle.md](membership-lifecycle.md) |
| Textos legais e pontos por validar | [legal.md](legal.md), [legal/](legal/), [legitimate-interest-support.md](legitimate-interest-support.md) |
| Publicar e recuperar | [deployment.md](deployment.md), [workflow.md](workflow.md), `*-recovery.md` |
| Ambiente local | [setup-local.md](setup-local.md) |
| Proposta de desenho original (histórica) | [archive/domain-model-2026-07-proposta.md](archive/domain-model-2026-07-proposta.md) |

As especificações em `superpowers/specs/` descrevem o que se decidiu construir
na altura; podem divergir do código. Caso conhecido: a especificação das aulas de
agosto previa notas privadas por autor (ver 4.1).
