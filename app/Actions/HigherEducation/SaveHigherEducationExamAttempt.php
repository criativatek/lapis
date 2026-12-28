<?php

namespace App\Actions\HigherEducation;

use App\Domain\HigherEducation\DecimalString;
use App\Models\Enrollment;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationRegime;
use App\Models\HigherEducationScoreEvent;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\HigherEducation\ScoreHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Regista (ou corrige) uma tentativa de exame. Uma falta nunca tem classificação, e a
 * classificação nunca excede a cotação máxima do exame. Cada registo e cada correção
 * ficam no histórico; corrigir sobre uma revisão que entretanto mudou é recusado.
 */
class SaveHigherEducationExamAttempt
{
    public function __construct(private readonly ScoreHistory $history) {}

    /**
     * @param  array<string, mixed>  $data  Os dados validados, sem a inscrição.
     * @param  array{raw_points: numeric-string|null, raw_max: numeric-string|null}|null  $source  Só a confirmação de uma grelha: a fração exata.
     */
    public function create(SchoolClass $class, Enrollment $enrollment, array $data, User $recorder, ?array $source = null): HigherEducationExamAttempt
    {
        return DB::transaction(function () use ($class, $enrollment, $data, $recorder, $source): HigherEducationExamAttempt {
            $regime = $this->lockRegime($class);
            $this->refuseAnnulledEnrollment((int) $enrollment->getKey());
            $attributes = $this->attributes($regime, $data);

            $attempt = HigherEducationExamAttempt::create([
                ...$attributes,
                'raw_points' => $source['raw_points'] ?? null,
                'raw_max' => $source['raw_max'] ?? null,
                'enrollment_id' => $enrollment->id,
                'class_id' => $class->id,
                'recorded_by' => $recorder->id,
            ]);

            $this->history->record($class, $recorder, null, [
                'subject' => HigherEducationScoreEvent::SUBJECT_EXAM,
                'enrollment_id' => $enrollment->id,
                'exam_attempt_id' => $attempt->id,
                'action' => 'exam_recorded',
                'new_status' => $attempt->status,
                'new_value' => $attempt->score,
                'max_score' => $regime->exam_max_score,
                'reason' => $attempt->season,
            ]);

            return $attempt;
        });
    }

    /**
     * As tentativas que uma grelha atualiza, de uma vez: as mesmas verificações e a mesma linha de
     * histórico de `update()`, com um número fixo de consultas. Só recebe linhas que mudam.
     *
     * @param  list<array{attempt: HigherEducationExamAttempt, data: array<string, mixed>, source: array{raw_points: numeric-string|null, raw_max: numeric-string|null}, revision: int|null}>  $rows
     */
    public function updateMany(SchoolClass $class, array $rows, User $recorder): void
    {
        if ($rows === []) {
            return;
        }

        DB::transaction(function () use ($class, $rows, $recorder): void {
            $regime = $this->lockRegime($class);
            $this->refuseAnnulledEnrollments(array_map(fn (array $row): int => $row['attempt']->enrollment_id, $rows));
            $revisions = $this->history->examRevisions($class);
            $now = now();
            $writes = [];
            $events = [];

            foreach ($rows as $row) {
                $attempt = $row['attempt'];
                if ($attempt->status === HigherEducationExamAttempt::STATUS_ANNULLED || $row['revision'] !== ($revisions[$attempt->id] ?? null)) {
                    throw ValidationException::withMessages([
                        'conflicts.exam' => __('Esta tentativa de exame foi alterada noutra janela depois de abrir esta página. O seu valor não foi gravado.'),
                    ]);
                }

                $previous = ['status' => $attempt->status, 'score' => $attempt->score];
                $attempt->fill([...$this->attributes($regime, $row['data']), ...$row['source'], 'recorded_by' => $recorder->id]);
                $attempt->forceFill(['updated_at' => $now]);
                $writes[] = $attempt->getAttributes();
                $events[] = [
                    'subject' => HigherEducationScoreEvent::SUBJECT_EXAM,
                    'enrollment_id' => $attempt->enrollment_id,
                    'exam_attempt_id' => $attempt->id,
                    'action' => 'exam_corrected',
                    'previous_status' => $previous['status'],
                    'previous_value' => $previous['score'],
                    'new_status' => $attempt->status,
                    'new_value' => $attempt->score,
                    'max_score' => $regime->exam_max_score,
                    'reason' => $attempt->season,
                ];
            }

            foreach (array_chunk($writes, 200) as $chunk) {
                HigherEducationExamAttempt::query()->upsert($chunk, ['id'], [
                    'season', 'taken_on', 'score', 'status', 'recorded_by', 'raw_points', 'raw_max', 'updated_at',
                ]);
            }
            $this->history->recordMany($class, $recorder, null, $events);
        });
    }

