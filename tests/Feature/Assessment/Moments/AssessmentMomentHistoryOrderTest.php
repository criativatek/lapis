<?php

namespace Tests\Feature\Assessment\Moments;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O histórico apresenta os momentos pela DATA DE REFERÊNCIA da avaliação, da
 * mais recente para a mais antiga, e não pelo instante da gravação; a
 * cronologia das retificações dentro de cada momento não muda (0.214.1).
 *
 * O relógio fixa-se ANTES de qualquer dado.
 */
class AssessmentMomentHistoryOrderTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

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

    private function period(): AcademicPeriod
    {
        return $this->asTenant(fn (): AcademicPeriod => $this->class()->academicYear->periods()->where('sequence', 1)->firstOrFail());
    }

    /** Guarda um momento personalizado com a data de referência dada. */
    private function save(string $title, string $date): void
    {
        $class = $this->class();

        $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/pauta-avaliacao/{$this->period()->ulid}/guardar", [
            'moment_label' => $title,
            'effective_at' => $date,
            'scope' => 'period',
        ])->assertRedirect();
    }

    private function moment(string $title): AssessmentMoment
    {
        return $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->where('label', $title)->orderByDesc('version')->firstOrFail());
    }

    private function correctAScore(int $points): void
    {
        $this->asTenant(fn (): int => StudentItemScore::query()
            ->where('result_state', 'assessed')->orderBy('id')->firstOrFail()->update(['points_earned' => $points]));
    }

    private function rectify(string $title): TestResponse
    {
        $class = $this->class();
        $moment = $this->moment($title);

        return $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/momentos/{$moment->ulid}/retificar", ['reason' => 'Corrigi uma nota lançada.']);
    }

    private function annul(string $title): TestResponse
    {
        $class = $this->class();
        $moment = $this->moment($title);

        return $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/momentos/{$moment->ulid}/anular", ['reason' => 'Guardado por engano, não vale.']);
    }

    /** @return list<array{string, list<int>}> o título da versão em vigor de cada cadeia e as versões, pela ordem apresentada */
    private function chains(): array
    {
        $class = $this->class();
        $response = $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/historico");
        $response->assertOk();

        return array_map(
            fn (array $chain): array => [$chain['versions'][0]['title'], array_column($chain['versions'], 'version')],
            $response->viewData('page')['props']['moments'],
        );
    }

    /** @return list<string> */
    private function titles(): array
    {
        return array_column($this->chains(), 0);
    }

    #[Test]
    public function moments_saved_out_of_order_appear_by_reference_date_most_recent_first(): void
    {
        $this->save('Teste A', '2026-10-20');
        $this->travelTo(now()->addMinute());
        $this->save('Teste B', '2026-11-10');
        $this->travelTo(now()->addMinute());
        $this->save('Teste C', '2026-09-30');

        // Pelo instante da gravação seria C, B, A.
        $this->assertSame(['Teste B', 'Teste A', 'Teste C'], $this->titles());
    }

    #[Test]
    public function rectifying_an_old_moment_does_not_move_it_to_the_top(): void
    {
        $this->save('Teste A', '2026-10-20');
        $this->travelTo(now()->addMinute());
        $this->save('Teste B', '2026-11-10');
        $this->travelTo(now()->addMinute());
        $this->save('Teste C', '2026-09-30');
        $before = $this->titles();

        $this->travelTo(now()->addDay());
        $this->correctAScore(1);
        $this->rectify('Teste C')->assertSessionHasNoErrors();

        $this->assertSame($before, $this->titles());
        $this->assertSame(['Teste C', [2, 1]], $this->chains()[2]);
    }

    #[Test]
    public function the_order_inside_a_chain_is_unchanged_the_valid_version_first_then_the_older_ones(): void
    {
        $this->save('Teste A', '2026-10-20');

        foreach ([1, 2] as $points) {
            $this->travelTo(now()->addDay());
            $this->correctAScore($points);
            $this->rectify('Teste A')->assertSessionHasNoErrors();
        }

        $this->assertSame([['Teste A', [3, 2, 1]]], $this->chains());
    }

    #[Test]
    public function a_tie_on_the_reference_date_breaks_by_confirmation_then_by_id(): void
    {
        $this->save('Teste A', '2026-11-10');
        // Mesmo instante de confirmação: desempata o id (o mais recente primeiro).
        $this->save('Teste B', '2026-11-10');
        $this->travelTo(now()->addHour());
        // Confirmado depois: vem antes dos dois, com a mesma data.
        $this->save('Teste C', '2026-11-10');
        $this->save('Teste D', '2026-10-01');

        $this->assertSame(['Teste C', 'Teste B', 'Teste A', 'Teste D'], $this->titles());
    }

    #[Test]
    public function an_annulled_chain_is_placed_by_its_own_reference_date(): void
    {
        $this->save('Teste A', '2026-10-20');
        $this->travelTo(now()->addMinute());
        $this->save('Teste B', '2026-11-10');
        $this->travelTo(now()->addMinute());
        $this->save('Teste C', '2026-09-30');

        $this->travelTo(now()->addDay());
        $this->annul('Teste B')->assertSessionHasNoErrors();

        // A anulada não salta para o topo por ter sido mexida agora.
        $this->assertSame(['Teste B', 'Teste A', 'Teste C'], $this->titles());

        $this->annul('Teste A')->assertSessionHasNoErrors();
        $this->assertSame(['Teste B', 'Teste A', 'Teste C'], $this->titles());
    }
}
