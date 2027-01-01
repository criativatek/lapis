# Avaliação de impacto sobre a proteção de dados (AIPD) — dados dos alunos no Lapispro

> **Natureza deste documento.** É uma **AIPD de referência** (art. 35.º do RGPD), preparada pelo produto a partir do
> que o código e a documentação fazem hoje. Não é um parecer jurídico nem uma AIPD de uma escola concreta. Onde a
> conclusão depende de interpretação jurídica, diz-se **«a validar»** e não se conclui. As medidas estão separadas em
> **IMPLEMENTADO** (existe e foi conferido no código na data da revisão) e **PROPOSTO** (ainda não existe).
>
> **Revisto a 2026-12-17**, sobre a versão 0.295.0. Rever sempre que mudar a natureza do tratamento (novas categorias,
> nova capacidade de IA, novo fornecedor) e, no mínimo, uma vez por ano.

Documentos de que depende: [data-lifecycle.md](data-lifecycle.md), [domain-model.md](domain-model.md),
[ai-core-contract.md](ai-core-contract.md), [educacao-especial-arquitetura.md](educacao-especial-arquitetura.md),
[colaboracao-entre-contas-pessoais.md](colaboracao-entre-contas-pessoais.md),
[educacao-especial-validacao-legislativa.md](educacao-especial-validacao-legislativa.md),
[protecao-dados-estrategia.md](protecao-dados-estrategia.md).

## 1. Descrição sistemática do tratamento

### 1.1 Natureza e contexto

O Lapispro é um serviço web para professores: planeamento de aulas, avaliação, registos pedagógicos e, num módulo
próprio, Educação Especial e Inclusão. Usa-se por **conta pessoal** de um professor ou por **organização
institucional** (escola ou agrupamento). Os titulares dos dados são **alunos, na sua maioria menores**, e, em medida
menor, professores e outros profissionais. O produto não tem contas de alunos nem de encarregados de educação; o
aluno intervém apenas na autoavaliação, por cartão com código pessoal.

### 1.2 Categorias de dados

| Categoria | Exemplos | Sensibilidade |
|---|---|---|
| Identidade do aluno | nome, número de aluno, data de nascimento, fotografia | pessoal; menor |
| Pedagógico corrente | turmas, inscrições, assiduidade, resultados, classificações, momentos de avaliação | pessoal; menor |
| Registos pedagógicos | TPC, ocorrências, comportamento, participação, notas | pessoal; pode conter texto livre |
| Educação Especial e Inclusão | medidas de suporte e adaptações, objetivos individuais, observações, caderno, acompanhamentos, sínteses | **pode revelar** categorias especiais (art. 9.º); não há campo clínico |
| Autoavaliação | respostas do aluno; código de acesso | pessoal; menor |
| Colaboração entre contas | pedidos entre profissionais, com identificação mínima do aluno | pessoal; minimizado |
| Utilização e auditoria | eventos de utilização sem texto; registo de auditoria sem conteúdo | pessoal (professor) |
| IA | ver §1.4 | pseudonimizado |

**Fora do âmbito por decisão de produto:** diagnósticos, relatórios médicos, medicação e terapias. A interface pede
que se descreva funcionamento, necessidades e estratégias e **não** diagnósticos; um registo reservado para
informação clínica não existe (está em estudo — [protecao-dados-estrategia.md](protecao-dados-estrategia.md)). O
sistema não impede tecnicamente que um utilizador escreva uma categoria especial num campo de texto livre; esse é um
risco assumido no §4.

### 1.3 Finalidades e fluxos

