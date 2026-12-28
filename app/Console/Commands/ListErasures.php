<?php

namespace App\Console\Commands;

use App\Actions\Privacy\DeleteStudentFromUnit;
use App\Actions\Privacy\EraseStudentIdentification;
use App\Actions\Privacy\RunStudentErasure;
use App\Models\AuditEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * A lista de apagamentos a reaplicar depois de um restauro, tirada da auditoria da base ATUAL (só
 * leitura). Sai no formato de `lapis:erasures-reapply`.
 *
 * Lê a auditoria de todas as organizações de propósito (é suporte da plataforma, para a perda da base):
 * só saem ids, ulids e datas.
 */
class ListErasures extends Command
{
    protected $signature = 'lapis:erasures-list
        {since : Data (AAAA-MM-DD), incluída; use a data da cópia menos um dia}
        {--organization= : Só uma organização}';

    protected $description = 'Lista, a partir da auditoria, os apagamentos a reaplicar depois de um restauro';

    public function handle(): int
    {
        $since = Carbon::createFromFormat('!Y-m-d', (string) $this->argument('since'));
        if ($since === null) {
            $this->error('Data inválida: use AAAA-MM-DD.');

            return self::FAILURE;
        }

        $events = AuditEvent::query()
            ->withoutGlobalScope('organization')
            ->whereIn('event', [EraseStudentIdentification::EVENT, DeleteStudentFromUnit::EVENT, 'higher_education.student_corrected', 'privacy.student_rectified', 'account.closure_executed'])
            ->where('created_at', '>=', $since)
            ->when($this->option('organization') !== null, fn ($query) => $query->where('organization_id', (int) $this->option('organization')))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $operations = [];
        $manual = [];
        foreach ($events as $event) {
            $row = [
                'organization' => $event->organization_id,
                'student' => $event->subject_ulid,
                'ref' => $event->properties['register_ref'] ?? null,
                'at' => $event->created_at->toIso8601String(),
            ];
            match ($event->event) {
                EraseStudentIdentification::EVENT => $operations[] = ['type' => RunStudentErasure::IDENTITY] + $row,
                DeleteStudentFromUnit::EVENT => $operations[] = ['type' => RunStudentErasure::UNIT, 'unit' => $event->properties['class_ulid'] ?? null] + $row,
                // A auditoria não guarda o valor novo, e um encerramento não se reaplica por esta via.
                default => $manual[] = ['event' => $event->event, 'organization' => $event->organization_id, 'student' => $event->subject_ulid, 'at' => $row['at']],
            };
        }

        $this->line((string) json_encode(['operations' => $operations, 'manual' => $manual], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
