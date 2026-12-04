<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\Assessment\Moments\ConvertLegacyAssessmentRecords;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Integra no histórico consolidado as Pautas guardadas e as avaliações intercalares
 * anteriores à consolidação histórica (E08, 0.214.0; docs/deployment.md).
 *
 * Idempotente e opcional: sem ele os registos antigos continuam visíveis como antes.
 * `--dry-run` conta o que converteria e não escreve nada. A saída só tem contagens —
 * nunca nomes nem dados de alunos.
 */
class ConvertLegacyAssessmentRecordsCommand extends Command
{
    protected $signature = 'lapis:assessment-moments:convert-legacy
                            {--dry-run : Count what would be converted and write nothing.}
                            {--organization= : Only this organization (id or ulid).}
                            {--class= : Only this class (ulid).}';

    protected $description = 'Integrate the Pautas and interim assessments kept before the consolidation into the consolidated history (idempotent; --dry-run writes nothing)';

    public function handle(ConvertLegacyAssessmentRecords $conversion): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $only = $this->option('organization');
        $only = $only === null || $only === '' ? null : (string) $only;
        $class = $this->option('class');
        $class = is_string($class) && $class !== '' ? $class : null;

        $organizations = Organization::query()
            ->when($only !== null, fn ($query) => ctype_digit($only)
                ? $query->whereKey((int) $only)
                : $query->where('ulid', $only))
            ->orderBy('id')
            ->get();

        if ($organizations->isEmpty()) {
            $this->error('Nenhuma organização corresponde ao filtro.');

            return self::FAILURE;
        }

        $this->line('Histórico anterior à consolidação'.($dryRun ? ' — simulação (nada é escrito)' : ''));

        $grand = ['converted' => 0, 'already_converted' => 0, 'without_integrity' => 0, 'ignored' => 0];

        foreach ($organizations as $organization) {
            $counts = $conversion->convertOrganization($organization, $class, $dryRun);

            $byKind = collect($counts['converted'])->map(fn (int $number, string $kind): string => "{$kind}: {$number}")->implode(', ');

            $this->line(sprintf(
                '  organização #%d: %s %d (%s); já convertidos: %d; sem integridade: %d; ignorados: %d',
                $organization->id,
                $dryRun ? 'a converter' : 'convertidos',
                $counts['converted_total'],
                $byKind,
                $counts['already_converted'],
                $counts['without_integrity'],
                $counts['ignored'],
            ));

            $grand['converted'] += $counts['converted_total'];
            $grand['already_converted'] += $counts['already_converted'];
            $grand['without_integrity'] += $counts['without_integrity'];
            $grand['ignored'] += $counts['ignored'];
        }

        $this->line(sprintf(
            'Total: %s %d; já convertidos: %d; sem integridade (ficam como estão): %d; ignorados: %d.',
            $dryRun ? 'a converter' : 'convertidos',
            $grand['converted'],
            $grand['already_converted'],
            $grand['without_integrity'],
            $grand['ignored'],
        ));

        if ($class !== null && ! Str::isUlid($class)) {
            $this->warn('O valor de --class não é um ulid de turma válido.');
        }

        return self::SUCCESS;
    }
}
