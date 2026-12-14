<?php

namespace App\Services\Interventions;

use App\Models\Instrument;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Accompaniment\ElementCollaboration;
use App\Support\Entitlements\Entitlements;
use Carbon\CarbonInterface;

/**
 * AS ADAPTAÇÕES DE UM ELEMENTO DE AVALIAÇÃO, como as páginas do elemento as recebem: o
 * formulário (também antes de gravar, com a data escolhida), a grelha e a folha de
 * preparação. Uma só leitura (AssessmentAdaptations::forElement, regra de vigência em
 * AdaptationValidity) e uma só forma, para dizerem todas o mesmo.
 *
 * `null` quando não há nada a mostrar ou a organização não tem «Estratégias e Medidas»: a
 * página fica como era. Quem chama já perguntou à SchoolClassPolicy (leciona a turma).
 *
 * As chaves internas (inscrição, aluno) ficam no servidor, salvo `markers`, que a grelha usa
 * para pôr o marcador na linha que já conhece por inscrição.
 */
final class ElementAdaptations
{
    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly AssessmentAdaptations $adaptations,
        private readonly ElementCollaboration $collaboration,
        private readonly AdaptationExceptions $exceptions,
    ) {}

    /**
     * @param  Instrument|null  $instrument  o elemento já gravado: só com ele há pedidos de colaboração
     * @param  bool  $withHow  levar «Como se avalia» das adaptações curriculares
     * @return array{payload: array<string, mixed>, markers: array<int, list<array{label: string, reference: string|null, how: list<string>}>>}|null
     */
    public function read(SchoolClass $class, CarbonInterface $on, User $viewer, ?Instrument $instrument = null, bool $withHow = true): ?array
    {
        if (! $this->entitlements->canRead('interventions')) {
            return null;
        }

        $reading = $this->adaptations->forElement($class, $on, $withHow);

        // As exceções são do elemento tal como está gravado: com outra data no formulário, calam-se.
        $exceptions = $instrument !== null && $instrument->applied_on->isSameDay($on)
            ? $this->exceptions->forElement($instrument, $reading['students'], $viewer)
            : null;

        if ($reading['count'] === 0 && $reading['class_wide'] === [] && ($exceptions['records'] ?? []) === []) {
            return null;
        }

        $collaboration = $instrument === null ? [] : $this->collaboration->forElement($instrument, $viewer, $reading['students']);
        $markers = [];
        $students = [];

        foreach ($reading['students'] as $row) {
            $markers[$row['enrollment_id']] = array_map(
                fn (array $entry): array => ['label' => $entry['label'], 'reference' => $entry['reference'], 'how' => $entry['how']],
                $row['entries'],
            );
            $students[] = [
                'number' => $row['number'],
                'name' => $row['name'],
                'adaptations' => $row['adaptations'],
                ...(isset($collaboration[$row['enrollment_id']]) ? ['collaboration' => $collaboration[$row['enrollment_id']]] : []),
            ];
        }

        return [
            'payload' => [
                'on' => $on->toDateString(),
                'count' => $reading['count'],
                'students' => $students,
                'class_wide' => $reading['class_wide'],
                'by_adaptation' => $reading['by_adaptation'],
                ...($exceptions === null || $exceptions['records'] === [] ? [] : ['exceptions' => $exceptions]),
            ],
            'markers' => $markers,
        ];
    }
}
