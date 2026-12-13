<?php

namespace Tests\Feature\Classes\OthersWork;

use App\Models\AcademicYear;
use App\Models\ClassSubstitution;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Classes\OthersWork\Concerns\BuildsOthersWorkFixtures;
use Tests\TestCase;

/**
 * «Enquanto esteve ausente» (E15-5): quem a abre, onde aparece a entrada e quando aparece a
 * linha de regresso na faixa da turma.
 */
class ClassOthersWorkAccessTest extends TestCase
{
    use BuildsOthersWorkFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootOthersWorkFixtures();
    }

    /**
     * @return array<string, mixed>
     */
    private function classPage(User $reader): array
    {
        return $this->as($reader)->get("/classes/{$this->class->ulid}")->assertOk()->viewData('page')['props'];
    }

    #[Test]
    public function who_teaches_the_class_without_being_an_observer_opens_it(): void
    {
        foreach ([$this->titular, $this->substitute, $this->coTeacher] as $reader) {
            $this->othersWorkPage($reader)->assertOk();
        }
    }

    #[Test]
    public function an_observer_and_a_member_without_a_relation_to_the_class_are_refused(): void
    {
        $this->othersWorkPage($this->observer)->assertForbidden();
        $this->othersWorkPage($this->outsider)->assertForbidden();
        // O responsável da organização gere as substituições, mas não abre a turma por isso.
        $this->othersWorkPage($this->owner)->assertForbidden();
    }

    #[Test]
    public function a_class_of_another_organization_does_not_exist_for_the_reader(): void
    {
        $other = Organization::factory()->institutional()->create();
        $foreign = app(CurrentOrganization::class)->runFor($other, function () use ($other): SchoolClass {
            $year = AcademicYear::factory()->recycle($other)->create(['starts_on' => '2026-09-14', 'ends_on' => '2027-06-30']);

            return SchoolClass::factory()->recycle($other)->create(['status' => 'active', 'academic_year_id' => $year->id]);
        });

        $this->as($this->titular)->get("/classes/{$foreign->ulid}/trabalho-de-outros")->assertNotFound();
    }

    #[Test]
    public function the_entry_on_the_class_page_reads_while_you_were_away_for_the_titular_and_others_work_for_the_rest(): void
    {
        $this->assertSame('Enquanto esteve ausente', $this->classPage($this->titular)['othersWork']['label']);
        $this->assertSame('Trabalho de outros professores', $this->classPage($this->substitute)['othersWork']['label']);
        $this->assertSame('Trabalho de outros professores', $this->classPage($this->coTeacher)['othersWork']['label']);
        $this->assertNull($this->classPage($this->observer)['othersWork']);

        $entry = $this->classPage($this->titular)['othersWork'];
        $this->assertTrue($entry['current']);
        $this->assertSame('Sílvio Substituto', $entry['name']);
        $this->assertStringContainsString('/trabalho-de-outros?substituicao=', $entry['href']);
    }

    #[Test]
    public function the_entry_stays_for_ninety_days_after_the_substitution_ends_and_then_goes(): void
    {
        $this->at('2027-01-20 12:00');
        $this->endSubstitution();

        $this->at('2027-04-20 09:00');
        $this->assertNotNull($this->classPage($this->titular)['othersWork']);

        $this->at('2027-04-21 09:00');
        $this->assertNull($this->classPage($this->titular)['othersWork']);
        // A página continua a abrir-se, com um intervalo livre.
        $this->othersWorkPage($this->titular)->assertOk();
    }

    #[Test]
    public function without_any_substitution_nothing_appears(): void
    {
        $this->inTenant(fn () => ClassSubstitution::query()->delete());

        $this->assertNull($this->classPage($this->titular)['othersWork']);
        $this->assertArrayNotHasKey('returnNotice', $this->classPage($this->titular)['classAccess']);

        $props = $this->othersWorkPage($this->titular)->assertOk()->viewData('page')['props'];
        $this->assertSame([], $props['substitutions']);
        $this->assertNull($props['selected']['substitution']);
    }

    #[Test]
    public function the_titular_who_returns_reads_a_line_in_the_class_band_and_nobody_else_does(): void
    {
        $this->at('2027-01-13 15:00');
        $this->taughtLesson($this->substitute, '2027-01-13 09:00:00');
        $this->taughtLesson($this->substitute, '2027-01-13 11:00:00');

        // Enquanto decorre, a faixa mostra a equipa; a linha de regresso não.
        $this->assertArrayNotHasKey('returnNotice', $this->classPage($this->titular)['classAccess']);

        $this->at('2027-01-20 12:00');
        $this->endSubstitution();
        $this->at('2027-01-21 08:30');

        $notice = $this->classPage($this->titular)['classAccess']['returnNotice'];
        $this->assertSame('Sílvio Substituto', $notice['name']);
        $this->assertSame('2027-01-11', $notice['from']);
        $this->assertSame('2027-01-20', $notice['to']);
        $this->assertSame(2, $notice['lessons']);
        $this->assertStringContainsString((string) $this->titular->id, $notice['dismiss_key']);
        $this->assertStringContainsString($notice['substitution'], $notice['dismiss_key']);

        $this->assertArrayNotHasKey('returnNotice', $this->classPage($this->coTeacher)['classAccess']);
        $this->assertArrayNotHasKey('returnNotice', $this->classPage($this->observer)['classAccess']);

        $this->at('2027-04-21 09:00');
        $this->assertArrayNotHasKey('returnNotice', $this->classPage($this->titular)['classAccess']);
    }

    #[Test]
    public function a_personal_account_has_no_substitutions_and_shows_nothing_without_an_error(): void
    {
        $teacher = User::factory()->create(['name' => 'Paula Pessoal']);
        $personal = $teacher->organizations()->firstOrFail();
        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $personal->id],
            ['plan_id' => Plan::where('key', 'pro')->firstOrFail()->id, 'status' => SubscriptionStatus::Active, 'starts_at' => Carbon::now()],
        );

        $class = app(CurrentOrganization::class)->runFor($personal, function () use ($personal, $teacher): SchoolClass {
            $year = AcademicYear::factory()->recycle($personal)->create(['starts_on' => '2026-09-14', 'ends_on' => '2027-06-30']);
            $class = SchoolClass::factory()->recycle($personal)->create(['status' => 'active', 'academic_year_id' => $year->id]);
            $class->teachers()->attach($teacher, ['role' => 'owner']);

            return $class;
        });

        $session = ['organization_id' => $personal->id];
        $props = $this->actingAs($teacher)->withSession($session)->get("/classes/{$class->ulid}")->assertOk()->viewData('page')['props'];
        $this->assertNull($props['othersWork']);
        $this->assertArrayNotHasKey('returnNotice', $props['classAccess']);

        $page = $this->actingAs($teacher)->withSession($session)->get("/classes/{$class->ulid}/trabalho-de-outros")->assertOk()->viewData('page')['props'];
        $this->assertSame([], $page['substitutions']);
        $this->assertSame([], $page['work']['lessons']);
    }
}
