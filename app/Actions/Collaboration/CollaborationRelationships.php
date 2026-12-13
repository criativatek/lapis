<?php

namespace App\Actions\Collaboration;

use App\Models\CollaborationBlock;
use App\Models\CollaborationRelationship;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/**
 * O termo e o bloqueio (docs/colaboracao-entre-contas-pessoais.md, secção 2).
 *
 * TERMINAR: qualquer das partes, a qualquer momento, sem motivo. Impede pedidos novos; os
 * pedidos existentes ficam como história das duas partes (só «retirar» e «cancelar o
 * compromisso» continuam possíveis, para que nada fique preso).
 *
 * BLOQUEAR: imediato e silencioso. Termina a relação em vigor (se houver), os convites dessa
 * pessoa deixam de aparecer e nenhuma relação nova se cria entre as duas.
 */
class CollaborationRelationships
{
    public function __construct(private readonly AuditLog $audit) {}

    public function end(CollaborationRelationship $relationship, User $by): void
    {
        DB::transaction(function () use ($relationship, $by): void {
            /** @var CollaborationRelationship $locked */
            $locked = CollaborationRelationship::query()->whereKey($relationship->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->involves($by)) {
                abort(404);
            }

            if (! $locked->isActive()) {
                return;
            }

            $locked->forceFill(['ended_at' => now(), 'ended_by' => $by->getKey(), 'active_key' => null])->save();

            $this->audit->recordPlatform('collaboration_relationship.ended', $by, (string) __('Relação de colaboração terminada.'), [
                'relationship_id' => $locked->getKey(),
            ]);
        });
    }

    public function block(User $blocker, int $blockedId): CollaborationBlock
    {
        return DB::transaction(function () use ($blocker, $blockedId): CollaborationBlock {
            $relationship = CollaborationRelationship::activeBetween((int) $blocker->getKey(), $blockedId);

            if ($relationship !== null) {
                $this->end($relationship, $blocker);
            }

            /** @var CollaborationBlock $block */
            $block = CollaborationBlock::query()->firstOrCreate(['blocker_id' => $blocker->getKey(), 'blocked_id' => $blockedId]);

            $this->audit->recordPlatform('collaboration.blocked', $blocker, (string) __('Pessoa bloqueada na colaboração.'), [
                'block_id' => $block->getKey(),
            ]);

            return $block;
        });
    }

    public function unblock(CollaborationBlock $block, User $by): void
    {
        if ((int) $block->blocker_id !== (int) $by->getKey()) {
            abort(404);
        }

        $id = $block->getKey();
        $block->delete();

        $this->audit->recordPlatform('collaboration.unblocked', $by, (string) __('Bloqueio retirado na colaboração.'), [
            'block_id' => $id,
        ]);
    }
}
