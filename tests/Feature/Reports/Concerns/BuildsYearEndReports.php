<?php

namespace Tests\Feature\Reports\Concerns;

use App\Domain\Reporting\SectionCatalogue;
use App\Domain\Reporting\SectionKey;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\ReportType;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Support\Hashing\CanonicalPayload;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * O que os testes do relatório do fim do ano partilham: a turma fictícia da demonstração, o
 * momento «final do ano» criado pelo fluxo real (guardar a Pauta do último período com o
 * título do ano), e as ajudas para o retificar e para ler o que os relatórios escreveram.
 *
 * O relógio fixa-se ANTES de qualquer dado. Só o que simula um registo antigo, adulterado ou
 * uma alteração posterior se escreve por SQL (e, nas sínteses, com o selo recalculado).
 */
trait BuildsYearEndReports
{
    protected User $teacher;

    protected function setUpYearEnd(): void
    {
        $this->travelTo(Carbon::parse('2026-12-04 09:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test', 'name' => 'Ana Martins']);
        $this->seed(DemoDataSeeder::class);
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    protected function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    protected function as(): static
    {
        return $this->actingAs($this->teacher)->withSession(['organization_id' => $this->teacher->personalOrganization()->id]);
    }

    protected function schoolClass(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    /** O momento «final do ano», criado ao guardar a Pauta do último período com o título do ano. */
    protected function yearFinal(): AssessmentMoment
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));

        $class = $this->schoolClass();
        $period = $this->asTenant(fn () => $class->academicYear->periods()->where('sequence', 2)->firstOrFail());
        $title = $this->asTenant(fn (): string => app(CaptureEvaluationSheet::class)->yearFinalTitle($class->academicYear));

        $this->as()->post("/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar", [
            'moment_label' => $title,
            'effective_at' => '2027-06-16',
            'scope' => 'period',
            'consolidate_also' => true,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return $this->latestYearFinal();
    }

    protected function latestYearFinal(): AssessmentMoment
    {
        return $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()
            ->where('kind', AssessmentMomentKind::YearFinal)->orderByDesc('id')->firstOrFail());
    }

    protected function fresh(AssessmentMoment $moment): AssessmentMoment
    {
        return $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->findOrFail($moment->id));
    }

    /**
     * Retifica o momento com um motivo livre, depois de mudar uma classificação de um item
     * (a que muda é a `$offset`-ésima avaliada, para duas retificações não serem idênticas).
     */
    protected function rectifyWith(AssessmentMoment $moment, string $reason, int $offset = 0): AssessmentMoment
    {
        $class = $this->schoolClass();
        $this->asTenant(fn (): int => StudentItemScore::query()
            ->where('result_state', 'assessed')->orderBy('id')->skip($offset)->firstOrFail()->update(['points_earned' => 0]));

        $this->as()->post("/classes/{$class->ulid}/momentos/{$moment->ulid}/retificar", ['reason' => $reason])
            ->assertSessionHasNoErrors();

        return $this->latestYearFinal();
    }

    /** Reescreve a síntese de um momento (com o selo recalculado), para um cenário controlado. */
    protected function rewriteSynthesis(AssessmentMoment $moment, callable $change, bool $reseal = true): void
    {
        $synthesis = $change($moment->synthesis);

        DB::table('assessment_moments')->where('id', $moment->id)->update([
            'synthesis' => json_encode($synthesis),
            'synthesis_hash' => $reseal ? CanonicalPayload::hash($synthesis) : $moment->synthesis_hash,
        ]);
    }

    /**
     * @param  list<string>  $sections
     * @param  array<string, mixed>  $extra
     */
    protected function reportOn(AssessmentMoment $moment, array $sections, string $type = 'class', array $extra = []): Report
    {
        $this->as()->post('/reports', [
            'type' => $type,
            'class_id' => $this->schoolClass()->id,
            'moment' => $moment->ulid,
            'sections' => $sections,
            ...$extra,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return $this->asTenant(fn (): Report => Report::query()->latest('id')->firstOrFail());
    }

    /** Todas as secções que o catálogo do tipo oferece. @return list<string> */
    protected function everySection(ReportType $type): array
    {
        return array_map(fn ($definition): string => $definition->key->value, SectionCatalogue::for($type));
    }

    protected function section(Report $report, SectionKey $key): ReportSection
    {
        return $this->asTenant(fn (): ReportSection => ReportSection::query()
            ->where('report_id', $report->id)->where('key', $key->value)->firstOrFail());
    }

    /** O que um relatório escreveu, secção a secção: título, texto e dados. */
    protected function everythingWritten(Report $report): string
    {
        return $this->asTenant(fn (): string => (string) json_encode(
            ReportSection::query()->where('report_id', $report->id)->get()
                ->map(fn (ReportSection $section): array => [
                    'heading' => $section->heading,
                    'body' => $section->body,
                    'generated_body' => $section->generated_body,
                    'data' => $section->data,
                ])->all(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }

    /**
     * @return list<array{caption: string|null, headers: list<string>, rows: list<list<string>>}>
     */
    protected function tables(Report $report, SectionKey $key): array
    {
        return (array) ($this->section($report, $key)->data['tables'] ?? []);
    }

    /** @return list<string> */
    protected function captions(Report $report, SectionKey $key): array
    {
        return array_column($this->tables($report, $key), 'caption');
    }

    /** @return list<array<string, mixed>> */
    protected function synthesisStudents(AssessmentMoment $moment): array
    {
        return array_values($moment->synthesis['students']);
    }

    /** Os nomes de todos os alunos da turma. @return list<string> */
    protected function classNames(): array
    {
        return $this->asTenant(fn (): array => $this->schoolClass()->activeEnrollments()->with('student.identity')->get()
            ->map(fn ($enrollment): string => (string) $enrollment->student->identity->display_name)->all());
    }
}
