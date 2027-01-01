<?php

namespace Tests\Feature\HigherEducation;

use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Garantia estrutural da separação entre regimes: uma operação exclusivamente escolar só recebe
 * turmas e inscrições do básico/secundário.
 *
 * Falha se, fora das exceções justificadas abaixo, aparecer:
 *  1. `new BelongsToCurrentOrganization(SchoolClass::class|Enrollment::class …)` — usa-se
 *     `BelongsToCurrentOrganizationSchoolClass` / `…SchoolEnrollment` (que aplicam `inSchool()`);
 *  2. `->taughtBy(` numa cadeia sem `inSchool()` — a lista de turmas de um docente é a da escola.
 */
class SchoolOnlyGuardArchitectureTest extends TestCase
{
    /**
     * Ficheiros (relativos a app/) com uso genérico JUSTIFICADO. Cada entrada traz o motivo.
     *
     * @var array<string, string>
     */
    private const GENERIC_RULE_EXCEPTIONS = [
        'Rules/BelongsToCurrentOrganization.php' => 'a regra genérica em si.',
    ];

    /**
     * Exceções presas à instrução, não ao ficheiro: caminho → [excerto obrigatório da instrução → motivo].
     * Uma instrução nova, no mesmo ficheiro, sem o excerto, continua a ser apanhada. Os excertos
     * comparam-se sem espaços nem quebras de linha.
     *
     * @var array<string, array<string, string>>
     */
    private const KEY_LOOKUP_EXCEPTIONS = [
        'Actions/DataExports/GenerateDataExport.php' => [
            "\$classes = SchoolClass::query()->whereHas('teachers', fn (\$query) => \$query->whereKey(\$user->getKey()))" => 'exporta os dados do próprio utilizador (também os do superior, que lhe pertencem).',
        ],
        'Actions/Privacy/RunStudentErasure.php' => [
            "\$class = SchoolClass::query()->where('ulid', \$unitUlid)->first()" => 'apagamento assistido do superior: procura a UC e recusa logo a que não for do superior.',
        ],
        'Actions/Lessons/ReconcileLessonsWithCalendarExceptions.php' => [
            '$query->writtenBy($scope->teacher)' => 'o âmbito já vem de aulas e turmas escolares selecionadas pelo calendário da escola.',
        ],
        'Actions/Organizations/LeaveOrganization.php' => [
            "SchoolClass::query()->whereHas('teachers', fn (\$query) => \$query->whereKey(\$user->getKey()))->get()->each(fn (SchoolClass \$class) => \$class->teachers()->detach(\$user))" => 'sai da organização inteira: tem de ver todas as turmas, de qualquer regime.',
        ],
        'Actions/Organizations/RemoveOrganizationMember.php' => [
            "SchoolClass::query()->whereHas('teachers', fn (\$query) => \$query->whereKey(\$target->getKey()))->get()->each(fn (SchoolClass \$class) => \$class->teachers()->detach(\$target))" => 'idem: remover um membro afeta as turmas de todos os regimes.',
        ],
        'Services/HigherEducation/StudentList/StudentListImport.php' => [
            '$classIds = $this->institutionUnits($class)->writtenBy($teacher)' => 'só as UC do superior em que o docente escreve: `institutionUnits()` só traz anos `forHigherEducation()` da mesma instituição.',
        ],
        'Services/Lessons/ShiftLessonPlanning.php' => [
            '$class = SchoolClass::query()->findOrFail($closed->class_id)' => 'a turma deriva de uma aula já fechada (registo existente, não de um id do pedido).',
        ],
    ];

    /**
     * Idem, para `->taughtBy(`.
     *
     * @var array<string, array<string, string>>
     */
    private const TAUGHT_BY_EXCEPTIONS = [
        'Models/SchoolClass.php' => [
            'function scopeTaughtBy(' => 'a definição do scope `taughtBy`.',
        ],
        'Services/Accompaniment/StudentWeekSchedule.php' => [
            "\$taught = \$classIds === [] ? [] : SchoolClass::query()->taughtBy(\$viewer)->whereIn('id', \$classIds)" => 'os ids vêm de inscrições já separadas por regime (as UC vão para `hidden` por desenho, A3); só marca quais as turmas lecionadas.',
        ],
        'Services/Import/Backup/SubjectAmbiguity.php' => [
            '->when(! $seesAllClasses, fn ($query) => $query->taughtBy($actor))' => 'só as designações das turmas de UMA disciplina, para o professor a reconhecer na pré-visualização do restauro; uma disciplina do superior mostra as suas unidades, e nenhuma turma é escrita nem associada (só se leem as designações).',
        ],
        'Services/HigherEducation/StudentList/StudentListImport.php' => [
            '$observed = $this->studentsOf($this->institutionUnits($class)->taughtBy($teacher)' => 'procura de propósito as UC do superior que o docente observa: `institutionUnits()` só traz anos `forHigherEducation()` da mesma instituição; serve para nunca associar nem nomear essas fichas.',
        ],
    ];

