<?php

namespace App\Actions\Collaboration;

use App\Models\CollaborationBlock;
use App\Models\CollaborationInvitation;
use App\Models\CollaborationInvitationChannel;
use App\Models\CollaborationInvitationStatus;
use App\Models\CollaborationRelationship;
use App\Models\PersonalCollaborationSetting;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Collaboration\ContactDetails;
use App\Support\Collaboration\PersonalCollaboration;
use App\Support\Collaboration\PersonalCollaborationNotice;
use App\Support\Collaboration\PersonalCollaborationNotifier;
use App\Support\InternalDemo\InternalDemo;
use App\Support\PilotSandbox\PilotSandbox;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Os convites de colaboração entre contas pessoais (docs/colaboracao-entre-contas-pessoais.md,
 * secções 2 e 8): convidar por endereço ou por código, aceitar, recusar, revogar.
 *
 * SEM ENUMERAÇÃO. A resposta a «convidar» é sempre a mesma, exista ou não uma conta com o
 * endereço, aceite ela convites ou não, tenha bloqueado quem convida ou não. Atingido um limite,
 * a resposta diz só que é preciso esperar. O aviso por email sai depois da resposta.
 *
 * UMA RECUSA NÃO SE COMUNICA: para quem convidou, o convite fica «sem resposta» e expira.
 *
 * Auditoria só com ids e códigos (`recordPlatform`, fora de qualquer organização): nunca o
 * endereço, nunca a linha de apresentação.
 */