| Finalidade | Fluxo principal | Quem acede |
|---|---|---|
| Apoiar o professor na avaliação e no registo pedagógico | professor → aplicação → base de dados | o professor titular da turma; membros da organização conforme as permissões |
| Acompanhamento de alunos com medidas (EE/Inclusão) | profissional → acompanhamento → ficha | quem tem **acompanhamento em vigor**; pertencer à organização não dá acesso |
| Relatórios e documentos | dados da turma/aluno → documento congelado | autor e destinatários definidos |
| Colaboração entre colegas | pedido com identificação mínima (por omissão, iniciais) | o destinatário; a ficha do aluno nunca viaja |
| Assistência por IA | texto/contexto pseudonimizado → fornecedor de IA → resposta | o utilizador que pede |
| Cópia de segurança e exportação | exportação pessoal; cópias técnicas da plataforma | o próprio utilizador; operação da plataforma |
| Operação e suporte | pedidos de suporte; acesso técnico temporário e auditado | ver [ADR-0014](adr/0014-technical-support-access.md) |

### 1.4 Fluxo da IA

Existe **uma única porta** (`AiGateway`). Ordem fixa: lista de campos permitidos → pseudonimização →
serialização → verificação final antes do envio. Os nomes dos alunos são substituídos por **letras posicionais
efémeras de cada pedido** («Aluno A»); o código pseudónimo interno **não** sai. O texto livre passa por uma barreira
que **recusa o envio** se contiver termos de saúde ou de outras categorias especiais. O registo de utilização guarda
contagens, nunca conteúdo. Capacidades e o que cada uma envia:

| Capacidade | O que sai para o fornecedor |
|---|---|
| Ajuda | pergunta livre e artigos de ajuda; nunca vê alunos |
| Análise da turma e dos resultados | disciplina, ano, período, escala, médias e distribuições; por aluno, letra, nível e movimento; sem texto livre |
| Acompanhamento do aluno | números e frases factuais, domínios, contagem e tipo de registos, tipo, estado e eficácia das medidas; **excluídos** descrições de registos, objetivos, motivos e títulos |
| Estratégias e medidas | domínio, finalidade, designações de catálogo de medidas anteriores e o objetivo do professor em texto livre (sujeito à barreira) |
| Reescrita de relatórios e ocorrências | texto do professor, com nomes, números e partes de nomes protegidos por marcadores |

A IA **reescreve e sugere**; não decide, não classifica e não avalia por si
([ADR-0006](adr/0006-ai-rewrites-text-it-is-never-the-source.md)). Não foi encontrado nenhum caminho de IA que leia
acompanhamentos, objetivos de aluno ou o objetivo das medidas.

### 1.5 Conservação

Política de produto, **não parecer jurídico** (ver [data-lifecycle.md](data-lifecycle.md)):

| Dados | Regra |
|---|---|
| Pedagógicos | ano letivo atual mais três anteriores; **nenhum processo automático apaga por antiguidade** (decisão de produto por tomar) |
| Conta pessoal encerrada | 60 dias recuperável; depois, execução diária que esvazia a identidade e conserva as linhas pedagógicas |
| Organização institucional encerrada | 90 dias; a execução automática do fim da janela **não existe** hoje |
| Registos técnicos / auditoria | 90 dias / 3 anos (política) |
| Cópias técnicas da plataforma | rotação entre 30 e 60 dias |
| Exportações | disponíveis 24 horas |
| Pedidos de suporte resolvidos | anonimizados aos 24 meses |

Nenhum dos mecanismos de «anonimização» atuais foi verificado como irreversível: **o produto pseudonimiza e elimina;
não afirma anonimizar** (ver a «dívida explícita» em data-lifecycle.md).

## 2. Necessidade e proporcionalidade

