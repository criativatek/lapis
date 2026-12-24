<?php

namespace App\Services\Interventions;

use App\Models\AdaptationExceptionOutcome;
use App\Models\AssessmentAdaptationException;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\Intervention;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Interventions\LegalFrameworkResolver;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * AS EXCEÇÕES À APLICAÇÃO DAS ADAPTAÇÕES num elemento de avaliação (docs/domain-model.md §10.1)
 * — o único sítio que as escreve e as lê.
 *
 * SÓ EXCEÇÕES, E SÓ QUANDO O PROFESSOR AS ESCREVE. Não há confirmação do previsto, pendência,
 * contagem em falta, aviso nem lembrete. A FALTA DE REGISTO NÃO DIZ QUE A ADAPTAÇÃO FOI
 * APLICADA: aqui não se deduz nada dela, e quem a mostra não o sugere.
 *
 * QUEM: regista, corrige e retira quem avalia a turma (SchoolClassPolicy::assess: nunca um
 * observador, nunca numa turma arquivada); lê quem lê os resultados do elemento. Nunca entra em
 * cálculos, na folha de preparação, na grelha impressa, na Pauta, no Mapa, no pacote de reunião,
 * na pesquisa, em emails nem em IA. Num documento entra só por `forReport`: a síntese de avaliação
 * e o relatório individual, do autor que leciona a turma, e sem a nota se ele não a pedir.
 *
 * UMA EXCEÇÃO NÃO SE PERDE QUANDO A MEDIDA MUDA: se a adaptação já não está em vigor à data do
 * elemento (a medida foi concluída, por exemplo), continua a ler-se e a poder retirar-se. Com a
 * medida ou o elemento eliminados, deixa de se ler, e volta com eles.
 *
 * AUDITORIA: ids e o valor escolhido, nunca a nota nem o nome do aluno.
 */
final class AdaptationExceptions
{
    private const CONFLICT = 'A exceção foi alterada noutra janela. Recarregue a página para ver a versão mais recente.';

    public function __construct(
        private readonly AssessmentAdaptations $adaptations,
        private readonly LegalFrameworkResolver $frameworks,
        private readonly AuditLog $audit,
    ) {}

    /**
     * O que a leitura do elemento mostra e deixa registar: uma linha por aluno e adaptação em
     * vigor, com a exceção quando existe, e as exceções de adaptações que já não estão em vigor.
     * Uma consulta (duas, com exceções dessas).
     *
     * @param  list<array<string, mixed>>  $students  AssessmentAdaptations::forElement()['students']
     * @return array{element: string, can_write: bool, can_add: bool, records: list<array<string, mixed>>}
     */
    public function forElement(Instrument $instrument, array $students, User $viewer): array
    {
        $stored = $this->stored([$instrument->getKey()]);
        $records = [];
        $shown = [];

        foreach ($students as $student) {
            foreach ($student['entries'] as $entry) {
                $match = null;

                foreach ($entry['sources'] as $source) {
                    $match ??= $stored->first(fn (AssessmentAdaptationException $row): bool => (int) $row->enrollment_id === $student['enrollment_id']
                        && (int) $row->intervention_id === $source['id'] && $row->adaptation_code === $source['code']);
                }

                if ($match !== null) {
                    $shown[] = $match->getKey();
                }

                // A mesma designação por duas medidas é uma linha: a exceção fica na que a tem, ou na primeira.
                $source = $match === null ? $entry['sources'][0] : ['ulid' => $match->intervention->ulid, 'code' => $match->adaptation_code];
                $records[] = [
                    'enrollment_ulid' => $student['enrollment_ulid'], 'number' => $student['number'], 'name' => $student['name'],
                    'label' => $entry['label'], 'measure' => $source['ulid'], 'code' => $source['code'], 'in_force' => true,
                    'exception' => $this->present($match),
                ];
            }
        }

        $mayWrite = $this->mayWrite($instrument, $viewer);
        $others = $stored->reject(fn (AssessmentAdaptationException $row): bool => in_array($row->getKey(), $shown, true));

        if ($others->isNotEmpty()) {
            $others->load('enrollment.student.identity');

            foreach ($others as $row) {
                $records[] = [
                    'enrollment_ulid' => $row->enrollment->ulid, 'number' => $row->enrollment->class_number,
                    'name' => (string) ($row->enrollment->student->identity->display_name ?? __('(sem identidade)')),
                    'label' => $this->adaptations->labelOf($this->frameworks->for($instrument->schoolClass->organization, $row->intervention->started_on), $row->adaptation_code),
                    'measure' => $row->intervention->ulid, 'code' => $row->adaptation_code, 'in_force' => false,
                    'exception' => $this->present($row),
                ];
            }
        }

        return [
            'element' => $instrument->ulid,
            'can_write' => $mayWrite,
            // Antes do dia do elemento não há nada que tenha corrido de outra maneira.
            'can_add' => $mayWrite && $this->hasHappened($instrument),
            // A quem só lê, só o que está registado: sem registo não se diz nada.
            'records' => $mayWrite ? $records : array_values(array_filter($records, fn (array $record): bool => $record['exception'] !== null)),
        ];
    }

