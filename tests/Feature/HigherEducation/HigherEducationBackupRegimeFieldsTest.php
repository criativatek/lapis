<?php

namespace Tests\Feature\HigherEducation;

use App\Models\HigherEducationRegime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\Feature\HigherEducation\Concerns\RestoresHigherEducationBackups;
use Tests\TestCase;

/**
 * O restauro grava SEMPRE os limiares do regime explicitamente: a coluna `improvement_max` tem default 1,50 e uma
 * cópia com 0 (sem acréscimo de melhoria), ou sem o campo, nunca pode ficar com 1,50 por omissão. Decisão: um regime
 * sem o campo (ficheiro ≤55 adulterado ou incompleto) é RECUSADO, com a razão; o valor nunca se inventa. Dados fictícios.
 */
class HigherEducationBackupRegimeFieldsTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;
    use RestoresHigherEducationBackups;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function unitWithoutImprovement(): void
    {
        $this->higherUnit(1);
        $this->saveRegime([
            'improvement_max' => '0.00',
            'components' => array_map(fn (object $component): array => [
                'ulid' => $component->ulid, 'label' => $component->label, 'weight' => '50.00', 'minimum_value' => '8.00',
                'minimum_base' => '20.00', 'max_score' => '20.00', 'allows_portfolio' => (bool) $component->allows_portfolio,
            ], $this->heComponents),
        ])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(0.0, (float) DB::table('higher_education_regimes')->value('improvement_max'), 0.001);
    }

    #[Test]
    public function a_regime_without_improvement_comes_back_with_zero_never_with_the_column_default(): void
    {
        $this->unitWithoutImprovement();
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);
        $this->assertSame('0.00', $this->backupJson($file)['higher_education_regimes'][0]['improvement_max']);

        foreach ([56, 55] as $version) {
            [$actor, $destination] = $this->cleanDestination("Docente Fictício {$version}");
            $import = $this->uploadBackup($file, $actor, $destination, fn (array $json): array => $version === 56 ? $json : $this->downgradeBackup($json, 55));
            $this->confirmImport($import, $actor, $destination);

            $regime = $this->inTenant($destination, fn (): HigherEducationRegime => HigherEducationRegime::query()->sole());
            $this->assertSame('0.00', (string) $regime->improvement_max, "Esquema {$version}: o zero não pode virar 1,50.");
        }
    }

    #[Test]
    public function a_regime_without_the_field_is_refused_with_a_reason_and_never_gets_the_default(): void
    {
        $this->unitWithoutImprovement();
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);

        foreach (['improvement_max', 'global_minimum', 'exam_minimum', 'exam_max_score'] as $field) {
            [$actor, $destination] = $this->cleanDestination("Docente Fictício {$field}");
            $import = $this->uploadBackup($file, $actor, $destination, function (array $json) use ($field): array {
                $json = $this->downgradeBackup($json, 55);
                unset($json['higher_education_regimes'][0][$field]);

                return $json;
            });

            $issues = collect($import->canonical_snapshot['validation_issues'] ?? [])->where('domain', 'higher_education_regimes');
            $this->assertCount(1, $issues, "Recusa em falta: regime sem {$field}.");
            $this->assertNotEmpty($issues->first()['reason']);

            $this->confirmImport($import, $actor, $destination);
            $this->assertSame(0, DB::table('higher_education_regimes')->where('organization_id', $destination->id)->count(), 'Nenhum regime com valores por omissão.');
            // E o que pende do regime recusado também não fica (nada de notas sem regime).
            $this->assertSame(0, DB::table('higher_education_components')->where('organization_id', $destination->id)->count());
        }
    }
}
