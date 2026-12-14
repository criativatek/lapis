<?php

namespace Tests\Feature\Interventions;

use App\Models\Enrollment;
use App\Models\EvaluationAdaptationCode;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Organization;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\User;
use App\Services\Interventions\AssessmentAdaptations;
use App\Support\Interventions\AdaptationValidity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Classes\ClassAccessTestCase;
use ZipArchive;

/**
 * EE06/EE07 — preparar e avaliar um elemento numa turma com adaptações diferentes: a leitura
 * por adaptação para a data do formulário, a folha de preparação, o marcador da grelha, a
 * contagem do Painel e a leitura «Desde o início desta medida». Uma só regra de vigência
 * (AdaptationValidity) e nada disto fora de onde foi pedido.
 */
class ElementAdaptationsTest extends ClassAccessTestCase
{
    private const HOW = 'COMO-SE-AVALIA-ESTE-ALUNO';

    private const EXPECTED = 'O-QUE-SE-ESPERA-DESTE-ALUNO';

    private Instrument $instrument;

    /** @var list<int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->instrument = $this->asTenant(function (): Instrument {
            $instrument = $this->class->instruments()->orderBy('id')->firstOrFail();
            $instrument->forceFill(['applied_on' => '2026-12-10'])->save();

            return $instrument;
        });
        $this->ids = $this->asTenant(fn (): array => $this->class->enrollments()->orderBy('class_number')->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    /**
     * @param  list<int>  $enrollmentIds
     * @param  array<string, mixed>  $attributes
     */
    private function measure(array $enrollmentIds, array $attributes = []): Intervention
    {
        return $this->asTenant(function () use ($enrollmentIds, $attributes): Intervention {
            $intervention = new Intervention;
            $intervention->forceFill($attributes + [
                'class_id' => $this->class->id,
                'enrollment_id' => count($enrollmentIds) === 1 ? $enrollmentIds[0] : null,
                'target_type' => match (count($enrollmentIds)) {
                    0 => InterventionTargetType::SchoolClass, 1 => InterventionTargetType::Student, default => InterventionTargetType::Group,
                },
                'intervention_type' => InterventionType::ExtraTime,
                'domain_relation' => InterventionDomainRelation::None,
                'title' => 'Título reservado',
                'description' => 'Descrição reservada',
                'motive_label' => 'Motivo reservado',
                'objective' => 'Objetivo reservado',
                'description_source' => InterventionDescriptionSource::Manual,
                'status' => InterventionStatus::InProgress,
                'started_on' => '2026-11-01',
                'available_for_reports' => true,
                'evaluation_adaptation_code' => EvaluationAdaptationCode::ExtraTime,
                'created_by' => $this->teacher->id,
            ])->save();
            $intervention->participants()->sync($enrollmentIds);

            return $intervention;
        });
    }

    private function curricular(int $enrollmentId): Intervention
    {
        return $this->measure([$enrollmentId], [
            'evaluation_adaptation_code' => null,
            'intervention_type' => InterventionType::NonSignificantCurricularAdaptation,
            'support_measure_code' => SupportMeasureCode::NonSignificantCurricularAdaptation,
            'support_measure_level' => SupportMeasureLevel::Selective,
            'curricular_assessment' => self::HOW,
            'curricular_expectations' => self::EXPECTED,
        ]);
    }

    private function nameOf(int $enrollmentId): string
    {
        return $this->asTenant(fn (): string => (string) Enrollment::findOrFail($enrollmentId)->student->identity->display_name);
    }

    /**
     * @param  array<string, string>  $query
     */
    private function onDate(string $date, ?User $as = null, array $query = []): TestResponse
    {
        return $this->as($as ?? $this->teacher)->getJson(route('instruments.adaptations', [$this->class->ulid, 'data' => $date, ...$query], false));
    }

    /**
     * @return array<string, mixed>
     */
    private function props(string $route, ?User $as = null, array $query = []): array
    {
        $response = $this->as($as ?? $this->teacher)->get(route($route, [$this->instrument->ulid, ...$query], false))->assertOk();

        return AssertableInertia::fromTestResponse($response)->toArray()['props'];
    }

