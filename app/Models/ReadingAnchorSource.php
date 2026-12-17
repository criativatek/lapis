<?php

namespace App\Models;

/**
 * De onde vêm os valores de uma âncora de leitura.
 *
 *  - `moment`: de um momento histórico consolidado (`assessment_moments`). Os valores NÃO se
 *    copiam: ficam no conteúdo congelado do momento, que é imutável;
 *  - `live`: de um período lido com os dados de hoje. Nada o congela, por isso os valores dos
 *    alunos da medida ficam guardados na própria âncora.
 */
enum ReadingAnchorSource: string
{
    case Moment = 'moment';
    case Live = 'live';
}
