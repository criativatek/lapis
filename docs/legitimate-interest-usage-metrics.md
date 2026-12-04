# Avaliação de interesse legítimo — métricas de utilização

> **Documento interno de referência, adotado pelo responsável pelo produto a
> 3 de dezembro de 2026, com reserva expressa de validação jurídica — que não
> ocorreu.** Enquanto essa validação não existir, continua a ser uma proposta
> do ponto de vista jurídico. Nenhuma afirmação deste documento declara
> conformidade com o RGPD.
>
> **Escrita a 3 de dezembro de 2026, depois da ativação.** A recolha está ligada
> em produção desde 16 de outubro de 2026. Antes dessa data existia apenas a
> ponderação resumida de
> [usage-insights.md](usage-insights.md#fundamento-e-ponderação-interesse-legítimo),
> de 12 de outubro, marcada como pendente de validação. Este documento
> desenvolve-a; não a substitui retroativamente nem deve ser apresentado como
> anterior à ativação.
>
> **Inclui as decisões do responsável pelo produto de 3 de dezembro de 2026**
> (secção 7). Essas decisões são de produto; não equivalem a validação jurídica.
>
> **Documento interno.** Não é publicado na aplicação nem no site.

Segue os três passos do artigo 6.º, n.º 1, alínea f): interesse, necessidade,
ponderação. Os factos vêm do código (`app/Support/Usage/*`,
`app/Services/Usage/*`, `app/Actions/Usage/*`, `config/retention.php`,
`config/usage.php`, `app/Support/Legal/LegalDocuments.php`) e da descrição em
[usage-insights.md](usage-insights.md).

## Âmbito

Um tratamento: registar, para cada **conta de professor**, que funcionalidades
abre e que tipo de ações conclui, por dia, e mostrá-lo a pessoal interno
autorizado no painel `/admin/usage` — em totais e **por conta**.

Fora do âmbito: os dados pedagógicos dos alunos (tratados por conta do
responsável, nos termos do Acordo de Tratamento de Dados, e que não chegam às
tabelas de utilização); as sessões e o registo de auditoria (finalidade de
segurança, descritos noutras secções da Política); o consumo de IA.

## Contexto atual

O Lapispro está numa fase de desenvolvimento e experimentação colaborativa. É
usado com regularidade por um número muito reduzido de professores, próximos do
responsável pelo produto, com quem existe uma relação de confiança, colaboração
e parceria: dão opinião, reportam dificuldades e recebem apoio direto. A 3 de
dezembro de 2026 havia métricas de 16 contas, todas pessoais.

Este contexto pesa na proporcionalidade e nas expectativas (secção 3). **Não
dispensa nenhuma obrigação legal**: os deveres de informação, o direito de
oposição e os princípios do tratamento aplicam-se a uma conta como a mil. E é
um contexto que muda — esta avaliação deixa de valer como está quando o serviço
se abrir a utilizadores sem essa relação.

## 1. Interesse prosseguido

Manter, melhorar e apoiar um serviço que os professores usam para trabalhar.
As finalidades, fixadas pelo responsável pelo produto, são exclusivamente:

1. conhecer quem utiliza efetivamente a aplicação;
2. perceber a regularidade dessa utilização;
3. avaliar a adesão e a utilidade das funcionalidades;
4. identificar dificuldades de utilização;
5. recolher opinião de quem usa;
6. prestar apoio aos professores;
7. orientar o desenvolvimento e a melhoria do produto.

**Não se pretende avaliar, classificar nem comparar o desempenho dos
utilizadores.**

É um interesse real e atual do fornecedor, e coincide em boa parte com o do
próprio professor: um serviço que corrige o que falha e que ajuda quem ficou
preso. É o que a Política publicada enuncia: «medir a utilização do serviço para
o melhorar e para prestar apoio a quem o usa».

Não é um interesse comercial sobre a pessoa: os dados não servem publicidade,
perfis comerciais, preços, nem são cedidos a terceiros.

## 2. Necessidade

### 2.1 Porque não bastam os meios já existentes

| Alternativa | Porque não serve |
|---|---|
| Registo de auditoria | Só regista escritas, inclui operações sem efeito, não cobre consultas, e existe para segurança. Usá-lo para medir adoção seria desviar a finalidade. |
| Inquéritos e contactos | Só responde quem já está envolvido. Quem desistiu no primeiro passo é precisamente quem não responde. |
| Pedidos de suporte | Mostram quem pediu ajuda, não quem precisava dela e não pediu. |
| Ferramentas externas de análise | Mais intrusivas (endereço IP, navegador, percursos de navegação) e com mais um subcontratante. |
| Tempo ativo, gravação de sessões, mapas de cliques | Mais intrusivos, e respondem a perguntas que não se colocam. |

