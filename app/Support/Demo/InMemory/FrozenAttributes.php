<?php

namespace App\Support\Demo\InMemory;

/**
 * Um modelo da demonstração cujos atributos JÁ PASSARAM pelos casts do modelo
 * real e ficam guardados com esse valor final.
 *
 * PORQUÊ. Os serviços da pauta leem os mesmos atributos centenas de vezes por
 * recálculo (a cotação de cada item, a data de cada elemento, as bandas de cada
 * nível…), e cada leitura de um modelo normal volta a correr o cast: um decimal
 * pelo BigDecimal, uma data pelo Carbon. Numa turma de 24 alunos isso eram dois
 * terços do tempo do pedido. Aqui o cast do MODELO REAL corre UMA vez por
 * atributo (`InMemoryModels`), e as leituras seguintes devolvem esse mesmo valor.
 *
 * O valor é exatamente o que o modelo real devolveria («40.0000», a data à
 * meia-noite, o enum do estado): é o próprio cast que o produz. Estes modelos
 * nunca são gravados nem lidos da base de dados.
 */
trait FrozenAttributes
{
    /**
     * Sem casts: os atributos já são os valores finais.
     *
     * @return array<string, mixed>
     */
    public function getCasts()
    {
        return [];
    }
}
