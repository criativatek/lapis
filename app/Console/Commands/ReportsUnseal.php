<?php

namespace App\Console\Commands;

use App\Support\Reporting\ReportContentSealing;
use Illuminate\Console\Command;

/**
 * Devolve a claro o conteúdo dos relatórios (docs/domain-model.md §10.21, «Recuperação»):
 * o passo a dar ANTES de repor uma versão que não lê o conteúdo cifrado dos relatórios.
 * O código desta versão continua a ler as duas formas, por isso correr isto não muda nada
 * no ecrã — mas, enquanto esta versão estiver a correr, cada escrita volta a cifrar a
 * linha que escreve: corre-se com a aplicação em manutenção, imediatamente antes de trocar
 * o código.
 *
 * As SÍNTESES DE AVALIAÇÃO ficam cifradas (guardam-se assim desde que existem, e todas as
 * versões que as conhecem leem essa forma); `--include-syntheses` também as devolve a
 * claro. IDEMPOTENTE e por blocos; `--dry-run` só conta; NUNCA mostra conteúdo.
 */
class ReportsUnseal extends Command
{
    protected $signature = 'lapis:reports-unseal
        {--dry-run : Só contar, sem escrever}
        {--include-syntheses : Também as sínteses de avaliação}
        {--chunk=200 : Linhas por bloco}';

    protected $description = 'Return the report contents to plaintext before restoring a version that cannot read them (idempotent, chunked; prints counts only)';

    public function handle(ReportContentSealing $sealing): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $counts = $sealing->unseal($dryRun, max(1, (int) $this->option('chunk')), (bool) $this->option('include-syntheses'));

        $this->line('Relatórios — devolver o conteúdo a claro'.($dryRun ? ' (simulação: nada foi escrito)' : ''));
        self::report($this, $counts, $dryRun ? 'a devolver a claro' : 'devolvidas a claro', 'já em claro');

        if ($counts['reports']['unreadable'] + $counts['report_sections']['unreadable'] > 0) {
            $this->warn('Há valores cifrados que esta instalação não consegue abrir (outra APP_KEY): ficaram como estavam.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, array{rows: int, changed_rows: int, changed_values: int, already: int, unreadable: int, skipped_syntheses: int}>  $counts
     */
    public static function report(Command $command, array $counts, string $changedLabel, string $alreadyLabel): void
    {
        foreach ($counts as $table => $tally) {
            $command->line("  {$table}: linhas lidas: {$tally['rows']}; linhas {$changedLabel}: {$tally['changed_rows']} ({$tally['changed_values']} valores); valores {$alreadyLabel}: {$tally['already']}; ilegíveis: {$tally['unreadable']}"
                .($tally['skipped_syntheses'] > 0 ? "; de sínteses, deixadas cifradas: {$tally['skipped_syntheses']}" : ''));
        }
    }
}