### 2.2 Porque não bastam os indicadores agregados

Esta é a questão central. Os totais servem as finalidades 2, 3 e 7 do ponto 1;
não servem a 1, a 4, a 5 nem a 6, que dizem respeito a pessoas concretas, e
mesmo nas restantes enganam quando as contas são poucas.

**a) Apoio.** Oferecer ajuda exige saber a quem. «Sete contas não criaram
nenhuma turma» não permite ajudar nenhuma delas. A finalidade de apoio, que a
Política enuncia, só se cumpre com a conta identificada.

Pela mesma razão, pedir opinião a quem usa uma funcionalidade exige saber quem
a usa.

**b) Dificuldades de adesão.** O que interessa na adesão é a sequência por
conta: criou turma, adicionou alunos, fez um primeiro registo útil. Um total
diz quantas contas atingiram cada passo, não se são as mesmas nem onde cada uma
parou. Duas contas com o mesmo número de ações podem ser uma que usa o serviço
todas as semanas e outra que experimentou num dia e não voltou.

**c) Melhoria do produto com poucas contas.** Com algumas dezenas de contas, um
total é dominado por duas ou três. Sem ver a distribuição por conta, uma
funcionalidade parece adotada quando é usada intensamente por uma só pessoa, e
uma falha parece rara quando atinge sempre a mesma. Decidir prioridades sobre
esses totais é decidir sobre um artefacto.

**d) Qualidade dos próprios números.** As contas internas e de teste só se
conseguem excluir dos totais se a utilização for atribuível a uma conta.

**e) Exercício de direitos.** A oposição e o encerramento eliminam as métricas
da pessoa. Só é possível eliminá-las se estiverem ligadas a ela. Um agregado
irreversível não o permitiria.

### 2.3 O que a necessidade não cobre

A utilização individual justifica-se pelas finalidades de 2.2 e apenas por elas.
Não justifica, e o sistema não faz:

- avaliar a qualidade do trabalho, a competência ou a produtividade de ninguém;
- mostrar estes dados à escola, a colegas ou ao responsável de uma organização;
- contactos automáticos ou qualquer efeito na conta, no plano ou no preço.

O **ranking de utilização** (página que ordenava as contas em posições, por
regularidade) não é necessário para nenhuma das finalidades: as mesmas
respostas obtêm-se pela lista de contas, com ordenação e filtros sobre factos.
**Foi decidido retirá-lo** (secção 7), juntamente com qualquer pontuação,
classificação de utilizadores ou comparação competitiva. Ficam a lista factual,
a ficha de cada conta, os sinais de acompanhamento e os indicadores agregados.
A página saiu do código na versão 0.202.0 e **deixou de existir em produção a
2026-12-03**, com a publicação da 0.203.0; esta avaliação descreve o painel sem
ela, que é o estado atual.

## 3. Ponderação

### 3.1 Natureza dos dados

Dados de utilização de uma ferramenta profissional, ligados à conta. Sem
conteúdo do trabalho, sem dados de alunos, sem categorias especiais, sem
localização, sem endereço IP nem navegador. São dados pessoais e **nominativos**
para quem tem acesso ao painel: não são anónimos nem pseudonimizados.

### 3.2 Impacto previsível

| Risco | Apreciação |
|---|---|
| Um número ser lido como juízo sobre a pessoa | O risco principal. Mitigado pela linguagem do painel (estados descritivos, «sugestões de verificação»), pela ausência de pontuação composta e pelo acesso restrito. Não eliminado: depende de quem lê. |
| Vigilância do trabalho | Baixo hoje: todas as contas em produção são pessoais, e o fornecedor não é empregador. **A rever antes de existirem instituições**, onde a perceção muda mesmo que a escola não veja nada. |
| Definição de perfis | Os sinais avaliam aspetos do comportamento de uma pessoa na aplicação; o ranking também o fazia, e a sua remoção reduz este risco. A qualificação do que fica é jurídica e está por fazer. Não há decisões automatizadas nem efeitos na conta. |
| Divulgação indevida | Limitado ao que os dados dizem: dias e tipos de ação. Não revelam conteúdos nem alunos. |
| Persistência depois da oposição | As métricas eliminadas da base continuam nas cópias de segurança até estas expirarem. A Política não o diz especificamente para as métricas. |

### 3.3 Expectativas razoáveis

Quem usa um serviço profissional em linha espera que o fornecedor saiba que
partes são usadas e onde falham. É menos evidente que espere que o fornecedor
veja a utilização **da sua conta em particular**. Essa expectativa depende de a
informação ter sido clara — ver 3.5.

