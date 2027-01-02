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
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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

    /** Ids que colidiriam com uma rota de `/admin/features/…`. */
    private const RESERVED_IDS = ['export'];

    protected $signature = 'lapis:feature-catalog:import-followups
        {file : Ficheiro JSON local}
        {--author= : Email do administrador da plataforma que fica como autor (obrigatório, salvo em --dry-run)}
        {--overwrite : Atualiza também o que já tem registo, só nos campos presentes no ficheiro}
        {--dry-run : Valida e conta, sem gravar}';

    protected $description = 'Carregamento do acompanhamento das funcionalidades a partir de um ficheiro JSON local (motivos, decisões, o que ainda não está na aplicação).';

    public function handle(FeatureCatalog $catalog, RecordFeatureFollowup $record): int
    {
        $author = null;

        if (! $this->option('dry-run') && blank($this->option('author'))) {
            $this->error('Indique --author=<email de um administrador da plataforma>: só um ensaio (--dry-run) dispensa o autor.');

            return self::FAILURE;
        }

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

        try {
            $counts = DB::transaction(fn (): array => $this->apply($entries, $catalog, $record, $author));
        } catch (ValidationException $invalid) {
            foreach ($invalid->validator->errors()->all() as $error) {
                $this->error($error);
            }

            $this->error('Nada foi gravado.');

            return self::FAILURE;
        }

        $this->info(($this->option('dry-run') ? 'Ensaio, nada gravado. ' : '')
            ."Novos: {$counts['created']}. Atualizados: {$counts['updated']}. Sem alteração: {$counts['kept']}.");

        return self::SUCCESS;
    }

    /**
     * Dentro da transação: decide linha a linha, com a linha bloqueada, e valida o que ficaria
     * gravado (o registo existente com os valores do ficheiro por cima), não só o ficheiro.
     *
     * @param  array<string, array<string, mixed>>  $entries
     * @return array{created: int, updated: int, kept: int}
     */
    private function apply(array $entries, FeatureCatalog $catalog, RecordFeatureFollowup $record, ?User $author): array
    {
        $counts = ['created' => 0, 'updated' => 0, 'kept' => 0];
        $dryRun = (bool) $this->option('dry-run');

        foreach ($entries as $id => $entry) {
            $id = (string) $id;
            $inCatalog = $catalog->find($id) !== null;
            $values = array_diff_key($entry, ['id' => true]);

            // Uma linha que entretanto passou a constar do catálogo: quem a descreve é ele.
            if ($inCatalog) {
                $values = array_diff_key($values, array_flip(self::IDENTITY));
            }

            // `null` na situação é o mesmo que omiti-la: fica a que está gravada.
            if (($values['decision_state'] ?? null) === null) {
                unset($values['decision_state']);
            }

            // Sem nada a gravar. Um id fora do catálogo e sem registo segue, para ser recusado.
            if ($values === [] && ($inCatalog || FeatureFollowup::query()->where('feature_id', $id)->exists())) {
                $counts['kept']++;

                continue;
            }

            $created = $dryRun
                ? ! FeatureFollowup::query()->where('feature_id', $id)->exists()
                : $record->claim($id);
            $existing = FeatureFollowup::query()->where('feature_id', $id)->lockForUpdate()->first();

            if (! $created && $existing !== null && (! $this->option('overwrite') || ! $this->differs($existing, $values))) {
                $counts['kept']++;

                continue;
            }

            $this->validateResult($id, $values, $created ? null : $existing, $inCatalog);
            $counts[$created ? 'created' : 'updated']++;

            if (! $dryRun) {
                $record->handle($id, $values, $author);
            }
        }

        return $counts;
    }

    /** @param  array<string, mixed>  $values */
    private function validateResult(string $id, array $values, ?FeatureFollowup $existing, bool $inCatalog): void
    {
        $rules = (new UpdateFeatureFollowupRequest)->rules();
        $stored = [];

        foreach ([...self::IDENTITY, ...array_keys($rules)] as $field) {
            $stored[$field] = $field === 'review_on' ? $existing?->review_on?->toDateString() : $existing?->getAttribute($field);
        }

        $result = $values + $stored;
        $result['decision_state'] ??= 'none';

        // Fora do catálogo, nenhuma linha se grava sem a sua descrição.
        if (! $inCatalog) {
            $rules += $this->identityRules('required');
        }

        $validator = $this->validator($result, $rules);

        if ($validator->fails()) {
            $missing = ! $inCatalog && $existing?->name === null && array_intersect_key($values, array_flip(self::IDENTITY)) === [];

            throw ValidationException::withMessages(['entrada' => $missing
                ? "{$id}: não está no catálogo nem tem registo com descrição; para o criar indique name, area e development."
                : "{$id}: ".implode(' ', $validator->errors()->all())]);
        }
    }

    /**
     * Com as mensagens e os nomes de campo do formulário, para o erro vir em português.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     */
    private function validator(array $data, array $rules): \Illuminate\Validation\Validator
    {
        $form = new UpdateFeatureFollowupRequest;

        return Validator::make($data, $rules, $form->messages(), $form->attributes() + [
            'name' => 'nome', 'area' => 'área', 'description' => 'descrição', 'development' => 'estado de desenvolvimento',
        ]);
    }

    /** @return array<string, list<mixed>> */
    private function identityRules(string $presence): array
    {
        return [
            'name' => [$presence, 'string', 'max:160'],
            'area' => [$presence, 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:500'],
            'development' => [$presence, Rule::in(array_keys(FeatureCatalog::DEVELOPMENT))],
        ];
    }

    /** @return list<string> */
    private function problems(mixed $entry, FeatureCatalog $catalog): array
    {
        if (! is_array($entry) || ! is_string($entry['id'] ?? null) || preg_match('/^[a-z0-9-]{1,80}\z/', $entry['id']) !== 1) {
            return ['sem um id válido.'];
        }

        if (in_array($entry['id'], self::RESERVED_IDS, true)) {
            return ["o id «{$entry['id']}» está reservado."];
        }

        $rules = (new UpdateFeatureFollowupRequest)->rules();
        $unknown = array_diff(array_keys($entry), ['id', ...self::IDENTITY, ...array_keys($rules)]);

        if ($unknown !== []) {
            return ['campos desconhecidos: '.implode(', ', $unknown).'.'];
        }

        // Um texto vazio, ou só de espaços, não é «sem valor»: as regras deixavam-no passar.
        $empty = array_keys(array_filter($entry, fn (mixed $value): bool => is_string($value) && Str::trim($value) === ''));

        if ($empty !== []) {
            return ['campos vazios (omitir ou usar null): '.implode(', ', $empty).'.'];
        }

        // Aqui só formas e vocabulários; o que tem de estar completo vê-se no resultado (`validateResult`).
        $rules['decision_state'] = ['nullable', Rule::in(array_keys(FeatureFollowup::DECISIONS))];
        $rules['reason'] = ['nullable', 'string', 'max:1000'];

        if ($catalog->find($entry['id']) === null) {
            $rules += array_map(fn (array $field): array => ['nullable', ...array_slice($field, 1)], $this->identityRules('nullable'));
        }

        return array_values($this->validator($entry, $rules)->errors()->all());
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
