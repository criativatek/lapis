<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Admin\RecordFeatureFollowup;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateFeatureFollowupRequest;
use App\Models\AuditEvent;
use App\Models\FeatureFollowup;
use App\Models\User;
use App\Support\FeatureCatalog\FeatureCatalog;
use App\Support\FeatureCatalog\FeatureOverview;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin > Funcionalidades — o catálogo com o estado efetivo de cada uma.
 *
 * CONSULTA E ACOMPANHAMENTO, NADA MAIS: não há aqui nenhum interruptor. Ligar, conceder ou mudar
 * faz-se nas páginas que já existem (a ficha liga a elas) ou no servidor. A única escrita é o
 * acompanhamento manual. A fronteira de acesso é o middleware `platform-admin`.
 */
class AdminFeatureController extends Controller
{
    use RefusesDuringImpersonation;

    private const FILTERS = ['q', 'view', 'area', 'state', 'version', 'plan', 'owner', 'priority', 'reason', 'review', 'sort', 'direction'];

    // `FeatureOverview` entra por método, e não no construtor: guarda o que leu, e a instância do
    // controlador pode sobreviver a um pedido.
    public function index(Request $request, FeatureOverview $overview): Response
    {
        $filters = $this->filters($request);

        return Inertia::render('admin/features/Index', [
            'rows' => $overview->filtered($filters),
            'indicators' => $overview->indicators(),
            'options' => $overview->options(),
            'filters' => (object) array_filter($filters, fn (string $value): bool => $value !== ''),
            'version' => (string) config('app.version'),
        ]);
    }

    public function show(FeatureOverview $overview, string $feature): Response
    {
        $detail = $overview->detail($feature);
        abort_if($detail === null, 404);

        return Inertia::render('admin/features/Show', [
            'feature' => $detail,
            'options' => $overview->options(),
            'history' => $this->history($feature),
            'version' => (string) config('app.version'),
        ]);
    }

    public function update(UpdateFeatureFollowupRequest $request, FeatureCatalog $catalog, RecordFeatureFollowup $record, string $feature): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        abort_if($catalog->find($feature) === null
            && ! FeatureFollowup::query()->where('feature_id', $feature)->whereNotNull('name')->exists(), 404);

        /** @var User $author */
        $author = $request->user();
        $record->handle($feature, $request->validated(), $author);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Acompanhamento guardado.']);

        return back();
    }

    public function export(Request $request, FeatureOverview $overview): StreamedResponse
    {
        $rows = $overview->filtered($this->filters($request));
        $planNames = collect($overview->options()['plans'])->pluck('label', 'value');

        return response()->streamDownload(function () use ($rows, $planNames): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            // BOM para o Excel ler os acentos; `;` é o separador de um Excel em português.
            fwrite($handle, "\u{FEFF}");
            $line = fn (array $fields): mixed => fputcsv($handle, array_map($this->cell(...), $fields), separator: ';', escape: '');

            $line(['Funcionalidade', 'Área', 'Estado', 'Explicação', 'Desenvolvimento', 'Versão', 'Planos', 'Situação', 'Responsável', 'Prioridade', 'Próximo passo', 'Reapreciação', 'Motivo', 'Justificação', 'Incoerências']);

            foreach ($rows as $row) {
                $followup = $row['followup'];

                $line([
                    $row['name'], $row['area'], $row['state_label'], $row['explanation'], $row['development_label'], $row['version'] ?? '',
                    implode(', ', array_map(fn (string $key): string => (string) ($planNames[$key] ?? $key), $row['plans'] ?? [])),
                    FeatureFollowup::DECISIONS[$followup['decision_state'] ?? 'none'] ?? '',
                    $followup['owner_label'] ?? '',
                    FeatureFollowup::PRIORITIES[$followup['priority'] ?? ''] ?? '',
                    $followup['next_step'] ?? '',
                    $followup['review_on'] ?? '',
                    FeatureFollowup::REASONS[$followup['reason_category'] ?? ''] ?? '',
                    $followup['reason'] ?? '',
                    implode(' | ', $row['incoherences']),
                ]);
            }

            fclose($handle);
        }, 'Lapispro-funcionalidades-'.CarbonImmutable::now('Europe/Lisbon')->format('Y-m-d').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /** @return array<string, string> */
    private function filters(Request $request): array
    {
        $filters = [];

        foreach (self::FILTERS as $key) {
            $value = $request->query($key);
            $filters[$key] = is_string($value) ? mb_substr($value, 0, 120) : '';
        }

        return $filters;
    }

    /**
     * As alterações ao acompanhamento desta funcionalidade, da mais recente para a mais antiga.
     * São linhas da plataforma (sem organização), por isso o âmbito de organização não se aplica.
     *
     * @return list<array{at: string, author: string|null, by_command: bool, version: string|null, changes: list<array{field: string, before: string|null, after: string|null}>}>
     */
    private function history(string $feature): array
    {
        $events = AuditEvent::query()
            ->withoutGlobalScope('organization')
            ->whereNull('organization_id')
            ->where('event', 'admin.feature_followup_updated')
            ->where('properties->feature', $feature)
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        $authors = User::query()->whereKey($events->pluck('causer_id')->filter()->unique()->values()->all())->pluck('name', 'id');
        $labels = [
            'name' => ['Nome', []],
            'area' => ['Área', []],
            'description' => ['Descrição', []],
            'development' => ['Desenvolvimento', FeatureCatalog::DEVELOPMENT],
            'decision_state' => ['Situação', FeatureFollowup::DECISIONS],
            'reason_category' => ['Tipo de motivo', FeatureFollowup::REASONS],
            'reason' => ['Justificação', []],
            'priority' => ['Prioridade', FeatureFollowup::PRIORITIES],
            'next_step' => ['Próximo passo', []],
            'review_on' => ['Reapreciação', []],
        ];

        return array_values($events->map(function (AuditEvent $event) use ($authors, $labels): array {
            $changes = [];

            foreach ((array) ($event->properties['after'] ?? []) as $field => $after) {
                [$label, $values] = $labels[$field] ?? [$field, []];
                $before = $event->properties['before'][$field] ?? null;
                $changes[] = ['field' => $label, 'before' => $values[$before] ?? $before, 'after' => $values[$after] ?? $after];
            }

            if (($event->properties['notes_changed'] ?? false) === true) {
                $changes[] = ['field' => 'Notas', 'before' => null, 'after' => null];
            }

            if (($event->properties['owner_changed'] ?? false) === true) {
                $changes[] = ['field' => 'Responsável', 'before' => null, 'after' => null];
            }

            return [
                'at' => $event->created_at->toIso8601String(),
                'author' => $authors[$event->causer_id] ?? null,
                'by_command' => ($event->properties['by_command'] ?? false) === true,
                'version' => $event->properties['version'] ?? null,
                'changes' => $changes,
            ];
        })->all());
    }

    /**
     * O texto manual é livre e o ficheiro abre numa folha de cálculo: o que começasse como fórmula
     * fica marcado como texto, também a seguir a um separador.
     */
    private function cell(string $value): string
    {
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);

        return (string) preg_replace('/(^|[;,])(\s*)([=+\-@＝＋－＠])/u', "$1$2'$3", $value);
    }
}
