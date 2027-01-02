<?php

namespace App\Actions\Sharing;

use App\Actions\Collaboration\CollaborationRelationships;
use App\Models\CollaborationBlock;
use App\Models\CollaborationInvitationChannel;
use App\Models\CollaborationInvitationStatus;
use App\Models\CrossAccountShare;
use App\Models\Instrument;
use App\Models\InstrumentOrigin;
use App\Models\InstrumentOriginType;
use App\Models\Organization;
use App\Models\PersonalCollaborationSetting;
use App\Models\SharedMaterialType;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Collaboration\ContactDetails;
use App\Support\Collaboration\PersonalCollaborationNotice;
use App\Support\Collaboration\PersonalCollaborationNotifier;
use App\Support\InternalDemo\InternalDemo;
use App\Support\PilotSandbox\PilotSandbox;
use App\Support\Sharing\InstrumentShareSnapshot;
use App\Support\Sharing\MaterialSharing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Partilhar um elemento de avaliação com OUTRO UTILIZADOR do Lapispro, de qualquer escola ou conta,
 * por email (docs/partilha-de-materiais-entre-contas.md): enviar, aceitar, recusar, retirar, tirar
 * da lista, copiar, e o fim de vida (expiração, encerramento de conta, saída de uma instituição).
 *
 * SEM ENUMERAÇÃO. A resposta a «enviar» é sempre a mesma, exista ou não uma conta com o endereço,
 * com o email confirmado ou não, tenha bloqueado quem envia ou não. A procura da conta e o aviso
 * por email correm DEPOIS da resposta (`defer`), para que o tempo de resposta também não diga nada.
 * A um endereço sem conta nada é enviado — exceto, com os convites ligados
 * (MaterialSharing::invitationsEnabled), UM convite transacional por partilha (MaterialShareInvitations).
 *
 * UMA RECUSA NÃO SE COMUNICA: para quem enviou, a partilha fica «à espera de resposta» e expira.
 *
 * O DESTINATÁRIO LÊ SÓ A FOTOGRAFIA tirada no envio, no tenant de quem envia: nenhum gesto lê a
 * organização do outro, e nenhum precisa de sair do isolamento.
 *
 * AUDITORIA só com ids e códigos: nunca o endereço, o título, a mensagem ou o texto.
 */
class CrossAccountShares
{
    public function __construct(
        private readonly AuditLog $audit,
        private readonly PersonalCollaborationNotifier $notifier,
        private readonly InstrumentShareSnapshot $snapshots,
        private readonly MaterialShareInvitations $invitations,
    ) {}

    /**
     * As mesmas verificações do envio sobre o endereço (o próprio, o limite diário, as pendentes e a
     * regra de repetição), para a PRÉ-VISUALIZAÇÃO as dizer logo, antes de a pessoa rever tudo. Sem
     * transação nem bloqueios: é um aviso antecipado; o envio volta a verificar tudo dentro da sua
     * transação, pela ordem dos bloqueios (send()). Só fala das partilhas de quem envia: não diz nada
     * sobre o endereço ter conta.
     */
    public function assertMaySend(User $sender, Instrument $instrument, string $email): void
    {
        $email = mb_strtolower(trim($email));

        if ($email === mb_strtolower(trim((string) $sender->email))) {
            throw ValidationException::withMessages(['email' => (string) __('Esse é o seu próprio endereço.')]);
        }

        // A conta de demonstração interna não partilha nem recebe (`InternalDemo`).
        InternalDemo::assertIsolated('email', users: [$sender], emails: [$email]);
        // Nada sai da organização de ensaio (`PilotSandbox`).
        PilotSandbox::assertNotSandbox('email', $instrument->organization()->first());

        $this->ensureWithinLimits($sender);
        $this->ensureMayRepeat($sender, $instrument, MaterialSharing::emailHash($email));
    }

