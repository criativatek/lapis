<?php

namespace Tests\Feature\Assessment;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\ReportLibraryEntry;
use App\Models\User;
use App\Services\Reporting\ReportLibraryProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A BIBLIOTECA PESSOAL DE DESCRITORES (P8.2, D2): criar, alterar, arquivar, reativar e partilhar;
 * o seletor rápido; o isolamento entre pessoas e organizações; nenhum nome de aluno; os leitores
 * antigos da biblioteca pedagógica não os veem; nada se escreve numa sessão de suporte técnico.
 * SÓ DADOS FICTÍCIOS.
 */
class DescriptorLibraryTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $owner;

    private User $colleague;

    private Organization $school;

    protected function setUp(): void
    {
        parent::setUp();

        $head = $this->plainUser('Responsável Fictícia');
        $this->owner = $this->plainUser('Dona dos Descritores');
        $this->colleague = $this->plainUser('Colega Fictícia');
        $this->school = $this->institution($head, [$this->owner, $this->colleague]);
    }

    private function create(User $user, Organization $organization, string $dimension, string $text): ReportLibraryEntry
    {
        $this->actAs($user, $organization)
            ->post('/descritores', ['dimension' => $dimension, 'text' => $text])
            ->assertSessionHasNoErrors();

        return $this->inTenant($organization, fn () => ReportLibraryEntry::query()
            ->where('user_id', $user->id)->where('label', trim((string) preg_replace('/\s+/u', ' ', $text)))->sole());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function picker(User $user, Organization $organization): array
    {
        return $this->actAs($user, $organization)->getJson('/descritores/seletor')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->json('descriptors');
    }

    #[Test]
    public function a_descriptor_is_created_private_and_offered_in_the_picker_without_its_text_in_the_audit(): void
    {
        $entry = $this->create($this->owner, $this->school, 'descriptor_difficulty', '  Interpreta   enunciados com várias etapas ');

        $this->assertSame('Interpreta enunciados com várias etapas', $entry->label);
        $this->assertSame('descriptor_difficulty', $entry->kind);
        $this->assertSame((int) $this->school->id, (int) $entry->organization_id);
        $this->assertNull($entry->shared_at, 'Privado por omissão.');

        $this->assertSame([[
            'ulid' => $entry->ulid,
            'dimension' => 'descriptor_difficulty',
            'text' => 'Interpreta enunciados com várias etapas',
            'mine' => true,
        ]], $this->picker($this->owner, $this->school));

        $events = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'like', 'descriptor.%')->get());
        $this->assertSame(['descriptor.created'], $events->pluck('event')->all());
        $this->assertStringNotContainsString('enunciados', (string) json_encode($events->map(fn (AuditEvent $event) => [$event->summary, $event->properties])->all(), JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function the_picker_can_create_one_with_a_json_request(): void
    {
        $this->actAs($this->owner, $this->school)
            ->postJson('/descritores', ['dimension' => 'descriptor_guidance', 'text' => 'Rever as frações equivalentes'])
            ->assertCreated()
            ->assertJsonPath('descriptor.text', 'Rever as frações equivalentes')
            ->assertJsonPath('descriptor.dimension', 'descriptor_guidance')
            ->assertJsonPath('descriptor.mine', true);

        $this->actAs($this->owner, $this->school)
            ->postJson('/descritores', ['dimension' => 'descriptor_guidance', 'text' => 'rever as FRAÇÕES equivalentes'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['text' => 'Este descritor já está na biblioteca.']);

        $this->actAs($this->owner, $this->school)
            ->postJson('/descritores', ['dimension' => 'outra', 'text' => 'Qualquer'])
            ->assertJsonValidationErrors(['dimension']);
    }

    #[Test]
    public function a_text_with_the_name_of_a_student_of_the_authors_classes_is_refused(): void
    {
        $class = $this->makeClass($this->school, '7.º A', [$this->owner->id => 'owner']);
        $this->enrolled($this->school, $class, 'Beatriz Fictícia Moreira');

        foreach ([
            'A Beatriz consolidou as frações' => 'O texto tem «Beatriz», que é o nome de um aluno.',
            'O Moreira revela dificuldade' => 'O texto tem «Moreira», que é o nome de um aluno.',
            'Beatriz Fictícia Moreira' => 'O texto tem «Beatriz», «Fictícia», «Moreira», que são nomes de alunos.',
            'CONSOLIDOU: BEATRIZ' => 'O texto tem «BEATRIZ», que é o nome de um aluno.',
            'A Beatriz Ficticia' => 'O texto tem «Beatriz», «Ficticia», que são nomes de alunos.',
        ] as $text => $message) {
            $this->actAs($this->owner, $this->school)
                ->postJson('/descritores', ['dimension' => 'descriptor_consolidated', 'text' => $text])
                ->assertJsonValidationErrors(['text' => $message]);
        }

        $this->actAs($this->owner, $this->school)
            ->postJson('/descritores', ['dimension' => 'descriptor_consolidated', 'text' => 'Consolidou as frações equivalentes'])
            ->assertCreated();

        $this->assertSame(1, $this->inTenant($this->school, fn () => ReportLibraryEntry::query()->where('user_id', $this->owner->id)->count()));
    }

    #[Test]
    public function private_descriptors_are_invisible_to_colleagues_and_other_organizations(): void
    {
        $entry = $this->create($this->owner, $this->school, 'descriptor_consolidated', 'Resolve problemas de proporcionalidade');

        $this->assertSame([], $this->picker($this->colleague, $this->school));

        foreach ([
            ['put', "/descritores/{$entry->ulid}", ['dimension' => 'descriptor_consolidated', 'text' => 'Outro']],
            ['post', "/descritores/{$entry->ulid}/arquivar", []],
            ['put', "/descritores/{$entry->ulid}/partilha", ['shared' => true]],
        ] as [$method, $url, $data]) {
            $this->actAs($this->colleague, $this->school)->{$method.'Json'}($url, $data)->assertNotFound();
        }

        [$stranger, $strangerOrganization] = $this->personalAccount('Pessoa de Fora');
        $this->assertSame([], $this->picker($stranger, $strangerOrganization));
        $this->actAs($stranger, $strangerOrganization)->putJson("/descritores/{$entry->ulid}", ['dimension' => 'descriptor_consolidated', 'text' => 'Outro'])->assertNotFound();

        $this->assertSame('Resolve problemas de proporcionalidade', $this->inTenant($this->school, fn () => $entry->fresh()?->label));
    }

    #[Test]
    public function a_shared_descriptor_is_offered_to_colleagues_read_only_and_archiving_withdraws_it(): void
    {
        $entry = $this->create($this->owner, $this->school, 'descriptor_guidance', 'Ler o enunciado duas vezes antes de responder');

        $this->actAs($this->owner, $this->school)->put("/descritores/{$entry->ulid}/partilha", ['shared' => true])->assertSessionHasNoErrors();

        $this->assertSame([[
            'ulid' => $entry->ulid,
            'dimension' => 'descriptor_guidance',
            'text' => 'Ler o enunciado duas vezes antes de responder',
            'mine' => false,
        ]], $this->picker($this->colleague, $this->school));

        $this->actAs($this->colleague, $this->school)
            ->putJson("/descritores/{$entry->ulid}", ['dimension' => 'descriptor_guidance', 'text' => 'Mudado'])
            ->assertForbidden();

        $this->actAs($this->colleague, $this->school)->get('/descritores')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('descriptors/Index')
                ->where('descriptors', [])
                ->where('sharedByColleagues.0.text', 'Ler o enunciado duas vezes antes de responder')
                ->where('sharedByColleagues.0.author', 'Dona dos Descritores'));

        $this->actAs($this->owner, $this->school)->post("/descritores/{$entry->ulid}/arquivar")->assertSessionHasNoErrors();

        $this->assertSame([], $this->picker($this->colleague, $this->school));
        $this->assertSame([], $this->picker($this->owner, $this->school), 'Arquivado: fora do seletor.');
        $fresh = $this->inTenant($this->school, fn () => $entry->fresh());
        $this->assertNotNull($fresh?->archived_at, 'Arquivar nunca apaga.');
        $this->assertNull($fresh->shared_at, 'Arquivar deixa de partilhar.');

        $this->actAs($this->owner, $this->school)->get('/descritores')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('descriptors.0.archived', true));

        $this->actAs($this->owner, $this->school)->post("/descritores/{$entry->ulid}/reativar")->assertSessionHasNoErrors();
        $this->assertCount(1, $this->picker($this->owner, $this->school));
        $this->assertSame([], $this->picker($this->colleague, $this->school), 'Reativado continua privado.');
    }

    #[Test]
    public function sharing_rechecks_the_text_and_a_personal_account_has_nobody_to_share_with(): void
    {
        [$teacher, $personal] = $this->personalAccount('Professora Pessoal');
        $entry = $this->create($teacher, $personal, 'descriptor_difficulty', 'Organizar a resposta por passos');

        $this->actAs($teacher, $personal)->putJson("/descritores/{$entry->ulid}/partilha", ['shared' => true])
            ->assertJsonValidationErrors(['shared' => 'Numa conta pessoal não há com quem partilhar.']);

        // Na escola: um descritor escrito antes de o aluno existir na turma é verificado de novo ao partilhar.
        $shared = $this->create($this->owner, $this->school, 'descriptor_difficulty', 'Revela dificuldade nos passos de Tavares');
        $class = $this->makeClass($this->school, '8.º B', [$this->owner->id => 'owner']);
        $this->enrolled($this->school, $class, 'Rui Tavares');

        $this->actAs($this->owner, $this->school)->putJson("/descritores/{$shared->ulid}/partilha", ['shared' => true])
            ->assertJsonValidationErrors(['shared']);
        $this->assertNull($this->inTenant($this->school, fn () => $shared->fresh()?->shared_at));
    }

    #[Test]
    public function editing_a_descriptor_changes_only_future_choices_and_keeps_the_dimension_rules(): void
    {
        $entry = $this->create($this->owner, $this->school, 'descriptor_consolidated', 'Identifica a ideia principal');

        $this->actAs($this->owner, $this->school)->put("/descritores/{$entry->ulid}", [
            'dimension' => 'descriptor_difficulty', 'text' => 'Identifica a ideia principal de um texto',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['type' => 'success', 'message' => 'Descritor guardado. As observações onde já foi usado ficam como estavam.'], session('inertia.flash_data')['toast']);

        $fresh = $this->inTenant($this->school, fn () => $entry->fresh());
        $this->assertSame('descriptor_difficulty', $fresh?->kind);
        $this->assertSame('Identifica a ideia principal de um texto', $fresh->label);
        $this->assertSame((string) $entry->ulid, (string) $fresh->ulid);
    }

    #[Test]
    public function writing_again_the_text_of_an_archived_descriptor_brings_it_back_instead_of_a_twin(): void
    {
        $entry = $this->create($this->owner, $this->school, 'descriptor_guidance', 'Rever as frações');
        $this->actAs($this->owner, $this->school)->post("/descritores/{$entry->ulid}/arquivar")->assertSessionHasNoErrors();

        $this->actAs($this->owner, $this->school)
            ->postJson('/descritores', ['dimension' => 'descriptor_guidance', 'text' => 'rever as frações'])
            ->assertCreated()
            ->assertJsonPath('descriptor.ulid', $entry->ulid);

        $this->assertSame(1, $this->inTenant($this->school, fn () => ReportLibraryEntry::query()->where('user_id', $this->owner->id)->count()));
        $this->assertNull($this->inTenant($this->school, fn () => $entry->fresh()?->archived_at));
    }

    #[Test]
    public function the_old_readers_of_the_pedagogical_library_never_see_descriptors(): void
    {
        $this->create($this->owner, $this->school, 'descriptor_difficulty', 'DESCRITOR-PESSOAL-INVISIVEL');

        $difficulties = $this->inTenant($this->school, fn () => app(ReportLibraryProvider::class)->difficulties());

        $this->assertStringNotContainsString('DESCRITOR-PESSOAL-INVISIVEL', (string) json_encode($difficulties, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function closing_a_personal_account_takes_its_descriptors_and_leaves_the_schools_alone(): void
    {
        [$teacher, $personal] = $this->personalAccount();
        $this->create($teacher, $personal, 'descriptor_consolidated', 'TEXTO-A-APAGAR');
        $this->create($this->colleague, $this->school, 'descriptor_guidance', 'FICA-NA-ESCOLA');

        $teacher->forceFill(['closure_requested_at' => now()->subYear()])->save();
        $removed = app(AnonymiseClosedAccount::class)->execute($teacher);

        $this->assertSame(1, $removed['descriptors']);
        $this->assertSame(0, DB::table('report_library_entries')->where('label', 'TEXTO-A-APAGAR')->count());
        $this->assertSame(1, DB::table('report_library_entries')->where('label', 'FICA-NA-ESCOLA')->count());
    }

    #[Test]
    public function nothing_is_written_during_a_support_session(): void
    {
        $entry = $this->create($this->owner, $this->school, 'descriptor_consolidated', 'Usa vocabulário específico');
        $support = ['organization_id' => $this->school->id, 'impersonator_id' => $this->colleague->id];

        $this->actingAs($this->owner)->withSession($support)
            ->postJson('/descritores', ['dimension' => 'descriptor_consolidated', 'text' => 'Novo'])->assertForbidden();
        $this->actingAs($this->owner)->withSession($support)
            ->putJson("/descritores/{$entry->ulid}", ['dimension' => 'descriptor_consolidated', 'text' => 'Mudado'])->assertForbidden();
        $this->actingAs($this->owner)->withSession($support)
            ->postJson("/descritores/{$entry->ulid}/arquivar")->assertForbidden();

        $this->assertSame(1, $this->inTenant($this->school, fn () => ReportLibraryEntry::query()->where('user_id', $this->owner->id)->count()));
        $this->assertSame('Usa vocabulário específico', $this->inTenant($this->school, fn () => $entry->fresh()?->label));
        $this->assertNull($this->inTenant($this->school, fn () => $entry->fresh()?->archived_at));
    }
}
