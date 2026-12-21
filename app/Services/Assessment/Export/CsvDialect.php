<?php

namespace App\Services\Assessment\Export;

/**
 * Como o CSV da pauta separa campos e casas decimais.
 *
 * O Excel em português usa «;» como separador de campos e «,» como separador
 * decimal; um CSV com vírgulas e pontos abre-se numa só coluna. O dialeto
 * português é por isso o de omissão. O convencional (vírgula e ponto) continua
 * disponível para outras ferramentas. SÓ A FORMATAÇÃO MUDA — nunca os valores.
 */
enum CsvDialect: string
{
    case Portuguese = 'portugues';
    case Conventional = 'convencional';

    public static function fromQuery(?string $value): self
    {
        return $value === self::Conventional->value ? self::Conventional : self::Portuguese;
    }

    public function delimiter(): string
    {
        return $this === self::Portuguese ? ';' : ',';
    }

    public function decimalSeparator(): string
    {
        return $this === self::Portuguese ? ',' : '.';
    }
}