    /**
     * Envia o elemento ao endereço indicado. Quem chama já verificou que pode (chave, capacidade,
     * competência sobre a turma, fora de uma sessão de suporte).
     *
     * `$previewedHash` é o hash da fotografia que quem envia viu na pré-visualização: se o elemento
     * mudou entretanto, nada se envia — envia-se só o que foi visto.
     */
    public function send(User $sender, Instrument $instrument, string $email, ?string $message, string $previewedHash): CrossAccountShare
    {
        $email = mb_strtolower(trim($email));
        $message = $this->message($message);

        if ($email === mb_strtolower(trim((string) $sender->email))) {
            throw ValidationException::withMessages(['email' => (string) __('Esse é o seu próprio endereço.')]);
        }

        $hash = MaterialSharing::emailHash($email);

        $notify = true;

        $share = DB::transaction(function () use ($sender, $instrument, $email, $message, $hash, $previewedHash, &$notify): CrossAccountShare {
            // ORDEM DOS BLOQUEIOS — nenhuma leitura SEM bloqueio pode preceder o bloqueio da conta. Em
            // REPEATABLE READ (MySQL), a primeira leitura sem bloqueio fixa o instantâneo da transação: se
            // viesse antes do bloqueio da conta, um segundo envio que esperou por ele contaria os limites e
            // procuraria repetições num instantâneo anterior ao commit do primeiro, e os dois passariam.
            // CrossAccountShareTest::the_send_takes_the_account_lock_before_any_plain_read garante-o.
            //
            // 1. A organização, em modo partilhado. A saída de uma instituição bloqueia esta linha em
            //    escrita (LeaveOrganization, RemoveOrganizationMember) antes de terminar as pendentes: ou
            //    este envio espera pela saída e é recusado, ou a saída espera por ele e termina-o. Vem antes
            //    da conta, pela mesma ordem da saída.
            $organization = Organization::query()->whereKey($instrument->organization_id)->sharedLock()->first();

            // 2. A conta de quem envia: dois envios ao mesmo tempo não passam os limites.
            User::query()->whereKey($sender->getKey())->lockForUpdate()->first();

            // 3. Só agora as leituras simples: quem envia ainda é membro da organização do elemento?
            abort_if($organization === null || ! $organization->members()->whereKey($sender->getKey())->exists(), 403);

            // Depois dos bloqueios, como as outras leituras: a conta de demonstração interna não
            // partilha nem recebe, e um elemento dela também não sai (`InternalDemo`).
            InternalDemo::assertIsolated('email', users: [$sender], emails: [$email], organizations: [$organization]);
            PilotSandbox::assertNotSandbox('email', $organization);

            $this->ensureWithinLimits($sender);
            $this->ensureMayRepeat($sender, $instrument, $hash);

            $snapshot = $this->snapshots->take($instrument);

            if (! hash_equals(InstrumentShareSnapshot::hash($snapshot), $previewedHash)) {
                throw ValidationException::withMessages(['snapshot_hash' => (string) __('O elemento mudou desde a pré-visualização. Pré-visualize de novo.')]);
            }

            // Um segundo envio ao mesmo endereço sem resposta ao anterior, dentro do intervalo de
            // repetição, não volta a mandar aviso por email: a pessoa já foi avisada (e pode ter recusado).
            $notify = ! CrossAccountShare::query()
                ->where('sender_id', $sender->getKey())
                ->where('email_hash', $hash)
                ->whereNull('recipient_id')
                ->where('created_at', '>=', now()->subDays(MaterialSharing::limits()['repeat_after_days']))
                ->exists();

            $share = new CrossAccountShare;
            $share->forceFill([
                'material_type' => SharedMaterialType::Instrument,
                'channel' => CollaborationInvitationChannel::Email,
                'sender_id' => $sender->getKey(),
                'source_organization_id' => $instrument->organization_id,
                'source_material_id' => $instrument->getKey(),
                'email_hash' => $hash,
                'email' => $email,
                'message' => $message,
                'snapshot' => $snapshot,
                'snapshot_version' => 1,
                'snapshot_hash' => InstrumentShareSnapshot::hash($snapshot),
                'status' => CollaborationInvitationStatus::Pending,
                'expires_at' => now()->addDays(MaterialSharing::limits()['pending_days']),
            ])->save();

            // Na organização de origem, para uma instituição ver que um elemento seu saiu; e na
            // plataforma. Só ids.
            $this->audit->record('cross_account_share.created', $instrument, $sender, (string) __('Elemento de avaliação partilhado com outro utilizador do Lapispro (só a estrutura).'), [
                'share_id' => $share->getKey(),
                'instrument_id' => $instrument->getKey(),
                'has_message' => $message !== null,
            ]);
            $this->audit->recordPlatform('cross_account_share.created', $sender, (string) __('Material partilhado com outra conta.'), [
                'share_id' => $share->getKey(),
                'material_type' => SharedMaterialType::Instrument->value,
                'has_message' => $message !== null,
            ]);

            return $share;
        });

        // Depois da resposta: procurar a conta e avisar — ou, sem conta e com os convites ligados,
        // convidar. Quem envia nunca sabe se houve aviso nem convite.
        $senderId = (int) $sender->getKey();
        $shareId = (int) $share->getKey();
        defer(function () use ($senderId, $shareId, $email, $notify): void {
            try {
                $invite = MaterialSharing::invitationsEnabled() && ! MaterialShareInvitations::addressHasAccount($email);
            } catch (Throwable $exception) {
                // Só ids e a classe: a mensagem de um erro da base de dados pode trazer o endereço.
                Log::warning('Partilha sem aviso nem convite: erro ao procurar a conta do endereço.', ['share_id' => $shareId, 'exception' => $exception::class]);

                return;
            }

            if ($invite) {
                // A regra de não repetir é a do próprio convite: conta os convites que SAÍRAM, e não um
                // envio anterior cujo convite foi retido (MaterialShareInvitations::withheldReason).
                $this->invitations->deliver($shareId, $senderId, $email);

                return;
            }

            if ($notify) {
                $this->notifier->notifyNow($this->deliverableRecipient($senderId, $email), PersonalCollaborationNotice::MaterialShared);
            }
        });

        return $share;
    }

