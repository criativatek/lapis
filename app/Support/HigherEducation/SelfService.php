<?php

namespace App\Support\HigherEducation;

/**
 * A chave que protege tudo o que é novo do ensino superior para os professores (preferência,
 * primeiro acesso, alternador, ativação autónoma, limite próprio). DESLIGADA por omissão: a
 * aplicação comporta-se exatamente como antes.
 */
final class SelfService
{
    public static function enabled(): bool
    {
        return config('lapis.higher_education.self_service_enabled') === true;
    }
}
