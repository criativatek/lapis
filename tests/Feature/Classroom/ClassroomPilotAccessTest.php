<?php

namespace Tests\Feature\Classroom;

use App\Models\ClassroomItem;
use App\Models\ClassroomItemKind;
use App\Models\ClassroomSetting;
use App\Models\OrganizationSubscription;
use App\Models\User;
use App\Support\Classroom\ClassroomAccess;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Lessons\Concerns\BuildsLessonFixtures;
use Tests\TestCase;

/**
 * Ensaio individual da Sala de Aula: com a flag global desligada, só as contas da lista a
 * têm — menu, botão da aula e rotas. Os ids são sempre os das contas fictícias do teste.
 */
class ClassroomPilotAccessTest extends TestCase
{
    use BuildsLessonFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLessonFixtures();
        $this->withoutVite();
        config(['lapis.classroom.enabled' => false]);
        $this->pilot([$this->teacher->id]);
    }

    /**
     * @param  list<int>  $ids
     */
    private function pilot(array $ids): void
    {
        config(['lapis.classroom.pilot_user_ids' => $ids]);
    }

    private function colleague(): User
    {
        $colleague = User::factory()->create();
        $this->organization->members()->attach($colleague, ['joined_at' => now()]);
        // Leciona a mesma turma: vê a aula, e mesmo assim não tem a Sala de Aula.
        $this->inTenant($this->organization, fn () => $this->schoolClass->teachers()->attach($colleague, ['role' => 'co_teacher']));

        return $colleague;
    }

    private function asColleague(User $colleague): self
    {
        return $this->actingAs($colleague)->withSession(['organization_id' => $this->organization->id]);
    }

    /**
     * @return list<string>
     */
    private function menuKeys(): array
    {
        $keys = [];

        $this->get('/dashboard')->assertOk()->assertInertia(function (AssertableInertia $page) use (&$keys): void {
            foreach ($page->toArray()['props']['nav']['sections'] as $section) {
                $keys = [...$keys, ...array_column($section['items'], 'key')];
            }
        });

        return $keys;
    }

    private function classroomUrlOnLesson(string $ulid): mixed
    {
        return $this->get('/lessons/'.$ulid)->assertOk()->viewData('page')['props']['lesson']['classroom_url'];
    }

    private function assertNoClassroom(string $lessonUlid): void
    {
        $this->get('/sala-de-aula')->assertNotFound();
        $this->get('/sala-de-aula?aula='.$lessonUlid)->assertNotFound();
        $this->putJson('/sala-de-aula/preferencias', [])->assertNotFound();
        $this->postJson('/sala-de-aula/itens', [])->assertNotFound();
        $this->assertNotContains('classroom', $this->menuKeys());
    }

    #[Test]
    public function the_pilot_account_has_the_menu_entry_the_lesson_button_and_the_page(): void
    {
        $lesson = $this->makeLesson();
        $this->asTeacher();

        $keys = $this->menuKeys();
        $this->assertSame(array_search('lessons', $keys, true) + 1, array_search('classroom', $keys, true));
        $this->assertSame(route('classroom.index', ['aula' => $lesson->ulid]), $this->classroomUrlOnLesson($lesson->ulid));
        $this->get('/sala-de-aula?aula='.$lesson->ulid)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('classroom/Index')->where('context.lesson_ulid', $lesson->ulid)->etc());
        $this->postJson('/sala-de-aula/itens', ['kind' => 'phrase', 'title' => 'leitura', 'body' => 'Boa leitura.'])->assertCreated();
    }

    #[Test]
    public function another_member_of_the_same_organization_does_not_have_it(): void
    {
        $lesson = $this->makeLesson();
        $this->asColleague($this->colleague());

        $this->assertNull($this->classroomUrlOnLesson($lesson->ulid));
        $this->assertNoClassroom($lesson->ulid);
    }

    #[Test]
    public function a_teacher_of_another_organization_does_not_have_it(): void
    {
        $lesson = $this->makeLesson();
        $stranger = User::factory()->create();
        $this->subscribeToPro($stranger->personalOrganization());
        $this->actingAs($stranger)->withSession(['organization_id' => $stranger->personalOrganization()->id]);

        $this->assertNoClassroom($lesson->ulid);
    }

    #[Test]
    public function a_pilot_still_sees_only_their_own_lessons(): void
    {
        $lesson = $this->makeLesson();
        $stranger = User::factory()->create();
        $this->subscribeToPro($stranger->personalOrganization());
        $this->pilot([$stranger->id]);

        $this->actingAs($stranger)->withSession(['organization_id' => $stranger->personalOrganization()->id])
            ->get('/sala-de-aula?aula='.$lesson->ulid)->assertNotFound();
    }

    #[Test]
    public function it_does_not_open_in_a_support_session(): void
    {
        $lesson = $this->makeLesson();
        $this->asTeacher()->withSession(['impersonator_id' => 999999]);

        $this->assertNull($this->classroomUrlOnLesson($lesson->ulid));
        $this->assertNoClassroom($lesson->ulid);
    }

    #[Test]
    public function taking_the_id_out_of_the_list_switches_it_off_and_keeps_what_was_saved(): void
    {
        $this->asTeacher();
        $this->postJson('/sala-de-aula/itens', ['kind' => 'phrase', 'title' => 'leitura', 'body' => 'Boa leitura.'])->assertCreated();
        $item = ClassroomItem::query()->where('kind', ClassroomItemKind::Phrase->value)->sole();

        $this->pilot([]);

        $this->get('/sala-de-aula')->assertNotFound();
        $this->deleteJson('/sala-de-aula/itens/'.$item->ulid.'?revision=1')->assertNotFound();
        $this->assertNotContains('classroom', $this->menuKeys());
        $this->assertModelExists($item);
        $this->assertSame(0, ClassroomSetting::query()->count());
    }

    #[Test]
    public function with_an_empty_list_and_the_flag_off_nobody_has_it(): void
    {
        $lesson = $this->makeLesson();
        $this->pilot([]);
        $this->asTeacher();

        $this->assertNull($this->classroomUrlOnLesson($lesson->ulid));
        $this->assertNoClassroom($lesson->ulid);
    }

    /**
     * @return array<string, array{mixed, list<int>}>
     */
    public static function lists(): array
    {
        return [
            'ausente' => [null, []],
            'vazia' => ['', []],
            'um id' => ['7', [7]],
            'vários, com espaços e repetidos' => [' 7, 12 ,7,', [7, 12]],
            'inteiro' => [7, [7]],
            'true não é o id 1' => [true, []],
            'texto' => ['true', []],
            'zero e negativos' => ['0,-3', []],
            'decimais e lixo' => ['1.5,3abc,0x1,9', [9]],
            'outro separador não abre a ninguém' => ['7;12', []],
        ];
    }

    /**
     * @param  list<int>  $expected
     */
    #[Test]
    #[DataProvider('lists')]
    public function the_list_is_read_strictly(mixed $value, array $expected): void
    {
        $this->assertSame($expected, ClassroomAccess::parseUserIds($value));
    }

    #[Test]
    public function with_the_flag_on_a_support_session_gets_an_empty_account_and_writes_nothing(): void
    {
        config(['lapis.classroom.enabled' => true]);
        $this->pilot([]);
        $this->asTeacher();
        $this->postJson('/sala-de-aula/itens', ['kind' => 'phrase', 'title' => 'leitura', 'body' => 'Boa leitura.'])->assertCreated();

        $this->asTeacher()->withSession(['impersonator_id' => 999999]);

        $this->assertContains('classroom', $this->menuKeys());
        $this->get('/sala-de-aula')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('account.items', [])->etc());
        $this->postJson('/sala-de-aula/itens', ['kind' => 'phrase', 'title' => 'leitura', 'body' => 'Outra.'])->assertForbidden();
    }

    #[Test]
    public function a_pilot_without_the_lessons_module_has_the_classroom_but_no_lesson(): void
    {
        $lesson = $this->makeLesson();
        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $this->organization->id)->delete();
        app(Entitlements::class)->flush();
        $this->asTeacher();

        $this->assertContains('classroom', $this->menuKeys());
        $this->get('/sala-de-aula')->assertOk();
        $this->get('/sala-de-aula?aula='.$lesson->ulid)->assertNotFound();
    }

    #[Test]
    public function someone_outside_the_list_cannot_change_or_delete_an_item(): void
    {
        $this->asTeacher();
        $this->postJson('/sala-de-aula/itens', ['kind' => 'phrase', 'title' => 'leitura', 'body' => 'Boa leitura.'])->assertCreated();
        $item = ClassroomItem::query()->sole();

        $this->asColleague($this->colleague());

        $this->putJson('/sala-de-aula/itens/'.$item->ulid, ['title' => 'leitura', 'body' => 'Alterada.', 'revision' => 1])->assertNotFound();
        $this->deleteJson('/sala-de-aula/itens/'.$item->ulid.'?revision=1')->assertNotFound();
        $this->assertSame('Boa leitura.', $item->fresh()?->body);
    }

    #[Test]
    public function a_pilot_cannot_delete_another_persons_item(): void
    {
        $this->asTeacher();
        $this->postJson('/sala-de-aula/itens', ['kind' => 'phrase', 'title' => 'leitura', 'body' => 'Boa leitura.'])->assertCreated();
        $item = ClassroomItem::query()->sole();
        $colleague = $this->colleague();
        $this->pilot([$colleague->id]);

        $this->asColleague($colleague);

        $this->deleteJson('/sala-de-aula/itens/'.$item->ulid.'?revision=1')->assertNotFound();
        $this->assertModelExists($item);
    }

    #[Test]
    public function a_guest_has_nothing(): void
    {
        $this->assertFalse(ClassroomAccess::allows(null));
        $this->get('/sala-de-aula')->assertRedirect('/login');
    }
}