    /**
     * Aceitar uma partilha que esta pessoa vê (pendingFor). Uma que não vê responde 404.
     */
    public function accept(CrossAccountShare $share, User $recipient): void
    {
        DB::transaction(function () use ($share, $recipient): void {
            $locked = $this->lockedVisibleTo($share, $recipient);

            InternalDemo::assertIsolated('share', users: [$recipient, $locked->sender()->first()]);

            $locked->forceFill([
                'status' => CollaborationInvitationStatus::Accepted,
                'recipient_id' => $recipient->getKey(),
                'responded_at' => now(),
                'email' => null,
                // O convite, se o houve, é de uso único.
                'token_hash' => null,
            ])->save();

            $this->audit->recordPlatform('cross_account_share.accepted', $recipient, (string) __('Partilha de material aceite.'), [
                'share_id' => $locked->getKey(),
            ]);
        });
    }

    /**
     * Recusar. Para quem enviou nada muda até ao fim da validade; com `$block`, as partilhas e os
     * convites futuros dessa pessoa deixam de aparecer (o bloqueio é o da colaboração entre contas).
     */
    public function decline(CrossAccountShare $share, User $recipient, bool $block = false): void
    {
        DB::transaction(function () use ($share, $recipient, $block): void {
            $locked = $this->lockedVisibleTo($share, $recipient);

            // `recipient_id` só se preenche ao ACEITAR: é o que distingue, para sempre, uma partilha
            // que chegou a ser aceite (e cujo registo se conserva) das que nunca o foram.
            $locked->forceFill([
                'status' => CollaborationInvitationStatus::Declined,
                'responded_at' => now(),
                // O endereço e a fotografia ficam até ao fim da validade (`sweep`): é o que quem
                // enviou lê na sua lista, e vê-los desaparecer diria que foi recusada. O convite, se o
                // houve, continua a servir até ao fim da validade só para pedir que não se volte a
                // escrever ao endereço (MaterialShareInvitations::respond).
            ])->save();

            $this->audit->recordPlatform('cross_account_share.declined', $recipient, (string) __('Partilha de material recusada.'), [
                'share_id' => $locked->getKey(),
                'blocked' => $block,
            ]);

            if ($block) {
                app(CollaborationRelationships::class)->block($recipient, (int) $locked->sender_id);
            }
        });
    }

