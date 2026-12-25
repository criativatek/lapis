<?php

namespace Tests\Feature\Assessment;

use App\Domain\Assessment\CalculationEngine;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\ItemDomainAllocation;
use App\Models\ResultState;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\ConfirmClassification;
use App\Services\Assessment\ProposeClassifications;
use App\Support\Assessment\ClassificationDecisionException;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * BONUS-3 = F1 (DEC-RESP-20261224-C): a regra do bónus v1.2 não recalcula o que está
 * decidido. O que está confirmado fica como está, com o snapshot que o congelou, e uma
 * proposta guardada cujo valor a regra muda fica «Desatualizada»: a confirmação recusa-a
 * até o professor a regenerar (ProposalFreshness, que compara valores).
 */
class BonusRuleHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function inDemoClass(callable $callback): void
    {
        $teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        app(CurrentOrganization::class)->runFor($teacher->personalOrganization(), function () use ($callback, $teacher): void {
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();
            $period = $class->academicYear->periods()->where('sequence', 1)->firstOrFail();
            $callback($class, $period, $teacher);
        });
    }

    private function carolina($period): Classification
    {
        return Classification::query()
            ->where('academic_period_id', $period->id)
            ->where('scope', ClassificationScope::Period)
            ->get()
            ->firstOrFail(fn (Classification $classification) => $classification->enrollment->student->identity->display_name === 'Carolina Nunes');
    }

    /**
     * Um item de bónus numa questão já corrigida da Carolina, no mesmo domínio, com os
     * pontos todos: na v1.2 só conta até à margem desse elemento nesse domínio.
     */
    private function awardBonus(Classification $carolina, string $points): void
    {
        $score = StudentItemScore::query()
            ->where('enrollment_id', $carolina->enrollment_id)
            ->where('result_state', ResultState::Assessed->value)
            ->firstOrFail();
        $question = InstrumentItem::findOrFail($score->instrument_item_id);
        $allocation = $question->domainAllocations()->firstOrFail();
        $instrument = Instrument::findOrFail($question->instrument_id);

        $bonus = InstrumentItem::create([
            'instrument_id' => $instrument->id,
            'instrument_group_id' => $question->instrument_group_id,
            'code' => 'BX',
            'label' => '',
            'sequence' => 99,
            'points_possible' => $points,
            'scoring_mode' => $question->scoring_mode,
            'is_bonus' => true,
        ]);
        ItemDomainAllocation::create([
            'instrument_item_id' => $bonus->id,
            'domain_id' => $allocation->domain_id,
            'allocation_percent' => '100',
        ]);
        StudentItemScore::create([
            'instrument_id' => $instrument->id,
            'instrument_item_id' => $bonus->id,
            'enrollment_id' => $carolina->enrollment_id,
            'result_state' => ResultState::Assessed->value,
            'points_earned' => $points,
        ]);
    }

    #[Test]
    public function o_que_esta_confirmado_nao_muda_com_um_bonus_lancado_depois(): void
    {
        $this->inDemoClass(function ($class, $period, $teacher): void {
            app(ProposeClassifications::class)->forPeriod($class, $period);
            $carolina = $this->carolina($period);
            app(ConfirmClassification::class)->confirm($carolina, $teacher);
            $carolina->refresh();
            $final = $carolina->final_value;
            $snapshot = $carolina->snapshot;
            $this->assertNotNull($snapshot);
            $this->assertSame(CalculationEngine::VERSION, $snapshot->engine_version);

            $this->awardBonus($carolina, '5');
            app(ProposeClassifications::class)->forPeriod($class, $period);

            $carolina->refresh();
            $this->assertSame(ClassificationStatus::Confirmed, $carolina->status);
            $this->assertSame($final, $carolina->final_value);
            $this->assertSame($snapshot->id, $carolina->calculation_snapshot_id);
            $this->assertSame($snapshot->payload_hash, $carolina->snapshot->payload_hash);
        });
    }

    #[Test]
    public function uma_proposta_guardada_com_outro_valor_fica_desatualizada_e_a_confirmacao_recusa_a(): void
    {
        $this->inDemoClass(function ($class, $period, $teacher): void {
            app(ProposeClassifications::class)->forPeriod($class, $period);
            $this->awardBonus($this->carolina($period), '5');
            app(ProposeClassifications::class)->forPeriod($class, $period);
            $carolina = $this->carolina($period);

            // O valor que a v1.1 teria guardado (com o bónus por inteiro) difere do da
            // v1.2: a proposta guardada assim é recusada como desatualizada.
            Classification::query()->whereKey($carolina->id)->update([
                'proposed_value' => bcadd((string) $carolina->proposed_value, '1', 3),
            ]);

            $this->expectException(ClassificationDecisionException::class);
            app(ConfirmClassification::class)->confirm($carolina->refresh(), $teacher);
        });
    }

    #[Test]
    public function regenerada_com_a_regra_nova_a_proposta_confirma_se(): void
    {
        $this->inDemoClass(function ($class, $period, $teacher): void {
            app(ProposeClassifications::class)->forPeriod($class, $period);
            $this->awardBonus($this->carolina($period), '5');
            app(ProposeClassifications::class)->forPeriod($class, $period);
            $carolina = $this->carolina($period);

            app(ConfirmClassification::class)->confirm($carolina, $teacher);

            $carolina->refresh();
            $this->assertSame(ClassificationStatus::Confirmed, $carolina->status);
            $this->assertSame('1.2', $carolina->snapshot->engine_version);
            $this->assertLessThanOrEqual(0, bccomp((string) $carolina->snapshot->result_normalized_value, '100', 6));
        });
    }
}
