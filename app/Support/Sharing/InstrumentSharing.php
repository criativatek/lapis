<?php

namespace App\Support\Sharing;

use App\Models\ClassSubstitution;
use App\Models\ClassSubstitutionKind;
use App\Models\Instrument;
use App\Models\MaterialShare;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\SharedMaterialType;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Partilhar um elemento de avaliação com colegas da MESMA escola (MaterialShare).
 *
 * O QUE O COLEGA VÊ é a estrutura ATUAL do elemento, enquanto a partilha valer, pelo caminho que
 * a importação de elementos já usa (InstrumentController::presentImportSource): título, cotação,
 * questões, alocações a domínios filtradas pelos domínios da turma de destino, e as notas de
 * critério lidas a pedido. Copia-a quando quiser; a cópia é dele. Nunca alunos, pontuações,
 * comentários, observações, resultados nem dados da turma.
 *
 * QUEM PARTILHA: quem leciona a turma do elemento como titular ou coprofessor — nunca um
 * substituto (substituição temporária em vigor) nem um observador. É também a AUTORIDADE que
 * mantém a partilha viva: se quem partilhou deixar de lecionar a turma com esse papel, sair da
 * escola ou for removido, a partilha deixa de valer sem revogação manual. Perder a turma (a
 * ligação sai ou passa a observador) ou passar a substituto retira de vez as partilhas desse
 * autor para os elementos dessa turma (revokeForLostClass, chamado pelos eventos de
 * ClassTeacher e ClassSubstitution); sair ou ser removido da escola retira as partilhas feitas e
 * recebidas por esse membro (revokeForDepartingMember). Recuperar a turma ou voltar a entrar não
 * as reativa; withLiveAuthority é a rede de segurança na leitura.
 *
 * COM QUEM: membros ativos e nomeados da organização atual, nunca o próprio. Numa conta pessoal
 * não há colegas, e a ação não aparece.
 *
 * A AUDITORIA leva só ids, ulids e códigos — nem o título do elemento, nem nomes.
 */
class InstrumentSharing
{
    /** Quantos colegas se escolhem, no máximo, de uma vez. */
    public const MAX_RECIPIENTS = 50;

    /** Quantos elementos partilhados, no máximo e os mais recentes, a página de criar oferece. */
    public const RECEIVED_LIMIT = 100;

    /** Os papéis em `class_teachers` que podem partilhar e que mantêm uma partilha viva. */
    public const SHARING_ROLES = ['owner', 'co_teacher'];

    public function __construct(
        private readonly AuditLog $audit,
    ) {}

    /**
     * Quem pode partilhar a estrutura dos elementos desta turma: titular ou coprofessor, sem
     * ser substituto em vigor. A mesma regra que a leitura exige a quem partilhou.
     */
    public static function holdsSharingAuthority(User $user, SchoolClass $class): bool
    {
        return $class->teachers()
            ->whereKey($user->getKey())
            ->wherePivotIn('role', self::SHARING_ROLES)
            ->exists()
            && ! ClassSubstitution::query()
                ->current()
                ->where('class_id', $class->getKey())
                ->where('user_id', $user->getKey())
                ->where('kind', ClassSubstitutionKind::Temporary->value)
                ->exists();
    }

    /**
     * Restringe uma consulta de partilhas às que ainda VALEM: quem partilhou continua membro da
     * organização, com a conta ativa, e leciona a turma do elemento como titular ou coprofessor,
     * sem ser substituto em vigor, e o elemento existe. Uma partilha que deixou de valer porque
     * quem a fez perdeu a turma já foi RETIRADA nesse momento (revokeForLostClass): não volta a
     * valer sozinha se a pessoa recuperar a turma.
     *
     * @param  Builder<MaterialShare>  $query
     * @return Builder<MaterialShare>
     */
    public static function withLiveAuthority(Builder $query): Builder
    {
        return $query
            ->whereExists(fn (QueryBuilder $members) => $members
                ->selectRaw('1')
                ->from('organization_memberships')
                ->join('users', 'users.id', '=', 'organization_memberships.user_id')
                ->whereColumn('organization_memberships.organization_id', 'material_shares.organization_id')
                ->whereColumn('organization_memberships.user_id', 'material_shares.shared_by')
                // A conta de quem partilhou continua ativa: nem desativada, nem anonimizada, nem
                // com encerramento pedido.
                ->whereNull('users.deactivated_at')
                ->whereNull('users.anonymized_at')
                ->whereNull('users.closure_requested_at'))
            ->whereExists(fn (QueryBuilder $teaching) => $teaching
                ->selectRaw('1')
                ->from('instruments')
                ->join('class_teachers', 'class_teachers.class_id', '=', 'instruments.class_id')
                ->whereColumn('instruments.id', 'material_shares.material_id')
                ->whereColumn('instruments.organization_id', 'material_shares.organization_id')
                ->whereNull('instruments.deleted_at')
                ->whereColumn('class_teachers.user_id', 'material_shares.shared_by')
                ->whereIn('class_teachers.role', self::SHARING_ROLES)
                ->whereNotExists(fn (QueryBuilder $substitution) => $substitution
                    ->selectRaw('1')
                    ->from('class_substitutions')
                    ->whereColumn('class_substitutions.class_id', 'class_teachers.class_id')
                    ->whereColumn('class_substitutions.user_id', 'class_teachers.user_id')
                    ->where('class_substitutions.kind', ClassSubstitutionKind::Temporary->value)
                    ->whereNull('class_substitutions.ended_at')));
    }