| Pergunta | Resposta atual |
|---|---|
| Finalidade determinada e legítima? | Apoio ao trabalho pedagógico e avaliativo do professor e ao acompanhamento de alunos. |
| Fundamento de licitude (art. 6.º) e condição do art. 9.º, n.º 2, quando aplicável? | **A validar por jurista.** Hipóteses em análise: exercício de funções de interesse público/obrigação legal do ensino, por intermédio da escola; para categorias especiais, condições do art. 9.º, n.º 2 (nomeadamente a alínea g) e a base legal do regime da educação inclusiva). Não se conclui neste documento. |
| Os dados são adequados e limitados? | Princípio seguido: identidade separada, pseudónimo interno, colaboração com identificação mínima (iniciais), IA só com o necessário, sem campo clínico. Há risco residual de texto livre (§4). |
| Exatidão | Os dados são escritos pelo professor; a retificação de classificações publicadas tem fluxo próprio ([ADR-0018](adr/0018-rectification-of-published-classifications.md)). |
| Conservação limitada? | Janela de quatro anos letivos como política; eliminação por antiguidade ainda não automatizada (§1.5). |
| Direitos dos titulares | Exercício por pedido ao professor/escola e ao suporte do Lapispro; exportação pessoal; encerramento de conta. O titular é um menor que não tem conta: o encaminhamento para a escola é a via principal. **Repartição a validar** (§6). |
| Transparência | Política de privacidade e termos públicos; descrição das capacidades de IA fixada por testes. A redação final é matéria de validação jurídica. |
| Alternativas menos intrusivas consideradas | Armazenamento exclusivamente local (não resolve o fundamento nem a recuperação), cifragem no dispositivo (em estudo para informação clínica). Ver [protecao-dados-estrategia.md](protecao-dados-estrategia.md). |
| Transferências para fora do EEE | Podem ocorrer através de fornecedores de IA e de infraestrutura; a lista de subcontratantes e as garantias estão nos textos públicos. **A validar** a suficiência das garantias. |

## 3. Critérios de obrigatoriedade

Há indícios de que uma AIPD é exigível, a **confirmar por jurista e, se aplicável, pelo encarregado de proteção de
dados da escola**: dados de menores (titulares vulneráveis); possíveis categorias especiais em larga escala; uso de
tecnologia recente (IA); critérios da lista da CNPD (Regulamento n.º 1/2018, que a CNPD continua a indicar como
referência) e art. 35.º, n.º 3, do RGPD. A eventual **consulta prévia** (art. 36.º) depende do risco residual após
as medidas e é uma questão para o jurista.

## 4. Riscos para os titulares

Escala: **probabilidade** (P) e **gravidade** (G) em baixa / média / alta, antes das medidas adicionais propostas
(isto é, com as medidas já implementadas). São estimativas de produto, a rever com a escola e o jurista.

| # | Risco | P | G | Nota |
|---|---|---|---|---|
| R1 | **Acesso indevido** por terceiro (conta comprometida, computador partilhado, sessão aberta) | média | alta | menores; acesso a notas, registos e, no módulo EE, a texto sobre necessidades |
| R2 | **Acesso indevido interno** (colega sem necessidade de conhecer; operador da plataforma) | baixa | alta | no módulo EE o acesso exige acompanhamento em vigor; o operador consegue tecnicamente ler os dados cifrados com a chave da aplicação |
| R3 | **Perda ou indisponibilidade** (falha, eliminação por engano, perda de chave de cifra) | baixa | média | cópias técnicas e exportação; a perda da chave tornaria ilegíveis os campos cifrados |
| R4 | **Violação de segurança com divulgação** (incidente na plataforma ou em fornecedor) | baixa | alta | |
| R5 | **Inferência de categorias especiais** a partir de designações de medidas, perfis de funcionamento ou texto livre | média | alta | uma designação como «apoio psicopedagógico» revela por si só uma necessidade educativa |
| R6 | **Texto sensível em campos livres** (diagnóstico escrito por um utilizador num campo comum) | média | alta | sem campo clínico; só a barreira da IA recusa termos de saúde, o armazenamento não |
| R7 | **Reidentificação** de dados pseudonimizados (letras na IA; contagens em turmas pequenas) | baixa | média | pseudonimização não é anonimização |
| R8 | **Envio indevido a um fornecedor de IA** (nome, texto sensível) | baixa | alta | falha fechada, mas o texto livre tem limites conhecidos (apelido isolado, minúsculas, situação sensível sem termos listados) |
| R9 | **Decisão ou efeito automatizado** sobre o aluno por IA | baixa | alta | a IA não decide nem classifica; risco de os resultados serem lidos como decisão |
| R10 | **Conservação excessiva** | média | média | eliminação por antiguidade não automatizada; cópias técnicas rodam |
| R11 | **Partilha excessiva na colaboração** entre contas | baixa | média | identificação mínima por omissão; a ficha nunca viaja; o professor decide o que escreve |
| R12 | **Dificuldade no exercício de direitos** por o titular não ter conta nem relação direta com a plataforma | média | média | depende da repartição de responsabilidades (§6) |
| R13 | **Exportações e cópias em claro** (o ficheiro de exportação pessoal leva em claro o conteúdo que na base está cifrado e, por escolha expressa, as fotografias dos alunos) | média | média | a exportação é do próprio utilizador; o ficheiro fica sob a sua guarda; as fotografias só vão por escolha expressa, desligada por omissão, com aviso; a cópia pode ir protegida com palavra-passe |

