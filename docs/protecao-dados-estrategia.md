# Proteção dos dados dos alunos e da IA — orientação sobre armazenamento e arquitetura

> **Estado:** orientação de produto aprovada a 2026-12-17. Descreve decisões de arquitetura e o que fica em estudo.
> **Não é aconselhamento jurídico**, e nada do que aqui consta como proposta está implementado. O que depende de
> interpretação jurídica vem marcado **[a validar]**. Avaliação de impacto associada:
> [aipd-dados-alunos.md](aipd-dados-alunos.md). Contexto: [product-direction.md](product-direction.md) §12.

## 1. Decisões aprovadas

1. **Identidade e dado pedagógico habitual ficam centralizados**, como hoje: identidade do aluno em tabela própria,
   cifrada por campo; dados pedagógicos correntes no serviço, com cópias técnicas e exportação pessoal.
2. **O armazenamento exclusivamente local não é a solução geral.** Guardar no navegador ou no dispositivo do
   professor não cria fundamento de licitude (a decisão sobre quem é responsável e com que base trata os dados não
   depende do sítio onde estão), transfere para o utilizador a segurança e as cópias, quebra a colaboração e a
   continuidade entre professores e anos, e a limpeza do navegador implica perda definitiva.
3. **A cifragem no dispositivo para informação clínica fica EM ESTUDO**, não é uma decisão definitiva. A hipótese é
   uma área reservada, separada da ficha, com cifragem por utilizador (o serviço guarda blocos que não consegue ler),
   exclusão absoluta de IA, cópias, pesquisa, correio e colaboração, auditoria só de abertura e eliminação integral.
   Custos conhecidos: perda de acesso à chave é perda de dados; interface e recuperação de chave são complexas.
   Só se avança depois da validação jurídica **[a validar]** e de nova AIPD.
4. **A declaração contextual de responsabilidade profissional é uma medida complementar, sem efeitos jurídicos
   próprios.** Serve para informar o professor no momento certo, documentar que foi informado e assumiu o dever de
   sigilo e a necessidade do tratamento, e travar o uso casual de campos sensíveis. **Não** fornece fundamento de
   licitude nem a condição do art. 9.º, n.º 2, nem desloca para o utilizador as obrigações do Lapispro enquanto
   prestador. Desenho proposto: curta, contextual, versionada, com registo (quem, quando, versão, contexto; sem
   conteúdo), reaceitação periódica, e recusa que só impede abrir a área reservada, nunca o trabalho corrente.
5. **A proteção da IA decorre da arquitetura, não de aviso ao utilizador.** Uma só porta, lista de campos permitidos,
   letras efémeras no lugar de nomes, barreira de texto livre com falha fechada, registo sem conteúdo. A informação
   clínica e o módulo de Educação Especial ficam fora de qualquer contexto de IA **por construção**; a proposta é tornar
   esta exclusão verificável por um teste de arquitetura.
6. **Generalização ou exclusão automática das designações de medidas.** As designações de catálogo de medidas
   (por exemplo, apoio psicopedagógico) revelam indiretamente uma necessidade educativa. Passam a ser generalizadas
   (p. ex. «medida de apoio») ou excluídas do que é enviado a um fornecedor de IA, sem depender de escolha do utilizador.
   Os alunos com necessidades educativas **não** são excluídos da análise pedagógica: entram com o que entra qualquer
   aluno (letra, nível e movimento); o que se exclui é o conteúdo clínico e o texto livre sobre eles. **Por
   implementar.**

## 2. Alternativas consideradas

| Opção | Segurança | Enquadramento jurídico | Colaboração e recuperação | Custo |
|---|---|---|---|---|
| A. Centralizado e cifrado (hoje) | boa; o operador tecnicamente pode ler com a chave da aplicação | obrigações plenas do prestador | ótimas | feito |
| B. Só local | boa contra o serviço, fraca contra perda ou partilha do dispositivo | não resolve o fundamento; a IA continua a ser tratamento | quebra colaboração e continuidade; perda definitiva possível | médio; cria um segundo produto |
| C. Híbrido por natureza do dado | proporcional a cada classe | permite tratar diferente o que é diferente | mantém-se para o pedagógico | médio |
| D. Cifragem no dispositivo com sincronização cifrada | forte | melhora a posição do prestador (não acede ao conteúdo), mas não cria fundamento | depende da guarda da chave | alto |
| E. Reforçar a separação identidade/restante | boa | ajuda à minimização | neutra | baixo |

Orientação: **manter A com E**, e estudar **C com D** só para a informação clínica, se e quando for admissível.

## 3. Melhorias imediatas previstas

Todas dentro do âmbito aprovado e sem alterar o produto. **Estado:** em produção desde a 0.293.0 — o teste de
arquitetura e a generalização/exclusão das designações de medidas enviadas à IA, e o reforço da barreira de texto
livre; desenvolvida mas ainda não publicada — a cifra do texto livre; as restantes estão apenas previstas.

- cifrar o texto livre das medidas, das suas revisões e dos registos pedagógicos ainda em claro (**desenvolvido, ainda não
  publicado**; ver [educacao-especial-arquitetura.md](educacao-especial-arquitetura.md) §6);
- teste de arquitetura que impeça modelos de Educação Especial, acompanhamento, objetivos e colaboração de entrarem em
  contextos de IA;
- generalização das designações de medidas enviadas à IA (ponto 6 acima);
- pré-visualização, antes do envio, do que sai para o fornecedor de IA nas capacidades com texto livre;
- procedimento ensaiado de rotação da chave da aplicação e do índice cego;
- opção de cifrar os relatórios no ficheiro de exportação;
- verificação da irreversibilidade dos mecanismos de anonimização.

## 4. Condições mínimas para o uso em contas individuais

1. Clarificação **[a validar]** do papel do Lapispro e do fundamento do tratamento numa conta individual.
2. Termos e política que descrevam o tratamento e o dever de sigilo.
3. Declaração contextual nos pontos sensíveis, com registo.
4. Minimização desde a conceção: só a identidade necessária; iniciais por omissão na colaboração; sem campo clínico.
5. IA sem categorias especiais e sem identificadores diretos.
6. Eliminação e fim de conservação definidos.
7. Canal para denúncia de uso indevido e exercício de direitos (via suporte).
8. A adesão institucional é um reforço opcional, não uma condição do uso corrente.

## 5. O que continua por validar

Papel do Lapispro em contas individuais; fundamento de licitude e condição do art. 9.º, n.º 2; operacionalização do
art. 29.º da Lei n.º 58/2019; necessidade e conteúdo da AIPD e eventual consulta prévia (art. 36.º); enquadramento da
IA no Regulamento da IA. Enquanto não houver conclusão, mantém-se a regra operacional: **não escrever diagnósticos nos
campos comuns** e não disponibilizar registo de informação clínica.
