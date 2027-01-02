<?php

namespace App\Support\Collaboration;

use App\Models\CollaborationBlock;
use App\Models\CollaborationInvitation;
use App\Models\CollaborationRelationship;
use App\Models\OrganizationType;
use App\Models\PersonalCollaborationSetting;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\InternalDemo\InternalDemo;
use App\Support\Legal\PrivacyVersion;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * PROCURAR COLEGAS PELO NOME, para os convidar (docs/colaboracao-entre-contas-pessoais.md,
 * secção 16). Não é um diretório: não há lista, contagem, sugestões nem páginas de resultados.
 *
 * SÓ APARECE QUEM O AUTORIZOU e pode aceitar um convite agora (`candidates` + `mayAccept`). Quem
 * não autorizou, quem bloqueou quem pesquisa e quem não existe dão a mesma resposta.
 *
 * CONTRA A ENUMERAÇÃO: três letras, início de palavra, dez resultados sem total, limites por
 * minuto e por dia. O browser nunca recebe o id, o ulid nem o endereço: só uma referência cifrada,
 * ligada a quem pesquisou e com validade curta, e o convite volta a verificar tudo.
 *
 * O TEXTO PROCURADO não se guarda em lado nenhum, nem quem foi encontrado.
 */
final class ColleagueSearch
{
    /** Quantos candidatos se avaliam, no máximo, para encher uma resposta. */
    private const MAX_EXAMINED = 100;

    public function __construct(
        private readonly PersonalCollaboration $collaboration,
        private readonly AuditLog $audit,
    ) {}

    /** Existe nesta instalação? Com a colaboração ligada e os textos legais que a descrevem em vigor. */
    public static function available(): bool
    {
        return PersonalCollaboration::enabled() && PrivacyVersion::describesColleagueSearch();
    }

    /**
     * @return array{min_letters: int, results: int, per_minute: int, per_day: int, reference_minutes: int, professional_info_max: int}
     */
    public static function limits(): array
    {
        $limits = (array) config('lapis.personal_collaboration.name_search', []);

        return [
            'min_letters' => (int) ($limits['min_letters'] ?? 3),
            'results' => (int) ($limits['results'] ?? 10),
            'per_minute' => (int) ($limits['per_minute'] ?? 10),
            'per_day' => (int) ($limits['per_day'] ?? 60),
            'reference_minutes' => (int) ($limits['reference_minutes'] ?? 15),
            'professional_info_max' => (int) ($limits['professional_info_max'] ?? 80),
        ];
    }

