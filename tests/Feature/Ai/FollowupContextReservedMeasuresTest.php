<?php

namespace Tests\Feature\Ai;

use App\Models\InterventionPurpose;
use App\Services\Interventions\Ai\InterventionSuggestionPrompt;
use App\Services\Progress\Ai\FollowupContext;
use App\Services\Progress\Ai\FollowupSynthesisPrompt;
use App\Services\Progress\Ai\StudentFollowupSynthesist;
use App\Support\Privacy\AiPayloadSanitizer;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O limite de linhas da síntese e a ordem da exclusão, sem base de dados.
 *
 * Uma intervenção reservada nunca ocupa o lugar de uma autorizada, nem altera a
 * seleção que segue para o fornecedor: a exclusão vem ANTES do limite.
 */
class FollowupContextReservedMeasuresTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $parts
     * @return array<string, mixed>
     */
    private function row(string $type, string $started, array $parts = []): array
    {
        return $parts + [
            'type' => null, 'type_code' => $type, 'support_measure_code' => null, 'support_measure_level' => null,
            'evaluation_adaptation_code' => null, 'support_measures' => [], 'legal_framed' => false, 'belongs_to_support_record' => false,
            'domain' => 'Leitura', 'status' => 'Em curso', 'effectiveness' => null, 'started_on' => $started,
            'followup_count' => 0, 'needs_review' => false, 'is_individual' => true, 'title' => 'TITULO-SECRETO',
        ];
    }

    /** @param list<array<string, mixed>> $rows */
    private function text(array $rows): string
    {
        $progress = [
            'student' => ['name' => 'Ana Sá', 'is_late_entry' => false],
            'headline' => ['value' => 55.0],
            'reading' => ['label' => 'Em consolidação'],
            'selectedPeriod' => ['label' => '2.º período'],
            'interventions' => [
                'total' => count($rows),
                'individual' => count($rows),
                'needing_review' => count(array_filter($rows, fn (array $row): bool => $row['needs_review'])),
                'rows' => $rows,
            ],
        ];

        return FollowupContext::build($progress, [], [], 'Português', '7.º ano')
            ->toPayload(app(AiPayloadSanitizer::class))->text;
    }

    #[Test]
    public function reserved_rows_never_take_the_place_of_authorised_ones_under_the_row_limit(): void
    {
        $authorised = [];

        foreach (range(1, 10) as $month) {
            $authorised[] = $this->row('individual_support', '2026-'.str_pad((string) $month, 2, '0', STR_PAD_LEFT).'-10');
        }

        // Cinco reservadas, todas mais recentes: a lista chega ordenada do mais recente.
        $reserved = array_map(fn (int $day): array => $this->row('psychopedagogical_support', '2027-01-0'.$day, ['needs_review' => true]), range(1, 5));

        $with = $this->text([...array_reverse($reserved), ...array_reverse($authorised)]);

        // As autorizadas, na mesma ordem relativa, e as reservadas fora da lista e dos totais.
        $without = $this->text(array_reverse($authorised));

        $this->assertSame($without, $with);
        $this->assertSame(FollowupContext::MAX_INTERVENTION_ROWS, substr_count($with, 'tipo Apoio pedagógico'));
        $this->assertStringContainsString("Intervenções registadas: 10\n", $with);
        $this->assertStringContainsString("Intervenções à espera de revisão: 0\n", $with);
    }

    #[Test]
    public function only_reserved_rows_read_like_no_rows(): void
    {
        $none = $this->text([]);
        $onlyReserved = $this->text([
            $this->row('extra_time', '2027-01-05', ['needs_review' => true, 'effectiveness' => 'Evolução favorável']),
            $this->row('other', '2027-01-04'),
        ]);

        $this->assertSame($none, $onlyReserved);
    }

    #[Test]
    public function the_withheld_row_is_decided_from_the_codes_even_when_the_label_reads_ordinary(): void
    {
        $text = $this->text([
            $this->row('individual_support', '2027-01-05', ['support_measure_level' => 'selective', 'title' => 'Apoio individualizado']),
        ]);

        $this->assertStringContainsString("Intervenções registadas: 0\n", $text);
        $this->assertStringNotContainsString('Apoio pedagógico', $text);
    }

    #[Test]
    public function the_prompts_do_not_tell_the_engine_that_anything_was_left_out(): void
    {
        $texts = [
            'síntese' => FollowupSynthesisPrompt::text(),
            'sugestão' => InterventionSuggestionPrompt::text(InterventionPurpose::Improvement),
        ];

        foreach ($texts as $which => $text) {
            foreach (['não designado', 'sem designação', 'só aparecem contadas', 'registadas só aparecem', 'omitida de propósito'] as $phrase) {
                $this->assertStringNotContainsString($phrase, $text, "O prompt da {$which} revela uma omissão: «{$phrase}».");
            }
        }
    }

    #[Test]
    public function the_synthesis_is_fed_by_the_engine_facts_and_never_by_the_panels_own_sentences(): void
    {
        $source = (string) file_get_contents(base_path('app/Services/Progress/Ai/StudentFollowupSynthesist.php'));

        $this->assertStringContainsString('->forAi(', $source);
        $this->assertStringNotContainsString('->for(', $source);
    }

    #[Test]
    public function no_ai_context_reads_disciplinary_data_except_the_incident_rewrite_the_teacher_asks_for(): void
    {
        $allowed = [
            'app/Services/Evidence/Ai/IncidentDescriptionAssistant.php',
            'app/Services/Evidence/Ai/IncidentRewriteGuard.php',
        ];
        $offenders = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path('Services'))) as $file) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));

            if (! str_ends_with($relative, '.php') || ! str_contains($relative, '/Ai/') || in_array($relative, $allowed, true)) {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());

            if (str_contains($code, 'disciplinary_severity') || str_contains($code, 'EvidenceKind::Incident') || str_contains($code, 'DisciplinarySeverity')) {
                $offenders[] = $relative;
            }
        }

        $this->assertSame([], $offenders);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array{value: string, count: int}>  $kinds
     * @return array<string, mixed>
     */
    private function evidence(array $rows, array $kinds = [], ?float $headline = null): array
    {
        return [
            'headline' => ['value' => $headline],
            'records' => ['total' => array_sum(array_column($kinds, 'count')), 'kinds' => $kinds],
            'interventions' => ['total' => count($rows), 'individual' => count($rows), 'needing_review' => 0, 'rows' => $rows],
        ];
    }

    #[Test]
    public function the_evidence_gate_does_not_tell_a_student_with_only_withheld_data_from_one_with_nothing(): void
    {
        $synthesist = app(StudentFollowupSynthesist::class);

        $nothing = $this->evidence([]);
        $onlyReservedMeasure = $this->evidence([$this->row('psychopedagogical_support', '2027-01-05')]);
        $onlyWithheldRecords = $this->evidence([], [
            ['value' => 'incident', 'count' => 3],
            ['value' => 'support', 'count' => 1],
            ['value' => 'contact', 'count' => 2],
            ['value' => 'positive_behaviour', 'count' => 1],
        ]);

        $this->assertFalse($synthesist->hasEnoughEvidence($nothing));
        $this->assertFalse($synthesist->hasEnoughEvidence($onlyReservedMeasure));
        $this->assertFalse($synthesist->hasEnoughEvidence($onlyWithheldRecords));

        // O que pode ser dito continua a bastar.
        $this->assertTrue($synthesist->hasEnoughEvidence($this->evidence([$this->row('individual_support', '2027-01-05')])));
        $this->assertTrue($synthesist->hasEnoughEvidence($this->evidence([], [['value' => 'homework', 'count' => 1]])));
        $this->assertTrue($synthesist->hasEnoughEvidence($this->evidence([], [], 12.0)));
    }
}
