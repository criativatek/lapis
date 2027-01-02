<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Requests\Learnings\SyncItemLearningsRequest;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\User;
use App\Services\Learnings\ItemLearningLinks;
use Illuminate\Http\JsonResponse;

/**
 * As aprendizagens de uma questão da grelha (o seletor da linha «Aprendizagens»). Metadado pedagógico,
 * como o «Conteúdo»: grava-se também com a correção concluída, e só o elemento anulado o recusa. Quem
 * pode lançar notas na turma pode associar (`assess`, no Form Request); observadores e sessões de
 * suporte técnico não escrevem. A questão tem de ser deste elemento: outra responde 404.
 *
 * Nunca altera o cálculo. Responde em JSON com as associações da questão, como ficaram.
 */
class InstrumentLearningLinkController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(private readonly ItemLearningLinks $links) {}

    public function update(SyncItemLearningsRequest $request, Instrument $instrument, string $item): JsonResponse
    {
        $this->refuseDuringImpersonation($request);
        abort_if(
            $instrument->status === InstrumentStatus::Cancelled,
            403,
            'Este elemento de avaliação está anulado — reverta a anulação antes de o editar.',
        );

        $question = $instrument->items()->where('ulid', $item)->first();
        abort_if($question === null, 404);

        /** @var User $user */
        $user = $request->user();
        /** @var array{entries: list<string>, seen_links?: list<string>, remove_links?: list<string>} $data */
        $data = $request->validated();

        $links = $this->links->sync($instrument, $question, $data['entries'], $data['seen_links'] ?? [], $data['remove_links'] ?? [], $user);

        return response()
            ->json(['links' => $links])
            ->header('Cache-Control', 'no-store, private');
    }
}
