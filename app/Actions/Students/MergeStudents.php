<?php

namespace App\Actions\Students;

use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\Student;
use App\Models\StudentMerge;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\EnrollmentHistory;
use App\Services\StudentPhotoService;
use App\Services\Students\PlanStudentMerge;
use App\Services\Students\StudentMergePlan;
use App\Services\Students\StudentMergeRefused;
use App\Support\Privacy\BlindIndex;
use App\Support\Students\StudentReferences;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * UNE O REGISTO B NO REGISTO A (docs/domain-model.md §10.25): o professor registou o mesmo
 * aluno duas vezes (em EE/Inclusão e numa turma) e quer um só. A (`$kept`) é o que se mantém,
 * escolhido pelo utilizador; B (`$absorbed`) fica vazio e sai.
 *
 * NUNCA É AUTOMÁTICO. Só corre com uma ação explícita de quem pode unir e com a `signature` do
 * impacto que essa pessoa reviu (PlanStudentMerge): se o estado mudou entretanto, recusa.
 *
 * COMO NÃO PERDE NADA:
 *  - Tudo numa transação, com a organização e os dois alunos bloqueados por ordem de id.
 *  - Tudo se move por `DB::table()`: inclui as linhas com eliminação lógica, não dispara eventos
 *    nem toca em `updated_at`, autoria ou histórico. Cada linha mantém o id, o ulid e as datas.
 *  - A identificação funde-se: o nome e, quando os dois registos têm valores DIFERENTES, também o
 *    n.º de processo, a data de nascimento e a fotografia são ESCOLHIDOS pelo utilizador (sem
 *    escolha, recusa); onde só um dos lados tem valor, esse fica. O que se descarta fica cifrado
 *    em `student_merges.discarded_identity`.
 *  - Se uma chave que sobra impedir de apagar B, a base de dados recusa e TUDO reverte.
 *
 * O ficheiro da fotografia de B, se A já tinha uma, só se apaga DEPOIS de a transação fechar.
 */
class MergeStudents
{
    public function __construct(
        protected PlanStudentMerge $planner,
        protected EnrollmentHistory $history,
        protected AuditLog $audit,
    ) {}

    /** Os campos de identificação em que, havendo divergência, o utilizador escolhe o que fica. */
    public const CHOICE_FIELDS = ['process_number', 'birth_date', 'photo'];

    /**
     * @param  string  $nameFrom  `kept` ou `absorbed`: o nome que fica, quando os dois têm nome diferente
     * @param  array<string, string>  $choices  por campo (`process_number`, `birth_date`, `photo`): `kept` ou
     *                                          `absorbed`, o registo de onde vem o valor que fica. Obrigatório
     *                                          nos campos em que os dois registos têm valores diferentes.
     */
    public function execute(User $actor, Student $kept, Student $absorbed, string $nameFrom, string $signature, array $choices = []): StudentMerge
    {
        if ($kept->getKey() === $absorbed->getKey() || (int) $kept->organization_id !== (int) $absorbed->organization_id) {
            throw new StudentMergeRefused((string) __('Só se unem dois registos diferentes da mesma organização.'));
        }

        $organizationId = (int) $kept->organization_id;
        $photoToDelete = null;

        try {
            $merge = DB::transaction(function () use ($actor, $kept, $absorbed, $nameFrom, $signature, $choices, $organizationId, &$photoToDelete): StudentMerge {
                // A organização primeiro e os alunos por ordem de id: dois pedidos em sentido
                // contrário (A→B e B→A) esperam um pelo outro em vez de se cruzarem.
                Organization::query()->whereKey($organizationId)->lockForUpdate()->firstOrFail();

                $locked = Student::query()
                    ->withoutGlobalScope('organization')
                    ->where('organization_id', $organizationId)
                    ->whereIn('id', [$kept->getKey(), $absorbed->getKey()])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($locked->count() !== 2) {
                    throw new StudentMergeRefused((string) __('Um dos registos já não existe. Volte à lista e reveja.'));
                }

                $keptRow = $locked->get($kept->getKey());
                $absorbedRow = $locked->get($absorbed->getKey());

                $plan = $this->planner->plan($keptRow, $absorbedRow);

                if ($plan->isBlocked()) {
                    throw StudentMergeRefused::blocked($plan->blockers);
                }

                if (! hash_equals($plan->signature, $signature)) {
                    throw StudentMergeRefused::changed();
                }

                $this->assertChoices($plan, $choices);

                $manifest = ['moved' => [], 'removed' => []];
                $discarded = [];

                $this->removeEmptyEnrollments($plan, $manifest);
                $this->resolveSessionParticipants($plan, $manifest);
                $photoToDelete = $this->mergeIdentity($plan, $nameFrom, $choices, $manifest, $discarded);
                $this->mergeProfile($plan, $manifest);

                foreach (StudentReferences::MOVED as $table) {
                    $this->move($table, $plan->absorbedId, $plan->keptId, $manifest);
                }

                // Quem já tinha absorvido o absorvido passa a apontar para o que fica.
                $this->moveColumn('student_merges', 'kept_student_id', $plan->absorbedId, $plan->keptId, $manifest);
                $this->mergeDistinctions($plan, $manifest, $actor);

                DB::table('students')->where('id', $plan->absorbedId)->delete();

                $merge = StudentMerge::query()->withoutGlobalScope('organization')->create([
                    'organization_id' => $organizationId,
                    'kept_student_id' => $plan->keptId,
                    'absorbed_student_ulid' => $absorbedRow->ulid,
                    'absorbed_pseudonym_code' => $absorbedRow->pseudonym_code,
                    'merged_by' => $actor->getKey(),
                    'merged_at' => now(),
                    'manifest' => $this->sorted($manifest),
                    'discarded_identity' => $discarded === [] ? null : $discarded,
                ]);

                // Só ids e contagens: nunca nomes, textos nem o conteúdo descartado.
                $this->audit->record(
                    'student.merged',
                    $keptRow,
                    $actor,
                    (string) __('Dois registos de aluno unidos.'),
                    [
                        'absorbed_student_id' => $plan->absorbedId,
                        'merge_id' => $merge->getKey(),
                        'moved' => array_map('count', $manifest['moved']),
                        'removed' => array_map('count', $manifest['removed']),
                    ],
                );

                return $merge;
            });
        } catch (QueryException $exception) {
            // Uma chave que a unificação não conhecia impediu de apagar o registo: a transação
            // já reverteu e nada mudou.
            throw new StudentMergeRefused((string) __('Não foi possível unir os registos: há dados ligados ao aluno que a unificação ainda não sabe mover. Nada foi alterado.'), [], false);
        }

        if ($photoToDelete !== null) {
            Storage::disk(StudentPhotoService::DISK)->delete($photoToDelete);
        }

        return $merge;
    }

