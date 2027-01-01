<?php

namespace App\Http\Controllers;

use App\Actions\DataExports\GenerateDataExport;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\DataExport;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Backup\EncryptedBackup;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "Exportar os meus dados" (Fatia 4, §20). Available on every plan — this is
 * portability, not a paid feature (§52). Content is always the requester's
 * OWN accessible scope; see `GenerateDataExport`'s docblock for why an
 * institutional owner does not get more pedagogical data through this door.
 *
 * GENERATING AND DOWNLOADING STAY UNGATED, THE HISTORY DOES NOT. Matriz
 * Mestre §7 marks «Exportação dos próprios dados» and «Exportação RGPD» for
 * every plan and «Histórico de backups do utilizador» for Pro and
 * Institucional; §20 puts the RGPD export among the platform's own
 * properties, which is why no capability may ever stand between a teacher
 * and a copy of their data. So the two rows are honoured separately: a Base
 * organization always sees what it can still download, and the LIST OF PAST
 * EXPORTS — including the expired ones, which are a record of backups taken
 * rather than a way to obtain data — is the part `data_backup_history` gates.
 * Restoring one of them is gated on the route (routes/web.php, data-imports,
 * `data_backup_restore`), which every plan holds.
 *
 * `download()` streams binary bytes, which an Inertia XHR response cannot
 * represent — so this page never triggers it via `router.post()`. Generating
 * (`store`) redirects back to `index`, which lists ready exports as plain
 * `<a href>` links, the same "native navigation, not an Inertia visit"
 * pattern the existing report PDF/DOCX export already uses.
 */
