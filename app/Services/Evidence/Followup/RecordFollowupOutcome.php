<?php

namespace App\Services\Evidence\Followup;

use App\Models\RecordFollowupCase;

/**
 * What a write did to the follow-up: the alerts it caused (each one new, never
 * repeated) and whether it wrote an occurrence that no period covers.
 */
final class RecordFollowupOutcome
{
    /**
     * @param  list<RecordFollowupCase>  $alerted
     */
    public function __construct(
        public readonly array $alerted,
        public readonly bool $outsidePeriods,
    ) {}

    /**
     * The sentences the save toast appends — a complement to the persistent
     * alert, never a replacement for it. An alert on a case the teacher had
     * already declared registered in Inovar is not repeated here.
     *
     * Q11 — NADA QUE IDENTIFIQUE UM ALUNO. Um aviso temporário aparece por cima de tudo, também
     * num ecrã projetado ou partilhado: não leva nome, número, categoria nem contagem do aluno
     * («Fulano acumulou 3 atrasos» era lido pela turma). Diz só que há informação para consultar;
     * o alerta continua, com todo o detalhe, em Registos (`consultHref`).
     *
     * @return list<string>
     */
    public function toastSentences(): array
    {
        $sentences = [];

        if ($this->openAlerts() !== []) {
            $sentences[] = __('Existe informação para consultar em Registos.');
        }

        if ($this->outsidePeriods) {
            $sentences[] = RecordFollowupNotices::periodsMissing();
        }

        return $sentences;
    }

    /**
     * Onde o professor consulta o que o aviso deixou de dizer: a pesquisa de Registos da turma,
     * já na categoria quando todos os alertas novos são da mesma. Só identificadores (ULID da
     * turma e o valor da categoria), nunca o aluno.
     */
    public function consultHref(): ?string
    {
        $open = $this->openAlerts();

        if ($open === []) {
            return null;
        }

        $first = $open[0];
        $categories = array_values(array_unique(array_map(fn (RecordFollowupCase $case): string => $case->category->value, $open)));

        $query = ['class' => $first->schoolClass->ulid];

        if (count($categories) === 1) {
            $query['view'] = $categories[0];
        }

        return '/records?'.http_build_query($query);
    }

    /**
     * @return list<RecordFollowupCase>
     */
    private function openAlerts(): array
    {
        return array_values(array_filter(
            $this->alerted,
            fn (RecordFollowupCase $case): bool => $case->activeConfirmation === null,
        ));
    }

    public function hasAlerts(): bool
    {
        foreach ($this->alerted as $case) {
            if ($case->activeConfirmation === null) {
                return true;
            }
        }

        return false;
    }
}
