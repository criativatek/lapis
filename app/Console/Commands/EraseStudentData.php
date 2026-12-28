<?php

namespace App\Console\Commands;

use App\Actions\Privacy\RunStudentErasure;
use App\Console\Commands\Concerns\ResolvesErasureActors;
use App\Models\DataExport;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Apagamento assistido de um estudante do Ensino Superior, por instrução escrita do titular da conta.
 * Sem `--unit`, retira a identificação; com `--unit`, elimina tudo nessa unidade curricular. Sem
 * `--apply` só relata (ids e contagens, nunca nomes) e não escreve nada.
 */
class EraseStudentData extends Command
{
    use ResolvesErasureActors;

    protected $signature = 'lapis:student-erase
        {organization : Id interno da organização}
        {student : ULID do estudante}
        {--unit= : ULID da unidade curricular: eliminação total nessa unidade}
        {--include-school : Aceita que o nome mude também numa turma da escola}
        {--purge-exports : Apaga as exportações pessoais da organização que ainda tenham ficheiro}
        {--dry-run : Só relata (é o comportamento por omissão)}
        {--apply : Executa}
        {--operator= : Id do administrador da plataforma que executa (obrigatório com --apply)}
        {--instructed-by= : Id do titular da conta que deu a instrução (obrigatório com --apply)}
        {--ref= : Referência do pedido, prefixo e números, p. ex. REF-2027-001 (obrigatório com --apply)}';

    protected $description = 'Apagamento assistido de um estudante do Ensino Superior (simulação por omissão)';

    public function handle(RunStudentErasure $erasure, CurrentOrganization $tenancy): int
    {
        $apply = (bool) $this->option('apply');
        if ($apply && $this->option('dry-run')) {
            $this->error('Escolha --dry-run ou --apply, não os dois.');

            return self::FAILURE;
        }

        $organization = Organization::query()->find((int) $this->argument('organization'));
        if ($organization === null) {
            $this->error('Organização inexistente.');

            return self::FAILURE;
        }

        $operator = null;
        $instructedBy = null;
        $reference = (string) $this->option('ref');
        if ($apply) {
            $operator = $this->operator();
            $instructedBy = $this->instructorId($organization, (int) $this->option('instructed-by'));
            if ($operator === null || $instructedBy === null || ! $this->validReference($reference)) {
                $this->error('Com --apply são obrigatórios --operator (administrador da plataforma), --instructed-by (titular da conta) e --ref.');

                return self::FAILURE;
            }
        }

        $result = $erasure->handle(
            $organization,
            (string) $this->argument('student'),
            $this->option('unit') === null ? null : (string) $this->option('unit'),
            $apply,
            $operator,
            $instructedBy,
            $reference,
            (bool) $this->option('include-school'),
        );

        $this->line((string) json_encode($result, JSON_UNESCAPED_UNICODE));

        if ($result['status'] === 'blocked' || $result['status'] === 'missing') {
            return self::FAILURE;
        }

        if ($this->option('purge-exports')) {
            $this->purgeExports($organization, $tenancy, $apply, $operator, $reference);
        }

        if (! $apply) {
            $this->info('SIMULAÇÃO: nada foi escrito. Repita com --apply depois de conferir.');
        }

        return self::SUCCESS;
    }

    private function purgeExports(Organization $organization, CurrentOrganization $tenancy, bool $apply, ?User $operator, string $reference): void
    {
        $tenancy->runFor($organization, function () use ($apply, $operator, $reference): void {
            $exports = DataExport::query()
                ->where(fn ($query) => $query->whereNotNull('disk_path')->orWhere('expires_at', '>', now()))
                ->get();
            $this->line("exportações com ficheiro ou vivas: {$exports->count()}");

            if (! $apply) {
                return;
            }

            foreach ($exports as $export) {
                if ($export->disk_path !== null) {
                    $folder = dirname($export->disk_path);
                    Storage::disk('local')->delete($export->disk_path);
                    // A pasta do token, nunca a pasta-mãe.
                    if (str_starts_with($folder, 'data-exports/') && $folder !== 'data-exports/') {
                        Storage::disk('local')->deleteDirectory($folder);
                    }
                }
                $export->delete();
            }

            app(AuditLog::class)->record('privacy.exports_purged', null, $operator,
                'Exportações pessoais apagadas junto com um apagamento assistido.',
                ['register_ref' => $reference, 'exports' => $exports->count()]);
        });
    }
}
