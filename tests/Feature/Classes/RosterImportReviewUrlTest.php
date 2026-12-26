<?php

namespace Tests\Feature\Classes;

use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\Import\RosterImportTempStorage;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\DocxFixtureBuilder;
use Tests\Support\RosterFixture;
use Tests\TestCase;

/**
 * A REVISÃO DA IMPORTAÇÃO NUM ENDEREÇO QUE SE PODE RECARREGAR (N7, revisão crítica de
 * 25/12/2026).
 *
 * A revisão vivia na resposta do POST que carregava o ficheiro: F5, ou abrir o endereço,
 * dava 405. Agora o POST guarda a pré-visualização (cifrada, na pasta temporária do token)
 * e redireciona para um GET, que a mostra outra vez — com as mesmas guardas de sempre.
 */
class RosterImportReviewUrlTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        Storage::fake('local');
    }

    protected function createClass(?User $owner = null, string $label = '7.º A'): SchoolClass
    {
        $owner ??= $this->user;

        $context = app(CurrentOrganization::class)->runFor($owner->personalOrganization(), fn (): array => [
            'year' => AcademicYear::factory()->recycle($owner->personalOrganization())
                ->create(['starts_on' => '2026-09-14', 'ends_on' => '2027-06-30'])->id,
            'subject' => Subject::factory()->recycle($owner->personalOrganization())->create()->id,
        ]);

        $this->actingAs($owner)->post('/classes', [
            'label' => $label,
            'academic_year_id' => $context['year'],
            'subject_id' => $context['subject'],
        ]);

        return SchoolClass::withoutGlobalScope('organization')->where('label', $label)->firstOrFail();
    }

    protected function roster(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('roster.xlsx', file_get_contents((new RosterFixture)->build()));
    }

    protected function tokenFrom(string $location): string
    {
        $this->assertMatchesRegularExpression('#/roster-imports/([0-9a-f-]{36})$#', $location);

        return (string) preg_replace('#^.*/roster-imports/#', '', $location);
    }

    #[Test]
    public function uploading_redirects_to_a_review_address_that_survives_a_reload(): void
    {
        $class = $this->createClass();

        $upload = $this->actingAs($this->user)->post("/classes/{$class->ulid}/roster-imports", ['roster' => $this->roster()]);
        $upload->assertRedirect();
        $location = (string) $upload->headers->get('Location');
        $token = $this->tokenFrom($location);

        // F5, duas vezes: a mesma revisão, nunca um 405.
        foreach ([1, 2] as $reload) {
            $this->actingAs($this->user)->get($location)
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->component('roster-imports/Preview')
                    ->where('token', $token)
                    ->where('flow', 'roster')
                    ->where('rows.0.name', 'Maria Teste')
                    ->where('photos', []));
        }
    }

    #[Test]
    public function the_stored_preview_never_holds_a_student_name_in_clear(): void
    {
        $class = $this->createClass();

        $location = (string) $this->actingAs($this->user)->post("/classes/{$class->ulid}/roster-imports", ['roster' => $this->roster()])
            ->headers->get('Location');
        $token = $this->tokenFrom($location);

        $raw = (string) Storage::disk('local')->get(app(RosterImportTempStorage::class)->path($token).'/preview');

        $this->assertNotSame('', $raw);
        $this->assertStringNotContainsString('Maria Teste', $raw);
        $this->assertSame('Maria Teste', app(RosterImportTempStorage::class)->readPreview($token)['rows'][0]['name'] ?? null);
    }

    #[Test]
    public function attaching_photos_also_lands_on_the_review_address_with_the_photos(): void
    {
        $class = $this->createClass();
        $location = (string) $this->actingAs($this->user)->post("/classes/{$class->ulid}/roster-imports", ['roster' => $this->roster()])
            ->headers->get('Location');
        $token = $this->tokenFrom($location);
        $rows = app(RosterImportTempStorage::class)->readPreview($token)['rows'] ?? [];

        $this->actingAs($this->user)->post("/classes/{$class->ulid}/roster-imports/{$token}/photos", [
            'photos' => UploadedFile::fake()->createWithContent('photos.docx', file_get_contents(DocxFixtureBuilder::build([
                ['name' => 'Maria Teste', 'imageBytes' => DocxFixtureBuilder::tinyJpeg()],
            ]))),
            'rows' => $rows,
        ])->assertRedirect($location);

        $this->actingAs($this->user)->get($location)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('roster-imports/Preview')
                ->where('rows.0.photo_index', 0)
                ->has('photos', 1));
    }

    #[Test]
    public function the_photo_correction_flow_uses_the_same_review_address(): void
    {
        $class = $this->createClass();

        $response = $this->actingAs($this->user)->post("/classes/{$class->ulid}/photos", [
            'photos' => UploadedFile::fake()->createWithContent('photos.docx', file_get_contents(DocxFixtureBuilder::build([
                ['name' => 'Maria Teste', 'imageBytes' => DocxFixtureBuilder::tinyJpeg()],
            ]))),
        ]);

        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->tokenFrom($location);

        $this->actingAs($this->user)->get($location)
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('roster-imports/Preview')->where('flow', 'photos')->has('photos', 1));
    }

    #[Test]
    public function after_confirming_the_address_returns_to_the_class_instead_of_an_error(): void
    {
        $class = $this->createClass();
        $location = (string) $this->actingAs($this->user)->post("/classes/{$class->ulid}/roster-imports", ['roster' => $this->roster()])
            ->headers->get('Location');
        $token = $this->tokenFrom($location);
        $rows = app(RosterImportTempStorage::class)->readPreview($token)['rows'] ?? [];

        $this->actingAs($this->user)
            ->post("/classes/{$class->ulid}/roster-imports/{$token}/confirm", ['rows' => $rows])
            ->assertRedirect("/classes/{$class->ulid}");

        $this->actingAs($this->user)->get($location)->assertRedirect("/classes/{$class->ulid}");
    }

    #[Test]
    public function the_review_belongs_to_whoever_uploaded_it(): void
    {
        $class = $this->createClass();
        $location = (string) $this->actingAs($this->user)->post("/classes/{$class->ulid}/roster-imports", ['roster' => $this->roster()])
            ->headers->get('Location');
        $token = $this->tokenFrom($location);
        $storage = app(RosterImportTempStorage::class);

        $this->assertSame($this->user->id, $storage->readPreview($token)['user_id'] ?? null);

        // Outra pessoa com acesso à turma (um co-docente) e o endereço não vê os candidatos.
        $preview = $storage->readPreview($token) ?? [];
        $preview['user_id'] = $this->user->id + 1000;
        $storage->storePreview($token, $preview);

        $this->actingAs($this->user)->get($location)->assertNotFound();
        $this->actingAs($this->user)->post("/classes/{$class->ulid}/roster-imports/{$token}/photos", [
            'photos' => UploadedFile::fake()->createWithContent('photos.docx', file_get_contents(DocxFixtureBuilder::build([
                ['name' => 'Maria Teste', 'imageBytes' => DocxFixtureBuilder::tinyJpeg()],
            ]))),
            'rows' => $preview['rows'] ?? [],
        ])->assertNotFound();
    }

    /**
     * Uma revisão com fotografia, carregada por outra pessoa que não a autenticada.
     *
     * @return array{SchoolClass, string, list<array<string, mixed>>}
     */
    protected function someoneElsesReview(): array
    {
        $class = $this->createClass();
        $location = (string) $this->actingAs($this->user)->post("/classes/{$class->ulid}/roster-imports", ['roster' => $this->roster()])
            ->headers->get('Location');
        $token = $this->tokenFrom($location);
        $storage = app(RosterImportTempStorage::class);

        $this->actingAs($this->user)->post("/classes/{$class->ulid}/roster-imports/{$token}/photos", [
            'photos' => UploadedFile::fake()->createWithContent('photos.docx', file_get_contents(DocxFixtureBuilder::build([
                ['name' => 'Maria Teste', 'imageBytes' => DocxFixtureBuilder::tinyJpeg()],
            ]))),
            'rows' => $storage->readPreview($token)['rows'] ?? [],
        ])->assertRedirect($location);

        $preview = $storage->readPreview($token) ?? [];
        $preview['user_id'] = $this->user->id + 1000;
        $storage->storePreview($token, $preview);

        return [$class, $token, array_values($preview['rows'] ?? [])];
    }

    #[Test]
    public function someone_else_cannot_see_the_photographs_of_a_review(): void
    {
        [$class, $token] = $this->someoneElsesReview();

        $this->actingAs($this->user)->get("/classes/{$class->ulid}/roster-imports/{$token}/photos/0")->assertNotFound();
    }

    #[Test]
    public function someone_else_cannot_confirm_a_review_nor_consume_its_folder(): void
    {
        [$class, $token, $rows] = $this->someoneElsesReview();

        $this->actingAs($this->user)
            ->post("/classes/{$class->ulid}/roster-imports/{$token}/confirm", ['rows' => $rows])
            ->assertNotFound();

        $this->assertTrue(app(RosterImportTempStorage::class)->exists($token));
        $this->assertDatabaseCount('enrollments', 0);
    }

    #[Test]
    public function someone_else_cannot_discard_a_review(): void
    {
        [$class, $token] = $this->someoneElsesReview();

        $this->actingAs($this->user)->delete("/classes/{$class->ulid}/roster-imports/{$token}")->assertNotFound();

        $this->assertTrue(app(RosterImportTempStorage::class)->exists($token));
    }

    #[Test]
    public function another_organization_cannot_open_the_review(): void
    {
        $class = $this->createClass();
        $location = (string) $this->actingAs($this->user)->post("/classes/{$class->ulid}/roster-imports", ['roster' => $this->roster()])
            ->headers->get('Location');

        $stranger = User::factory()->create();

        $this->actingAs($stranger)->get($location)->assertNotFound();
    }

    #[Test]
    public function a_token_from_another_class_is_not_shown_through_this_one(): void
    {
        $class = $this->createClass();
        $other = $this->createClass(label: '8.º B');
        $location = (string) $this->actingAs($this->user)->post("/classes/{$class->ulid}/roster-imports", ['roster' => $this->roster()])
            ->headers->get('Location');
        $token = $this->tokenFrom($location);

        $this->actingAs($this->user)->get("/classes/{$other->ulid}/roster-imports/{$token}")->assertNotFound();
    }
}