## 5. Medidas existentes e propostas

### 5.1 IMPLEMENTADO (conferido no código a 2026-12-17)

| Medida | Riscos |
|---|---|
| Identidade do aluno em tabela própria, com política própria; nome e número cifrados por campo (AES-256-GCM, chave da aplicação); índice cego para pesquisa exata | R1, R2, R4 |
| Cifra por campo do texto do módulo EE: finalidade e informação partilhada dos acompanhamentos, objetivos e suas observações e revisões, caderno, perfil pedagógico, pedidos de colaboração, conteúdo das adaptações curriculares; conteúdo dos relatórios | R1, R2, R4 |
| Acesso ao acompanhamento por vínculo em vigor, na política única; sem acesso por pertença à organização; isolamento entre organizações; teste que falha se aparecer rota com dados de aluno por classificar | R2 |
| Auditoria sem conteúdo; para a ficha do acompanhado, só «quem, quando e que tipo» | R2, R12 |
| Porta única de IA com lista de campos permitidos, letras efémeras, barreira de texto livre com falha fechada, verificação final, registo sem conteúdo, quotas | R5, R7, R8 |
| IA sem acesso a acompanhamentos, objetivos de aluno e objetivo das medidas; recusa de termos sensíveis em texto livre | R5, R6, R8 |
| IA que reescreve e sugere, sem decidir ([ADR-0006](adr/0006-ai-rewrites-text-it-is-never-the-source.md)) | R9 |
| Colaboração com identificação mínima (iniciais por omissão), pré-visualização do que o destinatário lê, sem conteúdo em notificações | R11 |
| Política de conservação, encerramento de conta com janela e esvaziamento da identidade, exportação pessoal, anonimização de pedidos de suporte | R10, R12 |
| Acesso técnico de suporte temporário e auditado ([ADR-0014](adr/0014-technical-support-access.md)) | R2 |
| Textos públicos sobre privacidade, subcontratantes e IA | transparência |
| Rascunho local do comentário do professor sobre um aluno (grelha): `sessionStorage` do separador, nunca `localStorage`; a chave só tem ULIDs (instrumento e inscrição), nunca o nome do aluno; guarda o dono (utilizador × organização), o texto, a data e a versão do comentário em que se baseia; caduca às 8 h e é varrido (de outro dono, caducado ou ilegível) uma vez por página; apagado ao gravar, em todas as saídas de sessão, na troca de organização e no fim da personificação. O texto fica em claro no separador (no servidor é cifrado) | R1, R2 |
| Páginas com sessão iniciada fora das caches do navegador (`Cache-Control: no-store, private`, incluindo as fotografias dos alunos; só os ficheiros descarregados, `Content-Disposition: attachment`, mantêm os seus cabeçalhos) e, em HTTPS, cifradas no histórico (`Inertia::encryptHistory()`); a chave do histórico, no `sessionStorage` do separador, é descartada ao terminar sessão e ao chegar à página de entrada. Num computador partilhado, «Atrás» depois de sair não redesenha o Painel, as turmas nem os alunos: o navegador volta a perguntar ao servidor, que encaminha para a entrada (`KeepSignedInPagesPrivate`, `LogoutResponse`) | R1 |

