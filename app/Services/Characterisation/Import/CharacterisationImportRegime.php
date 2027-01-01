<?php

namespace App\Services\Characterisation\Import;

use App\Models\SchoolClass;
use App\Support\Interventions\InterventionLegalFramework;
use App\Support\Interventions\LegalFrameworkResolver;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * A redação pela qual um ficheiro de caracterização é lido.
 *
 * As letras das medidas («MU b)», «MA c)») não significam o mesmo em todas as
 * redações do diploma, e um documento de caracterização não diz de quando é.
 * Ler cada ficheiro pela redação em vigor no dia da importação trocava, sem
 * aviso, as medidas universais de um documento anterior por outras. Esta classe
 * responde às perguntas de que a importação precisa para não o fazer:
 *
 *  - que redações existem para a organização (`versions()`);
 *  - qual se sugere por omissão — a que vigorava no início do ano letivo da
 *    turma (`suggested()`);
 *  - em que dia se lê o ficheiro por uma dada redação (`readingDate()`): é a
 *    data que a pré-visualização mostra como «data de referência» e a data de
 *    início das medidas que a confirmação cria;
 *  - e como ligar a confirmação à pré-visualização que o professor viu
 *    (`token()`/`verify()`), para que a redação não possa mudar entre uma e
 *    outra.
 *
 * NÃO RESOLVE LETRAS. Quem lê o ficheiro continua a ser o `LegalCodeResolver`;
 * isto só escolhe a data que lhe é passada.
 */
final class CharacterisationImportRegime
{
    public function __construct(private readonly LegalFrameworkResolver $frameworks) {}

    /**
     * As redações que podem ler um ficheiro desta turma, da mais antiga para a
     * mais recente. Vazio onde não há enquadramento legal com taxonomia — aí
     * não há letras para interpretar e nada a escolher. Uma redação que ainda
     * não entrou em vigor não conta: nenhum documento que já exista pode ter
     * sido escrito por ela.
     *
     * @return list<InterventionLegalFramework>
     */
    public function versions(SchoolClass $class): array
    {
        $today = CarbonImmutable::today();

        return array_values(array_filter(
            $this->frameworks->versionsFor($class->organization),
            fn (InterventionLegalFramework $version): bool => $version->hasLegalTaxonomy()
                && ($version->validFrom() === null || ! $today->lessThan($version->validFrom())),
        ));
    }

    public function find(SchoolClass $class, string $code): ?InterventionLegalFramework
    {
        foreach ($this->versions($class) as $version) {
            if ($version->code() === $code) {
                return $version;
            }
        }

        return null;
    }

    /**
     * A redação em vigor hoje — a que se usa quando nenhuma linha do ficheiro
     * se lê de maneira diferente nas várias redações, exatamente como antes.
     */
    public function inForceToday(SchoolClass $class): ?InterventionLegalFramework
    {
        return $this->covering($class, CarbonImmutable::today());
    }

    /**
     * A sugestão por omissão quando as redações divergem: a que vigorava no
     * início do ano letivo da turma. Um documento de caracterização é, quase
     * sempre, do início do ano.
     */
    public function suggested(SchoolClass $class): ?InterventionLegalFramework
    {
        return $this->covering($class, $this->anchor($class)) ?? $this->inForceToday($class);
    }

    /**
     * O dia em que o ficheiro se lê por esta redação: o início do ano letivo
     * (ou hoje, se o ano ainda não começou), trazido para dentro do período em
     * que a redação vigorou. Para a redação anterior numa turma de 2026/2027, o
     * início do ano; para a redação atual, o primeiro dia em que vigora.
     */
    public function readingDate(SchoolClass $class, InterventionLegalFramework $version): CarbonImmutable
    {
        $date = $this->anchor($class);

        $from = $version->validFrom();
        $until = $version->validUntil();

        if ($from !== null && $date->lessThan($from)) {
            $date = CarbonImmutable::instance($from)->startOfDay();
        }

        if ($until !== null && $date->greaterThan($until)) {
            $date = CarbonImmutable::instance($until)->startOfDay();
        }

        return $date;
    }

    /**
     * O nome da opção, dito em termos do documento e não do diploma: o
     * professor sabe de quando é o papel que tem na mão, não qual decreto o
     * alterou.
     */
    public function optionLabel(InterventionLegalFramework $version): string
    {
        $from = $version->validFrom();
        $until = $version->validUntil();

        if ($until !== null) {
            return (string) __('Documento anterior a :date (redação de :year)', [
                'date' => CarbonImmutable::instance($until)->addDay()->format('d/m/Y'),
                'year' => $from?->format('Y') ?? '',
            ]);
        }

        return (string) __('Documento de :year ou posterior (redação atual)', [
            'year' => $from?->format('Y') ?? '',
        ]);
    }

