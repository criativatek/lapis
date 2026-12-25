<?php

namespace Tests\Feature\AcademicYears;

use App\Actions\ConfigSharing\PrepareAcademicYear;
use App\Actions\ConfigSharing\PrepareYearConflictException;
use App\Actions\ConfigSharing\PrepareYearSequences;
use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\AssessmentProfile;
use App\Models\LessonSequence;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * «Preparar o ano letivo», blocos dos perfis e das sequências, num ano encerrado
 * ou arquivado: a mesma regra das turmas (ver PrepareClassesInClosedYearTest).
 * O controlador recusa, as ações recusam também e a página não oferece
 * candidatos, explicando porquê. Tudo fictício.
 */
class PrepareProfilesAndSequencesInClosedYearTest extends TestCase
{
    use RefreshDatabase, SubscribesOrganizations;

    private User $teacher;

    private AssessmentProfile $sourceProfile;

    private LessonSequence $sourceSequence;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        // As sequências são do módulo das aulas (Pro).
        $this->subscribeOrganizationTo($this->teacher->personalOrganization(), 'pro');

        $this->sourceProfile = $this->inTenant(fn (): AssessmentProfile => AssessmentProfile::where('name', 'Português – 7.º Ano')->firstOrFail());

        $this->sourceSequence = $this->inTenant(function (): LessonSequence {
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();
            $sequence = LessonSequence::create([
                'user_id' => $this->teacher->id,
                'subject_id' => $class->subject_id,
                'academic_year_id' => $class->academic_year_id,
                'grade_level' => '7.º',
                'name' => 'Domínio 1',
            ]);
            $sequence->items()->create(['position' => 1, 'summary' => 'Apresentação']);

            return $sequence;
        });
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    private function asTeacher(): static
    {
        return $this->actingAs($this->teacher)->withSession(['organization_id' => $this->teacher->personalOrganization()->id]);
    }

    private function target(AcademicYearStatus $status): AcademicYear
    {
        return $this->inTenant(fn (): AcademicYear => AcademicYear::factory()
            ->recycle($this->teacher->personalOrganization())
            ->create(['label' => '2027/2028', 'starts_on' => '2027-09-01', 'ends_on' => '2028-08-31', 'status' => $status]));
    }

    private function createdIn(AcademicYear $year): int
    {
        return $this->inTenant(fn (): int => AssessmentProfile::where('academic_year_id', $year->id)->count()
            + LessonSequence::where('academic_year_id', $year->id)->count());
    }

    private static function profilesRefusal(string $word): string
    {
        return "O ano letivo 2027/2028 já está {$word} e não recebe perfis de avaliação novos. Escolha o ano letivo ativo (ou um em rascunho) para preparar os perfis.";
    }

    private static function sequencesRefusal(string $word): string
    {
        return "O ano letivo 2027/2028 já está {$word} e não recebe sequências de aulas novas. Escolha o ano letivo ativo (ou um em rascunho) para preparar as sequências.";
    }

    /**
     * @return array<string, array{0: AcademicYearStatus, 1: string}>
     */
    public static function closedStatuses(): array
    {
        return [
            'encerrado' => [AcademicYearStatus::Closed, 'encerrado'],
            'arquivado' => [AcademicYearStatus::Archived, 'arquivado'],
        ];
    }

    #[Test]
    #[DataProvider('closedStatuses')]
    public function preparing_profiles_and_sequences_in_a_closed_or_archived_year_is_refused(AcademicYearStatus $status, string $word): void
    {
        $target = $this->target($status);
        $url = "/academic-years/{$target->ulid}/prepare";

        $this->asTeacher()->post($url, ['profiles' => [$this->sourceProfile->ulid]])
            ->assertSessionHasErrors(['profiles' => self::profilesRefusal($word)]);
        $this->asTeacher()->post($url, ['sequences' => [$this->sourceSequence->ulid]])
            ->assertSessionHasErrors(['sequences' => self::sequencesRefusal($word)]);

        $this->assertSame(0, $this->createdIn($target));
    }

    #[Test]
    #[DataProvider('closedStatuses')]
    public function the_page_offers_no_profile_or_sequence_candidates_and_says_why(AcademicYearStatus $status, string $word): void
    {
        $target = $this->target($status);

        $this->asTeacher()->get("/academic-years/{$target->ulid}/prepare")->assertOk()->assertInertia(
            fn (Assert $page) => $page
                ->where('can.profiles', true)
                ->where('can.sequences', true)
                ->where('groups', [])
                ->where('sequenceGroups', [])
                ->where('profilesBlocked', self::profilesRefusal($word))
                ->where('sequencesBlocked', self::sequencesRefusal($word)),
        );
    }

    #[Test]
    #[DataProvider('closedStatuses')]
    public function the_actions_themselves_refuse_a_closed_year(AcademicYearStatus $status, string $word): void
    {
        $target = $this->target($status);

        $actions = [
            'profiles' => fn () => app(PrepareAcademicYear::class)->handle($target, [$this->sourceProfile->ulid], $this->teacher),
            'sequences' => fn () => app(PrepareYearSequences::class)->handle($target, [$this->sourceSequence->ulid], $this->teacher),
        ];

        foreach ($actions as $field => $action) {
            try {
                $this->inTenant($action);
                $this->fail('A ação devia recusar um ano fechado.');
            } catch (PrepareYearConflictException $exception) {
                $this->assertSame($field, $exception->field);
                $this->assertStringContainsString("já está {$word}", $exception->getMessage());
            }
        }

        $this->assertSame(0, $this->createdIn($target));
    }

    #[Test]
    #[DataProvider('openStatuses')]
    public function an_open_year_still_receives_prepared_profiles_and_sequences(AcademicYearStatus $status): void
    {
        $target = $this->target($status);
        $url = "/academic-years/{$target->ulid}/prepare";

        $this->asTeacher()->get($url)->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('profilesBlocked', null)->where('sequencesBlocked', null),
        );

        $this->asTeacher()->post($url, ['profiles' => [$this->sourceProfile->ulid], 'sequences' => [$this->sourceSequence->ulid]])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, $this->createdIn($target));
    }

    /**
     * @return array<string, array{0: AcademicYearStatus}>
     */
    public static function openStatuses(): array
    {
        return [
            'rascunho' => [AcademicYearStatus::Draft],
            'ativo' => [AcademicYearStatus::Active],
        ];
    }
}