    /**
     * As exceções desta medida, por elemento e inscrição («Desde o início desta medida»). Uma
     * consulta. Quem chama só o pede para elementos cujos resultados quem lê já pode ler.
     *
     * @param  list<int>  $instrumentIds
     * @return array<int, array<int, list<array{outcome_label: string, note: string|null}>>>
     */
    public function forMeasure(Intervention $intervention, array $instrumentIds): array
    {
        $byElement = [];

        foreach ($this->stored($instrumentIds, $intervention) as $row) {
            $byElement[(int) $row->instrument_id][(int) $row->enrollment_id][] = ['outcome_label' => $row->outcome->label(), 'note' => $row->note];
        }

        return $byElement;
    }

    /**
     * As exceções escritas sobre ESTA medida nos elementos não anulados desta turma, das mais
     * recentes para as mais antigas — ao lado da revisão da medida. Quem chama só o pede a quem
     * lê os resultados da turma. A lista vazia não diz que a adaptação foi aplicada.
     *
     * @return list<array{element: string, applied_on: string, name: string, outcome_label: string, note: string|null}>
     */
    public function ofMeasure(Intervention $intervention, SchoolClass $class): array
    {
        $rows = AssessmentAdaptationException::query()
            ->where('intervention_id', $intervention->getKey())
            ->whereHas('intervention')
            ->whereHas('instrument', fn ($element) => $element
                ->where('class_id', $class->getKey())
                ->where('status', '!=', InstrumentStatus::Cancelled->value))
            ->with(['instrument:id,title,applied_on', 'enrollment.student.identity'])
            ->orderBy('id')
            ->get()
            ->sortByDesc(fn (AssessmentAdaptationException $row): string => (string) $row->instrument?->applied_on->toDateString());

        return array_values($rows->map(fn (AssessmentAdaptationException $row): array => [
            'element' => (string) $row->instrument?->title,
            'applied_on' => (string) $row->instrument?->applied_on->toDateString(),
            'name' => (string) ($row->enrollment->student->identity->display_name ?? __('(sem identidade)')),
            'outcome_label' => $row->outcome->label(),
            'note' => $row->note,
        ])->all());
    }

    /**
     * As exceções que entram num DOCUMENTO escrito por `$author` (EE21: síntese de avaliação e
     * relatório individual), por medida: só de elementos não anulados das turmas que ele leciona,
     * no intervalo, e só o facto — o elemento, a data e o que foi registado. A NOTA só quando o
     * autor a pediu expressamente. Uma consulta.
     *
     * @param  list<int>  $interventionIds
     * @param  list<int>  $enrollmentIds
     * @return array<int, list<array{element: string, date: string, outcome_label: string, note: string|null}>>
     */
    public function forReport(User $author, array $interventionIds, array $enrollmentIds, ?string $from, ?string $to, bool $withNotes): array
    {
        if ($interventionIds === [] || $enrollmentIds === []) {
            return [];
        }

        $rows = AssessmentAdaptationException::query()
            ->whereIn('intervention_id', $interventionIds)
            ->whereIn('enrollment_id', $enrollmentIds)
            ->whereHas('intervention')
            ->whereHas('instrument', fn ($element) => $element
                ->where('status', '!=', InstrumentStatus::Cancelled->value)
                ->when($from !== null, fn ($query) => $query->whereDate('applied_on', '>=', $from))
                ->when($to !== null, fn ($query) => $query->whereDate('applied_on', '<=', $to))
                ->whereIn('class_id', SchoolClass::query()->inSchool()->taughtBy($author)->select('id')))
            ->with('instrument:id,title,applied_on')
            ->get()
            ->sortBy(fn (AssessmentAdaptationException $row): string => $row->instrument?->applied_on->toDateString().'|'.str_pad((string) $row->getKey(), 12, '0', STR_PAD_LEFT));

        $byMeasure = [];

        foreach ($rows as $row) {
            $byMeasure[(int) $row->intervention_id][] = [
                'element' => (string) $row->instrument?->title,
                'date' => (string) $row->instrument?->applied_on->toDateString(),
                'outcome_label' => $row->outcome->label(),
                'note' => $withNotes ? $row->note : null,
            ];
        }

        return $byMeasure;
    }

