<?php

namespace App\Support\Sharing;

use App\Models\User;
use App\Support\Collaboration\PersonalCollaboration;
use App\Support\Entitlements\Entitlements;
use App\Support\InternalDemo\InternalDemo;
use App\Support\Legal\PrivacyVersion;
use App\Support\PilotSandbox\PilotSandbox;
use App\Support\Privacy\BlindIndex;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * O ÚNICO SÍTIO que responde a «a partilha de materiais entre contas está ligada, e esta pessoa
 * pode usá-la?» (docs/partilha-de-materiais-entre-contas.md).
 *
 * DESLIGADA POR CHAVE (`lapis.material_sharing_enabled`), e só com a colaboração entre contas
 * pessoais também ligada (reutiliza os bloqueios, as preferências e os avisos por email). Sem as
 * duas, nada existe: as rotas respondem 404, as páginas e as props partilhadas ficam como eram.
 *
 * AS CAPACIDADES LEEM-SE DA ORGANIZAÇÃO ATUAL, onde o material vive: `collaboration` (todos os
 * planos) para receber, consultar, copiar e retirar o que se partilhou; `collaboration_initiate`
 * (Pro e Institucional) para iniciar. Quem desce de plano continua a ver e a retirar o que
 * partilhou, mas não envia nada novo.
 *
 * ENVIAR EXIGE TAMBÉM OS TEXTOS LEGAIS EM VIGOR (`lapis.legal.material_sharing_effective_from`): sem
 * essa data, ou antes dela, o servidor recusa o envio mesmo com a chave ligada (legalInForce).
 *
 * A VALIDADE E A ELIMINAÇÃO SÃO AS DA COLABORAÇÃO ENTRE CONTAS (`lapis.personal_collaboration`:
 * `invitation_days`, `repeat_after_days`, `purge_after_days`), que os textos legais citam.
 *
 * O SUPORTE EM SESSÃO DE ACOMPANHAMENTO NÃO PARTICIPA: nem envia, nem aceita, nem copia, nem vê.
 */
final class MaterialSharing
{
    public function __construct(private readonly Entitlements $entitlements) {}

    public static function enabled(): bool
    {
        return (bool) config('lapis.material_sharing_enabled', false) && PersonalCollaboration::enabled();
    }

    /**
     * @return array{pending_days: int, per_day: int, pending: int, repeat_after_days: int, purge_after_days: int, message_max: int}
     */
    public static function limits(): array
    {
        $limits = (array) config('lapis.material_sharing', []);
        $collaboration = PersonalCollaboration::limits();

        return [
            'pending_days' => $collaboration['invitation_days'],
            'per_day' => (int) ($limits['per_day'] ?? 30),
            'pending' => (int) ($limits['pending'] ?? 50),
            'repeat_after_days' => $collaboration['repeat_after_days'],
            'purge_after_days' => $collaboration['purge_after_days'],
            'message_max' => (int) ($limits['message_max'] ?? 500),
        ];
    }

    /**
     * OS CONVITES A QUEM NÃO TEM CONTA estão ligados: a partilha está ligada e a versão dos textos legais
     * que os descreve já vigora (`lapis.legal.material_sharing_invitations_effective_from`, que só vale
     * com a da partilha também em vigor — PrivacyVersion). Não há outra chave: a data é o interruptor.
     * Sem ela, a um endereço sem conta nada é enviado, e as páginas ficam como eram.
     */
    public static function invitationsEnabled(): bool
    {
        return self::enabled() && PrivacyVersion::describesMaterialSharingInvitations();
    }

    /**
     * Os limites dos convites a quem não tem conta (`lapis.material_sharing.invitations`). Nenhum muda a
     * resposta a quem envia: quando um trava, o convite não sai.
     *
     * @return array{per_day: int, pending: int, per_address: int, refusals: int, window_days: int}
     */
    public static function invitationLimits(): array
    {
        $limits = (array) config('lapis.material_sharing.invitations', []);

        return [
            'per_day' => (int) ($limits['per_day'] ?? 10),
            'pending' => (int) ($limits['pending'] ?? 20),
            'per_address' => (int) ($limits['per_address'] ?? 3),
            'refusals' => (int) ($limits['refusals'] ?? 5),
            'window_days' => (int) ($limits['window_days'] ?? 30),
        ];
    }