    #[Test]
    public function the_reading_for_the_chosen_date_is_grouped_by_adaptation_before_anything_is_saved(): void
    {
        [$one, $two, $three] = $this->ids;
        $this->measure([$one, $two], ['evaluation_adaptation_code' => EvaluationAdaptationCode::StatementReading]);
        $this->measure([$one]);
        $this->measure([], ['evaluation_adaptation_code' => EvaluationAdaptationCode::SeparateRoom]);
        $this->curricular($three);

        $before = $this->snapshot();
        $reading = $this->onDate('2026-12-20')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('adaptations');

        $this->assertSame('2026-12-20', $reading['on']);
        $this->assertSame(3, $reading['count']);
        $byLabel = collect($reading['by_adaptation'])->keyBy('label');
        $this->assertSame([$this->nameOf($one), $this->nameOf($two)], array_column($byLabel['Leitura de enunciados']['students'], 'name'));
        $this->assertSame('art. 28.º, n.º 2, al. g)', $byLabel['Leitura de enunciados']['reference']);
        // A da turma inteira vem uma vez, sem alunos; a curricular vem no fim, com «Como se avalia».
        $this->assertCount(1, collect($reading['by_adaptation'])->where('class_wide', true));
        $this->assertSame([], collect($reading['by_adaptation'])->firstWhere('class_wide', true)['students']);
        $last = collect($reading['by_adaptation'])->last();
        $this->assertTrue($last['curricular']);
        $this->assertSame([self::HOW], $last['students'][0]['how']);

        // Só o «Como se avalia»: nunca o resto do bloco nem o texto da medida.
        $encoded = (string) json_encode($reading, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString(self::EXPECTED, $encoded);
        $this->assertStringNotContainsString('reservad', $encoded);
        $this->assertSame($before, $this->snapshot(), 'Ler não escreve nada.');
    }

    #[Test]
    public function changing_the_date_changes_who_is_listed(): void
    {
        $this->measure([$this->ids[0]], ['started_on' => '2026-12-01', 'expected_end_on' => '2027-01-31']);

        $this->assertNull($this->onDate('2026-11-30')->json('adaptations'));
        $this->assertSame(1, $this->onDate('2026-12-01')->json('adaptations.count'));
        $this->assertSame(1, $this->onDate('2027-01-31')->json('adaptations.count'));
        $this->assertNull($this->onDate('2027-02-01')->json('adaptations'));
        $this->onDate('amanhã')->assertUnprocessable();
    }

    #[Test]
    public function a_student_enrolled_after_the_date_is_not_listed_because_the_element_does_not_apply_to_them(): void
    {
        $this->measure([$this->ids[0]]);
        $this->asTenant(fn () => Enrollment::findOrFail($this->ids[0])->forceFill(['enrolled_on' => '2026-12-12'])->save());

        $this->assertNull($this->onDate('2026-12-10')->json('adaptations'));
        $this->assertSame(1, $this->onDate('2026-12-12')->json('adaptations.count'));
    }

    #[Test]
    public function only_who_assesses_the_class_asks_for_a_date_and_the_element_must_be_of_that_class(): void
    {
        $this->measure([$this->ids[0]]);
        $this->onDate('2026-12-10', $this->observer)->assertForbidden();
        $this->onDate('2026-12-10', $this->coTeacher)->assertOk();

        $foreign = $this->asTenant(fn (): Instrument => Instrument::query()->where('class_id', '!=', $this->class->id)->first()
            ?? Instrument::factory()->recycle($this->teacher->personalOrganization())->create());
        $this->onDate('2026-12-10', query: ['elemento' => $foreign->ulid])->assertNotFound();

        $stranger = User::factory()->create();
        $this->subscribeOrganizationTo($stranger->personalOrganization(), 'pro');
        $this->actingAs($stranger)->withSession(['organization_id' => $stranger->personalOrganization()->id])
            ->getJson(route('instruments.adaptations', [$this->class->ulid, 'data' => '2026-12-10'], false))->assertNotFound();
    }

    #[Test]
    public function the_head_of_an_institution_who_does_not_teach_the_class_reads_nothing(): void
    {
        $measure = $this->measure([$this->ids[0]]);
        $head = User::factory()->create();
        $organization = $this->teacher->personalOrganization();
        $organization->members()->attach($head, ['joined_at' => now()]);
        Organization::query()->whereKey($organization->id)->update(['type' => 'institutional', 'owner_id' => $head->id]);

        $as = fn (): static => $this->actingAs($head)->withSession(['organization_id' => $organization->id]);

        $as()->getJson(route('instruments.adaptations', [$this->class->ulid, 'data' => '2026-12-10'], false))->assertForbidden();
        $as()->get(route('instruments.show', $this->instrument->ulid, false))->assertForbidden();
        $as()->get(route('instruments.preparation-sheet', $this->instrument->ulid, false))->assertForbidden();
        $as()->getJson(route('interventions.since-start', $measure->ulid, false))->assertForbidden();
    }

    #[Test]
    public function the_grid_marks_only_the_students_with_their_own_adaptations_and_changes_nothing_else(): void
    {
        [$one, $two, $three] = $this->ids;
        $plain = $this->props('instruments.show');
        $this->assertArrayNotHasKey('adaptations', $plain['students'][0]);

        $this->measure([$one, $two], ['evaluation_adaptation_code' => EvaluationAdaptationCode::StatementReading]);
        $this->measure([], ['evaluation_adaptation_code' => EvaluationAdaptationCode::SeparateRoom]);
        $this->curricular($three);

        $marked = $this->props('instruments.show');
        $rows = collect($marked['students'])->keyBy('enrollment_id');
        $this->assertSame([['label' => 'Leitura de enunciados', 'reference' => 'art. 28.º, n.º 2, al. g)', 'how' => []]], $rows[$one]['adaptations']);
        $this->assertSame([self::HOW], $rows[$three]['adaptations'][0]['how']);
        // A da turma inteira não marca ninguém.
        $this->assertCount(3, $rows->filter(fn (array $row): bool => isset($row['adaptations'])));

        // Nunca entra em nenhum cálculo: as células e as classificações ficam iguais.
        $this->assertSame($plain['official'], $marked['official']);
        $this->assertSame($plain['scores'], $marked['scores']);

        $this->assertArrayHasKey('adaptations', collect($this->props('instruments.show', $this->observer)['students'])->keyBy('enrollment_id')[$one]);
    }

    #[Test]
    public function the_preparation_sheet_carries_how_it_is_assessed_only_when_asked(): void
    {
        $this->curricular($this->ids[0]);
        $sheet = $this->props('instruments.preparation-sheet');
        $this->assertTrue($sheet['has_how']);
        $this->assertFalse($sheet['with_how']);
        $this->assertTrue($sheet['can_print']);
        $this->assertSame(['number', 'name', 'how'], array_keys($sheet['adaptations'][0]['students'][0]));
        $this->assertStringNotContainsString(self::HOW, (string) json_encode($sheet));

        $this->assertStringContainsString(self::HOW, (string) json_encode($this->props('instruments.preparation-sheet', query: ['como' => '1'])));
        $this->assertFalse($this->props('instruments.preparation-sheet', $this->observer)['can_print']);
    }

    #[Test]
    public function a_draft_has_a_sheet_and_a_cancelled_element_does_not(): void
    {
        $this->measure([$this->ids[0]]);
        $this->asTenant(fn () => $this->instrument->forceFill(['status' => InstrumentStatus::Draft])->save());
        $this->assertCount(1, $this->props('instruments.preparation-sheet')['adaptations']);

        $this->asTenant(fn () => $this->instrument->forceFill(['status' => InstrumentStatus::Cancelled])->save());
        $this->as($this->teacher)->get(route('instruments.preparation-sheet', $this->instrument->ulid, false))->assertNotFound();
    }

    /** A contagem do Painel, as duas formas da regra e a leitura completa dizem sempre o mesmo. */
    #[Test]
    public function one_rule_of_validity_for_the_count_the_reading_and_the_measure(): void
    {
        [$one, $two, $three, $four, $five] = $this->ids;
        $measures = [
            $this->measure([$one], ['started_on' => '2026-12-12']),
            $this->measure([$two], ['expected_end_on' => '2026-12-11']),
            $this->measure([$three], ['status' => InterventionStatus::Suspended]),
            $this->measure([$four, $five], ['status' => InterventionStatus::New, 'started_on' => '2026-12-11', 'expected_end_on' => '2026-12-12']),
            $this->curricular($five),
            $this->measure([], ['started_on' => '2026-12-13']),
        ];
        // Uma linha antiga, sem participantes na tabela de ligação.
        $legacy = $this->measure([$one], ['started_on' => '2026-12-09', 'expected_end_on' => '2026-12-09']);
        $this->asTenant(fn () => $legacy->participants()->detach());
        $measures[] = $legacy;

        $this->asTenant(function () use ($measures): void {
            $service = app(AssessmentAdaptations::class);
            $elements = collect(['2026-10-01', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13'])->map(fn (string $day): Instrument => Instrument::factory()->recycle($this->teacher->personalOrganization())->create([
                'class_id' => $this->class->id, 'academic_period_id' => $this->instrument->academic_period_id, 'applied_on' => $day, 'status' => InstrumentStatus::Prepared->value,
            ]));
            $collection = Instrument::query()->whereKey($elements->pluck('id')->all())->with('schoolClass')->get();

            DB::enableQueryLog();
            DB::flushQueryLog();
            $counts = $service->countsForElements($collection);
            $this->assertCount(1, DB::getQueryLog(), 'Uma consulta para todos os elementos.');
            DB::flushQueryLog();
            $this->assertSame([], $service->countsForElements($collection->take(0)));
            $this->assertCount(0, DB::getQueryLog(), 'Sem elementos não há consulta.');
            DB::disableQueryLog();

            foreach ($collection as $element) {
                $reading = $service->forElement($this->class, $element->applied_on);
                $expected = $reading['count'] === 0 && $reading['class_wide'] === [] ? null : ['students' => $reading['count'], 'class_wide' => $reading['class_wide'] !== []];
                $this->assertSame($expected, $counts[$element->id] ?? null, $element->applied_on->toDateString());

                foreach ($measures as $measure) {
                    $query = Intervention::query()->whereKey($measure->id);
                    AdaptationValidity::constrain($query, $element->applied_on);
                    $holds = AdaptationValidity::holds($measure->refresh(), $element->applied_on);
                    $this->assertSame($query->exists(), $holds);
                    $this->assertSame($holds, $service->elementsUnder($measure, $this->class, Carbon::parse('2026-12-31'))->contains($element));
                }
            }

            // E os números à mão, para as três leituras não poderem estar erradas em conjunto.
            $this->assertEquals([
                '2026-12-09' => [3, false], '2026-12-10' => [2, false], '2026-12-11' => [3, false], '2026-12-12' => [3, false], '2026-12-13' => [2, true],
            ], $collection->whereIn('id', array_keys($counts))->mapWithKeys(fn (Instrument $element): array => [
                $element->applied_on->toDateString() => [$counts[$element->id]['students'], $counts[$element->id]['class_wide']],
            ])->all());
        });
    }