    /**
     * Já dentro do bloqueio, para um lote.
     *
     * @param  list<int>  $enrollmentIds
     */
    private function refuseAnnulledEnrollments(array $enrollmentIds): void
    {
        foreach (Enrollment::query()->whereKey($enrollmentIds)->lockForUpdate()->get() as $enrollment) {
            if ($enrollment->isAnnulled()) {
                throw ValidationException::withMessages(['enrollment' => __('Esta inscrição foi anulada. Reponha-a antes de mexer nos exames.')]);
            }
        }
    }

    /**
     * As tentativas novas de uma grelha, de uma vez: as mesmas regras e a mesma linha de histórico
     * de `create()`, com um número fixo de consultas.
     *
     * @param  list<array{enrollment: Enrollment, data: array<string, mixed>, source: array{raw_points: numeric-string|null, raw_max: numeric-string|null}}>  $rows
     * @return array<int, int> Id da tentativa por enrollment_id.
     */
    public function createMany(SchoolClass $class, array $rows, User $recorder): array
    {
        if ($rows === []) {
            return [];
        }

        return DB::transaction(function () use ($class, $rows, $recorder): array {
            $regime = $this->lockRegime($class);
            $this->refuseAnnulledEnrollments(array_map(fn (array $row): int => $row['enrollment']->id, $rows));

            $now = now();
            $attempts = [];
            foreach ($rows as $row) {
                $attempt = new HigherEducationExamAttempt([
                    ...$this->attributes($regime, $row['data']),
                    ...$row['source'],
                    'enrollment_id' => $row['enrollment']->id,
                    'class_id' => $class->id,
                    'recorded_by' => $recorder->id,
                ]);
                $attempt->forceFill(['ulid' => $attempt->newUniqueId(), 'organization_id' => $class->organization_id, 'created_at' => $now, 'updated_at' => $now]);
                $attempts[] = $attempt;
            }
            foreach (array_chunk($attempts, 200) as $chunk) {
                HigherEducationExamAttempt::query()->insert(array_map(fn (HigherEducationExamAttempt $attempt): array => $attempt->getAttributes(), $chunk));
            }

            $written = HigherEducationExamAttempt::query()->whereIn('ulid', array_map(fn (HigherEducationExamAttempt $attempt): string => $attempt->ulid, $attempts))->get();
            $this->history->recordMany($class, $recorder, null, array_values($written->map(fn (HigherEducationExamAttempt $attempt): array => [
                'subject' => HigherEducationScoreEvent::SUBJECT_EXAM,
                'enrollment_id' => $attempt->enrollment_id,
                'exam_attempt_id' => $attempt->id,
                'action' => 'exam_recorded',
                'new_status' => $attempt->status,
                'new_value' => $attempt->score,
                'max_score' => $regime->exam_max_score,
                'reason' => $attempt->season,
            ])->all()));

            return $written->mapWithKeys(fn (HigherEducationExamAttempt $attempt): array => [$attempt->enrollment_id => $attempt->id])->all();
        });
    }

    /**
     * @param  array<string, mixed>  $data  Os dados validados, sem a inscrição.
     * @param  array{raw_points: numeric-string|null, raw_max: numeric-string|null}|null  $source  Só a confirmação de uma grelha: a fração exata.
     */
    public function update(SchoolClass $class, HigherEducationExamAttempt $attempt, array $data, User $recorder, ?array $source = null): void
    {
        DB::transaction(function () use ($class, $attempt, $data, $recorder, $source): void {
            $regime = $this->lockRegime($class);
            $attempt->refresh();
            $this->refuseAnnulledEnrollment($attempt->enrollment_id);
            if ($attempt->status === HigherEducationExamAttempt::STATUS_ANNULLED) {
                throw ValidationException::withMessages(['conflicts.exam' => __('Esta tentativa foi anulada. Reponha-a antes de a corrigir.')]);
            }
            $attributes = $this->attributes($regime, $data);

            $unchanged = ($attributes['status'] ?? $attempt->status) === $attempt->status
                && $this->sameDecimal($attempt->score, array_key_exists('score', $attributes) ? $attributes['score'] : $attempt->score)
                && ($attributes['season'] ?? $attempt->season) === $attempt->season
                && (array_key_exists('taken_on', $attributes) ? $attributes['taken_on'] : $attempt->taken_on?->toDateString()) === $attempt->taken_on?->toDateString();
            if ($unchanged && ($source === null || ($this->sameDecimal($attempt->raw_points, $source['raw_points']) && $this->sameDecimal($attempt->raw_max, $source['raw_max'])))) {
                return;
            }

            $current = $this->history->examRevisions($class)[$attempt->id] ?? null;
            $sent = isset($data['revision']) ? (int) $data['revision'] : null;
            if ($sent !== $current) {
                throw ValidationException::withMessages([
                    'conflicts.exam' => __('Esta tentativa de exame foi alterada noutra janela depois de abrir esta página. O seu valor não foi gravado.'),
                ]);
            }

            $previous = ['status' => $attempt->status, 'score' => $attempt->score];
            $sameGrade = ($attributes['status'] ?? $previous['status']) === $previous['status']
                && $this->sameDecimal($previous['score'], array_key_exists('score', $attributes) ? $attributes['score'] : $previous['score']);
            $attempt->update([
                ...$attributes,
                'recorded_by' => $recorder->id,
                'raw_points' => $source['raw_points'] ?? ($source === null && $sameGrade ? $attempt->raw_points : null),
                'raw_max' => $source['raw_max'] ?? ($source === null && $sameGrade ? $attempt->raw_max : null),
            ]);

            $this->history->record($class, $recorder, null, [
                'subject' => HigherEducationScoreEvent::SUBJECT_EXAM,
                'enrollment_id' => $attempt->enrollment_id,
                'exam_attempt_id' => $attempt->id,
                'action' => 'exam_corrected',
                'previous_status' => $previous['status'],
                'previous_value' => $previous['score'],
                'new_status' => $attempt->status,
                'new_value' => $attempt->score,
                'max_score' => $regime->exam_max_score,
                'reason' => $attempt->season,
            ]);
        });
    }

