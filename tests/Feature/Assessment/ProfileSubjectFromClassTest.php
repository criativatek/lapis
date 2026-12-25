<?php

namespace Tests\Feature\Assessment;

use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * «Novo perfil de avaliação» aberto a partir de uma turma (DT-17, O1): o
 * formulário recebe a disciplina dessa turma, para a pré-preencher. É só uma
 * sugestão visível e editável; um contexto que não seja de uma turma do próprio
 * professor é ignorado. Tudo fictício.
 */
class ProfileSubjectFromClassTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private SchoolClass $class;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        $this->class = $this->demoClass($this->teacher);
    }

    private function demoClass(User $teacher): SchoolClass
    {
        return app(CurrentOrganization::class)->runFor(
            $teacher->personalOrganization(),
            fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail(),
        );
    }

    private function createPage(string $query = ''): mixed
    {
        return $this->actingAs($this->teacher)
            ->withSession(['organization_id' => $this->teacher->personalOrganization()->id])
            ->get('/assessment-profiles/create'.$query)
            ->assertOk();
    }

    #[Test]
    public function the_form_receives_the_subject_of_the_class_it_was_opened_from(): void
    {
        $this->createPage("?class={$this->class->ulid}")->assertInertia(fn (Assert $page) => $page
            ->where('classContext', ['class_label' => '7.º A', 'subject_id' => $this->class->subject_id]));
    }

    #[Test]
    public function without_a_class_there_is_no_context(): void
    {
        $this->createPage()->assertInertia(fn (Assert $page) => $page->where('classContext', null));
    }

    #[Test]
    public function an_unknown_or_malformed_class_is_ignored(): void
    {
        foreach (['?class=nao-existe', '?class=', '?class[]=x', "?class={$this->class->id}"] as $query) {
            $this->createPage($query)->assertInertia(fn (Assert $page) => $page->where('classContext', null));
        }
    }

    #[Test]
    public function another_organizations_class_is_ignored(): void
    {
        $stranger = User::factory()->create(['email' => 'rui.costa@lapis.test']);
        $foreign = app(CurrentOrganization::class)->runFor(
            $stranger->personalOrganization(),
            fn (): SchoolClass => SchoolClass::factory()->recycle($stranger->personalOrganization())->create(),
        );

        $this->createPage("?class={$foreign->ulid}")->assertInertia(fn (Assert $page) => $page->where('classContext', null));
    }

    #[Test]
    public function a_class_the_teacher_does_not_teach_is_ignored(): void
    {
        $this->class->teachers()->detach($this->teacher);

        $this->createPage("?class={$this->class->ulid}")->assertInertia(fn (Assert $page) => $page->where('classContext', null));
    }
}
