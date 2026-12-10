<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Organization;
use App\Models\PedagogicalResource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsResourceFixtures;
use Tests\TestCase;

/**
 * A MATRIZ das rotas com `{pedagogicalResource}` (E13, EE17; §10.24), contra todos os atores: a dona,
 * uma colega, o responsável da instituição e alguém de outra organização — para um recurso PRIVADO
 * e para um PARTILHADO com a escola.
 *
 *  - Privado: só a dona; 404 a todos os outros (o responsável incluído), como um que não existe.
 *  - Partilhado: todos os membros o leem e o marcam como favorito; só a dona o altera (403 a quem já
 *    o lê, com o motivo). Outra organização: 404 sempre.
 *
 * E sem o módulo, nenhuma rota da biblioteca abre.
 */
class PedagogicalResourceRouteMatrixTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsResourceFixtures;
    use RefreshDatabase;

    /** @var array<string, User> */
    private array $actors = [];

    /** @var array<string, Organization> */
    private array $contexts = [];

    private Organization $school;

    /** @var array<string, PedagogicalResource> */
    private array $resources = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $head = $this->plainUser('Responsável Fictícia');
        $owner = $this->plainUser('Dona do Recurso');
        $colleague = $this->plainUser('Colega Fictícia');
        $this->school = $this->institution($head, [$owner, $colleague]);
        [$stranger, $elsewhere] = $this->personalAccount('Professora de Outra Organização');

        $this->actors = ['owner' => $owner, 'colleague' => $colleague, 'head' => $head, 'other organization' => $stranger];
        $this->contexts = ['owner' => $this->school, 'colleague' => $this->school, 'head' => $this->school, 'other organization' => $elsewhere];

        $this->resources = [
            'private' => $this->resourceOf($this->school, $owner, 'Recurso privado'),
            'shared' => $this->resourceOf($this->school, $owner, 'Recurso partilhado', ['shared_at' => now()]),
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public static function writeRoutes(): array
    {
        return [
            'editar' => ['get', '/acompanhamento/biblioteca/%s/editar', []],
            'guardar' => ['put', '/acompanhamento/biblioteca/%s', ['kind' => 'strategy', 'title' => 'Novo título']],
            'arquivar' => ['post', '/acompanhamento/biblioteca/%s/arquivar', []],
            'reativar' => ['post', '/acompanhamento/biblioteca/%s/reativar', []],
            'partilha' => ['put', '/acompanhamento/biblioteca/%s/partilha', ['shared' => true]],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[Test]
    #[DataProvider('writeRoutes')]
    public function only_the_owner_changes_a_resource(string $method, string $uri, array $payload): void
    {
        $expected = [
            'private' => ['owner' => 'ok', 'colleague' => 404, 'head' => 404, 'other organization' => 404],
            'shared' => ['owner' => 'ok', 'colleague' => 403, 'head' => 403, 'other organization' => 404],
        ];

        foreach ($this->resources as $visibility => $resource) {
            foreach ($this->actors as $actor => $user) {
                // Cada pedido parte do mesmo estado (arquivar deixa de partilhar; partilhar muda a visibilidade).
                DB::table('pedagogical_resources')->where('id', $resource->id)->update(['shared_at' => $visibility === 'shared' ? now() : null, 'archived_at' => null]);
                $response = $this->actAs($user, $this->contexts[$actor])->{$method}(sprintf($uri, $resource->ulid), $payload);
                $want = $expected[$visibility][$actor];

                if ($want === 'ok') {
                    $this->assertContains($response->status(), [200, 302], "{$actor} devia poder ({$visibility}).");
                    $response->assertSessionHasNoErrors();
                } else {
                    $this->assertSame($want, $response->status(), "{$actor} num recurso {$visibility}.");
                }
            }
        }

        // Nenhum ator que não a dona mudou o título.
        $this->assertContains($this->resources['private']->fresh()?->title, ['Recurso privado', 'Novo título']);
        $this->assertContains($this->resources['shared']->fresh()?->title, ['Recurso partilhado', 'Novo título']);
    }

    #[Test]
    public function a_shared_resource_is_marked_as_favourite_by_any_member_a_private_one_only_by_its_owner(): void
    {
        $expected = [
            'private' => ['owner' => 302, 'colleague' => 404, 'head' => 404, 'other organization' => 404],
            'shared' => ['owner' => 302, 'colleague' => 302, 'head' => 302, 'other organization' => 404],
        ];

        foreach ($this->resources as $visibility => $resource) {
            foreach ($this->actors as $actor => $user) {
                $status = $this->actAs($user, $this->contexts[$actor])->put("/acompanhamento/biblioteca/{$resource->ulid}/favorito", ['favourite' => true])->status();
                $this->assertSame($expected[$visibility][$actor], $status, "{$actor} num recurso {$visibility}.");
            }
        }
    }

    #[Test]
    public function a_private_resource_never_reaches_another_person_by_any_parameterless_route(): void
    {
        foreach (['colleague', 'head'] as $actor) {
            foreach (['/acompanhamento/biblioteca', '/acompanhamento/biblioteca/escola'] as $url) {
                $this->assertStringNotContainsString('Recurso privado', $this->actAs($this->actors[$actor], $this->school)->get($url)->assertOk()->getContent() ?: '');
            }

            $this->assertStringNotContainsString('Recurso privado', (string) json_encode($this->actAs($this->actors[$actor], $this->school)->getJson('/acompanhamento/biblioteca/opcoes')->json()));
        }

        $this->assertSame([], $this->actAs($this->actors['other organization'], $this->contexts['other organization'])->getJson('/acompanhamento/biblioteca/opcoes')->json('resources'));
    }

    #[Test]
    public function without_the_module_no_library_route_opens(): void
    {
        $this->grantAccompaniment($this->school, false);
        $owner = $this->actors['owner'];
        $ulid = $this->resources['private']->ulid;

        foreach ([
            ['get', '/acompanhamento/biblioteca'], ['get', '/acompanhamento/biblioteca/escola'], ['get', '/acompanhamento/biblioteca/opcoes'],
            ['get', '/acompanhamento/biblioteca/novo'], ['post', '/acompanhamento/biblioteca'], ['get', "/acompanhamento/biblioteca/{$ulid}/editar"],
            ['put', "/acompanhamento/biblioteca/{$ulid}/favorito"],
        ] as [$method, $url]) {
            $this->assertContains($this->actAs($owner, $this->school)->{$method}($url)->status(), [403, 404], "{$method} {$url} abriu sem o módulo.");
        }
    }
}
