<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LegalAcceptanceText;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O texto apresentado numa aceitação das condições de utilização, pelo seu hash, para quem tem a autorização PRÓPRIA
 * (`User::canViewLegalAcceptances`). O texto é o mesmo para todas as pessoas que o aceitaram: não diz nada sobre
 * ninguém, mas só se mostra a quem pode consultar o registo das aceitações. Nunca numa sessão de suporte.
 */
class AdminLegalAcceptanceController extends Controller
{
    public function text(Request $request, string $textHash, string $document): Response
    {
        $operator = $request->user();
        abort_unless($operator !== null && $operator->canViewLegalAcceptances(), 403);
        abort_if($request->hasSession() && $request->session()->has('impersonator_id'), 403);

        $text = LegalAcceptanceText::query()->where('text_hash', $textHash)->first();
        abort_if($text === null, 404);

        $content = $text->decoded();
        /** @var array<string, mixed>|null $stored */
        $stored = $content['documents'][$document] ?? null;
        abort_if($stored === null, 404);

        return Inertia::render('legal/Document', [
            'document' => [
                ...$stored,
                'intro' => __('Texto apresentado na aceitação :hash (versão :version).', ['hash' => substr($textHash, 0, 12), 'version' => preg_replace('/^(\d{4})-(\d{2})-(\d{2})$/', '$3/$2/$1', (string) ($stored['effective_from'] ?? ''))]).' '.((string) ($stored['intro'] ?? '')),
                'related' => [],
                'upcoming' => null,
                'preview' => false,
            ],
            'controller' => $content['controller'],
        ]);
    }
}