    /**
     * @param  array<string, array<string, array<int>>>  $manifest
     */
    protected function removeEmptyEnrollments(StudentMergePlan $plan, array &$manifest): void
    {
        foreach ($plan->removedEnrollmentIds as $enrollmentId) {
            $enrollment = Enrollment::query()->withoutGlobalScope('organization')->findOrFail($enrollmentId);

            foreach ($this->history->accompanyingTables() as $table) {
                foreach (DB::table($table)->where('enrollment_id', $enrollmentId)->pluck('id') as $id) {
                    $manifest['removed'][$table][] = (int) $id;
                }
            }

            $this->history->clearAccompanying($enrollment);
            DB::table('enrollments')->where('id', $enrollmentId)->delete();
            $manifest['removed']['enrollments'][] = $enrollmentId;
        }
    }

    /**
     * @param  array<string, array<string, array<int>>>  $manifest
     */
    protected function resolveSessionParticipants(StudentMergePlan $plan, array &$manifest): void
    {
        foreach ($plan->sessionPairs as $pair) {
            $keep = DB::table('timetable_activity_session_participants')->where('id', $pair['keep'])->first();
            $drop = DB::table('timetable_activity_session_participants')->where('id', $pair['drop'])->first();

            if ($keep === null || $drop === null) {
                continue;
            }

            $keepText = $this->decrypt($keep->observation);
            $dropText = $this->decrypt($drop->observation);
            // Na ordem dos registos: primeiro o texto da linha do aluno que fica.
            [$first, $second] = (int) $keep->student_id === $plan->keptId ? [$keepText, $dropText] : [$dropText, $keepText];
            $text = match (true) {
                $second === null || $second === $first => $first,
                $first === null => $second,
                default => $first."\n\n".$second,
            };

            DB::table('timetable_activity_session_participants')->where('id', $keep->id)->update([
                'observation' => $text === null ? null : Crypt::encryptString($text),
                'appraisal' => $keep->appraisal ?? $drop->appraisal,
                'share_with_class_teachers' => (bool) $keep->share_with_class_teachers || (bool) $drop->share_with_class_teachers,
            ]);

            DB::table('timetable_activity_session_participants')->where('id', $drop->id)->delete();
            $manifest['removed']['timetable_activity_session_participants'][] = (int) $drop->id;
        }
    }

