<?php

namespace App\Services\Students;

use App\Models\Student;
use App\Models\StudentIdentity;
use App\Support\Students\StudentLikeness;
use App\Support\Students\StudentReferences;
use Illuminate\Support\Facades\DB;

/**
 * «REGISTOS REPETIDOS SEM TURMA NEM DADOS» (docs/domain-model.md §10.25): as fichas que só existem
 * porque uma lista de turma foi importada outra vez depois de os alunos serem retirados da turma.
 *
 * UMA FICHA ENTRA SE, E SÓ SE, CUMPRE TODAS ESTAS CONDIÇÕES (verificadas aqui, no servidor):
 *  (a) nenhuma inscrição, de qualquer estado;
 *  (b) nenhum dado associado em NENHUMA tabela com chave para o aluno — as tabelas vêm do
 *      inventário `StudentReferences` (um teste falha se aparecer uma que isto não conheça);
 *  (c) nenhum atributo de identidade que a ficha gémea não tenha: um n.º de processo ou uma data
 *      de nascimento só se admitem se forem IGUAIS aos da gémea; uma fotografia nunca;
 *  (d) existe EXATAMENTE uma ficha gémea — o mesmo nome normalizado (StudentLikeness::nameKey), na
 *      mesma organização, com inscrição. Com várias, não entra;
 *  (e) o par não está marcado «São alunos diferentes» (nem a ficha tem qualquer marca).
 *
 * SÓ SUGERE. Quem une é MergeRedundantEmptyStudents, com confirmação e revalidação.
 */
class FindRedundantEmptyStudents
{
    /** O máximo de fichas por pedido (listagem e união). */
    public const MAX_ITEMS = 200;

    /**
     * Tabelas especiais de StudentReferences que este critério já considera (o resto de
     * `StudentReferences::SPECIAL` é uma tabela nova e o teste falha até ser tratada aqui).
     *
     * @var list<string>
     */
    public const SPECIAL_HANDLED = ['student_identities', 'student_pedagogical_profiles', 'student_merges', 'student_distinctions'];

    /**
     * Cada tabela cuja existência de uma linha é «um dado associado», com a coluna do aluno.
     *
     * @return array<string, string>
     */
    public static function dataTables(): array
    {
        $tables = [];

        foreach (StudentReferences::MOVED as $table) {
            // As inscrições têm a sua condição própria (a).
            if ($table !== 'enrollments') {
                $tables[$table] = 'student_id';
            }
        }

        return $tables + [
            'student_pedagogical_profiles' => 'student_id',
            'student_merges' => 'kept_student_id',
        ];
    }

    /**
     * `excluded`: as fichas sem turma nem dados que NÃO entram, só contagens e por motivo —
     * `waiting_pairs` (duas ou mais gémeas com turma: primeiro unem-se os registos da mesma
     * pessoa que têm turma), `own_attributes` (fotografia, ou n.º de processo / data de
     * nascimento que a gémea não tem: revisão um a um), `marked` («São alunos diferentes») e
     * `no_twin` (nenhuma gémea com turma).
     *
     * `waiting`: os ids das fichas contadas em `waiting_pairs` (no máximo MAX_ITEMS), para a página
     * saber que essas fichas se resolvem no lote depois de unidas as que têm turma.
     *
     * @return array{items: list<array{absorbed: int, kept: int}>, truncated: bool, excluded: array{waiting_pairs: int, own_attributes: int, marked: int, no_twin: int}, waiting: list<int>} ids de alunos
     */
    public function find(int $organizationId): array
    {
        $identities = StudentIdentity::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)
            ->get(['id', 'student_id', 'organization_id', 'display_name', 'school_number', 'birth_date', 'photo_path']);

        $enrolled = $this->enrolled($organizationId);
        $withEnrollment = [];
        $withoutEnrollment = [];

        foreach ($identities as $identity) {
            $key = StudentLikeness::nameKey((string) $identity->display_name);

            if ($key === '') {
                continue;
            }

            if (isset($enrolled[$identity->student_id])) {
                $withEnrollment[$key][] = $identity;
            } else {
                $withoutEnrollment[$key][] = $identity;
            }
        }

        $allEmpty = [];

        foreach ($withoutEnrollment as $empties) {
            foreach ($empties as $empty) {
                $allEmpty[] = (int) $empty->student_id;
            }
        }

        // (b): quem tem dados fica fora da conta toda — não é «sem dados».
        $withData = $this->withData($allEmpty);
        $marked = $this->marked($allEmpty);
        $excluded = ['waiting_pairs' => 0, 'own_attributes' => 0, 'marked' => 0, 'no_twin' => 0];
        $items = [];
        $waiting = [];

        foreach ($withoutEnrollment as $key => $empties) {
            $twins = $withEnrollment[$key] ?? [];

            foreach ($empties as $empty) {
                if (isset($withData[$empty->student_id])) {
                    continue;
                }

                if (isset($marked[$empty->student_id])) {
                    $excluded['marked']++;
                } elseif ($empty->photo_path !== null && $empty->photo_path !== '') {
                    $excluded['own_attributes']++;
                } elseif (count($twins) === 0) {
                    $excluded['no_twin']++;
                } elseif (count($twins) > 1) {
                    $excluded['waiting_pairs']++;
                    $waiting[] = (int) $empty->student_id;
                } elseif (! $this->identityAllows($empty, $twins[0])) {
                    $excluded['own_attributes']++;
                } else {
                    $items[] = ['absorbed' => (int) $empty->student_id, 'kept' => (int) $twins[0]->student_id];
                }
            }
        }

