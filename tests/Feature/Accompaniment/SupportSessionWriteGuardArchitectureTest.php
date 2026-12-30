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
 * sua importação), das medidas da turma (`module:interventions`) ou de `ALSO_IN_AREA` não recusa a sessão de suporte — por
 * `RefusesDuringImpersonation`, por um `abort_if` sobre `impersonator_id` no próprio método, ou no `authorize()` do
 * Form Request que o método recebe.
 *
 * É uma verificação estática, como `AiArchitectureTest`: procura a guarda no corpo do método que a rota chama (no
 * controlador onde está declarado, herança incluída). O comportamento está provado, rota a rota, nos testes de cada
 * área (por exemplo `AccompanimentWritesDuringSupportSessionTest`, `CharacterisationWritesDuringSupportSessionTest`,
 * `ClassMeasureWritesDuringSupportSessionTest` e a matriz `SupportSessionWriteRouteMatrixTest`).
 *
 * SEM EXCEÇÕES À ESPERA DA GUARDA. As doze rotas da caracterização pedagógica, da sua importação e das medidas da
 * turma que ainda não recusavam a sessão de suporte (antiga lista `AWAITING_GUARD`) passaram a recusá-la com a
 * correção `fix/caracterizacao-sessao-suporte` (PR #542): essa dependência da data
 * `LAPIS_LEGAL_SPECIAL_EDUCATION_DATE` está cumprida no código. A lista foi esvaziada e retirada, e com ela a
 * exceção no teste principal — uma rota de escrita nova da área sem a guarda faz falhar o teste, sem lista onde a
 * pôr à espera. Para que essas rotas não saiam do alcance da verificação sem se dar por isso (um nome ou um
 * middleware mudado), `the_scan_finds_the_known_write_routes` exige que a pesquisa continue a encontrá-las.
 */
class SupportSessionWriteGuardArchitectureTest extends TestCase
{
    /** Rotas POST que só leem: pesquisas, sem escrita. */
    private const NOT_WRITES = [
        'accompaniment.students.search' => 'pesquisa de alunos por nome (POST para não pôr o nome no endereço)',
        'accompaniment.students.possible' => 'alunos parecidos, só leitura',
    ];

    /**
     * Rotas de escrita fora destes nomes a que a área chega pelos seus próprios ecrãs: inscrever numa turma um aluno
     * que já existe, a partir da ficha do aluno acompanhado («Adicionar a uma turma»). Está também em `ALSO_COVERED`
     * da matriz `SupportSessionWriteRouteMatrixTest` (PR #542).
     */
    private const ALSO_IN_AREA = [
        'classes.existing-students.store',
    ];

    /**
     * Rotas de escrita que a pesquisa TEM de encontrar: as principais de `accompaniment.*`, as doze da
     * caracterização pedagógica, da sua importação e das medidas da turma que estiveram à espera da guarda até à
     * correção `fix/caracterizacao-sessao-suporte` (PR #542), e as de `ALSO_IN_AREA`, guardadas na mesma correção.
     */
    private const KNOWN_WRITE_ROUTES = [
        'accompaniment.store',
        'accompaniment.diary.sessions.store',
        'accompaniment.supports.store',
        'accompaniment.goals.store',
        'accompaniment.students.notebook.store',
        'accompaniment.syntheses.finalize',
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
        'classes.existing-students.store',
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
                || in_array($name, self::ALSO_IN_AREA, true)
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

        foreach (self::KNOWN_WRITE_ROUTES as $expected) {
            $this->assertContains($expected, $names, "A pesquisa deixou de encontrar «{$expected}»: a rota mudou de nome ou saiu do alcance da verificação.");
        }
    }

    #[Test]
    public function every_write_route_refuses_the_support_session(): void
    {
        $missing = [];

        foreach ($this->writeRoutes() as $name => $route) {
            if (array_key_exists($name, self::NOT_WRITES)) {
                continue;
            }

            if (! $this->refusesTheSupportSession($route)) {
                $missing[] = $name.' → '.$route->getControllerClass().'@'.$route->getActionMethod();
            }
        }

        $this->assertSame([], $missing, 'Rotas de escrita que não recusam a sessão de suporte técnico.');
    }

    /**
     * A lista das rotas que só leem é honesta: uma rota que deixou de existir sai da lista. (O antigo
     * `the_routes_awaiting_the_guard_are_still_unguarded` verificava também a lista de espera; sem ela, fica esta
     * parte.)
     */
    #[Test]
    public function the_read_only_exceptions_still_exist(): void
    {
        $routes = $this->writeRoutes();

        foreach (array_keys(self::NOT_WRITES) as $name) {
            $this->assertArrayHasKey($name, $routes, "«{$name}» já não existe: retire-a de NOT_WRITES.");
        }
    }
}
