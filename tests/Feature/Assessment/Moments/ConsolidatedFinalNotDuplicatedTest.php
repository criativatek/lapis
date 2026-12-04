<?php

namespace Tests\Feature\Assessment\Moments;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentOrigin;
use App\Models\ClassificationScope;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\User;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\Moments\ConvertLegacyAssessmentRecords;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Guardar a Pauta com o título de um final que já está consolidado não duplica
 * em silêncio (validação no browser da 0.214.0), e o formulário sabe dizê-lo.
 *
 * Calendário da demonstração: 1.º Semestre 14/09/2026–29/01/2027 e 2.º Semestre
 * 01/02/2027–16/06/2027. O relógio fixa-se ANTES de qualquer dado.
 */
class ConsolidatedFinalNotDuplicatedTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-04 09:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    private function class(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    private function period(int $sequence): AcademicPeriod
    {
        return $this->asTenant(fn (): AcademicPeriod => $this->class()->academicYear->periods()->where('sequence', $sequence)->firstOrFail());
    }

    private function title(int $sequence, SheetMomentKind $kind): string
    {
        return app(CaptureEvaluationSheet::class)->suggestedLabel($this->period($sequence), $kind);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function save(int $sequence, string $label, string $date, array $extra = []): TestResponse
    {
        $class = $this->class();
        $period = $this->period($sequence);

        return $this->actingAs($this->teacher)->post(
            "/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar",
            ['moment_label' => $label, 'effective_at' => $date, 'scope' => 'period', ...$extra],
        );
    }

    private function momentCount(): int
    {
        return $this->asTenant(fn (): int => AssessmentMoment::query()->count());
    }

    #[Test]
    public function saving_the_same_final_twice_is_refused_with_a_message_on_the_title(): void
    {
        $title = $this->title(1, SheetMomentKind::Final);

        $this->save(1, $title, '2026-12-01')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(1, $this->momentCount());

        $this->save(1, $title, '2026-12-02')->assertSessionHasErrors([
            'moment_label' => 'Este momento já está consolidado. Para o atualizar, retifique-o no histórico da pauta.',
        ]);
        $this->assertSame(1, $this->momentCount());
    }

    #[Test]
    public function an_annulled_final_no_longer_counts_and_can_be_saved_again(): void
    {
        $title = $this->title(1, SheetMomentKind::Final);
        $this->save(1, $title, '2026-12-01')->assertRedirect();

        $moment = $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->firstOrFail());
        $this->actingAs($this->teacher)
            ->post("/classes/{$this->class()->ulid}/momentos/{$moment->ulid}/anular", ['reason' => 'Guardado por engano.'])
            ->assertSessionHasNoErrors();

        $this->save(1, $title, '2026-12-02')->assertSessionHasNoErrors()->assertRedirect();
    }

    #[Test]
    public function interim_and_custom_titles_and_intervals_are_never_blocked(): void
    {
        $interim = $this->title(1, SheetMomentKind::Interim);

        $this->save(1, $interim, '2026-10-14', ['moment' => 'interim'])->assertSessionHasNoErrors();
        $this->save(1, $interim, '2026-10-15', ['moment' => 'interim'])->assertSessionHasNoErrors();
        $this->save(1, 'Conselho de turma', '2026-11-20')->assertSessionHasNoErrors();
        $this->save(1, 'Conselho de turma', '2026-11-21')->assertSessionHasNoErrors();

        $this->assertSame(4, $this->momentCount());
    }

    #[Test]
    public function the_sheet_page_lists_the_consolidated_titles_and_the_unit_state(): void
    {
        $class = $this->class();
        $first = $this->period(1);
        $second = $this->period(2);
        $title = $this->title(1, SheetMomentKind::Final);

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/{$first->ulid}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('saveDefaults.consolidated_titles', [])
                ->where('saveDefaults.unit_started', true)
                ->where('saveDefaults.final_closes', false)
                ->where('saveDefaults.final_title', $title)
                ->where('saveDefaults.interval_max_ends_on', '2026-12-04')
                ->etc());

        $this->save(1, $title, '2026-12-01')->assertRedirect();

        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/{$first->ulid}")
            ->assertInertia(fn (Assert $page) => $page->where('saveDefaults.consolidated_titles', [$title])->etc());

        // O 2.º Semestre ainda não começou: não há nada para guardar.
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/{$second->ulid}")
            ->assertInertia(fn (Assert $page) => $page->where('saveDefaults.unit_started', false)->etc());
    }

    #[Test]
    public function a_converted_final_is_history_and_does_not_block_saving(): void
    {
        // Uma pauta guardada ANTES da consolidação (sem cabeçalho), convertida pelo comando.
        $title = $this->title(1, SheetMomentKind::Final);
        $this->asTenant(function () use ($title): void {
            app(CaptureEvaluationSheet::class)->capture(
                $this->class(),
                $this->period(1),
                ClassificationScope::Period,
                $title,
                Carbon::parse('2026-12-01'),
                $this->teacher,
                moment: SheetMomentKind::Final,
            );
            app(ConvertLegacyAssessmentRecords::class)->convertOrganization($this->teacher->personalOrganization());
        });
        $this->assertSame(AssessmentMomentOrigin::LegacyConversion, $this->asTenant(fn (): AssessmentMomentOrigin => AssessmentMoment::query()->firstOrFail()->origin));

        $class = $this->class();
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/{$this->period(1)->ulid}")
            ->assertInertia(fn (Assert $page) => $page->where('saveDefaults.consolidated_titles', [])->etc());

        $this->save(1, $title, '2026-12-02')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(2, $this->momentCount());
    }

    #[Test]
    public function saving_and_annulling_show_a_toast_confirmation(): void
    {
        $this->save(1, $this->title(1, SheetMomentKind::Final), '2026-12-01')
            ->assertSessionHas('inertia.flash_data', fn ($flash) => $flash['toast']['type'] === 'success'
                && $flash['toast']['message'] === 'Pauta guardada no histórico.');

        $class = $this->class();
        $current = $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->where('status', 'valid')->firstOrFail());

        $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/momentos/{$current->ulid}/anular", ['reason' => 'Guardado por engano.'])
            ->assertSessionHas('inertia.flash_data', fn ($flash) => str_contains($flash['toast']['message'], 'Momento anulado'));
    }
}