    #[Test]
    public function since_the_start_lists_the_elements_the_measure_covered_with_the_cell_of_the_grid(): void
    {
        $measure = $this->measure([$this->ids[0]], ['started_on' => '2026-12-01']);
        $reading = $this->as($this->teacher)->getJson(route('interventions.since-start', $measure->ulid, false))->assertOk()->json();
        $official = $this->props('instruments.show')['official']['students'][$this->ids[0]];

        $this->assertTrue($reading['reads_results']);
        $this->assertNull($reading['sessions']);
        $this->assertSame([$this->instrument->title], array_column($reading['elements'], 'title'));
        $this->assertSame($official['global']['value'], $reading['elements'][0]['results'][0]['value']);
        $this->assertSame($official['status_label'], $reading['elements'][0]['results'][0]['status_label']);
        $this->assertNull($reading['elements'][0]['results'][0]['name']);

        // A ligação só existe numa adaptação aberta que nomeia alunos.
        $this->measure([$this->ids[1]], ['evaluation_adaptation_code' => null, 'intervention_type' => InterventionType::TutorialSupport]);
        $this->measure([]);
        $this->measure([$this->ids[2]], ['status' => InterventionStatus::Suspended]);
        $response = $this->as($this->teacher)->get(route('interventions.show', $this->class->ulid, false))->assertOk();
        $links = collect(AssertableInertia::fromTestResponse($response)->toArray()['props']['interventions'])->pluck('since_start_href')->filter();
        $this->assertSame([route('interventions.since-start', $measure->ulid)], $links->values()->all());
    }