    /**
     * Quem enviou retira a partilha — em qualquer plano e estado da conta, também com a chave desligada.
     * Também sem Pro. À espera de resposta: o destinatário deixa de
     * a ver. Aceite: sai de «Partilhados comigo». As cópias são do destinatário e não se tocam.
     */
    public function revoke(CrossAccountShare $share, User $sender): void
    {
        DB::transaction(function () use ($share, $sender): void {
            /** @var CrossAccountShare $locked */
            $locked = CrossAccountShare::query()->whereKey($share->getKey())->lockForUpdate()->firstOrFail();

            if ((int) $locked->sender_id !== (int) $sender->getKey()) {
                abort(404);
            }

            $waiting = in_array($locked->status, [CollaborationInvitationStatus::Pending, CollaborationInvitationStatus::Declined], true) && $locked->expires_at->isFuture();

            if (! $waiting && ! $locked->isAccepted()) {
                throw ValidationException::withMessages(['share' => (string) __('Esta partilha já terminou.')]);
            }

            $locked->forceFill([
                'status' => CollaborationInvitationStatus::Revoked,
                'revoked_at' => now(),
                'email' => null,
                'message' => null,
                'snapshot' => null,
                'token_hash' => null,
            ])->save();

            $this->audit->recordPlatform('cross_account_share.revoked', $sender, (string) __('Partilha de material retirada.'), [
                'share_id' => $locked->getKey(),
                'was_accepted' => $locked->recipient_id !== null,
            ]);
        });
    }

    /**
     * O destinatário tira uma partilha aceite da sua lista. Para quem enviou nada muda (continua
     * «Aceite», com o que enviou à vista); as cópias ficam. O conteúdo apaga-se quando já ninguém o pode
     * ler: ao retirar, ou no encerramento de uma das contas.
     */
    public function dismiss(CrossAccountShare $share, User $recipient): void
    {
        $locked = $this->acceptedFor($recipient)->whereKey($share->getKey())->first();

        abort_if($locked === null, 404);

        $locked->forceFill(['dismissed_at' => now()])->save();

        $this->audit->recordPlatform('cross_account_share.dismissed', $recipient, (string) __('Partilha de material retirada da lista.'), [
            'share_id' => $locked->getKey(),
        ]);
    }

    // ------------------------------------------------------------ leituras

    /**
     * As partilhas À ESPERA DE RESPOSTA que esta pessoa pode ver agora: dirigidas ao seu endereço,
     * com o email confirmado, dentro da validade, de quem ela não bloqueou e com a conta ativa — e
     * nenhuma, se desligou a receção de convites.
     *
     * @return Builder<CrossAccountShare>
     */
    public function pendingFor(User $user): Builder
    {
        $query = CrossAccountShare::query()->ofInstruments();

        if (! $user->hasVerifiedEmail() || $user->anonymized_at !== null || ! PersonalCollaborationSetting::acceptsInvitations($user)) {
            return $query->whereRaw('1 = 0');
        }

        return $this->fromActiveSenders($query
            ->where('email_hash', MaterialSharing::emailHash((string) $user->email))
            ->where('status', CollaborationInvitationStatus::Pending->value)
            ->where('expires_at', '>', now())
            ->where('sender_id', '!=', $user->getKey())
            ->whereNotIn('sender_id', CollaborationBlock::query()->where('blocker_id', $user->getKey())->select('blocked_id')));
    }

    /**
     * «Partilhados comigo»: aceites por esta pessoa, ainda não retiradas nem tiradas da lista, de
     * quem tem a conta ativa.
     *
     * @return Builder<CrossAccountShare>
     */
    public function acceptedFor(User $user): Builder
    {
        return $this->fromActiveSenders(CrossAccountShare::query()
            ->ofInstruments()
            ->where('recipient_id', $user->getKey())
            ->where('status', CollaborationInvitationStatus::Accepted->value)
            ->whereNull('dismissed_at')
            ->whereNotNull('snapshot'));
    }

