<?php

namespace App\Services\Ai\Personal;

use App\Events\AiPersonalConnectionChanged;
use App\Models\AiPersonalConnection;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * O ciclo de vida das ligações pessoais: ligar, verificar, desligar, invalidar e
 * suspender. Cada passo é anunciado por `AiPersonalConnectionChanged`, que a
 * auditoria escuta: o núcleo de IA não depende dela.
 */
class PersonalConnections
{
    public function __construct(
        protected OpenRouterAccountClient $account,
        protected PersonalAi $personal,
    ) {}

    /**
     * Troca o código, confirma que a chave funciona e só então a guarda. A
     * ligação anterior é desligada na mesma transação.
     *
     * @throws PersonalConnectionFailed
     */
    public function connect(User $user, #[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier): AiPersonalConnection
    {
        ['key' => $key, 'userId' => $reference] = $this->account->exchange($code, $verifier);

        try {
            $this->account->keyStatus($key);
        } catch (PersonalConnectionFailed) {
            // A troca já criou a chave na conta do professor: diz-se e dá-se o caminho.
            throw PersonalConnectionFailed::orphanKey(OpenRouterEndpoints::KEY_PAGE.hash('sha256', $key));
        }

        $connection = DB::transaction(function () use ($user, $key, $reference): AiPersonalConnection {
            User::query()->whereKey($user->getKey())->lockForUpdate()->first();

            $previous = AiPersonalConnection::currentFor($user);
            $this->revokeAll($user, 'replaced');

            return AiPersonalConnection::create([
                'user_id' => $user->getKey(),
                'provider' => AiPersonalConnection::PROVIDER_OPENROUTER,
                'status' => AiPersonalConnection::ACTIVE,
                'credential' => $key,
                'credential_fingerprint' => hash('sha256', $key),
                'credential_hint' => mb_substr($key, -4),
                'provider_account_ref' => $reference,
                'default_model' => $previous?->default_model,
                // Escolha explícita: uma substituição mantém a que já estava feita.
                'is_default_funding' => $previous !== null && $previous->is_default_funding,
                'personal_monthly_cap_micros' => $previous?->personal_monthly_cap_micros,
                'catalogue_version' => $this->personal->catalogueVersion(),
                'connected_at' => now(),
                'last_verified_at' => now(),
            ]);
        });

        $this->record('ai_connection.connected', $connection, $user, 'Ligação pessoal de IA criada.');

        return $connection;
    }

    /**
     * Confirma a ligação sem consumo pago.
     *
     * @return array{limit: float|null, limitRemaining: float|null, usage: float|null, missingModels: list<string>}
     *
     * @throws PersonalConnectionFailed
     */
    public function verify(User $user, AiPersonalConnection $connection): array
    {
        $key = (string) $connection->credential;

        if ($key === '') {
            throw PersonalConnectionFailed::rejected();
        }

        try {
            $status = $this->account->keyStatus($key);
            $available = $this->account->models($key);
        } catch (PersonalConnectionFailed $exception) {
            if ($exception->reason === 'rejected') {
                $this->markInvalid($connection, $user);
            }

            throw $exception;
        }

        // Escritas condicionais: uma ligação desligada entretanto não volta, e uma
        // suspensão por incidente não se levanta com uma verificação.
        AiPersonalConnection::query()->whereKey($connection->getKey())
            ->where('status', '!=', AiPersonalConnection::REVOKED)
            ->update(['last_verified_at' => now()]);
        AiPersonalConnection::query()->whereKey($connection->getKey())
            ->where('status', AiPersonalConnection::INVALID)
            ->update(['status' => AiPersonalConnection::ACTIVE]);
        $this->record('ai_connection.verified', $connection, $user, 'Ligação pessoal de IA verificada.');

        return [...$status, 'missingModels' => array_values(array_diff(array_keys($this->personal->models()), $available))];
    }

    /** Apaga o segredo, definitivamente. A chave no fornecedor só o professor a apaga lá. */
    public function disconnect(User $user): void
    {
        $connection = DB::transaction(function () use ($user): ?AiPersonalConnection {
            User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            $current = AiPersonalConnection::currentFor($user);
            $this->revokeAll($user, 'disconnected');

            return $current;
        });

        if ($connection !== null) {
            $this->record('ai_connection.revoked', $connection, $user, 'Ligação pessoal de IA desligada e chave apagada.');
        }
    }

    public function markInvalid(AiPersonalConnection $connection, User $user): void
    {
        // Só de «ativa»: não desfaz uma suspensão nem mexe numa desligada.
        if ($this->changeStatus($connection, [AiPersonalConnection::ACTIVE], AiPersonalConnection::INVALID)) {
            $this->record('ai_connection.rejected', $connection, $user, 'O fornecedor recusou a chave da ligação pessoal.');
        }
    }

    public function suspend(AiPersonalConnection $connection, User $user): void
    {
        if ($this->changeStatus($connection, [AiPersonalConnection::ACTIVE, AiPersonalConnection::INVALID], AiPersonalConnection::SUSPENDED)) {
            $this->record('ai_connection.suspended', $connection, $user, 'Ligação pessoal suspensa: resposta de um destino não aprovado.');
        }
    }

    /** @param list<string> $from */
    private function changeStatus(AiPersonalConnection $connection, array $from, string $status): bool
    {
        return AiPersonalConnection::query()
            ->whereKey($connection->getKey())
            ->whereIn('status', $from)
            ->update(['status' => $status]) === 1;
    }

    private function revokeAll(User $user, string $reason): void
    {
        AiPersonalConnection::query()
            ->ownedBy($user)
            ->where('status', '!=', AiPersonalConnection::REVOKED)
            ->update([
                'status' => AiPersonalConnection::REVOKED,
                'credential' => null,
                'is_default_funding' => false,
                'revoked_at' => now(),
                'revoked_reason' => $reason,
            ]);
    }

    private function record(string $event, AiPersonalConnection $connection, User $user, string $summary): void
    {
        event(new AiPersonalConnectionChanged($event, $connection, $user, $summary));
    }
}