    /**
     * Liga a confirmação à pré-visualização: a turma, a redação e a data de
     * leitura que o professor viu, assinadas com a chave da aplicação. Sem
     * estado no servidor — a pré-visualização continua a não guardar nada.
     */
    public function token(SchoolClass $class, string $frameworkCode, string $readingDate): string
    {
        return hash_hmac('sha256', implode('|', ['characterisation-import-regime', $class->ulid, $frameworkCode, $readingDate]), $this->key());
    }

    public function verify(SchoolClass $class, string $frameworkCode, string $readingDate, string $token): bool
    {
        return hash_equals($this->token($class, $frameworkCode, $readingDate), $token);
    }

    /**
     * The rows that read differently in at least one wording: a measure that
     * becomes another, a letter that names a measure in one wording and
     * nothing in the other, a designation one wording names and the other
     * does not. A row only one reading shows at all counts too — it is what a
     * measure named only in prose looks like once one wording stops naming it.
     *
     * @param  array<string, CharacterisationPreview>  $previews  keyed by framework code
     * @return list<int> row numbers, ascending
     */
    public function divergentRows(array $previews): array
    {
        $signatures = [];

        foreach ($previews as $code => $preview) {
            foreach ($preview->rows as $row) {
                $signatures[$row->rowNumber][$code] = $this->signature($row);
            }
        }

        $divergent = [];

        foreach ($signatures as $rowNumber => $byCode) {
            $readings = array_map(fn (string $code): string => $byCode[$code] ?? '', array_keys($previews));

            if (count(array_unique($readings)) > 1) {
                $divergent[] = $rowNumber;
            }
        }

        sort($divergent);

        return $divergent;
    }

    /**
     * What the chosen wording cannot name: source text another wording reads
     * as a measure, and the chosen one does not read as any. Listed so the
     * preview can say so in plain words — never associated to a different
     * measure in its place.
     *
     * @param  array<string, CharacterisationPreview>  $previews  keyed by framework code
     * @return list<array{row_number: int, raw_token: string}>
     */
    public function withoutEquivalent(array $previews, string $chosenCode): array
    {
        if (! isset($previews[$chosenCode])) {
            return [];
        }

        $chosen = $this->storableCounts($previews[$chosenCode]);
        $missing = [];

        foreach ($previews as $code => $preview) {
            if ($code === $chosenCode) {
                continue;
            }

            foreach ($this->storableCounts($preview) as $rowNumber => $tokens) {
                foreach ($tokens as $rawToken => $count) {
                    if ($count > ($chosen[$rowNumber][$rawToken] ?? 0)) {
                        $missing[$rowNumber.'|'.$rawToken] = ['row_number' => $rowNumber, 'raw_token' => (string) $rawToken];
                    }
                }
            }
        }

        $missing = array_values($missing);
        usort($missing, fn (array $a, array $b): int => [$a['row_number'], $a['raw_token']] <=> [$b['row_number'], $b['raw_token']]);

        return $missing;
    }

    /**
     * What a row reads as, for comparison only: each storable measure with the
     * text it came from, and each piece of text left unresolved.
     */
    private function signature(PreviewRow $row): string
    {
        $parts = [];

        foreach ($row->measures as $measure) {
            $parts[] = 'm:'.$measure->rawToken.'→'.$measure->code?->value.'@'.$measure->level?->value;
        }

        foreach ($row->unresolved as $unresolved) {
            $parts[] = 'u:'.$unresolved->rawToken.'→'.$unresolved->confidence->value;
        }

        sort($parts);

        return implode("\n", $parts);
    }

    /**
     * @return array<int, array<string, int>> row number => raw token => storable measures read from it
     */
    private function storableCounts(CharacterisationPreview $preview): array
    {
        $counts = [];

        foreach ($preview->rows as $row) {
            foreach ($row->measures as $measure) {
                if (! $measure->isStorable()) {
                    continue;
                }

                $counts[$row->rowNumber][$measure->rawToken] = ($counts[$row->rowNumber][$measure->rawToken] ?? 0) + 1;
            }
        }

        return $counts;
    }

    private function covering(SchoolClass $class, CarbonInterface $date): ?InterventionLegalFramework
    {
        foreach ($this->versions($class) as $version) {
            if ($version->coversDate($date)) {
                return $version;
            }
        }

        return null;
    }

    /**
     * O início do ano letivo da turma, nunca depois de hoje.
     */
    private function anchor(SchoolClass $class): CarbonImmutable
    {
        $today = CarbonImmutable::today();
        $startsOn = $class->academicYear?->starts_on;

        if ($startsOn === null) {
            return $today;
        }

        $start = CarbonImmutable::instance($startsOn)->startOfDay();

        return $start->greaterThan($today) ? $today : $start;
    }

    private function key(): string
    {
        /** @var string $key */
        $key = config('app.key');

        return $key;
    }
}
