<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\RecordScores;
use App\Support\Assessment\ScoreExceedsMaximumException;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Uma nota negativa só existe num item de desconto (bónus com cotação 0), que é hoje a única
 * penalização. Numa questão normal — ou num bónus com cotação — não tem leitura: o pedido da grelha
 * só dizia `numeric` e o serviço só recusava o que passava da cotação, por isso «-3» gravava-se e
 * baixava a classificação do aluno sem que ninguém o tivesse decidido.
 *
 * A barreira é o RecordScores, por onde passam a grelha, a importação de grelhas e a substituição
 * do restauro; o restauro simples tem a sua própria guarda (NegativeScoresRestoreTest).
 */
class NegativeScoresTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->organization = $this->user->personalOrganization();
    }

    protected function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    /**
     * @return array{instrument: Instrument, question: InstrumentItem, bonus: InstrumentItem, deduction: InstrumentItem, enrollment: Enrollment}
     */
    protected function scenario(): array
    {
        $organization = $this->organization;
        $year = AcademicYear::factory()->recycle($organization)->create();
        $period = AcademicPeriod::factory()->recycle($organization)->for($year)->create();
        $subject = Subject::factory()->recycle($organization)->create();
        $class = SchoolClass::factory()->recycle($organization)->create([
            'academic_year_id' => $year->id,
            'subject_id' => $subject->id,
        ]);
        $class->teachers()->attach($this->user, ['role' => 'owner']);

        $instrument = Instrument::factory()->recycle($organization)->create([
            'class_id' => $class->id,
            'academic_period_id' => $period->id,
            'status' => 'prepared',
        ]);
        $question = InstrumentItem::factory()->recycle($organization)->create([
            'instrument_id' => $instrument->id, 'code' => 'Q1', 'sequence' => 1, 'points_possible' => 10,
        ]);
        $bonus = InstrumentItem::factory()->recycle($organization)->create([
            'instrument_id' => $instrument->id, 'code' => 'B', 'sequence' => 2, 'points_possible' => 2, 'is_bonus' => true,
        ]);
        $deduction = InstrumentItem::factory()->recycle($organization)->create([
            'instrument_id' => $instrument->id, 'code' => 'D', 'sequence' => 3, 'points_possible' => 0, 'is_bonus' => true,
        ]);
        $student = Student::factory()->recycle($organization)->create();
        $enrollment = Enrollment::factory()->recycle($organization)->create([
            'class_id' => $class->id,
            'student_id' => $student->id,
        ]);

        return compact('instrument', 'question', 'bonus', 'deduction', 'enrollment');
    }

    /**
     * @return array{enrollment_id: int, instrument_item_id: int, result_state: string, lock_version: int, points_earned: float}
     */
    protected function cell(Enrollment $enrollment, InstrumentItem $item, float $points): array
    {
        return [
            'enrollment_id' => $enrollment->id,
            'instrument_item_id' => $item->id,
            'result_state' => 'assessed',
            'lock_version' => 0,
            'points_earned' => $points,
        ];
    }

    #[Test]
    public function the_service_refuses_a_negative_mark_on_an_ordinary_question(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'question' => $question, 'enrollment' => $enrollment] = $this->scenario();

            try {
                app(RecordScores::class)->save($instrument, [$this->cell($enrollment, $question, -3)], $this->user);
                $this->fail('Uma nota negativa numa questão normal foi aceite.');
            } catch (ScoreExceedsMaximumException $exception) {
                $this->assertSame('A nota -3 na questão Q1 é inferior a 0. Só uma questão de bónus com cotação 0 aceita valores negativos: corrija a nota para 0 ou mais.', $exception->getMessage());
            }

            $this->assertSame(0, StudentItemScore::count(), 'Nada foi escrito.');
        });
    }

    #[Test]
    public function the_service_refuses_a_negative_mark_on_a_bonus_that_has_points(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'bonus' => $bonus, 'enrollment' => $enrollment] = $this->scenario();

            $this->expectException(ScoreExceedsMaximumException::class);

            app(RecordScores::class)->save($instrument, [$this->cell($enrollment, $bonus, -1)], $this->user);
        });
    }

    #[Test]
    public function a_whole_batch_with_one_negative_mark_writes_nothing(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'question' => $question, 'bonus' => $bonus, 'enrollment' => $enrollment] = $this->scenario();

            try {
                app(RecordScores::class)->save($instrument, [
                    $this->cell($enrollment, $bonus, 1),
                    $this->cell($enrollment, $question, -0.5),
                ], $this->user);
                $this->fail('O lote foi aceite.');
            } catch (ScoreExceedsMaximumException) {
                // Esperado.
            }

            $this->assertSame(0, StudentItemScore::count());
        });
    }

    #[Test]
    public function the_existing_deduction_still_takes_a_negative_mark_and_zero_stays_a_mark(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'question' => $question, 'deduction' => $deduction, 'enrollment' => $enrollment] = $this->scenario();

            app(RecordScores::class)->save($instrument, [
                $this->cell($enrollment, $deduction, -2),
                $this->cell($enrollment, $question, 0),
            ], $this->user);

            $this->assertSame('-2.0000', StudentItemScore::where('instrument_item_id', $deduction->id)->firstOrFail()->points_earned);
            $this->assertSame('0.0000', StudentItemScore::where('instrument_item_id', $question->id)->firstOrFail()->points_earned);
        });
    }

    #[Test]
    public function the_grid_refuses_a_negative_mark_with_a_message_and_keeps_the_deduction(): void
    {
        ['instrument' => $instrument, 'question' => $question, 'deduction' => $deduction, 'enrollment' => $enrollment] = $this->inTenant(fn () => $this->scenario());

        $this->actingAs($this->user)
            ->from("/instruments/{$instrument->ulid}")
            ->post("/instruments/{$instrument->ulid}/scores", ['cells' => [$this->cell($enrollment, $question, -3)]])
            ->assertRedirect("/instruments/{$instrument->ulid}")
            ->assertSessionHasErrors(['cells' => 'A nota -3 na questão Q1 é inferior a 0. Só uma questão de bónus com cotação 0 aceita valores negativos: corrija a nota para 0 ou mais.']);

        $this->assertSame(0, $this->inTenant(fn () => StudentItemScore::count()));

        $this->actingAs($this->user)
            ->post("/instruments/{$instrument->ulid}/scores", ['cells' => [$this->cell($enrollment, $deduction, -2)]])
            ->assertSessionHasNoErrors();

        $this->assertSame('-2.0000', $this->inTenant(fn () => StudentItemScore::firstOrFail()->points_earned));
    }

    #[Test]
    public function the_grid_refuses_a_number_the_column_cannot_hold(): void
    {
        ['instrument' => $instrument, 'deduction' => $deduction, 'enrollment' => $enrollment] = $this->inTenant(fn () => $this->scenario());

        // DECIMAL(8,4): um desconto de um milhão não cabe na coluna. Recusado no pedido, em vez de
        // chegar à base de dados (que o recusaria com um erro, ou o truncaria em silêncio).
        $this->actingAs($this->user)
            ->post("/instruments/{$instrument->ulid}/scores", ['cells' => [$this->cell($enrollment, $deduction, -1000000)]])
            ->assertSessionHasErrors('cells.0.points_earned');

        $this->assertSame(0, $this->inTenant(fn () => StudentItemScore::count()));
    }
}
