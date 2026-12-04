<?php

namespace App\Support\Usage;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * O registo, FORA da base de dados, de cada alteração da preferência «Não
 * registar a minha utilização» (docs/usage-insights.md, «Direito de oposição»).
 *
 * Existe por uma razão só: repor uma cópia INTEGRAL da base de dados anterior a
 * uma oposição repõe também a recolha e as métricas de quem se opôs. Este
 * ficheiro vive no disco privado da aplicação, que uma reposição da base de
 * dados não toca, e permite voltar a aplicar essas oposições
 * (`lapis:usage:reconcile-opt-outs`).
 *
 * APPEND-ONLY, UMA LINHA POR ALTERAÇÃO, MINIMIZADO: só o identificador da
 * pessoa, o tipo (`opt_out` / `resume`) e o instante (UTC). Nunca nome, email
 * nem outro dado. Uma falha a escrever NUNCA impede a oposição: regista-se no
 * log técnico (só o nome do evento e a classe da exceção) e segue-se.
 */
class OptOutLedger
{
    public const DISK = 'local';

    public const PATH = 'privacy/usage-opt-outs.jsonl';

    public const OPT_OUT = 'opt_out';

    public const RESUME = 'resume';

    public function record(int $userId, string $kind, CarbonInterface $at): void
    {
        try {
            $line = json_encode([
                'user_id' => $userId,
                'kind' => $kind,
                'at' => $at->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            ], JSON_THROW_ON_ERROR)."\n";

            $path = Storage::disk(self::DISK)->path(self::PATH);
            $directory = dirname($path);

            if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
                throw new \RuntimeException('directory');
            }

            // Uma única escrita em modo de acrescento, com bloqueio: dois pedidos
            // em simultâneo nunca se pisam nem reescrevem o que já lá está.
            $handle = fopen($path, 'ab');

            if ($handle === false) {
                throw new \RuntimeException('open');
            }

            try {
                if (! flock($handle, LOCK_EX) || fwrite($handle, $line) === false) {
                    throw new \RuntimeException('write');
                }
                fflush($handle);
                flock($handle, LOCK_UN);
            } finally {
                fclose($handle);
            }
        } catch (Throwable $exception) {
            Log::error('usage.opt_out_ledger_failed', ['event' => $kind, 'exception' => $exception::class]);
        }
    }

    /**
     * A ÚLTIMA alteração de cada pessoa (pelo instante; em empate, a que vem mais
     * tarde no ficheiro). Linhas ilegíveis são ignoradas.
     *
     * @return array<int, array{kind: string, at: CarbonInterface}>
     */
    public function latestByUser(): array
    {
        $disk = Storage::disk(self::DISK);

        if (! $disk->exists(self::PATH)) {
            return [];
        }

        $latest = [];

        foreach (preg_split('/\R/', (string) $disk->get(self::PATH)) ?: [] as $line) {
            $row = json_decode($line, true);

            if (! is_array($row) || ! is_int($row['user_id'] ?? null) || ! in_array($row['kind'] ?? null, [self::OPT_OUT, self::RESUME], true) || ! is_string($row['at'] ?? null)) {
                continue;
            }

            try {
                $at = Carbon::parse($row['at'])->utc();
            } catch (Throwable) {
                continue;
            }

            $userId = $row['user_id'];

            if (! isset($latest[$userId]) || $at->greaterThanOrEqualTo($latest[$userId]['at'])) {
                $latest[$userId] = ['kind' => $row['kind'], 'at' => $at->setTimezone((string) config('app.timezone'))];
            }
        }

        return $latest;
    }
}