    /**
     * Um nome reduzido às suas palavras, em minúsculas e sem acentos: só letras e algarismos, por
     * isso `%` e `_` nunca chegam à consulta. A mesma redução serve os dois lados da comparação e
     * dá o mesmo resultado em qualquer motor de base de dados.
     *
     * @return list<string>
     */
    public static function words(string $name): array
    {
        return array_values(array_filter(
            explode(' ', (string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($name)))),
            fn (string $word): bool => $word !== '',
        ));
    }

    /** O que se guarda para comparar: « maria joao sa », com um espaço antes de cada palavra. */
    public static function searchName(string $name): ?string
    {
        $words = self::words($name);

        // Um nome que é um endereço, uma ligação ou um número nunca se mostra a ninguém. Só os contactos
        // claros: «Prof.Ana Costa» continua a ser um nome.
        return $words === [] || ContactDetails::clearContactIn($name) ? null : mb_substr(' '.implode(' ', $words), 0, 300);
    }

    /**
     * @return array{results: list<array{reference: string|null, name: string, info: string|null, status: 'available'|'colleague'|'invited'|'waiting', available_from: string|null}>, more: bool}
     */
    public function search(User $searcher, string $name): array
    {
        $words = self::words($name);
        $limits = self::limits();

        if ($words === [] || max(array_map('strlen', $words)) < $limits['min_letters']) {
            throw ValidationException::withMessages(['name' => (string) __('Escreva pelo menos :count letras de um nome.', ['count' => $limits['min_letters']])]);
        }

        $this->countAttempt($searcher);

        /** @var list<User> $found */
        $found = [];

        foreach ($this->candidates($searcher, $words)->orderBy('name')->orderBy('id')->limit(self::MAX_EXAMINED)->get() as $candidate) {
            if ($this->collaboration->mayAccept($candidate)) {
                $found[] = $candidate;
            }

            if (count($found) > $limits['results']) {
                break;
            }
        }

        $more = count($found) > $limits['results'];
        $found = array_slice($found, 0, $limits['results']);
        $ids = array_map(fn (User $user): int => (int) $user->getKey(), $found);

        $info = PersonalCollaborationSetting::query()->whereIn('user_id', $ids)->pluck('professional_info', 'user_id');
        $colleagues = $this->collaboration->activeRelationships($searcher)
            ->map(fn (CollaborationRelationship $relationship): int => $relationship->otherId($searcher))->all();
        // Só os convites feitos PELA PESQUISA: um convite por endereço não diz de quem é o endereço.
        $invitations = CollaborationInvitation::query()->repeatable()
            ->where('inviter_id', $searcher->getKey())->where('by_name', true)->whereIn('invitee_id', $ids)
            ->orderBy('expires_at')->get()->keyBy('invitee_id');

        return [
            'results' => array_map(function (User $user) use ($searcher, $info, $colleagues, $invitations): array {
                $id = (int) $user->getKey();
                $previous = $invitations->get($id);
                $from = $previous?->repeatableFrom();

                $status = match (true) {
                    in_array($id, $colleagues, true) => 'colleague',
                    $previous !== null && $previous->expires_at->isFuture() => 'invited',
                    $from !== null && $from->isFuture() => 'waiting',
                    default => 'available',
                };

                return [
                    'reference' => $status === 'available' ? $this->reference($searcher, $user) : null,
                    'name' => $user->name,
                    'info' => $info->get($id),
                    'status' => $status,
                    'available_from' => $status === 'waiting' ? $from->timezone('Europe/Lisbon')->toDateString() : null,
                ];
            }, $found),
            'more' => $more,
        ];
    }

    /**
     * A pessoa de uma referência, se AINDA puder ser encontrada e convidada por quem a traz. Nulo em
     * qualquer outro caso (de outra pessoa, expirada, alterada, desligou, bloqueou), sem dizer qual.
     */
    public function resolve(User $searcher, string $reference): ?User
    {
        try {
            $payload = explode('|', Crypt::decryptString($reference));
        } catch (DecryptException) {
            return null;
        }

        if (count($payload) !== 4
            || $payload[0] !== 'colleague-search'
            || (int) $payload[1] !== (int) $searcher->getKey()
            || (int) $payload[3] < now()->getTimestamp()
        ) {
            return null;
        }

        $user = $this->candidates($searcher)->whereKey((int) $payload[2])->first();

        return $user !== null && $this->collaboration->mayAccept($user) ? $user : null;
    }

    private function reference(User $searcher, User $found): string
    {
        // Comprimento fixo: o tamanho da referência não diz nada sobre o id.
        return Crypt::encryptString(sprintf(
            'colleague-search|%020d|%020d|%012d',
            $searcher->getKey(),
            $found->getKey(),
            now()->addMinutes(self::limits()['reference_minutes'])->getTimestamp(),
        ));
    }

    /**
     * Quem autorizou ser encontrado e está em condições de receber um convite de quem pesquisa.
     * Ficam de fora as contas de teste e as de quem opera a plataforma. Um bloqueio, em qualquer
     * dos sentidos, tira a pessoa dos resultados.
     *
     * @param  list<string>  $words
     * @return Builder<User>
     */
    private function candidates(User $searcher, array $words = []): Builder
    {
        $settings = PersonalCollaborationSetting::query()
            ->where('findable_by_name', true)
            ->where('accepts_invitations', true)
            ->whereNotNull('search_name');

        foreach ($words as $word) {
            $settings->where('search_name', 'like', '% '.$word.'%');
        }

        return User::query()
            ->whereIn('id', $settings->select('user_id'))
            ->whereKeyNot($searcher->getKey())
            ->whereNotNull('email_verified_at')
            ->whereNull('deactivated_at')
            ->whereNull('closure_requested_at')
            ->whereNull('anonymized_at')
            ->where('is_platform_admin', false)
            ->where('is_support_technician', false)
            ->whereHas('organizations', fn (Builder $organizations) => $organizations
                ->where('organizations.type', OrganizationType::Personal->value)
                ->whereColumn('organizations.owner_id', 'users.id')
                ->where('organizations.is_test_account', false)
                // A organização de ensaio não torna ninguém encontrável (`PilotSandbox`).
                ->whereNull('organizations.sandbox_of_user_id')
                ->whereNull('organizations.closure_requested_at'))
            // A conta de demonstração interna nunca é encontrada nem encontra ninguém (`InternalDemo`).
            ->whereNotIn('id', InternalDemo::memberIds())
            ->when(InternalDemo::involvesUser($searcher), fn (Builder $none) => $none->whereRaw('1 = 0'))
            ->whereNotIn('id', CollaborationBlock::query()->where('blocked_id', $searcher->getKey())->select('blocker_id'))
            ->whereNotIn('id', CollaborationBlock::query()->where('blocker_id', $searcher->getKey())->select('blocked_id'));
    }

    private function countAttempt(User $searcher): void
    {
        $limits = self::limits();
        $id = $searcher->getKey();

        if (RateLimiter::hit("colleague-search:minute:{$id}", 60) > $limits['per_minute']) {
            throw ValidationException::withMessages(['name' => (string) __('Fez muitas pesquisas seguidas. Espere um minuto e tente de novo.')]);
        }

        $today = CarbonImmutable::now('Europe/Lisbon')->toDateString();
        $attempts = RateLimiter::hit("colleague-search:day:{$id}:{$today}", 86400);

        if ($attempts <= $limits['per_day']) {
            return;
        }

        if ($attempts === $limits['per_day'] + 1) {
            // Só o facto, uma vez por dia: nunca o que se procurou nem quem apareceu.
            $this->audit->recordPlatform('collaboration_search.daily_limit_reached', $searcher, (string) __('Limite diário de pesquisas de colegas atingido.'), [
                'limit' => $limits['per_day'],
            ]);
        }

        throw ValidationException::withMessages(['name' => (string) __('Atingiu o limite de :count pesquisas por dia. Pode pesquisar de novo amanhã, ou convidar por email ou com um código.', ['count' => $limits['per_day']])]);
    }
}
