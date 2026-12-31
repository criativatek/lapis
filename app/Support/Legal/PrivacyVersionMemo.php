<?php

namespace App\Support\Legal;

use Carbon\CarbonImmutable;

/**
 * A memória de PrivacyVersion para um pedido ou um job. Registada como
 * `scoped` (AppServiceProvider): o contentor esquece-a entre jobs de um worker,
 * e cada pedido começa com uma nova.
 */
final class PrivacyVersionMemo
{
    public bool $resolved = false;

    public ?CarbonImmutable $activatedAt = null;

    /** A data da Educação Especial recusada já ficou no registo neste pedido ou job (PrivacyVersion::specialEducationAt). */
    public bool $specialEducationRefusalLogged = false;

    /** A data da versão dos Termos com a declaração recusada já ficou no registo neste pedido ou job (PrivacyVersion::termsResponsibilityDate). */
    public bool $termsResponsibilityRefusalLogged = false;

    /** A data dos textos da inteligência artificial recusada já ficou no registo neste pedido ou job (PrivacyVersion::aiTextsAt). */
    public bool $aiTextsRefusalLogged = false;
}
