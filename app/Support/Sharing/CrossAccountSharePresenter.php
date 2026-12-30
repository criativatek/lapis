<?php

namespace App\Support\Sharing;

use App\Models\CrossAccountShare;
use App\Models\Domain;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * O que cada parte de uma partilha entre contas LÊ, campo a campo
 * (docs/partilha-de-materiais-entre-contas.md). Nada sai daqui sem estar escrito aqui.
 *
 * Para o DESTINATÁRIO: a fotografia, o nome da conta de quem enviou e a mensagem — nunca a escola,
 * a organização, os ponteiros do lado de quem enviou (`source_*`) nem o endereço.
 *
 * NA IMPORTAÇÃO (forImport) devolve a MESMA FORMA das outras fontes da página de criar
 * (InstrumentController::presentImportSource), para a caixa de importação não mudar de contrato:
 * a `ulid` passa a ser a da partilha e a de cada questão o índice cego da fotografia. Os domínios
 * correspondem-se aos da turma de destino por CÓDIGO exato e, sem ele, por NOME normalizado
 * (minúsculas, sem acentos); o que não corresponde é listado em `unmatched_domains`, e a questão
 * que tenha UM domínio sem correspondência fica toda sem domínio (nunca uma distribuição parcial que
 * não soma 100 %). Quando o código coincide mas o nome é outro, `renamed_domains` diz «X passou a Y».
 * Nunca há correspondências por semelhança.
 */
final class CrossAccountSharePresenter
{
    /**
     * @param  Collection<int, Domain>  $destinationDomains  InstrumentBuilder::domainsFor($turma)
     * @return array<string, mixed>|null
     */
    public function forImport(CrossAccountShare $share, Collection $destinationDomains): ?array
    {
        $snapshot = $share->snapshot;

        if (! is_array($snapshot)) {
            return null;
        }

        $byCode = [];
        $byName = [];
        $names = [];

        foreach ($destinationDomains as $domain) {
            $byCode[(string) $domain->code] ??= (int) $domain->getKey();
            $byName[self::normalize((string) $domain->name)] ??= (int) $domain->getKey();
            $names[(int) $domain->getKey()] = (string) $domain->name;
        }

        $unmatched = [];
        $renamed = [];
        $items = [];

        foreach ((array) ($snapshot['items'] ?? []) as $item) {
            $domains = [];
            $complete = true;

            foreach ((array) ($item['domains'] ?? []) as $allocation) {
                $code = (string) ($allocation['code'] ?? '');
                $name = (string) ($allocation['name'] ?? '');
                $byItsCode = $byCode[$code] ?? null;
                $domainId = $byItsCode ?? $byName[self::normalize($name)] ?? null;

                if ($domainId === null) {
                    $unmatched[$code.'|'.$name] = $name !== '' ? $name : $code;
                    $complete = false;

                    continue;
                }

                if ($byItsCode !== null && self::normalize($name) !== self::normalize($names[$domainId] ?? '')) {
                    $renamed[$code.'|'.$name] = (string) __(':from passou a :to', ['from' => $name, 'to' => $names[$domainId] ?? '']);
                }

                $domains[] = ['domain_id' => $domainId, 'allocation_percent' => (float) ($allocation['allocation_percent'] ?? 0)];
            }

            // Uma questão com algum domínio sem correspondência fica toda sem domínio: o aviso diz
            // quais faltam, e o professor distribui a cotação de novo.
            if (! $complete) {
                $domains = [];
            }

            $items[] = [
                'ulid' => (string) ($item['key'] ?? ''),
                'code' => (string) ($item['code'] ?? ''),
                'label' => $item['label'] ?? null,
                'has_criterion_note' => is_string($item['criterion_note'] ?? null) && $item['criterion_note'] !== '',
                'points_possible' => isset($item['points_possible']) ? (float) $item['points_possible'] : null,
                'is_bonus' => (bool) ($item['is_bonus'] ?? false),
                'domains' => $domains,
            ];
        }

        return [
            'ulid' => $share->ulid,
            'title' => (string) ($snapshot['title'] ?? ''),
            'applied_on' => $share->created_at->toDateString(),
            'total_points' => isset($snapshot['total_points']) ? (float) $snapshot['total_points'] : null,
            'allow_bonus' => (bool) ($snapshot['allow_bonus'] ?? false),
            'items' => $items,
            'share_ulid' => $share->ulid,
            'share_kind' => 'account',
            'shared_by_name' => (string) $share->sender?->name,
            'subject_label' => isset($snapshot['subject_label']) ? (string) $snapshot['subject_label'] : null,
            'unmatched_domains' => array_values($unmatched),
            'renamed_domains' => array_values($renamed),
        ];
    }

