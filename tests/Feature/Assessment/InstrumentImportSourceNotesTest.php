<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\Instrument;
use App\Models\InstrumentType;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\InstrumentBuilder;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A página de criar já não leva as notas das questões das fontes de importação: leva só
 * `has_criterion_note` e a ulid de cada questão, e o texto lê-se ao importar
 * (instruments.create.source-notes). Com notas de 10 000 caracteres e todas as fontes da
 * disciplina, a página chegava a vários megabytes.
 */
class InstrumentImportSourceNotesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * O teto do tamanho das fontes de importação na página de criar, para 10 fontes de 20 questões
     * com uma nota de 10 000 caracteres em cada questão. Sem notas, a medição dá ~32 KB; com as
     * notas na página, eram ~1,9 MB em ASCII e ~6,7 MB em texto português. Se este teste falhar, o
     * texto das notas (ou outra coisa do mesmo tamanho) voltou para a página.
     */
    private const IMPORTABLE_PROP_MAX_BYTES = 64 * 1024;

    protected User $user;

    protected Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->organization = $this->user->personalOrganization();
    }

    protected function inTenant(callable $callback, ?Organization $organization = null): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization ?? $this->organization, $callback);
    }

    protected function makeClass(Subject $subject, ?User $teacher = null, ?Organization $organization = null): SchoolClass
    {
        $organization ??= $this->organization;
        $year = AcademicYear::factory()->recycle($organization)->create();
        $class = SchoolClass::factory()->recycle($organization)->create([
            'academic_year_id' => $year->id,
            'subject_id' => $subject->id,
        ]);

        if ($teacher !== null) {
            $class->teachers()->attach($teacher, ['role' => 'owner']);
        }

        return $class;
    }

    /**
     * @param  list<array{code: string, points_possible: float|int, criterion_note?: string}>  $items
     */
    protected function makeInstrument(SchoolClass $class, array $items, ?Organization $organization = null): Instrument
    {
        $period = AcademicPeriod::where('academic_year_id', $class->academic_year_id)->first()
            ?? AcademicPeriod::factory()->recycle($organization ?? $this->organization)->for($class->academicYear)->create();

        return app(InstrumentBuilder::class)->create($class, [
            'academic_period_id' => $period->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => 'Teste original',
            'applied_on' => '2026-10-15',
            'status' => 'prepared',
            'counts_toward_classification' => true,
            'purpose' => 'summative',
            'total_points' => 100,
        ], $items);
    }

    protected function notesUrl(SchoolClass $class, Instrument $source): string
    {
        return "/classes/{$class->ulid}/instruments/create/sources/{$source->ulid}/notes";
    }

    #[Test]
    public function the_create_page_sends_whether_a_question_has_a_note_but_never_the_note(): void
    {
        $this->inTenant(function (): void {
            $subject = Subject::factory()->recycle($this->organization)->create();
            $source = $this->makeInstrument($this->makeClass($subject, $this->user), [
                ['code' => 'Q1', 'points_possible' => 60, 'criterion_note' => 'Audibilidade 5 + dicção 10'],
                ['code' => 'Q2', 'points_possible' => 40],
            ]);
            [$q1, $q2] = $source->items()->get()->all();
            $target = $this->makeClass($subject, $this->user);

            $response = $this->actingAs($this->user)->get("/classes/{$target->ulid}/instruments/create");

            $response->assertInertia(fn (AssertableInertia $page) => $page
                ->where('importableInstruments.0.items.0.ulid', $q1->ulid)
                ->where('importableInstruments.0.items.0.has_criterion_note', true)
                ->missing('importableInstruments.0.items.0.criterion_note')
                ->where('importableInstruments.0.items.1.ulid', $q2->ulid)
                ->where('importableInstruments.0.items.1.has_criterion_note', false)
                ->missing('importableInstruments.0.items.1.criterion_note'));
            $this->assertStringNotContainsString('dicção', (string) $response->getContent());
        });
    }

    #[Test]
    public function the_importable_sources_stay_small_however_long_the_notes_are(): void
    {
        $this->inTenant(function (): void {
            $subject = Subject::factory()->recycle($this->organization)->create();
            $sourceClass = $this->makeClass($subject, $this->user);
            $items = [];
            for ($index = 1; $index <= 20; $index++) {
                $items[] = ['code' => "Q{$index}", 'points_possible' => 5, 'criterion_note' => str_repeat('ção ', 2500)];
            }
            for ($source = 1; $source <= 10; $source++) {
                $this->makeInstrument($sourceClass, $items);
            }
            $target = $this->makeClass($subject, $this->user);

            $importable = null;
            $this->actingAs($this->user)
                ->get("/classes/{$target->ulid}/instruments/create")
                ->assertInertia(function (AssertableInertia $page) use (&$importable): void {
                    $page->has('importableInstruments', 10);
                    $importable = $page->toArray()['props']['importableInstruments'];
                });

            $bytes = strlen((string) json_encode($importable));
            $this->assertLessThan(
                self::IMPORTABLE_PROP_MAX_BYTES,
                $bytes,
                "As fontes de importação ocupam {$bytes} bytes na página de criar; o teto é ".self::IMPORTABLE_PROP_MAX_BYTES.'.',
            );
        });
    }

    #[Test]
    public function the_notes_are_read_on_import_keyed_by_question_and_never_cached(): void
    {
        $this->inTenant(function (): void {
            $subject = Subject::factory()->recycle($this->organization)->create();
            $long = rtrim(str_repeat('Critério longo. ', 625));
            $source = $this->makeInstrument($this->makeClass($subject, $this->user), [
                ['code' => 'Q1', 'points_possible' => 60, 'criterion_note' => $long],
                ['code' => 'Q2', 'points_possible' => 40],
            ]);
            [$q1] = $source->items()->get()->all();
            $target = $this->makeClass($subject, $this->user);

            $response = $this->actingAs($this->user)->getJson($this->notesUrl($target, $source));

            $response->assertOk()->assertExactJson(['notes' => [$q1->ulid => $long]]);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        });
    }

    #[Test]
    public function a_source_without_notes_answers_an_empty_object(): void
    {
        $this->inTenant(function (): void {
            $subject = Subject::factory()->recycle($this->organization)->create();
            $source = $this->makeInstrument($this->makeClass($subject, $this->user), [['code' => 'Q1', 'points_possible' => 100]]);
            $target = $this->makeClass($subject, $this->user);

            $response = $this->actingAs($this->user)->getJson($this->notesUrl($target, $source));

            $response->assertOk();
            $this->assertSame('{"notes":{}}', $response->getContent());
        });
    }

    #[Test]
    public function an_observer_does_not_get_the_observed_class_as_a_source_nor_its_notes(): void
    {
        // DR-4, opção C: quem observa consulta, mas não copia os critérios de outro professor.
        $this->inTenant(function (): void {
            $subject = Subject::factory()->recycle($this->organization)->create();
            $colleague = User::factory()->create();
            $observed = $this->makeClass($subject, $colleague);
            $observed->teachers()->attach($this->user, ['role' => 'observer']);
            $source = $this->makeInstrument($observed, [['code' => 'Q1', 'points_possible' => 100, 'criterion_note' => 'Critério do colega']]);
            $target = $this->makeClass($subject, $this->user);

            $this->actingAs($this->user)
                ->get("/classes/{$target->ulid}/instruments/create")
                ->assertInertia(fn (AssertableInertia $page) => $page->has('importableInstruments', 0));
            $this->actingAs($this->user)->getJson($this->notesUrl($target, $source))->assertNotFound();
        });
    }

    #[Test]
    public function a_co_teacher_still_gets_the_class_as_a_source(): void
    {
        $this->inTenant(function (): void {
            $subject = Subject::factory()->recycle($this->organization)->create();
            $colleague = User::factory()->create();
            $shared = $this->makeClass($subject, $colleague);
            $shared->teachers()->attach($this->user, ['role' => 'co_teacher']);
            $source = $this->makeInstrument($shared, [['code' => 'Q1', 'points_possible' => 100, 'criterion_note' => 'Critério partilhado']]);
            [$q1] = $source->items()->get()->all();
            $target = $this->makeClass($subject, $this->user);

            $this->actingAs($this->user)
                ->get("/classes/{$target->ulid}/instruments/create")
                ->assertInertia(fn (AssertableInertia $page) => $page->has('importableInstruments', 1));
            $this->actingAs($this->user)->getJson($this->notesUrl($target, $source))
                ->assertOk()->assertExactJson(['notes' => [$q1->ulid => 'Critério partilhado']]);
        });
    }

    #[Test]
    public function the_observer_still_reads_the_grid_criteria_of_the_observed_class(): void
    {
        // DR-4 C: a consulta fica como está (showItemNote autoriza `view`).
        $this->inTenant(function (): void {
            $subject = Subject::factory()->recycle($this->organization)->create();
            $observed = $this->makeClass($subject, User::factory()->create());
            $observed->teachers()->attach($this->user, ['role' => 'observer']);
            $source = $this->makeInstrument($observed, [['code' => 'Q1', 'points_possible' => 100, 'criterion_note' => 'Critério do colega']]);
            [$q1] = $source->items()->get()->all();

            $this->actingAs($this->user)
                ->getJson("/instruments/{$source->ulid}/items/{$q1->ulid}/note")
                ->assertOk()->assertExactJson(['note' => 'Critério do colega']);
        });
    }

    #[Test]
    public function a_colleagues_instrument_of_the_same_subject_is_not_found(): void
    {
        $this->inTenant(function (): void {
            $subject = Subject::factory()->recycle($this->organization)->create();
            $colleague = User::factory()->create();
            $source = $this->makeInstrument($this->makeClass($subject, $colleague), [
                ['code' => 'Q1', 'points_possible' => 100, 'criterion_note' => 'Do colega'],
            ]);
            $target = $this->makeClass($subject, $this->user);

            $this->actingAs($this->user)->getJson($this->notesUrl($target, $source))->assertNotFound();
        });
    }

    #[Test]
    public function an_instrument_of_another_subject_is_not_found(): void
    {
        $this->inTenant(function (): void {
            $subjectA = Subject::factory()->recycle($this->organization)->create();
            $subjectB = Subject::factory()->recycle($this->organization)->create();
            $source = $this->makeInstrument($this->makeClass($subjectA, $this->user), [
                ['code' => 'Q1', 'points_possible' => 100, 'criterion_note' => 'Outra disciplina'],
            ]);
            $target = $this->makeClass($subjectB, $this->user);

            $this->actingAs($this->user)->getJson($this->notesUrl($target, $source))->assertNotFound();
        });
    }

    #[Test]
    public function an_instrument_of_another_organization_is_not_found(): void
    {
        $stranger = User::factory()->create();
        $foreignOrganization = $stranger->personalOrganization();

        $source = $this->inTenant(function () use ($stranger, $foreignOrganization): Instrument {
            $subject = Subject::factory()->recycle($foreignOrganization)->create();

            return $this->makeInstrument($this->makeClass($subject, $stranger, $foreignOrganization), [
                ['code' => 'Q1', 'points_possible' => 100, 'criterion_note' => 'Doutra organização'],
            ], $foreignOrganization);
        }, $foreignOrganization);

        $this->inTenant(function () use ($source): void {
            $subject = Subject::factory()->recycle($this->organization)->create();
            $target = $this->makeClass($subject, $this->user);

            $this->actingAs($this->user)->getJson($this->notesUrl($target, $source))->assertNotFound();
        });
    }

    /**
     * O isolamento entre organizações, isolado dos outros filtros: o professor TAMBÉM leciona a
     * turma da fonte noutra organização, e essa turma aponta para o mesmo id de disciplina do
     * destino. Professor e disciplina deixam passar a fonte; só a organização a trava. Se o âmbito
     * de organização deixar de se aplicar à consulta das fontes (Instrument e a turma no whereHas),
     * este teste falha — mesmo que os outros filtros continuem iguais.
     */
    #[Test]
    public function a_source_the_teacher_also_teaches_in_another_organization_with_the_same_subject_id_is_not_found(): void
    {
        $foreignOrganization = User::factory()->create()->personalOrganization();
        [$target, $subject] = $this->inTenant(function (): array {
            $subject = Subject::factory()->recycle($this->organization)->create();

            return [$this->makeClass($subject, $this->user), $subject];
        });

        $source = $this->inTenant(function () use ($foreignOrganization, $subject): Instrument {
            $year = AcademicYear::factory()->recycle($foreignOrganization)->create();
            $foreignClass = SchoolClass::factory()->recycle($foreignOrganization)->create([
                'academic_year_id' => $year->id,
                'subject_id' => $subject->id,
            ]);
            $foreignClass->teachers()->attach($this->user, ['role' => 'owner']);

            return $this->makeInstrument($foreignClass, [
                ['code' => 'Q1', 'points_possible' => 100, 'criterion_note' => 'Nota de outra instituição'],
            ], $foreignOrganization);
        }, $foreignOrganization);

        $this->inTenant(function () use ($target, $source): void {
            $response = $this->actingAs($this->user)->getJson($this->notesUrl($target, $source));

            $response->assertNotFound();
            $this->assertStringNotContainsString('outra instituição', (string) $response->getContent());
        });
    }

    /**
     * A camada do próprio Instrument, sozinha: um instrumento de outra organização cuja turma é
     * (por dados cruzados) a turma do professor nesta organização. A turma passa o whereHas com o
     * âmbito dela, professor e disciplina batem — só o âmbito de organização do Instrument trava a
     * fonte. Sem ele, a nota de outra instituição sairia.
     */
    #[Test]
    public function an_instrument_of_another_organization_pointing_at_this_teachers_class_is_not_found(): void
    {
        $foreignOrganization = User::factory()->create()->personalOrganization();
        [$target, $ownClass] = $this->inTenant(function (): array {
            $subject = Subject::factory()->recycle($this->organization)->create();

            return [$this->makeClass($subject, $this->user), $this->makeClass($subject, $this->user)];
        });

        $source = $this->inTenant(function () use ($foreignOrganization): Instrument {
            $foreignSubject = Subject::factory()->recycle($foreignOrganization)->create();
            $foreignClass = $this->makeClass($foreignSubject, null, $foreignOrganization);

            return $this->makeInstrument($foreignClass, [
                ['code' => 'Q1', 'points_possible' => 100, 'criterion_note' => 'Nota de outra instituição'],
            ], $foreignOrganization);
        }, $foreignOrganization);

        DB::table('instruments')->where('id', $source->id)->update(['class_id' => $ownClass->id]);

        $this->inTenant(function () use ($target, $source): void {
            $response = $this->actingAs($this->user)->getJson($this->notesUrl($target, $source));

            $response->assertNotFound();
            $this->assertStringNotContainsString('outra instituição', (string) $response->getContent());
        });
    }

    #[Test]
    public function a_teacher_who_cannot_create_in_the_destination_class_is_refused(): void
    {
        $this->inTenant(function (): void {
            $subject = Subject::factory()->recycle($this->organization)->create();
            $source = $this->makeInstrument($this->makeClass($subject, $this->user), [
                ['code' => 'Q1', 'points_possible' => 100, 'criterion_note' => 'Nota'],
            ]);
            $notMine = $this->makeClass($subject);

            $this->actingAs($this->user)->getJson($this->notesUrl($notMine, $source))->assertForbidden();
        });
    }

    #[Test]
    public function an_unknown_source_is_not_found(): void
    {
        $this->inTenant(function (): void {
            $subject = Subject::factory()->recycle($this->organization)->create();
            $target = $this->makeClass($subject, $this->user);

            $this->actingAs($this->user)
                ->getJson("/classes/{$target->ulid}/instruments/create/sources/01ARZ3NDEKTSV4RRFFQ69G5FAV/notes")
                ->assertNotFound();
        });
    }
}
