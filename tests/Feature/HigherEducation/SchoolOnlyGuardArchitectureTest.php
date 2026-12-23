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
     * @var array<string, string>
     */
    private const KEY_LOOKUP_EXCEPTIONS = [
        'Actions/DataExports/GenerateDataExport.php' => 'exporta os dados do próprio utilizador (também os do superior, que lhe pertencem).',
        'Actions/Lessons/ReconcileLessonsWithCalendarExceptions.php' => 'o âmbito já vem de aulas e turmas escolares selecionadas pelo calendário da escola.',
        'Actions/Organizations/LeaveOrganization.php' => 'sai da organização inteira: tem de ver todas as turmas, de qualquer regime.',
        'Actions/Organizations/RemoveOrganizationMember.php' => 'idem: remover um membro afeta as turmas de todos os regimes.',
        'Services/Lessons/ShiftLessonPlanning.php' => 'a turma deriva de uma aula já fechada (registo existente, não de um id do pedido).',
    ];

    /**
     * @var array<string, string>
     */
    private const TAUGHT_BY_EXCEPTIONS = [
        'Models/SchoolClass.php' => 'a definição do scope `taughtBy`.',
        'Services/Accompaniment/StudentWeekSchedule.php' => 'os ids vêm de inscrições já separadas por regime (as UC vão para `hidden` por desenho, A3); só marca quais as turmas lecionadas.',
        'Services/HigherEducation/StudentList/StudentListImport.php' => 'procura de propósito as UC do docente: os anos vêm de `forHigherEducation()` da mesma instituição (#385, E3).',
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
        $offenders = [];

        foreach ($this->appFiles() as $path => $code) {
            if (isset(self::TAUGHT_BY_EXCEPTIONS[$path]) || str_starts_with($path, 'Http/Controllers/HigherEducation')) {
                continue;
            }

            preg_match_all('/->taughtBy\(/', $code, $matches, PREG_OFFSET_CAPTURE);

            foreach ($matches[0] as [, $offset]) {
                $start = max((int) strrpos(substr($code, 0, $offset), ';'), (int) strrpos(substr($code, 0, $offset), '{'), (int) strrpos(substr($code, 0, $offset), '}'));
                $end = strpos($code, ';', $offset);
                $statement = substr($code, $start, ($end === false ? strlen($code) : $end) - $start);

                if (! str_contains($statement, 'inSchool(')) {
                    $offenders[] = $path.' @'.substr_count(substr($code, 0, $offset), "\n") + 1;
                }
            }
        }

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
        $patterns = [
            "SchoolClass::(?:query\\(\\)->)?(?:where\\(\\s*'(?:ulid|id)'|find\\(|findOrFail\\()",
            '->writtenBy\\(',
            "SchoolClass::query\\(\\)(?:(?!;).)*whereHas\\(\\s*'teachers'",
        ];
        $offenders = [];

        foreach ($this->appFiles() as $path => $rawCode) {
            $code = $this->withoutComments($rawCode);

            if (isset(self::KEY_LOOKUP_EXCEPTIONS[$path]) || str_starts_with($path, 'Http/Controllers/HigherEducation') || str_starts_with($path, 'Services/HigherEducation') || str_starts_with($path, 'Actions/HigherEducation')) {
                continue;
            }

            foreach ($patterns as $pattern) {
                preg_match_all('/'.$pattern.'/s', $code, $matches, PREG_OFFSET_CAPTURE);

                foreach ($matches[0] as [, $offset]) {
                    $before = substr($code, 0, $offset);
                    $start = max((int) strrpos($before, ';'), (int) strrpos($before, '{'), (int) strrpos($before, '}'));
                    $end = strpos($code, ';', $offset);
                    $statement = substr($code, $start, ($end === false ? strlen($code) : $end) - $start);

                    if (! str_contains($statement, 'inSchool(')) {
                        $offenders[$path.' @'.(substr_count($before, "\n") + 1)] = true;
                    }
                }
            }
        }

        return array_keys($offenders);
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

        foreach ([...array_keys(self::GENERIC_RULE_EXCEPTIONS), ...array_keys(self::TAUGHT_BY_EXCEPTIONS)] as $path) {
            $this->assertArrayHasKey($path, $files, "A exceção {$path} já não existe: retire-a.");
        }
    }
}
