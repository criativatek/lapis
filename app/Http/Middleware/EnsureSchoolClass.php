<?php

namespace App\Http\Middleware;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Report;
use App\Models\SchoolClass;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A guarda única das rotas por turma da ESCOLA: uma turma cujo ano letivo é do ensino
 * superior (uma unidade curricular) não existe para o básico/secundário — a rota responde
 * 404, como se a turma não existisse, em vez de abrir a Pauta, o Quadro Síntese, o Inovar
 * ou qualquer outro ecrã da escola sobre dados do superior (que têm a sua área, `/superior`).
 *
 * Vale também para os modelos que PERTENCEM a uma turma (elemento de avaliação, aula, registo,
 * medida, inscrição, grupo, horário, importação…): se a turma do modelo ligado à rota (`class_id`
 * ou, na falta dela, a da `enrollment_id`) é de um ano do superior, 404. Alcançáveis só com dados
 * importados ou forjados, mas a escola nunca os abre.
 *
 * Lê o que o `SubstituteBindings` já resolveu, por isso corre depois dele (ver `bootstrap/app.php`);
 * numa rota sem esses parâmetros não faz nada. Aplica-se a GRUPOS de rotas
 * (`->middleware('school-class')`), para que uma rota nova dentro do grupo fique protegida sem
 * ninguém se lembrar.
 */
class EnsureSchoolClass
{
    public function handle(Request $request, Closure $next): Response
    {
        foreach ($request->route()?->parameters() ?? [] as $parameter) {
            if ($parameter instanceof SchoolClass) {
                abort_if($parameter->academicYear?->isHigherEducation(), 404);
            } elseif ($parameter instanceof Model && ! $parameter instanceof Report) {
                // O relatório fica de fora de propósito: a ReportPolicy já o recusa (403) e o autor ainda o pode apagar (DELETE).
                abort_if($this->belongsToHigherEducationClass($parameter), 404);
            }
        }

        return $next($request);
    }

    private function belongsToHigherEducationClass(Model $model): bool
    {
        // A turma própria e a da inscrição contam as duas: um par incoerente (turma da escola com a inscrição
        // de uma UC, só possível com dados forjados ou importados) também é recusado.
        $classIds = array_filter([$model->getAttribute('class_id')], fn (mixed $id): bool => $id !== null);

        if ($model->getAttribute('enrollment_id') !== null) {
            $classIds[] = Enrollment::query()->whereKey($model->getAttribute('enrollment_id'))->value('class_id');
        }

        $classIds = array_values(array_filter($classIds, fn (mixed $id): bool => $id !== null));

        return $classIds !== [] && SchoolClass::query()
            ->whereKey($classIds)
            ->whereNotIn('academic_year_id', AcademicYear::query()->forSchool()->select('academic_years.id'))
            ->exists();
    }
}
