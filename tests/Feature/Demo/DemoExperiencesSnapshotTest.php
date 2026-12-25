<?php

namespace Tests\Feature\Demo;

use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * As três experiências do snapshot da turma de demonstração.
 *
 * Os números vêm dos serviços reais no gerador (DemoSnapshotGeneratorTest prova
 * que o ficheiro é exatamente o que o gerador produz). Aqui afirma-se que cada
 * experiência continua a MOSTRAR o que existe para mostrar — se um ajuste do
 * motor ou dos serviços o fizer desaparecer, o teste falha e obriga a rever o
 * cenário (resources/demo/LEIA-ME.md), nunca a forçar um resultado:
 *
 *   A. a análise tem dificuldades por domínio, vindas do motor;
 *   B. a evolução tem pelo menos uma subida e uma descida;
 *   C. o relatório tem secções não vazias e os mesmos números da pauta.
 */
class DemoExperiencesSnapshotTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $snapshot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->snapshot = json_decode((string) file_get_contents(base_path('resources/demo/portugues-7.v1.snapshot.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<array<string, mixed>>  $analyses
     * @return array<string, mixed>
     */
    private function analysis(array $analyses, string $key): array
    {
        foreach ($analyses as $analysis) {
            if ($analysis['key'] === $key) {
                return $analysis;
            }
        }

        $this->fail("A análise «{$key}» não está no snapshot.");
    }

    /**
     * @return array<string, mixed>
     */
    private function progress(string $key): array
    {
        foreach ($this->snapshot['experiences']['progress'] as $progress) {
            if ($progress['key'] === $key) {
                return $progress;
            }
        }

        $this->fail("A evolução de «{$key}» não está no snapshot.");
    }

    /**
     * @return array<string, mixed>
     */
    private function variation(string $key): array
    {
        foreach ($this->snapshot['variations'] as $variation) {
            if ($variation['key'] === $key) {
                return $variation;
            }
        }

        $this->fail("A variação {$key} não existe.");
    }

    // ------------------------------------------------------------ A. análise

    #[Test]
    public function the_analysis_shows_difficulties_by_domain_that_come_from_the_engine(): void
    {
        $analysis = $this->analysis($this->snapshot['experiences']['analyses'], 'final');

        $this->assertTrue($analysis['availability']['official']);
        $domains = array_values(array_filter($analysis['dimensions'], fn (array $dimension): bool => $dimension['key'] !== 'global'));
        $this->assertGreaterThanOrEqual(2, count($domains), 'A análise tem de ter mais do que um domínio para comparar.');

        $lowest = null;
        $belowSomewhere = false;

        foreach ($domains as $domain) {
            $this->assertGreaterThan(0, $domain['analysis']['classified']);
            $this->assertNotNull($domain['analysis']['mean']);
            $this->assertLessThanOrEqual(100.0, (float) $domain['analysis']['max']);
            $belowSomewhere = $belowSomewhere || ($domain['analysis']['threshold']['below']['count'] ?? 0) > 0;

            if ($lowest === null || (float) $domain['analysis']['mean'] < (float) $lowest['analysis']['mean']) {
                $lowest = $domain;
            }
        }

        $this->assertTrue($belowSomewhere, 'Nenhum domínio tem alunos abaixo do limiar: a experiência deixou de mostrar dificuldades.');

        // As «principais diferenças» do relatório descritivo do motor nomeiam o
        // domínio de média mais baixa — a dificuldade vem dos números.
        $differences = collect($analysis['report']['sections'])->firstWhere('key', 'differences');
        $this->assertNotNull($differences);
        $this->assertStringContainsString("de média mais baixa é «{$lowest['label']}»", implode(' ', $differences['paragraphs']));
    }

    #[Test]
    public function an_element_still_in_correction_has_no_official_statistics_until_the_correction_is_completed(): void
    {
        $before = $this->analysis($this->snapshot['experiences']['analyses'], 'opin');
        $after = $this->analysis($this->variation('concluir-correcao')['analyses'], 'opin');

        $this->assertFalse($before['availability']['official']);
        $this->assertSame([], $before['dimensions'], 'Sem correção concluída não há estatística: nem calculada.');
        $this->assertNull($before['report']);
        $this->assertNotEmpty($before['availability']['message']);

        $this->assertTrue($after['availability']['official']);
        $this->assertNotSame([], $after['dimensions']);
    }

    // ------------------------------------------------------------ B. evolução

    #[Test]
    public function the_progress_has_at_least_one_rise_and_one_fall(): void
    {
        $this->assertGreaterThanOrEqual(2, count($this->snapshot['experiences']['progress']));
        $this->assertLessThanOrEqual(3, count($this->snapshot['experiences']['progress']));

        foreach ($this->snapshot['experiences']['progress'] as $progress) {
            $directions = array_filter(array_map(fn (array $instrument): ?string => $instrument['evolution']['direction'] ?? null, $progress['recentInstruments']));

            $this->assertContains('up', $directions, "{$progress['student']['name']}: nenhuma subida.");
            $this->assertContains('down', $directions, "{$progress['student']['name']}: nenhuma descida.");

            foreach ($progress['recentInstruments'] as $instrument) {
                if ($instrument['result'] !== null) {
                    $this->assertLessThanOrEqual(100.0, (float) $instrument['result']);
                    $this->assertGreaterThanOrEqual(0.0, (float) $instrument['result']);
                }
            }
        }
    }

    #[Test]
    public function the_progress_shows_the_hard_cases_without_turning_them_into_zeros(): void
    {
        // Ingresso tardio: os elementos anteriores à matrícula ficam sem resultado.
        $late = $this->progress('s24');
        $this->assertTrue($late['student']['is_late_entry']);

        foreach ($late['recentInstruments'] as $instrument) {
            if ($instrument['applied_on'] < $late['student']['enrolled_on']) {
                $this->assertNull($instrument['result'], "{$instrument['title']} antes da matrícula não pode ser zero.");
            }
        }

        // A falta ao teste do período: sem resultado nesse elemento, cobertura parcial.
        $absent = $this->progress('s7');
        $test = collect($absent['recentInstruments'])->firstWhere('title', 'Teste do 1.º período');
        $this->assertNotNull($test);
        $this->assertNull($test['result']);
        $this->assertSame('partial', $absent['headline']['coverage']);
    }

    #[Test]
    public function the_progress_has_no_records_because_the_scenario_cannot_write_them_through_a_real_service(): void
    {
        foreach ($this->snapshot['experiences']['progress'] as $progress) {
            $this->assertSame(0, $progress['records']['total']);
        }
    }

    // ------------------------------------------------------------ C. reunião

    #[Test]
    public function the_report_has_non_empty_sections(): void
    {
        $report = $this->snapshot['experiences']['meeting']['report'];

        $this->assertSame('Relatório de turma', $report['title']);
        $this->assertNotEmpty($report['draft_note'], 'O relatório da demonstração nunca parece finalizado.');
        $this->assertGreaterThanOrEqual(5, count($report['sections']));

        foreach ($report['sections'] as $section) {
            $this->assertNotSame('', trim($section['heading']));
            $text = implode(' ', array_map(fn (array $block): string => (string) ($block['text'] ?? implode(' ', $block['items'] ?? [])), $section['blocks']));
            $this->assertNotSame('', trim($text), "A secção «{$section['heading']}» está vazia.");
        }
    }

    #[Test]
    public function the_report_shows_the_same_numbers_as_the_sheet(): void
    {
        $report = $this->snapshot['experiences']['meeting']['report'];
        $students = $this->snapshot['sheet']['students'];

        // A média da turma: a média dos resultados globais da pauta, como o relatório a escreve.
        $overall = array_map(fn (array $student): float => (float) $student['overall']['normalized_value'], $students);
        $classMean = $this->percentText(array_sum($overall) / count($overall));
        $summary = collect($report['sections'])->firstWhere('heading', 'Síntese da avaliação global');
        $this->assertNotNull($summary);
        $this->assertStringContainsString("foi de {$classMean}", $summary['blocks'][0]['text']);

        // Por domínio: a média e as positivas de cada domínio, contadas na pauta.
        $domains = collect($report['sections'])->firstWhere('heading', 'Análise dos resultados por domínio');
        $this->assertNotNull($domains);
        $rows = $domains['tables'][0]['rows'];
        $this->assertCount(count($this->snapshot['domains']), $rows);

        foreach ($rows as [$name, $mean, $positives]) {
            $values = [];
            $positive = 0;

            foreach ($students as $student) {
                foreach ($student['domains'] as $domain) {
                    if ($domain['name'] === $name && $domain['normalized_value'] !== null) {
                        $values[] = (float) $domain['normalized_value'];
                        $positive += $this->isPositive((string) $domain['scale_level_code']) ? 1 : 0;
                    }
                }
            }

            $this->assertSame($this->percentText(array_sum($values) / count($values)), $mean, "Média de {$name}");
            $this->assertSame("{$positive} / ".count($values), $positives, "Positivas em {$name}");
        }
    }

    #[Test]
    public function the_readiness_and_the_synopsis_read_the_same_class(): void
    {
        $meeting = $this->snapshot['experiences']['meeting'];

        $this->assertSame(24, $meeting['readiness']['summary']['students_total']);
        $this->assertTrue($meeting['readiness']['moment']['is_closing']);
        $this->assertNotEmpty($meeting['readiness']['items']);

        foreach ($meeting['readiness']['items'] as $item) {
            $this->assertNull($item['action'], 'A demonstração não tem para onde mandar o professor.');
        }

        // O Quadro Síntese: o mesmo resultado global da pauta, aluno a aluno.
        $sheet = [];
        foreach ($this->snapshot['sheet']['students'] as $student) {
            $sheet[(string) $student['enrollment_id']] = $student['overall']['normalized_value'];
        }

        $this->assertCount(24, $meeting['synopsis']['students']);

        foreach ($meeting['synopsis']['students'] as $student) {
            $final = collect($student['moments'])->firstWhere('moment_key', 'p1-final');
            $this->assertNotNull($final);
            $this->assertSame($sheet[(string) $student['enrollment_id']], $final['overall']['normalized_value'], $student['name']);
            $this->assertLessThanOrEqual(100.0, (float) $final['overall']['normalized_value']);
        }
    }

    // -------------------------------------------------------- planos e limpeza

    #[Test]
    public function the_plan_labels_are_read_from_the_entitlements_not_written_by_hand(): void
    {
        $plans = Plan::query()->orderBy('sort_order')->get();
        $entry = $plans->first();
        $this->assertNotNull($entry);

        foreach ($this->snapshot['experiences']['plans'] as $feature => $label) {
            $first = $plans->first(fn (Plan $plan): bool => in_array($label['module'], $plan->currentVersionOrNull()?->modules()->pluck('key')->all() ?? [], true));

            $this->assertSame($first?->key, $label['plan_key'], $feature);
            $this->assertSame($first?->key === $entry->key, $label['is_entry_plan'], $feature);
        }

        $this->assertFalse($this->snapshot['experiences']['plans']['report_pedagogical_analysis']['is_entry_plan'], 'O cenário deixou de mostrar uma funcionalidade fora do primeiro plano.');
    }

    #[Test]
    public function the_experiences_carry_no_identifier_or_link_to_a_real_route(): void
    {
        $json = json_encode([$this->snapshot['experiences'], array_column($this->snapshot['variations'], 'analyses')], JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('"ulid"', $json);
        $this->assertStringNotContainsString('_ulid"', $json);
        $this->assertStringNotContainsString('"links"', $json);
        $this->assertStringNotContainsString('"logo"', $json);
    }

    /** «67,9%» / «66%»: o número como o relatório o escreve (uma casa, sem zero à direita). */
    private function percentText(float $value): string
    {
        $rounded = number_format(round($value, 1), 1, ',', '');

        return (str_ends_with($rounded, ',0') ? substr($rounded, 0, -2) : $rounded).'%';
    }

    private function isPositive(string $levelCode): bool
    {
        foreach ($this->snapshot['scale']['levels'] as $level) {
            if ($level['code'] === $levelCode) {
                return ! $level['is_negative'];
            }
        }

        return false;
    }
}
