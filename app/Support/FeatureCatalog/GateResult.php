<?php

namespace App\Support\FeatureCatalog;

use Carbon\CarbonImmutable;

/**
 * O que uma condição do catálogo diz agora. A frase é a que o administrador lê: diz se está
 * ligado, definido ou em vigor, e NUNCA o valor de configuração (só datas de entrada em vigor e de
 * fim de experimentação, que o próprio produto já publica).
 */
final class GateResult
{
    public const PASS = 'pass';

    public const CLOSED = 'closed';

    public const SCHEDULED = 'scheduled';

    public const BLOCKED = 'blocked';

    public const UNKNOWN = 'unknown';

    /**
     * @param  list<string>|null  $plans  chaves dos planos que incluem o módulo, quando a condição é um módulo
     */
    public function __construct(
        public readonly string $status,
        public readonly string $sentence,
        public readonly ?CarbonImmutable $from = null,
        public readonly ?string $audience = null,
        public readonly ?array $plans = null,
        /** Se é um interruptor ligado (serve para detetar «ligada, mas…»). */
        public readonly bool $switchedOn = false,
        /** Se é uma exigência de uma só ação, a acrescentar à explicação. */
        public readonly bool $note = false,
    ) {}
}
