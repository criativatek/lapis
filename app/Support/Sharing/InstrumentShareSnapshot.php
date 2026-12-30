<?php

namespace App\Support\Sharing;

use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\ItemDomainAllocation;
use App\Models\StudentIdentity;
use App\Support\Collaboration\ContactDetails;
use App\Support\Privacy\BlindIndex;
use App\Support\Privacy\FreeTextGuard;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Str;

/**
 * A FOTOGRAFIA de um elemento de avaliação que viaja para outra conta
 * (docs/partilha-de-materiais-entre-contas.md). Tira-se no envio, DENTRO DA ORGANIZAÇÃO DE QUEM
 * ENVIA — uma leitura da própria organização, sem exceção ao isolamento — e é tudo o que o
 * destinatário alguma vez lê.
 *
 * LISTA EXPLÍCITA DE CAMPOS AUTORIZADOS (KEYS / ITEM_KEYS / DOMAIN_KEYS): o título, a disciplina
 * em texto, a cotação total, o bónus e, por questão, o código, o enunciado, a cotação, o bónus, o
 * critério de correção e os domínios por CÓDIGO e NOME. Fica de fora, e há um teste que o prova:
 * ids, ulids, a organização e o nome da escola, a turma, o período, a data, o estado, o peso, as
 * notas internas e qualquer aluno, pontuação, comentário, observação, adaptação ou medida.
 *
 * `items[].key` é um índice cego da questão: identidade estável entre versões da fotografia, sem
 * expor identificadores internos de outra organização.
 */
final class InstrumentShareSnapshot
{
    public const SCHEMA = 1;

    /** @var list<string> */
    public const KEYS = ['schema', 'material_type', 'title', 'subject_label', 'total_points', 'allow_bonus', 'items'];

    /** @var list<string> */
    public const ITEM_KEYS = ['key', 'code', 'label', 'points_possible', 'is_bonus', 'criterion_note', 'domains'];

    /** @var list<string> */
    public const DOMAIN_KEYS = ['code', 'name', 'allocation_percent'];

    public function __construct(private readonly FreeTextGuard $guard) {}

    /**
     * @return array{schema: int, material_type: string, title: string, subject_label: string|null, total_points: float|null, allow_bonus: bool, items: list<array{key: string, code: string, label: string|null, points_possible: float|null, is_bonus: bool, criterion_note: string|null, domains: list<array{code: string, name: string, allocation_percent: float}>}>}
     */
    public function take(Instrument $instrument): array
    {
        $instrument->loadMissing(['schoolClass.subject', 'items.domainAllocations.domain']);

        return [
            'schema' => self::SCHEMA,
            'material_type' => 'instrument',
            'title' => (string) $instrument->title,
            'subject_label' => $instrument->schoolClass?->subject?->name,
            'total_points' => $instrument->total_points === null ? null : (float) $instrument->total_points,
            'allow_bonus' => (bool) $instrument->allow_bonus,
            'items' => array_values(array_map(fn (InstrumentItem $item): array => [
                'key' => self::itemKey($item),
                'code' => (string) $item->code,
                'label' => $item->label,
                'points_possible' => $item->points_possible === null ? null : (float) $item->points_possible,
                'is_bonus' => (bool) $item->is_bonus,
                'criterion_note' => $item->criterion_note === null || trim($item->criterion_note) === '' ? null : $item->criterion_note,
                'domains' => array_values(array_filter(array_map(
                    fn (ItemDomainAllocation $allocation): ?array => $allocation->domain === null ? null : [
                        'code' => (string) $allocation->domain->code,
                        'name' => (string) $allocation->domain->name,
                        'allocation_percent' => (float) $allocation->allocation_percent,
                    ],
                    // Ordem estável (o hash da pré-visualização tem de coincidir com o do envio).
                    $item->domainAllocations->sortBy(fn (ItemDomainAllocation $allocation): string => sprintf('%012d-%012d', (int) $allocation->domain_id, (int) $allocation->getKey()))->values()->all(),
                ))),
            ], $instrument->items->all())),
        ];
    }

