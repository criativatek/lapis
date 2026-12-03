<?php

namespace Tests\Feature\Audit;

use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AuditEvent;
use App\Models\Scale;
use App\Models\Subject;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Audit\Concerns\ReadsAuditTrail;
use Tests\TestCase;

/**
 * Criar, alterar e eliminar um perfil de avaliação deixa rasto estrutural — ids e
 * contagens, nunca o nome, a descrição nem os nomes dos domínios.
 */
class AssessmentProfileAuditTest extends TestCase
{
    use ReadsAuditTrail, RefreshDatabase;

    private User $user;

    /** @var array{year: int, subject: int, scale: int} */
    private array $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $organization = $this->user->personalOrganization();

        $this->context = app(CurrentOrganization::class)->runFor($organization, fn () => [
            'year' => AcademicYear::factory()->recycle($organization)->create()->id,
            'subject' => Subject::factory()->recycle($organization)->create()->id,
            'scale' => Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Perfil confidencial de Português',
            'academic_year_id' => $this->context['year'],
            'subject_id' => $this->context['subject'],
            'grade_levels' => ['7.º', '8.º'],
            'description' => 'Descrição confidencial.',
            'scale_id' => $this->context['scale'],
            'domains' => [
                ['name' => 'Domínio secreto A', 'weight' => 50],
                ['name' => 'Domínio secreto B', 'weight' => 50],
            ],
        ], $overrides);
    }

    #[Test]
    public function creating_a_profile_records_one_event_with_counts_and_no_names(): void
    {
        $this->actingAs($this->user)->post('/assessment-profiles', $this->payload())->assertRedirect('/assessment-profiles');

        $profile = AssessmentProfile::withoutGlobalScope('organization')->firstOrFail();
        $row = $this->auditEvent('assessment_profile.created');

        $this->assertSame($this->user->getKey(), $row->causer_id);
        $this->assertSame($this->user->personalOrganization()->getKey(), $row->organization_id);
        $this->assertSame('AssessmentProfile', $row->subject_type);
        $this->assertSame($profile->ulid, $row->subject_ulid);
        $this->assertSame(self::sortedKeys([
            'academic_year_id' => $this->context['year'],
            'subject_id' => $this->context['subject'],
            'domains_count' => 2,
            'grade_levels_count' => 2,
        ]), self::sortedKeys($row->properties));
        $this->assertAuditRowHasNone($row, ['confidencial', 'secreto', 'Português']);
    }

    #[Test]
    public function updating_a_profile_records_one_event_with_the_affected_draft_version(): void
    {
        $this->actingAs($this->user)->post('/assessment-profiles', $this->payload());
        $profile = AssessmentProfile::withoutGlobalScope('organization')->firstOrFail();

        $this->actingAs($this->user)->put("/assessment-profiles/{$profile->ulid}", $this->payload([
            'domains' => [['name' => 'Único domínio secreto', 'weight' => 100]],
            'grade_levels' => ['7.º'],
        ]))->assertRedirect('/assessment-profiles');

        $row = $this->auditEvent('assessment_profile.updated');
        $draft = $profile->refresh()->draftVersion();

        $this->assertSame($draft->id, $row->properties['profile_version_id']);
        $this->assertSame(1, $row->properties['domains_count']);
        $this->assertSame(1, $row->properties['grade_levels_count']);
        $this->assertCount(1, $this->auditEvents('assessment_profile.created'));
        $this->assertAuditRowHasNone($row, ['secreto', 'confidencial']);
    }

    #[Test]
    public function deleting_a_profile_records_one_event(): void
    {
        $this->actingAs($this->user)->post('/assessment-profiles', $this->payload());
        $profile = AssessmentProfile::withoutGlobalScope('organization')->firstOrFail();

        $this->actingAs($this->user)->delete("/assessment-profiles/{$profile->ulid}")->assertRedirect('/assessment-profiles');

        $row = $this->auditEvent('assessment_profile.deleted');
        $this->assertSame($profile->ulid, $row->subject_ulid);
        $this->assertSame(self::sortedKeys(['academic_year_id' => $this->context['year'], 'subject_id' => $this->context['subject']]), self::sortedKeys($row->properties));
    }

    #[Test]
    public function refused_or_invalid_requests_record_nothing(): void
    {
        $this->actingAs($this->user)->post('/assessment-profiles', $this->payload());
        $profile = AssessmentProfile::withoutGlobalScope('organization')->firstOrFail();
        AuditEvent::withoutGlobalScope('organization')->where('event', 'assessment_profile.created')->delete();

        $stranger = User::factory()->create();

        $this->actingAs($stranger)->put("/assessment-profiles/{$profile->ulid}", $this->payload())->assertNotFound();
        $this->actingAs($stranger)->delete("/assessment-profiles/{$profile->ulid}")->assertNotFound();
        $this->actingAs($this->user)->post('/assessment-profiles', $this->payload(['domains' => [['name' => 'A', 'weight' => 10]]]))
            ->assertSessionHasErrors();
        $this->actingAs($this->user)->put("/assessment-profiles/{$profile->ulid}", $this->payload(['name' => '']))
            ->assertSessionHasErrors('name');

        $this->assertSame(0, AuditEvent::withoutGlobalScope('organization')->where('event', 'like', 'assessment_profile.%')->count());
    }

    /**
     * O MySQL devolve as chaves de um JSON noutra ordem; o conteúdo e os tipos
     * comparam-se à mesma, a ordem das chaves não é parte do contrato.
     *
     * @param  array<string, mixed>|null  $properties
     * @return array<string, mixed>
     */
    private static function sortedKeys(?array $properties): array
    {
        $properties ??= [];
        ksort($properties);

        return $properties;
    }
}
