<?php

namespace Tests\Feature\Characterisation;

use App\Models\AcademicYear;
use App\Models\CharacterisationImportBatch;
use App\Models\Enrollment;
use App\Models\EnrollmentCharacterisationSourceMeasure;
use App\Models\Intervention;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SupportMeasureCode;
use App\Models\User;
use App\Services\StudentEnrollmentService;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A importação da caracterização e as duas redações das letras das medidas.
 *
 * As letras das medidas universais mudaram com o DL 208/2026 («MU b)» eram as
 * acomodações curriculares em 2018 e são o enriquecimento curricular em 2027),
 * e um documento de caracterização não diz de quando é. O que se protege aqui:
 *
 *  - a pré-visualização diz sempre por que redação e com que data leu o
 *    ficheiro;
 *  - quando alguma linha se lê de forma diferente, o professor escolhe para a
 *    importação inteira, com a redação do início do ano letivo sugerida;
 *    quando nenhuma se lê, não se pergunta nada;
 *  - a confirmação escreve pela redação escolhida, guarda-a no lote e nas
 *    medidas de origem, e recusa se ela mudar entre a pré-visualização e a
 *    confirmação;
 *  - uma letra sem equivalente na redação escolhida é dita como tal e nunca
 *    associada a outra medida.
 *
 * O dia de hoje é fixo (10/01/2027); a turma e a aluna são de setembro de 2026.
 */
class CharacterisationImportRegimeTest extends TestCase
{
    use RefreshDatabase;

    private const WORDING_2018 = 'pt-inclusive-education-2018';

    private const WORDING_2027 = 'pt-inclusive-education-2027';

    protected User $user;

    protected SchoolClass $class;

    protected Enrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        // The class and the student are from September; the import happens in January.
        $this->travelTo(Carbon::parse('2026-09-20 10:00:00'));
        $this->user = User::factory()->create();
        $this->class = $this->createClass($this->user);
        $this->enrollment = $this->enrol($this->user, $this->class, 'Ana Silva');

