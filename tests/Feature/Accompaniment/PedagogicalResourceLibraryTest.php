<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\PedagogicalResource;
use App\Models\PedagogicalResourceFavourite;
use App\Models\User;
use App\Support\Accompaniment\StudentReadingTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsResourceFixtures;
use Tests\TestCase;

/**
 * O BANCO DE RECURSOS E ESTRATÉGIAS (E13, EE17, primeira versão; §10.24): criar, editar, organizar
 * por facetas, arquivar e reativar; pesquisar e filtrar dentro do que cada um pode ler; favoritos
 * primeiro; partilhar com a escola (só numa instituição) e deixar de partilhar; a secção
 * «Partilhados na escola»; o encerramento de uma conta. SÓ DADOS FICTÍCIOS.
 *
 * Atores numa instituição: a dona, uma colega, o responsável; e alguém de outra organização.
 */
class PedagogicalResourceLibraryTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsResourceFixtures;
    use RefreshDatabase;

    private User $head;

    private User $owner;

    private User $colleague;

    private Organization $school;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->owner = $this->plainUser('Dona do Recurso');
        $this->colleague = $this->plainUser('Colega Fictícia');
        $this->school = $this->institution($this->head, [$this->owner, $this->colleague]);
    }

    /**
     * @return array<string, mixed>
     */
    private function props(User $viewer, string $url): array
    {
        return AssertableInertia::fromTestResponse($this->actAs($viewer, $this->school)->get($url)->assertOk())->toArray()['props'];
    }

    // ------------------------------------------------------------------- criar e editar

    #[Test]
    public function a_resource_is_created_with_its_facets_and_the_audit_never_carries_the_text(): void
    {
        $this->actAs($this->owner, $this->school)->post('/acompanhamento/biblioteca', [
            'kind' => 'material',
            'title' => '  Pictogramas   da rotina ',
            'description' => "Cartões com a rotina do dia.\nUsar à entrada.",
            'url' => 'https://exemplo.test/pictogramas',
            'source' => 'Exemplo Editora',
            'licence_note' => 'CC BY-SA 4.0',
            'areas' => ['autonomy', 'communication', 'autonomy'],
            'needs' => ['Organização da rotina', 'organização da rotina'],
            'competences' => ['Comunicação aumentativa'],
            'objectives' => ['Antecipar as atividades do dia'],
            'tags' => ['DUA', ' pictogramas '],
        ])->assertRedirect('/acompanhamento/biblioteca')->assertSessionHasNoErrors();

        $resource = $this->inTenant($this->school, fn () => PedagogicalResource::query()->with('tags')->sole());
        $this->assertSame('Pictogramas da rotina', $resource->title);
        $this->assertSame("Cartões com a rotina do dia.\nUsar à entrada.", $resource->description);
        $this->assertNull($resource->shared_at, 'Privado por omissão.');
        $this->assertSame((int) $this->owner->id, (int) $resource->user_id);
        $this->assertEqualsCanonicalizing([
            'area:autonomy', 'area:communication', 'need:Organização da rotina', 'competence:Comunicação aumentativa',
            'objective:Antecipar as atividades do dia', 'free:DUA', 'free:pictogramas',
        ], $resource->tags->map(fn ($tag) => $tag->facet->value.':'.$tag->value)->all());

        $this->actAs($this->owner, $this->school)->put("/acompanhamento/biblioteca/{$resource->ulid}", [
            'kind' => 'template', 'title' => 'Pictogramas da rotina (modelo)', 'areas' => ['autonomy'],
        ])->assertSessionHasNoErrors();

        $fresh = $this->inTenant($this->school, fn () => $resource->fresh(['tags']));
        $this->assertSame('template', $fresh->kind->value);
        $this->assertNull($fresh->url);
        $this->assertSame(['area:autonomy'], $fresh->tags->map(fn ($tag) => $tag->facet->value.':'.$tag->value)->all());

        $events = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'like', 'pedagogical_resource.%')->get());
        $this->assertSame(['pedagogical_resource.created', 'pedagogical_resource.updated'], $events->pluck('event')->all());
        $json = (string) json_encode($events->map(fn (AuditEvent $event) => [$event->summary, $event->properties])->all(), JSON_UNESCAPED_UNICODE);
        foreach (['Pictogramas', 'rotina', 'exemplo.test', 'Exemplo Editora'] as $text) {
            $this->assertStringNotContainsString($text, $json);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unsafeLinks(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'data' => ['data:text/html,<b>x</b>'],
            'file' => ['file:///etc/passwd'],
            'ftp' => ['ftp://exemplo.test/ficheiro'],
            'sem servidor' => ['https://'],
            'texto' => ['exemplo.test/sem-protocolo'],
        ];
    }

    #[Test]
    #[DataProvider('unsafeLinks')]
    public function only_web_links_are_accepted(string $url): void
    {
        $this->actAs($this->owner, $this->school)->post('/acompanhamento/biblioteca', ['kind' => 'external_link', 'title' => 'Ligação', 'url' => $url])
            ->assertSessionHasErrors('url');

        $this->assertSame(0, DB::table('pedagogical_resources')->count());
    }

    #[Test]
    public function the_kind_and_the_title_are_required_and_there_is_no_diagnosis_facet(): void
    {
        $this->actAs($this->owner, $this->school)->post('/acompanhamento/biblioteca', ['kind' => 'diagnosis', 'title' => '   '])
            ->assertSessionHasErrors(['kind', 'title']);
        $this->actAs($this->owner, $this->school)->post('/acompanhamento/biblioteca', ['kind' => 'strategy', 'title' => 'X', 'areas' => ['dyslexia']])
            ->assertSessionHasErrors('areas.0');

        $this->assertSame(0, DB::table('pedagogical_resources')->count());
        // Nada de diagnóstico nos filtros que a página oferece.
        $props = $this->props($this->owner, '/acompanhamento/biblioteca');
        $this->assertSame(['kinds', 'areas'], array_keys($props['options']));
        $this->assertStringNotContainsStringIgnoringCase('diagn', (string) json_encode($props['options'], JSON_UNESCAPED_UNICODE));
    }

    // --------------------------------------------------------------- pesquisa e filtros

    #[Test]
    public function search_and_filters_read_only_what_the_viewer_may_read_and_favourites_come_first(): void
    {
        $alpha = $this->resourceOf($this->school, $this->owner, 'Alfabeto móvel', ['kind' => 'material', 'description' => 'Letras soltas'], [['area', 'reading'], ['free', 'manipuláveis']]);
        $beta = $this->resourceOf($this->school, $this->owner, 'Bingo das sílabas', ['kind' => 'activity'], [['area', 'reading'], ['need', 'Consciência fonológica']]);
        $this->resourceOf($this->school, $this->owner, 'Calendário visual', ['kind' => 'material'], [['area', 'autonomy']]);
        $this->resourceOf($this->school, $this->colleague, 'PRIVADO-DA-COLEGA sílabas', [], [['area', 'reading']]);
        $this->inTenant($this->school, fn () => (new PedagogicalResourceFavourite)->forceFill(['user_id' => $this->owner->id, 'pedagogical_resource_id' => $beta->id])->save());

        $titles = fn (array $props): array => array_column($props['library']['rows'], 'title');

        // Favoritos primeiro; depois por título.
        $this->assertSame(['Bingo das sílabas', 'Alfabeto móvel', 'Calendário visual'], $titles($this->props($this->owner, '/acompanhamento/biblioteca')));
        // Texto: título, descrição e etiquetas — nunca o recurso privado de outra pessoa.
        $this->assertSame(['Bingo das sílabas'], $titles($this->props($this->owner, '/acompanhamento/biblioteca?q=sílabas')));
        $this->assertSame(['Alfabeto móvel'], $titles($this->props($this->owner, '/acompanhamento/biblioteca?q=letras')));
        $this->assertSame(['Alfabeto móvel'], $titles($this->props($this->owner, '/acompanhamento/biblioteca?q=manipul')));
        $this->assertSame(['Bingo das sílabas'], $titles($this->props($this->owner, '/acompanhamento/biblioteca?tipo=activity')));
        $this->assertSame(['Bingo das sílabas', 'Alfabeto móvel'], $titles($this->props($this->owner, '/acompanhamento/biblioteca?area=reading')));
        $this->assertSame(['Bingo das sílabas'], $titles($this->props($this->owner, '/acompanhamento/biblioteca?etiqueta='.urlencode('need:Consciência fonológica'))));
        $this->assertSame(['Bingo das sílabas'], $titles($this->props($this->owner, '/acompanhamento/biblioteca?favoritos=1')));

        $props = $this->props($this->owner, '/acompanhamento/biblioteca');
        $this->assertContains('need:Consciência fonológica', array_column($props['library']['tag_options'], 'value'));
        $this->assertStringNotContainsString('PRIVADO-DA-COLEGA', json_encode($props, JSON_UNESCAPED_UNICODE));

        // A colega não lê nada da dona, e o seletor do diário também não.
        $this->assertStringNotContainsString('Alfabeto', json_encode($this->props($this->colleague, '/acompanhamento/biblioteca'), JSON_UNESCAPED_UNICODE));
        $options = $this->actAs($this->colleague, $this->school)->getJson('/acompanhamento/biblioteca/opcoes')->assertOk()->json('resources');
        $this->assertSame(['PRIVADO-DA-COLEGA sílabas'], array_column($options, 'title'));
        $this->assertSame(0, count(array_filter($options, fn (array $option) => $option['ulid'] === $alpha->ulid)));
    }

    #[Test]
    public function the_head_reads_none_of_the_members_private_resources(): void
    {
        $this->resourceOf($this->school, $this->owner, 'PRIVADO-DA-DONA', ['description' => 'DESCRICAO-PRIVADA']);

        foreach (['/acompanhamento/biblioteca', '/acompanhamento/biblioteca/escola'] as $url) {
            $json = json_encode($this->props($this->head, $url), JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('PRIVADO-DA-DONA', $json);
            $this->assertStringNotContainsString('DESCRICAO-PRIVADA', $json);
        }

        $this->assertSame([], $this->actAs($this->head, $this->school)->getJson('/acompanhamento/biblioteca/opcoes')->assertOk()->json('resources'));
        $this->assertFalse(StudentReadingTable::accompanyingMayRead(StudentReadingTable::RESOURCES_PRIVATE));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::RESOURCES_PRIVATE));
    }

    // --------------------------------------------------------------------- partilha

    #[Test]
    public function sharing_is_an_explicit_opt_in_the_colleagues_read_it_with_the_authors_name_and_unsharing_hides_it(): void
    {
        $resource = $this->resourceOf($this->school, $this->owner, 'Guião de leitura a pares', ['url' => 'https://exemplo.test/guiao', 'description' => 'Leitura em pares.']);

        $this->assertSame([], $this->props($this->colleague, '/acompanhamento/biblioteca/escola')['library']['rows']);

        $this->actAs($this->owner, $this->school)->put("/acompanhamento/biblioteca/{$resource->ulid}/partilha", ['shared' => true])->assertSessionHasNoErrors();

        $rows = $this->props($this->colleague, '/acompanhamento/biblioteca/escola')['library']['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame(['Guião de leitura a pares', 'Dona do Recurso', false], [$rows[0]['title'], $rows[0]['author'], $rows[0]['own']]);
        // A dona não se vê a si própria em «Partilhados na escola»: o seu fica em «Os meus», marcado.
        $this->assertSame([], $this->props($this->owner, '/acompanhamento/biblioteca/escola')['library']['rows']);
        $this->assertTrue($this->props($this->owner, '/acompanhamento/biblioteca')['library']['rows'][0]['shared']);

        // A colega pode marcá-lo como favorito; não o pode alterar.
        $this->actAs($this->colleague, $this->school)->put("/acompanhamento/biblioteca/{$resource->ulid}/favorito", ['favourite' => true])->assertRedirect();
        $this->assertTrue($this->props($this->colleague, '/acompanhamento/biblioteca/escola')['library']['rows'][0]['favourite']);
        $this->actAs($this->colleague, $this->school)->put("/acompanhamento/biblioteca/{$resource->ulid}", ['kind' => 'strategy', 'title' => 'Mudado'])->assertForbidden();
        $this->actAs($this->colleague, $this->school)->put("/acompanhamento/biblioteca/{$resource->ulid}/partilha", ['shared' => false])->assertForbidden();

        $this->actAs($this->owner, $this->school)->put("/acompanhamento/biblioteca/{$resource->ulid}/partilha", ['shared' => false])->assertSessionHasNoErrors();
        $this->assertSame([], $this->props($this->colleague, '/acompanhamento/biblioteca/escola')['library']['rows']);
        $this->actAs($this->colleague, $this->school)->put("/acompanhamento/biblioteca/{$resource->ulid}/favorito", ['favourite' => false])->assertNotFound();

        $events = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'like', 'pedagogical_resource.%')->pluck('event')->all());
        $this->assertSame(['pedagogical_resource.shared', 'pedagogical_resource.unshared'], $events);
    }

    #[Test]
    public function a_personal_account_has_no_one_to_share_with(): void
    {
        [$teacher, $personal] = $this->personalAccount();
        $resource = $this->resourceOf($personal, $teacher, 'Recurso pessoal');

        $this->actAs($teacher, $personal)->put("/acompanhamento/biblioteca/{$resource->ulid}/partilha", ['shared' => true])->assertSessionHasErrors('shared');
        $this->assertNull($resource->fresh()?->shared_at);

        $this->actAs($teacher, $personal)->get('/acompanhamento/biblioteca/escola')->assertRedirect('/acompanhamento/biblioteca');
        $this->assertFalse(AssertableInertia::fromTestResponse($this->actAs($teacher, $personal)->get('/acompanhamento/biblioteca'))->toArray()['props']['canShare']);
    }

    #[Test]
    public function archiving_never_deletes_stops_sharing_and_restoring_keeps_it_private(): void
    {
        $resource = $this->resourceOf($this->school, $this->owner, 'Jogo da memória', ['shared_at' => now()]);

        $this->actAs($this->owner, $this->school)->post("/acompanhamento/biblioteca/{$resource->ulid}/arquivar")->assertSessionHasNoErrors();
        $fresh = $resource->fresh();
        $this->assertNotNull($fresh?->archived_at);
        $this->assertNull($fresh?->shared_at);

        $props = $this->props($this->owner, '/acompanhamento/biblioteca');
        $this->assertSame([], $props['library']['rows']);
        $this->assertSame(['Jogo da memória'], array_column($props['library']['archived'], 'title'));
        $this->assertSame([], $this->actAs($this->owner, $this->school)->getJson('/acompanhamento/biblioteca/opcoes')->json('resources'));

        $this->actAs($this->owner, $this->school)->put("/acompanhamento/biblioteca/{$resource->ulid}/partilha", ['shared' => true])->assertSessionHasErrors('shared');
        $this->actAs($this->owner, $this->school)->post("/acompanhamento/biblioteca/{$resource->ulid}/reativar")->assertSessionHasNoErrors();
        $this->assertNull($resource->fresh()?->archived_at);
        $this->assertNull($resource->fresh()?->shared_at);
        $this->assertSame(1, DB::table('pedagogical_resources')->count());
    }

    #[Test]
    public function the_picker_offers_own_and_shared_resources_favourites_first_and_never_archived_ones(): void
    {
        $this->resourceOf($this->school, $this->owner, 'Zeta do próprio');
        $favourite = $this->resourceOf($this->school, $this->colleague, 'Ómega partilhado', ['shared_at' => now(), 'url' => 'https://exemplo.test/omega']);
        $this->resourceOf($this->school, $this->colleague, 'Privado da colega');
        $this->resourceOf($this->school, $this->owner, 'Arquivado do próprio', ['archived_at' => now()]);
        $this->actAs($this->owner, $this->school)->put("/acompanhamento/biblioteca/{$favourite->ulid}/favorito", ['favourite' => true]);

        $options = $this->actAs($this->owner, $this->school)->getJson('/acompanhamento/biblioteca/opcoes')->assertOk()->json('resources');

        $this->assertSame(['Ómega partilhado', 'Zeta do próprio'], array_column($options, 'title'));
        $this->assertSame(['ulid', 'title', 'kind', 'kind_label', 'url', 'archived', 'private', 'own', 'favourite', 'author'], array_keys($options[0]));
        $this->assertSame([true, false, false, 'Colega Fictícia'], [$options[0]['favourite'], $options[0]['private'], $options[0]['own'], $options[0]['author']]);
        $this->assertTrue($options[1]['private']);
        $this->assertSame(['Zeta do próprio'], array_column($this->actAs($this->owner, $this->school)->getJson('/acompanhamento/biblioteca/opcoes?q=zeta')->json('resources'), 'title'));
    }

    #[Test]
    public function the_library_costs_a_constant_number_of_queries(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actAs($this->owner, $this->school)->get('/acompanhamento/biblioteca')->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $this->resourceOf($this->school, $this->owner, 'Um', [], [['area', 'reading'], ['free', 'a']]);
        $count(); // O primeiro pedido aquece as caches da aplicação.
        $before = $count();

        foreach (range(1, 6) as $index) {
            $this->resourceOf($this->school, $this->owner, "Outro {$index}", [], [['area', 'writing'], ['need', "n{$index}"]]);
        }

        $this->assertSame($before, $count());
    }

    // ------------------------------------------------------------------ encerramento

    #[Test]
    public function closing_a_personal_account_erases_the_texts_and_keeps_an_archived_skeleton(): void
    {
        [$teacher, $personal] = $this->personalAccount();
        $resource = $this->resourceOf($personal, $teacher, 'TITULO-A-APAGAR', ['description' => 'DESCRICAO-A-APAGAR', 'url' => 'https://exemplo.test/x', 'source' => 'FONTE'], [['free', 'ETIQUETA-A-APAGAR']]);
        $this->inTenant($personal, fn () => (new PedagogicalResourceFavourite)->forceFill(['user_id' => $teacher->id, 'pedagogical_resource_id' => $resource->id])->save());
        $institutional = $this->resourceOf($this->school, $this->colleague, 'FICA-NA-ESCOLA', ['shared_at' => now()]);
        $this->inTenant($this->school, fn () => (new PedagogicalResourceFavourite)->forceFill(['user_id' => $this->colleague->id, 'pedagogical_resource_id' => $institutional->id])->save());

        $teacher->forceFill(['closure_requested_at' => now()->subYear()])->save();
        $removed = app(AnonymiseClosedAccount::class)->execute($teacher);

        $this->assertSame(1, $removed['pedagogical_resource_texts']);
        $this->assertSame(1, $removed['pedagogical_resource_favourites']);
        $row = DB::table('pedagogical_resources')->where('id', $resource->id)->first();
        $this->assertNull($row->title);
        $this->assertNull($row->description);
        $this->assertNull($row->url);
        $this->assertNull($row->source);
        $this->assertNotNull($row->archived_at);
        $this->assertSame(0, DB::table('pedagogical_resource_tags')->where('pedagogical_resource_id', $resource->id)->count());

        // Numa instituição nada muda por causa de outra conta.
        $this->assertSame('FICA-NA-ESCOLA', DB::table('pedagogical_resources')->where('id', $institutional->id)->value('title'));
        $this->assertSame(1, DB::table('pedagogical_resource_favourites')->where('user_id', $this->colleague->id)->count());
    }
}
