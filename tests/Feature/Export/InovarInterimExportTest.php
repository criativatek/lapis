<?php

namespace Tests\Feature\Export;

use App\Models\AcademicPeriod;
use App\Models\Domain;
use App\Models\InterimAssessment;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Assessment\CaptureInterimAssessment;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\ContinuousAssessment;
use App\Services\Assessment\CoverageExplanation;
use App\Services\Export\ContinuousResultsSource;
use App\Services\Export\InovarCodeResolver;
use App\Services\Export\InovarExportPreviewBuilder;
use App\Services\Export\InovarTemplateReader;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InovarGridFixture;
use Tests\TestCase;

/**
 * Exportar a partir de uma avaliação intercalar guardada.
 *
 * A FOTOGRAFIA NÃO É A FONTE (product-direction §3.10, 2026-12-21). O que se
 * escreve na grelha é a avaliação contínua até à unidade, tal como está AGORA,
 * com os resultados que já existem da unidade em curso. A fotografia continua
 * guardada e visível — como informação —, mas corrigir uma nota depois dela
 * muda o que se exporta, porque a avaliação contínua é viva.
 *
 * Tudo o resto — a grelha, a correspondência por n.º de processo, o mapeamento
 * exato de domínios, o preenchimento, a fidelidade — é o código que a exportação
 * de fim de período sempre usou, que é o que o último teste daqui defende.
 */
class InovarInterimExportTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        // Dados criados com o relógio fixo, antes do avanço mais abaixo: com o relógio
        // real, o created_at ficaria no futuro quando a data real passasse a do avanço.
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->travelTo(Carbon::parse('2027-06-30 12:00:00'));
        $this->subscribeTo('pro');
    }

    /** The same capability the end-of-period export uses — no new one (§8). */
    private function subscribeTo(?string $plan): void
    {
        OrganizationSubscription::withoutGlobalScope('organization')
            ->where('organization_id', $this->teacher->personalOrganization()->getKey())->delete();

        if ($plan !== null) {
            OrganizationSubscription::withoutGlobalScope('organization')->create([
                'organization_id' => $this->teacher->personalOrganization()->getKey(),
                'plan_id' => Plan::where('key', $plan)->firstOrFail()->getKey(),
                'status' => SubscriptionStatus::Active,
                'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
            ]);
        }

        app(Entitlements::class)->flush();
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

    private function schoolClass(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    private function period(int $sequence = 1): AcademicPeriod
    {
        return $this->asTenant(fn (): AcademicPeriod => $this->schoolClass()
            ->academicYear->periods()->where('sequence', $sequence)->firstOrFail());
    }

    private function capture(string $date = '2026-11-15'): InterimAssessment
    {
        return $this->asTenant(fn (): InterimAssessment => app(CaptureInterimAssessment::class)->capture(
            $this->schoolClass(),
            $this->period(),
            Carbon::parse($date),
            $this->teacher,
            ['name' => 'Avaliação intercalar de novembro'],
        ));
    }

    /** Gives every student a process number and builds a matching grid. */
    private function grid(): string
    {
        return $this->asTenant(function (): string {
            $class = $this->schoolClass();

            $numbers = [];
            $next = 2001;

            foreach ($class->enrollments()->with('student.identity')->orderBy('class_number')->get() as $enrollment) {
                $number = (string) $next++;
                $enrollment->student->identity->update(['school_number' => $number]);
                $numbers[$number] = $enrollment->student->identity->display_name;
            }

            $names = Domain::whereIn('id', $class->profileVersion->domains()->pluck('domain_id'))
                ->orderBy('name')->pluck('name')->all();
            $columns = [];

            foreach ($names as $index => $name) {
                $columns[chr(ord('D') + $index)] = $name;
            }

            return (new InovarGridFixture)->build(['domains' => $columns, 'students' => $numbers]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function preview(InterimAssessment $interim): array
    {
        $path = $this->grid();

        return $this->asTenant(function () use ($path): array {
            $template = app(InovarTemplateReader::class)->read($path);

            return app(InovarExportPreviewBuilder::class)->build(
                $this->schoolClass(),
                $this->period(),
                $template,
            );
        });
    }

    /**
     * @param  array<string, mixed>  $preview
     * @return array<string, string|null>
     */
    private function codes(array $preview): array
    {
        $codes = [];

        foreach ($preview['values'] as $value) {
            $codes[$value['column'].$value['row']] = $value['inovar_code'];
        }

        ksort($codes);

        return $codes;
    }

    // ------------------------------- 1. a fonte é a avaliação contínua viva

    /**
     * @return array<string, string|null>
     */
    private function liveCodes(): array
    {
        return $this->asTenant(function (): array {
            $class = $this->schoolClass();
            $period = $this->period();
            $source = new ContinuousResultsSource(
                $class,
                $period,
                app(ClassResultsCalculator::class),
                app(CoverageExplanation::class),
                app(ContinuousAssessment::class),
                app(InovarCodeResolver::class),
            );
            $codes = [];

            foreach ($source->cells() as $enrollmentId => $byDomain) {
                foreach ($byDomain as $domainId => $cell) {
                    $codes[$enrollmentId.':'.$domainId] = $cell['inovar_code'];
                }
            }

            ksort($codes);

            return $codes;
        });
    }

    /**
     * @param  array<string, mixed>  $preview
     * @return array<string, string|null>
     */
    private function previewByCell(array $preview): array
    {
        $codes = [];

        foreach ($preview['values'] as $value) {
            $codes[$value['enrollment_id'].':'.$value['domain_id']] = $value['inovar_code'];
        }

        ksort($codes);

        return $codes;
    }

    #[Test]
    public function the_mentions_follow_the_live_continuous_assessment_and_not_the_photograph(): void
    {
        $interim = $this->capture();
        $photograph = $interim->snapshot;
        $before = $this->codes($this->preview($interim));

        $this->assertNotEmpty(array_filter($before));

        // Depois da fotografia, todas as notas corrigidas em baixa.
        $this->asTenant(function (): void {
            StudentItemScore::query()->where('result_state', 'assessed')->update(['points_earned' => 0]);
        });

        $after = $this->preview($interim);

        // A exportação seguiu a leitura viva…
        $this->assertNotSame($before, $this->codes($after));
        $live = $this->liveCodes();

        foreach ($this->previewByCell($after) as $cell => $code) {
            $this->assertSame($live[$cell] ?? null, $code);
        }

        // …e a fotografia ficou exatamente como estava: só informação.
        $again = $this->asTenant(fn (): InterimAssessment => InterimAssessment::findOrFail($interim->id));
        // A fotografia fica igual; o MySQL reordena as chaves de um JSON, por isso compara-se sem ordem.
        $this->assertSame($this->sortedKeys($photograph), $this->sortedKeys($again->snapshot));
        $this->assertTrue($again->isIntact());
    }

    #[Test]
    public function the_inovar_code_is_the_one_the_band_carries_now(): void
    {
        $interim = $this->capture();

        $this->asTenant(function (): void {
            Scale::where('name', 'Escala 1 a 5')->firstOrFail()
                ->levels()->update(['inovar_code' => 'MB']);
        });

        $codes = array_unique(array_filter($this->codes($this->preview($interim))));

        $this->assertSame(['MB'], array_values($codes));
    }

    #[Test]
    public function the_preview_says_what_is_being_exported(): void
    {
        $interim = $this->capture();
        $preview = $this->preview($interim);

        $this->assertSame('continuous_assessment', $preview['source']['reading']['kind']);
        $this->assertStringContainsString('avaliação contínua até ao 1.º Semestre', $preview['source']['reading']['statement']);
        // Já não há uma data de fotografia: a leitura é a de hoje.
        $this->assertNull($preview['source']['reference_label']);
    }

    #[Test]
    public function the_screen_explains_that_the_photograph_is_not_the_source(): void
    {
        $interim = $this->capture();
        $class = $this->schoolClass();
        $path = $this->grid();

        $response = $this->actingAs($this->teacher)->post(
            "/classes/{$class->ulid}/exports/inovar/{$this->period()->ulid}?intercalar={$interim->ulid}",
            ['template' => UploadedFile::fake()->createWithContent('grelha.xls', (string) file_get_contents($path))],
        );

        $response->assertOk()->assertInertia(fn ($page) => $page
            ->where('interim.name', 'Avaliação intercalar de novembro')
            ->where('preview.source.reading.kind', 'continuous_assessment'));
    }

    // ---------------------------------------- 2. o N.º de processo é vivo

    #[Test]
    public function the_process_number_comes_from_today_and_not_from_the_snapshot(): void
    {
        $interim = $this->capture();

        // Nothing about identifiers is frozen: the school's own numbering is a
        // live fact, and the snapshot deliberately does not copy it (§12).
        $this->assertArrayNotHasKey('school_number', $interim->snapshot['students'][0]);
        $this->assertArrayNotHasKey('process_number', $interim->snapshot['students'][0]);

        $preview = $this->preview($interim);

        $this->assertGreaterThan(0, $preview['summary']['matched_students']);
    }

    #[Test]
    public function a_missing_process_number_no_longer_blocks_the_export(): void
    {
        $interim = $this->capture();

        // The photograph stays perfectly valid.
        $this->assertTrue($interim->isIntact());
        $this->assertNotEmpty($interim->snapshot['students']);

        $path = $this->grid();

        $this->asTenant(function (): void {
            $class = $this->schoolClass();
            $enrollment = $class->enrollments()->with('student.identity')->orderBy('class_number')->first();
            $enrollment->student->identity->update(['school_number' => null]);
        });

        $preview = $this->asTenant(function () use ($path): array {
            $template = app(InovarTemplateReader::class)->read($path);

            return app(InovarExportPreviewBuilder::class)->build(
                $this->schoolClass(),
                $this->period(),
                $template,
            );
        });

        // O N.º de processo deixou de ser requisito: é um sinal forte quando
        // existe dos dois lados, e a sua ausência de um deles não penaliza —
        // o nome do aluno responde à mesma pergunta (§29).
        $this->assertSame([], $preview['summary']['blocking_errors']);

        // E o aluno a quem o número foi retirado continua correspondido, agora
        // pelo primeiro e último nome.
        $this->assertGreaterThan(0, $preview['summary']['matched_students']);
        $this->assertSame(0, $preview['summary']['students_needing_teacher']);
    }

    // ------------------------------------------------ 3. os entitlements

    #[Test]
    public function a_pro_teacher_can_reach_the_interim_export(): void
    {
        $interim = $this->capture();
        $class = $this->schoolClass();

        $this->actingAs($this->teacher)
            ->get("/classes/{$class->ulid}/exports/inovar/{$this->period()->ulid}?intercalar={$interim->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('exports/Inovar')
                ->where('interim.name', 'Avaliação intercalar de novembro')
                ->where('interim.reference_date_label', '15/11/2026'));
    }

    #[Test]
    public function an_institutional_teacher_can_too(): void
    {
        $interim = $this->capture();
        $class = $this->schoolClass();
        $this->subscribeTo('institutional');

        $this->actingAs($this->teacher)
            ->get("/classes/{$class->ulid}/exports/inovar/{$this->period()->ulid}?intercalar={$interim->ulid}")
            ->assertOk();
    }

    #[Test]
    public function the_base_plan_cannot_export_a_kept_moment_either(): void
    {
        $interim = $this->capture();
        $class = $this->schoolClass();
        $this->subscribeTo('base');

        // The SAME capability gates both exports. Nothing new was invented for
        // this one, so nothing new can be forgotten (§8).
        $this->actingAs($this->teacher)
            ->get("/classes/{$class->ulid}/exports/inovar/{$this->period()->ulid}?intercalar={$interim->ulid}")
            ->assertForbidden();
    }

    #[Test]
    public function keeping_and_reading_a_moment_stays_available_on_the_base_plan(): void
    {
        $interim = $this->capture();
        $class = $this->schoolClass();
        $this->subscribeTo('base');

        // Only the export is Pro. The photograph itself, and reading it, are
        // part of having results at all (§42 of the earlier decision).
        $this->actingAs($this->teacher)
            ->get("/classes/{$class->ulid}/avaliacoes-intercalares/{$interim->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('canExportToInovar', false));
    }

    #[Test]
    public function the_end_of_period_export_still_reports_no_interim(): void
    {
        $class = $this->schoolClass();

        // The same three endpoints, unchanged for the export a school already
        // does — only the source differs (§9).
        $this->actingAs($this->teacher)
            ->get("/classes/{$class->ulid}/exports/inovar/{$this->period()->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('interim', null));
    }

    #[Test]
    public function a_moment_kept_for_another_class_cannot_be_exported_through_this_one(): void
    {
        $interim = $this->capture();

        $otherClass = $this->asTenant(function (): SchoolClass {
            $class = $this->schoolClass();

            return SchoolClass::create([
                'academic_year_id' => $class->academic_year_id,
                'subject_id' => $class->subject_id,
                'label' => '7.º C',
                'grade_level' => '7.º',
                'status' => 'active',
            ]);
        });

        // A ULID is not a key to everything: the class policy stops a teacher
        // at a class they do not teach.
        $this->actingAs($this->teacher)
            ->get("/classes/{$otherClass->ulid}/exports/inovar/{$this->period()->ulid}?intercalar={$interim->ulid}")
            ->assertForbidden();
    }

    #[Test]
    public function another_organization_cannot_export_this_moment(): void
    {
        $interim = $this->capture();
        $class = $this->schoolClass();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->get("/classes/{$class->ulid}/exports/inovar/{$this->period()->ulid}?intercalar={$interim->ulid}")
            ->assertNotFound();
    }

    // ------------------------------------------------------- 4. a escala viva

    #[Test]
    public function a_scale_whose_bands_have_no_correspondence_refuses_to_export(): void
    {
        $interim = $this->capture();

        $this->asTenant(function (): void {
            Scale::where('name', 'Escala 1 a 5')->firstOrFail()->levels()->update(['inovar_code' => null]);
        });

        $preview = $this->preview($interim);

        $this->assertNotEmpty($preview['summary']['blocking_errors']);
        $this->assertStringContainsString('correspondência INOVAR', implode(' ', $preview['summary']['blocking_errors']));
    }

    /**
     * @param  array<mixed>|null  $value
     * @return array<mixed>|null
     */
    private function sortedKeys(?array $value): ?array
    {
        if ($value === null) {
            return null;
        }

        ksort($value);

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->sortedKeys($item);
            }
        }

        return $value;
    }
}
