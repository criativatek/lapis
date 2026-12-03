<?php

namespace Tests\Feature\Audit\Concerns;

use App\Models\AuditEvent;
use Illuminate\Database\Eloquent\Collection;

/**
 * Leitura da auditoria SEM o scope de organização, para os testes poderem afirmar
 * em que organização (ou na plataforma) cada linha ficou.
 */
trait ReadsAuditTrail
{
    /** @return Collection<int, AuditEvent> */
    protected function auditEvents(string $event): Collection
    {
        return AuditEvent::withoutGlobalScope('organization')->where('event', $event)->orderBy('id')->get();
    }

    protected function auditEvent(string $event): AuditEvent
    {
        $rows = $this->auditEvents($event);

        $this->assertCount(1, $rows, "Esperava exatamente um evento {$event}.");

        return $rows->first();
    }

    protected function assertNoAuditEvent(string $event): void
    {
        $this->assertCount(0, $this->auditEvents($event), "Não devia existir nenhum evento {$event}.");
    }

    /**
     * A linha inteira (resumo + propriedades) não contém nenhum dos textos
     * proibidos — a asserção negativa que prova a minimização.
     *
     * @param  list<string>  $forbidden
     */
    protected function assertAuditRowHasNone(AuditEvent $row, array $forbidden): void
    {
        $blob = json_encode([$row->summary, $row->properties], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        foreach ($forbidden as $text) {
            $this->assertStringNotContainsString($text, (string) $blob);
        }
    }
}
