<?php

namespace App\Services\Audit;

use App\Models\AuditEvent;
use App\Models\User;
use App\Support\Audit\PlatformAuthorship;
use App\Support\InternalDemo\InternalDemoSession;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Records the audit trail (§22.4). Callers name a namespaced event (e.g.
 * `classification.confirmed`) and hand the affected record; this stamps the
 * causer, the tenant and the moment. The full set of mandatory events (§22.5) is
 * emitted from the services that own each action, not from a model observer, so
 * the trail carries intent (a reason, the before/after) rather than a raw diff.
 */
class AuditLog
{
    /**
     * `audit_events.summary` tem 255 caracteres, e um resumo que leve um motivo
     * escrito por uma pessoa (que pode ter, ele próprio, 255) passava disso e
     * fazia falhar, em MySQL estrito, a operação inteira que se queria registar.
     * Corta-se o resumo, nunca o facto: o que chama guarda o texto integral em
     * `properties`.
     */
    public static function fitSummary(?string $summary): ?string
    {
        return $summary === null ? null : Str::limit($summary, 254, '…');
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    public function record(
        string $event,
        ?Model $subject = null,
        ?User $causer = null,
        ?string $summary = null,
        array $properties = [],
    ): AuditEvent {
        if ($causer === null) {
            $causer = $this->resolveCauser($properties);
        } else {
            $causer = $this->attributeToImpersonator($causer, $properties);
        }

        // Numa sessão de demonstração (conta interna, dados fictícios), cada ação leva a sessão em que
        // foi feita: o rasto liga-a ao administrador que a abriu (`admin.demo_session_started`).
        if (($demoSessionId = InternalDemoSession::currentId()) !== null) {
            $properties['demo_session_id'] = $demoSessionId;
        }

        // Nos eventos que tanto o cliente como a plataforma executam, fica escrito
        // de que lado veio este (ver `PlatformAuthorship`).
        if (PlatformAuthorship::isShared($event)) {
            $properties[PlatformAuthorship::MARK] ??= PlatformAuthorship::actsForPlatform($causer);
        }

        return AuditEvent::create([
            'causer_id' => $causer?->getKey(),
            'event' => $event,
            'subject_type' => $subject === null ? null : class_basename($subject),
            'subject_id' => $subject?->getKey(),
            'subject_ulid' => $this->ulidOf($subject),
            'summary' => self::fitSummary($summary),
            'properties' => $properties === [] ? null : $properties,
            'created_at' => now(),
        ]);
    }

    /**
     * Um acto DA ORGANIZAÇÃO cuja origem não é um utilizador autenticado: o
     * aluno que preenche a autoavaliação na ligação pública, por exemplo.
     *
     * NUNCA CONSULTA `auth()` NEM A SESSÃO DE IMPERSONAÇÃO. Um professor com
     * sessão iniciada no mesmo navegador não é quem praticou o acto, e uma
     * impersonação a decorrer também não: a ausência de causador é uma
     * decisão declarada, não um acidente de não haver sessão. A linha fica na
     * organização corrente (o tenant resolvido pelo chamador).
     *
     * @param  array<string, mixed>  $properties  Só ids, contagens e vocabulário
     *                                            fechado; nunca texto escrito por uma pessoa.
     */
    public function recordWithoutCauser(
        string $event,
        ?Model $subject = null,
        ?string $summary = null,
        array $properties = [],
    ): AuditEvent {
        return AuditEvent::create([
            'causer_id' => null,
            'event' => $event,
            'subject_type' => $subject === null ? null : class_basename($subject),
            'subject_id' => $subject?->getKey(),
            'subject_ulid' => $this->ulidOf($subject),
            'summary' => self::fitSummary($summary),
            'properties' => $properties === [] ? null : $properties,
            'created_at' => now(),
        ]);
    }

    /**
     * ADR-0014: durante o acesso técnico, o ator real é o administrador. Um
     * chamador que passa `$this->user()` como causer (o professor representado)
     * seria gravado em nome do professor e sem marca; aqui é tratado exatamente
     * como o caminho implícito. Um causer que seja OUTRA pessoa, ou a ausência
     * de impersonação, deixa tudo como está.
     *
     * @param  array<string, mixed>  $properties
     */
    protected function attributeToImpersonator(User $causer, array &$properties): User
    {
        $impersonatorId = session('impersonator_id');

        if ($impersonatorId === null) {
            return $causer;
        }

        $currentUserId = auth()->id();

        if ($currentUserId === null
            || (int) $currentUserId === (int) $impersonatorId
            || (int) $causer->getKey() !== (int) $currentUserId) {
            return $causer;
        }

        $impersonator = User::query()->whereKey($impersonatorId)->first();

        if ($impersonator === null) {
            return $causer;
        }

        $properties['acting_as_user_id'] ??= $currentUserId;

        return $impersonator;
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    protected function resolveCauser(array &$properties): ?User
    {
        $impersonatorId = session('impersonator_id');

        if ($impersonatorId !== null) {
            $currentUserId = auth()->id();

            if ($currentUserId !== null && (int) $currentUserId !== (int) $impersonatorId) {
                $properties['acting_as_user_id'] = $currentUserId;
            }

            return User::query()->whereKey($impersonatorId)->first();
        }

        return auth()->user();
    }

    /**
     * An event that belongs to the PLATFORM rather than to any organization.
     *
     * FOR THE BACKOFFICE, AND ONLY FOR IT. Turning the AI engine on, changing
     * the model, replacing the credential — these are acts of the SaaS operator
     * that affect every tenant and belong to none (§9 of the AI Core brief).
     * Filing them under whichever organization the acting admin happens to own
     * would put a platform-wide decision inside one teacher's audit log, where
     * its owner can read it and where it is simply not true.
     *
     * `forceFill`, NOT `create`, AND THAT IS THE POINT. `organization_id` is
     * deliberately absent from `AuditEvent`'s `#[Fillable]` list: a model that
     * accepted a tenant id by mass assignment is a model that can be made to
     * write into another tenant. Setting it explicitly here means the ONE place
     * that may write a tenant-less audit row is this method, and it is greppable.
     *
     * The row is invisible to every tenant query for free — `BelongsToOrganization`
     * scopes to `organization_id = <id>`, and NULL is never equal to a number.
     *
     * NO SUBJECT. There is no model to point at: the platform settings row is a
     * singleton nobody navigates to, and pointing at it would say less than the
     * event name already does.
     *
     * @param  array<string, mixed>  $properties
     */
    public function recordPlatform(
        string $event,
        ?User $causer = null,
        ?string $summary = null,
        array $properties = [],
    ): AuditEvent {
        $causer ??= auth()->user();

        $row = new AuditEvent;

        $row->forceFill([
            'organization_id' => null,
            'causer_id' => $causer?->getKey(),
            'event' => $event,
            'summary' => self::fitSummary($summary),
            'properties' => $properties === [] ? null : $properties,
            'created_at' => now(),
        ]);

        $row->save();

        return $row;
    }

    /**
     * Um acto da plataforma que NÃO fica ligado a ninguém — nem a um utilizador,
     * nem a uma organização.
     *
     * NÃO TEM PARÂMETRO DE CAUSER, e a ausência é a assinatura. `recordPlatform()`
     * faz `$causer ??= auth()->user()`, por isso «sem causer» acontece lá por
     * acidente: basta não haver sessão. Aqui é impossível passar um, e por isso
     * a ausência é uma DECISÃO declarada em vez de um efeito colateral — a mesma
     * distinção que `CommercialCondition` faz entre NULL e `Other`.
     *
     * PARA QUE SERVE, hoje: a criação de um pedido de suporte, tanto de um
     * visitante como de um utilizador com sessão iniciada (ADR-0011 §10).
     * Perder o autor de um acto que o tem parece estranho, e é deliberado: um
     * evento de auditoria é imutável, e um evento imutável que aponta para o
     * utilizador e para a organização é um identificador que a anonimização dos
     * 24 meses não conseguiria apagar. A escolha é entre saber quem abriu um
     * pedido em 2026 e conseguir cumprir a promessa de o anonimizar em 2028.
     *
     * NÃO É PARA OS ACTOS DO OPERADOR. Responder, mudar estado, resolver,
     * aplicar e libertar um hold são responsabilidade de quem os pratica e
     * mantêm `causer_id` por `recordPlatform()`.
     *
     * @param  array<string, mixed>  $properties  Fechadas por construção: chaves
     *                                            conhecidas e valores de vocabulário. Nunca texto
     *                                            escrito por uma pessoa.
     */
    public function recordPlatformWithoutCauser(
        string $event,
        ?string $summary = null,
        array $properties = [],
    ): AuditEvent {
        $row = new AuditEvent;

        $row->forceFill([
            'organization_id' => null,
            'causer_id' => null,
            'event' => $event,
            'summary' => self::fitSummary($summary),
            'properties' => $properties === [] ? null : $properties,
            'created_at' => now(),
        ]);

        $row->save();

        return $row;
    }

    protected function ulidOf(?Model $subject): ?string
    {
        if ($subject === null || ! array_key_exists('ulid', $subject->getAttributes())) {
            return null;
        }

        $ulid = $subject->getAttribute('ulid');

        return is_string($ulid) ? $ulid : null;
    }
}