    #[Test]
    public function in_a_group_measure_each_student_is_named_with_their_own_result(): void
    {
        $measure = $this->measure([$this->ids[0], $this->ids[1]], ['started_on' => '2026-12-01']);
        $results = $this->as($this->observer)->getJson(route('interventions.since-start', $measure->ulid, false))->assertOk()->json('elements.0.results');

        $this->assertEqualsCanonicalizing([$this->nameOf($this->ids[0]), $this->nameOf($this->ids[1])], array_column($results, 'name'));
    }

    /** Onde nunca aparece: a grelha imprimível, as exportações, a Pauta, o pacote de reunião, o Mapa e a pesquisa. */
    #[Test]
    public function the_adaptations_never_reach_the_documents_of_the_class(): void
    {
        $this->measure([$this->ids[0]], ['evaluation_adaptation_code' => EvaluationAdaptationCode::StatementReading]);
        $this->curricular($this->ids[1]);
        $period = $this->asTenant(fn () => $this->class->academicYear->periods()->where('sequence', 1)->firstOrFail());
        $element = $this->instrument->ulid;

        $pages = [
            route('instruments.grid-document', $element, false), route('instruments.grid', $element, false), route('instruments.grid.results', $element, false),
            route('instruments.results', $element, false), route('instruments.results.report', $element, false), route('instruments.index', [], false),
            route('assessments.show', $element, false), route('assessments.index', [], false),
            '/classes/'.$this->class->ulid.'/pauta-avaliacao', route('evaluation-sheets.meeting-package', [$this->class->ulid, $period->ulid], false),
            route('help.search', ['q' => 'leitura de enunciados'], false), route('lessons.search', ['q' => 'COMO-SE'], false),
        ];

        foreach ($pages as $page) {
            $response = $this->as($this->teacher)->get($page);
            $this->assertSame(200, $response->getStatusCode(), $page);
            $text = $this->textOf($response);
            $this->assertStringNotContainsString(self::HOW, $text, $page);
            $this->assertStringNotContainsString('al. g)', $text, $page);
            $this->assertStringNotContainsString('daptações à avaliação', $text, $page);
        }

        // O Mapa leva as designações, como sempre; nunca «Como se avalia».
        $map = $this->as($this->teacher)->get(route('reports.measures-map.show', [$this->class->ulid, 'adaptacoes' => '1'], false))->assertOk();
        $this->assertStringContainsString('Leitura de enunciados', $this->textOf($map));
        $this->assertStringNotContainsString(self::HOW, $this->textOf($map));
    }

