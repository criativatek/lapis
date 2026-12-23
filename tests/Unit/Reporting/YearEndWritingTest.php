<?php

namespace Tests\Unit\Reporting;

use App\Services\Reporting\Sections\YearEnd\YearEndWriting as Writing;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * As ausências dizem-se cada uma pelo seu nome, e a escala manda na forma da classificação.
 * Arrays sintéticos: aqui só se escreve, nada se calcula nem se lê de uma base.
 */
class YearEndWritingTest extends TestCase
{
    // ------------------------------------------------------------------ pesos

    #[Test]
    public function weights_that_were_not_declared_are_not_defined_and_never_inferred(): void
    {
        $this->assertSame('Não definido', Writing::weight('50.0', declared: false));
        $this->assertSame('Não definido', Writing::weight(null, declared: true));
        $this->assertSame('Não definido', Writing::weight('', declared: true));
        // Nem um zero guardado vale como peso quando os pesos não foram declarados.
        $this->assertSame('Não definido', Writing::weight('0.0', declared: false));
    }

    #[Test]
    public function an_explicit_zero_weight_is_zero_percent_and_not_undefined(): void
    {
        $this->assertSame('0%', Writing::weight('0.0', declared: true));
        $this->assertSame('0%', Writing::weight('0', declared: true));
        $this->assertSame('40%', Writing::weight('40.0', declared: true));
        $this->assertSame('33,3%', Writing::weight('33.33', declared: true));
    }

    #[Test]
    public function a_unit_that_did_not_count_for_the_student_is_not_applicable(): void
    {
        $this->assertSame('Não aplicável', Writing::weight('40.0', declared: true, counted: false));
        // Mas sem peso declarado continua a ser «Não definido»: nada se infere.
        $this->assertSame('Não definido', Writing::weight(null, declared: true, counted: false));
    }

    #[Test]
    public function a_unit_without_a_result_is_never_zero(): void
    {
        $this->assertSame('Sem resultado', Writing::percentage(null));
        $this->assertSame('Sem resultado', Writing::percentage([]));
        $this->assertSame('0%', Writing::percentage('0.0'), 'Um zero guardado é um zero.');
        $this->assertSame('66,4%', Writing::percentage('66.4'));
    }

    // ------------------------------------------------------------------ escalas

    #[Test]
    public function a_level_scale_reads_the_level(): void
    {
        $reading = ['proposal' => '4', 'level' => ['code' => '4', 'label' => 'Bom']];

        $this->assertSame('Bom', Writing::proposal($reading, 'level'));
        $this->assertSame('Bom', Writing::decision(['decision' => ['status' => 'confirmed', 'level' => ['code' => '4', 'label' => 'Bom'], 'value' => '4']], 'level'));
    }

    #[Test]
    public function a_numeric_scale_reads_the_number_and_never_a_qualitative_mention(): void
    {
        // Mesmo que um nível venha guardado, numa escala numérica diz-se o número.
        $reading = ['proposal' => '17.5', 'level' => ['code' => 'MB', 'label' => 'Muito bom']];
        $decision = ['decision' => ['status' => 'confirmed', 'level' => ['code' => 'MB', 'label' => 'Muito bom'], 'value' => '18']];

        $this->assertSame('17,5', Writing::proposal($reading, 'numeric'));
        $this->assertSame('18', Writing::decision($decision, 'numeric'));
        $this->assertStringNotContainsString('Muito bom', Writing::proposal($reading, 'numeric').Writing::decision($decision, 'numeric'));
    }

    #[Test]
    public function a_percentage_scale_reads_the_percentage(): void
    {
        $this->assertSame('72,5%', Writing::proposal(['proposal' => '72.5'], 'percentage'));
        $this->assertSame('80%', Writing::decision(['decision' => ['status' => 'published', 'level' => null, 'value' => '80.0']], 'percentage'));
    }

    #[Test]
    public function a_missing_datum_is_unavailable_information_and_nothing_is_inferred(): void
    {
        $this->assertSame('Informação indisponível', Writing::proposal([], 'numeric'));
        $this->assertSame('Informação indisponível', Writing::proposal(['proposal' => null, 'level' => null], 'level'));
        $this->assertSame('Informação indisponível', Writing::decision(['decision' => ['status' => 'confirmed', 'level' => null, 'value' => null]], 'numeric'));
    }

    #[Test]
    public function an_unconfirmed_decision_is_never_a_classification(): void
    {
        $unconfirmed = ['decision' => ['status' => 'proposed', 'level' => ['code' => '4', 'label' => 'Bom'], 'value' => '4']];

        $this->assertSame('Por confirmar', Writing::decision($unconfirmed, 'level'));
        $this->assertSame('Por confirmar', Writing::decision($unconfirmed, 'numeric'));
        // Uma só palavra para o que não está confirmado: com proposta, «Por confirmar»; sem proposta nem decisão, nada a confirmar.
        $this->assertSame('Por confirmar', Writing::decision(['decision' => null, 'proposal' => '4'], 'numeric'));
        $this->assertSame('—', Writing::decision(['decision' => null], 'level'));
        $this->assertSame('Por confirmar', Writing::decision(['decision' => null], 'level', alwaysToConfirm: true));
    }

