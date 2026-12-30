<?php

namespace App\Support\ExperimentalAreas;

use App\Models\CapabilityGrant;
use App\Models\Organization;
use App\Support\Legal\PrivacyVersion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Uma ÁREA EXPERIMENTAL: um módulo especializado que se experimenta por uma concessão temporária
 * (`CapabilityGrant`, ADR-0015) com uma data comum de fim, sem plano novo, sem consumir o período
 * experimental do Pro e sem tocar em subscrições.
 *
 * A configuração vive em `lapis.experimental_areas.<chave>` e lê-se a cada pedido, como a do
 * Ensino Superior. Tudo começa DESLIGADO: sem modo de ativação, ou sem data, a área está fechada.
 *
 * O que distingue as concessões de uma área das outras (manuais, códigos, Superior) é o `reason`
 * fixo, gravado pela ação que as cria — o mesmo mecanismo do Superior. Não há `source` novo: a
 * coluna tem uma CHECK constraint (`voucher`/`direct`).
 *
 * Instâncias só através de `ExperimentalAreas`.
 */
final class ExperimentalArea
{
    /** Ninguém ativa; a área comporta-se como hoje. */
    public const OFF = 'off';

    /** O professor pede; a plataforma concede. */
    public const REQUEST = 'request';

    /** O próprio professor ativa. */
    public const SELF_SERVICE = 'self_service';

    public function __construct(
        private readonly string $moduleKey,
        private readonly string $grantReason,
    ) {}

    /** A chave da área, que é também a chave do módulo que ela abre. */
    public function key(): string
    {
        return $this->moduleKey;
    }

    public function moduleKey(): string
    {
        return $this->moduleKey;
    }

    /** O motivo gravado nas concessões desta área (e só nelas). */
    public function grantReason(): string
    {
        return $this->grantReason;
    }

    /** O modo de ativação configurado. Um valor desconhecido ou ausente vale `off`. */
    public function activation(): string
    {
        $value = config("lapis.experimental_areas.{$this->moduleKey}.activation");

        return in_array($value, [self::REQUEST, self::SELF_SERVICE], true) ? $value : self::OFF;
    }

    /**
     * O fim da experimentação: o último dia configurado, até ao fim desse dia no fuso dado, devolvido
     * no fuso da aplicação. Sem data, ou com uma data passada ou ilegível, não há fim — e a área está
     * fechada: não se inventa uma validade.
     */
    public function endsAt(string $timezone): ?CarbonImmutable
    {
        $end = $this->configuredEnd($timezone);

        return $end === null || $end->isPast() ? null : $end;
    }

    /**
     * O fim configurado, mesmo que já tenha passado: serve só para DIZER quando a experimentação
     * terminou («A experimentação terminou em…»), nunca para conceder ou aceitar — para isso há
     * `endsAt()`. Sem data, ou ilegível, nada.
     */
    public function configuredEnd(string $timezone): ?CarbonImmutable
    {
        $value = config("lapis.experimental_areas.{$this->moduleKey}.until");

        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value, $timezone)?->endOfDay()->setTimezone((string) config('app.timezone'));
    }

    /** Se a data de fim configurada já passou: a experimentação terminou, seja qual for o modo. */
    public function hasEnded(string $timezone): bool
    {
        return $this->configuredEnd($timezone)?->isPast() ?? false;
    }

    /**
     * Se a área aceita adesões agora: um modo ligado, uma data de fim no futuro E o texto legal que a
     * descreve já em vigor (`legalTextInForce()`). Sem esse texto a área está fechada em todas as
     * superfícies — site, pedido, condições, aprovação e ativação autónoma —, porque as condições
     * remetem para a Política em vigor e esta ainda não a descreveria.
     */
    public function isOpen(string $timezone): bool
    {
        return $this->activation() !== self::OFF && $this->endsAt($timezone) !== null && $this->legalTextInForce();
    }

    /**
     * Se a versão dos documentos legais que descreve esta área já está em vigor. Na Educação Especial
     * e Inclusão é a data `lapis.legal.special_education_effective_from` alcançada
     * (`PrivacyVersion::describesSpecialEducation()`). Uma área sem texto legal declarado aqui conta
     * como não descrita, e por isso fechada: abrir uma área nova obriga a dizer que texto a cobre.
     */
    public function legalTextInForce(): bool
    {
        return match ($this->moduleKey) {
            ExperimentalAreas::ACCOMPANIMENT => PrivacyVersion::describesSpecialEducation(),
            default => false,
        };
    }

    /**
     * As concessões desta área numa organização (todas: em vigor, terminadas e revogadas): o motivo
     * fixo da área E o módulo da área. Um motivo igual numa concessão de outro módulo não conta.
     *
     * @return Builder<CapabilityGrant>
     */
    public function grantsOf(Organization|int $organization): Builder
    {
        return CapabilityGrant::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization instanceof Organization ? $organization->getKey() : $organization)
            ->where('reason', $this->grantReason)
            ->whereHas('modules', fn ($query) => $query->where('key', $this->moduleKey));
    }

    /** Se existe alguma concessão desta área, em qualquer organização e em qualquer estado. */
    public function hasAnyGrant(): bool
    {
        return CapabilityGrant::query()
            ->withoutGlobalScope('organization')
            ->where('reason', $this->grantReason)
            ->exists();
    }

    /** Se a organização tem agora uma concessão desta área em vigor. */
    public function hasGrantInForce(Organization $organization): bool
    {
        return $this->grantsOf($organization)
            ->whereNull('revoked_at')
            ->where('starts_at', '<=', now())
            ->where('expires_at', '>', now())
            ->exists();
    }

    /**
     * Se a organização tem uma concessão desta área que terminou pela data e não foi revogada. Uma
     * revogação termina tudo: a ação revoga todas as concessões da área da organização.
     */
    public function hasExpiredGrant(Organization $organization): bool
    {
        return $this->grantsOf($organization)
            ->whereNull('revoked_at')
            ->where('expires_at', '<=', now())
            ->exists();
    }

    /**
     * Se a experimentação desta organização TERMINOU pelo fim da data (e não por revogação), sem outra
     * concessão da área em vigor. É o que mantém a área em consulta e exportação em vez de a fechar a
     * quem lá tem trabalho.
     */
    public function endedFor(Organization $organization): bool
    {
        return $this->hasExpiredGrant($organization) && ! $this->hasGrantInForce($organization);
    }
}