    /**
     * As notas de critério da fotografia, pela chave de cada questão (a mesma que forImport dá como
     * `ulid`). Só as não vazias.
     *
     * @return array<string, string>
     */
    public function notes(CrossAccountShare $share): array
    {
        $notes = [];

        foreach ((array) ($share->snapshot['items'] ?? []) as $item) {
            $note = $item['criterion_note'] ?? null;

            if (is_string($note) && $note !== '') {
                $notes[(string) $item['key']] = $note;
            }
        }

        return $notes;
    }

    /**
     * A fotografia, para ler antes de aceitar ou de enviar: o título, a disciplina, a cotação e
     * cada questão com o critério e os domínios por nome. Sem as chaves internas.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public function content(array $snapshot): array
    {
        return [
            'title' => (string) ($snapshot['title'] ?? ''),
            'subject_label' => isset($snapshot['subject_label']) ? (string) $snapshot['subject_label'] : null,
            'total_points' => isset($snapshot['total_points']) ? (float) $snapshot['total_points'] : null,
            'allow_bonus' => (bool) ($snapshot['allow_bonus'] ?? false),
            'items' => array_values(array_map(fn (array $item): array => [
                'code' => (string) ($item['code'] ?? ''),
                'label' => $item['label'] ?? null,
                'points_possible' => isset($item['points_possible']) ? (float) $item['points_possible'] : null,
                'is_bonus' => (bool) ($item['is_bonus'] ?? false),
                'criterion_note' => $item['criterion_note'] ?? null,
                'domains' => array_values(array_map(fn (array $domain): array => [
                    'name' => (string) ($domain['name'] ?? $domain['code'] ?? ''),
                    'allocation_percent' => (float) ($domain['allocation_percent'] ?? 0),
                ], (array) ($item['domains'] ?? []))),
            ], array_filter((array) ($snapshot['items'] ?? []), 'is_array'))),
        ];
    }

    /**
     * Uma linha das listas do DESTINATÁRIO (convites e «Partilhados comigo»).
     *
     * @return array<string, mixed>
     */
    public function forRecipientList(CrossAccountShare $share): array
    {
        return [
            'ulid' => $share->ulid,
            'title' => (string) ($share->snapshot['title'] ?? ''),
            'subject_label' => isset($share->snapshot['subject_label']) ? (string) $share->snapshot['subject_label'] : null,
            'items_count' => count((array) ($share->snapshot['items'] ?? [])),
            'shared_by_name' => (string) $share->sender?->name,
            'sent_on' => $share->created_at->toDateString(),
            'accepted_on' => $share->responded_at?->toDateString(),
        ];
    }

    /**
     * Uma linha de «Partilhados por mim»: o estado (a recusa lê-se como «à espera de resposta»),
     * o endereço enquanto espera e o nome da conta depois de aceite. NUNCA se diz a quem enviou se
     * o destinatário copiou, nem quantas vezes: é atividade do destinatário.
     *
     * @return array<string, mixed>
     */
    public function forSenderList(CrossAccountShare $share): array
    {
        $accepted = $share->isAccepted();
        $waiting = ! $accepted && $share->labelForSender() === __('À espera de resposta');

        return [
            'ulid' => $share->ulid,
            'title' => (string) ($share->snapshot['title'] ?? __('Elemento de avaliação')),
            'status' => $accepted ? 'accepted' : ($share->labelForSender() === __('À espera de resposta') ? 'pending' : 'ended'),
            'status_label' => $share->labelForSender(),
            'recipient' => $accepted ? (string) $share->recipient?->name : $share->email,
            'sent_on' => $share->created_at->toDateString(),
            'can_revoke' => $accepted || $share->labelForSender() === __('À espera de resposta'),
            // A página da partilha só existe enquanto houver conteúdo (retirada, expirada ou com uma
            // das contas encerrada, já não há).
            'can_open' => is_array($share->snapshot),
            // Até quando espera resposta (uma recusa lê-se assim até ao fim da validade).
            'waiting_until' => $waiting ? self::lisbonDate($share->expires_at) : null,
            // Retirar uma que ainda não foi aceite conta na regra de repetição: a confirmação diz até
            // quando não se pode voltar a partilhar o mesmo elemento com o mesmo endereço.
            'revoke_repeat_from' => $waiting ? self::repeatFrom($share) : null,
        ];
    }

    /**
     * O dia (Lisboa, AAAA-MM-DD) a partir do qual o mesmo elemento volta a poder ir para o mesmo
     * endereço depois de uma partilha que termina sem aceitação (CrossAccountShares::ensureMayRepeat).
     */
    public static function repeatFrom(CrossAccountShare $share): string
    {
        return self::lisbonDate($share->expires_at->copy()->addDays(MaterialSharing::limits()['repeat_after_days']));
    }

    private static function lisbonDate(CarbonInterface $moment): string
    {
        return $moment->copy()->timezone('Europe/Lisbon')->toDateString();
    }

    public static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', Str::lower(Str::ascii($text))));
    }
}
