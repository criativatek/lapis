<?php

namespace Tests\Feature\Subjects;

use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\SubjectCodeGenerator;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O código da disciplina deixou de ser obrigatório: vazio, o servidor gera-o a
 * partir do nome e garante a unicidade no âmbito da organização.
 */
class SubjectCodeGenerationTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string}> */
    public static function names(): array
    {
        return [
            'uma palavra: as quatro primeiras letras, sem acentos' => ['Português', 'PORT'],
            'uma palavra curta' => ['Arte', 'ARTE'],
            'duas palavras: as iniciais' => ['Educação Física', 'EF'],
            'palavras de ligação não contam' => ['Estudo do Meio', 'EM'],
            'siglas' => ['Tecnologias da Informação e Comunicação', 'TIC'],
            'pontuação e espaços a mais' => ['  Física  e  Química A! ', 'FQA'],
            'nada aproveitável' => ['???', 'DISC'],
        ];
    }

    #[Test]
    #[DataProvider('names')]
    public function the_abbreviation_is_uppercase_without_accents(string $name, string $expected): void
    {
        $this->assertSame($expected, app(SubjectCodeGenerator::class)->abbreviation($name));
    }

    #[Test]
    public function an_empty_code_is_generated_from_the_name_and_stored(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/subjects', ['name' => 'Matemática', 'code' => ''])->assertRedirect('/subjects');
        $this->actingAs($user)->post('/subjects', ['name' => 'Cidadania'])->assertRedirect('/subjects');

        $codes = Subject::query()->orderBy('id')->pluck('code', 'name')->all();
        $this->assertSame(['Matemática' => 'MATE', 'Cidadania' => 'CIDA'], $codes);
    }

    #[Test]
    public function a_collision_gets_a_numeric_suffix_inside_the_same_organization_only(): void
    {
        $user = User::factory()->create();

        foreach (['Matemática', 'Matemática B', 'Matemática'] as $name) {
            $this->actingAs($user)->post('/subjects', ['name' => $name])->assertRedirect('/subjects');
        }

        // «Matemática B» → iniciais MB (não colide); a segunda «Matemática» → MATE2.
        $this->assertSame(['MATE', 'MB', 'MATE2'], Subject::query()->orderBy('id')->pluck('code')->all());

        // Outra organização começa do zero: o âmbito é o da organização.
        $other = User::factory()->create();
        $this->actingAs($other)->post('/subjects', ['name' => 'Matemática'])->assertRedirect('/subjects');
        $this->assertSame(
            'MATE',
            Subject::withoutGlobalScope('organization')->where('organization_id', $other->personalOrganization()->getKey())->value('code'),
        );
    }

    #[Test]
    public function the_collision_is_found_regardless_of_case_against_a_code_typed_by_hand(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post('/subjects', ['name' => 'Português', 'code' => 'port']);

        $this->actingAs($user)->post('/subjects', ['name' => 'Portugal Contemporâneo Avançado Especial'])->assertRedirect('/subjects');
        $this->actingAs($user)->post('/subjects', ['name' => 'Portuguesa'])->assertRedirect('/subjects');

        $this->assertSame(['port', 'PCAE', 'PORT2'], Subject::query()->orderBy('id')->pluck('code')->all());
    }

    #[Test]
    public function an_accented_code_typed_by_hand_counts_as_taken(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/subjects', ['name' => 'História de Arte', 'code' => 'HÍST'])->assertRedirect('/subjects');
        $this->actingAs($user)->post('/subjects', ['name' => 'História'])->assertRedirect('/subjects');

        // A colação do MySQL não distingue acentos: «HIST» seria recusado pela base de dados.
        $this->assertSame(['HÍST', 'HIST2'], Subject::query()->orderBy('id')->pluck('code')->all());
    }

    #[Test]
    public function editing_without_changing_the_code_keeps_it(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post('/subjects', ['name' => 'Português', 'code' => 'PT7']);
        $subject = Subject::firstOrFail();

        $this->actingAs($user)->put("/subjects/{$subject->ulid}", ['name' => 'Português A', 'code' => 'PT7'])->assertRedirect('/subjects');

        $this->assertSame('PT7', $subject->refresh()->code);
        $this->assertSame('Português A', $subject->name);
    }

    #[Test]
    public function clearing_the_code_while_editing_generates_a_new_one_and_may_keep_its_own(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post('/subjects', ['name' => 'Português', 'code' => 'PT7']);
        $this->actingAs($user)->post('/subjects', ['name' => 'História']);
        $portuguese = Subject::query()->where('name', 'Português')->firstOrFail();
        $history = Subject::query()->where('name', 'História')->firstOrFail();

        $this->actingAs($user)->put("/subjects/{$portuguese->ulid}", ['name' => 'Português', 'code' => ''])->assertRedirect('/subjects');
        $this->assertSame('PORT', $portuguese->refresh()->code);

        // O próprio código não conta como ocupado: limpar e guardar de novo não cria «HIST2».
        $this->actingAs($user)->put("/subjects/{$history->ulid}", ['name' => 'História', 'code' => null])->assertRedirect('/subjects');
        $this->assertSame('HIST', $history->refresh()->code);
    }

    #[Test]
    public function a_typed_code_is_still_unique_and_never_overridden(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post('/subjects', ['name' => 'Português', 'code' => 'PT7']);

        $this->actingAs($user)->post('/subjects', ['name' => 'Outro', 'code' => 'PT7'])->assertSessionHasErrors('code');
        $this->actingAs($user)->post('/subjects', ['name' => 'Outro', 'code' => 'XPTO'])->assertRedirect('/subjects');

        $this->assertSame('XPTO', Subject::query()->where('name', 'Outro')->value('code'));
    }

    #[Test]
    public function a_member_who_does_not_own_the_organization_cannot_create_or_generate(): void
    {
        $owner = User::factory()->create();
        $organization = $owner->personalOrganization();
        $member = User::factory()->create();
        $organization->members()->attach($member, ['joined_at' => now()]);

        $this->actingAs($member)->withSession(['organization_id' => $organization->getKey()])
            ->post('/subjects', ['name' => 'Português'])->assertForbidden();

        $this->assertSame(0, Subject::withoutGlobalScope('organization')->count());

        // Lê o catálogo, mas sem a ação de adicionar nem a ligação para a turma.
        $this->actingAs($member)->withSession(['organization_id' => $organization->getKey()])->get('/subjects')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canManage', false)
                ->etc());
    }

    #[Test]
    public function the_index_says_whether_the_teacher_already_has_classes_and_ships_the_help_article(): void
    {
        $user = User::factory()->create();
        $organization = $user->personalOrganization();

        $this->actingAs($user)->get('/subjects')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('hasClasses', false)
            ->where('canCreateClass', true)
            ->has('helpArticles', 1)
            ->where('helpArticles.0.id', 'subjects.manage'));

        app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $user): void {
            $class = SchoolClass::factory()->recycle($organization)->create();
            $class->teachers()->attach($user, ['role' => 'owner']);
        });

        $this->actingAs($user)->get('/subjects')->assertInertia(fn (AssertableInertia $page) => $page->where('hasClasses', true));
    }
}
