<?php

namespace App\Console\Commands;

use App\Support\Reporting\ReportContentSealing;
use Illuminate\Console\Command;

/**
 * Cifra o conteúdo dos relatórios que ainda está em claro (docs/domain-model.md §10.21):
 * `reports.document` e `.teacher_input`, `report_sections.body`, `.generated_body` e
 * `.data`, em todas as organizações. As linhas novas já se escrevem cifradas; isto trata
 * das antigas, sem esperar que voltem a ser gravadas.
 *
 * IDEMPOTENTE e por blocos: correr duas vezes não muda nada da segunda. `--dry-run` só
 * conta. NUNCA mostra conteúdo — só contagens. Não toca no hash (é sobre o documento em
 * claro) nem em `updated_at`.
 */
class ReportsSeal extends Command
{
    protected $signature = 'lapis:reports-seal
        {--dry-run : Só contar, sem escrever}
        {--chunk=200 : Linhas por bloco}';

    protected $description = 'Encrypt the report contents still stored in plaintext (idempotent, chunked; prints counts only)';

    public function handle(ReportContentSealing $sealing): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $counts = $sealing->seal($dryRun, max(1, (int) $this->option('chunk')));

        $this->line('Relatórios — cifrar o conteúdo em claro'.($dryRun ? ' (simulação: nada foi escrito)' : ''));
        ReportsUnseal::report($this, $counts, $dryRun ? 'a cifrar' : 'cifradas', 'já cifrados');

        return self::SUCCESS;
    }
}