    // ------------------------------------------------------------------ frases

    #[Test]
    public function the_provenance_reads_naturally_and_says_nothing_technical(): void
    {
        $original = Writing::provenance(['version' => 1, 'reference_date' => '2027-06-16', 'confirmed_on' => '2027-06-20']);
        $rectified = Writing::provenance(['version' => 2, 'reference_date' => '2027-06-16', 'confirmed_on' => '2027-06-22']);

        $this->assertSame('Os resultados apresentados correspondem à avaliação registada no encerramento do ano letivo, a 16/06/2027.', $original);
        $this->assertSame('Os resultados apresentados correspondem à versão retificada do registo do encerramento do ano letivo, de 22/06/2027.', $rectified);

        // A versão e o tempo verbal andam juntos: o encerramento original no passado, a versão retificada no presente.
        $this->assertSame('No encerramento do ano letivo (16/06/2027)', Writing::stage(['version' => 1, 'reference_date' => '2027-06-16', 'confirmed_on' => '2027-06-20']));
        $this->assertSame('Na versão retificada do encerramento do ano letivo (22/06/2027)', Writing::stage(['version' => 2, 'reference_date' => '2027-06-16', 'confirmed_on' => '2027-06-22']));
        $this->assertSame('era', Writing::tense(['version' => 1], 'era', 'é'));
        $this->assertSame('é', Writing::tense(['version' => 2], 'era', 'é'));

        foreach (['selagem', 'reconstru', 'hash', 'lida do momento', 'recalculad'] as $technical) {
            $this->assertStringNotContainsStringIgnoringCase($technical, $original.$rectified);
        }
    }

    #[Test]
    public function the_unavailable_messages_are_the_approved_ones(): void
    {
        $this->assertSame('A avaliação contínua anual não ficou registada no encerramento do ano letivo.', Writing::unavailable('no_synthesis'));
        $this->assertSame('Não foi possível verificar a integridade dos dados da avaliação anual. A informação não é apresentada.', Writing::unavailable('not_intact'));
        $this->assertNull(Writing::unavailable('not_year_final'));
    }

    #[Test]
    public function the_class_rectification_sentence_counts_students_and_carries_no_reason(): void
    {
        $sentence = Writing::classRectification([
            'version' => 2,
            'rectified_on' => '2027-06-22',
            'available' => true,
            'affected_count' => 2,
            'reason' => 'Motivo livre com o nome da Marta Fictícia',
        ]);

        $this->assertSame('O registo do encerramento do ano letivo foi retificado (versão 2, de 22/06/2027). A retificação alterou os resultados de dois alunos.', $sentence);
        $this->assertStringNotContainsString('Marta', $sentence);
        $this->assertStringContainsString('de nenhum aluno', Writing::classRectification(['version' => 2, 'rectified_on' => '2027-06-22', 'available' => true, 'affected_count' => 0]));
        $this->assertStringContainsString('não está disponível', Writing::classRectification(['version' => 2, 'rectified_on' => '2027-06-22', 'available' => false]));
    }

    #[Test]
    public function the_later_changes_are_counted_without_names(): void
    {
        $today = new DateTimeImmutable('2027-07-05');

        $this->assertNull(Writing::classLaterChanges([], $today));
        // Confirmar não é alterar: as duas categorias contam-se em separado.
        $this->assertSame(
            'Depois do encerramento, uma classificação foi confirmada; o registo do encerramento não foi retificado (consulta de 05/07/2027).',
            Writing::classLaterChanges([['name' => 'Alguém', 'kind' => 'confirmed_after_closing']], $today),
        );
        $this->assertSame(
            'Depois do encerramento, duas classificações foram confirmadas e uma classificação foi retificada; o registo do encerramento não foi retificado (consulta de 05/07/2027).',
            Writing::classLaterChanges([['kind' => 'confirmed_after_closing'], ['kind' => 'confirmed_after_closing'], ['kind' => 'rectified_after_closing']], $today),
        );
    }

    #[Test]
    public function the_field_labels_use_the_documents_vocabulary(): void
    {
        $this->assertSame('Avaliação contínua', Writing::fieldLabel('value'));
        $this->assertSame('registada', Writing::changeValue('presence', 'present'));
        $this->assertSame('não registada', Writing::changeValue('presence', 'absent'));
        $this->assertSame('17,5', Writing::changeValue('proposal', '17.5', 'numeric'));
        $this->assertSame('Informação indisponível', Writing::changeValue('proposal', null, 'numeric'));
    }
}
