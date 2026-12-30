<?php

namespace Tests\Feature\Accompaniment;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\TestCase;

/**
 * NUMA SESSÃO DE SUPORTE TÉCNICO NÃO SE ESCREVE NA ÁREA «EDUCAÇÃO ESPECIAL E INCLUSÃO», NA CARACTERIZAÇÃO PEDAGÓGICA
 * NEM NAS MEDIDAS DA TURMA.
 *
 * A Política de Privacidade (secção «Educação Especial e Inclusão», com a data
 * `lapis.legal.special_education_effective_from`) e o Acordo afirmam que o acesso técnico é só de leitura nesta área.
 * Esta afirmação tem de ser verdadeira para TODAS as rotas de escrita, incluindo as que se acrescentem depois. O teste
 * lê as rotas registadas e falha quando uma rota de escrita de `accompaniment.*`, da caracterização pedagógica (e da
 * sua importação) ou das medidas da turma (`module:interventions`) não recusa a sessão de suporte — por
 * `RefusesDuringImpersonation`, por um `abort_if` sobre `impersonator_id` no próprio método, ou no `authorize()` do
 * Form Request que o método recebe.
 *
 * É uma verificação estática, como `AiArchitectureTest`: procura a guarda no corpo do método que a rota chama (no
 * controlador onde está declarado, herança incluída). O comportamento está provado, rota a rota, nos testes de cada
 * área (por exemplo `AccompanimentWritesDuringSupportSessionTest`).
 */
class SupportSessionWriteGuardArchitectureTest extends TestCase
{
    /** Rotas POST que só leem: pesquisas, sem escrita. */
    private const NOT_WRITES = [
        'accompaniment.students.search' => 'pesquisa de alunos por nome (POST para não pôr o nome no endereço)',
        'accompaniment.students.possible' => 'alunos parecidos, só leitura',
    ];

    /**
     * ROTAS À ESPERA DA GUARDA, que entra numa PR própria (`fix/caracterizacao-sessao-suporte`). Enquanto esta lista
     * não estiver vazia, a afirmação da Política sobre o acesso técnico só é verdadeira para as rotas de
     * `accompaniment.*`, e a data `LAPIS_LEGAL_SPECIAL_EDUCATION_DATE` NÃO PODE ser definida (docs/legal.md, secção
     * «Educação Especial e Inclusão»). Quando essa PR entrar, o teste `the_routes_awaiting_the_guard_are_still_unguarded`
     * falha e obriga a esvaziar esta lista.
     */
    private const AWAITING_GUARD = [
        'classes.characterisation.update',
        'classes.characterisation.student.update',
        'classes.characterisation.measures.store',
        'classes.characterisation-imports.store',
        'classes.characterisation-imports.preview',
        'interventions.store',
        'interventions.update',
        'interventions.status.update',
        'interventions.bulk-status',
        'interventions.destroy',
        'interventions.batch.destroy',
        'interventions.reviews.store',
    ];

    /** @return array<string, Route> as rotas de escrita abrangidas, pelo nome */
    private function writeRoutes(): array
    {
        $routes = [];

        foreach (Router::getRoutes()->getRoutes() as $route) {
            if (array_diff($route->methods(), ['GET', 'HEAD']) === []) {
                continue;
            }

            $name = (string) $route->getName();
            $controller = $route->getControllerClass() ?? '';
            $covered = str_starts_with($name, 'accompaniment.')
                || str_starts_with($name, 'classes.characterisation')
                || in_array('module:interventions', $route->gatherMiddleware(), true)
                || str_contains($controller, 'Characterisation')
                || str_ends_with($controller, '\\InterventionController');

            if ($covered) {
                $this->assertNotSame('', $name, 'Rota de escrita sem nome: '.$route->uri());
                $routes[$name] = $route;
            }
        }

        ksort($routes);

        return $routes;
    }

    private function refusesTheSupportSession(Route $route): bool
    {
        $method = new ReflectionMethod((string) $route->getControllerClass(), $route->getActionMethod());

        if ($this->bodyGuards($method)) {
            return true;
        }

        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin() && is_subclass_of($type->getName(), FormRequest::class)
                && method_exists($type->getName(), 'authorize')
                && $this->bodyGuards(new ReflectionMethod($type->getName(), 'authorize'))) {
                return true;
            }
        }

        return false;
    }

    private function bodyGuards(ReflectionMethod $method): bool
    {
        $file = $method->getFileName();

        if ($file === false) {
            return false;
        }

        $lines = array_slice(file($file) ?: [], $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);
        $body = implode('', $lines);

        return str_contains($body, 'refuseDuringImpersonation(') || str_contains($body, "'impersonator_id'");
    }

    #[Test]
    public function the_scan_finds_the_known_write_routes(): void
    {
        $names = array_keys($this->writeRoutes());

        foreach (['accompaniment.store', 'accompaniment.diary.sessions.store', 'accompaniment.supports.store', 'accompaniment.goals.store', 'accompaniment.students.notebook.store', 'accompaniment.syntheses.finalize', 'classes.characterisation.student.update', 'interventions.store'] as $expected) {
            $this->assertContains($expected, $names);
        }
    }

    #[Test]
    public function every_write_route_refuses_the_support_session(): void
    {
        $missing = [];

        foreach ($this->writeRoutes() as $name => $route) {
            if (array_key_exists($name, self::NOT_WRITES) || in_array($name, self::AWAITING_GUARD, true)) {
                continue;
            }

            if (! $this->refusesTheSupportSession($route)) {
                $missing[] = $name.' → '.$route->getControllerClass().'@'.$route->getActionMethod();
            }
        }

        $this->assertSame([], $missing, 'Rotas de escrita que não recusam a sessão de suporte técnico.');
    }

    /** A lista de espera é honesta: uma rota que já recusa sai da lista, e uma que deixou de existir também. */
    #[Test]
    public function the_routes_awaiting_the_guard_are_still_unguarded(): void
    {
        $routes = $this->writeRoutes();

        foreach (self::AWAITING_GUARD as $name) {
            $this->assertArrayHasKey($name, $routes, "«{$name}» já não existe: retire-a de AWAITING_GUARD.");
            $this->assertFalse($this->refusesTheSupportSession($routes[$name]), "«{$name}» já recusa a sessão de suporte: retire-a de AWAITING_GUARD (e, com a lista vazia, a data da Educação Especial pode ser definida).");
        }

        foreach (array_keys(self::NOT_WRITES) as $name) {
            $this->assertArrayHasKey($name, $routes, "«{$name}» já não existe: retire-a de NOT_WRITES.");
        }
    }
}