No contexto atual, a expectativa é mais forte do que seria num serviço anónimo:
quem usa o Lapispro hoje colabora diretamente com o responsável pelo produto,
sabe que a aplicação está a ser desenvolvida com a sua participação, e conta
com que as suas dificuldades sejam vistas e acompanhadas. Isto reforça a
ponderação; não substitui a informação que a lei exige, e não se estende a
quem vier a usar o serviço sem essa relação.

### 3.4 Proporcionalidade

Com poucas contas, o tratamento é pequeno em volume e em número de pessoas
afetadas, e o acesso está limitado a uma pessoa que os utilizadores conhecem.
Em contrapartida, com poucas contas não há anonimato possível nos totais: um
número agregado identifica facilmente quem o produziu. A escala reduzida
diminui o alcance do tratamento, mas não o torna menos pessoal.

### 3.5 Informação prestada — o que aconteceu

Factos, verificados no código e em produção a 3 de dezembro de 2026:

- Até 16 de outubro de 2026, 22:39:52, a Política em vigor (versão de 15 de
  setembro) **não descrevia** as métricas. Por desenho, a secção «Métricas de
  utilização do serviço» passou a constar **no instante da ativação**, e não
  antes.
- No mesmo instante, a aplicação passou a mostrar a todas as contas uma faixa
  não bloqueante: «Atualizámos a Política de Privacidade: passámos a registar
  métricas de utilização do serviço […] Pode opor-se à recolha […] nas
  definições da sua conta», com ligações para a Política e para as definições.
- **Essa faixa esteve ativa de 16 de outubro a 2 de novembro.** A 2 de novembro
  a versão seguinte da Política (aulas não realizadas) substituiu-lhe o texto,
  que deixou de mencionar as métricas.
- Só o fecho da faixa fica registado, não a sua visualização. Das 16 contas com
  métricas, 8 já existiam na ativação; dessas, 1 ou 2 fecharam a faixa enquanto
  tinha o texto das métricas. As restantes ou a viram sem a fechar, ou só viram
  o texto seguinte.
- As outras 8 foram criadas depois da ativação: o registo remete para uma
  Política que já continha a secção.
- Não foi enviado email nem outra comunicação. O responsável pelo produto
  decidiu, a 3 de dezembro de 2026, não enviar uma comunicação extraordinária
  nesta fase.
- A opção «Não registar a minha utilização» está permanentemente nas definições
  da conta.
- Nenhuma conta exerceu a oposição.

Consequência para a ponderação: a informação existiu e o direito de oposição foi
apresentado, mas **em simultâneo com o início do tratamento** e por um aviso que
nem todas as contas viram com esse texto. É o ponto mais fraco desta avaliação
e a principal questão para validação (secção 7).

## 4. Salvaguardas em vigor

Todas implementadas e a manter.

| Salvaguarda | Como |
|---|---|
| **Minimização** | Lista fechada de tipos de evento. As tabelas não têm colunas de texto livre nem JSON; um teste confirma que conteúdo escrito num sumário, no caderno ou numa medida não chega às métricas. |
| **Sem dados técnicos** | Sem endereço IP, navegador, endereço de página, termos de pesquisa ou mensagens de erro. |
| **Contagem contida** | Uma consulta por funcionalidade e dia; uma ação por registo e dia. Sem tempo de sessão nem cliques. |
| **Acesso restrito** | Só administradores da plataforma com autorização própria, não concedida por omissão e verificada no servidor em todas as rotas. Em produção: uma conta. Nunca a colegas, escolas ou responsáveis de organização. |
| **Controlo separado** | Ligar e desligar a recolha exige uma segunda autorização, e fica auditado. |
| **Retenção curta e executada** | 35 dias para os registos detalhados, 180 para as contagens diárias por pessoa, aplicados de hora a hora. O prazo publicado é lido da mesma configuração que a limpeza executa. |
| **Oposição sem custo** | Em autosserviço, sem fundamentação, com eliminação imediata. Nada mais muda: funcionalidades, dados e acesso ficam iguais. |
| **Oposição sem estigma** | Quem se opôs sai de todos os números; nunca aparece como inativo. |
| **Encerramento** | O pedido de encerramento elimina as métricas de imediato. |
| **Sem efeitos** | Nenhum envio automático, nenhuma decisão automatizada, nenhuma consequência na conta. |
| **Sem suporte a fazer de professor** | Nada é registado durante um acesso técnico do suporte. |

## 5. Lacunas conhecidas e melhorias futuras

Não são salvaguardas em falta por lapso; são limites atuais.

**Registadas como melhorias futuras** (decisão de 3 de dezembro de 2026; as
duas primeiras foram implementadas pela E06):

