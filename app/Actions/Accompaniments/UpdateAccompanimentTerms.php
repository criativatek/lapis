<?php

namespace App\Actions\Accompaniments;

use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Accompaniment\StartMoveGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Altera as CONDIÇÕES de um acompanhamento depois de criado: responsabilidades (uma ou
 * mais, nunca zero — docs/domain-model.md §10.11), início e fim previsto (E13). Quem pode é decidido por AccompanimentPolicy::updateTerms (o titular
 * numa conta pessoal; quem atribui numa instituição) — o profissional de uma instituição só
 * escreve os dois textos.
 *
 * - O INÍCIO não anda para depois de registos que dependem dele (StartMoveGuard).
 * - UM FIM NO PASSADO É O MESMO ATO DE «TERMINAR»: passa por EndAccompaniment e fica
 *   auditado como terminado, com a data indicada.
 * - ENCURTAR A VIGÊNCIA corta o acesso no pedido seguinte (a vigência lê-se da base de dados).
 * - Cada alteração é auditada SEM texto: que campos mudaram, o código da responsabilidade
 *   principal e, quando a lista muda, as listas de códigos antes e depois
 *   (`responsibilities_before`/`responsibilities_after`). Quem deixa de ter uma
 *   responsabilidade deixa, no pedido seguinte, de ser detentor dela nos pedidos de
 *   colaboração — o acompanhamento, e o acesso ao aluno, mantêm-se.
 */
class UpdateAccompanimentTerms
{
    public function __construct(
        protected AuditLog $audit,
        protected EndAccompaniment $ending,
    ) {}

    /**
     * @param  array{responsibilities?: list<string>, responsibility?: string, starts_on: string, ends_on?: string|null}  $data
     */
    public function update(Accompaniment $accompaniment, User $by, array $data): Accompaniment
    {
        $startsOn = Carbon::parse($data['starts_on'])->startOfDay();
        $endsOn = isset($data['ends_on']) && $data['ends_on'] !== '' ? Carbon::parse($data['ends_on'])->startOfDay() : null;

        if ($endsOn !== null && $endsOn->lessThan($startsOn)) {
            throw ValidationException::withMessages(['ends_on' => __('O fim não pode ser anterior ao início.')]);
        }

        $refusal = StartMoveGuard::refusal($accompaniment, $startsOn);

        if ($refusal !== null) {
            throw ValidationException::withMessages(['starts_on' => $refusal]);
        }

        $responsibilities = CreateAccompaniment::responsibilitiesFrom($data);

        $this->assertNotDuplicate($accompaniment, $responsibilities, $startsOn, $endsOn);

        return DB::transaction(function () use ($accompaniment, $by, $responsibilities, $startsOn, $endsOn): Accompaniment {
            $before = $accompaniment->responsibilityValues();
            $accompaniment->responsibility = AccompanimentResponsibility::from($responsibilities[0]);
            $accompaniment->starts_on = $startsOn;
            $accompaniment->ends_on = $endsOn;

            $changed = array_values(array_intersect(['responsibility', 'starts_on', 'ends_on'], array_keys($accompaniment->getDirty())));
            $listChanged = $before !== $responsibilities;

            if ($listChanged) {
                $changed[] = 'responsibilities';
            }

            if ($changed === []) {
                return $accompaniment;
            }

            // Primeiro a lista, depois a linha: a coluna antiga (a principal) fica sempre
            // dentro da lista gravada.
            $accompaniment->syncResponsibilities($responsibilities);
            $accompaniment->save();

            $this->audit->record(
                'accompaniment.terms_updated',
                $accompaniment,
                causer: $by,
                summary: __('Condições do acompanhamento alteradas.'),
                properties: [
                    'fields' => $changed,
                    'responsibility' => $accompaniment->responsibility->value,
                    ...($listChanged ? ['responsibilities_before' => $before, 'responsibilities_after' => $accompaniment->responsibilityValues()] : []),
                ],
            );

            // Um fim já passado É terminar: a mesma ação, auditada como terminado.
            if ($endsOn !== null && $endsOn->toDateString() < Accompaniment::todayFor((int) $accompaniment->organization_id)->toDateString()) {
                $this->ending->end($accompaniment, $by, 'end_date_in_the_past');
            }

            return $accompaniment;
        });
    }

    /**
     * Os OUTROS acompanhamentos por terminar do mesmo profissional ao mesmo aluno, com
     * vigência sobreposta à nova. Recusa-se quando:
     *
     * - um deles tem ALGUMA das responsabilidades pedidas (a mesma responsabilidade em dois
     *   acompanhamentos simultâneos é um engano — a regra de sempre, agora sobre a lista); ou
     * - a alteração das datas CRIARIA uma sobreposição que não existia (um acompanhamento
     *   por profissional e aluno em cada período — a regra da criação).
     *
     * Dois que já se sobrepunham (criados antes de as responsabilidades caberem num só
     * acompanhamento) continuam a poder ser editados: não se fundem nem se bloqueiam.
     *
     * @param  non-empty-list<string>  $responsibilities
     */
    protected function assertNotDuplicate(Accompaniment $accompaniment, array $responsibilities, Carbon $startsOn, ?Carbon $endsOn): void
    {
        $others = Accompaniment::query()
            ->notEnded()
            ->whereKeyNot($accompaniment->getKey())
            ->where('student_id', $accompaniment->student_id)
            ->where('user_id', $accompaniment->user_id)
            ->when($endsOn !== null, fn ($query) => $query->whereDate('starts_on', '<=', $endsOn->toDateString()))
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $startsOn->toDateString()))
            ->get();

        $wasStart = $accompaniment->getOriginal('starts_on');
        $wasEnd = $accompaniment->getOriginal('ends_on');

        foreach ($others as $other) {
            if (array_intersect($other->responsibilityValues(), $responsibilities) !== []) {
                throw ValidationException::withMessages([
                    'responsibilities' => __('Este profissional já acompanha este aluno com a mesma responsabilidade, noutro acompanhamento.'),
                ]);
            }

            $overlappedBefore = $wasStart !== null
                && ($other->ends_on === null || $other->ends_on->toDateString() >= Carbon::parse($wasStart)->toDateString())
                && ($wasEnd === null || $other->starts_on->toDateString() <= Carbon::parse($wasEnd)->toDateString());

            if (! $overlappedBefore) {
                throw ValidationException::withMessages([
                    'starts_on' => __('Este profissional já tem outro acompanhamento deste aluno nesse período. Acrescente a responsabilidade a esse acompanhamento, em vez de sobrepor os dois.'),
                ]);
            }
        }
    }
}