        usort($items, fn (array $x, array $y): int => $x['absorbed'] <=> $y['absorbed']);
        $truncated = count($items) > self::MAX_ITEMS;

        sort($waiting);

        return ['items' => array_slice($items, 0, self::MAX_ITEMS), 'truncated' => $truncated, 'excluded' => $excluded, 'waiting' => array_slice($waiting, 0, self::MAX_ITEMS)];
    }

    /**
     * A MESMA VERIFICAÇÃO, para uma ficha e a gémea que se espera, sobre os registos que o chamador
     * já bloqueou. Devolve false se qualquer condição deixou de se cumprir.
     */
    public function stillEligible(int $organizationId, Student $absorbed, Student $kept): bool
    {
        if ((int) $absorbed->organization_id !== $organizationId || (int) $kept->organization_id !== $organizationId
            || $absorbed->getKey() === $kept->getKey()) {
            return false;
        }

        $identities = StudentIdentity::query()->withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)
            ->whereIn('student_id', [$absorbed->getKey(), $kept->getKey()])
            ->get()->keyBy('student_id');
        $mine = $identities->get($absorbed->getKey());
        $twin = $identities->get($kept->getKey());

        if ($mine === null || $twin === null || ! $this->identityAllows($mine, $twin)) {
            return false;
        }

        $ids = [(int) $absorbed->getKey()];

        return ! isset($this->enrolled($organizationId, $ids)[$absorbed->getKey()])
            && isset($this->enrolled($organizationId, [(int) $kept->getKey()])[$kept->getKey()])
            && $this->withData($ids) === []
            && $this->marked($ids) === [];
    }

    /**
     * Cada ficha com o que o ecrã mostra: a que sai e a que fica (nome, código, turmas).
     *
     * @param  list<array{absorbed: int, kept: int}>  $items
     * @return list<array{absorbed: array<string, mixed>, kept: array<string, mixed>}>
     */
    public function present(int $organizationId, array $items): array
    {
        $ids = collect($items)->flatMap(fn (array $item): array => [$item['absorbed'], $item['kept']])->unique()->values()->all();
        $cards = app(FindPossibleDuplicateStudents::class)->cards($organizationId, $ids);

        return array_values(collect($items)
            ->filter(fn (array $item): bool => isset($cards[$item['absorbed']], $cards[$item['kept']]))
            ->map(fn (array $item): array => ['absorbed' => $cards[$item['absorbed']], 'kept' => $cards[$item['kept']]])
            ->all());
    }

    /**
     * Os ulids de alunos da organização (nunca de outra), pela ordem dos ids.
     *
     * @param  list<int>  $ids
     * @return list<string>
     */
    public function ulids(int $organizationId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(Student::query()->withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)->whereIn('id', $ids)
            ->orderBy('id')->pluck('ulid')->all());
    }

    /** (c): o que a ficha tem, a gémea tem igual — e nunca uma fotografia. */
    protected function identityAllows(StudentIdentity $empty, StudentIdentity $twin): bool
    {
        if ($empty->photo_path !== null && $empty->photo_path !== '') {
            return false;
        }

        $number = $empty->processNumber();

        if ($number !== null && $number !== $twin->processNumber()) {
            return false;
        }

        $born = $empty->birth_date?->toDateString();

        return $born === null || $born === $twin->birth_date?->toDateString();
    }

    /**
     * @param  list<int>|null  $only
     * @return array<int, true> os alunos com alguma inscrição, de qualquer estado
     */
    protected function enrolled(int $organizationId, ?array $only = null): array
    {
        $query = DB::table('enrollments')->where('organization_id', $organizationId)->distinct();

        if ($only !== null) {
            $query->whereIn('student_id', $only);
        }

        return array_fill_keys(array_map(intval(...), $query->pluck('student_id')->all()), true);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, true> os alunos com algum dado em alguma tabela do inventário
     */
    protected function withData(array $ids): array
    {
        $found = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (self::dataTables() as $table => $column) {
                foreach (DB::table($table)->whereIn($column, $chunk)->distinct()->pluck($column) as $id) {
                    $found[(int) $id] = true;
                }
            }
        }

        return $found;
    }

    /**
     * (e): qualquer marca «São alunos diferentes» tira a ficha — com a gémea ou com outra pessoa.
     *
     * @param  list<int>  $ids
     * @return array<int, true>
     */
    protected function marked(array $ids): array
    {
        $found = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table('student_distinctions')->whereIn('student_low_id', $chunk)->orWhereIn('student_high_id', $chunk)->get(['student_low_id', 'student_high_id']) as $row) {
                $found[(int) $row->student_low_id] = true;
                $found[(int) $row->student_high_id] = true;
            }
        }

        return $found;
    }
}
