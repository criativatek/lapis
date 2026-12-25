<?php

namespace Tests\Unit\HigherEducation\StudentList;

use App\Services\HigherEducation\StudentList\ClassificationResult;
use App\Services\HigherEducation\StudentList\ClassifiedRow;
use App\Services\HigherEducation\StudentList\EnrollmentAction;
use App\Services\HigherEducation\StudentList\RowCategory;
use App\Services\HigherEducation\StudentList\RowMatch;
use App\Services\HigherEducation\StudentList\StudentListImport;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/**
 * A impressão da pré-visualização inclui a linha a que a ficha pertence. Hoje esse valor decorre
 * dos outros campos da impressão, por isso só um teste direto a protege.
 */
class StudentListFingerprintTest extends TestCase
{
    #[Test]
    public function the_fingerprint_changes_with_the_line_that_holds_the_record(): void
    {
        $this->assertNotSame($this->fingerprint(2), $this->fingerprint(4));
        $this->assertSame($this->fingerprint(2), $this->fingerprint(2));
    }

    private function fingerprint(int $sameRecordAsLine): string
    {
        $row = new ClassifiedRow(
            3, 'Ana Fictícia', null, RowCategory::PossibleDuplicate, 'Motivo.', EnrollmentAction::None,
            [], new RowMatch('record', 'R1', 'Ana Fictícia', null), [], false, $sameRecordAsLine,
        );
        $import = (new ReflectionClass(StudentListImport::class))->newInstanceWithoutConstructor();

        return (string) (new ReflectionMethod($import, 'fingerprint'))->invoke($import, new ClassificationResult([$row], [], 0, 0));
    }
}
