<?php

namespace App\Console\Commands;

use App\Actions\Ai\SwitchOrganizationAi;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * O mesmo botão do Backoffice («Desligar a IA nesta organização» / «Voltar a
 * ligar a IA»), a partir do servidor.
 *
 * Corre a ação do domínio (`SwitchOrganizationAi`), com as mesmas regras e os
 * mesmos eventos. Sem `--apply` só diz o que faria. Sem `--operator-id`, os
 * eventos ficam sem autor pessoal (`channel=console`).
 *
 * NUNCA IMPRIME DADOS PESSOAIS: nem o nome da organização, nem o do titular,
 * nem emails — só identificadores internos, o estado e contagens, em linhas
 * `chave=valor` para um guião as ler.
 */
class SwitchOrganizationAiCommand extends Command
{
    protected $signature = 'lapis:organization-ai
                            {--organization= : O ULID (ou o id) da organização}
                            {--off : Desligar a IA}
                            {--on : Voltar a ligar a IA}
                            {--reason= : O motivo, registado só no trilho (obrigatório; sem nomes de pessoas)}
                            {--operator-id= : O id do administrador em nome de quem fica o evento (opcional)}
                            {--apply : Aplica. Sem esta opção, só diz o que faria.}';

    protected $description = 'Desliga (--off) ou volta a ligar (--on) toda a IA de uma organização, a pedido dela, com auditoria';

    public function handle(SwitchOrganizationAi $switch): int
    {
        $off = (bool) $this->option('off');
        $on = (bool) $this->option('on');
        $reason = trim((string) $this->option('reason'));

        if ($off === $on) {
            $this->error('resultado=erro motivo=escolher_off_ou_on (use --off ou --on, um só)');

            return self::INVALID;
        }

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 255) {
            $this->error('resultado=erro motivo=motivo_obrigatorio (--reason com 3 a 255 caracteres)');

            return self::INVALID;
        }

        $key = trim((string) $this->option('organization'));
        $organization = $key === '' ? null : Organization::withoutGlobalScopes()
            ->where(fn ($query) => ctype_digit($key) ? $query->whereKey((int) $key) : $query->where('ulid', $key))
            ->first();

        if ($organization === null) {
            $this->error('resultado=erro motivo=organizacao_inexistente');

            return self::FAILURE;
        }

        $operator = null;

        if ($this->option('operator-id') !== null) {
            $operator = User::query()->whereKey((int) $this->option('operator-id'))->first();

            if ($operator === null || ! $operator->isPlatformAdmin()) {
                $this->error('resultado=erro motivo=operador_invalido (o --operator-id tem de ser um administrador da plataforma)');

                return self::INVALID;
            }
        }

        $this->describe($switch, $organization, 'antes');

        if (! $this->option('apply')) {
            // O efeito, sem escrever: se mudaria alguma coisa.
            $state = $switch->state($organization);
            $wouldChange = $off ? $state['state'] !== 'off' : $state['ours'] > 0;
            $this->line('resultado=simulacao acao='.($off ? 'off' : 'on').' alteraria='.(int) $wouldChange.' (nada foi escrito; use --apply)');

            return self::SUCCESS;
        }

        $changed = $off
            ? $switch->off($organization, $operator, $reason, 'console')
            : $switch->on($organization, $operator, $reason, 'console');

        $this->describe($switch, $organization, 'depois');
        $this->line('resultado='.($changed ? 'alterado' : 'sem_alteracao').' acao='.($off ? 'off' : 'on'));

        return self::SUCCESS;
    }

    /** Uma linha `chave=valor` com o estado — sem nomes nem emails. */
    protected function describe(SwitchOrganizationAi $switch, Organization $organization, string $moment): void
    {
        $overrides = OrganizationModuleOverride::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->whereHas('module', fn ($query) => $query->whereIn('key', SwitchOrganizationAi::moduleKeys()))
            ->get();

        $this->line(implode(' ', [
            "{$moment}:",
            'organizacao_id='.$organization->getKey(),
            'estado='.$switch->state($organization)['state'],
            'ia_desligada='.(int) $switch->isOff($organization),
            'chaves_fechadas='.count($switch->blockedKeys($organization)),
            'excecoes_ia='.$overrides->count(),
            'excecoes_desta_acao='.$overrides->where('enabled', false)->where('reason', SwitchOrganizationAi::OVERRIDE_REASON)->count(),
        ]));
    }
}
