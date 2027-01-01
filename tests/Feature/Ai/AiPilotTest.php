<?php

namespace Tests\Feature\Ai;

use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Services\Ai\Gateway\AiExclusions;
use App\Services\Ai\Gateway\AiUseCase;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/** The pilot list: off by default, per person, and fictitious students until said otherwise. */
class AiPilotTest extends TestCase
{
    use RefreshDatabase, SubscribesOrganizations;

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->seed(EntitlementsSeeder::class);
        $this->organization = $this->teacher->personalOrganization();
        $this->subscribeOrganizationTo($this->organization, 'institutional');
    }

    #[Test]
    public function it_is_off_by_default(): void
    {
        $this->nameAllStudentsAsFictitious();
        $this->actingAs($this->teacher);

        $this->assertFalse(config('lapis.ai.pilot.enabled'));
        $this->assertSame(AiExclusions::INTERNAL_DEMO_ONLY, $this->reason());
    }

    #[Test]
    public function the_listed_owner_may_try_it_with_fictitious_students(): void
    {
        $this->open();
        $this->nameAllStudentsAsFictitious();
        $this->actingAs($this->teacher);

        $this->assertNull($this->reason());
    }

    #[Test]
    public function one_real_name_closes_the_class_until_real_data_is_allowed(): void
    {
        $this->open();
        $this->actingAs($this->teacher);

        $this->assertSame(AiExclusions::INTERNAL_DEMO_ONLY, $this->reason());

        config(['lapis.ai.pilot.real_data' => true]);

        $this->assertNull($this->reason());
    }

    /** @return array<string, array{string, mixed}> */
    public static function closings(): array
    {
        return [
            'desligado' => ['lapis.ai.pilot.enabled', false],
            'outra pessoa' => ['lapis.ai.pilot.user_ids', '999999'],
            'outra organização' => ['lapis.ai.pilot.organization_ids', '999999'],
            'sem ninguém' => ['lapis.ai.pilot.user_ids', ''],
        ];
    }

    #[Test]
    #[DataProvider('closings')]
    public function any_condition_missing_closes_it(string $key, mixed $value): void
    {
        $this->open();
        config(['lapis.ai.pilot.real_data' => true, $key => $value]);
        $this->actingAs($this->teacher);

        $this->assertSame(AiExclusions::INTERNAL_DEMO_ONLY, $this->reason());
    }

    #[Test]
    public function another_member_of_the_organization_does_not_inherit_it(): void
    {
        $this->open();
        config(['lapis.ai.pilot.real_data' => true]);
        $colleague = User::factory()->create();
        $this->organization->members()->attach($colleague, ['joined_at' => now()]);
        $this->actingAs($colleague);

        $this->assertSame(AiExclusions::INTERNAL_DEMO_ONLY, $this->reason());
    }

    #[Test]
    public function a_support_session_and_a_support_class_stay_closed(): void
    {
        $this->open();
        config(['lapis.ai.pilot.real_data' => true]);
        $this->actingAs($this->teacher);

        $class = $this->class();
        $class->is_support_class = true;
        $this->assertSame(AiExclusions::SPECIAL_EDUCATION, $this->inTenant(fn () => app(AiExclusions::class)->reasonFor(AiUseCase::IndividualResultsAnalysis, $class)));

        request()->setLaravelSession($this->app['session.store']);
        request()->session()->put('impersonator_id', 1);
        $this->assertSame(AiExclusions::INTERNAL_DEMO_ONLY, $this->reason());
    }

    #[Test]
    public function the_pilot_does_not_open_the_use_cases_that_are_closed_in_the_code(): void
    {
        $this->open();
        config(['lapis.ai.pilot.real_data' => true]);
        $this->actingAs($this->teacher);

        $this->assertSame(AiExclusions::USE_CASE, $this->inTenant(fn () => app(AiExclusions::class)->reasonFor(AiUseCase::FollowupSynthesis, $this->class())));
    }

    #[Test]
    public function the_persons_own_sandbox_needs_no_organization_id(): void
    {
        $this->markAsSandbox();
        $this->open();
        config(['lapis.ai.pilot.organization_ids' => '']);
        $this->nameAllStudentsAsFictitious();
        $this->actingAs($this->teacher);

        $this->assertNull($this->reason());
    }

    #[Test]
    public function a_sandbox_never_takes_real_data_even_when_real_data_is_allowed(): void
    {
        // Um nome real posto antes da marca (a escrita recusa-o depois dela).
        $this->markAsSandbox();
        $this->open();
        config(['lapis.ai.pilot.real_data' => true]);
        $this->actingAs($this->teacher);

        $this->assertSame(AiExclusions::INTERNAL_DEMO_ONLY, $this->reason());

        // Nem listando o id da organização.
        config(['lapis.ai.pilot.organization_ids' => (string) $this->organization->getKey()]);
        $this->assertSame(AiExclusions::INTERNAL_DEMO_ONLY, $this->reason());
    }

    /** @return array<string, array{string, mixed}> */
    public static function sandboxClosings(): array
    {
        return [
            'desligado' => ['lapis.ai.pilot.enabled', false],
            'pessoa fora da lista' => ['lapis.ai.pilot.user_ids', '999999'],
        ];
    }

    #[Test]
    #[DataProvider('sandboxClosings')]
    public function the_sandbox_still_needs_the_switch_and_the_listed_person(string $key, mixed $value): void
    {
        $this->markAsSandbox();
        $this->open();
        $this->nameAllStudentsAsFictitious();
        config([$key => $value]);
        $this->actingAs($this->teacher);

        $this->assertSame(AiExclusions::INTERNAL_DEMO_ONLY, $this->reason());
    }

    #[Test]
    public function a_sandbox_in_a_support_session_stays_closed(): void
    {
        $this->markAsSandbox();
        $this->open();
        $this->nameAllStudentsAsFictitious();
        $this->actingAs($this->teacher);
        request()->setLaravelSession($this->app['session.store']);
        request()->session()->put('impersonator_id', 1);

        $this->assertSame(AiExclusions::INTERNAL_DEMO_ONLY, $this->reason());
    }

    private function markAsSandbox(): void
    {
        $this->organization->forceFill(['sandbox_of_user_id' => $this->teacher->getKey()])->save();
    }

    private function open(): void
    {
        config([
            'lapis.ai.pilot.enabled' => true,
            'lapis.ai.pilot.user_ids' => (string) $this->teacher->getKey(),
            'lapis.ai.pilot.organization_ids' => (string) $this->organization->getKey(),
        ]);
    }

    private function class(): SchoolClass
    {
        return $this->inTenant(fn () => SchoolClass::query()->where('label', '7.º A')->sole()->load('academicYear'));
    }

    private function reason(): ?string
    {
        $class = $this->class();

        return $this->inTenant(fn () => app(AiExclusions::class)->reasonFor(AiUseCase::IndividualResultsAnalysis, $class));
    }

    private function nameAllStudentsAsFictitious(): void
    {
        $this->inTenant(function (): void {
            foreach (StudentIdentity::query()->get() as $index => $identity) {
                $identity->update(['display_name' => 'Fictícia '.($index + 1)]);
            }
        });
    }

    private function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }
}
