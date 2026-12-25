<?php

namespace Tests\Feature\Classroom;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Http\Controllers\ClassroomController;
use App\Models\ClassroomItem;
use App\Models\ClassroomItemKind;
use App\Models\ClassroomSetting;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Lessons\Concerns\BuildsLessonFixtures;
use Tests\TestCase;

/**
 * Sala de Aula — persistência híbrida (opção C): as preferências e os itens na CONTA da pessoa,
 * não na organização. Só o dono os lê ou altera; a flag desligada esconde tudo (404); as
 * gravações de outra janela ou dispositivo não se sobrescrevem (409); nada de alunos sai daqui;
 * o encerramento da conta leva tudo.
 */
class ClassroomAccountStorageTest extends TestCase
{
    use BuildsLessonFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLessonFixtures();
    }

    private function enable(bool $on = true): void
    {
        config(['lapis.classroom.enabled' => $on]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function preferences(array $overrides = []): array
    {
        return array_merge([
            'ambiente' => 'biblioteca',
            'som' => 'cristal',
            'inicial' => 'nenhuma',
            'marcadorFecho' => 'atual',
            'mostrarHora' => true,
            'aviso30' => false,
            'inicialDestaque' => false,
            'fraseModo' => 'sessao',
            'fraseFixa' => null,
            'fraseFimFixa' => 'fim_02',
            'rotacao' => 5,
            'depoisDoFim' => 'manter',
            'genero' => 'neutro',
            'fav' => ['leitura-01', 'est_03'],
            'ocultas' => [],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function itemFor(User $user, ClassroomItemKind $kind, array $attributes = []): ClassroomItem
    {
        $item = new ClassroomItem;
        $item->forceFill(array_merge([
            'user_id' => $user->getKey(),
            'kind' => $kind,
            'title' => match ($kind) {
                ClassroomItemKind::Phrase => 'leitura',
                ClassroomItemKind::Closing => null,
                default => 'Nome',
            },
            'body' => 'Texto',
            'duration_minutes' => $kind === ClassroomItemKind::Reading ? 15 : null,
            'ambient' => $kind === ClassroomItemKind::Reading ? 'biblioteca' : null,
            'position' => 0,
            'revision' => 1,
        ], $attributes))->save();

        return $item;
    }

    /**
     * As preferências lidas da base de dados: o MySQL reordena as chaves de uma coluna JSON,
     * por isso compara-se o conteúdo e não a ordem.
     *
     * @param  array<string, mixed>  $expected
     */
    private function assertSamePreferences(array $expected, mixed $actual): void
    {
        $this->assertIsArray($actual);
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    private function asUser(User $user, ?Organization $organization = null): self
    {
        return $this->actingAs($user)->withSession(['organization_id' => ($organization ?? $user->personalOrganization())->id]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return TestResponse<Response>
     */
    private function postItem(array $payload): TestResponse
    {
        return $this->asTeacher()->postJson('/sala-de-aula/itens', $payload);
    }

    // ------------------------------------------------------------ a flag

    #[Test]
    public function every_route_is_not_found_while_the_flag_is_off(): void
    {
        $this->enable(false);
        $item = $this->itemFor($this->teacher, ClassroomItemKind::Activity);

        $this->asTeacher()->get('/sala-de-aula')->assertNotFound();
        $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['preferences' => $this->preferences(), 'revision' => 0])->assertNotFound();
        $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['nonsense' => true])->assertNotFound();
        $this->postItem(['kind' => 'activity', 'title' => 'Debate'])->assertNotFound();
        $this->postItem([])->assertNotFound();
        $this->asTeacher()->putJson("/sala-de-aula/itens/{$item->ulid}", ['kind' => 'activity', 'title' => 'X', 'revision' => 1])->assertNotFound();
        $this->asTeacher()->deleteJson("/sala-de-aula/itens/{$item->ulid}")->assertNotFound();
        $this->asTeacher()->deleteJson('/sala-de-aula/itens/01JZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();

        $this->assertSame(0, ClassroomSetting::query()->count());
        $this->assertSame(1, ClassroomItem::query()->count());
        $this->assertSame('Nome', $item->refresh()->title);
    }

    #[Test]
    public function the_routes_sit_in_the_web_group_so_csrf_applies(): void
    {
        foreach (['classroom.index', 'classroom.settings.update', 'classroom.items.store', 'classroom.items.update', 'classroom.items.destroy'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $middleware = $route->gatherMiddleware();

            $this->assertContains('web', $middleware, $name);
            $this->assertContains('auth', $middleware, $name);
            $this->assertContains('organization', $middleware, $name);
            $this->assertContains('classroom', $middleware, $name);
        }
    }

    // ------------------------------------------------------------ o que a página recebe

    #[Test]
    public function the_page_brings_an_empty_account_before_anything_is_saved(): void
    {
        $this->enable();

        $account = $this->asTeacher()->get('/sala-de-aula')->assertOk()->viewData('page')['props']['account'];

        $this->assertSame(['preferences' => null, 'revision' => 0, 'items' => []], $account);
    }

    #[Test]
    public function the_page_brings_only_this_persons_settings_and_items_in_order(): void
    {
        $this->enable();
        $stranger = User::factory()->create();
        $this->itemFor($stranger, ClassroomItemKind::Phrase, ['body' => 'FRASE-DE-OUTRA-PESSOA']);
        $this->organization->members()->attach($stranger, ['joined_at' => now()]);
        $this->itemFor($stranger, ClassroomItemKind::Closing, ['body' => 'FECHO-DE-OUTRA-PESSOA']);

        $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['preferences' => $this->preferences(), 'revision' => 0])->assertOk();
        $second = $this->itemFor($this->teacher, ClassroomItemKind::Phrase, ['body' => 'Segunda', 'position' => 2]);
        $first = $this->itemFor($this->teacher, ClassroomItemKind::Phrase, ['body' => 'Primeira', 'position' => 1]);
        $activity = $this->itemFor($this->teacher, ClassroomItemKind::Activity, ['title' => 'Debate', 'body' => 'Em grupos.', 'duration_minutes' => 20]);

        $props = $this->asTeacher()->get('/sala-de-aula')->assertOk()->viewData('page')['props'];
        $account = $props['account'];

        $this->assertSamePreferences($this->preferences(), $account['preferences']);
        $this->assertSame(1, $account['revision']);
        $this->assertSame([$activity->ulid, $first->ulid, $second->ulid], array_column($account['items'], 'ulid'));
        $this->assertSame([
            'ulid' => $activity->ulid, 'kind' => 'activity', 'title' => 'Debate', 'body' => 'Em grupos.',
            'duration_minutes' => 20, 'ambient' => null, 'position' => 0, 'revision' => 1,
        ], $account['items'][0]);

        $json = json_encode($props, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('FRASE-DE-OUTRA-PESSOA', $json);
        $this->assertStringNotContainsString('FECHO-DE-OUTRA-PESSOA', $json);
    }

    #[Test]
    public function the_account_follows_the_person_into_another_organization(): void
    {
        $this->enable();
        $other = User::factory()->create();
        $institution = $other->personalOrganization();
        $institution->members()->attach($this->teacher, ['joined_at' => now()]);

        $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['preferences' => $this->preferences(), 'revision' => 0])->assertOk();
        $item = $this->itemFor($this->teacher, ClassroomItemKind::Activity);

        $mine = $this->asTeacher()->get('/sala-de-aula')->assertOk()->viewData('page')['props'];
        $there = $this->asUser($this->teacher, $institution)->get('/sala-de-aula')->assertOk()->viewData('page')['props'];

        $this->assertSame($mine['account'], $there['account']);
        $this->assertSame([$item->ulid], array_column($there['account']['items'], 'ulid'));
        // O âmbito do navegador continua a ser por pessoa E organização.
        $this->assertNotSame($mine['storage_scope'], $there['storage_scope']);
    }

    #[Test]
    public function no_student_data_reaches_the_account_payload(): void
    {
        $this->enable();
        $enrollment = $this->enroll('Leonor Marcadora');
        $this->itemFor($this->teacher, ClassroomItemKind::Reading);
        $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['preferences' => $this->preferences(), 'revision' => 0])->assertOk();

        $props = $this->asTeacher()->get('/sala-de-aula')->assertOk()->viewData('page')['props'];
        $json = json_encode($props['account'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        foreach (['Leonor', 'Marcadora', $enrollment->ulid, $enrollment->student->ulid] as $marker) {
            $this->assertStringNotContainsString($marker, $json, "«{$marker}» chegou à conta da Sala de Aula.");
        }

        $this->assertSame(['preferences', 'revision', 'items'], array_keys($props['account']));
        $this->assertSame(
            ['ulid', 'kind', 'title', 'body', 'duration_minutes', 'ambient', 'position', 'revision'],
            array_keys($props['account']['items'][0]),
        );
    }

    // ------------------------------------------------------------ as preferências

    #[Test]
    public function saving_the_preferences_increments_the_revision(): void
    {
        $this->enable();

        $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['preferences' => $this->preferences(), 'revision' => 0])
            ->assertOk()
            ->assertExactJson(['preferences' => $this->preferences(), 'revision' => 1]);

        $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['preferences' => $this->preferences(['ambiente' => 'noite']), 'revision' => 1])
            ->assertOk()
            ->assertJsonPath('revision', 2)
            ->assertJsonPath('preferences.ambiente', 'noite');

        $this->assertSame(1, ClassroomSetting::query()->count());
        $setting = ClassroomSetting::query()->firstOrFail();
        $this->assertSame((int) $this->teacher->getKey(), (int) $setting->user_id);
        $this->assertSame(2, $setting->revision);
        $this->assertSame('noite', $setting->preferences['ambiente']);
    }

    #[Test]
    public function a_stale_revision_is_refused_with_the_current_state(): void
    {
        $this->enable();
        $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['preferences' => $this->preferences(), 'revision' => 0])->assertOk();

        // Outra janela ainda na revisão 0 (julga que não há nada gravado).
        $response = $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['preferences' => $this->preferences(['ambiente' => 'noite']), 'revision' => 0])
            ->assertStatus(409)
            ->assertJsonPath('revision', 1);
        $this->assertSamePreferences($this->preferences(), $response->json('preferences'));
        $this->assertIsString($response->json('message'));

        // Uma revisão adiantada também não passa.
        $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['preferences' => $this->preferences(), 'revision' => 7])->assertStatus(409);

        $this->assertSame('biblioteca', ClassroomSetting::query()->firstOrFail()->preferences['ambiente']);
    }

    #[Test]
    public function a_stale_revision_without_any_saved_row_reports_the_empty_state(): void
    {
        $this->enable();

        $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['preferences' => $this->preferences(), 'revision' => 3])
            ->assertStatus(409)
            ->assertJsonPath('revision', 0)
            ->assertJsonPath('preferences', null);

        $this->assertSame(0, ClassroomSetting::query()->count());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidPreferences(): array
    {
        return [
            'chave desconhecida' => [['nomeDoAluno' => 'Ana']],
            'ambiente inexistente' => [['ambiente' => 'praia']],
            'som inexistente' => [['som' => 'buzina']],
            'atividade inicial inexistente' => [['inicial' => 'jogo']],
            'fecho do marcador inexistente' => [['marcadorFecho' => 'c']],
            'booleano em texto' => [['mostrarHora' => 'true']],
            'booleano em número' => [['aviso30' => 1]],
            'booleano nulo' => [['inicialDestaque' => null]],
            'modo de frase inexistente' => [['fraseModo' => 'aleatoria']],
            'frase fixa com espaços' => [['fraseFixa' => 'uma frase livre']],
            'frase final demasiado longa' => [['fraseFimFixa' => str_repeat('a', 65)]],
            'rotação fora da lista' => [['rotacao' => 7]],
            'rotação em texto' => [['rotacao' => '5']],
            'depois do fim inexistente' => [['depoisDoFim' => 'apagar']],
            'género inexistente' => [['genero' => 'x']],
            'favoritas com texto livre' => [['fav' => ['Leia em silêncio.']]],
            'favoritas como objeto' => [['fav' => ['a' => 'leitura-01']]],
            'demasiadas escondidas' => [['ocultas' => array_map(fn (int $index): string => "f{$index}", range(1, 501))]],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[Test]
    #[DataProvider('invalidPreferences')]
    public function invalid_preferences_are_refused(array $overrides): void
    {
        $this->enable();

        $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['preferences' => $this->preferences($overrides), 'revision' => 0])
            ->assertUnprocessable();

        $this->assertSame(0, ClassroomSetting::query()->count());
    }

    #[Test]
    public function a_missing_preference_or_revision_is_refused(): void
    {
        $this->enable();
        $preferences = $this->preferences();
        unset($preferences['som']);

        $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['preferences' => $preferences, 'revision' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('preferences.som');
        $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['preferences' => $this->preferences()])
            ->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['preferences' => $this->preferences(['nomeDoAluno' => 'Ana']), 'revision' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('preferences');
    }

    // ------------------------------------------------------------ os itens

    #[Test]
    public function each_kind_of_item_is_created(): void
    {
        $this->enable();

        $phrase = $this->postItem(['kind' => 'phrase', 'title' => 'concentracao', 'body' => 'Um passo de cada vez.', 'position' => 3])
            ->assertCreated()
            ->assertJsonPath('item.kind', 'phrase')
            ->assertJsonPath('item.title', 'concentracao')
            ->assertJsonPath('item.position', 3)
            ->assertJsonPath('item.revision', 1)
            ->json('item');
        $this->assertSame(['ulid', 'kind', 'title', 'body', 'duration_minutes', 'ambient', 'position', 'revision'], array_keys($phrase));
        $this->assertSame(26, strlen($phrase['ulid']));

        $this->postItem(['kind' => 'activity', 'title' => 'Debate', 'body' => 'Em grupos de quatro.', 'duration_minutes' => 20, 'ambient' => null])
            ->assertCreated()
            ->assertJsonPath('item.duration_minutes', 20)
            ->assertJsonPath('item.ambient', null)
            ->assertJsonPath('item.position', 0);

        $this->postItem(['kind' => 'reading', 'title' => 'Leitura silenciosa', 'body' => 'Ler', 'duration_minutes' => 15, 'ambient' => 'biblioteca'])
            ->assertCreated()
            ->assertJsonPath('item.ambient', 'biblioteca');

        $this->postItem(['kind' => 'closing', 'title' => null, 'body' => 'Bom trabalho, até amanhã.'])
            ->assertCreated()
            ->assertJsonPath('item.title', null)
            ->assertJsonPath('item.body', 'Bom trabalho, até amanhã.');

        $this->assertSame(4, ClassroomItem::query()->where('user_id', $this->teacher->getKey())->count());
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidItems(): array
    {
        return [
            'tipo inexistente' => [['kind' => 'student', 'title' => 'x', 'body' => 'y'], 'kind'],
            'frase sem categoria' => [['kind' => 'phrase', 'body' => 'Frase'], 'title'],
            'frase com categoria inexistente' => [['kind' => 'phrase', 'title' => 'alunos', 'body' => 'Frase'], 'title'],
            'frase sem texto' => [['kind' => 'phrase', 'title' => 'leitura'], 'body'],
            'frase demasiado longa' => [['kind' => 'phrase', 'title' => 'leitura', 'body' => str_repeat('a', 301)], 'body'],
            'frase com duração' => [['kind' => 'phrase', 'title' => 'leitura', 'body' => 'Frase', 'duration_minutes' => 5], 'duration_minutes'],
            'frase com ambiente' => [['kind' => 'phrase', 'title' => 'leitura', 'body' => 'Frase', 'ambient' => 'noite'], 'ambient'],
            'atividade sem nome' => [['kind' => 'activity', 'body' => 'Instruções'], 'title'],
            'atividade com instruções demasiado longas' => [['kind' => 'activity', 'title' => 'A', 'body' => str_repeat('a', 4001)], 'body'],
            'atividade com duração zero' => [['kind' => 'activity', 'title' => 'A', 'duration_minutes' => 0], 'duration_minutes'],
            'atividade com ambiente inexistente' => [['kind' => 'activity', 'title' => 'A', 'ambient' => 'praia'], 'ambient'],
            'leitura sem duração' => [['kind' => 'reading', 'title' => 'L', 'ambient' => 'noite'], 'duration_minutes'],
            'leitura sem ambiente' => [['kind' => 'reading', 'title' => 'L', 'duration_minutes' => 10], 'ambient'],
            'leitura demasiado longa' => [['kind' => 'reading', 'title' => 'L', 'duration_minutes' => 241, 'ambient' => 'noite'], 'duration_minutes'],
            'leitura com título discreto longo' => [['kind' => 'reading', 'title' => 'L', 'body' => str_repeat('a', 121), 'duration_minutes' => 10, 'ambient' => 'noite'], 'body'],
            'fecho com título' => [['kind' => 'closing', 'title' => 'Fecho', 'body' => 'Até amanhã.'], 'title'],
            'fecho sem texto' => [['kind' => 'closing'], 'body'],
            'fecho demasiado longo' => [['kind' => 'closing', 'body' => str_repeat('a', 201)], 'body'],
            'posição negativa' => [['kind' => 'activity', 'title' => 'A', 'position' => -1], 'position'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[Test]
    #[DataProvider('invalidItems')]
    public function invalid_items_are_refused(array $payload, string $field): void
    {
        $this->enable();

        $this->postItem($payload)->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertSame(0, ClassroomItem::query()->count());
    }

    #[Test]
    public function the_reading_and_the_closing_are_one_per_person(): void
    {
        $this->enable();
        $reading = $this->itemFor($this->teacher, ClassroomItemKind::Reading);
        $closing = $this->itemFor($this->teacher, ClassroomItemKind::Closing);

        $this->postItem(['kind' => 'reading', 'title' => 'Outra', 'duration_minutes' => 10, 'ambient' => 'noite'])
            ->assertStatus(409)
            ->assertJsonPath('item.ulid', $reading->ulid)
            ->assertJsonStructure(['message', 'item']);
        $this->postItem(['kind' => 'closing', 'body' => 'Outro fecho.'])
            ->assertStatus(409)
            ->assertJsonPath('item.ulid', $closing->ulid);

        $this->assertSame(2, ClassroomItem::query()->count());

        // A de outra pessoa não conta.
        $this->itemFor(User::factory()->create(), ClassroomItemKind::Reading);
        $this->assertSame(1, ClassroomItem::query()->where('user_id', $this->teacher->getKey())->where('kind', 'reading')->count());
    }

    #[Test]
    public function activities_and_phrases_have_a_limit_per_person(): void
    {
        $this->enable();

        foreach (range(1, 50) as $index) {
            $this->itemFor($this->teacher, ClassroomItemKind::Activity, ['title' => "Atividade {$index}"]);
        }

        // As de outra pessoa não contam para o limite deste professor.
        $this->itemFor(User::factory()->create(), ClassroomItemKind::Activity);

        $this->postItem(['kind' => 'activity', 'title' => 'A 51.ª'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('kind');
        $this->assertSame(50, ClassroomItem::query()->where('user_id', $this->teacher->getKey())->count());

        foreach (range(1, 200) as $index) {
            $this->itemFor($this->teacher, ClassroomItemKind::Phrase, ['body' => "Frase {$index}"]);
        }

        $this->postItem(['kind' => 'phrase', 'title' => 'leitura', 'body' => 'A 201.ª'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('kind');

        // Uma atividade nova cabe depois de apagar outra.
        $this->asTeacher()->deleteJson('/sala-de-aula/itens/'.ClassroomItem::query()->where('kind', 'activity')->where('user_id', $this->teacher->getKey())->value('ulid'))->assertNoContent();
        $this->postItem(['kind' => 'activity', 'title' => 'Agora cabe'])->assertCreated();
    }

    #[Test]
    public function updating_an_item_increments_its_revision(): void
    {
        $this->enable();
        $item = $this->itemFor($this->teacher, ClassroomItemKind::Activity, ['title' => 'Debate']);

        $this->asTeacher()->putJson("/sala-de-aula/itens/{$item->ulid}", [
            'kind' => 'activity', 'title' => 'Debate em grupo', 'body' => 'Quatro por grupo.', 'duration_minutes' => 25, 'ambient' => 'natureza', 'position' => 4, 'revision' => 1,
        ])
            ->assertOk()
            ->assertExactJson(['item' => [
                'ulid' => $item->ulid, 'kind' => 'activity', 'title' => 'Debate em grupo', 'body' => 'Quatro por grupo.',
                'duration_minutes' => 25, 'ambient' => 'natureza', 'position' => 4, 'revision' => 2,
            ]]);

        $this->assertSame(2, $item->refresh()->revision);
    }

    #[Test]
    public function a_stale_item_revision_is_refused_with_the_current_item(): void
    {
        $this->enable();
        $item = $this->itemFor($this->teacher, ClassroomItemKind::Activity, ['title' => 'Atual', 'revision' => 3]);

        $this->asTeacher()->putJson("/sala-de-aula/itens/{$item->ulid}", ['kind' => 'activity', 'title' => 'Antiga', 'revision' => 2])
            ->assertStatus(409)
            ->assertJsonPath('item.title', 'Atual')
            ->assertJsonPath('item.revision', 3)
            ->assertJsonStructure(['message', 'item']);

        $this->assertSame('Atual', $item->refresh()->title);
    }

    #[Test]
    public function the_kind_of_an_item_never_changes(): void
    {
        $this->enable();
        $item = $this->itemFor($this->teacher, ClassroomItemKind::Activity, ['title' => 'Debate']);

        $this->asTeacher()->putJson("/sala-de-aula/itens/{$item->ulid}", ['kind' => 'closing', 'body' => 'Até amanhã.', 'revision' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('kind');
        $this->asTeacher()->putJson("/sala-de-aula/itens/{$item->ulid}", ['title' => 'Debate', 'revision' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('kind');
        $this->asTeacher()->putJson("/sala-de-aula/itens/{$item->ulid}", ['kind' => 'activity', 'title' => 'Debate'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('revision');

        $this->assertSame(ClassroomItemKind::Activity, $item->refresh()->kind);
        $this->assertSame(1, $item->revision);
    }

    #[Test]
    public function another_persons_item_is_not_found(): void
    {
        $this->enable();
        $stranger = User::factory()->create();
        $theirs = $this->itemFor($stranger, ClassroomItemKind::Activity, ['title' => 'Deles']);
        // Mesmo na mesma organização, e mesmo sendo o dono da organização: os itens são da pessoa.
        $this->organization->members()->attach($stranger, ['joined_at' => now()]);

        $this->asTeacher()->putJson("/sala-de-aula/itens/{$theirs->ulid}", ['kind' => 'activity', 'title' => 'Meu', 'revision' => 1])->assertNotFound();
        // Antes da validação: um corpo inválido também é 404, nunca 422.
        $this->asTeacher()->putJson("/sala-de-aula/itens/{$theirs->ulid}", [])->assertNotFound();
        $this->asTeacher()->deleteJson("/sala-de-aula/itens/{$theirs->ulid}")->assertNotFound();

        $this->assertSame('Deles', $theirs->refresh()->title);
        $this->assertTrue(ClassroomItem::query()->whereKey($theirs->getKey())->exists());
    }

    #[Test]
    public function deleting_an_item_answers_no_content_and_it_is_gone(): void
    {
        $this->enable();
        $item = $this->itemFor($this->teacher, ClassroomItemKind::Phrase);

        $this->asTeacher()->deleteJson("/sala-de-aula/itens/{$item->ulid}")->assertNoContent();

        $this->assertFalse(ClassroomItem::query()->whereKey($item->getKey())->exists());
        $this->asTeacher()->deleteJson("/sala-de-aula/itens/{$item->ulid}")->assertNotFound();
    }

    #[Test]
    public function the_items_are_addressed_by_ulid_never_by_id(): void
    {
        $this->enable();
        $item = $this->itemFor($this->teacher, ClassroomItemKind::Phrase);

        $this->asTeacher()->deleteJson("/sala-de-aula/itens/{$item->id}")->assertNotFound();
        $this->assertTrue(ClassroomItem::query()->whereKey($item->getKey())->exists());
    }

    // ------------------------------------------------------------ o encerramento da conta

    #[Test]
    public function closing_the_account_removes_the_settings_and_the_items(): void
    {
        $this->enable();
        $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['preferences' => $this->preferences(), 'revision' => 0])->assertOk();
        $this->itemFor($this->teacher, ClassroomItemKind::Phrase, ['body' => 'FRASE-QUE-SAI']);
        $this->itemFor($this->teacher, ClassroomItemKind::Closing, ['body' => 'FECHO-QUE-SAI']);

        $stranger = User::factory()->create();
        $this->itemFor($stranger, ClassroomItemKind::Activity, ['title' => 'FICA']);

        $removed = app(AnonymiseClosedAccount::class)->execute($this->teacher);

        $this->assertSame(1, $removed['classroom_settings']);
        $this->assertSame(2, $removed['classroom_items']);
        $this->assertSame(0, DB::table('classroom_settings')->where('user_id', $this->teacher->getKey())->count());
        $this->assertSame(0, DB::table('classroom_items')->where('user_id', $this->teacher->getKey())->count());
        // Só as desta pessoa.
        $this->assertSame(1, DB::table('classroom_items')->where('user_id', $stranger->getKey())->count());

        $audit = (string) json_encode(DB::table('audit_events')->get());
        $this->assertStringNotContainsString('FRASE-QUE-SAI', $audit);
        $this->assertStringNotContainsString('FECHO-QUE-SAI', $audit);
    }

    // ------------------------------------------------------------ sessão de suporte

    #[Test]
    public function a_support_session_cannot_write_the_teachers_texts(): void
    {
        $this->enable();
        $item = $this->itemFor($this->teacher, ClassroomItemKind::Activity);
        $support = $this->asTeacher()->withSession(['impersonator_id' => 999]);

        $support->putJson('/sala-de-aula/preferencias', ['preferences' => $this->preferences(), 'revision' => 0])->assertForbidden();
        $support->postJson('/sala-de-aula/itens', ['kind' => 'activity', 'title' => 'Pelo suporte'])->assertForbidden();
        $support->putJson("/sala-de-aula/itens/{$item->ulid}", ['kind' => 'activity', 'title' => 'Pelo suporte', 'revision' => $item->revision])->assertForbidden();
        $support->deleteJson("/sala-de-aula/itens/{$item->ulid}")->assertForbidden();

        $this->assertSame(0, ClassroomSetting::query()->count());
        $this->assertSame(1, ClassroomItem::query()->where('user_id', $this->teacher->getKey())->count());
        $this->assertNotSame('Pelo suporte', $item->fresh()?->title);
    }

    // ------------------------------------------------------------ o âmbito da página

    #[Test]
    public function a_write_from_a_page_opened_by_someone_else_is_refused(): void
    {
        $this->enable();
        // A página foi aberta por outra pessoa neste navegador: o cabeçalho traz o âmbito dela.
        $stranger = User::factory()->create();
        $theirs = ClassroomController::accountScope($stranger);

        $this->asTeacher()->withHeader('X-Classroom-Scope', $theirs)
            ->postJson('/sala-de-aula/itens', ['kind' => 'phrase', 'title' => 'leitura', 'body' => 'Frase de outra pessoa'])
            ->assertStatus(409);
        $this->assertSame(0, ClassroomItem::query()->where('user_id', $this->teacher->getKey())->count());

        // A da própria pessoa passa.
        $mine = $this->asTeacher()->get('/sala-de-aula')->assertOk()->viewData('page')['props']['account_scope'];
        $this->asTeacher()->withHeader('X-Classroom-Scope', $mine)
            ->postJson('/sala-de-aula/itens', ['kind' => 'phrase', 'title' => 'leitura', 'body' => 'A minha frase'])
            ->assertCreated();
    }

    #[Test]
    public function the_page_asks_for_its_history_entry_to_be_encrypted(): void
    {
        $this->enable();

        $response = $this->asTeacher()->get('/sala-de-aula')->assertOk();

        $this->assertTrue($response->viewData('page')['encryptHistory']);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    #[Test]
    public function repeating_a_creation_with_the_same_client_key_does_not_duplicate(): void
    {
        $this->enable();
        $payload = ['kind' => 'activity', 'title' => 'Pares', 'client_key' => '9b2f4c1e-7a3d-4e8b-9c0f-1d2e3f4a5b6c'];

        $first = $this->postItem($payload)->assertCreated()->json('item.ulid');
        // A repetição traz o texto mais recente (o professor continuou a escrever): fica esse.
        $again = $this->postItem(['title' => 'Pares, editada'] + $payload)->assertOk();

        $this->assertSame($first, $again->json('item.ulid'));
        $this->assertSame('Pares, editada', $again->json('item.title'));
        $this->assertSame(1, $again->json('item.revision'));

        // Alterado noutro dispositivo (revisão 2): uma repetição atrasada não o sobrescreve.
        $this->asTeacher()->putJson("/sala-de-aula/itens/{$first}", ['kind' => 'activity', 'title' => 'Do outro dispositivo', 'revision' => 1])->assertOk();
        $late = $this->postItem($payload)->assertStatus(409);
        $this->assertSame('Do outro dispositivo', $late->json('item.title'));
        $this->assertSame('Do outro dispositivo', ClassroomItem::query()->where('ulid', $first)->value('title'));
        $this->assertSame(1, ClassroomItem::query()->where('user_id', $this->teacher->getKey())->count());

        // A mesma chave noutra pessoa é outra criação.
        $stranger = User::factory()->create();
        $this->actingAs($stranger)->withSession(['organization_id' => $stranger->personalOrganization()->id])
            ->postJson('/sala-de-aula/itens', $payload)->assertCreated();

        $this->postItem(['kind' => 'activity', 'title' => 'X', 'client_key' => 'não-é-uuid'])->assertUnprocessable();
    }

    #[Test]
    public function the_account_scope_is_the_persons_in_every_organization(): void
    {
        $this->enable();
        $institution = User::factory()->create()->personalOrganization();
        $institution->members()->attach($this->teacher, ['joined_at' => now()]);

        $here = $this->asTeacher()->get('/sala-de-aula')->assertOk()->viewData('page')['props'];
        $there = $this->asUser($this->teacher, $institution)->get('/sala-de-aula')->assertOk()->viewData('page')['props'];

        // Uma chave de separador por organização, mas o mesmo âmbito da conta.
        $this->assertNotSame($here['storage_scope'], $there['storage_scope']);
        $this->assertSame($here['account_scope'], $there['account_scope']);

        // Uma página aberta na outra organização grava na conta da mesma pessoa.
        $this->asTeacher()->withHeader('X-Classroom-Scope', $there['account_scope'])
            ->postJson('/sala-de-aula/itens', ['kind' => 'phrase', 'title' => 'leitura', 'body' => 'De outra organização'])
            ->assertCreated();
    }

    #[Test]
    public function a_support_session_does_not_read_the_teachers_texts(): void
    {
        $this->enable();
        $this->itemFor($this->teacher, ClassroomItemKind::Activity, ['title' => 'TEXTO-PRIVADO']);
        $this->asTeacher()->putJson('/sala-de-aula/preferencias', ['preferences' => $this->preferences(), 'revision' => 0])->assertOk();

        $page = $this->asTeacher()->withSession(['impersonator_id' => 999])->get('/sala-de-aula')->assertOk()->viewData('page');

        $this->assertSame(['preferences' => null, 'revision' => 0, 'items' => []], $page['props']['account']);
        $this->assertStringNotContainsString('TEXTO-PRIVADO', (string) json_encode($page));
    }

    #[Test]
    public function deleting_with_a_stale_revision_does_not_delete_another_devices_edit(): void
    {
        $this->enable();
        $item = $this->itemFor($this->teacher, ClassroomItemKind::Activity, ['title' => 'Daqui']);
        $item->forceFill(['title' => 'Do outro dispositivo', 'revision' => 2])->save();

        $stale = $this->asTeacher()->deleteJson("/sala-de-aula/itens/{$item->ulid}?revision=1")->assertStatus(409);
        $this->assertSame('Do outro dispositivo', $stale->json('item.title'));
        $this->assertTrue(ClassroomItem::query()->whereKey($item->getKey())->exists());

        $this->asTeacher()->deleteJson("/sala-de-aula/itens/{$item->ulid}?revision=2")->assertNoContent();
        $this->assertFalse(ClassroomItem::query()->whereKey($item->getKey())->exists());
    }
}