    public static function itemKey(InstrumentItem $item): string
    {
        return substr(BlindIndex::of('share-item:'.$item->ulid), 0, 16);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public static function hash(array $snapshot): string
    {
        return hash('sha256', (string) json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * Avisos NÃO BLOQUEANTES para quem envia, antes de confirmar: o texto parece referir um aluno
     * desta turma, ter um nome próprio, um contacto, um termo de categoria especial, o nome da turma
     * de origem ou o nome da escola (organização). Lidos no
     * tenant de quem envia, onde a turma e os alunos são dele. Cada aviso começa pelo que pode ter
     * sido encontrado («Possível …») e diz onde olhar; o «Reveja o conteúdo antes de o partilhar.»
     * aparece uma só vez, no fim da caixa (ShareWithAccountForm). O aviso de aluno diz também a
     * palavra — ou o nome, se for mais de uma — que o disparou, TAL COMO ESTÁ NO TEXTO de quem envia
     * (é texto dele), nunca o nome tirado da turma. Os outros avisos não repetem o nome nem o termo.
     * Não entram na auditoria, na fotografia nem no que o destinatário lê.
     *
     * @param  array<string, mixed>  $snapshot
     * @return list<string>
     */
    public function warnings(Instrument $instrument, array $snapshot, ?string $message = null): array
    {
        $studentNames = $this->studentNamesOf($instrument);
        $contextNames = $this->contextNamesOf($instrument);
        $warnings = [];

        // Onde está, já com a preposição («no», «na»): é assim que entra em cada aviso.
        $texts = [(string) __('no título') => (string) ($snapshot['title'] ?? '')];

        foreach ((array) ($snapshot['items'] ?? []) as $item) {
            $code = (string) ($item['code'] ?? '');
            $texts[(string) __('no enunciado da questão :code', ['code' => $code])] = (string) ($item['label'] ?? '');
            $texts[(string) __('no critério de correção da questão :code', ['code' => $code])] = (string) ($item['criterion_note'] ?? '');
        }

        if ($message !== null && trim($message) !== '') {
            $texts[(string) __('na mensagem')] = $message;
        }

        foreach ($texts as $where => $text) {
            if (trim($text) === '') {
                continue;
            }

            // O aviso diz a palavra que o disparou, tal como está no texto de quem envia (que é dele):
            // nunca o nome do aluno tirado da turma.
            $givenNames = $this->guard->givenNamesIn($text);
            $mention = $this->studentMention($text, $studentNames, $givenNames);

            if ($mention !== null) {
                $warnings[] = str_contains($mention, ' ')
                    ? (string) __('Possível referência a um aluno: o nome «:word», :where, pode identificar um aluno da sua turma.', ['where' => $where, 'word' => $mention])
                    : (string) __('Possível referência a um aluno: a palavra «:word», :where, pode identificar um aluno da sua turma.', ['where' => $where, 'word' => $mention]);
            } elseif ($givenNames !== []) {
                $warnings[] = (string) __('Possível nome de uma pessoa :where.', ['where' => $where]);
            }

            if ($this->mentionsPhrase($text, $contextNames)) {
                $warnings[] = (string) __('Possível referência à turma ou à escola de origem :where.', ['where' => $where]);
            }

            if (ContactDetails::in($text)) {
                $warnings[] = (string) __('Possível contacto (e-mail, telefone ou ligação) :where.', ['where' => $where]);
            }

            if ($this->guard->firstSensitiveTerm($text) !== null) {
                $warnings[] = (string) __('Possível referência a dados de saúde ou a outra informação sensível :where.', ['where' => $where]);
            }
        }

        return array_values(array_unique($warnings));
    }

    /**
     * Os nomes dos alunos inscritos na turma do elemento, normalizados. Lidos no tenant de quem
     * envia (o âmbito vem dos modelos); nunca saem daqui.
     *
     * @return list<string>
     */
    private function studentNamesOf(Instrument $instrument): array
    {
        return array_values(StudentIdentity::query()
            ->whereIn('student_id', Enrollment::query()->where('class_id', $instrument->class_id)->select('student_id'))
            ->get(['id', 'display_name'])
            ->map(fn (StudentIdentity $identity): string => self::fold((string) $identity->display_name))
            ->filter(fn (string $name): bool => $name !== '')
            ->all());
    }

    /**
     * O rótulo da turma do elemento e o nome da organização em que está (a escola, numa instituição),
     * normalizados. Do tenant de quem envia; nunca saem daqui.
     *
     * @return list<string>
     */
    private function contextNamesOf(Instrument $instrument): array
    {
        $tenancy = app(CurrentOrganization::class);
        $names = [(string) $instrument->schoolClass?->label];

        if ($tenancy->isResolved() && (int) $tenancy->get()->getKey() === (int) $instrument->organization_id) {
            $names[] = (string) $tenancy->get()->name;
        }

        return array_values(array_filter(array_map(fn (string $name): string => self::fold($name), $names), fn (string $name): bool => mb_strlen($name) >= 2));
    }

    /**
     * O texto tem uma destas expressões inteiras (já normalizadas).
     *
     * @param  list<string>  $phrases
     */
    private function mentionsPhrase(string $text, array $phrases): bool
    {
        $folded = ' '.self::fold($text).' ';

        foreach ($phrases as $phrase) {
            if (str_contains($folded, ' '.$phrase.' ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * O texto tem o nome completo de um aluno, ou uma palavra do nome com quatro ou mais letras? Devolve
     * esse trecho TAL COMO ESTÁ NO TEXTO (as palavras originais, com acentos e maiúsculas), ou null.
     *
     * Uma palavra mais curta do nome («Ana», «Rui», «Eva») só conta se o FreeTextGuard também a
     * reconhecer, nesse texto, como nome de pessoa (`$givenNames`): nesses casos o texto já levava o
     * aviso genérico de nome, por isso o aviso de aluno não acrescenta falsos positivos — só diz qual
     * é a palavra. Partículas («da», «dos») e palavras comuns curtas ficam de fora, como antes.
     *
     * @param  list<string>  $names
     * @param  list<string>  $givenNames
     */
    private function studentMention(string $text, array $names, array $givenNames = []): ?string
    {
        if ($names === []) {
            return null;
        }

        // As marcas combinatórias (\p{M}: acentos decompostos, NFD, comuns em texto vindo do macOS
        // ou de um PDF) e o hífen suave (U+00AD) ficam DENTRO da palavra: sem eles, «Simões» em NFD
        // partia-se em «Simo» + «es» e o aviso não disparava. Os outros caracteres de formato (o
        // espaço de largura zero, U+200B) SEPARAM palavras: «Ana\u{200B}Simões» são duas.
        preg_match_all('/[\p{L}\p{N}\p{M}\x{00AD}]+/u', $text, $found);
        $words = $found[0];
        $folded = array_map(fn (string $word): string => self::fold($word), $words);

        // O nome completo primeiro (a sequência de palavras), depois cada palavra do nome.
        foreach ($names as $name) {
            $parts = explode(' ', $name);
            $length = count($parts);

            for ($start = 0; $start + $length <= count($folded); $start++) {
                if (array_slice($folded, $start, $length) === $parts) {
                    return implode(' ', array_slice($words, $start, $length));
                }
            }
        }

        $shortNames = array_map(fn (string $name): string => self::fold($name), $givenNames);

        foreach ($names as $name) {
            foreach (explode(' ', $name) as $part) {
                if (mb_strlen($part) < 4 && ! in_array($part, $shortNames, true)) {
                    continue;
                }

                $position = array_search($part, $folded, true);

                if ($position !== false) {
                    return $words[$position];
                }
            }
        }

        return null;
    }

    private static function fold(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text))));
    }
}