1. **Auditoria do acesso ao painel de métricas** — *implementada.* Consultar o
   painel ou a ficha de uma conta grava `admin.usage_insights_viewed` (sem
   filtros nem conteúdo, com janela de 30 minutos contra repetições), e a
   concessão ou retirada da autorização de ver por consola grava
   `admin.usage_insights_granted` / `…_revoked`.
2. **Registo minimizado do exercício do direito de oposição** — *implementada.*
   A oposição e a sua retirada deixam um evento sem propriedades além de
   `metrics_erased`, na organização pessoal da própria pessoa.
3. **Preservação das preferências de privacidade nos restauros de backups** —
   *implementada.* Repor um backup anterior a uma oposição não reativa a
   recolha nem repõe as métricas de quem se opôs: cada oposição e retoma fica
   também num registo fora da base de dados (identificador, tipo e data) e, depois
   de repor uma cópia da base, `php artisan lapis:usage:reconcile-opt-outs`
   volta a aplicá-las (ver [usage-insights.md](usage-insights.md#repor-uma-cópia-da-base-de-dados)).
   O restauro pessoal («Importar dados») nunca toca na oposição.

**Outros limites, sem decisão:**

4. As contas internas e de teste contam como utilização real até serem
   marcadas à mão.
5. O estado «primeiro passo atingido» fica sem prazo, depois de perder a data.
6. Não existe registo das atividades de tratamento no repositório.
7. A Política de Privacidade menciona «uma ordenação interna das contas pela
   regularidade de utilização». Continua verdadeira (a lista pode ser ordenada
   por dias ativos), mas foi escrita a pensar no ranking; a rever na próxima
   revisão da Política.

## 6. Conclusão proposta

**O interesse legítimo é defensável para este tratamento, incluindo a leitura
por conta, nas condições atuais** — fase de desenvolvimento colaborativo, poucas
contas, todas pessoais, uma pessoa com acesso, dados mínimos, prazos curtos,
sem ranking nem classificação de utilizadores (remoção decidida, por publicar), e oposição efetiva e sem custo.

A leitura por conta é necessária para conhecer quem usa, identificar
dificuldades, recolher opinião e prestar apoio, e para que os totais sejam
fiáveis com poucas contas. O impacto é baixo e as salvaguardas são reais e
verificáveis no código.

A conclusão fica condicionada a três reservas, que esta avaliação não resolve:

- a forma como a informação foi prestada na ativação (3.5);
- a qualificação dos sinais de acompanhamento como definição de perfis;
- a mudança de contexto — abertura a utilizadores sem relação direta com o
  responsável pelo produto, ou a contas institucionais —, que obriga a refazer
  a ponderação.

## 7. Decisões e validação

**Decidido pelo responsável pelo produto a 3 de dezembro de 2026**

1. Manter a recolha de métricas e os indicadores individuais úteis às
   finalidades do ponto 1.
2. Dispensar rankings, pontuações, classificações de utilizadores e mecanismos
   de comparação competitiva.
3. Manter as listas de utilizadores com informação factual, com ordenação e
   filtragem, e os indicadores agregados.
4. Manter as salvaguardas existentes e o direito de oposição.
5. Não enviar uma comunicação extraordinária por email nesta fase.
6. Manter a Política de Privacidade, sem prejuízo de futura revisão.
7. Registar as três melhorias futuras da secção 5.

**Continua por decidir**

1. Marcar as contas internas e de teste.
2. O momento em que esta avaliação é revista por mudança de contexto.

**Para validação jurídica** (nenhuma destas questões fica resolvida pelas
decisões acima)

1. Se o interesse legítimo é fundamento adequado para métricas nominativas com
   sinais por pessoa.
2. Se a informação prestada no instante da ativação, por faixa não bloqueante e
   pela Política, satisfaz os artigos 13.º e 21.º, n.º 4 — tendo em conta que
   não houve comunicação por email —, e que tratamento dar aos dados recolhidos
   desde 16 de outubro.
3. Se os sinais de acompanhamento são definição de perfis (artigo 4.º, ponto 4)
   e que consequências isso tem para a informação.
4. Se é necessária avaliação de impacto (artigo 35.º).
5. Se os prazos de 35 e 180 dias, e o estado sem prazo, são proporcionados.
6. Se a Política deve dizer que as métricas persistem nas cópias de segurança
   depois de uma oposição.

As restantes perguntas e as fontes oficiais consultadas estão em
[usage-insights-decisions.md](usage-insights-decisions.md#para-validação-jurídica-não-respondido-aqui).

## Revisão

A rever quando mudar algum dos factos em que assenta: os tipos de evento, os
prazos de `config/retention.php`, as regras de acesso, o que o painel mostra por
conta — e, em qualquer caso, **quando o serviço deixar a fase de
desenvolvimento colaborativo ou antes de existir a primeira conta
institucional**, o que acontecer primeiro.
