<?php

namespace App\Actions\HigherEducation;

use App\Domain\HigherEducation\DecimalString;
use App\Models\Enrollment;
use App\Models\HigherEducationComponent;
use App\Models\HigherEducationComponentScore;
use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationRegime;
use App\Models\HigherEducationScoreEvent;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\HigherEducation\ScoreHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Grava as classificações das provas e as melhorias de uma unidade curricular.
 *
 * Só se envia o que mudou, e cada célula traz a revisão que o docente via. Garantias,
 * todas no servidor:
 *  - tudo ou nada: um conflito ou um valor inválido desfaz o envio inteiro;
 *  - uma célula enviada sobre uma revisão que entretanto mudou é um conflito, e nada se
 *    grava (outra janela, outro separador ou outro docente gravou depois);
 *  - reenviar o mesmo valor (duplo clique, ligação que falhou depois de gravar) não muda
 *    nada; reenviar a mesma operação também não;
 *  - cada alteração fica no histórico com o valor anterior, o novo, a cotação da prova,
 *    quem e quando. Marcar falta não destrói a classificação: fica no histórico e pode
 *    repor-se;
 *  - vazio não é zero, e uma falta nunca tem classificação.
 */
class SaveHigherEducationClassifications
{
    /** Comparações exatas: `bccomp` trunca à escala dada, e 20,005 nunca pode passar por 20,00. */
    private const DECIMAL_SCALE = 10;

    public function __construct(private readonly ScoreHistory $history) {}

    /**
     * @param  array<int, array<string, mixed>>  $scores
     * @param  array<int, array<string, mixed>>  $improvements
     * @param  array<string, array{raw_points: numeric-string|null, raw_max: numeric-string|null, reason: string}>  $sources
     *                                                                                                                        Só a confirmação de uma grelha a usa (nunca vem de um pedido): a fração exata e a origem,
     *                                                                                                                        por "inscrição|prova" (ulids).
     */
    public function execute(SchoolClass $class, array $scores, array $improvements, User $recorder, ?string $operation = null, array $sources = []): void
    {
        DB::transaction(function () use ($class, $scores, $improvements, $recorder, $operation, $sources): void {
            // Um envio de cada vez por unidade: a revisão lida aqui é a que vale até ao fim.
            $regime = HigherEducationRegime::query()->where('class_id', $class->id)->lockForUpdate()->firstOrFail();

            if ($this->history->operationAlreadyApplied($class, $operation)) {
                return;
            }

            $enrollments = $class->enrollments()->notAnnulled()->with('student.identity')->get()->keyBy('ulid');
            $plannedScores = $this->planScores($class, $regime, $enrollments->all(), $scores, $sources);
            $plannedImprovements = $this->planImprovements($class, $regime, $enrollments->all(), $improvements);

            $events = [];
            $writes = [];
            foreach ($plannedScores as $change) {
                ['event' => $events[], 'row' => $row] = $this->applyScore($change, $recorder);
                if ($row !== null) {
                    $writes[] = [...$row, 'organization_id' => $class->organization_id];
                }
            }
            // Uma só inserção/atualização por lote: a prova e a inscrição identificam a linha.
            foreach (array_chunk($writes, 200) as $chunk) {
                HigherEducationComponentScore::query()->upsert($chunk, ['component_id', 'enrollment_id'], [
                    'score', 'status', 'portfolio_points', 'recorded_by', 'raw_points', 'raw_max', 'updated_at',
                ]);
            }
            $this->history->recordMany($class, $recorder, $operation, $events);
            foreach ($plannedImprovements as $change) {
                $this->applyImprovement($class, $change, $recorder, $operation);
            }
        });
    }

