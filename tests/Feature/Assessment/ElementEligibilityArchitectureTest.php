<?php

namespace Tests\Feature\Assessment;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * «Este elemento é deste aluno?» responde-se num só sítio (`ElementEligibility`, via
 * `InstrumentCompleteness::covers()`). Este teste falha quando aparece, em app/, uma nova linha que
 * compare as datas da inscrição com a data do elemento.
 *
 * É uma rede de texto, linha a linha: não apanha uma comparação escrita com outros nomes de
 * variável, partida em várias linhas ou feita em SQL.
 */
class ElementEligibilityArchitectureTest extends TestCase
{
    /**
     * Linhas conhecidas, por ficheiro. Baixar o número quando uma cópia passa a delegar.
     *
     * @var array<string, int>
     */
    private const KNOWN = [
        // Cópias da regra completa, por delegar (ficheiros em alteração noutro trabalho).
        'Services/Assessment/BuildClassElements.php' => 2,
        'Services/Assessment/InstrumentItemAnalysis.php' => 2,
        // Regras DIFERENTES da regra completa: unificá-las mudaria o que se vê.
        'Http/Controllers/InstrumentController.php' => 1,
        'Services/Interventions/SinceMeasureStarted.php' => 1,
        // Outra pergunta: se o professor pode classificar um antigo aluno.
        'Models/Enrollment.php' => 1,
    ];

    #[Test]
    public function no_new_copy_of_the_element_eligibility_rule_appears(): void
    {
        $found = [];

        foreach (File::allFiles(app_path()) as $file) {
            $path = str_replace('\\', '/', $file->getRelativePathname());

            // A regra, e o leitor do seu motivo (NotApplicableReason::forDates é null exatamente quando
            // appliesTo é true — NotApplicableReasonTest prova-o dia a dia).
            if (in_array($path, ['Domain/Assessment/ElementEligibility.php', 'Domain/Assessment/NotApplicableReason.php'], true)) {
                continue;
            }

            // Numa linha que não é comentário: uma data da inscrição, a data do elemento e uma
            // comparação (o `->` e o `=>` não contam).
            $lines = array_filter(
                explode("\n", $file->getContents()),
                fn (string $line): bool => preg_match('/^\s*(\*|\/\/|\/\*)/', $line) !== 1
                    && preg_match('/(enrolled_?on|left_?on)/i', $line) === 1
                    && preg_match('/applied_?on/i', $line) === 1
                    && preg_match('/<|(?<![-=])>|lessThan|greaterThan|isBefore|isAfter/', $line) === 1,
            );

            if ($lines !== []) {
                $found[$path] = count($lines);
            }
        }

        $known = self::KNOWN;
        ksort($found);
        ksort($known);

        $this->assertSame($known, $found, 'Use InstrumentCompleteness::covers() ou ElementEligibility::appliesTo() em vez de comparar as datas outra vez.');
    }
}
