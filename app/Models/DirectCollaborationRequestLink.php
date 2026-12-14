<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A LIGAÇÃO LOCAL de um pedido direto entre contas pessoais ao contexto de onde partiu
 * (0.260.0; docs/colaboracao-entre-contas-pessoais.md, secção 3, ponto 2 e «Integração nos
 * contextos (0.260.0)»; docs/domain-model.md §10.23): o aluno e, se houver, a medida e o
 * elemento de avaliação.
 *
 * VIVE NA ORGANIZAÇÃO DE QUEM PEDE (âmbito global por organização) e só quem pede a lê, nessa
 * organização. O envelope (`DirectCollaborationRequest`) não tem chave para ela nem para nada de
 * nenhuma organização: quem recebe nunca chega aqui, nem a nenhum registo da outra conta.
 *
 * Serve só para mostrar a quem pede, nos contextos de origem (a ficha e a «Evolução do aluno», a
 * medida, o aviso de adaptações do elemento), o estado dos pedidos que fez. Não viaja na
 * exportação, como as ligações dos pedidos internos a uma medida ou a um elemento.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $direct_collaboration_request_id
 * @property int $student_id
 * @property int|null $intervention_id
 * @property int|null $instrument_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class DirectCollaborationRequestLink extends Model
{
    use BelongsToOrganization;

    /**
     * @return BelongsTo<DirectCollaborationRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(DirectCollaborationRequest::class, 'direct_collaboration_request_id');
    }

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * @return BelongsTo<Intervention, $this>
     */
    public function intervention(): BelongsTo
    {
        return $this->belongsTo(Intervention::class);
    }

    /**
     * @return BelongsTo<Instrument, $this>
     */
    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }
}
