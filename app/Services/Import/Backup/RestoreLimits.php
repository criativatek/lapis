<?php

namespace App\Services\Import\Backup;

use App\Models\ClassStatus;
use App\Models\EducationLevel;
use App\Models\EnrollmentStatus;
use App\Models\Organization;
use App\Support\Limits\LimitKey;
use App\Support\Limits\Limits;

/**
 * Os limites do plano (turmas e alunos ativos) também valem para o restauro.
 *
 * Um restauro cria turmas, alunos e inscrições diretamente, sem passar pelos serviços que
 * perguntam a `Limits` antes de criar. Enquanto só o Pro e o Institucional restauravam (sem
 * limite), isso não se via; no Base, um restauro não pode fazer o que a aplicação recusa a um
 * professor que cria as mesmas turmas à mão.
 *
 * DUAS PERGUNTAS, PELA MESMA REGRA:
 *
 *  - `blocking()` — na pré-visualização: uma estimativa POR BAIXO (turmas novas em preparação
 *    ou ativas e não arquivadas, alunos novos com uma inscrição nova ativa numa turma não arquivada, fora do Ensino Superior, que não
 *    conta para os limites). Nunca conta a mais, por isso nunca recusa um restauro que caberia.
 *  - `usage()` e `exceededAfter()` — na confirmação, dentro da transação e com a organização trancada:
 *    o uso real antes e depois de gravar, lido por `Limits::usageFor()`. Se o restauro o fez
 *    crescer para lá do limite, tudo o que gravou é desfeito. Um restauro que não acrescenta nada (uma
 *    conta que já estava acima do limite depois de mudar de plano, por exemplo) não é recusado.
 */
class RestoreLimits
{
    public function __construct(private readonly Limits $limits) {}

    /**
     * @param  array<string, mixed>  $canonical
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @return list<string>
     */
    public function blocking(array $canonical, array $rows, Organization $destination): array
    {
        $higherYears = $this->higherYearKeys($canonical);
        $classesIn = collect(is_array($canonical['classes'] ?? null) ? $canonical['classes'] : [])->keyBy('ulid');
        $countingClasses = [];

        foreach ($rows['classes'] ?? [] as $row) {
            $class = $classesIn->get($row['ulid'] ?? null);

            // Uma turma arquivada na cópia volta arquivada e não conta para o limite.
            if (($row['classification'] ?? null) !== 'new' || ! is_array($class) || filled($class['archived_at'] ?? null) || $this->inHigherYear($class, $higherYears)) {
                continue;
            }

            if (in_array($class['status'] ?? null, [ClassStatus::Preparation->value, ClassStatus::Active->value], true)) {
                $countingClasses[(string) $row['ulid']] = true;
            }
        }

        $newStudents = collect($rows['students'] ?? [])->where('classification', 'new')->pluck('ulid')->flip();
        $enrollmentsIn = collect(is_array($canonical['enrollments'] ?? null) ? $canonical['enrollments'] : [])->keyBy('ulid');
        $countingStudents = [];

        foreach ($rows['enrollments'] ?? [] as $row) {
            $enrollment = $enrollmentsIn->get($row['ulid'] ?? null);

            if (($row['classification'] ?? null) !== 'new' || ! is_array($enrollment) || ($enrollment['status'] ?? null) !== EnrollmentStatus::Active->value) {
                continue;
            }

            $class = $classesIn->get($enrollment['class_ulid'] ?? null);

            // Alunos de turmas que voltam arquivadas, ou do superior, não contam para o limite.
            if (is_array($class) && (filled($class['archived_at'] ?? null) || $this->inHigherYear($class, $higherYears))) {
                continue;
            }

            if ($newStudents->has($enrollment['student_ulid'] ?? null)) {
                $countingStudents[(string) $enrollment['student_ulid']] = true;
            }
        }

        $reasons = array_values(array_filter([
            $this->exceeds($destination, LimitKey::ActiveClasses, count($countingClasses)),
            $this->exceeds($destination, LimitKey::ActiveStudents, count($countingStudents)),
        ]));

        if ($reasons !== []) {
            // Quantas turmas a cópia tem em uso: as arquivadas não contam para o limite.
            $active = $classesIn->filter(fn (mixed $class): bool => is_array($class) && blank($class['archived_at'] ?? null)
                && in_array($class['status'] ?? null, [ClassStatus::Preparation->value, ClassStatus::Active->value], true)
                && ! $this->inHigherYear($class, $higherYears))->count();
            $reasons[0] .= ' '.__('A cópia tem :active turma(s) ativa(s).', ['active' => (string) $active]);

            // Só uma cópia antiga não diz que turmas estavam arquivadas.
            if (($canonical['classes_say_archived'] ?? false) !== true) {
                $reasons[0] .= ' '.__('Esta cópia é anterior e não diz que turmas estavam arquivadas: pode restaurá-la num plano com mais lugares e, depois, arquivar as de anos anteriores, que deixam de contar para os limites.');
            }
        }

        return $reasons;
    }

