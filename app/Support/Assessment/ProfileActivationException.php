<?php

namespace App\Support\Assessment;

use RuntimeException;

/**
 * Thrown when a draft profile version fails the checks required to activate
 * (§10.3: "um perfil só pode ser ativado se passar todas as validações").
 */
class ProfileActivationException extends RuntimeException
{
    /**
     * Código estável da causa, para o cliente escolher a dica certa sem ler a
     * mensagem (que é texto e pode mudar). Não altera a mensagem nem o fluxo.
     */
    public const NO_DOMAINS = 'no_domains';

    public const WEIGHTS_MUST_TOTAL_100 = 'weights_must_total_100';

    public const NOT_A_DRAFT = 'not_a_draft';

    public const UNSUPPORTED_RULE = 'unsupported_rule';

    final public function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    public static function noDomains(): self
    {
        return new self(__('O perfil precisa de pelo menos um domínio para ser disponibilizado.'), self::NO_DOMAINS);
    }

    public static function weightsMustTotal100(string $actual): self
    {
        return new self(__('A soma das ponderações dos domínios tem de ser 100%. Total atual: :total%.', ['total' => $actual]), self::WEIGHTS_MUST_TOTAL_100);
    }

    public static function notADraft(): self
    {
        return new self(__('Só uma versão em preparação pode ser tornada disponível.'), self::NOT_A_DRAFT);
    }

    /**
     * A regra existe na coluna mas o motor não a cumpre.
     *
     * Recusar é a única resposta honesta: implementar o modo seria decidir uma
     * regra pedagógica por conta própria (§1), e deixar ativar seria calcular
     * por uma regra dizendo ao professor que se calculou por outra.
     */
    public static function unsupportedRule(string $field, string $value, string $supported): self
    {
        return new self(__(
            'A regra «:field = :value» ainda não está implementada no cálculo, por isso o perfil não pode ser disponibilizado com ela. Neste momento o motor só cumpre «:supported». Fale connosco se precisa desta regra.',
            ['field' => $field, 'value' => $value, 'supported' => $supported],
        ), self::UNSUPPORTED_RULE);
    }
}
