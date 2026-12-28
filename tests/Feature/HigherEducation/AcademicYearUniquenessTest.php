<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\Organization;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\HigherEducation\InstitutionKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\TestCase;

/**
 * E5 — a unicidade dos anos letivos por (nível, instituição, designação). Dados fictícios.
 */
class AcademicYearUniquenessTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->teacher, $this->organization] = $this->personalAccount('Docente Teste Unicidade');
        $this->teacher->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($this->organization, $this->teacher, ['higher_education'], 90, 'Piloto fictício');
        $this->acceptHigherEducationConditions($this->organization);
        $this->teacher->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();
    }

    #[Test]
    public function the_key_is_trimmed_collapsed_lowercase_and_without_accents(): void
    {
        $this->assertSame('universidade de evora', InstitutionKey::from("  Universidade   de\tÉvora \u{00A0}"));
        $this->assertSame('', InstitutionKey::from(null));
        $this->assertSame('', InstitutionKey::from('   '));
        $this->assertSame(InstitutionKey::from('Instituição Fictícia'), InstitutionKey::from('INSTITUICAO ficticia'));
        $this->assertLessThanOrEqual(160, mb_strlen(InstitutionKey::from(str_repeat('ß', 160))));
        $this->assertSame('', InstitutionKey::forYear(EducationLevel::School, 'Qualquer'));
    }

    #[Test]
    public function the_school_still_refuses_two_years_with_the_same_designation(): void
    {
        $this->inTenant($this->organization, fn () => AcademicYear::factory()->recycle($this->organization)->create(['label' => '2026/2027']));

        $this->actAs($this->teacher, $this->organization)->post('/academic-years', $this->schoolPayload('2026/2027'))
            ->assertSessionHasErrors('label');

        $this->assertSame(1, $this->yearsAt(EducationLevel::School));
    }

    #[Test]
    public function school_and_higher_education_can_both_have_2026_2027(): void
    {
        $this->inTenant($this->organization, fn () => AcademicYear::factory()->recycle($this->organization)->create(['label' => '2026/2027']));

        $this->store('2026/2027', 'Instituição Fictícia A')->assertSessionHasNoErrors();

        $this->assertSame(1, $this->yearsAt(EducationLevel::School));
        $this->assertSame(1, $this->yearsAt(EducationLevel::Higher));
    }

    #[Test]
    public function the_same_designation_in_two_institutions_coexists_and_in_the_same_one_is_a_422_style_refusal(): void
    {
        $this->store('2026/2027', 'Instituição Fictícia A')->assertSessionHasNoErrors();
        $this->store('2026/2027', 'Instituição Fictícia B')->assertSessionHasNoErrors();
        $this->assertSame(2, $this->yearsAt(EducationLevel::Higher));

        // Mesma instituição, escrita de outra forma: a chave é a mesma.
        $this->store('2026/2027', '  instituicao   FICTICIA a ')->assertSessionHasErrors('label');
        $this->assertSame(2, $this->yearsAt(EducationLevel::Higher));

        // Sem instituição é mais uma «instituição»: uma vez só.
        $this->store('2026/2027')->assertSessionHasNoErrors();
        $this->store('2026/2027')->assertSessionHasErrors('label');
        $this->assertSame(3, $this->yearsAt(EducationLevel::Higher));
    }

    #[Test]
    public function the_displayed_name_is_kept_as_written_and_the_key_is_separate(): void
    {
        $this->store('2026/2027', '  Instituição   Fictícia  A ')->assertSessionHasNoErrors();

        $year = $this->inTenant($this->organization, fn (): AcademicYear => AcademicYear::query()->forHigherEducation()->sole());
        $this->assertSame('instituicao ficticia a', $year->institution_key);
        $this->assertNotSame('', $year->institution_name);
    }

    #[Test]
    public function the_database_index_refuses_the_duplicate_even_without_the_validation(): void
    {
        $this->store('2026/2027', 'Instituição Fictícia A')->assertSessionHasNoErrors();

        $this->expectException(QueryException::class);
        $this->inTenant($this->organization, fn () => AcademicYear::query()->create([
            'label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'status' => 'draft', 'country_code' => 'PT',
            'education_level' => EducationLevel::Higher, 'institution_name' => 'Instituição Fictícia A',
        ]));
    }

    #[Test]
    public function renaming_the_institution_recalculates_the_key_and_a_collision_is_a_422(): void
    {
        $this->store('2026/2027', 'Instituição Fictícia A')->assertSessionHasNoErrors();
        $this->store('2026/2027', 'Instituição Fictícia B')->assertSessionHasNoErrors();
        [$first, $second] = $this->higherYears();

        // Renomear para um nome livre: a chave acompanha o nome.
        $this->update($first, '2026/2027', 'Instituição Fictícia C')->assertSessionHasNoErrors();
        $this->assertSame('instituicao ficticia c', $this->fresh($first)->institution_key);

        // Renomear para o nome (normalizado) de outro ano com a mesma designação: 422 e nada muda.
        $response = $this->update($first, '2026/2027', 'INSTITUICAO FICTICIA B');
        $response->assertSessionHasErrors('label');
        $this->assertSame('instituicao ficticia c', $this->fresh($first)->institution_key);
        $this->assertSame('Instituição Fictícia C', $this->fresh($first)->institution_name);
        $this->assertSame('instituicao ficticia b', $this->fresh($second)->institution_key);

        // Guardar o próprio ano sem mudar nada não é colisão consigo mesmo.
        $this->update($second, '2026/2027', 'Instituição Fictícia B')->assertSessionHasNoErrors();
    }

    #[Test]
    public function a_school_year_cannot_be_updated_through_the_higher_education_route(): void
    {
        $school = $this->inTenant($this->organization, fn () => AcademicYear::factory()->recycle($this->organization)->create());

        $this->update($school, $school->label, 'X')->assertNotFound();
    }

    #[Test]
    public function two_teachers_in_two_organizations_never_clash(): void
    {
        [$otherTeacher, $otherOrganization] = $this->personalAccount('Docente Teste Outra Conta');
        $otherTeacher->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($otherOrganization, $otherTeacher, ['higher_education'], 90, 'Piloto fictício');
        $this->acceptHigherEducationConditions($otherOrganization);
        $otherTeacher->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();

        $this->store('2026/2027', 'Instituição Fictícia A')->assertSessionHasNoErrors();
        $this->actAs($otherTeacher, $otherOrganization)->post('/superior/anos', [
            'label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => 'Instituição Fictícia A',
        ])->assertSessionHasNoErrors();
    }

    #[Test]
    public function the_migration_keeps_existing_rows_valid_and_reverses_exactly(): void
    {
        $migration = require base_path('database/migrations/2027_03_11_000600_add_institution_key_to_academic_years.php');
        $finalIndexes = $this->indexSignature();

        // Estado «antes»: volta-se atrás com dados que o índice antigo aceitaria.
        $this->inTenant($this->organization, fn () => AcademicYear::factory()->recycle($this->organization)->create(['label' => 'Escola 2025/2026']));
        $this->store('2025/2026 Sup', 'Instituição Fictícia A')->assertSessionHasNoErrors();
        $this->store('2025/2026 Sup B', 'Instituição Fictícia B')->assertSessionHasNoErrors();

        // Há designações repetidas na organização? Não: o down() é possível e não perde dados.
        $migration->down();
        $this->assertFalse(Schema::hasColumn('academic_years', 'institution_key'));
        $this->assertSame(3, DB::table('academic_years')->count());
        $this->assertTrue($this->hasUnique(['organization_id', 'label']));
        // Depois do down() só restam os índices de antes da 000600 (nada do índice novo) — em SQLite e em MySQL.
        $this->assertNotContains(['organization_id', 'education_level', 'institution_key', 'label'], array_column($this->indexSignature(), 'columns'));

        // Repor e voltar a aplicar: o backfill recalcula as chaves do superior e deixa a escola vazia.
        $migration->up();
        $this->assertSame(['', 'instituicao ficticia a', 'instituicao ficticia b'], DB::table('academic_years')->orderBy('institution_key')->pluck('institution_key')->all());
        $this->assertTrue($this->hasUnique(['organization_id', 'education_level', 'institution_key', 'label']));
        $this->assertFalse($this->hasUnique(['organization_id', 'label']));
        foreach (Schema::getIndexes('academic_years') as $index) {
            $this->assertLessThanOrEqual(64, strlen($index['name']));
        }
        // Ida, volta e ida: exatamente o mesmo conjunto de índices do estado final (e correr o up() outra vez não rebenta).
        $this->assertSame($finalIndexes, $this->indexSignature());
        $migration->up();
        $this->assertSame($finalIndexes, $this->indexSignature());
    }

    /**  list<array{name: string, columns: list<string>, unique: bool}> */
    private function indexSignature(): array
    {
        $indexes = collect(Schema::getIndexes('academic_years'))->map(fn (array $index): array => [
            'name' => $index['name'], 'columns' => $index['columns'], 'unique' => $index['unique'],
        ])->sortBy('name')->values()->all();

        /**  list<array{name: string, columns: list<string>, unique: bool}> $indexes */
        return $indexes;
    }

    #[Test]
    public function the_down_refuses_with_a_message_when_duplicates_would_break_the_old_index(): void
    {
        $migration = require base_path('database/migrations/2027_03_11_000600_add_institution_key_to_academic_years.php');
        $this->inTenant($this->organization, fn () => AcademicYear::factory()->recycle($this->organization)->create(['label' => '2026/2027']));
        $this->store('2026/2027', 'Instituição Fictícia A')->assertSessionHasNoErrors();

        try {
            $migration->down();
            $this->fail('O down() devia recusar.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('designação', $exception->getMessage());
        }

        // Recusou sem mexer em nada.
        $this->assertTrue(Schema::hasColumn('academic_years', 'institution_key'));
        $this->assertSame(2, DB::table('academic_years')->count());
    }

    #[Test]
    public function editing_a_year_returns_to_the_academic_years_view(): void
    {
        $this->store('2026/2027')->assertSessionHasNoErrors();

        $this->update($this->higherYears()[0], '2027/2028', null)->assertRedirect(route('higher-education.index', ['vista' => 'anos']));
    }

    /** @param list<string> $columns */
    private function hasUnique(array $columns): bool
    {
        foreach (Schema::getIndexes('academic_years') as $index) {
            if ($index['unique'] && $index['columns'] === $columns) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string|null> */
    private function schoolPayload(string $label): array
    {
        return [
            'label' => $label, 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'status' => 'draft', 'country_code' => 'PT', 'region_code' => null,
            'periods' => [['label' => '1.º período', 'kind' => 'trimester', 'sequence' => 1, 'starts_on' => '2026-09-01', 'ends_on' => '2026-12-20']],
        ];
    }

    private function store(string $label, ?string $institution = null): TestResponse
    {
        return $this->actAs($this->teacher, $this->organization)->post('/superior/anos', [
            'label' => $label, 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => $institution,
        ]);
    }

    private function update(AcademicYear $year, string $label, ?string $institution): TestResponse
    {
        return $this->actAs($this->teacher, $this->organization)->put("/superior/anos/{$year->ulid}", [
            'label' => $label, 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => $institution,
        ]);
    }

    private function fresh(AcademicYear $year): AcademicYear
    {
        return $this->inTenant($this->organization, fn (): AcademicYear => $year->fresh());
    }

    /** @return list<AcademicYear> */
    private function higherYears(): array
    {
        return $this->inTenant($this->organization, fn (): array => AcademicYear::query()->forHigherEducation()->orderBy('id')->get()->all());
    }

    private function yearsAt(EducationLevel $level): int
    {
        return $this->inTenant($this->organization, fn (): int => AcademicYear::query()->where('education_level', $level)->count());
    }
}
