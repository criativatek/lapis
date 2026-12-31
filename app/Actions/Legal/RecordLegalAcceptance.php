<?php

namespace App\Actions\Legal;

use App\Models\LegalAcceptance;
use App\Models\LegalAcceptanceText;
use App\Models\Organization;
use App\Models\User;
use App\Support\Legal\TransversalAcceptance;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Regista uma aceitação na caixa única: o texto apresentado (uma vez por versão) e a aceitação com as versões DO
 * SERVIDOR e o contexto. Quem chama já validou a caixa e o hash visto
 * (`TransversalAcceptance::rules`). Corre dentro da transação de quem chama, se houver.
 *
 * O CONTEXTO NÃO É UMA DECLARAÇÃO DE PODERES. Regista a organização em que a pessoa estava, o seu tipo e se era a
 * titular ou um membro. Ninguém declara aqui poderes de representação: os Termos dizem que o Acordo em representação
 * só o aceita quem os tem, e que a aceitação de quem não os tem não vincula a entidade.
 */
class RecordLegalAcceptance
{
    /**
     * @param  string|null  $seenHash  o hash que o formulário apresentou e a validação já conferiu: se o texto mudou
     *                                 entre a validação e este instante, não se grava um texto que a pessoa não viu.
     */
    public function handle(User $user, string $context, ?Organization $organization, ?string $seenHash = null): LegalAcceptance
    {
        return DB::transaction(function () use ($user, $context, $organization, $seenHash): LegalAcceptance {
            $presented = TransversalAcceptance::presented();
            $content = TransversalAcceptance::encode($presented);
            $hash = hash('sha256', $content);

            if ($seenHash !== null && ! hash_equals($hash, $seenHash)) {
                throw ValidationException::withMessages(['conditions_text_hash' => TransversalAcceptance::messages()['conditions_text_hash.in']]);
            }
            /** @var array{terms_version: string, processing_version: string, privacy_version: string, declaration_version: string} $versions */
            $versions = $presented['versions'];

            // Uma vez por texto: o primeiro a aceitar guarda-o, os seguintes apontam para ele.
            LegalAcceptanceText::query()->insertOrIgnore([
                'text_hash' => $hash,
                ...$versions,
                'content' => $content,
                'created_at' => now(),
            ]);

            // A prova é esta linha (e o texto acima). Não se duplica no registo de atividade: uma linha aí, com a pessoa
            // como causadora, impediria apagar uma conta que só aceitou as condições (audit_events é RESTRICT).
            $acceptance = LegalAcceptance::create([
                'user_id' => $user->getKey(),
                'organization_id' => $organization?->getKey(),
                'organization_type' => $organization?->type->value,
                'organization_role' => $organization === null ? null : ($user->owns($organization) ? 'owner' : 'member'),
                'context' => $context,
                ...$versions,
                'text_hash' => $hash,
                'accepted_at' => now(),
            ]);

            return $acceptance;
        });
    }

    /** A organização de contexto para uma pessoa: a resolvida, se for dela; senão nenhuma. */
    public static function contextFor(User $user): ?Organization
    {
        $tenancy = app(CurrentOrganization::class);

        if (! $tenancy->isResolved()) {
            return null;
        }

        $organization = $tenancy->get();

        return $user->owns($organization) || $user->organizations()->whereKey($organization->getKey())->exists()
            ? $organization
            : null;
    }
}