    /**
     * Cada divergência de identificação tem de ter a sua escolha, e só `kept` ou `absorbed` valem.
     * Corre antes de tocar em nada: a união recusada não altera nada.
     *
     * @param  array<string, string>  $choices
     */
    protected function assertChoices(StudentMergePlan $plan, array $choices): void
    {
        $labels = [
            'process_number' => (string) __('o n.º de processo'),
            'birth_date' => (string) __('a data de nascimento'),
            'photo' => (string) __('a fotografia'),
        ];
        $missing = [];

        foreach (self::CHOICE_FIELDS as $field) {
            $diverges = $plan->identity[$field] === ($field === 'photo' ? 'both' : 'conflict');

            if (! $diverges) {
                continue;
            }

            if (! in_array($choices[$field] ?? null, ['kept', 'absorbed'], true)) {
                $missing[] = $labels[$field];
            }
        }

        if ($missing !== []) {
            throw new StudentMergeRefused((string) __('Os dois registos têm valores diferentes: escolha qual fica para :fields antes de unir.', ['fields' => implode(', ', $missing)]));
        }
    }

    /**
     * @param  array<string, string>  $choices
     * @param  array<string, array<string, array<int>>>  $manifest
     * @param  array<string, mixed>  $discarded
     * @return string|null o ficheiro da fotografia a apagar depois do commit
     */
    protected function mergeIdentity(StudentMergePlan $plan, string $nameFrom, array $choices, array &$manifest, array &$discarded): ?string
    {
        $theirs = DB::table('student_identities')->where('student_id', $plan->absorbedId)->first();

        if ($theirs === null) {
            return null;
        }

        $mine = DB::table('student_identities')->where('student_id', $plan->keptId)->first();

        if ($mine === null) {
            DB::table('student_identities')->where('id', $theirs->id)->update(['student_id' => $plan->keptId]);
            $manifest['moved']['student_identities'][] = (int) $theirs->id;

            return null;
        }

        $update = [];
        $myName = (string) $this->decrypt($mine->display_name);
        $theirName = (string) $this->decrypt($theirs->display_name);

        if ($plan->identity['name_choice'] === true) {
            if ($nameFrom === 'absorbed') {
                $update['display_name'] = Crypt::encryptString($theirName);
                $update['display_name_index'] = BlindIndex::of($theirName);
                $discarded['display_name'] = $myName;
            } else {
                $discarded['display_name'] = $theirName;
            }
        }

        $mineNumber = $this->decrypt($mine->school_number);
        $theirNumber = $this->decrypt($theirs->school_number);

        if ($plan->identity['process_number'] === 'filled') {
            $update['school_number'] = Crypt::encryptString((string) $theirNumber);
        } elseif ($plan->identity['process_number'] === 'conflict') {
            if ($choices['process_number'] === 'absorbed') {
                $update['school_number'] = Crypt::encryptString((string) $theirNumber);
                $discarded['school_number'] = $mineNumber;
            } else {
                $discarded['school_number'] = $theirNumber;
            }
        }

        if ($plan->identity['birth_date'] === 'filled') {
            $update['birth_date'] = $theirs->birth_date;
        } elseif ($plan->identity['birth_date'] === 'conflict') {
            if ($choices['birth_date'] === 'absorbed') {
                $update['birth_date'] = $theirs->birth_date;
                $discarded['birth_date'] = substr((string) $mine->birth_date, 0, 10);
            } else {
                $discarded['birth_date'] = substr((string) $theirs->birth_date, 0, 10);
            }
        }

        $photoToDelete = null;

        if ($plan->identity['photo'] === 'filled') {
            $update['photo_path'] = $theirs->photo_path;
        } elseif ($plan->identity['photo'] === 'both') {
            // A fotografia que NÃO foi escolhida é a única que se apaga, e só depois do commit.
            if ($choices['photo'] === 'absorbed') {
                $update['photo_path'] = $theirs->photo_path;
                $discarded['photo_path'] = $mine->photo_path;
                $photoToDelete = (string) $mine->photo_path;
            } else {
                $discarded['photo_path'] = $theirs->photo_path;
                $photoToDelete = (string) $theirs->photo_path;
            }
        }

        if ($update !== []) {
            DB::table('student_identities')->where('id', $mine->id)->update($update);
        }

        DB::table('student_identities')->where('id', $theirs->id)->delete();
        $manifest['removed']['student_identities'][] = (int) $theirs->id;

        return $photoToDelete;
    }

