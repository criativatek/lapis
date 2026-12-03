<?php

namespace Tests\Feature\Audit;

use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\StudentIdentity;
use App\Models\Subject;
use App\Models\User;
use App\Services\StudentPhotoService;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Audit\Concerns\ReadsAuditTrail;
use Tests\TestCase;

/**
 * Fotografar ou retirar a fotografia de um aluno deixa rasto — só o facto, a
 * turma e a inscrição; nunca o caminho, o nome ou o tipo do ficheiro.
 */
class StudentPhotoAuditTest extends TestCase
{
    use ReadsAuditTrail, RefreshDatabase;

    private User $user;

    private SchoolClass $class;

    private Enrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(StudentPhotoService::DISK);

        $this->user = User::factory()->create();
        $organization = $this->user->personalOrganization();

        $context = app(CurrentOrganization::class)->runFor($organization, fn () => [
            'year' => AcademicYear::factory()->recycle($organization)->create(['starts_on' => '2026-09-14', 'ends_on' => '2027-06-30'])->id,
            'subject' => Subject::factory()->recycle($organization)->create()->id,
        ]);

        $this->actingAs($this->user)->post('/classes', [
            'label' => '7.º A',
            'academic_year_id' => $context['year'],
            'subject_id' => $context['subject'],
        ]);

        $this->class = SchoolClass::withoutGlobalScope('organization')->where('organization_id', $organization->id)->firstOrFail();

        $this->actingAs($this->user)->post("/classes/{$this->class->ulid}/students", ['name' => 'Nome Do Aluno', 'enrolled_on' => '2026-09-14']);
        $this->enrollment = Enrollment::withoutGlobalScope('organization')->where('class_id', $this->class->id)->firstOrFail();
    }

    private function upload(?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->user)->post(
            "/classes/{$this->class->ulid}/students/{$this->enrollment->ulid}/photo",
            ['photo' => UploadedFile::fake()->image('ficheiro-privado.jpg', 300, 400)],
        );
    }

    private function remove(?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->user)->delete("/classes/{$this->class->ulid}/students/{$this->enrollment->ulid}/photo");
    }

    #[Test]
    public function the_first_upload_records_one_event_marked_as_not_a_replacement(): void
    {
        $this->upload()->assertRedirect();

        $row = $this->auditEvent('student_photo.uploaded');

        $this->assertSame($this->user->getKey(), $row->causer_id);
        $this->assertSame($this->user->personalOrganization()->getKey(), $row->organization_id);
        $this->assertSame('Enrollment', $row->subject_type);
        $this->assertSame($this->enrollment->ulid, $row->subject_ulid);
        $this->assertSame(self::sortedKeys(['class_id' => $this->class->id, 'enrollment_id' => $this->enrollment->id, 'replaced' => false]), self::sortedKeys($row->properties));

        $path = StudentIdentity::withoutGlobalScopes()->where('student_id', $this->enrollment->student_id)->firstOrFail()->photo_path;
        $this->assertAuditRowHasNone($row, ['ficheiro-privado', 'jpg', 'student-photos', (string) $path, 'Nome Do Aluno']);
    }

    #[Test]
    public function replacing_a_photo_records_a_second_event_flagged_as_replacement(): void
    {
        $this->upload();
        $this->upload();

        $rows = $this->auditEvents('student_photo.uploaded');
        $this->assertCount(2, $rows);
        $this->assertFalse($rows[0]->properties['replaced']);
        $this->assertTrue($rows[1]->properties['replaced']);
    }

    #[Test]
    public function removing_an_existing_photo_records_one_removal_event(): void
    {
        $this->upload();
        $this->remove()->assertRedirect();

        $row = $this->auditEvent('student_photo.removed');

        $this->assertSame($this->user->getKey(), $row->causer_id);
        $this->assertSame(self::sortedKeys(['class_id' => $this->class->id, 'enrollment_id' => $this->enrollment->id]), self::sortedKeys($row->properties));
        $this->assertAuditRowHasNone($row, ['student-photos', '.jpg', 'Nome Do Aluno']);
    }

    #[Test]
    public function removing_a_photo_that_does_not_exist_records_nothing(): void
    {
        $this->remove()->assertRedirect();

        $this->assertNoAuditEvent('student_photo.removed');
        $this->assertNoAuditEvent('student_photo.uploaded');
    }

    #[Test]
    public function a_refused_or_invalid_request_records_nothing(): void
    {
        $stranger = User::factory()->create();

        $this->upload($stranger)->assertNotFound();
        $this->remove($stranger)->assertNotFound();

        $this->actingAs($this->user)
            ->post("/classes/{$this->class->ulid}/students/{$this->enrollment->ulid}/photo", ['photo' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('photo');

        $this->assertSame(0, AuditEvent::withoutGlobalScope('organization')->where('event', 'like', 'student_photo.%')->count());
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
