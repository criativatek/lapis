<?php

namespace App\Support\HigherEducation;

use App\Support\Legal\PrivacyVersion;

/**
 * A chave que protege tudo o que é novo do ensino superior para os professores (preferência,
 * primeiro acesso, alternador, ativação autónoma, limite próprio). DESLIGADA por omissão: a
 * aplicação comporta-se exatamente como antes.
 *
 * SÓ COM OS TEXTOS EM VIGOR. Ligar a chave não basta: a ativação autónoma e o que dela depende só
 * existem depois de a versão dos documentos que descreve o ensino superior ter entrado em vigor
 * (`PrivacyVersion::describesHigherEducation()`). Antes disso — chave ligada e data futura, sem
 * data, ou sem textos — tudo se comporta como com a chave desligada. Falha fechada: a ordem pela
 * qual se liga a chave e se define a data deixa de importar.
 *
 * NÃO TOCA NAS CONCESSÕES. O acesso que a plataforma atribui a uma organização (concessão ou
 * exceção de módulo) não passa por aqui e não depende desta data.
 */
final class SelfService
{
    public static function enabled(): bool
    {
        return self::switchedOn() && PrivacyVersion::describesHigherEducation();
    }

    /** Só a chave, sem a data legal: para quem tem de dizer porque é que a autoativação ainda não abriu. */
    public static function switchedOn(): bool
    {
        return config('lapis.higher_education.self_service_enabled') === true;
    }
}