    /** Quem lê isto é uma lista fechada: um leitor novo falha aqui e tem de ser decidido. */
    #[Test]
    public function the_readers_of_the_element_reading_are_a_closed_list_without_ai_nor_documents(): void
    {
        $readers = [];

        foreach (File::allFiles(app_path()) as $file) {
            $source = (string) file_get_contents($file->getPathname());
            $path = str_replace('\\', '/', $file->getRelativePathname());

            if (preg_match('/ElementAdaptations|SinceMeasureStarted|->forElement\(\$class|assessmentFor\(|countsForElements/', $source) === 1) {
                $readers[] = $path;
            }

            if (preg_match('#/Ai/|AiContext|Support/Privacy|Reporting/ClassDocuments|/Mail/|/Notifications/#', $path) === 1) {
                $this->assertDoesNotMatchRegularExpression('/ElementAdaptations|SinceMeasureStarted|CurricularAdaptationContent|curricular_assessment/', $source, $path);
            }
        }

        $this->assertEqualsCanonicalizing([
            'Http/Controllers/InstrumentAdaptationsController.php',
            'Http/Controllers/InstrumentController.php',
            'Http/Controllers/MeasureMonitoringController.php',
            'Services/Dashboard/UpcomingEvents.php',
            'Services/Interventions/AssessmentAdaptations.php',
            'Services/Interventions/ElementAdaptations.php',
            'Services/Interventions/SinceMeasureStarted.php',
            'Support/Interventions/CurricularAdaptationContent.php',
        ], $readers);
    }

    private function textOf(TestResponse $response): string
    {
        $base = $response->baseResponse;
        $content = method_exists($base, 'getFile') ? (string) file_get_contents($base->getFile()->getPathname()) : (string) ($response->getContent() ?: $response->streamedContent());

        if (! str_starts_with($content, 'PK')) {
            // O JSON da página vem com os acentos em \\uXXXX.
            return (string) preg_replace_callback('/\\\\u([0-9a-f]{4})/i', fn (array $match): string => mb_chr((int) hexdec($match[1])), html_entity_decode($content));
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'lapis-ee06');
        file_put_contents($path, $content);
        $zip = new ZipArchive;
        $zip->open($path);
        $text = '';

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $text .= $zip->getFromIndex($index);
        }

        $zip->close();
        unlink($path);

        return $text;
    }
}
