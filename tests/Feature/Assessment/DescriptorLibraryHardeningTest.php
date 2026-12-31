<?php

namespace Tests\Feature\Assessment;

use App\Http\Controllers\DescriptorLibraryController;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\ReportLibraryEntry;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A biblioteca de descritores depois da segunda revisão (P8.2): a guarda de nomes forte e fraca
 * (minúsculas pedem confirmação, maiúscula ou nome completo recusam, partilhar recusa sempre), NFD,
 * só inscrições ativas de anos recentes, turmas só observadas; partilhas órfãs; o índice único; o
 * máximo de 500 ativos; o seletor com limite por tipo e pesquisa. SÓ DADOS FICTÍCIOS.
 */
class DescriptorLibraryHardeningTest extends TestCase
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

    private function submit(string $text, array $extra = [], ?User $user = null): TestResponse
    {
        return $this->actAs($user ?? $this->owner, $this->school)
            ->postJson('/descritores', ['dimension' => 'descriptor_consolidated', 'text' => $text, ...$extra]);
    }

    private function entry(User $user, string $text, string $kind = 'descriptor_consolidated', array $attributes = []): ReportLibraryEntry
    {
        return $this->inTenant($this->school, function () use ($user, $text, $kind, $attributes): ReportLibraryEntry {
            $entry = new ReportLibraryEntry;
            $entry->forceFill([
                'organization_id' => $this->school->id,
                'user_id' => $user->id,
                'kind' => $kind,
                'label' => $text,
                'active' => true,
                ...$attributes,
            ])->save();

            return $entry;
        });
    }

    /** @return list<array<string, mixed>> */
    private function picker(User $user, string $query = ''): array
    {
        return $this->actAs($user, $this->school)->getJson('/descritores/seletor'.($query === '' ? '' : '?q='.urlencode($query)))->assertOk()->json('descriptors');
    }

    #[Test]
    public function a_lower_case_word_that_matches_a_name_asks_for_confirmation_and_sharing_always_refuses(): void
    {
        $class = $this->makeClass($this->school, '7.º A', [$this->owner->id => 'owner']);
        $this->enrolled($this->school, $class, 'Clara Dias');

        $this->submit('Explica de forma clara o raciocínio')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirm' => 'A palavra «clara» coincide com o nome de um aluno. Se não se refere a um aluno, confirme.'])
            ->assertJsonMissingValidationErrors(['text']);

        $this->submit('Explica de forma clara o raciocínio', ['confirm' => true])->assertCreated();

        // Com maiúscula fora do início, ou nome e apelido seguidos em minúsculas, é um nome: recusa sempre.
        $this->submit('A Clara explica', ['confirm' => true])->assertJsonValidationErrors(['text' => 'O texto tem «Clara», que é o nome de um aluno.']);
        $this->submit('explica como a clara dias', ['confirm' => true])->assertJsonValidationErrors(['text' => 'O texto tem «clara», «dias», que são nomes de alunos.']);
        $this->submit("a Cla\u{00AD}ra explica", ['confirm' => true])->assertJsonValidationErrors(['text']);

        // A primeira palavra com maiúscula é fraca («Clara organização…»); a mensagem nomeia todas as palavras.
        $this->submit('Clara organização das ideias')
            ->assertJsonValidationErrors(['confirm' => 'A palavra «Clara» coincide com o nome de um aluno.']);
        // No início de cada frase (depois de «.», «!», «?» ou de uma quebra de linha), a maiúscula é da frase.
        $this->submit('Lê com atenção. Clara exposição das ideias')->assertJsonValidationErrors(['confirm' => 'A palavra «Clara»']);
        $this->submit("Lê com atenção!\nClara exposição das ideias")->assertJsonValidationErrors(['confirm' => 'A palavra «Clara»']);
        $this->submit('Lê com atenção, Clara exposição das ideias')->assertJsonValidationErrors(['text' => '«Clara»']);

        $this->submit('clara e com dias marcados')
            ->assertJsonValidationErrors(['confirm' => 'As palavras «clara», «dias» coincidem com nomes de alunos. Se não se referem a alunos, confirme.']);

        $entry = $this->inTenant($this->school, fn () => ReportLibraryEntry::query()->where('user_id', $this->owner->id)->sole());
        $this->actAs($this->owner, $this->school)->putJson("/descritores/{$entry->ulid}/partilha", ['shared' => true])
            ->assertJsonValidationErrors(['shared' => 'O texto tem «clara», que coincide com o nome de um aluno']);
        $this->assertNull($this->inTenant($this->school, fn () => $entry->fresh()?->shared_at));
    }

    #[Test]
    public function a_name_and_a_surname_joined_by_a_particle_are_strong_and_sharing_refuses_a_name_at_the_start(): void
    {
        $class = $this->makeClass($this->school, '7.º A', [$this->owner->id => 'owner']);
        $this->enrolled($this->school, $class, 'Maria de Sousa');

        $this->submit('a maria de sousa consolidou', ['confirm' => true])->assertJsonValidationErrors(['text' => '«maria», «sousa»']);
        // O «e» não liga nome e apelido: duas palavras soltas pedem confirmação.
        $this->submit('maria e sousa')->assertJsonValidationErrors(['confirm' => 'As palavras «maria», «sousa»']);

        // «d'», com apóstrofo reto ou curvo, liga.
        $this->enrolled($this->school, $class, "Rui d'Ávila");
        $this->submit("o rui d'ávila leu", ['confirm' => true])->assertJsonValidationErrors(['text' => '«rui», «ávila»']);
        $this->submit('o rui d’ávila leu', ['confirm' => true])->assertJsonValidationErrors(['text' => '«rui», «ávila»']);

        // No início de uma frase pede confirmação; partilhar recusa na mesma.
        $this->submit('Sousa e saber: rever as frações')->assertJsonValidationErrors(['confirm']);
        $this->submit('Sousa e saber: rever as frações', ['confirm' => true])->assertCreated();
        $entry = $this->inTenant($this->school, fn () => ReportLibraryEntry::query()->where('user_id', $this->owner->id)->sole());
        $this->actAs($this->owner, $this->school)->putJson("/descritores/{$entry->ulid}/partilha", ['shared' => true])->assertJsonValidationErrors(['shared']);
    }

    #[Test]
    public function decomposed_unicode_is_compared_as_the_same_name(): void
    {
        $class = $this->makeClass($this->school, '7.º A', [$this->owner->id => 'owner']);
        $this->enrolled($this->school, $class, 'João Gonçalves');
        $this->enrolled($this->school, $class, "Ine\u{0302}s Moura");

        foreach (["O Joa\u{0303}o consolidou" => "Joa\u{0303}o", "Revela dificuldade o Gonc\u{0327}alves" => "Gonc\u{0327}alves", 'A Inês leu' => 'Inês'] as $text => $word) {
            $response = $this->submit($text)->assertJsonValidationErrors(['text']);
            $this->assertStringContainsString(
                \Normalizer::normalize("«{$word}»", \Normalizer::FORM_C),
                (string) \Normalizer::normalize((string) $response->json('errors.text.0'), \Normalizer::FORM_C),
            );
        }
    }

    #[Test]
    public function enrolments_of_recent_years_count_in_any_state_except_annulled_and_observed_classes_do(): void
    {
        $observed = $this->makeClass($this->school, '8.º B', [$this->owner->id => 'observer']);
        $this->enrolled($this->school, $observed, 'Leonor Observada');
        $current = $this->makeClass($this->school, '7.º A', [$this->owner->id => 'owner']);
        $this->enrolled($this->school, $current, 'Tomás Transferido', 'transferred_out');
        $annulled = $this->enrolled($this->school, $current, 'Gaspar Anulado', 'left');
        $this->inTenant($this->school, fn () => Enrollment::query()->where('student_id', $annulled->id)->update(['status_reason' => 'annulled_by_mistake']));

        $old = $this->inTenant($this->school, function (): SchoolClass {
            $year = AcademicYear::factory()->recycle($this->school)->create(['label' => '2022/2023', 'starts_on' => '2022-09-12', 'ends_on' => '2023-06-30']);
            $class = SchoolClass::factory()->recycle($this->school)->create([
                'academic_year_id' => $year->id, 'subject_id' => Subject::factory()->recycle($this->school)->create()->id, 'label' => '5.º C',
            ]);
            $class->teachers()->attach($this->owner->id, ['role' => 'owner']);

            return $class;
        });
        $this->enrolled($this->school, $old, 'Henrique Antigo');

        $this->submit('A Leonor organizou o trabalho')->assertJsonValidationErrors(['text' => '«Leonor»']);
        $this->submit('Organizou o trabalho com o Tomás')->assertJsonValidationErrors(['text' => '«Tomás»']);
        $this->submit('Organizou o trabalho com o Gaspar')->assertCreated();
        $this->submit('Organizou o trabalho com o Henrique')->assertCreated();
    }

    #[Test]
    public function a_shared_descriptor_of_someone_who_left_or_was_anonymised_is_no_longer_offered(): void
    {
        $this->entry($this->colleague, 'Partilhado por quem saiu', 'descriptor_guidance', ['shared_at' => now()]);
        $third = $this->plainUser('Terceira Colega');
        $this->school->members()->attach($third->id, ['joined_at' => now()]);
        $this->entry($third, 'Partilhado por conta encerrada', 'descriptor_guidance', ['shared_at' => now()]);

        $this->assertCount(2, $this->picker($this->owner));

        $this->school->members()->detach($this->colleague->id);
        $third->forceFill(['deactivated_at' => now()])->save();

        $this->assertSame([], $this->picker($this->owner));
    }

    #[Test]
    public function the_same_descriptor_cannot_exist_twice_even_bypassing_the_controller(): void
    {
        $this->entry($this->owner, 'Organiza a resposta por passos');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->entry($this->owner, '  organiza   a resposta POR passos ');
    }

    #[Test]
    public function editing_into_the_text_of_an_archived_descriptor_points_to_it(): void
    {
        $this->entry($this->owner, 'Rever as frações', 'descriptor_guidance', ['archived_at' => now()]);
        $other = $this->entry($this->owner, 'Outro texto', 'descriptor_guidance');

        $this->actAs($this->owner, $this->school)
            ->putJson("/descritores/{$other->ulid}", ['dimension' => 'descriptor_guidance', 'text' => 'rever as frações'])
            ->assertJsonValidationErrors(['text' => 'Este descritor já está na biblioteca, arquivado: reative-o em «Arquivados».']);
    }

    #[Test]
    public function the_limit_of_500_active_descriptors_holds_for_creating_reactivating_and_restoring(): void
    {
        $this->inTenant($this->school, function (): void {
            $rows = [];

            foreach (range(1, ReportLibraryEntry::DESCRIPTORS_PERSONAL_MAX) as $index) {
                $rows[] = [
                    'ulid' => (string) Str::ulid(), 'organization_id' => $this->school->id, 'user_id' => $this->owner->id,
                    'kind' => 'descriptor_consolidated', 'label' => "Descritor {$index}", 'descriptor_key' => "descritor {$index}",
                    'active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
                ];
            }

            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table('report_library_entries')->insert($chunk);
            }
        });
        $archived = $this->entry($this->owner, 'Arquivado antes', 'descriptor_guidance', ['archived_at' => now()]);

        $limit = 'A biblioteca já tem 500 descritores ativos';
        $this->submit('Um a mais')->assertJsonValidationErrors(['text' => $limit]);
        $this->submit('arquivado antes', ['dimension' => 'descriptor_guidance'])->assertJsonValidationErrors(['text' => $limit]);
        $this->actAs($this->owner, $this->school)->postJson("/descritores/{$archived->ulid}/reativar")->assertJsonValidationErrors(['restore' => $limit]);

        $this->assertNotNull($this->inTenant($this->school, fn () => $archived->fresh()?->archived_at));
        $this->assertSame(500, $this->inTenant($this->school, fn () => ReportLibraryEntry::query()->where('user_id', $this->owner->id)->whereNull('archived_at')->count()));
    }

    #[Test]
    public function in_mysql_the_search_ignores_accents_and_case(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('A pesquisa sem acentos depende da collation do MySQL.');
        }

        $this->entry($this->owner, 'Frações equivalentes', 'descriptor_guidance');
        $this->entry($this->owner, 'Leitura em voz alta', 'descriptor_guidance');

        $this->assertSame(['Frações equivalentes'], array_column($this->picker($this->owner, 'FRACOES'), 'text'));
    }

    #[Test]
    public function the_picker_offers_at_most_200_of_each_type_and_finds_the_rest_by_searching(): void
    {
        $this->inTenant($this->school, function (): void {
            $rows = [];

            foreach (range(1, DescriptorLibraryController::PICKER_PER_DIMENSION + 1) as $index) {
                $label = sprintf('Orientação %03d', $index);
                $rows[] = [
                    'ulid' => (string) Str::ulid(), 'organization_id' => $this->school->id, 'user_id' => $this->owner->id,
                    'kind' => 'descriptor_guidance', 'label' => $label, 'descriptor_key' => mb_strtolower($label),
                    'active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
                ];
            }

            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table('report_library_entries')->insert($chunk);
            }
        });

        $response = $this->actAs($this->owner, $this->school)->getJson('/descritores/seletor')->assertOk();
        $this->assertCount(200, $response->json('descriptors'));
        $this->assertTrue($response->json('truncated'));

        $found = $this->picker($this->owner, 'orientação 201');
        $this->assertSame(['Orientação 201'], array_column($found, 'text'));
    }
}
