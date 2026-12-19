<?php

namespace App\Actions\Collaboration;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * O ENCERRAMENTO DE UMA CONTA na colaboração direta entre contas pessoais
 * (docs/colaboracao-entre-contas-pessoais.md, secção 7). Corre dentro da anonimização da conta
 * (AnonymiseClosedAccount), com ou sem a chave ligada — os dados podem existir de quando esteve.
 *
 *  - As relações em vigor TERMINAM (pela própria pessoa).
 *  - Os convites que ela enviou ou a que respondeu eliminam-se (os pendentes deixam de existir);
 *    os bloqueios que fez ou de que foi alvo também — já não há a quem se aplicarem.
 *  - Nos pedidos diretos, O TEXTO QUE ELA ESCREVEU é eliminado (a finalidade, as observações, as
 *    estratégias e a identificação do aluno, se foi ela a pedir; as notas dos eventos que
 *    escreveu) e fica o ESQUELETO: tipo, datas, estados, a sequência dos eventos. A outra parte
 *    fica com o que ela própria escreveu e lê «Conta encerrada» no lugar do nome.
 *  - As ligações locais dos pedidos que ela fez (0.260.0) eliminam-se.
 *  - As preferências eliminam-se.
 *
 * @return array<string, int> contagens, para o registo da anonimização (nunca texto)
 */
class ErasePersonalCollaboration
{
    /**
     * @return array<string, int>
     */
    public function for(User $user): array
    {
        $id = (int) $user->getKey();

        return DB::transaction(function () use ($id): array {
            $ended = DB::table('collaboration_relationships')
                ->whereNull('ended_at')
                ->where(fn ($query) => $query->where('user_one_id', $id)->orWhere('user_two_id', $id))
                ->update(['ended_at' => now(), 'ended_by' => $id, 'active_key' => null, 'updated_at' => now()]);

            // A relação guarda a ligação ao convite que a criou: apaga-se primeiro a ligação.
            $invitationIds = DB::table('collaboration_invitations')
                ->where('inviter_id', $id)->orWhere('invitee_id', $id)
                ->pluck('id')->all();

            if ($invitationIds !== []) {
                DB::table('collaboration_relationships')->whereIn('invitation_id', $invitationIds)->update(['invitation_id' => null]);
            }

            $invitations = DB::table('collaboration_invitations')->whereIn('id', $invitationIds)->delete();

            $blocks = DB::table('collaboration_blocks')->where('blocker_id', $id)->orWhere('blocked_id', $id)->delete();

            $texts = DB::table('direct_collaboration_requests')->where('requester_id', $id)->update([
                'student_label' => null,
                'purpose' => null,
                'observations' => null,
                'strategies_tried' => null,
                'kind_other' => null,
                'updated_at' => now(),
            ]);

            // A ligação local (0.260.0) dos pedidos que ela fez: só servia para os mostrar nos seus
            // contextos de origem, e só a ela.
            $links = DB::table('direct_collaboration_request_links')
                ->whereIn('direct_collaboration_request_id', DB::table('direct_collaboration_requests')->where('requester_id', $id)->select('id'))
                ->delete();

            $notes = DB::table('direct_collaboration_request_events')->where('actor_id', $id)->whereNotNull('note')->update(['note' => null]);

            DB::table('personal_collaboration_settings')->where('user_id', $id)->delete();

            return [
                'relationships_ended' => $ended,
                'invitations_deleted' => $invitations,
                'blocks_deleted' => $blocks,
                'request_texts_erased' => $texts,
                'request_links_deleted' => $links,
                'event_notes_erased' => $notes,
            ];
        });
    }
}