class DataExportController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        protected CurrentOrganization $currentOrganization,
        protected GenerateDataExport $generateDataExport,
        protected Entitlements $entitlements,
        protected AuditLog $audit,
    ) {}

    public function index(): Response
    {
        return Inertia::render('data-exports/Index', $this->indexProps());
    }

    /**
     * @return array<string, mixed>
     */
    protected function indexProps(): array
    {
        $organization = $this->currentOrganization->get();
        $user = $this->user();

        $keepsHistory = $this->entitlements->allows('data_backup_history');

        return [
            'exports' => DataExport::query()
                ->where('requested_by', $user->getKey())
                ->orderByDesc('created_at')
                ->limit(10)
                ->get()
                ->map(fn (DataExport $export): array => [
                    'ulid' => $export->ulid,
                    // Lida pelo professor: dia e hora em pt-PT, na hora de Lisboa (o fuso da aplicação).
                    'created_at' => $export->created_at?->format('d/m/Y H:i'),
                    'expires_at' => $export->expires_at?->toDateTimeString(),
                    'ready' => $export->isReady() && ! $export->isExpired(),
                    'evaluation_sheets_omitted' => $export->evaluation_sheets_omitted,
                    'encrypted' => $export->encrypted,
                ])
                // Without the backup capability this is not a history, it is
                // the download link for what was just asked for: everything
                // still live, and nothing about exports that are already gone.
                ->filter(fn (array $export): bool => $keepsHistory || $export['ready'])
                ->values(),
            'keepsHistory' => $keepsHistory,
            'organizationName' => $organization->name,
            'protectionAvailable' => EncryptedBackup::supported(),
            'minPasswordLength' => EncryptedBackup::MIN_PASSWORD_LENGTH,
        ];
    }

    /**
     * A PROTEÇÃO COM PALAVRA-PASSE (`EncryptedBackup`) é a escolha por omissão na página e uma
     * opção expressa no pedido (`protect`): sem ela, a exportação sai como sempre saiu — a
     * exportação dos próprios dados continua a ser um direito, não uma funcionalidade que só
     * funciona com palavra-passe.
     *
     * A palavra-passe e a chave de recuperação passam por aqui e não ficam em lado nenhum: nem na
     * base de dados, nem nos registos, nem na sessão (`dontFlash`, bootstrap/app.php). Por isso a
     * resposta a um pedido protegido não é um redirecionamento: a página é desenhada já com a
     * chave de recuperação, que só aparece nesta resposta.
     */
    public function store(Request $request, UsageRecorder $usage): RedirectResponse|Response
    {
        $this->refuseDuringImpersonation($request);

        $data = $request->validate([
            'protect' => ['sometimes', 'boolean'],
            'backup_password' => ['exclude_unless:protect,true,1', 'required', 'string', 'min:'.EncryptedBackup::MIN_PASSWORD_LENGTH, 'max:200', 'confirmed'],
            'recovery_key' => ['exclude_unless:protect,true,1', 'nullable', 'string', 'max:80'],
        ], [
            'backup_password.required' => __('Escolha uma palavra-passe para proteger a cópia.'),
            'backup_password.min' => __('A palavra-passe tem de ter pelo menos :min caracteres.'),
            'backup_password.confirmed' => __('As duas palavras-passe não são iguais.'),
        ]);

        $protect = (bool) ($data['protect'] ?? false);
        $reusedKey = null;

        if ($protect) {
            if (! EncryptedBackup::supported()) {
                return back()->withErrors(['export' => __('Neste momento não é possível proteger a cópia com palavra-passe. Pode pedir a exportação sem palavra-passe, ou tentar mais tarde.')]);
            }

            if (is_string($data['recovery_key'] ?? null) && trim($data['recovery_key']) !== '') {
                $reusedKey = EncryptedBackup::normalizeRecoveryKey($data['recovery_key'])
                    ?? throw ValidationException::withMessages(['recovery_key' => __('Esta chave de recuperação não tem o formato certo: são oito grupos de cinco letras e números, separados por hífenes.')]);
            }
        }

        $organization = $this->currentOrganization->get();
        $user = $this->user();

        try {
            $export = $this->generateDataExport->generate($organization, $user);
        } catch (\Throwable) {
            return back()->withErrors(['export' => __('Não foi possível gerar a exportação. Tente novamente.')]);
        }

        if (! $export->isReady()) {
            return back()->withErrors(['export' => __('Não foi possível gerar a exportação. Tente novamente.')]);
        }

        $recoveryKey = null;

        if ($protect) {
            $recoveryKey = $reusedKey ?? EncryptedBackup::newRecoveryKey();

            try {
                $this->seal($export, (string) $data['backup_password'], $recoveryKey);
            } catch (\Throwable) {
                // A copy that could not be protected is never handed out in the clear instead.
                $this->discard($export);

                return back()->withErrors(['export' => __('Não foi possível proteger a cópia com palavra-passe. Tente novamente.')]);
            }
        }

        $usage->action(UsageEventType::BackupExported);

        if ($recoveryKey !== null) {
            // Rendered, not redirected: the recovery key exists only in this response. No toast
            // (a flashed toast would show again on the next page): the panel says it all.
            return Inertia::render('data-exports/Index', [
                ...$this->indexProps(),
                'sealed' => ['recovery_key' => $recoveryKey, 'reused' => $reusedKey !== null, 'evaluation_sheets_omitted' => $export->evaluation_sheets_omitted],
            ]);
        }

        // An export that left the saved Pautas out is never presented as a whole
        // copy: the toast says what the file does not carry.
        Inertia::flash('toast', $export->evaluation_sheets_omitted
            ? ['type' => 'warning', 'message' => __('Exportação gerada, mas este ficheiro NÃO inclui o histórico das pautas guardadas nem dos momentos de consolidação: não cabia no tamanho que o restauro lê. Esses dados continuam na sua conta e o resto restaura-se normalmente.')]
            : ['type' => 'success', 'message' => __('Exportação gerada. O transferível fica disponível durante 24 horas.')]);

        return to_route('data-exports.index');
    }

    /**
     * Replaces the plain ZIP by the protected copy, in the same directory, and deletes the plain
     * one at once: from here on the server only holds the encrypted file.
     */
    protected function seal(DataExport $export, string $password, string $recoveryKey): void
    {
        $disk = Storage::disk('local');
        $plain = $disk->path((string) $export->disk_path);
        $relative = dirname((string) $export->disk_path).'/copia-protegida.zip';
        $package = $disk->path($relative);

        try {
            EncryptedBackup::seal($plain, $package, $password, $recoveryKey);
        } finally {
            if (is_file($plain)) {
                @unlink($plain);
            }
        }

        $export->forceFill([
            'disk_path' => $relative,
            'byte_size' => filesize($package) ?: null,
            'encrypted' => true,
        ])->save();

        $this->audit->record(
            'data_export.protected',
            $export,
            $this->user(),
            'Exportação de dados protegida com palavra-passe.',
        );
    }

    protected function discard(DataExport $export): void
    {
        $disk = Storage::disk('local');

        foreach ([(string) $export->disk_path, dirname((string) $export->disk_path).'/copia-protegida.zip'] as $path) {
            if ($path !== '' && $disk->exists($path)) {
                $disk->delete($path);
            }
        }

        $export->forceFill(['status' => 'failed', 'failed_reason' => 'Não foi possível proteger a cópia.', 'disk_path' => null])->save();
    }

    public function download(Request $request, DataExport $dataExport): StreamedResponse
    {
        // Segunda camada: o middleware EnforceSupportSessionAccountBoundaries já recusa.
        $this->refuseDuringImpersonation($request);
        Gate::authorize('download', $dataExport);

        if ($dataExport->downloaded_at === null) {
            $dataExport->update(['downloaded_at' => now()]);
        }

        $organizationSlug = str($dataExport->organization->name)->slug()->limit(40, '')->value();
        $filename = ($dataExport->encrypted ? 'Lapispro-copia-protegida-' : 'Lapispro-exportacao-').$organizationSlug.'-'.$dataExport->created_at->toDateString().'.zip';

        // Só quando o ficheiro vai mesmo ser servido: depois da autorização, da
        // validade e da existência. Sem token, sem caminho e sem nome de ficheiro.
        if (Storage::disk('local')->exists((string) $dataExport->disk_path)) {
            $this->audit->record(
                'data_export.downloaded',
                $dataExport,
                $this->user(),
                'Exportação de dados descarregada.',
            );
        }

        return Storage::disk('local')->download($dataExport->disk_path, $filename);
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = auth()->user();

        return $user;
    }
}
