<?php

namespace App\Actions\Collaboration;

use App\Models\PersonalCollaborationSetting;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Collaboration\ColleagueSearch;
use App\Support\Collaboration\ContactDetails;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Permitir que outros professores me encontrem pelo nome», e a informação profissional curta que
 * a pessoa quer mostrar ao lado dele (docs/colaboracao-entre-contas-pessoais.md, secção 16).
 *
 * Desligar tem efeito imediato e retira o nome da pesquisa; a informação fica guardada, sem ser
 * mostrada, até a pessoa a apagar ou encerrar a conta. A auditoria regista só ligar e desligar.
 */
class SetColleagueDiscovery
{
    public function __construct(private readonly AuditLog $audit) {}

    public function handle(User $user, bool $findable, ?string $professionalInfo): void
    {
        // Deixar de ser encontrado nunca falha por uma informação profissional antiga que já não passe no
        // filtro: sem mudança no texto, guarda-se como estava, sem a validar.
        $stored = PersonalCollaborationSetting::query()->where('user_id', $user->getKey())->value('professional_info');
        $info = ! $findable && is_string($stored) && $this->normalized($professionalInfo) === $stored
            ? $stored
            : $this->professionalInfo($professionalInfo);
        $searchName = $findable ? ColleagueSearch::searchName((string) $user->name) : null;

        if ($findable && $searchName === null) {
            throw ValidationException::withMessages(['findable_by_name' => (string) __('O nome da sua conta não pode ser um endereço, uma ligação ou um número. Corrija-o no seu perfil e volte a ligar.')]);
        }

        DB::transaction(function () use ($user, $findable, $info, $searchName): void {
            $setting = PersonalCollaborationSetting::query()->firstOrNew(['user_id' => $user->getKey()]);
            $changed = (bool) $setting->findable_by_name !== $findable;

            $setting->forceFill([
                'findable_by_name' => $findable,
                'professional_info' => $info,
                'search_name' => $searchName,
            ])->save();

            if ($changed) {
                $this->audit->recordPlatform('collaboration_search.discovery_changed', $user, (string) ($findable
                    ? __('Permitiu ser encontrado pelo nome por outros professores.')
                    : __('Deixou de permitir ser encontrado pelo nome.')), ['findable' => $findable]);
            }
        });
    }

    /** Uma linha, sem carateres de controlo. */
    private function normalized(?string $info): string
    {
        return trim((string) preg_replace('/[\s\p{C}]+/u', ' ', (string) $info));
    }

    private function professionalInfo(?string $info): ?string
    {
        $info = $this->normalized($info);
        $max = ColleagueSearch::limits()['professional_info_max'];

        if ($info === '') {
            return null;
        }

        if (mb_strlen($info) > $max) {
            throw ValidationException::withMessages(['professional_info' => (string) __('A informação profissional tem no máximo :max carateres.', ['max' => $max])]);
        }

        $contact = ContactDetails::contactFragment($info);

        if ($contact !== null) {
            throw ValidationException::withMessages(['professional_info' => (string) __('A informação profissional não pode ter endereços de email, ligações nem números de telefone (em «:fragment»). Se é uma abreviatura ou o fim de uma frase, deixe um espaço depois do ponto.', ['fragment' => mb_strimwidth($contact, 0, 40, '…')])]);
        }

        return $info;
    }
}
