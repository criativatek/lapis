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
    private const TAUGHT_BY_EXCEPTIONS = [
        'Models/SchoolClass.php' => 'a definição do scope `taughtBy`.',
        'Services/Accompaniment/StudentWeekSchedule.php' => 'os ids vêm de inscrições já separadas por regime (as UC vão para `hidden` por desenho, A3); só marca quais as turmas lecionadas.',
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

    #[Test]
    public function every_exception_still_exists_so_the_list_cannot_rot(): void
    {
        $files = $this->appFiles();

        foreach ([...array_keys(self::GENERIC_RULE_EXCEPTIONS), ...array_keys(self::TAUGHT_BY_EXCEPTIONS)] as $path) {
            $this->assertArrayHasKey($path, $files, "A exceção {$path} já não existe: retire-a.");
        }
    }
}
