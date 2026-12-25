<?php

namespace Tests\Unit\Reporting;

use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\HomeworkStatus;
use App\Services\Reporting\Source\ClassReportSource;
use App\Services\Reporting\Source\RecordsReportSource;
use App\Services\Reporting\Source\StudentReportSource;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * O DENOMINADOR DO TPC (Fase 1): o «não aplicável» não é uma verificação, e o «não realizado»
 * conta só o não realizado — o parcialmente realizado nunca passou a contar como tal. A frase
 * dos relatórios lê `checks`, `done` e `done_rate`: para os dados que já existiam, nada muda.
 */
class HomeworkDenominatorTest extends TestCase
{
    /**
     * @param  list<array{0: HomeworkStatus|null, 1: int|null}>  $rows  estado, inscrição
     * @return Collection<int, EvidenceRecord>
     */
    private function records(array $rows): Collection
    {
        return new Collection(array_map(function (array $row): EvidenceRecord {
            $record = new EvidenceRecord;
            $record->setRawAttributes([
                'kind' => $row[0] === null ? EvidenceKind::Lateness->value : EvidenceKind::Homework->value,
                'homework_status' => $row[0]?->value,
                'enrollment_id' => $row[1],
            ]);

            return $record;
        }, $rows));
    }

    /**
     * @param  Collection<int, EvidenceRecord>  $records
     * @return array<string, mixed>|null
     */
    private function facts(object $source, string $method, Collection $records): ?array
    {
        $reflection = new ReflectionMethod($source, $method);

        return $reflection->invoke($source, $records);
    }

    /**
     * @return array<string, object>
     */
    private function sources(): array
    {
        return [
            'class:homeworkFacts' => app(ClassReportSource::class),
            'student:homeworkFacts' => app(StudentReportSource::class),
            'records:homework' => app(RecordsReportSource::class),
        ];
    }

    #[Test]
    public function not_applicable_stays_out_of_the_checks_and_partial_is_never_not_done(): void
    {
        $records = $this->records([
            [HomeworkStatus::Done, 1],
            [HomeworkStatus::Done, 2],
            [HomeworkStatus::PartiallyDone, 1],
            [HomeworkStatus::NotDone, 2],
            [HomeworkStatus::NotApplicable, 3],
            [HomeworkStatus::NotApplicable, 3],
            [null, 1],
        ]);

        foreach ($this->sources() as $name => $source) {
            $facts = $this->facts($source, explode(':', $name)[1], $records);

            $this->assertNotNull($facts, $name);
            $this->assertSame(4, $facts['checks'], $name);
            $this->assertSame(2, $facts['done'], $name);
            $this->assertSame(1, $facts['not_done'], $name);
            $this->assertSame(1, $facts['partially_done'], $name);
            // O aluno só com «não aplicável» não foi verificado.
            $this->assertSame(2, $facts['students_involved'], $name);
            $this->assertSame('50', $facts['done_rate'], $name);
        }
    }

    #[Test]
    public function only_not_applicable_means_no_homework_paragraph(): void
    {
        $records = $this->records([[HomeworkStatus::NotApplicable, 1], [HomeworkStatus::NotApplicable, 2]]);

        foreach ($this->sources() as $name => $source) {
            $this->assertNull($this->facts($source, explode(':', $name)[1], $records), $name);
        }
    }

    #[Test]
    public function data_without_not_applicable_keeps_its_numbers(): void
    {
        $records = $this->records([[HomeworkStatus::Done, 1], [HomeworkStatus::Done, 2], [HomeworkStatus::NotDone, 3]]);

        foreach ($this->sources() as $name => $source) {
            $facts = $this->facts($source, explode(':', $name)[1], $records);

            $this->assertSame(3, $facts['checks'], $name);
            $this->assertSame(2, $facts['done'], $name);
            $this->assertSame(1, $facts['not_done'], $name);
            $this->assertSame('66.7', $facts['done_rate'], $name);
        }
    }
}
