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
     * The configured vendor is approved but not yet identified by the list of
     * subprocessors in force (`AiProviderListing`). Nothing was sent, with either
     * credential: it is not a fault of the administration credential.
     */
    public static function notListed(): self
    {
        return new self(
            'The configured AI vendor is not yet on the list of subprocessors in force.',
            'O fornecedor de inteligência artificial ainda não consta da lista de subcontratantes em vigor. Nenhum pedido foi enviado.',
            'provider_not_listed',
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

    /** A IA foi desligada nesta organização, a pedido dela (`SwitchOrganizationAi`). */
    public const ORGANIZATION_OFF = 'organization_off';

    /**
     * Desligada a pedido da organização: não é falta de plano, e dizê-lo levaria
     * a uma compra que não resolve nada. O registo de uso continua a dizer
     * `not_entitled`.
     */
    public static function organizationOff(string $capability): self
    {
        return new self(
            "AI is switched off for this organization, at its request [{$capability}].",
            self::ORGANIZATION_OFF_SENTENCE,
            self::ORGANIZATION_OFF,
        );
    }

    public const ORGANIZATION_OFF_SENTENCE = 'A IA está desligada nesta organização, a pedido.';

    /** A support technician inside any account: see `AiGateway::refuseSupportSession()`. */
    public static function supportSession(): self
    {
        return new self(
            'AI is not used in a support session.',
            'Numa sessão de suporte técnico, a inteligência artificial não é utilizada. Nenhum pedido foi enviado.',
            self::SUPPORT_SESSION,
        );
    }

    /**
     * A via PESSOAL não pode ser usada (ADR-0024). Nunca se passa para a
     * plataforma: a pessoa é informada e decide.
     */
    public static function personal(string $reason): self
    {
        return new self(
            "The personal AI connection cannot be used: {$reason}.",
            self::personalSentence($reason) ?? 'A sua ligação pessoal de IA não pode ser usada neste momento.',
            $reason,
        );
    }

    /** A frase de um motivo da via pessoal, ou null quando o motivo não é dela. */
    public static function personalSentence(?string $reason): ?string
    {
        return match ($reason) {
            'personal_preference_unavailable' => 'A sua preferência é usar a sua conta OpenRouter, que não está disponível aqui. Pode mudar a preferência em A minha conta › Inteligência Artificial.',
            'personal_disabled' => 'A ligação pessoal a um fornecedor de IA não está disponível neste momento. O pedido não foi enviado nem passou para a IA da plataforma.',
            'personal_not_entitled' => 'O plano atual não inclui a ligação pessoal a um fornecedor de IA.',
            'personal_off_by_organization' => 'A sua organização não permite ligações pessoais de IA.',
            // Não é da via pessoal, mas é uma frase que todos os ecrãs de IA mostram
            // tal e qual, antes das suas próprias.
            self::ORGANIZATION_OFF => self::ORGANIZATION_OFF_SENTENCE,
            'data_policy' => 'A inteligência artificial não está disponível para este conteúdo.',
            'connection_invalid' => 'A sua ligação pessoal de IA não pode ser usada. Volte a ligá-la na sua conta. O pedido não passou para a IA da plataforma.',
            'personal_cap_reached' => 'Atingiu o limite mensal que definiu para a sua ligação pessoal de IA. Pode alterá-lo na sua conta.',
            'personal_busy' => 'Há outro pedido em curso com a sua ligação pessoal. Aguarde que termine.',
            'provider_not_approved' => 'O modelo ou fornecedor da sua ligação pessoal já não está aprovado. Escolha outro na sua conta.',
            default => null,
        };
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

    /** `plan`, `provider`, `off`, `excluded`, `support_session` ou um motivo da via pessoal. */
    public function reason(): string
    {
        return $this->reason;
    }
}
