<?php

namespace Tests\Feature\HigherEducation;

use App\Models\HigherEducationImprovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

/**
 * Aceitação das regras CONFIRMADAS pela docente para as duas unidades curriculares locais
 * (dados fictícios; não se generalizam a outras UC):
 *
 * - duas provas a 50 %, mínimo de 8 valores em cada prova;
 * - acréscimo de melhoria até 1,50, atribuído pelo docente, aplicável também a quem já está
 *   aprovado, somado ANTES do arredondamento final, com teto de 20, e que NÃO sana mínimos;
 * - um único arredondamento, no fim.
 *
 * Ordem funcional de referência: média ponderada com precisão → verificação dos mínimos →
 * acréscimo atribuído pelo docente → teto 20 → limiar de aprovação sobre o resultado com
 * melhoria → arredondamento final único.
 *
 * Cada caso percorre o caminho real: `PUT …/classificacoes` (Form Request + Action + BD) e a
 * leitura das props da página da unidade (motor + apresentação).
 *
 * Origem dos exemplos:
 * - [APRESENTADO] exemplo expressamente apresentado à docente e confirmado por ela;
 * - [CONJUGADO] resulta da aplicação conjugada das regras confirmadas (não foi apresentado).
 */
#[Group('superior-aceitacao')]
class LocalUnitsImprovementAcceptanceTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    /**
     * @return array<string, array{0: string, 1: string, 2: string|null, 3: string, 4: string, 5: string, 6: list<string>, 7: int|null}>
     *                                                                                                                                   pe1, pe2, melhoria, média, resultado com melhoria, estado, motivos, final
     */
    public static function confirmedCases(): array
    {
        return [
            // [APRESENTADO] 14 e 14 com +1,50 → 15,50 → 16 (melhoria aplicável a quem já está aprovado).
            '14 e 14, +1,50 → 15,50 → 16' => ['14.00', '14.00', '1.50', '14.00', '15.50', 'approved', [], 16],
            // [APRESENTADO] média 9 com ≥ 8 em cada prova chega à aprovação com a melhoria.
            '8 e 10, +0,50 → 9,50 → 10' => ['8.00', '10.00', '0.50', '9.00', '9.50', 'approved', [], 10],
            // [CONJUGADO] mínimos exatamente cumpridos e acréscimo máximo.
            '8 e 8, +1,50 → 9,50 → 10' => ['8.00', '8.00', '1.50', '8.00', '9.50', 'approved', [], 10],
            // [CONJUGADO] o acréscimo não chega ao limiar: fica abaixo (melhoria decidida, por isso vai a exame).
            '8 e 9, +0,50 → 9,00 → abaixo do limiar' => ['8.00', '9.00', '0.50', '8.50', '9.00', 'exam_required', ['global_minimum'], null],
            // [CONJUGADO] o acréscimo não sana mínimos: R = M, sem nota.
            '7 e 15, +1,50 → mínimo incumprido' => ['7.00', '15.00', '1.50', '11.00', '11.00', 'exam_required', ['component_minimum'], null],
            '7 e 15, sem acréscimo → mínimo incumprido' => ['7.00', '15.00', null, '11.00', '11.00', 'exam_required', ['component_minimum'], null],
            // [CONJUGADO] acréscimo antes do arredondamento único.
            '12 e 13, +1,00 → 13,50 → 14' => ['12.00', '13.00', '1.00', '12.50', '13.50', 'approved', [], 14],
            // [CONJUGADO] teto 20: acréscimo atribuído 1,50, aplicado 0,50.
            '19 e 20, +1,50 → teto 20' => ['19.00', '20.00', '1.50', '19.50', '20.00', 'approved', [], 20],
            // [APRESENTADO — «antes do arredondamento»] 9,49 + 0,01 = 9,50 ≥ limiar → 10; arredondar
            // primeiro a média (9) e depois somar daria reprovação.
            'média 9,49 + 0,01 → 9,50 → aprovado' => ['9.48', '9.50', '0.01', '9.49', '9.50', 'approved', [], 10],
            // [CONJUGADO] 9,49 sem acréscimo fica abaixo do limiar (nunca arredondado para 9,5 antes do fim).
            'média 9,49 sem acréscimo → abaixo do limiar' => ['9.48', '9.50', null, '9.49', '9.49', 'open_below_global', [], null],
        ];
    }

    /**
     * @param  list<string>  $reasons
     */
    #[Test]
    #[DataProvider('confirmedCases')]
    public function the_confirmed_local_rules_give_the_expected_result_end_to_end(string $first, string $second, ?string $improvement, string $average, string $adjusted, string $state, array $reasons, ?int $final): void
    {
        $this->higherUnit();

        $this->grade($first, $second, $improvement === null ? null : ['value' => $improvement, 'justification' => 'Justificação fictícia'])
            ->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertSame($average, $result['average'], 'média ponderada');
        $this->assertSame($adjusted, $result['adjusted'], 'resultado com melhoria (teto 20)');
        $this->assertSame($state, $result['periodic_state']);
        $this->assertSame($reasons, $result['reasons']);
        $this->assertSame($final, $result['periodic_final'], 'arredondamento final único');
        $this->assertSame($final, $result['simulated_final']);
        $this->assertSame($improvement, $result['improvement'], 'valor atribuído pelo docente, tal como guardado');
    }

    #[Test]
    public function the_cap_keeps_the_assigned_value_and_the_applied_value_is_only_derivable(): void
    {
        // [CONJUGADO] 19 e 20 com +1,50: atribuído 1,50; aplicado 20 − 19,50 = 0,50.
        $this->higherUnit();
        $this->grade('19.00', '20.00', ['value' => '1.50', 'justification' => 'Justificação fictícia'])->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertSame('1.50', $result['improvement'], 'atribuído (guardado intacto)');
        $this->assertSame('20.00', $result['adjusted']);
        $this->assertSame('0.50', bcsub($result['adjusted'], $result['average'], 2), 'aplicado = R − M');
        $this->assertArrayNotHasKey('improvement_applied', $result);

        $this->markTestIncomplete('DIVERGÊNCIA (apresentação, não de cálculo): o motor não devolve o acréscimo APLICADO '
            .'separado do ATRIBUÍDO. A página mostra «Melhoria 1,50» e «R 20,00»; o 0,50 efetivo só se deduz de R − M. '
            .'Proposta: StudentResult ganha `improvementApplied` (= adjusted − average quando a melhoria entra, null quando '
            .'não entra) e a página mostra «1,50 (aplicado 0,50 — teto 20)».');
    }

    #[Test]
    public function an_undecided_improvement_leaves_a_student_below_the_threshold_open(): void
    {
        // Por decidir: sem linha de melhoria. Abaixo do limiar fica «em aberto», não reprovado.
        $this->higherUnit();
        $this->grade('8.00', '10.00')->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertNull($result['improvement']);
        $this->assertSame('9.00', $result['adjusted']);
        $this->assertSame('open_below_global', $result['periodic_state']);
        $this->assertNull($result['periodic_final']);
    }

    #[Test]
    public function an_improvement_decided_as_zero_with_justification_closes_the_periodic_route(): void
    {
        $this->higherUnit();
        $this->grade('8.00', '10.00', ['value' => '0', 'justification' => 'Decidiu não atribuir (fictício)'])->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertSame('0.00', $result['improvement']);
        $this->assertSame('9.00', $result['adjusted']);
        $this->assertSame('exam_required', $result['periodic_state']);
        $this->assertSame(['global_minimum'], $result['reasons']);
    }

    #[Test]
    public function a_decision_without_value_or_without_justification_does_not_count_as_decided(): void
    {
        $this->higherUnit();

        // Valor sem justificação (incluindo 0): recusado, nada fica gravado.
        $this->grade('8.00', '10.00', ['value' => '0', 'justification' => null])->assertSessionHasErrors("improvements.{$this->heEnrollments[0]->ulid}");
        $this->grade('8.00', '10.00', ['value' => '0.50', 'justification' => '  '])->assertSessionHasErrors("improvements.{$this->heEnrollments[0]->ulid}");
        // Justificação sem valor: é «por decidir» (a linha não existe; a justificação não se guarda).
        $this->grade('8.00', '10.00', ['value' => null, 'justification' => 'Só texto, sem valor'])->assertSessionHasNoErrors();

        $this->assertSame(0, $this->inTenant($this->heOrganization, fn () => HigherEducationImprovement::query()->count()));
        $result = $this->resultFor();
        $this->assertNull($result['improvement']);
        $this->assertSame('open_below_global', $result['periodic_state']);
    }

    #[Test]
    public function an_improvement_above_the_maximum_is_refused(): void
    {
        $this->higherUnit();
        $this->grade('8.00', '8.00', ['value' => '1.51', 'justification' => 'Acima do máximo (fictício)'])->assertSessionHasErrors("improvements.{$this->heEnrollments[0]->ulid}");
        $this->assertSame(0, $this->inTenant($this->heOrganization, fn () => HigherEducationImprovement::query()->count()));
    }

    #[Test]
    public function an_improvement_on_a_failed_minimum_is_kept_but_not_applied_and_not_marked_not_applicable(): void
    {
        // [CONJUGADO] 7 e 15 com +1,50: a melhoria fica guardada (atribuída) mas não entra (R = M).
        $this->higherUnit();
        $this->grade('7.00', '15.00', ['value' => '1.50', 'justification' => 'Justificação fictícia'])->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertSame('1.50', $result['improvement']);
        $this->assertSame($result['average'], $result['adjusted']);
        $this->assertSame(['component_minimum'], $result['reasons']);
        $this->assertFalse($result['components'][0]['meets_minimum']);

        $this->markTestIncomplete('DIVERGÊNCIA (apresentação): não existe o estado «melhoria não aplicável». A coluna '
            .'«Melhoria» mostra 1,50 ao lado de R = M (11,00), sem dizer que não foi aplicada por falta de mínimo. '
            .'Proposta: StudentResult ganha `improvementState` ∈ {not_applicable, undecided, decided_zero, assigned} '
            .'(not_applicable quando há falta, prova em aberto ou mínimo incumprido) e a página mostra «não aplicável».');
    }
}