**Lacuna conhecida (em curso).** Parte do texto livre das medidas (título, descrição, objetivo, designações,
frequência), das revisões das medidas e da descrição dos registos pedagógicos **ainda não está cifrada** em
repouso; a extensão da cifra está desenvolvida mas ainda não publicada, e este documento será atualizado quando houver
versão publicada. Até lá, estes campos contam como risco residual de R1, R2 e R4 (ver
[educacao-especial-arquitetura.md](educacao-especial-arquitetura.md) §6).

### 5.2 PROPOSTO ou ainda não em produção

O estado de cada linha está na última coluna. «Em produção» só se escreve para o que foi publicado; o que está desenvolvido mas não publicado, ou apenas decidido, **não conta como proteção existente**.

| Medida | Riscos | Estado |
|---|---|---|
| Cifrar os campos acima referidos | R1, R2, R4 | desenvolvido, **ainda não em produção** |
| Teste de arquitetura que falha se um contexto de IA referenciar modelos de EE, acompanhamento, objetivos ou colaboração; teste que impede a transmissão de informação clínica ou especialmente sensível, incluindo a estruturada que a revele indiretamente | R5, R8 | **em produção desde a 0.293.0** |
| Generalizar ou excluir automaticamente as designações de medidas enviadas à IA | R5 | **em produção desde a 0.293.0** (a referência conceptual genérica a medidas de suporte ou educação inclusiva não é recusada; as designações específicas continuam a sê-lo) |
| Pré-visualização, antes do envio, do que vai para o fornecedor de IA | R8 | proposto |
| Reforçar a barreira de texto livre | R8 | **em produção desde a 0.293.0** |
| Mínimo de alunos por grupo ou arredondamento nas análises de turma | R7 | proposto |
| Procedimento ensaiado de rotação da chave da aplicação e do índice cego | R3, R4 | proposto |
| Cópia pessoal protegida com palavra-passe (ZIP com AES-256, marcada por omissão, com chave de recuperação; abre-se também sem a aplicação) | R13 | desenvolvido, por publicar |
| Fotografias dos alunos e logótipo na cópia só por escolha expressa, desligada por omissão, com aviso; as fotografias lidas num restauro ficam numa pasta privada apagada com o carregamento (e pela limpeza horária, se ficar órfã) | R13 | desenvolvido, por publicar |
| Verificação de irreversibilidade dos mecanismos de anonimização | R7, R10 | proposto |
| Execução automática do fim de conservação (pedagógica e institucional) | R10 | decisão de produto por tomar |
| Área reservada de informação clínica com cifragem por utilizador | R2, R5, R6 | **em estudo**, só depois de validação jurídica |
| Declaração contextual de responsabilidade profissional (com registo) | R6 | proposto; medida complementar, sem efeitos jurídicos próprios |

## 6. Responsabilidades por entidade

Os papéis abaixo são **hipóteses de trabalho**. A qualificação (responsável pelo tratamento, subcontratante,
responsáveis conjuntos) é uma conclusão jurídica que **não** se tira aqui. «A validar» significa que a repartição
depende dessa conclusão.

