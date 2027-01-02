<?php

namespace App\Services\Ai\Gateway;

use App\Models\PlatformSetting;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Que funcionalidades de IA estão ligadas na plataforma, uma a uma.
 *
 * INDEPENDENTE DO INTERRUPTOR GLOBAL: um pedido precisa dos dois. Predefinição:
 * tudo desligado. A linha é lida em cada pedido, por isso desligar uma
 * funcionalidade tem efeito no pedido seguinte, sem cache a limpar.
 *
 * NÃO SUBSTITUI AS EXCLUSÕES. Um caso de uso bloqueado no código
 * (`AiUseCase::exclusion()`) nunca conta como ligado, mesmo que o seu valor
 * apareça na base de dados.
 */
class AiFeatureSwitches
{
    public function isOn(AiUseCase $useCase): bool
    {
        return $useCase->isSwitchable() && in_array($useCase->value, $this->stored(), strict: true);
    }

    /**
     * Todas as funcionalidades ligadas, com uma só leitura — a mesma regra de `isOn()`.
     *
     * @return list<AiUseCase>
     */
    public function switchedOn(): array
    {
        $stored = $this->stored();

        return array_values(array_filter(
            AiUseCase::cases(),
            fn (AiUseCase $useCase): bool => $useCase->isSwitchable() && in_array($useCase->value, $stored, strict: true),
        ));
    }

    /** Se alguma funcionalidade desta capacidade está ligada. */
    public function anyOn(AiCapability $capability): bool
    {
        foreach (AiUseCase::cases() as $useCase) {
            // Uma funcionalidade só de demonstração não faz a capacidade parecer aberta às escolas.
            if ($useCase->capability() === $capability && $this->isOn($useCase) && $this->opensCapability($useCase)) {
                return true;
            }
        }

        return false;
    }

    private function opensCapability(AiUseCase $useCase): bool
    {
        $tenancy = app(CurrentOrganization::class);

        // E para a pessoa nomeada como piloto, na organização dela (`AiPilot`): turma a turma, as
        // exclusões continuam a decidir. Para mais ninguém.
        return ! $useCase->isInternalDemoOnly()
            || ($tenancy->isResolved() && $tenancy->get()->isInternalDemo())
            || app(AiPilot::class)->admitsPerson();
    }

    /**
     * Liga ou desliga. Devolve se alguma coisa mudou.
     *
     * @throws LogicException ao tentar ligar um caso de uso que não pode ser ligado
     */
    public function set(AiUseCase $useCase, bool $on): bool
    {
        if ($on && ! $useCase->isSwitchable()) {
            throw new LogicException('This AI use case cannot be switched on: '.$useCase->value);
        }

        $id = PlatformSetting::current()->getKey();

        // Ler, decidir e gravar sob o mesmo bloqueio: sem ele, dois cliques em
        // simultâneo gravavam a lista inteira um por cima do outro e podiam voltar
        // a ligar o que o outro tinha acabado de desligar.
        return DB::transaction(function () use ($id, $useCase, $on): bool {
            $settings = PlatformSetting::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $current = $settings->ai_enabled_features ?? [];

            if (in_array($useCase->value, $current, strict: true) === $on) {
                return false;
            }

            $next = $on
                ? [...$current, $useCase->value]
                : array_values(array_diff($current, [$useCase->value]));

            $settings->forceFill(['ai_enabled_features' => $next])->save();

            return true;
        });
    }

    /**
     * As funcionalidades que um operador vê no ecrã — os diagnósticos da própria
     * plataforma não têm interruptor.
     *
     * @return list<array{value: string, label: string, capability: string, on: bool, locked: bool, lock_reason: string|null}>
     */
    public function catalogue(): array
    {
        $rows = [];

        foreach (AiUseCase::cases() as $useCase) {
            $capability = $useCase->capability();

            // Sem interruptor (diagnósticos) ou sem funcionalidade: nada a mostrar.
            if ($capability === null || $useCase->exclusion() === 'not_implemented') {
                continue;
            }

            $rows[] = [
                'value' => $useCase->value,
                'label' => $useCase->label(),
                'capability' => $capability->value,
                'on' => $this->isOn($useCase),
                'locked' => ! $useCase->isSwitchable(),
                'lock_reason' => $useCase->exclusionSentence(),
            ];
        }

        return $rows;
    }

    /** @return list<string> */
    protected function stored(): array
    {
        $stored = PlatformSetting::query()->first()?->ai_enabled_features;

        return is_array($stored) ? array_values(array_filter($stored, is_string(...))) : [];
    }
}
