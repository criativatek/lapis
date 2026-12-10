<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * O que ficou registado sobre UM aluno numa sessão de apoio (E13, EE09): a
 * presença e, opcionalmente, uma observação individual.
 *
 * A OBSERVAÇÃO É TEXTO ESCRITO SOBRE UMA CRIANÇA: guarda-se cifrada, descreve
 * funcionamento, estratégias e passos seguintes — nunca diagnósticos nem dados
 * de saúde — e nunca entra em notificações, emails, pesquisa, títulos de página
 * nem em contexto enviado à IA. `share_with_class_teachers` é um ato do autor,
 * por registo, desligado por omissão: só com ele ligado os professores da turma
 * do aluno a leem (D7).
 *
 * A APRECIAÇÃO (`appraisal`, decisão 4 do contributo 1) é qualitativa e opcional: uma lista
 * fechada e curta (SessionAppraisal). Segue as regras da fatia do aluno — o autor e quem
 * acompanha hoje o aluno leem-na; os professores da turma não.
 *
 * Uma linha daqui faz da sessão HISTÓRIA DO ACOMPANHAMENTO (a chave da sessão é
 * RESTRICT: não se apaga com a conta do autor).
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $timetable_activity_session_id
 * @property int $student_id
 * @property SessionPresence $presence
 * @property SessionAppraisal|null $appraisal
 * @property string|null $observation
 * @property bool $share_with_class_teachers
 */
#[Fillable(['timetable_activity_session_id', 'student_id', 'presence', 'observation', 'share_with_class_teachers'])]
class TimetableActivitySessionParticipant extends Model
{
    use BelongsToOrganization, HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    protected function casts(): array
    {
        return [
            'presence' => SessionPresence::class,
            'appraisal' => SessionAppraisal::class,
            'observation' => 'encrypted',
            'share_with_class_teachers' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<TimetableActivitySession, $this>
     */
    public function session(): BelongsTo
    {
        return $this->belongsTo(TimetableActivitySession::class, 'timetable_activity_session_id');
    }

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
