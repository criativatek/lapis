<?php

namespace Tests\Feature\Classes;

use App\Actions\Classes\GuardProfileAssociation;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\AuditEvent;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * B3 e B2 da associação do perfil a partir do F1 (`PUT classes/{class}/profile`
 * com `expected_profile_version`):
 * - B3: um ecrã aberto antes não substitui um perfil associado entretanto;
 * - B2: um perfil de outro ano de escolaridade só com escolha explícita.
 * Quem não envia o esperado (a ficha da turma) continua como sempre.
 */
class GuardedProfileAssociationTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected Organization $organization;

    protected AcademicYear $year;

    protected Subject $subject;

    protected SchoolClass $class;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->teacher = User::factory()->create(['name' => 'Ana Titular']);
        $this->organization = $this->teacher->personalOrganization();

        $this->inTenant(function (): void {
            $this->year = AcademicYear::factory()->recycle($this->organization)->create();
            $this->subject = Subject::factory()->recycle($this->organization)->create();
            $this->class = SchoolClass::factory()->recycle($this->organization)->create([
                'label' => '7.º B',
                'grade_level' => '7.º',
                'academic_year_id' => $this->year->id,
                'subject_id' => $this->subject->id,
                'assessment_profile_version_id' => null,
            ]);
            $this->class->teachers()->attach($this->teacher, ['role' => 'owner']);
        });
    }

    protected function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    /**
     * @param  list<string>  $gradeLevels
     */
    private function activeProfile(string $name, array $gradeLevels = ['7.º'], ?Organization $organization = null): AssessmentProfileVersion
    {
        $organization ??= $this->organization;

        return app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $name, $gradeLevels): AssessmentProfileVersion {
            $profile = AssessmentProfile::factory()->recycle($organization)->withGradeLevels($gradeLevels)->create([
                'academic_year_id' => $organization->is($this->organization) ? $this->year->id : AcademicYear::factory()->recycle($organization)->create()->id,
                'subject_id' => $organization->is($this->organization) ? $this->subject->id : Subject::factory()->recycle($organization)->create()->id,
                'name' => $name,
            ]);

            $version = AssessmentProfileVersion::factory()->recycle($organization)->create([
                'assessment_profile_id' => $profile->id,
                'status' => 'active',
            ]);
            $profile->forceFill(['current_version_id' => $version->id])->save();

            return $version;
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return TestResponse<Response>
     */
    private function associate(array $payload): TestResponse
    {
        return $this->actingAs($this->teacher)
            ->withSession(['organization_id' => $this->organization->id])
            ->from("/classes/{$this->class->ulid}/instruments/create")
            ->put("/classes/{$this->class->ulid}/profile", $payload);
    }

    private function currentVersionId(): ?int
    {
        return SchoolClass::withoutGlobalScopes()->find($this->class->id)->assessment_profile_version_id;
    }

    private function auditCount(): int
    {
        return $this->inTenant(fn () => AuditEvent::query()->where('event', 'class.updated')->count());
    }

    /** Todos os registos de auditoria da organização, de qualquer tipo. */
    private function allAuditCount(): int
    {
        return $this->inTenant(fn () => AuditEvent::query()->count());
    }

    private function giveTheClass(AssessmentProfileVersion $version): void
    {
        $this->inTenant(fn () => $this->class->forceFill(['assessment_profile_version_id' => $version->id])->save());
    }

    #[Test]
    public function with_the_expected_state_right_the_profile_is_associated_and_audited(): void
    {
        $version = $this->activeProfile('Matemática 7.º');

        $this->associate(['assessment_profile_version_id' => $version->id, 'expected_profile_version' => null])
            ->assertSessionHasNoErrors()
            ->assertRedirect("/classes/{$this->class->ulid}/instruments/create");

        $this->assertSame($version->id, $this->currentVersionId());
        $this->assertSame(1, $this->auditCount());
    }

    #[Test]
    public function a_stale_expected_state_changes_nothing_and_says_what_the_class_uses_now(): void
    {
        $otherTab = $this->activeProfile('Matemática — outro separador');
        $stale = $this->activeProfile('Matemática 7.º');
        $this->giveTheClass($otherTab);
        $auditBefore = $this->auditCount();
        $allAuditBefore = $this->allAuditCount();

        $response = $this->associate(['assessment_profile_version_id' => $stale->id, 'expected_profile_version' => null])
            ->assertSessionHasErrors('expected_profile_version');

        $this->assertStringContainsString('«Matemática — outro separador»', session('errors')->first('expected_profile_version'));
        $response->assertRedirect("/classes/{$this->class->ulid}/instruments/create");
        $this->assertSame($otherTab->id, $this->currentVersionId());
        $this->assertSame($auditBefore, $this->auditCount());
        $this->assertSame($allAuditBefore, $this->allAuditCount());
    }

    #[Test]
    public function an_expected_profile_that_was_removed_meanwhile_is_refused_too(): void
    {
        $seen = $this->activeProfile('Matemática A');
        $wanted = $this->activeProfile('Matemática B');

        $this->associate(['assessment_profile_version_id' => $wanted->id, 'expected_profile_version' => $seen->ulid])
            ->assertSessionHasErrors('expected_profile_version');

        $this->assertNull($this->currentVersionId());
        $this->assertSame(0, $this->auditCount());
    }

    #[Test]
    public function an_explicit_replacement_with_the_current_profile_expected_goes_through_the_usual_swap(): void
    {
        $current = $this->activeProfile('Matemática A');
        $wanted = $this->activeProfile('Matemática B');
        $this->giveTheClass($current);

        $this->associate(['assessment_profile_version_id' => $wanted->id, 'expected_profile_version' => $current->ulid])
            ->assertSessionHasNoErrors();

        $this->assertSame($wanted->id, $this->currentVersionId());
        $event = $this->inTenant(fn () => AuditEvent::query()->where('event', 'class.updated')->latest('id')->firstOrFail());
        $this->assertSame($current->id, $event->properties['from_profile_version_id']);
        $this->assertSame($wanted->id, $event->properties['to_profile_version_id']);
    }

    #[Test]
    public function asking_for_the_profile_the_class_already_got_meanwhile_changes_nothing_and_is_not_an_error(): void
    {
        $version = $this->activeProfile('Matemática 7.º');
        $this->giveTheClass($version);

        $this->associate(['assessment_profile_version_id' => $version->id, 'expected_profile_version' => null])
            ->assertSessionHasNoErrors();

        $this->assertSame($version->id, $this->currentVersionId());
        $this->assertSame(0, $this->auditCount());
    }

    #[Test]
    public function an_expected_profile_of_another_organization_is_rejected(): void
    {
        $stranger = User::factory()->create();
        $foreign = $this->activeProfile('Perfil alheio', ['7.º'], $stranger->personalOrganization());
        $version = $this->activeProfile('Matemática 7.º');

        $this->associate(['assessment_profile_version_id' => $version->id, 'expected_profile_version' => $foreign->ulid])
            ->assertSessionHasErrors('expected_profile_version');

        $this->assertNull($this->currentVersionId());
        $this->assertSame(0, $this->auditCount());
    }

    #[Test]
    public function a_profile_of_another_grade_level_asks_for_an_explicit_choice_first(): void
    {
        $version = $this->activeProfile('Matemática 8.º', ['8.º']);

        $this->associate(['assessment_profile_version_id' => $version->id, 'expected_profile_version' => null])
            ->assertSessionHasErrors('grade_level_confirmed');

        $this->assertStringContainsString('8.º', session('errors')->first('grade_level_confirmed'));
        $this->assertNull($this->currentVersionId());
        $this->assertSame(0, $this->auditCount());
    }

    #[Test]
    public function with_the_explicit_choice_a_profile_of_another_grade_level_is_associated(): void
    {
        $version = $this->activeProfile('Matemática 8.º', ['8.º']);

        $this->associate([
            'assessment_profile_version_id' => $version->id,
            'expected_profile_version' => null,
            'grade_level_confirmed' => true,
        ])->assertSessionHasNoErrors();

        $this->assertSame($version->id, $this->currentVersionId());
    }

    #[Test]
    public function a_profile_covering_the_class_grade_level_among_others_needs_no_confirmation(): void
    {
        $version = $this->activeProfile('Matemática 7.º e 8.º', ['7.º', '8.º']);

        $this->associate(['assessment_profile_version_id' => $version->id, 'expected_profile_version' => null])
            ->assertSessionHasNoErrors();

        $this->assertSame($version->id, $this->currentVersionId());
    }

    #[Test]
    public function without_a_grade_level_on_the_class_or_on_the_profile_nothing_is_asked(): void
    {
        $withoutGradeLevel = $this->activeProfile('Matemática geral', []);

        $this->associate(['assessment_profile_version_id' => $withoutGradeLevel->id, 'expected_profile_version' => null])
            ->assertSessionHasNoErrors();
        $this->assertSame($withoutGradeLevel->id, $this->currentVersionId());

        $this->inTenant(fn () => SchoolClass::query()->whereKey($this->class->id)->update(['grade_level' => null, 'assessment_profile_version_id' => null]));
        $eighth = $this->activeProfile('Matemática 8.º', ['8.º']);

        $this->associate(['assessment_profile_version_id' => $eighth->id, 'expected_profile_version' => null])
            ->assertSessionHasNoErrors();
        $this->assertSame($eighth->id, $this->currentVersionId());
    }

    #[Test]
    public function the_class_page_without_the_expected_state_still_swaps_as_before(): void
    {
        $current = $this->activeProfile('Matemática A');
        $eighth = $this->activeProfile('Matemática 8.º', ['8.º']);
        $this->giveTheClass($current);

        $this->actingAs($this->teacher)
            ->withSession(['organization_id' => $this->organization->id])
            ->from("/classes/{$this->class->ulid}")
            ->put("/classes/{$this->class->ulid}/profile", ['assessment_profile_version_id' => $eighth->id])
            ->assertSessionHasNoErrors()
            ->assertRedirect("/classes/{$this->class->ulid}");

        $this->assertSame($eighth->id, $this->currentVersionId());
        $this->assertSame(1, $this->auditCount());
    }

    /** Uma classificação proposta na turma: a troca de perfil passa a ser uma migração auditável. */
    private function giveTheClassADecision(AssessmentProfileVersion $version): void
    {
        $this->inTenant(function () use ($version): void {
            $period = AcademicPeriod::factory()->recycle($this->organization)->create(['academic_year_id' => $this->year->id]);
            $enrollment = Enrollment::factory()->recycle($this->organization)->create(['class_id' => $this->class->id]);

            Classification::create([
                'enrollment_id' => $enrollment->id,
                'academic_period_id' => $period->id,
                'scope' => ClassificationScope::Period,
                'assessment_profile_version_id' => $version->id,
                'status' => ClassificationStatus::Proposed,
            ]);
        });
    }

    #[Test]
    public function with_the_expected_state_right_a_class_with_decisions_is_sent_to_the_migration_and_nothing_changes(): void
    {
        $current = $this->activeProfile('Matemática A');
        $wanted = $this->activeProfile('Matemática B');
        $this->giveTheClass($current);
        $this->giveTheClassADecision($current);
        $allAuditBefore = $this->allAuditCount();

        // Duas vezes seguidas, com o mesmo esperado (dois cliques, dois
        // separadores): as duas vão para a migração e nenhuma troca o perfil.
        foreach ([1, 2] as $attempt) {
            $this->associate(['assessment_profile_version_id' => $wanted->id, 'expected_profile_version' => $current->ulid])
                ->assertSessionHasNoErrors()
                ->assertRedirect("/classes/{$this->class->ulid}/profile-migration?to={$wanted->ulid}");

            $this->assertSame($current->id, $this->currentVersionId(), "tentativa {$attempt}");
        }

        $this->assertSame(0, $this->auditCount());
        $this->assertSame($allAuditBefore, $this->allAuditCount());
    }

    #[Test]
    public function the_guards_run_before_the_migration_a_stale_expected_state_on_a_class_with_decisions_is_refused(): void
    {
        $current = $this->activeProfile('Matemática A');
        $wanted = $this->activeProfile('Matemática B');
        $this->giveTheClass($current);
        $this->giveTheClassADecision($current);

        // O ecrã viu a turma sem perfil: a recusa B3 vem antes do envio para a
        // migração, que nunca chega a ser oferecida com um estado desatualizado.
        $response = $this->associate(['assessment_profile_version_id' => $wanted->id, 'expected_profile_version' => null])
            ->assertSessionHasErrors('expected_profile_version')
            ->assertRedirect("/classes/{$this->class->ulid}/instruments/create");

        $this->assertStringNotContainsString('profile-migration', (string) $response->headers->get('Location'));
        $this->assertSame($current->id, $this->currentVersionId());
        $this->assertSame(0, $this->auditCount());
    }

    #[Test]
    public function a_stale_expected_state_and_another_grade_level_together_answer_the_stale_state_only(): void
    {
        $otherTab = $this->activeProfile('Matemática — outro separador');
        $eighth = $this->activeProfile('Matemática 8.º', ['8.º']);
        $this->giveTheClass($otherTab);
        $allAuditBefore = $this->allAuditCount();

        // B3 prevalece sobre B2: perguntar pelo ano de escolaridade não faz
        // sentido quando o perfil que o ecrã viu já não é o da turma.
        $this->associate(['assessment_profile_version_id' => $eighth->id, 'expected_profile_version' => null])
            ->assertSessionHasErrors('expected_profile_version')
            ->assertSessionDoesntHaveErrors('grade_level_confirmed');

        $this->assertStringContainsString('«Matemática — outro separador»', session('errors')->first('expected_profile_version'));
        $this->assertSame($otherTab->id, $this->currentVersionId());
        $this->assertSame($allAuditBefore, $this->allAuditCount());

        // Mesmo com a confirmação do ano de escolaridade, o esperado desatualizado recusa.
        $this->associate([
            'assessment_profile_version_id' => $eighth->id,
            'expected_profile_version' => null,
            'grade_level_confirmed' => true,
        ])->assertSessionHasErrors('expected_profile_version');

        $this->assertSame($otherTab->id, $this->currentVersionId());
        $this->assertSame($allAuditBefore, $this->allAuditCount());
    }

    #[Test]
    public function with_the_expected_state_right_an_archived_version_keeps_the_existing_refusal(): void
    {
        $current = $this->activeProfile('Matemática A');
        $archived = $this->activeProfile('Matemática B');
        $this->giveTheClass($current);
        $this->inTenant(fn () => $archived->forceFill(['status' => 'retired'])->save());
        $allAuditBefore = $this->allAuditCount();

        $this->associate(['assessment_profile_version_id' => $archived->id, 'expected_profile_version' => $current->ulid])
            ->assertSessionHasErrors('assessment_profile_version_id')
            ->assertSessionDoesntHaveErrors(['expected_profile_version', 'grade_level_confirmed']);

        $this->assertStringContainsString('arquivada', session('errors')->first('assessment_profile_version_id'));
        $this->assertSame($current->id, $this->currentVersionId());
        $this->assertSame($allAuditBefore, $this->allAuditCount());
    }

    /**
     * Uma escrita concorrente, feita depois de a policy ter passado e antes de o
     * pedido bloquear a turma: corre uma vez, quando a transação abre. O SQLite
     * não tem `FOR UPDATE`, por isso o que aqui se prova é a releitura dentro da
     * transação — é ela que o bloqueio torna segura em MySQL.
     *
     * @param  array<string, mixed>  $values
     */
    private function meanwhile(array $values): void
    {
        $done = false;

        Event::listen(TransactionBeginning::class, function () use (&$done, $values): void {
            if ($done) {
                return;
            }

            $done = true;
            DB::table('classes')->where('id', $this->class->id)->update($values);
        });
    }

    #[Test]
    public function a_class_archived_while_the_profile_is_being_associated_gets_nothing(): void
    {
        $version = $this->activeProfile('Matemática 7.º');
        $allAuditBefore = $this->allAuditCount();

        foreach ([['expected_profile_version' => null], []] as $screen) {
            $this->inTenant(fn () => DB::table('classes')->where('id', $this->class->id)->update(['archived_at' => null]));
            $this->meanwhile(['archived_at' => now()]);

            $this->associate(['assessment_profile_version_id' => $version->id, ...$screen])
                ->assertSessionHasErrors('assessment_profile_version_id');

            $this->assertStringContainsString('arquivada', session('errors')->first('assessment_profile_version_id'));
            $this->assertNull($this->currentVersionId());
            Event::forget(TransactionBeginning::class);
        }

        $this->assertSame($allAuditBefore, $this->allAuditCount());
    }

    #[Test]
    public function a_profile_associated_between_the_authorisation_and_the_lock_is_not_replaced(): void
    {
        $otherTab = $this->activeProfile('Matemática — outro separador');
        $wanted = $this->activeProfile('Matemática 7.º');
        $this->meanwhile(['assessment_profile_version_id' => $otherTab->id]);

        $this->associate(['assessment_profile_version_id' => $wanted->id, 'expected_profile_version' => null])
            ->assertSessionHasErrors('expected_profile_version');

        $this->assertSame($otherTab->id, $this->currentVersionId());
        $this->assertSame(0, $this->auditCount());
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return TestResponse<Response>
     */
    private function migrate(AssessmentProfileVersion $to, array $payload = []): TestResponse
    {
        return $this->actingAs($this->teacher)
            ->withSession(['organization_id' => $this->organization->id])
            ->from("/classes/{$this->class->ulid}/profile-migration?to={$to->ulid}")
            ->post("/classes/{$this->class->ulid}/profile-migration", ['to_version' => $to->ulid, 'reason' => 'Ponderação revista', ...$payload]);
    }

    private function migrationCount(): int
    {
        return $this->inTenant(fn () => DB::table('class_profile_migrations')->where('class_id', $this->class->id)->count());
    }

    #[Test]
    public function a_migration_confirmed_over_a_stale_preview_changes_nothing(): void
    {
        $seen = $this->activeProfile('Matemática A');
        $otherTab = $this->activeProfile('Matemática — outro separador');
        $wanted = $this->activeProfile('Matemática B');
        $this->giveTheClass($otherTab);
        $this->giveTheClassADecision($otherTab);

        $this->migrate($wanted, ['expected_from_version' => $seen->ulid])
            ->assertSessionHasErrors('reason');

        $this->assertStringContainsString('Nada foi alterado', session('errors')->first('reason'));
        $this->assertSame($otherTab->id, $this->currentVersionId());
        $this->assertSame(0, $this->migrationCount());

        // Depois de rever o impacto atual, a confirmação segue.
        $this->migrate($wanted, ['expected_from_version' => $otherTab->ulid])->assertSessionHasNoErrors();

        $this->assertSame($wanted->id, $this->currentVersionId());
        $this->assertSame(1, $this->migrationCount());
    }

    #[Test]
    public function a_class_archived_while_the_migration_is_being_confirmed_is_not_migrated(): void
    {
        $current = $this->activeProfile('Matemática A');
        $wanted = $this->activeProfile('Matemática B');
        $this->giveTheClass($current);
        $this->giveTheClassADecision($current);
        $this->meanwhile(['archived_at' => now()]);

        $this->migrate($wanted, ['expected_from_version' => $current->ulid])
            ->assertSessionHasErrors('reason');

        $this->assertSame($current->id, $this->currentVersionId());
        $this->assertSame(0, $this->migrationCount());
    }

    #[Test]
    public function the_class_page_and_the_new_class_form_carry_what_the_warnings_need(): void
    {
        $current = $this->activeProfile('Matemática 8.º', ['8.º']);
        $this->giveTheClass($current);
        $session = ['organization_id' => $this->organization->id];

        $this->actingAs($this->teacher)->withSession($session)
            ->get("/classes/{$this->class->ulid}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('schoolClass.profile_version_ulid', $current->ulid)
                ->where('availableProfiles.0.grade_levels_label', '8.º')
                ->where('availableProfiles.0.grade_level_mismatch', true));

        $this->actingAs($this->teacher)->withSession($session)
            ->get('/classes/create')
            ->assertInertia(fn (Assert $page) => $page->where('profiles.0.grade_levels', ['8.º']));
    }

    #[Test]
    public function the_audit_row_is_written_after_the_class_lock_is_released(): void
    {
        // Ordem de bloqueios organização → turma: a auditoria (FK da organização)
        // não pode ser inserida dentro da transação que tem a turma bloqueada.
        $version = $this->activeProfile('Matemática 7.º');
        $outside = DB::transactionLevel();
        $levels = [];
        DB::listen(function ($query) use (&$levels): void {
            if (preg_match('/^insert into .audit_events/i', $query->sql) === 1) {
                $levels[] = DB::transactionLevel();
            }
        });

        $this->associate(['assessment_profile_version_id' => $version->id, 'expected_profile_version' => null])
            ->assertSessionHasNoErrors();

        $this->assertSame([$outside], $levels);
    }

    #[Test]
    public function the_same_grade_level_written_differently_is_not_a_mismatch(): void
    {
        foreach (['7', '7º', '7.º', '7.°', ' 7 . º ', '7.º ano', '7 Ano'] as $written) {
            $this->assertFalse(GuardProfileAssociation::gradeLevelMismatch($written, ['7.º']), $written);
            $this->assertFalse(GuardProfileAssociation::gradeLevelMismatch('7.º', [$written]), $written);
        }

        foreach (['8', '17.º', '7.º B', 'Licenciatura'] as $other) {
            $this->assertTrue(GuardProfileAssociation::gradeLevelMismatch($other, ['7.º']), $other);
        }
    }

    #[Test]
    public function the_grade_level_message_does_not_say_year_twice(): void
    {
        $this->inTenant(fn () => SchoolClass::query()->whereKey($this->class->id)->update(['grade_level' => '7.º ano']));
        $version = $this->activeProfile('Matemática 8.º', ['8.º ano']);

        $this->associate(['assessment_profile_version_id' => $version->id, 'expected_profile_version' => null])
            ->assertSessionHasErrors('grade_level_confirmed');

        $message = session('errors')->first('grade_level_confirmed');
        $this->assertStringContainsString('para o 8.º ano de escolaridade, e esta turma é do 7.º ano.', $message);
        $this->assertStringNotContainsString('ano ano', $message);
    }

    #[Test]
    public function the_description_carries_the_seen_profile_and_the_grade_level_fit(): void
    {
        $this->activeProfile('Matemática 8.º', ['8.º']);

        $this->actingAs($this->teacher)
            ->withSession(['organization_id' => $this->organization->id])
            ->getJson("/classes/{$this->class->ulid}/profile-requirement")
            ->assertOk()
            ->assertJsonPath('class.grade_level', '7.º')
            ->assertJsonPath('current_profile', null)
            ->assertJsonPath('profiles.0.grade_levels_label', '8.º')
            ->assertJsonPath('profiles.0.grade_level_mismatch', true);

        $version = $this->activeProfile('Matemática 7.º');
        $this->giveTheClass($version);

        $this->actingAs($this->teacher)
            ->withSession(['organization_id' => $this->organization->id])
            ->getJson("/classes/{$this->class->ulid}/profile-requirement")
            ->assertJsonPath('current_profile.version_ulid', $version->ulid)
            ->assertJsonPath('current_profile.name', 'Matemática 7.º');
    }
}
