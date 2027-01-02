<?php

namespace App\Services\Import\Backup;

use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\EvidenceRecord;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\InstrumentStatus;
use App\Models\InstrumentStudentComment;
use App\Models\Organization;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\ScaleLevel;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\InstrumentCompleteness;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * O RESTAURO COM SUBSTITUIÇÃO — o que a opção mudaria, calculado sem escrever nada.
 *
 * Por omissão o restauro só acrescenta: uma linha com a mesma identidade e dados diferentes é
 * um `conflict` e fica o que está na conta (BuildImportPlan). A substituição é uma escolha
 * expressa, por cima disso, que repõe os valores da cópia nesses registos. Este serviço diz
 * QUAIS seriam, com contagens por domínio e exemplos de rótulos neutros (o elemento, a questão,
 * a turma e o número do aluno; nunca nomes nem texto livre), e quais ficam de fora e porquê.
 *
 * SÓ TRÊS DOMÍNIOS, de propósito — os registos que um professor altera por engano e que se
 * repõem sem mexer em mais nada:
 *
 *  - `student_item_scores` — a pontuação de um aluno numa questão. Escrita por `RecordScores`,
 *    o mesmo serviço da grelha: as mesmas regras (o estado do elemento, a cotação máxima, o
 *    aluno que já não frequentava na data do elemento).
 *  - `instrument_student_comments` — o comentário privado sobre um aluno num elemento.
 *  - `evidence_records` — o texto de um registo.
 *
 * FICAM DE FORA, e a pré-visualização não os oferece: as classificações confirmadas (corrigem-se
 * por retificação, que guarda a história; o sistema propõe e o professor decide), os relatórios
 * finalizados (documentos fechados), a estrutura (perfis, elementos, questões, turmas, alunos —
 * mudá-la arrastaria resultados que o professor não escolheu) e tudo o que não é um registo do
 * próprio professor.
 *
 * SÓ O QUE É DO PRÓPRIO: uma pontuação lançada, um comentário escrito ou um registo criado por
 * outro professor da turma não é oferecido — fica como está, com o motivo.
 *
 * SÓ O MESMO REGISTO: um comentário tem de ser do mesmo par elemento–aluno; um registo, do mesmo
 * aluno, da mesma turma e do mesmo tipo que na cópia. Um texto sobre um aluno nunca vai parar ao
 * registo de outro.
 *
 * O ESTADO DE HOJE FAZ PARTE DA IMPRESSÃO DIGITAL: cada alteração leva o que a linha tem agora
 * (`expected`: a versão, um resumo do texto, a data da última alteração). Uma edição feita depois
 * da pré-visualização muda a impressão digital e a confirmação é recusada; ao escrever, cada linha
 * é relida trancada e comparada com isso (`ApplyReplacements`).
 *
 * A AUTORIZAÇÃO É A DA APLICAÇÃO, POR TURMA: cada registo só é substituível se quem restaura
 * pode escrever nessa turma agora — `SchoolClassPolicy::assess` para pontuações e comentários,
 * `writeRecords` para registos (titular ou coprofessor, nunca observador, nunca numa turma
 * arquivada). As linhas vêm do plano, que já só reconhece registos da organização de destino.
 *
 * @phpstan-type Change array{domain: string, id: int, values: array<string, mixed>, expected: array<string, mixed>, label: string, current: string, backup: string, instrument_id?: int}
 */
class BuildReplacementPlan
{
    public const array DOMAINS = ['student_item_scores', 'instrument_student_comments', 'evidence_records'];

    private const int EXAMPLES = 10;

    /** @var array<string, bool> */
    private array $abilities = [];

    /** @var array<int, array<int, true>> instrument id => enrolments that refuse scores on its date */
    private array $refusingByInstrument = [];

