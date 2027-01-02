# Análise individual — critérios pedagógicos

Regras com que o Lapispro lê os resultados de um aluno em «Analisar evolução com IA». São
determinísticas (`LearningTrajectory`, `ClaimTemplate`) e testadas caso a caso
(`tests/Unit/Ai/LearningTrajectoryTest.php`). A IA não calcula nem decide categorias: escolhe
entre as que os factos sustentam.

## Princípios

- **Não há limiar percentual universal.** Nenhum número de pontos ou percentagem decide se há
  progresso, regressão ou dificuldade.
- **O critério de magnitude é a escala do professor**, a que o perfil tem configurada: uma mudança
  conta quando o resultado passa para outro nível das bandas da escala (por exemplo, do nível 4
  para o 3) ou atravessa o nível positivo. Numa escala sem bandas com níveis, só a passagem do
  nível positivo conta; se a escala não permitir sequer saber o nível positivo, não há progresso
  consistente, regressão nem recuperação, só variação e tendência.
- Contam ainda o número de momentos comparáveis, o sentido repetido entre momentos e a recência.
- Uma variação diz-se com os valores («de 65,0 % para 66,3 %: variação de 1,3 pontos
  percentuais»), sem juízo.

## O que entra na conta

| Dimensão das evidências | Como é considerada |
| --- | --- |
| Quantidade | número de momentos comparáveis com resultado |
| Comparabilidade | momentos não comparáveis (outros critérios, outra escala) ficam fora |
| Qualidade | cobertura parcial ou falta de resultado no momento mais recente impedem confirmar uma recuperação ou uma consolidação |
| Distribuição temporal | as regras olham para os passos e momentos mais recentes, por ordem |
| Complexidade | **não é considerada**: a aplicação não regista a complexidade das questões |

## Constantes (quantidade de evidência, não tamanho da mudança)

| Constante | Valor | Porquê |
| --- | --- | --- |
| `STEPS_FOR_A_DIRECTION` | 2 | um passo é uma comparação; dois seguidos no mesmo sentido são uma direção (os três momentos que a aplicação já exige para uma tendência) |
| `MOMENTS_TO_CONFIRM_A_RECOVERY` | 2 | um regresso ao nível positivo visto uma vez pode ser daquele dia |
| `MOMENTS_FOR_CONSOLIDATION` | 3 | os mesmos três momentos de uma tendência |

## Categorias de evolução

| Categoria (modelo) | Quando | O que se diz |
| --- | --- | --- |
| Variação (`variacao`) | 2 ou mais momentos | os valores, «mais/menos N pontos»; se subiu e desceu, todos os valores; se mudou de nível, «passou do nível 4 para o nível 3» |
| Sentido repetido (`sentido_repetido`) | os 2 passos mais recentes (ou mais) no mesmo sentido, sem passar para outro nível | «desceu nos 2 últimos momentos, sem mudar de nível: 30,0 % → 27,7 % (menos 2,3 pontos)»; sem níveis na escala, a mesma frase sem «sem mudar de nível» |
| Indícios de progresso (`indicios_progresso`) | um só passo de subida para outro nível, sem recuperação | o passo que subiu; ainda é cedo para falar de progresso |
| Progresso consistente (`progresso_consistente`) | os 2 passos mais recentes (ou mais) sobem, com mudança de nível, e não vêm depois de uma descida de nível | «progresso consistente: subiu nos 2 últimos momentos…» |
| Regressão (`regressao`) | os 2 passos mais recentes (ou mais) descem, com mudança de nível | «regressão: desceu nos 2 últimos momentos…»; sem resultado no momento mais recente, acrescenta que falta evidência recente |
| Estabilidade (`estavel`) | todos os momentos iguais (3 ou mais) | no nível positivo, que não significa ausência de progresso |
| Variações nos dois sentidos (`percurso_irregular`) | subidas e descidas que não sustentam nenhuma das anteriores | só em «O que consolidar» se for uma dificuldade |