    /**
     * Os colegas com quem se pode partilhar: os outros membros ATIVOS da organização, por nome —
     * sem contas desativadas, anonimizadas ou com encerramento pedido.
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
            ->whereNull('users.deactivated_at')
            ->whereNull('users.anonymized_at')
            ->whereNull('users.closure_requested_at')
            ->orderBy('users.name')
            ->get(['users.id', 'users.name']);
    }

    /**
     * Se a página do elemento oferece «Partilhar com um colega», e com quantos colegas está hoje
     * partilhado — a única coisa que a página leva sempre. A lista de colegas e de partilhas lê-se
     * ao abrir o diálogo (panelFor). Null quando a ação não se oferece: sessão de suporte, conta
     * pessoal, quem não pode partilhar, ou uma escola sem outros membros ativos e sem partilhas.
     *
     * @return array{count: int}|null
     */
    public function summaryFor(User $user, Instrument $instrument, Organization $organization, bool $impersonating): ?array
    {
        if (! $this->offers($user, $instrument, $organization, $impersonating)) {
            return null;
        }

        $count = $this->liveSharesOf($instrument)->count();

        if ($count === 0 && $this->colleaguesOf($user, $organization)->isEmpty()) {
            return null;
        }

        return ['count' => $count];
    }

    /**
     * O que o diálogo «Partilhar com um colega» mostra: os colegas e as partilhas que valem. Só
     * apresentação: o servidor volta a perguntar em cada gesto.
     *
     * @return array{colleagues: array<int, array{id: int, name: string}>, shares: array<int, array{ulid: string, recipient_id: int, recipient_name: string, shared_on: string}>}|null
     */
    public function panelFor(User $user, Instrument $instrument, Organization $organization, bool $impersonating): ?array
    {
        if (! $this->offers($user, $instrument, $organization, $impersonating)) {
            return null;
        }

        $shares = $this->liveSharesOf($instrument)
            ->with('sharedWith:id,name')
            ->orderBy('created_at')
            ->get();

        return [
            'colleagues' => $this->colleaguesOf($user, $organization)->map(fn (User $colleague): array => [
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
     * As partilhas ativas e que ainda valem de um elemento.
     *
     * @return Builder<MaterialShare>
     */
    public function liveSharesOf(Instrument $instrument): Builder
    {
        return self::withLiveAuthority(
            MaterialShare::query()->ofInstruments()->active()->where('material_id', $instrument->getKey()),
        );
    }

    /**
     * Partilha o elemento com cada colega indicado. Quem já o tem partilhado (e a partilha vale)
     * fica como está. Partilhar de novo — um gesto explícito — reativa a mesma linha em nome de quem
     * partilha agora, seja ela retirada ou sem validade.
     *
     * @param  Collection<int, User>  $recipients  já resolvidos entre os membros ativos da organização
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

                if ($share !== null && $share->isActive() && $this->stillValid($share)) {
                    continue;
                }

                $share ??= new MaterialShare;
                $share->forceFill([
                    'material_type' => SharedMaterialType::Instrument,
                    'material_id' => $instrument->getKey(),
                    'shared_by' => $user->getKey(),
                    'shared_with' => $recipient->getKey(),
                    'revoked_at' => null,
                ]);

                try {
                    $share->save();
                } catch (UniqueConstraintViolationException) {
                    // Outro pedido partilhou com a mesma pessoa no mesmo instante: já está.
                    continue;
                }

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
        }, 3);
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
        }, 3);
    }

    /**
     * Quem sai ou é removido da escola: as partilhas que FEZ e as que RECEBEU nessa organização
     * ficam retiradas de vez. Voltar a entrar não as reativa; partilha-se de novo, se for o caso.
     * Corre dentro do tenant da organização (o âmbito vem do modelo).
     */
    public function revokeForDepartingMember(User $member, User $actor): int
    {
        $ids = MaterialShare::query()
            ->active()
            ->where(fn (Builder $query) => $query
                ->where('shared_by', $member->getKey())
                ->orWhere('shared_with', $member->getKey()))
            ->pluck('id');

        if ($ids->isEmpty()) {
            return 0;
        }

        MaterialShare::query()->whereKey($ids->all())->update(['revoked_at' => now()]);

        $this->audit->record(
            'material_share.revoked_on_departure',
            null,
            $actor,
            'Partilhas de elementos de avaliação retiradas porque um membro deixou a escola.',
            ['member_id' => (int) $member->getKey(), 'share_ids' => $ids->map(fn ($id): int => (int) $id)->values()->all()],
        );

        return $ids->count();
    }

    /**
     * Quem perdeu a autoridade sobre uma turma — a ligação saiu, passou a observador, ou passou a
     * ser substituto em vigor: as partilhas que FEZ de elementos dessa turma ficam retiradas de
     * vez (recuperar a turma não as reativa). Chamado pelos eventos dos modelos, por isso entra no
     * tenant da própria turma e funciona fora de um pedido (comandos, restauros).
     */
    public function revokeForLostClass(int $userId, int $classId, string $reason): int
    {
        $organizationId = DB::table('classes')->where('id', $classId)->value('organization_id');
        $organization = $organizationId === null ? null : Organization::query()->whereKey($organizationId)->first();

        if ($organization === null) {
            return 0;
        }

        return app(CurrentOrganization::class)->runFor($organization, function () use ($userId, $classId, $reason): int {
            $ids = MaterialShare::query()
                ->ofInstruments()
                ->active()
                ->where('shared_by', $userId)
                ->whereIn('material_id', Instrument::withTrashed()->where('class_id', $classId)->select('id'))
                ->pluck('id');

            if ($ids->isEmpty()) {
                return 0;
            }

            MaterialShare::query()->whereKey($ids->all())->update(['revoked_at' => now()]);

            $this->audit->record(
                'material_share.revoked_on_class_change',
                null,
                null,
                'Partilhas de elementos de avaliação retiradas porque quem as fez deixou de ter a turma.',
                [
                    'member_id' => $userId,
                    'class_id' => $classId,
                    'reason' => $reason,
                    'share_ids' => $ids->map(fn ($id): int => (int) $id)->values()->all(),
                ],
            );

            return $ids->count();
        });
    }

    /**
     * As partilhas ATIVAS e que VALEM de elementos que o utilizador recebeu. O âmbito da
     * organização vem do modelo.
     *
     * @return Builder<MaterialShare>
     */
    public function receivedQuery(User $user): Builder
    {
        return self::withLiveAuthority(
            MaterialShare::query()
                ->ofInstruments()
                ->active()
                ->where('shared_with', $user->getKey()),
        );
    }

    /**
     * Uma partilha recebida pelo utilizador, pela ulid — ativa e válida ou, com `$includeInactive`,
     * também já retirada ou sem validade (para registar com verdade uma cópia começada antes).
     */
    public function receivedShare(User $user, string $ulid, bool $includeInactive = false): ?MaterialShare
    {
        $query = MaterialShare::query()
            ->ofInstruments()
            ->where('shared_with', $user->getKey())
            ->where('ulid', $ulid);

        if (! $includeInactive) {
            self::withLiveAuthority($query->active());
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
                'share_active' => $share->isActive() && $this->stillValid($share),
            ],
        );
    }

    private function offers(User $user, Instrument $instrument, Organization $organization, bool $impersonating): bool
    {
        return ! $impersonating
            && ! $organization->isPersonal()
            && Gate::forUser($user)->allows('shareStructure', $instrument->schoolClass);
    }

    private function stillValid(MaterialShare $share): bool
    {
        return self::withLiveAuthority(MaterialShare::query()->whereKey($share->getKey()))->exists();
    }
}