    private const TAUGHT_BY_PATTERNS = ['->taughtBy\\('];

    private const KEY_LOOKUP_PATTERNS = [
        "SchoolClass::(?:query\\(\\)->)?(?:where\\(\\s*'(?:ulid|id)'|find\\(|findOrFail\\()",
        '->writtenBy\\(',
        "SchoolClass::query\\(\\)(?:(?!;).)*whereHas\\(\\s*'teachers'",
    ];

    /** @return array<string, string> caminho relativo → conteúdo */
    private function appFiles(): array
    {
        $root = dirname(__DIR__, 3).'/app';
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = (string) file_get_contents($file->getPathname());
            }
        }

        return $files;
    }

    #[Test]
    public function school_operations_never_use_the_generic_organization_rule_for_classes_or_enrolments(): void
    {
        $offenders = [];

        foreach ($this->appFiles() as $path => $code) {
            if (isset(self::GENERIC_RULE_EXCEPTIONS[$path]) || str_starts_with($path, 'Http/Controllers/HigherEducation') || str_starts_with($path, 'Http/Requests/HigherEducation')) {
                continue;
            }

            if (preg_match('/BelongsToCurrentOrganization\(\s*(\\\\App\\\\Models\\\\)?(SchoolClass|Enrollment)::class/', $code) === 1) {
                $offenders[] = $path;
            }
        }

        $this->assertSame([], $offenders, 'Use BelongsToCurrentOrganizationSchoolClass / …SchoolEnrollment nas operações da escola.');
    }

    #[Test]
    public function the_classes_a_teacher_teaches_are_always_the_school_ones(): void
    {
        $offenders = $this->unguardedStatements($this->appFiles(), self::TAUGHT_BY_PATTERNS, self::TAUGHT_BY_EXCEPTIONS, ['Http/Controllers/HigherEducation'], false);

        $this->assertSame([], $offenders, 'Acrescente ->inSchool() à cadeia de taughtBy().');
    }

    /**
     * Instruções (do `;` anterior ao `;` seguinte) que apanham turmas por chave, por docente ou pela
     * pivot sem `inSchool(`: o tipo de falha do R1 (`findSchoolClass`), do R2 (`where('ulid' …)`) e das
     * listas do docente. Padrões simples sobre o texto, com exceções justificadas (`KEY_LOOKUP_EXCEPTIONS`).
     *
     * @return list<string>
     */
    private function unguardedClassLookups(): array
    {
        return $this->unguardedStatements(
            $this->appFiles(),
            self::KEY_LOOKUP_PATTERNS,
            self::KEY_LOOKUP_EXCEPTIONS,
            ['Http/Controllers/HigherEducation', 'Services/HigherEducation', 'Actions/HigherEducation'],
            true,
        );
    }

    /**
     * O verificador, puro (ficheiros entram como texto): cada instrução que casa um dos padrões e não
     * tem `inSchool(` é um infrator, salvo se o ficheiro tiver uma exceção cujo excerto esteja nessa
     * mesma instrução.
     *
     * @param  array<string, string>  $files  caminho relativo → conteúdo
     * @param  list<string>  $patterns
     * @param  array<string, array<string, string>>  $exceptions
     * @param  list<string>  $skippedPrefixes
     * @return list<string>
     */
    private function unguardedStatements(array $files, array $patterns, array $exceptions, array $skippedPrefixes, bool $stripComments): array
    {
        $offenders = [];

        foreach ($files as $path => $rawCode) {
            foreach ($skippedPrefixes as $prefix) {
                if (str_starts_with($path, $prefix)) {
                    continue 2;
                }
            }

            $code = $stripComments ? $this->withoutComments($rawCode) : $rawCode;
            $allowed = array_map(fn (string $excerpt): string => $this->compact($excerpt), array_keys($exceptions[$path] ?? []));

            foreach ($patterns as $pattern) {
                preg_match_all('/'.$pattern.'/s', $code, $matches, PREG_OFFSET_CAPTURE);

                foreach ($matches[0] as [, $offset]) {
                    $before = substr($code, 0, $offset);
                    $start = max((int) strrpos($before, ';'), (int) strrpos($before, '{'), (int) strrpos($before, '}'));
                    $end = strpos($code, ';', $offset);
                    $statement = substr($code, $start, ($end === false ? strlen($code) : $end) - $start);

                    if (str_contains($statement, 'inSchool(')) {
                        continue;
                    }

                    $compactStatement = $this->compact($statement);
                    foreach ($allowed as $excerpt) {
                        if (str_contains($compactStatement, $excerpt)) {
                            continue 2;
                        }
                    }

                    $offenders[$path.' @'.(substr_count($before, "\n") + 1)] = true;
                }
            }
        }

        return array_keys($offenders);
    }

    private function compact(string $code): string
    {
        return (string) preg_replace('/\s+/', '', $code);
    }

    private function withoutComments(string $code): string
    {
        $clean = '';

        foreach (token_get_all($code) as $token) {
            $clean .= is_array($token)
                ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat("\n", substr_count($token[1], "\n")) : $token[1])
                : $token;
        }

        return $clean;
    }

    #[Test]
    public function classes_looked_up_by_key_or_by_teacher_are_always_the_school_ones(): void
    {
        $this->assertSame([], $this->unguardedClassLookups(), 'Acrescente ->inSchool() à cadeia, ou justifique a exceção em KEY_LOOKUP_EXCEPTIONS.');
    }

    #[Test]
    public function every_exception_still_exists_so_the_list_cannot_rot(): void
    {
        $files = $this->appFiles();

        foreach (array_keys(self::GENERIC_RULE_EXCEPTIONS) as $path) {
            $this->assertArrayHasKey($path, $files, "A exceção {$path} já não existe: retire-a.");
        }

        foreach ([self::TAUGHT_BY_EXCEPTIONS, self::KEY_LOOKUP_EXCEPTIONS] as $exceptions) {
            foreach ($exceptions as $path => $excerpts) {
                $this->assertArrayHasKey($path, $files, "A exceção {$path} já não existe: retire-a.");

                foreach (array_keys($excerpts) as $excerpt) {
                    $this->assertStringContainsString($this->compact($excerpt), $this->compact($files[$path]), "A instrução isenta em {$path} já não existe: retire-a ou atualize o excerto.");
                }
            }
        }
    }

    #[Test]
    public function an_exception_covers_only_its_own_statement_not_a_new_one_in_the_same_file(): void
    {
        $importPath = 'Services/HigherEducation/StudentList/StudentListImport.php';
        $shiftPath = 'Services/Lessons/ShiftLessonPlanning.php';
        $files = $this->appFiles();
        $exempted = [$importPath => $files[$importPath], $shiftPath => $files[$shiftPath]];

        // O código real dos ficheiros isentos passa.
        $this->assertSame([], $this->unguardedStatements($exempted, self::TAUGHT_BY_PATTERNS, self::TAUGHT_BY_EXCEPTIONS, [], false));
        $this->assertSame([], $this->unguardedStatements($exempted, self::KEY_LOOKUP_PATTERNS, self::KEY_LOOKUP_EXCEPTIONS, [], true));

        // Uma segunda instrução no mesmo ficheiro isento, sem inSchool(), é apanhada.
        $withNewTaughtBy = [$importPath => $files[$importPath]."\n\$others = SchoolClass::query()->taughtBy(\$someone)->get();\n"];
        $this->assertCount(1, $this->unguardedStatements($withNewTaughtBy, self::TAUGHT_BY_PATTERNS, self::TAUGHT_BY_EXCEPTIONS, [], false));

        $withNewLookup = [$shiftPath => $files[$shiftPath]."\n\$other = SchoolClass::query()->findOrFail(\$request->integer('class'));\n"];
        $this->assertCount(1, $this->unguardedStatements($withNewLookup, self::KEY_LOOKUP_PATTERNS, self::KEY_LOOKUP_EXCEPTIONS, [], true));

        // E com inSchool() deixa de o ser.
        $guarded = [$shiftPath => $files[$shiftPath]."\n\$other = SchoolClass::query()->inSchool()->findOrFail(\$request->integer('class'));\n"];
        $this->assertSame([], $this->unguardedStatements($guarded, self::KEY_LOOKUP_PATTERNS, self::KEY_LOOKUP_EXCEPTIONS, [], true));
    }
}
