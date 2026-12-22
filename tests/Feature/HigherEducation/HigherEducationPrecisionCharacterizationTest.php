<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\DataExports\HigherEducationBackupRows;
use App\Domain\HigherEducation\ComponentInput;
use App\Domain\HigherEducation\ExamAttemptInput;
use App\Domain\HigherEducation\HigherEducationCalculator;
use App\Domain\HigherEducation\RegimeInput;
use App\Domain\HigherEducation\ScoreInput;
use App\Domain\HigherEducation\StudentInput;
use App\Domain\HigherEducation\StudentResult;
use App\Services\Import\Backup\ValidateHigherEducationRows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

/**
 * CARACTERIZAÇÃO da precisão das classificações do Ensino Superior — fixa o comportamento
 * ATUAL, não o valida. Percurso completo com dados fictícios:
 *
 *   cliente (Unit.vue / lib/higherEducation.ts: aceita qualquer número de casas, troca «,» por
 *   «.», não arredonda) → SaveClassificationsRequest (`numeric|min:0`, sem limite de casas) →
 *   SaveHigherEducationClassifications (compara com a cotação / o máximo da melhoria com
 *   `bccomp(…, 2)`, que TRUNCA a 2 casas) → coluna DECIMAL(6,2) / DECIMAL(4,2) → leitura com o
 *   cast `decimal:2` (BigDecimal HALF_UP) → motor (bcmath, exato) → props da página →
 *   cópia de segurança (esquema 55: `^\d{1,4}(\.\d{1,2})?$`, valor ≤ cotação).
 *
 * Onde se perde a terceira casa:
 * - MySQL (strict): a própria coluna DECIMAL arredonda meio-para-cima com uma Note 1265, que o
 *   modo estrito NÃO transforma em erro. A BD guarda «9.50» para «9.495».
 * - SQLite: a coluna tem afinidade NUMERIC e guarda o REAL tal como veio (9.495); é o cast
 *   `decimal:2` na leitura que arredonda meio-para-cima para «9.50».
 * Em ambos, o motor recebe SEMPRE o valor já arredondado a 2 casas: a perda é anterior ao motor.
 *
 * Os testes correm iguais em SQLite e em MySQL; só a asserção do valor bruto na BD difere.
 */
