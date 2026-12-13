<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AiUsageMonthRequest;
use App\Models\AuditEvent;
use App\Models\User;
use App\Services\Ai\Gateway\AiUsagePerUser;
use App\Services\Audit\AuditLog;
use App\Support\Retention\RetentionPolicy;
use Carbon\CarbonImmutable;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin → Inteligência Artificial → Consumo por utilizador. Só leitura (ADR-0019).
 *
 * O acesso é do middleware (`platform-admin` e `usage-insights`) nas rotas.
 *
 * VER E EXPORTAR DEIXAM RASTO na auditoria de PLATAFORMA, só com o mês. A vista
 * repetida do mesmo mês conta uma vez por janela, como no painel de utilização;
 * cada exportação conta, porque é um ficheiro que sai.
 */
class AdminAiUsageController extends Controller
{
    public function __construct(
        protected AiUsagePerUser $usage,
        protected AuditLog $audit,
        protected RetentionPolicy $retention,
    ) {}

    public function index(AiUsageMonthRequest $request): Response
    {
        $month = $request->month();

        $page = Inertia::render('admin/AiUsers', [
            'month' => $month->format('Y-m'),
            'months' => $this->months($month),
            'retention_months' => $this->retention->aiUsageMonths(),
            ...$this->usage->forMonth($month),
        ]);

        $this->recordView($request->user(), $month->format('Y-m'));

        return $page;
    }

    public function export(AiUsageMonthRequest $request): StreamedResponse
    {
        $month = $request->month();
        $rows = $this->usage->forMonth($month)['rows'];

        $this->audit->recordPlatform(
            'admin.ai_usage_exported',
            $request->user(),
            'Exportou o consumo de IA por utilizador.',
            ['month' => $month->format('Y-m')],
        );

        return response()->streamDownload(function () use ($rows): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            // BOM para o Excel ler os acentos; `;` porque é o separador de um
            // Excel em português, onde a vírgula é a casa decimal.
            fwrite($handle, "\u{FEFF}");

            $this->line($handle, [
                'Utilizador', 'Conta', 'Pedidos', 'Concluídos', 'Falhados', 'Bloqueados',
                'Tokens de entrada', 'Tokens de saída', 'Custo estimado (USD)', 'Há consumo sem preço',
                'Funcionalidades', 'Último uso',
            ]);

            foreach ($rows as $row) {
                $this->line($handle, [
                    $this->cell($row['user']),
                    $this->cell($row['account']),
                    $row['requests'],
                    $row['succeeded'],
                    $row['failed'],
                    $row['blocked'],
                    $row['input_tokens'],
                    $row['output_tokens'],
                    $row['cost'] === null ? '—' : number_format($row['cost'], 4, ',', ''),
                    $row['unpriced'] ? 'Sim' : 'Não',
                    $this->cell(implode(', ', $row['capabilities'])),
                    $row['last_used_at'] === null ? '' : CarbonImmutable::parse($row['last_used_at'])->format('Y-m-d H:i'),
                ]);
            }

            fclose($handle);
        }, 'Lapispro-consumo-ia-'.$month->format('Y-m').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  resource  $handle
     * @param  list<int|string>  $fields
     */
    private function line($handle, array $fields): void
    {
        fputcsv($handle, $fields, separator: ';', escape: '');
    }

    /**
     * Um nome é texto escrito por outra pessoa e o ficheiro abre numa folha de
     * cálculo: o que começasse como fórmula fica marcado como texto. Também a
     * seguir a um separador, para o caso de o programa partir o campo.
     */
    private function cell(string $value): string
    {
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);

        return (string) preg_replace('/(^|[;,])(\s*)([=+\-@＝＋－＠])/u', "$1$2'$3", $value);
    }

    /**
     * Os meses que ainda se conservam, do mais recente para o mais antigo, mais
     * o pedido (para o seletor o mostrar mesmo que esteja fora do prazo).
     *
     * @return list<string>
     */
    private function months(CarbonImmutable $selected): array
    {
        $current = CarbonImmutable::now((string) config('app.timezone'))->startOfMonth();
        $months = [];

        for ($back = 0; $back < $this->retention->aiUsageMonths(); $back++) {
            $months[] = $current->subMonths($back)->format('Y-m');
        }

        $months[] = $selected->format('Y-m');
        $months = array_values(array_unique($months));
        rsort($months);

        return $months;
    }

    private function recordView(?User $admin, string $month): void
    {
        if ($admin === null) {
            return;
        }

        // Sem o scope de organização: o evento é de plataforma (organization_id NULL).
        $alreadyRecorded = AuditEvent::query()
            ->withoutGlobalScope('organization')
            ->where('event', 'admin.ai_usage_viewed')
            ->where('causer_id', $admin->getKey())
            ->where('properties->month', $month)
            ->where('created_at', '>=', now()->subMinutes(AdminUsageController::VIEW_DEDUP_MINUTES))
            ->exists();

        if (! $alreadyRecorded) {
            $this->audit->recordPlatform(
                'admin.ai_usage_viewed',
                $admin,
                'Consultou o consumo de IA por utilizador.',
                ['month' => $month],
            );
        }
    }
}