    /**
     * @return array{active_classes: int, active_students: int}
     */
    public function usage(Organization $organization): array
    {
        return [
            LimitKey::ActiveClasses->value => $this->limits->usageFor($organization, LimitKey::ActiveClasses),
            LimitKey::ActiveStudents->value => $this->limits->usageFor($organization, LimitKey::ActiveStudents),
        ];
    }

    /**
     * @param  array{active_classes: int, active_students: int}  $before  `usage()` antes de gravar
     * @return list<string> vazio quando o restauro cabe
     */
    public function exceededAfter(Organization $organization, array $before): array
    {
        $reasons = [];

        foreach ([LimitKey::ActiveClasses, LimitKey::ActiveStudents] as $key) {
            $after = $this->limits->usageFor($organization, $key);
            $limit = $this->limits->limitFor($organization, $key);

            if ($after > $before[$key->value] && ! $limit->isUnlimited() && $after > $limit->value()) {
                $reasons[] = $this->message($key, $limit->value(), $before[$key->value], $after - $before[$key->value]);
            }
        }

        return $reasons;
    }

    private function exceeds(Organization $destination, LimitKey $key, int $adds): ?string
    {
        if ($adds === 0) {
            return null;
        }

        $limit = $this->limits->limitFor($destination, $key);
        $used = $this->limits->usageFor($destination, $key);

        if ($limit->accommodates($used, $adds)) {
            return null;
        }

        return $this->message($key, $limit->value(), $used, $adds);
    }

    /**
     * Only what really frees room: fewer ACTIVE classes or students (the same rule the plan's
     * limits apply everywhere — `Limits::limitReachedMessage()`), or another account.
     */
    private function message(LimitKey $key, int $limit, int $used, int $adds): string
    {
        // A copy bigger than the limit on its own: reducing the account would not make it fit.
        if ($adds > $limit) {
            return match ($key) {
                LimitKey::ActiveClasses => (string) __('Este restauro acrescenta :adds turmas ativas e o limite do plano é :limit: mesmo numa conta sem turmas não caberia. Restaure a cópia numa conta com outro plano.', ['adds' => (string) $adds, 'limit' => (string) $limit]),
                LimitKey::ActiveStudents => (string) __('Este restauro acrescenta :adds alunos ativos e o limite do plano é :limit: mesmo numa conta sem alunos não caberia. Restaure a cópia numa conta com outro plano.', ['adds' => (string) $adds, 'limit' => (string) $limit]),
            };
        }

        return match ($key) {
            LimitKey::ActiveClasses => (string) __('A conta tem :used turma(s) ativa(s), o limite do plano é :limit e este restauro acrescenta :adds. Para restaurar, arquive primeiro uma turma, ou restaure a cópia numa conta com outro plano.', ['used' => (string) $used, 'adds' => (string) $adds, 'limit' => (string) $limit]),
            LimitKey::ActiveStudents => (string) __('A conta tem :used aluno(s) ativo(s), o limite do plano é :limit e este restauro acrescenta :adds. Para restaurar, arquive primeiro uma turma que já não leciona, ou restaure a cópia numa conta com outro plano.', ['used' => (string) $used, 'adds' => (string) $adds, 'limit' => (string) $limit]),
        };
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return array<string, true> ulids e rótulos dos anos do Ensino Superior no ficheiro
     */
    private function higherYearKeys(array $canonical): array
    {
        $keys = [];

        foreach (is_array($canonical['academic_years'] ?? null) ? $canonical['academic_years'] : [] as $year) {
            if (is_array($year) && ($year['education_level'] ?? null) === EducationLevel::Higher->value) {
                foreach (['ulid', 'label'] as $field) {
                    if (is_string($year[$field] ?? null)) {
                        $keys[$year[$field]] = true;
                    }
                }
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $class
     * @param  array<string, true>  $higherYears
     */
    private function inHigherYear(array $class, array $higherYears): bool
    {
        // Pelo ulid do ano, quando a turma o traz; o rótulo só nas cópias que não o têm (um rótulo
        // pode repetir-se entre um ano escolar e um do superior — então não se conta, e a
        // confirmação mede o uso real).
        $ulid = $class['academic_year_ulid'] ?? null;

        return is_string($ulid) && $ulid !== ''
            ? isset($higherYears[$ulid])
            : isset($higherYears[(string) ($class['academic_year'] ?? '')]);
    }
}
