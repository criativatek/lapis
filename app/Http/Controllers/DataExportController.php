<?php

namespace App\Http\Controllers;

use App\Actions\DataExports\GenerateDataExport;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\DataExport;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Backup\EncryptedBackup;
use App\Support\Backup\UploadLimit;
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
                    // Bigger than this server lets through on a restore (`UploadLimit`): the list
                    // says so. The copy still opens outside the application.
                    'too_big_to_restore' => $export->byte_size !== null && $export->byte_size > UploadLimit::bytes(),
                ])
                // Without the backup capability this is not a history, it is
                // the download link for what was just asked for: everything
                // still live, and nothing about exports that are already gone.
                ->filter(fn (array $export): bool => $keepsHistory || $export['ready'])
                ->values(),
            'keepsHistory' => $keepsHistory,
            'organizationName' => $organization->name,
            'protectionAvailable' => EncryptedBackup::supported(),
            'restoreLimitLabel' => UploadLimit::label(),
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
            // The photos of the students and the school logo, by express choice (off by default).
            'include_images' => ['sometimes', 'boolean'],
            // Printable ASCII only, and at most 99 characters: 7-Zip for Windows reads the password
            // in the system's code page and cuts it at 99, so «ç», «ã» or a longer phrase would
            // seal a copy that no longer opens outside the Lapispro.
            'backup_password' => ['exclude_unless:protect,true,1', 'required', 'string', 'min:'.EncryptedBackup::MIN_PASSWORD_LENGTH, 'max:'.EncryptedBackup::MAX_PASSWORD_LENGTH, 'regex:/^[\x20-\x7E]+\z/', 'confirmed',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && count(array_unique(str_split($value))) < 5) {
                        $fail(__('A palavra-passe é demasiado fácil de adivinhar: use pelo menos cinco caracteres diferentes, por exemplo uma frase.'));
                    }
                }],
            'recovery_key' => ['exclude_unless:protect,true,1', 'nullable', 'string', 'max:80'],
        ], [
            'backup_password.required' => __('Escolha uma palavra-passe para proteger a cópia.'),
            'backup_password.min' => __('A palavra-passe tem de ter pelo menos :min caracteres.'),
            'backup_password.confirmed' => __('As duas palavras-passe não são iguais.'),
            'backup_password.max' => __('A palavra-passe pode ter no máximo :max caracteres.'),
            'backup_password.regex' => __('Use só letras sem acentos, números, espaços e sinais comuns: sem «ç» nem acentos, a cópia abre também no 7-Zip, sem o Lapispro.'),
        ]);

        $protect = (bool) ($data['protect'] ?? false);
        $includeImages = (bool) ($data['include_images'] ?? false);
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

        $recoveryKey = $protect ? ($reusedKey ?? EncryptedBackup::newRecoveryKey()) : null;
        $password = $protect ? (string) $data['backup_password'] : null;
        unset($data);

        try {
            // A protected copy is sealed BEFORE the export is ready (GenerateDataExport): it is
            // never downloadable in the clear, and a failure leaves nothing on the disk.
            $export = $this->generateDataExport->generate(
                $organization,
                $user,
                $recoveryKey === null ? null : fn (string $plainPath): string => $this->seal($plainPath, (string) $password, $recoveryKey),
                $includeImages,
            );
        } catch (\Throwable $exception) {
            report($exception);

            return back()->withErrors(['export' => $protect
                ? __('Não foi possível gerar a cópia protegida. Tente novamente.')
                : __('Não foi possível gerar a exportação. Tente novamente.')]);
        }

        if (! $export->isReady()) {
            return back()->withErrors(['export' => __('Não foi possível gerar a exportação. Tente novamente.')]);
        }

        if ($recoveryKey !== null) {
            $this->audit->record(
                'data_export.protected',
                $export,
                $this->user(),
                'Exportação de dados protegida com palavra-passe.',
            );
        }

        $usage->action(UsageEventType::BackupExported);

        if ($recoveryKey !== null) {
            // Rendered, not redirected: the recovery key exists only in this response. No toast
            // (a flashed toast would show again on the next page): the panel says it all. The
            // history entry is encrypted, and the page drops the key from it once it is shown.
            Inertia::encryptHistory();

            return Inertia::render('data-exports/Index', [
                ...$this->indexProps(),
                'sealed' => ['recovery_key' => $recoveryKey, 'reused' => $reusedKey !== null, 'evaluation_sheets_omitted' => $export->evaluation_sheets_omitted, 'too_big_to_restore' => $this->tooBigToRestore($export)],
            ]);
        }

        // A copy too big for this server's restore upload: said before anything else, with the
        // way out (export without the photographs). The copy itself is fine and opens outside.
        if ($this->tooBigToRestore($export)) {
            // Persistent: a long warning the teacher must be able to read to the end. The list
            // still marks the export when it also left the saved Pautas out.
            Inertia::flash('toast', ['type' => 'warning', 'persistent' => true, 'message' => __('Exportação gerada, mas com :size esta cópia é maior do que o que este servidor aceita no restauro (até :limit): não poderá ser reposta pelo carregamento do Lapispro. Continua a abrir fora do Lapispro; para a poder repor aqui, exporte sem fotografias.', ['size' => UploadLimit::label((int) $export->byte_size, roundUp: true), 'limit' => UploadLimit::label()])]);

            return to_route('data-exports.index');
        }

        // An export that left the saved Pautas out is never presented as a whole
        // copy: the toast says what the file does not carry.
        Inertia::flash('toast', $export->evaluation_sheets_omitted
            ? ['type' => 'warning', 'message' => __('Exportação gerada, mas este ficheiro NÃO inclui o histórico das pautas guardadas nem dos momentos de consolidação: não cabia no tamanho que o restauro lê. Esses dados continuam na sua conta e o resto restaura-se normalmente.')]
            : ['type' => 'success', 'message' => __('Exportação gerada. O transferível fica disponível durante 24 horas.')]);

        return to_route('data-exports.index');
    }

    private function tooBigToRestore(DataExport $export): bool
    {
        return $export->byte_size !== null && $export->byte_size > UploadLimit::bytes();
    }

    /**
     * Seals the plain ZIP into the protected copy, in the same directory, and deletes the plain
     * one at once: from here on the server only holds the encrypted file.
     *
     * @return string the relative path of the protected copy
     */
    protected function seal(string $plainRelative, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $recoveryKey): string
    {
        $disk = Storage::disk('local');
        $plain = $disk->path($plainRelative);
        $relative = dirname($plainRelative).'/copia-protegida.zip';

        try {
            EncryptedBackup::seal($plain, $disk->path($relative), $password, $recoveryKey);
        } finally {
            if (is_file($plain)) {
                @unlink($plain);
            }
        }

        return $relative;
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
