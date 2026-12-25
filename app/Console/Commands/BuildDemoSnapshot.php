<?php

namespace App\Console\Commands;

use App\Support\Demo\DemoScenario;
use App\Support\Demo\DemoSnapshot;
use App\Support\Demo\DemoSnapshotBuilder;
use Illuminate\Console\Command;

/**
 * Gera o snapshot da turma de demonstração a partir do cenário, pelo motor real.
 *
 * Sem `--check`, escreve `resources/demo/portugues-7.v1.snapshot.json`. Com
 * `--check` (o passo da CI), gera em memória e FALHA se o resultado diferir do
 * ficheiro versionado: quem mudar o motor, os serviços de leitura ou o cenário
 * sem regenerar o snapshot fica a saber na CI, e a revisão vê o diff.
 *
 * Escreve só na SQLite em memória criada pelo DemoGeneratorConnection (a guarda
 * recusa qualquer outra ligação). Não toca na base de dados da aplicação.
 */
class BuildDemoSnapshot extends Command
{
    protected $signature = 'lapis:demo:build {--check : Falha se o snapshot versionado não corresponder ao que o motor gera hoje}';

    protected $description = 'Gera o snapshot da turma de demonstração (dados fictícios) pelos serviços reais, numa SQLite em memória';

    public function handle(DemoSnapshotBuilder $builder): int
    {
        $started = hrtime(true);
        $generated = DemoSnapshot::encode($builder->build(DemoScenario::load()));
        $seconds = round((hrtime(true) - $started) / 1e9, 1);
        $path = DemoSnapshot::path();

        if ($this->option('check')) {
            $versioned = is_file($path) ? (string) file_get_contents($path) : '';

            if (str_replace("\r\n", "\n", $versioned) !== $generated) {
                $this->error('O snapshot da demonstração está desatualizado: o motor gera hoje outro resultado.');
                $this->line('Regenere com `php artisan lapis:demo:build`, reveja o diff e confirme as situações do LEIA-ME.');

                return self::FAILURE;
            }

            $this->info("Snapshot da demonstração atualizado ({$seconds} s).");

            return self::SUCCESS;
        }

        file_put_contents($path, $generated);
        $this->info("Snapshot da demonstração gerado em {$seconds} s: ".DemoSnapshot::FILE);

        return self::SUCCESS;
    }
}
