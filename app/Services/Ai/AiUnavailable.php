<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * There is no engine to ask.
 *
 * DISTINCT FROM AiRequestFailed, and the distinction matters to the person
 * reading the screen: «failed» means try again, «unavailable» means this
 * installation has not turned the feature on and clicking will never help.
 *
 * IT NOW CARRIES A REASON, for the same purpose `AiRequestFailed::category()`
 * carries one: the screen needs a sentence, and `ai_usage_events` needs a word
 * it can group by. `plan` and `provider` are the two that matter and they are
 * NOT the same problem — a Base school is being offered an upgrade, a Pro school
 * with no engine configured is waiting on whoever administers the installation,
 * and telling one that it is the other wastes everybody's afternoon (§41).
 */
class AiUnavailable extends RuntimeException
{
    protected function __construct(
        string $message,
        protected string $publicMessage,
        protected string $reason,
    ) {
        parent::__construct($message);
    }

    public static function notConfigured(): self
    {
        return new self(
            'No writing assistant is configured for this installation.',
            'O apoio à redação não está configurado nesta instalação.',
            'provider',
        );
    }

    /**
     * The installation has an engine; this organization's plan does not include
     * the capability being asked for.
     */
    public static function notEntitled(string $capability): self
    {
        return new self(
            "The current plan does not include the [{$capability}] capability.",
            'Esta funcionalidade não está incluída no plano atual.',
            'plan',
        );
    }

    /**
     * The administration workspace cannot be used. Nothing else is used in its
     * place: not the production credential, not the regular budget.
     */
    public static function administrationCredential(): self
    {
        return new self(
            'The administration AI credential is unavailable or was rejected.',
            'A credencial de administração da inteligência artificial não está disponível. Não foi usada a credencial de produção nem o orçamento dos restantes utilizadores.',
            'provider',
        );
    }

    public const SUPPORT_SESSION = 'support_session';

    /** A technician inside an exempt account: see `AiExemptAccounts::isInSupportSession()`. */
    public static function supportSession(): self
    {
        return new self(
            'AI is not used in a support session on an exempt account.',
            'Numa sessão de apoio técnico nesta conta, a inteligência artificial não pode ser usada: a conta tem um regime próprio, que só a própria pessoa utiliza. Nenhum pedido foi enviado.',
            self::SUPPORT_SESSION,
        );
    }

    /** A funcionalidade está desligada no backoffice. */
    public static function featureOff(): self
    {
        return new self(
            'This AI feature is switched off.',
            'Esta funcionalidade de inteligência artificial não está ativada.',
            'off',
        );
    }

    /** Excluída no código (`AiExclusions`): não há quem a possa ligar. */
    public static function excluded(): self
    {
        return new self(
            'This content is excluded from AI processing.',
            'A inteligência artificial não está disponível para este conteúdo.',
            'excluded',
        );
    }

    public function publicMessage(): string
    {
        return $this->publicMessage;
    }

    /** `plan`, `provider`, `off` or `excluded`. */
    public function reason(): string
    {
        return $this->reason;
    }
}