#[Group('superior-caracterizacao')]
#[Group('superior-precisao')]
class HigherEducationPrecisionCharacterizationTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    /**
     * As duas provas recebem o MESMO valor digitado, com a mesma cotação — a média ponderada é a
     * própria nota normalizada, e o caso fica isolado.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: int|null, 6: string, 7: string}>
     *                                                                                                                        digitado, cotação, lido, média mostrada, estado, final, estado com o valor exato, categoria
     */
    public static function typedScores(): array
    {
        return [
            '47,49/100' => ['47.49', '100.00', '47.49', '9.498', 'open_below_global', null, 'open_below_global', 'sem perda; abaixo do limiar por 0,002'],
            '47,495/100' => ['47.495', '100.00', '47.50', '9.50', 'approved', 10, 'open_below_global', 'arredondamento silencioso HALF_UP antes do motor + conversão de escala: MUDA A APROVAÇÃO'],
            '47,50/100' => ['47.50', '100.00', '47.50', '9.50', 'approved', 10, 'approved', 'sem perda; conversão de escala exata'],
            '9,49/20' => ['9.49', '20.00', '9.49', '9.49', 'open_below_global', null, 'open_below_global', 'sem perda'],
            '9,494/20' => ['9.494', '20.00', '9.49', '9.49', 'open_below_global', null, 'open_below_global', 'arredondamento silencioso (para baixo), sem efeito no estado'],
            '9,495/20' => ['9.495', '20.00', '9.50', '9.50', 'approved', 10, 'open_below_global', 'arredondamento silencioso HALF_UP antes do motor: MUDA A APROVAÇÃO'],
            '9,496/20' => ['9.496', '20.00', '9.50', '9.50', 'approved', 10, 'open_below_global', 'arredondamento silencioso HALF_UP antes do motor: MUDA A APROVAÇÃO'],
            '9,499/20' => ['9.499', '20.00', '9.50', '9.50', 'approved', 10, 'open_below_global', 'arredondamento silencioso HALF_UP antes do motor: MUDA A APROVAÇÃO'],
            '9,50/20' => ['9.50', '20.00', '9.50', '9.50', 'approved', 10, 'approved', 'sem perda'],
            '12,5/20' => ['12.5', '20.00', '12.50', '12.50', 'approved', 13, 'approved', 'sem perda; arredondamento pela regra pedagógica (final único, meio para cima)'],
            '10/30 (dízima 6,666…)' => ['10', '30.00', '10.00', '6.666', 'exam_required', null, 'exam_required', 'dízima periódica: motor exato na comparação (10×20 < 8×30); apresentação TRUNCA a 3 casas'],
            '2/3 de 20 digitado 13,3333' => ['13.3333', '20.00', '13.33', '13.33', 'approved', 13, 'approved', 'arredondamento silencioso (para baixo), sem efeito no final'],
        ];
    }

    #[Test]
    #[DataProvider('typedScores')]
    public function a_typed_score_travels_from_the_form_to_the_teacher_and_the_backup(string $typed, string $maxScore, string $read, string $average, string $state, ?int $final, string $exactState, string $category): void
    {
        $this->higherUnit(maxScores: [$maxScore, $maxScore]);

        // Servidor: aceita (nenhum limite de casas decimais no Form Request nem na Action).
        $this->grade($typed, $typed)->assertSessionHasNoErrors();

        // BD: MySQL arredonda na coluna; SQLite guarda o valor como veio.
        $raw = (string) DB::table('higher_education_component_scores')->orderBy('id')->value('score');
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->assertSame($read, $raw, "MySQL DECIMAL(6,2) — {$category}");
        } else {
            $this->assertSame(0, bccomp($raw, $typed, 6), "SQLite guarda o valor digitado — {$category}");
        }

        // Leitura (cast decimal:2) e o que a docente vê.
        $result = $this->resultFor();
        $this->assertSame($read, $result['components'][0]['score'], $category);
        $this->assertSame($average, $result['average'], $category);
        $this->assertSame($state, $result['periodic_state'], $category);
        $this->assertSame($final, $result['periodic_final'], $category);

        // O motor com o valor EXATO digitado (o que diria sem perda anterior ao motor).
        $exact = $this->engine([$typed, $typed], [$maxScore, $maxScore]);
        $this->assertSame($exactState, $exact->periodicState, "valor exato — {$category}");

        // Cópia de segurança: leva o valor já arredondado a 2 casas; o restauro aceita-o.
        [$rows, $issues] = $this->backupRoundTrip();
        $this->assertSame($read, $rows['scores'][0]['score']);
        $this->assertSame([], $issues);
    }

    #[Test]
    public function a_repeating_decimal_on_a_thirty_point_scale_reaches_the_threshold_exactly(): void
    {
        // 14,24/30 e 14,26/30: cada normalização é dízima (9,4933… e 9,5066…), a média é 9,50 exatos.
        $this->higherUnit(maxScores: ['30.00', '30.00']);
        $this->grade('14.24', '14.26')->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertSame('9.493', $result['components'][0]['normalized'], 'apresentação truncada, nunca arredondada para cima');
        $this->assertSame('9.506', $result['components'][1]['normalized']);
        $this->assertSame('9.50', $result['average']);
        $this->assertSame('approved', $result['periodic_state']);
        $this->assertSame(10, $result['periodic_final']);
    }

    #[Test]
    public function a_score_just_below_the_component_minimum_is_rounded_up_to_it_and_the_minimum_is_met(): void
    {
        // 7,995 em 20 com mínimo 8: guardado/lido 8,00 → cumpre o mínimo → aprovado com 10.
        $this->higherUnit();
        $this->grade('7.995', '12.00')->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertSame('8.00', $result['components'][0]['score']);
        $this->assertTrue($result['components'][0]['meets_minimum']);
        $this->assertSame('approved', $result['periodic_state']);
        $this->assertSame(10, $result['periodic_final']);

        // Com o valor exato o mínimo falha (7,995 < 8): a perda anterior ao motor MUDA UM MÍNIMO.
        $exact = $this->engine(['7.995', '12.00']);
        $this->assertFalse($exact->components[0]['meets_minimum']);
        $this->assertSame('exam_required', $exact->periodicState);
    }

    #[Test]
    public function an_improvement_with_three_decimals_is_rounded_and_can_reach_the_threshold(): void
    {
        // 8 e 8 com +1,495: guardado 1,50 → 9,50 → aprovado. Exato: 9,495 → exame.
        $this->higherUnit();
        $this->grade('8.00', '8.00', ['value' => '1.495', 'justification' => 'Justificação fictícia'])->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertSame('1.50', $result['improvement']);
        $this->assertSame('9.50', $result['adjusted']);
        $this->assertSame('approved', $result['periodic_state']);

        $exact = $this->engine(['8.00', '8.00'], improvement: '1.495');
        $this->assertSame('9.495', $exact->adjusted);
        $this->assertSame('exam_required', $exact->periodicState);
    }

    #[Test]
    public function an_improvement_above_the_maximum_by_a_third_decimal_passes_and_is_stored_above_it(): void
    {
        // 1,505 > 1,50, mas bccomp(…, 2) trunca para 1,50 = máximo → aceite; a BD/cast guarda 1,51.
        $this->higherUnit();
        $this->grade('8.00', '8.00', ['value' => '1.505', 'justification' => 'Justificação fictícia'])->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertSame('1.51', $result['improvement'], 'acima do máximo do regime (1,50)');
        $this->assertSame('9.51', $result['adjusted']);
        $this->assertSame('approved', $result['periodic_state']);

        // E essa linha, produzida pela própria aplicação, é RECUSADA no restauro (valor > máximo).
        [$rows, $issues] = $this->backupRoundTrip();
        $this->assertSame('1.51', $rows['improvements'][0]['value']);
        $this->assertCount(1, $issues);
        $this->assertSame('higher_education_improvements', $issues[0]['domain']);
    }

    #[Test]
    public function a_score_above_the_maximum_by_a_third_decimal_passes_and_is_stored_above_it(): void
    {
        // 20,005 em 20: aceite (truncagem na comparação), guardado 20,01 > cotação.
        $this->higherUnit();
        $this->grade('20.005', '20.00')->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertSame('20.01', $result['components'][0]['score']);
        $this->assertSame('20.01', $result['components'][0]['normalized'], 'nota normalizada acima de 20');
        $this->assertSame(20, $result['periodic_final']);

        [, $issues] = $this->backupRoundTrip();
        $this->assertCount(1, $issues, 'o restauro recusa a classificação acima da cotação');
        $this->assertSame('higher_education_component_scores', $issues[0]['domain']);

        // 20,01 (duas casas) já é recusado na entrada.
        $this->grade('20.01', '20.00')->assertSessionHasErrors('scores');
    }

    #[Test]
    public function an_exam_score_with_three_decimals_is_rounded_up_to_the_exam_minimum(): void
    {
        // Exame 9,495 em 20 (mínimo 9,50): guardado 9,50 → cumpre → aprovado por exame com 10.
        $this->higherUnit();
        $this->grade('7.00', '11.00')->assertSessionHasNoErrors();
        $this->examAttempt('9.495')->assertSessionHasNoErrors();
        $result = $this->resultFor();

        $this->assertSame('9.50', $result['exam_attempts'][0]['score']);
        $this->assertTrue($result['exam_attempts'][0]['meets']);
        $this->assertSame('approved', $result['exam_state']);
        $this->assertSame(10, $result['simulated_final']);

        $exact = $this->engine(['7.00', '11.00'], exams: [new ExamAttemptInput('e', 'normal', '9.495', 'recorded')]);
        $this->assertFalse($exact->examAttempts[0]['meets']);
        $this->assertSame('not_approved', $exact->examState);
    }

    #[Test]
    public function a_regime_threshold_with_three_decimals_is_rounded_too(): void
    {
        // O limiar 9,495 (aceite por `numeric|between:0,20`) passa a 9,50.
        $this->higherUnit();
        $this->saveRegime(['global_minimum' => '9.495', 'components' => array_map(fn ($component, $index) => [
            'ulid' => $component->ulid, 'label' => 'PE'.($index + 1), 'weight' => '50.00', 'minimum_value' => '8.00',
            'minimum_base' => '20.00', 'max_score' => '20.00', 'allows_portfolio' => true,
        ], $this->heComponents, array_keys($this->heComponents))])->assertSessionHasNoErrors();

        $this->assertSame('9.50', $this->unitProps()['regime']['global_minimum']);
    }

    #[Test]
    public function the_backup_refuses_a_score_with_more_than_two_decimals(): void
    {
        $this->higherUnit();
        $this->grade('9.49', '9.49')->assertSessionHasNoErrors();

        [, $issues] = $this->backupRoundTrip(fn (array $rows): array => [...$rows, 'scores' => [['score' => '9.495'] + $rows['scores'][0], $rows['scores'][1]]]);

        $this->assertCount(1, $issues, 'rejeição explícita (linha posta de parte), sem arredondar');
        $this->assertSame('higher_education_component_scores', $issues[0]['domain']);
    }

    /**
     * Exporta as linhas reais da unidade (HigherEducationBackupRows) e passa-as pelo validador do
     * restauro (ValidateHigherEducationRows) — o mesmo par que corre em produção.
     *
     * @param  (callable(array<string, mixed>): array<string, mixed>)|null  $mutate
     * @return array{0: array<string, mixed>, 1: list<array{domain: string, ulid: string|null, reason: string}>}
     */
    private function backupRoundTrip(?callable $mutate = null): array
    {
        $rows = $this->inTenant($this->heOrganization, fn () => app(HigherEducationBackupRows::class)->for(collect([$this->heClass]), collect($this->heEnrollments)));
        $rows = $mutate === null ? $rows : $mutate($rows);
        $decoded = [
            'classes' => [['ulid' => $this->heClass->ulid]],
            'enrollments' => array_map(fn ($enrollment) => ['ulid' => $enrollment->ulid, 'class_ulid' => $this->heClass->ulid], $this->heEnrollments),
            'higher_education_regimes' => $rows['regimes'],
            'higher_education_components' => $rows['components'],
            'higher_education_component_scores' => $rows['scores'],
            'higher_education_improvements' => $rows['improvements'],
            'higher_education_exam_attempts' => $rows['attempts'],
        ];
        $issues = [];
        app(ValidateHigherEducationRows::class)->validate($decoded, $issues);

        return [$rows, $issues];
    }

    /**
     * O motor com os valores exatos, sem passar pela BD (o regime-modelo, com as cotações dadas).
     *
     * @param  list<string>  $scores
     * @param  list<string>  $maxScores
     * @param  list<ExamAttemptInput>  $exams
     */
    private function engine(array $scores, array $maxScores = ['20.00', '20.00'], ?string $improvement = null, array $exams = []): StudentResult
    {
        $regime = new RegimeInput('9.50', '9.50', '20.00', [
            new ComponentInput('pe1', 'PE1', '50.00', '8.00', '20.00', $maxScores[0]),
            new ComponentInput('pe2', 'PE2', '50.00', '8.00', '20.00', $maxScores[1]),
        ]);

        return (new HigherEducationCalculator)->calculate($regime, new StudentInput([
            'pe1' => new ScoreInput($scores[0], 'recorded'),
            'pe2' => new ScoreInput($scores[1], 'recorded'),
        ], $improvement, $exams));
    }
}
