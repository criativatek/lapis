<?php

namespace Tests\Feature\Classroom;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\Lesson;
use App\Models\LessonStatus;
use App\Models\LessonSummary;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\Feature\Lessons\Concerns\BuildsLessonFixtures;
use Tests\TestCase;

/**
 * A Sala de Aula é do básico/secundário. Um professor que também tem uma unidade
 * curricular no Ensino Superior não a vê nem a abre a partir de lá: uma aula de
 * uma UC dá 404 em `/sala-de-aula?aula=` (a guarda `school-class` não chega lá,
 * porque a aula vem na query) e a navegação do superior nunca a oferece.
 */
class ClassroomHigherEducationTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsLessonFixtures, RefreshDatabase;

    private SchoolClass $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->bootLessonFixtures();
        config(['lapis.classroom.enabled' => true]);
    }

    /** A UC criada pelo mesmo percurso HTTP que a docente usa (dados fictícios). */
    private function teachAHigherEducationUnit(): void
    {
        $this->teacher->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($this->organization, $this->teacher, ['higher_education'], 90, 'Piloto fictício');
        $this->acceptHigherEducationConditions($this->organization);
        $this->teacher->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();

        $this->asTeacher()->post('/superior/anos', ['label' => '2026/2027 Fictício', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => 'Instituição Fictícia'])->assertSessionHasNoErrors();
        $year = $this->inTenant($this->organization, fn () => AcademicYear::query()->where('education_level', EducationLevel::Higher)->sole());
        $this->asTeacher()->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Unidade Fictícia', 'code' => 'UF01', 'label' => 'Turma Fictícia'])->assertSessionHasNoErrors();
        $this->unit = $this->inTenant($this->organization, fn () => SchoolClass::query()->where('academic_year_id', $year->id)->sole());
    }

    /** Uma aula na UC: o superior não as cria, por isso só existe importada ou forjada. */
    private function lessonIn(SchoolClass $class, string $summary): Lesson
    {
        return $this->inTenant($this->organization, function () use ($class, $summary): Lesson {
            $lesson = Lesson::create([
                'class_id' => $class->id,
                'starts_at' => '2026-10-08 09:30:00',
                'ends_at' => '2026-10-08 10:20:00',
                'status' => LessonStatus::Preparation,
                'created_by' => $this->teacher->id,
            ]);
            LessonSummary::create(['lesson_id' => $lesson->id, 'content' => $summary, 'homework' => 'TPC da UC fictícia']);

            return $lesson;
        });
    }

    #[Test]
    public function a_lesson_of_a_higher_education_unit_is_not_found(): void
    {
        $this->teachAHigherEducationUnit();
        $school = $this->makeLesson();
        $higher = $this->lessonIn($this->unit, 'Sumário da unidade curricular fictícia');

        // O controlo: a mesma pessoa, na mesma organização, abre a aula da escola.
        $this->asTeacher()->get('/sala-de-aula?aula='.$school->ulid)->assertOk();

        $this->asTeacher()->get('/sala-de-aula?aula='.$higher->ulid)->assertNotFound();
    }

    #[Test]
    public function the_lesson_page_of_a_unit_never_offers_it(): void
    {
        $this->teachAHigherEducationUnit();
        $higher = $this->lessonIn($this->unit, 'Sumário da unidade curricular fictícia');

        // A página da aula de uma UC já não existe para a escola — logo o botão também não.
        $this->asTeacher()->get('/lessons/'.$higher->ulid)->assertNotFound();
    }

    #[Test]
    public function the_higher_education_navigation_never_offers_it(): void
    {
        // Hoje nenhuma navegação a oferece (a entrada no menu é a PR-2): este teste é a
        // guarda para essa PR — quando a entrada chegar à escola, tem de continuar fora daqui.
        $this->teachAHigherEducationUnit();

        $props = $this->asTeacher()->get('/superior')->assertOk()->viewData('page')['props'];
        $json = json_encode($props, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('sala-de-aula', $json);
        $this->assertStringNotContainsString('Sala de Aula', $json);
    }

    #[Test]
    public function a_year_marked_higher_is_excluded_even_without_the_capability(): void
    {
        // Sem a capacidade e com o nível forjado diretamente: a regra é do ano, não da navegação.
        $lesson = $this->makeLesson();
        $this->inTenant($this->organization, fn () => AcademicYear::query()->whereKey($this->schoolClass->academic_year_id)
            ->update(['education_level' => EducationLevel::Higher]));

        $this->asTeacher()->get('/sala-de-aula?aula='.$lesson->ulid)->assertNotFound();
        $this->asTeacher()->get('/sala-de-aula')->assertOk();
    }

    #[Test]
    public function a_class_whose_year_is_not_visible_here_is_excluded(): void
    {
        // O ano da turma é de outra organização (dados forjados ou importados mal): o âmbito
        // global não o encontra, o ano fica `null` — e a aula não abre (falha para o lado seguro).
        $lesson = $this->makeLesson();
        $stranger = User::factory()->create();
        $theirs = $stranger->personalOrganization();
        $foreignYear = $this->inTenant($theirs, fn () => AcademicYear::factory()->recycle($theirs)
            ->create(['starts_on' => '2026-09-01', 'ends_on' => '2027-06-30']));
        SchoolClass::withoutGlobalScopes()->whereKey($this->schoolClass->id)->update(['academic_year_id' => $foreignYear->id]);

        $this->asTeacher()->get('/sala-de-aula?aula='.$lesson->ulid)->assertNotFound();
    }
}
