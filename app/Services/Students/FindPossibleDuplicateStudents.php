<?php

namespace App\Services\Students;

use App\Models\EnrollmentStatus;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Support\Students\StudentLikeness;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * OS PARES DE ALUNOS QUE PODEM SER A MESMA PESSOA, numa organização.
 *
 * SUGERE, NUNCA UNE. A regra de semelhança é uma só (StudentLikeness) e aqui só se decide QUEM se
 * compara com quem, para a pergunta não pesar:
 *
 *  - Só se comparam alunos da mesma «primeira letra» (a do primeiro nome, sem acentos), em vez de
 *    todos contra todos. Os mesmos n.os de processo também geram o par, seja qual for o nome.
 *  - O trabalho tem teto (`MAX_COMPARISONS`): num ficheiro enorme a lista fica incompleta em vez
 *    de lenta, e diz-se (`truncated`).
 *  - Um par marcado «são alunos diferentes» não volta a ser sugerido.
 *  - Um par SIMILAR (nome abreviado, iniciais, gralha) em que os dois estão ativos na mesma turma
 *    não é sugerido: dois colegas de turma com nomes parecidos são duas pessoas.
 *    Um par SAME continua a sugerir-se: é o caso típico de quem criou o aluno duas vezes.
 *  - Antes do teto, os pares em que os dois têm inscrição vêm primeiro (são os que se revêem um a
 *    um), depois os que têm uma, e por fim os de duas fichas sem inscrição (o lote resolve-os).
 */
class FindPossibleDuplicateStudents
{
    /** O máximo de comparações por pedido. */
    public const MAX_COMPARISONS = 200_000;

    /**
     * O máximo de pares devolvidos. Uma lista de turma importada quatro vezes dá seis pares por
     * aluno: o teto tem de deixar ver uma turma inteira nessa situação.
     */
    public const MAX_PAIRS = 300;

    /**
     * @return array{pairs: list<array{a: int, b: int, likeness: string}>, truncated: bool}
     */
    public function find(int $organizationId): array
    {
        $identities = StudentIdentity::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)
            ->get(['id', 'student_id', 'organization_id', 'display_name', 'school_number', 'birth_date']);

        $buckets = [];
        $byNumber = [];

        foreach ($identities as $identity) {
            $letter = $this->firstLetter($identity->display_name);

            if ($letter !== null) {
                $buckets[$letter][] = $identity;
            }

            $number = $this->normalised($identity->school_number);

            if ($number !== null) {
                $byNumber[$number][] = $identity;
            }
        }

        $distinct = DB::table('student_distinctions')
            ->where('organization_id', $organizationId)
            ->get(['student_low_id', 'student_high_id'])
            ->mapWithKeys(fn (object $row): array => [$row->student_low_id.':'.$row->student_high_id => true])
            ->all();

        $activeClasses = DB::table('enrollments')
            ->where('organization_id', $organizationId)
            ->where('status', EnrollmentStatus::Active->value)
            ->get(['student_id', 'class_id'])
            ->groupBy('student_id')
            ->map(fn ($rows) => $rows->pluck('class_id')->all())
            ->all();

        $found = [];
        $comparisons = 0;
        $truncated = false;