        $this->travelTo(Carbon::parse('2027-01-10 10:00:00'));
    }

    private function createClass(User $owner, string $label = '7.º A'): SchoolClass
    {
        $organization = $owner->personalOrganization();

        $context = app(CurrentOrganization::class)->runFor($organization, fn (): array => [
            'year' => AcademicYear::factory()->recycle($organization)
                ->create(['starts_on' => '2026-09-14', 'ends_on' => '2027-06-30'])->id,
            'subject' => Subject::factory()->recycle($organization)->create()->id,
        ]);

        $this->actingAs($owner)->post('/classes', [
            'label' => $label,
            'academic_year_id' => $context['year'],
            'subject_id' => $context['subject'],
        ]);

        return SchoolClass::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('label', $label)
            ->firstOrFail();
    }

    private function enrol(User $owner, SchoolClass $class, string $name): Enrollment
    {
        return app(CurrentOrganization::class)->runFor(
            $owner->personalOrganization(),
            fn (): Enrollment => app(StudentEnrollmentService::class)->enrollNew($class, ['name' => $name]),
        );
    }

    private function preview(string $cell, ?string $frameworkCode = null, ?SchoolClass $class = null, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->user)->postJson(
            '/classes/'.($class ?? $this->class)->ulid.'/characterisation-imports/preview',
            array_filter([
                'pasted_text' => "Nome\tMedidas\nAna Silva\t{$cell}\n",
                'framework_code' => $frameworkCode,
            ]),
        );
    }

    /**
     * What the dialog sends: the measures the preview showed, and its reading
     * exactly as the preview returned it.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function confirmFromPreview(TestResponse $preview, array $overrides = [], ?SchoolClass $class = null): TestResponse
    {
        $measures = $preview->json('preview.rows.0.measures');

        return $this->actingAs($this->user)->post(
            '/classes/'.($class ?? $this->class)->ulid.'/characterisation-imports',
            array_merge([
                'source_kind' => 'paste',
                'decisions' => [[
                    'enrollment_ulid' => $this->enrollment->ulid,
                    'measure_codes' => array_column($measures, 'code'),
                    'raw_tokens' => array_column($measures, 'raw_token', 'code'),
                ]],
                'framework_code' => $preview->json('regime.code'),
                'reading_date' => $preview->json('regime.reading_date'),
                'regime_token' => $preview->json('regime.token'),
            ], $overrides),
        );
    }

    private function writtenNothing(): void
    {
        $this->assertSame(0, Intervention::withoutGlobalScope('organization')->count());
        $this->assertSame(0, EnrollmentCharacterisationSourceMeasure::withoutGlobalScope('organization')->count());
        $this->assertSame(0, CharacterisationImportBatch::withoutGlobalScope('organization')->count());
    }

    // ------------------------------------------------ a mesma letra, duas redações

    #[Test]
    public function a_september_document_with_mu_b_read_by_the_2018_wording_is_the_curricular_accommodations(): void
    {
        $preview = $this->preview('MU b)', self::WORDING_2018)
            ->assertOk()
            ->assertJsonPath('regime.code', self::WORDING_2018)
            ->assertJsonPath('regime.reading_date', '2026-09-14')
            ->assertJsonPath('preview.rows.0.measures.0.code', SupportMeasureCode::CurricularAccommodation->value);

        $this->confirmFromPreview($preview)->assertSessionHasNoErrors()->assertRedirect();

        $intervention = Intervention::withoutGlobalScope('organization')->sole();
        $this->assertSame(SupportMeasureCode::CurricularAccommodation, $intervention->support_measure_code);
        $this->assertSame(self::WORDING_2018, $intervention->legal_framework_code);
        // Dated inside the wording that read it, never «today» under the other one.
        $this->assertSame('2026-09-14', $intervention->started_on->toDateString());

        // The wording chosen is kept on the batch and on each source measure.
        $this->assertSame(self::WORDING_2018, CharacterisationImportBatch::withoutGlobalScope('organization')->sole()->legal_framework_code);
        $source = EnrollmentCharacterisationSourceMeasure::withoutGlobalScope('organization')->sole();
        $this->assertSame(self::WORDING_2018, $source->legal_framework_code);
        $this->assertSame(SupportMeasureCode::CurricularAccommodation, $source->support_measure_code);
        $this->assertSame('MU b)', $source->raw_token);
    }

    #[Test]
    public function the_same_document_read_by_the_2027_wording_is_the_curricular_enrichment(): void
    {
        $preview = $this->preview('MU b)', self::WORDING_2027)
            ->assertOk()
            ->assertJsonPath('regime.code', self::WORDING_2027)
            ->assertJsonPath('regime.reading_date', '2027-01-01')
            ->assertJsonPath('preview.rows.0.measures.0.code', SupportMeasureCode::CurricularEnrichment->value);

        $this->confirmFromPreview($preview)->assertSessionHasNoErrors()->assertRedirect();

        $intervention = Intervention::withoutGlobalScope('organization')->sole();
        $this->assertSame(SupportMeasureCode::CurricularEnrichment, $intervention->support_measure_code);
        $this->assertSame(self::WORDING_2027, $intervention->legal_framework_code);
        $this->assertSame('2027-01-01', $intervention->started_on->toDateString());
        $this->assertSame(self::WORDING_2027, CharacterisationImportBatch::withoutGlobalScope('organization')->sole()->legal_framework_code);
        $this->assertSame(self::WORDING_2027, EnrollmentCharacterisationSourceMeasure::withoutGlobalScope('organization')->sole()->legal_framework_code);
    }

    #[Test]
    public function when_a_row_reads_differently_the_teacher_is_asked_and_the_start_of_the_year_is_suggested(): void
    {
        $this->preview('MU b)')
            ->assertOk()
            ->assertJsonPath('regime.needs_choice', true)
            ->assertJsonPath('regime.divergent_row_count', 1)
            ->assertJsonPath('regime.suggested_code', self::WORDING_2018)
            ->assertJsonPath('regime.code', self::WORDING_2018)
            ->assertJsonPath('regime.reading_date_label', '14/09/2026')
            ->assertJsonPath('regime.options', [
                ['code' => self::WORDING_2018, 'label' => 'Documento anterior a 01/01/2027 (redação de 2018)'],
                ['code' => self::WORDING_2027, 'label' => 'Documento de 2027 ou posterior (redação atual)'],
            ])
            ->assertJsonPath('preview.rows.0.measures.0.code', SupportMeasureCode::CurricularAccommodation->value);

        // Nothing is written by asking.
        $this->writtenNothing();
    }

    #[Test]
    public function when_no_row_reads_differently_nothing_is_asked_and_the_reading_is_still_shown(): void
    {
        // The selective measures a) to e) are the same letters in both wordings.
        $this->preview('MS e)')
            ->assertOk()
            ->assertJsonPath('regime.needs_choice', false)
            ->assertJsonPath('regime.options', [])
            ->assertJsonPath('regime.suggested_code', null)
            ->assertJsonPath('regime.code', self::WORDING_2027)
            ->assertJsonPath('regime.wording', 'DL 54/2018, na redação do DL 208/2026')
            ->assertJsonPath('regime.reading_date', '2027-01-10')
            ->assertJsonPath('regime.reading_date_label', '10/01/2027')
            ->assertJsonPath('regime.without_equivalent', [])
            ->assertJsonPath('preview.rows.0.measures.0.code', SupportMeasureCode::TutorialSupport->value);
    }

    #[Test]
    public function before_the_new_wording_is_in_force_there_is_nothing_to_choose(): void
    {
        // No document that already exists can have been written by a wording not yet in force.
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->preview('MU b)')
            ->assertOk()
            ->assertJsonPath('regime.needs_choice', false)
            ->assertJsonPath('regime.code', self::WORDING_2018)
            ->assertJsonPath('regime.reading_date', '2026-12-15')
            ->assertJsonPath('preview.rows.0.measures.0.code', SupportMeasureCode::CurricularAccommodation->value);
    }

    #[Test]
    public function a_text_only_file_is_not_asked_about_letters_either(): void
    {
        $this->actingAs($this->user)->postJson(
            "/classes/{$this->class->ulid}/characterisation-imports/preview",
            ['pasted_text' => "Nome\tObservações\nAna Silva\tTrabalha bem em grupo.\n"],
        )
            ->assertOk()
            ->assertJsonPath('regime.needs_choice', false);
    }

    // ------------------------------------------------ sem equivalente

    #[Test]
    public function a_letter_the_chosen_wording_does_not_have_is_named_and_never_moved_to_another_measure(): void
    {
        // «MS f)» exists only from 2027; read by the 2018 wording it names nothing.
        $this->preview('MS f)', self::WORDING_2018)
            ->assertOk()
            ->assertJsonPath('preview.rows.0.measures', [])
            ->assertJsonPath('preview.rows.0.unresolved.0.raw_token', 'MS f)')
            ->assertJsonPath('preview.rows.0.unresolved.0.code', null)
            ->assertJsonPath('regime.without_equivalent', [['row_number' => 1, 'raw_token' => 'MS f)']]);

        // «MA c)» — the PIT — was revoked in 2027.
        $this->preview('MA c)', self::WORDING_2027)
            ->assertOk()
            ->assertJsonPath('preview.rows.0.measures', [])
            ->assertJsonPath('preview.rows.0.unresolved.0.code', null)
            ->assertJsonPath('regime.without_equivalent', [['row_number' => 1, 'raw_token' => 'MA c)']]);

        $note = $this->preview('MA c)', self::WORDING_2027)->json('preview.rows.0.unresolved.0.note');
        $this->assertStringContainsString('não tem equivalente', (string) $note);
        $this->assertStringContainsString('Não foi associada a nenhuma medida', (string) $note);
    }

    #[Test]
    public function the_pedagogical_differentiation_named_in_words_has_no_equivalent_in_2027(): void
    {
        $this->preview('Diferenciação pedagógica', self::WORDING_2027)
            ->assertOk()
            ->assertJsonPath('regime.needs_choice', true)
            ->assertJsonPath('regime.without_equivalent', [['row_number' => 1, 'raw_token' => 'Diferenciação pedagógica']]);

        $this->preview('Diferenciação pedagógica', self::WORDING_2018)
            ->assertOk()
            ->assertJsonPath('preview.rows.0.measures.0.code', SupportMeasureCode::PedagogicalDifferentiation->value)
            ->assertJsonPath('regime.without_equivalent', []);
    }

    #[Test]
    public function a_letter_written_with_the_name_of_a_measure_the_wording_does_not_have_is_not_read_as_the_letter(): void
    {
        // In 2027 «MU a)» alone is the accommodations — but the name beside it says the
        // document speaks the 2018 wording. The two are never resolved to either one.
        $this->preview('MU a) Diferenciação pedagógica', self::WORDING_2027)
            ->assertOk()
            ->assertJsonPath('preview.rows.0.measures', [])
            ->assertJsonPath('preview.rows.0.unresolved.0.raw_token', 'MU a) Diferenciação pedagógica')
            ->assertJsonPath('preview.rows.0.unresolved.0.without_equivalent', true)
            ->assertJsonPath('regime.without_equivalent', [['row_number' => 1, 'raw_token' => 'MU a) Diferenciação pedagógica']]);

        // Read by 2018, the letter and the name agree: one measure, not two.
        $this->preview('MU a) Diferenciação pedagógica', self::WORDING_2018)
            ->assertOk()
            ->assertJsonCount(1, 'preview.rows.0.measures')
            ->assertJsonPath('preview.rows.0.measures.0.code', SupportMeasureCode::PedagogicalDifferentiation->value)
            ->assertJsonPath('preview.rows.0.measures.0.raw_token', 'MU a) Diferenciação pedagógica');
    }

    #[Test]
    public function a_letter_that_contradicts_the_name_beside_it_is_asked_about_not_resolved(): void
    {
        // «MU b) Acomodações curriculares»: 2018's letter and name. In 2027 «b)» is the enrichment.
        $this->preview('MU b) Acomodações curriculares', self::WORDING_2027)
            ->assertOk()
            ->assertJsonPath('preview.rows.0.measures', [])
            ->assertJsonPath('preview.rows.0.unresolved.0.confidence', 'ambiguous');

        $this->preview('MU b) Acomodações curriculares', self::WORDING_2018)
            ->assertOk()
            ->assertJsonPath('preview.rows.0.measures.0.code', SupportMeasureCode::CurricularAccommodation->value);
    }

    #[Test]
    public function a_name_in_its_own_statement_is_never_dropped_and_never_listed_as_lost_when_its_measure_is_written(): void
    {
        // Separate statements: the letter reads as 2027's accommodations; the 2018-only
        // name cannot vanish as prose — it is shown, without equivalent.
        $this->preview('MU a); Diferenciação pedagógica', self::WORDING_2027)
            ->assertOk()
            ->assertJsonPath('preview.rows.0.measures.0.code', SupportMeasureCode::CurricularAccommodation->value)
            ->assertJsonPath('regime.without_equivalent', [['row_number' => 1, 'raw_token' => 'Diferenciação pedagógica']]);

        // The same measure by letter and by name is one measure, and nothing is «lost».
        $this->preview('MU a); Acomodações curriculares', self::WORDING_2027)
            ->assertOk()
            ->assertJsonCount(1, 'preview.rows.0.measures')
            ->assertJsonPath('preview.rows.0.measures.0.code', SupportMeasureCode::CurricularAccommodation->value)
            ->assertJsonPath('regime.without_equivalent', []);
    }

    /**
     * Letters and names written together: every letter is read, and a name that is not what one of the
     * letters holds in the wording read makes the whole statement a visible question. Nothing is dropped.
     *
     * @return array<string, array{0: string, 1: list<string>, 2: list<string>}>
     */
    public static function lettersWithNames(): array
    {
        $accommodation = SupportMeasureCode::CurricularAccommodation->value;
        $differentiation = SupportMeasureCode::PedagogicalDifferentiation->value;
        $enrichment = SupportMeasureCode::CurricularEnrichment->value;

        return [
            'a name beside its own letter, among others' => [
                'MU a) b) c) - acomodações curriculares',
                [$differentiation, $accommodation, $enrichment],
                [$accommodation, $enrichment, SupportMeasureCode::ProSocialBehaviourPromotion->value],
            ],
            'a 2018-only name covering one of three letters' => [
                'MU a) b) e) (inclui diferenciação pedagógica)',
                [$differentiation, $accommodation, SupportMeasureCode::AcademicFocusSmallGroup->value],
                [],
            ],
            'a name and a second letter with its own name' => [
                'MU a) diferenciação pedagógica, b) acomodações curriculares',
                [$differentiation, $accommodation],
                [],
            ],
            'a name followed by a second level and letter' => [
                'MU a) Diferenciação pedagógica, MU b)',
                [$differentiation, $accommodation],
                [],
            ],
            'a letter closing an aside in the prose is not an alínea' => [
                'MU a) diferenciação pedagógica (aluno do 7.º B)',
                [$differentiation],
                [],
            ],
            'an annex letter in an aside adds no measure' => [
                'MU a) acomodações curriculares (ver anexo C)',
                [],
                [$accommodation],
            ],
            'a class in an aside adds no measure (2018)' => [
                'MU a) diferenciação pedagógica (7.º B)',
                [$differentiation],
                [],
            ],
            'a class in an aside adds no measure (2027)' => [
                'MU a) acomodações curriculares (10.º C)',
                [],
                [$accommodation],
            ],
            'an annex in capitals adds no measure' => [
                'MU a) (ANEXO C)',
                [$differentiation],
                [$accommodation],
            ],
            'letters inside parentheses around codes still count' => [
                '(MU a) b) e)',
                [$differentiation, $accommodation, SupportMeasureCode::AcademicFocusSmallGroup->value],
                [$accommodation, $enrichment, SupportMeasureCode::PsychopedagogicalTutoring->value],
            ],
            'a level and a letter alone in parentheses' => [
                '(MU b)',
                [$accommodation],
                [$enrichment],
            ],
            'a level and a letter in parentheses after a word' => [
                'Medidas (MS b)',
                [SupportMeasureCode::NonSignificantCurricularAdaptation->value],
                [SupportMeasureCode::NonSignificantCurricularAdaptation->value],
            ],
            'nested parentheses around codes' => [
                '(MU a) b))',
                [$differentiation, $accommodation],
                [$accommodation, $enrichment],
            ],
            'a letter alone in its own parentheses' => [
                'MU (b)',
                [$accommodation],
                [$enrichment],
            ],
            'letters separated by commas' => [
                'MU a), b)',
                [$differentiation, $accommodation],
                [$accommodation, $enrichment],
            ],
            'a second measure by name that no letter holds' => [
                'MS b) + apoio tutorial',
                [],
                [],
            ],
        ];
    }

    /**
     * @param  list<string>  $in2018
     * @param  list<string>  $in2027
     */
    #[Test]
    #[DataProvider('lettersWithNames')]
    public function letters_and_names_written_together_are_all_read_or_all_asked_about(string $cell, array $in2018, array $in2027): void
    {
        foreach ([self::WORDING_2018 => $in2018, self::WORDING_2027 => $in2027] as $wording => $expected) {
            $response = $this->preview($cell, $wording)->assertOk();

            $this->assertSame($expected, array_column($response->json('preview.rows.0.measures'), 'code'), "{$cell} read by {$wording}");

            if ($expected === []) {
                // Never in silence: the statement is on screen, unresolved.
                $this->assertNotSame([], $response->json('preview.rows.0.unresolved'), "{$cell} read by {$wording}");
                $this->assertSame($cell, $response->json('preview.rows.0.unresolved.0.raw_token'));
            }
        }
    }

    #[Test]
    public function a_name_with_an_acronym_beside_it_is_still_read_with_its_letter(): void
    {
        foreach (['MU a) Diferenciação pedagógica ACNS', 'MU a) - Diferenciação pedagógica (DT)'] as $cell) {
            $this->preview($cell, self::WORDING_2027)
                ->assertOk()
                ->assertJsonPath('preview.rows.0.measures', [])
                ->assertJsonPath('preview.rows.0.unresolved.0.raw_token', $cell)
                ->assertJsonPath('preview.rows.0.unresolved.0.confidence', 'ambiguous');
        }
    }

    // ------------------------------------------------ a confirmação e a pré-visualização

    #[Test]
    public function the_confirmation_is_refused_if_the_wording_changed_since_the_preview(): void
    {
        $preview = $this->preview('MU b)', self::WORDING_2018)->assertOk();

        // Another wording, with the token of the first.
        $this->confirmFromPreview($preview, ['framework_code' => self::WORDING_2027])
            ->assertSessionHasErrors('regime');

        // Another reading date.
        $this->confirmFromPreview($preview, ['reading_date' => '2027-01-10'])
            ->assertSessionHasErrors('regime');

        // A tampered token.
        $this->confirmFromPreview($preview, ['regime_token' => str_repeat('0', 64)])
            ->assertSessionHasErrors('regime');

        // No reading at all, with measures to write.
        $this->confirmFromPreview($preview, ['framework_code' => null, 'reading_date' => null, 'regime_token' => null])
            ->assertSessionHasErrors('regime');

        $this->writtenNothing();
    }

    #[Test]
    public function a_reading_made_under_a_framework_that_is_no_longer_there_is_refused(): void
    {
        $preview = $this->preview('MU b)', self::WORDING_2018)->assertOk();

        // The organization's jurisdiction changes between the two steps: no wording remains.
        $this->user->personalOrganization()->forceFill(['jurisdiction' => 'FR'])->save();

        $this->confirmFromPreview($preview)->assertSessionHasErrors('regime');

        $this->writtenNothing();
    }

    #[Test]
    public function a_code_the_chosen_wording_does_not_name_is_refused_whole(): void
    {
        $preview = $this->preview('MU b)', self::WORDING_2018)->assertOk();

        $this->confirmFromPreview($preview, ['decisions' => [[
            'enrollment_ulid' => $this->enrollment->ulid,
            'measure_codes' => [SupportMeasureCode::CurricularAccommodation->value, SupportMeasureCode::FlexibleAttendanceRegime->value],
            'raw_tokens' => [
                SupportMeasureCode::CurricularAccommodation->value => 'MU b)',
                SupportMeasureCode::FlexibleAttendanceRegime->value => 'MS f)',
            ],
        ]]])->assertSessionHasErrors('regime');

        $this->writtenNothing();
    }

    #[Test]
    public function a_text_only_import_needs_no_reading(): void
    {
        $this->actingAs($this->user)->post("/classes/{$this->class->ulid}/characterisation-imports", [
            'source_kind' => 'paste',
            'decisions' => [[
                'enrollment_ulid' => $this->enrollment->ulid,
                'sections' => ['summary' => 'Trabalha bem em grupo.'],
            ]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        // Nothing to read by a wording: the batch is read, as before, by the one in force on the day.
        $this->assertSame(self::WORDING_2027, CharacterisationImportBatch::withoutGlobalScope('organization')->sole()->legal_framework_code);
    }

    #[Test]
    public function a_student_who_joined_after_the_start_of_the_year_starts_the_measure_on_the_day_they_joined(): void
    {
        $this->enrollment->forceFill(['enrolled_on' => '2026-11-02'])->save();

        $preview = $this->preview('MU b)', self::WORDING_2018)->assertOk();
        $this->confirmFromPreview($preview)->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('2026-11-02', Intervention::withoutGlobalScope('organization')->sole()->started_on->toDateString());
    }

    // ------------------------------------------------ isolamento

    #[Test]
    public function the_reading_of_one_class_does_not_confirm_an_import_into_another(): void
    {
        $other = $this->createClass($this->user, '8.º B');
        $preview = $this->preview('MU b)', self::WORDING_2018)->assertOk();

        $this->confirmFromPreview($preview, class: $other)->assertSessionHasErrors('regime');

        $this->writtenNothing();
    }

    #[Test]
    public function the_reading_of_another_organizations_class_is_refused(): void
    {
        $stranger = User::factory()->create();
        $strangersClass = $this->createClass($stranger, '9.º C');
        $this->enrol($stranger, $strangersClass, 'Ana Silva');

        // The stranger previews their own class…
        $theirs = $this->preview('MU b)', self::WORDING_2018, $strangersClass, $stranger)->assertOk();

        // …and that reading does not confirm anything into ours.
        $this->confirmFromPreview($theirs)->assertSessionHasErrors('regime');

        // Nor can they preview ours.
        $this->preview('MU b)', self::WORDING_2018, $this->class, $stranger)->assertNotFound();

        $this->writtenNothing();
    }

    #[Test]
    public function an_unknown_wording_is_refused_at_the_preview(): void
    {
        $this->preview('MU b)', 'pt-inclusive-education-1999')
            ->assertStatus(422)
            ->assertJsonValidationErrors('framework_code');
    }
}
