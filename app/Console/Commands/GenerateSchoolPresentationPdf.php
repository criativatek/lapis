<?php

namespace App\Console\Commands;

use App\Services\Documents\SchoolPresentation\SchoolPresentationPdf;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Gera o PDF estático da apresentação institucional («Apresentar o LÁPISPRO à minha escola»).
 *
 * Corre-se À MÃO, quando o texto da folha muda, e o ficheiro resultante é versionado com a alteração
 * — nunca no deploy nem num pedido. Ver SchoolPresentationPdf e docs/apresentar-a-minha-escola.md.
 */
class GenerateSchoolPresentationPdf extends Command
{
    protected $signature = 'lapis:school-presentation-pdf {--output= : Caminho de destino (por omissão, o ficheiro publicado em public/)}';

    protected $description = 'Gera o PDF de uma página da apresentação institucional do LÁPISPRO';

    public function handle(SchoolPresentationPdf $document): int
    {
        $output = (string) ($this->option('output') ?: SchoolPresentationPdf::publicFile());

        File::ensureDirectoryExists(dirname($output));
        File::put($output, $document->render());

        $this->info(sprintf('Gerado: %s (%s KB)', $output, number_format(filesize($output) / 1024, 1, ',', '')));

        return self::SUCCESS;
    }
}