    /**
     * A versão dos textos legais que descreve a partilha já vigora: há uma data
     * (`lapis.legal.material_sharing_effective_from`, AAAA-MM-DD, válida) e já chegou, no fuso da
     * aplicação. Sem ela não se envia nada. A mesma leitura que PrivacyVersion faz das outras datas.
     */
    public static function legalInForce(): bool
    {
        $configured = config('lapis.legal.material_sharing_effective_from');

        if (! is_string($configured) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $configured) !== 1) {
            return false;
        }

        $timezone = (string) config('app.timezone');

        try {
            $at = CarbonImmutable::createFromFormat('Y-m-d', $configured, $timezone);
        } catch (Throwable) {
            return false;
        }

        return $at !== null
            && $at->toDateString() === $configured
            && $at->startOfDay()->lessThanOrEqualTo(CarbonImmutable::now($timezone));
    }

    /** O índice cego de um endereço, próprio desta funcionalidade (não se cruza com o dos convites). */
    public static function emailHash(string $email): string
    {
        return BlindIndex::of('material-share:'.mb_strtolower(trim($email)));
    }

    /**
     * O índice cego do endereço CANÓNICO de um convite a quem não tem conta: em minúsculas, sem o
     * `+sufixo` da parte local e, no Gmail (`gmail.com`, `googlemail.com`), sem os pontos dela. É o que
     * o pedido para não receber convites e o limite por endereço reconhecem: `ana+x@gmail.com` e
     * `a.na@googlemail.com` são o mesmo endereço. Prefixo próprio: não se cruza com `emailHash`.
     */
    public static function invitationAddressHash(string $email): string
    {
        $email = mb_strtolower(trim($email));
        $at = mb_strrpos($email, '@');

        if ($at !== false) {
            $local = mb_substr($email, 0, $at);
            $domain = mb_substr($email, $at + 1);
            // Um `+` no início da parte local não é um sufixo: fica.
            $plus = mb_strlen($local) > 1 ? mb_strpos($local, '+', 1) : false;
            $local = $plus === false ? $local : mb_substr($local, 0, $plus);

            if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
                $local = str_replace('.', '', $local);
                $domain = 'gmail.com';
            }

            $email = $local.'@'.$domain;
        }

        return BlindIndex::of('material-share-invitation:'.$email);
    }

    public static function inSupportSession(): bool
    {
        $request = request();

        return $request->hasSession() && $request->session()->has('impersonator_id');
    }

    /** Vê a área, recebe, aceita, copia e retira o que partilhou (organização atual com `collaboration`). */
    public function participates(?User $user): bool
    {
        return $user !== null
            && self::enabled()
            && ! self::inSupportSession()
            && $user->anonymized_at === null
            // A conta de demonstração interna não partilha nem recebe materiais (`InternalDemo`).
            && ! InternalDemo::involvesUser($user)
            // Nem a partir da organização de ensaio: a pessoa volta à sua para isso (`PilotSandbox`).
            && ! PilotSandbox::isCurrent()
            && $this->entitlements->allows('collaboration');
    }

    /**
     * Porque é que quem participa não pode iniciar: a data legal ainda não vigora, o email está por
     * confirmar, ou o plano da organização atual não inclui `collaboration_initiate`.
     *
     * @return 'legal'|'unverified'|'plan'
     */
    public function initiateBlockedReason(User $user): string
    {
        return match (true) {
            ! self::legalInForce() => 'legal',
            ! $user->hasVerifiedEmail() => 'unverified',
            default => 'plan',
        };
    }

    /** Pode partilhar materiais da organização atual com outras contas (`collaboration_initiate`). */
    public function mayInitiate(?User $user): bool
    {
        return $this->participates($user)
            && self::legalInForce()
            && $user?->hasVerifiedEmail() === true
            && $this->entitlements->allows('collaboration_initiate');
    }
}
