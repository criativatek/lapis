<?php

namespace Tests\Feature\Reports\Handover\Concerns;

use App\Domain\Reporting\SectionKey;
use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Reporting\CreateReport;
use Carbon\CarbonImmutable;
use Tests\Feature\Dashboard\Concerns\BuildsDashboardFixtures;

/**
 * O andaime dos testes da síntese de passagem de testemunho (E15-6): o mundo do Painel
 * (BuildsDashboardFixtures) — um professor Pro numa conta pessoal, o ano letivo 2026/27
 * (01/09/2026 a 30/06/2027) com três períodos, a turma «7.º A» — e o relógio PARADO em
 * 26 de outubro de 2026, 16:40 em Lisboa, ANTES de qualquer dado existir.
 *
 * SÓ DADOS FICTÍCIOS. Os textos que não podem sair levam marcas reconhecíveis.
 */
trait BuildsHandoverFixtures
{
    use BuildsDashboardFixtures;

    protected const TODAY = '2026-10-26';

    protected const YEAR_START = '2026-09-01';

    protected function bootHandoverFixtures(): void
    {
        // O relógio pára primeiro: `bootDashboardFixtures` congela antes de criar dados.
        $this->bootDashboardFixtures();
    }

    /**
     * Uma síntese de passagem de testemunho preparada pelo serviço, como o controlador a
     * prepara depois de resolver o intervalo.
     *
     * @param  array<string, mixed>  $options
     */
    protected function handover(
        array $options = [],
        string $from = self::YEAR_START,
        string $to = self::TODAY,
        ?User $author = null,
        ?SchoolClass $class = null,
    ): Report {
        return $this->inTenant($this->organization, fn (): Report => app(CreateReport::class)->forClassHandover(
            class: $class ?? $this->schoolClass,
            author: $author ?? $this->teacher,
            startsOn: CarbonImmutable::parse($from),
            endsOn: CarbonImmutable::parse($to),
            options: $options,
        ));
    }

    protected function sectionOf(Report $report, SectionKey $key): ?ReportSection
    {
        return $this->inTenant($this->organization, fn (): ?ReportSection => $report->sections()->where('key', $key->value)->first());
    }

    protected function bodyOf(Report $report, SectionKey $key): string
    {
        return (string) $this->sectionOf($report, $key)?->body;
    }

    /**
     * As tabelas de factos de uma secção, por legenda (a sem legenda fica em '').
     *
     * @return array<string, list<list<string>>>
     */
    protected function tablesOf(Report $report, SectionKey $key): array
    {
        $tables = [];

        foreach ((array) data_get($this->sectionOf($report, $key)?->data, 'tables', []) as $table) {
            $tables[(string) ($table['caption'] ?? '')] = $table['rows'];
        }

        return $tables;
    }

    /**
     * TUDO o que o documento diz, num só texto sem escapes: o título, o âmbito, os
     * contributos do professor, cada secção (texto, texto gerado, factos) e, se já
     * finalizado, o documento congelado. É onde um teste de «isto não chegou lá» procura.
     */
    protected function everythingIn(Report $report): string
    {
        return $this->inTenant($this->organization, function () use ($report): string {
            $fresh = Report::query()->with('sections')->findOrFail($report->getKey());

            return (string) json_encode([
                'title' => $fresh->title,
                'scope_label' => $fresh->scope_label,
                'options' => $fresh->options,
                'teacher_input' => $fresh->teacher_input,
                'document' => $fresh->document,
                'sections' => $fresh->sections->map(fn (ReportSection $section): array => [
                    'key' => $section->key,
                    'heading' => $section->heading,
                    'body' => $section->body,
                    'generated_body' => $section->generated_body,
                    'data' => $section->data,
                ])->all(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
    }

    /**
     * Uma medida da turma. O texto livre leva marcas reconhecíveis: nenhuma pode sair.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<Enrollment>  $participants
     */
    protected function measure(array $attributes = [], array $participants = []): Intervention
    {
        return $this->inTenant($this->organization, function () use ($attributes, $participants): Intervention {
            $intervention = Intervention::create(array_merge([
                'class_id' => $this->schoolClass->id,
                'enrollment_id' => count($participants) === 1 ? $participants[0]->id : null,
                'academic_period_id' => $this->firstPeriod->id,
                'target_type' => match (count($participants)) {
                    0 => InterventionTargetType::SchoolClass,
                    1 => InterventionTargetType::Student,
                    default => InterventionTargetType::Group,
                },
                'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => 'tutorial_support',
                'purpose' => 'recovery',
                'title' => 'TITULO-LIVRE-DA-MEDIDA',
                'description' => 'DESCRICAO-LIVRE-DA-MEDIDA',
                'objective' => 'OBJETIVO-LIVRE-DA-MEDIDA',
                'status' => InterventionStatus::InProgress,
                'started_on' => '2026-10-01',
                'created_by' => $this->teacher->id,
            ], $attributes));

            foreach ($participants as $enrollment) {
                $intervention->participants()->attach($enrollment->id);
            }

            return $intervention;
        });
    }
}