    /**
     * Valida tudo e deteta conflitos antes de gravar o que quer que seja.
     *
     * @param  array<string, Enrollment>  $enrollments
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, array{raw_points: numeric-string|null, raw_max: numeric-string|null, reason: string}>  $sources
     * @return list<array<string, mixed>>
     */
    private function planScores(SchoolClass $class, HigherEducationRegime $regime, array $enrollments, array $rows, array $sources = []): array
    {
        if ($rows === []) {
            return [];
        }

        $components = $regime->components()->get()->keyBy('ulid');
        $revisions = $this->history->scoreRevisions($class);
        $messages = [];
        $changes = [];
        $seen = [];
        // Uma só consulta para o lote inteiro.
        $stored = HigherEducationComponentScore::query()->whereIn('component_id', $components->pluck('id'))->get()
            ->keyBy(fn (HigherEducationComponentScore $score): string => ScoreHistory::scoreKey($score->enrollment_id, $score->component_id));

        foreach ($rows as $row) {
            $enrollment = $enrollments[$row['enrollment']] ?? null;
            $component = $components->get($row['component']);
            if (! $enrollment instanceof Enrollment || ! $component instanceof HigherEducationComponent) {
                throw ValidationException::withMessages(['scores' => __('Um dos estudantes ou das provas já não existe nesta unidade. Atualize a página.')]);
            }

            $key = ScoreHistory::scoreKey($enrollment->id, $component->id);
            $field = "scores.{$enrollment->ulid}.{$component->ulid}";
            $who = $this->describe($enrollment, $component->label);

            if (isset($seen[$key])) {
                throw ValidationException::withMessages([$field => __(':who: a mesma classificação foi enviada duas vezes.', ['who' => $who])]);
            }
            $seen[$key] = true;

            $status = (string) $row['status'];
            $score = DecimalString::nullable($row['score'] ?? null);
            $portfolio = DecimalString::nullable($row['portfolio_points'] ?? null);

            $problem = $this->scoreProblem($component, $regime, $status, $score, $portfolio);
            if ($problem !== null) {
                $messages[$field] = "{$who}: {$problem}";

                continue;
            }

            $current = $stored->get($key);
            $cleared = $status === 'recorded' && $score === null;

            $source = $sources["{$enrollment->ulid}|{$component->ulid}"] ?? null;

            if ($this->scoreUnchanged($current, $cleared, $status, $score, $portfolio)
                && ($source === null || ($this->sameDecimal($current?->raw_points, $source['raw_points']) && $this->sameDecimal($current?->raw_max, $source['raw_max'])))) {
                continue;
            }

            $currentRevision = $revisions[$key] ?? null;
            $sentRevision = isset($row['revision']) ? (int) $row['revision'] : null;
            if ($sentRevision !== $currentRevision) {
                $messages["conflicts.{$field}"] = __(':who: foi alterada noutra janela depois de abrir esta página (agora: :now). O seu valor não foi gravado.', [
                    'who' => $who,
                    'now' => $this->describeScore($current),
                ]);

                continue;
            }

            $changes[] = compact('enrollment', 'component', 'current', 'cleared', 'status', 'score', 'portfolio', 'source');
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }

        return $changes;
    }

    /**
     * @param  numeric-string|null  $score
     * @param  numeric-string|null  $portfolio
     */
    private function scoreProblem(HigherEducationComponent $component, HigherEducationRegime $regime, string $status, ?string $score, ?string $portfolio): ?string
    {
        if ($status === 'absent' && ($score !== null || $portfolio !== null)) {
            return __('uma falta não tem classificação nem pontos de carteira.');
        }
        if ($score !== null && bccomp($score, $component->max_score, self::DECIMAL_SCALE) > 0) {
            return __('a classificação excede a cotação da prova (:max).', ['max' => $this->display($component->max_score)]);
        }
        if ($portfolio !== null && ! $this->portfolioPointsAreValid($component, $regime, $portfolio, $score)) {
            return __('os pontos de carteira não são válidos para esta prova.');
        }
        if ($status === 'recorded' && $score === null && $portfolio !== null) {
            return __('os pontos de carteira precisam de uma classificação na prova.');
        }

        return null;
    }