    /**
     * Uma partilha que esta pessoa recebeu e aceitou, para REGISTAR uma cópia: também já retirada ou
     * tirada da lista depois de a página abrir — o trabalho no ecrã nunca se perde.
     */
    public function receivedForCopy(User $user, string $ulid): ?CrossAccountShare
    {
        return CrossAccountShare::query()
            ->ofInstruments()
            ->where('ulid', $ulid)
            ->where('recipient_id', $user->getKey())
            ->whereIn('status', [CollaborationInvitationStatus::Accepted->value, CollaborationInvitationStatus::Revoked->value])
            ->first();
    }

    /**
     * «Partilhados por mim»: as que ainda contam (à espera de resposta e aceites), de qualquer
     * organização — também a quem já não tem Pro, que as consulta e retira.
     *
     * @return Builder<CrossAccountShare>
     */
    public function sentBy(User $user): Builder
    {
        return CrossAccountShare::query()->ofInstruments()->where('sender_id', $user->getKey())->alive();
    }

    /**
     * As partilhas, ainda a contar, que esta pessoa fez deste elemento (o diálogo «Partilhar»).
     *
     * @return Builder<CrossAccountShare>
     */
    public function sentOf(User $user, Instrument $instrument): Builder
    {
        return $this->sentBy($user)
            ->where('source_organization_id', $instrument->organization_id)
            ->where('source_material_id', $instrument->getKey());
    }

    /**
     * Tem partilhas a que ainda pode responder (recusar) ou que pode retirar — o que continua
     * possível sem a funcionalidade ligada, sem plano e numa conta só de consulta. Nunca numa sessão
     * de suporte nem numa conta anonimizada.
     */
    public function hasSharesToAnswerOrRevoke(User $user): bool
    {
        return ! MaterialSharing::inSupportSession()
            && $user->anonymized_at === null
            && ($this->sentBy($user)->exists() || $this->pendingFor($user)->exists());
    }

    /** A contagem da notificação na aplicação: partilhas à espera de resposta desta pessoa. */
    public function awaitingCount(User $user): int
    {
        return $this->pendingFor($user)->count();
    }

    /**
     * Regista a cópia de uma partilha para um elemento novo, na organização de quem copiou.
     */
    public function recordCopy(User $user, CrossAccountShare $share, Instrument $copy): void
    {
        $origin = new InstrumentOrigin;
        $origin->forceFill([
            'instrument_id' => $copy->getKey(),
            'origin_type' => InstrumentOriginType::CrossAccountShare,
            'origin_id' => $share->getKey(),
            'snapshot_version' => $share->snapshot_version,
            'snapshot_hash' => $share->snapshot_hash,
            'created_at' => now(),
        ])->save();

        $this->audit->recordPlatform('cross_account_share.copied', $user, (string) __('Estrutura de um material partilhado copiada para um elemento novo.'), [
            'share_id' => $share->getKey(),
            'instrument_id' => $copy->getKey(),
            'snapshot_version' => $share->snapshot_version,
            'share_active' => $share->isAccepted() && $share->dismissed_at === null,
        ]);
    }

    // ------------------------------------------------------------ fim de vida

