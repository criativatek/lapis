<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Console\Command;

/**
 * Concede ou retira, no servidor, a autorização PRÓPRIA de consultar no backoffice o registo das aceitações das
 * condições de utilização (`can_view_legal_acceptances`) a um administrador da plataforma. Ser administrador não
 * chega e a autorização não é concedida por omissão. Fica na auditoria de plataforma, sem causador (é a consola).
 */
class GrantLegalAcceptancesAccess extends Command
{
    protected $signature = 'lapis:legal-acceptances-access
        {email}
        {--revoke : Remove the authorisation instead of granting it}';

    protected $description = 'Grant or revoke, for a platform admin, access to the record of accepted terms in the backoffice';

    public function handle(AuditLog $audit): int
    {
        $email = $this->argument('email');
        $user = is_string($email) ? User::where('email', $email)->first() : null;

        if ($user === null) {
            $this->error('Nenhum utilizador com esse email.');

            return self::FAILURE;
        }

        $grant = ! $this->option('revoke');

        if ($grant && ! $user->isPlatformAdmin()) {
            $this->error("{$user->email} não é administrador da plataforma; a autorização não se concede a quem não o é.");

            return self::FAILURE;
        }

        if ($user->can_view_legal_acceptances === $grant) {
            $this->info('Sem alterações.');

            return self::SUCCESS;
        }

        $user->forceFill(['can_view_legal_acceptances' => $grant])->save();

        $audit->recordPlatformWithoutCauser(
            $grant ? 'admin.legal_acceptances_access_granted' : 'admin.legal_acceptances_access_revoked',
            $grant
                ? 'Concedida no servidor a autorização de consultar as aceitações das condições de utilização.'
                : 'Retirada no servidor a autorização de consultar as aceitações das condições de utilização.',
            ['target_user_id' => $user->id, 'via' => 'console'],
        );

        $this->info($grant
            ? "{$user->email} pode agora consultar as aceitações das condições de utilização no backoffice."
            : "{$user->email} deixou de poder consultar as aceitações das condições de utilização.");

        return self::SUCCESS;
    }
}
