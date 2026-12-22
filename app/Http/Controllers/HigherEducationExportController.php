<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\SchoolClass;
use App\Services\Audit\AuditLog;
use App\Services\HigherEducation\Export\HigherEducationXlsxWriter;
use App\Services\HigherEducation\HigherEducationUnitView;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * A pauta do Ensino Superior em Excel: uma folha por unidade curricular, com as MESMAS regras e
 * resultados da página da unidade (`HigherEducationUnitView`). Só quem pode ver a unidade a exporta.
 * Deixa rasto de auditoria (só contagens, nunca nomes de estudantes).
 */
class HigherEducationExportController extends Controller
{
    public function __construct(
        private readonly HigherEducationUnitView $view,
        private readonly HigherEducationXlsxWriter $xlsx,
        private readonly AuditLog $audit,
    ) {}

    /** A pauta de uma unidade — uma folha. */
    public function unit(SchoolClass $class): Response
    {
        abort_unless($class->academicYear()->where('education_level', EducationLevel::Higher)->exists(), 404);
        Gate::authorize('view', $class);

        return $this->respond([$class], 'unit');
    }

    /** As pautas de todas as unidades do ano (as que o utilizador pode ver) — uma folha por unidade. */
    public function year(AcademicYear $year): Response
    {
        abort_unless($year->education_level === EducationLevel::Higher, 404);

        $classes = array_values(SchoolClass::query()->where('academic_year_id', $year->id)->orderBy('label')->get()
            ->filter(fn (SchoolClass $class): bool => Gate::allows('view', $class))
            ->all());

        return $this->respond($classes, 'year');
    }

    /**
     * @param  list<SchoolClass>  $classes
     */
    private function respond(array $classes, string $scope): Response
    {
        $now = CarbonImmutable::now(config('app.timezone'));
        $units = array_map(fn (SchoolClass $class): array => $this->view->propsFor($class), $classes);

        $this->audit->record(
            'report.exported',
            $classes[0] ?? null,
            summary: 'Pauta do Ensino Superior exportada em XLSX.',
            properties: ['format' => 'xlsx', 'source' => 'higher_education_sheet', 'scope' => $scope, 'unit_count' => count($classes)],
        );

        return response($this->xlsx->write($units, $now), 200, [
            'Content-Type' => $this->xlsx->contentType(),
            // Nome fixo mais a data: nada do que o docente escreveu entra no cabeçalho.
            'Content-Disposition' => 'attachment; filename="ensino-superior-pauta-'.$now->format('Ymd').'.xlsx"',
        ]);
    }
}