    /**
     * As pendentes passadas da validade expiram (sem endereço nem fotografia); as recusadas perdem
     * o endereço e a fotografia no fim da validade; as que terminaram sem aceitação eliminam-se
     * `purge_after_days` depois.
     *
     * @return array{expired: int, purged: int}
     */
    public function sweep(): array
    {
        $limits = MaterialSharing::limits();

        $expired = CrossAccountShare::query()
            ->where('status', CollaborationInvitationStatus::Pending->value)
            ->where('expires_at', '<=', now())
            ->update(['status' => CollaborationInvitationStatus::Expired->value, 'email' => null, 'message' => null, 'snapshot' => null, 'token_hash' => null, 'updated_at' => now()]);

        CrossAccountShare::query()
            ->where('status', CollaborationInvitationStatus::Declined->value)
            ->where('expires_at', '<=', now())
            ->where(fn (Builder $query) => $query->whereNotNull('email')->orWhereNotNull('snapshot')->orWhereNotNull('message')->orWhereNotNull('token_hash'))
            ->update(['email' => null, 'message' => null, 'snapshot' => null, 'token_hash' => null, 'updated_at' => now()]);

        // O índice do endereço do convite só serve o limite por endereço e a regra de repetição: passado o
        // mais longo dos dois prazos, apaga-se (minimização). O pedido para não receber fica noutra tabela.
        $invitationLimits = MaterialSharing::invitationLimits();
        CrossAccountShare::query()
            ->whereNotNull('invitation_address_hash')
            ->where('invited_at', '<=', now()->subDays(max($invitationLimits['window_days'], $limits['repeat_after_days'])))
            ->update(['invitation_address_hash' => null, 'updated_at' => now()]);

        // Só as que NUNCA foram aceites (`recipient_id` nulo): o registo de uma partilha aceite — mesmo
        // retirada depois — conserva-se enquanto existirem as contas envolvidas, já sem conteúdo.
        $purged = CrossAccountShare::query()
            ->where('expires_at', '<=', now()->subDays($limits['purge_after_days']))
            ->whereNull('recipient_id')
            ->whereIn('status', [CollaborationInvitationStatus::Expired->value, CollaborationInvitationStatus::Declined->value, CollaborationInvitationStatus::Revoked->value])
            ->delete();

        if ($expired > 0 || $purged > 0) {
            $this->audit->recordPlatformWithoutCauser('cross_account_share.swept', (string) __('Partilhas de materiais expiradas e eliminadas.'), [
                'expired' => $expired,
                'purged' => $purged,
            ]);
        }

        return ['expired' => $expired, 'purged' => $purged];
    }

    /**
     * Encerramento de uma conta: as partilhas que ENVIOU terminam e perdem a fotografia, o endereço,
     * o índice cego e a mensagem; nas que RECEBEU E ACEITOU sai o mesmo. As que ainda esperam a sua
     * resposta não se tocam — a rotina diária trata-as —, para que quem enviou não fique a saber que o
     * endereço tinha conta. As cópias são elementos da organização de quem copiou e seguem as regras
     * dessa organização.
     *
     * @return array{sent: int, received: int}
     */
    public function eraseFor(User $user): array
    {
        $sent = CrossAccountShare::query()
            ->where('sender_id', $user->getKey())
            ->where(fn (Builder $query) => $query->whereNotNull('snapshot')->orWhereNotNull('email')->orWhereNotNull('message')->orWhereNotNull('email_hash')->orWhereNotNull('token_hash')
                ->orWhereIn('status', [CollaborationInvitationStatus::Pending->value, CollaborationInvitationStatus::Accepted->value]))
            ->get(['id', 'status']);

        foreach ($sent as $share) {
            $ended = in_array($share->status, [CollaborationInvitationStatus::Pending, CollaborationInvitationStatus::Declined, CollaborationInvitationStatus::Accepted], true);

            CrossAccountShare::query()->whereKey($share->getKey())->update([
                'snapshot' => null,
                'email' => null,
                'email_hash' => null,
                'message' => null,
                'token_hash' => null,
                'invitation_address_hash' => null,
                'updated_at' => now(),
            ] + ($ended ? ['status' => CollaborationInvitationStatus::Revoked->value, 'revoked_at' => now()] : []));
        }

        // As recebidas e aceites (pela conta). As que esperam resposta ficam para a rotina diária.
        $received = CrossAccountShare::query()
            ->where('recipient_id', $user->getKey())
            ->where('sender_id', '!=', $user->getKey())
            ->where(fn (Builder $query) => $query->whereNotNull('snapshot')->orWhereNotNull('message')->orWhereNotNull('email')->orWhereNotNull('email_hash')->orWhereNotNull('token_hash'))
            ->update(['snapshot' => null, 'message' => null, 'email' => null, 'email_hash' => null, 'token_hash' => null, 'invitation_address_hash' => null, 'updated_at' => now()]);

        return ['sent' => $sent->count(), 'received' => $received];
    }

