<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Http\Requests\HigherEducation\StoreYearRequest;
use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\Organization;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\TestCase;

/**
 * A designação de um ano letivo do superior cabe na coluna `academic_years.label` (32
 * caracteres): até lá é guardada tal como foi escrita; acima, é recusada com uma mensagem —
 * nunca cortada, e nunca levada à base de dados, onde em modo estrito seria um erro 500.
 * Só dados fictícios.
 */
class HigherEducationYearLabelTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private const MAX_MESSAGE = 'A designação tem no máximo 32 caracteres. O nome da instituição tem um campo próprio.';

    private const UNIQUE_MESSAGE = 'Já existe um ano letivo do Ensino Superior com esta designação para esta instituição. Escolha outra designação ou indique outra instituição.';

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->teacher, $this->organization] = $this->personalAccount('Docente Teste Designação');
        $this->teacher->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($this->organization, $this->teacher, ['higher_education'], 90, 'Piloto fictício');
        $this->acceptHigherEducationConditions($this->organization);
        $this->teacher->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();
    }

    #[Test]
    public function the_limit_is_the_column_size(): void
    {
        $this->assertSame(32, StoreYearRequest::LABEL_MAX_LENGTH);

        $column = collect(DB::getSchemaBuilder()->getColumns('academic_years'))->firstWhere('name', 'label');
        if (DB::getDriverName() === 'mysql') {
            $this->assertSame('varchar(32)', $column['type']);
        }
    }

    #[Test]
    public function thirty_one_and_thirty_two_characters_are_kept_exactly_as_written(): void
    {
        foreach ([31, 32] as $length) {
            $label = $this->labelOf($length, "Ano {$length} ");

            $this->store($label)->assertSessionHasNoErrors()->assertRedirect();

            $this->assertSame($label, $this->storedLabel($label));
        }
    }

    #[Test]
    public function thirty_three_and_sixty_four_characters_are_refused_with_a_message_and_nothing_is_written(): void
    {
        foreach ([33, 64] as $length) {
            $label = $this->labelOf($length, "Ano {$length} ");

            $this->store($label)->assertSessionHasErrors(['label' => self::MAX_MESSAGE]);
        }

        $this->assertSame(0, $this->higherYears());
    }

    #[Test]
    public function the_example_with_the_institution_in_the_name_is_refused_with_a_message_not_a_500(): void
    {
        $label = '2026/2027 · Universidade Fictícia do Norte';
        $this->assertSame(42, mb_strlen($label));

        $this->store($label)->assertStatus(302)->assertSessionHasErrors(['label' => self::MAX_MESSAGE]);
        $this->assertSame(0, $this->higherYears());

        // A instituição no seu próprio campo: a designação curta passa e o nome fica inteiro.
        $this->store('2026/2027', 'Universidade Fictícia do Norte')->assertSessionHasNoErrors();
        $year = $this->inTenant($this->organization, fn (): AcademicYear => AcademicYear::query()->forHigherEducation()->sole());
        $this->assertSame(['2026/2027', 'Universidade Fictícia do Norte'], [$year->label, $year->institution_name]);
    }

    #[Test]
    public function accented_characters_count_as_one_each_and_are_never_cut(): void
    {
        $label = '2026/2027 · Edição Ação Ciência';
        $this->assertSame(31, mb_strlen($label));
        $this->assertGreaterThan(32, strlen($label), 'Mais de 32 bytes: o limite conta caracteres, não bytes.');

        $this->store($label)->assertSessionHasNoErrors();
        $this->assertSame($label, $this->storedLabel($label));

        $tooLong = $label.'çã';
        $this->assertSame(33, mb_strlen($tooLong));
        $this->store($tooLong)->assertSessionHasErrors(['label' => self::MAX_MESSAGE]);
        $this->assertSame(1, $this->higherYears());
    }

    #[Test]
    public function a_repeated_designation_for_the_same_institution_is_refused_but_a_school_year_may_share_it(): void
    {
        $this->store('2026/2027')->assertSessionHasNoErrors();
        $this->store('2026/2027')->assertSessionHasErrors(['label' => self::UNIQUE_MESSAGE]);

        // A escola e o superior já não colidem (E5): o «2026/2027» da escola coexiste.
        $this->inTenant($this->organization, fn () => AcademicYear::factory()->recycle($this->organization)->create(['label' => 'Escola 2026/2027']));
        $this->store('Escola 2026/2027')->assertSessionHasNoErrors();

        $this->assertSame(2, $this->higherYears());
    }

    #[Test]
    public function a_designation_differing_only_by_accents_or_case_never_ends_in_a_database_error(): void
    {
        $this->store('Edição 2026')->assertSessionHasNoErrors();

        // Em MySQL (utf8mb4_unicode_ci) «Edicao 2026» e «edição 2026» são a mesma designação para o
        // índice único: a validação tem de o dizer antes da base de dados. Em SQLite a comparação é
        // binária e são designações diferentes. Nos dois casos, nunca um erro de base de dados.
        foreach (['Edicao 2026', 'edição 2026'] as $variant) {
            $response = $this->store($variant);
            $response->assertStatus(302);
            if (DB::getDriverName() === 'mysql') {
                $response->assertSessionHasErrors(['label' => self::UNIQUE_MESSAGE]);
            }
        }
    }

    private function store(string $label, ?string $institution = null): TestResponse
    {
        return $this->actAs($this->teacher, $this->organization)->post('/superior/anos', [
            'label' => $label, 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => $institution,
        ]);
    }

    private function labelOf(int $length, string $prefix): string
    {
        return $prefix.str_repeat('x', $length - mb_strlen($prefix));
    }

    private function storedLabel(string $label): ?string
    {
        return $this->inTenant($this->organization, fn (): ?string => AcademicYear::query()->forHigherEducation()->where('label', $label)->value('label'));
    }

    private function higherYears(): int
    {
        return $this->inTenant($this->organization, fn (): int => AcademicYear::query()->where('education_level', EducationLevel::Higher)->count());
    }
}