class CollaborationInvitations
{
    /** Sem ambiguidades (sem 0/O, 1/I/L). */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly AuditLog $audit,
        private readonly PersonalCollaborationNotifier $notifier,
        private readonly PersonalCollaboration $collaboration,
    ) {}

    public function inviteByEmail(User $inviter, string $email, ?string $introduction): CollaborationInvitation
    {
        $email = mb_strtolower(trim($email));
        $introduction = $this->introduction($introduction);

        if ($email === mb_strtolower((string) $inviter->email)) {
            throw ValidationException::withMessages(['email' => (string) __('Esse é o seu próprio endereço.')]);
        }

        // A conta de demonstração interna não convida nem é convidada (`InternalDemo`).
        InternalDemo::assertIsolated('email', users: [$inviter], emails: [$email]);
        // Nada se convida a partir da organização de ensaio (`PilotSandbox`).
        PilotSandbox::assertNotSandbox('email');

        return $this->send(
            $inviter,
            PersonalCollaboration::emailHash($email),
            ['email' => $email],
            $introduction,
            fn (): ?User => $this->deliverableInvitee($inviter, $email),
        );
    }

    /**
     * Convidar quem se encontrou na PESQUISA PELO NOME (ColleagueSearch::resolve já verificou que
     * ainda pode ser encontrado e convidado). As mesmas regras, limites e aviso do convite por
     * endereço; o endereço não entra no convite, porque quem convida não o conhece.
     */
    public function inviteFound(User $inviter, User $invitee, ?string $introduction): CollaborationInvitation
    {
        InternalDemo::assertIsolated('reference', users: [$inviter, $invitee]);
        PilotSandbox::assertNotSandbox('reference');

        if (CollaborationRelationship::activeBetween((int) $inviter->getKey(), (int) $invitee->getKey()) !== null) {
            throw ValidationException::withMessages(['reference' => (string) __('Já colabora com esta pessoa.')]);
        }

        return $this->send(
            $inviter,
            PersonalCollaboration::personHash($invitee),
            ['invitee_id' => $invitee->getKey(), 'by_name' => true],
            $this->introduction($introduction),
            fn (): User => $invitee,
            byName: true,
        );
    }

    /**
     * @param  array<string, mixed>  $addressee
     * @param  Closure(): ?User  $recipient  a quem o aviso por email pode ir
     */
    private function send(User $inviter, string $hash, array $addressee, ?string $introduction, Closure $recipient, bool $byName = false): CollaborationInvitation
    {
        return DB::transaction(function () use ($inviter, $hash, $addressee, $introduction, $recipient, $byName): CollaborationInvitation {
            // Bloqueia a conta de quem convida: dois envios ao mesmo tempo não passam os limites.
            User::query()->whereKey($inviter->getKey())->lockForUpdate()->first();

            $this->ensureWithinLimits($inviter, $byName ? 'reference' : 'email');
            $this->ensureMayRepeat($inviter, $hash, $byName);

            $invitation = new CollaborationInvitation;
            $invitation->forceFill([
                ...$addressee,
                'inviter_id' => $inviter->getKey(),
                'channel' => CollaborationInvitationChannel::Email,
                'email_hash' => $hash,
                'introduction' => $introduction,
                'status' => CollaborationInvitationStatus::Pending,
                'expires_at' => now()->addDays(PersonalCollaboration::limits()['invitation_days']),
            ])->save();

            $this->audit->recordPlatform('collaboration_invitation.created', $inviter, (string) __('Convite de colaboração criado.'), [
                'invitation_id' => $invitation->getKey(),
                'channel' => $byName ? 'name' : 'email',
                'has_introduction' => $introduction !== null,
            ]);

            $this->notifier->notify($recipient(), PersonalCollaborationNotice::Invitation);

            return $invitation;
        });
    }

    /**
     * Um convite por CÓDIGO: devolve o código em claro UMA vez (só o hash fica guardado).
     *
     * @return array{0: CollaborationInvitation, 1: string}
     */
    public function createCode(User $inviter, ?string $introduction): array
    {
        InternalDemo::assertIsolated('introduction', users: [$inviter]);
        PilotSandbox::assertNotSandbox('introduction');

        $introduction = $this->introduction($introduction);

        return DB::transaction(function () use ($inviter, $introduction): array {
            User::query()->whereKey($inviter->getKey())->lockForUpdate()->first();

            $this->ensureWithinLimits($inviter);

            do {
                $code = $this->newCode();
            } while (CollaborationInvitation::query()->where('code_hash', self::codeHash($code))->exists());

            $invitation = new CollaborationInvitation;
            $invitation->forceFill([
                'inviter_id' => $inviter->getKey(),
                'channel' => CollaborationInvitationChannel::Code,
                'code_hash' => self::codeHash($code),
                'introduction' => $introduction,
                'status' => CollaborationInvitationStatus::Pending,
                'expires_at' => now()->addDays(PersonalCollaboration::limits()['invitation_days']),
            ])->save();

            $this->audit->recordPlatform('collaboration_invitation.created', $inviter, (string) __('Convite de colaboração criado.'), [
                'invitation_id' => $invitation->getKey(),
                'channel' => 'code',
                'has_introduction' => $introduction !== null,
            ]);

            return [$invitation, $code];
        });
    }

    /**
     * Quem recebeu o código escreve-o: é a aceitação. Qualquer código que não sirva — inexistente,
     * expirado, já usado, de si próprio, de quem bloqueou ou foi bloqueado — tem a MESMA resposta.
     */
    public function redeemCode(User $invitee, string $code): CollaborationRelationship
    {
        $hash = self::codeHash($code);

        return DB::transaction(function () use ($invitee, $hash): CollaborationRelationship {
            /** @var CollaborationInvitation|null $invitation */
            $invitation = CollaborationInvitation::query()
                ->where('code_hash', $hash)
                ->where('channel', CollaborationInvitationChannel::Code->value)
                ->lockForUpdate()
                ->first();

            if ($invitation === null
                || ! $invitation->isOpen()
                || (int) $invitation->inviter_id === (int) $invitee->getKey()
                || CollaborationBlock::between((int) $invitation->inviter_id, (int) $invitee->getKey())
                || $invitation->inviter()->value('anonymized_at') !== null
            ) {
                throw ValidationException::withMessages(['code' => (string) __('Esse código não é válido ou já expirou.')]);
            }

            return $this->accepted($invitation, $invitee);
        });
    }

    /**
     * Aceitar um convite por ENDEREÇO que esta pessoa vê (PersonalCollaboration::invitationsFor).
     * Um convite que ela não vê responde 404 — quem chama decide.
     */
    public function accept(CollaborationInvitation $invitation, User $invitee): CollaborationRelationship
    {
        return DB::transaction(function () use ($invitation, $invitee): CollaborationRelationship {
            $locked = $this->lockedVisibleTo($invitation, $invitee);

            return $this->accepted($locked, $invitee);
        });
    }

    public function decline(CollaborationInvitation $invitation, User $invitee, bool $block = false): void
    {
        DB::transaction(function () use ($invitation, $invitee, $block): void {
            $locked = $this->lockedVisibleTo($invitation, $invitee);

            $locked->forceFill([
                'status' => CollaborationInvitationStatus::Declined,
                'invitee_id' => $invitee->getKey(),
                'responded_at' => now(),
                // O endereço fica até ao fim da validade (`sweep`): é o que quem convidou lê na sua
                // lista, e vê-lo desaparecer diria que o convite foi recusado.
            ])->save();

            // Outro convite da mesma pessoa, pelo outro meio (endereço ou nome), tem a mesma resposta.
            CollaborationInvitation::query()
                ->where('inviter_id', $locked->inviter_id)
                ->where('status', CollaborationInvitationStatus::Pending->value)
                ->whereIn('email_hash', [PersonalCollaboration::emailHash((string) $invitee->email), PersonalCollaboration::personHash($invitee)])
                ->update(['status' => CollaborationInvitationStatus::Declined->value, 'invitee_id' => $invitee->getKey(), 'responded_at' => now(), 'updated_at' => now()]);

            $this->audit->recordPlatform('collaboration_invitation.declined', $invitee, (string) __('Convite de colaboração recusado.'), [
                'invitation_id' => $locked->getKey(),
                'blocked' => $block,
            ]);

            if ($block) {
                app(CollaborationRelationships::class)->block($invitee, (int) $locked->inviter_id);
            }
        });
    }

    public function revoke(CollaborationInvitation $invitation, User $inviter): void
    {
        DB::transaction(function () use ($invitation, $inviter): void {
            /** @var CollaborationInvitation $locked */
            $locked = CollaborationInvitation::query()->whereKey($invitation->getKey())->lockForUpdate()->firstOrFail();

            if ((int) $locked->inviter_id !== (int) $inviter->getKey()) {
                abort(404);
            }

            if (! in_array($locked->status, [CollaborationInvitationStatus::Pending, CollaborationInvitationStatus::Declined], true) || $locked->expires_at->isPast()) {
                throw ValidationException::withMessages(['invitation' => (string) __('Este convite já não está à espera de resposta.')]);
            }

            $locked->forceFill(['status' => CollaborationInvitationStatus::Revoked, 'email' => null])->save();

            $this->audit->recordPlatform('collaboration_invitation.revoked', $inviter, (string) __('Convite de colaboração revogado.'), [
                'invitation_id' => $locked->getKey(),
            ]);
        });
    }

    /**
     * Os convites que terminaram sem relação (expirados, recusados, revogados) eliminam-se
     * `purge_after_days` depois do fim; os pendentes passados da validade passam a expirados.
     *
     * @return array{expired: int, purged: int}
     */
    public function sweep(): array
    {
        $limits = PersonalCollaboration::limits();

        $expired = CollaborationInvitation::query()
            ->where('status', CollaborationInvitationStatus::Pending->value)
            ->where('expires_at', '<=', now())
            ->update(['status' => CollaborationInvitationStatus::Expired->value, 'email' => null, 'updated_at' => now()]);

        // O endereço de um convite recusado sai com o dos outros: no fim da validade.
        CollaborationInvitation::query()
            ->where('status', CollaborationInvitationStatus::Declined->value)
            ->where('expires_at', '<=', now())
            ->whereNotNull('email')
            ->update(['email' => null, 'updated_at' => now()]);

        $cutoff = now()->subDays($limits['purge_after_days']);

        $purged = CollaborationInvitation::query()
            ->whereIn('status', [CollaborationInvitationStatus::Expired->value, CollaborationInvitationStatus::Declined->value, CollaborationInvitationStatus::Revoked->value])
            ->where('expires_at', '<=', $cutoff)
            ->delete();

        if ($expired > 0 || $purged > 0) {
            $this->audit->recordPlatformWithoutCauser('collaboration_invitation.swept', (string) __('Convites de colaboração expirados e eliminados.'), [
                'expired' => $expired,
                'purged' => $purged,
            ]);
        }

        return ['expired' => $expired, 'purged' => $purged];
    }

    public static function codeHash(string $code): string
    {
        return hash('sha256', 'collaboration-code:'.strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code)));
    }

    // ------------------------------------------------------------ internos

    private function accepted(CollaborationInvitation $invitation, User $invitee): CollaborationRelationship
    {
        // O ponto único por onde nasce uma relação (código ou endereço): nunca com a conta de
        // demonstração interna, de um lado ou do outro (`InternalDemo`).
        InternalDemo::assertIsolated('code', users: [$invitee, $invitation->inviter()->first()]);

        $inviterId = (int) $invitation->inviter_id;
        $key = CollaborationRelationship::keyFor($inviterId, (int) $invitee->getKey());

        $relationship = CollaborationRelationship::query()->where('active_key', $key)->lockForUpdate()->first();

        if ($relationship === null) {
            $relationship = new CollaborationRelationship;
            $relationship->forceFill([
                'user_one_id' => min($inviterId, (int) $invitee->getKey()),
                'user_two_id' => max($inviterId, (int) $invitee->getKey()),
                'active_key' => $key,
                'invitation_id' => $invitation->getKey(),
                'started_at' => now(),
            ])->save();

            $this->audit->recordPlatform('collaboration_relationship.started', $invitee, (string) __('Relação de colaboração iniciada.'), [
                'relationship_id' => $relationship->getKey(),
                'invitation_id' => $invitation->getKey(),
            ]);
        }

        $invitation->forceFill([
            'status' => CollaborationInvitationStatus::Accepted,
            'invitee_id' => $invitee->getKey(),
            'responded_at' => now(),
            'email' => null,
        ])->save();

        $this->audit->recordPlatform('collaboration_invitation.accepted', $invitee, (string) __('Convite de colaboração aceite.'), [
            'invitation_id' => $invitation->getKey(),
            'relationship_id' => $relationship->getKey(),
        ]);

        return $relationship;
    }

    private function lockedVisibleTo(CollaborationInvitation $invitation, User $invitee): CollaborationInvitation
    {
        /** @var CollaborationInvitation $locked */
        $locked = CollaborationInvitation::query()->whereKey($invitation->getKey())->lockForUpdate()->firstOrFail();

        $visible = $this->collaboration->invitationsFor($invitee)->contains(fn (CollaborationInvitation $candidate): bool => (int) $candidate->getKey() === (int) $locked->getKey());

        if (! $visible) {
            abort(404);
        }

        return $locked;
    }

    private function ensureWithinLimits(User $inviter, string $field = 'email'): void
    {
        $limits = PersonalCollaboration::limits();
        $startOfDay = Carbon::now('Europe/Lisbon')->startOfDay()->utc();

        $today = CollaborationInvitation::query()
            ->where('inviter_id', $inviter->getKey())
            ->where('created_at', '>=', $startOfDay)
            ->count();

        if ($today >= $limits['invitations_per_day']) {
            throw ValidationException::withMessages([$field => (string) __('Atingiu o limite de :count convites por dia. Pode convidar de novo amanhã.', ['count' => $limits['invitations_per_day']])]);
        }

        $pending = CollaborationInvitation::query()
            ->where('inviter_id', $inviter->getKey())
            ->whereIn('status', [CollaborationInvitationStatus::Pending->value, CollaborationInvitationStatus::Declined->value])
            ->where('expires_at', '>', now())
            ->count();

        if ($pending >= $limits['pending_invitations']) {
            throw ValidationException::withMessages([$field => (string) __('Tem :count convites à espera de resposta, o máximo. Espere que expirem ou revogue algum.', ['count' => $limits['pending_invitations']])]);
        }
    }

    /**
     * Repetir um convite ao mesmo endereço (ou à mesma pessoa) só `repeat_after_days` depois de o anterior terminar.
     * A data conta-se do fim da VALIDADE do anterior — também se tiver sido recusado —, para que a
     * data dita a quem convida nunca revele uma recusa.
     */
    private function ensureMayRepeat(User $inviter, string $hash, bool $byName): void
    {
        $previous = CollaborationInvitation::query()
            ->where('inviter_id', $inviter->getKey())
            ->where('email_hash', $hash)
            ->repeatable()
            ->orderByDesc('expires_at')
            ->first();

        if ($previous === null) {
            return;
        }

        if ($previous->expires_at->isFuture()) {
            throw ValidationException::withMessages($byName
                ? ['reference' => (string) __('Já tem um convite à espera de resposta para esta pessoa.')]
                : ['email' => (string) __('Já tem um convite à espera de resposta para este endereço.')]);
        }

        $from = $previous->repeatableFrom();

        if ($from->isFuture()) {
            $date = ['date' => $from->timezone('Europe/Lisbon')->format('d/m/Y')];

            throw ValidationException::withMessages($byName
                ? ['reference' => (string) __('Só pode voltar a convidar esta pessoa a partir de :date.', $date)]
                : ['email' => (string) __('Só pode voltar a convidar este endereço a partir de :date.', $date)]);
        }
    }

    /**
     * A conta a quem o aviso por email pode ir: existe, tem o endereço verificado, aceita convites
     * e não bloqueou quem convida. Nulo em qualquer outro caso — e quem convida nunca sabe qual.
     */
    private function deliverableInvitee(User $inviter, string $email): ?User
    {
        $candidate = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->whereNotNull('email_verified_at')
            ->whereNull('anonymized_at')
            ->first();

        if ($candidate === null
            || ! PersonalCollaborationSetting::acceptsInvitations($candidate)
            || CollaborationBlock::query()->where('blocker_id', $candidate->getKey())->where('blocked_id', $inviter->getKey())->exists()
        ) {
            return null;
        }

        return $candidate;
    }

    private function introduction(?string $introduction): ?string
    {
        $introduction = $introduction === null ? null : trim((string) preg_replace('/\s+/u', ' ', $introduction));

        if ($introduction === null || $introduction === '') {
            return null;
        }

        if (mb_strlen($introduction) > PersonalCollaboration::limits()['introduction_max']) {
            throw ValidationException::withMessages(['introduction' => (string) __('A apresentação tem no máximo :max carateres.', ['max' => PersonalCollaboration::limits()['introduction_max']])]);
        }

        $link = ContactDetails::linkFragment($introduction);

        if ($link !== null) {
            throw ValidationException::withMessages(['introduction' => (string) __('A apresentação não pode ter ligações (em «:fragment»). Se é uma abreviatura ou o fim de uma frase, deixe um espaço depois do ponto.', ['fragment' => mb_strimwidth($link, 0, 40, '…')])]);
        }

        return $introduction;
    }

    private function newCode(): string
    {
        $alphabet = self::CODE_ALPHABET;
        $code = '';

        for ($i = 0; $i < 12; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return substr($code, 0, 4).'-'.substr($code, 4, 4).'-'.substr($code, 8, 4);
    }
}
