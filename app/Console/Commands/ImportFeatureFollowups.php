<?php

namespace App\Console\Commands;

use App\Actions\Admin\RecordFeatureFollowup;
use App\Http\Requests\Admin\UpdateFeatureFollowupRequest;
use App\Models\FeatureFollowup;
use App\Models\User;
use App\Support\FeatureCatalog\FeatureCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Carrega o acompanhamento das funcionalidades de um ficheiro local, que não se versiona: motivos,
 * decisões pendentes e o que ainda não está na aplicação (que o catálogo não lista).
 *
 * Tudo ou nada, auditado e idempotente: sem `--overwrite`, o que já tem registo não se toca — o que
 * alguém escreveu no Backoffice vale mais do que o ficheiro. Ver docs/gestao-de-funcionalidades.md.
 */
class ImportFeatureFollowups extends Command
{
    private const IDENTITY = ['name', 'area', 'description', 'development'];

    protected $signature = 'lapis:feature-catalog:import-followups
        {file : Ficheiro JSON local}
        {--author= : Email do administrador da plataforma que fica como autor}
        {--overwrite : Atualiza também o que já tem registo, só nos campos presentes no ficheiro}
        {--dry-run : Valida e conta, sem gravar}';

    protected $description = 'Carregamento do acompanhamento das funcionalidades a partir de um ficheiro JSON local (motivos, decisões, o que ainda não está na aplicação).';

    public function handle(FeatureCatalog $catalog, RecordFeatureFollowup $record): int
    {
        $author = null;

        if (is_string($email = $this->option('author'))) {
            $author = User::query()->where('email', $email)->first();

            if ($author === null || ! $author->isPlatformAdmin()) {
                $this->error('O autor tem de ser um administrador da plataforma.');

                return self::FAILURE;
            }
        }

        $path = (string) $this->argument('file');
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (! is_array($data) || ! is_array($data['features'] ?? null)) {
            $this->error('Ficheiro em falta ou ilegível: espera-se {"features": [...]}.');

            return self::FAILURE;
        }

        $entries = [];
        $errors = [];

        foreach (array_values($data['features']) as $index => $entry) {
            $problems = $this->problems($entry, $catalog);

            if ($problems === [] && array_key_exists($entry['id'], $entries)) {
                $problems = ['id repetido no ficheiro.'];
            }

            foreach ($problems as $problem) {
                $errors[] = 'Entrada '.($index + 1).': '.$problem;
            }

            if ($problems === []) {
                $entries[$entry['id']] = $entry;
            }
        }

        if ($errors !== []) {
            foreach ($errors as $error) {
                $this->error($error);
            }

            $this->error('Nada foi gravado.');

            return self::FAILURE;
        }

        $counts = DB::transaction(function () use ($entries, $catalog, $record, $author): array {
            $counts = ['created' => 0, 'updated' => 0, 'kept' => 0];

            foreach ($entries as $id => $entry) {
                $values = array_diff_key($entry, ['id' => true]);

                // Uma linha que entretanto passou a constar do catálogo: quem a descreve é ele.
                if ($catalog->find((string) $id) !== null) {
                    $values = array_diff_key($values, array_flip(self::IDENTITY));
                }

                $existing = FeatureFollowup::query()->where('feature_id', $id)->first();

                if ($values === [] || ($existing !== null && (! $this->option('overwrite') || ! $this->differs($existing, $values)))) {
                    $counts['kept']++;

                    continue;
                }

                $counts[$existing === null ? 'created' : 'updated']++;

                if (! $this->option('dry-run')) {
                    $record->handle((string) $id, $values, $author);
                }
            }

            return $counts;
        });

        $this->info(($this->option('dry-run') ? 'Ensaio, nada gravado. ' : '')
            ."Novos: {$counts['created']}. Atualizados: {$counts['updated']}. Sem alteração: {$counts['kept']}.");

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function problems(mixed $entry, FeatureCatalog $catalog): array
    {
        if (! is_array($entry) || ! is_string($entry['id'] ?? null) || preg_match('/^[a-z0-9-]{1,80}$/', $entry['id']) !== 1) {
            return ['sem um id válido.'];
        }

        $rules = (new UpdateFeatureFollowupRequest)->rules();
        $unknown = array_diff(array_keys($entry), ['id', ...self::IDENTITY, ...array_keys($rules)]);

        if ($unknown !== []) {
            return ['campos desconhecidos: '.implode(', ', $unknown).'.'];
        }

        // Um texto vazio não é «sem valor»: as regras deixavam-no passar e seria gravado.
        $empty = array_keys(array_filter($entry, fn (mixed $value): bool => $value === ''));

        if ($empty !== []) {
            return ['campos vazios (omitir ou usar null): '.implode(', ', $empty).'.'];
        }

        if ($catalog->find($entry['id']) === null) {
            $rules += [
                'name' => ['required', 'string', 'max:160'],
                'area' => ['required', 'string', 'max:80'],
                'description' => ['nullable', 'string', 'max:500'],
                'development' => ['required', Rule::in(array_keys(FeatureCatalog::DEVELOPMENT))],
            ];
        }

        // Sem situação escrita é «sem decisão registada».
        return array_values(Validator::make($entry + ['decision_state' => 'none'], $rules)->errors()->all());
    }

    /** @param  array<string, mixed>  $values */
    private function differs(FeatureFollowup $followup, array $values): bool
    {
        foreach ($values as $field => $value) {
            $current = $field === 'review_on' ? $followup->review_on?->toDateString() : $followup->getAttribute($field);

            if ($current !== $value) {
                return true;
            }
        }

        return false;
    }
}
