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

| Categoria (modelo) | Quando |
| --- | --- |
| Variação (`variacao`) | há pelo menos 2 momentos; é só a descrição dos valores |
| Tendência ligeira, ascendente ou descendente (`tendencia_ligeira`) | os 2 passos mais recentes (ou mais) no mesmo sentido, **sem** mudança de nível. Não é progresso nem regressão |
| Indícios de progresso (`indicios_progresso`) | um só passo de subida que muda de nível, sem recuperação: há mudança, falta repeti-la |
| Progresso consistente (`progresso_consistente`) | os 2 passos mais recentes (ou mais) sobem, **com** mudança de nível, e não vêm depois de uma descida de nível |
| Estabilidade (`estavel`) | todos os momentos iguais (3 ou mais). No nível positivo diz-se que não significa ausência de progresso; em nível elevado e continuado é aprendizagem consolidada |
| Regressão (`regressao`) | os 2 passos mais recentes (ou mais) descem, **com** mudança de nível |
| Variações nos dois sentidos (`percurso_irregular`) | há subidas e descidas que não sustentam nenhuma das anteriores |

Exemplos numa escala de 1 a 5: 30,0 → 28,3 → 27,7 (sempre no nível 2) é uma tendência ligeira
descendente; 90,0 → 91,2 → 92,5 (sempre no nível 5) é uma tendência ligeira ascendente; 72 → 66 →
60 (do nível 4 para o 3) é uma regressão.

A formulação é a mesma nos dois sentidos («tendência ligeira»); «indícios de progresso» fica para a
mudança de nível ainda não repetida, que não tem equivalente na descida: uma só descida é
variação e, se ficar abaixo do nível positivo, dificuldade atual.

## Recuperação (`recuperacao`)

| Situação | O que se diz |
| --- | --- |
| Descida de nível seguida de 2 ou mais subidas que voltam a mudar de nível, agora no nível positivo | recuperação progressiva; compara com o valor anterior à descida; recomenda acompanhar para confirmar a consolidação |
| Descida de nível seguida de 1 subida que muda de nível, ou último resultado parcial ou em falta | «as evidências recentes ainda não chegam para confirmar a recuperação» |
| Esteve abaixo, está no nível positivo em 2 ou mais momentos, sem descida | dificuldade aparentemente superada |
| Ainda abaixo, mas com 2 ou mais subidas que mudam de nível | em recuperação |

Uma descida dentro do mesmo nível, seguida de subidas, não é uma recuperação: é variação ou
tendência ligeira.

## Dificuldades

| Categoria (modelo) | Quando |
| --- | --- |
| Atual (`dificuldade_atual`) | o resultado mais recente está abaixo do nível positivo, sem momentos seguidos |
| Persistente (`dificuldade_mantida`) | abaixo em momentos seguidos (regra de `TrajectoryReading`) |
| Pontual (`dificuldade_pontual`) | um só resultado abaixo, entre resultados positivos, e os 2 momentos mais recentes no nível positivo |
| Em recuperação, aparentemente superada | ver «Recuperação» |
| Aprendizagem consolidada (`consolidada`) | os 3 momentos mais recentes no nível positivo, completos, sem regressão |

«Dificuldades que se mantêm» só leva as atuais e as persistentes. As recuperadas aparecem em «Em
que progride».

Exemplo: 65 % (setembro), 38 % (outubro), 55 % (novembro), 72 % (dezembro) é uma recuperação
progressiva, com resultado superior ao inicial, a acompanhar para confirmar a consolidação. Não é
uma dificuldade atual.

## O que fundamenta cada conclusão

Cada conclusão indica os elementos de avaliação e as datas, reconstruídos só no ecrã do
professor. Os factos enviados à IA usam referências neutras («Momento 2», «Domínio 1»), sem
títulos, datas, nomes nem texto escrito pelo professor.
