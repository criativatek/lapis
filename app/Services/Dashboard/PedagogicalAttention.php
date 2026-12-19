<?php

namespace App\Services\Dashboard;

use App\Models\Accompaniment;
use App\Services\Accompaniment\AccompaniedMeasures;
use App\Support\Accompaniment\CollaborationRequestAccess;
use App\Support\Collaboration\PersonalCollaboration;
use App\Support\Tenancy\CurrentOrganization;

/**
 * «Atenção pedagógica» (E20): o que, fora das turmas, pede a atenção de quem acompanha ou colabora.
 * Só TRÊS linhas, cada uma só quando é maior que zero, e só contagens e ligações — nunca o tipo do
 * pedido, a sua especificação, um aluno ou um texto:
 *
 *  - `requests_awaiting`: pedidos de colaboração à espera da resposta do professor (a mesma contagem
 *    da navegação: institucionais e, numa conta pessoal com a colaboração direta ligada, os diretos);
 *  - `commitments`: compromissos assumidos com o prazo a chegar ou ultrapassado; e, à parte,
 *    `overdue_sent`: pedidos enviados por ele, ainda abertos, com o prazo ultrapassado;
 *  - `measures_to_review`: medidas de alunos acompanhados a rever — SEM as que já contam nas
 *    «reviews» da fila «Por fazer» (a mesma medida nunca aparece nas duas): conta-se pelo identificador
 *    da medida, e uma medida de grupo que chega a vários alunos conta uma só vez.
 *
 * As contagens são por ESTADO dos pedidos, por isso valem tanto para as categorias de pedido antigas
 * como para as novas (0.303.0). Só existe com o módulo do acompanhamento ou a colaboração legíveis:
 * sem eles devolve `null` e o compositor nem acrescenta a chave. Número de consultas constante, seja
 * qual for o número de turmas ou de alunos.
 */
final class PedagogicalAttention
{
    public function __construct(
        private readonly CollaborationRequestAccess $requests,
        private readonly PersonalCollaboration $personal,
        private readonly AccompaniedMeasures $measures,
        private readonly CurrentOrganization $organization,
    ) {}

    /**
     * @param  array<string, mixed>  $pending  a fila «Por fazer», de `PendingWork`
     * @return array{items: list<array{key: string, count: int, href: string}>}|null
     */
    public function for(DashboardContext $context, array $pending): ?array
    {
        if (! $context->hasAccompaniment && ! $context->hasCollaboration) {
            return null;
        }

        $user = $context->teacher;
        $items = [];

        if ($context->hasCollaboration) {
            $awaiting = $this->requests->awaitingCount($user);

            // Os pedidos diretos entre contas pessoais só contam numa conta pessoal (como a navegação).
            if (PersonalCollaboration::enabled() && $this->organization->get()->isPersonal() && $this->personal->participates($user)) {
                $awaiting += $this->personal->awaitingCount($user);
            }

            $deadlines = $this->requests->deadlineCounts($user, $context->now);

            $this->add($items, 'requests_awaiting', $awaiting, route('collaboration.requests.index'));
            $this->add($items, 'commitments', $deadlines['commitments'], route('collaboration.requests.index'));
            $this->add($items, 'overdue_sent', $deadlines['overdue_sent'], route('collaboration.requests.index', ['separador' => 'enviados']));
        }

        if ($context->hasAccompaniment) {
            $this->add($items, 'measures_to_review', $this->measuresToReview($context, $pending), route('accompaniment.index'));
        }

        return ['items' => $items];
    }

    /**
     * @param  list<array{key: string, count: int, href: string}>  $items
     */
    private function add(array &$items, string $key, int $count, string $href): void
    {
        if ($count > 0) {
            $items[] = ['key' => $key, 'count' => $count, 'href' => $href];
        }
    }

    /**
     * @param  array<string, mixed>  $pending
     */
    private function measuresToReview(DashboardContext $context, array $pending): int
    {
        $studentIds = Accompaniment::query()
            ->current()
            ->forProfessional($context->teacher)
            ->pluck('student_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($studentIds === []) {
            return 0;
        }

        $inTheQueue = array_flip(array_map(
            fn (array $review): string => (string) $review['ulid'],
            (array) ($pending['reviews'] ?? []),
        ));

        $distinct = [];

        foreach ($this->measures->needingReviewForStudents($studentIds, $context->teacher, $context->now) as $rows) {
            foreach ($rows as $row) {
                $ulid = (string) $row['ulid'];

                if (! isset($inTheQueue[$ulid])) {
                    $distinct[$ulid] = true;
                }
            }
        }

        return count($distinct);
    }
}