| Entidade | Papel provável | Responsabilidades principais | Repartição |
|---|---|---|---|
| **Escola / agrupamento** (conta institucional) | responsável pelo tratamento dos dados dos seus alunos | fundamento de licitude; informar titulares e encarregados de educação; direitos dos titulares; encarregado de proteção de dados; política interna de acessos; contrato com o Lapispro (art. 28.º) | a validar |
| **Professor** | atua sob a autoridade da escola; dever de sigilo profissional | pertinência, necessidade e exatidão do que regista; não escrever diagnósticos nos campos comuns; terminar sessão; respeitar o sigilo | a validar (em particular, o seu papel numa conta **pessoal**, sem escola aderente) |
| **Horizonlevel / Lapispro** | subcontratante da escola ou, em conta pessoal ou conforme o desenho, responsável pelo tratamento | segurança (art. 32.º), proteção desde a conceção (art. 25.º), registo (art. 30.º), subcontratantes (art. 28.º), AIPD (art. 35.º), notificação de violações, apoio aos direitos dos titulares, transparência; **estas obrigações próprias não se delegam por declaração** | a validar |
| **Fornecedores de IA** | subcontratantes do Lapispro | tratar só segundo instruções, segurança, eliminação, garantias de transferência | a validar; o acordo de tratamento não autoriza, por si, categorias especiais |
| **Outros subcontratantes** (alojamento, correio eletrónico) | subcontratantes | idem | a validar |

Questões abertas centrais: quem é o responsável pelo tratamento numa conta pessoal; qual a condição do art. 9.º, n.º 2
aplicável ao módulo de Educação Especial; como se operacionaliza o art. 29.º da Lei n.º 58/2019 (dados de saúde:
necessidade de conhecer, sigilo, rastreabilidade e notificação de acessos ao titular) quando os dados, embora não
sejam clínicos, possam revelar saúde. Todas são **a validar por jurista**.

## 7. Riscos residuais (com as medidas implementadas)

| Risco | Residual | Razão |
|---|---|---|
| R1, R4 | média | a segurança de contas e de fornecedores nunca é nula; campos de texto das medidas ainda em claro (§5.1) |
| R2 | média | o operador pode tecnicamente ler (chave da aplicação); mitigado por auditoria e acesso técnico temporário |
| R5, R6 | **alta até haver validação e medidas adicionais** | revelação indireta e texto livre não são resolvidos só por regra de utilização |
| R7, R8 | baixa a média | limites conhecidos da barreira de texto livre |
| R9 | baixa | a IA não decide |
| R10 | média | falta a execução automática do fim de conservação |
| R3, R11, R12, R13 | baixa a média | ver §4 |

**Conclusão provisória.** O risco residual é aceitável para o âmbito atual (sem campo clínico, IA sem acesso a EE)
**se** as medidas propostas de curto prazo forem concluídas e a repartição de responsabilidades for confirmada. Para
registo de informação clínica, este documento **não** conclui pela admissibilidade: depende da validação jurídica e
de nova AIPD. A necessidade de consulta prévia à CNPD (art. 36.º) é **a validar**.

## 8. Consulta e revisão

- Consulta do encarregado de proteção de dados da escola (quando exista) e dos subcontratantes: **a fazer**, por
  escola.
- Consulta de titulares ou dos seus representantes (art. 35.º, n.º 9): não realizada; a avaliar.
- Registo de revisões: 2026-12-17, primeira versão de referência.

## Fontes

- Regulamento (UE) 2016/679 (RGPD), arts. 4.º(5), 5.º, 6.º, 9.º, 25.º, 28.º, 30.º, 32.º, 35.º e 36.º:
  <https://eur-lex.europa.eu/eli/reg/2016/679/oj>
- Lei n.º 58/2019, de 8 de agosto: <https://diariodarepublica.pt/dr/detalhe/lei/58-2019-123815982>
- CNPD, avaliação de impacto e lista de tratamentos: <https://www.cnpd.pt/organizacoes/outras-obrigacoes/avaliacao-de-impacto/>
- Regulamento (UE) 2024/1689 (Regulamento da IA), alterado pelo Regulamento (UE) 2026/1744:
  <https://eur-lex.europa.eu/eli/reg/2026/1744/oj>