    /**
     * Regista, corrige ou (sem `$outcome`) retira a exceção. Quem chama já autorizou `assess`.
     *
     * @return 'created'|'updated'|'deleted'|null
     */
    public function write(Instrument $instrument, Enrollment $enrollment, string $measureUlid, string $code, ?AdaptationExceptionOutcome $outcome, ?string $note, int $lockVersion, User $by): ?string
    {
        $stored = AssessmentAdaptationException::query()
            ->where('instrument_id', $instrument->getKey())
            ->where('enrollment_id', $enrollment->getKey())
            ->where('adaptation_code', $code)
            ->whereHas('intervention', fn ($measure) => $measure->where('ulid', $measureUlid))
            ->first();

        if (($stored->lock_version ?? 0) !== $lockVersion) {
            throw ValidationException::withMessages(['outcome' => __(self::CONFLICT)]);
        }

        if ($stored === null && $outcome === null) {
            return null;
        }

        if ($stored === null) {
            $action = 'created';
            $measureId = $this->adaptationInForce($instrument, $enrollment, $measureUlid, $code);

            try {
                AssessmentAdaptationException::create([
                    'instrument_id' => $instrument->getKey(), 'enrollment_id' => $enrollment->getKey(), 'intervention_id' => $measureId,
                    'adaptation_code' => $code, 'outcome' => $outcome, 'note' => $note, 'lock_version' => 1,
                    'created_by' => $by->getKey(), 'updated_by' => $by->getKey(),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['outcome' => __(self::CONFLICT)]);
            }
        } else {
            $action = $outcome === null ? 'deleted' : 'updated';
            // Condicional à versão lida, na mesma instrução: duas janelas não ganham ambas.
            $same = AssessmentAdaptationException::query()->whereKey($stored->getKey())->where('lock_version', $lockVersion);
            $written = $outcome === null ? $same->delete() : $same->update([
                'outcome' => $outcome->value,
                'note' => $stored->forceFill(['note' => $note])->getAttributes()['note'],
                'lock_version' => $lockVersion + 1, 'updated_by' => $by->getKey(), 'updated_at' => now(),
            ]);

            if ($written === 0) {
                throw ValidationException::withMessages(['outcome' => __(self::CONFLICT)]);
            }
        }

        $this->audit->record(
            'instrument.adaptation_exception_'.$action,
            $instrument,
            $by,
            "Exceção à aplicação de uma adaptação em «{$instrument->title}» ({$action}) — {$instrument->schoolClass->label}.",
            [
                'class_id' => $instrument->class_id, 'instrument_id' => $instrument->getKey(), 'enrollment_id' => $enrollment->getKey(),
                'intervention_id' => $stored->intervention_id ?? $measureId ?? null, 'adaptation_code' => $code, 'outcome' => $outcome?->value,
            ],
        );

        return $action;
    }

    private function mayWrite(Instrument $instrument, User $user): bool
    {
        return $instrument->status !== InstrumentStatus::Cancelled && Gate::forUser($user)->allows('assess', $instrument->schoolClass);
    }

    private function hasHappened(Instrument $instrument): bool
    {
        return $instrument->applied_on->toDateString() <= $instrument->schoolClass->organization->today()->toDateString();
    }

    /**
     * Uma exceção nova só se regista numa adaptação DESTE aluno em vigor à data do elemento (a
     * regra única), e depois de o elemento ter acontecido.
     */
    private function adaptationInForce(Instrument $instrument, Enrollment $enrollment, string $measureUlid, string $code): int
    {
        if (! $this->hasHappened($instrument)) {
            throw ValidationException::withMessages(['outcome' => __('Só se regista uma exceção a partir do dia do elemento de avaliação.')]);
        }

        foreach ($this->adaptations->forElement($instrument->schoolClass, $instrument->applied_on)['students'] as $student) {
            if ($student['enrollment_id'] !== (int) $enrollment->getKey()) {
                continue;
            }

            foreach ($student['entries'] as $entry) {
                foreach ($entry['sources'] as $source) {
                    if ($source['ulid'] === $measureUlid && $source['code'] === $code) {
                        return $source['id'];
                    }
                }
            }
        }

        throw ValidationException::withMessages(['outcome' => __('Esta adaptação não está em vigor para este aluno à data do elemento de avaliação.')]);
    }

    /**
     * @param  list<int>  $instrumentIds
     * @return Collection<int, AssessmentAdaptationException>
     */
    private function stored(array $instrumentIds, ?Intervention $intervention = null): Collection
    {
        if ($instrumentIds === []) {
            return new Collection;
        }

        return AssessmentAdaptationException::query()
            ->whereIn('instrument_id', $instrumentIds)
            ->when($intervention !== null, fn ($query) => $query->where('intervention_id', $intervention?->getKey()))
            // Com a medida eliminada a exceção não se lê (o âmbito da eliminação lógica).
            ->whereHas('intervention')
            ->with('intervention')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array{outcome: string, outcome_label: string, note: string|null, lock_version: int}|null
     */
    private function present(?AssessmentAdaptationException $row): ?array
    {
        return $row === null ? null : ['outcome' => $row->outcome->value, 'outcome_label' => $row->outcome->label(), 'note' => $row->note, 'lock_version' => $row->lock_version];
    }
}