Não se usa «ligeira» nem outro juízo sobre o tamanho: diz-se o que aconteceu e os valores.

## Recuperação (`recuperacao`)

| Situação | O que se diz | Onde |
| --- | --- | --- |
| Descida de nível seguida de 2 ou mais subidas que voltam a mudar de nível, agora no nível positivo | «desceu e recuperou nos N momentos seguintes (…)», comparado com o valor anterior à descida; convém continuar a acompanhar | «Em que progride» |
| Descida de nível seguida de 1 subida de nível, ou resultado recente parcial ou em falta | «desceu e voltou a subir (…). Ainda é cedo para confirmar a recuperação» | só na Síntese |
| Esteve abaixo, no nível positivo em 2 ou mais momentos, sem descida nem último passo a descer | «esteve abaixo do nível positivo e está nele nos N momentos mais recentes» | «Em que progride» |
| Esteve abaixo, no nível positivo mas por confirmar | ainda é cedo para confirmar a recuperação | só na Síntese |
| Ainda abaixo, com 2 ou mais subidas que mudam de nível | continua abaixo do nível positivo | só na Síntese |

Uma descida dentro do mesmo nível, seguida de subidas, não é uma recuperação.

## Dificuldades

| Categoria (modelo) | Quando |
| --- | --- |
| Atual (`dificuldade_atual`) | o resultado mais recente está abaixo do nível positivo, sem momentos seguidos. Um elemento ou uma aprendizagem só contam se forem do momento mais recente. Sem resultado no momento mais recente, diz-se que falta evidência recente |
| Persistente (`dificuldade_mantida`) | abaixo em momentos seguidos (regra de `TrajectoryReading`) |
| Pontual (`dificuldade_pontual`) | um só resultado abaixo, entre resultados positivos, e os 2 momentos mais recentes no nível positivo |
| Aprendizagem consolidada (`consolidada`) | os 3 momentos mais recentes no nível positivo, completos, sem regressão e sem descida de nível no último passo |

«Dificuldades atuais» leva as atuais e as persistentes. «O que consolidar» só leva dificuldades
(resultado mais recente abaixo do nível positivo, ou regressão); um elemento de avaliação de um
momento anterior não entra. Nenhuma das duas secções tem limite de linhas. O que a síntese disser
sobre uma dificuldade é copiado para a sua secção.

Exemplo (`tests/Fixtures/ai/recovery-pattern-set-out-nov-dez.php`): 65 % (setembro), 38 %
(outubro), 55 % (novembro), 72 % (dezembro) é uma recuperação, com resultado acima do anterior à
descida, a continuar a acompanhar. Não é uma dificuldade atual.

## Casos em aberto

Descrevem o que a aplicação faz hoje. Não são decisões.

| Caso | Comportamento atual |
| --- | --- |
| Escalas «0 a 20» e «Percentagem», sem bandas | não há nível positivo nem níveis conhecidos: só há variação, sentido repetido e estabilidade; não se fala de dificuldades, progresso consistente, regressão, recuperação ou consolidação |
| Recuperação dentro de um nível largo (por exemplo 68 → 51 → 67, sempre no nível 3) | não é contada como recuperação; aparece como variação |
| Queda grande num só passo | é variação com os valores; diz-se a passagem de nível, se houver, e é dificuldade atual se ficar abaixo do nível positivo. Não é regressão |
| Pausas (60 → 55 → 55 → 50) | um momento igual interrompe o sentido repetido |
| «Consolidada» com 50 → 50 → 50 | conta como consolidada: três momentos no nível positivo |
| Cobertura parcial | impede confirmar uma recuperação, uma dificuldade pontual e uma consolidação; não impede progresso consistente, regressão, sentido repetido nem dificuldade atual |

## O que fundamenta cada conclusão

Cada conclusão indica os elementos de avaliação e as datas, reconstruídos só no ecrã do
professor. Os factos enviados à IA usam referências neutras («Momento 2», «Domínio 1»), sem
títulos, datas, nomes nem texto escrito pelo professor.
