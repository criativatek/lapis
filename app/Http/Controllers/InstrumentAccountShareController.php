<?php

namespace App\Http\Controllers;

use App\Actions\Sharing\CrossAccountShares;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\Instrument;
use App\Models\User;
use App\Support\Sharing\CrossAccountSharePresenter;
use App\Support\Sharing\InstrumentShareSnapshot;
use App\Support\Sharing\MaterialSharing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * «Partilhar com outro utilizador do Lapispro» na página de um elemento de avaliação
 * (docs/partilha-de-materiais-entre-contas.md): pré-visualizar o que a pessoa vai receber, e
 * enviar.
 *
 * Partilha quem pode partilhar a estrutura do elemento (SchoolClassPolicy::shareStructure), com
 * `collaboration_initiate` na organização atual (na rota), o email confirmado e a chave ligada.
 * Uma sessão de suporte não partilha: ficaria em nome da pessoa.
 *
 * A RESPOSTA AO ENVIO É SEMPRE A MESMA, exista ou não uma conta com o endereço.
 */
class InstrumentAccountShareController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        private readonly CrossAccountShares $shares,
        private readonly InstrumentShareSnapshot $snapshots,
        private readonly CrossAccountSharePresenter $presenter,
        private readonly MaterialSharing $sharing,
    ) {}

    /**
     * O que a pessoa vai receber, exatamente como o vai ler, os avisos não bloqueantes (também sobre a
     * mensagem) e o hash da fotografia, que o envio tem de trazer de volta. Por POST: a mensagem não vai
     * no URL nem nos registos. Texto do professor: não fica em cache.
     */
    public function preview(Request $request, Instrument $instrument): JsonResponse
    {
        $this->authorizeSharing($request, $instrument);

        $validated = $request->validate([
            'message' => ['nullable', 'string', 'max:2000'],
            'email' => ['nullable', 'string', 'email:rfc', 'max:254'],
        ], [
            'email.email' => __('Indique um endereço de e-mail válido.'),
        ]);

        // A repetição, o limite diário e o intervalo depois de retirar dizem-se já aqui, não só no envio.
        if (is_string($validated['email'] ?? null) && $validated['email'] !== '') {
            $this->shares->assertMaySend($this->user($request), $instrument, $validated['email']);
        }

        $snapshot = $this->snapshots->take($instrument);

        return response()->json([
            'content' => $this->presenter->content($snapshot),
            'warnings' => $this->snapshots->warnings($instrument, $snapshot, $validated['message'] ?? null),
            'snapshot_hash' => InstrumentShareSnapshot::hash($snapshot),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, Instrument $instrument): RedirectResponse
    {
        $this->authorizeSharing($request, $instrument);

        $validated = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'message' => ['nullable', 'string', 'max:2000'],
            // O hash da fotografia que a pré-visualização mostrou: envia-se só o que foi visto.
            'snapshot_hash' => ['required', 'string', 'size:64'],
        ], [
            'snapshot_hash.required' => __('Pré-visualize antes de enviar.'),
            'snapshot_hash.size' => __('Pré-visualize antes de enviar.'),
            'email.required' => __('Indique o endereço de e-mail da pessoa.'),
            'email.email' => __('Indique um endereço de e-mail válido.'),
        ]);

        $this->shares->send($this->user($request), $instrument, (string) $validated['email'], $validated['message'] ?? null, (string) $validated['snapshot_hash']);

        // Com os convites ligados a frase pede que se avise a pessoa: fica até ser fechada.
        Inertia::flash('toast', ['type' => 'success', 'message' => self::sentMessage()]
            + (MaterialSharing::invitationsEnabled() ? ['persistent' => true] : []));

        return back();
    }

    /**
     * Retirar uma partilha deste elemento, a partir do diálogo «Partilhar» da página do elemento. É
     * `material-sharing.revoke` (o mesmo efeito, a mesma autorização: só quem enviou, em qualquer plano
     * e estado da conta, nunca numa sessão de suporte), debaixo de `/instruments/{instrument}/`: a
     * guarda de saída da grelha reconhece-o assim como um pedido da própria página (Grid.vue,
     * `isOwnGridRequest`) e não o trava à espera de si próprio na fila de gravações.
     */
    public function revoke(Request $request, Instrument $instrument, string $share): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->user($request);

        $record = $this->shares->sentBy($user)
            ->where('ulid', $share)
            ->where('source_organization_id', $instrument->organization_id)
            ->where('source_material_id', $instrument->getKey())
            ->first();
        abort_if($record === null, 404);

        $this->shares->revoke($record, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Partilha retirada. As cópias que a pessoa já fez continuam a ser dela.')]);

        return back();
    }

    /**
     * A mesma frase para todos os endereços: com conta, sem conta, por confirmar, sem receber convites
     * ou bloqueados. Diz as condições em geral, nunca se este endereço as cumpre. A partilha aparece
     * primeiro em «Convites»; só depois de aceite passa a «Partilhados comigo». Com os convites a quem não
     * tem conta ligados, uma frase mais curta, igual para todos, que diz que essa pessoa PODE receber um
     * convite — nunca se o recebe (pode ter pedido para não os receber, ou um limite travou).
     */
    public static function sentMessage(): string
    {
        if (MaterialSharing::invitationsEnabled()) {
            // A data é a da validade, igual para todos os endereços: não diz nada sobre este.
            $until = now()->addDays(MaterialSharing::limits()['pending_days'])->timezone('Europe/Lisbon')->format('d/m/Y');

            return (string) __('Enviado. A pessoa pode ver a partilha na conta desse endereço; se não a tiver, pode receber um convite. Avise-a também: se criar conta com este endereço e o confirmar até :date, a partilha aparece-lhe.', ['date' => $until]);
        }

        return (string) __('Enviado. Se o endereço for de uma conta do Lapispro com o e-mail confirmado e a pessoa receber convites, vê a partilha em «Colaboração › Materiais», no separador «Convites».');
    }

    private function authorizeSharing(Request $request, Instrument $instrument): void
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('shareStructure', $instrument->schoolClass);
        abort_unless($this->sharing->mayInitiate($this->user($request)), 403);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