    /**
     * Quem sai ou é removido de uma instituição: as partilhas À ESPERA DE RESPOSTA de materiais
     * dessa organização terminam. As aceites ficam: as cópias são independentes. Corre dentro do
     * tenant da instituição; a tabela não tem âmbito e filtra-se pela organização de origem.
     */
    public function endPendingFromDepartingMember(User $member, int $organizationId, ?User $actor = null): int
    {
        $waiting = [CollaborationInvitationStatus::Pending->value, CollaborationInvitationStatus::Declined->value];

        // Bloqueadas, e o update volta a filtrar pelo estado: uma aceitação ao mesmo tempo não é sobreposta.
        $ids = CrossAccountShare::query()
            ->where('sender_id', $member->getKey())
            ->where('source_organization_id', $organizationId)
            ->whereIn('status', $waiting)
            ->lockForUpdate()
            ->pluck('id');

        if ($ids->isEmpty()) {
            return 0;
        }

        $ended = [
            'status' => CollaborationInvitationStatus::Revoked->value,
            'revoked_at' => now(),
            'email' => null,
            'message' => null,
            'snapshot' => null,
            'token_hash' => null,
            'updated_at' => now(),
        ];

        // Ainda dentro da validade: terminam por causa da saída e não contam para a suspensão dos convites
        // (não dependem de quem envia). As que já tinham terminado sem resposta (validade passada, à espera
        // da rotina) já contavam, e continuam a contar.
        CrossAccountShare::query()->whereKey($ids->all())->whereIn('status', $waiting)->where('expires_at', '>', now())
            ->update($ended + ['ended_on_departure' => true]);
        CrossAccountShare::query()->whereKey($ids->all())->whereIn('status', $waiting)->where('expires_at', '<=', now())
            ->update($ended);

        $this->audit->record('cross_account_share.revoked_on_departure', null, $actor ?? $member, (string) __('Partilhas de elementos com outras contas, à espera de resposta, terminadas porque um membro deixou a escola.'), [
            'member_id' => (int) $member->getKey(),
            'share_ids' => $ids->map(fn ($id): int => (int) $id)->values()->all(),
        ]);

        return $ids->count();
    }

    // ------------------------------------------------------------ internos

    /**
     * @param  Builder<CrossAccountShare>  $query
     * @return Builder<CrossAccountShare>
     */
    private function fromActiveSenders(Builder $query): Builder
    {
        return $query->fromActiveSenders();
    }

    private function lockedVisibleTo(CrossAccountShare $share, User $recipient): CrossAccountShare
    {
        /** @var CrossAccountShare|null $locked */
        $locked = $this->pendingFor($recipient)->whereKey($share->getKey())->lockForUpdate()->first();

        abort_if($locked === null, 404);

        return $locked;
    }

    private function ensureWithinLimits(User $sender): void
    {
        $limits = MaterialSharing::limits();
        $startOfDay = Carbon::now('Europe/Lisbon')->startOfDay()->utc();

        $today = CrossAccountShare::query()
            ->where('sender_id', $sender->getKey())
            ->where('created_at', '>=', $startOfDay)
            ->count();

        if ($today >= $limits['per_day']) {
            throw ValidationException::withMessages(['email' => (string) __('Atingiu o limite de :count partilhas por dia. Tem de esperar até amanhã para partilhar de novo.', ['count' => $limits['per_day']])]);
        }

        $pending = CrossAccountShare::query()
            ->where('sender_id', $sender->getKey())
            ->whereIn('status', [CollaborationInvitationStatus::Pending->value, CollaborationInvitationStatus::Declined->value])
            ->where('expires_at', '>', now())
            ->count();

        if ($pending >= $limits['pending']) {
            throw ValidationException::withMessages(['email' => (string) __('Tem :count partilhas à espera de resposta, o máximo. Tem de esperar que terminem, ou retire alguma.', ['count' => $limits['pending']])]);
        }
    }

