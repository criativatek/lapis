<?php

namespace Tests\Feature;

use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

/**
 * O `Inertia\ResponseFactory` é um singleton e `Inertia::share()` junta as props com
 * `array_merge`: uma chave partilhada CONDICIONAL (`classAccess`, que só existe numa página
 * de turma; `higherEducation`, só para quem tem a capacidade) que um pedido não volta a
 * escrever ficava a do pedido ANTERIOR — com a closure, o utilizador e a turma desse pedido.
 *
 * Em PHP-FPM cada pedido arranca uma aplicação nova e isto não acontece; acontece em
 * qualquer processo que sirva vários pedidos com o mesmo container (os testes com vários
 * pedidos, e um servidor persistente como o Octane). `HandleInertiaRequests::handle()`
 * limpa as props partilhadas antes de partilhar as do pedido.
 */
class InertiaSharedPropsIsolationTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function propsOf(User $user, string $url): array
    {
        $response = $this->actingAs($user)->get($url)->assertOk();

        return AssertableInertia::fromTestResponse($response)->toArray()['props'];
    }

    private function demoClass(User $teacher): SchoolClass
    {
        return app(CurrentOrganization::class)->runFor(
            $teacher->personalOrganization(),
            fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail(),
        );
    }

    #[Test]
    public function a_page_without_a_class_does_not_inherit_the_previous_requests_class_access(): void
    {
        $teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $class = $this->demoClass($teacher);

        $onClass = $this->propsOf($teacher, "/classes/{$class->ulid}");
        $this->assertSame($class->ulid, $onClass['classAccess']['ulid'] ?? null, 'A página da turma traz o acesso à turma.');

        $onDashboard = $this->propsOf($teacher, '/dashboard');
        $this->assertArrayNotHasKey('classAccess', $onDashboard, 'Uma página sem turma não herda o classAccess do pedido anterior.');
    }

    #[Test]
    public function another_user_in_the_same_process_never_receives_the_previous_users_class(): void
    {
        $teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $class = $this->demoClass($teacher);
        $this->propsOf($teacher, "/classes/{$class->ulid}");

        $stranger = User::factory()->create(['name' => 'Outra Pessoa Fictícia']);
        $props = $this->propsOf($stranger, '/dashboard');

        $this->assertArrayNotHasKey('classAccess', $props, 'O acesso à turma de outra pessoa não passa para este utilizador.');
        $this->assertStringNotContainsString($class->ulid, (string) json_encode($props));
    }

    #[Test]
    public function the_higher_education_key_does_not_survive_for_a_user_without_the_capability(): void
    {
        $this->higherUnit(1);
        $withCapability = $this->propsOf($this->heTeacher, "/superior/unidades/{$this->heClass->ulid}");
        $this->assertArrayHasKey('higherEducation', $withCapability);

        [$other] = $this->personalAccount('Professora Sem Superior');
        $props = $this->propsOf($other, '/dashboard');

        $this->assertArrayNotHasKey('higherEducation', $props, 'Sem a capacidade, a chave do superior não existe.');
        $this->assertArrayNotHasKey('classAccess', $props);
    }
}
