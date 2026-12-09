<?php

namespace App\Services\Dashboard;

use App\Services\Accompaniment\SupportAgenda;

/**
 * A ligação discreta do Painel à «Visão geral» do Acompanhamento (E13, incremento
 * E): «N apoios hoje · M por registar». Só factos lidos no pedido, sem listas — as
 * listas vivem na Visão geral, nunca se repetem aqui — e nenhuma medida de volume:
 * é o que está por fazer hoje, não quanto se fez.
 *
 * Só existe com o módulo `accompaniment` legível (`null` sem ele, e o compositor
 * nem acrescenta a chave: o Painel das organizações sem o módulo fica idêntico).
 * Sem acompanhamentos nem apoios, `has_work` é falso e a ligação não se mostra.
 */
final class AccompanimentGlance
{
    public function __construct(private readonly SupportAgenda $agenda) {}

    /**
     * @return array{has_work: bool, today: int, pending: int, href: string}|null
     */
    public function for(DashboardContext $context): ?array
    {
        if (! $context->hasAccompaniment) {
            return null;
        }

        $href = route('accompaniment.index');

        if (! $this->agenda->hasWork($context->teacher)) {
            return ['has_work' => false, 'today' => 0, 'pending' => 0, 'href' => $href];
        }

        $agenda = $this->agenda->for($context->teacher, $context->now, upcomingDays: 0);
        $today = $context->today();

        // Os apoios de hoje: os da lista de hoje e os de hoje que já terminaram
        // e esperam registo (contam-se também em «por registar»).
        $todayCount = count($agenda['today'])
            + count(array_filter($agenda['pending'], fn (array $row): bool => $row['occurs_on'] === $today));

        return [
            'has_work' => true,
            'today' => $todayCount,
            'pending' => count($agenda['pending']),
            'href' => $href,
        ];
    }
}