    /**
     * @param  array<string, array<string, array<int>>>  $manifest
     */
    protected function mergeProfile(StudentMergePlan $plan, array &$manifest): void
    {
        if ($plan->profile === 'none') {
            return;
        }

        $theirs = DB::table('student_pedagogical_profiles')->where('student_id', $plan->absorbedId)->first();

        if ($theirs === null) {
            return;
        }

        if ($plan->profile === 'move') {
            DB::table('student_pedagogical_profiles')->where('id', $theirs->id)->update(['student_id' => $plan->keptId]);
            $manifest['moved']['student_pedagogical_profiles'][] = (int) $theirs->id;

            return;
        }

        $mine = DB::table('student_pedagogical_profiles')->where('student_id', $plan->keptId)->first();

        if ($mine === null) {
            return;
        }

        $update = [];

        foreach (['interests', 'strengths'] as $field) {
            $own = $this->blankToNull($this->decrypt($mine->{$field}));
            $other = $this->blankToNull($this->decrypt($theirs->{$field}));

            if ($other === null || $other === $own) {
                continue;
            }

            if ($own === null) {
                $update[$field] = Crypt::encryptString($other);
                $update[$field.'_updated_by'] = $theirs->{$field.'_updated_by'};
                $update[$field.'_updated_at'] = $theirs->{$field.'_updated_at'};

                continue;
            }

            // Os dois escreveram: o texto de A, uma linha em branco e o de B. A autoria fica de A.
            $update[$field] = Crypt::encryptString($own."\n\n".$other);
        }

        if ($mine->activities_updated_by === null && $theirs->activities_updated_by !== null) {
            $update['activities_updated_by'] = $theirs->activities_updated_by;
            $update['activities_updated_at'] = $theirs->activities_updated_at;
        }

        // As atividades de B passam para o perfil de A, com o mesmo id, ulid e posição.
        $activityIds = DB::table('student_external_activities')->where('student_pedagogical_profile_id', $theirs->id)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($activityIds !== []) {
            DB::table('student_external_activities')->whereIn('id', $activityIds)->update(['student_pedagogical_profile_id' => $mine->id]);
            $manifest['moved']['student_external_activities'] = $activityIds;
        }

        if ($update !== [] || $activityIds !== []) {
            // Quem tem o formulário aberto vê a gravação seguinte recusada, em vez de apagar o que se juntou.
            $update['lock_version'] = (int) $mine->lock_version + 1;
            DB::table('student_pedagogical_profiles')->where('id', $mine->id)->update($update);
        }

        DB::table('student_pedagogical_profiles')->where('id', $theirs->id)->delete();
        $manifest['removed']['student_pedagogical_profiles'][] = (int) $theirs->id;
    }

    /**
     * @param  array<string, array<string, array<int>>>  $manifest
     */
    protected function mergeDistinctions(StudentMergePlan $plan, array &$manifest, User $actor): void
    {
        $rows = DB::table('student_distinctions')
            ->where(fn ($query) => $query->where('student_low_id', $plan->absorbedId)->orWhere('student_high_id', $plan->absorbedId))
            ->get();

        foreach ($rows as $row) {
            $other = (int) $row->student_low_id === $plan->absorbedId ? (int) $row->student_high_id : (int) $row->student_low_id;

            // «A e B são diferentes» deixa de fazer sentido: são o mesmo.
            $alreadyThere = $other === $plan->keptId
                ? true
                : DB::table('student_distinctions')->where('student_low_id', min($plan->keptId, $other))->where('student_high_id', max($plan->keptId, $other))->exists();

            if ($alreadyThere) {
                DB::table('student_distinctions')->where('id', $row->id)->delete();
                $manifest['removed']['student_distinctions'][] = (int) $row->id;

                continue;
            }

            DB::table('student_distinctions')->where('id', $row->id)->update([
                'student_low_id' => min($plan->keptId, $other),
                'student_high_id' => max($plan->keptId, $other),
            ]);
            $manifest['moved']['student_distinctions'][] = (int) $row->id;
        }
    }

    /**
     * @param  array<string, array<string, array<int>>>  $manifest
     */
    protected function move(string $table, int $from, int $to, array &$manifest): void
    {
        $this->moveColumn($table, 'student_id', $from, $to, $manifest);
    }

    /**
     * @param  array<string, array<string, array<int>>>  $manifest
     */
    protected function moveColumn(string $table, string $column, int $from, int $to, array &$manifest): void
    {
        $ids = DB::table($table)->where($column, $from)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($ids === []) {
            return;
        }

        foreach (array_chunk($ids, 500) as $chunk) {
            DB::table($table)->whereIn('id', $chunk)->update([$column => $to]);
        }

        $manifest['moved'][$table] = $ids;
    }

    /**
     * @param  array<string, array<string, array<int>>>  $manifest
     * @return array<string, array<string, array<int>>>
     */
    protected function sorted(array $manifest): array
    {
        foreach (['moved', 'removed'] as $kind) {
            ksort($manifest[$kind]);

            foreach ($manifest[$kind] as $table => $ids) {
                sort($ids);
                $manifest[$kind][$table] = $ids;
            }
        }

        return $manifest;
    }

    protected function decrypt(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : Crypt::decryptString((string) $value);
    }

    protected function blankToNull(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : $value;
    }
}
