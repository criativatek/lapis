<?php

namespace App\Actions\Accompaniments;

use App\Models\Accompaniment;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Termina acompanhamentos. Nunca apaga: preenche `ended_at`/`ended_by`, fecha
 * `ends_on` (hoje, ou o início se ainda não começou) e deixa a história (D8). O
 * acesso do profissional ao aluno cai no pedido seguinte — não há cache.
 *
 * Os acompanhamentos de quem sai da organização, ou de uma conta que se
 * encerra, terminam por aqui (`forProfessional`), nunca se apagam: a autoria
 * fica.
 */
class EndAccompaniment
{
    public function __construct(protected AuditLog $audit) {}

    public function end(Accompaniment $accompaniment, ?User $by, string $reason = 'ended'): Accompaniment
    {
        if ($accompaniment->ended_at !== null) {
            return $accompaniment;
        }

        return DB::transaction(function () use ($accompaniment, $by, $reason): Accompaniment {
            // HOJE NA ORGANIZAÇÃO (Organization::today), comparado como datas.
            $today = Carbon::parse(Accompaniment::todayFor((int) $accompaniment->organization_id)->toDateString());
            $endsOn = $accompaniment->starts_on->toDateString() > $today->toDateString() ? $accompaniment->starts_on : $today;

            if ($accompaniment->ends_on !== null && $accompaniment->ends_on->toDateString() < $endsOn->toDateString()) {
                $endsOn = $accompaniment->ends_on;
            }

            $accompaniment->forceFill([
                'ends_on' => $endsOn,
                'ended_at' => now(),
                'ended_by' => $by?->getKey(),
            ])->save();

            $properties = ['reason' => $reason, 'professional_id' => $accompaniment->user_id, 'student_id' => $accompaniment->student_id];

            if ($by !== null) {
                $this->audit->record('accompaniment.ended', $accompaniment, causer: $by, summary: __('Acompanhamento terminado.'), properties: $properties);
            } else {
                $this->audit->recordWithoutCauser('accompaniment.ended', $accompaniment, summary: __('Acompanhamento terminado.'), properties: $properties);
            }

            return $accompaniment;
        });
    }

    /**
     * Todos os acompanhamentos ainda por terminar de um profissional na
     * organização corrente (o chamador já resolveu o tenant).
     *
     * @return int quantos terminaram
     */
    public function forProfessional(User $professional, ?User $by, string $reason): int
    {
        $count = 0;

        Accompaniment::query()
            ->notEnded()
            ->where('user_id', $professional->getKey())
            ->get()
            ->each(function (Accompaniment $accompaniment) use ($by, $reason, &$count): void {
                $this->end($accompaniment, $by, $reason);
                $count++;
            });

        return $count;
    }
}