    /**
     * @param  array<string, mixed>  $canonical
     * @param  array<string, array<int, array<string, mixed>>>  $rows  o plano base (BuildImportPlan, sem seleção)
     * @return array{total: int, fingerprint: string, domains: list<array{domain: string, label: string, count: int, fingerprint: string, examples: list<array{label: string, current: string, backup: string}>, refused: list<array{reason: string, count: int}>}>, changes: list<Change>}
     */
    public function build(array $canonical, array $rows, Organization $destination, User $actor): array
    {
        $this->abilities = [];
        $this->refusingByInstrument = [];
        $this->otherWriters = [];

        $byDomain = [
            'student_item_scores' => $this->scores($canonical, $rows, $actor),
            'instrument_student_comments' => $this->comments($canonical, $rows, $actor),
            'evidence_records' => $this->records($canonical, $rows, $actor),
        ];

        $domains = [];
        $changes = [];

        foreach ($byDomain as $domain => [$domainChanges, $refusals]) {
            if ($domainChanges === [] && $refusals === []) {
                continue;
            }

            $domains[] = [
                'domain' => $domain,
                'label' => $this->domainLabel($domain),
                'count' => count($domainChanges),
                // One fingerprint per domain: the teacher chooses domain by domain.
                'fingerprint' => $this->fingerprint($domainChanges),
                'examples' => array_map(fn (array $change): array => ['label' => $change['label'], 'current' => $change['current'], 'backup' => $change['backup']], array_slice($domainChanges, 0, self::EXAMPLES)),
                'refused' => array_map(fn (string $reason, int $count): array => ['reason' => $reason, 'count' => $count], array_keys(array_count_values($refusals)), array_count_values($refusals)),
            ];

            array_push($changes, ...$domainChanges);
        }

        return [
            'total' => count($changes),
            'fingerprint' => $this->fingerprint($changes),
            'domains' => $domains,
            'changes' => $changes,
        ];
    }

