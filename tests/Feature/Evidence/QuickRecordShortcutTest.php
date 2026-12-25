<?php

namespace Tests\Feature\Evidence;

use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\EducationLevel;
use App\Models\Lesson;
use App\Models\LessonOutcome;
use App\Models\Module;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Evidence\Concerns\BuildsFollowupFixtures;
use Tests\TestCase;

/**
 * «Registar» — o atalho do telemóvel (/registar, manifesto). O relógio está
 * parado a 12/10/2026 às 10:00 de Lisboa (BuildsFollowupFixtures).
 *
 * Leva à turma só quando é inequívoca; em qualquer dúvida pergunta. Só turmas
 * em que a pessoa pode registar, da organização corrente, de anos em curso.
 * Nada pessoal no endereço.
 */
class QuickRecordShortcutTest extends TestCase
{
    use BuildsFollowupFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Página nova: um `public/build` anterior a ela não a tem no manifesto.
        $this->withoutVite();
        $this->bootFollowupFixtures();
    }

    private function lessonAt(string $startsAt, ?SchoolClass $class = null, array $attributes = []): Lesson
    {
        return $this->makeLesson(array_merge(['class_id' => ($class ?? $this->schoolClass)->id, 'starts_at' => $startsAt], $attributes));
    }

    private function quick(string $query = ''): TestResponse
    {
        return $this->asTeacher()->get('/registar'.$query);
    }

    /** O destino do redirecionamento, sem o esquema e o anfitrião. */
    private function location(TestResponse $response): string
    {
        $response->assertRedirect();
        $parts = parse_url((string) $response->headers->get('Location'));

        return ($parts['path'] ?? '').(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    private function giveBasePlan(): void
    {
        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $this->organization->id)->delete();
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $this->organization->id,
            'plan_id' => Plan::query()->where('key', 'base')->firstOrFail()->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);
        app(Entitlements::class)->flush();
    }

    // ------------------------------------------------------------ redirects

    #[Test]
    public function a_single_current_lesson_opens_its_records_page_with_the_lesson(): void
    {
        $this->secondClass();
        $lesson = $this->lessonAt('2026-10-12 09:30:00');

        $this->assertSame(
            '/classes/'.$this->schoolClass->ulid.'/records?aula='.$lesson->ulid.'&voltar=/registar',
            $this->location($this->quick()),
        );
    }

    #[Test]
    public function a_lesson_about_to_start_counts_and_one_that_ended_half_an_hour_ago_does_not(): void
    {
        $other = $this->secondClass();
        // 09:00–09:30 acabou há 30 minutos: fora da janela.
        $this->lessonAt('2026-10-12 08:40:00', $other, ['ends_at' => '2026-10-12 09:30:00']);
        // Começa daqui a 10 minutos: já é a de agora.
        $soon = $this->lessonAt('2026-10-12 10:10:00');

        $this->assertSame(
            '/classes/'.$this->schoolClass->ulid.'/records?aula='.$soon->ulid.'&voltar=/registar',
            $this->location($this->quick()),
        );
    }

    #[Test]
    public function two_simultaneous_lessons_are_never_guessed(): void
    {
        $other = $this->secondClass();
        $first = $this->lessonAt('2026-10-12 09:30:00');
        $second = $this->lessonAt('2026-10-12 09:45:00', $other);
        $later = $this->lessonAt('2026-10-12 14:00:00', $other);

        $this->quick()->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('records/Quick')
            ->where('lessonsAvailable', true)
            ->has('lessons', 3)
            ->where('lessons.0.ulid', $first->ulid)
            ->where('lessons.0.current', true)
            ->where('lessons.0.starts_at', '09:30')
            ->where('lessons.1.ulid', $second->ulid)
            ->where('lessons.1.current', true)
            ->where('lessons.2.ulid', $later->ulid)
            ->where('lessons.2.current', false)
            ->where('lessons.2.href', '/classes/'.$other->ulid.'/records?aula='.$later->ulid.'&voltar=/registar')
            ->has('classes', 2));
    }

    #[Test]
    public function without_lessons_a_single_class_opens_directly(): void
    {
        $this->assertSame('/classes/'.$this->schoolClass->ulid.'/records?voltar=/registar', $this->location($this->quick()));
    }

    #[Test]
    public function a_single_class_with_its_one_lesson_of_today_carries_it(): void
    {
        $lesson = $this->lessonAt('2026-10-12 15:00:00');

        $this->assertSame(
            '/classes/'.$this->schoolClass->ulid.'/records?aula='.$lesson->ulid.'&voltar=/registar',
            $this->location($this->quick()),
        );
    }

    #[Test]
    public function several_classes_without_a_current_lesson_show_the_choice(): void
    {
        $this->secondClass();
        $this->lessonAt('2026-10-12 15:00:00');

        $this->quick()->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('records/Quick')
            ->has('lessons', 1)
            ->where('lessons.0.current', false)
            ->has('classes', 2)
            ->where('classes.0.href', fn (string $href): bool => preg_match('#^/classes/[0-9A-Za-z]{26}/records\?voltar=/registar$#', $href) === 1));
    }

    #[Test]
    public function escolher_always_shows_the_choice(): void
    {
        $this->lessonAt('2026-10-12 09:30:00');

        $this->quick('?escolher=1')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('records/Quick')
            ->has('lessons', 1)
            ->where('lessons.0.current', true)
            ->has('classes', 1));
    }

    // ------------------------------------------------------------ who sees what

    #[Test]
    public function a_colleagues_class_and_lessons_are_never_listed(): void
    {
        $this->secondClass();
        $colleagueClass = $this->inTenant($this->organization, fn (): SchoolClass => SchoolClass::factory()->recycle($this->organization)->create([
            'academic_year_id' => $this->schoolClass->academic_year_id,
            'subject_id' => Subject::factory()->recycle($this->organization)->create()->id,
            'label' => '9.º C',
        ]));
        $this->colleagueTeaching($colleagueClass);
        $this->lessonAt('2026-10-12 09:30:00', $colleagueClass);

        // Observador numa turma: consulta, não regista.
        $observed = $this->inTenant($this->organization, fn (): SchoolClass => SchoolClass::factory()->recycle($this->organization)->create([
            'academic_year_id' => $this->schoolClass->academic_year_id,
            'subject_id' => Subject::factory()->recycle($this->organization)->create()->id,
            'label' => '9.º D',
        ]));
        $this->inTenant($this->organization, fn () => $observed->teachers()->attach($this->teacher, ['role' => 'observer']));

        $this->quick('?escolher=1')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('lessons', 0)
            ->has('classes', 2)
            ->where('classes', fn ($classes): bool => collect($classes)->pluck('label')->intersect(['9.º C', '9.º D'])->isEmpty()));
    }

    #[Test]
    public function another_organizations_classes_are_never_listed(): void
    {
        $this->secondClass();
        $otherOrganization = User::factory()->create()->personalOrganization();
        $this->subscribeToPro($otherOrganization);
        $foreign = $this->inTenant($otherOrganization, function () use ($otherOrganization): SchoolClass {
            $class = SchoolClass::factory()->recycle($otherOrganization)->create([
                'academic_year_id' => AcademicYear::factory()->recycle($otherOrganization)->create(['starts_on' => '2026-09-01', 'ends_on' => '2027-06-30'])->id,
                'label' => '10.º X',
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);
            Lesson::create(['class_id' => $class->id, 'starts_at' => '2026-10-12 09:30:00', 'ends_at' => '2026-10-12 10:20:00', 'status' => 'preparation', 'created_by' => $this->teacher->id]);

            return $class;
        });

        $this->quick()->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('lessons', 0)
            ->has('classes', 2)
            ->where('classes', fn ($classes): bool => ! collect($classes)->pluck('ulid')->contains($foreign->ulid)));
    }

    #[Test]
    public function classes_of_an_archived_year_and_archived_classes_are_left_out(): void
    {
        $archivedYearClass = $this->inTenant($this->organization, function (): SchoolClass {
            $class = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => AcademicYear::factory()->recycle($this->organization)->create([
                    'starts_on' => '2025-09-01', 'ends_on' => '2026-06-30', 'status' => AcademicYearStatus::Archived,
                ])->id,
                'label' => '6.º Z',
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            return $class;
        });
        $archivedClass = $this->secondClass('8.º Arquivada');
        $this->inTenant($this->organization, fn () => $archivedClass->forceFill(['archived_at' => now()])->save());
        $this->lessonAt('2026-10-12 09:30:00', $archivedClass);

        // Só sobra uma turma, sem aula de agora: abre-a diretamente.
        $this->assertSame('/classes/'.$this->schoolClass->ulid.'/records?voltar=/registar', $this->location($this->quick()));

        $this->quick('?escolher=1')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('lessons', 0)
            ->has('classes', 1)
            ->where('classes.0.ulid', $this->schoolClass->ulid)
            ->where('classes', fn ($classes): bool => ! collect($classes)->pluck('ulid')->contains($archivedYearClass->ulid)));
    }

    #[Test]
    public function a_lesson_that_did_not_happen_is_left_out(): void
    {
        $other = $this->secondClass();
        $this->lessonAt('2026-10-12 09:30:00', $other, ['outcome' => LessonOutcome::NotHeld]);
        $this->lessonAt('2026-10-12 09:30:00', null, ['outcome' => LessonOutcome::TeacherAbsent]);
        $held = $this->lessonAt('2026-10-12 10:05:00', $other);

        $this->assertSame(
            '/classes/'.$other->ulid.'/records?aula='.$held->ulid.'&voltar=/registar',
            $this->location($this->quick()),
        );
    }

    #[Test]
    public function without_classes_the_page_says_so(): void
    {
        $this->inTenant($this->organization, fn () => $this->schoolClass->teachers()->detach($this->teacher));

        $this->quick()->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('records/Quick')
            ->has('classes', 0)
            ->has('lessons', 0));
    }

    #[Test]
    public function a_teacher_with_a_higher_education_unit_never_sees_it_in_registar(): void
    {
        // Na mesma conta, com a mesma docente, uma unidade curricular do ensino superior.
        $unit = $this->inTenant($this->organization, function (): SchoolClass {
            $year = AcademicYear::factory()->recycle($this->organization)->create([
                'label' => '2026/2027 Superior', 'status' => AcademicYearStatus::Active,
                'education_level' => EducationLevel::Higher, 'institution_name' => 'Instituição Fictícia',
            ]);
            $class = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $year->id,
                'subject_id' => Subject::factory()->recycle($this->organization)->create()->id,
                'label' => 'Unidade Fictícia',
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            return $class;
        });

        // Com uma só turma da escola, o atalho continua inequívoco e a UC não conta.
        $this->assertSame(
            '/classes/'.$this->schoolClass->ulid.'/records?voltar=/registar',
            $this->location($this->quick()),
        );

        $this->quick('?escolher=1')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('classes', 1)
            ->where('classes.0.ulid', $this->schoolClass->ulid)
            ->where('classes', fn ($classes): bool => ! collect($classes)->pluck('ulid')->contains($unit->ulid)));
    }

    // ------------------------------------------------------------ access

    #[Test]
    public function a_guest_goes_to_the_login_and_comes_back_to_registar(): void
    {
        $this->get('/registar')->assertRedirect('/login');

        $this->post(route('login.store'), ['email' => $this->teacher->email, 'password' => 'password'])
            ->assertRedirect('/registar');
    }

    #[Test]
    public function without_the_lessons_module_only_the_classes_are_offered(): void
    {
        $this->giveBasePlan();
        $this->secondClass();
        $this->lessonAt('2026-10-12 09:30:00');

        $this->quick()->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('records/Quick')
            ->where('lessonsAvailable', false)
            ->has('lessons', 0)
            ->has('classes', 2));
    }

    #[Test]
    public function without_the_records_module_the_answer_is_the_records_groups_own(): void
    {
        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $this->organization->id,
            'module_id' => Module::query()->where('key', 'records')->firstOrFail()->id,
            'enabled' => false,
        ]);
        app(Entitlements::class)->flush();

        $records = $this->asTeacher()->get('/records');
        $quick = $this->quick();

        $this->assertSame($records->getStatusCode(), $quick->getStatusCode());
        $records->assertInertia(fn (AssertableInertia $page) => $page->component('ModuleUnavailable'));
        $quick->assertInertia(fn (AssertableInertia $page) => $page->component('ModuleUnavailable'));
    }

    #[Test]
    public function the_redirect_carries_only_ulids_and_fixed_words(): void
    {
        $this->inTenant($this->organization, fn () => $this->schoolClass->forceFill(['label' => '7.º A Português'])->save());
        $this->enroll('Beatriz Fonseca');
        $this->lessonAt('2026-10-12 09:30:00');

        $location = $this->location($this->quick());

        $this->assertMatchesRegularExpression('#^/classes/[0-9A-Za-z]{26}/records\?aula=[0-9A-Za-z]{26}&voltar=/registar$#', $location);
        $this->assertStringNotContainsString('Beatriz', urldecode($location));
        $this->assertStringNotContainsString('7.º', urldecode($location));
    }

    // ------------------------------------------------------------ the way back

    #[Test]
    public function the_records_page_offers_to_change_class_when_it_came_from_registar(): void
    {
        $lesson = $this->lessonAt('2026-10-12 09:30:00');

        $this->asTeacher()->get('/classes/'.$this->schoolClass->ulid.'/records?aula='.$lesson->ulid.'&voltar=/registar')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('records/Show')
                ->where('lessonContext.ulid', $lesson->ulid)
                ->where('backUrl', '/registar?escolher=1')
                ->where('backLabel', 'Mudar de turma'));
    }

    #[Test]
    public function an_arbitrary_back_url_is_still_refused(): void
    {
        $this->asTeacher()->get('/classes/'.$this->schoolClass->ulid.'/records?voltar='.urlencode('/registar-outra'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('backUrl', null));
    }
}
