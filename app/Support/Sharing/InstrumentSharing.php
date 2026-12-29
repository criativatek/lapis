<?php

namespace App\Support\Sharing;

use App\Models\Instrument;
use App\Models\MaterialShare;
use App\Models\Organization;
use App\Models\SharedMaterialType;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Partilhar um elemento de avaliação com colegas da MESMA escola (MaterialShare).
 *
 * O QUE VIAJA é só a estrutura, e viaja pelo caminho que a importação de elementos já usa
 * (InstrumentController::importableInstrumentsFor): título, cotação, questões, alocações a
 * domínios filtradas pelos domínios da turma de destino, e as notas de critério lidas a pedido.
 * Nunca alunos, pontuações, comentários, observações, resultados nem dados da turma.
 *
 * COM QUEM: membros nomeados da organização atual, nunca o próprio. Numa conta pessoal não há
 * colegas, e a ação não aparece.
 *
 * A AUDITORIA leva só ids, ulids e códigos — nem o título do elemento, nem nomes.
 */
class InstrumentSharing
{
    /** Quantos colegas se escolhem, no máximo, de uma vez. */
    public const MAX_RECIPIENTS = 50;

    public function __construct(
        private readonly AuditLog $audit,
    ) {}

    /**
     * Os colegas com quem se pode partilhar: os outros membros da organização, por nome.
     *
     * @return Collection<int, User>
     */
    public function colleaguesOf(User $user, Organization $organization): Collection
    {
        if ($organization->isPersonal()) {
            return new Collection;
        }

        return $organization->members()
            ->where('users.id', '!=', $user->getKey())
            ->orderBy('users.name')
            ->get(['users.id', 'users.name']);
    }

    /**
     * O que a página do elemento precisa para «Partilhar com um colega», ou null quando a ação
     * não se oferece: sessão de suporte, conta pessoal, quem não pode partilhar o elemento, ou
     * uma escola sem outros membros e sem partilhas por retirar. É só apresentação: o servidor
     * volta a perguntar em cada gesto.
     *
     * @return array{colleagues: array<int, array{id: int, name: string}>, shares: array<int, array{ulid: string, recipient_id: int, recipient_name: string, shared_on: string}>}|null
     */
    public function panelFor(User $user, Instrument $instrument, Organization $organization, bool $impersonating): ?array
    {
        if ($impersonating || $organization->isPersonal() || ! Gate::forUser($user)->allows('shareStructure', $instrument->schoolClass)) {
            return null;
        }

        $colleagues = $this->colleaguesOf($user, $organization);
        $shares = MaterialShare::query()
            ->ofInstruments()
            ->active()
            ->where('material_id', $instrument->getKey())
            ->with('sharedWith:id,name')
            ->orderBy('created_at')
            ->get();

        if ($colleagues->isEmpty() && $shares->isEmpty()) {
            return null;
        }

        return [
            'colleagues' => $colleagues->map(fn (User $colleague): array => [
                'id' => (int) $colleague->getKey(),
                'name' => (string) $colleague->name,
            ])->values()->all(),
            'shares' => $shares->map(fn (MaterialShare $share): array => [
                'ulid' => $share->ulid,
                'recipient_id' => $share->shared_with,
                'recipient_name' => (string) $share->sharedWith?->name,
                'shared_on' => $share->updated_at->toDateString(),
            ])->values()->all(),
        ];
    }

    /**
     * Partilha o elemento com cada colega indicado. Quem já o tem partilhado fica como está;
     * quem o tinha e viu a partilha retirada volta a tê-lo (a mesma linha, reativada).
     *
     * @param  Collection<int, User>  $recipients  já resolvidos entre os membros da organização
     * @return int quantos colegas passaram a tê-lo
     */
    public function share(User $user, Instrument $instrument, Collection $recipients): int
    {
        return DB::transaction(function () use ($user, $instrument, $recipients): int {
            $shared = 0;

            foreach ($recipients as $recipient) {
                if ((int) $recipient->getKey() === (int) $user->getKey()) {
                    continue;
                }

                $share = MaterialShare::query()
                    ->ofInstruments()
                    ->where('material_id', $instrument->getKey())
                    ->where('shared_with', $recipient->getKey())
                    ->lockForUpdate()
                    ->first();

                if ($share !== null && $share->isActive()) {
                    continue;
                }

                $share ??= new MaterialShare;
                $share->forceFill([
                    'material_type' => SharedMaterialType::Instrument,
                    'material_id' => $instrument->getKey(),
                    'shared_by' => $user->getKey(),
                    'shared_with' => $recipient->getKey(),
                    'revoked_at' => null,
                ])->save();

                $this->audit->record(
                    'material_share.created',
                    $share,
                    $user,
                    'Elemento de avaliação partilhado com um colega da escola (só a estrutura).',
                    [
                        'material_type' => SharedMaterialType::Instrument->value,
                        'instrument_id' => $instrument->getKey(),
                        'instrument_ulid' => $instrument->ulid,
                        'class_id' => $instrument->class_id,
                        'shared_with' => (int) $recipient->getKey(),
                    ],
                );

                $shared++;
            }

            return $shared;
        });
    }

    /**
     * Retira a partilha: o elemento sai da lista do colega e a leitura das notas passa a 404. As
     * cópias que o colega já fez são dele e ficam.
     */
    public function revoke(User $user, MaterialShare $share): void
    {
        DB::transaction(function () use ($user, $share): void {
            $share->forceFill(['revoked_at' => now()])->save();

            $this->audit->record(
                'material_share.revoked',
                $share,
                $user,
                'Partilha de um elemento de avaliação retirada.',
                [
                    'material_type' => $share->material_type->value,
                    'instrument_id' => $share->material_id,
                    'shared_with' => $share->shared_with,
                ],
            );
        });
    }

    /**
     * As partilhas ATIVAS de elementos que o utilizador recebeu, só de elementos que ainda
     * existem. O âmbito da organização vem do modelo.
     *
     * @return Builder<MaterialShare>
     */
    public function receivedQuery(User $user): Builder
    {
        return MaterialShare::query()
            ->ofInstruments()
            ->active()
            ->where('shared_with', $user->getKey())
            ->whereHas('instrument');
    }

    /**
     * Uma partilha recebida pelo utilizador, pela ulid — ativa ou, com `$includeRevoked`, já
     * retirada (para registar com verdade uma cópia começada antes de a partilha ser retirada).
     */
    public function receivedShare(User $user, string $ulid, bool $includeRevoked = false): ?MaterialShare
    {
        $query = MaterialShare::query()
            ->ofInstruments()
            ->where('shared_with', $user->getKey())
            ->where('ulid', $ulid);

        if (! $includeRevoked) {
            $query->active();
        }

        return $query->first();
    }

    /**
     * Regista que o colega copiou a estrutura partilhada para um elemento novo, numa turma sua.
     */
    public function recordCopy(User $user, MaterialShare $share, Instrument $copy): void
    {
        $this->audit->record(
            'material_share.copied',
            $share,
            $user,
            'Estrutura de um elemento partilhado copiada para um elemento novo.',
            [
                'material_type' => $share->material_type->value,
                'source_instrument_id' => $share->material_id,
                'instrument_id' => $copy->getKey(),
                'instrument_ulid' => $copy->ulid,
                'class_id' => $copy->class_id,
                'share_active' => $share->isActive(),
            ],
        );
    }
}