        foreach ([...array_values($buckets), ...array_values($byNumber)] as $group) {
            $count = count($group);

            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    if (++$comparisons > self::MAX_COMPARISONS) {
                        $truncated = true;

                        break 3;
                    }

                    $low = min($group[$i]->student_id, $group[$j]->student_id);
                    $high = max($group[$i]->student_id, $group[$j]->student_id);
                    $key = $low.':'.$high;

                    if (isset($found[$key]) || isset($distinct[$key])) {
                        continue;
                    }

                    $likeness = StudentLikeness::ofIdentities($group[$i], $group[$j]);

                    if ($likeness === null) {
                        continue;
                    }

                    if ($likeness === StudentLikeness::SIMILAR
                        && array_intersect($activeClasses[$low] ?? [], $activeClasses[$high] ?? []) !== []) {
                        continue;
                    }

                    $found[$key] = ['a' => $low, 'b' => $high, 'likeness' => $likeness];
                }
            }
        }

        $enrolled = array_flip(DB::table('enrollments')
            ->where('organization_id', $organizationId)
            ->distinct()
            ->pluck('student_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
        $without = fn (array $pair): int => (isset($enrolled[$pair['a']]) ? 0 : 1) + (isset($enrolled[$pair['b']]) ? 0 : 1);

        $pairs = array_values($found);
        usort($pairs, fn (array $x, array $y): int => [$without($x), $x['likeness'] === StudentLikeness::SAME ? 0 : 1, $x['a'], $x['b']] <=> [$without($y), $y['likeness'] === StudentLikeness::SAME ? 0 : 1, $y['a'], $y['b']]);

        if (count($pairs) > self::MAX_PAIRS) {
            $truncated = true;
            $pairs = array_slice($pairs, 0, self::MAX_PAIRS);
        }

        return ['pairs' => $pairs, 'truncated' => $truncated];
    }

    /**
     * Cada par com o que o ecrã mostra de cada registo (identificação, pseudónimo e turmas) e qual
     * dos dois se sugere manter: o que tem mais informação (em empate, o mais antigo).
     *
     * @param  list<array{a: int, b: int, likeness: string}>  $pairs
     * @return list<array<string, mixed>>
     */
    public function present(int $organizationId, array $pairs): array
    {
        $ids = collect($pairs)->flatMap(fn (array $pair): array => [$pair['a'], $pair['b']])->unique()->values()->all();
        $cards = $this->cards($organizationId, $ids);
        $richness = $this->richness($ids, $cards);

        return array_values(collect($pairs)->map(function (array $pair) use ($cards, $richness): array {
            $keepA = ($richness[$pair['a']] ?? 0) >= ($richness[$pair['b']] ?? 0);

            return [
                'likeness' => $pair['likeness'],
                'a' => $cards[$pair['a']],
                'b' => $cards[$pair['b']],
                'keep' => $keepA ? $cards[$pair['a']]['ulid'] : $cards[$pair['b']]['ulid'],
            ];
        })->all());
    }

    /**
     * Procura de dois registos à escolha: só identificação, pseudónimo e turmas.
     *
     * @return list<array<string, mixed>>
     */
    public function search(int $organizationId, string $term, int $limit = 20): array
    {
        $needle = $this->plain($term);

        if ($needle === '') {
            return [];
        }

        $matches = StudentIdentity::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)
            ->get(['id', 'student_id', 'organization_id', 'display_name'])
            ->filter(fn (StudentIdentity $identity): bool => str_contains($this->plain($identity->display_name), $needle))
            ->pluck('student_id');

        $byCode = Student::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)
            ->where('pseudonym_code', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($term)).'%')
            ->pluck('id');

        $ids = $matches->merge($byCode)->unique()->sort()->take($limit)->values()->all();

        return array_values($this->cards($organizationId, $ids));
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, array<string, mixed>> por id de aluno
     */
    public function cards(int $organizationId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $students = Student::query()->withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)->whereIn('id', $ids)
            ->with(['identity' => fn ($query) => $query->withoutGlobalScope('organization')])
            ->get()->keyBy('id');

        $classes = DB::table('enrollments')
            ->join('classes', 'classes.id', '=', 'enrollments.class_id')
            ->whereIn('enrollments.student_id', $ids)
            ->where('enrollments.organization_id', $organizationId)
            ->where('classes.organization_id', $organizationId)
            ->orderBy('classes.label')
            ->get(['enrollments.student_id', 'classes.label', 'enrollments.status'])
            ->groupBy('student_id');

        $cards = [];

        foreach ($students as $id => $student) {
            $enrollments = $classes->get($id) ?? collect();

            $cards[(int) $id] = [
                'ulid' => $student->ulid,
                'pseudonym' => $student->pseudonym_code,
                'name' => $student->identity?->display_name,
                'enrollment_state' => $enrollments->isEmpty() ? 'none' : ($enrollments->contains('status', EnrollmentStatus::Active->value) ? 'active' : 'historical'),
                'classes' => $enrollments
                    ->map(fn (object $row): string => $row->label.($row->status === EnrollmentStatus::Active->value ? '' : ' ('.EnrollmentStatus::from($row->status)->label().')'))
                    ->unique()->values()->all(),
            ];
        }

        return $cards;
    }

    /**
     * @param  array<int, int>  $ids
     * @param  array<int, array<string, mixed>>  $cards
     * @return array<int, int>
     */
    protected function richness(array $ids, array $cards): array
    {
        $score = array_fill_keys($ids, 0);

        foreach (['enrollments', 'accompaniments', 'interventions', 'student_goals', 'timetable_activity_session_participants', 'timetable_activity_participants', 'student_notebook_entries'] as $table) {
            foreach (DB::table($table)->whereIn('student_id', $ids)->selectRaw('student_id, count(*) as total')->groupBy('student_id')->get() as $row) {
                $score[(int) $row->student_id] += (int) $row->total;
            }
        }

        foreach (['student_item_scores', 'evidence_records'] as $table) {
            foreach (DB::table($table)->join('enrollments', 'enrollments.id', '=', $table.'.enrollment_id')
                ->whereIn('enrollments.student_id', $ids)->selectRaw('enrollments.student_id as student_id, count(*) as total')
                ->groupBy('enrollments.student_id')->get() as $row) {
                $score[(int) $row->student_id] += (int) $row->total;
            }
        }

        foreach ($ids as $id) {
            $score[$id] += ($cards[$id]['name'] ?? null) !== null ? 1 : 0;
        }

        return $score;
    }

    protected function firstLetter(string $name): ?string
    {
        $words = array_values(array_filter(explode(' ', $this->plain($name)), fn (string $word): bool => ! in_array($word, ['de', 'da', 'do', 'das', 'dos', 'e'], true)));

        return $words === [] ? null : mb_substr($words[0], 0, 1);
    }

    protected function plain(string $value): string
    {
        return Str::of($value)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->squish()->toString();
    }

    protected function normalised(?string $value): ?string
    {
        $value = Str::of((string) $value)->squish()->lower()->toString();

        return $value === '' ? null : $value;
    }
}