    /**
     * What the preview needs, without the values to write.
     *
     * @param  array{total: int, fingerprint: string, domains: list<array<string, mixed>>, changes: list<mixed>}  $plan
     * @return array{total: int, fingerprint: string, domains: list<array<string, mixed>>}
     */
    public static function forPreview(array $plan): array
    {
        return ['total' => $plan['total'], 'fingerprint' => $plan['fingerprint'], 'domains' => $plan['domains']];
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @return array{0: list<Change>, 1: list<string>}
     */
    private function scores(array $canonical, array $rows, User $actor): array
    {
        $scoresIn = $this->list($canonical['student_item_scores'] ?? []);
        $planned = $rows['student_item_scores'] ?? [];
        $items = $this->existingIds($rows['instrument_items'] ?? []);
        $enrollments = $this->enrollmentIds($rows['enrollments'] ?? []);

        /** @var list<array{0: array<string, mixed>, 1: int, 2: int}> $candidates */
        $candidates = [];

        foreach ($scoresIn as $index => $row) {
            if (($planned[$index]['classification'] ?? null) !== 'conflict') {
                continue;
            }

            $itemId = $items[(string) ($row['item_ulid'] ?? '')] ?? null;
            $enrollmentId = $enrollments[(string) ($row['enrollment_ulid'] ?? '')] ?? null;

            if ($itemId !== null && $enrollmentId !== null) {
                $candidates[] = [$row, $itemId, $enrollmentId];
            }
        }

        if ($candidates === []) {
            return [[], []];
        }

        $itemModels = InstrumentItem::query()->whereKey(array_column($candidates, 1))->with('instrument.schoolClass')->get()->keyBy('id');
        $enrollmentModels = Enrollment::query()->whereKey(array_column($candidates, 2))->get()->keyBy('id');
        $current = StudentItemScore::query()->whereIn('instrument_item_id', array_column($candidates, 1))->whereIn('enrollment_id', array_column($candidates, 2))->get()
            ->keyBy(fn (StudentItemScore $score): string => "{$score->instrument_item_id}:{$score->enrollment_id}");

        $changes = [];
        $refusals = [];

        foreach ($candidates as [$row, $itemId, $enrollmentId]) {
            $item = $itemModels->get($itemId);
            $enrollment = $enrollmentModels->get($enrollmentId);
            $score = $current->get("{$itemId}:{$enrollmentId}");
            $instrument = $item?->instrument;

            if (! $item instanceof InstrumentItem || ! $enrollment instanceof Enrollment || ! $score instanceof StudentItemScore || ! $instrument instanceof Instrument || $instrument->class_id !== $enrollment->class_id) {
                continue;
            }

            $state = ResultState::tryFrom((string) ($row['result_state'] ?? ''));
            $points = $row['points_earned'] ?? null;

            if ($state === null) {
                continue;
            }

            if ($score->result_state === $state && (string) $score->points_earned === (string) $points) {
                continue;
            }

            $reason = $state === ResultState::Pending
                ? (string) __('Na cópia, a célula estava por avaliar: a substituição não apaga pontuações.')
                : $this->refuseScore($instrument, $item, $enrollment, $score, $state, $points, $actor);
            $levelId = $this->scaleLevelId($row['scale_level'] ?? null);

            if ($reason === null && $levelId === false) {
                $reason = (string) __('O nível de escala da cópia já não existe nesta conta.');
            }

            if ($reason !== null) {
                $refusals[] = $reason;

                continue;
            }

            $changes[] = [
                'domain' => 'student_item_scores',
                'id' => (int) $score->getKey(),
                'instrument_id' => (int) $instrument->getKey(),
                'values' => [
                    'enrollment_id' => $enrollmentId,
                    'instrument_item_id' => $itemId,
                    'result_state' => $state->value,
                    'points_earned' => $state->carriesValue() ? $points : null,
                    'scale_level_id' => $state->carriesValue() && is_int($levelId) ? $levelId : null,
                    'state_reason' => $this->stateReason($row['state_reason'] ?? null, $item, $state, $points),
                    // `RecordScores` refuses the cell (stale) if it changed since it was read.
                    'lock_version' => (int) $score->lock_version,
                ],
                'expected' => [
                    'lock_version' => (int) $score->lock_version,
                    'result_state' => $score->result_state->value,
                    'points_earned' => $score->points_earned === null ? null : (string) $score->points_earned,
                    'scale_level_id' => $score->scale_level_id,
                    'state_reason' => $score->state_reason,
                ],
                'label' => $this->scoreLabel($instrument, $item, $enrollment),
                'current' => $this->scoreText($score->result_state, $score->points_earned === null ? null : (string) $score->points_earned),
                'backup' => $this->scoreText($state, $points === null ? null : (string) $points),
            ];
        }

        return [$changes, $refusals];
    }

    private function refuseScore(Instrument $instrument, InstrumentItem $item, Enrollment $enrollment, StudentItemScore $score, ResultState $state, mixed $points, User $actor): ?string
    {
        $class = $instrument->schoolClass;

        if (! $class instanceof SchoolClass || ! $this->can($actor, 'assess', $class)) {
            return (string) __('Não pode lançar pontuações nesta turma (só a observa, não a leciona ou está arquivada).');
        }

        if (! $this->isOwn($score->assessed_by, $actor)) {
            return (string) __('Lançada por outro professor da turma: fica como está.');
        }

        // «Faltou», «Não aplicável» and the other states without a value carry no author
        // (`RecordScores` only stamps `assessed_by` with a value): with another teacher who writes
        // in the class, it may be theirs, and it stays.
        if ($score->assessed_by === null && $this->hasOtherWriters($class, $actor)) {
            return (string) __('Marcada sem autor registado numa turma com outros professores: fica como está.');
        }

        if ($instrument->status === InstrumentStatus::Completed) {
            return (string) __('A correção do elemento está concluída: reabra-a para substituir as pontuações.');
        }

        if (! in_array($instrument->status, [InstrumentStatus::Prepared, InstrumentStatus::InCorrection], true)) {
            return (string) __('O elemento não aceita pontuações no estado em que está.');
        }

        if (isset($this->refusingFor($instrument)[(int) $enrollment->getKey()])) {
            return (string) __('O aluno não frequentava a turma na data do elemento.');
        }

        if ($state->carriesValue() && $points !== null && (float) $points > (float) $item->points_possible) {
            return (string) __('A pontuação da cópia ultrapassa a cotação atual da questão.');
        }

        if ($state->carriesValue() && is_numeric($points) && (float) $points < 0 && ! $item->takesNegativeMarks()) {
            return (string) __('A pontuação da cópia é negativa numa questão que não é de desconto.');
        }

        return null;
    }

    /**
     * The enrolments of the instrument's class that refuse a score on its date — one query per
     * instrument, not one per cell.
     *
     * @return array<int, true>
     */
    private function refusingFor(Instrument $instrument): array
    {
        return $this->refusingByInstrument[(int) $instrument->getKey()] ??= Enrollment::refusingScoresAppliedOn(
            Enrollment::query()->where('class_id', $instrument->class_id)->pluck('id')->all(),
            $instrument->applied_on,
        )->mapWithKeys(fn (Enrollment $enrollment): array => [(int) $enrollment->getKey() => true])->all();
    }

    /** @var array<int, bool> */
    private array $otherWriters = [];

    private function hasOtherWriters(SchoolClass $class, User $actor): bool
    {
        return $this->otherWriters[(int) $class->getKey()] ??= DB::table('class_teachers')
            ->where('class_id', $class->getKey())
            ->where('user_id', '!=', $actor->getKey())
            ->where('role', '!=', 'observer')
            ->exists();
    }

    /**
     * Whether someone else edited the record after it was written: the last `record.updated`
     * of the record in the audit trail (the normal edit writes one; the record has no
     * `updated_by`).
     */
    private function editedBySomeoneElse(EvidenceRecord $record, User $actor): bool
    {
        $causer = AuditEvent::query()->withoutGlobalScopes()
            ->where('organization_id', $record->organization_id)
            ->where('event', 'record.updated')
            ->where('subject_type', class_basename($record))
            ->where('subject_id', $record->getKey())
            ->orderByDesc('id')
            ->value('causer_id');

        return $causer !== null && (int) $causer !== (int) $actor->getKey();
    }

    private function isOwn(mixed $authorId, User $actor): bool
    {
        return $authorId === null || (int) $authorId === (int) $actor->getKey();
    }

    /**
     * The «sem bónus atribuído» marker comes back only when it is still coherent with the cell
     * (bonus item, assessed, zero points) — the same rule the insert-only restore applies.
     */
    private function stateReason(mixed $reason, InstrumentItem $item, ResultState $state, mixed $points): ?string
    {
        if (! is_string($reason) || $reason === '') {
            return null;
        }

        if ($reason === InstrumentCompleteness::BONUS_NOT_AWARDED) {
            return $item->is_bonus && $state === ResultState::Assessed && $points !== null && (float) $points === 0.0 ? $reason : null;
        }

        return mb_substr($reason, 0, 255);
    }

    /**
     * @return int|false|null null = no level; false = a level the destination does not have
     */
    private function scaleLevelId(mixed $ref): int|false|null
    {
        if (! is_array($ref)) {
            return null;
        }

        $scaleRef = is_array($ref['scale'] ?? null) ? $ref['scale'] : [];
        $scale = ($scaleRef['is_system'] ?? false) === true
            ? Scale::query()->whereNull('organization_id')->where('name', (string) ($scaleRef['name'] ?? ''))->first()
            : Scale::query()->where('ulid', (string) ($scaleRef['ulid'] ?? ''))->first();

        $id = $scale === null ? null : ScaleLevel::query()->where('scale_id', $scale->getKey())->where('code', (string) ($ref['code'] ?? ''))->value('id');

        return $id === null ? false : (int) $id;
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @return array{0: list<Change>, 1: list<string>}
     */
    private function comments(array $canonical, array $rows, User $actor): array
    {
        $commentsIn = collect($this->list($canonical['instrument_student_comments'] ?? []))->keyBy('ulid');
        $instruments = $this->existingIds($rows['instruments'] ?? [], ['existing', 'conflict']);
        $enrollments = $this->enrollmentIds($rows['enrollments'] ?? []);
        $conflicts = collect($rows['instrument_student_comments'] ?? [])->where('classification', 'conflict')->filter(fn (array $row): bool => isset($row['existing_id']));

        if ($conflicts->isEmpty()) {
            return [[], []];
        }

        $existing = InstrumentStudentComment::query()->whereKey($conflicts->pluck('existing_id'))->get()->keyBy('id');
        $instrumentModels = Instrument::query()->whereKey($existing->pluck('instrument_id')->unique())->with('schoolClass')->get()->keyBy('id');
        $enrollmentModels = Enrollment::query()->whereKey($existing->pluck('enrollment_id')->unique())->get()->keyBy('id');
        $changes = [];
        $refusals = [];

        foreach ($conflicts as $row) {
            $file = $commentsIn->get($row['ulid'] ?? null);
            $comment = $existing->get($row['existing_id']);

            if (! is_array($file) || ! $comment instanceof InstrumentStudentComment || ! is_string($file['body'] ?? null) || $file['body'] === '') {
                continue;
            }

            // Only a comment that is the SAME pair with another text; one that moved to another
            // student or element stays a conflict the teacher resolves by hand.
            $samePair = ($instruments[(string) ($file['instrument_ulid'] ?? '')] ?? null) === $comment->instrument_id
                && ($enrollments[(string) ($file['enrollment_ulid'] ?? '')] ?? null) === $comment->enrollment_id;

            if (! $samePair || $comment->body === $file['body']) {
                continue;
            }

            $instrument = $instrumentModels->get($comment->instrument_id);
            $enrollment = $enrollmentModels->get($comment->enrollment_id);
            $class = $instrument?->schoolClass;

            if (! $instrument instanceof Instrument || ! $enrollment instanceof Enrollment || ! $class instanceof SchoolClass) {
                continue;
            }

            if (! $this->can($actor, 'assess', $class)) {
                $refusals[] = (string) __('Não pode escrever nesta turma (só a observa, não a leciona ou está arquivada).');

                continue;
            }

            if (! $this->isOwn($comment->updated_by ?? $comment->created_by, $actor)) {
                $refusals[] = (string) __('Escrito por outro professor da turma: fica como está.');

                continue;
            }

            if ($instrument->status === InstrumentStatus::Cancelled) {
                $refusals[] = (string) __('O elemento está anulado: reverta a anulação antes de substituir o comentário.');

                continue;
            }

            $changes[] = [
                'domain' => 'instrument_student_comments',
                'id' => (int) $comment->getKey(),
                'values' => ['body' => $file['body']],
                'expected' => ['lock_version' => (int) $comment->lock_version, 'body' => hash('sha256', (string) $comment->body)],
                'label' => (string) __('«:instrument», :class, aluno n.º :number', ['instrument' => $instrument->title, 'class' => $class->label, 'number' => (string) ($enrollment->class_number ?? '—')]),
                'current' => '',
                'backup' => '',
            ];
        }

        return [$changes, $refusals];
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @return array{0: list<Change>, 1: list<string>}
     */
    private function records(array $canonical, array $rows, User $actor): array
    {
        $recordsIn = collect($this->list($canonical['evidence_records'] ?? []))->keyBy('ulid');
        $classes = $this->existingIds($rows['classes'] ?? [], ['existing', 'conflict']);
        $enrollments = $this->enrollmentIds($rows['enrollments'] ?? []);
        $conflicts = collect($rows['evidence_records'] ?? [])->where('classification', 'conflict')->filter(fn (array $row): bool => isset($row['existing_id']));

        if ($conflicts->isEmpty()) {
            return [[], []];
        }

        $existing = EvidenceRecord::query()->whereKey($conflicts->pluck('existing_id'))->with(['schoolClass', 'enrollment'])->get()->keyBy('id');
        $changes = [];
        $refusals = [];

        foreach ($conflicts as $row) {
            $file = $recordsIn->get($row['ulid'] ?? null);
            $record = $existing->get($row['existing_id']);

            if (! is_array($file) || ! $record instanceof EvidenceRecord || ! is_string($file['description'] ?? null) || $record->description === $file['description']) {
                continue;
            }

            $class = $record->schoolClass;

            if (! $class instanceof SchoolClass) {
                continue;
            }

            // Permission first: a class the plan refused (archived, observed, not taught) is not in
            // the class map below, and would read as «moved».
            if (! $this->can($actor, 'writeRecords', $class)) {
                $refusals[] = (string) __('Não pode escrever registos nesta turma (só a observa, não a leciona ou está arquivada).');

                continue;
            }

            // The SAME record: the same student, class and kind as in the backup. A record moved to
            // another student (or class, or kind) since the copy never receives the old text.
            $fileEnrollment = is_string($file['enrollment_ulid'] ?? null) ? ($enrollments[$file['enrollment_ulid']] ?? -1) : null;
            $sameRecord = ($classes[(string) ($file['class_ulid'] ?? '')] ?? null) === $record->class_id
                && $fileEnrollment === $record->enrollment_id
                && ($file['kind'] ?? null) === $record->kind->value;

            if (! $sameRecord) {
                $refusals[] = (string) __('O registo mudou de aluno, de turma ou de tipo depois da cópia: fica como está.');

                continue;
            }

            if (! $this->isOwn($record->created_by, $actor) || $this->editedBySomeoneElse($record, $actor)) {
                $refusals[] = (string) __('Escrito por outro professor da turma: fica como está.');

                continue;
            }

            $changes[] = [
                'domain' => 'evidence_records',
                'id' => (int) $record->getKey(),
                'values' => ['description' => $file['description']],
                'expected' => [
                    'description' => hash('sha256', (string) $record->description),
                    'enrollment_id' => $record->enrollment_id,
                    'updated_at' => $record->updated_at?->toIso8601String(),
                ],
                'label' => (string) __(':kind de :date, :class, aluno n.º :number', [
                    'kind' => $record->kind->label(), 'date' => $record->occurred_at->format('d/m/Y'), 'class' => $class->label,
                    'number' => $record->enrollment_id === null ? '—' : (string) ($record->enrollment->class_number ?? '—'),
                ]),
                'current' => '',
                'backup' => '',
            ];
        }

        return [$changes, $refusals];
    }

    private function can(User $actor, string $ability, SchoolClass $class): bool
    {
        return $this->abilities["{$ability}:{$class->getKey()}"] ??= Gate::forUser($actor)->inspect($ability, $class)->allowed();
    }

    private function scoreLabel(Instrument $instrument, InstrumentItem $item, Enrollment $enrollment): string
    {
        $class = $instrument->schoolClass;

        return (string) __('«:instrument», questão :item, :class, aluno n.º :number', [
            'instrument' => $instrument->title,
            'item' => $item->code,
            'class' => $class instanceof SchoolClass ? $class->label : '—',
            'number' => (string) ($enrollment->class_number ?? '—'),
        ]);
    }

    private function scoreText(ResultState $state, ?string $points): string
    {
        if ($state === ResultState::Assessed && $points !== null) {
            $number = str_contains($points, '.') ? rtrim(rtrim($points, '0'), '.') : $points;

            return str_replace('.', ',', $number === '' ? '0' : $number).' '.__('pontos');
        }

        return $state->label();
    }

    private function domainLabel(string $domain): string
    {
        return match ($domain) {
            'student_item_scores' => (string) __('Pontuações por questão'),
            'instrument_student_comments' => (string) __('Comentários sobre alunos nos elementos'),
            default => (string) __('Texto de registos'),
        };
    }

    /**
     * @param  list<Change>  $changes
     */
    private function fingerprint(array $changes): string
    {
        // What is written AND what the row holds now: an edit made after the preview changes it.
        $shape = array_map(fn (array $change): array => [$change['domain'], $change['id'], hash('sha256', (string) json_encode([$change['values'], $change['expected']]))], $changes);

        return hash('sha256', (string) json_encode($shape));
    }

    /**
     * @param  array<int, array<string, mixed>>  $planRows
     * @param  list<string>  $classifications
     * @return array<string, int> ulid => id na conta
     */
    private function existingIds(array $planRows, array $classifications = ['existing']): array
    {
        $ids = [];

        foreach ($planRows as $row) {
            if (in_array($row['classification'] ?? null, $classifications, true) && is_string($row['ulid'] ?? null) && isset($row['existing_id'])) {
                $ids[$row['ulid']] = (int) $row['existing_id'];
            }
        }

        return $ids;
    }

    /**
     * The enrolments that already exist, including those whose state changed since the copy
     * (`history_anchor`): the plan's dependents see them as existing, and so does this.
     *
     * @param  array<int, array<string, mixed>>  $planRows
     * @return array<string, int>
     */
    private function enrollmentIds(array $planRows): array
    {
        $anchored = array_map(fn (array $row): array => ($row['history_anchor'] ?? false) === true ? ['classification' => 'existing'] + $row : $row, $planRows);

        return $this->existingIds($anchored);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function list(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }
}