    /**
     * @param  numeric-string|null  $score
     * @param  numeric-string|null  $portfolio
     */
    private function scoreUnchanged(?HigherEducationComponentScore $current, bool $cleared, string $status, ?string $score, ?string $portfolio): bool
    {
        if ($current === null) {
            return $cleared;
        }

        return ! $cleared
            && $current->status === $status
            && $this->sameDecimal($current->score, $score)
            && $this->sameDecimal($current->portfolio_points, $portfolio);
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array{event: array<string, mixed>, row: array<string, mixed>|null} A linha do histórico e a classificação a gravar.
     */
    private function applyScore(array $change, User $recorder): array
    {
        /** @var Enrollment $enrollment */
        $enrollment = $change['enrollment'];
        /** @var HigherEducationComponent $component */
        $component = $change['component'];
        /** @var HigherEducationComponentScore|null $current */
        $current = $change['current'];

        $event = [
            'subject' => HigherEducationScoreEvent::SUBJECT_SCORE,
            'enrollment_id' => $enrollment->id,
            'component_id' => $component->id,
            'previous_status' => $current?->status,
            'previous_value' => $current?->score,
            'previous_portfolio_points' => $current?->portfolio_points,
            'max_score' => $component->max_score,
        ];

        if ($change['cleared']) {
            $current?->delete();

            return ['event' => [...$event, 'action' => 'cleared'], 'row' => null];
        }

        /** @var array{raw_points: numeric-string|null, raw_max: numeric-string|null, reason: string}|null $source */
        $source = $change['source'];
        // Sem grelha, a fração só sobrevive se a classificação não mudar (ex.: só a carteira).
        $keepsExact = $source === null && $current !== null && $current->status === $change['status']
            && $this->sameDecimal($current->score, $change['score']);
        $now = now();

        return [
            'event' => [
                ...$event,
                'action' => $this->scoreAction($current, $change['status']),
                'new_status' => $change['status'],
                'new_value' => $change['score'],
                'new_portfolio_points' => $change['portfolio'],
                'reason' => $source['reason'] ?? null,
            ],
            'row' => [
                'component_id' => $component->id, 'enrollment_id' => $enrollment->id,
                'score' => $change['score'], 'status' => $change['status'], 'portfolio_points' => $change['portfolio'], 'recorded_by' => $recorder->id,
                'raw_points' => $source['raw_points'] ?? ($keepsExact ? $current->raw_points : null),
                'raw_max' => $source['raw_max'] ?? ($keepsExact ? $current->raw_max : null),
                'created_at' => $now, 'updated_at' => $now,
            ],
        ];
    }

    private function scoreAction(?HigherEducationComponentScore $current, string $status): string
    {
        return match (true) {
            $current === null => 'recorded',
            $status === 'absent' => 'marked_absent',
            $current->status === 'absent' => 'absence_cancelled',
            default => 'corrected',
        };
    }

    /**
     * @param  array<string, Enrollment>  $enrollments
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function planImprovements(SchoolClass $class, HigherEducationRegime $regime, array $enrollments, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $revisions = $this->history->improvementRevisions($class);
        $messages = [];
        $changes = [];
        $seen = [];

        foreach ($rows as $row) {
            $enrollment = $enrollments[$row['enrollment']] ?? null;
            if (! $enrollment instanceof Enrollment) {
                throw ValidationException::withMessages(['improvements' => __('Um dos estudantes já não existe nesta unidade. Atualize a página.')]);
            }

            $field = "improvements.{$enrollment->ulid}";
            $who = $this->describe($enrollment, __('acréscimo de melhoria'));
            if (isset($seen[$enrollment->id])) {
                throw ValidationException::withMessages([$field => __(':who: o mesmo acréscimo foi enviado duas vezes.', ['who' => $who])]);
            }
            $seen[$enrollment->id] = true;

            $value = DecimalString::nullable($row['value'] ?? null);
            $justification = trim((string) ($row['justification'] ?? ''));

            if ($value !== null && bccomp($value, $regime->improvement_max, self::DECIMAL_SCALE) > 0) {
                $messages[$field] = "{$who}: ".__('o acréscimo não pode exceder o máximo do regime (:max).', ['max' => $this->display($regime->improvement_max)]);

                continue;
            }
            if ($value !== null && $justification === '') {
                $messages[$field] = "{$who}: ".__('o acréscimo de melhoria exige justificação.');

                continue;
            }

            $current = HigherEducationImprovement::query()->where('enrollment_id', $enrollment->id)->first();
            $unchanged = $current === null
                ? $value === null
                : $value !== null && $this->sameDecimal($current->value, $value) && $current->justification === $justification;
            if ($unchanged) {
                continue;
            }

            $currentRevision = $revisions[$enrollment->id] ?? null;
            $sentRevision = isset($row['revision']) ? (int) $row['revision'] : null;
            if ($sentRevision !== $currentRevision) {
                $messages["conflicts.{$field}"] = __(':who: foi alterado noutra janela depois de abrir esta página (agora: :now). O seu valor não foi gravado.', [
                    'who' => $who,
                    'now' => $current === null ? __('sem decisão') : $this->display($current->value),
                ]);

                continue;
            }

            $changes[] = compact('enrollment', 'current', 'value', 'justification');
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $change
     */
    private function applyImprovement(SchoolClass $class, array $change, User $recorder, ?string $operation): void
    {
        /** @var Enrollment $enrollment */
        $enrollment = $change['enrollment'];
        /** @var HigherEducationImprovement|null $current */
        $current = $change['current'];

        $event = [
            'subject' => HigherEducationScoreEvent::SUBJECT_IMPROVEMENT,
            'enrollment_id' => $enrollment->id,
            'previous_value' => $current?->value,
        ];

        if ($change['value'] === null) {
            $current?->delete();
            $this->history->record($class, $recorder, $operation, [...$event, 'action' => 'improvement_cleared', 'reason' => $current?->justification]);

            return;
        }

        HigherEducationImprovement::updateOrCreate(['enrollment_id' => $enrollment->id], [
            'class_id' => $class->id,
            'value' => $change['value'],
            'justification' => $change['justification'],
            'recorded_by' => $recorder->id,
        ]);

        $this->history->record($class, $recorder, $operation, [
            ...$event,
            'action' => $current === null ? 'improvement_recorded' : 'improvement_corrected',
            'new_value' => $change['value'],
            'justification' => $change['justification'],
        ]);
    }

    /**
     * Os pontos de carteira só existem em provas que os admitem, dentro do teto
     * do regime e sem passar da classificação da própria prova.
     *
     * @param  numeric-string  $points
     * @param  numeric-string|null  $score
     */
    private function portfolioPointsAreValid(HigherEducationComponent $component, HigherEducationRegime $regime, string $points, ?string $score): bool
    {
        if (! $component->allows_portfolio || $regime->portfolio_cap === null) {
            return false;
        }
        if (bccomp($points, $regime->portfolio_cap, self::DECIMAL_SCALE) > 0) {
            return false;
        }

        return $score === null || bccomp($points, $score, self::DECIMAL_SCALE) <= 0;
    }

    /**
     * Vazio não é zero: só um valor ausente é igual a um valor ausente.
     *
     * @param  numeric-string|null  $stored
     * @param  numeric-string|null  $incoming
     */
    private function sameDecimal(?string $stored, ?string $incoming): bool
    {
        if ($stored === null || $incoming === null) {
            return $stored === $incoming;
        }

        return bccomp($stored, $incoming, self::DECIMAL_SCALE) === 0;
    }

    private function describe(Enrollment $enrollment, string $what): string
    {
        $identity = $enrollment->student?->identity;
        $name = $identity === null ? __('Estudante') : $identity->display_name;
        if ($identity?->school_number !== null && $identity->school_number !== '') {
            $name .= " ({$identity->school_number})";
        }

        return "{$name} — {$what}";
    }

    private function describeScore(?HigherEducationComponentScore $score): string
    {
        return match (true) {
            $score === null => __('sem classificação'),
            $score->status === 'absent' => __('falta'),
            $score->score === null => __('sem classificação'),
            default => $this->display($score->score),
        };
    }

    /**
     * @param  numeric-string  $value
     */
    private function display(string $value): string
    {
        return str_replace('.', ',', $value);
    }
}
