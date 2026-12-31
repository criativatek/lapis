<?php

namespace Tests\Feature\Accompaniment;

use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;
use Throwable;

/**
 * A MATRIZ DA SESSÃO DE SUPORTE: cada rota de escrita (POST/PUT/PATCH/DELETE) da Educação
 * Especial e Inclusão (`accompaniment.*`), das medidas da turma (`interventions.*`, seletivas
 * e adicionais incluídas), da caracterização pedagógica (`*characterisation*`), da partilha de
 * materiais entre contas (`material-sharing.*`, `instruments.account-shares.*`), do pedido de
 * acesso a uma área experimental, da sua retirada pelo professor e da sua decisão pela plataforma
 * (`experimental-areas.request`, `experimental-areas.request.withdraw`, a ativação pelo próprio
 * `experimental-areas.activate`,
 * `admin.experimental-access.*`), da biblioteca pessoal de descritores (`descriptors.*`) e as de ALSO_COVERED (exceções à aplicação de adaptações, comentários e notas
 * dos elementos) recusa com 403 quando a sessão tem `impersonator_id`. As leituras de READS_COVERED
 * (texto de outra conta lido a pedido, em GET) recusam da mesma maneira.
 *
 * Percorre as rotas REGISTADAS: uma rota nova nestes nomes sem a guarda faz este teste falhar.
 * Chama a ação do controlador diretamente — sem associação de modelos nem middleware — com a
 * autorização aberta (Gate::before), para que a única recusa possível seja a da sessão de
 * suporte, e exige a mensagem dessa recusa (não uma qualquer 403). O comportamento completo,
 * com pedido HTTP real e a prova de que nada fica gravado, está em
 * AccompanimentWritesDuringSupportSessionTest, CharacterisationWritesDuringSupportSessionTest e
 * ClassMeasureWritesDuringSupportSessionTest; para as rotas da partilha entre contas e das áreas
 * experimentais, em CrossAccountShareTest e ExperimentalAccessRequestTest (`a_support_session_*`).
 */
class SupportSessionWriteRouteMatrixTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Rotas de escrita que ficam de fora, e porquê. Só leituras que viajam em POST.
     *
     * @var array<string, string>
     */
    private const EXEMPT = [
        'accompaniment.students.search' => 'pesquisa de alunos para o formulário de novo acompanhamento: POST só para não pôr o nome na URL; não grava nada',
        'accompaniment.students.possible' => 'alunos parecidos com o nome escrito: mesma leitura em POST; não grava nada',
        'instruments.account-shares.preview' => 'pré-visualização do que a pessoa vai receber: POST só para não pôr a mensagem nem o email na URL; não grava nada (e também recusa numa sessão de suporte — CrossAccountShareTest)',
    ];

    /**
     * Prefixos de nomes de rota cobertos, além de `accompaniment.` e `interventions.`: a partilha
     * de materiais entre contas e a decisão dos pedidos de acesso experimental pela plataforma.
     *
     * @var list<string>
     */
    private const COVERED_PREFIXES = [
        'accompaniment.',
        'interventions.',
        'material-sharing.',
        'instruments.account-shares.',
        'admin.experimental-access.',
        // P8.2: a biblioteca pessoal de descritores (criar, alterar, arquivar, reativar, partilhar).
        'descriptors.',
    ];

    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * Leituras (GET) que a sessão de suporte também não faz, e porquê. Ficam fora da pesquisa por
     * método, por isso nomeiam-se aqui: uma rota que desapareça ou mude de nome faz falhar o teste.
     *
     * @var array<string, string>
     */
    private const READS_COVERED = [
        'instruments.create.account-shared-notes' => 'as notas de correção de uma partilha recebida de outra conta, lidas a pedido na página de criar: texto de outro professor, que o suporte não lê',
    ];

    /**
     * Rotas de escrita fora destes nomes que mexem no mesmo: como correu, num elemento de
     * avaliação, uma adaptação de uma medida (da turma ou ancorada no aluno); e o texto que o
     * professor escreve nos elementos e sobre os alunos (comentário por aluno, observações dos
     * resultados, notas das questões, comentário da grelha do superior); e inscrever numa turma um
     * aluno que já existe (a partir da ficha do aluno acompanhado); e criar alunos numa turma.
     *
     * @var list<string>
     */
    private const ALSO_COVERED = [
        'instruments.students.adaptation-exception',
        'instruments.students.comment',
        'instruments.results.note',
        'instruments.items.notes',
        'higher-education.grids.comment.update',
        'classes.existing-students.store',
        // Criar alunos numa turma (à mão ou pela importação da relação de turma): a deteção de
        // parecidos não vê, em suporte, os que só existem pela Educação Especial e Inclusão.
        'classes.students.store',
        'classes.roster-imports.confirm',
        'experimental-areas.request',
        'experimental-areas.request.withdraw',
        'experimental-areas.activate',
    ];

    /**
     * @return list<RouteDefinition>
     */
    private function coveredRoutes(): array
    {
        $routes = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();
            $covered = array_filter(self::COVERED_PREFIXES, fn (string $prefix): bool => str_starts_with($name, $prefix)) !== []
                || in_array($name, self::ALSO_COVERED, true)
                || str_contains($name, 'characterisation');

            if ($covered && array_intersect($route->methods(), self::WRITE_METHODS) !== []) {
                $routes[] = $route;
            }
        }

        return $routes;
    }

    #[Test]
    public function every_covered_write_route_refuses_during_a_support_session(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        Gate::before(fn (): bool => true);

        $refusal = __('Não é possível realizar esta ação durante uma sessão de suporte.');
        $routes = $this->coveredRoutes();
        $checked = [];
        $failures = [];

        foreach ($routes as $route) {
            $name = (string) $route->getName();

            if (array_key_exists($name, self::EXEMPT)) {
                continue;
            }

            $outcome = app(CurrentOrganization::class)->runFor(
                $user->personalOrganization(),
                fn (): string => $this->invokeDuringSupportSession($route, $user, $refusal),
            );

            if ($outcome !== 'refused') {
                $failures[] = "{$name} ({$route->getActionName()}): {$outcome}";
            }

            $checked[] = $name;
        }

        $this->assertSame([], $failures, "Rotas de escrita aceites numa sessão de suporte:\n".implode("\n", $failures));

        // A matriz não pode passar por não ter percorrido nada.
        $this->assertContains('classes.characterisation.update', $checked);
        $this->assertContains('classes.characterisation.student.update', $checked);
        $this->assertContains('classes.characterisation.measures.store', $checked);
        $this->assertContains('classes.characterisation-imports.preview', $checked);
        $this->assertContains('classes.characterisation-imports.store', $checked);
        $this->assertContains('accompaniment.syntheses.store', $checked);
        foreach (self::ALSO_COVERED as $alsoCovered) {
            $this->assertContains($alsoCovered, $checked);
        }
        foreach (['store', 'bulk-status', 'update', 'status.update', 'reviews.store', 'destroy', 'batch.destroy'] as $intervention) {
            $this->assertContains("interventions.{$intervention}", $checked);
        }
        foreach (['respond', 'dismiss', 'report', 'revoke'] as $materialSharing) {
            $this->assertContains("material-sharing.{$materialSharing}", $checked);
        }
        foreach (['store', 'revoke'] as $accountShare) {
            $this->assertContains("instruments.account-shares.{$accountShare}", $checked);
        }
        foreach (['store', 'update', 'archive', 'restore', 'share'] as $descriptor) {
            $this->assertContains("descriptors.{$descriptor}", $checked);
        }
        foreach (['approve', 'approve-pending', 'decline', 'cancel'] as $decision) {
            $this->assertContains("admin.experimental-access.{$decision}", $checked);
        }
        $this->assertGreaterThan(40, count($checked));
    }

    #[Test]
    public function every_covered_read_route_refuses_during_a_support_session(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        Gate::before(fn (): bool => true);

        $refusal = __('Não é possível realizar esta ação durante uma sessão de suporte.');
        $failures = [];

        foreach (array_keys(self::READS_COVERED) as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "A leitura {$name} já não existe: atualize READS_COVERED.");
            $this->assertContains('GET', $route->methods(), $name);

            $outcome = app(CurrentOrganization::class)->runFor(
                $user->personalOrganization(),
                fn (): string => $this->invokeDuringSupportSession($route, $user, $refusal),
            );

            if ($outcome !== 'refused') {
                $failures[] = "{$name} ({$route->getActionName()}): {$outcome}";
            }
        }

        $this->assertSame([], $failures, "Leituras feitas numa sessão de suporte:\n".implode("\n", $failures));
    }

    #[Test]
    public function every_exemption_still_names_a_registered_write_route(): void
    {
        $names = array_map(fn (RouteDefinition $route): string => (string) $route->getName(), $this->coveredRoutes());

        foreach (array_keys(self::EXEMPT) as $exempt) {
            $this->assertContains($exempt, $names, "A exceção {$exempt} já não corresponde a nenhuma rota de escrita: remova-a.");
        }
    }

    private function invokeDuringSupportSession(RouteDefinition $route, User $user, string $refusal): string
    {
        $action = $route->getActionName();

        if (! str_contains($action, '@')) {
            return 'ação sem controlador@método';
        }

        [$controllerClass, $method] = explode('@', $action, 2);

        $httpMethod = array_values(array_intersect($route->methods(), self::WRITE_METHODS))[0] ?? 'GET';
        $request = Request::create('/'.ltrim($route->uri(), '/'), $httpMethod);
        $session = app('session')->driver('array');
        $session->put('impersonator_id', $user->getKey() + 1000);
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $user);
        $request->setRouteResolver(fn () => $route);

        $controller = app($controllerClass);
        $reflection = new ReflectionMethod($controller, $method);
        $arguments = [];

        foreach ($reflection->getParameters() as $parameter) {
            $type = $parameter->getType();
            $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;
            $builtin = $type instanceof ReflectionNamedType && $type->isBuiltin();

            $arguments[] = match (true) {
                $typeName === null => null,
                is_a($typeName, FormRequest::class, true) => $typeName::createFrom($request),
                is_a($typeName, Request::class, true) => $request,
                is_a($typeName, Model::class, true) => new $typeName,
                is_a($typeName, BackedEnum::class, true) => $typeName::cases()[0],
                $typeName === 'string' => 'x',
                $typeName === 'int' => 0,
                $builtin => null,
                default => app($typeName),
            };
        }

        try {
            $controller->{$method}(...$arguments);
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() === 403 && $exception->getMessage() === $refusal) {
                return 'refused';
            }

            return "HTTP {$exception->getStatusCode()} «{$exception->getMessage()}» em vez da recusa da sessão de suporte";
        } catch (Throwable $exception) {
            return $exception::class.' «'.$exception->getMessage().'» antes da recusa da sessão de suporte';
        }

        return 'aceite (sem exceção)';
    }
}