    /**
     * O mesmo elemento para o mesmo endereço: recusado enquanto houver uma partilha à espera de
     * resposta ou aceite; depois de uma que terminou sem aceitação, só `repeat_after_days` depois do
     * fim da VALIDADE — também se foi recusada ou retirada antes de aceite —, para que a data nunca
     * revele uma recusa. Uma que foi aceite e depois retirada não impede de enviar de novo.
     */
    private function ensureMayRepeat(User $sender, Instrument $instrument, string $hash): void
    {
        $previous = CrossAccountShare::query()
            ->where('sender_id', $sender->getKey())
            ->where('email_hash', $hash)
            ->where('source_organization_id', $instrument->organization_id)
            ->where('source_material_id', $instrument->getKey())
            ->where(fn (Builder $counting) => $counting
                ->whereIn('status', [CollaborationInvitationStatus::Pending->value, CollaborationInvitationStatus::Declined->value, CollaborationInvitationStatus::Expired->value, CollaborationInvitationStatus::Accepted->value])
                ->orWhere(fn (Builder $revoked) => $revoked
                    ->where('status', CollaborationInvitationStatus::Revoked->value)
                    ->whereNull('recipient_id')))
            ->orderByDesc('expires_at')
            ->first();

        if ($previous === null) {
            return;
        }

        if ($previous->isAccepted()) {
            // Aceite: para enviar uma versão nova, retira-se a anterior (e a pessoa deixa de a ver).
            throw ValidationException::withMessages(['email' => (string) __('Já partilhou este elemento com este endereço e a pessoa aceitou. Para enviar uma versão nova, retire primeiro a anterior em «Partilhados por mim»: deixa de estar na lista da outra pessoa, e as cópias que fez continuam a ser dela.')]);
        }

        if ($previous->expires_at->isFuture() && $previous->status !== CollaborationInvitationStatus::Revoked) {
            throw ValidationException::withMessages(['email' => (string) __('Já partilhou este elemento com este endereço; a partilha ainda está à espera de resposta.')]);
        }

        // Desde o INÍCIO do dia (Lisboa): a data que se promete («a partir de 28/11», também na
        // confirmação de retirar e de recusar) vale desde as 00:00 desse dia.
        $from = $previous->expires_at->copy()->addDays(MaterialSharing::limits()['repeat_after_days'])->timezone('Europe/Lisbon')->startOfDay();

        if ($from->isFuture()) {
            throw ValidationException::withMessages(['email' => (string) __('Só pode voltar a partilhar este elemento com este endereço a partir de :date.', ['date' => $from->timezone('Europe/Lisbon')->format('d/m/Y')])]);
        }
    }

    /**
     * A conta a quem o aviso pode ir: existe, tem o email confirmado, não está anonimizada nem
     * desativada, aceita convites e não bloqueou quem envia. Nulo em qualquer outro caso.
     */
    private function deliverableRecipient(int $senderId, string $email): ?User
    {
        $candidate = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->whereNotNull('email_verified_at')
            ->whereNull('anonymized_at')
            ->whereNull('deactivated_at')
            ->first();

        if ($candidate === null
            || (int) $candidate->getKey() === $senderId
            || ! PersonalCollaborationSetting::acceptsInvitations($candidate)
            || CollaborationBlock::query()->where('blocker_id', $candidate->getKey())->where('blocked_id', $senderId)->exists()
        ) {
            return null;
        }

        return $candidate;
    }

    private function message(?string $message): ?string
    {
        $message = $message === null ? null : trim((string) preg_replace("/[ \t]+/u", ' ', str_replace("\r\n", "\n", $message)));

        if ($message === null || $message === '') {
            return null;
        }

        $max = MaterialSharing::limits()['message_max'];

        if (mb_strlen($message) > $max) {
            throw ValidationException::withMessages(['message' => (string) __('A mensagem tem no máximo :max carateres.', ['max' => $max])]);
        }

        $link = ContactDetails::linkFragment($message);

        if ($link !== null) {
            throw ValidationException::withMessages(['message' => (string) __('A mensagem não pode ter ligações (em «:fragment»). Se é uma abreviatura ou o fim de uma frase, deixe um espaço depois do ponto.', ['fragment' => mb_strimwidth($link, 0, 40, '…')])]);
        }

        return $message;
    }
}
