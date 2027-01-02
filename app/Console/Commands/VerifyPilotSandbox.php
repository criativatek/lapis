<?php

namespace App\Console\Commands;

use App\Actions\PilotSandbox\ProvisionPilotSandbox;
use App\Console\Commands\Concerns\RunsPilotSandbox;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Support\Commercial\CommercialFilters;
use App\Support\Commercial\CommercialListing;
use App\Support\Commercial\EffectiveSubscriptions;
use App\Support\InternalDemo\InternalDemo;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Trial\TrialNotices;
use App\Support\Usage\UsageClassification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Confere, só a ler, a organização de ensaio e as exclusões dela, nos dados. */
class VerifyPilotSandbox extends Command
{
    use RunsPilotSandbox;

    protected $signature = 'lapis:pilot-sandbox:verify {--user= : O id da pessoa, se LAPIS_AI_PILOT_USER_IDS tiver mais do que uma}';

    protected $description = 'Só de leitura: confere a organização de ensaio e as suas exclusões';

    /** @var list<string> */
    private array $problems = [];

    public function handle(
        ProvisionPilotSandbox $provision,
        CurrentOrganization $currentOrganization,
        CommercialListing $listing,
        EffectiveSubscriptions $effective,
    ): int {
        $this->problems = [];

        try {
            $person = $provision->holder($this->userOption());
        } catch (Throwable $exception) {
            return $this->refused($exception);
        }

        $organization = $provision->existing($person);

        if ($organization === null) {
            $this->line('RESULTADO=NAO_CONFORME motivo=sem_organizacao_de_ensaio');

            return self::FAILURE;
        }

        $id = (int) $organization->getKey();
        $this->line('organizacao_id='.$id);
        $this->line('organizacao_ulid='.$organization->ulid);
        $this->line('conta_id='.$person->getKey());

        $members = DB::table('organization_memberships')->where('organization_id', $id)->pluck('user_id')->map(fn (mixed $value): int => (int) $value)->all();
        $this->line('retirada='.(int) ($members === []));
        $this->check('dono', (int) ((int) $organization->owner_id === (int) $person->getKey()), 1);
        $this->check('membros_alheios', count(array_diff($members, [(int) $person->getKey()])), 0);
        $this->check('marca_demonstracao', (int) $organization->is_internal_demo, 0);
        $this->check('marca_teste', (int) $organization->is_test_account, 1);
        $this->check('classificacao_utilizacao_teste', (int) ($organization->usage_classification === UsageClassification::Test->value), 1);

        $inForce = $effective->inForce([$id])->get($id);
        // Retirada, o plano está terminado.
        $this->check('plano_pro_em_vigor', (int) ($inForce instanceof OrganizationSubscription && $inForce->plan?->key === 'pro'), $members === [] ? 0 : 1);

        $currentOrganization->runFor($organization, function (): void {
            $names = StudentIdentity::query()->pluck('display_name');
            $this->line('alunos='.$names->count());
            $this->check('alunos_todos_ficticios', (int) ($names->isNotEmpty() && $names->every(fn (mixed $name): bool => preg_match(InternalDemo::FICTITIOUS_STUDENT, (string) $name) === 1)), 1);
        });

        $this->check('comercial_na_listagem_e_csv', $listing->query(new CommercialFilters)->where('organization_id', $id)->count(), 0);
        $this->check('comercial_lugar_fundador', DB::table('founder_seats')->where('organization_id', $id)->count(), 0);
        $this->check('comercial_pagamentos', DB::table('subscription_payments')->where('organization_id', $id)->count(), 0);
        $this->check('trial_excluida_dos_avisos', (int) TrialNotices::isTestOrInternal($organization), 1);
        $this->check('trial_avisos_registados', DB::table('trial_reminders')->where('organization_id', $id)->count(), 0);
        $this->check('utilizacao_eventos', DB::table('usage_events')->where('organization_id', $id)->count(), 0);
        $this->check('utilizacao_agregados', DB::table('usage_daily_rollups')->where('organization_id', $id)->count(), 0);
        $this->check('partilhas_entre_contas', DB::table('cross_account_shares')->where('source_organization_id', $id)->count(), 0);
        $this->check('convites_organizacao', DB::table('organization_invitations')->where('organization_id', $id)->count(), 0);
        $this->check('organizacao_pessoal_e_a_real', (int) $this->realPersonalOrganization($person, $id), 1);

        foreach ($this->problems as $problem) {
            $this->line('problema='.$problem);
        }

        $this->line($this->problems === [] ? 'RESULTADO=OK' : 'RESULTADO=NAO_CONFORME');

        return $this->problems === [] ? self::SUCCESS : self::FAILURE;
    }

    private function realPersonalOrganization(User $person, int $sandboxId): bool
    {
        $personal = $person->personalOrganization();

        return $personal instanceof Organization && (int) $personal->getKey() !== $sandboxId;
    }

    private function check(string $key, int $value, int $expected): void
    {
        $this->line($key.'='.$value);

        if ($value !== $expected) {
            $this->problems[] = $key;
        }
    }
}
