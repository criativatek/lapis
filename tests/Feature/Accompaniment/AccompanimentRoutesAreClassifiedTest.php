<?php

namespace Tests\Feature\Accompaniment;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O GUARDA: nenhuma rota que leve um `{student}` ou um `{accompaniment}` entra
 * sem ser classificada (E13, incremento C; docs/domain-model.md §12.4).
 *
 * Compara as rotas REGISTADAS com o inventário abaixo — o que cada uma exige — e
 * com `AccompanimentRouteMatrixTest`, que percorre as que levam alunos ou
 * acompanhamentos contra os atores todos. Uma rota nova com um destes parâmetros e
 * sem lugar aqui faz este teste falhar: quem a acrescenta tem de dizer, ali, quem a
 * pode abrir. Não há maneira silenciosa de saltar a regra — e esconder um botão
 * nunca é autorização.
 */
class AccompanimentRoutesAreClassifiedTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Nome da rota → quem a pode abrir (e a política que o diz).
     *
     * @var array<string, string>
     */
    public const INVENTORY = [
        'accompaniment.students.show' => 'quem tem um acompanhamento vigente do aluno — StudentPolicy::viewAccompanied (404 a todos os outros)',
        'accompaniment.students.identification.edit' => 'o próprio numa conta pessoal, com acompanhamento vigente de um aluno sem turmas — StudentPolicy::editIdentification (404 aos outros)',
        'accompaniment.students.identification.update' => 'idem — StudentPolicy::editIdentification',
        'accompaniment.edit' => 'quem acompanha, enquanto vigente — AccompanimentPolicy::updateContent (404 aos outros)',
        'accompaniment.update' => 'quem acompanha, enquanto vigente — AccompanimentPolicy::updateContent (404 aos outros)',
        'accompaniment.terms.edit' => 'o titular numa conta pessoal; quem atribui numa instituição — AccompanimentPolicy::updateTerms (404 aos outros)',
        'accompaniment.terms.update' => 'idem — AccompanimentPolicy::updateTerms',
        'accompaniment.end' => 'o próprio numa conta pessoal; o responsável numa instituição — AccompanimentPolicy::end (404 aos outros)',
        // A correção de uma presença é da aula: passa pela turma (ClassWriteAccessMatrixTest).
        'lessons.attendance.correct' => 'quem escreve na turma da aula — LessonPolicy / SchoolClassPolicy::update; o acompanhamento não a abre',
        // A fotografia continua a ser da turma: o acompanhamento não a abre.
        'students.photo' => 'quem leciona uma turma ativa do aluno — StudentPolicy::viewPhoto',
    ];

    #[Test]
    public function every_route_that_carries_a_student_or_an_accompaniment_is_classified(): void
    {
        $unclassified = [];

        foreach (Route::getRoutes() as $route) {
            if (preg_match('/\{(student|accompaniment)\??\}/', $route->uri()) !== 1) {
                continue;
            }

            if (! array_key_exists((string) $route->getName(), self::INVENTORY)) {
                $unclassified[] = implode('|', $route->methods()).' '.$route->uri().' ('.($route->getName() ?? 'sem nome').')';
            }
        }

        $this->assertSame([], $unclassified, "Rotas com {student} ou {accompaniment} sem classificação.\nAcrescente-as a AccompanimentRoutesAreClassifiedTest::INVENTORY e à matriz.");
    }

    #[Test]
    public function the_inventory_does_not_name_routes_that_no_longer_exist(): void
    {
        $names = collect(Route::getRoutes())->map(fn ($route) => $route->getName())->filter()->all();

        $this->assertSame([], array_values(array_diff(array_keys(self::INVENTORY), $names)));
    }

    #[Test]
    public function every_accompaniment_route_sits_behind_the_module_gate(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'accompaniment.')) {
                continue;
            }

            $this->assertContains('module:accompaniment', $route->gatherMiddleware(), "{$route->getName()} fora do módulo.");
        }
    }
}