    /**
     * Anular não é apagar: a tentativa fica guardada com a classificação e deixa de contar.
     */
    public function annul(SchoolClass $class, HigherEducationExamAttempt $attempt, ?int $revision, User $recorder): void
    {
        $this->changeStatus($class, $attempt, $revision, $recorder, 'exam_annulled', fn (): string => HigherEducationExamAttempt::STATUS_ANNULLED);
    }

    public function restore(SchoolClass $class, HigherEducationExamAttempt $attempt, ?int $revision, User $recorder): void
    {
        // O estado anterior está na linha do histórico que a anulou.
        $this->changeStatus($class, $attempt, $revision, $recorder, 'exam_restored', fn (): string => (string) (HigherEducationScoreEvent::query()
            ->where('exam_attempt_id', $attempt->id)->where('action', 'exam_annulled')->orderByDesc('id')->value('previous_status')
            ?? ($attempt->score === null ? 'absent' : 'recorded')));
    }

    /** @param  \Closure(): string  $status */
    private function changeStatus(SchoolClass $class, HigherEducationExamAttempt $attempt, ?int $revision, User $recorder, string $action, \Closure $status): void
    {
        DB::transaction(function () use ($class, $attempt, $revision, $recorder, $action, $status): void {
            $regime = $this->lockRegime($class);
            $attempt->refresh();
            $this->refuseAnnulledEnrollment($attempt->enrollment_id);
            $annulled = $attempt->status === HigherEducationExamAttempt::STATUS_ANNULLED;
            if ($annulled === ($action === 'exam_annulled')) {
                return;
            }
            if ($revision !== ($this->history->examRevisions($class)[$attempt->id] ?? null)) {
                throw ValidationException::withMessages(['conflicts.exam' => __('Esta tentativa de exame foi alterada noutra janela depois de abrir esta página. Atualize a página.')]);
            }

            $previous = $attempt->status;
            $attempt->update(['status' => $status(), 'recorded_by' => $recorder->id]);
            $this->history->record($class, $recorder, null, [
                'subject' => HigherEducationScoreEvent::SUBJECT_EXAM,
                'enrollment_id' => $attempt->enrollment_id,
                'exam_attempt_id' => $attempt->id,
                'action' => $action,
                'previous_status' => $previous,
                'previous_value' => $attempt->score,
                'new_status' => $attempt->status,
                'new_value' => $attempt->score,
                'max_score' => $regime->exam_max_score,
                'reason' => $attempt->season,
            ]);
        });
    }

    /** Já dentro do bloqueio: a inscrição pode ter sido anulada depois de o pedido ter sido aceite. */
    private function refuseAnnulledEnrollment(int $enrollmentId): void
    {
        if (Enrollment::query()->whereKey($enrollmentId)->lockForUpdate()->firstOrFail()->isAnnulled()) {
            throw ValidationException::withMessages(['enrollment' => __('Esta inscrição foi anulada. Reponha-a antes de mexer nos exames.')]);
        }
    }

    private function lockRegime(SchoolClass $class): HigherEducationRegime
    {
        return HigherEducationRegime::query()->where('class_id', $class->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(HigherEducationRegime $regime, array $data): array
    {
        $score = DecimalString::nullable($data['score'] ?? null);

        if (($data['status'] ?? null) === 'absent' && $score !== null) {
            throw ValidationException::withMessages(['score' => __('Uma falta não pode ter classificação.')]);
        }
        if ($score !== null && bccomp($score, $regime->exam_max_score, 10) > 0) {
            throw ValidationException::withMessages(['score' => __('A classificação excede a cotação máxima do exame.')]);
        }

        return collect($data)->except('revision')->all();
    }

    /**
     * @param  numeric-string|null  $stored
     */
    private function sameDecimal(?string $stored, mixed $incoming): bool
    {
        $incoming = DecimalString::nullable($incoming);
        if ($stored === null || $incoming === null) {
            return $stored === $incoming;
        }

        return bccomp($stored, $incoming, 10) === 0;
    }
}
