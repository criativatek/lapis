<?php

namespace Tests\Feature\Accompaniment;

use App\Models\AuditEvent;
use App\Models\DiaryTag;
use App\Models\DiaryTagPreference;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsDiaryTagFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * A BIBLIOTECA DE ETIQUETAS DO DIÁRIO (E13, contributo 1, decisão 4): o conjunto do sistema,
 * as etiquetas pessoais (criar, editar, arquivar, reativar), favoritas e escondidas — e a
 * MATRIZ das rotas: uma etiqueta pessoal é só do seu dono (404 a todos os outros, o
 * responsável incluído); uma do sistema marca-se por cada um e nunca se edita (403).
 *
 * Atores numa instituição: a dona, uma colega, o responsável; e alguém de outra organização.
 */
class DiaryTagLibraryTest extends TestCase
{
    use BuildsDiaryTagFixtures;
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $head;

    private User $owner;

    private User $colleague;

    private Organization $school;

    private DiaryTag $mine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->owner = $this->plainUser('Dona da Etiqueta');
        $this->colleague = $this->plainUser('Colega Fictícia');
        $this->school = $this->institution($this->head, [$this->owner, $this->colleague]);
        $this->mine = $this->personalTag($this->school, $this->owner, 'ETIQUETA-PRIVADA', ['area' => 'reading', 'default_sentence' => 'FRASE-PRIVADA']);
    }

    // --------------------------------------------------------------- o conjunto do sistema

    #[Test]
    public function the_system_set_is_exactly_the_approved_examples_global_and_without_invented_sentences(): void
    {
        $labels = DiaryTag::query()->withoutGlobalScopes()->whereNull('user_id')->orderBy('sort_order')->pluck('label')->all();

        $this->assertSame([
            'Promoção da manutenção da atenção', 'Organização de apontamentos no caderno diário', 'Reeducação da leitura',
            'Reeducação da escrita', 'Regulação de emoções', 'Regulação de comportamentos', 'Exercícios de cálculo',
            'Treino de leitura', 'Interpretação orientada', 'Resolução de problemas do quotidiano',
            'Definição de objetivos a curto e médio prazo', 'Exercícios com dinheiro', 'Estratégias de estudo autónomo',
            'Comunicação em sociedade', 'Exercícios de autoconhecimento',
        ], $labels);
        $this->assertSame(0, DB::table('diary_tags')->whereNull('user_id')->whereNotNull('default_sentence')->count());
        $this->assertSame(0, DB::table('diary_tags')->whereNull('user_id')->whereNull('code')->count());
    }

    #[Test]
    public function the_page_shows_the_system_set_and_only_the_viewers_own_tags(): void
    {
        $response = $this->actAs($this->colleague, $this->school)->get('/acompanhamento/etiquetas')->assertOk();

        $response->assertInertia(fn ($page) => $page->component('accompaniment/DiaryTags')->has('tags', 15));
        $this->assertStringNotContainsString('ETIQUETA-PRIVADA', $this->propsJson($response));

        $this->actAs($this->owner, $this->school)->get('/acompanhamento/etiquetas')
            ->assertInertia(fn ($page) => $page->has('tags', 16));
    }

    #[Test]
    public function the_head_reads_none_of_the_members_tags(): void
    {
        $response = $this->actAs($this->head, $this->school)->get('/acompanhamento/etiquetas')->assertOk();

        $this->assertStringNotContainsString('ETIQUETA-PRIVADA', $this->propsJson($response));
        $this->assertStringNotContainsString('FRASE-PRIVADA', $this->propsJson($response));
    }

    // ------------------------------------------------------------------ criar e editar

    #[Test]
    public function a_personal_tag_is_created_edited_archived_and_restored_by_its_owner_and_the_audit_never_carries_the_text(): void
    {
        $this->actAs($this->colleague, $this->school)->post('/acompanhamento/etiquetas', ['label' => '  Leitura   a pares ', 'area' => 'reading', 'default_sentence' => 'Fez-se leitura a pares.'])
            ->assertSessionHasNoErrors();

        $tag = $this->inTenant($this->school, fn () => DiaryTag::query()->where('user_id', $this->colleague->id)->sole());
        $this->assertSame('Leitura a pares', $tag->label);
        $this->assertSame('reading', $tag->area?->value);

        $this->actAs($this->colleague, $this->school)->put("/acompanhamento/etiquetas/{$tag->ulid}", ['label' => 'Leitura em pares', 'area' => null, 'default_sentence' => null])
            ->assertSessionHasNoErrors();
        $this->actAs($this->colleague, $this->school)->post("/acompanhamento/etiquetas/{$tag->ulid}/arquivar")->assertSessionHasNoErrors();
        $this->assertNotNull($tag->fresh()?->archived_at);
        $this->actAs($this->colleague, $this->school)->post("/acompanhamento/etiquetas/{$tag->ulid}/reativar")->assertSessionHasNoErrors();
        $this->assertNull($tag->fresh()?->archived_at);
        $this->assertNull($tag->fresh()?->area);

        $events = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'like', 'diary_tag.%')->get());
        $this->assertSame(['diary_tag.created', 'diary_tag.updated', 'diary_tag.archived', 'diary_tag.restored'], $events->pluck('event')->all());
        $this->assertStringNotContainsString('Leitura', (string) json_encode($events->map(fn (AuditEvent $event) => [$event->summary, $event->properties])->all(), JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function a_duplicate_name_is_refused_on_the_page_and_returned_as_the_same_tag_in_the_quick_creation(): void
    {
        $this->actAs($this->owner, $this->school)->post('/acompanhamento/etiquetas', ['label' => 'etiqueta-privada'])
            ->assertSessionHasErrors(['label' => 'Já tem uma etiqueta com este nome.']);

        $this->actAs($this->owner, $this->school)->postJson('/acompanhamento/etiquetas', ['label' => 'Etiqueta-Privada'])
            ->assertOk()
            ->assertJsonPath('tag.ulid', $this->mine->ulid);

        $created = $this->actAs($this->owner, $this->school)->postJson('/acompanhamento/etiquetas', ['label' => 'Nova Rápida', 'area' => 'mathematics'])
            ->assertCreated()
            ->assertJsonPath('tag.label', 'Nova Rápida')
            ->assertJsonPath('tag.area', 'mathematics')
            ->assertJsonPath('tag.system', false);

        $this->assertSame(2, DB::table('diary_tags')->where('user_id', $this->owner->id)->count());
        $this->assertIsString($created->json('tag.ulid'));
    }

    #[Test]
    public function an_empty_name_and_an_unknown_area_are_refused(): void
    {
        $this->actAs($this->owner, $this->school)->post('/acompanhamento/etiquetas', ['label' => '   '])->assertSessionHasErrors('label');
        $this->actAs($this->owner, $this->school)->post('/acompanhamento/etiquetas', ['label' => 'Diagnóstico', 'area' => 'diagnosis'])->assertSessionHasErrors('area');
        $this->actAs($this->owner, $this->school)->postJson('/acompanhamento/etiquetas', ['label' => ''])->assertStatus(422);
    }

    // --------------------------------------------------------------- favoritas e escondidas

    #[Test]
    public function system_tags_are_marked_as_favourite_or_hidden_but_never_edited_or_archived(): void
    {
        $system = $this->systemTag('money_exercises');

        $this->actAs($this->owner, $this->school)->put("/acompanhamento/etiquetas/{$system->ulid}", ['label' => 'Alterada'])->assertForbidden();
        $this->actAs($this->owner, $this->school)->post("/acompanhamento/etiquetas/{$system->ulid}/arquivar")->assertForbidden();
        $this->assertSame('Exercícios com dinheiro', $system->fresh()?->label);
        $this->assertNull($system->fresh()?->archived_at);

        $this->actAs($this->owner, $this->school)->put("/acompanhamento/etiquetas/{$system->ulid}/preferencia", ['favourite' => true])->assertSessionHasNoErrors();
        $this->actAs($this->owner, $this->school)->put("/acompanhamento/etiquetas/{$this->systemTag('self_knowledge')->ulid}/preferencia", ['hidden' => true])->assertSessionHasNoErrors();

        // A favorita vem primeiro; a escondida não aparece no registo da sessão, mas na página sim.
        $this->actAs($this->owner, $this->school)->get('/acompanhamento/diario')->assertInertia(fn ($page) => $page
            ->where('diaryTags.tags.0.ulid', $system->ulid)
            ->where('diaryTags.tags.0.favourite', true)
            ->has('diaryTags.tags', 15));

        // Preferências por pessoa: a colega não as vê.
        $this->actAs($this->colleague, $this->school)->get('/acompanhamento/diario')->assertInertia(fn ($page) => $page
            ->where('diaryTags.tags.0.favourite', false)
            ->has('diaryTags.tags', 15));

        // Esconder tira a favorita.
        $this->actAs($this->owner, $this->school)->put("/acompanhamento/etiquetas/{$system->ulid}/preferencia", ['hidden' => true]);
        $preference = $this->inTenant($this->school, fn () => DiaryTagPreference::query()->where('user_id', $this->owner->id)->where('diary_tag_id', $system->id)->sole());
        $this->assertTrue($preference->hidden);
        $this->assertFalse($preference->favourite);
    }

    // ------------------------------------------------------------------------- a matriz

    /**
     * @return array<string, array{string, string}>
     */
    public static function routes(): array
    {
        return [
            'editar' => ['put', ''],
            'arquivar' => ['post', '/arquivar'],
            'reativar' => ['post', '/reativar'],
            'preferência' => ['put', '/preferencia'],
        ];
    }

    #[Test]
    #[DataProvider('routes')]
    public function a_personal_tag_answers_404_to_everybody_but_its_owner(string $method, string $suffix): void
    {
        [$stranger, $strangerOrganization] = $this->personalAccount('Pessoa de Outra Organização');
        $url = "/acompanhamento/etiquetas/{$this->mine->ulid}{$suffix}";
        $body = ['label' => 'ROUBADA', 'favourite' => true];

        foreach ([[$this->colleague, $this->school], [$this->head, $this->school], [$stranger, $strangerOrganization]] as [$actor, $organization]) {
            $this->actAs($actor, $organization)->{$method}($url, $body)->assertNotFound();
        }

        $this->assertSame('ETIQUETA-PRIVADA', $this->mine->fresh()?->label);
        $this->assertNull($this->mine->fresh()?->archived_at);
        $this->assertSame(0, DB::table('diary_tag_preferences')->count());

        $this->actAs($this->owner, $this->school)->{$method}($url, ['label' => 'ETIQUETA-PRIVADA', 'favourite' => true])->assertRedirect();
    }

    #[Test]
    public function without_the_module_the_routes_do_not_open(): void
    {
        $this->grantAccompaniment($this->school, false);

        $this->actAs($this->owner, $this->school)->get('/acompanhamento/etiquetas')->assertForbidden();
        $this->actAs($this->owner, $this->school)->post('/acompanhamento/etiquetas', ['label' => 'X'])->assertForbidden();
        $this->actAs($this->owner, $this->school)->put("/acompanhamento/etiquetas/{$this->mine->ulid}/preferencia", ['favourite' => true])->assertForbidden();
    }

    #[Test]
    public function a_support_session_refuses_the_writes_and_reads_still_work(): void
    {
        $this->actAs($this->owner, $this->school)->withSession(['impersonator_id' => $this->head->id])
            ->post('/acompanhamento/etiquetas', ['label' => 'Em suporte'])->assertForbidden();

        $this->assertSame(1, DB::table('diary_tags')->whereNotNull('user_id')->count());
    }
}
