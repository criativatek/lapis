<?php

namespace App\Actions\Accounts;

use App\Models\AccountClosureIncident;

/**
 * O resultado de uma tentativa de concluir o encerramento de uma conta (`AttemptAccountClosure`).
 *
 * - `done`: o encerramento foi concluído (e, se estava pendente, a pendência ficou resolvida);
 * - `deferred`: um ficheiro não saiu; o encerramento fica pendente e a conta continua bloqueada;
 * - `busy`: já havia uma tentativa em curso para esta conta, e esta não fez nada;
 * - `not_due`: a conta deixou de estar devida (já encerrada, ou o pedido mudou) e nada se fez;
 * - `stale`: o Backoffice pediu a tentativa sobre um estado que mudou entretanto, e nada se fez.
 */
final readonly class ClosureAttemptOutcome
{
    public const DONE = 'done';

    public const DEFERRED = 'deferred';

    public const BUSY = 'busy';

    public const NOT_DUE = 'not_due';

    /** O estado mudou desde o que o operador tinha à vista: nada se fez. */
    public const STALE = 'stale';

    /**
     * @param  array<string, int>  $removed
     */
    public function __construct(
        public string $status,
        public array $removed = [],
        public ?ClosureFilesRemain $remaining = null,
        public ?AccountClosureIncident $incident = null,
    ) {}
}
