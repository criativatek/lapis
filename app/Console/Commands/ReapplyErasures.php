<?php

namespace App\Console\Commands;

use App\Actions\Privacy\RunStudentErasure;
use App\Console\Commands\Concerns\ResolvesErasureActors;
use App\Models\Organization;
use Illuminate\Console\Command;

/**
 * Reaplica, numa base restaurada de uma cópia, os apagamentos feitos depois dela — por ordem, antes de
 * os dados voltarem a estar disponíveis. Idempotente. Sem `--apply` só relata.
 */
class ReapplyErasures extends Command
{
    use ResolvesErasureActors;

    protected $signature = 'lapis:erasures-reapply
        {file : Ficheiro JSON produzido por lapis:erasures-list (só ids e ulids)}
        {--dry-run : Só relata (é o comportamento por omissão)}
        {--apply : Executa}
        {--operator= : Id do administrador da plataforma que executa (obrigatório com --apply)}';

    protected $description = 'Reaplica apagamentos depois de um restauro (simulação por omissão)';

    public function handle(RunStudentErasure $erasure): int
    {
        $apply = (bool) $this->option('apply');
        if ($apply && $this->option('dry-run')) {
            $this->error('Escolha --dry-run ou --apply, não os dois.');

            return self::FAILURE;
        }

        $path = (string) $this->argument('file');
        $list = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($list) || ! is_array($list['operations'] ?? null)) {
            $this->error('Ficheiro inexistente ou sem a lista «operations».');

            return self::FAILURE;
        }

        $operator = $apply ? $this->operator() : null;
        if ($apply && $operator === null) {
            $this->error('Com --apply é obrigatório --operator (administrador da plataforma).');

            return self::FAILURE;
        }

        $failed = 0;
        foreach ($list['operations'] as $index => $operation) {
            $organization = Organization::query()->find((int) ($operation['organization'] ?? 0));
            $type = $operation['type'] ?? null;
            $unit = $type === RunStudentErasure::UNIT ? ($operation['unit'] ?? null) : null;

            if ($organization === null || ! is_string($operation['student'] ?? null)
                || ! in_array($type, [RunStudentErasure::IDENTITY, RunStudentErasure::UNIT], true)
                || ($type === RunStudentErasure::UNIT && ! is_string($unit))) {
                $failed++;
                $this->line((string) json_encode(['index' => $index, 'status' => 'blocked', 'reason' => 'Linha inválida ou organização inexistente.'], JSON_UNESCAPED_UNICODE));

                continue;
            }

            // A instrução original já existiu: fica a referência dela. A escola, se for o caso, já mudou então.
            $result = $erasure->handle($organization, $operation['student'], $unit, $apply, $operator,
                (int) $organization->owner_id, $this->validReference((string) ($operation['ref'] ?? '')) ? (string) $operation['ref'] : 'RESTAURO', includeSchool: true);

            // «missing»: a cópia é anterior à criação do registo, e não há nada a ressuscitar.
            $failed += $result['status'] === 'blocked' ? 1 : 0;
            $this->line((string) json_encode(['index' => $index] + $result, JSON_UNESCAPED_UNICODE));
        }

        foreach ($list['manual'] ?? [] as $item) {
            $this->warn('Tratar à mão: '.json_encode($item, JSON_UNESCAPED_UNICODE));
        }

        $this->info($apply ? "Reaplicação concluída. Bloqueadas: {$failed}." : "SIMULAÇÃO: nada foi escrito. Bloqueadas: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
