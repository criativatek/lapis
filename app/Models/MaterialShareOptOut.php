<?php

namespace App\Models;

use App\Support\Sharing\MaterialSharing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Um endereço que pediu para não voltar a receber convites de partilha de materiais
 * (docs/partilha-de-materiais-entre-contas.md). SÓ O ÍNDICE CEGO DO ENDEREÇO CANÓNICO
 * (`MaterialSharing::invitationAddressHash`): nunca o endereço. Sem prazo automático de eliminação.
 * Escrevem-no MaterialShareInvitations (a recusa pelo convite) e `lapis:material-share-opt-out` (o
 * contacto de privacidade).
 *
 * @property int $id
 * @property string $address_hash
 * @property Carbon|null $created_at
 */
class MaterialShareOptOut extends Model
{
    public const UPDATED_AT = null;

    protected $casts = ['created_at' => 'datetime'];

    /** Este endereço pediu para não receber convites. */
    public static function covers(string $email): bool
    {
        return self::query()->where('address_hash', MaterialSharing::invitationAddressHash($email))->exists();
    }
}
