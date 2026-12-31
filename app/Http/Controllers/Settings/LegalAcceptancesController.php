<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\LegalAcceptance;
use App\Models\User;
use App\Support\Legal\LegalAcceptanceHistory;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configurações › Perfil › «Condições aceites»: o histórico das aceitações desta pessoa e o texto exato que aceitou,
 * documento a documento, para consultar, guardar e imprimir. Só a própria pessoa; numa sessão de suporte é recusado
 * (EnforceSupportSessionAccountBoundaries), como a exportação.
 */
class LegalAcceptancesController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('settings/LegalAcceptances', LegalAcceptanceHistory::for($user));
    }

    /** «2027-01-08» → «08/01/2027». */
    private static function shortDate(string $iso): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $parts) === 1 ? "{$parts[3]}/{$parts[2]}/{$parts[1]}" : $iso;
    }

    /** O texto aceite de um documento: os Termos (com a declaração), o Acordo ou a Política, tal como foram apresentados. */
    public function show(Request $request, LegalAcceptance $legalAcceptance, string $document): Response
    {
        /** @var User $user */
        $user = $request->user();

        // De outra pessoa é como se não existisse.
        abort_unless($legalAcceptance->user_id === $user->getKey(), 404);
        abort_unless(in_array($document, ['terms', 'processing', 'privacy', 'subprocessors'], true), 404);

        $text = $legalAcceptance->text;
        abort_if($text === null, 404);

        $content = $text->decoded();
        /** @var array<string, mixed>|null $stored */
        $stored = $content['documents'][$document] ?? null;
        abort_if($stored === null, 404);

        $timezone = (string) config('app.timezone');

        return Inertia::render('legal/Document', [
            'document' => [
                ...$stored,
                // «Aceite em …»: a data da aceitação, não a de uma vigência.
                'effective_from' => $legalAcceptance->accepted_at->setTimezone($timezone)->toDateString(),
                'accepted_copy' => true,
                'intro' => __('É o texto que aceitou, tal como lhe foi apresentado (versão de :version).', ['version' => self::shortDate((string) ($stored['effective_from'] ?? ''))]).' '.((string) ($stored['intro'] ?? '')),
                // As ligações «Ver também» levariam às versões atuais, não às aceites: os outros documentos aceites
                // estão na página «Condições aceites».
                'related' => [],
                'upcoming' => null,
                'preview' => false,
            ],
            // A identidade do responsável tal como estava no texto aceite.
            'controller' => $content['controller'],
        ]);
    }
}
